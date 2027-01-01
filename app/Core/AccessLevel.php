<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Role;

/**
 * Уровень доступа — сводка для СЕРВИСОВ (v4.3). Разбор — ACCESS_MODEL.md.
 *
 * Одно число 0–99, по которому портал ветвится, не изучая словарь наших ролей.
 * Считается по ролям человека; направление одно — роли → уровень, обратного
 * пересчёта нет и не будет, иначе появится второй источник правды.
 *
 * Внутри SSO уровень прав не даёт: здесь решают права (App\Core\Permission).
 * Иначе в одной системе оказалось бы два механизма авторизации, и однажды они
 * ответили бы по-разному на один и тот же вопрос.
 */
final class AccessLevel
{
    /**
     * Ступени: порог → машинное имя, которое уезжает порталу (access_tier).
     * Промежутки оставлены намеренно — новая ступень между 20 и 50 не сломает
     * уже написанные на той стороне сравнения `>= 50`.
     *
     * Подписей здесь больше нет (v5.56): шестнадцать названий шкалы спорили с
     * девятью названиями лестницы, и одна ступень звалась «Администратор
     * сервиса» в списке и «Админ портала» в карточке. Название одно, в Ladder.
     */
    public const TIERS = [
        0 => ['blocked'],
        1 => ['archived'],
        10 => ['guest'],
        20 => ['user'],
        25 => ['trusted'],
        50 => ['observer'],
        55 => ['moderator'],
        60 => ['editor'],
        65 => ['publisher'],
        70 => ['service_admin'],
        75 => ['people_admin'],
        80 => ['org_admin'],
        90 => ['sso_admin'],
        91 => ['superadmin'],
        98 => ['superadmin_limited'],
        99 => ['owner'],
    ];

    /**
     * Уровень пользователя во всей установке — наибольший из имеющихся.
     *
     * Статус старше роли: заблокированный получает 0, какие бы роли ему ни
     * оставили. Владелец получает 99 не из роли, а из владения инсталляцией —
     * роль тут ни при чём.
     *
     * ЭТО НЕ ТО, ЧТО ЕДЕТ В ТОКЕН. Порталу нужен уровень человека У НЕГО, и
     * для этого есть forClient(). Здесь — «кто этот человек в системе»: такой
     * ответ уместен в админке и на удостоверении, но не в чужом сервисе.
     */
    public static function of(array $user): int
    {
        return self::forClient($user, null);
    }

    /**
     * Уровень пользователя в конкретном портале.
     *
     * Считается по ролям, которые к этому порталу относятся: глобальные (они
     * действуют везде) плюс роли самого портала. Роли ЧУЖИХ порталов не
     * учитываются — и это весь смысл метода.
     *
     * До v4.22.1 уровень считался один на всю установку, и человек, которого
     * сделали админом одного сервиса, приезжал администратором во все
     * остальные: список ролей в токене фильтровался по порталу, а число —
     * нет. Портал, читающий `access_level >= 70` (как учит его наша же
     * integration.md), открывал ему админку.
     *
     * @param int|null $clientDbId null — «во всей установке», для админки
     */
    public static function forClient(array $user, ?int $clientDbId): int
    {
        $id = (int)($user['id'] ?? 0);
        if ($id === 0) return 0;
        $status = (string)($user['status'] ?? '');
        if ($status === 'blocked') return 0;
        if ($status === 'deleted') return 1;

        /* Пол — уровень базовой роли `user`: живой человек не бывает нулём.
           Ноль на нашей шкале означает «заблокирован», и отдавать его тому,
           у кого просто нет ролей в этом портале, значит сказать порталу
           неправду — тем более что в claim `roles` мы `user` дописываем
           всегда. Оба утверждения обязаны сходиться. */
        $level = max(Role::levelOfUser($id, $clientDbId), Role::baseLevel());
        if (Owner::id() === $id) $level = max($level, 99);
        return max(0, min(99, $level));
    }

    /** Машинное имя ступени: ближайшая снизу. */
    public static function tier(int $level): string
    {
        return self::tierRow($level)[0];
    }

    /** Подпись ступени для интерфейса. */
    public static function title(int $level): string
    {
        return match (true) {
            $level <= 0 => t('Заблокирован'),
            $level < 10 => t('Архивный'),
            default => Ladder::title($level),
        };
    }

    /**
     * Кем человек себя видит: название его роли (v5.56).
     *
     * На ступени 50 стоят три разные работы, и числа мало: на удостоверении
     * поддержки было бы «Тестер, аудитор, поддержка».
     */
    public static function titleOf(array $user): string
    {
        $level = self::of($user);
        if (Ladder::step($level) === 'viewer') {
            foreach (Role::ofUser((int)$user['id']) as $r) {
                if ($r['client_id'] === null && (int)$r['access_level'] === $level) return t((string)$r['name']);
            }
        }
        return self::title($level);
    }

    /** @return array{0: string} */
    private static function tierRow(int $level): array
    {
        $best = self::TIERS[0];
        foreach (self::TIERS as $threshold => $row) {
            if ($level >= $threshold) $best = $row;
        }
        return $best;
    }
}
