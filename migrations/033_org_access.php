<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 033: доступ организации к порталу → личные доступы (v5.8).
 *
 * Каждый участник включённой организации получает личный доступ к порталу,
 * если его ещё нет, и роль из строки — в области этого портала, если она там
 * уместна и не выше потолка этажа (70). Так входили и раньше, только теперь
 * одной дорогой. Свои порталы организации не переводятся: их участники входят
 * сами (Org::ownerMembership). Строки выключенной организации доступа не
 * давали — их просто убираем.
 *
 * Порталам ничего не сообщаем: для них ничего не меняется, человек как входил,
 * так и входит. Идемпотентен: после первого прогона таблица пуста.
 */

use App\Core\DB;
use App\Core\Scope;

return static function (): void {
    if (!DB::tableExists('org_client_access') || !DB::tableExists('org_members')) return;
    DB::tx(static function (): void {
        $scoped = DB::columnExists('user_roles', 'scope_type');
        $owned = DB::columnExists('clients', 'org_id');
        $rows = DB::all('SELECT a.org_id, a.client_id, a.role_id, a.granted_by'
            . ($owned ? ', c.org_id AS owner_id' : ', NULL AS owner_id') . '
              FROM {org_client_access} a
              JOIN {orgs} o ON o.id = a.org_id AND o.is_active = 1
              JOIN {clients} c ON c.id = a.client_id');
        foreach ($rows as $row) {
            $orgId = (int)$row['org_id'];
            $clientId = (int)$row['client_id'];
            $own = $row['owner_id'] !== null && (int)$row['owner_id'] === $orgId;
            $role = $row['role_id'] !== null ? \App\Models\Role::find((int)$row['role_id']) : null;
            $roleOk = $scoped && $role !== null
                && \App\Core\RoleOffer::allows(Scope::client($clientId), (int)$role['id'])
                && (int)$role['access_level'] <= \App\Core\Ladder::CEILING[Scope::CLIENT];
            $by = $row['granted_by'] !== null ? (int)$row['granted_by'] : null;
            foreach (DB::all('SELECT user_id FROM {org_members} WHERE org_id = ?', [$orgId]) as $m) {
                $uid = (int)$m['user_id'];
                if (!$own && !DB::row('SELECT 1 AS x FROM {user_client_access} WHERE user_id = ? AND client_id = ?',
                        [$uid, $clientId])) {
                    DB::insert('user_client_access', ['user_id' => $uid, 'client_id' => $clientId,
                        'status' => 'active', 'granted_by' => $by, 'created_at' => now()]);
                }
                if ($roleOk) \App\Models\Role::assignScoped($uid, (int)$role['id'], Scope::client($clientId), $by);
            }
        }
        DB::run('DELETE FROM {org_client_access}');
    });
};
