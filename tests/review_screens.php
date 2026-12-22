<?php
/**
 * Находки ревизии 22.12, третья часть (v5.47): экраны.
 *
 *   · «Выйти» в меню — выход сразу, без второго экрана;
 *   · на экране выхода без портала главная кнопка — «только здесь»;
 *   · «Запросы»: подробности по нажатию, одинаковые подряд — одной строкой;
 *   · «Реквизиты» — вкладками одной формы, ни одно поле не потеряно.
 *
 * Запуск: php tests/review_screens.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$jar = sys_get_temp_dir() . "/rs-$stamp.txt";
$uid = 0;
$cid = 0;

try {
    DB::run('DELETE FROM {rate_limits}');
    $email = "rs-$stamp@test.local";
    $uid = User::create(['email' => $email, 'first_name' => 'Проба', 'status' => 'active',
        'email_verified_at' => now(), 'password_hash' => password_hash('correct-horse-battery', PASSWORD_ARGON2ID)]);
    Role::assignScoped($uid, (int)Role::findBySlug('superadmin')['id'], App\Core\Scope::system());
    [$cid] = Client::create(['name' => 'Проба экранов', 'slug' => "rs-$stamp", 'base_url' => 'https://rs.example',
        'redirect_uris' => ['https://rs.example/cb'], 'post_logout_uris' => [], 'backchannel_uri' => null, 'is_trusted' => 0,
        'access_policy' => 'open', 'allowed_scopes' => ['openid']]);
    http('POST', SSO . '/login', ['_csrf' => csrfOf(http('GET', SSO . '/login', [], [], $jar)[1]), 'identity' => $email,
        'password' => 'correct-horse-battery'], [], $jar);

    echo "── Реквизиты портала ──\n";
    [$st, $req] = http('GET', SSO . "/admin/clients/$cid/req", [], [], $jar);
    preg_match_all('~data-tab-go="([a-z]+)"~', $req, $go);
    preg_match_all('~<section[^>]* data-tab="([a-z]+)"~', $req, $panes);
    ok($st === 200 && count($go[1]) === 5, 'пять вкладок', (string)$st);
    ok(array_diff($go[1], $panes[1]) === [] && array_diff($panes[1], $go[1]) === []
        && count($panes[1]) === substr_count($req, 'sect-card"'), 'у каждой вкладки есть раздел, у каждого раздела — вкладка');
    $form = (string)strstr($req, "/admin/clients/$cid/update");
    $form = substr($form, 0, (int)strpos($form, '</form>'));
    $lost = array_filter(['name', 'description', 'icon', 'org_id', 'base_url', 'redirect_uris', 'post_logout_uris', 'backchannel_uri',
        'access_policy', 'is_active', 'require_2fa', 'is_trusted', 'same_site_family', 'allow_offline', 'show_on_home', 'card_cover', 'slug'],
        static fn(string $n): bool => !str_contains($form, "name=\"$n\""));
    ok($lost === [], 'все поля — в одной форме', implode(', ', $lost));

    echo "\n── Запросы ──\n";
    DB::run('DELETE FROM {activity_log} WHERE user_id = ?', [$uid]);
    for ($i = 0; $i < 3; $i++) {
        DB::run('INSERT INTO {activity_log} (created_at, user_id, ip, method, path, status, user_agent) VALUES (?,?,?,?,?,?,?)',
            [now(), $uid, inet_pton('192.0.2.7'), 'GET', "/rs-$stamp", 200, 'Mozilla/5.0']);
    }
    [, $log] = http('GET', SSO . '/admin/logs/requests?' . http_build_query(['user' => $email, 'path' => "/rs-$stamp"]), [], [], $jar);
    ok(substr_count($log, '<tr class="row-clickable"') === 1 && str_contains($log, '×3'), 'три одинаковых подряд — одна строка ×3');
    ok(preg_match('~data-fields="([^"]+)"~', $log, $m) === 1
        && in_array('192.0.2.7', (array)json_decode(html_entity_decode($m[1], ENT_QUOTES), true), true), 'IP — в панели по нажатию');

    echo "\n── Выход ──\n";
    [, $page] = http('GET', SSO . '/logout', [], [], $jar);
    ok(preg_match('~btn-primary[^>]*value="here"~', $page) === 1, 'на экране выхода главная — «только здесь»');
    [, $home] = http('GET', SSO . '/profile', [], [], $jar);
    ok(!str_contains($home, 'href="/logout"') && preg_match('~<form method="post" action="/logout">.*?value="here"~s', $home) === 1,
        '«Выйти» в меню — форма, а не ссылка на второй экран');
    http('POST', SSO . '/logout', ['_csrf' => csrfOf($home), 'mode' => 'here'], [], $jar);
    ok(http('GET', SSO . '/profile', [], [], $jar)[0] === 302, 'и сеанс закончен');
} finally {
    if ($cid) Client::purge($cid);
    if ($uid) User::purge($uid);
    @unlink($jar);
    DB::run('DELETE FROM {rate_limits}');
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed === 0 ? 0 : 1);
