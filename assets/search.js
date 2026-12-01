/* PMS Pretty Recipes — recipe search with suggestions while typing. No dependencies; the form works without it. */
(function () {
  'use strict';
  var cfg = window.PMSRPSearch;
  if (!cfg || !window.fetch) return;
  var t = cfg.i18n || {};

  function plural(forms, n) {
    // The server sends the translated sentence for each possible number.
    return forms && forms[n] ? forms[n] : String(n);
  }

  function setup(root) {
    if (root.getAttribute('data-ready')) return;
    root.setAttribute('data-ready', '1');
    var form = root.querySelector('form');
    var input = root.querySelector('.pmsrp-search__input');
    var panel = root.querySelector('.pmsrp-search__panel');
    var list = root.querySelector('.pmsrp-search__list');
    var status = root.querySelector('.pmsrp-search__status');
    var max = parseInt(root.getAttribute('data-suggestions'), 10) || 6;
    var cache = {};
    var timer = 0, controller = null, active = -1, last = '';

    function options() { return list.querySelectorAll('[role="option"]'); }

    function close() {
      panel.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      active = -1;
    }

    function open() {
      panel.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    }

    function highlight(i) {
      var all = options();
      if (!all.length) return;
      active = (i + all.length) % all.length;
      for (var k = 0; k < all.length; k++) all[k].setAttribute('aria-selected', k === active ? 'true' : 'false');
      input.setAttribute('aria-activedescendant', all[active].id);
      all[active].scrollIntoView({ block: 'nearest' });
    }

    function option(id, href, content) {
      var li = document.createElement('li');
      li.id = id;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', 'false');
      li.className = 'pmsrp-search__option';
      var a = document.createElement('a');
      a.href = href;
      a.tabIndex = -1;
      a.className = 'pmsrp-search__link';
      content(a);
      li.appendChild(a);
      return li;
    }

    function text(tag, cls, value) {
      var node = document.createElement(tag);
      node.className = cls;
      node.textContent = value;
      return node;
    }

    function show(q, data) {
      list.textContent = '';
      active = -1;
      var items = (data && data.items) || [];
      var base = input.id + '-opt-';
      if (!items.length) {
        var empty = document.createElement('li');
        empty.className = 'pmsrp-search__empty';
        empty.textContent = t.none || '';
        list.appendChild(empty);
        status.textContent = t.none || '';
        open();
        return;
      }
      items.forEach(function (item, i) {
        list.appendChild(option(base + i, item.url, function (a) {
          if (item.image) {
            var img = document.createElement('img');
            img.src = item.image;
            img.alt = '';
            img.width = 48;
            img.height = 48;
            img.loading = 'lazy';
            img.className = 'pmsrp-search__thumb';
            a.appendChild(img);
          } else {
            a.appendChild(text('span', 'pmsrp-search__thumb pmsrp-search__thumb--empty', ''));
          }
          var body = document.createElement('span');
          body.className = 'pmsrp-search__text';
          body.appendChild(text('span', 'pmsrp-search__title', item.title));
          var meta = [];
          if (item.dish) meta.push(item.dish);
          if (item.time) meta.push(item.time);
          var line = document.createElement('span');
          line.className = 'pmsrp-search__meta';
          if (item.rating && item.rating.count) {
            var stars = text('span', 'pmsrp-search__stars', '★ ' + item.rating.label);
            stars.setAttribute('aria-label', (t.ratings || '') + ' ' + item.rating.label + '/5');
            line.appendChild(stars);
          }
          if (meta.length) line.appendChild(document.createTextNode(meta.join(' · ')));
          if (line.childNodes.length) body.appendChild(line);
          a.appendChild(body);
        }));
      });
      list.appendChild(option(base + 'all', data.all, function (a) {
        a.className += ' pmsrp-search__all';
        a.textContent = (t.all || '%s').replace('%s', q);
      }));
      status.textContent = plural(t.count, items.length);
      open();
    }

    function fetchFor(q) {
      if (cache[q]) { show(q, cache[q]); return; }
      if (controller) controller.abort();
      controller = window.AbortController ? new AbortController() : null;
      root.classList.add('is-loading');
      var url = cfg.endpoint + (cfg.endpoint.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q) + '&n=' + max;
      fetch(url, { credentials: 'omit', signal: controller ? controller.signal : undefined, headers: { Accept: 'application/json' } })
        .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
        .then(function (data) {
          cache[q] = data;
          if (input.value.trim() === q) show(q, data);
        })
        .catch(function (e) { if (!e || e.name !== 'AbortError') close(); })
        .then(function () { root.classList.remove('is-loading'); });
    }

    input.addEventListener('input', function () {
      var q = input.value.trim();
      clearTimeout(timer);
      if (q.length < 2) { last = ''; list.textContent = ''; status.textContent = ''; close(); return; }
      if (q === last) return;
      timer = setTimeout(function () { last = q; fetchFor(q); }, 180);
    });

    input.addEventListener('keydown', function (e) {
      var all = options();
      if (e.key === 'ArrowDown') {
        if (panel.hidden && input.value.trim().length >= 2) { fetchFor(input.value.trim()); return; }
        e.preventDefault(); highlight(active + 1);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault(); highlight(active - 1);
      } else if (e.key === 'Enter' && active >= 0 && all[active]) {
        e.preventDefault();
        window.location.href = all[active].querySelector('a').href;
      } else if (e.key === 'Escape') {
        if (!panel.hidden) { e.preventDefault(); close(); } else { input.value = ''; }
      }
    });

    input.addEventListener('focus', function () {
      if (list.childNodes.length && input.value.trim().length >= 2) open();
    });

    list.addEventListener('mousemove', function (e) {
      var li = e.target.closest && e.target.closest('[role="option"]');
      if (!li) return;
      var all = options();
      for (var k = 0; k < all.length; k++) if (all[k] === li && k !== active) highlight(k);
    });

    document.addEventListener('click', function (e) {
      if (!root.contains(e.target)) close();
    });

    form.addEventListener('submit', function (e) {
      if (!input.value.trim()) { e.preventDefault(); input.focus(); }
    });
  }

  function init() {
    var roots = document.querySelectorAll('[data-pmsrp-search]');
    for (var i = 0; i < roots.length; i++) setup(roots[i]);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
