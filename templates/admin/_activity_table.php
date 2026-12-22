<?php /**
 * Таблица журнала активности (v4.72) — одна на вкладку «Запросы», страницу
 * адреса и раздел «Активность» человека.
 * $rows, $showUser, $showIp.
 *
 * Действие — словами, адрес — мелко под ним: по словам читают, по адресу
 * сверяют. Отказы (4xx) и сбои (5xx) видны цветом ответа: ради них журнал
 * чаще всего и открывают — куда стучались без прав.
 *
 * v5.47: на телефоне запись — две строки: действие со временем и «кто» с
 * ответом. Адрес, IP и устройство — по нажатию, в той же панели, что у аудита.
 * Сотня записей занимала 21 000 px, тридцать экранов прокрутки. Одинаковые
 * подряд — одной строкой «×N», как в аудите.
 */
use App\Core\ActivityLog;
$runs = [];
foreach ($rows as $r) {
    $k = implode('|', [$r['method'], $r['path'], $r['query_keys'], $r['status'], $r['user_id'], ip_str($r['ip']), $r['user_agent']]);
    if ($runs !== [] && $runs[array_key_last($runs)]['k'] === $k) {
        $runs[array_key_last($runs)]['n']++;
        continue;
    }
    $runs[] = ['k' => $k, 'r' => $r, 'n' => 1];
}
?>
<?php if ($rows === []): ?>
  <p class="hint mb-0"><?= esc(t('Записей нет. Журнал пишется с версии 4.72 и хранится по сроку из «Политик входа».')) ?></p>
<?php else: ?>
<div class="table-wrap borderless">
  <table class="table table-cards table-log table-acts">
    <thead><tr>
      <th><?= esc(t('Когда')) ?></th><th><?= esc(t('Действие')) ?></th><th><?= esc(t('Ответ')) ?></th>
      <?php if ($showUser): ?><th><?= esc(t('Кто')) ?></th><?php endif; ?>
      <?php if ($showIp): ?><th>IP</th><?php endif; ?>
      <th><?= esc(t('Устройство')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($runs as $run): $r = $run['r'];
      $st = (int)$r['status'];
      $cls = $st >= 500 ? 'badge-danger' : ($st >= 400 ? 'badge-warn' : 'badge-muted');
      $label = ActivityLog::label((string)$r['method'], (string)$r['path']);
      $url = $r['method'] . ' ' . $r['path'] . ($r['query_keys'] ? '?' . $r['query_keys'] : '');
      $who = $r['user_id'] ? (string)($r['user_email'] ?? ('#' . $r['user_id'])) : t('не вошёл');
      $details = [
        t('Когда') => fmt_dt((string)$r['created_at'], 'd.m.Y H:i:s') . ($run['n'] > 1 ? ' · ×' . $run['n'] : ''),
        t('Адрес') => $url,
        t('Ответ') => (string)$st,
      ] + ($showUser ? [t('Кто') => $who] : []) + [
        'IP' => ip_str($r['ip']),
        t('Устройство') => device_text(device_label((string)($r['user_agent'] ?? ''))),
        'User-Agent' => (string)($r['user_agent'] ?? ''),
      ]; ?>
      <tr class="row-clickable" data-drawer="<?= esc($label) ?>" data-fields="<?= esc(json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
        <td data-label="<?= esc(t('Когда')) ?>" class="hint nowrap cell-status"><?= esc(fmt_dt((string)$r['created_at'], 'd.m H:i:s')) ?></td>
        <td data-label="<?= esc(t('Действие')) ?>" class="cell-primary"><?= esc($label) ?><?php if ($run['n'] > 1): ?> <span class="badge badge-muted">×<?= (int)$run['n'] ?></span><?php endif; ?>
          <div class="hint mono act-url"><?= esc($url) ?></div></td>
        <td data-label="<?= esc(t('Ответ')) ?>" class="act-code"><span class="badge <?= $cls ?> mono"><?= $st ?></span></td>
        <?php if ($showUser): ?>
        <td data-label="<?= esc(t('Кто')) ?>" class="hint act-who"><?php if ($r['user_id']): ?>
          <a href="/admin/users/<?= (int)$r['user_id'] ?>/activity"><?= esc($who) ?></a>
          <?php else: ?><?= esc($who) ?><?php endif; ?></td>
        <?php endif; ?>
        <?php if ($showIp): ?><td data-label="IP" class="hint act-ip<?= $showUser ? '' : ' act-who' ?>"><?= ip_link($r['ip']) ?></td><?php endif; ?>
        <td data-label="<?= esc(t('Устройство')) ?>" class="hint act-dev"><?= esc(device_text(device_label((string)($r['user_agent'] ?? '')))) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
