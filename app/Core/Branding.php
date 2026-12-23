<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Бренд установки: название, подпись подвала, логотип, favicon, скрипт группы.
 *
 * v5.34: одна запись на два входа. Раньше «Брендинг» был своим разделом
 * настроек со своим акцентом, а «Оформление сайта» — своим, со вторым полем
 * акцента; два цвета одного сайта жили в двух местах и расходились. Теперь бренд —
 * вкладка «Оформления», акцент — одно поле во вкладке «Цвета», а сохранение
 * бренда — здесь, и его зовут оба адреса (старый POST раздела настроек
 * остаётся для тех, кто шлёт форму по нему).
 */
final class Branding
{
    /** Каталог картинок и скрипта группы. */
    public static function dir(): string
    {
        return SSO_ROOT . '/storage/avatars/branding';
    }

    /**
     * Сохранить бренд из формы. Возвращает ошибки для показа.
     *
     * @return list<string>
     */
    public static function save(array $post, array $files): array
    {
        $errors = [];
        Setting::set('branding.name', trim((string)($post['name'] ?? '')) ?: 'SSO');
        /* Акцент приходит отсюда только со старого адреса раздела настроек:
           у вкладки «Бренд» его нет, он во вкладке «Цвета». */
        if (array_key_exists('accent', $post)) self::setAccent((string)$post['accent']);
        Setting::set('branding.footer', mb_substr(trim((string)($post['footer'] ?? '')), 0, 200));
        $dir = self::dir();
        foreach (self::groupScript($dir, $post, $files) as $e) $errors[] = $e;
        $parts = [
            /* Логотип — по высоте 96: в шапке он 26 px, и на экране с плотностью 3 растр не мылится. */
            'logo' => ['Логотип', 2 * 1024 * 1024, fn(\GdImage $i) => Image::fitHeight($i, 96, 600), true],
            /* favicon растром — всегда png: webp-иконку понимают не все браузеры. */
            'favicon' => ['Favicon', 1024 * 1024, fn(\GdImage $i) => Image::square($i, 192), false],
            /* v5.51: свой значок приложения; без него он собирается из значка вкладки. */
            'app_icon' => ['Значок приложения', 2 * 1024 * 1024, fn(\GdImage $i) => Image::square($i, 1024), false],
        ];
        foreach ($parts as $key => [$label, $max, $fit, $webp]) {
            if (!empty($post[$key . '_delete'])) {
                Image::remove($dir . '/' . $key);
                Setting::delete('branding.' . $key . '_v');
                continue;
            }
            $f = $files[$key] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $r = Image::acceptUpload($f, $dir . '/' . $key, $max, $fit, $webp);
            if ($r['ok']) Setting::set('branding.' . $key . '_v', (string)time());
            else $errors[] = t($label) . ': ' . t($r['error']) . '.';
        }
        return $errors;
    }

    /** Акцент установки: hex или пусто (родной синий). Чужое значение не пишется. */
    public static function setAccent(string $accent): void
    {
        $accent = trim($accent);
        if ($accent === '') Setting::delete('branding.accent');
        elseif (preg_match('~^#[0-9a-fA-F]{6}$~', $accent)) Setting::set('branding.accent', strtoupper($accent));
    }

    /**
     * Скрипт группы проектов (v5.25): один .js до 256 КБ и метка «где мы»
     * для него. Принимается только текст без нулевых байтов и без PHP-тега:
     * файл отдаётся как есть, а в каталог с картинками не должно попасть то,
     * что сервер мог бы однажды исполнить.
     *
     * @return list<string>
     */
    private static function groupScript(string $dir, array $post, array $files): array
    {
        $errors = [];
        $here = trim((string)($post['group_here'] ?? ''));
        if (preg_match('~^[a-z0-9-]{0,40}$~', $here) === 1) {
            $here === '' ? Setting::delete('branding.group_here') : Setting::set('branding.group_here', $here);
        }
        /* v5.26: адрес общей настройки группы — только https, без пробелов и кавычек:
           его origin уходит в заголовок CSP. */
        $config = trim((string)($post['group_config'] ?? ''));
        if ($config === '') {
            Setting::delete('branding.group_config');
        } elseif (strlen($config) <= 255 && preg_match('~^https://[^\s"\'<>]+$~', $config) === 1
            && Csp::origin($config) !== null) {
            Setting::set('branding.group_config', $config);
        } else {
            $errors[] = t('Адрес настройки группы: нужен адрес https://.');
        }
        if (!empty($post['group_delete'])) {
            @unlink($dir . '/group.js');
            Setting::delete('branding.group_v');
            return $errors;
        }
        $f = $files['group'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return $errors;
        $body = ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name'])
            ? (string)file_get_contents((string)$f['tmp_name']) : '';
        $name = strtolower((string)($f['name'] ?? ''));
        if ($body === '' || strlen($body) > 256 * 1024 || !str_ends_with($name, '.js')
            || str_contains($body, "\0") || stripos($body, '<?php') !== false) {
            $errors[] = t('Скрипт группы: нужен файл .js до 256 КБ.');
            return $errors;
        }
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        file_put_contents($dir . '/group.js', $body);
        Setting::set('branding.group_v', (string)time());
        return $errors;
    }
}
