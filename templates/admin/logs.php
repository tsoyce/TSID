<?php /** Аудит (§5.2): фильтры + CSV. */ ?>
<div class="page-head">
  <h1><?= esc(t('События')) ?></h1>
  <a data-download class="btn btn-secondary" href="/admin/logs/export.csv?<?= esc(http_build_query($_GET)) ?>"><?= esc(t('Экспорт CSV')) ?></a>
</div>

<?= logs_tabs('audit') ?>

<?= filters_begin() ?>
<form method="get" action="/admin/logs" class="filter-bar">
  <?php
  $clientOptions = ['' => t('— любой')];
  foreach ($clients as $c) $clientOptions[(int)$c['id']] = $c['name'];
  ?>
  <?php $eventOptions = ['' => t('— любые')];
        foreach (App\Core\Audit::GROUPS as $prefix => $label) $eventOptions[$prefix] = t($label);
        /* Точное имя события из ссылки не теряем — оно остаётся выбранным. */
        $eventNow = (string)($_GET['event'] ?? '');
        if ($eventNow !== '' && !isset($eventOptions[$eventNow])) $eventOptions[$eventNow] = App\Core\Audit::title($eventNow); ?>
  <?= field_select('event', t('События'), $eventOptions, $eventNow) ?>
  <?= field_text('user', t('Пользователь'), $_GET['user'] ?? '', ['placeholder' => 'email']) ?>
  <?= field_select('client', t('Портал'), $clientOptions, (string)($_GET['client'] ?? '')) ?>
  <?= field_text('ip', 'IP', $_GET['ip'] ?? '', ['mono' => true, 'class' => 'field-narrow']) ?>
  <?= field_text('from', t('С даты'), $_GET['from'] ?? '', ['type' => 'date', 'class' => 'field-narrow']) ?>
  <?= field_text('to', t('По дату'), $_GET['to'] ?? '', ['type' => 'date', 'class' => 'field-narrow']) ?>
  <noscript><?= field_submit(t('Фильтровать')) ?></noscript>
</form>
<?= filters_end() ?>

<?php /* v5.32: на телефоне — карточками, как остальные списки.
         v5.44: как журнал организации (5.41) — подряд идущие одинаковые
         события одной строкой «×N», время в шапке карточки, «Над кем» — под
         событием и только если это не сам «Кто». На телефоне карточка была в
         пять строк, и восемь «Изменено оформление» подряд занимали экран
         прокрутки каждое; колонка «Над кем» у входов повторяла «Кто». */
$runs = [];
foreach ($rows as $r) {
    $k = $r['event'] . '|' . ($r['actor_email'] ?? '') . '|' . ($r['on_email'] ?? '') . '|'
       . ($r['client_name'] ?? '') . '|' . ip_str($r['ip']) . '|' . (string)($r['meta'] ?? '');
    if ($runs !== [] && $runs[array_key_last($runs)]['k'] === $k) {
        $runs[array_key_last($runs)]['n']++;
        $runs[array_key_last($runs)]['since'] = $r['created_at'];
        continue;
    }
    $runs[] = ['k' => $k, 'r' => $r, 'n' => 1, 'since' => $r['created_at']];
}
$tz = tz_gmt_label(App\Core\Auth::user()['timezone'] ?? 'UTC'); ?>
<?php if ($rows === []): ?>
  <?= empty_state('search', t('По этим фильтрам событий нет.')) ?>
<?php else: ?>
<div class="table-wrap">
<table class="table table-cards table-log">
  <thead><tr><th><?= esc(t('Событие')) ?></th><th><?= esc(t('Когда')) ?></th><th><?= esc(t('Кто')) ?></th><th><?= esc(t('Портал')) ?></th><th>IP</th><th><?= esc(t('Детали')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($runs as $run):
    $r = $run['r'];
    $on = (string)($r['on_email'] ?? '');
    $self = $on !== '' && $on === (string)($r['actor_email'] ?? '');
    $metaText = App\Core\Audit::metaText($r['meta'] ?? null);
    $details = [
      t('Когда') => fmt_dt($r['created_at'], 'd.m.Y H:i:s') . ' (' . $tz . ')'
          . ($run['n'] > 1 ? ' · ' . t(':n :times, с :when', ['n' => $run['n'], 'times' => plural($run['n'], 'раз', 'раза', 'раз'), 'when' => fmt_dt($run['since'], 'd.m.Y H:i:s')]) : ''),
      t('Событие') => App\Core\Audit::title($r['event']) . ' (' . $r['event'] . ')',
      t('Кто') => $r['actor_email'] ?? t('система'),
      t('Над кем') => $on,
      t('Портал') => $r['client_name'] ?? '',
      'IP' => ip_str($r['ip']),
      t('Устройство') => device_text(device_label((string)$r['user_agent'])),
      'User-Agent' => (string)$r['user_agent'],
      t('Детали') => $metaText,
    ]; ?>
  <tr class="row-clickable" data-drawer="<?= esc(t('Событие аудита #:id', ['id' => (int)$r['id']])) ?>"
      data-fields="<?= esc(json_encode($details, JSON_UNESCAPED_UNICODE)) ?>">
    <td class="cell-primary"><?= event_label($r['event'], true) ?><?php if ($run['n'] > 1): ?> <span class="badge badge-muted" title="<?= esc(t('с :when', ['when' => fmt_dt($run['since'], 'd.m.Y H:i:s')])) ?>">×<?= (int)$run['n'] ?></span><?php endif; ?>
      <?php if ($on !== '' && !$self): ?><div class="hint"><?= esc(t('над :who', ['who' => $on])) ?></div><?php endif; ?></td>
    <td data-label="<?= esc(t('Когда')) ?>" class="hint nowrap cell-status"><?= esc(fmt_dt($r['created_at'], 'd.m H:i:s')) ?></td>
    <td data-label="<?= esc(t('Кто')) ?>" class="hint"><?= esc($r['actor_email'] ?? t('система')) ?></td>
    <td data-label="<?= esc(t('Портал')) ?>" class="hint"><?= esc($r['client_name'] ?? '') ?></td>
    <td data-label="IP" class="hint mono"><?= ip_link($r['ip']) ?></td>
    <td data-label="<?= esc(t('Детали')) ?>" class="hint cell-clip" title="<?= esc($metaText) ?>"><?= esc($metaText) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php /* v5.44: сколько всего и где мы. Раньше были только номера страниц
         ±3 от текущей: ни общего числа, ни шага назад-вперёд, а на сотой
         странице до первой — семь нажатий. */ ?>
<?php if ($total > 0): ?>
<div class="row-between mt-16">
  <span class="hint"><?= esc(t('Событий: :n', ['n' => number_format($total, 0, ',', ' ')])) ?><?= $pages > 1 ? ' · ' . esc(t('стр. :p из :n', ['p' => $page, 'n' => $pages])) : '' ?></span>
  <?php if ($pages > 1): $qs = $_GET; ?>
  <div class="pagination">
    <?php if ($page > 1): $qs['page'] = $page - 1; ?><a href="/admin/logs?<?= esc(http_build_query($qs)) ?>" aria-label="<?= esc(t('Новее')) ?>"><?= icon('arrow-left', 14) ?></a><?php endif; ?>
    <?php if ($page > 4): $qs['page'] = 1; ?><a href="/admin/logs?<?= esc(http_build_query($qs)) ?>">1</a><?php endif; ?>
    <?php for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++): $qs['page'] = $p; ?>
      <?php if ($p === $page): ?><span class="current"><?= $p ?></span>
      <?php else: ?><a href="/admin/logs?<?= esc(http_build_query($qs)) ?>"><?= $p ?></a><?php endif; ?>
    <?php endfor; ?>
    <?php if ($page < $pages): $qs['page'] = $page + 1; ?><a href="/admin/logs?<?= esc(http_build_query($qs)) ?>" aria-label="<?= esc(t('Старше')) ?>"><?= icon('arrow-right', 14) ?></a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
