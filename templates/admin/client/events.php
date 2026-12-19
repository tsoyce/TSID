<?php /**
 * Доставка событий порталу.
 *
 * v5.40: без адреса приёмника — одно предупреждение со ссылкой на поле, а не
 * мёртвая кнопка «Тестовое событие» сверху и второе предупреждение снизу.
 * Статусы словами (стояли голые sent/failed), на телефоне — карточками:
 * ошибка и «Повторить» обрезались за краем.
 */ ?>
<?php if (empty($c['backchannel_uri'])): ?>
  <div class="mb-16"><?= callout(esc(t('Адрес приёмника событий не задан — выход и блокировки до портала не дойдут.'))
      . ' <a href="/admin/clients/' . (int)$c['id'] . '/req#f-backchannel_uri">' . esc(t('Указать')) . '</a>', 'warning', true) ?></div>
<?php elseif ($isGlobalAdmin): ?>
  <?php /* Чеклист приёмки просит портал убедиться, что «выйти везде» гасит
           его сессию, а блокировка выкидывает человека. Проверить это было
           нечем: событие приходит от нас, а подделать его нельзя — подпись.
           Кнопка шлёт настоящее подписанное событие безобидного типа. */ ?>
  <div class="row mb-16">
    <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action">
      <?= csrf_field() ?><input type="hidden" name="action" value="test_event">
      <button class="btn btn-secondary" type="submit">
        <?= icon('activity', 16) ?> <?= esc(t('Отправить тестовое событие')) ?>
      </button>
    </form>
    <span class="hint"><?= esc(t('Настоящее подписанное событие типа «test». Портал обязан ответить 200 и ничего не делать.')) ?></span>
  </div>
<?php endif; ?>

<div class="bento-card">
  <div class="bc-title"><?= esc(t('Доставка событий')) ?></div>
  <?php if ($events === []): ?>
    <?= empty_state('activity', t('Событий ещё не было'), '', 'pad-16') ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table-cards">
      <thead><tr><th><?= esc(t('Событие')) ?></th><th><?= esc(t('Статус')) ?></th><th><?= esc(t('Попыток')) ?></th><th><?= esc(t('Создано')) ?></th><th><?= esc(t('Ошибка')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($events as $e): ?>
      <tr>
        <td class="cell-primary"><span class="badge badge-muted mono"><?= esc($e['event']) ?></span></td>
        <td data-label="<?= esc(t('Статус')) ?>"><?= event_status_badge((string)$e['status']) ?></td>
        <td data-label="<?= esc(t('Попыток')) ?>" class="hint"><?= (int)$e['attempts'] ?></td>
        <td data-label="<?= esc(t('Создано')) ?>" class="hint nowrap"><?= esc(fmt_dt($e['created_at'], 'd.m H:i')) ?></td>
        <td data-label="<?= esc(t('Ошибка')) ?>" class="hint cell-clip" title="<?= esc((string)($e['last_error'] ?? '')) ?>"><?= esc((string)($e['last_error'] ?? '')) ?></td>
        <td class="text-right"><?php if ($e['status'] !== 'sent' && !empty($c['backchannel_uri'])): ?>
          <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action"><?= csrf_field() ?>
            <input type="hidden" name="action" value="retry_event"><input type="hidden" name="event_id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-s btn-secondary" type="submit"><?= icon('refresh', 16) ?> <?= esc(t('Повторить')) ?></button></form>
        <?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
