(() => {
    'use strict';

    const motion = document.getElementById('landscape-motion');
    if (motion) {
        const art = motion.closest('.auth-scene');
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
        const key = 'sign-in-animation-paused';
        let paused = false;
        let twinkles = [];
        try { paused = window.DnrAccountContext.local.getItem(key) === 'true'; } catch (_) { /* Storage is optional. */ }

        // Give every star its own tempo, initial phase and sequence of uneven glints.
        // The browser interpolates opacity without a per-frame script or timer.
        function twinkle(star, index, stars) {
            const between = (low, high) => low + Math.random() * (high - low);
            const period = 1500 + 3200 * (index + Math.random()) / stars.length;
            const dim = between(.1, .38);
            const bright = between(.78, 1);
            const beats = 16;
            const frames = [];
            for (let i = 0; i < beats; i++) {
                frames.push({offset: i / beats, opacity: dim * between(.7, 1.3), easing: 'ease-in-out'});
                frames.push({offset: (i + between(.24, .76)) / beats, opacity: bright * between(.68, 1), easing: 'ease-in-out'});
            }
            frames.push({...frames[0], offset: 1});
            const duration = period * beats;
            return star.animate(frames, {duration, delay: -Math.random() * duration, iterations: Infinity});
        }

        function syncMotion() {
            const night = document.documentElement.classList.contains('dark-mode');
            art.classList.toggle('is-playing', !paused && !reduced.matches);
            motion.hidden = reduced.matches;
            motion.title = paused ? 'Play Animation' : 'Pause Animation';
            motion.setAttribute('aria-label', motion.title);
            if (!night || reduced.matches) {
                twinkles.forEach(animation => animation.cancel());
                twinkles = [];
            } else if (!paused && !twinkles.length && art.animate) {
                twinkles = Array.from(art.querySelectorAll('.ridge-stars use, .ridge-stars circle')).map(twinkle);
            } else {
                twinkles.forEach(animation => paused ? animation.pause() : animation.play());
            }
        }
        syncMotion();
        reduced.addEventListener('change', syncMotion);
        new MutationObserver(syncMotion).observe(document.documentElement, {attributes: true, attributeFilter: ['class']});
        motion.addEventListener('click', () => {
            paused = !paused;
            syncMotion();
            try { window.DnrAccountContext.local.setItem(key, String(paused)); } catch (_) { /* Keep this page usable. */ }
        });
    }

    const reveal = document.querySelector('[data-show-password]');
    if (reveal) {
        const password = document.getElementById('password');
        reveal.hidden = false;
        reveal.addEventListener('click', () => {
            const show = password.type === 'password';
            password.type = show ? 'text' : 'password';
            reveal.setAttribute('aria-pressed', String(show));
        });
    }

    const notesBar = document.querySelector('.audience-notes .mm-search-row');
    if (notesBar) {
        // The full heading scrolls away. Only show its compact label once the controls pin.
        const syncNotesBar = () => {
            const style = getComputedStyle(notesBar);
            const pinned = style.position === 'sticky' && notesBar.getBoundingClientRect().top <= parseFloat(style.top) + 0.5;
            notesBar.classList.toggle('is-pinned', pinned);
        };
        syncNotesBar();
        window.addEventListener('scroll', syncNotesBar, {passive: true});
        window.addEventListener('resize', syncNotesBar);
        new ResizeObserver(syncNotesBar).observe(notesBar);
    }

    const listBar = document.querySelector('.definition-list-bar');
    if (listBar) {
        const list = listBar.parentElement;
        const heading = document.querySelector('.audience-definition-heading');
        const title = heading.firstElementChild;
        const actions = heading.querySelector('.audience-actions');
        const selection = listBar.querySelector('[data-definition-actions]');
        const topbar = document.querySelector('.audience-topbar');
        let anchor = heading, fitsTitle = false;

        // Keep the original forms in place so typing, selection and keyboard focus survive scrolling.
        const pin = () => {
            const pinned = listBar.getBoundingClientRect().top <= anchor.getBoundingClientRect().bottom + 0.5;
            listBar.classList.toggle('is-pinned', pinned);
            listBar.classList.toggle('in-title', fitsTitle && pinned);
        };
        const measure = () => {
            const bounds = list.getBoundingClientRect();
            const header = heading.getBoundingClientRect();
            anchor = getComputedStyle(heading).position === 'sticky' ? heading : topbar;
            const height = anchor === heading ? header.height : 0;
            const start = Math.max(0, title.getBoundingClientRect().right + 20 - bounds.left);
            const end = Math.max(0, bounds.right - actions.getBoundingClientRect().left + 20);
            const barHeight = listBar.getBoundingClientRect().height;
            // Leave room for the search field and use a full row for expanded bulk actions.
            const gap = parseFloat(getComputedStyle(listBar).columnGap);
            const required = Array.from(listBar.children).slice(1)
                .reduce((width, item) => width + item.offsetWidth + gap, 260);
            fitsTitle = height >= barHeight && bounds.width - start - end >= required && (!selection || selection.hidden);
            listBar.style.setProperty('--list-gutter', bounds.left - header.left + 'px');
            listBar.style.setProperty('--list-heading', height + 'px');
            listBar.style.setProperty('--list-inset', (height - barHeight) / 2 + 'px');
            listBar.style.setProperty('--list-start', start + 'px');
            listBar.style.setProperty('--list-end', end + 'px');
            pin();
        };
        const sizes = new ResizeObserver(measure);
        [list, heading, title, actions, selection].forEach(node => { if (node) sizes.observe(node); });
        window.addEventListener('scroll', pin, {passive: true});
        window.addEventListener('resize', measure);
        measure();
    }

    const filters = document.querySelector('.task-focus');
    if (filters) {
        const tasks = document.querySelectorAll('#my-work .dashboard-task-list > li');
        const buttons = filters.querySelectorAll('[data-focus-tasks]');
        const status = filters.querySelector('[role="status"]');
        filters.hidden = false;
        buttons.forEach(button => button.addEventListener('click', () => {
            const filter = button.dataset.focusTasks;
            buttons.forEach(other => other.setAttribute('aria-pressed', String(button === other)));
            let visible = 0;
            tasks.forEach(task => {
                task.hidden = filter !== 'all' && !task.classList.contains('task-row-' + filter);
                if (!task.hidden) visible++;
            });
            document.querySelector('#my-work .dashboard-task-list').scrollTop = 0;
            status.textContent = visible ? visible + ' of ' + tasks.length : 'No matches';
        }));
    }

    // Long forms already supply descriptive headings. Linking to those exact
    // sections keeps the index in sync with role-specific and optional fields.
    const formHeading = document.querySelector('.form-page-heading');
    if (formHeading) {
        const headings = [...document.querySelectorAll(
            '.form-section > h2, .form-section-heading h2, .form-section > .engagement-logistics-heading h2'
        )].filter(heading => !heading.closest('dialog, [hidden], details:not([open])') && heading.getClientRects().length);
        if (headings.length >= 3) {
            const index = document.createElement('nav');
            index.className = 'section-index';
            index.setAttribute('aria-label', 'Form Sections');
            for (const heading of headings) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = heading.textContent.trim();
                button.addEventListener('click', () => {
                    heading.tabIndex = -1;
                    heading.focus({preventScroll: true});
                    heading.scrollIntoView({block: 'start'});
                });
                index.append(button);
            }
            formHeading.after(index);
        }
    }

    const trigger = document.querySelector('[data-jump-open]');
    if (!trigger || !window.HTMLDialogElement) return;
    const mac = /Mac|iPhone|iPad/.test(navigator.platform);
    trigger.hidden = false;
    trigger.setAttribute('aria-keyshortcuts', 'Meta+K Control+K');
    trigger.querySelector('kbd').textContent = mac ? '⌘ K' : 'Ctrl K';

    // Use server-rendered navigation, including links in closed disclosure groups.
    // Never infer a role, store a search term or inject a destination from user input.
    const links = document.querySelectorAll([
        '.site-navigation a.nav-link', '.utility-navigation a.nav-link', '.sidebar-account-link',
        '.dashboard-heading .page-heading-actions a', '.audience-nav-item[href]',
        '.audience-subnav a', '.audience-return', 'a.audience-create'
    ].join(','));
    const destinations = new Map();
    for (const link of links) {
        if (link.origin !== location.origin || link.matches('[aria-disabled="true"]') ||
            link.closest('[data-admin-locked-only][hidden], [data-admin-unlocked-only][hidden]')) continue;
        const name = link.matches('.sidebar-account-link') ? 'My Profile' :
            link.getAttribute('aria-label') || link.querySelector('span:not([aria-hidden])')?.textContent || link.textContent;
        const group = link.closest('details')?.querySelector('.nav-group-heading')?.textContent ||
            (link.closest('.audience-subnav') ? 'Audience' : link.closest('.page-heading-actions') ? 'Create' :
                link.closest('.audience-sidebar') ? 'MessageMonkey' : 'MOED');
        if (name.trim()) destinations.set(link.href, {
            link, name: name.trim().replace(/^\+\s*/, ''), group: group.trim()
        });
    }

    const dialog = document.createElement('dialog');
    dialog.className = 'jump-dialog';
    dialog.setAttribute('aria-label', 'Quick Jump');
    dialog.innerHTML = `
        <div class="jump-header">
            <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
            <input type="search" aria-label="Find a Destination" placeholder="Jump to a Page" role="combobox"
                aria-expanded="true" aria-controls="jump-results" aria-autocomplete="list" autocomplete="off" autofocus>
            <button type="button" aria-label="Close Quick Jump">×</button>
        </div>
        <div role="listbox" aria-label="Destinations" id="jump-results"></div>
        <p role="status" hidden>No matching pages</p>
        <div class="jump-hints"><span>↑ ↓ &nbsp; Navigate</span><span>↵ &nbsp; Open</span><span>Esc &nbsp; Close</span></div>`;
    document.body.append(dialog);
    const input = dialog.querySelector('input');
    const list = dialog.querySelector('[role="listbox"]');
    let selected;
    function select(option, scroll = true) {
        selected?.setAttribute('aria-selected', 'false');
        selected = option;
        if (!option) {
            input.removeAttribute('aria-activedescendant');
            return;
        }
        option.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', option.id);
        if (scroll) option.scrollIntoView({block: 'nearest'});
    }
    function refresh() {
        const words = input.value.trim().toLowerCase().split(/\s+/);
        list.replaceChildren();
        for (const {link, name, group} of destinations.values()) {
            const label = (name + ' ' + group).toLowerCase();
            if (!words.every(word => label.includes(word))) continue;
            const option = document.createElement('div');
            option.id = 'jump-result-' + list.childElementCount;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            const category = document.createElement('small');
            category.textContent = group;
            option.append(name, category);
            option.addEventListener('pointermove', () => { if (option !== selected) select(option, false); });
            option.addEventListener('click', () => {
                dialog.close();
                link.click();
            });
            list.append(option);
        }
        dialog.querySelector('[role="status"]').hidden = Boolean(list.firstChild);
        select(list.firstElementChild);
    }
    function open() {
        trigger.closest('[aria-modal="true"]')?.querySelector('[data-nav-close],[data-audience-nav-close]')?.click();
        input.value = '';
        dialog.showModal();
        refresh();
        input.focus();
    }
    input.addEventListener('input', refresh);
    input.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'ArrowDown') select(selected?.nextElementSibling || list.firstElementChild);
        else if (event.key === 'ArrowUp') select(selected?.previousElementSibling || list.lastElementChild);
        else if (event.key === 'Enter') selected?.click();
        else if (event.key === 'Escape') dialog.close();
        else return;
        event.preventDefault();
    });
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    trigger.addEventListener('click', open);
    document.addEventListener('keydown', event => {
        if (!(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'k' ||
            event.defaultPrevented || event.altKey || event.shiftKey || event.isComposing ||
            event.target.isContentEditable || event.target.closest('input, textarea, select, [role="textbox"]') ||
            document.querySelector('dialog[open], [aria-modal="true"]:not(.app-sidebar, .audience-sidebar)')) return;
        event.preventDefault();
        open();
    });
})();
