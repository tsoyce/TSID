<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Картинки: разбор, сохранение и отдача — один механизм для логотипа,
 * favicon и иконки портала.
 *
 * v5.4: разбор с потолком по пикселям.
 * v5.20: SVG хранится как есть, после чистки, — он легче любого растра и
 * чёткий на любом экране. Растр пишется в webp, а если GD собран без webp —
 * в png: раньше такой сервер просто отказывал «нужен GD с webp».
 */
final class Image
{
    /** 25 мегапикселей: 5000×5000, больше любого разумного аватара и логотипа. */
    public const MAX_PIXELS = 25_000_000;

    /** Варианты одного файла по порядку предпочтения: вектор, потом растр. */
    public const EXTS = ['svg', 'webp', 'png'];

    public const TYPES = ['svg' => 'image/svg+xml', 'webp' => 'image/webp', 'png' => 'image/png'];

    /** Потолок SVG: знак весит килобайты, мегабайт — это уже не логотип. */
    public const SVG_MAX = 512 * 1024;

    /*
     * Белый список элементов SVG. Чего в нём нет — выбрасывается вместе с
     * содержимым: script, foreignObject (там живой HTML), metadata и
     * служебные узлы редакторов.
     */
    private const SVG_TAGS = [
        'svg', 'g', 'a', 'defs', 'symbol', 'use', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textPath', 'image',
        'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask',
        'filter', 'feGaussianBlur', 'feOffset', 'feBlend', 'feColorMatrix', 'feComposite',
        'feFlood', 'feMerge', 'feMergeNode', 'feMorphology', 'feDropShadow',
    ];

    public static function fromBytes(string $bytes): \GdImage|false
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) return false;
        return @imagecreatefromstring($bytes);
    }

    /**
     * Картинка с диска для рисования поверх (иконки PWA). SVG растрируется
     * Imagick, если он есть; GD вектор не читает.
     */
    public static function load(string $path, int $side): \GdImage|false
    {
        $bytes = (string)@file_get_contents($path);
        if (!str_ends_with($path, '.svg')) return self::fromBytes($bytes);
        if (!class_exists(\Imagick::class)) return false;
        try {
            $im = new \Imagick();
            $im->setBackgroundColor(new \ImagickPixel('transparent'));
            $im->setResolution(288, 288);
            $im->readImageBlob($bytes);
            $im->setImageFormat('png32');
            $im->thumbnailImage($side, $side, true);
            $png = $im->getImageBlob();
            $im->clear();
            return self::fromBytes($png);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Похоже ли на SVG — по содержимому, а не по имени файла. */
    public static function isSvg(string $bytes): bool
    {
        $head = ltrim(substr($bytes, 0, 2048), "\xEF\xBB\xBF \t\r\n");
        return preg_match('~^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]~is', $head) === 1;
    }

    /**
     * Чистый SVG или null.
     *
     * Файл открывают по прямой ссылке, и тогда браузер исполняет в нём
     * скрипты от имени нашего домена. Поэтому — белый список элементов,
     * никаких on*-атрибутов, ссылки только внутрь файла или на data:-растр,
     * в стилях — ни @import, ни внешних url(). DOCTYPE отвергается целиком:
     * через сущности идут и «миллиард смехов», и чтение файлов.
     */
    public static function svg(string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::SVG_MAX) return null;
        if (stripos($bytes, '<!DOCTYPE') !== false || stripos($bytes, '<!ENTITY') !== false) return null;
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->documentElement;
        if (!$ok || $root === null || $root->localName !== 'svg'
            || $root->namespaceURI !== 'http://www.w3.org/2000/svg') return null;

        self::svgClean($root);

        /* Без viewBox картинка не масштабируется: в шапке высотой 26 px её
           обрезало бы до левого верхнего угла. Берём его из width/height. */
        if (!$root->hasAttribute('viewBox')) {
            $w = (float)$root->getAttribute('width');
            $h = (float)$root->getAttribute('height');
            if ($w <= 0 || $h <= 0) return null;
            $root->setAttribute('viewBox', '0 0 ' . self::num($w) . ' ' . self::num($h));
        }
        $out = $doc->saveXML($root);
        return is_string($out) && $out !== '' ? $out : null;
    }

    /** Ширина к высоте у SVG — по viewBox. */
    public static function svgRatio(string $svg): float
    {
        if (preg_match('~viewBox="\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)~', $svg, $m) === 1 && (float)$m[2] > 0) {
            return (float)$m[1] / (float)$m[2];
        }
        return 1.0;
    }

    private static function svgClean(\DOMElement $el): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $name = strtolower($attr->nodeName);
            $value = (string)$attr->value;
            $isHref = $name === 'href' || $name === 'xlink:href';
            $bad = str_starts_with($name, 'on')
                || ($attr->namespaceURI !== null && !$isHref && $name !== 'xml:space')
                || ($isHref && !self::svgSafeRef($value))
                || preg_match('~javascript:|expression\s*\(|@import~i', $value) === 1
                || self::svgExternalUrl($value);
            if ($bad) $el->removeAttributeNode($attr);
        }
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if ($child->namespaceURI !== 'http://www.w3.org/2000/svg' || !in_array($child->localName, self::SVG_TAGS, true)) {
                    $el->removeChild($child);
                    continue;
                }
                if ($child->localName === 'style'
                    && (preg_match('~@import|javascript:|expression\s*\(~i', $child->textContent) === 1
                        || self::svgExternalUrl($child->textContent))) {
                    $el->removeChild($child);
                    continue;
                }
                self::svgClean($child);
            } elseif ($child instanceof \DOMProcessingInstruction || $child instanceof \DOMComment) {
                $el->removeChild($child);
            }
        }
    }

    /** Ссылка внутрь файла или растр в data: — остальное ведёт наружу. */
    private static function svgSafeRef(string $v): bool
    {
        $v = trim($v);
        return str_starts_with($v, '#') || preg_match('~^data:image/(png|jpeg|gif|webp);base64,~i', $v) === 1;
    }

    /** url(...) не на якорь внутри файла. */
    private static function svgExternalUrl(string $v): bool
    {
        if (preg_match_all('~url\(\s*[\'"]?\s*([^\'")\s]*)~i', $v, $m) === 0) return false;
        foreach ($m[1] as $u) {
            if (!str_starts_with($u, '#')) return true;
        }
        return false;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }

    /**
     * Растр в $base.webp, а без webp в GD — в $base.png. Возвращает имя
     * записанного файла; прочие варианты того же $base убираются, чтобы
     * find() не отдал старый.
     */
    public static function saveRaster(\GdImage $img, string $base, int $quality = 90, bool $webp = true): ?string
    {
        if (!is_dir(dirname($base))) @mkdir(dirname($base), 0750, true);
        $ext = null;
        clearstatcache();
        if ($webp && function_exists('imagewebp') && @imagewebp($img, $base . '.webp', $quality) && (int)@filesize($base . '.webp') > 0) {
            $ext = 'webp';
        } elseif (@imagepng($img, $base . '.png', 9)) {
            $ext = 'png';
        }
        if ($ext === null) return null;
        self::removeExcept($base, $ext);
        return basename($base) . '.' . $ext;
    }

    /** Чистый SVG в $base.svg. */
    public static function saveSvg(string $svg, string $base): ?string
    {
        if (!is_dir(dirname($base))) @mkdir(dirname($base), 0750, true);
        if (file_put_contents($base . '.svg', $svg) === false) return null;
        self::removeExcept($base, 'svg');
        return basename($base) . '.svg';
    }

    /** Путь к сохранённому варианту $base или null. */
    public static function find(string $base): ?string
    {
        foreach (self::EXTS as $ext) {
            if (is_file($base . '.' . $ext)) return $base . '.' . $ext;
        }
        return null;
    }

    public static function remove(string $base): void
    {
        self::removeExcept($base, '');
    }

    private static function removeExcept(string $base, string $keep): void
    {
        foreach (self::EXTS as $ext) {
            if ($ext !== $keep && is_file($base . '.' . $ext)) @unlink($base . '.' . $ext);
        }
    }

    /**
     * Отдать файл. SVG — с запретом всего, кроме встроенных стилей и
     * data:-картинок: даже если чистка что-то пропустит, браузер скрипт
     * не запустит.
     */
    public static function serve(?string $path, int $maxAge = 86400): never
    {
        $ext = $path !== null ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
        if ($path === null || !isset(self::TYPES[$ext]) || !is_file($path)) ErrorPage::render(404);
        header('Content-Type: ' . self::TYPES[$ext]);
        header('X-Content-Type-Options: nosniff');
        if ($ext === 'svg') {
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        }
        header('Cache-Control: public, max-age=' . $maxAge);
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        exit;
    }

    /**
     * Принять загруженный файл: SVG — чистым, растр — через $fit (он
     * получает GdImage и возвращает готовый холст). Ответ — имя файла или
     * текст ошибки для человека. $webp = false — растр всегда png (favicon:
     * webp-иконку понимают не все браузеры).
     *
     * @param callable(\GdImage):\GdImage $fit
     * @return array{ok:bool, file?:string, error?:string}
     */
    public static function acceptUpload(array $f, string $base, int $maxBytes, callable $fit, bool $webp = true): array
    {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'файл не дошёл'];
        if ((int)$f['size'] > $maxBytes) {
            return ['ok' => false, 'error' => 'больше ' . (int)round($maxBytes / 1024 / 1024) . ' МБ'];
        }
        $bytes = (string)file_get_contents($f['tmp_name']);
        if (self::isSvg($bytes)) {
            $svg = self::svg($bytes);
            if ($svg === null) return ['ok' => false, 'error' => 'SVG не прошёл проверку (нужен viewBox или размеры, без DOCTYPE)'];
            $file = self::saveSvg($svg, $base);
            return $file !== null ? ['ok' => true, 'file' => $file] : ['ok' => false, 'error' => 'не удалось записать файл'];
        }
        $img = self::fromBytes($bytes);
        if ($img === false) return ['ok' => false, 'error' => 'не похоже на картинку: подойдут svg, png, jpeg, webp или gif'];
        $dst = $fit($img);
        $file = self::saveRaster($dst, $base, 90, $webp);
        if ($dst !== $img) imagedestroy($dst);
        imagedestroy($img);
        return $file !== null ? ['ok' => true, 'file' => $file] : ['ok' => false, 'error' => 'не удалось записать файл'];
    }

    /** Холст с прозрачностью — общий для всех вписываний. */
    public static function canvas(int $w, int $h): \GdImage
    {
        $dst = imagecreatetruecolor(max(1, $w), max(1, $h));
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, (int)imagecolorallocatealpha($dst, 0, 0, 0, 127));
        return $dst;
    }

    /** Вписать по высоте (логотип в шапку). */
    public static function fitHeight(\GdImage $img, int $h, int $maxW): \GdImage
    {
        $w = imagesx($img); $sh = imagesy($img);
        $nw = max(1, min($maxW, (int)round($w * $h / max(1, $sh))));
        $dst = self::canvas($nw, $h);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $h, $w, $sh);
        return $dst;
    }

    /** Квадрат по центру (favicon, иконка портала). */
    public static function square(\GdImage $img, int $side): \GdImage
    {
        $w = imagesx($img); $h = imagesy($img);
        $s = min($w, $h);
        $dst = self::canvas($side, $side);
        imagecopyresampled($dst, $img, 0, 0, (int)(($w - $s) / 2), (int)(($h - $s) / 2), $side, $side, $s, $s);
        return $dst;
    }
}
