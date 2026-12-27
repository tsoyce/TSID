<?php /** Раздел настроек «Помощь» (v5.52): чат поддержки на экранах входа и в кабинете (v5.53). */
use App\Core\Setting;
$signed = (string)Setting::get('support.secret', '') !== '';
?>
  <form method="post" action="/admin/settings/save">
    <?= csrf_field() ?><input type="hidden" name="section" value="support">
    <div class="bento">
      <div class="bento-card col-7">
        <div class="bc-title"><?= esc(t('Чат поддержки')) ?></div>
        <?= field_textarea('chat', t('Код или адрес чата'), (string)Setting::get('support.chat', ''), [
              'rows' => 3, 'mono' => true, 'placeholder' => 'https://chat.example.com/c/…',
              'hint' => t('Пусто — чата нет. В настройках чата разрешите адрес :host.', ['host' => \App\Core\Csp::origin(base_url()) ?? ''])]) ?>
        <?= field_toggle('cabinet', t('Показывать и в кабинете'), Setting::get('support.cabinet', '1') === '1') ?>
      </div>
      <div class="bento-card col-5">
        <div class="bc-title"><?= esc(t('Кто пишет')) ?></div>
        <?= field_password('secret', t('Секрет чата'), ['required' => false, 'new' => false,
              'hint' => t('С ним отвечающий видит имя, почту и фото вошедшего. Секрет — в настройках чата, на последнем шаге.')]) ?>
        <?php if ($signed): ?>
        <p class="hint mb-0"><?= icon('check-circle', 15) ?> <?= esc(t('Секрет сохранён. Пустое поле его не меняет.')) ?></p>
        <?php endif; ?>
      </div>
    </div>
    <?= form_actions() ?>
  </form>
