import {wirePhoneNavigation} from './phone-navigation.mjs';

(() => {
    'use strict';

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

    // Readiness links can land in the editor or the read-only engagement view.
    if (document.querySelector('.edit-engagement-page, .view-engagement-page')) {
        let timer;
        const highlightReadiness = () => {
            clearTimeout(timer);
            document.querySelector('.readiness-highlight')?.classList.remove('readiness-highlight');
            let target = document.getElementById(location.hash.slice(1));
            if (!location.hash && new URLSearchParams(location.search).get('highlight') === 'confirmation_status') {
                target = document.getElementById('confirmation_status');
                if (!target?.getClientRects().length) return;
            } else if (target?.id === 'event_address_line_1') {
                target = target.closest('.engagement-location-section');
            } else if (!target?.matches('#presentations-container, #engagement-contact-selector, #engagement-overview, #engagement-presentations, #engagement-contacts')) {
                return;
            }
            if (!target) return;
            target.classList.add('readiness-highlight');
            timer = setTimeout(() => target.classList.remove('readiness-highlight'), 4000);
        };
        if (performance.getEntriesByType('navigation')[0]?.type === 'navigate') highlightReadiness();
        window.addEventListener('hashchange', highlightReadiness);
    }

    const filters = document.querySelector('.task-focus');
    if (filters) {
        const tasks = document.querySelectorAll('#my-work .dashboard-task-list > li');
        const buttons = filters.querySelectorAll('[data-focus-tasks]');
        const status = filters.querySelector('[role="status"]');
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
    // Inbox and the email designer use the All Tools menu instead of the workspace sidebar.
    const toolsMenu = document.querySelector('body[data-mm-workspace] > #mm-mobile-menu');
    const shortcutScope = trigger || toolsMenu;
    if (!shortcutScope || !window.HTMLDialogElement) return;
    if (trigger) {
        const mac = /Mac|iPhone|iPad/.test(navigator.platform);
        trigger.hidden = false;
        trigger.setAttribute('aria-keyshortcuts', 'Meta+K Control+K');
        trigger.querySelector('kbd').textContent = mac ? '⌘ K' : 'Ctrl K';
        trigger.addEventListener('click', open);
    }

    // Use server-rendered navigation, including links in closed disclosure groups.
    // Never infer a role, store a search term or inject a destination from user input.
    const links = toolsMenu ? toolsMenu.querySelectorAll('nav a[href]') : document.querySelectorAll([
        '.site-navigation a.nav-link', '.utility-navigation a.nav-link', '.sidebar-account-link',
        '#dashboard-actions a', '.audience-nav-item[href]',
        '.audience-subnav a:not(.audience-subnav-title)', '.audience-brand-logo', 'a.audience-create'
    ].join(','));
    const destinations = new Map();
    const navigation = new Map();
    for (const link of links) {
        if (link.origin !== location.origin || link.matches('[aria-disabled="true"]') ||
            link.closest('[data-admin-locked-only][hidden], [data-admin-unlocked-only][hidden]')) continue;
        if (toolsMenu || link.matches('.site-navigation .nav-link, .utility-navigation .nav-link, .audience-nav-item, .audience-brand-logo, .audience-subnav a')) {
            navigation.set(link.pathname.split('/').pop() + link.search, link);
        }
        const name = link.matches('.sidebar-account-link') ? 'My Profile' :
            link.getAttribute('aria-label') || link.querySelector('span:not([aria-hidden])')?.textContent || link.textContent;
        const group = link.closest('details')?.querySelector('.nav-group-heading')?.textContent ||
            (link.closest('.audience-subnav') ? 'Audience' : link.closest('.page-heading-actions') ? 'Create' :
                toolsMenu || link.closest('.audience-sidebar') ? 'MessageMonkey' : 'MOED');
        if (name.trim()) destinations.set(link.href, {
            link, name: name.trim().replace(/^[+＋←]\s*|\s*›$/g, ''), group: group.trim()
        });
    }

    const shortcuts = new Map();
    function showShortcut(control, keys, hint) {
        control.setAttribute('aria-keyshortcuts', keys);
        if (toolsMenu) return; // Keep key badges out of compact menu links and icon buttons.
        const badge = document.createElement('kbd');
        badge.className = 'nav-shortcut';
        badge.setAttribute('aria-hidden', 'true');
        badge.textContent = hint;
        control.append(badge);
    }
    function bindShortcut(control, keys, hint) {
        showShortcut(control, keys, hint);
        // The flyout repeats the sidebar link, but the shortcut is bound only once.
        const title = control.closest('.audience-nav-group')?.querySelector('.audience-subnav-title');
        if (title && control.matches('.audience-nav-item')) showShortcut(title, keys, hint);
        shortcuts.set(keys, () => control.click());
    }
    function addShortcut(path, keys, hint, crossWorkspace = false) {
        const link = navigation.get(path);
        if (link) bindShortcut(link, keys, hint);
        // Some destinations only have a sidebar link in their own workspace.
        else if (crossWorkspace) shortcuts.set(keys, () => location.assign(path));
    }
    const themeButton = toolsMenu ? document.querySelector('.audience-account-tools [data-theme-toggle]') :
        trigger.closest('.app-sidebar, .audience-sidebar')?.querySelector('[data-theme-toggle]');
    if (themeButton) bindShortcut(themeButton, 'Control+Meta+L', '⌃ ⌘ L');
    else if (toolsMenu) shortcuts.set('Control+Meta+L', () => window.toggleTheme());
    shortcuts.set('Control+Meta+Shift+L', () => window.toggleTheme({allScreens: false}));
    const coach = document.querySelector('[data-coach]');
    const coachKeys = 'Control+Meta+A';
    if (coach) {
        const launcher = document.querySelector('.coach-launcher');
        const entry = document.querySelector('.coach-navigation-entry');
        for (const button of [launcher, entry]) {
            if (button) showShortcut(button, coachKeys, '⌃ ⌘ A');
        }
        shortcuts.set(coachKeys, () => {
            if (coach.hidden) (entry || launcher)?.click();
            else coach.querySelector('[data-coach-close]')?.click();
        });
    }
    addShortcut('dashboard.php', 'Meta+Shift+,', '⌘ ⇧ ,');
    addShortcut('reimbursements.php', 'Control+Meta+R', '⌃ ⌘ R', true);
    addShortcut(toolsMenu ? 'audience.php?view=contacts' : 'audience.php', 'Meta+.', '⌘ .');
    addShortcut('audience.php?view=home', 'Meta+Shift+.', '⌘ ⇧ .');
    addShortcut('audience.php?view=campaigns', 'Meta+C', '⌘ C', true);
    if (shortcutScope.hasAttribute('data-can-manage-audience')) {
        addShortcut('audience.php?view=inbox', 'Meta+Shift+I', '⌘ ⇧ I', true);
        addShortcut('audience.php?view=analytics&section=giving', 'Meta+Shift+Z', '⌘ ⇧ Z', true);
        addShortcut('audience.php?view=subsplash', 'Control+Meta+S', '⌃ ⌘ S', true);
    }

    wirePhoneNavigation();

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
        trigger?.closest('[aria-modal="true"]')?.querySelector('[data-nav-close],[data-audience-nav-close]')?.click();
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
        else if (event.key === 'Escape') {
            dialog.close();
            // WebKit can keep sending keystrokes to the hidden search field.
            input.blur();
        } else return;
        event.preventDefault();
    });
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    shortcuts.set('Meta+K', open);
    shortcuts.set('Control+K', open);
    // Let page handlers such as the email designer's Redo take precedence.
    window.addEventListener('keydown', event => {
        if (!(event.metaKey || event.ctrlKey) || event.altKey || event.defaultPrevented || event.isComposing) return;
        let key = event.key.toUpperCase();
        // Shifted punctuation may arrive as < and > on a Mac.
        if (event.shiftKey && (key === '<' || event.code === 'Comma')) key = ',';
        if (event.shiftKey && (key === '>' || event.code === 'Period')) key = '.';
        const combo = [event.ctrlKey && 'Control', event.metaKey && 'Meta',
            event.shiftKey && 'Shift', key].filter(Boolean).join('+');
        const action = shortcuts.get(combo);
        // Leave Copy alone for selections, including text selected outside an editor.
        if (combo === 'Meta+C' && !window.getSelection()?.isCollapsed) return;
        // Opening Coach focuses its question field and makes it modal on small screens.
        const closingCoach = combo === coachKeys && coach && !coach.hidden;
        if (!action || document.querySelector('dialog[open], [aria-modal="true"]:not(.app-sidebar, .audience-sidebar, [data-coach])')) return;
        if (!closingCoach && coach?.getAttribute('aria-modal') === 'true') return;
        if (!(closingCoach && coach.contains(event.target)) &&
            (event.target.isContentEditable || event.target.closest?.('input, textarea, select, [role="textbox"]'))) return;
        event.preventDefault();
        if (!event.repeat) action();
    });
})();
