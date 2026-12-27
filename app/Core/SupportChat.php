<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Чат поддержки: экраны входа (v5.52) и кабинет (v5.53).
 *
 * Кто не смог войти, тому и написать неоткуда: кабинет закрыт, а почта
 * поддержки — ещё одно окно. Кнопка чата в углу открывает его поверх страницы.
 *
 * Чат живёт на другом сайте и стоит только рамкой. Скрипт чужого сайта на
 * странице входа не подключаем никогда: он прочитал бы пароль. Поэтому из
 * вставленного кода берётся один адрес: из рамки — её src, из кода с кнопкой —
 * сайт чата и ключ (v5.53). Кнопку и окно рисует свой app.js, с чатом он
 * говорит сообщениями (postMessage). Рамка заперта `sandbox` без права увести
 * саму страницу входа на другой адрес.
 *
 * Вошедшего чату называет билет (v5.53): сервер подписывает, кто пишет, и
 * отвечающий видит человека, а не гостя. Секрет подписи в браузер не попадает.
 */
final class SupportChat
{
    public const SANDBOX = 'allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox allow-downloads';

    /** Адрес окна из того, что вставил владелец: код рамки или сам адрес. null — не подходит. */
    public static function parse(string $raw): ?string
    {
        $raw = trim($raw);
        if (stripos($raw, '<script') !== false) $raw = self::fromScript($raw) ?? '';
        if (preg_match('~<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1~is', $raw, $m)) {
            $raw = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
        }
        if ($raw === '' || strlen($raw) > 300 || preg_match('~[\s<>"\'\\\\@]~', $raw)) return null;
        /* http — только для своей машины: смешанное содержимое браузер не откроет. */
        if (!preg_match('~^(https://|http://(localhost|127\.0\.0\.1)[:/])~i', $raw)) return null;
        return Csp::origin($raw) !== null && (string)parse_url($raw, PHP_URL_PATH) !== '' ? $raw : null;
    }

    /** Код с кнопкой: сайт чата и ключ. Сам скрипт не подключаем никогда. */
    private static function fromScript(string $raw): ?string
    {
        if (preg_match_all('~<script\b[^>]*>~i', $raw, $tags) !== 1) return null;
        $tag = html_entity_decode($tags[0][0], ENT_QUOTES | ENT_HTML5);
        if (!preg_match('~\ssrc\s*=\s*["\']([^"\'?#]+)/public/modules/sitechat/chat\.js["\'?]~i', $tag, $src)
            || !preg_match('~\sdata-chat\s*=\s*["\']([0-9a-z]{6,64})["\']~i', $tag, $key)) return null;
        return $src[1] . '/c/' . $key[1];
    }

    /** Ключ чата, если окно понимает наши сообщения; '' — обычная рамка чужого чата. */
    public static function key(): string
    {
        return preg_match('~/c/([0-9a-z]{6,64})$~i', (string)parse_url(self::url(), PHP_URL_PATH), $m) ? $m[1] : '';
    }

    public static function inCabinet(): bool
    {
        return self::url() !== '' && Setting::get('support.cabinet', '1') === '1';
    }

    /**
     * Билет чату: кто пишет. '' — гость.
     *
     * Почту и телефон называем только подтверждённые: неподтверждённый адрес
     * человек вписал сам, и отвечающий принял бы его за чужого владельца.
     * Суперадмину под чужим именем билета нет: писал бы он, а не человек.
     */
    public static function ticket(?array $user): string
    {
        $key = self::key();
        $secret = (string)Setting::get('support.secret', '');
        if ($user === null || $key === '' || $secret === '' || Auth::impersonating()) return '';
        $claims = array_filter([
            'aud' => $key,
            'sub' => (string)$user['public_id'],
            'name' => user_name($user),
            'email' => ($user['email_verified_at'] ?? null) !== null ? (string)$user['email'] : '',
            'phone' => ($user['phone_verified_at'] ?? null) !== null ? (string)$user['phone'] : '',
            'username' => (string)($user['login'] ?? ''),
            'picture' => (string)avatar_url($user, 128),
            'profile' => base_url('/admin/users/' . $user['id']),
        ], static fn(string $v): bool => $v !== '') + ['exp' => time() + 300];
        $head = Crypto::b64url('{"alg":"HS256","typ":"JWT"}') . '.'
            . Crypto::b64url((string)json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $head . '.' . Crypto::b64url(hash_hmac('sha256', $head, $secret, true));
    }

    public static function url(): string
    {
        return self::parse((string)Setting::get('support.chat', '')) ?? '';
    }

    /**
     * Адрес окна для этого экрана, '' — чата здесь нет. Зовётся до первого
     * байта страницы: рамке нужен frame-src, и только там, где чат стоит.
     */
    public static function onScreen(): string
    {
        $url = self::url();
        if ($url !== '') Csp::allow('frame-src', (string)Csp::origin($url));
        /* v5.55: звонок идёт внутри окна, а общий заголовок (index.php) запрещает
           камеру и микрофон всем, рамке тоже. Открываем их адресу чата. `self`
           обязателен: чего нет у страницы, того браузер не даст и рамке. */
        if (self::key() !== '') {
            $allow = '(self "' . Csp::origin($url) . '")';
            header("Permissions-Policy: camera=$allow, microphone=$allow, display-capture=$allow, geolocation=()");
        }
        return $url;
    }
}
