<?php
/**
 * POST /people (v5.54): портал своим секретом спрашивает свежие данные людей.
 * Смысл проверок — кого он НЕ должен получить: чужих, закрытых, удалённых.
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Models\Client;
use App\Models\User;

const SSO = 'http://localhost:8710';
$JAR = sys_get_temp_dir() . '/people-probe.txt';
@unlink($JAR);
$passed = 0; $failed = 0;

$portal = static function (string $slug, array $scopes): array {
    DB::run('DELETE FROM {clients} WHERE slug = ?', [$slug]);
    return Client::create([
        'name' => 'Проба людей', 'slug' => $slug, 'base_url' => 'https://' . $slug . '.example',
        'redirect_uris' => ['https://' . $slug . '.example/cb'], 'post_logout_uris' => [],
        'backchannel_uri' => null, 'allowed_scopes' => $scopes, 'is_trusted' => 1, 'access_policy' => 'open',
    ]);
};
[$dbId, $clientId, $secret] = $portal('people-own', ['openid', 'profile']);
[$otherId, $otherClient, $otherSecret] = $portal('people-other', ['openid', 'profile', 'email']);

$person = static function (string $name, string $status = 'active'): array {
    $email = 'people-' . $name . '@test.local';
    DB::run('DELETE FROM {users} WHERE email = ?', [$email]);
    $id = User::create(['email' => $email, 'login' => 'people-' . $name, 'first_name' => $name, 'last_name' => 'Проба',
        'password_hash' => 'x', 'status' => $status, 'email_verified_at' => now()]);
    return User::find($id);
};
$access = static fn(array $user, int $client, string $status = 'active', ?string $login = '2026-01-01 00:00:00') => DB::insert('user_client_access',
    ['user_id' => (int)$user['id'], 'client_id' => $client, 'status' => $status, 'last_login_at' => $login]);

$own = $person('own');         $access($own, $dbId);
$never = $person('never');     $access($never, $dbId, 'active', null);
$closed = $person('closed');   $access($closed, $dbId, 'revoked');
$blocked = $person('blocked', 'blocked'); $access($blocked, $dbId);
$stranger = $person('stranger'); $access($stranger, $otherId);
$all = implode(' ', array_column([$own, $never, $closed, $blocked, $stranger], 'public_id'));

DB::run('DELETE FROM {rate_limits}');
$ask = static function (string $subs, string $id, string $key): array {
    [$st, $body] = http('POST', SSO . '/people', ['sub' => $subs, 'client_id' => $id, 'client_secret' => $key]);
    return [$st, json_decode((string)$body, true) ?: []];
};

echo "── Кого портал видит ──\n";
[$st, $answer] = $ask($all, $clientId, $secret);
$people = array_column($answer['people'] ?? [], null, 'sub');
ok($st === 200 && isset($people[$own['public_id']]), 'свой человек в ответе', "status=$st");
ok(!isset($people[$never['public_id']]), 'доступ выдан, но человек не входил — его нет');
ok(!isset($people[$closed['public_id']]), 'доступ закрыт — его нет');
ok(!isset($people[$blocked['public_id']]), 'аккаунт заблокирован — его нет');
ok(!isset($people[$stranger['public_id']]), 'человек чужого портала — его нет');
ok(count($people) === 1, 'и больше никого', (string)count($people));

echo "\n── Что он видит ──\n";
$claims = $people[$own['public_id']] ?? [];
ok(($claims['given_name'] ?? '') === 'own' && ($claims['account_number'] ?? '') !== '', 'claims профиля на месте');
ok(!isset($claims['email']), 'scope email порталу не дан — почты нет');
[, $answer] = $ask($stranger['public_id'], $otherClient, $otherSecret);
ok(($answer['people'][0]['email'] ?? '') === $stranger['email'], 'порталу со scope email почта приходит');
User::update((int)$own['id'], ['first_name' => 'Новое']);
[, $answer] = $ask($own['public_id'], $clientId, $secret);
ok(($answer['people'][0]['given_name'] ?? '') === 'Новое', 'имя сменилось — ответ уже новый, без входа человека');

echo "\n── Кому не отвечаем ──\n";
[$st] = $ask($own['public_id'], $clientId, 'чужой');
ok($st === 401, 'неверный секрет', "status=$st");
[$st] = $ask('', $clientId, $secret);
ok($st === 400, 'пустой запрос', "status=$st");
[$st] = $ask(implode(' ', array_map(static fn(int $i): string => 'u' . $i, range(1, 101))), $clientId, $secret);
ok($st === 400, 'больше ста за раз', "status=$st");

foreach ([$own, $never, $closed, $blocked, $stranger] as $u) DB::run('DELETE FROM {users} WHERE id = ?', [(int)$u['id']]);
DB::run('DELETE FROM {clients} WHERE id IN (?, ?)', [$dbId, $otherId]);

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
