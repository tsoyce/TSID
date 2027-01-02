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
 *     входит сам, в чужой — больше нет;
 *   · (5.9) портал получает своё слово для итоговой ступени человека, а нет
 *     такого — ближайшее снизу; без своих ролей — слаги как раньше; карта
 *     ролей миграцией 034 становится словами портала; ступень слова меняется
 *     только по лестнице;
 *   · (5.10) владелец организации открывает её раздел: свою — да, чужую — нет,
 *     опасную зону и чужие порталы — нет; без порталов попадает в свою
 *     организацию, а не в сводку установки; списки выдачи показывают только
 *     роли ниже ступени выдающего;
 *   · (5.11) у роли портала нет сетки прав и права в SSO через форму не
 *     принимаются; ступень выбирается из лестницы, не выше потолка этажа; у
 *     системной роли сетка свёрнута;
 *   · (5.22) в карточке человека роль выдаётся «где + что»: система,
 *     организация или портал; роль уместна там и ниже ступени выдающего;
 *   · (5.56) тестера, аудитора, поддержку и главного администратора портал
 *     получает по имени, а не по числу; главного администратора портала выдаёт
 *     только владелец; «Кто с ролями» показывает все выдачи старше участника;
 *   · (5.23) роль на организацию вписывает в состав, уход из состава снимает
 *     её ступени; (5.24) роль на портал открывает вход, «Убрать» снимает роли
 *     портала, блокировка сильнее ступени.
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
    ok(Ladder::refusal(70, 70, Scope::client(1)) !== null, 'администратор портала не выдаёт администратора портала');
    ok(Ladder::refusal(70, 60, Scope::client(1)) === null, 'а редактора — выдаёт');
    ok(Ladder::refusal(99, 80, Scope::client(1)) !== null, 'выше потолка портала (70) не выдаёт даже владелец');
    ok(Ladder::refusal(99, 91, Scope::system()) === null, 'владелец выдаёт главного администратора');
    ok(Ladder::refusal(91, 91, Scope::system()) !== null, 'главный администратор главного администратора — нет');
    ok(Ladder::refusal(90, 80, Scope::org(1)) === null, 'администратор SSO делает владельца организации');
    ok(Ladder::refusal(90, 81, Scope::org(1)) !== null, 'но выше 80 в организации — никто');

    echo "\n── Уровни ролей стоят на ступенях ──\n";
    $adminRole = Role::findBySlug('admin');
    $auditorRole = Role::findBySlug('auditor');
    ok((int)$adminRole['access_level'] === 90, 'Администратор — 90, «Администратор SSO»', (string)$adminRole['access_level']);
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

    echo "\n── Администратор SSO: ниже себя — да, равного — нет ──\n";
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
    ok(\App\Models\Org::roleOf($org, $vasya) === 'owner', 'владельца организации (80) администратор SSO назначает');

    echo "\n── Администратор портала: приглашения и флаги доверия ──\n";
    $pa = $person('portal');
    Role::assignScoped($pa, (int)Role::clientAdmin()['id'], Scope::client($a));
    $editorId = Role::create($a, 'editor', 'Редактор');
    Role::setLevel($editorId, 60);
    $roles[] = $editorId;
    $login('portal', $PORTAL_JAR);
    [$st, $inv] = http('GET', SSO . "/admin/clients/$a/invites", [], [], $PORTAL_JAR);
    ok($st === 200, 'администратор портала открывает приглашения', "код $st");
    $count = static fn(): int => (int)DB::val('SELECT COUNT(*) FROM {invites} WHERE client_id = ?', [$a]);
    $was = $count();
    http('POST', SSO . "/admin/clients/$a/action", ['_csrf' => csrfOf($inv), 'action' => 'create_invite',
        'invite_role' => (int)Role::clientAdmin()['id'], 'invite_uses' => 50, 'invite_days' => 7], [], $PORTAL_JAR);
    ok($count() === $was, 'приглашение с ролью администратора портала не создаётся');
    http('POST', SSO . "/admin/clients/$a/action", ['_csrf' => csrfOf($inv), 'action' => 'create_invite',
        'invite_role' => $editorId, 'invite_uses' => 1, 'invite_days' => 7], [], $PORTAL_JAR);
    ok($count() === $was + 1, 'с ролью редактора — создаётся');

    [, $req] = http('GET', SSO . "/admin/clients/$a/req", [], [], $PORTAL_JAR);
    http('POST', SSO . "/admin/clients/$a/update", ['_csrf' => csrfOf($req), 'name' => 'Лестница ' . $stamp,
        'base_url' => "https://ladder-$stamp.example", 'same_site_family' => 1, 'is_active' => 1], [], $PORTAL_JAR);
    $row = DB::row('SELECT is_trusted, same_site_family FROM {clients} WHERE id = ?', [$a]);
    ok((int)$row['same_site_family'] === 0, 'тихий вход администратор портала сам не включает');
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
    /* И строка без роли: с 5.24 роль портала сама открывает вход, поэтому
       личный доступ миграции проверяем там, где роли нет. */
    [$bare] = Client::create(['name' => 'Без роли ' . $stamp, 'slug' => 'ladder-b-' . $stamp,
        'base_url' => "https://ladder-b-$stamp.example", 'redirect_uris' => ["https://ladder-b-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-b-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'invite']);
    $bare = (int)$bare;
    $clients[] = $bare;
    DB::insert('org_client_access', ['org_id' => $fo, 'client_id' => $bare, 'role_id' => null,
        'granted_by' => null, 'created_at' => now()]);
    (require __DIR__ . '/../migrations/033_org_access.php')();
    ok((\App\Models\Access::get($m1, $foreign)['status'] ?? null) === 'active','участник получил личный доступ');
    ok((\App\Models\Access::get($m1, $bare)['status'] ?? null) === 'active', 'и туда, где роли не было');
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
    echo "\n── Слово портала (5.9) ──\n";
    $vocab = ['seller' => 20, 'editor' => 60, 'owner' => 70];
    ok(Ladder::words($vocab, 80, []) === ['owner'], 'администратор организации получает старшее слово портала');
    ok(Ladder::words($vocab, 65, []) === ['editor'], 'нет слова на ступень — ближайшее снизу');
    ok(Ladder::words(['editor' => 60], 20, []) === [], 'нет слова не выше ступени — список пуст');
    ok(Ladder::words(['seller' => 20, 'buyer' => 20], 20, ['buyer']) === ['buyer'],
        'прямо выданное слово вытесняет выведенное той же ступени');
    ok(Ladder::words($vocab, 90, ['seller']) === ['seller', 'owner'], 'выданное ниже — и слово своей ступени');
    ok(Ladder::words($vocab, 90, ['ghost']) === ['owner'], 'чужое слово не уходит');

    [$w] = Client::create(['name' => 'Магазин ' . $stamp, 'slug' => 'ladder-w-' . $stamp,
        'base_url' => "https://ladder-w-$stamp.example", 'redirect_uris' => ["https://ladder-w-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-w-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'open']);
    $w = (int)$w;
    $clients[] = $w;
    $wo = \App\Models\Org::create('Вася и сыновья ' . $stamp, null, null);
    $orgs[] = $wo;
    DB::update('clients', ['org_id' => $wo], 'id = ?', [$w]);
    \App\Core\AccessResolver::forget();
    $seller = Role::create($w, 'seller', 'Продавец');
    Role::setLevel($seller, 20);
    $ownerWord = Role::create($w, 'owner', 'Хозяин');
    Role::setLevel($ownerWord, 70);
    $uncle = $person('uncle');
    Role::assignScoped($uncle, (int)Role::findBySlug('org_owner')['id'], Scope::org($wo));
    $claim = User::rolesClaim($uncle, $w);
    $lvl = AccessLevel::forClient(User::find($uncle), $w);
    ok($claim === ['owner'] && $lvl >= 70, 'владелец организации приезжает в её портал со словом owner',
        json_encode($claim) . " / $lvl");
    $buyer = $person('buyer');
    ok(User::rolesClaim($buyer, $w) === ['seller'], 'обычный человек — со словом своей ступени',
        json_encode(User::rolesClaim($buyer, $w)));
    ok(User::rolesClaim($uncle, $a) !== ['owner'], 'в чужом портале его слово не действует');

    [$l] = Client::create(['name' => 'Без слов ' . $stamp, 'slug' => 'ladder-l-' . $stamp,
        'base_url' => "https://ladder-l-$stamp.example", 'redirect_uris' => ["https://ladder-l-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-l-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'open']);
    $l = (int)$l;
    $clients[] = $l;
    ok(in_array('user', User::rolesClaim($buyer, $l), true), 'портал без своих ролей получает слаги как раньше');

    /* Строки карты, записанные до 5.9. */
    DB::insert('client_role_map', ['client_id' => $l, 'role_id' => (int)$adminRole['id'],
        'external_name' => 'boss', 'created_at' => now()]);
    DB::insert('client_role_map', ['client_id' => $l, 'role_id' => (int)Role::findBySlug('user')['id'],
        'external_name' => 'member', 'created_at' => now()]);
    (require __DIR__ . '/../migrations/034_portal_words.php')();
    $boss = Role::findBySlug('boss', $l);
    ok($boss !== null && (int)$boss['access_level'] === 70, 'admin → boss стал словом портала на 70, не на 90',
        (string)($boss['access_level'] ?? 'нет'));
    ok((int)(Role::findBySlug('member', $l)['access_level'] ?? 0) === 20, 'user → member — на 20');
    ok(DB::all('SELECT role_id FROM {role_permissions} WHERE role_id = ?', [(int)($boss['id'] ?? 0)]) === [],
        'прав SSO слово не получило');
    ok((int)DB::val('SELECT COUNT(*) FROM {client_role_map}') === 0, 'карта пуста');
    ok(User::rolesClaim($admin, $l) === ['boss'], 'администратор SSO приезжает boss, как по карте',
        json_encode(User::rolesClaim($admin, $l)));
    ok(User::rolesClaim($buyer, $l) === ['member'], 'остальные — member, как по карте');

    echo "\n── Роли по имени, а не по числу (5.56) ──\n";
    $v = ['global_admin' => 70, 'admin' => 70, 'moderator' => 55, 'admin_tester' => 50, 'user' => 20];
    foreach ([20 => 'user', 50 => 'user', 55 => 'moderator', 60 => 'moderator', 70 => 'admin', 90 => 'admin'] as $n => $word) {
        ok(Ladder::words($v, $n, []) === [$word], "ступень $n без своей роли — $word", json_encode(Ladder::words($v, $n, [])));
    }
    ok(Ladder::words(['admin' => 70, 'admin_tester' => 20, 'user' => 20], 20, []) === ['user'],
        'тестер на двадцатке не достаётся обычному человеку');
    ok(Ladder::words($v, 50, [], ['auditor']) === ['user'], 'аудитор SSO тестером не становится');
    /* v5.56.1: портал подключали до v4.61, и его «admin» остался на двадцатке — первым в списке. */
    ok(Ladder::words(['moderator' => 55, 'admin' => 20, 'user' => 20], 20, []) === ['user'],
        '«admin» на ступени обычного человека не достаётся каждому', json_encode(Ladder::words(['moderator' => 55, 'admin' => 20, 'user' => 20], 20, [])));
    ok(Ladder::words(['admin' => 20, 'user' => 20], 20, ['admin']) === ['admin'], 'а выданный прямо — остаётся');
    ok(Ladder::words(['admin' => 60, 'user' => 20], 60, []) === ['admin'], 'ступень, выбранная владельцем, работает как раньше');
    ok(Ladder::words($v, 50, [], ['support']) === ['user'], 'поддержка — тоже');
    ok(Ladder::words($v, 50, ['admin_tester']) === ['admin_tester'], 'кому тестера выдали, тот тестер');
    ok(Ladder::words($v + ['auditor' => 50], 50, [], ['auditor']) === ['auditor'], 'аудитор SSO — аудитор и на портале');
    ok(Ladder::words($v, 91, [], ['chief']) === ['global_admin'], 'главный администратор — главным и приезжает');
    ok(Ladder::words(['superadmin' => 70, 'user' => 20], 90, []) === ['superadmin'],
        'у портала один администратор, как его ни зови, — слово обычное');
    ok(Ladder::words(['viewer' => 50, 'user' => 20], 60, []) === ['viewer'], 'наблюдатель выводится, как раньше');
    foreach (['admin_tester' => 50, 'blog.tester' => 50, 'auditor' => 50, 'tech_support' => 50, 'global_admin' => 70,
        'owner' => 70, 'editor' => 60, 'protester' => 20, 'seller' => 20] as $slug => $n) {
        ok(\App\Core\RoleCatalog::levelForIncoming($slug) === $n, "портал прислал $slug — $n",
            (string)\App\Core\RoleCatalog::levelForIncoming($slug));
    }
    ok(\App\Core\RoleCatalog::named('org_owner') === null, 'org_owner — организация, а не главный администратор');

    [$n] = Client::create(['name' => 'Слова ' . $stamp, 'slug' => 'ladder-n-' . $stamp,
        'base_url' => "https://ladder-n-$stamp.example", 'redirect_uris' => ["https://ladder-n-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-n-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'open']);
    $n = (int)$n;
    $clients[] = $n;
    $words = [];
    foreach (['global_admin' => 70, 'admin' => 20, 'admin_tester' => 20, 'auditor' => 50, 'user' => 20] as $slug => $lv) {
        $words[$slug] = Role::create($n, $slug, $slug);
        Role::setLevel($words[$slug], $lv);
    }
    (require __DIR__ . '/../migrations/039_nine_roles.php')();
    ok((int)Role::find($words['admin_tester'])['access_level'] === 50, 'миграция поднимает тестера с двадцатки на 50');
    ok((int)Role::find($words['admin'])['access_level'] === 70, 'и администратора, застрявшего на двадцатке, — на 70');
    ok((int)Role::find($words['user'])['access_level'] === 20, 'а участника — нет');
    ok(User::rolesClaim($buyer, $n) === ['user'], 'обычный человек — user', json_encode(User::rolesClaim($buyer, $n)));
    ok(User::rolesClaim($auditor, $n) === ['auditor'], 'аудитор SSO — auditor', json_encode(User::rolesClaim($auditor, $n)));
    ok(User::rolesClaim($admin, $n) === ['admin'], 'администратор SSO — admin, не global_admin',
        json_encode(User::rolesClaim($admin, $n)));
    $chief = $person('chief');
    Role::assignScoped($chief, (int)Role::findBySlug('superadmin')['id'], Scope::system());
    ok(User::rolesClaim($chief, $n) === ['global_admin'], 'главный администратор — global_admin',
        json_encode(User::rolesClaim($chief, $n)));
    ok(Ladder::mayGrant($admin, Role::find($words['global_admin']), Scope::client($n)) !== null,
        'главного администратора портала администратор SSO не выдаёт');
    ok(Ladder::mayGrant($chief, Role::find($words['global_admin']), Scope::client($n)) !== null, 'и главный — равного — тоже');
    ok(Ladder::mayGrant($admin, Role::find($words['admin']), Scope::client($n)) === null, 'обычного — выдаёт');
    ok(Ladder::mayGrant($admin, $ownerRow = Role::find($ownerWord), Scope::client($w)) === null,
        'где администратор один, он и зовётся owner, — выдаёт', (string)$ownerRow['slug']);
    ok(!in_array('global_admin', array_column(array_filter(\App\Core\RoleOffer::grantable(Scope::client($n), $admin)), 'slug'), true),
        'и в списке выдачи его не видит');
    [$st] = bearer('POST', SSO . "/api/v1/users/$vPub/roles", $tok, ['role_id' => $words['global_admin'],
        'scope' => 'client', 'client_id' => (string)Client::find($n)['client_id']]);
    ok($st === 403 && $grants($vasya, $words['global_admin']) === 0, 'токен roles:write — тоже не выдаёт', "код $st");

    echo "\n── Кто с ролями (5.56) ──\n";
    Role::assignScoped($buyer, $words['admin_tester'], Scope::client($n), $admin);
    $staff = Role::staff();
    $of = static fn(int $uid): array => array_values(array_filter($staff, static fn(array $g): bool => (int)$g['user_id'] === $uid));
    $line = $of($buyer)[0] ?? [];
    ok(($line['job'] ?? '') === 'tester' && ($line['place_name'] ?? '') === 'Слова ' . $stamp && (int)($line['granted_by'] ?? 0) === $admin,
        'строка: тестер, где, кто выдал', json_encode($line, JSON_UNESCAPED_UNICODE));
    ok(($of($uncle)[0]['job'] ?? '') === 'admin' && ($of($uncle)[0]['place'] ?? '') === 'org:' . $wo, 'org_owner — администратор организации');
    ok(($staff[0]['job'] ?? '') === 'owner'
        && count(array_filter($staff, static fn(array $g): bool => (int)$g['user_id'] === (int)$staff[0]['user_id'] && $g['place'] === 'system:0')) === 1,
        'первым — владелец, и одной строкой');
    /* v5.56.2: человек — одна строка, сколько бы ролей у него ни было, и
       считаются люди, а не выдачи. */
    [$second] = Client::create(['name' => 'Вторые ' . $stamp, 'slug' => 'ladder-n2-' . $stamp,
        'base_url' => "https://ladder-n2-$stamp.example", 'redirect_uris' => ["https://ladder-n2-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-n2-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 1, 'access_policy' => 'open']);
    $clients[] = (int)$second;
    $cadm = (int)Role::clientAdmin()['id'];
    $before = Role::usersCount($cadm);
    Role::assignScoped($buyer, $cadm, Scope::client($n), $admin);
    Role::assignScoped($buyer, $cadm, Scope::client((int)$second), $admin);
    ok(Role::usersCount($cadm) === $before + 1, 'роль в двух порталах у одного человека — один человек', $before . ' → ' . Role::usersCount($cadm));
    $login('admin', $JAR);
    [, $page] = http('GET', SSO . '/admin/roles/people');
    ok(substr_count($page, "/admin/users/$buyer/roles") === 1 && str_contains($page, 'Слова ' . $stamp) && str_contains($page, 'Вторые ' . $stamp),
        'в «Кто с ролями» человек — одной строкой, со всеми местами', (string)substr_count($page, "/admin/users/$buyer/roles"));
    Role::revokeScoped($buyer, $cadm, Scope::client($n));
    Role::revokeScoped($buyer, $cadm, Scope::client((int)$second));
    /* Портал переименовал роль: заведённая идёт следом, правленная руками — нет. */
    $store = new ReflectionMethod(\App\Core\PortalManifest::class, 'storeRoles');
    $store->invoke(null, $n, [['slug' => 'admin_tester', 'title' => 'Только чтение'], ['slug' => 'auditor', 'title' => 'Проверяющий']]);
    DB::run('UPDATE {roles} SET name = ? WHERE id = ?', ['Только чтение', $words['admin_tester']]);
    DB::run('UPDATE {roles} SET name = ? WHERE id = ?', ['Наш аудитор', $words['auditor']]);
    $store->invoke(null, $n, [['slug' => 'admin_tester', 'title' => 'Тестер'], ['slug' => 'auditor', 'title' => 'Аудитор']]);
    ok((string)Role::find($words['admin_tester'])['name'] === 'Тестер', 'новое название портала доходит до заведённой роли');
    ok((string)Role::find($words['auditor'])['name'] === 'Наш аудитор', 'а названная руками остаётся как есть');
    DB::run('UPDATE {roles} SET name = ? WHERE id = ?', ['Администратор (только чтение)', $words['admin_tester']]);
    (require __DIR__ . '/../migrations/040_role_titles.php')();
    ok((string)Role::find($words['admin_tester'])['name'] === 'Тестер', 'миграция 040 поправляет оставшееся прежнее название');
    ok($of($vasya) !== [] && array_filter($staff, static fn(array $g): bool => $g['job'] === 'member') === [], 'участников в списке нет');
    $login('admin', $JAR);
    [$st, $page] = http('GET', SSO . '/admin/roles/people?job=tester');
    ok($st === 200 && str_contains($page, "/admin/users/$buyer/roles") && !str_contains($page, "/admin/users/$uncle/roles"),
        'страница открывается, фильтр по роли работает', "код $st");
    /* Право roles.read — галочка, её могут выдать и администратору портала;
       границу «вся установка» держит не она. */
    $pc = Role::clientAdmin();
    $pcPerms = Role::permissions((int)$pc['id']);
    Role::setPermissions((int)$pc['id'], array_merge($pcPerms, ['roles.read']));
    [$st] = http('GET', SSO . '/admin/roles/people', [], [], $PORTAL_JAR);
    Role::setPermissions((int)$pc['id'], $pcPerms);
    ok($st === 403, 'администратору портала список всей установки не открыт', "код $st");
    Role::revokeScoped($buyer, $words['admin_tester'], Scope::client($n));

    echo "\n── Ступень слова — по лестнице (5.9) ──\n";
    /* Админу портала даём право правки ролей на время проверки: само право —
       галочка, а «на ком и до какой ступени» держит лестница. */
    $ca = Role::clientAdmin();
    $caPerms = Role::permissions((int)$ca['id']);
    Role::setPermissions((int)$ca['id'], array_values(array_unique(array_merge($caPerms, ['roles.read', 'roles.write']))));
    $keeper = $person('keeper');
    Role::assignScoped($keeper, (int)$ca['id'], Scope::client($w));
    $kJar = sys_get_temp_dir() . '/ladder-keeper.txt';
    @unlink($kJar);
    $login('keeper', $kJar);
    [$st, $wr] = http('GET', SSO . "/admin/clients/$w/roles", [], [], $kJar);
    ok($st === 200 && str_contains($wr, 'name="level"'), 'список ступеней виден', "код $st");
    $setLevel = static function (int $rid, int $to) use ($w, $wr, $kJar): int {
        http('POST', SSO . "/admin/clients/$w/action", ['_csrf' => csrfOf($wr), 'action' => 'role_level',
            'role_id' => $rid, 'level' => $to], [], $kJar);
        return (int)Role::find($rid)['access_level'];
    };
    ok($setLevel($seller, 50) === 50, 'слово ниже себя ставится на ступень ниже себя');
    ok($setLevel($seller, 70) === 50, 'на свою ступень — нет');
    ok($setLevel($ownerWord, 55) === 70, 'слово выше себя не опускается');
    ok($setLevel($seller, 25) === 50, 'не ступень лестницы — нет');
    @unlink($kJar);
    echo "\n── Раздел организации — её владельцу (5.10) ──\n";
    $lone = \App\Models\Org::create('Без порталов ' . $stamp, null, null);
    $orgs[] = $lone;
    $uJar = sys_get_temp_dir() . '/ladder-uncle.txt';
    @unlink($uJar);
    $login('uncle', $uJar);
    [$st, $list] = http('GET', SSO . '/admin/orgs', [], [], $uJar);
    ok($st === 200 && str_contains($list, 'Вася и сыновья ' . $stamp) && !str_contains($list, 'Лестница доступ ' . $stamp),
        'в списке организаций владелец видит свою, а не чужие', "код $st");
    ok(!str_contains($list, 'data-modal-open="org-modal"'), 'и не заводит новые');
    [$st] = http('GET', SSO . "/admin/orgs/$wo", [], [], $uJar);
    ok($st === 200, 'свою организацию открывает', "код $st");
    [$st] = http('GET', SSO . "/admin/orgs/$fo", [], [], $uJar);
    ok($st === 403, 'чужую — нет', "код $st");
    [$st] = http('GET', SSO . "/admin/orgs/$wo/danger", [], [], $uJar);
    ok($st === 403, 'опасная зона — не его', "код $st");
    [$st, $wPeople] = http('GET', SSO . "/admin/orgs/$wo/people", [], [], $uJar);
    ok($st === 200 && str_contains($wPeople, 'name="email"') && str_contains($wPeople, '<option value="admin"')
        && !str_contains($wPeople, '<option value="owner"'),
        'состав ведёт сам, но владельца себе равного не назначает', "код $st");
    http('POST', SSO . "/admin/orgs/$wo/action", ['_csrf' => csrfOf($wPeople), 'action' => 'project_detach',
        'client_id' => $w], [], $uJar);
    ok((int)DB::val('SELECT org_id FROM {clients} WHERE id = ?', [$w]) === $wo, 'свой портал от организации не отсоединяет');
    http('POST', SSO . "/admin/orgs/$wo/action", ['_csrf' => csrfOf($wPeople), 'action' => 'rename',
        'name' => 'Вася и внуки ' . $stamp, 'active_present' => 1], [], $uJar);
    ok(DB::val('SELECT name FROM {orgs} WHERE id = ?', [$wo]) === 'Вася и внуки ' . $stamp
        && (int)DB::val('SELECT is_active FROM {orgs} WHERE id = ?', [$wo]) === 1,
        'название меняет, а организацию этим не выключает');
    [, $wProj] = http('GET', SSO . "/admin/orgs/$wo/projects", [], [], $uJar);
    ok(!str_contains($wProj, 'value="project_attach"'), 'ничьи порталы себе не присоединяет');
    @unlink($uJar);

    /* Админ организации (75): orgs.read есть, orgs.write — нет. Право
       спрашивается в области этой организации, а не суммой всех выдач. */
    $deputy = $person('deputy');
    Role::assignScoped($deputy, (int)Role::findBySlug('org_admin')['id'], Scope::org($wo));
    Role::assignScoped($deputy, (int)Role::findBySlug('org_owner')['id'], Scope::org($lone));
    $dJar = sys_get_temp_dir() . '/ladder-deputy.txt';
    @unlink($dJar);
    $login('deputy', $dJar);
    [$st, $dOver] = http('GET', SSO . "/admin/orgs/$wo", [], [], $dJar);
    http('POST', SSO . "/admin/orgs/$wo/action", ['_csrf' => csrfOf($dOver), 'action' => 'rename',
        'name' => 'Захват ' . $stamp], [], $dJar);
    ok($st === 200 && DB::val('SELECT name FROM {orgs} WHERE id = ?', [$wo]) === 'Вася и внуки ' . $stamp,
        'администратор организации её не переименовывает правом владельца другой', "код $st");
    @unlink($dJar);

    $loner = $person('loner');
    Role::assignScoped($loner, (int)Role::findBySlug('org_owner')['id'], Scope::org($lone));
    $lJar = sys_get_temp_dir() . '/ladder-loner.txt';
    @unlink($lJar);
    $login('loner', $lJar);
    [$st, , $to] = http('GET', SSO . '/admin', [], [], $lJar);
    ok($st === 302 && str_ends_with($to, "/admin/orgs/$lone"), 'без порталов — в свою организацию, а не в сводку', "$st $to");
    [$st] = http('GET', SSO . "/admin/orgs/$lone", [], [], $lJar);
    ok($st === 200, 'и она открывается', "код $st");
    [$st, $uList] = http('GET', SSO . '/admin/users', [], [], $lJar);
    ok($st === 200 && !str_contains($uList, "ladder-plain-$stamp"), 'чужих людей в списке не видит', "код $st");
    @unlink($lJar);

    echo "\n── Выдают только то, что по чину (5.10) ──\n";
    $offerSys = array_column(\App\Core\RoleOffer::grantable(Scope::system(), $admin), 'access_level', 'slug');
    ok(isset($offerSys['auditor']) && max($offerSys) < 90, 'администратору SSO к выдаче — только роли ниже 90',
        json_encode($offerSys));
    $offerPortal = array_column(\App\Core\RoleOffer::grantable(Scope::client($a), $pa), 'slug');
    ok(in_array('editor', $offerPortal, true) && !in_array('client_admin', $offerPortal, true),
        'администратору портала — редактор есть, администратора портала нет', json_encode($offerPortal));
    echo "\n── Карточка роли: ступень впереди, сетка — тонкая настройка (5.11) ──\n";
    $sa = $person('sa');
    Role::assignScoped($sa, (int)Role::findBySlug('superadmin')['id'], Scope::system());
    $sJar = sys_get_temp_dir() . '/ladder-sa.txt';
    @unlink($sJar);
    $login('sa', $sJar);
    [$st, $pCard] = http('GET', SSO . "/admin/roles/$seller", [], [], $sJar);
    ok($st === 200 && !str_contains($pCard, 'data-area=') && !str_contains($pCard, 'name="perms[]"'),
        'у роли портала сетки прав нет', "код $st");
    ok(str_contains($pCard, '<option value="70"') && !str_contains($pCard, '<option value="90"')
        && !str_contains($pCard, '<option value="65"'),
        'ступени — лестницей и не выше потолка портала');
    http('POST', SSO . "/admin/roles/$seller/permissions", ['_csrf' => csrfOf($pCard),
        'perms' => ['users.read', 'users.write'], 'access_level' => '60'], [], $sJar);
    ok(Role::permissions($seller) === [] && (int)Role::find($seller)['access_level'] === 60,
        'ступень сохраняется, а права SSO роли портала — нет', json_encode(Role::permissions($seller)));
    http('POST', SSO . "/admin/roles/$seller/permissions", ['_csrf' => csrfOf($pCard),
        'access_level' => '65'], [], $sJar);
    ok((int)Role::find($seller)['access_level'] === 60, 'число не со ступени не сохраняется');
    [$st, $aCard] = http('GET', SSO . '/admin/roles/' . (int)$auditorRole['id'], [], [], $sJar);
    ok($st === 200 && str_contains($aCard, '<details class="bento-card col-12 disclosure">')
        && str_contains($aCard, 'data-area='), 'у системной роли сетка есть, но свёрнута', "код $st");
    @unlink($sJar);

    echo "\n── Выдача: человек + ступень + где (5.22) ──\n";
    $who = $person('where');
    [$st, $wCard] = http('GET', SSO . "/admin/users/$who/roles");
    ok($st === 200 && str_contains($wCard, 'name="where"') && str_contains($wCard, 'value="org:' . $org . '"')
        && str_contains($wCard, 'value="client:' . $a . '"'), 'в карточке выбор места: система, организации, порталы', "код $st");
    ok((bool)preg_match('~<option value="' . $editorId . '" data-for="[^"]*client:' . $a . '[^"]*"~', $wCard),
        'роль портала знает, где она есть');
    ok(!preg_match('~<option value="' . (int)$adminRole['id'] . '" data-for~', $wCard), 'роли своей ступени в списке нет');
    $scopeOf = static fn(int $uid, int $rid): array => DB::all(
        'SELECT scope_type, scope_id FROM {user_roles} WHERE user_id = ? AND role_id = ?', [$uid, $rid]);
    $wCsrf = csrfOf($wCard);
    http('POST', SSO . "/admin/users/$who/roles", ['_csrf' => $wCsrf, 'action' => 'assign',
        'where' => 'client:' . $a, 'role_id' => $editorId]);
    $got = $scopeOf($who, $editorId);
    ok(count($got) === 1 && $got[0]['scope_type'] === 'client' && (int)$got[0]['scope_id'] === $a,
        'роль портала выдана в этом портале', json_encode($got));
    $orgAud = Role::findBySlug('org_auditor');
    http('POST', SSO . "/admin/users/$who/roles", ['_csrf' => $wCsrf, 'action' => 'assign',
        'where' => 'org:' . $org, 'role_id' => (int)$orgAud['id']]);
    $got = $scopeOf($who, (int)$orgAud['id']);
    ok(count($got) === 1 && $got[0]['scope_type'] === 'org' && (int)$got[0]['scope_id'] === $org,
        'аудитор организации — в её области', json_encode($got));
    ok((bool)DB::val('SELECT 1 FROM {org_members} WHERE org_id = ? AND user_id = ?', [$org, $who]),
        'и человек вошёл в её состав');
    http('POST', SSO . "/admin/users/$who/roles", ['_csrf' => $wCsrf, 'action' => 'assign',
        'where' => 'system', 'role_id' => $editorId]);
    ok(count($scopeOf($who, $editorId)) === 1, 'роль портала на всю систему подменой поля не выдаётся');
    http('POST', SSO . "/admin/users/$who/roles", ['_csrf' => $wCsrf, 'action' => 'assign',
        'where' => 'system', 'role_id' => (int)$adminRole['id']]);
    ok($scopeOf($who, (int)$adminRole['id']) === [], 'роль своей ступени подделкой формы — тоже');

    echo "\n── Ступень на организацию и есть членство (5.23) ──\n";
    $mo = \App\Models\Org::create('Состав ' . $stamp, null, null);
    $orgs[] = $mo;
    $mm = $person('mm');
    $member = static fn(int $o, int $uid): bool =>
        (bool)DB::val('SELECT 1 FROM {org_members} WHERE org_id = ? AND user_id = ?', [$o, $uid]);
    Role::assignScoped($mm, (int)Role::findBySlug('org_auditor')['id'], Scope::org($mo));
    ok($member($mo, $mm), 'роль на организацию вписывает в состав, каким бы путём ни выдали');
    \App\Models\Org::addMember($mo, $mm, 'owner', null);
    \App\Models\Org::removeMember($mo, $mm);
    ok(DB::val("SELECT COUNT(*) FROM {user_roles} WHERE user_id = ? AND scope_type = 'org' AND scope_id = ?",
        [$mm, $mo]) == 0, 'убранный из состава теряет и ступени на организацию');
    ok(Ladder::levelIn($mm, Scope::org($mo)) === 0, 'и распоряжаться ей больше не может');
    Role::assignScoped($mm, (int)Role::findBySlug('org_auditor')['id'], Scope::org($mo));
    DB::run('DELETE FROM {org_members} WHERE org_id = ? AND user_id = ?', [$mo, $mm]);
    (require __DIR__ . '/../migrations/035_org_membership.php')();
    ok($member($mo, $mm), 'миграция 035 вписывает в состав тех, у кого есть роль на организацию');

    echo "\n── Ступень на портал и есть доступ (5.24) ──\n";
    [$ip] = Client::create(['name' => 'По приглашению ' . $stamp, 'slug' => 'ladder-i-' . $stamp,
        'base_url' => "https://ladder-i-$stamp.example", 'redirect_uris' => ["https://ladder-i-$stamp.example/cb"],
        'post_logout_uris' => ["https://ladder-i-$stamp.example/"], 'backchannel_uri' => null,
        'is_trusted' => 0, 'access_policy' => 'invite']);
    $ip = (int)$ip;
    $clients[] = $ip;
    $ipEditor = Role::create($ip, 'editor', 'Редактор');
    Role::setLevel($ipEditor, 60);
    $roles[] = $ipEditor;
    $status = static fn(int $uid): ?string =>
        ($v = DB::val('SELECT status FROM {user_client_access} WHERE user_id = ? AND client_id = ?', [$uid, $ip])) === null ? null : (string)$v;
    $ed = $person('ed');
    ok(\App\Models\Access::resolveForLogin($ed, Client::find($ip)) === 'denied', 'без ступени в портал по приглашению не пускают');
    Role::assignScoped($ed, $ipEditor, Scope::client($ip));
    ok($status($ed) === 'active', 'роль на портал открывает вход');
    $req = $person('req');
    \App\Models\Access::grant($req, $ip, null, 'pending');
    Role::assignScoped($req, $ipEditor, Scope::client($ip));
    ok($status($req) === 'active', 'и одобряет заявку');
    $bl = $person('bl');
    \App\Models\Access::grant($bl, $ip, null, 'blocked');
    Role::assignScoped($bl, $ipEditor, Scope::client($ip));
    ok($status($bl) === 'blocked', 'блокировка сильнее ступени');
    \App\Models\Access::remove($ed, $ip);
    ok($status($ed) === null && $grants($ed, $ipEditor) === 0, '«Убрать» из портала снимает и его роли');
    Role::assignScoped($ed, $ipEditor, Scope::client($ip));
    DB::run('DELETE FROM {user_client_access} WHERE user_id = ? AND client_id = ?', [$ed, $ip]);
    (require __DIR__ . '/../migrations/036_portal_entry.php')();
    ok($status($ed) === 'active' && $status($bl) === 'blocked', 'миграция 036 открывает вход по ступени, блокировку не трогает');
} finally {
    foreach ($tokens as $t) DB::run('DELETE FROM {api_tokens} WHERE id = ?', [$t]);
    foreach ($orgs as $o) if (\App\Models\Org::find($o)) \App\Models\Org::purge($o);
    foreach ($clients as $cid) Client::purge($cid);
    foreach ($people as $uid) User::purge($uid);
    foreach ($roles as $rid) if (Role::find($rid)) Role::delete($rid);
    if (isset($ca, $caPerms)) Role::setPermissions((int)$ca['id'], $caPerms);
    @unlink($JAR);
    @unlink($PORTAL_JAR);
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed > 0 ? 1 : 0);
