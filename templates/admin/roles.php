<?php /**
 * Роли (§5.2, §9.2): системные и роли сервисов; системные защищены.
 *
 * Группами, а не одной лентой. Раньше все роли шли подряд одной таблицей, и на
 * десяти сервисах со своими ролями это превращалось в несколько экранов, где
 * системные — те, которыми управляют, — тонули между чужими. Роли сервиса ему
 * же и принадлежат: пусть лежат в его группе, свёрнутой по умолчанию.
 */
/* v4.93: название впереди, машинное имя — строкой под ним, как в «Ролях»
   человека. Раньше первой колонкой шёл моноширинный слаг, а название — второй,
   и глаз искал «Админ портала» среди «client_admin». Число людей — ссылкой
   на список с этой ролью; «Права» убраны — название и есть ссылка. */
$row = static function (array $r): string {
    $n = (int)$r['users_count'];
    ob_start(); ?>
    <tr>
      <td class="cell-primary">
        <a class="cell-main" href="/admin/roles/<?= (int)$r['id'] ?>"><?= esc($r['name']) ?></a>
        <?php /* Отмечено исключение, а не норма (v4.70). «Системная» стояла на
                 каждой строке группы «Роли системы» — там все встроенные, и
                 метка не различала ничего. Различать стоит роль, заведённую
                 вручную: её можно удалить, и завёл её кто-то из людей. */ ?>
        <?php if (!$r['is_system'] && $r['client_id'] === null): ?><span class="badge badge-muted"><?= esc(t('своя')) ?></span><?php endif; ?>
        <div class="hint"><span class="mono"><?= esc(($r['client_slug'] ? $r['client_slug'] . ':' : '') . $r['slug']) ?></span><?= $r['description'] ? ' · ' . esc($r['description']) : '' ?></div>
      </td>
      <td data-label="<?= esc(t('Людей')) ?>" class="nowrap"><?php if ($n > 0): ?><a href="/admin/users?role=<?= (int)$r['id'] ?>"><?= esc(t(':n :people', ['n' => $n, 'people' => plural($n, 'человек', 'человека', 'человек')])) ?></a><?php else: ?><span class="hint"><?= esc(t('никого')) ?></span><?php endif; ?></td>
      <?php /* Уровень — сводка для сервисов, не право. Показываем в списке:
               по нему чаще всего и ищут «а какая роль даёт что». */ ?>
      <td data-label="<?= esc(t('Уровень')) ?>" class="hint"><?= (int)($r['access_level'] ?? 20) ?> ·
        <?= esc(App\Core\AccessLevel::title((int)($r['access_level'] ?? 20))) ?></td>
      <?php /* Без перевода строки до условия: у встроенной роли ячейка должна
               быть пустой, иначе на телефоне под карточкой висит отступ. */ ?>
      <td class="text-right"><?php if (!$r['is_system']): ?>
        <form method="post" action="/admin/roles/<?= (int)$r['id'] ?>/delete"
              data-confirm="<?= esc(t('Удалить роль «:slug»? Она снимется у всех.', ['slug' => $r['slug']])) ?>">
          <?= csrf_field() ?><?= back_field() ?>
          <button class="btn btn-s btn-danger-ghost" type="submit"><?= esc(t('Удалить')) ?></button>
        </form>
        <?php endif; ?></td>
    </tr>
    <?php return (string)ob_get_clean();
};

$head = '<thead><tr><th>' . esc(t('Роль')) . '</th><th>' . esc(t('Людей')) . '</th>'
      . '<th>' . esc(t('Уровень')) . '</th><th></th></tr></thead>';
?>
<div class="page-head">
  <h1><?= esc(t('Роли')) ?></h1>
  <?php /* v5.56: «у кого какая роль» — отдельной страницей. Ответ был размазан
           по карточкам людей, порталов и организаций. */ ?>
  <?php if (!empty($isGlobalAdmin) && App\Core\Auth::can('users.read')): ?>
  <a class="btn btn-secondary" href="/admin/roles/people"><?= esc(t('Кто с ролями')) ?></a>
  <?php endif; ?>
  <button class="btn btn-primary" type="button" data-modal-open="role-modal"><?= esc(t('Создать роль')) ?></button>
</div>

<?php /* v5.16: роли по ступеням. С 5.7 роль — это ступень лестницы, а не
         название: системная «Админ портала» и «admin» сервиса стоят на одной
         ступени 70, и сравнивать их удобнее рядом, чем в разных таблицах.
         Последняя колонка — где ступень можно выдать: потолок этажа
         (Ladder::CEILING) — портал до 70, организация до 80, система до 98. */
/* Лестницу собирает шаблон из тех же $system и $byClient: один источник,
   и экран не зависит от того, кто его отрисовал. Промежуточные числа (65, 75)
   ложатся на ближайшую ступень снизу, как в токене. */
$ladder = [];
foreach (App\Core\Ladder::STEPS as $lvl => [$stepSlug, $stepTitle]) {
    $ladder[$stepSlug] = ['level' => $lvl, 'title' => $stepTitle, 'system' => [], 'portal' => []];
}
foreach ($system as $r) $ladder[App\Core\Ladder::step((int)($r['access_level'] ?? 20))]['system'][] = $r;
foreach ($byClient as $grp) {
    foreach ($grp['roles'] as $r) $ladder[App\Core\Ladder::step((int)($r['access_level'] ?? 20))]['portal'][] = $r;
}
$myLevel = (int)($myLevel ?? 0);
$floors = static function (int $lvl): string {
    if ($lvl >= App\Core\Ladder::OWNER) return t('не выдаётся — передаётся');
    $f = [t('система')];
    if ($lvl <= App\Core\Ladder::CEILING[App\Core\Scope::ORG]) $f[] = t('организация');
    if ($lvl <= App\Core\Ladder::CEILING[App\Core\Scope::CLIENT]) $f[] = t('портал');
    return implode(', ', $f);
};
/* v5.33: роль — плашкой. Роль портала несёт имя портала приглушённым
   префиксом: «Админ портала» системы и «Администратор» портала стоят рядом,
   и различать их надо с одного взгляда. Число людей — в самой плашке. */
$chips = static function (array $list, bool $portal): string {
    $out = [];
    foreach ($list as $r) {
        $n = (int)$r['users_count'];
        $out[] = '<a class="role-chip" href="/admin/roles/' . (int)$r['id'] . '">'
            . ($portal ? '<span class="role-chip-from">' . esc((string)$r['client_name']) . '</span>' : '')
            . esc($r['name'])
            . ($n > 0 ? '<span class="role-chip-n">' . $n . '</span>' : '') . '</a>';
    }
    return implode('', $out);
};
/* Что умеет ступень — одной строкой. Таблица «Ступень / Роли системы / Роли
   порталов / Где выдаётся» пугала: четыре колонки, прочерки на пустых
   ступенях и потолки этажей числами во вступлении. */
$about = [
    'owner'        => 'Всё, включая передачу владения.',
    'chief'        => 'Ключи подписи, системный раздел, вход от имени. Назначает только владелец.',
    'sso_admin'    => 'Вся установка: люди, порталы, настройки.',
    'org_admin'    => 'Своя организация и её порталы.',
    'portal_admin' => 'Люди и роли одного портала.',
    'editor'       => 'Правит содержимое.',
    'moderator'    => 'Следит за порядком.',
    'viewer'       => 'Три разные работы: пробует экраны, читает журналы, отвечает людям. Каждую дают по имени.',
    'user'         => 'Пользуется порталами и видит только своё.',
    'guest'        => 'Только вход, без прав.',
];
/* Сила ступени — цветом номера: верх — сплошной акцент, середина —
   подкраска, низ — серый. Высоту видно, не читая числа. */
$tone = static fn(int $lvl): string => $lvl >= 80 ? 'is-top' : ($lvl >= 50 ? 'is-mid' : 'is-low');
?>
<div class="bento-card" data-ladder>
  <div class="bc-title"><?= esc(t('Лестница ролей')) ?></div>
  <p class="hint mb-16"><?= esc(t('Чем выше ступень, тем больше прав. Выдать можно только ступень ниже своей; ступени до 70 выдаются везде.')) ?></p>
  <ol class="ladder">
  <?php foreach ($ladder as $step => $st):
    $lvl = (int)$st['level'];
    $empty = $st['system'] === [] && $st['portal'] === [];
    $here = $myLevel > 0 && App\Core\Ladder::step($myLevel) === $step;
    /* Где выдаётся — только там, где меняется: выше портала этажей меньше.
       Ниже 70 всё как у 70, и повторять три метки на каждой строке — шум. */
    $where = $lvl >= App\Core\Ladder::OWNER ? [t('передаётся')]
        : ($lvl >= App\Core\Ladder::CEILING[App\Core\Scope::CLIENT] ? array_map('trim', explode(',', $floors($lvl))) : []); ?>
    <li class="rung <?= $tone($lvl) ?><?= $empty ? ' is-empty' : '' ?><?= $here ? ' is-mine' : '' ?>" data-step="<?= esc($step) ?>">
      <span class="rung-lvl mono"><?= $lvl ?></span>
      <div class="rung-body">
        <div class="rung-head">
          <span class="rung-title"><?= esc(t($st['title'])) ?></span>
          <?php if ($here): ?><span class="badge badge-ink"><?= esc(t('вы здесь')) ?></span><?php endif; ?>
          <?php if ($where !== []): ?><span class="rung-where"><?php foreach ($where as $w): ?><span><?= esc($w) ?></span><?php endforeach; ?></span><?php endif; ?>
        </div>
        <div class="hint"><?= esc(t($about[$step] ?? '')) ?></div>
        <?php if (!$empty): ?><div class="rung-roles"><?= $chips($st['system'], false) ?><?= $chips($st['portal'], true) ?></div><?php endif; ?>
      </div>
    </li>
  <?php endforeach; ?>
  </ol>
</div>

<?php $mine = array_filter($system, static fn(array $r): bool => !$r['is_system']); ?>
<?php if ($mine !== []): ?>
<?php /* Свои системные роли — отдельно: их можно удалить, встроенные нет. */ ?>
<div class="bento-card mt-16">
  <div class="bc-title"><?= esc(t('Свои роли системы')) ?></div>
  <div class="table-wrap">
    <table class="table table-cards">
      <?= $head ?>
      <tbody><?php foreach ($mine as $r) echo $row($r); ?></tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php /* Каждый сервис — своей группой. Свёрнуто: в них заходят, когда занялись
         именно этим сервисом, а не листая общий список. */ ?>
<?php foreach ($byClient as $cid => $grp): ?>
<details class="bento-card disclosure mt-16">
  <summary>
    <span class="bc-title mb-0"><?= esc($grp['name']) ?></span>
    <span class="hint"><?= esc(t('своих ролей: :n', ['n' => count($grp['roles'])])) ?></span>
  </summary>
  <div class="table-wrap mt-8">
    <table class="table table-cards">
      <?= $head ?>
      <tbody><?php foreach ($grp['roles'] as $r) echo $row($r); ?></tbody>
    </table>
  </div>
  <p class="hint mt-8">
    <a href="/admin/clients/<?= (int)$cid ?>/roles"><?= esc(t('Управлять ролями этого портала →')) ?></a>
  </p>
</details>
<?php endforeach; ?>

<?php if ($system === [] && $byClient === []): ?>
  <?= empty_state('role', t('Ролей пока нет.')) ?>
<?php endif; ?>

<div class="modal-backdrop" id="role-modal">
  <div class="modal modal-s" role="dialog" aria-modal="true">
    <div class="modal-head"><h2 class="mb-0"><?= esc(t('Новая роль')) ?></h2>
      <button class="btn-icon btn-icon-s" type="button" data-modal-close aria-label="<?= esc(t('Закрыть')) ?>"><?= icon('x', 18) ?></button></div>
    <form method="post" action="/admin/roles/create">
      <?= csrf_field() ?>
      <?php
      $scopeOptions = $isGlobalAdmin ? ['' => t('Глобальная')] : [];
      foreach ($clients as $c) $scopeOptions[(int)$c['id']] = $c['name'];
      ?>
      <?= field_select('client_id', t('Чья роль'), $scopeOptions) ?>
      <div class="grid-2">
        <?= field_text('slug', t('Машинное имя'), '', [
              'mono' => true, 'placeholder' => 'editor', 'required' => true, 'max' => 64]) ?>
        <?= field_text('name', t('Название'), '', [
              'placeholder' => t('Редактор'), 'required' => true, 'max' => 120]) ?>
      </div>
      <?= field_text('description', t('Описание'), '', ['max' => 255]) ?>
      <?php /* v5.16: ступень — сразу. Пусто — по слагу: «editor» станет
               редактором, незнакомое имя — пользователем. */
      $stepOptions = ['' => t('По имени')];
      foreach (App\Core\Ladder::STEPS as $lvl => [, $title]) {
          if ($lvl > App\Core\Ladder::CEILING[App\Core\Scope::SYSTEM]) continue;
          if ($myLevel < App\Core\Ladder::OWNER && $myLevel > 0 && $lvl >= $myLevel) continue;
          $stepOptions[(string)$lvl] = $lvl . ' · ' . t($title);
      } ?>
      <?= field_select('access_level', t('Ступень'), $stepOptions, '', [
            'hint' => t('Порталу — не выше 70. Выдать можно только ниже своей ступени.')]) ?>
      <button class="btn btn-primary btn-block" type="submit"><?= esc(t('Создать роль')) ?></button>
    </form>
    <?php /* v5.43: без номера раздела и «слага»: ссылка на раздел документа, которого
             на экране нет, ничего не объясняла. */ ?>
    <p class="hint mt-8 mb-0"><?= esc(t('Роль портала уходит ему в claim roles. Прав в SSO она не даёт.')) ?></p>
  </div>
</div>
