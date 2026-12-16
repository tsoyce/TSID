<?php
/**
 * Картинки (v5.20): логотип, favicon и иконка портала — svg как есть,
 * растр без обязательного webp.
 *
 * До 5.20 «Брендинг» отвергал SVG сообщением «нужен GD с webp»: GD вектор не
 * читает, а текст ошибки говорил о другом. Здесь проверяется, что:
 *   · SVG принимается и хранится как есть, но без скриптов, обработчиков,
 *     внешних ссылок и DOCTYPE;
 *   · без webp растр пишется в png, и find() отдаёт свежий вариант;
 *   · SVG отдаётся с запрещающим CSP — даже по прямой ссылке скрипт не идёт;
 *   · загрузка через «Брендинг» SVG сохраняет и ставит в шапку.
 *
 * Запуск: php tests/images.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\DB;
use App\Core\Image;
use App\Core\Setting;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$JAR = sys_get_temp_dir() . '/images-test.txt';
@unlink($JAR);
$tmp = sys_get_temp_dir() . '/images-test-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0700, true);
$brand = SSO_ROOT . '/storage/avatars/branding';
$aside = $tmp . '/branding-aside';
$logoWas = Setting::get('branding.logo_v');
$iconBase = SSO_ROOT . '/storage/avatars/clients/990' . random_int(100, 999);

$evil = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"'
    . ' width="437" height="260" onload="alert(1)">'
    . '<script>alert(2)</script>'
    . '<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject>'
    . '<defs><linearGradient id="g"><stop offset="0" stop-color="#d45bb4"/></linearGradient></defs>'
    . '<style>@import url(https://evil.example/x.css);</style>'
    . '<a xlink:href="javascript:alert(3)"><path d="M0 0h10v10z" fill="url(#g)"/></a>'
    . '<use href="https://evil.example/s.svg#a"/><use href="#g"/>'
    . '<rect width="5" height="5" style="fill:url(https://evil.example/p)"/>'
    . '</svg>';

try {
    echo "── Чистка SVG ──\n";
    $clean = (string)Image::svg($evil);
    ok($clean !== '' && str_contains($clean, '<path d="M0 0h10v10z" fill="url(#g)"/>') && str_contains($clean, 'linearGradient'),
        'знак и градиент остаются', $clean);
    ok(!str_contains($clean, 'onload') && !str_contains($clean, '<script') && !str_contains($clean, 'foreignObject'),
        'скрипт, обработчик и foreignObject выброшены', $clean);
    ok(!str_contains($clean, 'evil.example') && !str_contains($clean, 'javascript:') && str_contains($clean, 'href="#g"'),
        'внешние ссылки и стили убраны, ссылка внутрь файла — на месте', $clean);
    ok(str_contains($clean, 'viewBox="0 0 437 260"'), 'viewBox достроен из размеров — масштабируется', $clean);
    ok(Image::svg('<!DOCTYPE svg [<!ENTITY a "x">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>') === null,
        'DOCTYPE с сущностями — отказ');
    ok(Image::svg('<svg viewBox="0 0 1 1"/>') === null, 'без пространства имён SVG — не SVG');
    ok(Image::isSvg("\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<!-- Inkscape -->\n<svg xmlns=\"http://www.w3.org/2000/svg\">")
        && !Image::isSvg("\x89PNG\r\n"), 'SVG узнаётся по содержимому, а не по имени');

    echo "\n── Растр без webp ──\n";
    $gd = imagecreatetruecolor(40, 20);
    $base = $tmp . '/pic';
    ok(Image::saveSvg($clean, $base) === 'pic.svg', 'svg записан');
    ok(Image::saveRaster($gd, $base, 90, false) === 'pic.png' && Image::find($base) === $base . '.png'
        && !is_file($base . '.svg'), 'без webp — png, и старый svg убран: find() не отдаст прежний');
    $sq = Image::square($gd, 16);
    ok(imagesx($sq) === 16 && imagesy($sq) === 16 && imagesx(Image::fitHeight($gd, 96, 600)) === 192,
        'квадрат и вписывание по высоте');
    Image::remove($base);
    ok(Image::find($base) === null, 'remove() убирает все варианты');

    echo "\n── Отдача ──\n";
    file_put_contents($iconBase . '.svg', $clean);
    [$st, $body, , $ctype, $hdr] = http('GET', SSO . '/client-icon/' . basename($iconBase));
    ok($st === 200 && str_contains($ctype, 'image/svg+xml') && str_contains($body, '<path'), 'иконка-SVG отдаётся как svg', "st=$st $ctype");
    ok(preg_match("~Content-Security-Policy:[^\n]*default-src 'none'[^\n]*sandbox~i", $hdr) === 1,
        'с запрещающим CSP и sandbox', $hdr);
    Image::remove($iconBase);

    echo "\n── «Брендинг» ──\n";
    DB::run('UPDATE {users} SET totp_secret = NULL, totp_enabled_at = NULL WHERE email = ?', ['admin@test.local']);
    DB::run('DELETE FROM {rate_limits}');
    if (is_dir($brand)) { @mkdir($aside, 0700, true); foreach ((array)glob($brand . '/logo.*') as $f) rename($f, $aside . '/' . basename($f)); }
    [, $lp] = http('GET', SSO . '/login');
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => 'admin@test.local', 'password' => 'correct-horse-battery']);
    [, $page] = http('GET', SSO . '/admin/settings');
    file_put_contents($tmp . '/logo.svg', $evil);
    [$st] = upload(SSO . '/admin/settings/save', ['_csrf' => csrfOf($page), 'section' => 'branding',
        'name' => (string)Setting::appName(), 'accent' => (string)Setting::get('branding.accent')],
        ['logo' => [$tmp . '/logo.svg', 'image/svg+xml', 'logo.svg']]);
    Setting::flush();
    ok($st === 302 && is_file($brand . '/logo.svg') && !str_contains((string)file_get_contents($brand . '/logo.svg'), 'script'),
        'SVG-логотип принят и сохранён чистым', "st=$st");
    [, $prof] = http('GET', SSO . '/profile');
    ok(str_contains($prof, '/branding/logo.svg?v='), 'и стоит в шапке');
    [$st, , , $ctype] = http('GET', SSO . '/branding/logo.svg');
    ok($st === 200 && str_contains($ctype, 'image/svg+xml'), 'логотип отдаётся');
    [$st] = http('GET', SSO . '/branding/..%2Fconfig.svg');
    ok($st === 404, 'чужое имя — 404');

    echo "\n── Скрипт группы проектов (v5.25) ──\n";
    $form = ['_csrf' => csrfOf($page), 'section' => 'branding', 'name' => (string)Setting::appName(),
        'accent' => (string)Setting::get('branding.accent'), 'group_here' => 'my-site'];
    [, $prof] = http('GET', SSO . '/profile');
    ok(!str_contains($prof, 'data-group-slot'), 'без загрузки слотов нет — по умолчанию ничего не меняется');
    file_put_contents($tmp . '/group.js', "document.documentElement.dataset.g = '1';");
    [$st] = upload(SSO . '/admin/settings/save', $form, ['group' => [$tmp . '/group.js', 'text/javascript', 'group.js']]);
    Setting::flush();
    ok($st === 302 && is_file($brand . '/group.js'), 'скрипт группы принят', "st=$st");
    [, $prof] = http('GET', SSO . '/profile');
    ok(str_contains($prof, '/branding/group.js?v=') && str_contains($prof, 'data-here="my-site"'),
        'скрипт стоит на странице с меткой сайта');
    ok(str_contains($prof, 'data-group-slot="icon"') && str_contains($prof, 'data-group-slot="created"'),
        'слоты в шапке и подвале');
    [, $login] = http('GET', SSO . '/login', [], [], sys_get_temp_dir() . '/images-anon.txt');
    ok(str_contains($login, 'data-group-slot="created"'), 'и в подвале экрана входа');

    /* v5.26: адрес общей настройки группы — в data-config и в connect-src, только https */
    [, , , , $hdr] = http('GET', SSO . '/profile');
    ok(stripos($hdr, 'group.example') === false, 'без адреса настройки политика не открыта');
    upload(SSO . '/admin/settings/save', $form + ['group_config' => 'https://group.example/group/config.json'], []);
    Setting::flush();
    [, $prof, , , $hdr] = http('GET', SSO . '/profile');
    ok(str_contains($prof, 'data-config="https://group.example/group/config.json"'), 'адрес настройки — у скрипта группы');
    ok(preg_match('~connect-src[^;]*https://group\.example~i', $hdr) === 1, 'и открыт в connect-src', substr($hdr, 0, 300));
    upload(SSO . '/admin/settings/save', $form + ['group_config' => 'http://group.example/x'], []);
    Setting::flush();
    ok(Setting::get('branding.group_config') === 'https://group.example/group/config.json', 'адрес без https не принят');
    [$st, $body, , $ctype, $hdr] = http('GET', SSO . '/branding/group.js');
    ok($st === 200 && str_contains($ctype, 'javascript') && str_contains($body, 'dataset.g')
        && stripos($hdr, 'nosniff') !== false, 'отдаётся как javascript с nosniff', "st=$st $ctype");
    file_put_contents($tmp . '/bad.js', "<?php echo 'x';");
    upload(SSO . '/admin/settings/save', $form, ['group' => [$tmp . '/bad.js', 'text/javascript', 'bad.js']]);
    ok(str_contains((string)file_get_contents($brand . '/group.js'), 'dataset.g'), 'файл с PHP-тегом отвергнут');
    upload(SSO . '/admin/settings/save', $form + ['group_delete' => '1'], []);
    Setting::flush();
    [, $prof] = http('GET', SSO . '/profile');
    [$st] = http('GET', SSO . '/branding/group.js');
    clearstatcache(); // файл проверялся выше: без сброса PHP ответит из кеша stat
    ok(!is_file($brand . '/group.js') && !str_contains($prof, 'data-group-slot') && $st === 404, 'убран — слотов и файла нет', 'file=' . (int)is_file($brand . '/group.js') . ' slot=' . (int)str_contains($prof, 'data-group-slot') . " st=$st");
} finally {
    foreach ((array)glob($brand . '/logo.*') as $f) @unlink($f);
    @unlink($brand . '/group.js');
    Setting::delete('branding.group_v');
    Setting::delete('branding.group_here');
    Setting::delete('branding.group_config');
    @unlink(sys_get_temp_dir() . '/images-anon.txt');
    foreach ((array)glob($aside . '/*') as $f) rename($f, $brand . '/' . basename($f));
    if ($logoWas === null) Setting::delete('branding.logo_v'); else Setting::set('branding.logo_v', (string)$logoWas);
    Image::remove($iconBase);
    foreach ((array)glob($tmp . '/*') as $f) @unlink($f);
    @rmdir($aside); @rmdir($tmp);
    @unlink($JAR);
}

echo "\n══ Итог ══\nПройдено: $passed, провалено: $failed\n";
exit($failed > 0 ? 1 : 0);
