<?php /**
 * «Примите документы» (v5.36). Переменные: $docs (Legal::pending), $fresh —
 * человек уже принимал прежнюю редакцию.
 */ ?>
<?= auth_head($fresh ? t('Документы обновились') : t('Примите документы'),
    $fresh ? t('Прочитайте новую редакцию и отметьте галочки.') : '') ?>
<form method="post" action="/legal/accept" class="stack">
  <?= csrf_field() ?>
  <?= legal_ticks($docs) ?>
  <button class="btn btn-primary btn-block" type="submit"><?= esc(t('Продолжить')) ?></button>
</form>
<?php /* Отказ — выход: без принятых документов учётная запись не работает. */ ?>
<form method="post" action="/logout" class="mt-8">
  <?= csrf_field() ?><input type="hidden" name="mode" value="here">
  <button class="btn btn-ghost btn-block" type="submit"><?= esc(t('Выйти')) ?></button>
</form>
