<?php /**
 * Приглашения портала.
 *
 * v5.40: живые ссылки отдельно от прошлых. Истёкшие и отозванные стояли в
 * одном списке с живыми, а столбец действий уезжал за правый край карточки:
 * «Отозвать» был виден наполовину. Прошлые свёрнуты — они нужны редко.
 */
$active = array_values(array_filter($invites, [App\Models\Invite::class, 'isActive']));
$past = array_values(array_filter($invites, static fn(array $i): bool => !App\Models\Invite::isActive($i)));
$whom = static fn(array $i): string => ($i['email'] ? esc($i['email']) : esc(t('Любой по ссылке')))
    . ($i['note'] ? '<div class="hint">' . esc($i['note']) . '</div>' : '');
$role = static fn(array $i): string => $i['role_slug']
    ? '<span class="badge badge-ink" title="' . esc($i['role_slug']) . '">' . esc(($i['role_name'] ?? '') !== '' ? $i['role_name'] : $i['role_slug']) . '</span>'
    : '';
?>
  <?php if ($freshInvite): ?>
  <div class="bento-card mb-16 bordered-ink">
    <div class="bc-title"><?= esc(t('Ссылка создана — скопируйте её сейчас')) ?></div>
    <?= field_copy('fresh-invite', '', $freshInvite, [
          'hint' => t('Второй раз её не показать. Принять — один клик, даже если аккаунта ещё нет: после регистрации доступ выдастся сам.')]) ?>
  </div>
  <?php endif; ?>

  <div class="bento">
    <div class="bento-card col-4">
      <div class="bc-title"><?= esc(t('Новое приглашение')) ?></div>
      <?php if ($c['access_policy'] !== 'invite'): ?>
        <?php /* v5.40: политика словами, как в «Реквизитах», а не слагом «open». */ ?>
        <p class="hint mb-16"><?= icon('info', 15, 'icon-muted') ?>
        <?= esc(t('Портал пускает: «:policy». Ссылка сверх этого сразу даёт доступ и роль.', ['policy' => App\Models\Client::policyLabel((string)$c['access_policy'])])) ?></p>
      <?php endif; ?>
      <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action">
        <?= csrf_field() ?><input type="hidden" name="action" value="create_invite">
        <?php
        $roleOptions = ['' => t('— без роли')];
        foreach ($roles as $r) $roleOptions[(int)$r['id']] = (int)$r['access_level'] . ' · ' . $r['name'] . ' (' . $r['slug'] . ')';
        ?>
        <?php /* Без ролей выбирать нечего — список из одного «без роли» убран. */ ?>
        <?php if ($roles !== []): ?>
        <?= field_select('invite_role', t('Роль при принятии'), $roleOptions, '', [
              'note' => t('(необязательно)')]) ?>
        <?php endif; ?>
        <?= field_text('invite_email', t('Только для почты'), '', [
              'type' => 'email', 'placeholder' => 'ivan@example.com',
              'note' => t('(пусто — любой по ссылке)')]) ?>
        <div class="grid-2 is-keep">
          <?= field_text('invite_uses', t('Использований'), '1', [
                'type' => 'number', 'low' => 1, 'high' => 1000]) ?>
          <?= field_text('invite_days', t('Срок, дней'), '7', [
                'type' => 'number', 'low' => 1, 'high' => 365]) ?>
        </div>
        <?php /* v5.40: сервер хранит сто знаков — поле больше не принимает двести. */ ?>
        <?= field_text('invite_note', t('Заметка'), '', [
              'max' => 100, 'placeholder' => t('Доступ для отдела продаж'),
              'note' => t('(увидит приглашённый)')]) ?>
        <button class="btn btn-primary btn-block" type="submit">
          <?= icon('plus', 16) ?> <?= esc(t('Создать ссылку')) ?>
        </button>
      </form>
    </div>

    <div class="bento-card col-8">
      <div class="bc-title"><?= esc(t('Действуют')) ?><?= $active !== [] ? ' (' . count($active) . ')' : '' ?></div>
      <?php if ($active === []): ?>
        <?= empty_state('mail', t('Живых приглашений нет.'), '', 'pad-16') ?>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table table-cards">
          <thead><tr><th><?= esc(t('Кому')) ?></th><th><?= esc(t('Роль')) ?></th><th><?= esc(t('Использовано')) ?></th><th><?= esc(t('До')) ?></th><th></th></tr></thead>
          <tbody>
          <?php foreach ($active as $i): ?>
            <tr>
              <td class="cell-primary"><?= $whom($i) ?></td>
              <td data-label="<?= esc(t('Роль')) ?>"><?= $role($i) ?></td>
              <td data-label="<?= esc(t('Использовано')) ?>" class="nowrap"><?= (int)$i['used'] ?> / <?= (int)$i['max_uses'] ?></td>
              <td data-label="<?= esc(t('До')) ?>" class="hint nowrap"><?= esc(fmt_dt($i['expires_at'], 'd.m.Y H:i')) ?></td>
              <td class="text-right">
                <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action"
                      data-confirm="<?= esc(t('Отозвать приглашение? Ссылка перестанет работать.')) ?>">
                  <?= csrf_field() ?><input type="hidden" name="action" value="revoke_invite">
                  <input type="hidden" name="invite_id" value="<?= (int)$i['id'] ?>">
                  <button class="btn btn-s btn-danger-ghost" type="submit"><?= esc(t('Отозвать')) ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <?php if ($past !== []): ?>
      <details class="mt-16">
        <summary class="hint pointer"><?= esc(t('Прошлые: :n', ['n' => count($past)])) ?></summary>
        <div class="table-wrap mt-8">
          <table class="table table-cards">
            <thead><tr><th><?= esc(t('Кому')) ?></th><th><?= esc(t('Роль')) ?></th><th><?= esc(t('Использовано')) ?></th><th><?= esc(t('Статус')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($past as $i): [$cls, $label] = App\Models\Invite::status($i); ?>
              <tr>
                <td class="cell-primary"><?= $whom($i) ?></td>
                <td data-label="<?= esc(t('Роль')) ?>"><?= $role($i) ?></td>
                <td data-label="<?= esc(t('Использовано')) ?>" class="nowrap"><?= (int)$i['used'] ?> / <?= (int)$i['max_uses'] ?></td>
                <td data-label="<?= esc(t('Статус')) ?>"><span class="badge <?= $cls ?>"><?= esc(t($label)) ?></span></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
      <?php endif; ?>
    </div>
  </div>
