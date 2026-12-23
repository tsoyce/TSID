<?php
/**
 * Значок приложения и манифест (v5.51).
 *
 * До 5.51 знак вкладки клался как есть на плашку в цвет акцента: знак того же
 * цвета сливался с ней, у iPhone под скруглением были чёрные углы, а готовая
 * квадратная картинка сидела на чужой плашке. Проверяется сама картинка — по
 * пикселям, а не по исходнику.
 *
 * Запуск: php tests/app_icon.php  (нужен dev-сервер на :8710)
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

use App\Core\AppIcon;
use App\Core\Branding;
use App\Core\DB;
use App\Core\Image;
use App\Core\Palette;
use App\Core\Setting;

const SSO = 'http://localhost:8710';
$passed = 0;
$failed = 0;
$JAR = sys_get_temp_dir() . '/app-icon-test.txt';
@unlink($JAR);
$tmp = sys_get_temp_dir() . '/app-icon-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0700, true);
$own = Branding::dir() . '/app_icon';
$was = [];
foreach (['branding.app_icon_v', 'look.theme'] as $k) $was[$k] = Setting::get($k);
$ownWas = Image::find($own);
if ($ownWas !== null) rename($ownWas, $tmp . '/' . basename($ownWas));

const ACCENT = '#1D55FC';

/** Прозрачный холст со знаком: широкая полоса 300×150 в своём цвете. */
$mark = static function (string $hex) use ($tmp): string {
    $im = Image::canvas(400, 400);
    [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
    imagefilledrectangle($im, 50, 125, 349, 274, (int)imagecolorallocate($im, $r, $g, $b));
    imagepng($im, $f = $tmp . '/mark-' . ltrim($hex, '#') . '.png');
    return $f;
};
/** [цвет, прозрачность 0…127] точки. */
$at = static function (\GdImage $im, int $x, int $y): array {
    $c = imagecolorat($im, $x, $y);
    return [sprintf('#%06X', $c & 0xFFFFFF), ($c >> 24) & 127];
};
$draw = static fn(string $shape, ?string $src, int $size = 192): \GdImage
    => imagecreatefromstring((string)AppIcon::png($size, ACCENT, $shape, $src));

try {
    echo "── Картинка ──\n";
    $im = $draw('icon', $mark('#0D9BB5'));
    [$fg] = $at($im, 96, 96);
    [$top] = $at($im, 60, 8);
    [$bottom] = $at($im, 132, 184);
    ok($fg === '#FFFFFF', 'знак, который теряется на акценте, — белый', $fg);
    ok($top !== $bottom && Palette::contrast($fg, $top) >= 3 && Palette::contrast($fg, $bottom) >= 3,
        'его цвет ушёл в градиент, и знак виден на обоих концах', "$top → $bottom");
    ok($at($im, 0, 0)[1] === 127 && $at($im, 191, 191)[1] === 127, 'обычный значок — с прозрачными углами');

    $im = $draw('icon', $mark('#FFD400'));
    ok($at($im, 96, 96)[0] === '#FFD400' && $at($im, 60, 8)[0] === ACCENT, 'видимый знак остаётся в своём цвете');

    foreach (['apple' => 180, 'maskable' => 192] as $shape => $size) {
        $im = $draw($shape, $mark('#0D9BB5'), $size);
        $e = $size - 1;
        ok(imagesx($im) === $size && max($at($im, 0, 0)[1], $at($im, $e, 0)[1], $at($im, 0, $e)[1], $at($im, $e, $e)[1]) === 0,
            "$shape: углы непрозрачные — форму режет система");
    }
    /* Безопасная зона maskable — круг в 80% стороны: край знака внутри. */
    $im = $draw('maskable', $mark('#0D9BB5'));
    $far = 0.0;
    for ($y = 0; $y < 192; $y++) for ($x = 0; $x < 192; $x++) {
        if ($at($im, $x, $y)[0] === '#FFFFFF') $far = max($far, hypot($x - 95.5, $y - 95.5));
    }
    ok($far > 48 && $far <= 192 * 0.4, 'знак в безопасной зоне маски и не мелкий', (string)$far);

    $t = Image::canvas(400, 400);
    imagefilledrectangle($t, 0, 0, 399, 399, (int)imagecolorallocate($t, 20, 20, 23));
    imagefilledrectangle($t, 150, 150, 249, 249, (int)imagecolorallocate($t, 255, 80, 80));
    imagepng($t, $tmp . '/tile.png');
    $im = $draw('apple', $tmp . '/tile.png', 180);
    ok($at($im, 2, 90)[0] === '#141417' && $at($im, 90, 90)[0] === '#FF5050', 'готовая плитка — во весь значок, без плашки');
    $im = $draw('icon', null);
    ok($at($im, 96, 96)[0] === '#FFFFFF' && $at($im, 96, 6)[1] === 0, 'без знака — точка на плашке');
    imagepng(Image::canvas(40, 40), $tmp . '/empty.png');
    ok($at($draw('icon', $tmp . '/empty.png'), 96, 96)[0] === '#FFFFFF', 'пустая картинка — тоже точка, а не ошибка');

    echo "\n── Манифест и страница ──\n";
    Setting::set('look.theme', json_encode(['theme_default' => 'dark']));
    Setting::flush();
    [$st, $body] = http('GET', SSO . '/manifest.webmanifest');
    $m = json_decode($body, true);
    ok($st === 200 && $m['background_color'] === branding_page_color(true) && $m['theme_color'] === $m['background_color'],
        'заставка и полоса — цвет тёмной страницы', $body);
    ok(!isset($m['orientation']), 'ориентация не заперта');
    ok(count($m['icons']) === 4 && !str_contains($body, 'image/svg'), 'иконки — только готовые плитки');
    foreach ($m['icons'] as $i) {
        [$st, $png, , $ctype] = http('GET', SSO . $i['src']);
        $info = getimagesizefromstring($png);
        ok($st === 200 && $ctype === 'image/png' && $info[0] . 'x' . $info[1] === $i['sizes'], $i['purpose'] . ' ' . $i['sizes']);
    }
    $anon = sys_get_temp_dir() . '/app-icon-anon.txt';
    [, $login] = http('GET', SSO . '/login', [], [], $anon);
    ok(preg_match('~apple-touch-icon" href="(/pwa/apple-180\.png\?v=\w+)"~', $login, $a) === 1, 'у страницы свой значок для iPhone');
    [$st, $png] = http('GET', SSO . ($a[1] ?? '/x'));
    ok($st === 200 && (getimagesizefromstring($png)[0] ?? 0) === 180, 'и он отдаётся 180×180');
    ok(substr_count($login, 'name="theme-color"') === 2 && str_contains($login, branding_page_color(true)), 'полоса браузера — на обе темы');
    [$st] = http('GET', SSO . '/pwa/apple-512.png');
    ok($st === 404, 'чужой размер — 404');

    echo "\n── Свой значок в «Брендинге» ──\n";
    DB::run('UPDATE {users} SET totp_secret = NULL, totp_enabled_at = NULL WHERE email = ?', ['admin@test.local']);
    DB::run('DELETE FROM {rate_limits}');
    [, $lp] = http('GET', SSO . '/login');
    http('POST', SSO . '/login', ['_csrf' => csrfOf($lp), 'identity' => 'admin@test.local', 'password' => 'correct-horse-battery']);
    [, $page] = http('GET', SSO . '/admin/settings');
    $form = ['_csrf' => csrfOf($page), 'section' => 'branding', 'name' => (string)Setting::appName(),
        'accent' => (string)Setting::get('branding.accent')];
    [$st] = upload(SSO . '/admin/settings/save', $form, ['app_icon' => [$tmp . '/tile.png', 'image/png', 'tile.png']]);
    Setting::flush();
    ok($st === 302 && is_file($own . '.png') && AppIcon::source() === $own . '.png', 'картинка принята и стала значком', "st=$st");
    [, $m2] = http('GET', SSO . '/manifest.webmanifest');
    $src = json_decode($m2, true)['icons'][0]['src'];
    ok($src !== $m['icons'][0]['src'], 'адрес иконки сменился — домашний экран возьмёт новую');
    [, $png] = http('GET', SSO . $src);
    ok($at(imagecreatefromstring($png), 96, 96)[0] === '#FF5050', 'в приложении — она');
    [, $look] = http('GET', SSO . '/admin/appearance');
    ok(str_contains($look, 'name="app_icon"') && str_contains($look, 'name="app_icon_delete"'), 'поле и «убрать» — в «Оформлении»');
    upload(SSO . '/admin/settings/save', $form + ['app_icon_delete' => '1'], []);
    Setting::flush();
    clearstatcache(); // файл убрал сервер, а не этот процесс
    ok(!is_file($own . '.png') && AppIcon::source() === branding_favicon_file(), 'убрали — снова из значка вкладки');
} finally {
    Image::remove($own);
    if ($ownWas !== null) rename($tmp . '/' . basename($ownWas), $ownWas);
    foreach ($was as $k => $v) $v === null ? Setting::delete($k) : Setting::set($k, $v);
    foreach ((array)glob($tmp . '/*') as $f) @unlink((string)$f);
    @rmdir($tmp);
}

echo "\n══ Итог ══\n";
printf("Пройдено: %d, провалено: %d\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
