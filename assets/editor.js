/* PMS Pretty Recipes — recipe card editor: repeatable rows, timers, step images and the ingredient library picker. */
(function () {
  'use strict';
  var __ = (window.wp && wp.i18n && wp.i18n.__) || function (s) { return s; };
  var config = window.PMSRPEditor || {};

  function el(tag, attrs, text) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  }

  /* ---------- Ingredient picker: chips + search, the select stays the submitted field ---------- */
  function picker(select) {
    if (select.dataset.pmsrpReady) return;
    select.dataset.pmsrpReady = '1';
    select.hidden = true;
    var wrap = el('div', { class: 'pmsrp-picker' });
    var chips = el('ul', { class: 'pmsrp-chips', 'aria-live': 'polite' });
    var input = el('input', { type: 'search', class: 'pmsrp-picker-input', autocomplete: 'off', placeholder: __('Search the library…', 'pms-pretty-recipes'), 'aria-label': __('Search the ingredient library', 'pms-pretty-recipes'), role: 'combobox', 'aria-expanded': 'false', maxlength: '200' });
    var list = el('ul', { class: 'pmsrp-results', role: 'listbox', hidden: '' });
    var listId = 'pmsrp-results-' + uuid();
    list.id = listId;
    input.setAttribute('aria-controls', listId);
    wrap.append(chips, input, list);
    select.after(wrap);
    var timer = null, controller = null, active = -1, page = 1, query = '';

    function renderChips() {
      chips.replaceChildren();
      Array.prototype.forEach.call(select.options, function (option) {
        if (!option.selected) return;
        var li = el('li', { class: 'pmsrp-chip' }, option.textContent);
        var remove = el('button', { type: 'button', 'aria-label': __('Remove', 'pms-pretty-recipes') + ' ' + option.textContent }, '×');
        remove.addEventListener('click', function () { option.remove(); renderChips(); input.focus(); });
        li.append(remove);
        chips.append(li);
      });
    }

    function add(id, name) {
      var existing = Array.prototype.find.call(select.options, function (o) { return o.value === String(id); });
      if (existing) existing.selected = true;
      else select.append(new Option(name, String(id), true, true));
      var row = select.closest('[data-pmsrp-row="ingredient"]');
      var visible = row && row.querySelector('input[name$="[name]"]');
      if (visible && !visible.value) visible.value = name;
      input.value = '';
      close();
      renderChips();
    }

    function close() { list.hidden = true; list.replaceChildren(); input.setAttribute('aria-expanded', 'false'); active = -1; }

    function option(label, handler, extra) {
      var li = el('li', { role: 'option', id: listId + '-' + list.children.length, class: extra || '' }, label);
      li.addEventListener('mousedown', function (e) { e.preventDefault(); handler(); });
      li._pick = handler;
      list.append(li);
    }

    function show(data, append) {
      if (!append) list.replaceChildren();
      (data.items || []).forEach(function (item) { option(item.name, function () { add(item.id, item.name); }); });
      if (data.more) option(__('Show more results', 'pms-pretty-recipes'), function () { search(query, page + 1); }, 'pmsrp-more');
      if (!data.exact && query && data.can_create && config.canCreate && config.post) {
        option(__('Add to the library:', 'pms-pretty-recipes') + ' ' + query, function () { create(query); }, 'pmsrp-create');
      }
      if (!list.children.length) option(__('No ingredients found.', 'pms-pretty-recipes'), function () {}, 'pmsrp-empty');
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    }

    function request(url, options) {
      options = options || {};
      options.credentials = 'same-origin';
      options.headers = Object.assign({ 'X-WP-Nonce': config.nonce }, options.headers || {});
      return fetch(url, options).then(function (r) {
        return r.json().then(function (data) { if (!r.ok) throw new Error(data && data.message ? data.message : __('The request failed.', 'pms-pretty-recipes')); return data; });
      });
    }

    function search(q, p) {
      if (controller) controller.abort();
      controller = new AbortController();
      query = q; page = p;
      var url = config.endpoint + (config.endpoint.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q) + '&page=' + p;
      request(url, { signal: controller.signal }).then(function (data) {
        var more = list.querySelector('.pmsrp-more');
        if (p > 1 && more) more.remove();
        show(data, p > 1);
      }).catch(function (e) { if (e.name !== 'AbortError') { list.replaceChildren(); option(e.message, function () {}, 'pmsrp-empty'); list.hidden = false; } });
    }

    function create(name) {
      request(config.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: name, post: config.post }) })
        .then(function (data) { add(data.id, data.name); })
        .catch(function (e) { window.alert(e.message); });
    }

    input.addEventListener('input', function () {
      clearTimeout(timer);
      var q = input.value.trim();
      timer = setTimeout(function () { search(q, 1); }, 250);
    });
    input.addEventListener('focus', function () { if (!input.value) search('', 1); });
    input.addEventListener('blur', function () { setTimeout(close, 150); });
    input.addEventListener('keydown', function (e) {
      var items = list.children;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!items.length) return;
        e.preventDefault();
        if (items[active]) items[active].classList.remove('is-active');
        active = (active + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
        items[active].classList.add('is-active');
        input.setAttribute('aria-activedescendant', items[active].id);
        items[active].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'Enter') {
        if (!list.hidden && items[active] && items[active]._pick) { e.preventDefault(); items[active]._pick(); }
        else if (!list.hidden) e.preventDefault();
      } else if (e.key === 'Escape') {
        close();
      }
    });
    renderChips();
  }

  /* ---------- Timer: hours/minutes/seconds into one hidden number of seconds ---------- */
  function timer(box) {
    var hidden = box.querySelector('input[type=hidden]');
    box.addEventListener('input', function () {
      var total = 0;
      box.querySelectorAll('input[data-unit]').forEach(function (i) { total += Math.max(0, parseInt(i.value || '0', 10) || 0) * parseInt(i.dataset.unit, 10); });
      hidden.value = String(Math.min(total, 604800));
    });
  }

  /* ---------- Step image through the media library ---------- */
  function image(box) {
    var hidden = box.querySelector('input[type=hidden]');
    var preview = box.querySelector('[data-pmsrp-image-preview]');
    box.querySelector('[data-pmsrp-image-choose]').addEventListener('click', function () {
      if (!window.wp || !wp.media) return;
      var frame = wp.media({ title: __('Choose a step image', 'pms-pretty-recipes'), library: { type: 'image' }, multiple: false });
      frame.on('select', function () {
        var a = frame.state().get('selection').first().toJSON();
        hidden.value = String(a.id);
        var src = (a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url);
        preview.replaceChildren(el('img', { src: src, alt: '' }));
      });
      frame.open();
    });
    box.querySelector('[data-pmsrp-image-clear]').addEventListener('click', function () { hidden.value = '0'; preview.replaceChildren(); });
  }

  function enhance(root) {
    root.querySelectorAll('select[data-pmsrp-picker]').forEach(picker);
    root.querySelectorAll('[data-pmsrp-timer]').forEach(function (b) { if (!b.dataset.pmsrpReady) { b.dataset.pmsrpReady = '1'; timer(b); } });
    root.querySelectorAll('[data-pmsrp-image]').forEach(function (b) { if (!b.dataset.pmsrpReady) { b.dataset.pmsrpReady = '1'; image(b); } });
  }

  document.querySelectorAll('.pmsrp-editor').forEach(function (root) {
    var next = Date.now();
    enhance(root);
    root.addEventListener('click', function (event) {
      var remove = event.target.closest('[data-pmsrp-remove]');
      if (remove && root.contains(remove)) {
        var row = remove.closest('[data-pmsrp-row]');
        if (row && window.confirm(__('Remove this row? The change is applied when you save the recipe.', 'pms-pretty-recipes'))) row.remove();
        return;
      }
      var add = event.target.closest('[data-pmsrp-add]');
      if (!add || !root.contains(add)) return;
      var kind = add.dataset.pmsrpAdd;
      var template = root.querySelector('template[data-pmsrp-template="' + kind + '"]');
      if (!template) return;
      var group = add.closest('[data-pmsrp-group]');
      var target = kind === 'ingredient' ? group && group.querySelector('[data-pmsrp-items]') : root.querySelector('[data-pmsrp-list="' + kind + '"]');
      if (!target) return;
      var item = String(next++);
      var groupKey = kind === 'group' ? item : (group ? group.dataset.pmsrpGroup : '');
      var content = template.content.cloneNode(true);
      content.querySelectorAll('*').forEach(function (node) {
        ['name', 'data-pmsrp-group', 'id', 'for'].forEach(function (attr) {
          if (node.hasAttribute(attr)) node.setAttribute(attr, node.getAttribute(attr).split('__GROUP__').join(groupKey).split('__ITEM__').join(item));
        });
        if (node.matches('input[type=hidden][name$="[id]"]')) node.value = uuid();
      });
      target.append(content);
      var added = target.lastElementChild;
      enhance(added);
      var focus = added.querySelector('input:not([type=hidden]),textarea');
      if (focus) focus.focus();
    });
  });
  // Default split for recipes: the card takes about 75% of the editor height, the title and introduction stay above.
  // A height the plugin set is recalculated for each screen; once the user drags the divider, their height is kept.
  (function sizeCardPane(tries) {
    var data = window.wp && window.wp.data;
    var prefs = data && data.select('core/preferences');
    var area = document.querySelector('.interface-interface-skeleton__content');
    if (!prefs || !area || !document.querySelector('.edit-post-meta-boxes-main')) {
      if (tries < 40) setTimeout(function () { sizeCardPane(tries + 1); }, 250);
      return;
    }
    var key = 'pmsrpCardPaneHeight', mine = null;
    try { mine = window.localStorage.getItem(key); } catch (e) { mine = null; }
    var stored = prefs.get('core/edit-post', 'metaBoxesMainOpenHeight');
    if (stored !== undefined && String(stored) !== mine) return;
    if (window.matchMedia && window.matchMedia('(max-height: 549px)').matches) return;
    var height = Math.round(area.clientHeight * 0.75);
    if (height < 320 || height === stored) return;
    data.dispatch('core/preferences').set('core/edit-post', 'metaBoxesMainOpenHeight', height);
    try { window.localStorage.setItem(key, String(height)); } catch (e) { /* private mode: set again next time */ }
  })(0);
})();
