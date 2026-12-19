<?php
/**
 * Документы установки по местам (v5.36).
 *
 * Владелец 18.12: «политики, соглашение, обработка данных и формы этих
 * документов — как будто хаос». Здесь проверяется, что:
 *   · согласие на обработку данных — своей галочкой «Даю …», соглашение —
 *     «Принимаю …», политика — ссылкой без галочки;
 *   · непринятое (заведён без регистрации, «принять заново») видно движку, а
 *     правка опечатки никого не переспрашивает;
 *   · пустая подстановка убирает строку, неизвестная выводится без скобок;
 *   · реквизиты собираются из полей, а не из второго текста;
 *   · на входе в портал документов нет, «Документы» в админке — вкладками.
 *
 * Запуск: php tests/legal_docs.php  (сервер не нужен)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Core\Legal;
use App\Core\Setting;
use App\Core\View;

$passed = 0;
$failed = 0;
$src = static fn(string $rel): string => (string)file_get_contents(SSO_ROOT . '/' . $rel);
$_SESSION = [];

/* Всё, что трогаем, — вернуть как было: тест перезапускается на той же базе. */
$keep = [];
foreach (['privacy', 'consent', 'terms', 'requisites'] as $d) {
    foreach (['enabled', 'body', 'version', 'ask_since', 'updated_at'] as $f) $keep["docs.$d.$f"] = Setting::get("docs.$d.$f");
}
foreach (['operator', 'tax_id', 'email', 'country'] as $f) $keep["req.$f"] = Setting::get("req.$f");
$uid = 0;

try {
    echo "── Подстановки ──\n";
    Setting::set('req.operator', 'ООО «Пример»');
    Setting::set('req.email', 'privacy@example.com');
    Setting::delete('req.tax_id');
    $out = Legal::fill("Оператор: {{ Оператор данных }}\n- ИНН: {{ Налоговый номер }}\nПочта: {{почта для обращений}}");
    ok(str_contains($out, 'Оператор: ООО «Пример»') && str_contains($out, 'Почта: privacy@example.com'),
        'подстановки заменяются, пробелы и регистр в скобках не важны');
    ok(!str_contains($out, 'ИНН'), 'строка с пустой подстановкой не выводится');
    ok(Legal::fill('Сервис «{{ Мой сервис }}»') === 'Сервис «Мой сервис»',
        'неизвестная подстановка — текстом без скобок, как вписали на живой установке');
    ok(Legal::unknownIn('{{ Домен }} и {{ Мой сервис }}') === ['{{ Мой сервис }}'],
        'админка знает, какие подстановки неизвестны');
    ok(Legal::fill('{{ Владелец }}') === 'ООО «Пример»', 'прежнее имя {{ Владелец }} работает');

    echo "\n── Реквизиты ──\n";
    Legal::save('requisites', 'любой текст', true);
    ok(Legal::enabled('requisites') && str_contains(Legal::html('requisites'), 'ООО «Пример»')
        && str_contains(Legal::html('requisites'), 'privacy@example.com') && !str_contains(Legal::html('requisites'), 'Налоговый'),
        'страница реквизитов — из полей, без пустых строк');
    Setting::delete('req.operator');
    ok(!Legal::enabled('requisites'), 'без оператора страницы реквизитов нет');
    Setting::set('req.operator', 'ООО «Пример»');

    echo "\n── Как принимают ──\n";
    foreach (['privacy', 'consent', 'terms'] as $d) Legal::save($d, Legal::template($d), true);
    ok(Legal::ask('privacy') === 'read' && Legal::ask('consent') === 'consent' && Legal::ask('terms') === 'accept',
        'политику читают, согласие дают, соглашение принимают');
    ok(array_keys(Legal::requiringConsent()) === ['terms', 'consent'], 'галочки — соглашение и согласие, политики среди них нет');
    $ticks = legal_ticks(Legal::requiringConsent());
    ok(substr_count($ticks, 'type="checkbox"') === 2 && !str_contains($ticks, 'checked'), 'две галочки, не отмечены заранее');
    ok((bool)preg_match('~Даю <a href="/legal/consent"~u', $ticks) && (bool)preg_match('~Принимаю <a href="/legal/terms"~u', $ticks),
        'согласие — «Даю …», соглашение — «Принимаю …»');
    ok(str_contains($ticks, 'href="/legal/privacy"') && !str_contains($ticks, 'value="privacy"'),
        'политика — ссылкой, без галочки');
    ok(Legal::allTicked(Legal::requiringConsent(), ['terms', 'consent']) && !Legal::allTicked(Legal::requiringConsent(), ['terms'])
        && !Legal::allTicked(Legal::requiringConsent(), 'terms'), 'форма без одной галочки не проходит');
    foreach (['templates/auth/register.php', 'templates/auth/signup.php', 'templates/legal_accept.php'] as $t) {
        ok(str_contains($src($t), 'legal_ticks('), "$t — общие галочки");
    }

    echo "\n── Непринятое ──\n";
    $uid = (int)DB::insert('users', ['public_id' => bin2hex(random_bytes(8)), 'email' => 'legal-' . bin2hex(random_bytes(4)) . '@test.local',
        'first_name' => 'Документ', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    ok(array_keys(Legal::pending($uid)) === ['terms', 'consent'], 'заведённый без регистрации ничего не принимал');
    ok(Legal::holds($uid), 'и экран документов его держит');
    Legal::record($uid, ['terms', 'consent']);
    ok(Legal::pending($uid) === [] && !Legal::holds($uid), 'принял — вопросов нет, экран отпускает');
    Legal::save('consent', Legal::template('consent') . "\n\nОпечатка исправлена.", true);
    ok(Legal::pending($uid) === [], 'правка текста без «принять заново» не переспрашивает');
    Legal::save('consent', Legal::template('consent') . "\n\nНовый пункт.", true, true);
    ok(array_keys(Legal::pending($uid)) === ['consent'] && Legal::askSince('consent') === Legal::version('consent'),
        '«Попросить принять заново» — спрашивается только новая редакция');
    ok(Legal::holds($uid), 'запомненное «всё принято» не мешает переспросить');
    $before = Legal::acceptedCount('consent');
    Legal::record($uid, ['consent']);
    ok(Legal::pending($uid) === [] && Legal::acceptedCount('consent') === $before + 1, 'принял новую — считается');
    Legal::save('privacy', Legal::template('privacy') . ' ', true, true);
    ok(Legal::askSince('privacy') === 1, 'политику «принять заново» не переспрашивает: галочки у неё нет');

    echo "\n── Места ──\n";
    ok(!str_contains($src('templates/oauth/consent.php'), 'requiringConsent')
        && !str_contains($src('app/Controllers/OidcController.php'), "\$_POST['agree']"),
        'на входе в портал документов нет: их принимают один раз');
    ok(str_contains($src('app/Core/LoginFlow.php'), 'Legal::stopFor(') && str_contains($src('app/Oidc/AuthorizeFlow.php'), 'Legal::stopFor('),
        '«Примите документы» — после входа и перед порталом');
    ok(str_contains($src('app/Core/Router.php'), 'Legal::holds('), 'и на каждой странице кабинета и админки');
    $bare = View::fetch('legal', ['docKey' => 'consent', 'body' => '<p>т</p>', 'version' => 1, 'updatedAt' => null, 'bare' => true]);
    ok(str_contains($bare, 'href="/legal/accept"') && !str_contains($bare, 'page-head'),
        'документ до согласия — без кабинета, с одной дорогой назад');
    $page = View::fetch('admin/settings/docs', []);
    ok(substr_count($page, 'data-tab-go=') === 4 && substr_count($page, 'data-tab="') === 4,
        '«Документы» — четыре вкладки: реквизиты, политика, согласие, соглашение');
    ok(str_contains($page, 'action="/admin/settings/requisites"') && substr_count($page, 'name="section" value="docs"') === 3,
        'у каждой вкладки своя форма');
    ok(str_contains($page, 'data-insert="{{ Оператор данных }}"') && str_contains($page, 'name="ask_again_consent"')
        && !str_contains($page, 'name="ask_again_privacy"'), 'подстановки кнопками, «принять заново» — только у документов с галочкой');
    ok(str_contains($src('app/Controllers/Admin/SettingsController.php'), "!array_key_exists('body_' . \$key, \$_POST)) continue;"),
        'сохранение вкладки не стирает другие документы');
} finally {
    if ($uid > 0) DB::run('DELETE FROM {users} WHERE id = ?', [$uid]);
    foreach ($keep as $k => $v) {
        if ($v === null) Setting::delete($k);
        else Setting::set($k, (string)$v);
    }
    Setting::flush();
}

echo "\n" . ($failed === 0 ? "✓ все $passed проверок" : "✗ провалов: $failed из " . ($passed + $failed)) . "\n";
exit($failed === 0 ? 0 : 1);
