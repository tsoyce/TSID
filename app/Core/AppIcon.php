<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Значок приложения на домашнем экране (v5.51; раньше — внутри PwaController).
 *
 * До 5.51 знак вкладки клался как есть на плашку в цвет акцента. Знак обычно
 * того же цвета, что и акцент, — и сине-бирюзовый на синем читался пятном.
 * Теперь:
 *   · знак, который на плашке виден плохо, рисуется одним цветом — белым или
 *     почти чёрным, что контрастнее, — а его собственный цвет уходит в
 *     градиент плашки, и значок остаётся узнаваемым;
 *   · знак, который виден хорошо, остаётся в своих цветах;
 *   · готовая квадратная картинка занимает значок целиком, без плашки.
 *
 * Знак вписывается по диагонали, а не по стороне: широкий по стороне
 * получался мелким, а в круглой маске Android видимая часть — круг.
 */
final class AppIcon
{
    /** Диагональ знака в долях стороны: обычная плитка и круглая маска Android. */
    private const DIAGONAL = 0.8;
    private const DIAGONAL_MASKABLE = 0.7;

    /** Ниже этого контраста с плашкой точка знака считается нечитаемой. */
    private const VISIBLE = 2.5;

    /** Исходник: свой значок приложения, без него — значок вкладки. */
    public static function source(): ?string
    {
        if ((string)setting('branding.app_icon_v', '') !== '') {
            $own = Image::find(Branding::dir() . '/app_icon');
            if ($own !== null) return $own;
        }
        return branding_favicon_file();
    }

    /**
     * PNG значка. $shape: icon — со скруглением и прозрачными углами;
     * maskable и apple — квадрат без прозрачности, форму режет система (на
     * прозрачных углах iOS показывает чёрное).
     */
    public static function png(int $size, string $accent, string $shape, ?string $src): ?string
    {
        if (!function_exists('imagecreatetruecolor')) return null;

        /* В двойном размере с уменьшением: эллипс GD рисует лесенкой. */
        $big = self::draw($size * 2, Palette::normalize($accent), $shape === 'maskable', $src);
        $out = Image::canvas($size, $size);
        imagecopyresampled($out, $big, 0, 0, 0, 0, $size, $size, $size * 2, $size * 2);
        imagedestroy($big);
        if ($shape === 'icon') self::roundCorners($out, $size, $size * 0.225);

        ob_start();
        imagepng($out, null, 9);
        $png = (string)ob_get_clean();
        imagedestroy($out);
        return $png;
    }

    private static function draw(int $size, string $accent, bool $maskable, ?string $src): \GdImage
    {
        $im = Image::canvas($size, $size);
        $onInk = Palette::derive($accent)['on_ink'];
        $logo = $src !== null ? Image::load($src, $size) : false;
        $look = $logo !== false ? self::look($logo, $accent) : null;

        if ($logo === false || $look === null) {
            /* Знака нет или он пуст — точка, которой интерфейс подменяет
               ненайденный логотип (см. branding_logo_html). */
            self::gradient($im, $size, $accent, Palette::blend($accent, '#000000', 0.22));
            [$r, $g, $b] = self::rgb($onInk);
            $dot = (int)round($size * ($maskable ? 0.34 : 0.42));
            imagefilledellipse($im, intdiv($size, 2), intdiv($size, 2), $dot, $dot, (int)imagecolorallocate($im, $r, $g, $b));
            return $im;
        }

        [$x, $y, $w, $h] = $look['box'];
        if ($look['tile']) {
            /* Готовая плитка: под её собственные скруглённые углы — её же цвет. */
            self::gradient($im, $size, $look['edge'], $look['edge']);
            imagealphablending($im, true);
            imagecopyresampled($im, $logo, 0, 0, $x, $y, $size, $size, $w, $h);
            imagedestroy($logo);
            return $im;
        }

        if ($look['recolor']) {
            /* Свой цвет у знака есть — он второй в градиенте; серый и чёрный
               дали бы грязь, для них плашка просто темнеет к углу. */
            $second = $look['vivid'] ? $look['color'] : Palette::blend($accent, '#000000', 0.22);
            $dark = $onInk !== '#FFFFFF';
            self::gradient($im, $size, Palette::fit($accent, [$onInk], 3.2, $dark), Palette::fit($second, [$onInk], 3.2, $dark));
            [$r, $g, $b] = self::rgb($onInk);
            imagefilter($logo, IMG_FILTER_BRIGHTNESS, -255);
            imagefilter($logo, IMG_FILTER_COLORIZE, $r, $g, $b, 0);
        } else {
            self::gradient($im, $size, $accent, $accent);
        }
        $k = $size * ($maskable ? self::DIAGONAL_MASKABLE : self::DIAGONAL) / hypot($w, $h);
        $dw = (int)round($w * $k);
        $dh = (int)round($h * $k);
        imagealphablending($im, true);
        imagecopyresampled($im, $logo, intdiv($size - $dw, 2), intdiv($size - $dh, 2), $x, $y, $dw, $dh, $w, $h);
        imagedestroy($logo);
        return $im;
    }

    /**
     * Что за знак: где он на холсте, готовая ли это плитка, виден ли на
     * акценте и какого он цвета. Смотрим на копию в 64 точки: на полном
     * размере перебор пикселей занял бы секунды. null — картинка пуста.
     *
     * @return array{box: array{int,int,int,int}, tile: bool, edge: string, recolor: bool, vivid: bool, color: string}|null
     */
    public static function look(\GdImage $logo, string $accent): ?array
    {
        $w = imagesx($logo);
        $h = imagesy($logo);
        $k = 64 / max($w, $h);
        $sw = max(1, (int)round($w * $k));
        $sh = max(1, (int)round($h * $k));
        $s = Image::canvas($sw, $sh);
        imagecopyresampled($s, $logo, 0, 0, 0, 0, $sw, $sh, $w, $h);

        $minX = $sw; $minY = $sh; $maxX = $maxY = -1;
        $sum = [0, 0, 0];
        $solid = $hidden = 0;
        for ($y = 0; $y < $sh; $y++) {
            for ($x = 0; $x < $sw; $x++) {
                $c = imagecolorat($s, $x, $y);
                $alpha = ($c >> 24) & 127;
                if ($alpha > 110) continue;
                $minX = min($minX, $x); $maxX = max($maxX, $x);
                $minY = min($minY, $y); $maxY = max($maxY, $y);
                if ($alpha > 40) continue;
                $rgb = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
                foreach ($rgb as $i => $v) $sum[$i] += $v;
                $solid++;
                if (Palette::contrast(vsprintf('#%02X%02X%02X', $rgb), $accent) < self::VISIBLE) $hidden++;
            }
        }
        if ($maxX < 0 || $solid === 0) {
            imagedestroy($s);
            return null;
        }
        $bw = $maxX - $minX + 1;
        $bh = $maxY - $minY + 1;
        $avg = array_map(static fn(int $v): int => (int)round($v / $solid), $sum);
        $tile = $solid / ($bw * $bh) >= 0.9 && min($bw, $bh) / max($bw, $bh) >= 0.9;
        $e = imagecolorat($s, intdiv($minX + $maxX, 2), min($maxY, $minY + 1));
        imagedestroy($s);
        $bx = (int)floor($minX / $k);
        $by = (int)floor($minY / $k);
        return [
            'box' => [$bx, $by, min($w - $bx, (int)ceil($bw / $k)), min($h - $by, (int)ceil($bh / $k))],
            'tile' => $tile,
            'edge' => sprintf('#%02X%02X%02X', ($e >> 16) & 255, ($e >> 8) & 255, $e & 255),
            'recolor' => $hidden / $solid > 0.2,
            'vivid' => max($avg) - min($avg) >= 40,
            'color' => vsprintf('#%02X%02X%02X', $avg),
        ];
    }

    /** Градиент по диагонали: считаем в 64 точки и растягиваем. */
    private static function gradient(\GdImage $im, int $size, string $from, string $to): void
    {
        $n = 64;
        $g = imagecreatetruecolor($n, $n);
        for ($d = 0; $d <= 2 * ($n - 1); $d++) {
            [$r, $gr, $b] = self::rgb(Palette::blend($from, $to, $d / (2 * ($n - 1))));
            $c = (int)imagecolorallocate($g, $r, $gr, $b);
            for ($x = max(0, $d - $n + 1); $x <= min($n - 1, $d); $x++) imagesetpixel($g, $x, $d - $x, $c);
        }
        imagecopyresampled($im, $g, 0, 0, 0, 0, $size, $size, $n, $n);
        imagedestroy($g);
    }

    /** Скруглить углы готового значка: прозрачность по доле точки внутри дуги. */
    private static function roundCorners(\GdImage $im, int $size, float $radius): void
    {
        imagealphablending($im, false);
        $n = (int)ceil($radius);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $in = max(0.0, min(1.0, $radius - hypot($radius - $x - 0.5, $radius - $y - 0.5) + 0.5));
                if ($in >= 1.0) continue;
                foreach ([[$x, $y], [$size - 1 - $x, $y], [$x, $size - 1 - $y], [$size - 1 - $x, $size - 1 - $y]] as [$px, $py]) {
                    $c = imagecolorat($im, $px, $py);
                    imagesetpixel($im, $px, $py, ($c & 0xFFFFFF) | ((int)round(127 * (1 - $in)) << 24));
                }
            }
        }
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        return [(int)hexdec(substr($h, 0, 2)), (int)hexdec(substr($h, 2, 2)), (int)hexdec(substr($h, 4, 2))];
    }
}
