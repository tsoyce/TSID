<?php /**
 * Сканер QR-кода в кабинете (v5.14). $error — прочитали не код входа; $shown —
 * вход по QR включён.
 *
 * Нужен телефону, где вход стоит приложением (PWA): системная камера открывает
 * ссылку из кода в браузере, а там человек не вошёл. Камера и поле ниже ведут
 * в одну форму — проверяет сервер, скрипт только читает код.
 */ ?>
<?php /* v5.38: в один экран телефона. Было 938px на экране в 664: квадрат
         кадра во всю ширину, подпись «Держите код в рамке» под ним, поле с
         подписью и кнопка во всю ширину — и «Открыть код» уезжала под панель
         Safari. Кадр теперь занимает ровно оставшуюся высоту, подсказка лежит
         на нём, ссылка — одной строкой с кнопкой-стрелкой. */ ?>
<?= auth_head(t('Сканировать QR-код'), t('Код — на экране входа компьютера.'), true) ?>
<?php if (!$shown): ?>
<?= callout(t('Вход по QR-коду выключен.'), 'info') ?>
<div class="auth-footer"><a href="/profile"><?= esc(t('В профиль')) ?></a></div>
<?php else: ?>
<?php if ($error !== null): ?>
<div class="mb-12" data-qr-scan-error><?= callout($error, 'warning') ?></div>
<?php endif; ?>
<div class="qr-scan" data-qr-scan data-jsqr="<?= esc(asset('assets/js/jsqr.js')) ?>">
  <video class="qr-scan-video" data-qr-scan-video playsinline muted hidden></video>
  <button class="btn btn-secondary btn-block" type="button" data-qr-scan-start>
    <?= icon('qr', 17) ?> <?= esc(t('Включить камеру')) ?>
  </button>
  <p class="qr-scan-status" data-qr-scan-status role="status"></p>
</div>
<form class="qr-paste" method="get" action="/qr/scan" data-qr-scan-form>
  <input class="input" id="qr-code" name="code" autocomplete="off" inputmode="url" required
         placeholder="<?= esc(t('…или вставьте ссылку из-под кода')) ?>" aria-label="<?= esc(t('Ссылка из-под кода')) ?>">
  <button class="btn btn-primary btn-square" type="submit" aria-label="<?= esc(t('Открыть код')) ?>" title="<?= esc(t('Открыть код')) ?>"><?= icon('arrow-right', 18) ?></button>
</form>
<div class="auth-footer"><a href="/profile"><?= esc(t('В профиль')) ?></a></div>
<script src="<?= esc(asset('assets/js/qr-scan.js')) ?>" defer></script>
<?php endif; ?>
