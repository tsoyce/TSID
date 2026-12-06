<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 032: уровни ролей — по лестнице (v5.7).
 *
 * Встроенные роли меняются, только если уровень у них прежний, умолчательный:
 * поднятое или опущенное руками остаётся решением владельца. Роли порталов
 * выше потолка этажа (70) опускаются всегда: выше потолка выдать нельзя, а
 * уже выданное возило бы порталу число больше, чем ему положено.
 *
 * Идемпотентен: повторный запуск ничего не находит.
 */

return static function (): void {
    if (!\App\Core\DB::columnExists('roles', 'access_level')) return;
    foreach (['admin' => [70, 90], 'auditor' => [90, 50]] as $slug => [$was, $now]) {
        \App\Core\DB::run('UPDATE {roles} SET access_level = ? WHERE slug = ? AND client_id IS NULL AND access_level = ?',
            [$now, $slug, $was]);
    }
    \App\Core\DB::run('UPDATE {roles} SET access_level = ? WHERE client_id IS NOT NULL AND access_level > ?',
        [\App\Core\Ladder::CEILING[\App\Core\Scope::CLIENT], \App\Core\Ladder::CEILING[\App\Core\Scope::CLIENT]]);
};
