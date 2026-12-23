<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppIcon;
use App\Core\Palette;
use App\Core\Setting;

/**
 * PWA: манифест, иконки и service worker (v3.7).
 *
 * Всё генерируется на лету, а не лежит статикой, по одной причине: проект
 * white-label. Название, акцент и favicon задаёт владелец инсталляции, значит
 * и манифест с иконками обязаны следовать за ними — иначе на домашнем экране
 * окажется чужой логотип и чужое название у того, кто переименовал установку.
 *
 * Service worker намеренно скупой. Это точка входа в чужие аккаунты: SW может
 * перехватывать все запросы своего origin, поэтому он кэширует ТОЛЬКО
 * версионированную статику из /assets/ и никогда — HTML, OIDC-эндпоинты,
 * API и что-либо, зависящее от cookie.
 */
final class PwaController
{
    /** Версия кэша: меняется вместе с релизом, старые кэши подчищаются сами. */
    private const CACHE_VERSION = SSO_VERSION;

    /**
     * Версия иконок (v5.30): акцент, исходник, название, релиз. Стоит и в
     * имени файла кэша на диске, и в адресах иконок. Адреса были постоянными
     * при кэше на неделю, и приложение на домашнем экране не видело новый
     * знак: браузер сверяет иконки манифеста по адресу и брал старую копию.
     */
    public static function iconVersion(): string
    {
        $accent = Palette::normalize(branding_accent() ?: '#2C68F9');
        $srcFile = AppIcon::source();
        $srcStamp = $srcFile !== null ? (string)filemtime($srcFile) : 'none';
        return substr(sha1($accent . '|' . $srcStamp . '|' . Setting::appName() . '|' . self::CACHE_VERSION), 0, 12);
    }

    /** GET /manifest.webmanifest */
    public function manifest(): never
    {
        $name = Setting::appName();
        $accent = branding_accent() ?: '#2C68F9';
        $v = '?v=' . self::iconVersion();

        /* v5.51: заставка и полоса окна — цвет страницы, а не акцент и белый:
           тёмный кабинет открывался белой вспышкой под синей полосой. */
        $page = branding_page_color(\App\Core\Bridge::defaultTheme(null) === 'dark');

        header('Content-Type: application/manifest+json; charset=utf-8');
        /* Короткий кэш: сменил владелец акцент — иконка на домашнем экране
           обновится в течение часа, а не «когда-нибудь». */
        header('Cache-Control: public, max-age=3600');
        echo json_encode([
            'id' => '/',
            'name' => $name,
            'short_name' => pwa_short_name($name),
            'description' => branding_footer(),
            'lang' => lang(),
            'dir' => 'ltr',
            /* Вход — с профиля: это то, зачем открывают приложение. */
            'start_url' => '/profile',
            'scope' => '/',
            'display' => 'standalone',
            /* v5.51: без orientation — планшет, стоящий боком, запирало в портрете. */
            'background_color' => $page,
            'theme_color' => $page,
            /* Вектор вкладки здесь был до 5.51 «иконкой любого размера»: это
               знак без плашки, и система ставила его на белое как есть. */
            'icons' => [
                ['src' => '/pwa/icon-192.png' . $v, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/pwa/icon-512.png' . $v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                /* maskable — отдельные файлы: знак мельче, иначе Android
                   обрежет его по краям своей маской. */
                ['src' => '/pwa/maskable-192.png' . $v, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
                ['src' => '/pwa/maskable-512.png' . $v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
            'shortcuts' => [
                ['name' => t('Безопасность'), 'url' => '/profile/security'],
                ['name' => t('Сервисы'), 'url' => '/profile/services'],
                /* v5.3: история аккаунта — с иконки приложения, в одно касание. */
                ['name' => t('История'), 'url' => '/profile/activity'],
                /* v5.14: сканер QR — в приложении, где человек уже вошёл; камера
                   телефона открыла бы код в браузере, а не здесь. */
                ['name' => t('Сканировать QR-код'), 'url' => '/qr/scan'],
            ],
            /* Данные пользователя — не для публичного индекса витрин приложений */
            'prefer_related_applications' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    /**
     * GET /pwa/{file} — иконки. Собираются из знака установки (App\Core\AppIcon),
     * а если его нет — из акцента и точки. Результат кэшируется на диск: GD на
     * каждый запрос при 512×512 — расточительство.
     */
    public function icon(string $file): never
    {
        if (!preg_match('~^(?:(icon|maskable)-(192|512)|(apple)-(180))\.png$~', $file, $m)) {
            \App\Core\ErrorPage::render(404);
        }
        $shape = $m[3] ?? $m[1];
        $size = (int)($m[4] ?? $m[2]);

        $accent = Palette::normalize(branding_accent() ?: '#2C68F9');
        $srcFile = AppIcon::source();
        /* Ключ кэша включает акцент и исходник: сменилось любое — картинка новая */
        $key = self::iconVersion();
        $cache = SSO_ROOT . '/storage/cache/pwa-' . $shape . '-' . $size . '-' . $key . '.png';

        if (!is_file($cache)) {
            $png = AppIcon::png($size, $accent, $shape, $srcFile);
            if ($png === null) \App\Core\ErrorPage::render(404);
            if (!is_dir(dirname($cache))) @mkdir(dirname($cache), 0750, true);
            /* Старые версии того же размера убираем, чтобы кэш не разрастался */
            foreach ((array)glob(SSO_ROOT . '/storage/cache/pwa-' . $shape . '-' . $size . '-*.png') as $old) {
                @unlink((string)$old);
            }
            file_put_contents($cache, $png);
        }
        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=604800');
        header('Content-Length: ' . (string)filesize($cache));
        readfile($cache);
        exit;
    }

    /**
     * GET /sw.js — service worker. Обязан отдаваться с корня: область действия
     * не может быть шире каталога самого скрипта.
     */
    public function serviceWorker(): never
    {
        header('Content-Type: application/javascript; charset=utf-8');
        /* SW не кэшируем: иначе обновление приложения застрянет на старом
           воркере, а он держит старую статику. */
        header('Cache-Control: no-cache');
        header('Service-Worker-Allowed: /');
        echo $this->swSource();
        exit;
    }

    /**
     * GET /offline — что показать, когда сети нет.
     *
     * Layout строго minimal. Эту страницу service worker кладёт в кэш при
     * установке, а установка идёт из уже открытой сессии — то есть с cookie.
     * Возьми она базовый layout с шапкой, в кэш попали бы имя и аватар
     * человека, и их увидел бы следующий, кто откроет приложение на этом
     * устройстве. В minimal нет ничего персонального.
     */
    public function offline(): never
    {
        \App\Core\View::render('offline', ['pageTitle' => t('Нет сети')], 'layouts/minimal');
    }

    /* ---------- Внутренности ---------- */

    /**
     * Исходник service worker'а.
     *
     * Правила, из которых он состоит, важнее самого кода:
     *  1. Кэшируется только /assets/** — версионированная статика с ?v=mtime.
     *  2. HTML не кэшируется никогда. Страница содержит персональные данные и
     *     CSRF-токен; отданная из кэша, она в лучшем случае покажет чужое имя,
     *     в худшем — сломает отправку формы просроченным токеном.
     *  3. Всё, что относится к протоколу и API, проходит мимо воркера целиком.
     *  4. Только GET. POST через SW не проходит — иначе вход и выход
     *     становятся заложниками кэша.
     */
    private function swSource(): string
    {
        $v = self::CACHE_VERSION;
        return <<<JS
/* SSO service worker · v{$v}
   Генерируется PwaController: версия кэша совпадает с версией приложения. */
const CACHE = 'sso-static-v{$v}';
const OFFLINE_URL = '/offline';

/* Пути, которые воркер не касается ни при каких условиях: протокол, API,
   аутентификация. Кэш здесь означал бы утечку или сломанный вход. */
const BYPASS = [
  '/authorize', '/token', '/userinfo', '/introspect', '/revoke', '/logout',
  '/login', '/register', '/recover', '/consent', '/social/', '/passkey/',
  '/fedcm/', '/api/', '/scim/', '/metrics', '/cron', '/install',
  '/.well-known/', '/jwks.json', '/manifest.webmanifest', '/sw.js',
];

self.addEventListener('install', (event) => {
  /* Офлайн-страницу кладём заранее: когда сеть пропадёт, скачать её уже нельзя */
  event.waitUntil(
    caches.open(CACHE).then((c) => c.add(new Request(OFFLINE_URL, { cache: 'reload' })))
      .catch(() => null).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;                    // правило 4

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;     // чужие домены — не наше дело
  if (BYPASS.some((p) => url.pathname.startsWith(p))) return;   // правило 3

  /* Статика: сначала кэш, иначе сеть с записью в кэш. Файлы версионированы
     через ?v=mtime, поэтому устаревшее содержимое отдать невозможно. */
  if (url.pathname.startsWith('/assets/')) {
    event.respondWith(
      caches.match(req).then((hit) => hit || fetch(req).then((res) => {
        if (res.ok && res.type === 'basic') {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(req, copy));
        }
        return res;
      }))
    );
    return;
  }

  /* Всё остальное — только сеть (правило 2). Если сети нет и просят страницу,
     показываем офлайн-заглушку вместо браузерного «динозавра». */
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(() => caches.match(OFFLINE_URL).then((hit) => hit
        || new Response('Нет сети', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } })))
    );
  }
});
JS;
    }
}
