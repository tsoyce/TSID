<?php
/**
 * Находки ревизии 22.12 (v5.45): правило было, но одна из дорог шла мимо него.
 *
 *   · SCIM PUT блокирует той же общей блокировкой, что PATCH: суперадмина —
 *     никогда, остальным гасит сессии; «False» строкой — выключение;
 *   · «Смотреть глазами владельца» не подтверждает QR и не привязывает соцсеть;
 *   · обезличивание стирает всё личное, у людей без почты — тоже, и доделывает
 *     тех, кого обезличили раньше;
 *   · без пароля удаление и смену почты подтверждает недавний вход, а удаление
 *     без почты доходит до конца;
 *   · ключ, ушедший больше 48 часов назад или украденный, больше не годен.
 *
 * Проверка повторяемая: заводит своих людей и убирает за собой.
 *
 * Запуск: php tests/review_bounds.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\CronTasks;
use App\Core\DB;
use App\Core\Jwt;
use App\Core\Keys;
use App\Core\Setting;
use App\Models\ApiToken;
use App\Models\OneTimeToken;
use App\Models\SessionModel;
use App\Models\User;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$people = [];
$jars = [];

$person = static function (string $tag, array $extra = []) use (&$people, $stamp): int {
    $uid = User::create($extra + ['email' => "rb-$tag-$stamp@test.local", 'first_name' => 'Проба', 'last_name' => 'Ревизии',
        'status' => 'active', 'email_verified_at' => now(),
        'password_hash' => password_hash('correct-horse-battery', PASSWORD_ARGON2ID)]);
    $people[] = $uid;
    return $uid;
};
$jar = static function (string $name) use (&$jars, $stamp): string {
    return $jars[] = sys_get_temp_dir() . "/rb-$name-$stamp.txt";
};
$signIn = static function (string $identity, string $jar): void {
    DB::run('DELETE FROM {rate_limits}');
    [, $lp] = http('GET', SSO . '/login', [], [], $jar);
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => $identity, 'password' => 'correct-horse-battery'], [], $jar);
};
/* Вход без пароля — одноразовой ссылкой, как из письма. */
$signInByLink = static function (int $uid, string $jar): void {
    DB::run('DELETE FROM {rate_limits}');
    $link = SSO . '/magic/' . OneTimeToken::issue($uid, 'login_link');
    http('POST', $link, ['_csrf' => csrfOf(http('GET', $link, [], [], $jar)[1])], [], $jar);
};
$status = static fn(int $uid): string => (string)DB::val('SELECT status FROM {users} WHERE id = ?', [$uid]);
$keysWas = [Setting::getJson('keys.registry'), (string)Setting::get('keys.active_kid', '')];
$kidWas = Keys::activeKid();
$adminId = (int)User::findByEmail('admin@test.local')['id'];
$tokenId = 0;
DB::run('UPDATE {users} SET totp_secret = NULL, totp_enabled_at = NULL WHERE id = ?', [$adminId]);

try {
    echo "── SCIM: PUT идёт той же дорогой, что PATCH ──\n";
    [$tokenId, $token] = ApiToken::create('Проба ревизии', ['users:read', 'users:write'], $adminId);
    $scim = static fn(string $m, int $uid, array $body): int => http($m,
        SSO . '/scim/v2/Users/' . User::find($uid)['public_id'], (string)json_encode($body),
        ['Authorization: Bearer ' . $token, 'Content-Type: application/scim+json'])[0];
    $JAR = $jar('scim');
    ok($scim('PUT', $adminId, ['active' => false]) === 403 && $status($adminId) === 'active',
        'главного администратора PUT не блокирует', $status($adminId));
    DB::run('UPDATE {users} SET status = ? WHERE id = ?', ['active', $adminId]);
    $u = $person('scim');
    $signIn("rb-scim-$stamp@test.local", $jar('scimuser'));
    ok(count(SessionModel::activeForUser($u)) === 1, 'у человека есть сессия (контроль)');
    ok($scim('PUT', $u, ['active' => false, 'displayName' => 'Новое имя']) === 200 && $status($u) === 'blocked', 'обычного — блокирует');
    ok(count(SessionModel::activeForUser($u)) === 0, 'и гасит его сессии');
    ok(User::find($u)['display_name'] === 'Новое имя', 'остальные поля PUT записаны');
    $scim('PUT', $u, ['active' => true]);
    ok($status($u) === 'active', 'PUT active=true возвращает');
    $scim('PATCH', $u, ['Operations' => [['op' => 'Replace', 'value' => ['active' => 'False']]]]);
    ok($status($u) === 'blocked', 'PATCH: «False» строкой — выключение');

    echo "\n── Глазами владельца — только смотреть ──\n";
    $v = $person('view');
    $aj = $jar('admin');
    $signIn('admin@test.local', $aj);
    $card = http('GET', SSO . "/admin/users/$v/actions", [], [], $aj)[1];
    http('POST', SSO . "/admin/users/$v/action", ['_csrf' => csrfOf($card), 'action' => 'impersonate'], [], $aj);
    $profile = http('GET', SSO . '/profile', [], [], $aj)[1];
    ok(str_contains($profile, '/admin/impersonate/stop'), 'режим включён (контроль)');
    $qr = OneTimeToken::issue(null, 'qr_login', ['ip' => '127.0.0.1', 'device' => 'Проба']);
    ok(!str_contains(http('GET', SSO . '/qr/' . $qr, [], [], $aj)[1], 'value="approve"'), 'кнопки «Да, войти» нет');
    http('POST', SSO . '/qr/' . $qr, ['_csrf' => csrfOf($profile), 'decision' => 'approve'], [], $aj);
    ok((OneTimeToken::peek($qr, 'qr_login')['user_id'] ?? null) === null, 'и прямой запрос код не подтверждает');
    ok(http('GET', SSO . '/social/yandex/start', [], [], $aj)[0] === 403, 'привязка соцсети закрыта');

    echo "\n── Обезличивание: ничего личного ──\n";
    $old = now_plus(-15 * 86400);
    $extra = ['status' => 'deleted', 'deleted_at' => $old, 'latin_first_name' => 'PROBA', 'latin_last_name' => 'REVIZII', 'gender' => 'male'];
    $traces = static function (int $uid): void {
        DB::insert('linked_identities', ['user_id' => $uid, 'provider' => 'yandex', 'provider_uid' => "rb$uid",
            'meta' => '{"name":"Проба"}', 'created_at' => now()]);
        DB::insert('user_emails', ['user_id' => $uid, 'email' => "rb-second-$uid@test.local", 'source' => 'yandex',
            'verified_at' => now(), 'created_at' => now()]);
    };
    $clean = static function (int $uid): string {
        $r = DB::row('SELECT login, phone, first_name, last_name, latin_first_name, latin_last_name, gender, account_number,
            password_hash FROM {users} WHERE id = ?', [$uid]);
        $left = array_keys(array_filter($r, static fn($x) => $x !== null));
        foreach (['linked_identities', 'user_emails'] as $t) {
            if ((int)DB::val("SELECT COUNT(*) FROM {{$t}} WHERE user_id = ?", [$uid]) > 0) $left[] = $t;
        }
        return implode(', ', $left);
    };
    $a = $person('gone', $extra);
    $traces($a);
    $b = $person('nomail', ['email' => null, 'login' => "rb$stamp"] + $extra);
    /* Обезличен до 5.45: почта уже хеш, а остальное лежит. */
    $c = $person('half', ['email' => "deleted-$stamp@anonymized.invalid"] + $extra);
    $traces($c);
    $fresh = $person('hold', ['status' => 'deleted', 'deleted_at' => now()]);
    CronTasks::anonymizeDeleted();
    ok($clean($a) === '', 'с почтой — стёрто всё', $clean($a));
    ok($clean($b) === '', 'без почты — тоже', $clean($b));
    ok($clean($c) === '', 'обезличенный раньше — дочищен', $clean($c));
    ok(User::find($fresh)['first_name'] === 'Проба', 'у кого две недели не вышли — не тронут');

    echo "\n── Без пароля: подтверждает недавний вход ──\n";
    $n = $person('nopass', ['password_hash' => null]);
    $nj = $jar('nopass');
    $signInByLink($n, $nj);
    $page = http('GET', SSO . '/profile/settings', [], [], $nj)[1];
    ok(str_contains($page, 'action="/profile/settings/delete"') && !str_contains($page, 'name="password"'),
        'сразу после входа: форма есть, пароля не просит');
    DB::run('UPDATE {sessions} SET created_at = ? WHERE user_id = ?', [now_plus(-3600), $n]);
    $page = http('GET', SSO . '/profile/settings', [], [], $nj)[1];
    ok(str_contains($page, '/profile/settings/relogin') && !str_contains($page, 'action="/profile/settings/delete"'),
        'через час: вместо форм «Войти заново»');
    $csrf = csrfOf($page);
    http('POST', SSO . '/profile/settings/delete', ['_csrf' => $csrf], [], $nj);
    ok($status($n) === 'active', 'и прямой запрос со старой сессией аккаунт не удаляет');
    http('POST', SSO . '/profile/settings/email', ['_csrf' => $csrf, 'new_email' => "rb-stolen-$stamp@test.local"], [], $nj);
    ok(lastMailTo("rb-stolen-$stamp@test.local") === '', 'почту — не меняет');
    [, , $to] = http('POST', SSO . '/profile/settings/relogin', ['_csrf' => $csrf], [], $nj);
    ok(str_ends_with($to, '/login') && SessionModel::activeForUser($n) === [], '«Войти заново» закрывает сессию и ведёт на вход', $to);
    $link = SSO . '/magic/' . OneTimeToken::issue($n, 'login_link');
    [, , $to] = http('POST', $link, ['_csrf' => csrfOf(http('GET', $link, [], [], $nj)[1])], [], $nj);
    ok(str_ends_with($to, '/profile/settings'), 'после входа — обратно в настройки', $to);
    http('POST', SSO . '/profile/settings/delete', ['_csrf' => csrfOf(http('GET', SSO . '/profile/settings', [], [], $nj)[1])], [], $nj);
    ok($status($n) === 'deleted', 'и удаление проходит');

    echo "\n── Удаление без почты доходит до конца ──\n";
    $m = $person('nomail2', ['email' => null, 'login' => "rbm$stamp"]);
    $mj = $jar('nomail');
    $signIn("rbm$stamp", $mj);
    $page = http('GET', SSO . '/profile/settings', [], [], $mj)[1];
    [$st, , $to] = http('POST', SSO . '/profile/settings/delete',
        ['_csrf' => csrfOf($page), 'password' => 'correct-horse-battery'], [], $mj);
    ok($st === 302 && str_ends_with($to, '/goodbye'), 'без ошибки 500', "$st $to");
    ok($status($m) === 'deleted' && SessionModel::activeForUser($m) === [], 'аккаунт помечен, сессии закрыты');
    $bye = http('GET', SSO . '/goodbye', [], [], $mj)[1];
    ok(preg_match('~/delete/cancel/[A-Za-z0-9_-]+~', $bye, $mm) === 1, 'ссылка отмены — на последнем экране');
    if (isset($mm[0])) {
        http('POST', SSO . $mm[0], ['_csrf' => csrfOf(http('GET', SSO . $mm[0], [], [], $mj)[1])], [], $mj);
        ok($status($m) === 'active', 'и она возвращает аккаунт');
    }

    echo "\n── Ключи подписи: ушедший больше не годен ──\n";
    $claims = ['sub' => 'проба', 'iat' => time(), 'exp' => time() + 3600];
    $first = Jwt::sign($claims);
    sleep(1); // kid — секунда выпуска: два ключа в одну секунду совпали бы
    Keys::rotate();
    ok(Jwt::verify($first) !== null, 'сразу после ротации прежний ещё годен — 48 часов на хвосты');
    $reg = Setting::getJson('keys.registry');
    $reg[$kidWas]['retired_at'] = now_plus(-49 * 3600);
    Setting::set('keys.registry', $reg);
    ok(Jwt::verify($first) === null, 'через 48 часов — нет');
    $second = Jwt::sign($claims);
    sleep(1);
    Keys::rotate(true);
    ok(Jwt::verify($second) === null, '«Ключ украден» — не годен сразу');
    ok(Jwt::verify(Jwt::sign($claims)) !== null && count(Keys::jwks()['keys']) === 1, 'новый работает, опубликован он один');
} finally {
    /* Ключи — как были: на ключе установки стоят остальные батареи. */
    foreach ((array)glob(Keys::dir() . "/archive/$kidWas.*") as $f) rename((string)$f, Keys::dir() . '/' . basename((string)$f));
    foreach (array_keys(Setting::getJson('keys.registry')) as $kid) {
        if ($kid !== $kidWas) foreach ((array)glob(Keys::dir() . "/$kid.*") as $f) unlink((string)$f);
    }
    foreach ((array)glob(Keys::dir() . '/archive/k*') as $f) {
        if ((int)substr(basename((string)$f), 1) > (int)substr($kidWas, 1)) unlink((string)$f);
    }
    Setting::set('keys.registry', $keysWas[0]);
    Setting::set('keys.active_kid', $keysWas[1]);
    DB::run('UPDATE {users} SET status = ? WHERE id = ?', ['active', $adminId]);
    if ($tokenId) DB::run('DELETE FROM {api_tokens} WHERE id = ?', [$tokenId]);
    foreach ($people as $p) if (User::find($p)) User::purge($p);
    foreach ($jars as $f) @unlink($f);
    DB::run('DELETE FROM {rate_limits}');
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed === 0 ? 0 : 1);
