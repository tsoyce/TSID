<?php
/**
 * Смена ролей доходит до порталов сразу (v5.12).
 *
 * До 5.12 портал узнавал о правах человека только при входе: администратор,
 * которого сняли в SSO, оставался администратором портала до своего выхода,
 * а новому редактору приходилось выходить и входить заново. Теперь выдача и
 * снятие роли ставят порталу событие access.changed с теми же roles,
 * access_level и access_tier, что едут в токене.
 *
 * Смотрим, ЧТО и КОМУ поставлено в очередь: адрес приёмника мёртвый,
 * доставку проверяет e2e.php. Сервер не нужен — только база.
 *
 * Проверка повторяемая: заводит своих людей и порталы и убирает за собой —
 * харнесс мутаций гоняет её с дефектом и без.
 *
 * Запуск: php tests/access_events.php
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Core\Scope;
use App\Models\Access;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;

$passed = 0;
$failed = 0;
$stamp = time() . bin2hex(random_bytes(2));
$people = [];
$portals = [];

/** Портал с мёртвым приёмником; $scopes — что ему разрешено спрашивать. */
function eventPortal(string $slug, ?array $scopes = null): int
{
    $old = DB::row('SELECT id FROM {clients} WHERE slug = ?', [$slug]);
    if ($old) Client::purge((int)$old['id']);
    $data = [
        'name' => 'Проба прав', 'slug' => $slug, 'base_url' => 'https://' . $slug . '.example',
        'redirect_uris' => ['https://' . $slug . '.example/cb'],
        'post_logout_uris' => ['https://' . $slug . '.example/'],
        'backchannel_uri' => 'http://127.0.0.1:9/backchannel',
        'is_trusted' => 1, 'access_policy' => 'open',
    ];
    if ($scopes !== null) $data['allowed_scopes'] = $scopes;
    [$id] = Client::create($data);
    return (int)$id;
}

function mark(): int
{
    return (int)DB::val('SELECT COALESCE(MAX(id), 0) FROM {client_events}');
}

/** @return list<array> полезные нагрузки access.changed этого портала после отметки */
function changes(int $clientId, int $after): array
{
    $out = [];
    foreach (DB::all("SELECT payload FROM {client_events}
                       WHERE client_id = ? AND id > ? AND event = 'access.changed' ORDER BY id",
                     [$clientId, $after]) as $r) {
        $out[] = json_decode((string)$r['payload'], true) ?: [];
    }
    return $out;
}

echo "═══ Смена ролей доходит до порталов ═══\n";

try {
    $a = eventPortal('acc-a-' . $stamp);
    $b = eventPortal('acc-b-' . $stamp);
    $c = eventPortal('acc-c-' . $stamp, ['openid', 'profile', 'email']);
    $portals = [$a, $b, $c];

    $uid = User::create(['email' => "acc-$stamp@test.local", 'first_name' => 'Проба',
        'status' => 'active', 'email_verified_at' => now()]);
    $people[] = $uid;
    foreach ($portals as $cid) Access::grant($uid, $cid, null, 'active');
    $sub = (string)User::find($uid)['public_id'];

    $keeper = (int)Role::findBySlug('client_admin')['id'];
    $auditor = (int)Role::findBySlug('auditor')['id'];

    echo "\n── Роль на одном портале ──\n";
    $m = mark();
    Role::assignScoped($uid, $keeper, Scope::client($a));
    $ev = changes($a, $m);
    ok(count($ev) === 1, 'выдали администратора портала — портал получил одно событие', json_encode($ev));
    ok(($ev[0]['sub'] ?? '') === $sub, 'в событии — sub человека');
    ok(($ev[0]['access_level'] ?? 0) === 70 && ($ev[0]['access_tier'] ?? '') === 'service_admin',
       'в событии новая ступень: 70, service_admin', json_encode($ev[0] ?? []));
    ok(is_array($ev[0]['roles'] ?? null), 'в событии новый список roles');
    ok(changes($b, $m) === [], 'соседний портал ничего не получил: его права не менялись');
    ok(changes($c, $m) === [], 'портал без scope roles ничего не получил: ролей он не видит');

    $m = mark();
    Role::assignScoped($uid, $keeper, Scope::client($a));
    ok(changes($a, $m) === [], 'повторная выдача той же роли — без события');

    $m = mark();
    Role::revokeScoped($uid, $keeper, Scope::client($a));
    $ev = changes($a, $m);
    ok(count($ev) === 1 && ($ev[0]['access_level'] ?? 99) < 70,
       'роль сняли — портал сразу узнал, что ступень ниже', json_encode($ev));

    $m = mark();
    Role::revokeScoped($uid, $keeper, Scope::client($a));
    ok(changes($a, $m) === [], 'снимать нечего — события нет');

    echo "\n── Роль на всю систему ──\n";
    $m = mark();
    Role::assignScoped($uid, $auditor, Scope::system());
    ok(count(changes($a, $m)) === 1 && count(changes($b, $m)) === 1,
       'системная роль — событие получили все порталы человека с ролями');
    ok(changes($c, $m) === [], 'кроме портала без scope roles');
    $m = mark();
    Role::revokeScoped($uid, $auditor, Scope::system());
    ok(count(changes($a, $m)) === 1 && count(changes($b, $m)) === 1, 'сняли — снова все');
} finally {
    foreach ($people as $p) {
        if (User::find($p)) User::purge($p);
    }
    foreach ($portals as $cid) Client::purge($cid);
}

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
