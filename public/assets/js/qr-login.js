/* SSO · Вход по QR-коду (v5.13). Кнопка на /login: код на экране, телефон
   подтверждает, страница раз в две секунды спрашивает, подтвердили ли. */
(function () {
  'use strict';

  function L(key, fallback) {
    return (window.ssoI18n && window.ssoI18n[key]) || fallback;
  }
  function csrf() {
    var el = document.querySelector('input[name=_csrf]');
    return el ? el.value : '';
  }
  function post(url, fields) {
    var fd = new FormData();
    fd.append('_csrf', csrf());
    Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) {
        if (!/json/.test(r.headers.get('Content-Type') || '')) throw new Error('not json');
        return r.json();
      });
  }

  var timer = null;

  function stop() { if (timer) { clearTimeout(timer); timer = null; } }

  function start(btn) {
    var panel = document.querySelector('[data-qr-panel]');
    var box = panel && panel.querySelector('[data-qr-code]');
    var status = panel && panel.querySelector('[data-qr-status]');
    if (!panel || !box) return;
    stop();
    btn.disabled = true;
    post('/login/qr').then(function (j) {
      btn.disabled = false;
      if (!j.ok || !j.url) { status.textContent = j.error || L('qrFailed', 'Не получилось — попробуйте ещё раз.'); return; }
      box.innerHTML = '';
      box.classList.remove('is-stale');
      box.setAttribute('data-qr', j.url);
      if (window.ssoDrawQr) window.ssoDrawQr(box);
      panel.hidden = false;
      btn.setAttribute('aria-expanded', 'true');
      var until = Date.now() + (j.ttl || 120) * 1000;
      poll(btn, box, status, until);
    }).catch(function () {
      btn.disabled = false;
      status.textContent = L('qrFailed', 'Не получилось — попробуйте ещё раз.');
    });
  }

  /* Код устарел или отклонён: гасим его и возвращаем кнопку — новый код
     только по нажатию, страница, забытая во вкладке, токены не плодит. */
  function stale(btn, box, status, msg) {
    stop();
    box.classList.add('is-stale');
    status.textContent = msg;
    /* v5.21: кнопка — значок в ряду способов; подпись меняется в подсказке. */
    var again = L('qrRefresh', 'Показать новый код');
    btn.setAttribute('aria-expanded', 'false');
    btn.setAttribute('aria-label', again);
    btn.title = again;
  }

  function poll(btn, box, status, until) {
    timer = setTimeout(function () {
      if (!document.body.contains(box)) { stop(); return; }   // ушли с экрана без перезагрузки
      var remember = document.querySelector('input[name=remember]');
      post('/login/qr/poll', { remember: remember && remember.checked ? '1' : '' }).then(function (j) {
        if (j.status === 'ok' && j.redirect) {
          stop();
          (window.ssoGo || function (u) { location.href = u; })(j.redirect);
          return;
        }
        if (j.status === 'gone') { stale(btn, box, status, j.error || L('qrGone', 'Код отклонён или устарел. Покажите новый.')); return; }
        if (Date.now() > until) { stale(btn, box, status, L('qrStale', 'Код устарел.')); return; }
        poll(btn, box, status, until);
      }).catch(function () { poll(btn, box, status, until); });
    }, 2000);
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-qr-login]');
    if (btn) start(btn);
  });
})();
