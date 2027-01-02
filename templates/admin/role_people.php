<?php /**
 * Кто с ролями (v5.56): одна строка — одна выдача.
 *
 * Название роли — из девяти общих, собственное слово портала — строкой под ним:
 * «boss» и «client_admin» делают одно и то же, и в списке это должно быть видно.
 */
$jobOptions = ['' => t('— любая')];
foreach ($jobs as $key => $title) $jobOptions[$key] = t($title);
$placeOptions = ['' => t('— где угодно')] + $places;
?>
<div class="page-head">
  <h1><?= esc(t('Кто с ролями')) ?> <span class="muted fw-400"><?= (int)$total ?></span></h1>
  <a class="btn btn-secondary" href="/admin/roles"><?= esc(t('Лестница ролей')) ?></a>
</div>
<p class="muted mb-16 page-lede"><?= esc(t('Все, кто может больше обычного участника. Роль меняют в карточке человека.')) ?></p>

<form method="get" action="/admin/roles/people" class="filter-bar">
  <?= field_select('job', t('Роль'), $jobOptions, $job) ?>
  <?= field_select('place', t('Где действует'), $placeOptions, $place) ?>
  <noscript><?= field_submit(t('Фильтровать')) ?></noscript>
</form>

<div class="table-wrap">
<table class="table table-cards" data-role-people>
  <thead><tr><th><?= esc(t('Человек')) ?></th><th><?= esc(t('Роль')) ?></th><th><?= esc(t('Где действует')) ?></th><th><?= esc(t('Кто выдал')) ?></th><th><?= esc(t('Последний вход')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($grants as $g):
    $title = t($jobs[$g['job']]);
    $own = (string)$g['name'] !== '' ? t((string)$g['name']) : '';
    $by = $g['granted_by'] !== null && $g['by_email'] . $g['by_login'] !== ''
        ? user_name(['email' => $g['by_email'], 'login' => $g['by_login'], 'first_name' => $g['by_first_name'],
            'last_name' => $g['by_last_name'], 'display_name' => $g['by_display_name']]) : ''; ?>
    <tr>
      <td class="cell-primary">
        <a class="cell-main" href="/admin/users/<?= (int)$g['user_id'] ?>/roles"><?= esc(user_name($g)) ?></a>
        <?php if ($g['status'] !== 'active'): ?><span class="badge badge-warn"><?= esc($g['status'] === 'blocked' ? t('заблокирован') : t('ждёт почту')) ?></span><?php endif; ?>
        <div class="hint"><?= esc(user_sub($g)) ?></div>
      </td>
      <td data-label="<?= esc(t('Роль')) ?>">
        <?= esc($title) ?><?php if ($own !== '' && $own !== $title): ?><div class="hint"><?= esc($own) ?></div><?php endif; ?></td>
      <td data-label="<?= esc(t('Где действует')) ?>"><?php if ($g['place_href'] !== null): ?><a href="<?= esc($g['place_href']) ?>"><?= esc($g['place_name']) ?></a><?php elseif ($g['gone']): ?><span class="badge badge-warn"><?= esc($g['place_name']) ?></span><?php else: ?><span class="hint"><?= esc($g['place_name']) ?></span><?php endif; ?></td>
      <td data-label="<?= esc(t('Кто выдал')) ?>" class="hint"><?= esc($by !== '' ? $by : '—') ?><?php if ($g['granted_at']): ?> · <?= esc(fmt_dt($g['granted_at'], 'd.m.Y')) ?><?php endif; ?></td>
      <td data-label="<?= esc(t('Последний вход')) ?>" class="hint nowrap"><?= esc(fmt_ago($g['last_login_at'])) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if ($grants === []): ?>
    <tr><td colspan="5"><?= empty_state('search', t('Никого не нашлось — ослабьте фильтры.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>
