/* PMS Pretty Recipes — settings page without page reloads: tabs and forms load in place, with Back/Forward.
   Any failure falls back to normal navigation, so nothing depends on this script. */
(function () {
  'use strict';
  var root = document.querySelector('.pmsrp-admin');
  if (!root || !window.fetch || !window.DOMParser || !window.history.pushState) return;
  var cache = {}, controller = null;

  function clean(url) {
    try {
      var u = new URL(url, location.href);
      ['saved', 'pmsrp_pro'].forEach(function (k) { u.searchParams.delete(k); });
      return u.toString();
    } catch (e) { return url; }
  }
  function swap(html, url, push, focus) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var layout = doc.querySelector('.pmsrp-admin__layout');
    if (!layout) { location.href = url; return; }
    root.querySelector('.pmsrp-admin__layout').replaceWith(layout);
    var notices = doc.querySelector('.pmsrp-admin__notices'), mine = root.querySelector('.pmsrp-admin__notices');
    if (notices && mine) mine.replaceWith(notices);
    if (doc.title) document.title = doc.title;
    if (push) history.pushState({ pmsrp: 1 }, '', clean(url));
    else history.replaceState({ pmsrp: 1 }, '', clean(url));
    document.dispatchEvent(new CustomEvent('pmsrp:panel'));
    if (focus) {
      var target = root.querySelector('.pmsrp-panel');
      if (target) { target.setAttribute('tabindex', '-1'); target.focus({ preventScroll: true }); }
    }
  }
  function get(url) {
    if (cache[url] && Date.now() - cache[url].at < 15000) return cache[url].promise;
    var promise = fetch(url, { credentials: 'same-origin', headers: { 'X-PMSRP-Panel': '1' } }).then(function (r) {
      if (!r.ok) throw new Error('http');
      return r.text();
    });
    cache[url] = { at: Date.now(), promise: promise };
    promise.catch(function () { delete cache[url]; });
    return promise;
  }
  function open(url, push) {
    root.classList.add('is-loading');
    get(url).then(function (html) { swap(html, url, push, true); })
      .catch(function () { location.href = url; })
      .then(function () { root.classList.remove('is-loading'); delete cache[url]; });
  }

  root.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('.pmsrp-tabs a') : null;
    if (!a || e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
    e.preventDefault();
    open(a.href, true);
  });
  // Prefetch the tab the pointer is heading to: switching then feels instant.
  ['mouseover', 'focusin', 'touchstart'].forEach(function (type) {
    root.addEventListener(type, function (e) {
      var a = e.target.closest ? e.target.closest('.pmsrp-tabs a:not(.is-active)') : null;
      if (a) get(a.href);
    }, { passive: true });
  });
  window.addEventListener('popstate', function () { open(location.href, false); });

  root.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented || !form.matches('form[method="post"][action*="admin-post.php"]') || form.dataset.pmsrpNative) return;
    e.preventDefault();
    var data = new FormData(form);
    if (e.submitter && e.submitter.name) data.append(e.submitter.name, e.submitter.value || '');
    var buttons = form.querySelectorAll('button, input[type=submit]');
    buttons.forEach(function (b) { b.disabled = true; });
    root.classList.add('is-loading');
    cache = {};
    if (controller) controller.abort();
    controller = typeof AbortController === 'function' ? new AbortController() : null;
    // A field named "action" shadows form.action, so read the attribute.
    fetch(new URL(form.getAttribute('action'), location.href).toString(), { method: 'POST', body: data, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.text().then(function (html) { return [html, r.url]; }); })
      .then(function (res) { swap(res[0], res[1], false, false); var n = root.querySelector('.pmsrp-panel .notice, .pmsrp-admin__notices .notice'); if (n) n.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        form.dataset.pmsrpNative = '1';
        buttons.forEach(function (b) { b.disabled = false; });
        form.submit();
      })
      .then(function () { root.classList.remove('is-loading'); });
  });

  // File fields in PMS style: show the chosen file name next to the button.
  document.addEventListener('change', function (e) {
    var input = e.target;
    if (!input || input.type !== 'file' || !input.closest) return;
    var box = input.closest('[data-pmsrp-file]');
    var name = box ? box.querySelector('[data-pmsrp-file-name]') : null;
    if (name) name.textContent = input.files && input.files.length ? input.files[0].name : name.getAttribute('data-empty');
  });

  // Colour swatches: the code next to the dot follows the picked colour.
  document.addEventListener('input', function (e) {
    var input = e.target;
    if (!input || input.type !== 'color' || !input.closest) return;
    var code = input.closest('.pmsrp-swatch') ? input.closest('.pmsrp-swatch').querySelector('[data-pmsrp-hex]') : null;
    if (code) code.textContent = String(input.value).toUpperCase();
  });
})();
