<?php
/**
 * Находки ревизии 22.12, вторая часть (v5.46): ожидание, лимиты, адреса.
 *
 *   · события порталам уходят за ответом и не держат сессию человека;
 *   · смена логина и правки через API и SCIM доходят до порталов событием;
 *   · опечатка в почте не тратит регистрацию, отказ по лимиту — в форме;
 *   · IPv6 считается сетью /64;
 *   · по адресу портала сервер не ходит во внутреннюю сеть.
 *
 * Зависший портал здесь настоящий: сокет принимает соединение и молчит.
 *
 * Запуск: php tests/review_events.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\Config;
use App\Core\DB;
use App\Core\Outbound;
use App\Core\RateLimiter;
use App\Models\Access;
use App\Models\ApiToken;
use App\Models\Client;
use App\Models\User;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$people = [];
$jars = [];
$cid = 0;
$tokenId = 0;
$jar = static function (string $name) use (&$jars, $stamp): string {
    return $jars[] = sys_get_temp_dir() . "/re-$name-$stamp.txt";
};

/** POST с замером: [код, секунд до заголовков]. */
$timed = static function (string $url, array $post, string $jar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_TIMEOUT => 20]);
    curl_exec($ch);
    $r = [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (float)curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME)];
    curl_close($ch);
    return $r;
};
$updated = static fn(int $after): int => (int)DB::val(
    'SELECT COUNT(*) FROM {client_events} WHERE event = ? AND client_id = ? AND id > ?', ['user.updated', $GLOBALS['cid'], $after]);
$mark = static fn(): int => (int)DB::val('SELECT COALESCE(MAX(id), 0) FROM {client_events}');

try {
    echo "── События порталам: за ответом ──\n";
    $hang = stream_socket_server('tcp://127.0.0.1:0');
    $hangUrl = 'http://' . stream_socket_get_name($hang, false) . '/backchannel';
    [$cid] = Client::create(['name' => 'Зависший', 'slug' => "hang-$stamp", 'base_url' => 'https://hang.example',
        'redirect_uris' => ['https://hang.example/cb'], 'post_logout_uris' => [], 'backchannel_uri' => $hangUrl,
        'is_trusted' => 1, 'access_policy' => 'open', 'allowed_scopes' => ['openid', 'profile', 'email']]);
    $email = "re-$stamp@test.local";
    $people[] = $uid = User::create(['email' => $email, 'first_name' => 'Проба', 'status' => 'active',
        'email_verified_at' => now(), 'password_hash' => password_hash('correct-horse-battery', PASSWORD_ARGON2ID)]);
    Access::grant($uid, $cid, null, 'active');
    Client::update($cid, ['backchannel_uri' => $hangUrl]);
    DB::run('DELETE FROM {rate_limits}');
    $j = $jar('self');
    http('POST', SSO . '/login', ['_csrf' => csrfOf(http('GET', SSO . '/login', [], [], $j)[1]), 'identity' => $email,
        'password' => 'correct-horse-battery'], [], $j);
    $page = http('GET', SSO . '/profile/settings', [], [], $j)[1];
    $m = $mark();
    [$st, $ttfb] = $timed(SSO . '/profile/settings/account', ['_csrf' => csrfOf($page), 'login' => "re$stamp",
        'timezone' => 'UTC', 'locale' => 'ru'], $j);
    ok($st === 302 && $ttfb < 2.5, 'ответ не ждёт зависший портал', sprintf('%d, %.1f с', $st, $ttfb));
    ok($updated($m) === 1, 'смена логина — событием порталу');
    $row = DB::row('SELECT payload, attempts FROM {client_events} WHERE client_id = ? AND id > ? ORDER BY id DESC', [$cid, $m]);
    ok(str_contains((string)($row['payload'] ?? ''), "re$stamp"), 'и новый логин в нём');
    $src = (string)file_get_contents(SSO_ROOT . '/app/Core/Defer.php');
    ok((int)strpos($src, 'session_write_close();') > 0
        && strpos($src, 'session_write_close();') < strpos($src, 'fastcgi_finish_request();'),
        'сессия отпускается до отложенной работы');
    /* Дальше доставка не нужна — без неё быстрее. */
    Client::update($cid, ['backchannel_uri' => 'http://127.0.0.1:9/backchannel']);

    echo "\n── Правки программой ──\n";
    [$tokenId, $token] = ApiToken::create('Проба событий', ['users:read', 'users:write'], null);
    $sub = User::find($uid)['public_id'];
    $h = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
    $m = $mark();
    [$st] = http('PATCH', SSO . '/api/v1/users/' . $sub, '{"first_name":"Новое"}', $h, $j);
    ok($st === 200 && $updated($m) === 1, 'API: новое имя — событием', (string)$st);
    $m = $mark();
    [$st] = http('PATCH', SSO . '/scim/v2/Users/' . $sub,
        '{"Operations":[{"op":"replace","path":"displayName","value":"Новое"}]}', $h, $j);
    ok($st === 200 && $updated($m) === 1, 'SCIM: новое имя — событием', (string)$st);

    echo "\n── Регистрация с одного адреса ──\n";
    DB::run('DELETE FROM {rate_limits}');
    $try = static function (string $mail) use ($jar): array {
        static $n = 0;
        $j = $jar('reg' . $n++);
        return http('POST', SSO . '/register', ['_csrf' => csrfOf(http('GET', SSO . '/register', [], [], $j)[1]), 'email' => $mail], [], $j);
    };
    for ($i = 0; $i < 4; $i++) $last = $try('опечатка');
    ok($last[0] === 200, 'четыре опечатки — ещё не отказ', (string)$last[0]);
    $codes = [];
    for ($i = 0; $i < 4; $i++) $codes[] = ($last = $try("re-new$i-$stamp@test.local"))[0];
    ok(count(array_filter($codes, static fn(int $c): bool => $c === 429)) === 1 && $codes[3] === 429,
        'три начатых проходят, четвёртая — отказ', implode(' ', $codes));
    ok(str_contains($last[1], "re-new3-$stamp@test.local") && str_contains($last[1], 'через час'),
        'отказ — в форме: адрес на месте, срок словами');

    echo "\n── Лимиты по IPv6 ──\n";
    ok(RateLimiter::ipKey('2001:db8:1:2::1') === RateLimiter::ipKey('2001:db8:1:2:ffff::9'), 'одна сеть /64 — один счёт');
    ok(RateLimiter::ipKey('2001:db8:1:2::1') !== RateLimiter::ipKey('2001:db8:1:3::1'), 'соседняя — другой');
    ok(RateLimiter::ipKey('192.0.2.1') !== RateLimiter::ipKey('192.0.2.2'), 'IPv4 — по адресу, как раньше');

    echo "\n── Внутренняя сеть ──\n";
    foreach (['http://127.0.0.1:9200/', 'http://10.0.0.5/', 'http://192.168.1.1/', 'http://169.254.169.254/latest/',
              'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://localhost/', 'gopher://example.com/', 'http://2130706433/'] as $u) {
        ok(Outbound::check($u, false)[0] !== null, "закрыто: $u");
    }
    ok(Outbound::check('https://93.184.216.34/cb', false)[0] === null, 'публичный адрес открыт');
    ok(Outbound::check('http://127.0.0.1:8711/', true)[0] === null, 'внутренней установке внутрь можно');
    $data = new ReflectionProperty(Config::class, 'data');
    $was = $data->getValue();
    $post = new ReflectionMethod(\App\Oidc\EventDispatcher::class, 'post');
    try {
        $data->setValue(null, ['app' => ['url' => 'https://sso.example.com'] + $was['app']] + $was);
        [$ok, $why] = $post->invoke(null, SSO . '/login', 'проба');
        ok(!$ok && $why === t('адрес во внутренней сети'), 'установка с публичным именем событие внутрь не отправляет', $why);
    } finally {
        $data->setValue(null, $was);
    }
} finally {
    if ($cid) Client::purge($cid);
    if ($tokenId) DB::run('DELETE FROM {api_tokens} WHERE id = ?', [$tokenId]);
    foreach ($people as $p) if (User::find($p)) User::purge($p);
    foreach ($jars as $f) @unlink($f);
    DB::run('DELETE FROM {rate_limits}');
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed === 0 ? 0 : 1);
