<?php /**
 * Сканер QR-кода в кабинете (v5.14). $error — прочитали не код входа; $shown —
 * вход по QR включён.
 *
 * Нужен телефону, где вход стоит приложением (PWA): системная камера открывает
 * ссылку из кода в браузере, а там человек не вошёл. Камера и поле ниже ведут
 * в одну форму — проверяет сервер, скрипт только читает код.
 */ ?>
<?= auth_head(t('Сканировать QR-код'), t('Наведите камеру на QR-код с экрана входа на компьютере.'), true) ?>
<?php if (!$shown): ?>
<?= callout(t('Вход по QR-коду выключен.'), 'info') ?>
<div class="auth-footer"><a href="/profile"><?= esc(t('В профиль')) ?></a></div>
<?php else: ?>
<?php if ($error !== null): ?>
<div class="mb-16" data-qr-scan-error><?= callout($error, 'warning') ?></div>
<?php endif; ?>
<div class="qr-scan mb-16" data-qr-scan data-jsqr="<?= esc(asset('assets/js/jsqr.js')) ?>">
  <video class="qr-scan-video" data-qr-scan-video playsinline muted hidden></video>
  <button class="btn btn-secondary btn-block" type="button" data-qr-scan-start>
    <?= icon('phone', 17) ?> <?= esc(t('Включить камеру')) ?>
  </button>
  <p class="hint mt-8 text-center" data-qr-scan-status></p>
</div>
<form method="get" action="/qr/scan" data-qr-scan-form>
  <?= field_text('code', t('Или вставьте ссылку из-под кода'), '', [
        'id' => 'qr-code', 'autocomplete' => 'off', 'inputmode' => 'url']) ?>
  <button class="btn btn-primary btn-block" type="submit"><?= esc(t('Открыть код')) ?></button>
</form>
<div class="auth-footer"><a href="/profile"><?= esc(t('В профиль')) ?></a></div>
<script src="<?= esc(asset('assets/js/qr-scan.js')) ?>" defer></script>
<?php endif; ?>
