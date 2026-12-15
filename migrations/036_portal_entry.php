<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 036: выдачи на портал → доступ в него (v5.24).
 *
 * Порталам не сообщаем: человек с ролью портала там уже числился, теперь ему
 * просто не откажут на входе. Идемпотентен.
 */

use App\Core\DB;

return static function (): void {
    if (!DB::tableExists('user_client_access') || !DB::columnExists('user_roles', 'scope_type')) return;
    $rows = DB::all('SELECT ur.scope_id AS client_id, ur.user_id, MIN(ur.created_at) AS created_at
          FROM {user_roles} ur
          JOIN {clients} c ON c.id = ur.scope_id
          JOIN {users} u ON u.id = ur.user_id
         WHERE ur.scope_type = ?
         GROUP BY ur.scope_id, ur.user_id', ['client']);
    foreach ($rows as $r) {
        $st = DB::val('SELECT status FROM {user_client_access} WHERE user_id = ? AND client_id = ?',
            [(int)$r['user_id'], (int)$r['client_id']]);
        if ($st === 'active' || $st === 'blocked') continue;
        if ($st === 'pending') {
            DB::update('user_client_access', ['status' => 'active'], 'user_id = ? AND client_id = ?',
                [(int)$r['user_id'], (int)$r['client_id']]);
            continue;
        }
        DB::insert('user_client_access', ['user_id' => (int)$r['user_id'], 'client_id' => (int)$r['client_id'],
            'status' => 'active', 'granted_by' => null, 'created_at' => (string)$r['created_at']]);
    }
};
