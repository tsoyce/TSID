<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Правовые документы инсталляции и записи о согласии (v3.9, v5.36).
 *
 * Тексты живут в настройках, а не в файлах: владелец правит их из админки, и они
 * обязаны пережить обновление кода. Настройки уже в БД и уже попадают в бэкап.
 *
 * Ключевое здесь — версия. Каждое сохранение изменённого текста поднимает
 * `version`, а запись о согласии хранит номер версии числом. Без этого запись
 * бессмысленна: документ перепишут, а «согласился» будет указывать на текст,
 * которого человек никогда не видел.
 *
 * v5.36: у каждого документа свой способ принятия (`ask`):
 * - accept  — галочка «Принимаю …» (соглашение);
 * - consent — своя отдельная галочка «Даю согласие …». Согласие на обработку
 *   данных нельзя прятать в общую галочку с другими документами;
 * - read    — только ссылка под галочками (политика: её читают, а не подписывают);
 * - none    — справка (реквизиты), собирается из полей «Реквизитов».
 * Раньше все три документа шли одинаковыми галочками «Принимаю …», а на входе в
 * портал — ещё раз, общей галочкой, которая нигде не записывалась.
 *
 * ВАЖНО: шаблоны ниже — заготовки, а не юридический документ. Их обязан
 * прочитать и поправить владелец установки; об этом сказано и в самой админке.
 */
final class Legal
{
    /** Реестр документов. Порядок — порядок вкладок в админке. */
    public const DOCS = [
        'requisites' => ['title' => 'Реквизиты', 'ask' => 'none',
                         'acc' => 'реквизиты'],
        'privacy'    => ['title' => 'Политика конфиденциальности', 'ask' => 'read',
                         'acc' => 'политику конфиденциальности'],
        'consent'    => ['title' => 'Согласие на обработку персональных данных', 'ask' => 'consent',
                         'acc' => 'согласие на обработку персональных данных'],
        'terms'      => ['title' => 'Пользовательское соглашение', 'ask' => 'accept',
                         'acc' => 'пользовательское соглашение'],
    ];

    /** Короткие имена вкладок в админке. */
    public const TABS = [
        'requisites' => 'Реквизиты',
        'privacy' => 'Политика',
        'consent' => 'Согласие',
        'terms' => 'Соглашение',
    ];

    public static function ready(): bool
    {
        return Migrations::ready('legal_consents');
    }

    public static function title(string $key): string
    {
        return t(self::DOCS[$key]['title'] ?? $key);
    }

    /**
     * Название в винительном падеже — для строки «Принимаю …».
     * Заголовок в именительном давал «Принимаю политика конфиденциальности».
     */
    public static function titleAccusative(string $key): string
    {
        return t(self::DOCS[$key]['acc'] ?? (self::DOCS[$key]['title'] ?? $key));
    }

    /** Как документ принимают: accept / consent / read / none. */
    public static function ask(string $key): string
    {
        return (string)(self::DOCS[$key]['ask'] ?? 'none');
    }

    /** Нужна ли под документом галочка. */
    public static function needsTick(string $key): bool
    {
        return in_array(self::ask($key), ['accept', 'consent'], true);
    }

    /**
     * Включён ли документ. Пустой текст = выключен: пустая страница хуже
     * отсутствующей. Реквизиты текста не имеют — им нужен хотя бы оператор.
     */
    public static function enabled(string $key): bool
    {
        if (!isset(self::DOCS[$key])) return false;
        if (Setting::get("docs.$key.enabled") !== '1') return false;
        if ($key === 'requisites') return Requisites::get('operator') !== '';
        return trim(self::body($key)) !== '';
    }

    /** Исходный текст (Markdown). Пусто — значит, ещё не заполняли. */
    public static function body(string $key): string
    {
        if ($key === 'requisites') return self::requisitesBody();
        return (string)Setting::get("docs.$key.body", '');
    }

    public static function version(string $key): int
    {
        return (int)Setting::get("docs.$key.version", '0');
    }

    /**
     * С какой редакции согласие считается действующим (v5.36).
     *
     * Правка опечатки поднимает редакцию, но переспрашивать из-за неё всех
     * людей незачем. Переспрашивает владелец сам — галочкой «Попросить принять
     * заново» при сохранении. По умолчанию годится любое принятие.
     */
    public static function askSince(string $key): int
    {
        return max(1, (int)Setting::get("docs.$key.ask_since", '1'));
    }

    public static function updatedAt(string $key): ?string
    {
        $v = (string)Setting::get("docs.$key.updated_at", '');
        return $v !== '' ? $v : null;
    }

    /**
     * Готовый HTML с подставленными данными.
     *
     * Первая строка вида «# Название» отбрасывается: заголовок страницы рисует
     * шаблон, и без этого он оказывался бы на странице дважды.
     */
    public static function html(string $key): string
    {
        $body = ltrim(self::fill(self::body($key)));
        $body = (string)preg_replace('~^#\s+[^\n]*\n?~u', '', $body, 1);
        return Markdown::toHtml($body);
    }

    /**
     * Сохранить текст. Версия растёт только когда текст действительно изменился:
     * иначе открыл-закрыл форму — и редакция выросла на пустом месте.
     * $askAgain — переспросить всех: действующим станет только принятие этой
     * редакции (v5.36).
     */
    public static function save(string $key, string $body, bool $enabled, bool $askAgain = false): void
    {
        if (!isset(self::DOCS[$key])) return;
        Setting::set("docs.$key.enabled", $enabled ? '1' : '0');
        if ($key === 'requisites') return; // текст собирается из «Реквизитов»
        $body = trim(str_replace("\r\n", "\n", $body));
        $changed = $body !== trim(self::body($key));

        Setting::set("docs.$key.body", $body);
        if ($changed) {
            Setting::set("docs.$key.version", (string)(self::version($key) + 1));
            Setting::set("docs.$key.updated_at", now());
        }
        $askAgain = $askAgain && self::needsTick($key) && self::version($key) > 0;
        if ($askAgain) Setting::set("docs.$key.ask_since", (string)self::version($key));
        if ($changed || $askAgain) {
            Audit::log('legal.updated', ['meta' => array_filter([
                'doc' => $key, 'version' => self::version($key), 'ask_again' => $askAgain ?: null,
            ])]);
        }
    }

    /**
     * Документы с галочкой — для регистрации и экрана «Примите документы».
     * Сначала соглашение, потом согласие: так их и читают.
     * @return array<string, array{title: string, acc: string, version: int, ask: string}>
     */
    public static function requiringConsent(): array
    {
        $out = [];
        foreach (['terms', 'consent'] as $key) {
            if (!self::needsTick($key) || !self::enabled($key)) continue;
            $out[$key] = [
                'title' => self::title($key),
                'acc' => self::titleAccusative($key),
                'version' => self::version($key),
                'ask' => self::ask($key),
            ];
        }
        return $out;
    }

    /** @return array<string,string> документы «для чтения» под галочками: заголовок => адрес */
    public static function readLinks(): array
    {
        $out = [];
        foreach (self::DOCS as $key => $def) {
            if ($def['ask'] === 'read' && self::enabled($key)) $out[self::title($key)] = "/legal/$key";
        }
        return $out;
    }

    /**
     * Что человек ещё не принял (v5.36): документы с галочкой, по которым нет
     * его согласия с редакцией не ниже askSince(). Сюда попадают и заведённые
     * без регистрации (админом, приглашением, по API), и все — после
     * «Попросить принять заново».
     *
     * @return array<string, array{title: string, acc: string, version: int, ask: string}>
     */
    public static function pending(int $userId): array
    {
        $docs = self::requiringConsent();
        if ($docs === [] || !self::ready()) return [];
        $rows = DB::all('SELECT doc_key, MAX(doc_version) AS v FROM {legal_consents}
            WHERE user_id = ? GROUP BY doc_key', [$userId]);
        $have = [];
        foreach ($rows as $r) $have[(string)$r['doc_key']] = (int)$r['v'];
        foreach (array_keys($docs) as $key) {
            if (($have[$key] ?? 0) >= self::askSince($key)) unset($docs[$key]);
        }
        return $docs;
    }

    /**
     * Экран «Примите документы» на пути входа (v5.36): адрес экрана, если
     * человеку есть что принять, иначе null. Куда идти потом — в сессии, только
     * локальный путь.
     */
    public static function stopFor(int $userId, string $next, bool $popup = false): ?string
    {
        /* Под чужим именем (вход админа «как пользователь») документы за
           человека не принимаем. */
        if (Auth::impersonating() || self::pending($userId) === []) return null;
        /* Возврат в поток портала длиннее 400 знаков (PKCE, state, nonce), и
           local_path его бы отрезал; проверяем его тем же правилом, но без
           длины: только наш /authorize, без управляющих символов. */
        $_SESSION['legal_next'] = str_starts_with($next, '/authorize?') && !preg_match('~[\x00-\x1F\x7F]~', $next)
            ? $next : local_path($next, '/profile');
        $_SESSION['legal_popup'] = $popup;
        return '/legal/accept';
    }

    /**
     * Держит ли экран «Примите документы» (v5.37) — проверка на каждой
     * странице кабинета и админки. Чтобы не ходить в базу на каждый щелчок,
     * «всё принято» помнится в сессии вместе с подписью требований: владелец
     * включил документ или попросил принять заново — подпись другая, и
     * проверка идёт снова.
     */
    public static function holds(int $userId): bool
    {
        if ($userId <= 0 || Auth::impersonating()) return false;
        $sig = [];
        foreach (array_keys(self::requiringConsent()) as $key) $sig[] = $key . ':' . self::askSince($key);
        $sig = $userId . '|' . implode(',', $sig);
        if (($_SESSION['legal_ok'] ?? '') === $sig) return false;
        if (self::pending($userId) !== []) return true;
        $_SESSION['legal_ok'] = $sig;
        return false;
    }

    /** Сколько людей приняли действующую редакцию — для вкладки в админке. */
    public static function acceptedCount(string $key): int
    {
        if (!self::ready()) return 0;
        return (int)DB::val('SELECT COUNT(DISTINCT user_id) FROM {legal_consents}
            WHERE doc_key = ? AND doc_version >= ?', [$key, self::askSince($key)]);
    }

    /**
     * Проверить отметки формы: все ли галочки на месте.
     * @param array<string, mixed> $docs
     */
    public static function allTicked(array $docs, mixed $posted): bool
    {
        $posted = is_array($posted) ? $posted : [];
        foreach (array_keys($docs) as $key) {
            if (!in_array($key, $posted, true)) return false;
        }
        return true;
    }

    /**
     * Записать согласие. Идемпотентно: та же редакция второй раз не пишется,
     * поэтому повторная отправка формы не плодит дубли.
     *
     * @param list<string> $keys
     */
    public static function record(int $userId, array $keys): void
    {
        if (!self::ready()) return;
        foreach ($keys as $key) {
            if (!isset(self::DOCS[$key]) || !self::enabled($key)) continue;
            $version = self::version($key);
            $exists = DB::val('SELECT id FROM {legal_consents}
                WHERE user_id = ? AND doc_key = ? AND doc_version = ?', [$userId, $key, $version]);
            if ($exists !== null) continue;
            DB::insert('legal_consents', [
                'user_id' => $userId,
                'doc_key' => $key,
                'doc_version' => $version,
                'accepted_at' => now(),
                'ip' => ip_bin(),
                'user_agent' => request_ua(),
            ]);
        }
    }

    /** @return list<array> согласия человека — для профиля и выгрузки данных */
    public static function consentsOf(int $userId): array
    {
        if (!self::ready()) return [];
        return DB::all('SELECT * FROM {legal_consents} WHERE user_id = ? ORDER BY accepted_at DESC', [$userId]);
    }

    /**
     * Подстановки: `{{ Название }}`, `{{ Домен }}` и все поля «Реквизитов».
     * Имена по-русски намеренно: документ правит не программист.
     *
     * @return array<string,string> подстановка => значение
     */
    public static function placeholders(): array
    {
        return [
            '{{ Название }}' => Setting::appName(),
            '{{ Домен }}' => (string)parse_url(base_url(), PHP_URL_HOST),
        ] + Requisites::placeholders();
    }

    /**
     * Подставить данные инсталляции.
     *
     * v5.36: строка, где подстановка оказалась пустой, не выводится целиком —
     * «- ИНН: » без номера хуже, чем отсутствие строки. А неизвестная
     * подстановка выводится своим текстом без скобок: на живой установке
     * значения вписали прямо в скобки («{{ Моё имя }}»), и посетители видели
     * фигурные скобки в политике.
     */
    public static function fill(string $text): string
    {
        $map = self::placeholders() + [
            /* Прежние два имени остаются рабочими: их набирали в текстах до
               появления реквизитов. */
            '{{ Владелец }}' => Requisites::get('operator')
                ?: (string)Setting::get('docs.owner', Setting::appName()),
            '{{ Контакт }}' => Requisites::get('email')
                ?: (string)Setting::get('docs.contact', ''),
        ];
        $norm = [];
        foreach ($map as $k => $v) $norm[self::norm($k)] = $v;

        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            $empty = false;
            $line = (string)preg_replace_callback('~\{\{\s*([^{}\n]*?)\s*\}\}~u',
                static function (array $m) use ($norm, &$empty): string {
                    $k = self::norm('{{ ' . $m[1] . ' }}');
                    if (!array_key_exists($k, $norm)) return $m[1];
                    if (trim($norm[$k]) === '') $empty = true;
                    return $norm[$k];
                }, $line);
            if ($empty) continue;
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * Подстановки в тексте, которых движок не знает — для предупреждения в
     * админке. @return list<string>
     */
    public static function unknownIn(string $text): array
    {
        $known = [];
        foreach (array_keys(self::placeholders()) as $k) $known[self::norm($k)] = true;
        $known[self::norm('{{ Владелец }}')] = $known[self::norm('{{ Контакт }}')] = true;
        preg_match_all('~\{\{\s*([^{}\n]*?)\s*\}\}~u', $text, $m);
        $out = [];
        foreach ($m[0] as $i => $raw) {
            if (!isset($known[self::norm('{{ ' . $m[1][$i] . ' }}')])) $out[] = $raw;
        }
        return array_values(array_unique($out));
    }

    /** Подстановка без учёта пробелов и регистра: «{{домен}}» = «{{ Домен }}». */
    private static function norm(string $p): string
    {
        return mb_strtolower((string)preg_replace('~\s+~u', '', $p));
    }

    /**
     * Реквизиты как документ (v5.36): собираются из полей «Реквизитов». Раньше
     * был отдельный текст с «укажите ИНН» внутри — второе место для тех же
     * данных, и они расходились.
     */
    private static function requisitesBody(): string
    {
        $out = ['**{{ Оператор данных }}**', ''];
        foreach (Requisites::fields() as $f) {
            if ($f['key'] === 'operator') continue;
            $out[] = '- ' . $f['label'] . ': {{ ' . $f['label'] . ' }}';
        }
        $out[] = '- Сервис: {{ Название }} ({{ Домен }})';
        return implode("\n", $out);
    }

    /** Заготовка документа — то, что подставляется кнопкой «Взять шаблон». */
    public static function template(string $key): string
    {
        return match ($key) {
            'privacy' => self::PRIVACY,
            'consent' => self::CONSENT,
            'terms' => self::TERMS,
            default => '',
        };
    }

    private const PRIVACY = <<<'MD'
        # Политика конфиденциальности

        Какие данные обрабатывает {{ Название }} ({{ Домен }}), зачем и сколько их хранит.

        ## Оператор

        - {{ Оператор данных }}
        - Адрес: {{ Адрес }}
        - Почта: {{ Почта для обращений }}
        - Ответственный за обработку: {{ Ответственный за обработку }}

        ## Какие данные

        - почта: вход и восстановление доступа;
        - имя, фамилия, фото: видны вам и сервисам, в которые вы входите;
        - телефон, дата рождения, пол: если вы их указали;
        - учётные записи других сервисов, через которые вы входите: идентификатор и то, что вы разрешили передать;
        - IP-адрес, устройство, браузер и время входа: защита учётной записи.

        ## Зачем

        - вход в подключённые сервисы одной учётной записью;
        - защита: письма о новых входах, блокировка подбора пароля;
        - требования закона.

        Основание: ваше согласие на обработку персональных данных и пользовательское соглашение.

        ## Кому передаём

        Подключённому сервису передаём только то, что вы разрешили при первом входе в него. Дальше он обрабатывает данные по своей политике.

        Данные не продаём и для рекламы не передаём.

        ## Куки

        Только служебные: сессия входа, язык, тема. Рекламных и сторонних счётчиков нет.

        ## Сколько храним

        Пока есть учётная запись. Удалённую учётную запись 14 дней можно восстановить, потом данные обезличиваются. Журналы входов хранятся в сроки, заданные в настройках сервиса.

        ## Ваши права

        В профиле можно посмотреть и исправить данные, выгрузить их архивом, отключить любой сервис и удалить учётную запись. С остальным пишите на {{ Почта для обращений }}.
        MD;

    /* Согласие — отдельным документом и отдельной галочкой: так требует, к
       примеру, российский закон о персональных данных с 1 сентября 2025 года.
       Состав — оператор, цель, данные, действия, срок, отзыв. */
    private const CONSENT = <<<'MD'
        # Согласие на обработку персональных данных

        Пользуясь {{ Название }} ({{ Домен }}), я своей волей и в своём интересе даю согласие на обработку моих персональных данных.

        ## Оператор

        - {{ Оператор данных }}
        - Адрес: {{ Адрес }}
        - Почта: {{ Почта для обращений }}

        ## Цель

        Единый вход в подключённые сервисы и защита учётной записи.

        ## Данные

        Почта; имя, фамилия, фото; телефон, дата рождения и пол, если они указаны; идентификаторы учётных записей в сервисах, через которые я вхожу; IP-адрес, сведения об устройстве и браузере, время входа.

        ## Действия

        Сбор, запись, систематизация, накопление, хранение, уточнение, извлечение, использование, передача подключённым сервисам в объёме, который я разрешаю при первом входе в каждый из них, обезличивание, блокирование, удаление, уничтожение. Обработка автоматизированная.

        ## Срок и отзыв

        Согласие действует, пока есть учётная запись, или до отзыва. Отозвать его можно, удалив учётную запись в профиле или написав на {{ Почта для обращений }}. После отзыва учётная запись перестаёт работать.
        MD;

    private const TERMS = <<<'MD'
        # Пользовательское соглашение

        Условия пользования {{ Название }} ({{ Домен }}). Владелец: {{ Оператор данных }}.

        ## Учётная запись

        1. Учётная запись личная, передавать её другим нельзя.
        2. За сохранность пароля и второго фактора отвечаете вы.
        3. Данные указывайте настоящие.

        ## Нельзя

        1. Входить в чужие учётные записи.
        2. Нагружать сервис так, что он перестаёт работать.
        3. Обходить ограничения и защиту.
        4. Нарушать закон с помощью сервиса.

        ## Ответственность

        1. Сервис работает «как есть». Владелец старается, чтобы он работал без перерывов, но не обещает этого.
        2. За подключённые сервисы отвечают их владельцы.

        ## Блокировка и удаление

        1. Владелец может заблокировать учётную запись за нарушение соглашения или при признаках взлома.
        2. Удалить учётную запись можно в профиле. 14 дней удаление можно отменить.

        ## Изменения

        Соглашение может меняться. О существенных изменениях вы узнаете при входе: сервис попросит принять новую редакцию.

        ## Право и связь

        - Применимое право: {{ Страна }}
        - Почта: {{ Почта для обращений }}
        MD;
}
