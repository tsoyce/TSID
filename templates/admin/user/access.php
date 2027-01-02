<?php /**
 * Сервисы человека: куда допущен и что с этим делать.
 *
 * v5.42: те же действия и вопросы, что в людях портала (одно отношение — один
 * механизм): «Отклонить» заявку закрывает доступ, а не стирает запись;
 * «Отозвать» спрашивает подтверждение; после действия возвращаемся сюда, а не
 * в «Профиль». На телефоне — карточками: «Последний» и кнопка уезжали за край.
 * В «Выдать доступ» — только порталы, куда доступа ещё нет.
 */
$back = '/admin/users/' . (int)$u['id'] . '/access'; ?>
<div class="bento-card">
  <div class="bc-title"><?= esc(t('Доступ к сервисам')) ?></div>
  <?php if ($access === []): ?>
    <?= empty_state('portal', t('Доступа к сервисам нет.'), '', 'pad-16') ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table-cards table-people">
      <thead><tr><th><?= esc(t('Портал')) ?></th><th><?= esc(t('Статус')) ?></th><th><?= esc(t('Первый вход')) ?></th><th><?= esc(t('Последний вход')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($access as $a): ?>
      <tr>
        <td class="cell-primary"><a href="/admin/clients/<?= (int)$a['client_id'] ?>/people"><?= esc($a['name']) ?></a></td>
        <td data-label="<?= esc(t('Статус')) ?>" class="cell-status"><?= access_badge((string)$a['status']) ?></td>
        <td data-label="<?= esc(t('Первый вход')) ?>" class="hint"><?= esc($a['first_login_at'] ? fmt_dt($a['first_login_at'], 'd.m.Y') : '') ?></td>
        <td data-label="<?= esc(t('Последний вход')) ?>" class="hint"><?= esc($a['last_login_at'] ? fmt_ago($a['last_login_at']) : t('ни разу')) ?></td>
        <td class="text-right">
          <div class="row gap-4">
          <?php if ($a['status'] === 'pending'): ?>
          <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/access"><?= csrf_field() ?>
            <input type="hidden" name="client_id" value="<?= (int)$a['client_id'] ?>"><input type="hidden" name="access" value="approve">
            <input type="hidden" name="back" value="<?= esc($back) ?>">
            <button class="btn btn-s btn-primary" type="submit"><?= icon('check', 16) ?> <?= esc(t('Одобрить')) ?></button></form>
          <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/access"><?= csrf_field() ?>
            <input type="hidden" name="client_id" value="<?= (int)$a['client_id'] ?>"><input type="hidden" name="access" value="revoke">
            <input type="hidden" name="back" value="<?= esc($back) ?>">
            <button class="btn btn-s btn-danger-ghost" type="submit"><?= esc(t('Отклонить')) ?></button></form>
          <?php elseif ($a['status'] === 'active'): ?>
          <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/access"
                data-confirm="<?= esc(t('Закрыть доступ к сервису? В сервисе учётная запись уйдёт в архив: войти нельзя, данные целы. Откроете доступ снова — вернётся.')) ?>"><?= csrf_field() ?>
            <input type="hidden" name="client_id" value="<?= (int)$a['client_id'] ?>"><input type="hidden" name="access" value="revoke">
            <input type="hidden" name="back" value="<?= esc($back) ?>">
            <button class="btn btn-s btn-danger-ghost" type="submit"><?= esc(t('Отозвать')) ?></button></form>
          <?php else: ?>
          <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/access"><?= csrf_field() ?>
            <input type="hidden" name="client_id" value="<?= (int)$a['client_id'] ?>"><input type="hidden" name="access" value="grant">
            <input type="hidden" name="back" value="<?= esc($back) ?>">
            <button class="btn btn-s btn-secondary" type="submit"><?= esc(t('Вернуть доступ')) ?></button></form>
          <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($clients !== []): ?>
  <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/access" class="grant-row mt-16">
    <?= csrf_field() ?>
    <input type="hidden" name="access" value="grant">
    <input type="hidden" name="back" value="<?= esc($back) ?>">
    <select class="select" name="client_id" id="f-grant-client" required aria-label="<?= esc(t('Выдать доступ')) ?>">
      <option value="" selected><?= esc(t('— выберите портал')) ?></option>
      <?php foreach ($clients as $c): ?>
      <option value="<?= (int)$c['id'] ?>"><?= esc($c['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-primary" type="submit"><?= icon('plus', 16) ?> <?= esc(t('Выдать доступ')) ?></button>
  </form>
  <?php endif; ?>
</div>
