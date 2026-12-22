<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Bridge;
use App\Core\DB;
use App\Core\LoginFlow;
use App\Core\RateLimiter;
use App\Core\View;
use App\Models\OneTimeToken;
use App\Models\User;

/**
 * Вход по QR-коду (v5.13): компьютер показывает код, телефон, где человек уже
 * вошёл, подтверждает.
 *
 * Механизм — одноразовый токен `qr_login`, тот же, что у ссылки из письма:
 * строка без владельца, пока код не подтвердили; подтверждение вписывает в неё
 * человека; компьютер, спросив, гасит строку и входит. Отдельной таблицы нет.
 *
 * Завершить вход может только сессия, которая код показала: токен лежит в её
 * $_SESSION, а не приходит из запроса. Кто подсмотрел код, войти на этом
 * компьютере не сможет, а подтвердить его своим аккаунтом — значит войти в
 * чужой браузер собой, вред от этого нулевой.
 *
 * Код, подсунутый человеку на чужом сайте, — главный риск всех входов по QR.
 * Поэтому на телефоне показано, ЧТО просит вход: браузер, адрес, и прямое
 * предупреждение, если адреса телефона и компьютера разные. Второй фактор
 * (2FA) не отменяется — как у Telegram: подтверждённый код — это первый шаг.
 */
final class QrLoginController
{
    private const SESSION_KEY = 'qr_login';

    /** POST /login/qr — выпустить код для этого браузера. */
    public function start(): never
    {
        if (!Bridge::methodShown(LoginFlow::pendingClient(), 'qr')) {
            json_response(['error' => t('Вход по QR-коду выключен.')], 403);
        }
        RateLimiter::guard('qr:ip:' . RateLimiter::ipKey(), 20, 600);
        $token = OneTimeToken::issue(null, 'qr_login', [
            'ip' => request_ip(),
            'device' => device_label(),
        ]);
        $_SESSION[self::SESSION_KEY] = $token;
        json_response([
            'ok' => true,
            'url' => base_url('/qr/' . $token),
            'ttl' => OneTimeToken::lifetime('qr_login'),
        ]);
    }

    /**
     * POST /login/qr/poll — подтвердили ли код. wait — ещё нет; gone — код
     * устарел или отклонён; ok — вошли, redirect — куда дальше.
     */
    public function poll(): never
    {
        $token = (string)($_SESSION[self::SESSION_KEY] ?? '');
        $row = $token !== '' ? OneTimeToken::peek($token, 'qr_login') : null;
        if ($row === null) {
            unset($_SESSION[self::SESSION_KEY]);
            json_response(['status' => 'gone']);
        }
        if ($row['user_id'] === null) json_response(['status' => 'wait']);

        /* Подтверждён: гасим строку — второй опрос того же кода уже не войдёт. */
        if (!OneTimeToken::claim((int)$row['id'])) json_response(['status' => 'gone']);
        unset($_SESSION[self::SESSION_KEY]);
        $user = User::find((int)$row['user_id']);
        if (!User::canSignIn($user)) json_response(['status' => 'gone']);
        if (\App\Core\EmailGate::holds($user)) {
            json_response(['status' => 'gone', 'error' => t('Сначала подтвердите почту — письмо у вас в ящике.')]);
        }
        $remember = !empty($_POST['remember']);
        if ($user['totp_enabled_at'] !== null) {
            json_response(['status' => 'ok', 'redirect' => LoginFlow::stage2fa($user, $remember)]);
        }
        json_response(['status' => 'ok', 'redirect' => LoginFlow::finish($user, $remember, 'login.qr')]);
    }

    /** GET /qr/{token} — телефон: кто просит вход и кнопка «Войти». */
    public function show(string $token): never
    {
        $this->denyOnImpersonation();
        $row = OneTimeToken::peek($token, 'qr_login');
        View::render('auth/qr_confirm', [
            'pageTitle' => t('Вход по QR-коду'),
            'token' => $token,
            'request' => $row === null || $row['user_id'] !== null ? null : $row['payload'],
            'sameNetwork' => $row !== null && ($row['payload']['ip'] ?? '') === request_ip(),
        ], 'layouts/auth');
    }

    /**
     * GET /qr/scan — сканер в кабинете (v5.14).
     *
     * Камера и поле «вставьте ссылку» приводят сюда же с ?code=: что бы ни
     * прочла камера, решает сервер, а не скрипт, — один путь проверки.
     * Пускаем только на свой /qr/{токен}: сканер, который открывает любую
     * ссылку из кода, — готовый открытый редирект с подписью этого сайта.
     */
    public function scan(): never
    {
        $code = trim((string)($_GET['code'] ?? ''));
        $error = null;
        if ($code !== '') {
            $token = self::tokenFrom($code);
            if ($token !== null) redirect('/qr/' . $token);
            $error = t('Это не код входа. Наведите камеру на QR-код с экрана входа на компьютере.');
        }
        /* v5.38: камера — только этой странице. Общий заголовок (index.php)
           запрещает её всем, и Chrome на Android отказывал сканеру с порога:
           «нет доступа к камере», хотя человек ничего не запрещал. Safari
           заголовок не читает — поэтому на iPhone сканер работал. */
        header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
        View::render('auth/qr_scan', [
            'pageTitle' => t('Сканировать QR-код'),
            'error' => $error,
            'shown' => Bridge::methodShown(null, 'qr'),
        ], 'layouts/auth');
    }

    /** Токен из прочитанного: свой адрес /qr/{токен} или голый токен. */
    public static function tokenFrom(string $code): ?string
    {
        $tok = '[A-Za-z0-9_-]{20,128}';
        if (preg_match('~^' . $tok . '$~', $code)) return $code;
        $u = parse_url($code);
        if (!is_array($u) || !isset($u['host'], $u['path'])) return null;
        $own = parse_url(base_url('/'));
        $same = strtolower($u['host']) === strtolower((string)($own['host'] ?? ''))
            && (int)($u['port'] ?? 0) === (int)($own['port'] ?? 0)
            && in_array(strtolower((string)($u['scheme'] ?? '')), ['https', 'http'], true);
        if (!$same) return null;
        return preg_match('~^/qr/(' . $tok . ')$~', $u['path'], $m) ? $m[1] : null;
    }

    /** POST /qr/{token} — подтвердить или отклонить. */
    public function decide(string $token): never
    {
        $this->denyOnImpersonation();
        $row = OneTimeToken::peek($token, 'qr_login');
        $user = Auth::user();
        if ($row === null || $row['user_id'] !== null || $user === null) {
            $this->done(t('Код устарел'), t('Обновите QR-код на компьютере и отсканируйте снова.'));
        }
        if (($_POST['decision'] ?? '') !== 'approve') {
            OneTimeToken::claim((int)$row['id']);
            Audit::log('login.qr_denied', ['on' => (int)$user['id']]);
            $this->done(t('Вход отклонён'), t('На компьютере никто не войдёт. Если код вам подсунули — смените пароль.'));
        }
        /* Вписываем человека только в ещё ничейную живую строку: два
           телефона, нажавшие одновременно, не перепишут друг друга. */
        $n = DB::update('one_time_tokens', ['user_id' => (int)$user['id']],
            'id = ? AND user_id IS NULL AND consumed_at IS NULL', [(int)$row['id']]);
        if ($n !== 1) $this->done(t('Код устарел'), t('Обновите QR-код на компьютере и отсканируйте снова.'));
        Audit::log('login.qr_approved', ['on' => (int)$user['id'],
            'meta' => ['device' => (string)($row['payload']['device'] ?? '')]]);
        $this->done(t('Вход подтверждён'), t('Компьютер войдёт сам через пару секунд. Телефон можно убрать.'));
    }

    private function done(string $title, string $lead): never
    {
        View::render('auth/qr_done', ['pageTitle' => $title, 'title' => $title, 'lead' => $lead], 'layouts/auth');
    }

    /**
     * «Смотреть глазами владельца» — только смотреть (v5.45). Подтверждение
     * вписывало в код смотримого, и компьютер получал его настоящую сессию —
     * уже без плашки и без следа, кто это на самом деле.
     */
    private function denyOnImpersonation(): void
    {
        if (!Auth::impersonating()) return;
        $this->done(t('Здесь нельзя'), t('Вы смотрите глазами другого человека. Вернитесь к себе и отсканируйте код снова.'));
    }
}
