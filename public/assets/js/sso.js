/**
 * SSO · клиентский виджет для порталов (§2.3). Единая версия для всех.
 *
 * <script src="https://<адрес SSO>/assets/js/sso.js"
 *         data-client-id="cli_…" data-start-url="/auth/sso/start" defer></script>
 * <button data-sso-login>Войти через SSO</button>
 *
 * Вход с любой страницы (v5.49) — без правки кнопок. Портал один раз пишет на
 * <script>, какие ссылки ведут ко входу:
 *   data-links="/login /register"        — путь ссылки этого же сайта;
 *   data-links="/index.php?r=login"      — путь и параметр в адресе.
 * Щелчок по любой такой ссылке открывает вход, человек возвращается на
 * страницу, где был. Ссылки, появившиеся позже (Livewire, SPA, подгрузка), —
 * тоже. Без скрипта ссылка остаётся ссылкой. Из своего кода —
 * window.ssoLogin('/login?back=/cart').
 *
 * Клик → fetch(start-url) на СВОЙ бэкенд → тот отвечает {"authorize_url": "…"}
 * (state/nonce/verifier остаются в серверной сессии портала и в JS не утекают).
 *
 * Как открывается вход, решает владелец портала в SSO — «Экран входа» → «Как
 * открывается вход»; скрипт узнаёт это по data-client-id:
 *   • «окном поверх сайта» (v4.73) — окно прямо на странице портала: затемнение
 *     и карточка с экраном входа SSO во фрейме. В конце SSO отдаёт странице
 *     адрес возврата с кодом, и она переходит по нему — колбэк портала
 *     работает как при входе страницей. Где фрейм не справится (вход через
 *     сервисы, ссылка из письма, браузер не пустил cookie, CSP портала не
 *     пускает фрейм), вход продолжается отдельным окном;
 *   • «отдельным окном браузера» (v4.72) — окно 480×680, а страница портала под
 *     ним затемняется карточкой «Окно входа открыто»: окно легко потерять за
 *     основным;
 *   • «всей страницей» — обычный переход на SSO и обратно;
 *   • «как решил портал» (или SSO недоступен) — как портал написал в
 *     data-display="popup|window|page" (v5.49); не написал — как было до
 *     v4.72: окно на компьютере, страница на телефоне.
 * На телефоне — всегда страница.
 *
 * Для окна на странице порталу с CSP нужен frame-src <адрес SSO>.
 *
 * data-overlay="off" — отдельное окно без затемнения страницы.
 *
 * Кнопка внутри формы — на старт входа уходят поля этой формы (например,
 * CSRF-токен портала), строкой application/x-www-form-urlencoded. Туда же —
 * параметры ссылки, по которой щёлкнули, и back — страница, где человек был
 * (v5.49); то, что портал назвал сам, скрипт не перебивает.
 */
(function () {
  'use strict';

  var script = document.currentScript;
  var startUrl = (script && script.dataset.startUrl) || '/auth/sso/start';
  var reloadOn = (script && script.dataset.done) || 'reload';
  var clientId = (script && script.dataset.clientId) || '';
  var overlayOn = !(script && script.dataset.overlay === 'off');
  var wanted = (script && script.dataset.display) || '';
  if (['popup', 'window', 'page'].indexOf(wanted) === -1) wanted = '';
  var links = ((script && script.dataset.links) || '').split(/\s+/).filter(Boolean);
  var issuer = '';
  try { issuer = new URL(script.src).origin; } catch (e) { /* без адреса — без настроек */ }

  /* Настройка портала: {display: 'popup'|'window'|'page'|null, texts: {...}}.
     Запрашивается при загрузке страницы, а не по клику: к нажатию она уже
     здесь, и окно открывается без лишней паузы. Минуту держится в
     sessionStorage — переход по страницам портала не спрашивает заново. */
  var ui = { display: null, texts: null, accent: null };
  /* Один запрос на страницу, сколько бы раз ни спросили; ждём его не дольше
     полутора секунд — молчащий SSO не должен держать кнопку «Войти». */
  var uiReady = null;
  function ready() {
    if (!uiReady) uiReady = Promise.race([loadUi(), new Promise(function (ok) { setTimeout(ok, 1500); })]);
    return uiReady;
  }
  function display() { return ui.display || wanted; }
  function loadUi() {
    if (!issuer || !clientId || !window.fetch) return Promise.resolve();
    var key = 'sso-ui:' + clientId;
    try {
      var cached = JSON.parse(sessionStorage.getItem(key) || 'null');
      if (cached && cached.at > Date.now() - 60000) { ui = cached.ui; return Promise.resolve(); }
    } catch (e) { /* хранилище закрыто — спросим сервер */ }
    return fetch(issuer + '/portal/ui?client_id=' + encodeURIComponent(clientId), { credentials: 'omit' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j) return;
        ui = { display: j.display || null, texts: j.texts || null,
          accent: /^#[0-9A-Fa-f]{6}$/.test(j.accent || '') ? j.accent : null };
        try { sessionStorage.setItem(key, JSON.stringify({ at: Date.now(), ui: ui })); } catch (e) { /* не страшно */ }
      })
      .catch(function () { /* SSO недоступен — как было */ });
  }

  function isMobile() {
    return /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent) || innerWidth < 640;
  }

  function openPopup(url) {
    var w = 480, h = 680;
    var left = Math.max(0, (screen.width - w) / 2);
    var top = Math.max(0, (screen.height - h) / 2);
    return window.open(
      url + (url.indexOf('?') === -1 ? '?' : '&') + 'display=popup',
      'sso-login',
      'width=' + w + ',height=' + h + ',left=' + left + ',top=' + top + ',resizable=yes,scrollbars=yes'
    );
  }

  /* Затемнение под окном. Собирается из DOM и свойств style — без атрибутов
     style и без вставки CSS: на сайте со строгой CSP inline-стили запрещены,
     а свойства, выставленные скриптом, проходят. */
  var veil = null;
  function set(el, css) { for (var k in css) el.style[k] = css[k]; return el; }
  function button(text, primary) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = text;
    return set(b, {
      font: 'inherit', fontSize: '14px', fontWeight: '600', padding: '10px 16px', borderRadius: '10px',
      cursor: 'pointer', border: primary ? '0' : '1px solid rgba(127,127,127,.35)',
      background: primary ? (ui.accent || '#1D4ED8') : 'transparent', color: primary ? '#fff' : 'inherit'
    });
  }
  function showVeil(popup) {
    if (!overlayOn) return;
    var t = ui.texts || {
      title: 'Вход', text: 'Окно входа открыто. Не видите его — оно могло уйти за это окно.',
      show: 'Показать окно', cancel: 'Отмена'
    };
    var dark = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
    veil = set(document.createElement('div'), {
      position: 'fixed', inset: '0', zIndex: '2147483646', display: 'flex', alignItems: 'center', justifyContent: 'center',
      padding: '16px', background: 'rgba(10,12,16,.55)', backdropFilter: 'blur(8px)', webkitBackdropFilter: 'blur(8px)'
    });
    veil.setAttribute('role', 'dialog');
    veil.setAttribute('aria-modal', 'true');
    var card = set(document.createElement('div'), {
      maxWidth: '360px', width: '100%', padding: '24px', borderRadius: '16px', textAlign: 'center',
      fontFamily: 'system-ui, -apple-system, "Segoe UI", sans-serif', lineHeight: '1.45',
      background: dark ? '#1b1d22' : '#fff', color: dark ? '#eceef2' : '#16181d',
      boxShadow: '0 20px 60px rgba(0,0,0,.35)'
    });
    var h = set(document.createElement('div'), { fontSize: '17px', fontWeight: '600', marginBottom: '6px' });
    h.textContent = t.title;
    var p = set(document.createElement('div'), { fontSize: '14px', opacity: '.75', marginBottom: '18px' });
    p.textContent = t.text;
    var row = set(document.createElement('div'), { display: 'flex', gap: '8px', justifyContent: 'center', flexWrap: 'wrap' });
    var show = button(t.show, true);
    var cancel = button(t.cancel, false);
    show.addEventListener('click', function () { try { popup.focus(); } catch (e) { /* окно закрыто */ } });
    cancel.addEventListener('click', function () { try { popup.close(); } catch (e) { /* уже закрыто */ } hideVeil(); });
    row.appendChild(show); row.appendChild(cancel);
    card.appendChild(h); card.appendChild(p); card.appendChild(row);
    veil.appendChild(card);
    document.body.appendChild(veil);
    show.focus();
  }
  function hideVeil() {
    if (veil && veil.parentNode) veil.parentNode.removeChild(veil);
    veil = null;
  }

  /* Отдельное окно браузера; блокировщик не дал — вся вкладка. */
  function openWindow(url, btn, withVeil) {
    var popup = openPopup(url);
    if (!popup) { location.href = url; return; }
    if (withVeil) showVeil(popup);
    var timer = setInterval(function () {
      if (popup.closed) { clearInterval(timer); hideVeil(); btn.disabled = false; }
    }, 400);
  }

  /* Окно на странице портала (v4.73): затемнение, карточка, во фрейме — экран
     входа SSO. Собрано из DOM и свойств style, как и затемнение выше. */
  var modal = null;
  function closeModal() {
    if (!modal) return;
    clearTimeout(modal.slow);
    document.removeEventListener('keydown', modal.esc);
    if (modal.wrap.close) modal.wrap.close(); /* фокус возвращается на «Войти» */
    if (modal.wrap.parentNode) modal.wrap.parentNode.removeChild(modal.wrap);
    document.documentElement.style.overflow = modal.overflow;
    modal.btn.disabled = false;
    modal = null;
  }
  function toWindow() {
    if (!modal) return;
    var url = modal.url, btn = modal.btn;
    closeModal();
    btn.disabled = true;
    openWindow(url, btn, overlayOn);
  }
  /* Сервис, выбранный во фрейме (v4.87), — вся вкладка уходит прямо на него.
     Страницы сервисов во фрейм не пускают, а отдельное окно (так было в 4.86)
     давало лишнее окно: владелец, входя в Портфолио через Telegram, насчитал три.
     Вход всё равно кончается переходом по адресу возврата портала в этой
     вкладке, так что уйти с неё — не потеря. */
  function toService(hint) {
    if (!modal) return;
    var url = modal.url;
    closeModal();
    location.href = url + (url.indexOf('?') === -1 ? '?' : '&') + 'idp_hint=' + hint;
  }
  /* Уже вошёл в SSO (v5.49): фрейм на чужом сайте этого входа не видит — его
     cookie отдельная, — а вся вкладка видит. Там человек войдёт без пароля. */
  function toTab() {
    if (!modal) return;
    var url = modal.url;
    closeModal();
    /* display=page: SSO отличает уход из окна от портала, где окна нет вовсе. */
    location.href = url + (url.indexOf('?') === -1 ? '?' : '&') + 'display=page';
  }
  function openModal(url, btn) {
    closeModal();
    var t = ui.texts || {};
    var dark = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
    /* Сайт под окном размыт заметно (v4.86, было 3px) — как у X: окно входа
       главное на экране, а страница под ним только угадывается. */
    /* Верхний край окна стоит на месте (v5.3.1): по центру окно на каждой
       вкладке входа прыгало вверх-вниз на сотни пикселей — высота у вкладок
       разная (замер в Chrome: вход 830, регистрация 400, «Не помню» 360). */
    var top = Math.max(16, Math.round(innerHeight * 0.08));
    /* <dialog> (v5.49) — в верхнем слое браузера: на портале, где уже открыт
       свой <dialog>, окно входа оказывалось под ним при любом z-index. Заодно
       фокус не уходит на страницу под окном. */
    var native = typeof HTMLDialogElement === 'function' && !!HTMLDialogElement.prototype.showModal;
    var wrap = set(document.createElement(native ? 'dialog' : 'div'), {
      boxSizing: 'border-box', width: '100%', height: '100%', maxWidth: 'none', maxHeight: 'none', margin: '0', border: '0',
      position: 'fixed', inset: '0', zIndex: '2147483646', display: 'flex', flexDirection: 'column',
      alignItems: 'center', justifyContent: 'flex-start', gap: '12px', padding: top + 'px 16px 16px',
      background: 'rgba(10,12,16,.55)', backdropFilter: 'blur(8px)', webkitBackdropFilter: 'blur(8px)'
    });
    wrap.setAttribute('role', 'dialog');
    wrap.setAttribute('aria-modal', 'true');
    wrap.setAttribute('aria-label', t.title || 'Вход');
    var card = set(document.createElement('div'), {
      position: 'relative', width: '100%', maxWidth: '440px', height: Math.min(620, innerHeight - top - 16) + 'px',
      borderRadius: '16px', overflow: 'hidden', background: dark ? '#1b1d22' : '#fff',
      boxShadow: '0 24px 70px rgba(0,0,0,.4)',
      /* Вкладки во фрейме меняют высоту окна (v5.3.1) — плавно, а не рывком. */
      transition: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'none' : 'height .2s ease'
    });
    var frame = set(document.createElement('iframe'), { width: '100%', height: '100%', border: '0', display: 'block' });
    frame.title = t.title || 'Вход';
    /* Ключ устройства (passkey) во фрейме с другого адреса — только с разрешения страницы. */
    frame.setAttribute('allow', 'publickey-credentials-get *');
    frame.src = url + (url.indexOf('?') === -1 ? '?' : '&') + 'display=frame';
    var close = set(document.createElement('button'), {
      position: 'absolute', top: '8px', right: '8px', width: '32px', height: '32px', borderRadius: '50%',
      border: '0', cursor: 'pointer', fontSize: '20px', lineHeight: '32px', padding: '0',
      background: 'rgba(127,127,127,.18)', color: dark ? '#eceef2' : '#16181d'
    });
    close.type = 'button';
    close.textContent = '×';
    close.setAttribute('aria-label', t.close || 'Закрыть');
    close.addEventListener('click', closeModal);
    /* Фрейм молчит — предложить отдельное окно: его открывает только щелчок. */
    var slowBox = set(document.createElement('div'), {
      display: 'none', gap: '10px', alignItems: 'center', flexWrap: 'wrap', justifyContent: 'center',
      color: '#fff', fontFamily: 'system-ui, -apple-system, "Segoe UI", sans-serif', fontSize: '14px'
    });
    var slowText = document.createElement('span');
    slowText.textContent = t.slow || 'Не открывается?';
    var slowBtn = button(t.window || 'Открыть отдельным окном', true);
    slowBtn.addEventListener('click', toWindow);
    slowBox.appendChild(slowText);
    slowBox.appendChild(slowBtn);
    card.appendChild(frame);
    card.appendChild(close);
    wrap.appendChild(card);
    wrap.appendChild(slowBox);
    var esc = function (ev) { if (ev.key === 'Escape') closeModal(); };
    document.addEventListener('keydown', esc);
    wrap.addEventListener('cancel', function (ev) { ev.preventDefault(); closeModal(); });
    /* Щелчок мимо окна закрывает его (v4.77) — как на mangalib: раньше окно
       закрывали только крестик и Esc. Только если и нажатие, и отпускание
       пришлись на затемнение: выделение в поле, отпущенное за краем
       карточки, окно не закрывает. */
    var downOnVeil = false;
    wrap.addEventListener('mousedown', function (ev) { downOnVeil = ev.target === wrap; });
    wrap.addEventListener('click', function (ev) {
      if (ev.target === wrap && downOnVeil) closeModal();
      downOnVeil = false;
    });
    modal = {
      wrap: wrap, card: card, frame: frame, url: url, btn: btn, ready: false, esc: esc, top: top,
      overflow: document.documentElement.style.overflow,
      slow: setTimeout(function () { if (modal && !modal.ready) slowBox.style.display = 'flex'; }, 8000),
      slowBox: slowBox
    };
    document.documentElement.style.overflow = 'hidden';
    document.body.appendChild(wrap);
    if (native) wrap.showModal();
    close.focus();
    /* Появление (v5.49): сайт гаснет, карточка приподнимается. Через
       animate(), а не CSS: таблицу стилей на чужой сайт скрипт не вставляет. */
    if (wrap.animate && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      wrap.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 180, easing: 'ease-out' });
      card.animate([{ transform: 'translateY(12px) scale(.98)' }, { transform: 'none' }],
        { duration: 240, easing: 'cubic-bezier(.2,.8,.2,1)' });
    }
  }

  /* Фрейм говорит с нами только с адреса SSO и только из нашего фрейма. */
  window.addEventListener('message', function (e) {
    if (!modal || e.origin !== issuer || e.source !== modal.frame.contentWindow) return;
    var d = e.data || {};
    if (d.type === 'sso:code' && typeof d.url === 'string' && /^https?:\/\//.test(d.url)) {
      /* Адрес возврата с кодом — колбэк портала; идём по нему всей вкладкой. */
      var url = d.url;
      closeModal();
      location.href = url;
      return;
    }
    if (d.type !== 'sso:frame') return;
    if (d.state === 'ready') {
      modal.ready = true;
      modal.slowBox.style.display = 'none';
      /* Курсор — сразу в поле логина (v5.49): autofocus во фрейме с чужого
         сайта браузер не исполняет, пока фокус не отдаст страница. */
      if (modal.wrap.contains(document.activeElement)) modal.frame.focus();
    } else if (d.state === 'close') {
      closeModal();
    } else if (d.state === 'size' && d.h > 0) {
      /* Окно — по содержимому, от 360px (v4.87; было от 480 и только росло). */
      modal.card.style.height = Math.min(Math.max(d.h, 360), innerHeight - modal.top - 16) + 'px';
    } else if (d.state === 'window') {
      /* В адрес — только имя сервиса из латинских букв. */
      if (d.tab === true) toTab();
      else if (typeof d.social === 'string' && /^[a-z]{2,20}$/.test(d.social)) toService(d.social);
      else toWindow();
    }
  });
  /* CSP портала не пускает фрейм SSO — сразу отдельное окно. */
  document.addEventListener('securitypolicyviolation', function (e) {
    if (modal && !modal.ready && issuer && String(e.blockedURI || '').indexOf(issuer) === 0) toWindow();
  });

  /* Ведёт ли этот адрес ко входу — по списку data-links. Путь — точно,
     параметры из списка — должны быть в адресе, лишние не мешают. */
  function isDoor(url) {
    return url.origin === location.origin && links.some(function (l) {
      var want;
      try { want = new URL(l, location.origin); } catch (err) { return false; }
      if (want.pathname.replace(/\/$/, '') !== url.pathname.replace(/\/$/, '')) return false;
      var ok = true;
      want.searchParams.forEach(function (v, k) { if (url.searchParams.get(k) !== v) ok = false; });
      return ok;
    });
  }
  function doorOf(target) {
    if (!target || !target.closest) return null;
    var btn = target.closest('[data-sso-login]');
    if (btn) return btn;
    var a = links.length ? target.closest('a[href]') : null;
    if (!a || a.hasAttribute('download') || (a.target && a.target !== '_self')) return null;
    try { return isDoor(new URL(a.href, location.href)) ? a : null; } catch (err) { return null; }
  }

  var last = null;
  /* e.currentTarget — кнопка или ссылка, e.href — адрес из ssoLogin(). */
  function start(e) {
    e.preventDefault();
    var btn = e.currentTarget || {};
    /* У ссылки disabled ничего не выключает сам — второй щелчок гасим здесь. */
    if (btn.disabled) return;
    btn.disabled = true;
    last = btn;
    /* Кнопка внутри формы — её поля уходят со стартом входа (v4.72.2). У портала
       POST бывает под CSRF-защитой, токен лежит в скрытом поле формы, а пустой
       POST получал отказ: Архив упёрся в это первым. Только строки — файл
       из случайно попавшего поля на старт входа отправлять незачем. */
    var body = new URLSearchParams();
    var form = btn.hasAttribute && btn.hasAttribute('data-sso-login') ? btn.form || btn.closest('form') : null;
    if (form) {
      new FormData(form).forEach(function (v, k) { if (typeof v === 'string') body.append(k, v); });
    }
    /* Параметры ссылки (v5.49): «/login?to=/banks/x» знает, куда вернуть, лучше нас. */
    var link = e.href || (btn.tagName === 'A' && btn.getAttribute('href')) || '';
    try {
      var url = new URL(link, location.href);
      if (link && url.origin === location.origin) {
        url.searchParams.forEach(function (v, k) { if (!body.has(k)) body.append(k, v); });
      }
    } catch (err) { link = ''; }
    /* Вернуть туда, где человек был. Со страницы входа — нет: вошедшему там делать нечего. */
    if (!body.has('back') && !isDoor(location)) {
      body.append('back', location.pathname + location.search + location.hash);
    }
    /* Настройка и старт — разом: щелчок раньше ответа /portal/ui открывал бы
       не то окно, что выбрал владелец (v5.49). */
    Promise.all([
      fetch(startUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'sso.js' }, body: body })
        .then(function (r) { return r.json(); }),
      ready()
    ])
      .then(function (res) {
        var j = res[0], how = display();
        if (!j.authorize_url) throw new Error('no authorize_url');
        /* Алиас (v4.97): сайт открыт по другому адресу, а портал возвращает
           на основной. Здесь вход не завершится: окно SSO на этой странице
           браузер не покажет, а возврат на основной адрес не найдёт сессию
           входа, оставшуюся тут. Переходим на ту же страницу основного адреса
           и начинаем вход там. Чтобы входить, не уходя с алиаса, порталу —
           список 'aliases' в config.php набора и адрес возврата на алиасе в SSO. */
        var back = '';
        try { back = new URL(new URL(j.authorize_url).searchParams.get('redirect_uri') || '').origin; } catch (err) { /* как было */ }
        if (back && back !== 'null' && back !== location.origin && !e.auto) {
          location.href = back + location.pathname + location.search + '#sso-login';
          return;
        }
        /* Вход, начатый сам после перехода, — без щелчка: отдельное окно
           браузер не откроет, поэтому вместо него страница. */
        if (how === 'page' || isMobile() || (e.auto && how !== 'popup')) { location.href = j.authorize_url; return; }
        if (how === 'popup' && issuer) { openModal(j.authorize_url, btn); return; }
        openWindow(j.authorize_url, btn, how === 'window' && overlayOn);
      })
      .catch(function () {
        btn.disabled = false;
        location.href = link && link.charAt(0) !== '#' ? link : startUrl;
      });
  }
  /* Для своего кода портала: ssoLogin() или ssoLogin('/login?back=/cart') —
     адрес берётся как у ссылки: его параметры и запасной путь. */
  window.ssoLogin = function (href) {
    start({ preventDefault: function () {}, currentTarget: null, href: href || '' });
  };

  window.addEventListener('message', function (e) {
    /* Источник проверяем первым. Сообщение приходит со страницы-заглушки
       колбэка, а она живёт на самом портале — значит origin обязан совпадать
       с нашим. Без этой строки сообщение принималось от кого угодно: любой
       фрейм или окно, дотянувшееся до этой страницы, могло увести её по
       data-done или гонять перезагрузку. Данных в сообщении нет, но
       навигация по чужой команде — уже слишком много. */
    if (e.origin !== location.origin) return;
    if (!e.data || e.data.type !== 'sso:done') return;
    hideVeil();
    if (reloadOn === 'reload') location.reload();
    else location.href = reloadOn;
  });

  /* Один слушатель на документ (v5.49), а не по одному на кнопку: ловит и то,
     что появилось после загрузки. На погружении — раньше скриптов сайта,
     которые увели бы ссылку своим переходом. Ctrl, средняя кнопка — «открыть
     в новой вкладке»: ссылку не трогаем. */
  document.addEventListener('click', function (e) {
    if (e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var btn = doorOf(e.target);
    if (btn) start({ preventDefault: function () { e.preventDefault(); }, currentTarget: btn });
  }, true);

  /* «Назад» со страницы входа отдаёт эту страницу из памяти, какой она была, —
     с выключенной кнопкой «Войти» (v5.49). */
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && last) last.disabled = false;
  });

  function bind() {
    var buttons = document.querySelectorAll('[data-sso-login]');
    /* Метка «кнопка живая»: по ней порталы узнают, что скрипт загрузился. */
    buttons.forEach(function (btn) { btn.dataset.ssoBound = '1'; });
    var first = buttons[0] || Array.prototype.filter.call(links.length ? document.links : [], doorOf)[0];
    /* Настройку спрашиваем, только если есть чем входить: вошедшему она не нужна. */
    if (!first) return;
    /* Пришли с алиаса за входом (#sso-login) — продолжаем, когда настройка здесь. */
    var asked = ready();
    if (location.hash === '#sso-login') {
      try { history.replaceState(null, '', location.pathname + location.search); } catch (err) { /* останется в адресе */ }
      asked.then(function () { start({ preventDefault: function () {}, currentTarget: first, auto: true }); });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind);
  else bind();
})();
