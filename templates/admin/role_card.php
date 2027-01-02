<?php /**
 * Карточка роли: таблица прав и уровень доступа (v4.3, оформление v4.3.6).
 * $role, $perms, $usersCount, $locked. Разбор — ACCESS_MODEL.md.
 */
use App\Core\Permission;
use App\Core\AccessLevel; ?>
<?php /* v5.43: роль портала живёт в портале — крошки ведут к его ролям.
         Раньше «Роли» уводили на общую лестницу, и из карточки роли портала
         назад в портал было не вернуться. */
$owner = $role['client_id'] ? App\Models\Client::find((int)$role['client_id']) : null; ?>
<?= breadcrumbs($owner !== null
    ? [[t('Порталы'), '/admin/clients'], [$owner['name'], '/admin/clients/' . (int)$owner['id']],
       [t('Роли'), '/admin/clients/' . (int)$owner['id'] . '/roles'], [$role['name'], null]]
    : [[t('Роли'), '/admin/roles'], [$role['name'], null]]) ?>
<?php /* Роль — такой же объект, как организация, портал и человек: имя,
         машинный идентификатор, состав. Шапка та же, иначе четвёртая карточка
         выглядит чужой рядом с тремя одинаковыми.
         Вкладки «Связи» и «История» здесь пока нет: у события в журнале нет
         измерения роли — оно есть у человека, портала и организации, а роль
         попадает в meta строкой. Заводить четвёртую колонку ради одной вкладки
         сейчас не за чем: см. дорожную карту. */ ?>
<?php /* v4.93: у роли портала рядом стояло машинное «client_12» — теперь имя
         портала ссылкой. Число людей — ссылкой на список с этой ролью. */ ?>
<?= obj_head(
    icon('role', 28, 'icon-muted'),
    $role['name'],
    [$role['slug']],
    ((int)$usersCount > 0
        ? '<a class="badge badge-muted" href="/admin/users?role=' . (int)$role['id'] . '">'
          . (int)$usersCount . ' ' . esc(plural((int)$usersCount, 'человек', 'человека', 'человек')) . '</a>'
        : '<span class="badge badge-muted">' . esc(t('никого')) . '</span>')
    . ($role['client_id'] ? '<span class="hint">' . esc(t('роль портала')) . ' '
        . ($owner !== null ? '<a href="/admin/clients/' . (int)$owner['id'] . '">' . esc($owner['name']) . '</a>' : '#' . (int)$role['client_id'])
        . '</span>' : '')
) ?>

<?php if ($locked): ?>
<?= callout(t('Права главного администратора не редактируются: ему разрешено всё. Галочки позволили бы снять их с себя и запереть систему.'), 'info') ?>
<?php endif; ?>

<?php /* v5.10: главное у роли — ступень лестницы; сетка прав — тонкая
         настройка для системных ролей, свёрнута. У роли портала сетки нет
         вовсе: прав в SSO она не несёт (ROLES.md §4), и галочки там только
         обещали то, чего нет. */
$isPortal = !empty($role['client_id']);
$ceiling = App\Core\Ladder::CEILING[$isPortal ? App\Core\Scope::CLIENT : App\Core\Scope::SYSTEM];
$curLevel = (int)$role['access_level']; ?>
<form method="post" action="/admin/roles/<?= (int)$role['id'] ?>/permissions" data-perm-form>
  <?= csrf_field() ?>
  <?php if (!$isPortal): ?>
  <details class="bento-card col-12 disclosure">
    <?php /* Абзаца-объяснения под заголовком больше нет: первую его половину
             говорит сама таблица, вторую — полая галочка автопроставленного
             чтения. Осталась одна строка справа от заголовка. */ ?>
    <summary class="row-between">
      <span class="bc-title mb-0"><?= esc(t('Права в SSO — тонкая настройка')) ?></span>
      <span class="hint"><?= esc(t('Строки — области, столбцы — действия')) ?></span>
    </summary>

    <div class="table-wrap mt-12">
      <?php /* table-cards: единственная таблица в системе, у которой не было
               карточного режима, — на телефоне она уезжала в горизонтальный
               скролл целиком. */ ?>
      <table class="table table-cards perm-grid">
        <thead>
          <tr>
            <th><?= esc(t('Область')) ?></th>
            <?php foreach (Permission::ACTIONS as $action => $label): ?>
            <?php /* Шапка столбца работает кнопкой «весь столбец»: восемнадцать
                     галочек по одной ставили руками. */ ?>
            <th class="text-center"><button class="perm-col" type="button" data-col="<?= esc($action) ?>"
                <?= $locked ? 'disabled' : '' ?>><?= esc(t($label)) ?></button></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
        <?php /* data-area и data-action — опоры для скрипта. Каталог областей
                 живёт в PHP, и дублировать его массивом в JS значило бы завести
                 второй источник правды, который однажды разойдётся с первым. */ ?>
        <?php foreach (Permission::AREAS as $area => [$title, $descr, $actions, $why]): ?>
          <tr data-area="<?= esc($area) ?>">
            <td>
              <div class="cell-main"><?= esc(t($title)) ?></div>
              <div class="hint"><?= esc(t($descr)) ?></div>
            </td>
            <?php foreach (Permission::ACTIONS as $action => $label): ?>
            <td class="text-center" data-action="<?= esc($action) ?>">
              <?php if (in_array($action, $actions, true)): ?>
                <?php /* Квадрат рисует соседний span, а не сам input: нативная
                         галочка не берёт акцент владельца и в тёмной теме
                         остаётся системно-синей. Подпись внутри label заменяет
                         aria-label, поэтому его тут больше нет. */ ?>
                <label class="perm-cell">
                  <input type="checkbox" name="perms[]" value="<?= esc($area . '.' . $action) ?>"
                         <?= in_array($area . '.' . $action, $perms, true) ? 'checked' : '' ?>
                         <?= $locked ? 'disabled' : '' ?>>
                  <span class="perm-box" aria-hidden="true"></span>
                  <span class="perm-name"><?= esc(t($label)) ?></span>
                </label>
              <?php else: ?>
                <?php /* Прочерк читался как «выключено», то есть как «можно
                         включить». Штриховка не путается с пустым квадратом, а
                         причина наконец доезжает до интерфейса из каталога. */ ?>
                <span class="perm-na" title="<?= esc(t($why)) ?>"></span>
              <?php endif; ?>
            </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php /* Та же раскладка одной строкой. Её можно продиктовать, вставить в
             тикет и сравнить глазами с другой ролью — таблицу нельзя. */ ?>
    <div class="perm-mode" data-perm-mode aria-label="<?= esc(t('Права одной строкой')) ?>"></div>
    <p class="hint mt-8 mb-0"><?= esc(t('Точка — действие к области неприменимо.')) ?></p>
  </details>
  <?php endif; ?>

  <div class="bento">
    <?php /* v5.43: своя роль переименовывается здесь, той же кнопкой
             «Сохранить». Слаг не меняется: по нему роль знают порталы. */ ?>
    <?php if (empty($role['is_system'])): ?>
    <div class="bento-card col-12" data-role-name>
      <div class="bc-title"><?= esc(t('Роль')) ?></div>
      <div class="grid-2">
        <?= field_text('name', t('Название'), (string)$role['name'], ['required' => true, 'max' => 120, 'id' => 'f-role-name']) ?>
        <?= field_text('description', t('Описание'), (string)($role['description'] ?? ''), ['max' => 255, 'id' => 'f-role-descr']) ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if (!$isPortal): ?>
    <div class="bento-card col-7">
      <div class="bc-title"><?= esc(t('Особые права')) ?></div>
      <?php /* Плиткой, а не стопкой: четыре .checkbox подряд давали четыре
               строки серого текста, в которых пояснение спорило с названием. */ ?>
      <div class="special-grid">
        <?php foreach (Permission::SPECIAL as $perm => [$title, $descr]): ?>
        <label class="special-item">
          <input type="checkbox" name="perms[]" value="<?= esc($perm) ?>"
                 <?= in_array($perm, $perms, true) ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?>>
          <span class="perm-box" aria-hidden="true"></span>
          <span><span class="special-title"><?= esc(t($title)) ?></span>
            <span class="hint"><?= esc(t($descr)) ?></span></span>
        </label>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="bento-card <?= $isPortal ? 'col-12' : 'col-5' ?>">
      <div class="bc-title"><?= esc(t('Ступень')) ?></div>
      <div class="field mb-0">
        <label for="f-level"><?= esc(t('Что увидит портал')) ?></label>
        <?php /* v5.10: девять ступеней лестницы вместо шестнадцати делений
                 шкалы, не выше потолка этажа. Число не со ступени (65, 75 —
                 от прежних версий) остаётся пунктом, пока его не сменят. */ ?>
        <select class="select" id="f-level" name="access_level" data-level <?= $locked ? 'disabled' : '' ?>>
          <?php if (!isset(App\Core\Ladder::STEPS[$curLevel])): ?>
          <option value="<?= $curLevel ?>" data-slug="<?= esc(AccessLevel::tier($curLevel)) ?>" selected><?= $curLevel ?> — <?= esc(AccessLevel::title($curLevel)) ?></option>
          <?php endif; ?>
          <?php foreach (App\Core\Ladder::STEPS as $value => [$slug, $stepTitle]): if ($value > $ceiling && $value !== $curLevel) continue; ?>
          <option value="<?= (int)$value ?>" data-slug="<?= esc(AccessLevel::tier((int)$value)) ?>"
                  <?= $curLevel === (int)$value ? 'selected' : '' ?>>
            <?= (int)$value ?> — <?= esc(t($stepTitle)) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php /* Список на шестнадцать пунктов прячет ответ на единственный вопрос —
               какое число уедет порталу. Выносим его из списка наружу. */ ?>
      <div class="level-plate">
        <span class="level-num" data-level-num><?= (int)$role['access_level'] ?></span>
        <div class="flex-1">
          <div class="cell-main mono" data-level-slug><?= esc(AccessLevel::tier((int)$role['access_level'])) ?></div>
          <div class="hint"><?= esc(t('уезжает порталам в claim')) ?> <span class="mono">access_level</span></div>
        </div>
      </div>
      <p class="hint mt-12 mb-0"><?= esc($isPortal
          ? t('Слово портала получает тот, чья ступень здесь не ниже. Прав в SSO роль портала не несёт.')
          : t('Кто кого может назначать и трогать, решает ступень; какие кнопки есть в SSO — права выше.')) ?></p>
    </div>
  </div>

  <?php if (!$locked): ?>
  <?= form_actions('', '<button class="btn btn-ghost" type="button" data-perm-reset hidden>'
      . esc(t('Вернуть как было')) . '</button>'
      . '<span class="diff-count spacer" data-perm-diff hidden></span>') ?>
  <?php endif; ?>
</form>

<?php /* v5.43: удалить свою роль — из её карточки. Раньше кнопка была только
         в списках, и, открыв роль, за удалением приходилось идти назад. Форма
         отдельная: вложенные формы HTML не разрешает. Адреса возврата нет —
         карточки после удаления не будет, контроллер вернёт к списку. */ ?>
<?php if (empty($role['is_system'])): ?>
<form method="post" action="/admin/roles/<?= (int)$role['id'] ?>/delete" class="mt-16" data-role-delete
      data-confirm="<?= esc(t('Удалить роль «:slug»? Она снимется у всех.', ['slug' => $role['slug']])) ?>">
  <?= csrf_field() ?>
  <button class="btn btn-danger-ghost" type="submit"><?= icon('trash', 16) ?> <?= esc(t('Удалить роль')) ?></button>
</form>
<?php endif; ?>
