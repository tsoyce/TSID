<?php /**
 * Роли человека — с областью, в которой каждая действует.
 *
 * «Роль есть» само по себе ничего не говорит: одна и та же роль «Админ портала»
 * означает разное в зависимости от того, выдана она на систему, организацию или
 * один сервис (SCOPES §2). Раньше область не показывалась вовсе.
 *
 * v4.92: название впереди, слаг и уровень — строкой под ним (впереди стояло
 * машинное «client_admin», а уровень дублировал название отдельной колонкой);
 * область — ссылкой туда, где роль действует; выдача на удалённый сервис
 * названа прямо, а не «сервис #904». «Отозвать» снимает роль только в этой
 * строке: форма шлёт область.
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
$gone = 0;
?>
<div class="bento-card">
  <div class="bc-title"><?= esc(t('Что выдано')) ?></div>
  <?php if ($grants === []): ?>
    <?= empty_state('role', t('Ролей нет — только базовая «Участник».'), '', 'pad-16') ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table-cards">
      <thead><tr>
        <th><?= esc(t('Роль')) ?></th><th><?= esc(t('Где действует')) ?></th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($grants as $g): $s = $scopeOf($g); if ($s['gone']) $gone++; ?>
      <tr>
        <td class="cell-primary">
          <span class="cell-main"><?= esc(($g['name'] ?? '') !== '' ? $g['name'] : $g['slug']) ?></span>
          <div class="hint"><span class="mono"><?= esc($g['slug']) ?></span> · <?= esc(t('уровень :n', ['n' => (int)$g['access_level']])) ?></div>
        </td>
        <td data-label="<?= esc(t('Где действует')) ?>"><?php if ($s['href'] !== null): ?><a href="<?= esc($s['href']) ?>"><?= esc($s['label']) ?></a><?php elseif ($s['gone']): ?><span class="badge badge-warn"><?= esc($s['label']) ?></span><?php else: ?><span class="hint"><?= esc($s['label']) ?></span><?php endif; ?></td>
        <td class="text-right">
          <form method="post" action="/admin/users/<?= (int)$u['id'] ?>/roles"<?= $s['gone'] ? '' : ' data-confirm="' . esc(t('Отозвать роль «:role» (:where)?', ['role' => ($g['name'] ?? '') !== '' ? $g['name'] : $g['slug'], 'where' => $s['label']])) . '"' ?>>
            <?= csrf_field() ?><?= back_field() ?>
            <input type="hidden" name="action" value="revoke">
            <input type="hidden" name="role_id" value="<?= (int)$g['id'] ?>">
            <input type="hidden" name="scope_type" value="<?= esc((string)($g['scope_type'] ?? App\Core\Scope::SYSTEM)) ?>">
            <input type="hidden" name="scope_id" value="<?= (int)($g['scope_id'] ?? 0) ?>">
            <?php /* v5.42: отзыв — с вопросом, как в людях портала: строки стоят
                     плотно, и промах пальцем снимал не ту роль. */ ?>
            <button class="btn btn-danger-ghost btn-s" type="submit"><?= esc($s['gone'] ? t('Убрать') : t('Отозвать')) ?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($gone > 0): ?>
  <p class="hint mt-8"><?= esc(t('Выдача на удалённую область ничего не открывает — она осталась от сервиса или организации, которых больше нет. Её можно убрать.')) ?></p>
  <?php endif; ?>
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
