// CITYROVA backoffice interactions (CSP-safe: zero inline handlers).
(function () {
    // 1. Confirmation dialog on forms and buttons with data-confirm.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var submitter = event.submitter;
        var msg = (submitter && submitter.dataset && submitter.dataset.confirm) || form.dataset.confirm;
        if (msg && !window.confirm(msg)) {
            event.preventDefault();
        }
    });

    // 2. Mobile sidebar toggle.
    var toggle = document.getElementById('sidebar-toggle');
    var sidebar = document.getElementById('admin-sidebar');
    if (toggle && sidebar) {
        toggle.addEventListener('click', function () {
            var open = sidebar.classList.toggle('is-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // 3. Apply percentage widths for activity bar charts from data-pct.
    document.querySelectorAll('.bar-fill[data-pct]').forEach(function (el) {
        var pct = parseFloat(el.getAttribute('data-pct') || '0');
        if (!Number.isNaN(pct)) {
            el.style.width = Math.max(0, Math.min(100, pct)) + '%';
        }
    });

    // 4. Select-all checkbox support for bulk tables ([data-check-all="group"]).
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!(target instanceof HTMLInputElement)) {
            return;
        }
        var group = target.dataset.checkAll;
        if (group) {
            document.querySelectorAll('input[type="checkbox"][data-check-item="' + group + '"]').forEach(function (cb) {
                if (cb instanceof HTMLInputElement && !cb.disabled) {
                    cb.checked = target.checked;
                }
            });
            updateBulkCount(group);
            return;
        }
        if (target.dataset.checkItem) {
            updateBulkCount(target.dataset.checkItem);
        }
    });

    function updateBulkCount(group) {
        var count = document.querySelectorAll('input[type="checkbox"][data-check-item="' + group + '"]:checked').length;
        document.querySelectorAll('[data-bulk-count="' + group + '"]').forEach(function (el) {
            el.textContent = String(count);
        });
    }

    // 5. Select-on-focus inputs ([data-select-all]) and copy buttons ([data-copy]).
    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof HTMLElement)) {
            return;
        }
        if (target instanceof HTMLInputElement && target.hasAttribute('data-select-all')) {
            target.select();
            return;
        }
        var copyBtn = target.closest('[data-copy]');
        if (copyBtn instanceof HTMLElement && navigator.clipboard) {
            var val = copyBtn.getAttribute('data-copy') || '';
            navigator.clipboard.writeText(val).then(function () {
                var prev = copyBtn.textContent;
                copyBtn.textContent = 'Αντιγράφηκε';
                setTimeout(function () { copyBtn.textContent = prev; }, 1400);
            }).catch(function () {});
        }
    });
})();
