<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Client;

/**
 * Сторож порталов: открывается ли главная каждого сайта (v5.60).
 *
 * О том, что сайт лежит, владелец узнавал от посетителей или сам, случайно.
 * SSO знает адреса всех порталов и ходит по расписанию — ему и смотреть.
 *
 * Раз в пять минут открывает главные всех включённых порталов разом. Лежит —
 * это ошибка сервера (5xx) или тишина ДВА раза подряд: выкладка на минуту
 * роняет любой сайт, и письмо о каждой выкладке перестали бы читать. Письмо
 * уходит, когда состояние СМЕНИЛОСЬ: упал и поднялся, с тем, сколько лежал.
 *
 * 401, 403, 404 — ответ живого сервера, не поломка: закрытый сайт отличает
 * PortalCover::gone(). Молчат все порталы сразу — сломана, скорее всего, сеть
 * у самого SSO, и судить по такому проходу о порталах нельзя.
 *
 * Чего он не увидит: если лёг весь сервер вместе с SSO, написать некому.
 */
final class PortalWatch
{
    /** Сколько неудач подряд считаем поломкой. */
    public const FAILS = 2;
    private const KEY = 'portal.watch';
    private const TIMEOUT = 10;

    /** @return array<int, array{fails:int, down:bool, since:string, why:string}> портал → состояние */
    public static function states(): array
    {
        $raw = json_decode((string)Setting::get(self::KEY, ''), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $id => $s) {
            if (!is_array($s)) continue;
            $out[(int)$id] = ['fails' => (int)($s['fails'] ?? 0), 'down' => !empty($s['down']),
                'since' => (string)($s['since'] ?? ''), 'why' => (string)($s['why'] ?? '')];
        }
        return $out;
    }

    /** Что с порталом, если он лежит; null — отвечает или ещё не проверяли. */
    public static function down(int $clientId): ?array
    {
        $s = self::states()[$clientId] ?? null;
        return $s !== null && $s['down'] ? $s : null;
    }

    public static function run(): string
    {
        $portals = [];
        foreach (Client::all() as $c) {
            $host = (string)parse_url((string)$c['base_url'], PHP_URL_HOST);
            if ((int)$c['is_active'] === 1 && $host !== '') $portals[(int)$c['id']] = $c;
        }
        if ($portals === []) return 'порталов нет';
        $seen = self::look($portals);
        if (array_filter($seen, static fn(string $why): bool => $why === '') === [] && count($seen) > 1) {
            return 'молчат все сразу — похоже на сеть у самого SSO, состояние не меняем';
        }
        [$states, $fell, $rose] = self::judge(self::states(), $seen, now());
        Setting::set(self::KEY, (string)json_encode($states, JSON_UNESCAPED_UNICODE));

        $name = static fn(int $id): string => (string)$portals[$id]['name'] . ' (' . host_label((string)$portals[$id]['base_url']) . ')';
        if ($fell !== []) {
            AdminNotify::say('portal.down', static fn(): string => t('Сайт не открывается вторую проверку подряд.'),
                static function () use ($fell, $name): array {
                    $rows = [];
                    foreach ($fell as $id => $s) $rows[$name($id)] = $s['why'];
                    return $rows;
                });
            foreach ($fell as $id => $s) Audit::log('portal.down', ['client' => $id, 'meta' => ['why' => $s['why']]]);
        }
        if ($rose !== []) {
            AdminNotify::say('portal.up', static fn(): string => t('Сайт снова открывается.'),
                static function () use ($rose, $name): array {
                    $rows = [];
                    foreach ($rose as $id => $s) $rows[$name($id)] = t('не открывался :n мин', ['n' => self::minutes($s['since'])]);
                    return $rows;
                });
            foreach ($rose as $id => $s) Audit::log('portal.up', ['client' => $id, 'meta' => ['minutes' => self::minutes($s['since'])]]);
        }
        $down = count(array_filter($states, static fn(array $s): bool => $s['down']));
        return 'порталов ' . count($portals) . ', лежат ' . $down;
    }

    /**
     * Решение — отдельно от сети, чтобы его можно было проверить.
     *
     * @param array<int, array> $was прежние состояния
     * @param array<int, string> $seen портал → причина; '' — открылся
     * @return array{0: array<int, array>, 1: array<int, array>, 2: array<int, array>} [состояния, упали, поднялись]
     */
    public static function judge(array $was, array $seen, string $now): array
    {
        $states = $fell = $rose = [];
        foreach ($seen as $id => $why) {
            $s = $was[$id] ?? ['fails' => 0, 'down' => false, 'since' => '', 'why' => ''];
            if ($why === '') {
                if ($s['down']) $rose[$id] = $s;
                $states[$id] = ['fails' => 0, 'down' => false, 'since' => '', 'why' => ''];
                continue;
            }
            /* «С какого времени» — с первой неудачи, а не с письма. */
            $s = ['fails' => $s['fails'] + 1, 'down' => $s['down'],
                'since' => $s['since'] !== '' ? $s['since'] : $now, 'why' => $why];
            if (!$s['down'] && $s['fails'] >= self::FAILS) {
                $s['down'] = true;
                $fell[$id] = $s;
            }
            $states[$id] = $s;
        }
        return [$states, $fell, $rose];
    }

    private static function minutes(string $since): int
    {
        return $since === '' ? 0 : max(1, (int)round((time() - (int)strtotime($since . ' UTC')) / 60));
    }

    /**
     * Открыть главные всех порталов разом: десять медленных сайтов по очереди
     * задержали бы очередь писем на полторы минуты.
     *
     * @param array<int, array> $portals
     * @return array<int, string> портал → причина; '' — открылся
     */
    private static function look(array $portals): array
    {
        $multi = curl_multi_init();
        $handles = $out = [];
        foreach ($portals as $id => $c) {
            $url = rtrim((string)$c['base_url'], '/') . '/';
            [$refused, $opts] = Outbound::check($url);
            /* Внутренний адрес — не поломка портала, просто смотреть нечем. */
            if ($refused !== null) continue;
            $ch = curl_init($url);
            curl_setopt_array($ch, $opts + [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_USERAGENT => 'SSO/' . SSO_VERSION . ' (portal watch)',
                /* Тело не нужно, но HEAD понимают не все: берём начало и рвём. */
                CURLOPT_WRITEFUNCTION => static fn($ch, string $part): int => 0,
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$id] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) curl_multi_select($multi, 1.0);
        } while ($running > 0 && $status === CURLM_OK);
        $errors = [];
        while ($done = curl_multi_info_read($multi)) $errors[spl_object_id($done['handle'])] = (int)$done['result'];
        foreach ($handles as $id => $ch) {
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out[$id] = self::why($code, $errors[spl_object_id($ch)] ?? 0);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $out;
    }

    /** Причина словами; '' — сайт ответил. */
    public static function why(int $code, int $errno): string
    {
        if ($code >= 500) return t('ошибка сервера :code', ['code' => $code]);
        if ($code > 0) return '';
        return match (true) {
            $errno === CURLE_COULDNT_RESOLVE_HOST => t('имя сайта не находится'),
            $errno === CURLE_OPERATION_TIMEDOUT => t('не ответил вовремя'),
            in_array($errno, [35, 51, 60], true) => t('ошибка сертификата https'),
            default => t('не принимает соединения'),
        };
    }
}
