<?php /**
 * Вход по QR-коду, экран телефона (v5.13). $token, $request (payload кода или
 * null — устарел), $sameNetwork.
 *
 * Человек видит, ЧТО просит вход, до нажатия: подсунутый на чужом сайте код —
 * главный риск входа по QR, и подпись «браузер, адрес» — единственное, по чему
 * его можно узнать. Разные адреса телефона и компьютера — отдельное
 * предупреждение: дома и в офисе они обычно совпадают.
 */
$user = App\Core\Auth::user(); ?>
<?php if ($request === null): ?>
<?= auth_head(t('Код устарел'), t('Обновите QR-код на компьютере и отсканируйте снова.'), true) ?>
<div class="auth-footer"><a href="/profile"><?= esc(t('В профиль')) ?></a></div>
<?php else: ?>
<?= auth_head(t('Войти на компьютере?'), t('Вход в :app под именем :name.', [
    'app' => App\Core\Setting::appName(), 'name' => user_name($user)]), true) ?>
<dl class="kv-list mb-16" data-qr-request>
  <dt><?= esc(t('Устройство')) ?></dt><dd><?= esc(device_text((string)($request['device'] ?? ''))) ?></dd>
  <dt><?= esc(t('Адрес')) ?></dt><dd><?= esc((string)($request['ip'] ?? '')) ?></dd>
</dl>
<?php if (!$sameNetwork): ?>
<div class="callout callout-warning mb-16" data-qr-warn>
  <div class="flex-1"><?= esc(t('Компьютер в другой сети, не там, где телефон. Подтверждайте, только если код на экране перед вами и вы сами нажали «Войти по QR-коду».')) ?></div>
</div>
<?php endif; ?>
<form method="post" action="/qr/<?= esc($token) ?>" class="stack">
  <?= csrf_field() ?>
  <button class="btn btn-primary btn-block" name="decision" value="approve" type="submit"><?= esc(t('Да, войти')) ?></button>
  <button class="btn btn-secondary btn-block" name="decision" value="deny" type="submit"><?= esc(t('Это не я')) ?></button>
</form>
<?php endif; ?>
