<?php
/**
 * Профиль один и живёт в SSO (v5.15): порталы держат копию и обновляют её по
 * событию user.updated, а не опросом userinfo.
 *
 * До 5.15 событие везло только имена полей — портал не мог обновить имя или
 * аватар без входа человека. Теперь в нём claims по scope портала, как при
 * входе, без ролей (у них access.changed). И удаление аватара тоже шлёт
 * событие: без него портал показывал удалённое фото до следующего входа.
 *
 * Смотрим очередь событий: адрес приёмника мёртвый, доставку проверяет e2e.php.
 * Проверка повторяемая: заводит своих людей и порталы и убирает за собой.
 *
 * Запуск: php tests/profile_events.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Models\Access;
use App\Models\Client;
use App\Models\User;
use App\Oidc\EventDispatcher;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$JAR = sys_get_temp_dir() . "/prof-ev-$stamp.txt";
$people = [];
$portals = [];

function profPortal(string $slug, array $scopes): int
{
    $old = DB::row('SELECT id FROM {clients} WHERE slug = ?', [$slug]);
    if ($old) Client::purge((int)$old['id']);
    [$id] = Client::create([
        'name' => 'Проба профиля', 'slug' => $slug, 'base_url' => 'https://' . $slug . '.example',
        'redirect_uris' => ['https://' . $slug . '.example/cb'],
        'post_logout_uris' => ['https://' . $slug . '.example/'],
        'backchannel_uri' => 'http://127.0.0.1:9/backchannel',
        'is_trusted' => 1, 'access_policy' => 'open', 'allowed_scopes' => $scopes,
    ]);
    return (int)$id;
}

/** @return list<array> полезные нагрузки user.updated портала после отметки */
function updates(int $clientId, int $after): array
{
    $out = [];
    foreach (DB::all("SELECT payload FROM {client_events}
                       WHERE client_id = ? AND id > ? AND event = 'user.updated' ORDER BY id",
                     [$clientId, $after]) as $r) {
        $out[] = json_decode((string)$r['payload'], true) ?: [];
    }
    return $out;
}

function markEv(): int
{
    return (int)DB::val('SELECT COALESCE(MAX(id), 0) FROM {client_events}');
}

echo "═══ Профиль порталам — событием ═══\n";
DB::run('DELETE FROM {rate_limits}');

try {
    $full = profPortal('prof-a-' . $stamp, ['openid', 'profile', 'email', 'roles']);
    $thin = profPortal('prof-b-' . $stamp, ['openid', 'profile']);
    $portals = [$full, $thin];
    $email = "prof-$stamp@test.local";
    $uid = User::create(['email' => $email, 'first_name' => 'Проба', 'last_name' => 'Профиля',
        'password_hash' => password_hash('correct-horse-battery', PASSWORD_ARGON2ID),
        'status' => 'active', 'email_verified_at' => now()]);
    $people[] = $uid;
    foreach ($portals as $cid) Access::grant($uid, $cid, null, 'active');
    $user = User::find($uid);

    echo "\n── Что везёт user.updated ──\n";
    $m = markEv();
    EventDispatcher::userEvent($user, 'user.updated', ['fields' => ['profile']]);
    $a = updates($full, $m)[0] ?? [];
    $b = updates($thin, $m)[0] ?? [];
    ok(($a['claims']['given_name'] ?? '') === 'Проба' && ($a['claims']['family_name'] ?? '') === 'Профиля',
       'в событии — имя из профиля, как при входе', json_encode($a));
    ok(($a['claims']['sub'] ?? '') === $user['public_id'], 'claims с тем же sub');
    ok(($a['claims']['email'] ?? '') === $email, 'портал со scope email получил почту');
    ok(!array_key_exists('email', $b['claims'] ?? ['email' => 1]), 'портал без scope email почты не получил', json_encode($b));
    ok(!array_key_exists('roles', $a['claims'] ?? []) && !array_key_exists('access_level', $a['claims'] ?? []),
       'ролей в событии профиля нет: у них access.changed');

    echo "\n── Удаление аватара ──\n";
    @unlink($JAR);
    [, $lp] = http('GET', SSO . '/login');
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => $email, 'password' => 'correct-horse-battery']);
    [, $edit] = http('GET', SSO . '/profile/edit');
    $m = markEv();
    http('POST', SSO . '/profile/avatar/delete', ['_csrf' => csrfOf($edit)]);
    $ev = updates($full, $m);
    ok(count($ev) === 1 && in_array('picture', (array)($ev[0]['fields'] ?? []), true),
       'удалил аватар — порталы узнали, что фото больше нет', json_encode($ev));
} finally {
    foreach ($people as $p) {
        if (User::find($p)) User::purge($p);
    }
    foreach ($portals as $cid) Client::purge($cid);
    DB::run('DELETE FROM {rate_limits}');
    @unlink($JAR);
}

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
