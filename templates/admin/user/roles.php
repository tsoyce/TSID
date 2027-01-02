<?php /**
 * Где человек и кем (v5.57): доступ к порталам и роли — одной таблицей.
 *
 * Было две страницы, «Сервисы» и «Роли», и на вопрос «кто он в этом портале»
 * ответа не давала ни одна: на первой видно, что вход открыт, на второй — что
 * роль выдана, а какое слово уйдёт порталу, не видно нигде. Теперь строка — это
 * место: вся система, организация или портал. В ней роли, вход и то, что
 * получит портал.
 *
 * Правила прежние: название роли впереди, слаг и уровень — строкой под ним
 * (v4.92); «Отозвать» снимает роль только в этой строке, форма шлёт область;
 * доступ закрывают с вопросом, «Отклонить» заявку закрывает, а не стирает
 * запись (v5.42); выдача на удалённый сервис названа прямо.
 */
$scopeOf = static function (array $g): array {
    $type = (string)($g['scope_type'] ?? 'system');
    $id = (int)($g['scope_id'] ?? 0);
    if ($type === App\Core\Scope::SYSTEM || $id === 0) return ['label' => t('вся система'), 'href' => null, 'gone' => false];
    if ($type === App\Core\Scope::ORG) {
        $o = App\Models\Org::find($id);
        return $o === null
            ? ['label' => t('удалённая организация #:id', ['id' => $id]), 'href' => null, 'gone' => true]
            : ['label' => t('организация :name', ['name' => $o['name']]), 'href' => '/admin/orgs/' . $id, 'gone' => false];
    }
    $c = App\Models\Client::find($id);
    return $c === null
        ? ['label' => t('удалённый сервис #:id', ['id' => $id]), 'href' => null, 'gone' => true]
        : ['label' => t('сервис :name', ['name' => $c['name']]), 'href' => '/admin/clients/' . $id, 'gone' => false];
};
$uid = (int)$u['id'];
$here = '/admin/users/' . $uid . '/roles';
$isOwner = $isGlobalAdmin && App\Core\Owner::id() === $uid;
/* Строки: вся система, организации, порталы с доступом, порталы без доступа, но
   с ролью. Ключ — место, поэтому две роли в одном портале — одна строка. */
$rows = [];
$rank = [App\Core\Scope::SYSTEM => 0, App\Core\Scope::ORG => 1, App\Core\Scope::CLIENT => 2];
foreach ($access as $a) {
    $rows['client:' . (int)$a['client_id']] = ['rank' => 2, 'where' => ['label' => (string)$a['name'],
        'href' => '/admin/clients/' . (int)$a['client_id'] . '/people', 'gone' => false], 'access' => $a, 'grants' => []];
}
$gone = 0;
foreach ($grants as $g) {
    $type = (string)($g['scope_type'] ?? App\Core\Scope::SYSTEM);
    $key = $type . ':' . (int)($g['scope_id'] ?? 0);
    if (!isset($rows[$key])) {
        $s = $scopeOf($g);
        if ($s['gone']) $gone++;
        $rows[$key] = ['rank' => $rank[$type] ?? 0, 'where' => $s, 'access' => null, 'grants' => []];
    }
    $rows[$key]['grants'][] = $g;
}
if ($isOwner && !isset($rows['system:0'])) {
    $rows['system:0'] = ['rank' => 0, 'where' => ['label' => t('вся система'), 'href' => null, 'gone' => false], 'access' => null, 'grants' => []];
}
uasort($rows, static fn(array $a, array $b): int
    => [$a['rank'], (int)$a['where']['gone']] <=> [$b['rank'], (int)$b['where']['gone']]);
?>
<div class="bento-card">
  <div class="bc-title"><?= esc(t('Где и кем')) ?></div>
  <?php if ($rows === []): ?>
    <?= empty_state('role', t('Ни в одном портале его нет, ролей тоже — только базовая «Участник».'), '', 'pad-16') ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table-cards table-people table-where">
      <thead><tr>
        <th><?= esc(t('Где')) ?></th><th><?= esc(t('Роли')) ?></th><th><?= esc(t('Доступ')) ?></th><th><?= esc(t('Последний вход')) ?></th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $key => $row): $w = $row['where']; $a = $row['access'];
        $cid = str_starts_with($key, 'client:') && !$w['gone'] ? (int)substr($key, 7) : 0; ?>
      <tr>
        <td class="cell-primary">
          <?php if ($w['gone']): ?><span class="badge badge-warn"><?= esc($w['label']) ?></span>
          <?php elseif ($w['href'] !== null): ?><a class="cell-main" href="<?= esc($w['href']) ?>"><?= esc($w['label']) ?></a>
          <?php else: ?><span class="cell-main"><?= esc($w['label']) ?></span><?php endif; ?>
          <?php /* Слово, которое портал получит при входе: роль может быть выдана
                   на всю систему или организацию, и в строке портала её не видно. */
          if ($cid > 0 && ($a['status'] ?? '') === 'active'):
            /* Без приставки портала, а «user» — только если старше ничего нет. */
            $words = array_map(static fn(string $x): string => (string)preg_replace('~^.*:~', '', $x), App\Models\User::rolesClaim($uid, $cid));
            $words = array_values(array_unique(array_diff($words, ['user']))) ?: ['user']; ?>
          <div class="hint"><?= esc(t('портал получает:')) ?> <span class="mono"><?= esc(implode(', ', $words)) ?></span></div>
          <?php endif; ?>
        </td>
        <td data-label="<?= esc(t('Роли')) ?>"><?php if ($isOwner && $key === 'system:0'): ?><div class="grant-line"><span><?= esc(t('Владелец')) ?></span></div><?php endif; ?><?php
          foreach ($row['grants'] as $g): $name = ($g['name'] ?? '') !== '' ? (string)$g['name'] : (string)$g['slug']; ?>
          <div class="grant-line">
            <div><span class="cell-main"><?= esc($name) ?></span>
              <div class="hint"><span class="mono"><?= esc($g['slug']) ?></span> · <?= esc(t('уровень :n', ['n' => (int)$g['access_level']])) ?></div></div>
            <form method="post" action="/admin/users/<?= $uid ?>/roles"<?= $w['gone'] ? '' : ' data-confirm="' . esc(t('Отозвать роль «:role» (:where)?', ['role' => $name, 'where' => $w['label']])) . '"' ?>>
              <?= csrf_field() ?><?= back_field() ?>
              <input type="hidden" name="action" value="revoke">
              <input type="hidden" name="role_id" value="<?= (int)$g['id'] ?>">
              <input type="hidden" name="scope_type" value="<?= esc((string)($g['scope_type'] ?? App\Core\Scope::SYSTEM)) ?>">
              <input type="hidden" name="scope_id" value="<?= (int)($g['scope_id'] ?? 0) ?>">
              <button class="btn btn-ghost btn-s" type="submit" title="<?= esc(t('Отозвать роль')) ?>"><?= esc($w['gone'] ? t('Убрать') : t('Снять')) ?></button>
            </form>
          </div>
        <?php endforeach; ?><?php if ($row['grants'] === [] && !($isOwner && $key === 'system:0')): ?><span class="hint"><?= esc(t('своей роли нет')) ?></span><?php endif; ?></td>
        <?php if ($a !== null): ?>
        <td data-label="<?= esc(t('Доступ')) ?>" class="cell-status"><?= access_badge((string)$a['status']) ?></td>
        <td data-label="<?= esc(t('Последний вход')) ?>" class="hint nowrap"<?= $a['first_login_at'] ? ' title="' . esc(t('первый вход :when', ['when' => fmt_dt($a['first_login_at'], 'd.m.Y')])) . '"' : '' ?>><?= esc($a['last_login_at'] ? fmt_ago($a['last_login_at']) : t('ни разу')) ?></td>
        <td class="text-right"><?php
          $acts = match ((string)$a['status']) {
              'pending' => [['approve', 'btn-primary', t('Одобрить'), ''], ['revoke', 'btn-danger-ghost', t('Отклонить'), '']],
              'active' => [['revoke', 'btn-danger-ghost', t('Закрыть доступ'), t('Закрыть доступ к сервису? В сервисе учётная запись уйдёт в архив: войти нельзя, данные целы. Откроете доступ снова — вернётся.')]],
              default => [['grant', 'btn-secondary', t('Вернуть доступ'), '']],
          }; ?>
          <div class="row gap-4"><?php foreach ($acts as [$act, $cls, $label, $ask]): ?>
            <form method="post" action="/admin/users/<?= $uid ?>/access"<?= $ask !== '' ? ' data-confirm="' . esc($ask) . '"' : '' ?>><?= csrf_field() ?>
              <input type="hidden" name="client_id" value="<?= (int)$a['client_id'] ?>"><input type="hidden" name="access" value="<?= $act ?>">
              <input type="hidden" name="back" value="<?= esc($here) ?>">
              <button class="btn btn-s <?= $cls ?>" type="submit"><?= esc($label) ?></button></form>
          <?php endforeach; ?></div>
        </td>
        <?php else: ?>
        <td class="cell-none"></td><td class="cell-none"></td><td class="cell-none"></td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($gone > 0): ?>
  <p class="hint mt-8"><?= esc(t('Выдача на удалённую область ничего не открывает — она осталась от сервиса или организации, которых больше нет. Её можно убрать.')) ?></p>
  <?php endif; ?>
  <?php endif; ?>

  <?php if ($clients !== []): ?>
  <form method="post" action="/admin/users/<?= $uid ?>/access" class="grant-row mt-16">
    <?= csrf_field() ?>
    <input type="hidden" name="access" value="grant">
    <input type="hidden" name="back" value="<?= esc($here) ?>">
    <select class="select" name="client_id" id="f-grant-client" required aria-label="<?= esc(t('Выдать доступ')) ?>">
      <option value="" selected><?= esc(t('— выберите портал')) ?></option>
      <?php foreach ($clients as $c): ?>
      <option value="<?= (int)$c['id'] ?>"><?= esc($c['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-secondary" type="submit"><?= icon('plus', 16) ?> <?= esc(t('Открыть доступ')) ?></button>
  </form>
  <?php endif; ?>
</div>

<?php if ($places !== []):
  /* v5.22: человек + ступень + где. Место — из тех, где выдающий распоряжается;
     роли — уместные там и ниже его ступени (Grant::places). Пункт роли знает,
     в каких местах он есть: второй список следует за первым (app.js). */
  $byRole = [];
  foreach ($places as $p) {
      foreach ($p['roles'] as $r) {
          $rid = (int)$r['id'];
          $byRole[$rid] ??= ['r' => $r, 'for' => []];
          $byRole[$rid]['for'][] = $p['key'];
      }
  }
  uasort($byRole, static fn(array $a, array $b): int
      => [(int)$b['r']['access_level'], (string)$a['r']['name']] <=> [(int)$a['r']['access_level'], (string)$b['r']['name']]);
  $groups = [];
  foreach ($places as $p) $groups[$p['group']][] = $p;
?>
<div class="bento-card mt-16">
  <div class="bc-title"><?= esc(t('Выдать роль')) ?></div>
  <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/roles" class="row grant-role">
    <?= csrf_field() ?><input type="hidden" name="action" value="assign">
    <div class="field">
      <label for="f-grant-where"><?= esc(t('Где')) ?></label>
      <select class="select" id="f-grant-where" name="where">
        <?php foreach ($groups as $g => $list): ?>
        <optgroup label="<?= esc($g) ?>">
          <?php foreach ($list as $p): ?>
          <option value="<?= esc($p['key']) ?>"><?= esc($p['label']) ?></option>
          <?php endforeach; ?>
        </optgroup>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="f-grant-role"><?= esc(t('Роль')) ?></label>
      <?php /* v5.42: без выбора по умолчанию — первой в списке стояла самая
               сильная роль, и одно нажатие «Выдать» выдавало её. */ ?>
      <select class="select" id="f-grant-role" name="role_id" data-depends="#f-grant-where" required>
        <option value="" selected><?= esc(t('— выберите роль')) ?></option>
        <?php foreach ($byRole as $rid => $x):
          $name = (string)(($x['r']['name'] ?? '') !== '' ? $x['r']['name'] : $x['r']['slug']);
          $step = App\Core\Ladder::title((int)$x['r']['access_level']); ?>
        <option value="<?= (int)$rid ?>" data-for="<?= esc(implode(' ', $x['for'])) ?>"><?= esc(mb_strtolower($name) === mb_strtolower($step) ? $name : $name . ' · ' . $step) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?= field_submit(t('Выдать')) ?>
  </form>
  <p class="hint mt-8"><?= esc(t('Роль на организацию действует во всех её порталах. В списке только роли ниже вашей ступени.')) ?></p>
</div>
<?php endif; ?>
