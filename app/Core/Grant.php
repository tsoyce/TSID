<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Client;
use App\Models\Org;
use App\Models\Role;

/**
 * Выдача роли: человек + ступень + где (v5.22).
 *
 * Последний шаг документа «Роли SSO». До 5.22 выдать роль можно было из трёх
 * мест, и каждое знало только свою область: карточка человека — систему,
 * раздел портала — портал, раздел организации — организацию. Чтобы сделать
 * человека редактором портала, надо было уйти из его карточки в портал и
 * искать его там в списке; подсказка под формой так и говорила: «роль в
 * организации выдают в её разделе».
 *
 * Теперь вопрос задаётся одной формой в карточке человека: «где» — система,
 * организация или портал из тех, где выдающий распоряжается, и «что» — роли,
 * которые здесь уместны и ему по чину. Разделы портала и организации
 * спрашивают то же самое — проверки стоят в одном месте:
 *
 *   mayManage(где)   — есть ли у него вообще выдача в этом месте;
 *   refusal(роль, где) — уместна ли роль здесь (RoleOffer) и по чину ли она
 *                       (Ladder::mayGrant);
 *   give(кому, роль, где) — выдача; на организацию — с членством, как в её
 *                       разделе: роль без членства не видна ни в составе, ни
 *                       в claim orgs.
 */
final class Grant
{
    /**
     * Распоряжается ли текущий человек ролями в этой области.
     *
     * Одно право на все три места — users.write: выдать роль значит изменить
     * человека, а не справочник ролей. До 5.22 у каждого места было своё:
     * карточка просила users.write, раздел портала — roles.write (его нет даже
     * у админа SSO, и выдавал там один суперадмин), раздел организации рисовал
     * выдачу по roles.write, а принимал по orgs.write. Глобальный админ —
     * везде; владелец организации или админ портала — только в своих и только
     * с правом в их области. На ком и до какой ступени — решает лестница.
     */
    public static function mayManage(Scope $scope): bool
    {
        if (!Auth::check()) return false;
        if (Auth::isAdmin()) return Auth::can('users.write');
        return match ($scope->type) {
            Scope::ORG => in_array((int)$scope->id, Auth::orgAdminIds(), true)
                && Auth::can('users.write', $scope),
            Scope::CLIENT => in_array((int)$scope->id, Auth::clientAdminIds(), true)
                && Auth::can('users.write', $scope),
            default => false,
        };
    }

    /** Почему текущий человек не может выдать роль здесь — или null. */
    public static function refusal(array $role, Scope $scope): ?string
    {
        if (!self::mayManage($scope)) return t('Здесь вы роли не выдаёте.');
        if (($role['slug'] ?? '') === 'superadmin' && !Auth::isSuperadmin()) {
            return t('Суперадмина выдаёт только суперадмин.');
        }
        /* Список рисуется в разметке, а приходит POST: роль чужого портала или
           системная роль на портал ушла бы в выдачу подменой поля. */
        if (!RoleOffer::allows($scope, (int)$role['id'])) {
            return t('Эта роль здесь не действует.');
        }
        return Ladder::mayGrant((int)Auth::id(), $role, $scope);
    }

    /**
     * Выдать. Проверку (refusal) делает вызывающий — до этого.
     *
     * @return bool человек при этом вошёл в состав организации
     */
    public static function give(int $userId, array $role, Scope $scope): bool
    {
        $joined = false;
        if ($scope->is(Scope::ORG)
            && !DB::val('SELECT 1 FROM {org_members} WHERE org_id = ? AND user_id = ?', [(int)$scope->id, $userId])) {
            Org::addMember((int)$scope->id, $userId, 'member', (int)Auth::id());
            $joined = true;
        }
        Role::assignScoped($userId, (int)$role['id'], $scope, (int)Auth::id());
        AccessResolver::forget();
        Audit::log('admin.role.assign', ['on' => $userId,
            'client' => $scope->is(Scope::CLIENT) ? (int)$scope->id : null,
            'meta' => ['role' => $role['slug'], 'scope' => $scope->key(), 'joined' => $joined]]);
        return $joined;
    }

    /**
     * Где текущий человек может что-то выдать — и что именно.
     *
     * Место без единой роли к выдаче в список не попадает: пустой второй список
     * читается как поломка. Порядок — от широкого к узкому, как в лестнице.
     *
     * @return list<array{key:string, group:string, label:string, roles:list<array<string,mixed>>}>
     */
    public static function places(): array
    {
        $out = [];
        $add = static function (Scope $s, string $group, string $label) use (&$out): void {
            if (!self::mayManage($s)) return;
            $roles = RoleOffer::grantable($s);
            if ($roles === []) return;
            $out[] = ['key' => $s->key(), 'group' => $group, 'label' => $label, 'roles' => $roles];
        };

        $admin = Auth::isAdmin();
        $add(Scope::system(), t('Система'), t('Вся система'));

        $orgIds = $admin ? null : Auth::orgAdminIds();
        foreach (Org::all() as $o) {
            if ($orgIds !== null && !in_array((int)$o['id'], $orgIds, true)) continue;
            $add(Scope::org((int)$o['id']), t('Организации'), (string)$o['name']);
        }

        $clientIds = $admin ? null : Auth::clientAdminIds();
        foreach (Client::all() as $c) {
            if ($clientIds !== null && !in_array((int)$c['id'], $clientIds, true)) continue;
            $add(Scope::client((int)$c['id']), t('Порталы'), (string)$c['name']);
        }
        return $out;
    }
}
