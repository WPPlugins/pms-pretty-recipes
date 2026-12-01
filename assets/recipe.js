/* PMS Pretty Recipes — public card: servings, units, checklists, cook mode, timers, sharing and reviews.
   State lives only in this page (no storage, no cookies). Without JavaScript the card shows the recipe as written. */
(function () {
  'use strict';
  var cfg = window.PMSRPRecipe || {};
  var t = cfg.i18n || {};
  var G = 28.349523125, FLOZ = 29.5735295625;

  function format(s) {
    var args = Array.prototype.slice.call(arguments, 1), i = 0;
    return String(s || '').replace(/%(?:(\d+)\$)?[sd]/g, function (m, pos) { return String(args[pos ? pos - 1 : i++]); });
  }
  function num(n) {
    var r = Math.round(n * 100) / 100;
    var out = (Math.abs(r - Math.round(r)) < 0.005 ? String(Math.round(r)) : String(r));
    return cfg.decimal && cfg.decimal !== '.' ? out.replace('.', cfg.decimal) : out;
  }
  function copy(text, done, prompt) {
    var fallback = function () { window.prompt(prompt, text); };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function card(root) {
    var node = root.querySelector('[data-pmsrp-data]');
    if (!node) return;
    var d;
    try { d = JSON.parse(node.textContent); } catch (e) { return; }
    var state = { servings: d.servings, unit: d.system, timers: {}, wake: null, cook: false };

    function quantity(row) {
      if (!row.n || (state.servings === d.servings && state.unit === d.system)) return [row.a, row.u].filter(Boolean).join(' ');
      var unit = row.u, values = row.n.map(function (x) { return x * state.servings / d.servings; });
      if (state.unit !== d.system && row.m) {
        var mass = row.m[0] === 'mass', base = values.map(function (x) { return x * row.m[1]; });
        if (state.unit === 'us') { values = base.map(function (x) { return x / (mass ? G : FLOZ); }); unit = mass ? 'oz' : 'fl oz'; }
        else {
          var big = Math.max.apply(null, base) >= 1000;
          values = base.map(function (x) { return big ? x / 1000 : x; });
          unit = mass ? (big ? 'kg' : 'g') : (big ? 'l' : 'ml');
        }
      }
      return values.map(num).join('–') + (unit ? ' ' + unit : '');
    }

    function paint() {
      root.querySelectorAll('[data-pmsrp-row]').forEach(function (li) {
        var row = d.rows[li.getAttribute('data-pmsrp-row')], q = li.querySelector('[data-pmsrp-qty]');
        if (row && q) q.textContent = quantity(row);
      });
      var out = root.querySelector('[data-pmsrp-servings-value]');
      if (out) out.textContent = num(state.servings);
      root.querySelectorAll('[data-pmsrp-unit]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-pmsrp-unit') === state.unit)); });
      count();
    }

    function count() {
      var boxes = root.querySelectorAll('[data-pmsrp-have]'), have = 0;
      boxes.forEach(function (b) { if (b.checked) have++; });
      var el = root.querySelector('[data-pmsrp-count]');
      if (el) el.textContent = have ? format(t.ready, have, boxes.length) : format(t.total, boxes.length);
    }

    function clock(seconds) { return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'); }
    function timers() {
      root.querySelectorAll('[data-pmsrp-timer]').forEach(function (b) {
        var id = b.getAttribute('data-pmsrp-timer'), end = state.timers[id];
        var left = end ? Math.max(0, Math.ceil((end - Date.now()) / 1000)) : null;
        b.textContent = left === null ? format(t.start, clock(d.timers[id] || 0)) : (left === 0 ? t.done : format(t.running, clock(left)));
        b.classList.toggle('is-running', left !== null && left > 0);
        b.classList.toggle('is-done', left === 0);
      });
    }

    function wake() {
      if (!('wakeLock' in navigator)) return;
      if (state.cook && document.visibilityState === 'visible') {
        if (!state.wake || state.wake.released) navigator.wakeLock.request('screen').then(function (l) { state.wake = l; }).catch(function () {});
      } else if (state.wake) { state.wake.release().catch(function () {}); state.wake = null; }
    }

    root.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b || !root.contains(b)) return;
      if (b.hasAttribute('data-pmsrp-servings')) {
        state.servings = Math.min(1000, Math.max(0.25, Math.round((state.servings + Number(b.getAttribute('data-pmsrp-servings'))) * 100) / 100));
        if (state.servings < 1 && Number(b.getAttribute('data-pmsrp-servings')) > 0) state.servings = 1;
        paint();
      } else if (b.hasAttribute('data-pmsrp-unit')) {
        state.unit = b.getAttribute('data-pmsrp-unit'); paint();
      } else if (b.hasAttribute('data-pmsrp-done')) {
        var step = b.closest('.pmsrp-step'), done = !step.classList.contains('is-done');
        step.classList.toggle('is-done', done); b.setAttribute('aria-pressed', String(done));
      } else if (b.hasAttribute('data-pmsrp-timer')) {
        var id = b.getAttribute('data-pmsrp-timer');
        if (state.timers[id]) delete state.timers[id]; else state.timers[id] = Date.now() + (d.timers[id] || 0) * 1000;
        timers();
      } else if (b.hasAttribute('data-pmsrp-cook')) {
        state.cook = !state.cook;
        root.classList.toggle('is-cooking', state.cook);
        b.setAttribute('aria-pressed', String(state.cook));
        b.textContent = state.cook ? t.cookOn : t.cookOff;
        wake();
      } else if (b.hasAttribute('data-pmsrp-video-play')) {
        // The player (and any request to the video service) starts only now.
        var box = b.closest('[data-pmsrp-video]'), src = box.getAttribute('data-src'), player;
        if (box.getAttribute('data-pmsrp-video') === 'file') {
          player = document.createElement('video');
          player.controls = true; player.autoplay = true; player.playsInline = true; player.src = src;
        } else {
          player = document.createElement('iframe');
          player.src = src; player.title = b.getAttribute('aria-label') || '';
          player.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'; player.allowFullscreen = true;
          player.referrerPolicy = 'strict-origin-when-cross-origin';
        }
        player.className = 'pmsrp-video__player';
        b.replaceWith(player);
        var note = box.querySelector('.pmsrp-video__note');
        if (note) note.remove();
        if (player.focus) player.focus();
      } else if (b.hasAttribute('data-pmsrp-print')) {
        window.print();
      } else if (b.hasAttribute('data-pmsrp-share')) {
        copy(d.url, function () { flash(b, t.linkCopied); }, t.linkPrompt);
      } else if (b.hasAttribute('data-pmsrp-copy')) {
        var lines = [];
        root.querySelectorAll('[data-pmsrp-row]').forEach(function (li) {
          var row = d.rows[li.getAttribute('data-pmsrp-row')];
          if (row) lines.push([quantity(row), row.name, row.notes].filter(Boolean).join(' '));
        });
        copy(lines.join('\n'), function () { flash(b, t.copied); }, t.copyPrompt);
      }
    });
    root.addEventListener('change', function (e) {
      if (e.target.matches('[data-pmsrp-have]')) { e.target.closest('li').classList.toggle('is-have', e.target.checked); count(); }
    });

    function flash(button, text) {
      var old = button.getAttribute('data-label') || button.textContent;
      button.setAttribute('data-label', old);
      button.textContent = text + ' ✓';
      setTimeout(function () { button.textContent = old; }, 1800);
    }

    var form = root.querySelector('[data-pmsrp-review]');
    if (form) form.addEventListener('submit', function (e) {
      e.preventDefault();
      var status = form.querySelector('[data-pmsrp-review-status]'), send = form.querySelector('button[type=submit]');
      var score = form.querySelector('input[name=score]:checked');
      if (!score) { status.textContent = t.pickStars; return; }
      var body = { score: Number(score.value), body: form.elements.body.value, tags: Array.prototype.map.call(form.querySelectorAll('input[name=tags]:checked'), function (i) { return i.value; }) };
      if (form.elements.name) body.name = form.elements.name.value;
      if (form.elements.email) body.email = form.elements.email.value;
      var headers = { 'Content-Type': 'application/json' };
      if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
      send.disabled = true; status.textContent = t.sending;
      fetch(cfg.rest + d.id + '/rating', { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(body) })
        .then(function (r) { return r.json().then(function (out) { if (!r.ok) throw new Error(out && out.message ? out.message : t.failed); return out; }); })
        .then(function (out) {
          if (out.state === 'published') { window.location.reload(); return; }
          form.reset(); status.textContent = t.pending; send.disabled = false;
        })
        .catch(function (err) { status.textContent = err.message || t.failed; send.disabled = false; });
    });

    // Review pages: load the next page in place (the links also work without JavaScript).
    var pages = root.querySelector('[data-pmsrp-reviews-pages]');
    if (pages) pages.addEventListener('click', function (e) {
      var a = e.target.closest ? e.target.closest('a[data-page]') : null;
      if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
      e.preventDefault();
      var list = root.querySelector('[data-pmsrp-reviews-list]'), n = Number(a.getAttribute('data-page'));
      pages.setAttribute('aria-busy', 'true');
      fetch(cfg.rest + d.id + '/reviews?page=' + n, { credentials: 'same-origin' })
        .then(function (r) { if (!r.ok) throw new Error('reviews'); return r.json(); })
        .then(function (out) {
          var el = function (tag, cls, text) { var x = document.createElement(tag); if (cls) x.className = cls; if (text !== undefined) x.textContent = text; return x; };
          var meta = function (item) {
            var p = el('p', 'pmsrp-reviews__meta');
            p.appendChild(el('strong', '', item.name));
            if (item.score) { p.appendChild(document.createTextNode(' ')); var st = el('span', 'pmsrp-stars', '★★★★★'.slice(0, item.score) + '☆☆☆☆☆'.slice(0, 5 - item.score)); st.setAttribute('aria-label', (t.stars || [])[item.score] || ''); p.appendChild(st); }
            p.appendChild(document.createTextNode(' '));
            p.appendChild(el('time', '', item.date));
            return p;
          };
          var text = function (value) { var p = el('p'); value.split('\n').forEach(function (line, i) { if (i) p.appendChild(document.createElement('br')); p.appendChild(document.createTextNode(line)); }); return p; };
          list.textContent = '';
          out.items.forEach(function (item) {
            var li = el('li'); li.id = 'comment-' + item.id;
            li.appendChild(meta(item));
            if (item.tags && item.tags.length) li.appendChild(el('p', 'pmsrp-reviews__tags', item.tags.join(' · ')));
            li.appendChild(text(item.text));
            (item.replies || []).forEach(function (r) { var box = el('div', 'pmsrp-reviews__reply'); box.appendChild(meta(r)); box.appendChild(text(r.text)); li.appendChild(box); });
            list.appendChild(li);
          });
          // Rebuild the page numbers: 1 … n-1 n n+1 … last.
          var cur = out.page, last = out.pages, base = a.href.split('#')[0], hash = a.hash;
          var href = function (k) { var u = new URL(base, window.location.href); if (k > 1) u.searchParams.set('pmsrp_rp', k); else u.searchParams.delete('pmsrp_rp'); return u.toString() + hash; };
          var link = function (k, label, cls, aria) { var x = el('a', 'pmsrp-reviews__page' + (cls ? ' ' + cls : ''), label); x.href = href(k); x.setAttribute('data-page', k); x.rel = 'nofollow'; if (aria) x.setAttribute('aria-label', aria); return x; };
          pages.textContent = '';
          if (cur > 1) pages.appendChild(link(cur - 1, '‹', 'pmsrp-reviews__page--prev', t.newer));
          var show = [1, cur - 1, cur, cur + 1, last].filter(function (k, i, all) { return k >= 1 && k <= last && all.indexOf(k) === i; }).sort(function (x, y) { return x - y; }), prev = 0;
          show.forEach(function (k) {
            if (prev && k > prev + 1) { var g = el('span', 'pmsrp-reviews__gap', '…'); g.setAttribute('aria-hidden', 'true'); pages.appendChild(g); }
            if (k === cur) { var c = el('span', 'pmsrp-reviews__page is-current', String(k)); c.setAttribute('aria-current', 'page'); pages.appendChild(c); }
            else pages.appendChild(link(k, String(k), '', (t.page || '%d').replace('%d', k)));
            prev = k;
          });
          if (cur < last) pages.appendChild(link(cur + 1, '›', 'pmsrp-reviews__page--next', t.older));
          try { window.history.replaceState(window.history.state, '', href(cur)); } catch (err) {}
          list.focus({ preventScroll: true });
          var top = list.getBoundingClientRect().top;
          if (top < 0 || top > window.innerHeight * 0.6) list.scrollIntoView({ behavior: 'smooth', block: 'start' });
        })
        .catch(function () { window.location.href = a.href; })
        .then(function () { pages.removeAttribute('aria-busy'); });
    });

    var tick = setInterval(timers, 1000);
    document.addEventListener('visibilitychange', function () { wake(); timers(); });
    window.addEventListener('pagehide', function () { clearInterval(tick); if (state.wake) state.wake.release().catch(function () {}); }, { once: true });
    root.classList.add('is-ready');
    paint();
    timers();
  }

  function init() { document.querySelectorAll('[data-pmsrp-recipe]').forEach(card); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();

  // Printed recipes show every answer: closed questions open for the print and close again afterwards.
  var printOpened = [];
  window.addEventListener('beforeprint', function () {
    document.querySelectorAll('.pmsrp-faq details:not([open])').forEach(function (d) { d.open = true; printOpened.push(d); });
  });
  window.addEventListener('afterprint', function () {
    printOpened.forEach(function (d) { d.open = false; });
    printOpened = [];
  });
})();
