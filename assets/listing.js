/* PMS Pretty Recipes — list pages and filters change in place (no reload); plain links keep working without JS. */
(function () {
  'use strict';
  if (!window.fetch || !window.DOMParser || !history.pushState) return;
  function swap(id, url, push) {
    var box = document.getElementById(id);
    if (!box) { window.location.href = url; return; }
    box.classList.add('is-loading');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.text(); })
      .then(function (html) {
        var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById(id);
        if (!fresh) throw new Error('missing');
        box.replaceWith(fresh);
        if (push && !(history.state && history.state.pmsrpCollection)) history.replaceState(Object.assign({}, history.state || {}, { pmsrpCollection: id }), '', window.location.href);
        if (push) history.pushState(Object.assign({}, history.state || {}, { pmsrpCollection: id }), '', url);
        var top = fresh.getBoundingClientRect().top;
        if (top < 0) fresh.scrollIntoView({ behavior: 'smooth', block: 'start' });
      })
      .catch(function () { window.location.href = url; });
  }
  document.addEventListener('click', function (e) {
    var link = e.target.closest ? e.target.closest('a[data-pmsrp-collection-link]') : null;
    if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var box = link.closest('[data-pmsrp-collection]');
    if (!box || link.origin !== window.location.origin) return;
    e.preventDefault();
    swap(box.id, link.href, true);
  });
  window.addEventListener('popstate', function (e) {
    if (e.state && e.state.pmsrpCollection) swap(e.state.pmsrpCollection, window.location.href, false);
  });
})();
