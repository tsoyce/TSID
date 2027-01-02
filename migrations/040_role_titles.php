<?php

declare(strict_types=1);

/**
 * PHP-шаг миграции 040: роль тестера зовётся тестером (v5.56.2).
 *
 * Портал уже прислал новое название, а заведённая роль держала прежнее,
 * «Администратор (только чтение)». Дальше за этим следит сам приём ролей
 * (PortalManifest::storeRoles), но он сравнивает с прошлым присланным, а оно
 * сменилось раньше. Переименованное руками не трогается.
 */

use App\Core\DB;

return static function (): void {
    DB::run("UPDATE {roles} SET name = ? WHERE slug = 'admin_tester' AND client_id IS NOT NULL AND name = ?",
        ['Тестер', 'Администратор (только чтение)']);
};
