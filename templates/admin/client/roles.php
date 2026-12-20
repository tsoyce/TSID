<?php /**
 * Роли сервиса — только сами роли: какие есть, какого уровня, как называются
 * на портале.
 *
 * Кому что выдано — в «Пользователях», в строке человека (v4.68). Здесь стояла
 * вторая копия той же выдачи: таблица «кому что» со своим списком людей. У
 * администратора было два места для одного действия, а раздел ролей был самым
 * тяжёлым в карточке — замечание владельца 12.09. Связь с порталом (манифест,
 * тема входа) переехала в «Подключение», перенос людей — в «Пользователей».
 */ ?>
<?php /* Роли сервиса — таблицей, а не рядом плашек.
         Плашки отвечали ровно на один вопрос: «какие роли есть». Не отвечали:
         какого они уровня, кому выданы, как завести новую и как убрать
         ненужную. Завести можно было только на общей странице ролей — то есть
         уйдя из карточки сервиса, о котором и речь. */ ?>
<div class="bento-card">
  <div class="bc-title"><?= esc(t('Роли этого сервиса')) ?></div>
  <?php /* v5.43: карточку роли открывает только админ системы (её сетка
           прав — системная), и админу портала ссылка вела в 403. Ему — имя
           текстом; кнопки «Завести» и «Удалить» — тоже по правам: без них
           форма отвечала тем же 403 после нажатия. */
  $openCard = App\Core\Auth::isAdmin();
  $mayDelete = App\Core\Auth::can('roles.delete'); ?>
  <?php if ($roles === []): ?>
    <?= empty_state('role', t('Своих ролей у сервиса пока нет.'),
        '', 'pad-16') ?>
  <?php else: ?>
  <div class="table-wrap">
    <?php /* v5.43: table-cards — на телефоне четыре колонки не влезали, и
             «Удалить» уезжала за край. */ ?>
    <table class="table table-cards">
      <thead><tr>
        <th><?= esc(t('Роль')) ?></th><th><?= esc(t('Ступень')) ?></th>
        <th><?= esc(t('Выдана')) ?></th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($roles as $r): $lvl = (int)($r['access_level'] ?? 0); ?>
      <tr>
        <td class="cell-primary">
          <?php if ($openCard): ?><a class="cell-main" href="/admin/roles/<?= (int)$r['id'] ?>"><?= esc($r['name']) ?></a><?php else: ?><span class="cell-main"><?= esc($r['name']) ?></span><?php endif; ?>
          <div class="hint mono"><?= esc($c['slug']) ?>:<?= esc($r['slug']) ?></div>
        </td>
        <td data-label="<?= esc(t('Ступень')) ?>">
          <?php /* Ступень слова — выпадающим списком прямо в строке (v5.9):
                   портал получает это слово, когда итоговая ступень человека
                   здесь не ниже. Прежняя кнопка «выставить по имени» поднимала
                   только вверх и только до угаданного — теперь решает человек. */ ?>
          <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action" class="row gap-4">
            <?= csrf_field() ?><input type="hidden" name="action" value="role_level">
            <input type="hidden" name="role_id" value="<?= (int)$r['id'] ?>">
            <select class="select select-s" name="level" data-autosubmit<?= $mayLevel ? '' : ' disabled' ?>
                    aria-label="<?= esc(t('Ступень роли :slug', ['slug' => $r['slug']])) ?>">
              <?php if (!isset($steps[$lvl])): ?>
              <option value="<?= $lvl ?>" selected><?= $lvl ?> · <?= esc(App\Core\AccessLevel::title($lvl)) ?></option>
              <?php endif; ?>
              <?php foreach ($steps as $n => $title): ?>
              <option value="<?= (int)$n ?>"<?= $n === $lvl ? ' selected' : '' ?>><?= (int)$n ?> · <?= esc(t($title)) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if ($mayLevel): ?><noscript><button class="btn btn-s btn-secondary" type="submit"><?= esc(t('Сохранить')) ?></button></noscript><?php endif; ?>
          </form>
        </td>
        <td class="hint" data-label="<?= esc(t('Выдана')) ?>"><?php $n = (int)($roleGrantCount[(int)$r['id']] ?? 0); ?>
          <?= $n > 0 ? esc(t(':n :word', ['n' => $n,
                'word' => plural($n, 'человеку', 'людям', 'людям')]))
                     : '<span class="muted">' . esc(t('никому')) . '</span>' ?></td>
        <td class="text-right">
          <?php if (empty($r['is_system']) && $mayDelete): ?>
          <form method="post" action="/admin/roles/<?= (int)$r['id'] ?>/delete"
                data-confirm="<?= esc(t('Удалить роль «:slug»? У тех, кому она выдана, она пропадёт.', ['slug' => $r['slug']])) ?>">
            <?= csrf_field() ?><?= back_field() ?>
            <button class="btn btn-danger-ghost btn-s" type="submit"><?= esc(t('Удалить')) ?></button>
          </form>
          <?php elseif (!empty($r['is_system'])): ?>
          <span class="hint"><?= esc(t('системная')) ?></span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <?php /* Завести роль — здесь же. Ступень не спрашиваем: сначала она
           угадывается по имени, как и у роли, приехавшей из портала, а
           поправить её — одним списком в строке. */ ?>
  <?php if ($mayLevel): ?>
  <form method="post" action="/admin/roles/create" class="row mt-16">
    <?= csrf_field() ?><?= back_field() ?>
    <input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
    <?= field_text('slug', t('Машинное имя'), '', [
          'mono' => true, 'required' => true, 'placeholder' => 'editor', 'id' => 'f-newrole-slug']) ?>
    <?= field_text('name', t('Название'), '', [
          'required' => true, 'placeholder' => t('Редактор'), 'id' => 'f-newrole-name']) ?>
    <?= field_submit(t('Завести роль')) ?>
  </form>
  <?php endif; ?>
  <?php /* v5.43: три абзаца пояснений сжаты в два коротких. Что такое роль
           портала и как угадывается ступень, говорят сама таблица и список. */ ?>
  <p class="hint mt-8"><?= esc(t('Портал получает слово роли в claim roles — для ступени человека или ближайшей снизу. Ступень новой роли угадывается по имени.')) ?></p>
  <p class="hint mb-0"><a href="/admin/clients/<?= (int)$c['id'] ?>/people"><?= esc(t('Выдать роль человеку — в «Пользователях»')) ?></a></p>
</div>

<?php if ($seen !== []): ?>
<?php /* Роль, о которой сообщил портал, заводится одной кнопкой и сразу со
         ступенью по имени (ROLES.md §4): «blog_editor» — редактор, 60,
         «admin» — админ портала, 70, незнакомое — 20.

         У заведённой роли показана её НАСТОЯЩАЯ ступень — та, что уезжает
         порталу (v4.61). Поменять её — списком в таблице выше (v5.9). */ ?>
<?php $known = array_column($roles, null, 'slug'); ?>
<div class="bento-card mt-16">
  <div class="bc-title"><?= esc(t('Портал сообщает о своих ролях')) ?></div>
  <div class="table-wrap">
    <table class="table">
      <tbody>
      <?php foreach ($seen as $rs):
          $byName = App\Core\RoleCatalog::levelForIncoming((string)$rs['slug']);
          $mine = $known[$rs['slug']] ?? null;
          $lvl = $mine !== null ? (int)($mine['access_level'] ?? 0) : $byName; ?>
      <tr>
        <td><span class="badge badge-muted mono"><?= esc($rs['slug']) ?></span>
          <?php if ($rs['title']): ?><span class="hint"><?= esc($rs['title']) ?></span><?php endif; ?></td>
        <td class="hint"><?= (int)$lvl ?> · <?= esc(App\Core\AccessLevel::title($lvl)) ?></td>
        <td>
          <?php if ($mine !== null): ?>
            <span class="hint"><?= esc(t('уже заведена')) ?></span>
          <?php elseif ($mayLevel): ?>
          <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/action">
            <?= csrf_field() ?><input type="hidden" name="action" value="role_adopt">
            <input type="hidden" name="slug" value="<?= esc($rs['slug']) ?>">
            <button class="btn btn-secondary btn-s" type="submit"><?= esc(t('Завести роль')) ?></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="hint mt-8"><?= esc(t('Список присылает сам портал — SSO спрашивает его раз в час.')) ?>
    <a href="/admin/clients/<?= (int)$c['id'] ?>/artifacts#portal-link"><?= esc(t('Спросить сейчас — в «Подключении»')) ?></a></p>
</div>
<?php endif; ?>
