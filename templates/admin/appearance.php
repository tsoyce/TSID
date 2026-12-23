<?php /**
 * Оформление (§5.4, §5.6): бренд, вид всего сайта, экран входа и главная.
 * $portals, $social, $siteTheme, $canBrand.
 *
 * v5.34: одна страница с вкладками вместо двух разделов и ленты в семь
 * экранов. «Брендинг» был отдельным разделом со своим полем акцента, а
 * «Оформление сайта» — лентой в 7200 px, где обложка, фон и шрифты шли
 * друг за другом, а предпросмотр прилипал только к первой трети. Теперь
 * вкладки — Бренд, Схемы, Цвета, Шрифты, Форма, Фон, Вход, Панель, Главная,
 * — предпросмотр рядом с любой, форма одна и кнопка одна.
 */
use App\Core\Appearance;
use App\Core\Setting;

$canBrand = (bool)($canBrand ?? false);
$panes = [];

/* ── Бренд ─────────────────────────────────────────────────────────── */
ob_start(); ?>
  <div class="bento-card look-card">
    <div class="bc-title"><?= esc(t('Бренд')) ?></div>
    <?php if ($canBrand): ?><input type="hidden" name="brand" value="1"><?php endif; ?>
    <fieldset class="look-fieldset"<?= $canBrand ? '' : ' disabled' ?>>
    <div class="grid-2">
      <?= field_text('name', t('Название'), Setting::appName(), [
            'max' => 120, 'hint' => t('В шапке, письмах и заголовке вкладки')]) ?>
      <?= field_text('footer', t('Подпись в подвале'), (string)Setting::get('branding.footer', ''), [
            'max' => 200, 'placeholder' => Setting::appName()]) ?>
    </div>
    <div class="grid-2">
      <?= field_image('logo', t('Логотип'), branding_logo_html(), (bool)Setting::get('branding.logo_v'), [
            'note' => t('(svg, png, jpeg или webp, до 2 МБ)'),
            'remove' => t('Убрать логотип (вернётся «● Название»)'),
            'hint' => t('Впишется в высоту шапки, прозрачность сохраняется')]) ?>
      <?= field_image('favicon', t('Значок вкладки'),
            '<img src="' . esc(branding_favicon_href()) . '" alt="" width="24" height="24">',
            (bool)Setting::get('branding.favicon_v'), [
            'note' => t('(svg или квадрат, до 1 МБ)'),
            'remove' => t('Убрать значок (вернётся родной)'),
            'hint' => t('SVG — как есть, растр обрежем в квадрат')]) ?>
    </div>
    <?php /* v5.51: на домашний экран плашку со знаком собирает SSO; здесь видно
             готовый значок, и здесь же его можно заменить своей картинкой. */ ?>
    <?= field_image('app_icon', t('Значок приложения'),
          '<img src="/pwa/icon-192.png?v=' . esc(\App\Controllers\PwaController::iconVersion()) . '" alt="" width="36" height="36">',
          (bool)Setting::get('branding.app_icon_v'), [
          'note' => t('(квадрат от 512 px, до 2 МБ)'),
          'remove' => t('Убрать картинку (значок соберётся из значка вкладки)'),
          'hint' => t('На домашнем экране телефона. Без своей картинки собирается из значка вкладки и акцента')]) ?>
    <?php if (!$canBrand): ?><p class="hint mb-16"><?= esc(t('Бренд меняет владелец настроек.')) ?></p><?php endif; ?>
    </fieldset>
  </div>

  <?php /* v5.25: группа проектов — необязательно. Пусто — ничего не меняется. */ ?>
  <details class="bento-card disclosure look-card"<?= branding_group_src() !== null ? ' open' : '' ?>>
    <summary><span class="bc-title mb-0"><?= esc(t('Группа проектов')) ?></span>
      <span class="hint"><?= esc(t('общая кнопка «все проекты» для нескольких сайтов')) ?></span></summary>
    <fieldset class="look-fieldset mt-16"<?= $canBrand ? '' : ' disabled' ?>>
    <?= field_image('group', t('Скрипт группы'),
          branding_group_src() !== null ? '<span class="mono">group.js</span>' : icon('portal', 18),
          branding_group_src() !== null, [
          'accept' => '.js,text/javascript',
          'note' => t('(.js, до 256 КБ)'),
          'remove' => t('Убрать скрипт группы')]) ?>
    <div class="grid-2">
      <?= field_text('group_here', t('Метка этого сайта'), (string)Setting::get('branding.group_here', ''), [
            'max' => 40, 'placeholder' => 'my-service',
            'hint' => t('Латиница, цифры и дефис')]) ?>
      <?php /* v5.26: общий список проектов на одном из сайтов группы — правка видна везде */ ?>
      <?= field_text('group_config', t('Адрес настройки группы'), (string)Setting::get('branding.group_config', ''), [
            'max' => 255, 'placeholder' => 'https://example.com/group/config.json',
            'hint' => t('Необязательно, только https')]) ?>
    </div>
    </fieldset>
  </details>
<?php $panes[] = ['brand', (string)ob_get_clean()];

/* ── Вход ──────────────────────────────────────────────────────────── */
ob_start(); ?>
  <div class="bento-card look-card">
    <div class="bc-title"><?= esc(t('Способы входа')) ?></div>
    <?php /* Состав формы не настраивался вовсе: показывалось всё, что
             система вообще умеет. Установке, где вход только логином и
             паролём, три лишних способа на экране мешают, а не помогают. */
    $why = [
      'password' => t('Основная форма. Нужна тем, кого перенесли из сервиса без почты.'),
      'magic'    => t('Строка с адресом под формой. Без настроенного SMTP работать не будет.'),
      'passkey'  => t('Отпечаток или лицо средствами системы.'),
      'qr'       => t('Код на экране компьютера, подтверждение — на телефоне, где человек уже вошёл.'),
      'social'   => $social === []
          ? t('Ни один провайдер не настроен — на экране ничего не появится.')
          : t('Настроено провайдеров: :n.', ['n' => count($social)]),
    ];
    foreach (Appearance::methodTitles() as $key => $label): ?>
    <?= field_toggle('method_' . $key, $label, Appearance::method($key), $why[$key]) ?>
    <?php endforeach; ?>
    <?php /* v4.86: порядок — как у Google, Apple и X, если владелец хочет. */ ?>
    <?= field_toggle('social_first', t('Сервисы — первыми'), Appearance::socialFirst(),
          t('Кнопки «Продолжить с …» над формой. Выключено — под формой.')) ?>
    <p class="hint"><?= esc(t('Хотя бы один способ останется включённым: иначе войти не сможет никто, включая вас.')) ?></p>
  </div>
  <div class="bento-card look-card">
    <div class="bc-title"><?= esc(t('Где действует оформление')) ?></div>
    <?php /* На весь сайт (v4.77): палитра даёт все токены интерфейса с
             гарантией контраста, и приложить её можно к любой странице. */ ?>
    <?= field_toggle('look_everywhere', t('На весь сайт'), Appearance::lookEverywhere(),
          t('И в кабинете, и в админке. Выключено — только на экранах входа и главной.')) ?>
    <?php /* Чей дизайн главнее на входе в порталы (v4.85). */ ?>
    <?= field_choices('portal_look', t('Вход в порталы'), [
          'site' => ['title' => t('Дизайн сайта главнее'), 'hint' => t('Всё отсюда, цвета — портала')],
          'portal' => ['title' => t('Портал главнее'), 'hint' => t('Что прислал портал — его, остальное отсюда')],
          'only' => ['title' => t('Только дизайн сайта'), 'hint' => t('Темы порталов не применяются')],
        ], Appearance::portalLook(), ['cols' => 3,
          'hint' => t('Портал с «Своим» оформлением в карточке выглядит как настроено там.')]) ?>
  </div>
<?php $panes[] = ['login', (string)ob_get_clean()];

/* ── Панель: подпись и обложка установки ───────────────────────────── */
ob_start(); ?>
    <?php /* Обложка — картинки, видео или YouTube (v4.81), той же частью, что у порталов. */ ?>
    <?= App\Core\View::fetch('admin/_cover_field', ['clientId' => null]) ?>
    <div class="grid-2">
    <?= field_text('media_title', t('Заголовок панели'), (string)setting('branding.media_title', ''), [
          'max' => 80, 'placeholder' => Setting::appName()]) ?>
    <?php /* Подпись стоит ПОД обложкой, а не поверх: поверх она читалась бы
             только на тёмных кадрах. */ ?>
    <?= field_text('media_text', t('Строка под заголовком'), (string)setting('branding.media_text', ''), [
          'max' => 160, 'placeholder' => t('Один аккаунт на все сервисы.')]) ?>
    </div>
<?php $paneExtra = (string)ob_get_clean();

/* ── Фон страниц (v4.84): картинки, видео, YouTube за всей страницей ── */
$bd = App\Core\Backdrop::settings();
ob_start(); ?>
  <div class="bento-card look-card">
    <div class="bc-title"><?= esc(t('Картинка за страницей')) ?></div>
    <?= field_checks('backdrop_areas', t('Где показывать'), [
          'auth' => [t('Вход и главная'), ''],
          'cabinet' => [t('Кабинет'), ''],
          'admin' => [t('Админка'), ''],
        ], $bd['areas'], ['layout' => 'grid-3',
          'hint' => t('Ничего не отмечено — фона нет. В окне входа поверх сайта портала его нет всегда.')]) ?>
    <?= App\Core\View::fetch('admin/_cover_field', ['owner' => App\Core\CoverSet::BACKDROP, 'prefix' => 'bg',
          'label' => t('Что на фоне'), 'sound' => false,
          'kindHint' => t('Видео и YouTube — только на широком экране; на телефоне стоит первая картинка.')]) ?>
    <?= field_choices('backdrop_veil', t('Приглушение'), [
          'strong' => ['title' => t('Сильное')],
          'medium' => ['title' => t('Среднее')],
          'light' => ['title' => t('Лёгкое')],
        ], $bd['veil'], ['class' => 'choices-seg',
          'hint' => t('Чем легче, тем ярче фон и тем труднее читаются подписи вне карточек.')]) ?>
    <?= field_choices('backdrop_blur', t('Размытие'), [
          'none' => ['title' => t('Нет')],
          'soft' => ['title' => t('Лёгкое')],
          'strong' => ['title' => t('Сильное')],
        ], $bd['blur'], ['class' => 'choices-seg']) ?>
    <input type="hidden" name="backdrop_parallax" value="0">
    <?= field_toggle('backdrop_parallax', t('Живой фон'), $bd['parallax'],
          t('Фон чуть смещается за курсором. Кто просил «без движения», увидит его неподвижным.')) ?>
  </div>
<?php $panes[] = ['backdrop', (string)ob_get_clean()];

/* ── Шрифты из Google Fonts (v4.78) ────────────────────────────────── */
$googleFonts = App\Core\FontLibrary::installed();
$catalog = App\Core\FontLibrary::catalogCached();
ob_start(); ?>
  <div class="bento-card look-card">
    <div class="bc-title"><?= esc(t('Свои шрифты')) ?></div>
    <p class="hint"><?= esc(t('Любой шрифт Google Fonts с кириллицей. Файлы скачиваются один раз и отдаются со своего домена: посетители к Google не ходят.')) ?></p>
    <?php if ($googleFonts !== []): ?>
    <ul class="font-list">
      <?php foreach ($googleFonts as $slug => $gf): $used = App\Core\FontLibrary::usedBy($slug); ?>
      <li class="font-row">
        <span class="font-row-sample ff-var" style="--ff:<?= esc(App\Core\Bridge::fontStack(App\Core\FontLibrary::key($slug))) ?>"><?= esc(t('Аа Вход')) ?> — <?= esc($gf['family']) ?></span>
        <span class="hint"><?= esc(t($gf['category'])) ?><?= $used !== [] ? ' · ' . esc(t('используется: :where', ['where' => implode(', ', $used)])) : '' ?></span>
        <?php /* Кнопка снаружи главной формы по атрибуту form: вложенных форм
                 HTML не допускает, а убрать шрифт — отдельное действие. */ ?>
        <button class="btn btn-ghost btn-s font-row-drop" type="submit" form="font-remove" name="remove" value="<?= esc($slug) ?>"<?= $used !== [] ? ' disabled title="' . esc(t('Сначала выберите в оформлении другой шрифт')) . '"' : '' ?>><?= esc(t('Убрать')) ?></button>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <div class="field mb-0">
      <label for="f-family"><?= esc(t('Добавить шрифт')) ?></label>
      <div class="font-add-row">
        <input class="input" id="f-family" name="family" type="text" placeholder="Manrope" list="google-fonts" autocomplete="off" form="font-add">
        <button class="btn btn-secondary" type="submit" form="font-add"><?= icon('download', 16) ?> <?= esc(t('Установить')) ?></button>
      </div>
      <p class="hint"><?= esc($catalog === []
          ? t('Каталог Google подгружается — обновите страницу через минуту или впишите точное название семейства.')
          : t('Каталог с кириллицей: :n семейств. Начните вводить название — появятся подсказки.', ['n' => count($catalog)])) ?></p>
    </div>
    <datalist id="google-fonts">
      <?php foreach ($catalog as $f): ?><option value="<?= esc($f['family']) ?>"><?= esc(t($f['category'])) ?></option><?php endforeach; ?>
    </datalist>
  </div>
<?php $panes[] = ['fonts', (string)ob_get_clean()];

/* ── Главная ───────────────────────────────────────────────────────── */
ob_start(); ?>
  <div class="bento-card look-card" id="home">
    <div class="bc-title"><?= esc(t('Главная')) ?></div>
    <?php /* Перечень внутренних сервисов — сведения о том, как устроена
             организация. Отдавать их любому, кто знает адрес, — решение, а
             не настройка, забытая во включённом положении. */ ?>
    <?= field_toggle('showcase', t('Витрина проектов'), Appearance::showcase(),
          t('Отвечает «куда я попал» тому, кто пришёл по ссылке. Без отмеченных порталов её нет — сразу форма входа.')) ?>
    <?php /* Снимок главной портала (v4.77). Сервис назван прямо — ему уходит адрес главной портала. */ ?>
    <?= field_toggle('cover_shots', t('Снимать главную портала для витрины'), App\Core\PortalCover::shotsOn(),
          t('Если портал не отдаёт картинку превью (og:image), обложкой станет снимок его главной от сервиса Microlink (microlink.io): ему уходит только публичный адрес. Раз в сутки; своя картинка портала главнее.')) ?>
    <?php if ($portals === []): ?>
      <?= empty_state('portal', t('Порталов пока нет — показывать нечего.'),
          '<a class="btn btn-secondary" href="/admin/clients">' . esc(t('К порталам →')) . '</a>') ?>
    <?php else:
    $portalOptions = $portalChecked = [];
    foreach ($portals as $p) {
        $portalOptions[(int)$p['id']] = [
            $p['name'] . (empty($p['is_active']) ? ' — ' . t('выключен') : ''),
            host_label((string)$p['base_url']),
        ];
        if (!empty($p['show_on_home'])) $portalChecked[] = (int)$p['id'];
    } ?>
    <?= field_checks('portal', t('Что показывать'), $portalOptions, $portalChecked, [
          'layout' => 'grid-2',
          'hint' => t('Выключенный портал в витрину не попадает, даже если отмечен.')]) ?>
    <?php endif; ?>
  </div>
<?php $panes[] = ['home', (string)ob_get_clean()]; ?>

<?php /* Одна форма на весь экран и одна полоса сохранения. */ ?>
<form method="post" action="/admin/appearance/save" enctype="multipart/form-data" data-look-form>
  <?= csrf_field() ?>
  <?= App\Core\View::fetch('admin/_look_editor', [
        'scope' => 'site', 'theme' => $siteTheme,
        'previewUrl' => '/admin/appearance/preview',
        'paneExtra' => $paneExtra, 'panes' => $panes,
        'tabs' => [
            'brand' => t('Бренд'), 'schemes' => t('Схемы'), 'colors' => t('Цвета'),
            'fonts' => t('Шрифты'), 'shape' => t('Форма'), 'backdrop' => t('Фон'),
            'login' => t('Вход'), 'panel' => t('Панель'), 'home' => t('Главная'),
        ],
      ]) ?>
  <?= form_actions() ?>
</form>
<form method="post" action="/admin/appearance/fonts" id="font-add" hidden><?= csrf_field() ?></form>
<form method="post" action="/admin/appearance/fonts" id="font-remove" hidden><?= csrf_field() ?></form>
<?php if ($googleFonts !== []): ?>
<style><?= App\Core\FontLibrary::faces(array_map([App\Core\FontLibrary::class, 'key'], array_keys($googleFonts))) ?></style>
<?php endif; ?>
