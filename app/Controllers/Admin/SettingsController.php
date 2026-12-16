<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Csp;
use App\Core\Flash;
use App\Core\Keys;
use App\Core\Mailer;
use App\Core\Setting;
use App\Core\View;

/** /admin/settings: брендинг, SMTP, политики, ключи, обслуживание (§5.2). */
final class SettingsController extends AdminBase
{
    /**
     * Сроки: ключ → [минимум, максимум, умолчание] в секундах.
     *
     * Один источник правды для формы и для сохранения — иначе поле принимает
     * значение, которое контроллер тут же обрежет, и человек этого не заметит.
     * Умолчания совпадают с константами в коде: раздел ничего не меняет, пока
     * его не открыли и не сохранили.
     */
    public const TIMEOUTS = [
        'session' => [300, 30 * 86400, 43200],
        'remember' => [3600, 365 * 86400, 2592000],
        'access_token' => [60, 86400, 900],
        'token_email_verify' => [900, 30 * 86400, 3 * 86400],
        'token_password_reset' => [300, 7 * 86400, 3600],
    ];

    /** Разделы, живущие в этом контроллере: ключ → файл шаблона. */
    private const SECTIONS = ['branding', 'smtp', 'policies', 'signup', 'timeouts',
                              'social', 'keys', 'docs', 'letters', 'alerts', 'maintenance'];

    /**
     * Раздел настроек — свой адрес у каждого.
     *
     * Раньше это была одна страница с восемью вкладками: на раздел нельзя было
     * дать ссылку, а восемь форм несли восемь полос «сохранить» на одном
     * экране. Теперь адрес есть, форма одна и кнопка одна.
     */
    public function index(string $section = 'branding'): never
    {
        $this->requirePerm('settings.read');
        $this->requireSuperadmin();
        if (!in_array($section, self::SECTIONS, true)) $section = 'branding';

        settings_page($section, 'admin/settings/' . $section, [
            'pageTitle' => t(\App\Core\SettingsMap::find($section)['title'] ?? 'Настройки'),
            'activeKid' => Keys::activeKid(),
            'keyAge' => Keys::activeAgeDays(),
            'registry' => Setting::getJson('keys.registry'),
        ]);
    }

    public function save(): never
    {
        $this->requirePerm('settings.write');
        $this->requireSuperadmin();
        $section = (string)($_POST['section'] ?? '');
        switch ($section) {
            case 'branding':
                Setting::set('branding.name', trim((string)($_POST['name'] ?? '')) ?: 'SSO');
                $accent = trim((string)($_POST['accent'] ?? ''));
                if ($accent === '' || preg_match('~^#[0-9a-fA-F]{6}$~', $accent)) {
                    $accent === '' ? Setting::delete('branding.accent') : Setting::set('branding.accent', $accent);
                }
                Setting::set('branding.footer', mb_substr(trim((string)($_POST['footer'] ?? '')), 0, 200));
                /* Подпись панели входа. Длины ограничены здесь, а не только
                   атрибутом maxlength: он живёт в браузере, а форму присылают
                   и мимо него. */
                $this->handleBrandingUploads();
                break;
            case 'smtp':
                foreach (['host', 'user', 'from_email', 'from_name'] as $k) {
                    Setting::set('mail.' . $k, trim((string)($_POST['smtp_' . $k] ?? '')));
                }
                Setting::set('mail.port', (string)max(1, (int)($_POST['smtp_port'] ?? 587)));
                Setting::set('mail.encryption', in_array($_POST['smtp_encryption'] ?? '', ['tls', 'ssl', 'none'], true)
                    ? (string)$_POST['smtp_encryption'] : 'tls');
                if ((string)($_POST['smtp_pass'] ?? '') !== '') {
                    Setting::set('mail.pass', (string)$_POST['smtp_pass']);
                }
                Setting::set('mail.driver', ($_POST['smtp_driver'] ?? '') === 'log' ? 'log' : 'smtp');
                break;
            /* Два раздела — две ветки, а не одна общая.
               Общая ветка писала бы ВСЕ ключи из $_POST, а форма присылает
               только свои поля: сохранение «Регистрации» молча обнулило бы
               тумблеры «Входа», потому что их в запросе нет. Разбор чуть
               длиннее, зато сохранение раздела трогает только его. */
            case 'policies':
                // Всё опционально: минимум длины можно опустить до 1, требования — тумблерами
                Setting::set('policy.password_min', (string)max(1, min(64, (int)($_POST['password_min'] ?? 12))));
                foreach (['password_digits', 'password_letters', 'password_upper', 'password_special',
                          'admin_require_2fa', 'require_phone', 'require_gender',
                          /* Маска IP в СВОЁМ профиле. В админке её не было
                             никогда: по «91.132.✻.✻» инцидент не разберёшь. */
                          'mask_own_ip'] as $flag) {
                    Setting::set('policy.' . $flag, !empty($_POST[$flag]) ? '1' : '0');
                }
                Setting::set('policy.lockout_attempts', (string)max(3, min(30, (int)($_POST['lockout_attempts'] ?? 10))));
                Setting::set('policy.lockout_minutes', (string)max(1, min(1440, (int)($_POST['lockout_minutes'] ?? 15))));
                Setting::set('policy.lock_minutes', (string)max(0, min(1440, (int)($_POST['lock_minutes'] ?? 0))));
                // Сроки хранения: 0 = хранить вечно
                foreach (['audit_days', 'activity_days', 'app_logs_days', 'mail_days', 'fraud_days'] as $k) {
                    Setting::set('retention.' . $k, (string)max(0, min(3650, (int)($_POST['retention_' . $k] ?? 0))));
                }
                break;

            case 'signup':
                Setting::set('policy.signup_open', !empty($_POST['signup_open']) ? '1' : '0');
                /* Роль новичка принимаем только из предложенного списка: он и
                   собран так, чтобы туда нельзя было попасть роли старше
                   «пользователя». Иначе одна опечатка в поле раздаёт права
                   каждому, кто зарегистрируется следующим. */
                $wantRole = trim((string)($_POST['default_role'] ?? 'user'));
                if (isset(\App\Core\Signup::roleChoices()[$wantRole])) {
                    Setting::set('policy.default_role', $wantRole);
                }
                Setting::set('policy.welcome_screen', !empty($_POST['welcome_screen']) ? '1' : '0');
                /* Из перечня, а не из формы как есть (v4.72). */
                /* Один переключатель (v4.74): в письме и код, и ссылка. */
                Setting::set('policy.verify_email', !empty($_POST['verify_email']) ? 'on' : 'off');
                Setting::set('policy.email_domains',
                    mb_substr(trim((string)($_POST['email_domains'] ?? '')), 0, 2000));
                /* Имя для входа: границы длины и свои занятые имена. Набор
                   символов не настраивается — см. App\Core\LoginName. */
                $lMin = max(\App\Core\LoginName::MIN_FLOOR,
                    min(\App\Core\LoginName::MAX_CEIL, (int)($_POST['login_min'] ?? 3)));
                $lMax = max($lMin, min(\App\Core\LoginName::MAX_CEIL, (int)($_POST['login_max'] ?? 32)));
                Setting::set('policy.login_min', (string)$lMin);
                Setting::set('policy.login_max', (string)$lMax);
                Setting::set('policy.login_reserved',
                    mb_substr(trim((string)($_POST['login_reserved'] ?? '')), 0, 2000));
                /* Капча: порог, а не «включить всем». Ниже двух попыток порог
                   не опускаем — иначе капча встречает человека с первой опечатки. */
                Setting::set('policy.refuse_outdated', !empty($_POST['refuse_outdated']) ? '1' : '0');
                Setting::set('captcha.enabled', !empty($_POST['captcha_enabled']) ? '1' : '0');
                Setting::set('captcha.on_register', !empty($_POST['captcha_on_register']) ? '1' : '0');
                Setting::set('captcha.on_recover', !empty($_POST['captcha_on_recover']) ? '1' : '0');
                Setting::set('captcha.after_attempts', (string)max(2, min(20, (int)($_POST['captcha_after_attempts'] ?? 3))));
                Setting::set('captcha.ttl', (string)max(60, min(3600, (int)($_POST['captcha_ttl'] ?? 300))));
                /* Провайдер из каталога, а не из формы как есть: чужое значение
                   молча превратило бы проверку в неизвестно что. */
                $capProvider = (string)($_POST['captcha_provider'] ?? 'own');
                Setting::set('captcha.provider',
                    isset(\App\Core\Captcha::PROVIDERS[$capProvider]) ? $capProvider : 'own');
                Setting::set('captcha.site_key', trim((string)($_POST['captcha_site_key'] ?? '')));
                Setting::set('captcha.secret', trim((string)($_POST['captcha_secret'] ?? '')));
                /* v5.28: мост со сторожем сервера. Неверный адрес или короткий
                   токен не сохраняем и мост не включаем: включённый, он молча
                   не работал бы — хуже, чем выключенный. Пустое поле токена —
                   «оставить прежний»: в форму он не возвращается. */
                $aUrl = rtrim(trim((string)($_POST['aegis_url'] ?? '')), '/');
                $aToken = trim((string)($_POST['aegis_secret'] ?? ''));
                $aOn = !empty($_POST['aegis_enabled']);
                if ($aUrl !== '' && !\App\Core\Aegis::validUrl($aUrl)) {
                    Flash::error(t('Сторож сервера: адрес — http:// или https:// без пробелов.'));
                    $aOn = false;
                } else {
                    Setting::set('aegis.url', $aUrl);
                }
                if ($aToken !== '' && !\App\Core\Aegis::tokenOk($aToken)) {
                    Flash::error(t('Сторож сервера: токен — от :n символов без пробелов.', ['n' => \App\Core\Aegis::TOKEN_MIN]));
                    $aOn = false;
                } elseif ($aToken !== '') {
                    Setting::set('aegis.secret', $aToken);
                }
                if ($aOn && !\App\Core\Aegis::tokenOk(\App\Core\Aegis::token())) {
                    Flash::error(t('Сторож сервера: без токена мост не включится.'));
                    $aOn = false;
                }
                Setting::set('aegis.enabled', $aOn ? '1' : '0');
                $aDeny = (string)($_POST['aegis_on_deny'] ?? 'captcha');
                Setting::set('aegis.on_deny', isset(\App\Core\Aegis::ON_DENY[$aDeny]) ? $aDeny : 'captcha');
                break;

            /* Сроки. Просили укоротить — значит, нижние границы низкие, а не
               «безопасные». Верхние есть только там, где длинный срок молча
               ломает смысл: сессия на год — это не сессия. Ноль нигде не
               означает «вечно»: вечная ссылка сброса пароля хуже, чем её
               отсутствие. */
            case 'timeouts':
                foreach (self::TIMEOUTS as $key => [$min, $max, $default]) {
                    $v = (int)($_POST['t_' . $key] ?? $default);
                    Setting::set('timeout.' . $key, (string)max($min, min($max, $v)));
                }
                /* Пояс — из перечня, а не из формы как есть: чужая строка
                   уронила бы DateTimeZone на первом же выводе даты. */
                $tz = (string)($_POST['timezone'] ?? '');
                if (array_key_exists($tz, tz_options())) Setting::set('app.timezone', $tz);
                break;

            case 'social':
                // Каждый провайдер включается отдельно и по умолчанию выключен
                foreach (\App\Social\Provider::all() as $p) {
                    $id = $p->id();
                    Setting::set('social.' . $id . '.enabled', !empty($_POST['enabled_' . $id]) ? '1' : '0');
                    Setting::set('social.' . $id . '.client_id', trim((string)($_POST['client_id_' . $id] ?? '')));
                    if (($_POST['secret_' . $id] ?? '') !== '') {
                        Setting::set('social.' . $id . '.secret', (string)$_POST['secret_' . $id]);
                    }
                }
                break;

            case 'maintenance':
                Setting::set('maintenance.enabled', !empty($_POST['enabled']) ? '1' : '0');
                Setting::set('maintenance.allowlist', trim((string)($_POST['allowlist'] ?? '')));
                break;

            case 'docs':
                /* Владелец и контакт переехали в «Реквизиты»: два места для
                   одних данных расходятся при первой же правке. Здесь их
                   больше не пишем, а старые значения не трогаем — на них ещё
                   могут стоять подстановки в чужих текстах. */
                foreach (array_keys(\App\Core\Legal::DOCS) as $key) {
                    /* Кнопка «взять шаблон» приходит тем же POST: подставляем
                       заготовку вместо присланного текста, чтобы не заставлять
                       человека копировать её руками. */
                    $body = ($_POST['template'] ?? '') === $key
                        ? \App\Core\Legal::template($key)
                        : (string)($_POST['body_' . $key] ?? '');
                    \App\Core\Legal::save($key, $body, !empty($_POST['enabled_' . $key]));
                }
                break;
            /* Тексты писем. Пустое поле — не «стереть», а «как в поставке»:
               иначе, очистив строку, владелец получил бы письмо без объяснения
               вместо письма с нашим. */
            case 'letters':
                Setting::set('mail.footer',
                    mb_substr(trim((string)($_POST['footer'] ?? '')), 0, 600));
                foreach (array_keys(\App\Core\MailTemplates::LETTERS) as $letter) {
                    foreach (['subject', 'greeting', 'body', 'button'] as $part) {
                        \App\Core\MailTemplates::save($letter, $part,
                            (string)($_POST[$letter . '_' . $part] ?? ''));
                    }
                }
                break;
            /* Уведомления владельцу. Тумблеры именуются с подчёркиванием
               вместо точки: `ev_user.registered` в имени поля PHP превратил бы
               в массив, и настройка молча не сохранялась бы. */
            case 'alerts':
                foreach (array_keys(\App\Core\AdminNotify::EVENTS) as $event) {
                    $field = 'ev_' . str_replace('.', '_', $event);
                    Setting::set('notify.admin.' . $event, !empty($_POST[$field]) ? '1' : '0');
                }
                Setting::set('notify.admin.to',
                    mb_substr(trim((string)($_POST['to'] ?? '')), 0, 1000));
                Setting::set('notify.admin.window',
                    (string)max(1, min(1440, (int)($_POST['window'] ?? \App\Core\AdminNotify::WINDOW_DEFAULT))));
                break;
            default:
                Flash::error('Неизвестная секция настроек.');
                redirect('/admin/settings');
        }
        Audit::log('admin.settings.update', ['meta' => ['section' => $section]]);
        Flash::success('Настройки сохранены.');
        /* Якорь — идентификатор ВКЛАДКИ, а не имя секции. Вкладки называются
           `tab-docs`, `tab-keys`, и по `#docs` скрипт совпадения не находил:
           человек сохранял документы, а возвращался на брендинг. */
        /* Возврат на адрес раздела: якорей больше нет, у каждого свой путь. */
        redirect($section === 'branding' ? '/admin/settings' : '/admin/settings/section/' . $section);
    }

    /**
     * Логотип и favicon. v5.20: SVG — как есть, после чистки; растр — в webp,
     * а без webp в GD — в png. Один путь через Image::acceptUpload.
     */
    private function handleBrandingUploads(): void
    {
        $dir = SSO_ROOT . '/storage/avatars/branding';
        $parts = [
            /* Логотип — по высоте 96: в шапке он 26 px, и на экране с плотностью 3 растр не мылится. */
            'logo' => ['Логотип', 2 * 1024 * 1024, fn(\GdImage $i) => \App\Core\Image::fitHeight($i, 96, 600), true],
            /* favicon растром — всегда png: webp-иконку понимают не все браузеры. */
            'favicon' => ['Favicon', 1024 * 1024, fn(\GdImage $i) => \App\Core\Image::square($i, 192), false],
        ];
        $this->handleGroupScript($dir);
        foreach ($parts as $key => [$label, $max, $fit, $webp]) {
            if (!empty($_POST[$key . '_delete'])) {
                \App\Core\Image::remove($dir . '/' . $key);
                Setting::delete('branding.' . $key . '_v');
                continue;
            }
            $f = $_FILES[$key] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $r = \App\Core\Image::acceptUpload($f, $dir . '/' . $key, $max, $fit, $webp);
            if ($r['ok']) {
                Setting::set('branding.' . $key . '_v', (string)time());
            } else {
                Flash::error(t($label) . ': ' . t($r['error']) . '.');
            }
        }
    }

    /**
     * Скрипт группы проектов (v5.25): один .js до 256 КБ и метка «где мы»
     * для него. Принимается только текст без нулевых байтов и без PHP-тега:
     * файл отдаётся как есть, а в каталог с картинками не должно попасть то,
     * что сервер мог бы однажды исполнить.
     */
    private function handleGroupScript(string $dir): void
    {
        $here = trim((string)($_POST['group_here'] ?? ''));
        if (preg_match('~^[a-z0-9-]{0,40}$~', $here) === 1) {
            $here === '' ? Setting::delete('branding.group_here') : Setting::set('branding.group_here', $here);
        }
        /* v5.26: адрес общей настройки группы — только https, без пробелов и кавычек:
           его origin уходит в заголовок CSP. */
        $config = trim((string)($_POST['group_config'] ?? ''));
        if ($config === '') {
            Setting::delete('branding.group_config');
        } elseif (strlen($config) <= 255 && preg_match('~^https://[^\s"\'<>]+$~', $config) === 1
            && Csp::origin($config) !== null) {
            Setting::set('branding.group_config', $config);
        } else {
            Flash::error(t('Адрес настройки группы: нужен адрес https://.'));
        }
        if (!empty($_POST['group_delete'])) {
            @unlink($dir . '/group.js');
            Setting::delete('branding.group_v');
            return;
        }
        $f = $_FILES['group'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return;
        $body = ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name'])
            ? (string)file_get_contents((string)$f['tmp_name']) : '';
        $name = strtolower((string)($f['name'] ?? ''));
        if ($body === '' || strlen($body) > 256 * 1024 || !str_ends_with($name, '.js')
            || str_contains($body, "\0") || stripos($body, '<?php') !== false) {
            Flash::error(t('Скрипт группы: нужен файл .js до 256 КБ.'));
            return;
        }
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        file_put_contents($dir . '/group.js', $body);
        Setting::set('branding.group_v', (string)time());
    }

    /** AJAX «отправить тест» из вкладки SMTP. */
    public function smtpTest(): never
    {
        $this->requirePerm('settings.write');
        $this->requireSuperadmin();
        $to = trim((string)($_POST['test_email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            json_response(['ok' => false, 'message' => t('Укажите корректный email для теста.')]);
        }
        try {
            Mailer::transport($to, t(':app — тестовое письмо', ['app' => Setting::appName()]),
                '<p>' . esc(t('SMTP настроен верно. Письмо из /admin/settings.')) . '</p>', t('SMTP настроен верно.'), [
                    'host' => trim((string)($_POST['smtp_host'] ?? '')),
                    'port' => (int)($_POST['smtp_port'] ?? 587),
                    'encryption' => (string)($_POST['smtp_encryption'] ?? 'tls'),
                    'user' => trim((string)($_POST['smtp_user'] ?? '')),
                    'pass' => (string)($_POST['smtp_pass'] ?? '') !== ''
                        ? (string)$_POST['smtp_pass'] : (string)Setting::get('mail.pass', ''),
                    'from_email' => trim((string)($_POST['smtp_from_email'] ?? '')) ?: trim((string)($_POST['smtp_user'] ?? '')),
                    'from_name' => Setting::appName(),
                ]);
            json_response(['ok' => true, 'message' => t('Отправлено — проверьте ящик.')]);
        } catch (\Throwable $e) {
            $debug = Mailer::lastDebug();
            json_response(['ok' => false, 'message' => t('Не ушло: :why', ['why' => $e->getMessage()])
                . ($debug !== '' ? "\n— " . t('SMTP-диалог') . " —\n" . $debug : '')]);
        }
    }

    /** Ротация ключей подписи (§3.4): новый активен, старый в JWKS 48 ч. */
    /**
     * Реквизиты владельца — отдельным экраном, а не девятой вкладкой.
     *
     * Их дюжина, они длинные, и правят их редко и целиком: вкладка среди
     * восьми других превратила бы «заполнить реквизиты» в поиск по вкладкам.
     */
    public function requisites(): never
    {
        $this->requirePerm('settings.read');
        $this->requireGlobalAdmin();
        settings_page('requisites', 'admin/requisites', [
            'pageTitle' => t('Реквизиты'),
            'fields' => \App\Core\Requisites::fields(),
            'filled' => \App\Core\Requisites::filled(),
        ], '<a class="btn btn-secondary" href="/admin/settings/section/docs">' . esc(t('К документам →')) . '</a>');
    }

    public function saveRequisites(): never
    {
        $this->requirePerm('settings.write');
        $this->requireGlobalAdmin();
        \App\Core\Requisites::saveFromPost($_POST);
        Setting::flush();
        Audit::log('admin.settings.update', ['meta' => ['section' => 'requisites']]);
        Flash::success(t('Реквизиты сохранены.'));
        redirect('/admin/settings/requisites');
    }

    public function rotateKeys(): never
    {
        $this->requirePerm('keys.rotate');
        $this->requireSuperadmin();
        $new = Keys::rotate();
        Audit::log('admin.keys.rotate', ['meta' => ['new_kid' => $new]]);
        Flash::success(t('Ключ ротирован: новый kid=:kid. Старый останется в JWKS 48 часов.', ['kid' => $new]));
        redirect('/admin/settings/section/keys');
    }
}
