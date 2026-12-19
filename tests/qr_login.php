<?php
/**
 * Вход по QR-коду (v5.13): компьютер показывает код, телефон подтверждает.
 *
 * Три браузера — три банки cookie: компьютер (гость), телефон (входит сам,
 * потом подтверждает) и посторонний, у которого есть только адрес кода.
 *
 * Проверка повторяемая: заводит своих людей и убирает за собой — харнесс
 * мутаций гоняет её с дефектом и без.
 *
 * Запуск: php tests/qr_login.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Core\Setting;
use App\Models\User;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$JAR = sys_get_temp_dir() . "/qr-desk-$stamp.txt";
$PHONE = sys_get_temp_dir() . "/qr-phone-$stamp.txt";
$OTHER = sys_get_temp_dir() . "/qr-other-$stamp.txt";
$people = [];
$wasMethod = Setting::get('appearance.method_qr', '1');

function qrPerson(string $tag, bool $totp = false): array
{
    global $stamp, $people;
    $email = "qr-$tag-$stamp@test.local";
    $uid = User::create(['email' => $email, 'first_name' => 'Проба',
        'password_hash' => password_hash('correct-horse-battery', PASSWORD_ARGON2ID),
        'status' => 'active', 'email_verified_at' => now()]);
    if ($totp) DB::run('UPDATE {users} SET totp_secret = ?, totp_enabled_at = ? WHERE id = ?', ['JBSWY3DPEHPK3PXP', now(), $uid]);
    $people[] = $uid;
    return [$uid, $email];
}

/** Свежий браузер-компьютер: банка пустая, токен формы — со страницы входа. */
function desk(): string
{
    global $JAR;
    @unlink($JAR);
    return csrfOf(http('GET', SSO . '/login')[1]);
}

/** @return array{0:string,1:string} [адрес кода, токен] */
function showCode(string $csrf): array
{
    $j = json_decode(http('POST', SSO . '/login/qr', ['_csrf' => $csrf])[1], true) ?: [];
    $url = (string)($j['url'] ?? '');
    return [$url, (string)substr($url, strrpos($url, '/') + 1)];
}

function pollAs(string $csrf, ?string $jar = null): array
{
    return json_decode(http('POST', SSO . '/login/qr/poll', ['_csrf' => $csrf], [], $jar)[1], true) ?: [];
}

function phoneLogin(string $email): void
{
    global $PHONE;
    @unlink($PHONE);
    [, $lp] = http('GET', SSO . '/login', [], [], $PHONE);
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => $email,
        'password' => 'correct-horse-battery'], [], $PHONE);
}

echo "═══ Вход по QR-коду ═══\n";
DB::run('DELETE FROM {rate_limits}');

try {
    Setting::set('appearance.method_qr', '1');
    [$uid, $email] = qrPerson('main');

    echo "\n── Компьютер показывает код ──\n";
    $csrf = desk();
    ok(str_contains(http('GET', SSO . '/login')[1], 'data-qr-login'), 'на экране входа есть кнопка «Войти с телефона»');
    [$url, $tok] = showCode($csrf);
    ok(str_starts_with($url, SSO . '/qr/') && strlen($tok) > 20, 'выпущен код с адресом /qr/…', $url);
    ok((pollAs($csrf)['status'] ?? '') === 'wait', 'пока телефон молчит — «ждём»');

    echo "\n── Телефон подтверждает ──\n";
    @unlink($PHONE);
    [$st, , $loc] = http('GET', SSO . '/qr/' . $tok, [], [], $PHONE);
    ok($st === 302 && str_contains($loc, '/login'), 'телефон без входа отправлен войти', "$st $loc");
    phoneLogin($email);
    [, $page] = http('GET', SSO . '/qr/' . $tok, [], [], $PHONE);
    ok(str_contains($page, 'data-qr-request') && str_contains($page, 'value="approve"'),
       'после входа телефон видит, кто просит вход, и кнопку «Да, войти»');
    ok(!str_contains($page, 'data-qr-warn'), 'компьютер и телефон в одной сети — без предупреждения');

    $otherCsrf = csrfOf(http('GET', SSO . '/login', [], [], $OTHER)[1]);
    http('POST', SSO . '/qr/' . $tok, ['_csrf' => csrfOf($page), 'decision' => 'approve'], [], $PHONE);
    ok((pollAs($otherCsrf, $OTHER)['status'] ?? '') === 'gone',
       'посторонний с тем же адресом кода не входит: код привязан к сессии компьютера');

    $j = pollAs($csrf);
    ok(($j['status'] ?? '') === 'ok' && ($j['redirect'] ?? '') !== '', 'компьютер узнал о подтверждении и получил адрес', json_encode($j));
    [$st] = http('GET', SSO . '/profile');
    ok($st === 200, 'компьютер вошёл: кабинет открывается', (string)$st);
    ok((int)DB::val("SELECT COUNT(*) FROM {audit_log} WHERE event = 'login.qr' AND (actor_user_id = ? OR on_user_id = ?)",
        [$uid, $uid]) >= 1,
       'вход записан в журнал как «Вход по QR-коду»');
    ok((pollAs($csrf)['status'] ?? '') === 'gone', 'второй опрос того же кода не входит повторно');
    /* Погашен в базе, а не только забыт сессией: два опроса, пришедшие
       одновременно, иначе вошли бы оба. */
    ok(DB::val('SELECT consumed_at FROM {one_time_tokens} WHERE token_hash = ?', [App\Core\Crypto::hashToken($tok)]) !== null,
       'использованный код погашен в базе');

    echo "\n── «Это не я» ──\n";
    $csrf = desk();
    [, $tok] = showCode($csrf);
    [, $page] = http('GET', SSO . '/qr/' . $tok, [], [], $PHONE);
    http('POST', SSO . '/qr/' . $tok, ['_csrf' => csrfOf($page), 'decision' => 'deny'], [], $PHONE);
    ok((pollAs($csrf)['status'] ?? '') === 'gone', 'отклонённый код компьютер не впускает');
    [$st] = http('GET', SSO . '/profile');
    ok($st === 302, 'компьютер остался гостем', (string)$st);

    echo "\n── Сканер в кабинете (v5.14) ──\n";
    /* Телефон, где вход стоит приложением: камера системы открыла бы код в
       браузере, поэтому сканер — свой, и прочитанное проверяет сервер. */
    $MOBILE = ['User-Agent: Mozilla/5.0 (Linux; Android 14) Mobile Safari/537.36'];
    $DESKTOP = ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0'];
    @unlink($OTHER);
    [$st, , $loc] = http('GET', SSO . '/qr/scan', [], [], $OTHER);
    ok($st === 302 && str_contains($loc, '/login'), 'сканер — только вошедшему', "$st $loc");
    [$st, $page] = http('GET', SSO . '/qr/scan', [], $MOBILE, $PHONE);
    ok($st === 200 && str_contains($page, 'data-qr-scan') && str_contains($page, 'qr-scan.js'),
       'на телефоне сканер открывается: камера и поле для ссылки', (string)$st);
    /* v5.38: общий заголовок запрещает камеру всем страницам — Chrome на
       Android отказывал сканеру с порога. Разрешаем ровно здесь. */
    $hdr = http('GET', SSO . '/qr/scan', [], $MOBILE, $PHONE)[4] ?? '';
    ok(preg_match('~^Permissions-Policy: camera=\(self\)~mi', (string)$hdr) === 1,
       'сканеру камера разрешена заголовком, остальным страницам — нет',
       (string)(preg_match('~^Permissions-Policy:.*$~mi', (string)$hdr, $pp) ? $pp[0] : 'нет заголовка'));
    ok(preg_match('~^Permissions-Policy: camera=\(\)~mi', (string)(http('GET', SSO . '/login')[4] ?? '')) === 1,
       'на прочих страницах камера по-прежнему запрещена');
    $csrf = desk();
    [$url, $tok] = showCode($csrf);
    [$st, , $loc] = http('GET', SSO . '/qr/scan?' . http_build_query(['code' => $url]), [], [], $PHONE);
    ok($st === 302 && str_ends_with($loc, '/qr/' . $tok), 'прочитанный адрес кода ведёт к подтверждению', "$st $loc");
    [$st, , $loc] = http('GET', SSO . '/qr/scan?' . http_build_query(['code' => $tok]), [], [], $PHONE);
    ok($st === 302 && str_ends_with($loc, '/qr/' . $tok), 'голый код тоже принимается', "$st $loc");
    [$st, $page, $loc] = http('GET', SSO . '/qr/scan?' . http_build_query(['code' => 'https://evil.example/qr/' . $tok]), [], [], $PHONE);
    ok($st === 200 && $loc === '' && str_contains($page, 'data-qr-scan-error'),
       'чужой адрес в коде не открывается: сканер не открытый редирект', "$st $loc");
    [$st, $page, $loc] = http('GET', SSO . '/qr/scan?' . http_build_query(['code' => SSO . '/invite/' . $tok]), [], [], $PHONE);
    ok($st === 200 && $loc === '' && str_contains($page, 'data-qr-scan-error'),
       'свой адрес с похожим хвостом, но не код входа, — тоже нет', "$st $loc");
    ok(str_contains(http('GET', SSO . '/profile', [], $MOBILE, $PHONE)[1], 'data-qr-scan-link'),
       'в профиле на телефоне есть «Сканировать QR»');
    ok(!str_contains(http('GET', SSO . '/profile', [], $DESKTOP, $PHONE)[1], 'data-qr-scan-link'),
       'на компьютере кнопки нет: там код показывают');
    ok(str_contains(http('GET', SSO . '/manifest.webmanifest')[1], '"/qr/scan"'),
       'сканер — в ярлыках приложения на домашнем экране');

    echo "\n── Второй фактор не отменяется ──\n";
    [, $email2] = qrPerson('totp', true);
    phoneLogin($email);   // подтверждает тот, у кого 2FA нет, — проверяем человека с 2FA ниже
    $csrf = desk();
    [, $tok] = showCode($csrf);
    /* Подтверждаем от имени человека с 2FA напрямую: войти телефоном ему
       самому мешал бы тот же второй фактор, а проверяем мы компьютер. */
    DB::run('UPDATE {one_time_tokens} SET user_id = (SELECT id FROM {users} WHERE email = ?) WHERE token_hash = ?',
        [$email2, App\Core\Crypto::hashToken($tok)]);
    $j = pollAs($csrf);
    ok(($j['redirect'] ?? '') === '/login/2fa', 'у человека с 2FA после кода — шаг второго фактора', json_encode($j));

    echo "\n── Способ можно выключить ──\n";
    Setting::set('appearance.method_qr', '0');
    $csrf = desk();
    ok(!str_contains(http('GET', SSO . '/login')[1], 'data-qr-login'), 'выключен — кнопки на экране нет');
    [$st] = http('POST', SSO . '/login/qr', ['_csrf' => $csrf]);
    ok($st === 403, 'выключен — код не выпускается', (string)$st);
    $page = http('GET', SSO . '/qr/scan', [], [], $PHONE)[1];
    ok(!str_contains($page, 'data-qr-scan-video'), 'выключен — сканер камеру не включает');
} finally {
    Setting::set('appearance.method_qr', $wasMethod);
    foreach ($people as $p) {
        if (User::find($p)) User::purge($p);
    }
    DB::run('DELETE FROM {rate_limits}');
    foreach ([$JAR, $PHONE, $OTHER] as $f) @unlink($f);
}

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
