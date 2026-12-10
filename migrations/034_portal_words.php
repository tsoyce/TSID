<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 034: карта ролей → слова портала (v5.9).
 *
 * Строка карты «admin → boss» значила «у кого admin, тот на портале boss».
 * Теперь это роль портала «boss» на ступени admin (90), срезанной до потолка
 * портала, 70: портал получает слово для итоговой ступени человека, так что
 * админ SSO по-прежнему приезжает «boss». Два имени SSO на одно слово —
 * берём меньшую ступень: лишнего слово не даёт. Роль с таким именем у портала
 * уже есть — её ступень не трогаем, её ставил человек.
 *
 * Роль заводится прямой вставкой, а не Role::create: тот знакомым слагам
 * («admin») раздаёт права SSO, а слово портала прав SSO не несёт никогда.
 * Идемпотентен: после первого прогона карта пуста.
 */

use App\Core\DB;

return static function (): void {
    if (!DB::tableExists('client_role_map') || !DB::columnExists('roles', 'access_level')) return;
    DB::tx(static function (): void {
        $rows = DB::all('SELECT m.client_id, m.external_name, r.access_level
                           FROM {client_role_map} m JOIN {roles} r ON r.id = m.role_id
                          ORDER BY m.client_id, r.access_level');
        $want = [];
        foreach ($rows as $row) {
            $cid = (int)$row['client_id'];
            $word = mb_substr(trim((string)$row['external_name']), 0, 50);
            if ($word === '') continue;
            $level = min((int)$row['access_level'], \App\Core\Ladder::CEILING[\App\Core\Scope::CLIENT]);
            $want[$cid][$word] = min($want[$cid][$word] ?? $level, $level);
        }
        foreach ($want as $cid => $words) {
            foreach ($words as $word => $level) {
                if (DB::row('SELECT id FROM {roles} WHERE client_id = ? AND slug = ?', [$cid, (string)$word])) continue;
                DB::insert('roles', ['client_id' => $cid, 'slug' => (string)$word, 'name' => (string)$word,
                    'description' => 'Из карты ролей (5.9).', 'is_system' => 0,
                    'access_level' => $level, 'created_at' => now()]);
            }
        }
        DB::run('DELETE FROM {client_role_map}');
    });
};
