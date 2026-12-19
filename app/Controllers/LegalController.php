<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\ErrorPage;
use App\Core\Flash;
use App\Core\Legal;
use App\Core\View;

/**
 * Публичные страницы правовых документов (v3.9).
 *
 * Без входа: на политику ссылаются извне, её читают до регистрации, и требовать
 * ради этого аккаунт бессмысленно.
 */
final class LegalController
{
    /** GET /legal/{key} */
    public function show(string $key): never
    {
        /* Выключенный документ не «пустая страница», а отсутствующий: иначе
           поисковики и люди находили бы заглушки, которых владелец не заводил. */
        if (!Legal::enabled($key)) ErrorPage::render(404);

        /* v5.37: человек ещё не принял документы — страница без кабинета.
           В обычной раскладке у неё шапка и нижнее меню, и щелчок по логотипу
           уводил в кабинет мимо «Примите документы». Здесь путь один: назад к
           галочкам. */
        $bare = Auth::check() && Legal::holds((int)Auth::id());
        View::render('legal', [
            'pageTitle' => Legal::title($key),
            'docKey' => $key,
            'body' => Legal::html($key),
            'version' => Legal::version($key),
            'updatedAt' => Legal::updatedAt($key),
            'bare' => $bare,
        ], $bare ? 'layouts/minimal' : 'layouts/base');
    }

    /**
     * GET /legal/accept — «Примите документы» (v5.36).
     *
     * Встаёт между входом и тем, куда человек шёл, если по документу с
     * галочкой нет его согласия: заведён без регистрации или владелец
     * попросил принять новую редакцию. Нечего принимать — дальше без экрана.
     */
    public function accept(): never
    {
        $uid = (int)Auth::id();
        $docs = Legal::pending($uid);
        if ($docs === []) redirect(self::next());
        $fresh = Legal::consentsOf($uid) !== [];
        View::render('legal_accept', [
            'pageTitle' => $fresh ? t('Документы обновились') : t('Примите документы'),
            'docs' => $docs,
            'fresh' => $fresh,
            'popup' => (bool)($_SESSION['legal_popup'] ?? false),
        ], 'layouts/auth');
    }

    /** POST /legal/accept */
    public function acceptSave(): never
    {
        $uid = (int)Auth::id();
        $docs = Legal::pending($uid);
        if (Auth::impersonating()) redirect(self::next());
        if (!Legal::allTicked($docs, $_POST['accept'] ?? null)) {
            Flash::error(t('Отметьте галочки.'));
            redirect('/legal/accept');
        }
        Legal::record($uid, array_keys($docs));
        if ($docs !== []) Audit::log('legal.accepted', ['actor' => $uid, 'on' => $uid,
            'meta' => ['docs' => implode(',', array_keys($docs))]]);
        redirect(self::next());
    }

    /** Куда шёл человек: адрес снимается один раз. */
    private static function next(): string
    {
        $to = (string)($_SESSION['legal_next'] ?? '');
        unset($_SESSION['legal_next'], $_SESSION['legal_popup']);
        return $to !== '' ? $to : '/profile';
    }
}
