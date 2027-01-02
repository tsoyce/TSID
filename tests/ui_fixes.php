<?php
/**
 * Контрольный прогон 26.09 (v4.83): что нашлось и больше не должно вернуться.
 *
 * Владелец: «контрольный прогон проекта на наличие ошибок, багов, поломок,
 * уязвимостей, криворукости дизайна — и исправление всех этих недочётов».
 * Снимки всех разделов админки и кабинета на компьютере и телефоне дали
 * список ниже; каждая находка — строкой проверки. Разметочные правила
 * (баланс <div>, съеденный пробел, разметка в callout) — в templates_test.
 *
 * Запуск: php tests/ui_fixes.php  (сервер не нужен)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\LoginFlow;
use App\Core\Resume;
use App\Core\View;
use App\Models\Client;

$passed = 0;
$failed = 0;
$src = static fn(string $rel): string => (string)file_get_contents(SSO_ROOT . '/' . $rel);
$app = $src('public/assets/css/app.css');

echo "── Экран входа по ключу возврата без сессии ──\n";
/* Боевая 26.09: сессия по дороге умерла, ключ rt в адресе есть — вход вернул
   бы на портал, а экран был безымянным: ни «Вы входите в …», ни темы портала. */
$made = [];
register_shutdown_function(static function () use (&$made): void { foreach ($made as $id) Client::purge($id); });
[$cid] = Client::create(['name' => 'Проба возврата', 'slug' => 'ui-fixes-' . getmypid(), 'base_url' => 'https://ui-fixes.example',
    'redirect_uris' => ['https://ui-fixes.example/cb'], 'post_logout_uris' => [], 'backchannel_uri' => '']);
$made[] = (int)$cid;
$client = Client::find((int)$cid);
$rt = Resume::issue(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://ui-fixes.example/cb',
    'scope' => 'openid', 'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);
$_SESSION = [];
$_GET = ['rt' => $rt];
$pending = LoginFlow::pendingClient();
ok($pending !== null && (int)$pending['id'] === (int)$cid, 'портал находится по ключу возврата, когда сессии нет');
$login = View::fetch('auth/login', ['pageTitle' => 'Вход', 'client' => $pending, 'popup' => false, 'identity' => '', 'captcha' => false]);
ok(str_contains($login, 'connector-head') && str_contains($login, 'Проба возврата'), 'и экран называет его: «Вы входите в …»');
$_GET = ['rt' => 'не-ключ'];
ok(LoginFlow::pendingClient() === null, 'чужая строка вместо ключа портала не называет');
$_GET = [];
$_SESSION = ['oauth_request' => ['client_id' => $client['client_id']]];
ok((int)(LoginFlow::pendingClient()['id'] ?? 0) === (int)$cid, 'сессия — по-прежнему первый источник');
$_SESSION = [];

echo "\n── Мелочи, найденные на снимках ──\n";
ok(str_contains($src('app/helpers.php'), "esc((\$r['actor'] ?? '') !== '' ? (string)\$r['actor'] : t('система'))"),
    'в журнале портала действие системы подписано словом, а не висячим «—» после заголовка с тире');
/* «Заполнить →» и экран «Реквизитов» ушли во вкладки «Документов» (v5.36): см. tests/legal_docs.php. */
$idCss = $src('public/assets/css/identity.css');
ok(str_contains($idCss, 'html:has(> body.has-backdrop) { background-color: var(--bg); }')
    && str_contains($idCss, '@supports (height: 100lvh) { .page-backdrop { bottom: auto; height: calc(100lvh + 2 * var(--pb-bleed)); } }'),
    'фон на телефоне — до краёв: холст цветом темы, слой на полную высоту экрана (v5.37)');
ok(str_contains($idCss, '.page-backdrop { --pb-bleed: 120px; top: calc(-1 * var(--pb-bleed)); bottom: calc(-1 * var(--pb-bleed)); }'),
    'слой фона заходит под строку состояния и панель Safari — без серых полос (v5.39)');
ok(str_contains($src('tests/admin_smoke.php'), "\\App\\Core\\Setting::set('branding.footer', (string)\$footerWas)"),
    'смоук возвращает подпись подвала, подставленную из файла настроек');

echo "\n── «Опасная зона» — в оболочке карточки ──\n";
/* Страница открывалась без колонки разделов — единственная из всех. */
$users = $src('app/Controllers/Admin/UsersController.php');
$clients = $src('app/Controllers/Admin/ClientsController.php');
$orgs = $src('app/Controllers/Admin/OrgsController.php');
ok(str_contains($users, "\$this->personPage(\$user, 'danger', [") && str_contains($clients, "\$this->clientPage(\$client, 'danger', [")
    && str_contains($orgs, "org_page(\$org, 'danger', 'admin/org/danger', ["),
    'человек, портал и организация рисуют её той же оболочкой, что остальные разделы');
$gone = array_filter(['user_danger', 'client_danger', 'org_danger'], static fn(string $t): bool => is_file(SSO_ROOT . "/templates/admin/$t.php"));
$here = array_filter(['user', 'client', 'org'], static fn(string $d): bool => is_file(SSO_ROOT . "/templates/admin/$d/danger.php"));
ok($gone === [] && count($here) === 3, 'шаблоны лежат рядом с разделами, старых нет');
$noHead = true;
foreach (['user', 'client', 'org'] as $d) {
    $t = $src("templates/admin/$d/danger.php");
    if (str_contains($t, 'breadcrumbs(') || str_contains($t, 'page-head') || str_contains($t, 'Вернуться к')) $noHead = false;
}
ok($noHead, 'своих крошек, заголовка и «← Вернуться» у них нет — это делает оболочка');

echo "\n── Телефон ──\n";
$shell = $src('templates/admin/object_shell.php');
ok(str_contains($shell, '<nav class="set-rail has-head"') && str_contains($shell, '<div class="set-rail-links">')
    && str_contains($app, '.set-rail.has-head { grid-auto-flow: row; grid-auto-columns: minmax(0, 1fr); overflow: visible;')
    && str_contains($app, '.set-rail.has-head .set-rail-links { grid-auto-flow: column; grid-auto-columns: max-content; overflow-x: auto; min-width: 0;'),
    'шапка карточки — над лентой разделов, и лента не раздувает страницу шире экрана (замер 375 из 375)');
ok(str_contains($app, "  .segmented.look-seg { grid-auto-flow: column; }"), 'значки темы и экрана предпросмотра — строкой, а не башенками');

echo "\n── Дашборд (v4.84) ──\n";
/* Под числом стояла одна кривая — у неудачных входов; три соседние плитки
   кончались пустым полем. */
$dash = $src('templates/admin/dashboard.php');
$dc = $src('app/Controllers/Admin/DashboardController.php');
ok(substr_count($dash, '<div class="sparkline"><?= DashboardController::sparkSvg(') === 4
    && str_contains($dash, "sparkSvg(\$regSpark, 120, 36,") && str_contains($dash, "sparkSvg(\$loginSpark, 120, 36,")
    && str_contains($dash, "sparkSvg(\$sessionSpark, 120, 36,"), 'у каждой из четырёх плиток — своя кривая за 14 дней');
/* v4.98: ряд и число берут вход из одного списка — Stats::LOGIN_EVENTS. */
ok(str_contains($dc, "\$loginSpark = array_values(Stats::series('audit_log', \$login[0], \$login[1], \$days));")
    && str_contains($src('app/Core/Stats.php'), "->format('Y-m-d')] = 0;"),
    'входы считаются теми же событиями, что число над кривой; пустой день — ноль, а не пропуск');

echo "\n── Полоса «Сохранить изменения» (v4.89) ──\n";
/* Владелец 27.09: «старая болячка — кнопка "Сохранить изменения" с максимально
   уродским блоком». Полоса во всю ширину с чертой сверху: в стеклянной
   карточке — белая плита, на фоне страниц — шов через форму. */
ok((bool)preg_match('~\.form-actions \{[^}]*width: fit-content;[^}]*border-radius: calc\(var\(--radius-s\) \+ 8px\);[^}]*backdrop-filter: blur\(14px\)~s', $app),
    'полоса — пилюля по размеру кнопок, стеклом, а не лента во всю ширину');
ok(str_contains($app, ".form-actions.is-rest {\n  background: transparent; border-color: transparent; box-shadow: none;"),
    'на своём месте в конце формы — просто ряд кнопок, без подложки');
ok(!str_contains($app, '.bento-card .form-actions, .modal .form-actions { background: var(--surface); }'),
    'в карточке — без отдельной белой плиты');
$js = $src('public/assets/js/app.js');
ok(str_contains($js, "mark(e.intersectionRatio < 1 && e.boundingClientRect.bottom >= edge() - off - 1.5);")
    && str_contains($js, "rootMargin: '0px 0px -' + (off + 1) + 'px 0px'")
    && str_contains($js, "requestAnimationFrame(function () { bar.classList.add('is-ready'); });"),
    'пилюля — только пока полоса прилипла; первое состояние без перехода');
ok(str_contains(form_actions(), '<div class="form-actions"><button class="btn btn-primary" type="submit">'),
    'все формы берут полосу одним вызовом — вид один на всех');

echo "\n── Каркас (v5.18) ──\n";
$bcTitle = preg_match('~\n\.bc-title \{([^}]*)\}~', $app, $mm) ? $mm[1] : '';
ok($bcTitle !== '' && !str_contains($bcTitle, 'uppercase') && str_contains($bcTitle, 'font-size: var(--fs-14)'),
    'заголовок карточки — обычной строкой 14px, без капители');
$th = preg_match('~\n\.table th \{([^}]*)\}~', $app, $mm) ? $mm[1] : '';
ok($th !== '' && !str_contains($th, 'uppercase'), 'шапка таблицы — строчными');
ok(str_contains($app, '.kpi-value { font-size: var(--fs-44);'), 'крупное число плитки — 44px');

echo "\n── Кабинет (v5.19) ──\n";
$idcss = $src('public/assets/css/identity.css');
$profile = $src('templates/profile/index.php');
ok(str_contains($profile, "avatar_html(\$user, 64)") && in_array(64, AVATAR_SIZES, true) && str_contains($app, '.avatar-64 {'),
    'карточка «кто вы» — аватар 64, и такой размер есть в списке и в стилях');
ok(substr_count($profile, 'bento-card col-4') === 3 && !str_contains($profile, 'bento-card col-6') && !str_contains($profile, 'bento-card col-8'),
    'раскладка кабинета: три карточки в ряд, ни одной в одиночку');
ok(str_contains($profile, '<a class="my-site" href="<?= esc($s[\'base_url\']) ?>"') && strpos($profile, 'class="my-sites"') < strpos($profile, '<!-- Безопасность -->'),
    'кабинет начинается с сервисов, и плитка открывает сайт (v5.58)');
ok(str_contains($idcss, '.pass-trigger .tile-title .verified-badge { vertical-align: 0; }')
    && str_contains($idcss, '.pass-trigger .tile-title .verified-badge .icon { width: .8em; height: .8em; vertical-align: -.05em; }'),
    'галочка у имени в кабинете — по середине прописных, от шрифта имени (v5.28.1)');
ok(str_contains($idcss, '.pass-trigger .tile-end .hint { display: none; }'), 'на телефоне имя не уступает место подписи «Удостоверение»');
ok(str_contains($profile, "aria-label=\"<?= esc(t('Редактировать')) ?>\" title=\"<?= esc(t('Редактировать')) ?>\"><?= icon('edit', 18) ?></a>")
    && str_contains($profile, "<?= icon('qr', 18) ?></a>") && str_contains($src('public/assets/icons.svg'), 'id="i-qr"'),
    'шапка кабинета — иконками, подпись в aria-label (v5.19, владелец: «максимум иконок»)');

echo "\n── Знак портала из одного источника (v5.19) ──\n";
@mkdir(SSO_ROOT . '/storage/avatars/branding', 0750, true);
$probe = 'branding/ui-fixes-probe.webp';
file_put_contents(SSO_ROOT . '/storage/avatars/' . $probe, 'x');
$withLogo = client_icon_html(['id' => 7, 'icon_path' => null, 'brand_logo' => $probe, 'name' => 'Проба', 'slug' => 'p'], 36);
$noLogo = client_icon_html(['id' => 7, 'icon_path' => null, 'brand_logo' => 'branding/нет-такого.webp', 'name' => 'Проба', 'slug' => 'p'], 36);
@unlink(SSO_ROOT . '/storage/avatars/' . $probe);
ok(str_contains($withLogo, '/brand/7.webp') && str_contains($withLogo, 'object-fit:contain'),
    'нет своей иконки — знак берёт логотип из манифеста, как экран входа');
ok(str_contains($noLogo, '>П</span>'), 'файла логотипа нет — буква, а не битая картинка');
ok(str_contains($profile, '\'brand_logo\' => $s[\'brand_logo\'] ?? \'\'') && str_contains($src('templates/profile/services.php'), '\'brand_logo\' => $s[\'brand_logo\'] ?? \'\'')
    && str_contains($src('app/Models/Access.php'), 'c.icon_path, c.brand_logo,'), 'кабинет передаёт логотип в знак портала');

echo "\n── Свежие картинки (v5.30) ──\n";
$sub = '00000000-0000-4000-8000-0000000ui528';
@mkdir(SSO_ROOT . '/storage/avatars/' . $sub, 0750, true);
$av = SSO_ROOT . '/storage/avatars/' . $sub . '/512.webp';
file_put_contents($av, 'x'); touch($av, 1700000000); clearstatcache();
$u1 = avatar_url(['avatar_path' => $sub . '/512.webp', 'public_id' => $sub], 512);
touch($av, 1700000600); clearstatcache();
$u2 = avatar_url(['avatar_path' => $sub . '/512.webp', 'public_id' => $sub], 512);
@unlink($av); @rmdir(dirname($av));
ok($u1 !== $u2 && str_contains((string)$u2, '/avatar/' . $sub . '/512.webp?v='),
    'новый аватар по тому же пути — новый адрес: порталы и браузер не держат старый');
file_put_contents(SSO_ROOT . '/storage/avatars/' . $probe, 'x');
$both = ['id' => 7, 'icon_path' => 'clients/7.webp#1', 'brand_logo' => $probe, 'name' => 'Проба', 'slug' => 'p'];
$conn = portal_connector($both);
$logoUrl = portal_logo_url($both);
@unlink(SSO_ROOT . '/storage/avatars/' . $probe);
ok(str_contains($conn, '/client-icon/7?v=') && !str_contains($conn, '/brand/7.webp'),
    'знак на входе — тот же, что в списках: иконка админа главнее логотипа из манифеста');
ok(str_contains((string)$logoUrl, '/brand/7.webp?v='), 'логотип портала — с меткой версии');
$pwa = $src('app/Controllers/PwaController.php');
ok(substr_count($pwa, ".png' . \$v,") === 4 && str_contains($pwa, "\$v = '?v=' . self::iconVersion();")
    && str_contains(pwa_head(), 'apple-touch-icon" href="/pwa/apple-180.png?v=' . \App\Controllers\PwaController::iconVersion() . '"'),
    'иконки приложения — с версией в адресе: сменился знак — домашний экран берёт новый');

echo "\n── Без скачков: фильтры на телефоне (v5.20) ──\n";
$_GET = ['q' => 'ivan', 'page' => '3', 'status' => ''];
$fb = filters_begin();
$_GET = [];
ok(str_contains($fb, '<div class="filters open">') && str_contains($fb, 'aria-expanded="true"') && str_contains($fb, '<span class="badge badge-ink">1</span>'),
    'обёртка и кнопка фильтров — с сервера; заданный фильтр держит панель открытой, страница фильтром не считается');
ok(str_contains(filters_begin(), '<div class="filters">') && !str_contains($src('public/assets/js/app.js'), "document.createElement('div');\n    wrap.className = 'filters'"),
    'без фильтров панель свёрнута сразу, скрипт её больше не достраивает (сдвиг макета 0.21 → 0)');
foreach (['users', 'logs', 'logs_errors', 'logs_requests'] as $tpl) {
    $t = $src("templates/admin/$tpl.php");
    ok(substr_count($t, 'filters_begin()') === 1 && substr_count($t, 'filters_end()') === 1, "$tpl: фильтры в обёртке с сервера");
}

echo "\n── Вход: способы значками (v5.21) ──\n";
$login = $src('templates/auth/login.php');
ok(str_contains($login, "\$magicOpen = \$mMagic && (!\$mPassword || (\$_GET['via'] ?? '') === 'magic');")
    && str_contains($login, 'href="?via=magic" data-alt-open="magic"') && str_contains($src('public/assets/js/app.js'), "var a = e.target.closest('[data-alt-open]');"),
    'ссылка из письма — значок: со скриптом раскрывается на месте, без него сервер открывает поле по ?via=magic; без пароля — главная форма');
ok(str_contains($login, "\$altBtn('qr', t('Войти с телефона по QR-коду'), 'data-qr-login')") && !str_contains($src('public/assets/js/qr-login.js'), 'btn.lastChild.textContent'),
    'QR — значок в ряду; «показать новый код» меняет подсказку, а не текст поверх значка');

echo "\n── Регистрация и пароль: значки и шаги (v5.21) ──\n";
$pw = field_password('pw', 'Пароль');
ok(str_contains($pw, 'aria-pressed="false"') && str_contains($pw, '#i-eye"') && str_contains($pw, '#i-eye-off"')
    && !str_contains($pw, '>показать<'), 'пароль показывает глаз, а не слово «показать»; состояние — aria-pressed');
ok(str_contains($src('public/assets/js/app.js'), "eye.setAttribute('aria-pressed', input.type === 'text' ? 'true' : 'false');")
    && str_contains($src('public/assets/css/app.css'), '.input-eye[aria-pressed="true"] .eye-off { display: inline; }'),
    'нажатие меняет значок через aria-pressed, текст кнопки не переписывается');
$reg = $src('templates/auth/register.php');
ok(str_contains($reg, 'class="signup-steps" role="progressbar"') && !str_contains($reg, 'class="signup-step hint"'),
    'шаги регистрации — полоской с progressbar, а не строкой');
ok(substr_count($reg, 'class="auth-alt-btn" type="submit"') === 2 && !str_contains($reg, 'btn btn-secondary btn-block'),
    '«прислать ещё раз» и «другой адрес» — значками в ряд');

echo "\n── Журналы и лестница на телефоне (v5.32) ──\n";
$logsT = $src('templates/admin/logs.php');
ok(str_contains($logsT, '<table class="table table-cards table-log">') && str_contains($logsT, '<td class="cell-primary"><?= event_label($r[\'event\'], true) ?>')
    && substr_count($logsT, '<td data-label=') === 5, 'аудит на телефоне — карточками: событие шапкой, остальное строками');
$mailT = $src('templates/admin/logs_mail.php');
ok(str_contains($mailT, '<table class="table table-cards table-log">') && substr_count($mailT, '<td data-label=') === 3, 'почтовая очередь на телефоне — карточками');
$orgLogs = $src('templates/admin/org/logs.php');
ok(str_contains($orgLogs, '<table class="table table-cards table-log">') && substr_count($orgLogs, '<td data-label=') === 4, 'журнал организации на телефоне — карточками');
ok(str_contains($app, '.table-cards tr:not(:has(> .cell-avatar, > .cell-check)) > .cell-primary { grid-column: 1 / -1; }')
    && str_contains($app, '.table-cards td.cell-clip { max-width: none; white-space: normal; overflow-wrap: anywhere; }'),
    'главное поле не первым — без пустого отступа слева; длинные детали переносятся');
ok(str_contains($idcss, '.cover-yt > img { background: var(--surface-2); }'), 'под заставкой YouTube нет чёрного фрейма, пока картинка грузится');

echo "\n── Лестница ролей и базовая тема (v5.33) ──\n";
$rolesT = $src('templates/admin/roles.php');
ok(str_contains($rolesT, '<ol class="ladder">') && !str_contains($rolesT, "<th><?= esc(t('Где выдаётся')) ?></th>"),
    'лестница — ступенями списком, а не таблицей в четыре колонки');
ok(str_contains($rolesT, "'<span class=\"role-chip-from\">' . esc((string)\$r['client_name']) . '</span>'"),
    'роль портала — плашкой с именем портала приглушённым префиксом');
ok(str_contains($rolesT, "\$tone = static fn(int \$lvl): string => \$lvl >= 80 ? 'is-top' : (\$lvl >= 50 ? 'is-mid' : 'is-low');")
    && str_contains($app, '.rung.is-top .rung-lvl { background: var(--ink); color: var(--on-ink); }'),
    'высота ступени видна цветом номера');
ok(str_contains($rolesT, "<?php if (!\$empty): ?><div class=\"rung-roles\">"), 'пустая ступень — без прочерков');
ok(str_contains($app, '.rung-body { min-width: 0;') && str_contains($app, '.role-chip-from { color: var(--text-3); overflow: hidden; text-overflow: ellipsis;'),
    'длинное имя портала в плашке не распирает строку на телефоне');
$tok = $src('public/assets/css/tokens.css');
ok(str_contains($tok, "--font-ui: 'Onest', system-ui,") && str_contains($src('public/assets/fonts/fonts.css'), "url('/assets/fonts/onest-var-cyrillic.woff2')")
    && is_file(SSO_ROOT . '/public/assets/fonts/onest-var-cyrillic.woff2'), 'шрифт базовой темы — Onest, свой файл');
ok(str_contains($tok, '--bg: #EEF0F4;') && str_contains($tok, '--bg: #0E0D16;') && str_contains($tok, '--ink: #2C68F9;'),
    'базовая палитра — холодный серый, графит и синий брендбука');

echo "\n── Кнопки сервисов цветом сервиса (v5.31) ──\n";
ok(str_contains($idcss, '.auth-alt-btn.is-brand { background: var(--brand-bg); border-color: transparent; color: #fff; }')
    && str_contains($idcss, '.auth-alt-btn[data-social="telegram"] { --brand-bg: #2AABEE; }')
    && str_contains($idcss, '.auth-alt-btn[data-social="yandex"] { --brand-bg: #FC3F1D; }'),
    'кнопка Telegram и Яндекса — целиком цветом сервиса, белый знак');

echo "\n── Движение (v5.29) ──\n";
$js = $src('public/assets/js/app.js');
ok(str_contains($app, ".bento-card, .pass-trigger { animation: card-rise var(--dur-slow) var(--ease-out) backwards; }")
    && str_contains($app, '@keyframes card-rise { from { opacity: 0; transform: translateY(8px); } }')
    && str_contains($app, '.bento > :nth-child(2) { animation-delay: 40ms; }'),
    'карточки поднимаются по очереди, после анимации transform свободен (backwards)');
ok(preg_match('/@media \(prefers-reduced-motion: no-preference\) \{\s*\.bento-card, \.pass-trigger \{ animation/', $app) === 1,
    'появление карточек — только тем, кто не просил меньше движения');
ok(str_contains($app, '.list-card:hover { border-color: var(--line-strong); box-shadow: var(--shadow-2); transform: translateY(-2px); }')
    && str_contains($idcss, '.pass-trigger:hover { border-color: var(--ink-border); box-shadow: var(--shadow-2); transform: translateY(-2px); }'),
    'плитка, нажимаемая целиком, приподнимается под курсором');
ok(str_contains($app, '.score-bar > i { transform-origin: left; animation: bar-fill .8s var(--ease-out) .15s backwards; }'),
    'полоса оценки наполняется при открытии');
ok(str_contains($js, "return m[1] + String(n).replace(") && str_contains($js, "sep) + m[3]; };")
    && str_contains($js, "match(/^(\\D*)([\\d\\s\\u00a0]+)(\\D*)$/)") && str_contains($src('templates/profile/index.php'), 'kpi-value fs-28" data-count>')
    && str_contains($src('templates/profile/security.php'), 'kpi-value fs-28" data-count>'),
    'проценты защищённости досчитывают, знак % не пропадает по дороге');

echo "\n── v5.35: реквизиты разделами, подключение по шагам ──\n";
/* Реквизиты были двумя неравными колонками: «кто он» вперемешку с адресами
   и узкие «Политики» с доступом, доверием, витриной и кнопкой сохранения. */
$req = $src('templates/admin/client/req.php');
ok(substr_count($req, '<section class="bento-card sect-card" data-tab="') === 6 && !str_contains($req, 'col-8') && !str_contains($req, 'col-4'),
    'реквизиты — шесть разделов одной колонкой, без двух колонок');
$order = array_map(static fn(string $t) => strpos($req, "bc-title\"><?= esc(t('$t'))"), ['Портал', 'Адреса', 'Для разработчика', 'Кто входит', 'Доверие и токены', 'Витрина']);
ok(!in_array(false, $order, true) && $order === array_values(array_unique($order)) && array_values($order) === (static function ($a) { sort($a); return $a; })($order),
    'разделы идут по порядку: портал, адреса, для разработчика (v5.47 — на вкладке адресов), кто входит, доверие, витрина');
ok(substr_count($req, 'form_actions()') === 1 && strpos($req, 'form_actions()') > strrpos($req, '</section>'),
    'сохранение одно — полосой после всех разделов, а не в узкой колонке');
ok(str_contains($req, "], (string)\$c['access_policy'], ['cols' => 3]) ?>"),
    '«Кого пускать» — три карточки в ряд');
ok(strpos($req, "field_toggle('is_trusted'") > strpos($req, "esc(t('Доверие и токены'))") && strpos($req, "field_image('card_cover'") > strpos($req, "esc(t('Витрина'))"),
    'доверие — в своём разделе, обложка — в витрине');
ok(str_contains($app, '.sect-card { display: grid; grid-template-columns: minmax(180px, 240px) minmax(0, 1fr); gap: 32px; }')
    && preg_match('~@media \(max-width: 760px\) \{\s*\.sect-card \{ grid-template-columns: minmax\(0, 1fr\); gap: 12px; \}~', $app) === 1,
    'раздел: заголовок слева, поля справа; на телефоне заголовок над полями');
$art = $src('templates/admin/client/artifacts.php');
ok(substr_count($art, '<li class="step">') === 3 && str_contains($art, '<ol class="steps">'),
    'подключение — три шага по порядку');
$s1 = strpos($art, "esc(t('Возьмите набор'))"); $s2 = strpos($art, "esc(t('Поставьте по ссылке'))"); $s3 = strpos($art, "esc(t('Проверьте связь'))");
ok($s1 !== false && $s1 < $s2 && $s2 < strpos($art, 'value="install_link"') && strpos($art, 'value="install_link"') < $s3 && $s3 < strpos($art, "esc(t('Спросить у портала'))"),
    'ссылка установки — во втором шаге, проверка связи — в третьем');
ok(substr_count(substr($art, $s1, $s2 - $s1), 'btn btn-primary') === 1,
    'в шаге набора одна главная кнопка — PHP-kit');
ok(!str_contains(substr($art, strpos($art, "esc(t('Ключи'))")), 'install_link'),
    'среди ключей ссылки установки больше нет — она в шагах');
ok(str_contains($app, '.step::before {') && str_contains($app, 'content: counter(step);') && str_contains($app, '.step:not(:last-child)::after {'),
    'у шага номер в кружке и линия к следующему');

echo "\n── v5.38: ручной проход реквизитов и подключения ──\n";
/* Chrome проверяет pattern с флагом v: там голый дефис в конце класса —
   ошибка, и шаблон молча не работал — «Плохо!» уходило на сервер. */
$badPatterns = [];
foreach (array_merge(glob(SSO_ROOT . '/templates/*/*.php') ?: [], glob(SSO_ROOT . '/templates/*/*/*.php') ?: [], glob(SSO_ROOT . '/templates/*.php') ?: []) as $f) {
    if (preg_match_all("~'pattern' => '([^']*)'|pattern=\"([^\"]*)\"~", (string)file_get_contents($f), $mm, PREG_SET_ORDER)) {
        foreach ($mm as $x) { $pat = $x[1] !== '' ? $x[1] : ($x[2] ?? ''); if (preg_match('~(?<!\\\\)-\]~', str_replace('\\\\', '\\', $pat))) $badPatterns[] = basename($f) . ': ' . $pat; }
    }
}
ok($badPatterns === [], 'в pattern дефис в классе экранирован — шаблон работает под флагом v', implode('; ', $badPatterns));
$req = $src('templates/admin/client/req.php');
$cc = $src('app/Controllers/Admin/ClientsController.php');
ok(str_contains($req, '<button class="btn btn-secondary btn-s" type="submit" name="cover_fetch" value="1">') && !str_contains($req, 'formaction=')
    && !str_contains($src('app/routes.php'), '/cover-fetch'),
    '«Сохранить и взять с сайта» — кнопка той же формы: правки выше не теряются');
ok(str_contains($cc, "        \$errors = array_filter([\$urlError, \$backError, \$slugError]);")
    && str_contains($cc, "        foreach (\$errors as \$err) Flash::error((string)\$err);"),
    'неверные адрес, приёмник и машинное имя называются все, а не только первое');
ok(str_contains($app, ':root:has(.form-actions:not(.is-rest)) .toasts { bottom: calc(84px + var(--dock-space) + var(--support-space)); }'),
    'тосты встают над плывущей полосой «Сохранить», а не на неё');
ok(str_contains($cc, "Flash::info(t('Портал пока не отвечает манифестом — причина под кнопкой.'));"),
    'причина молчания портала — одной строкой под кнопкой, без повтора во всплывашке');

echo "\n── v5.38: простые экраны — в один экран телефона ──\n";
/* Сканер на iPhone был 938px при видимых ~664: кадр-квадрат во всю ширину,
   подпись под ним, поле с подписью и кнопка во всю ширину. */
$scan = $src('templates/auth/qr_scan.php');
$idc = $src('public/assets/css/identity.css');
ok(str_contains($idc, '.auth-split:has(.qr-scan) { height: 100vh; height: 100dvh; min-height: 0; }')
    && str_contains($app, '.qr-scan-video { flex: 1 1 0; min-height: 0; width: 100%;')
    && str_contains($app, 'position: relative; flex: 1 1 0; min-height: 180px; max-height: 420px;'),
    'кадр сканера забирает оставшуюся высоту окна (180–420px), страница ровно в экран');
ok(str_contains($scan, '<form class="qr-paste"') && str_contains($scan, 'btn btn-primary btn-square')
    && !str_contains($scan, "field_text('code'"),
    'ссылка из-под кода — одной строкой с кнопкой-стрелкой, без подписи над полем');
ok(str_contains($app, '.qr-scan-video:not([hidden]) ~ .qr-scan-status {') && str_contains($app, 'position: absolute; left: 50%; bottom: 12px;'),
    'подсказка сканера — плашкой на кадре, а не строкой под ним');
ok(preg_match('~@media \(max-width: 640px\) \{\s*\.auth-split-form \{ padding-top: 20px;[^}]*\}\s*\.auth-split-form > \.auth-split-inner \{ margin-top: 0; \}~', $idc) === 1,
    'на телефоне над знаком нет 100px пустоты');
ok(str_contains($src('templates/auth/register.php'), '<div class="grid-2 is-keep">')
    && str_contains($app, '.grid-2.is-keep { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; }'),
    'имя и фамилия на телефоне — рядом');
ok(str_contains($idc, '.auth-split:has(.legal-ticks) .footer-legal { display: none; }'),
    'документы у галочек формы не повторяются подвалом');

echo "\n── v5.40: разделы портала — люди, приглашения, доставка, журнал ──\n";
$cc40 = $src('app/Controllers/Admin/ClientsController.php');
$pp = $src('templates/admin/client/people.php');
$ip = $src('templates/admin/client/invites.php');
$ep = $src('templates/admin/client/events.php');
ok(str_contains($cc40, "WHERE a.client_id = ? AND u.status <> ? AND a.status <> ?")
    && str_contains($cc40, '[$cid, \'deleted\', \'pending\']),'),
    'заявка — только в «Ждут одобрения», в общем списке её второй раз нет');
ok(str_contains($pp, '<table class="table table-cards table-people" id="people-table">')
    && str_contains($app, '.table-people.table-cards td.cell-status { grid-column: 3; grid-row: 1; padding: 0; }'),
    'люди на телефоне — карточками, плашка доступа в шапке карточки');
ok(str_contains($pp, '/invites"><?= esc(t(\'Нет аккаунта — пошлите приглашение\'))') && !str_contains($pp, 'Завести нового'),
    'человека без аккаунта зовут приглашением — ссылкой, а не отсылкой в никуда');
ok(str_contains($ip, "array_filter(\$invites, [App\\Models\\Invite::class, 'isActive'])") && str_contains($ip, '<details class="mt-16">'),
    'живые приглашения отдельно, прошлые свёрнуты');
ok(str_contains($ip, "'max' => 100,"), 'заметка приглашения принимает столько, сколько сервер хранит');
ok(str_contains($cc40, "'invites' => count(array_filter(\\App\\Models\\Invite::forClient(\$id), [\\App\\Models\\Invite::class, 'isActive'])),"),
    'число у «Приглашений» — только живые');
$inv = ['revoked_at' => null, 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60), 'used' => 0, 'max_uses' => 1];
ok(!App\Models\Invite::isActive($inv) && App\Models\Invite::isActive(['expires_at' => gmdate('Y-m-d H:i:s', time() + 600)] + $inv),
    'истёкшее приглашение — не живое, свежее — живое');
ok(!str_contains($ep, 'disabled') && str_contains($ep, "/req#f-backchannel_uri\">"),
    'без приёмника — предупреждение со ссылкой на поле, а не мёртвая кнопка');
ok(str_contains(event_status_badge('sent'), 'доставлено') && str_contains(event_status_badge('failed'), 'не дошло')
    && str_contains($ep, 'event_status_badge((string)$e[\'status\'])'),
    'статусы доставки — словами');
ok(substr_count($cc40, "redirect('/admin/clients/' . \$client['id'] . '/events');") >= 3,
    '«Повторить» и тестовое событие возвращают в «Доставку», а не в «Подключение»');
ok(str_contains($cc40, "if (EventDispatcher::attempt(\$eventId)) {") && str_contains($cc40, ": Flash::error(t('Портал не принял событие — причина в списке ниже.'));"),
    'итог повтора и теста словами: отказ — красным');
$h = obj_history([
    ['event' => 'admin.client.update', 'actor' => 'А', 'created_at' => '2026-01-01 10:03:00'],
    ['event' => 'admin.client.update', 'actor' => 'А', 'created_at' => '2026-01-01 10:02:00'],
    ['event' => 'admin.client.update', 'actor' => 'А', 'created_at' => '2026-01-01 10:01:00'],
    ['event' => 'admin.client.rotate_secret', 'actor' => 'А', 'created_at' => '2026-01-01 10:00:00'],
]);
ok(substr_count($h, 'class="hist-row"') === 2 && str_contains($h, '×3'),
    'журнал: подряд идущие одинаковые события — одной строкой «×3»', $h);

echo "\n── v5.41: карточка организации ──\n";
$oc = $src('app/Controllers/Admin/OrgsController.php');
$op = $src('templates/admin/org/people.php');
$oj = $src('templates/admin/org/logs.php');
$opr = $src('templates/admin/org/projects.php');
ok(str_contains($oc, "if (Org::isMember(\$orgId, (int)\$user['id'])) {")
    && strpos($oc, 'if (Org::isMember($orgId') < strpos($oc, "Org::addMember(\$orgId, (int)\$user['id']"),
    'повторное «Добавить» не трогает роль того, кто уже в составе');
ok(str_contains($oc, "t('В составе: :name.'") && !str_contains($oc, 'добавлен в организацию'),
    'сообщение о добавлении без рода');
ok(!str_contains($oc, 'выдайте доступ к порталам') && !str_contains($src('templates/admin/orgs.php'), 'управляют составом, а не правами'),
    'подсказки не говорят про модель до 5.23');
ok(str_contains($op, '<table class="table table-cards table-people" id="org-people">') && str_contains($op, 'class="grant-row mt-16"'),
    'люди организации на телефоне — карточками, форма одной строкой');
ok(str_contains($opr, '<table class="table table-cards">') && str_contains($opr, '<?php if ($canCreate && $projects !== []): ?>'),
    'сервисы на телефоне — карточками; при пустом списке одна кнопка «Подключить»');
ok(str_contains($oj, 'event_label((string)$r[\'event\'])') && str_contains($oj, "unset(\$meta['org']);")
    && str_contains($app, '.table-log.table-cards td.cell-status { grid-column: 2; grid-row: 1;'),
    'журнал организации — словами, без сырого JSON, время в шапке карточки');
ok(str_contains($oj, "\$runs[array_key_last(\$runs)]['n']++;"), 'журнал организации сворачивает повторы в «×N»');
ok(str_contains($app, '.bento > .stat-tile.col-4 { grid-column: span 4; padding: 12px; }'),
    'плитки чисел на телефоне — в ряд');
$untitled = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SSO_ROOT . '/app')) as $f) {
    if ($f->getExtension() !== 'php') continue;
    preg_match_all("~Audit::log\('([a-z0-9_.]+)'~", (string)file_get_contents((string)$f), $mm);
    foreach ($mm[1] as $ev) if (App\Core\Audit::title($ev) === $ev) $untitled[$ev] = true;
}
ok($untitled === [], 'у каждого события аудита есть название словами', implode(', ', array_keys($untitled)));

echo "\n── v5.42: карточка человека ──\n";
$ur = $src('templates/admin/user/roles.php');
$ua = $ur; // v5.57: доступ и роли — одна страница
$uc = $src('app/Controllers/Admin/UsersController.php');
$js = $src('public/assets/js/app.js');
ok(str_contains($ur, 'data-depends="#f-grant-where" required>') && str_contains($ur, '<option value="" selected><?= esc(t(\'— выберите роль\')) ?></option>')
    && str_contains($js, "if (o.value === '') { blank = o; o.hidden = false; o.disabled = false; return; }")
    && str_contains($js, 'if (!keep) (blank || first || {}).selected = true;'),
    'выдача роли без выбора по умолчанию: первой стояла самая сильная');
ok(str_contains($ur, "' data-confirm=\"' . esc(t('Отозвать роль «:role» (:where)?'") && str_contains($ur, '<?= csrf_field() ?><?= back_field() ?>'),
    'отзыв роли спрашивает и возвращает в «Роли»');
ok(str_contains($uc, "\$back = back_to('/admin/users/' . \$user['id']);\n\n        // client_admin")
    && str_contains($src('templates/admin/user/actions.php'), "csrf_field() . back_field() . '<input type=\"hidden\" name=\"action\""),
    '«Действия» возвращают в «Действия», а не в «Профиль»');
ok(substr_count($ua, '<input type="hidden" name="back" value="<?= esc($here) ?>">') === 2
    && str_contains($ua, "'pending' => [['approve', 'btn-primary', t('Одобрить'), ''], ['revoke',") && !str_contains($ua, "'deny'"),
    'сервисы человека: действия возвращают сюда, «Отклонить» — как в людях портала');
ok(str_contains($uc, "=> !in_array((int)\$c['id'], \$has, true)"), 'в «Выдать доступ» нет уже выданных порталов');
ok(str_contains($ua, '<table class="table table-cards table-people table-where">')
    && str_contains($src('templates/admin/users.php'), '<table class="table table-cards table-people">'),
    'сервисы человека и список людей на телефоне — карточками, статус в шапке');
ok(str_contains($app, 'table.table[data-merge-sides] { table-layout: fixed; }'), 'сравнение при объединении — оба аккаунта в ширину телефона');

echo "\n── v5.59: инструменты ──\n";
$tl = $src('templates/admin/tools.php');
ok(strpos($tl, '<?php foreach ($apiTokens as $t): ?>') < strpos($tl, 'action="/admin/tools/api-token">')
    && str_contains($tl, '<details class="disclosure mt-16"<?= $apiTokens === [] ? \' open\' : \'\' ?>>'),
    'выданные токены — первыми, форма новой выдачи свёрнута, пока токены есть');
ok(str_contains($tl, '<?php elseif ($idle($t)):'), 'забытый токен помечен «давно без дела», а не «активен»');
$para = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SSO_ROOT . '/templates')) as $f) {
    if ($f->getExtension() === 'php' && preg_match("~t\\('[^'\n]*\\(§[0-9]~u", (string)file_get_contents((string)$f))) $para[] = $f->getFilename();
}
ok($para === [], 'номера параграфов внутренних документов на экран не выходят', implode(', ', $para));

echo "\n── v5.43: роли ──\n";
$rc = $src('app/Controllers/Admin/RolesController.php');
$rcard = $src('templates/admin/role_card.php');
$crl = $src('templates/admin/client/roles.php');
$rl = $src('templates/admin/roles.php');
ok(str_contains($rc, "if (!\$role['is_system'] && isset(\$_POST['name'])) {")
    && str_contains($rc, "Role::rename((int)\$role['id'], \$name, \$descr !== '' ? \$descr : null);")
    && str_contains($rcard, "field_text('name', t('Название'), (string)\$role['name']"),
    'свою роль можно переименовать в её карточке');
ok(str_contains($rcard, '<?php if (empty($role[\'is_system\'])): ?>' . "\n<form method=\"post\" action=\"/admin/roles/<?= (int)\$role['id'] ?>/delete\""),
    'свою роль можно удалить из её карточки');
ok(str_contains($rc, "redirect(back_to(\$role['client_id'] !== null\n            ? '/admin/clients/' . (int)\$role['client_id'] . '/roles' : '/admin/roles'));"),
    'после удаления роли портала — к ролям портала');
ok(str_contains($rcard, "<?= breadcrumbs(\$owner !== null\n") && str_contains($rcard, "[t('Роли'), '/admin/clients/' . (int)\$owner['id'] . '/roles']"),
    'крошки роли портала ведут в портал');
ok(str_contains($rc, "preg_match('~^[a-z0-9._-]{2,64}\$~', \$slug)"),
    'машинное имя роли — одно правило с ролью, заведённой по сообщению портала');
ok(str_contains($rc, "t('Сохранено. Ступень роли: :n.'"), 'у роли портала «сохранено» говорит про ступень, а не про права');
ok(str_contains($crl, '<?php if ($openCard): ?><a class="cell-main" href="/admin/roles/')
    && str_contains($crl, "<?php if (empty(\$r['is_system']) && \$mayDelete): ?>")
    && str_contains($crl, "<?php if (\$mayLevel): ?>\n  <form method=\"post\" action=\"/admin/roles/create\""),
    'администратор портала не видит ссылок и кнопок, ведущих в 403');
ok(str_contains($crl, '<table class="table table-cards">'), 'роли портала на телефоне — карточками');
ok(!str_contains($rl, '§9.3') && str_contains($rl, "t('Машинное имя')"), 'в окне новой роли нет ссылок на документ и «слага»');
ok(str_contains($app, '.disclosure > summary.row-between { display: flex; justify-content: flex-start; }'),
    'заголовок «Права в SSO» у треугольника, а не посередине');

echo "\n── v5.44: журналы аудита и почты ──\n";
[, $mt] = App\Core\View::email('security_alert', ['name' => 'Иван', 'message' => 'Новый вход.', 'when' => '20.12.2026 13:42',
    'device' => 'Chrome · Linux', 'ip' => '127.0.0.1', 'action_url' => 'https://example.com/s', 'action_label' => 'Открыть', 'subject' => 's']);
ok(str_contains($mt, "Когда: 20.12.2026 13:42\nУстройство: Chrome · Linux\nIP: 127.0.0.1"),
    'текст письма: подпись и значение не склеены, строки сводки подряд', $mt);
ok(!str_contains($mt, "\n\n\n") && !preg_match('~^[ \t]~m', $mt), 'текст письма без стопок пустых строк и отступов шаблона', $mt);
$lg = $src('templates/admin/logs.php');
$lm = $src('templates/admin/logs_mail.php');
$lcc = $src('app/Controllers/Admin/LogsController.php');
ok(str_contains($lg, '<table class="table table-cards table-log">') && str_contains($lg, "\$runs[array_key_last(\$runs)]['n']++;")
    && str_contains($lg, "    if (\$runs !== [] && \$runs[array_key_last(\$runs)]['k'] === \$k) {")
    && str_contains($lg, "(string)(\$r['meta'] ?? '');"),
    'аудит: повторы одной строкой «×N» (с теми же деталями), время в шапке карточки');
ok(str_contains($lg, "<?php if (\$on !== '' && !\$self): ?>"), 'аудит: «над кем» не повторяет «кто»');
ok(str_contains($lg, "t('Событий: :n'") && str_contains($lg, 'aria-label="<?= esc(t(\'Старше\')) ?>"'),
    'аудит: общее число событий и шаг вперёд-назад');
ok(str_contains($lcc, "redirect(back_to('/admin/logs/mail'));") && str_contains($lm, '<?= csrf_field() ?><?= back_field() ?>')
    && str_contains($lcc, "Flash::success(t('Письмо отправлено.'))"),
    'повтор письма возвращает к тому же фильтру, сообщение переводится');
ok(strpos($lm, 'action="/admin/logs/mail/retry-all"') < strpos($lm, "<?= logs_tabs('mail') ?>"),
    '«Повторить неушедшие» — действием в шапке, а не пилюлей среди фильтров');
ok(str_contains($lm, '<table class="table table-cards table-log">') && str_contains($lm, "(int)\$m['attempts'] > 1 ?"),
    'почта на телефоне: тема заголовком, статус в шапке, без лишних строк');
ok(str_contains($app, '.code-block.code-scroll { white-space: pre-wrap; overflow-wrap: anywhere; }'),
    'текст письма в журнале переносится, а не уезжает за край');

echo "\n── v5.48: опасная зона ──\n";
$authR = new ReflectionClass(App\Core\Auth::class);
$setUser = static function (?array $u) use ($authR): void {
    $authR->setStaticPropertyValue('resolved', true);
    $authR->setStaticPropertyValue('user', $u);
};
$_SESSION = $_SESSION ?? [];
$setUser(['id' => 7, 'password_hash' => 'x']);
$_SESSION['danger_zone']['client:1'] = ['uid' => 7, 'until' => time() + 60];
ok(App\Core\DangerZone::unlocked('client:1'), 'открытая зона открыта тому, кто её открыл');
$setUser(['id' => 8, 'password_hash' => 'x']);
ok(!App\Core\DangerZone::unlocked('client:1'), 'вошедший следом в том же браузере не получает чужую открытую зону');
$_SESSION['danger_zone']['client:1'] = time() + 60;
ok(!App\Core\DangerZone::unlocked('client:1'), 'зона старого вида (без хозяина) считается закрытой');
$setUser(['id' => 9, 'password_hash' => null]);
$authR->setStaticPropertyValue('session', ['id' => 1, 'created_at' => gmdate('Y-m-d H:i:s')]);
$g = danger_gate('/admin/clients/1/danger');
ok(str_contains($g, 'data-danger-fresh') && !str_contains($g, 'type="password"'), 'без пароля и сразу после входа — одна кнопка, без поля пароля', $g);
$authR->setStaticPropertyValue('session', ['id' => 1, 'created_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
$g = danger_gate('/admin/clients/1/danger');
ok(str_contains($g, 'data-danger-relogin') && str_contains($g, 'action="/profile/settings/relogin"'), 'без пароля и давно вошёл — «Войти заново»', $g);
$authR->setStaticPropertyValue('session', null);
$setUser(null);
unset($_SESSION['danger_zone']);
$authSrc = $src('app/Core/Auth.php');
ok(str_contains($authSrc, "unset(\$_SESSION['impersonate_user_id'], \$_SESSION['danger_zone']);"), 'выход закрывает открытые опасные зоны');
$dz = $src('app/Core/DangerZone.php');
ok(str_contains($dz, "if (!Auth::confirmed(\$me, \$password)) {") && !str_contains($dz, 'задайте его в профиле'),
    'опасную зону без пароля открывает недавний вход, как удаление аккаунта');
$hl = $src('app/helpers.php');
ok(str_contains($hl, "' data-danger-relogin>'") && str_contains($hl, "' data-danger-fresh>'")
    && str_contains($src('app/Controllers/ProfileSettingsController.php'), "\$_SESSION['return_to'] = back_to('/profile/settings');"),
    'без пароля: «Войти заново» с возвратом в зону или одна кнопка сразу после входа');

echo "\n" . ($failed === 0 ? "✓ все $passed проверок" : "✗ провалов: $failed из " . ($passed + $failed)) . "\n";
exit($failed === 0 ? 0 : 1);
