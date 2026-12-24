<?php /** Раздел настроек «Помощь» (v5.52): чат поддержки на экранах входа. */
use App\Core\Setting;
use App\Core\SupportChat;
?>
  <form method="post" action="/admin/settings/save">
    <?= csrf_field() ?><input type="hidden" name="section" value="support">
    <div class="bento">
      <div class="bento-card col-7">
        <div class="bc-title"><?= esc(t('Чат на экранах входа')) ?></div>
        <?= field_textarea('chat', t('Код рамки или адрес чата'), (string)Setting::get('support.chat', ''), [
              'rows' => 3, 'mono' => true, 'placeholder' => 'https://chat.example.com/c/…?frame=1',
              'hint' => t('Пусто — кнопки «Помощь» нет. В настройках чата разрешите адрес :host.', ['host' => \App\Core\Csp::origin(base_url()) ?? ''])]) ?>
        <?php if (SupportChat::url() !== ''): ?>
        <p class="hint mb-0"><?= icon('check-circle', 15) ?> <?= esc(t('«Помощь» стоит в подвале входа, регистрации и восстановления.')) ?></p>
        <?php endif; ?>
      </div>
    </div>
    <?= form_actions() ?>
  </form>
