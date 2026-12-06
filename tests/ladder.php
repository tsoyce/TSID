<?php
/**
 * Лестница ролей (v5.7) — находки ревизии 06.12, каждая со своей проверкой.
 *
 * Здесь проверяется, что:
 *   · потолок этажа и «только ниже своей ступени» считает одна функция
 *     (Ladder::refusal), и её ответы на краях верны;
 *   · уровни встроенных ролей стоят на ступенях: админ — 90, аудитор — 50;
 *     аудитор («только чтение») больше не приезжает в портал с 90, которые
 *     портал читает как «админ»;
 *   · админ SSO не выдаёт роль своей ступени и не блокирует равного, а ниже
 *     себя — выдаёт и блокирует;
 *   · админ портала не создаёт приглашение с ролью админа портала, а с ролью
 *     ниже — создаёт; флаги «доверенный» и «тихий вход» сам не включает;
 *   · токен roles:write не заводит роль уровня 99 и не выдаёт роль 90;
 *   · (5.8) строки «доступа организации к порталу» миграция переводит в личные
 *     доступы и роли в области портала; в портал своей организации участник
 *     входит сам, в чужой — больше нет.
 *
 * Перезапускаемый: всё, что заводит, убирает за собой.
 * Запуск: php tests/ladder.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\AccessLevel;
use App\Core\DB;
use App\Core\Ladder;
use App\Core\Scope;
use App\Models\ApiToken;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$JAR = sys_get_temp_dir() . '/ladder-admin.txt';
$PORTAL_JAR = sys_get_temp_dir() . '/ladder-portal.txt';
@unlink($JAR);
@unlink($PORTAL_JAR);
$stamp = bin2hex(random_bytes(3));
$clients = [];
$people = [];
$orgs = [];
$tokens = [];
$roles = [];

function bearer(string $method, string $url, string $token, array $body = []): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json', 'Authorization: Bearer ' . $token];
    if ($body !== []) $h[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    if ($body !== []) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode($raw, true) ?: []];
}

$person = static function (string $tag) use (&$people, $stamp): int {
    $uid = User::create(['email' => "ladder-$tag-$stamp@test.local", 'first_name' => 'Ступень',
        'status' => 'active', 'password_hash' => password_hash('ladder-password-1', PASSWORD_ARGON2ID)]);
    $people[] = $uid;
    return $uid;
};
$login = static function (string $tag, string $jar) use ($stamp): void {
    DB::run('DELETE FROM {rate_limits}');
    [, $lp] = http('GET', SSO . '/login', [], [], $jar);
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => "ladder-$tag-$stamp@test.local",
        'password' => 'ladder-password-1'], [], $jar);
};
$grants = static fn(int $uid, int $rid): int =>
    (int)DB::val('SELECT COUNT(*) FROM {user_roles} WHERE user_id = ? AND role_id = ?', [$uid, $rid]);

try {
    echo "── Одна функция: потолок этажа и «только ниже себя» ──\n";
    ok(Ladder::refusal(70, 70, Scope::client(1)) !== null, 'админ портала не выдаёт админа портала');
    ok(Ladder::refusal(70, 60, Scope::client(1)) === null, 'а редактора — выдаёт');
    ok(Ladder::refusal(99, 80, Scope::client(1)) !== null, 'выше потолка портала (70) не выдаёт даже владелец');
    ok(Ladder::refusal(99, 91, Scope::system()) === null, 'владелец выдаёт суперадмина');
    ok(Ladder::refusal(91, 91, Scope::system()) !== null, 'суперадмин суперадмина — нет');
    ok(Ladder::refusal(90, 80, Scope::org(1)) === null, 'админ SSO делает владельца организации');
    ok(Ladder::refusal(90, 81, Scope::org(1)) !== null, 'но выше 80 в организации — никто');

    echo "\n── Уровни ролей стоят на ступенях ──\n";
    $adminRole = Role::findBySlug('admin');
    $auditorRole = Role::findBySlug('auditor');
    ok((int)$adminRole['access_level'] === 90, 'Администратор — 90, «Админ SSO»', (string)$adminRole['access_level']);
    ok((int)$auditorRole['access_level'] === 50, 'Аудитор — 50, «Наблюдатель»', (string)$auditorRole['access_level']);

    [$a] = Client::create(['name' => 'Лестница ' . $stamp, 'slug' => 'ladder-' . $stamp,
        'base_url' => "https://ladder-$stamp.example", 'redirect_uris' => ["https://ladder-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'open']);
    $a = (int)$a;
    $clients[] = $a;

    $auditor = $person('auditor');
    Role::assignScoped($auditor, (int)$auditorRole['id'], Scope::system());
    $lvl = AccessLevel::forClient(User::find($auditor), $a);
    ok($lvl < 70, 'аудитор приезжает в портал не админом', "уровень $lvl");

    echo "\n── Админ SSO: ниже себя — да, равного — нет ──\n";
    $admin = $person('admin');
    Role::assignScoped($admin, (int)$adminRole['id'], Scope::system());
    $peer = $person('peer');
    Role::assignScoped($peer, (int)$adminRole['id'], Scope::system());
    $plain = $person('plain');
    $login('admin', $JAR);
    [$st, $card] = http('GET', SSO . "/admin/users/$plain/roles");
    $csrf = csrfOf($card);
    ok($st === 200 && $csrf !== '', 'админ открывает карточку', "код $st");

    http('POST', SSO . "/admin/users/$plain/roles", ['_csrf' => $csrf, 'action' => 'role_grant',
        'role_id' => (int)$adminRole['id']]);
    ok($grants($plain, (int)$adminRole['id']) === 0, 'роль своей ступени (админ) подделкой формы не выдаётся');
    http('POST', SSO . "/admin/users/$plain/roles", ['_csrf' => $csrf, 'action' => 'role_grant',
        'role_id' => (int)$auditorRole['id']]);
    ok($grants($plain, (int)$auditorRole['id']) === 1, 'роль ниже себя (аудитор) выдаётся');

    http('POST', SSO . "/admin/users/$peer/roles", ['_csrf' => $csrf, 'action' => 'role_revoke',
        'role_id' => (int)$adminRole['id'], 'scope_type' => 'system', 'scope_id' => 0]);
    ok($grants($peer, (int)$adminRole['id']) === 1, 'равного не разжалуешь');

    [$st] = http('POST', SSO . "/admin/users/$peer/action", ['_csrf' => $csrf, 'action' => 'block']);
    ok($st === 403 && DB::val('SELECT status FROM {users} WHERE id = ?', [$peer]) === 'active',
        'равного не заблокируешь', "код $st");
    http('POST', SSO . "/admin/users/$plain/action", ['_csrf' => $csrf, 'action' => 'block']);
    ok(DB::val('SELECT status FROM {users} WHERE id = ?', [$plain]) === 'blocked', 'того, кто ниже, — блокирует');

    $org = \App\Models\Org::create('Лестница ' . $stamp, null, null);
    $orgs[] = $org;
    $vasya = $person('vasya');
    [, $people_] = http('GET', SSO . "/admin/orgs/$org/people");
    http('POST', SSO . "/admin/orgs/$org/action", ['_csrf' => csrfOf($people_), 'action' => 'member_add',
        'user_id' => $vasya, 'role' => 'owner']);
    ok(\App\Models\Org::roleOf($org, $vasya) === 'owner', 'владельца организации (80) админ SSO назначает');

    echo "\n── Админ портала: приглашения и флаги доверия ──\n";
    $pa = $person('portal');
    Role::assignScoped($pa, (int)Role::clientAdmin()['id'], Scope::client($a));
    $editorId = Role::create($a, 'editor', 'Редактор');
    Role::setLevel($editorId, 60);
    $roles[] = $editorId;
    $login('portal', $PORTAL_JAR);
    [$st, $inv] = http('GET', SSO . "/admin/clients/$a/invites", [], [], $PORTAL_JAR);
    ok($st === 200, 'админ портала открывает приглашения', "код $st");
    $count = static fn(): int => (int)DB::val('SELECT COUNT(*) FROM {invites} WHERE client_id = ?', [$a]);
    $was = $count();
    http('POST', SSO . "/admin/clients/$a/action", ['_csrf' => csrfOf($inv), 'action' => 'create_invite',
        'invite_role' => (int)Role::clientAdmin()['id'], 'invite_uses' => 50, 'invite_days' => 7], [], $PORTAL_JAR);
    ok($count() === $was, 'приглашение с ролью админа портала не создаётся');
    http('POST', SSO . "/admin/clients/$a/action", ['_csrf' => csrfOf($inv), 'action' => 'create_invite',
        'invite_role' => $editorId, 'invite_uses' => 1, 'invite_days' => 7], [], $PORTAL_JAR);
    ok($count() === $was + 1, 'с ролью редактора — создаётся');

    [, $req] = http('GET', SSO . "/admin/clients/$a/req", [], [], $PORTAL_JAR);
    http('POST', SSO . "/admin/clients/$a/update", ['_csrf' => csrfOf($req), 'name' => 'Лестница ' . $stamp,
        'base_url' => "https://ladder-$stamp.example", 'same_site_family' => 1, 'is_active' => 1], [], $PORTAL_JAR);
    $row = DB::row('SELECT is_trusted, same_site_family FROM {clients} WHERE id = ?', [$a]);
    ok((int)$row['same_site_family'] === 0, 'тихий вход админ портала сам не включает');
    ok((int)$row['is_trusted'] === 1, 'и доверие не снимает');

    echo "\n── API: roles:write ──\n";
    [$tid, $tok] = ApiToken::create('лестница ' . $stamp, ['roles:write'], null, 1);
    $tokens[] = $tid;
    [$st] = bearer('POST', SSO . '/api/v1/roles', $tok, ['slug' => "ladder-top-$stamp", 'name' => 'Верх',
        'access_level' => 99]);
    ok($st === 403 && Role::findBySlug("ladder-top-$stamp") === null, 'роль уровня 99 токен не заводит', "код $st");
    $vPub = (string)DB::val('SELECT public_id FROM {users} WHERE id = ?', [$vasya]);
    [$st] = bearer('POST', SSO . "/api/v1/users/$vPub/roles", $tok, ['role' => 'admin', 'scope' => 'system']);
    ok($st === 403 && $grants($vasya, (int)$adminRole['id']) === 0, 'и роль 90 не выдаёт', "код $st");
    [$st] = bearer('POST', SSO . "/api/v1/users/$vPub/roles", $tok, ['role' => 'auditor', 'scope' => 'system']);
    ok($st === 201, 'а роль ниже — выдаёт', "код $st");

    echo "\n── Доступ организации к порталу → личные доступы (5.8) ──\n";
    $fo = \App\Models\Org::create('Лестница доступ ' . $stamp, null, null);
    $orgs[] = $fo;
    $m1 = $person('m1');
    \App\Models\Org::addMember($fo, $m1, 'member', null);
    [$foreign] = Client::create(['name' => 'Чужой ' . $stamp, 'slug' => 'ladder-f-' . $stamp,
        'base_url' => "https://ladder-f-$stamp.example", 'redirect_uris' => ["https://ladder-f-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-f-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'invite']);
    $foreign = (int)$foreign;
    $clients[] = $foreign;
    $fEditor = Role::create($foreign, 'editor', 'Редактор');
    Role::setLevel($fEditor, 60);
    /* Строка, записанная до 5.8: организации открыт чужой портал с ролью. */
    DB::insert('org_client_access', ['org_id' => $fo, 'client_id' => $foreign, 'role_id' => $fEditor,
        'granted_by' => null, 'created_at' => now()]);
    (require __DIR__ . '/../migrations/033_org_access.php')();
    ok((\App\Models\Access::get($m1, $foreign)['status'] ?? null) === 'active','участник получил личный доступ');
    ok((int)DB::val("SELECT COUNT(*) FROM {user_roles} WHERE user_id = ? AND role_id = ? AND scope_type = 'client' AND scope_id = ?",
        [$m1, $fEditor, $foreign]) === 1, 'и роль — в области этого портала');
    ok((int)DB::val('SELECT COUNT(*) FROM {org_client_access}') === 0, 'таблица доступа организаций пуста');

    $m2 = $person('m2');
    \App\Models\Org::addMember($fo, $m2, 'member', null);
    ok(\App\Models\Access::resolveForLogin($m2, Client::find($foreign)) === 'denied',
        'новый участник в чужой портал организацией больше не пускается');
    DB::update('clients', ['org_id' => $fo], 'id = ?', [$foreign]);
    \App\Core\AccessResolver::forget();
    ok(\App\Models\Access::resolveForLogin($m2, Client::find($foreign)) === 'active',
        'а в портал своей организации — входит сам, при политике invite');
    $m3 = $person('m3');
    DB::update('orgs', ['is_active' => 0], 'id = ?', [$fo]);
    \App\Models\Org::addMember($fo, $m3, 'member', null);
    ok(\App\Models\Access::resolveForLogin($m3, Client::find($foreign)) === 'denied',
        'выключенная организация своих не пускает');
} finally {
    foreach ($tokens as $t) DB::run('DELETE FROM {api_tokens} WHERE id = ?', [$t]);
    foreach ($orgs as $o) if (\App\Models\Org::find($o)) \App\Models\Org::purge($o);
    foreach ($clients as $cid) Client::purge($cid);
    foreach ($people as $uid) User::purge($uid);
    @unlink($JAR);
    @unlink($PORTAL_JAR);
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed > 0 ? 1 : 0);
