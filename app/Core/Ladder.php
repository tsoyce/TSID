<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Role;
use App\Models\User;

/**
 * Лестница ролей (v5.7): кто что может выдать и кого может трогать.
 *
 * До 5.7 правило «выдаёшь только ниже себя и только в своей области» не было
 * записано нигде. Каждый путь выдачи — карточка человека, раздел портала,
 * организация, приглашение, API — проверял своё, и проверяли они разное:
 * RoleOffer отвечал «уместна ли роль в этой области», но не «по чину ли она
 * тому, кто выдаёт». Отсюда находки ревизии 06.12: админ (70) выдавал себе
 * аудитора (90) и владельца организации (80), админ портала приглашением
 * плодил других админов портала, токен API заводил роль уровня 99.
 *
 * Теперь вопрос один и задаётся в одном месте:
 *
 *   mayGrant(кто, роль, где)  — потолок этажа и «строго ниже своей ступени»;
 *   mayTouch(кто, кого)       — блокировать, удалять, править можно только
 *                               тех, кто ниже тебя.
 *
 * Ступень человека в области — наибольший уровень среди выдач, которые эту
 * область покрывают (Scope::covers). Владелец установки — 99 всегда.
 *
 * Права rwx (Permission) остаются: они отвечают «какие кнопки есть», лестница —
 * «на ком и до какой ступени эти кнопки действуют». Одно не заменяет другое.
 */
final class Ladder
{
    public const OWNER = 99;

    /**
     * Девять ступеней (документ «Роли SSO», одобрен 30.11). Промежуточные
     * числа (65, 75, 91…) остаются у существующих ролей и читаются ближайшей
     * ступенью снизу — так подключённые порталы с `>= 70` не ломаются.
     */
    public const STEPS = [
        99 => ['owner', 'Владелец SSO'],
        90 => ['sso_admin', 'Админ SSO'],
        80 => ['org_admin', 'Админ организации'],
        70 => ['portal_admin', 'Админ портала'],
        60 => ['editor', 'Редактор'],
        55 => ['moderator', 'Модератор'],
        50 => ['viewer', 'Наблюдатель'],
        20 => ['user', 'Пользователь'],
        10 => ['guest', 'Гость'],
    ];

    /** Название ступени для числа: ближайшая снизу (v5.22, подписи выдачи). */
    public static function title(int $level): string
    {
        $best = self::STEPS[10][1];
        foreach (array_reverse(self::STEPS, true) as $threshold => [, $title]) {
            if ($level >= $threshold) $best = $title;
        }
        return t($best);
    }

    /**
     * Потолок этажа: выше этого числа в области не выдаётся ничего, кем бы ни
     * был выдающий. Поэтому стать админом SSO через портал или организацию
     * нельзя в принципе. 98 у системы — всё, кроме владельца: владение не
     * выдаётся, а передаётся (SystemController::transferOwner).
     */
    public const CEILING = [
        Scope::SYSTEM => 98,
        Scope::ORG => 80,
        Scope::CLIENT => 70,
    ];

    public static function ceiling(Scope $scope): int
    {
        return self::CEILING[$scope->type] ?? self::CEILING[Scope::CLIENT];
    }

    /** Ступень лестницы для числа: ближайшая снизу. */
    public static function step(int $level): string
    {
        $best = 'guest';
        foreach (array_reverse(self::STEPS, true) as $threshold => [$slug]) {
            if ($level >= $threshold) $best = $slug;
        }
        return $best;
    }

    /**
     * Ступень человека в области.
     *
     * Считается по выдачам, которые область покрывают: система — только
     * системные; организация — системные и её собственные; портал — системные,
     * организации-владельца и самого портала. Роль чужого портала не значит
     * ничего, где бы её ни выдали. Пола нет: ноль у того, у кого в области
     * ничего, — для сравнений «ниже ли» это и нужно.
     */
    public static function levelIn(int $userId, Scope $scope): int
    {
        if ($userId <= 0) return 0;
        if (Owner::id() === $userId) return self::OWNER;
        $user = User::find($userId);
        if (!$user || in_array((string)$user['status'], ['blocked', 'deleted'], true)) return 0;

        if (!AccessResolver::ready()) {
            return Role::levelOfUser($userId, $scope->is(Scope::CLIENT) ? $scope->id : null);
        }
        $level = 0;
        foreach (AccessResolver::rolesFor($userId, $scope) as $r) {
            $own = $r['client_id'] === null ? null : (int)$r['client_id'];
            if ($own !== null && !($scope->is(Scope::CLIENT) && $own === $scope->id)) continue;
            $level = max($level, (int)$r['access_level']);
        }
        return $level;
    }

    /**
     * Почему нельзя выдать — или null, если можно. Чистая функция: её и
     * проверяют напрямую, без базы.
     */
    public static function refusal(int $actorLevel, int $roleLevel, Scope $scope): ?string
    {
        $ceiling = self::ceiling($scope);
        if ($roleLevel > $ceiling) {
            return t('Выше потолка: здесь можно выдать не выше уровня :n.', ['n' => $ceiling]);
        }
        if ($actorLevel < self::OWNER && $roleLevel >= $actorLevel) {
            return t('Выдать можно только роль ниже своей: ваш уровень здесь :n.', ['n' => $actorLevel]);
        }
        return null;
    }

    /** Может ли человек выдать (или снять) эту роль в этой области. */
    public static function mayGrant(int $actorId, array $role, Scope $scope): ?string
    {
        return self::refusal(self::levelIn($actorId, $scope), (int)($role['access_level'] ?? 0), $scope);
    }

    /**
     * Можно ли трогать человека: блокировать, удалять, сбрасывать, править.
     *
     * Только того, кто строго ниже тебя в этой области. Себя — можно (свои
     * сессии, свой профиль). До 5.7 был защищён один суперадмин, и админ
     * блокировал аудитора и других админов.
     */
    public static function mayTouch(int $actorId, int $targetId, ?Scope $scope = null): bool
    {
        if ($actorId === $targetId) return true;
        $scope ??= Scope::system();
        $actor = self::levelIn($actorId, $scope);
        if ($actor >= self::OWNER) return true;
        return self::levelIn($targetId, $scope) < $actor;
    }

    /**
     * Ступень токена API — ступень того, кто его выпустил, сегодня.
     *
     * Без `*` — не выше 90: с одним roles:write программа не поднимает людей до
     * суперадмина (v5.4), и заведённая ей роль уровня 99 этот запрет больше не
     * обходит. Выпустивший разжалован или удалён — токен ничего не выдаёт.
     * Токен без автора заведён в обход админки (консоль сервера) — это рука
     * владельца установки.
     */
    public static function tokenLevel(array $token, bool $all): int
    {
        $by = (int)($token['created_by'] ?? 0);
        $level = $by > 0 ? self::levelIn($by, Scope::system()) : self::OWNER;
        return $all ? $level : min($level, 90);
    }

    /**
     * Слова портала для claim `roles` (v5.9): своё слово для итоговой ступени.
     *
     * Словарь портала — его собственные роли, каждая стоит на ступени
     * (access_level, не выше 70). Человек получает слово своей ступени, а нет
     * такого — ближайшее снизу; плюс те слова, что ему выданы прямо. Так слово
     * и число в токене всегда согласны: до 5.9 слово шло через карту «роль SSO →
     * имя у портала», число — через максимум уровней, и админ организации
     * приезжал на её портал с числом 80, но без слова админа, пока карту не
     * заводили руками.
     *
     * Прямо выданное слово на той же ступени или выше выведенного вытесняет
     * выведенное: продавец (20) остаётся продавцом, а не получает в довесок
     * «покупателя» той же ступени. Равные ступени — первое заведённое.
     *
     * @param array<string,int> $vocab   слово → ступень, в порядке заведения
     * @param list<string>      $granted слова, выданные человеку прямо
     * @return list<string>
     */
    public static function words(array $vocab, int $level, array $granted): array
    {
        $out = [];
        $top = -1;
        foreach ($granted as $w) {
            if (!isset($vocab[$w])) continue;
            $out[] = $w;
            $top = max($top, $vocab[$w]);
        }
        $best = null;
        foreach ($vocab as $w => $l) {
            if ($l <= $level && ($best === null || $l > $vocab[$best])) $best = (string)$w;
        }
        if ($best !== null && $vocab[$best] > $top) $out[] = $best;
        return array_values(array_unique($out));
    }
}
