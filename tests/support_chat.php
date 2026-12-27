<?php
/**
 * Чат поддержки на экранах входа (v5.52) и в кабинете (v5.53).
 *
 * Проверяется, что:
 *   · по умолчанию «Помощи» нет и политика страницы прежняя;
 *   · из кода берётся адрес рамки, а скрипт, http и мусор не принимаются;
 *   · с адресом кнопка есть на входе, регистрации и восстановлении, frame-src
 *     открыт только этому адресу, script-src — нет;
 *   · рамки в разметке до нажатия нет, у неё sandbox без перехода страницы;
 *   · в админке и в предпросмотре чат не появляется;
 *   · из кода с кнопкой берётся адрес, сам скрипт на страницу не попадает (v5.53);
 *   · вошедшего называет подписанный билет: только подтверждённая почта, гостю
 *     и чату без секрета билета нет, секрет на страницу не попадает (v5.53).
 *
 * Проверка повторяемая: настройку возвращает.
 * Запуск: php tests/support_chat.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\Setting;
use App\Core\SupportChat;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$JAR = sys_get_temp_dir() . '/support-chat-' . bin2hex(random_bytes(3)) . '.txt';
$was = [];
foreach (['support.chat', 'support.secret', 'support.cabinet'] as $k) $was[$k] = Setting::get($k);
register_shutdown_function(static function () use ($was, &$JAR): void {
    foreach ($was as $k => $v) $v === null ? Setting::delete($k) : Setting::set($k, $v);
    @unlink($JAR);
});
$set = static function (string $v): void {
    Setting::set('support.chat', $v);
    Setting::flush();
};
/** @return array{0:string,1:string} политика и тело */
$page = static function (string $path): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $body = (string)file_get_contents(SSO . $path, false, $ctx);
    $csp = '';
    foreach ($http_response_header ?? [] as $h) {
        if (stripos($h, 'Content-Security-Policy:') === 0) $csp = trim(substr($h, 24));
    }
    return [$csp, $body];
};
$directive = static fn(string $csp, string $name): string => preg_match('~(?:^|;\s*)' . $name . ' ([^;]*)~', $csp, $m) ? trim($m[1]) : '';
$url = 'https://chat.example.com/c/0123456789abcdef01?frame=1';

echo "\n── Что принимает поле ──\n";
ok(SupportChat::parse($url) === $url, 'адрес окна');
ok(SupportChat::parse('<iframe src="https://chat.example.com/c/01?frame=1&amp;theme=dark" title="Чат"></iframe>') === 'https://chat.example.com/c/01?frame=1&theme=dark', 'код рамки: берётся адрес');
$button = '<script src="https://chat.example.com/public/modules/sitechat/chat.js" data-chat="0123456789abcdef01" data-color="#3b6cff" defer></script>';
ok(SupportChat::parse($button) === 'https://chat.example.com/c/0123456789abcdef01', 'код с кнопкой: берутся сайт и ключ');
ok(SupportChat::parse('<div id="chat"></div>' . "\n" . str_replace('public/', 'app/public/', $button)) === 'https://chat.example.com/app/c/0123456789abcdef01', 'код для места в странице, чат в папке');
foreach ([
    'два скрипта' => $button . '<script>1</script>',
    'код с кнопкой, http' => str_replace('https', 'http', $button),
    'скрипт' => '<script src="https://chat.example.com/chat.js" data-chat="01" defer></script>',
    'скрипт рядом с рамкой' => '<iframe src="' . $url . '"></iframe><script>1</script>',
    'http' => 'http://chat.example.com/c/01',
    'javascript:' => 'javascript:alert(1)',
    'без пути' => 'https://chat.example.com',
    'разрыв политики' => "https://chat.example.com/c/01; script-src *",
    'имя в адресе' => 'https://sso.example.com@chat.example.com/c/01',
    'пусто' => '',
] as $what => $raw) {
    ok(SupportChat::parse($raw) === null, 'не принимается: ' . $what);
}

echo "\n── Выключено ──\n";
$set('');
[$csp0, $body0] = $page('/login');
ok($body0 !== '' && !str_contains($body0, 'data-support'), '«Помощи» нет');

echo "\n── Включено ──\n";
$set($url);
foreach (['/login', '/register', '/recover'] as $path) {
    [$csp, $body] = $page($path);
    ok(str_contains($body, 'data-support-open') && str_contains($body, 'data-src="' . htmlspecialchars($url) . '"'), $path . ': кнопка и адрес');
    ok($directive($csp, 'frame-src') === trim($directive($csp0, 'frame-src') . ' https://chat.example.com'), $path . ': frame-src открыт только чату');
    ok(!str_contains($directive($csp, 'script-src'), 'chat.example.com'), $path . ': скриптам чата дороги нет');
    ok(!preg_match('~<iframe[^>]*chat\.example~', $body), $path . ': до нажатия рамки нет');
}
ok(!str_contains(SupportChat::SANDBOX, 'top-navigation'), 'рамка не уводит страницу входа');
$js = (string)file_get_contents(SSO_ROOT . '/public/assets/js/app.js');
$lock = strpos($js, "frame.setAttribute('sandbox', box.dataset.sandbox)");
ok($lock !== false && $lock < strpos($js, 'frame.src = src.href'), 'sandbox ставится до адреса рамки');

echo "\n── Кабинет и билет ──\n";
$live = 'https://chat.example.com/c/0123456789abcdef01';
$secret = 'support-secret-0123456789abcdef';
$set($live);
Setting::set('support.secret', $secret);
Setting::set('support.cabinet', '1');
$guest = $page('/support/ticket');
ok(json_decode($guest[1], true) === ['ticket' => ''], 'гостю — пустой билет');
\App\Core\DB::run('UPDATE {users} SET totp_secret = NULL, totp_enabled_at = NULL WHERE email = ?', ['admin@test.local']);
\App\Core\DB::run('DELETE FROM {rate_limits}');
[, $lp] = http('GET', SSO . '/login');
http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => 'admin@test.local', 'password' => 'correct-horse-battery']);
$policy = static function (string $path): string {
    file_get_contents(SSO . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $all = array_values(array_filter($http_response_header ?? [], static fn(string $h): bool => stripos($h, 'Permissions-Policy:') === 0));
    return count($all) === 1 ? trim(substr($all[0], 19)) : 'заголовков: ' . count($all);
};
$mine = static fn(string $path): string => http('GET', SSO . $path)[1];
$cabinet = $mine('/profile');
ok(str_contains($cabinet, 'class="isle"') && str_contains($cabinet, 'data-support-open') && str_contains($cabinet, 'data-live="1"'), 'кнопка в кабинете, окно понимает сообщения');
ok(!str_contains($cabinet, $secret) && !str_contains($cabinet, 'chat.js'), 'на странице нет ни секрета, ни скрипта чата');
ok(str_contains($policy('/login'), 'microphone=(self "https://chat.example.com")'), 'окну чата открыты камера и микрофон (v5.55)');
ok(strpos($js, 'if (live) frame.allow =') < strpos($js, 'frame.src = src.href') && str_contains($js, 'if (live) frame.allow ='), 'рамке право дано до адреса (v5.55)');
$set('https://chat.example.com/other/window');
ok(str_contains($policy('/login'), 'microphone=()'), 'обычной рамке чужого чата нет (v5.55)');
$set('');
ok(str_contains($policy('/login'), 'microphone=()'), 'без чата никому (v5.55)');
$set($live);
$me = \App\Core\DB::row('SELECT * FROM {users} WHERE email = ?', ['admin@test.local']);
$ticket = (string)(json_decode($mine('/support/ticket'), true)['ticket'] ?? '');
[$h, $p, $sig] = explode('.', $ticket) + ['', '', ''];
$claims = json_decode((string)\App\Core\Crypto::b64urlDecode($p), true) ?: [];
ok($sig !== '' && hash_equals(\App\Core\Crypto::b64url(hash_hmac('sha256', "$h.$p", $secret, true)), $sig), 'билет подписан секретом чата');
ok(($claims['aud'] ?? '') === '0123456789abcdef01' && ($claims['sub'] ?? '') === $me['public_id'] && $claims['exp'] <= time() + 300, 'кому, кто и на сколько');
ok(!isset(json_decode((string)\App\Core\Crypto::b64urlDecode(explode('.', SupportChat::ticket(['email_verified_at' => null, 'phone_verified_at' => null] + $me))[1]), true)['email']), 'неподтверждённая почта не называется');
Setting::delete('support.secret');
ok(json_decode($mine('/support/ticket'), true) === ['ticket' => ''], 'без секрета билета нет');
Setting::set('support.cabinet', '0');
$off = $mine('/profile');
ok(str_contains($off, 'class="isle"') && !str_contains($off, 'data-support'), 'в кабинете выключается');
$set($url);
ok(SupportChat::key() === '0123456789abcdef01', 'рамка того же чата узнаётся по ключу');
$set('https://other.example/widget');
ok(SupportChat::key() === '' && SupportChat::ticket($me) === '', 'чужому чату без ключа билета нет');

$set($url);
[$csp] = $page('/status');
ok(!str_contains($csp, 'chat.example.com'), 'на остальных страницах политика прежняя');

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
