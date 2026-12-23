<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Как на портал входят на самом деле — окном или страницей (v5.49).
 *
 * Владелец выбрал порталу «Окном поверх сайта», а вход по-прежнему уводил на
 * страницу SSO: кнопка портала была простой ссылкой, sso.js к ней не подключён.
 * Карточка портала об этом молчала — выбор стоял, и казалось, что он действует.
 *
 * Спросить портал нельзя: скрипт может подключаться уже в браузере, и в
 * разметке главной его не видно. Поэтому смотрим на состоявшиеся входы: окно и
 * фрейм приходят с display, простая ссылка — без него. Считаются только входы,
 * дошедшие до кода: краулер, ходящий по ссылкам «Войти», сюда не доходит.
 * Запись — раз в час на портал, чтобы вход не превращался в запись настройки.
 */
final class EntryMode
{
    private const KEY = 'portal.entry.';
    private const EVERY = 3600;
    /** За сколько дней назад вход ещё говорит о том, как портал работает сейчас. */
    private const DAYS = 30;

    /** Человек входит на портал запросом $q. */
    public static function record(int $clientId, array $q): void
    {
        $display = (string)($q['display'] ?? '');
        if (in_array($display, [Framed::DISPLAY, 'popup'], true)) {
            $kind = 'window';
        } elseif ($display === '' && ($q['prompt'] ?? '') === '' && ($q['idp_hint'] ?? '') === '' && !is_mobile_ua()) {
            /* На телефоне и через сервис вход идёт страницей и у исправного
               портала; display=page скрипт ставит сам, уводя из окна. */
            $kind = 'page';
        } else {
            return;
        }
        $seen = self::seen($clientId);
        if (($seen[$kind] ?? 0) > time() - self::EVERY) return;
        $seen[$kind] = time();
        Setting::set(self::KEY . $clientId, $seen);
    }

    /** Выбрано окно, а входят только страницей: выбор на портале не действует. */
    public static function ignored(array $client): bool
    {
        if (!in_array((string)($client['login_display'] ?? ''), ['popup', 'window'], true)) return false;
        $seen = self::seen((int)$client['id']);
        $since = time() - self::DAYS * 86400;
        return ($seen['page'] ?? 0) > $since && ($seen['window'] ?? 0) <= $since;
    }

    /** @return array<string, int> */
    private static function seen(int $clientId): array
    {
        return array_map('intval', Setting::getJson(self::KEY . $clientId));
    }
}
