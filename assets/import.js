/* PMS Pretty Recipes — “Convert all” / “Undo all”: one post per request, with progress and a stop button. */
(function () {
    'use strict';
    var cfg = window.PMSRPImport;
    if (!cfg) return;
    function format(text, a, b) { return text.replace('%1$d', a).replace('%2$d', b); }

    document.querySelectorAll('[data-pmsrp-bulk]').forEach(function (box) {
        var mode = box.getAttribute('data-pmsrp-bulk');
        var ids = [];
        try { ids = JSON.parse(box.getAttribute('data-pmsrp-ids') || '[]'); } catch (e) { ids = []; }
        var start = box.querySelector('[data-pmsrp-bulk-start]');
        var stop = box.querySelector('[data-pmsrp-bulk-stop]');
        var backup = box.querySelector('[data-pmsrp-bulk-backup]');
        var wrap = box.querySelector('.pmsrp-bulk__progress');
        var bar = wrap.querySelector('progress');
        var text = box.querySelector('[data-pmsrp-bulk-text]');
        var stopped = false;

        function mark(id, label, message) {
            var row = document.querySelector('[data-pmsrp-import-row="' + id + '"] [data-pmsrp-import-status]');
            if (!row) return;
            row.textContent = label + (message ? ' — ' + message : '');
        }

        function step(i, done, skipped) {
            bar.value = i;
            text.textContent = format(cfg.i18n.progress, i, ids.length);
            if (stopped || i >= ids.length) {
                text.textContent += ' · ' + (stopped ? cfg.i18n.stopped : cfg.i18n.finished);
                start.hidden = true;
                stop.hidden = true;
                return;
            }
            var body = new URLSearchParams({action: 'pmsrp_import_bulk', _ajax_nonce: cfg.nonce, post: String(ids[i]), mode: mode});
            fetch(cfg.ajax, {method: 'POST', credentials: 'same-origin', body: body})
                .then(function (r) { return r.json(); })
                .then(function (r) {
                    var data = r && r.data ? r.data : {};
                    if (!r || !r.success) throw new Error(data.message || cfg.i18n.error);
                    if (data.status === 'done') mark(ids[i], mode === 'undo' ? cfg.i18n.undone : cfg.i18n.done, '');
                    else mark(ids[i], cfg.i18n.skipped, data.message || '');
                    step(i + 1, done + (data.status === 'done' ? 1 : 0), skipped + (data.status === 'done' ? 0 : 1));
                })
                .catch(function (e) {
                    text.textContent = (e && e.message) || cfg.i18n.error;
                    start.disabled = false;
                    stop.hidden = true;
                });
        }

        start.addEventListener('click', function () {
            if (!backup.checked) { alert(cfg.i18n.backup); backup.focus(); return; }
            start.disabled = true;
            backup.disabled = true;
            stop.hidden = false;
            wrap.hidden = false;
            stopped = false;
            step(0, 0, 0);
        });
        stop.addEventListener('click', function () { stopped = true; stop.disabled = true; });
    });
})();
