<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Справочник ролей: какие бывают и что каждая значит (v4.39).
 *
 * Роли делятся на ДВЕ СЕМЬИ, и путать их нельзя — именно на этом ломаются
 * типовые «списки ролей для SSO», где `SUPER_ADMIN` стоит рядом с `EDITOR`:
 *
 *   · роли УПРАВЛЕНИЯ — отвечают на вопрос «что человеку можно в самом SSO».
 *     Несут права (`users.write`, `logs.read`, …), и каждое из них что-то
 *     разрешает здесь, у нас;
 *
 *   · роли ПОРТАЛА — не значат внутри SSO ничего. Это метка, которую мы
 *     доносим до сервиса в claim `roles`, а решает по ней он сам. Прав SSO у
 *     них нет и быть не должно: «редактор» на чужом сайте не даёт права
 *     блокировать людей у нас.
 *
 * Общего у семей одно — ЛЕСТНИЦА УРОВНЕЙ (AccessLevel::TIERS). Она уже
 * содержала «редактора», «модератора», «выпускающего» и «наблюдателя»: ступени
 * были, ролей на них не было. Уровень нужен, чтобы роли можно было сравнивать
 * между собой, не зная, что они значат: кто выше, тот и старше.
 *
 * Область выдачи (система / организация / сервис) — третье измерение и живёт
 * отдельно, в Scope. Одна и та же роль выдаётся в разных областях и от этого
 * меняет охват, а не смысл (SCOPES §2).
 */
final class RoleCatalog
{
    /** Роль управления: несёт права в самом SSO. */
    public const FAMILY_CONTROL = 'control';
    /** Роль портала: метка для сервиса, прав в SSO не несёт. */
    public const FAMILY_PORTAL = 'portal';

    /**
     * Что можно заводить и с каким уровнем.
     *
     * Список намеренно короткий. Роль в справочнике оправдана только тогда,
     * когда за ней стоит либо набор прав SSO, либо ступень, по которой портал
     * реально ветвится. `BILLING_ADMIN` и `ANALYST` из типовых списков сюда не
     * попали: биллинга и аналитики в системе нет, и роль без содержания — это
     * обещание, которого никто не выполнит.
     *
     * @var array<string, array{level:int, family:string, scopes:list<string>, title:string, desc:string, perms:list<string>}>
     */
    public const ROLES = [
        /* ── Система: кто управляет самим SSO ─────────────────────────────── */
        'superadmin' => [
            'level' => 91, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::SYSTEM],
            'title' => 'Главный администратор',
            'desc' => 'Полный доступ: ключи подписи, системный раздел, вход от имени.',
            'perms' => ['*'],
        ],
        /* v5.7: 50, а не 90. Число уезжает порталам, а порталы читают его как
           «насколько главный»: bank.tsoy.in при 70+ открывал аудитору админку,
           хотя роль — только чтение. Ступень того, кто смотрит, — Наблюдатель. */
        'auditor' => [
            'level' => 50, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::SYSTEM],
            'title' => 'Аудитор',
            'desc' => 'Видит всё, не меняет ничего: журнал, сессии, настройки — только чтение.',
            'perms' => ['logs.read', 'settings.read', 'users.read', 'clients.read', 'orgs.read', 'roles.read'],
        ],
        /* v5.7: 90 — «Админ SSO» лестницы. На 70 он стоял вровень с админом
           портала и по правилу «выдаёшь только ниже себя» не мог бы назначить
           ни админа портала, ни владельца организации. */
        'admin' => [
            'level' => 90, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::SYSTEM],
            'title' => 'Администратор',
            'desc' => 'Люди, сервисы, организации, настройки. Без ключей и без системного раздела.',
            'perms' => ['users.read', 'users.write', 'users.delete', 'clients.read', 'clients.write',
                        'orgs.read', 'orgs.write', 'roles.read', 'logs.read', 'settings.read',
                        'housekeeping'],
        ],
        'support' => [
            'level' => 50, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::SYSTEM],
            'title' => 'Поддержка',
            'desc' => 'Смотрит карточки людей и их доступы. Ничего не правит.',
            /* v5.46: «войти от имени» роль обещала, а действие всегда было только у
               суперадмина: чужая сессия — больше, чем помощь. Обещание убрано. */
            'perms' => ['users.read'],
        ],

        /* ── Организация: кто распоряжается своей ──────────────────────────── */
        'org_owner' => [
            'level' => 80, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::ORG],
            'title' => 'Администратор организации',
            'desc' => 'Полный распорядитель своей организации: состав, сервисы, роли внутри неё.',
            'perms' => ['users.read', 'users.write', 'clients.read', 'clients.write', 'orgs.read', 'orgs.write'],
        ],
        'org_admin' => [
            'level' => 75, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::ORG],
            'title' => 'Администратор порталов организации',
            'desc' => 'Ведёт сервисы организации. Состав людей не меняет.',
            'perms' => ['users.read', 'clients.read', 'clients.write', 'orgs.read'],
        ],
        'org_auditor' => [
            'level' => 50, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::ORG],
            'title' => 'Аудитор организации',
            'desc' => 'Журнал организации и её состав — только чтение.',
            'perms' => ['orgs.read', 'logs.read', 'users.read'],
        ],

        /* ── Сервис: делегированное администрирование ──────────────────────── */
        'client_admin' => [
            'level' => 70, 'family' => self::FAMILY_CONTROL, 'scopes' => [Scope::CLIENT],
            'title' => 'Администратор портала',
            'desc' => 'Правит СВОЙ сервис: реквизиты, роли портала, людей. Границу держит область выдачи.',
            'perms' => ['users.read', 'clients.read', 'clients.write'],
        ],

        /* ── Роли портала: метки, которые едут в claim `roles` ─────────────── */
        'publisher' => [
            'level' => 65, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Выпускающий',
            'desc' => 'Редактор плюс право выпустить: публикация, отправка в эфир, релиз.',
            'perms' => [],
        ],
        'editor' => [
            'level' => 60, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Редактор',
            'desc' => 'Создаёт и правит содержимое сервиса — своё и чужое.',
            'perms' => [],
        ],
        'moderator' => [
            'level' => 55, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Модератор',
            'desc' => 'Разбирает чужое: одобряет, скрывает, обрабатывает жалобы. Сам обычно не пишет.',
            'perms' => [],
        ],
        /* v5.56: своя работа, а не «наблюдатель»: видит экраны администратора,
           ничего в них не меняя. Выдаётся только по имени — см. named(). */
        'tester' => [
            'level' => 50, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Тестер',
            'desc' => 'Проверяет, как всё работает: видит экраны администратора, но не меняет в них ничего.',
            'perms' => [],
        ],
        'viewer' => [
            'level' => 50, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Наблюдатель',
            'desc' => 'Видит всё в сервисе, не нажимает ничего. Для аудита, стажёра, демонстрации.',
            'perms' => [],
        ],
        'user' => [
            'level' => 20, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::SYSTEM, Scope::ORG, Scope::CLIENT],
            'title' => 'Участник',
            'desc' => 'Обычный человек: свой профиль и своё содержимое. Роль по умолчанию.',
            'perms' => [],
        ],
        'guest' => [
            'level' => 10, 'family' => self::FAMILY_PORTAL, 'scopes' => [Scope::CLIENT, Scope::ORG],
            'title' => 'Гость',
            'desc' => 'Ограниченный доступ: посмотреть то, ради чего позвали. Обычно на срок.',
            'perms' => [],
        ],
    ];

    /**
     * Верх лестницы сервиса — «Администратор сервиса» (AccessLevel::TIERS).
     * Выше живут ступени управления самим SSO, и роль портала их не получает
     * никогда, как бы она ни называлась.
     */
    public const SERVICE_CEILING = 70;

    /** Ступень тестера, аудитора и поддержки: старше участника, но не управляют никем. */
    public const NAMED_LEVEL = 50;

    /**
     * Как порталы называют своего администратора. Это верх ЕГО лестницы, а не
     * наша роль `admin`: у нас она управляет SSO, у него — только его сервисом.
     */
    private const SERVICE_ADMIN_NAMES = ['admin', 'administrator', 'superadmin', 'owner'];

    /**
     * Роли со своей работой: их дают человеку по имени, а не по числу (v5.56).
     *
     * Тестер, аудитор и поддержка стоят на одной ступени, 50, но делают разное,
     * а главный администратор у портала неотличим по числу от обычного: потолок
     * портала — 70 для обоих. Пока слово выводилось из числа, портал с ролью
     * «admin_tester» на ступени 20 раздавал её всем своим людям, а на 50 —
     * аудитору и поддержке SSO, и «только посмотреть» превращалось в чужие
     * экраны админки.
     *
     * Образец сверяется со слагом целиком: приставка сервиса допускается
     * («blog_tester»), а «org_owner» — это организация, а не портал.
     */
    private const NAMED = [
        'chief'   => '~^(?!org[_.:-])(.*[_.:-])?(superadmin|owner|(global|chief|main|root)[_.:-]admin)$~',
        'tester'  => '~^(.*[_.:-])?(tester|qa)$~',
        'auditor' => '~^(.*[_.:-])?auditor$~',
        'support' => '~^(.*[_.:-])?(support|helpdesk)$~',
    ];

    /**
     * Девять ролей для человека (документ «Роли», v5.56): чем он занят, как бы
     * ни звалась сама роль. Слова порталов («boss», «content_manager») и роли
     * SSO («client_admin», «org_owner») здесь сходятся к одному названию.
     */
    public const JOBS = [
        'owner' => 'Владелец SSO',
        'chief' => 'Главный администратор',
        'admin' => 'Администратор',
        'editor' => 'Редактор',
        'moderator' => 'Модератор',
        'tester' => 'Тестер',
        'auditor' => 'Аудитор',
        'support' => 'Поддержка',
        'member' => 'Участник',
    ];

    /**
     * Какая это из девяти ролей.
     *
     * Ниже администратора и редактора решает число, на ступени 50 — имя.
     * Незнакомое имя на 50 — аудитор: «Наблюдатель» порталов смотрит и не меняет.
     */
    public static function job(string $slug, int $level, bool $portal): string
    {
        $named = self::named($slug);
        if ($portal ? ($named === 'chief' && $level >= self::SERVICE_CEILING) : $level >= 91) {
            return $level >= 99 ? 'owner' : 'chief';
        }
        return match (true) {
            $level >= 70 => 'admin',
            $level >= 60 => 'editor',
            $level >= 55 => 'moderator',
            $level >= 50 => $named !== null && $named !== 'chief' ? $named : 'auditor',
            default => 'member',
        };
    }

    /** Роль со своей работой, которую называет слаг, — или null, если решает ступень. */
    public static function named(string $slug): ?string
    {
        $slug = mb_strtolower(trim($slug));
        foreach (self::NAMED as $role => $pattern) {
            if (preg_match($pattern, $slug) === 1) return $role;
        }
        return null;
    }

    /**
     * Уровень для роли, ПРИЕХАВШЕЙ снаружи.
     *
     * Портал сообщает свои роли сам, и слаги у него какие угодно. Известное имя
     * из справочника получает свою ступень — «editor» и есть редактор, что бы
     * его ни окружало. Имя администратора получает верх лестницы сервиса, 70.
     * Незнакомое — уровень обычного пользователя: придумать себе ступень чужая
     * метка не может. Поднять её может только человек, руками.
     *
     * До v4.61 «admin» портала тоже получал 20. Правило держалось на том, что
     * уровень роли портала входил в общий уровень человека, и чужая метка
     * «admin» дала бы старшинство у нас. Теперь не входит
     * ({@see \App\Models\Role::levelOfUser}), а двадцатка у администратора
     * ломала сам портал: выданный в SSO «admin» Архива приезжал к нему
     * обычным пользователем.
     */
    public static function levelForIncoming(string $slug): int
    {
        $slug = mb_strtolower(trim($slug));
        /* v5.56: у ролей со своей работой ступень известна: «admin_tester» —
           тестер, 50, а не незнакомое имя на 20. Главному администратору
           портала выше потолка портала не подняться. */
        $named = self::named($slug);
        if ($named !== null) return $named === 'chief' ? self::SERVICE_CEILING : self::NAMED_LEVEL;
        /* Приставка сервиса в слаге — обычное дело («blog_editor», «cv-admin»).
           Смотрим и на хвост, но только на точное совпадение со ступенью. */
        $tail = (string)preg_replace('~^.*[_.:-]~', '', $slug);
        foreach ([$slug, $tail] as $candidate) {
            if (isset(self::ROLES[$candidate])
                && self::ROLES[$candidate]['family'] === self::FAMILY_PORTAL) {
                return self::ROLES[$candidate]['level'];
            }
            if (in_array($candidate, self::SERVICE_ADMIN_NAMES, true)) return self::SERVICE_CEILING;
        }
        return self::ROLES['user']['level'];
    }

    /** Права роли из справочника; `*` разворачивается в полный список. */
    public static function permsOf(string $slug): array
    {
        $row = self::ROLES[$slug] ?? null;
        if ($row === null) return [];
        return $row['perms'] === ['*'] ? Permission::all() : $row['perms'];
    }
}
