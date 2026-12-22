<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Куда серверу можно ходить по адресу, который вписал не хозяин сервера (v5.46).
 *
 * Приёмник событий, манифест, выгрузку людей и вебхук задаёт админ портала.
 * До 5.46 проверялся только протокол, и на месте портала мог стоять
 * http://127.0.0.1:9200 или адрес соседней машины: SSO послушно шёл туда и
 * показывал код ответа — так из карточки портала обходят внутреннюю сеть.
 *
 * Проверка одна на все исходящие запросы к порталам. Соединение идёт ровно на
 * тот адрес, который проверен (CURLOPT_RESOLVE): иначе имя успевало бы сменить
 * адрес между проверкой и запросом.
 *
 * Два случая, когда внутренний адрес законен:
 *   · установка сама живёт во внутренней сети (разработка, интранет);
 *   · внутрь имя направил хозяин сервера — строкой в hosts. Так делают,
 *     когда портал стоит на той же машине.
 */
final class Outbound
{
    /**
     * Настройки curl для адреса — или причина отказа.
     *
     * @param ?bool $inner пускать ли внутрь; null — решить по адресу установки
     * @return array{0: ?string, 1: array<int, mixed>} [причина, настройки curl]
     */
    public static function check(string $url, ?bool $inner = null): array
    {
        $p = parse_url($url);
        $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') return [t('неверный адрес'), []];
        /* gopher://, dict://, file:// libcurl умеет тоже (v5.4). */
        $opts = [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP];
        if ($inner ?? self::installedInside()) return [null, $opts];

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublic($host) ? [null, $opts] : [t('адрес во внутренней сети'), []];
        }
        $ips = self::resolve($host);
        /* Не нашлось — не наша забота: curl скажет то же своими словами. */
        if ($ips === []) return [null, $opts];
        if (!self::allPublic($ips) && !self::inHosts($host)) {
            /* Имя смотрит внутрь, а в hosts его нет. Верим только DNS и идём
               на его адреса, а не на внутренний: иначе имя, которое на первый
               вопрос отвечает 127.0.0.1, а на второй — публичным, прошло бы. */
            $ips = array_values(array_filter(array_column(@dns_get_record($host, DNS_A) ?: [], 'ip')));
            if ($ips === [] || !self::allPublic($ips)) return [t('адрес во внутренней сети'), []];
        }
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $opts[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $ips))];
        return [null, $opts];
    }

    public static function isPublic(string $ip): bool
    {
        /* ::ffff:127.0.0.1 — тот же 127.0.0.1, только записан как IPv6. */
        if (preg_match('~^::ffff:(\d+\.\d+\.\d+\.\d+)$~i', $ip, $m)) $ip = $m[1];
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return list<string> адреса имени — те, на которые пошёл бы сам curl */
    private static function resolve(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];
        return $ips !== [] ? $ips : array_values(array_filter(array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')));
    }

    /** @param list<string> $ips */
    private static function allPublic(array $ips): bool
    {
        foreach ($ips as $ip) if (!self::isPublic($ip)) return false;
        return true;
    }

    /** Направил ли имя внутрь хозяин сервера — строкой в hosts. */
    private static function inHosts(string $host): bool
    {
        foreach (@file('/etc/hosts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $names = preg_split('~\s+~', strtolower(trim((string)strtok($line, '#')))) ?: [];
            if ($host !== 'localhost' && in_array($host, array_slice($names, 1), true)) return true;
        }
        return false;
    }

    /** Живёт ли сама установка во внутренней сети. */
    private static function installedInside(): bool
    {
        $host = strtolower(trim((string)parse_url((string)config('app.url', ''), PHP_URL_HOST), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) return true;
        if (filter_var($host, FILTER_VALIDATE_IP)) return !self::isPublic($host);
        /* Имя без точки или из зон, которых в общем DNS нет. */
        return !str_contains($host, '.') || preg_match('~\.(local|lan|internal|intranet|home|test)$~', $host) === 1;
    }
}
