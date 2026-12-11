/* SSO · Сканер QR-кода в кабинете (v5.14). Камера читает код с экрана входа
   компьютера и отдаёт прочитанное форме: проверяет и открывает сервер.
   Распознаёт встроенный BarcodeDetector, где он есть (Android); иначе —
   jsqr.js, он грузится только тогда (iPhone). */
(function () {
  'use strict';

  var root = document.querySelector('[data-qr-scan]');
  if (!root) return;
  var video = root.querySelector('[data-qr-scan-video]');
  var btn = root.querySelector('[data-qr-scan-start]');
  var status = root.querySelector('[data-qr-scan-status]');
  var form = document.querySelector('[data-qr-scan-form]');
  var stream = null;
  var timer = null;
  var canvas = null;

  function L(key, fallback) {
    return (window.ssoI18n && window.ssoI18n[key]) || fallback;
  }
  function say(text) { if (status) status.textContent = text; }

  function stop() {
    if (timer) { clearTimeout(timer); timer = null; }
    if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
  }

  function loadJsQr() {
    if (window.jsQR) return Promise.resolve(window.jsQR);
    return new Promise(function (ok, fail) {
      var s = document.createElement('script');
      s.src = root.getAttribute('data-jsqr');
      s.onload = function () { window.jsQR ? ok(window.jsQR) : fail(new Error('jsQR')); };
      s.onerror = fail;
      document.head.appendChild(s);
    });
  }

  /* Функция «кадр → текст или null». Встроенный детектор быстрее и бережёт
     батарею, но знает QR не везде — спрашиваем, а не верим наличию. */
  function makeReader() {
    if ('BarcodeDetector' in window && window.BarcodeDetector.getSupportedFormats) {
      return window.BarcodeDetector.getSupportedFormats().then(function (f) {
        if (f.indexOf('qr_code') < 0) throw new Error('no qr');
        var d = new window.BarcodeDetector({ formats: ['qr_code'] });
        return function () {
          return d.detect(video).then(function (c) { return c.length ? c[0].rawValue : null; });
        };
      }).catch(fallback);
    }
    return fallback();
  }
  function fallback() {
    return loadJsQr().then(function (jsQR) {
      canvas = canvas || document.createElement('canvas');
      var ctx = canvas.getContext('2d', { willReadFrequently: true });
      return function () {
        var w = video.videoWidth, h = video.videoHeight;
        if (!w || !h) return Promise.resolve(null);
        /* Кадр уменьшаем до 640 по длинной стороне: код на экране крупный,
           а полный кадр камеры телефона jsQR разбирает заметно дольше. */
        var k = Math.min(1, 640 / Math.max(w, h));
        canvas.width = Math.round(w * k); canvas.height = Math.round(h * k);
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var r = jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
        return Promise.resolve(r && r.data ? r.data : null);
      };
    });
  }

  function found(text) {
    stop();
    say(L('qrScanFound', 'Код прочитан, открываем…'));
    var input = form && form.querySelector('[name=code]');
    if (!input) return;
    input.value = text;
    form.submit();
  }

  function loop(read) {
    read().then(function (text) {
      if (!stream) return;
      if (text) { found(text); return; }
      timer = setTimeout(function () { loop(read); }, 250);
    }).catch(function () {
      if (stream) timer = setTimeout(function () { loop(read); }, 500);
    });
  }

  function start() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      say(L('qrScanNoCamera', 'Камера здесь недоступна. Вставьте ссылку из-под кода ниже.'));
      return;
    }
    stop();
    btn.disabled = true;
    say(L('qrScanStarting', 'Включаем камеру…'));
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
      .then(function (s) {
        stream = s;
        video.srcObject = s;
        video.hidden = false;
        btn.hidden = true;
        return video.play();
      })
      .then(makeReader)
      .then(function (read) {
        say(L('qrScanAim', 'Держите код в рамке.'));
        loop(read);
      })
      .catch(function () {
        stop();
        video.hidden = true;
        btn.hidden = false;
        btn.disabled = false;
        say(L('qrScanDenied', 'Нет доступа к камере. Разрешите его в настройках или вставьте ссылку ниже.'));
      });
  }

  btn.addEventListener('click', start);
  window.addEventListener('pagehide', stop);
  /* Человек открыл сканер, чтобы сканировать: камеру включаем сразу,
     кнопка остаётся для повтора, если доступ не дали. */
  start();
})();
