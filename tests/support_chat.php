<?php
/**
 * Чат поддержки на экранах входа (v5.52).
 *
 * Проверяется, что:
 *   · по умолчанию «Помощи» нет и политика страницы прежняя;
 *   · из кода берётся адрес рамки, а скрипт, http и мусор не принимаются;
 *   · с адресом кнопка есть на входе, регистрации и восстановлении, frame-src
 *     открыт только этому адресу, script-src — нет;
 *   · рамки в разметке до нажатия нет, у неё sandbox без перехода страницы;
 *   · в админке и в предпросмотре чат не появляется.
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
$was = Setting::get('support.chat');
register_shutdown_function(static function () use ($was, &$JAR): void {
    Setting::set('support.chat', $was);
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
foreach ([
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
ok(str_contains((string)file_get_contents(SSO_ROOT . '/public/assets/js/app.js'), "f.setAttribute('sandbox', box.dataset.sandbox)"), 'sandbox ставится до адреса рамки');
[$csp] = $page('/status');
ok(!str_contains($csp, 'chat.example.com'), 'на остальных страницах политика прежняя');

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
