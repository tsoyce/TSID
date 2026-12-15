<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 035: выдачи на организацию → строки состава (v5.23).
 *
 * Порталам ничего не сообщаем: роли у людей те же, меняется только то, что
 * они теперь видны в составе и в claim orgs. Идемпотентен.
 */

use App\Core\DB;

return static function (): void {
    if (!DB::tableExists('org_members') || !DB::columnExists('user_roles', 'scope_type')) return;
    $rows = DB::all('SELECT ur.scope_id AS org_id, ur.user_id, MIN(ur.created_at) AS created_at
          FROM {user_roles} ur
          JOIN {orgs} o ON o.id = ur.scope_id
          JOIN {users} u ON u.id = ur.user_id
         WHERE ur.scope_type = ?
           AND NOT EXISTS (SELECT 1 FROM {org_members} m WHERE m.org_id = ur.scope_id AND m.user_id = ur.user_id)
         GROUP BY ur.scope_id, ur.user_id', ['org']);
    foreach ($rows as $r) {
        DB::insert('org_members', ['org_id' => (int)$r['org_id'], 'user_id' => (int)$r['user_id'],
            'role' => 'member', 'added_by' => null, 'created_at' => (string)$r['created_at']]);
    }
};
