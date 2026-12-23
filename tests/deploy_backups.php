<?php
/**
 * Старые копии перед выкладкой: остаются новейшие, чужие файлы целы.
 *
 * Функция берётся из самого скрипта выкладки и выполняется на временном
 * каталоге: сервер и настройки для этого не нужны.
 *
 * Запуск: php tests/deploy_backups.php
 */

declare(strict_types=1);

$passed = 0;
$failed = 0;
function ok(bool $cond, string $what): void
{
    global $passed, $failed;
    if ($cond) { echo "  ✓ $what\n"; $passed++; }
    else { echo "  ✗ $what\n"; $failed++; }
}

$script = (string)file_get_contents(__DIR__ . '/../.github/deploy/sso-deploy.sh');
if (!preg_match('/^prune_backups\(\) \{\n.*?^\}$/ms', $script, $m)) {
    echo "  ✗ в скрипте выкладки нет prune_backups\n";
    exit(1);
}
$function = $m[0];

$dir = sys_get_temp_dir() . '/sso-backups-' . bin2hex(random_bytes(4));
mkdir($dir);
$ours = [];
for ($i = 1; $i <= 8; $i++) $ours[] = sprintf('sso-202601%02d-120000.tar.gz', $i);
$foreign = ['sso-other-20250101-120000.tar.gz', 'sso-before-move.tar.gz', 'other-20250101-120000.tar.gz', 'sso-20250101-120000.sql'];
foreach ([...$ours, ...$foreign] as $f) touch("$dir/$f");

$prune = static function (string $keep) use ($function, $dir): void {
    $code = "set -euo pipefail\n$function\nprune_backups " . escapeshellarg($dir) . ' sso ' . escapeshellarg($keep);
    exec('bash -c ' . escapeshellarg($code) . ' 2>&1', $out, $rc);
    ok($rc === 0, "prune_backups с «{$keep}» завершается без ошибки");
};
$left = static fn(array $names): array => array_values(array_filter($names, static fn($f) => is_file("$dir/$f")));

echo "── Копии перед выкладкой ──\n";
foreach (['0', '', 'x'] as $bad) $prune($bad);
ok($left($ours) === $ours, 'негодное число копий ничего не удаляет');
$prune('5');
ok($left($ours) === array_slice($ours, 3), 'остались ровно 5 новейших');
ok($left($foreign) === $foreign, 'чужие файлы рядом целы');
$prune('5');
ok(count($left($ours)) === 5, 'повторный запуск ничего не удаляет');

$check = strpos($script, 'if [ $FAIL -ne 0 ]');
$call = strpos($script, "\nprune_backups \"\$BACKUP_DIR\"");
ok($check !== false && $call !== false && $call > $check, 'удаление идёт после проверки живой установки');

array_map('unlink', glob("$dir/*") ?: []);
rmdir($dir);

printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
