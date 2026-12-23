<?php /** Вход (§5.1). $client — контекст «Вы входите в X». */ ?>
<?php if ($client): ?>
<?php /* «Мостик»: человек пришёл с чужого сайта, и если экран выглядит
         совершенно иначе — это читается как подмена. Знак портала стоит РЯДОМ
         с нашим, а не вместо: слева тот, откуда пришли, справа тот, кто
         спрашивает пароль. */ ?>
<?= auth_portal_head($client, t('login.context')) ?>
<?php endif; ?>

<?php /* «Войти и привязать» (v4.88): сервис ждёт входа в свой аккаунт. Плашка,
         а не всплывающее сообщение: тост исчезает, а объяснение, зачем человек
         снова на экране входа, должно стоять, пока он вводит пароль. */
if ($pendingLink = App\Core\PendingLink::peek()): ?>
<div class="callout callout-info mb-16" data-pending-link>
  <div class="flex-1"><?= esc(t('Войдите в свой аккаунт — :provider привяжется к нему.', ['provider' => $pendingLink['provider_title']])) ?>
    <a class="hint" href="/social/signup/cancel"><?= esc(t('Отменить')) ?></a></div>
</div>
<?php endif; ?>

<?= auth_tabs('login') ?>

<?php
/* Состав экрана задаёт владелец в «Оформлении сайта». Выключить всё нельзя —
   там стоит запрет, — поэтому формы без единого способа входа здесь не бывает.
   Разделитель рисуется только МЕЖДУ двумя видимыми способами: при одном
   оставшемся под ним висела бы черта в никуда. */
/* Портал может оставить у себя не все способы (v4.71): его «Экран входа».
   Запереть он не может — Bridge::methodsOf() вернёт общий состав, если от
   выбора портала ничего не осталось. */
$mPassword = App\Core\Bridge::methodShown($client ?? null, 'password');
$mMagic    = App\Core\Bridge::methodShown($client ?? null, 'magic');
$mPasskey  = App\Core\Bridge::methodShown($client ?? null, 'passkey');
/* QR-код — для компьютера: на телефоне сканировать его нечем, кнопка была бы лишней. */
$mQr       = App\Core\Bridge::methodShown($client ?? null, 'qr') && !is_mobile_ua();
$social    = App\Core\Bridge::methodShown($client ?? null, 'social') ? App\Social\Provider::enabled() : [];
/* «Сервисы — первыми» (v4.86): кнопки над формой, как у Google, Apple и X, —
   в окне поверх сайта они иначе оказываются ниже первого экрана. */
$socialFirst = $social !== [] && App\Core\Bridge::socialFirst($client ?? null);

/* v5.21: способы входа — рядом значков, а не столбцом кнопок во всю ширину.
   Владелец: «максимум иконок, максимум слово „Войти“, эффективнее используем
   площадь экрана». Столбец из ссылки, ключа, QR и четырёх сервисов занимал
   два экрана телефона; ряд — одну строку. Подпись каждого значка — в
   aria-label и всплывающей подсказке.
   Ссылка из письма — значок с адресом ?via=magic: без скрипта сервер
   открывает поле сразу, со скриптом оно раскрывается на месте. Если пароль
   выключен, ссылка — главная форма и открыта всегда. */
$magicOpen = $mMagic && (!$mPassword || ($_GET['via'] ?? '') === 'magic');
$altLink = static function (string $icon, string $label, string $attrs, string $extra = ''): string {
    return '<a class="auth-alt-btn' . $extra . '" ' . $attrs . ' aria-label="' . esc($label) . '" title="' . esc($label) . '">'
        . icon($icon, 20) . '</a>';
};
$altBtn = static function (string $icon, string $label, string $attrs, string $extra = ''): string {
    return '<button class="auth-alt-btn' . $extra . '" type="button" ' . $attrs . ' aria-label="' . esc($label) . '" title="' . esc($label) . '">'
        . icon($icon, 20) . '</button>';
};
$socialIcons = '';
foreach ($social as $p) {
    $socialIcons .= $altLink($p->icon(), t('Продолжить с :name', ['name' => $p->title()]),
        'href="/social/' . esc($p->id()) . '/start" data-social="' . esc($p->id()) . '"', ' is-brand');
}
$ownIcons = ($mPasskey ? $altBtn('key', t('login.passkey'), 'data-passkey-login') : '')
    . ($mQr ? $altBtn('qr', t('Войти с телефона по QR-коду'), 'data-qr-login') : '')
    . ($mMagic && !$magicOpen ? $altLink('mail', t('login.magic_label'), 'href="?via=magic" data-alt-open="magic"') : '');
$mainForm = $mPassword || $magicOpen;
?>

<?php if ($socialFirst): ?>
<div class="auth-alt" role="group" aria-label="<?= esc(t('Другие способы входа')) ?>"><?= $socialIcons ?></div>
<?php if ($mainForm || $ownIcons !== ''): ?><div class="auth-divider"><?= esc(t('login.or')) ?></div><?php endif; ?>
<?php endif; ?>

<?php if ($mPassword): ?>
<?php /* Логин и пароль — основная форма и первое, что видно: перенос людей с
         работающего сервиса идёт логинами и хэшами паролей, почты у них может
         не быть, и пароль для них — единственный способ войти. */ ?>
<form method="post" action="/login">
  <?= csrf_field() ?><?= App\Core\Resume::field() ?>
  <?= field_text('identity', t('login.identity'), $identity ?? '', [
        'id' => 'identity', 'autocomplete' => 'username', 'autofocus' => true, 'required' => true]) ?>
  <?= field_password('password', t('common.password'), ['autofocus' => false]) ?>
  <?php if (!empty($captcha)): ?><?= captcha_field('captcha-pw') ?><?php endif; ?>
  <div class="row-between mb-12">
    <label class="checkbox mb-0"><input type="checkbox" name="remember" value="1"><span><?= esc(t('login.remember')) ?></span></label>
    <a href="/recover" class="hint"><?= esc(t('login.forgot')) ?></a>
  </div>
  <button class="btn btn-primary btn-block" type="submit"><?= esc(t('login.submit')) ?></button>
</form>
<?php endif; ?>

<?php if ($mMagic): ?>
<?php /* Поле и кнопка в одну строку: способ нужный, но не основной. */ ?>
<form method="post" action="/login/link" class="auth-alt-panel<?= $mPassword ? ' mt-16' : '' ?>" data-alt-panel="magic"<?= $magicOpen ? '' : ' hidden' ?>>
  <?= csrf_field() ?><?= App\Core\Resume::field() ?>
  <div class="field mb-8">
    <label for="magic-email"><?= esc(t('login.magic_label')) ?></label>
    <div class="inline-field">
      <input class="input" type="email" id="magic-email" name="email"
             placeholder="you@example.ru" autocomplete="email"<?= $magicOpen && !$mPassword ? ' autofocus' : '' ?>>
      <?php if ($mPassword): ?>
      <button class="btn btn-secondary btn-square" type="submit" aria-label="<?= esc(t('login.magic_send')) ?>" title="<?= esc(t('login.magic_send')) ?>"><?= icon('arrow-right', 18) ?></button>
      <?php else: ?>
      <button class="btn btn-primary" type="submit"><?= esc(t('login.submit')) ?></button>
      <?php endif; ?>
    </div>
  </div>
  <p class="hint mb-0"><?= esc(t('Ссылка живёт 15 минут и открывается один раз. Пароль не нужен.')) ?></p>
</form>
<?php endif; ?>

<?php if ($ownIcons !== '' || ($social !== [] && !$socialFirst)): ?>
<?php if ($mainForm): ?><div class="auth-divider"><?= esc(t('login.or')) ?></div><?php endif; ?>
<div class="auth-alt" role="group" aria-label="<?= esc(t('Другие способы входа')) ?>"><?= $ownIcons ?><?= $socialFirst ? '' : $socialIcons ?></div>
<?php endif; ?>

<?php if ($mPasskey): ?>
<div id="passkey-status" class="hint mt-8 text-center" aria-live="polite"></div>
<script src="<?= esc(asset('assets/js/passkey.js')) ?>" defer></script>
<?php endif; ?>

<?php if ($mQr): ?>
<?php /* v5.13: код по нажатию — он живёт две минуты, и рисовать его каждому,
         кто открыл форму ради пароля, значит выпускать токены впустую. */ ?>
<div class="qr-login mt-16" data-qr-panel hidden>
  <div class="qr-box qr-login-box" data-qr-code></div>
  <p class="hint mt-8 text-center" data-qr-status><?= esc(t('Отсканируйте код телефоном, на котором вы уже вошли: камерой или «Сканировать QR» в профиле.')) ?></p>
</div>
<script src="<?= esc(asset('assets/js/qrcode.js')) ?>" defer></script>
<script src="<?= esc(asset('assets/js/qr-login.js')) ?>" defer></script>
<?php endif; ?>

<?php if (App\Core\Framed::isPartitioned()): ?>
<?php /* v5.49: во фрейме на чужом сайте своя cookie, и вошедшего в SSO форма
         снова просит пароль. Вся вкладка его вход видит — там он пройдёт сразу. */ ?>
<p class="hint mt-16 mb-0 text-center"><?= esc(t('Уже вошли в :app?', ['app' => App\Core\Setting::appName()])) ?>
  <a href="/login" data-frame-tab><?= esc(t('Продолжить без пароля')) ?></a></p>
<?php endif; ?>
