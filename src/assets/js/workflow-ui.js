(function () {
    'use strict';
    const taskBulk = document.querySelector('[data-task-bulk]');
    if (taskBulk) {
        const items = Array.from(document.querySelectorAll('[data-task-selection]'));
        const all = taskBulk.querySelector('[data-task-select-all]');
        const operation = taskBulk.querySelector('[data-task-operation]');
        const update = function () {
            const count = items.filter(item => item.checked).length;
            taskBulk.querySelector('[data-task-selection-count]').textContent = count + (count === 1 ? ' Task Selected' : ' Tasks Selected');
            taskBulk.querySelectorAll('[data-task-bulk-submit]').forEach(button => { button.disabled = !count; });
            all.disabled = items.length === 0 || count === items.length;
            taskBulk.querySelector('[data-task-clear]').hidden = count === 0;
            taskBulk.querySelector('[data-task-owner]').hidden = operation.value !== 'assign';
            taskBulk.querySelector('[data-task-date]').hidden = operation.value !== 'due';
        };
        all.addEventListener('click', function () { items.forEach(item => { item.checked = true; }); update(); });
        taskBulk.querySelector('[data-task-clear]').addEventListener('click', function () { items.forEach(item => { item.checked = false; }); update(); });
        items.forEach(item => item.addEventListener('change', update));
        operation.addEventListener('change', update);
        window.addEventListener('pageshow', update);
        update();

    }
    document.querySelectorAll('.record-table-pane > [data-task-bulk], .record-table-pane > [data-bulk-delete], [data-sticky-toolbar]').forEach(function (taskBulk) {
            let scheduled = false;
            const updateStickyState = function () {
                scheduled = false;
                let top = parseFloat(window.getComputedStyle(taskBulk).top);
                for (let parent = taskBulk.parentElement; parent && parent !== document.documentElement; parent = parent.parentElement) {
                    const style = window.getComputedStyle(parent);
                    if (!/^(auto|scroll|hidden|overlay)$/.test(style.overflowY)) continue;
                    if (parent !== document.scrollingElement) top += parent.getBoundingClientRect().top + parent.clientTop + (parseFloat(style.paddingTop) || 0);
                    break;
                }
                taskBulk.classList.toggle('is-stuck', taskBulk.getBoundingClientRect().top <= top + 1);
            };
            const scheduleStickyState = function () {
                if (scheduled) return;
                scheduled = true;
                window.requestAnimationFrame(updateStickyState);
            };
            document.addEventListener('scroll', scheduleStickyState, {passive: true, capture: true});
            window.addEventListener('resize', scheduleStickyState);
            window.addEventListener('pageshow', scheduleStickyState);
            updateStickyState();
    });
    const pipeline = document.querySelector('.dashboard-pipeline-disclosure');
    if (pipeline) {
        const sidebar = document.getElementById('app-sidebar');
        const user = sidebar ? sidebar.getAttribute('data-nav-preference-user') : '';
        const storageKey = 'dnr.dashboard.' + encodeURIComponent(user) + '.booking-pipeline';
        try {
            const saved = window.DnrAccountContext.local.getItem(storageKey);
            if (saved === 'open' || saved === 'closed') pipeline.open = saved === 'open';
        } catch (_) { /* Keep the collapsed default when browser storage is unavailable. */ }
        pipeline.addEventListener('toggle', function () {
            try { window.DnrAccountContext.local.setItem(storageKey, pipeline.open ? 'open' : 'closed'); }
            catch (_) { /* The disclosure still works without browser storage. */ }
        });
    }
    document.querySelectorAll('[data-dismiss-undo]').forEach(function (button) {
        const notice = button.closest('.task-undo-notice');
        const token = notice.querySelector('[name="undo_token"]').value;
        try { if (window.DnrAccountContext.session.getItem('dismissed-task-undo') === token) notice.hidden = true; } catch (_) {}
        button.addEventListener('click', function () {
            try { window.DnrAccountContext.session.setItem('dismissed-task-undo', token); } catch (_) {}
            notice.remove();
        });
    });

    const route = window.location.pathname.split('/').pop();
    const lifecycle = document.querySelector('.engagement-filter-options');
    if (lifecycle) {
        // Reveal the current filter on narrow screens without scrolling the page.
        new ResizeObserver(() => {
            if (lifecycle.scrollWidth <= lifecycle.clientWidth) return;
            const current = lifecycle.querySelector(':focus') || lifecycle.querySelector('[aria-current="true"]');
            if (!current) return;
            const strip = lifecycle.getBoundingClientRect();
            const choice = current.getBoundingClientRect();
            if (choice.left < strip.left || choice.right > strip.right) {
                lifecycle.scrollLeft += choice.left - strip.left + (choice.width - strip.width) / 2;
            }
        }).observe(lifecycle);
    }
    const recordLists = ['tasks.php', 'contacts.php', 'organizations.php', 'speakers.php', 'engagements.php', 'media.php'];
    if (recordLists.includes(route)) {
        document.querySelectorAll('main table').forEach(function (table) {
            const headers = Array.from(table.querySelectorAll('thead th')).map(function (header) { return header.textContent.trim(); });
            if (!headers.length) return;
            table.classList.add('mobile-record-table');
            table.setAttribute('role', 'table');
            table.querySelectorAll('tbody tr').forEach(function (row) {
                row.setAttribute('role', 'row');
                Array.from(row.cells).forEach(function (cell, index) {
                    cell.setAttribute('role', 'cell');
                    // Server-rendered labels already exclude decorative sorting arrows.
                    if (cell.colSpan === 1 && !cell.hasAttribute('data-field')) cell.dataset.field = headers[index] || '';
                });
            });
        });
    }
    document.querySelectorAll('.list-search-form, .inquiry-filter-bar, .inbound-queue-search, .reimbursement-filter-form').forEach(function (form) {
        form.classList.add('unified-list-filter');
        if (!form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]')) {
            const button = document.createElement('button');
            button.type = 'submit'; button.className = 'button-secondary'; button.textContent = 'Search';
            form.appendChild(button);
        }
        if (form.matches('form.list-search-form')) {
            const submit = form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
            if (submit) submit.dataset.pendingReminder = 'list-search';
        }
    });
}());
