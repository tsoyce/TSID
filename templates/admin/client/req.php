<?php /* Адреса возврата, которые сервис прислал, а у нас их нет. Стоят над
         формой, а не внутри неё: у каждого своя кнопка, а вложенная форма в
         HTML не работает. См. App\Core\RedirectMiss. */ ?>
<?php foreach (['redirect' => t('Портал просит вернуть на адрес, которого здесь нет'),
                'logout' => t('После выхода портал просит вернуть на адрес, которого здесь нет')] as $kind => $missTitle):
      $misses = App\Core\RedirectMiss::pending($c, $kind); if ($misses === []) continue; ?>
<div class="bento-card mb-16" role="status">
  <div class="bc-title"><?= esc($missTitle) ?></div>
  <p class="hint"><?= esc($kind === 'logout'
      ? t('После выхода человека вернули на сам портал, а не на этот адрес: адреса сравниваются байт-в-байт. Если адрес ваш — добавьте его.')
      : t('Такой вход не пропущен: адрес возврата сравнивается байт-в-байт. Если адрес ваш — добавьте его, и следующий вход пройдёт.')) ?></p>
  <?php foreach ($misses as $m): ?>
  <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/redirect-miss" class="row-between mt-8">
    <?= csrf_field() ?>
    <input type="hidden" name="uri" value="<?= esc($m['uri']) ?>">
    <input type="hidden" name="kind" value="<?= esc($kind) ?>">
    <span><code><?= esc($m['uri']) ?></code>
      <span class="hint"><?= esc(t(':n раз, последний — :at', ['n' => (int)$m['n'], 'at' => fmt_dt((string)$m['at'])])) ?></span></span>
    <span class="row">
      <button class="btn btn-primary" type="submit" name="mode" value="accept"><?= esc(t('Добавить')) ?></button>
      <button class="btn btn-secondary" type="submit" name="mode" value="forget"><?= esc(t('Забыть')) ?></button>
    </span>
  </form>
  <?php endforeach; ?>
</div>
<?php endforeach; ?>
<?php /* v5.47: реквизиты — вкладками, как «Оформление сайта» и «Документы».
         Одной колонкой (v5.35) форма занимала 3600 px на телефоне, и адреса
         возврата искали прокруткой. Форма по-прежнему одна: сохраняется всё
         разом, на какой бы вкладке ни стояли. Без скрипта видно всё подряд. */
      $tabs = ['portal' => t('Портал'), 'urls' => t('Адреса'), 'entry' => t('Кто входит'),
               'trust' => t('Доверие'), 'shop' => t('Витрина')]; ?>
<div data-look-editor>
  <form method="post" action="/admin/clients/<?= (int)$c['id'] ?>/update" enctype="multipart/form-data" class="sect-list">
    <nav class="look-tabs" role="tablist" aria-label="<?= esc(t('Реквизиты')) ?>" data-look-tabs>
      <?php foreach ($tabs as $tk => $tt): ?>
      <button class="look-tab" type="button" role="tab" data-tab-go="<?= esc($tk) ?>" aria-selected="false"><?= esc($tt) ?></button>
      <?php endforeach; ?>
    </nav>
    <?= csrf_field() ?>
    <section class="bento-card sect-card" data-tab="portal">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Портал')) ?></div>
        <p class="hint"><?= esc(t('Так его видят люди на экране входа и в «Моих сервисах».')) ?></p>
      </div>
      <div class="sect-body">
        <?= field_text('name', t('Название'), $c['name'], ['max' => 120]) ?>
        <?= field_text('description', t('Описание'), $c['description'], ['max' => 255]) ?>
        <?= field_image('icon', t('Иконка портала'), client_icon_html($c, 32), (bool)$c['icon_path'], [
              'note' => t('(svg или квадрат, до 2 МБ)'),
              'remove' => t('Убрать иконку')]) ?>
        <?php /* Владение, а не допуск: роль, выданная на организацию,
                 действует во всех её проектах (SCOPES §2). */ ?>
        <?php $orgOptions = ['' => t('— ничей (уровень системы)')];
              foreach ($allOrgs as $o) $orgOptions[(int)$o['id']] = $o['name']; ?>
        <?= field_select('org_id', t('Организация'), $orgOptions, (string)($c['org_id'] ?? ''), [
              'hint' => t('Роли, выданные на организацию, действуют во всех её проектах.')]) ?>
      </div>
    </section>

    <section class="bento-card sect-card" data-tab="urls">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Адреса')) ?></div>
        <p class="hint"><?= esc(t('Сравниваются байт-в-байт: лишний слэш на конце — уже другой адрес.')) ?></p>
      </div>
      <div class="sect-body">
        <?= field_text('base_url', t('Базовый URL'), $c['base_url'], ['mono' => true, 'type' => 'url']) ?>
        <?= field_textarea('redirect_uris', t('Redirect URI'), implode("\n", $c['redirect_uris']), [
              'rows' => 3, 'mono' => true, 'hint' => t('По одному на строку')]) ?>
        <?= field_textarea('post_logout_uris', 'Post-logout URI', implode("\n", $c['post_logout_uris']), [
              'rows' => 2, 'mono' => true, 'hint' => t('Куда вернуть после выхода')]) ?>
        <?= field_text('backchannel_uri', 'Backchannel URI', $c['backchannel_uri'], [
              'mono' => true, 'type' => 'url', 'hint' => t('Сюда придёт весть о выходе и блокировке')]) ?>
      </div>
    </section>

    <section class="bento-card sect-card" data-tab="urls">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Для разработчика')) ?></div>
        <p class="hint"><?= esc(t('Имена портала для машины: их вписывают в конфиг на его стороне.')) ?></p>
      </div>
      <div class="sect-body">
        <?= field_copy('cid2', 'client_id', $c['client_id']) ?>
        <?php /* Машинное имя правится наравне с человеческим: оно назначается
                 при подключении из домена и попадает пальцем в небо чаще, чем
                 хотелось бы. */ ?>
        <?= field_text('slug', t('Машинное имя'), $c['slug'], [
              'mono' => true, 'max' => 50, 'pattern' => '[a-z0-9\\-]{2,50}',
              'hint' => t('Латиница, цифры и дефис. Уезжает префиксом в claim roles («:slug:editor») и в имена файлов набора. Пока у портала нет своих ролей, он разбирает роли по этому префиксу — переименование он заметит.',
                  ['slug' => $c['slug']])]) ?>
      </div>
    </section>

    <section class="bento-card sect-card" data-tab="entry">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Кто входит')) ?></div>
        <p class="hint"><?= esc(t('Выключенный портал не пускает никого, настройки сохраняются.')) ?></p>
      </div>
      <div class="sect-body">
        <?php /* Карточками (v4.71): у каждого варианта своё объяснение прямо в
                 нём. v5.35: в ряд по три — колонка теперь широкая. */ ?>
        <?= field_choices('access_policy', t('Кого пускать'), [
              'open' => ['title' => \App\Models\Client::policyLabel('open'), 'hint' => t('Входит сразу')],
              'approval' => ['title' => \App\Models\Client::policyLabel('approval'), 'hint' => t('Человек просит, вы одобряете')],
              'invite' => ['title' => \App\Models\Client::policyLabel('invite'), 'hint' => t('Только те, кого позвали вы')],
            ], (string)$c['access_policy'], ['cols' => 3]) ?>
        <?= field_toggle('is_active', t('Портал включён'), (bool)$c['is_active']) ?>
        <?= field_toggle('require_2fa', t('Требовать второй фактор'), (bool)$c['require_2fa'],
              t('Без второго фактора не пустит; у кого его нет — предложим настроить на входе.')) ?>
      </div>
    </section>

    <section class="bento-card sect-card" data-tab="trust">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Доверие и токены')) ?></div>
        <p class="hint"><?= esc(t('Для своих порталов. Доверие и тихий вход меняет только администратор SSO.')) ?></p>
      </div>
      <div class="sect-body">
        <?php /* v5.7: доверие и тихий вход меняет только админ SSO — сервер
                 держит то же правило (ClientsController::update). */
              $trustLock = ['disabled' => !App\Core\Auth::isAdmin()]; ?>
        <?= field_toggle('is_trusted', t('Доверенный'), (bool)$c['is_trusted'],
              t('На первом входе без перечня данных. Сам экран убирает настройка «Спрашивать при первом входе в каждый портал».'), $trustLock) ?>
        <?= field_toggle('same_site_family', t('Родственный домен'), (bool)$c['same_site_family'],
              t('Тихий вход без формы (prompt=none) — для соседних доменов одной организации.'), $trustLock) ?>
        <?= field_toggle('allow_offline', t('Долгие токены (offline_access)'), in_array('offline_access', $c['allowed_scopes'], true),
              t('Обновление доступа без участия человека — для фоновых задач.')) ?>
      </div>
    </section>

    <section class="bento-card sect-card" data-tab="shop">
      <div class="sect-head">
        <div class="bc-title"><?= esc(t('Витрина')) ?></div>
        <p class="hint"><?= esc(t('Главная до входа и «Мои сервисы» в профиле.')) ?></p>
      </div>
      <div class="sect-body">
        <?php /* Витрина выключена по умолчанию: перечень внутренних сервисов —
                 информация об устройстве организации. */ ?>
        <?= field_toggle('show_on_home', t('Предлагать этот портал'), !empty($c['show_on_home']),
              t('Выключено — портал работает, но сам о себе не рассказывает.')) ?>
        <?php /* Обложка на витрине (v4.76): своя картинка главнее; без неё SSO
                 берёт картинку превью ссылок с главной портала. */
              $cover = App\Core\PortalCover::meta((int)$c['id']);
              $coverHas = is_file(App\Core\PortalCover::path((int)$c['id']));
              $coverHint = match (true) {
                  $cover['source'] === 'upload' => t('Своя картинка — сайт портала её не заменяет. Уберите, чтобы снова брать картинку с сайта.'),
                  $cover['source'] === 'site' => t('Взята с сайта портала :at — картинка превью ссылок (og:image). Обновляется раз в сутки.', ['at' => fmt_dt($cover['at'])]),
                  $cover['source'] === 'shot' => t('Снимок главной сайта портала :at (сервис Microlink). Обновляется раз в сутки; картинка превью ссылок (og:image), если портал её отдаст, главнее снимка.', ['at' => fmt_dt($cover['at'])]),
                  $cover['why'] !== '' => t('С сайта взять не вышло: :why Пока — карточка в цвете портала с его знаком.', ['why' => $cover['why']]),
                  default => t('Своей нет — SSO возьмёт картинку превью ссылок (og:image) с главной портала. Пока её нет — карточка в цвете портала с его знаком.'),
              }; ?>
        <?= field_image('card_cover', t('Обложка на витрине'), portal_card_shot($c, 'card-cover-thumb'), $cover['source'] === 'upload' && $coverHas, [
              'note' => t('(JPEG, PNG, GIF или WebP до 5 МБ, лучше 1200×630)'),
              'remove' => t('Убрать свою картинку'),
              'hint' => $coverHint]) ?>
        <?php if ($cover['source'] !== 'upload'): ?>
        <?php /* v5.38: кнопка этой же формы — правки выше сохраняются, а не теряются. */ ?>
        <button class="btn btn-secondary btn-s" type="submit" name="cover_fetch" value="1"><?= icon('refresh', 15) ?> <?= esc(t('Сохранить и взять с сайта')) ?></button>
        <?php endif; ?>
      </div>
    </section>

    <?= form_actions() ?>
  </form>
</div>
