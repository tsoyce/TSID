<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Чат поддержки на экранах входа (v5.52).
 *
 * Кто не смог войти, тому и написать неоткуда: кабинет закрыт, а почта
 * поддержки — ещё одно окно. «Помощь» в подвале входа открывает окно чата.
 *
 * Чат живёт на другом сайте и стоит только рамкой. Скрипт чужого сайта на
 * странице входа не подключаем никогда: он прочитал бы пароль. Поэтому из
 * вставленного кода берётся один адрес, а тег скрипта — это отказ. Рамка
 * заперта `sandbox` без права увести саму страницу входа на другой адрес.
 */
final class SupportChat
{
    public const SANDBOX = 'allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox allow-downloads';

    /** Адрес окна из того, что вставил владелец: код рамки или сам адрес. null — не подходит. */
    public static function parse(string $raw): ?string
    {
        $raw = trim($raw);
        if (stripos($raw, '<script') !== false) return null;
        if (preg_match('~<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1~is', $raw, $m)) {
            $raw = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
        }
        if ($raw === '' || strlen($raw) > 300 || preg_match('~[\s<>"\'\\\\@]~', $raw)) return null;
        /* http — только для своей машины: смешанное содержимое браузер не откроет. */
        if (!preg_match('~^(https://|http://(localhost|127\.0\.0\.1)[:/])~i', $raw)) return null;
        return Csp::origin($raw) !== null && (string)parse_url($raw, PHP_URL_PATH) !== '' ? $raw : null;
    }

    public static function url(): string
    {
        return self::parse((string)Setting::get('support.chat', '')) ?? '';
    }

    /**
     * Адрес окна для этого экрана, '' — «Помощи» здесь нет. Зовётся до первого
     * байта страницы: рамке нужен frame-src, и только на экранах входа.
     */
    public static function onScreen(): string
    {
        $url = self::url();
        if ($url !== '') Csp::allow('frame-src', (string)Csp::origin($url));
        return $url;
    }
}
