<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Мост со сторожем сервера (v5.28).
 *
 * SSO видит только свои двери: неудачный вход, бота на регистрации,
 * закрытый адрес. Сторож на том же сервере (Aegis, локальный HTTP API на
 * петле) видит весь сервер: подбор SSH, сканеры на соседних сайтах, перебор
 * чужих админок — и отвечает фаерволом. Порознь каждый судит по половине
 * картины: адрес, который час перебирал SSH, приходил к нам «впервые».
 *
 * Разделение обязанностей, а не второй механизм рядом с первым:
 *  · SSO сообщает сторожу о своих событиях (login_fail, signup_bot, blocked)
 *    и спрашивает его мнение перед входом и регистрацией;
 *  · решает про аккаунт по-прежнему SSO: на «подозрительно» — своя капча, на
 *    «бан» — капча или мягкий отказ, по выбору владельца;
 *  · фаервол — дело сторожа. Логины и почту он не получает: только хеш с
 *    солью этой установки, чтобы видеть «один и тот же логин с десяти
 *    адресов», не зная самого логина.
 *
 * Сторож — помощник, а не дверь: молчит, падает, не настроен — вход работает
 * по своим правилам (fail-open). Ждём его не дольше 150 мс, а события шлём
 * после ответа (Defer), человек их не ждёт вовсе. По умолчанию выключено.
 */
final class Aegis
{
    /** Где сторож слушает по умолчанию: петля, наружу ничего не уходит. */
    public const DEFAULT_URL = 'http://127.0.0.1:8790';

    /** Короче токен — не токен: его пишут в конфиг сторожа один раз. */
    public const TOKEN_MIN = 24;

    /** Сколько ждём ответа на проверку — дольше вход не тормозим. */
    public const CHECK_TIMEOUT_MS = 150;

    /** Событию после ответа можно дать больше: человек уже ушёл. */
    private const EVENT_TIMEOUT_MS = 1000;

    /** Мнение сторожа об адресе держим в сессии: показ формы и её отправка — два вопроса об одном. */
    private const CACHE_TTL = 30;

    /** Что SSO сообщает. Остальное сторож знает сам или не должен знать. */
    public const KINDS = ['login_fail', 'signup_bot', 'blocked'];

    /** Что делать, когда сторож говорит «бан» (advice=deny). */
    public const ON_DENY = [
        'captcha' => 'Капча',
        'refuse' => 'Мягкий отказ',
    ];

    /** @var array{advice:string, score:int}|null мнение на этот запрос */
    private static ?array $verdict = null;

    public static function enabled(): bool
    {
        return Setting::get('aegis.enabled') === '1' && self::validUrl(self::url()) && self::tokenOk(self::token());
    }

    public static function url(): string
    {
        $u = trim((string)Setting::get('aegis.url', ''));
        return rtrim($u !== '' ? $u : self::DEFAULT_URL, '/');
    }

    public static function token(): string
    {
        return trim((string)Setting::get('aegis.secret', ''));
    }

    public static function onDeny(): string
    {
        $v = (string)Setting::get('aegis.on_deny', 'captcha');
        return isset(self::ON_DENY[$v]) ? $v : 'captcha';
    }

    /** Только http(s) и без пробелов: адрес уходит прямо в curl. */
    public static function validUrl(string $url): bool
    {
        return (bool)preg_match('~^https?://[^\s/?#]+(?::\d+)?(?:/[^\s?#]*)?$~', $url);
    }

    /** Токен: от 24 символов, без пробелов — он уходит в заголовок. */
    public static function tokenOk(string $token): bool
    {
        return strlen($token) >= self::TOKEN_MIN && !preg_match('~\s~', $token);
    }

    /**
     * Сообщить сторожу о событии — после ответа, без ожидания.
     *
     * @param string $login логин или почта, если есть: уходит только хешем
     */
    public static function report(string $kind, string $login = ''): void
    {
        if (!in_array($kind, self::KINDS, true) || !self::enabled()) return;
        /* Тело собираем сейчас: после ответа запрос ещё жив, но пусть отложенная
           работа не зависит от того, что к тому времени осталось в $_SERVER. */
        $body = ['kind' => $kind, 'ip' => request_ip(), 'ua' => mb_substr(request_ua(), 0, 512)];
        $hash = self::userHash($login);
        if ($hash !== '') $body['user_hash'] = $hash;
        Defer::after(static fn() => self::post('/v1/events', $body, self::EVENT_TIMEOUT_MS));
    }

    /**
     * Мнение сторожа об адресе: allow | step_up | deny.
     *
     * Нет ответа за 150 мс, ответ непонятный, мост выключен — allow: решает
     * SSO своими правилами. Сторож не может запереть вход своим молчанием.
     */
    public static function advice(): string
    {
        return self::verdict()['advice'];
    }

    /** Попросить капчу: сторож советует проверку или банит, а владелец выбрал капчу. */
    public static function wantsCaptcha(): bool
    {
        $a = self::advice();
        return $a === 'step_up' || ($a === 'deny' && self::onDeny() === 'captcha');
    }

    /** Отказать мягко: сторож банит, а владелец выбрал отказ. */
    public static function refuses(): bool
    {
        return self::advice() === 'deny' && self::onDeny() === 'refuse';
    }

    /** @return array{advice:string, score:int} */
    private static function verdict(): array
    {
        if (self::$verdict !== null) return self::$verdict;
        if (!self::enabled()) return self::$verdict = ['advice' => 'allow', 'score' => 0];

        $ip = request_ip();
        $c = $_SESSION['aegis_verdict'] ?? null;
        if (is_array($c) && ($c['ip'] ?? '') === $ip && (int)($c['at'] ?? 0) > time() - self::CACHE_TTL) {
            return self::$verdict = ['advice' => (string)$c['advice'], 'score' => (int)$c['score']];
        }

        $r = self::post('/v1/check', ['ip' => $ip, 'ua' => mb_substr(request_ua(), 0, 512)], self::CHECK_TIMEOUT_MS);
        $advice = is_array($r) ? (string)($r['advice'] ?? 'allow') : 'allow';
        /* Бан на сервере сильнее совета: адрес уже за фаерволом, а к нам
           прошёл — значит, через соседний вход или до срабатывания. */
        if (is_array($r) && !empty($r['banned'])) $advice = 'deny';
        if (!in_array($advice, ['allow', 'step_up', 'deny'], true)) $advice = 'allow';
        $v = ['advice' => $advice, 'score' => is_array($r) ? max(0, min(1000, (int)($r['score'] ?? 0))) : 0];

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['aegis_verdict'] = $v + ['ip' => $ip, 'at' => time()];
        }
        return self::$verdict = $v;
    }

    /**
     * Хеш логина с солью этой установки: сторож видит «тот же логин», но не
     * сам логин. Соль выведена из ключа приложения — разная у каждой установки.
     */
    public static function userHash(string $login): string
    {
        $login = mb_strtolower(trim($login));
        $key = (string)Config::get('app.key', '');
        if ($login === '' || $key === '') return '';
        return hash_hmac('sha256', $login, hash_hmac('sha256', 'aegis-user-hash', $key));
    }

    /** Один запрос к сторожу. null — нет ответа или он не JSON: вызывающий решает сам. */
    private static function post(string $path, array $body, int $timeoutMs): ?array
    {
        if (!function_exists('curl_init')) return null;
        $ch = curl_init(self::url() . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::token(), 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            /* Доли секунды curl соблюдает только без сигналов: иначе таймаут
               округляется до целой секунды, и «150 мс» становятся тысячей. */
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($raw) || $code < 200 || $code >= 300) {
            if ($code === 401 || $code === 403) Log::warning('aegis_auth', ['code' => $code]);
            return null;
        }
        $j = json_decode($raw, true);
        return is_array($j) ? $j : [];
    }

    /** Для проверок: забыть мнение этого запроса. */
    public static function forget(): void
    {
        self::$verdict = null;
        unset($_SESSION['aegis_verdict']);
    }
}
