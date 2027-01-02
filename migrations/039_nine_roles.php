<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 039: девять ролей вместо разнобоя (v5.56).
 *
 * 1. Названия встроенных ролей. Меняются, только если стоит прежнее,
 *    умолчательное: переименованное руками остаётся решением владельца.
 * 2. Ступень тестера, аудитора и поддержки у порталов. Портал присылал
 *    «admin_tester», имя было незнакомым и вставало на 20 — вровень с обычным
 *    человеком. Поднимается только умолчательная двадцатка.
 *
 * 3. То же — у имён, которые справочник знает: «admin», «editor», «moderator»
 *    порталов, подключённых до v4.61, так и остались на 20 (v5.56.1).
 *
 * Права ролей не трогаются. Идемпотентен: повторный запуск ничего не находит.
 */

use App\Core\DB;
use App\Core\RoleCatalog;

return static function (): void {
    foreach ([
        'superadmin' => ['Суперадмин', 'Главный администратор'],
        'org_owner' => ['Владелец организации', 'Администратор организации'],
        'org_admin' => ['Администратор организации', 'Администратор порталов организации'],
        'client_admin' => ['Админ портала', 'Администратор портала'],
        'user' => ['Пользователь', 'Участник'],
    ] as $slug => [$was, $now]) {
        DB::run('UPDATE {roles} SET name = ? WHERE slug = ? AND client_id IS NULL AND name = ?', [$now, $slug, $was]);
    }
    if (!DB::columnExists('roles', 'access_level')) return;
    foreach (DB::all('SELECT id, slug FROM {roles} WHERE client_id IS NOT NULL AND access_level = 20') as $r) {
        $level = RoleCatalog::levelForIncoming((string)$r['slug']);
        if ($level > 20) DB::run('UPDATE {roles} SET access_level = ? WHERE id = ?', [$level, (int)$r['id']]);
    }
};
