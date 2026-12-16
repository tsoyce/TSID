<?php
/**
 * Мост со сторожем сервера (v5.27).
 *
 * SSO видит свои двери, сторож — весь сервер. Здесь поддельный сторож
 * (tests/aegis_fake.php) на :8712 записывает, что ему прислали, и отвечает
 * так, как велит проверка. Проверяется, что:
 *   · по умолчанию мост выключен и к сторожу не ходит никто;
 *   · короткий токен или кривой адрес мост не включают;
 *   · неудачный вход и бот на регистрации уходят событием — с токеном, адресом
 *     и хешем логина, а самого логина в теле нет;
 *   · «подозрительно» включает капчу при выключенной капче, «бан» — капчу или
 *     мягкий отказ по выбору владельца, отказ — в аудите;
 *   · сторож молчит — вход не ждёт дольше 150 мс и пускает по своим правилам;
 *   · закрытый у нас адрес уходит сторожу событием blocked;
 *   · токен в форму настроек не возвращается.
 *
 * Запуск: php tests/aegis_bridge.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\Aegis;
use App\Core\DB;
use App\Core\IpBlock;
use App\Core\Setting;

const SSO = 'http://localhost:8710';
const FAKE_PORT = 8712;
const TOKEN = 'test-token-0123456789abcdef-XYZ';
$passed = 0;
$failed = 0;
$JAR = sys_get_temp_dir() . '/aegis-bridge.txt';
@unlink($JAR);
$tmp = SSO_ROOT . '/tests/tmp';
@mkdir($tmp, 0777, true);
$log = $tmp . '/aegis-fake.log';
$modeFile = $tmp . '/aegis-mode.json';
@unlink($log);
file_put_contents($modeFile, '{}');

$keys = ['aegis.enabled', 'aegis.url', 'aegis.secret', 'aegis.on_deny', 'captcha.enabled',
         'policy.signup_open', 'policy.refuse_outdated', 'policy.welcome_screen'];
$was = [];
foreach ($keys as $k) $was[$k] = Setting::get($k);

$fake = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . FAKE_PORT, SSO_ROOT . '/tests/aegis_fake.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/aegis-fake-server.log', 'a'], 2 => ['file', $tmp . '/aegis-fake-server.log', 'a']], $pipes);
$blocked = [];
register_shutdown_function(static function () use ($was, $fake, &$blocked, &$jars): void {
    foreach ($jars as $j) @unlink($j);
    foreach ($was as $k => $v) Setting::set($k, $v);
    Setting::flush();
    /* Закрытый ::1 после провала уронил бы всю батарею дальше. */
    foreach ($blocked as $r) DB::run('DELETE FROM {ip_blocks} WHERE rule = ?', [$r]);
    if (is_resource($fake)) { proc_terminate($fake); proc_close($fake); }
});
for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', FAKE_PORT, $en, $es, 0.2); $i++) usleep(100_000);

$set = static function (array $kv): void {
    foreach ($kv as $k => $v) Setting::set($k, $v);
    Setting::flush();
};
$mode = static fn(array $m) => file_put_contents($modeFile, json_encode($m));
/** @return list<array{path:string, auth:string, body:mixed}> */
$sent = static function () use ($log): array {
    usleep(150_000); // событие уходит после ответа
    $out = [];
    foreach (@file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) $out[] = json_decode((string)$l, true);
    return $out;
};
$clear = static fn() => @unlink($log);
/* Своя банка на каждый случай и на каждый прогон: мнение сторожа держится в
   сессии 30 секунд, и банка прошлого прогона принесла бы прошлое мнение. */
$stamp = bin2hex(random_bytes(3));
$jars = [];
$jar = static function (string $n) use ($stamp, &$jars): string {
    return $jars[] = sys_get_temp_dir() . '/aegis-bridge-' . $stamp . '-' . $n . '.txt';
};
$login = static function (string $identity, string $password, string $jarFile, array $extra = []): array {
    [, $lp] = http('GET', SSO . '/login', [], [], $jarFile);
    return http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => $identity, 'password' => $password] + $extra, [], $jarFile);
};
DB::run('DELETE FROM {rate_limits}');

echo "── По умолчанию выключено ──\n";
$set(['aegis.enabled' => '0', 'aegis.url' => 'http://127.0.0.1:' . FAKE_PORT, 'aegis.secret' => TOKEN,
      'captcha.enabled' => '0', 'policy.signup_open' => '1', 'policy.refuse_outdated' => '1', 'policy.welcome_screen' => '0']);
$clear();
$login('nobody-aegis@test.local', 'wrong-password-1', $jar('off'));
$offReqs = $sent();
ok($offReqs === [], 'мост выключен — к сторожу ни одного запроса', json_encode($offReqs));
ok(!Aegis::enabled() && Aegis::advice() === 'allow', 'выключенный мост советует «пускать»');

echo "\n── Адрес и токен ──\n";
ok(!Aegis::tokenOk('short-token') && !Aegis::tokenOk(str_repeat('a', 23)) && Aegis::tokenOk(str_repeat('a', 24)),
    'токен — от 24 символов');
ok(!Aegis::tokenOk(str_repeat('a', 20) . ' bbbb'), 'токен с пробелом не годится: он уходит в заголовок');
ok(Aegis::validUrl('http://127.0.0.1:8790') && !Aegis::validUrl('ftp://x') && !Aegis::validUrl('http://a b')
    && !Aegis::validUrl("http://a\r\nX: y"), 'адрес — только http(s) без пробелов');
$set(['aegis.enabled' => '1', 'aegis.secret' => 'short-token']);
ok(!Aegis::enabled(), 'короткий токен мост не включает');
$set(['aegis.secret' => TOKEN, 'aegis.url' => '']);
ok(Aegis::url() === Aegis::DEFAULT_URL, 'пустой адрес — петля по умолчанию');
$set(['aegis.url' => 'http://127.0.0.1:' . FAKE_PORT]);
ok(Aegis::enabled(), 'адрес и токен годятся — мост включён');
ok(Aegis::userHash('User@Test.Local') === Aegis::userHash(' user@test.local ') && strlen(Aegis::userHash('x')) === 64
    && Aegis::userHash('x') !== hash('sha256', 'x'), 'хеш логина — без регистра, с солью установки');

echo "\n── События ──\n";
$mode(['advice' => 'allow']);
DB::run('DELETE FROM {rate_limits}');
$clear();
[$st, $body] = $login('nobody-aegis@test.local', 'wrong-password-1', $jar('ev'));
$reqs = $sent();
$checks = array_values(array_filter($reqs, static fn($r) => $r['path'] === '/v1/check'));
$events = array_values(array_filter($reqs, static fn($r) => $r['path'] === '/v1/events'));
ok($checks !== [], 'перед входом сторожа спросили', json_encode($reqs));
ok(($checks[0]['auth'] ?? '') === 'Bearer ' . TOKEN, 'с токеном сайта', (string)($checks[0]['auth'] ?? ''));
ok(count($checks) === 1, 'форма и её отправка — один вопрос: мнение держится в сессии', (string)count($checks));
ok(!str_contains($body, 'name="captcha"'), '«пускать» — капчи нет');
ok(count($events) === 1 && ($events[0]['body']['kind'] ?? '') === 'login_fail', 'неудачный вход ушёл событием login_fail',
    json_encode($events));
ok(($events[0]['body']['user_hash'] ?? '') === Aegis::userHash('nobody-aegis@test.local'), 'с хешем логина');
ok(!str_contains((string)json_encode($reqs), 'nobody-aegis'), 'самого логина сторож не получил');
ok(filter_var($events[0]['body']['ip'] ?? '', FILTER_VALIDATE_IP) !== false, 'с адресом посетителя');

$clear();
$old = 'Mozilla/5.0 (compatible; MSIE 9.0; Windows NT 6.1; Win64; x64; Trident/5.0)';
DB::run("DELETE FROM {rate_limits} WHERE bucket LIKE 'register:%'");
[, $rp] = http('GET', SSO . '/register', [], ['User-Agent: ' . $old], $jar('bot'));
http('POST', SSO . '/register', ['_csrf' => csrfOf($rp), 'email' => 'bot-aegis@test.local'], ['User-Agent: ' . $old], $jar('bot'));
$events = array_values(array_filter($sent(), static fn($r) => $r['path'] === '/v1/events'));
ok(($events[0]['body']['kind'] ?? '') === 'signup_bot', 'бот на регистрации ушёл событием signup_bot', json_encode($events));
ok(!str_contains((string)json_encode($events), 'bot-aegis'), 'почты бота сторож не получил');

echo "\n── Мнение сторожа ──\n";
$mode(['advice' => 'step_up']);
[, $body] = http('GET', SSO . '/login', [], [], $jar('step'));
ok(str_contains($body, 'name="captcha"'), '«подозрительно» — капча при выключенной капче');
ok(str_contains($body, 'подозрительное'), 'и объяснение — от сторожа, а не «после неудачных попыток»');
[, $body] = http('GET', SSO . '/register', [], [], $jar('step-reg'));
ok(str_contains($body, 'name="captcha"'), 'и на регистрации');

$mode(['advice' => 'deny', 'banned' => true]);
$set(['aegis.on_deny' => 'captcha']);
[, $body] = http('GET', SSO . '/login', [], [], $jar('deny-c'));
ok(str_contains($body, 'name="captcha"'), '«бан», выбрана капча — капча');

$set(['aegis.on_deny' => 'refuse']);
DB::run('DELETE FROM {rate_limits}');
$mark = (int)DB::val('SELECT COALESCE(MAX(id), 0) FROM {audit_log}');
[$st, $body] = $login('admin@test.local', 'correct-horse-battery', $jar('deny-r'));
ok($st === 200 && str_contains($body, 'Сейчас войти с этого адреса не получится'), '«бан», выбран отказ — мягкий отказ даже с верным паролем', (string)$st);
ok((int)DB::val("SELECT COUNT(*) FROM {audit_log} WHERE event = 'login.guard' AND id > ?", [$mark]) === 1, 'отказ — в аудите');
$mode(['advice' => 'allow', 'banned' => true]);
[$st, $body] = $login('admin@test.local', 'correct-horse-battery', $jar('deny-b'));
ok(str_contains($body, 'Сейчас войти с этого адреса не получится'), 'бан на сервере сильнее совета «пускать»');
$set(['aegis.on_deny' => 'captcha']);

echo "\n── Сторож молчит ──\n";
$mode(['advice' => 'deny', 'banned' => true, 'sleep_ms' => 1500]);
$t = microtime(true);
[$st, $body] = http('GET', SSO . '/login', [], [], $jar('slow'));
$ms = (int)((microtime(true) - $t) * 1000);
ok($st === 200 && !str_contains($body, 'name="captcha"'), 'нет ответа — вход по своим правилам (fail-open)');
ok($ms < 900, 'ждали не дольше таймаута', "$ms мс");
usleep(1_600_000); // поддельный сервер однопоточный: дать ему досидеть
$mode(['status' => 500, 'advice' => 'deny']);
[, $body] = http('GET', SSO . '/login', [], [], $jar('err'));
ok(!str_contains($body, 'name="captcha"'), 'ошибка сторожа — тоже «пускать»');
$mode(['advice' => 'allow']);

echo "\n── Закрытый адрес ──\n";
$clear();
foreach (['::1', '127.0.0.1'] as $r) { if (IpBlock::add($r, 'проба моста', 1, null) === null) $blocked[] = $r; }
[$st] = http('GET', SSO . '/login', [], [], $jar('blocked'));
foreach ($blocked as $r) DB::run('DELETE FROM {ip_blocks} WHERE rule = ?', [$r]);
$blocked = [];
$events = array_values(array_filter($sent(), static fn($r) => $r['path'] === '/v1/events'));
ok($st === 403 && ($events[0]['body']['kind'] ?? '') === 'blocked', 'закрытый адрес — 403 и событие blocked', $st . ' ' . json_encode($events));

echo "\n── Форма настроек ──\n";
DB::run('DELETE FROM {rate_limits}');
DB::run('UPDATE {users} SET totp_secret = NULL, totp_enabled_at = NULL WHERE email = ?', ['admin@test.local']);
$set(['aegis.enabled' => '0']);
[$st] = $login('admin@test.local', 'correct-horse-battery', $JAR);
[$st, $page] = http('GET', SSO . '/admin/settings/section/signup');
ok($st === 200 && str_contains($page, 'name="aegis_secret"') && str_contains($page, 'name="aegis_on_deny"'), 'карточка сторожа в «Регистрации»', (string)$st);
ok(!str_contains($page, TOKEN), 'токен в форму не возвращается');

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed > 0 ? 1 : 0);
