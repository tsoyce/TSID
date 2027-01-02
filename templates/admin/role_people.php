<?php /**
 * Кто с ролями (v5.56): у кого прав больше, чем у обычного участника.
 *
 * v5.56.2: одна строка — один человек. Строка на каждую выдачу давала владельцу
 * двенадцать строк подряд, и остальные терялись под ними. Роли человека — от
 * старшей, при каждой — места; кто и когда выдал — в подсказке у места и в
 * карточке человека. Название роли — из девяти общих, собственное слово
 * портала — рядом, когда оно говорит другое.
 */
$jobOptions = ['' => t('— любая')];
foreach ($jobs as $key => $title) $jobOptions[$key] = t($title);
$placeOptions = ['' => t('— где угодно')] + $places;
$people = [];
foreach ($grants as $g) {
    $uid = (int)$g['user_id'];
    $people[$uid] ??= ['who' => $g, 'jobs' => []];
    $people[$uid]['jobs'][$g['job']][] = $g;
}
$given = static function (array $g): string {
    $by = $g['granted_by'] !== null && $g['by_email'] . $g['by_login'] !== ''
        ? user_name(['email' => $g['by_email'], 'login' => $g['by_login'], 'first_name' => $g['by_first_name'],
            'last_name' => $g['by_last_name'], 'display_name' => $g['by_display_name']]) : '';
    $when = $g['granted_at'] ? fmt_dt($g['granted_at'], 'd.m.Y') : '';
    return $by !== '' && $when !== '' ? t('выдал :who · :when', ['who' => $by, 'when' => $when])
        : ($when !== '' ? t('выдана :when', ['when' => $when]) : '');
};
?>
<div class="page-head">
  <h1><?= esc(t('Кто с ролями')) ?> <span class="muted fw-400"><?= count($people) ?></span></h1>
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
  <thead><tr><th><?= esc(t('Человек')) ?></th><th><?= esc(t('Роли и где действуют')) ?></th><th><?= esc(t('Последний вход')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($people as $uid => $p): $w = $p['who']; ?>
    <tr>
      <td class="cell-primary">
        <a class="cell-main" href="/admin/users/<?= (int)$uid ?>/roles"><?= esc(user_name($w)) ?></a>
        <?php if ($w['status'] !== 'active'): ?><span class="badge badge-warn"><?= esc($w['status'] === 'blocked' ? t('заблокирован') : t('ждёт почту')) ?></span><?php endif; ?>
        <div class="hint"><?= esc(user_sub($w)) ?></div>
      </td>
      <td>
        <?php foreach ($p['jobs'] as $key => $list): $title = t($jobs[$key]); ?>
        <div class="role-line"><span class="role-name"><?= esc($title) ?></span>
          <span class="role-places"><?php foreach ($list as $i => $g):
            $own = (string)$g['name'] !== '' ? t((string)$g['name']) : '';
            /* Своё слово роли — только у портала: «Администратор портала» рядом с названием портала говорило бы то же самое. */
            $note = $own !== '' && $g['client_id'] !== null && $own !== $title ? ' (' . $own . ')' : ''; ?><?= $i > 0 ? ', ' : '' ?><span title="<?= esc($given($g)) ?>"><?php
            if ($g['place_href'] !== null): ?><a href="<?= esc($g['place_href']) ?>"><?= esc($g['place_name']) ?></a><?php
            elseif ($g['gone']): ?><span class="badge badge-warn"><?= esc($g['place_name']) ?></span><?php
            else: ?><?= esc($g['place_name']) ?><?php endif; ?><?= esc($note) ?></span><?php endforeach; ?></span></div>
        <?php endforeach; ?>
      </td>
      <td data-label="<?= esc(t('Последний вход')) ?>" class="hint nowrap"><?= esc($w['last_login_at'] ? fmt_ago($w['last_login_at']) : t('ни разу')) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if ($people === []): ?>
    <tr><td colspan="3"><?= empty_state('search', t('Никого не нашлось — ослабьте фильтры.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>
