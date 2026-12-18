<?php /** Раздел настроек «Документы» (§5.6, v5.36).
 *  Вкладки: Реквизиты · Политика · Согласие · Соглашение. У каждой своя
 *  форма и своя кнопка: правят по одному документу, и сохранение одного не
 *  трогает остальные. Без скрипта видно всё подряд. */
use App\Core\Legal;
use App\Core\Requisites;

$askText = [
    'accept' => t('Галочка «Принимаю» при регистрации'),
    'consent' => t('Отдельная галочка «Даю согласие» при регистрации'),
    'read' => t('Ссылка под галочками, без галочки'),
    'none' => t('Страница в подвале'),
];
$places = Legal::placeholders();
$reqMissing = Requisites::missing();
?>
<div data-look-editor>
  <nav class="look-tabs mb-16" role="tablist" aria-label="<?= esc(t('Документы')) ?>" data-look-tabs>
    <?php foreach (Legal::TABS as $tk => $tt): ?>
    <button class="look-tab" type="button" role="tab" data-tab-go="<?= esc($tk) ?>" aria-selected="false">
      <?= esc(t($tt)) ?><?php if (Legal::enabled($tk)): ?> <span class="doc-on" aria-label="<?= esc(t('показывается')) ?>"></span><?php endif; ?></button>
    <?php endforeach; ?>
  </nav>

  <?php /* Реквизиты — первой вкладкой: из них берутся подстановки всех
           документов. Раньше это был отдельный раздел настроек рядом с
           «Документами», а в «Документах» был ещё и текст реквизитов с
           «укажите ИНН» внутри: два места для одних данных. */ ?>
  <section class="bento" data-tab="requisites">
    <div class="bento-card col-8">
      <div class="bc-title"><?= esc(t('Реквизиты')) ?></div>
      <form method="post" action="/admin/settings/requisites">
        <?= csrf_field() ?>
        <?= field_toggle('enabled_requisites', t('Показывать страницу реквизитов'),
              setting('docs.requisites.enabled') === '1',
              Requisites::get('operator') === '' ? t('Без оператора страница не показывается.') : '') ?>
        <?php foreach (Requisites::fields() as $f):
          $name = 'req_' . $f['key'];
          $value = Requisites::get($f['key']);
          $opt = ['hint' => t($f['hint']), 'placeholder' => t($f['placeholder']), 'max' => $f['max']];
          if ($f['mask'] !== null) { $opt['mask'] = $f['mask']; $opt['mono'] = true; $opt['inputmode'] = 'numeric'; }
          if ($f['type'] === 'email') { $opt['type'] = 'email'; }
          if ($f['type'] === 'phone') { $opt['type'] = 'tel'; $opt['inputmode'] = 'tel'; }
          echo $f['type'] === 'textarea'
              ? field_textarea($name, t($f['label']), $value, $opt)
              : field_text($name, t($f['label']), $value, $opt);
        endforeach; ?>
        <?= form_actions() ?>
      </form>
    </div>
    <div class="bento-card col-4">
      <div class="bc-title"><?= esc(t('Куда попадают')) ?></div>
      <p class="hint"><?= esc(t('В документы подстановками и на страницу реквизитов. Строка с пустой подстановкой в документ не попадает.')) ?></p>
      <p class="hint mt-8"><?= esc(t('Заполнено :n из :all.', ['n' => Requisites::filled(), 'all' => count(Requisites::fields())])) ?></p>
      <?php if (Legal::enabled('requisites')): ?>
      <a class="btn btn-secondary btn-s mt-8" href="/legal/requisites" target="_blank" rel="noopener"><?= icon('external', 15) ?> <?= esc(t('Открыть')) ?></a>
      <?php endif; ?>
    </div>
  </section>

  <?php foreach (Legal::DOCS as $docKey => $docDef): if ($docKey === 'requisites') continue;
    $ver = Legal::version($docKey);
    $upd = Legal::updatedAt($docKey);
    $body = Legal::body($docKey);
    $unknown = Legal::unknownIn($body);
    $tick = Legal::needsTick($docKey); ?>
  <section class="bento" data-tab="<?= esc($docKey) ?>">
    <div class="bento-card col-8">
      <form method="post" action="/admin/settings/save">
        <?= csrf_field() ?><input type="hidden" name="section" value="docs">
        <div class="row-between mb-8">
          <div class="bc-title mb-0"><?= esc(Legal::title($docKey)) ?></div>
          <?php if (Legal::enabled($docKey)): ?>
          <a class="btn btn-ghost btn-s" href="/legal/<?= esc($docKey) ?>" target="_blank" rel="noopener"
             title="<?= esc(t('Открыть')) ?>" aria-label="<?= esc(t('Открыть')) ?>"><?= icon('external', 15) ?></a>
          <?php endif; ?>
        </div>
        <?= field_toggle('enabled_' . $docKey, t('Показывать'), setting('docs.' . $docKey . '.enabled') === '1',
              trim($body) === '' ? t('Пока текст пуст, документ не показывается.') : '') ?>
        <?php if ($unknown !== []): ?>
        <?php /* На живой установке значения вписали прямо в скобки — и
                 посетители видели «{{ Моё имя }}». Теперь такие места выводятся
                 текстом без скобок, но владельцу о них стоит знать. */ ?>
        <?= callout(t('Неизвестные подстановки: :list. Выводятся текстом без скобок.', ['list' => implode(', ', $unknown)]), 'warning') ?>
        <?php endif; ?>
        <div class="field">
          <textarea class="input mono" name="body_<?= esc($docKey) ?>" rows="18" data-insert-target
                    aria-label="<?= esc(Legal::title($docKey)) ?>"
                    placeholder="<?= esc(t('Пусто — документ не показывается')) ?>"><?= esc($body) ?></textarea>
          <div class="hint mt-8"><?= esc(t('## заголовок, - список, **жирный**, [текст](ссылка)')) ?></div>
        </div>
        <?php if ($tick && $ver > 0): ?>
        <label class="checkbox mb-8"><input type="checkbox" name="ask_again_<?= esc($docKey) ?>" value="1">
          <span><?= esc(t('Попросить всех принять заново')) ?>
          <span class="hint"><?= esc(t('при следующем входе')) ?></span></span></label>
        <?php endif; ?>
        <?= form_actions('', '<button class="btn btn-secondary" type="submit" name="template" value="' . esc($docKey) . '"'
            . ' data-confirm="' . esc(t('Заменить текст заготовкой? Введённое сейчас потеряется.')) . '">'
            . esc(t('Взять шаблон')) . '</button>') ?>
      </form>
    </div>

    <div class="bento-card col-4">
      <div class="bc-title"><?= esc(t('Как принимают')) ?></div>
      <p class="mb-8"><?= esc($askText[$docDef['ask']] ?? '') ?></p>
      <div class="stack hint">
        <?php if ($ver > 0): ?>
        <span><?= esc(t('Редакция :n', ['n' => $ver])) ?><?php if ($upd !== null): ?> · <?= esc(fmt_dt($upd, 'd.m.Y')) ?><?php endif; ?></span>
        <?php endif; ?>
        <?php if ($tick && $ver > 0): ?>
        <span><?= esc(t('Приняли: :n', ['n' => Legal::acceptedCount($docKey)])) ?>
          <?php if (Legal::askSince($docKey) > 1): ?>· <?= esc(t('считаются с редакции :n', ['n' => Legal::askSince($docKey)])) ?><?php endif; ?></span>
        <?php endif; ?>
      </div>

      <div class="bc-title mt-24"><?= esc(t('Подстановки')) ?></div>
      <?php if ($reqMissing !== []): ?>
      <p class="hint text-warning"><?= esc(t('Не заполнено: :list.', ['list' => implode(', ', $reqMissing)])) ?></p>
      <?php endif; ?>
      <div class="doc-places">
        <?php foreach ($places as $ph => $val): ?>
        <button class="doc-place" type="button" data-insert="<?= esc($ph) ?>"
                title="<?= esc($val !== '' ? $val : t('пусто: строка не выведется')) ?>">
          <code><?= esc(trim($ph, '{} ')) ?></code><?php if ($val === ''): ?> <span class="text-warning">·</span><?php endif; ?></button>
        <?php endforeach; ?>
      </div>
      <p class="hint mt-8"><?= esc(t('Щелчок вставляет подстановку в текст.')) ?></p>
    </div>
  </section>
  <?php endforeach; ?>

  <p class="hint mt-8"><?= esc(t('Шаблоны — заготовки: прочитайте и поправьте под себя. За документы отвечает владелец установки.')) ?></p>
</div>
