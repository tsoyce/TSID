<?php /**
 * Журнал организации: её события ПЛЮС события её сервисов.
 *
 * Именно «плюс»: у события организации портал не указан, и фильтр по порталам
 * срезал бы самое главное — переименования, состав, выдачи ролей.
 *
 * v5.41: событие словами (event_label), детали — «ключ: значение» вместо
 * сырого JSON, а подряд идущие одинаковые события — одной строкой «×N»:
 * тридцать «Изменены реквизиты» на телефоне давали страницу в 8000px.
 * Слаг организации из деталей убран — мы и так на её странице.
 */
$runs = [];
foreach ($rows as $r) {
    $k = $r['event'] . '|' . ($r['actor_email'] ?? '') . '|' . ($r['client_name'] ?? '') . '|' . ($r['on_email'] ?? '');
    if ($runs !== [] && $runs[array_key_last($runs)]['k'] === $k) {
        $runs[array_key_last($runs)]['n']++;
        continue;
    }
    $runs[] = ['k' => $k, 'r' => $r, 'n' => 1];
}
$details = static function (?string $json): string {
    $meta = json_decode((string)$json, true);
    if (is_array($meta)) {
        unset($meta['org']);
        return $meta === [] ? '' : App\Core\Audit::metaText(json_encode($meta, JSON_UNESCAPED_UNICODE));
    }
    return App\Core\Audit::metaText($json);
};
?>
<?php if ($rows === []): ?>
  <?= empty_state('log', $projectCount === 0
      ? t('Событий нет. У организации ещё нет сервисов, а её собственные действия сюда попадут сразу.')
      : t('Событий пока нет.')) ?>
<?php else: ?>
<div class="bento-card">
  <div class="bc-title"><?= esc(t('События')) ?></div>
  <div class="table-wrap">
  <table class="table table-cards table-log">
    <thead><tr>
      <th><?= esc(t('Событие')) ?></th><th><?= esc(t('Когда')) ?></th>
      <th><?= esc(t('Кто')) ?></th><th><?= esc(t('Сервис')) ?></th><th><?= esc(t('Детали')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($runs as $run): $r = $run['r']; $d = $details($r['meta'] ?? null); ?>
    <tr>
      <td class="cell-primary"><?= event_label((string)$r['event']) ?><?php if ($run['n'] > 1): ?> <span class="badge badge-muted">×<?= (int)$run['n'] ?></span><?php endif; ?>
        <?php if (!empty($r['on_email'])): ?><div class="hint"><?= esc($r['on_email']) ?></div><?php endif; ?></td>
      <td data-label="<?= esc(t('Когда')) ?>" class="hint nowrap cell-status"><?= esc(fmt_dt($r['created_at'], 'd.m.Y H:i')) ?></td>
      <td data-label="<?= esc(t('Кто')) ?>" class="hint"><?= esc($r['actor_email'] ?? t('система')) ?></td>
      <td data-label="<?= esc(t('Сервис')) ?>" class="hint"><?= esc((string)($r['client_name'] ?? '')) ?></td>
      <td data-label="<?= esc(t('Детали')) ?>" class="hint cell-clip" title="<?= esc($d) ?>"><?= esc($d) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<p class="hint mt-8"><?= esc(t('Последние 200 событий.')) ?>
  <?php if (App\Core\Auth::isAdmin()): ?><a href="/admin/logs"><?= esc(t('Весь журнал с фильтрами')) ?></a><?php endif; ?></p>
</div>
<?php endif; ?>
