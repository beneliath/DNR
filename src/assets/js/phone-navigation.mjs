// The existing drawer/dialog still owns focus, dismissal, scroll locking and the backdrop.
const symbols = {
    menu: 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
    search: 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0Zm-2 5 6 6',
    contacts: 'M13 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM2 20a7 6 0 0 1 14 0M16 5a3 3 0 0 1 0 6m2 3q4 1 4 6',
    giving: 'M12 21 3.6 12C-2 5.4 7.3-.8 12 6.4 16.7-.8 26 5.4 20.4 12Z',
    inbox: 'M3 13 6 4h12l3 9v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1ZM3 13h5l2 3h4l2-3h5',
    campaigns: 'M3 9h5l12-5v16L8 15H3zm5 6V9m-3 6 2 6h3l-2-6',
    analytics: 'M4 20V9m8 11V4m8 16v-7',
    home: 'M3 6h18v13H3zM3 6l9 7 9-7',
    calendar: 'M3 5h18v16H3zM8 3v4m8-4v4M3 10h18M7 14h2m3 0h2m-7 3h2',
    tasks: 'M9 6h12M9 12h12M9 18h12M2 6l1.5 1.5L6 4M2 12l1.5 1.5L6 10M2 18l1.5 1.5L6 16',
    page: 'M5 3h10l4 4v14H5zM9 11h6m-6 4h5',
    templates: 'M3 4h18v16H3zM3 10h18M10 10v10',
    'campaign-manager': 'M4 5h16v16H4zM8 3v4m8-4v4M4 10h16m-11 5 2 2 4-4',
    automations: 'M13 2 4 14h7l-1 8 10-13h-8z',
    'flow-templates': 'M3 3h7v6H3zM14 15h7v6h-7zM6 9v9h8',
    assistant: 'M10 4Q10 13 2 13q8 0 8 9 0-9 8-9-8 0-8-9ZM19 2v6m-3-3h6',
    tags: 'M3 3h9l10 10-9 9L3 12zM8 8h.1',
    forms: 'M3 4h18v16H3zM6 9h12M6 14h6',
    import: 'M12 17V3m-5 5 5-5 5 5M4 15v6h16v-6',
    brand: 'M3 17 16 4q2-2 4 0t0 4L7 21H3zM13 7l4 4',
    notes: 'M5 4h14v12l-5 5H5ZM9 9h6m-6 4h4m1 8v-5h5',
    overview: 'M3 4h7v7H3zM14 4h7v4h-7zM3 15h7v5H3zM14 12h7v8h-7z',
    settings: 'M3 7h4m4 0h10M3 17h10m4 0h4M7 4h4v6H7zM13 14h4v6h-4z',
    correspondence: 'M3 4h18v13H10l-5 4v-4H3zM7 9h10M7 13h6',
};
const make = (tag, cls, text) => {
    const node = document.createElement(tag);
    node.className = cls;
    if (text) node.textContent = text;
    if (tag === 'button') node.type = 'button';
    return node;
};
function icon(name) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    const path = document.createElementNS(svg.namespaceURI,'path');
    path.setAttribute('d', symbols[name] || symbols.page);
    svg.append(path);
    return svg;
}
function home(config) {
    const link = make('a','phone-home');
    link.href = 'dashboard.php';
    link.setAttribute('aria-label','MOED Dashboard');
    const logo = make('img','');
    logo.alt = '';
    // The bar can mount after theme.js has initialized or on a later resize.
    logo.dataset.themeLogo = '';
    logo.dataset.lightSrc = config.dataset.lightSrc;
    logo.dataset.darkSrc = config.dataset.darkSrc;
    logo.src = document.documentElement.classList.contains('dark-mode') ? logo.dataset.darkSrc : logo.dataset.lightSrc;
    link.append(logo, make('span','','MOED'));
    if (location.pathname.endsWith('/dashboard.php')) link.setAttribute('aria-current','page');
    return link;
}

function pagesFor(shell, config, audience) {
    const groups = new Map();
    const current = new URLSearchParams(location.search);
    const add = (group, page) => {
        if (!groups.has(group)) groups.set(group, []);
        groups.get(group).push(page);
    };
    // Keep every MOED role/demo restriction, counter and action tied to its original control.
    if (!audience) {
        for (const source of shell.querySelectorAll('.site-navigation .nav-link, .utility-navigation .nav-link')) {
            if (source.matches('[data-theme-toggle],[href^="audience.php"]') || source.closest('[hidden]')) continue;
            const group = source.closest('details')?.querySelector('h2')?.textContent.trim() || 'Help';
            const label = source.querySelector('span:not([aria-hidden])')?.textContent.trim() || source.textContent.trim();
            const key = source.pathname?.split('/').pop().replace('.php','') || '';
            add(group, {source, label, key, href:source.getAttribute('href'), active:source.hasAttribute('aria-current')});
        }
    }
    for (const [group, tools] of Object.entries(JSON.parse(config.textContent))) {
        for (const [path, label] of Object.entries(tools)) {
            const params = new URLSearchParams('view='+path);
            const view = params.get('view');
            const key = params.get('section') || view;
            const active = audience && (current.get('view') || 'contacts') === view &&
                ['section','create','mode'].every(param => params.get(param) === current.get(param));
            add(group, {label, key, href:'audience.php?view='+path, active:active ||
                (audience && view==='contacts' && current.get('view')==='contact')});
        }
    }
    if (audience) {
        for (const [href,label,key] of [
            ['dashboard.php','Dashboard','overview'],
            ['tasks.php?owner=me','Tasks','tasks'], ['view_calendar.php','Calendar','calendar'],
            ['contacts.php','Contacts','contacts'], ['organizations.php','Organizations','page'],
            ['engagements.php','Engagements','calendar'], ['profile.php','My Profile','page'], ['help.php','Help','page']
        ]) add('MOED', {href,label,key});
    }
    return groups;
}

// Move live links rather than duplicating tabs, counts, event handlers or form controls.
function phoneSections() {
    const restore = [];
    const move = (node, to) => {
        const marker = document.createComment('Phone layout');
        node.before(marker);
        to.append(node);
        restore.push(()=>marker.replaceWith(node));
    };
    for (const name of document.querySelectorAll('[data-people-table] .mm-mobile-person-name')) {
        const link = name.parentElement.querySelector('[data-connection-link]');
        if (!link) continue;
        const open = make('a','',name.textContent);
        open.href = link.href;
        name.replaceChildren(open);
        restore.push(()=>name.replaceChildren(open.textContent));
    }
    const folders = document.querySelector('.inbox-mobile-nav');
    if (folders) {
        const text = folders.textContent;
        folders.textContent = 'Folders';
        restore.push(()=>{folders.textContent=text;});
    }
    const add = document.querySelector('.audience-connections-mode .audience-page-heading .audience-menu.primary > summary');
    if (add && add.firstChild?.nodeType === Node.TEXT_NODE) {
        const label = add.firstChild, text = label.textContent;
        label.textContent = '+ Add ';
        restore.push(()=>{label.textContent=text;});
    }
    const profile = document.querySelector('.audience-person-layout');
    const tabs = profile?.querySelector('.audience-person-main > .audience-tabs');
    if (tabs) {
        const hero = make('div','phone-person');
        const identity = profile.querySelector('.person-marketing-card');
        for (const node of identity.querySelectorAll(':scope > .person-heading,:scope > .person-email,:scope > .audience-help')) move(node,hero);
        for (const link of tabs.querySelectorAll('a')) {
            const tab = new URL(link.href).searchParams.get('tab');
            const mark = icon(tab==='insights'?'analytics':tab);
            if (tab==='correspondence') {
                const label = link.firstChild, text = label.textContent;
                label.textContent='Messages ';
                restore.push(()=>{label.textContent=text;});
            }
            link.prepend(mark);
            restore.push(()=>mark.remove());
        }
        move(tabs,hero);
        profile.prepend(hero);
        restore.push(()=>hero.remove());
        // On a selected tab show its content before the long column of editable details.
        if (!tabs.querySelector('a[aria-current][href*="tab=overview"]')) {
            move(profile.querySelector('.audience-person-summary'),profile);
        }
    }
    const dashboard = document.querySelector('.giving-dashboard');
    const form = dashboard?.querySelector('#giving-filters');
    if (form) {
        const jumps = make('nav','phone-giving');
        jumps.setAttribute('aria-label','Giving sections');
        for (const [label,selector,symbol] of [
            ['Trends','.giving-time','analytics'], ['Donors','#giving-donors','contacts'], ['Recurring','#giving-recurring','calendar']
        ]) {
            if (!dashboard.querySelector(selector)) continue;
            const button = make('button','',label);
            button.prepend(icon(symbol));
            button.addEventListener('click',()=>{
                const section = dashboard.querySelector(selector);
                const trigger = section?.querySelector('h2 button[aria-expanded]');
                if (trigger?.getAttribute('aria-expanded')==='false') trigger.click();
                trigger?.focus({preventScroll:true});
                section?.scrollIntoView({block:'start'});
            });
            jumps.append(button);
        }
        const adjust = make('button','phone-adjust','Dates & comparison');
        adjust.prepend(icon('calendar'));
        adjust.setAttribute('aria-controls',form.id);
        adjust.setAttribute('aria-expanded','false');
        adjust.addEventListener('click',()=>adjust.setAttribute('aria-expanded',String(adjust.getAttribute('aria-expanded')!=='true')));
        form.before(adjust);
        dashboard.prepend(jumps);
        restore.push(()=>{adjust.remove();jumps.remove();});
    }
    return ()=>restore.reverse().forEach(fn=>fn());
}

function mount(shell, toggle, config) {
    const audience = !!document.body.dataset.mmWorkspace;
    const restoreSections = phoneSections();
    const standalone = shell.matches('dialog');
    const close = shell.querySelector('[data-nav-close],[data-audience-nav-close],[data-mm-menu-close]');
    const groups = pagesFor(shell, config, audience);
    const shortcuts = new Map();
    const storageKey = 'phone.shortcuts.'+config.dataset.user+(audience ? '.mail' : '.moed');
    const storage = window.DnrAccountContext?.local;
    const bar = make('nav','phone-bar');
    bar.setAttribute('aria-label','Quick navigation');
    const marker = document.createComment('Navigation button');
    toggle.before(marker);
    const menuIcon = make('span','phone-menu-icon');
    menuIcon.append(icon('menu'), make('span','','Menu'));
    toggle.append(menuIcon);
    bar.append(home(config),toggle);
    document.body.append(bar);

    const panel = make('div','phone-panel');
    const head = make('div','phone-panel-head');
    const title = make('div','phone-title','All pages');
    title.prepend(home(config));
    const field = make('div','phone-lookup');
    const input = make('input','');
    input.type = 'search';
    input.autocomplete = 'off';
    input.placeholder = 'Find a page';
    input.setAttribute('aria-label','Find a page');
    field.append(icon('search'), input);
    head.append(title, field);
    const scroll = make('div','phone-scroll');
    const pins = make('div','phone-pins');
    const edit = make('button','phone-edit','Edit');
    const heading = make('div','phone-pins-heading','Shortcuts');
    heading.append(edit);
    const slots = make('div','phone-slots');
    const note = make('div','phone-note');
    note.setAttribute('role','status');
    pins.append(heading,slots,note);
    const list = make('div','phone-pages');
    const empty = make('div','phone-empty','No matching pages');
    empty.setAttribute('role','status');
    empty.hidden = true;
    scroll.append(pins,list,empty);
    panel.append(head,scroll);
    // Keep close first in tab order. Inbox and designer have a native dialog header.
    (standalone ? close.parentElement : close).after(panel);
    const entries = [];
    let editing = false;
    function picture(page) {
        return page.source?.querySelector('svg')?.cloneNode(true) || icon(page.key);
    }
    function drawPages() {
        list.replaceChildren();
        entries.length = 0;
        for (const [group, pages] of groups) {
            const section = make('section','phone-section');
            section.append(make('h3','',group));
            list.append(section);
            for (const page of pages) {
                const {href,source,label} = page;
                const item = make(href && !editing ? 'a':'button','phone-item');
                if (href && !editing) item.href = href;
                if (!editing && page.active) item.setAttribute('aria-current','page');
                const mark = make('span','phone-mark');
                mark.append(picture(page));
                const count = source?.querySelector('.nav-notification-badge');
                // The section already says MessageMonkey. Leave room for the pin control.
                item.append(mark,make('span','',page.key === 'home' ? 'Home' : label));
                if (count) item.append(count.cloneNode(true));
                const canPin = href && href !== 'dashboard.php' && !href.startsWith('admin_elevation.php');
                if (canPin) shortcuts.set(href,page);
                item.addEventListener('click', event => {
                    if (editing) {
                        event.preventDefault();
                        if (canPin) changePin(href);
                    } else if (source && (!href || source.matches('[data-admin-unlock-link]'))) {
                        event.preventDefault();
                        close.click();
                        source.click();
                    }
                });
                const alias = page.key==='contacts' ? ' people' : page.key==='home' ? ' mail' : href==='dashboard.php' ? ' moed home' : '';
                entries.push({item,href,canPin,keywords:(group+' '+label).toLowerCase()+alias});
                section.append(item);
            }
        }
    }
    drawPages();
    const defaults = audience
        ? ['contacts','analytics&section=giving','inbox','campaigns','analytics'].map(key=>'audience.php?view='+key)
        : ['tasks.php?owner=me','view_calendar.php','audience.php?view=home'];
    let selected = defaults.filter(href=>shortcuts.has(href)).slice(0,3);
    try {
        const saved = JSON.parse(storage?.getItem(storageKey) || 'null');
        if (Array.isArray(saved) && saved.length===3 && new Set(saved).size===3 && saved.every(href=>shortcuts.has(href))) selected = saved;
    } catch { /* Browser storage is optional. */ }
    let draft = [...selected];
    function shortcut(href, slot) {
        const page = shortcuts.get(href);
        const link = make(slot && editing ? 'button':'a','phone-shortcut');
        const short = {'Giving Dashboard':'Giving','MessageMonkey Home':'Mail','Email Dashboard':'Reports','Connections':'People',
            'Email Templates':'Templates','Booking Pipeline':'Bookings','Audience Settings':'Settings','Subsplash Sync':'Sync'};
        const label = slot && page.key!=='home' ? page.label : short[page.label] || page.label;
        if (slot && editing) {
            link.setAttribute('aria-label','Remove '+page.label);
            link.addEventListener('click',()=>changePin(href));
            link.append(make('span','phone-minus','−'));
        } else {
            link.href = href;
            link.setAttribute('aria-label',page.label);
            if (page.active) link.setAttribute('aria-current','page');
        }
        link.append(picture(page), make('span','',label));
        const count = page.source?.querySelector('.nav-notification-badge');
        if (count) {
            const badge = make('span','phone-counter',count.textContent);
            link.append(badge);
            if (!editing) link.setAttribute('aria-label',page.label+' · '+count.getAttribute('aria-label'));
        }
        return link;
    }
    function drawBar() {
        bar.querySelectorAll('.phone-shortcut').forEach(node=>node.remove());
        for (const href of selected) toggle.before(shortcut(href,false));
    }
    function filter() {
        const words = input.value.toLowerCase().trim().split(/\s+/);
        pins.hidden = !editing && !!words[0];
        let found = 0;
        for (const {item,keywords,canPin,href} of entries) {
            item.hidden = (editing && !canPin) || ((editing || !words[0]) && draft.includes(href)) || !words.every(word=>keywords.includes(word));
            if (!item.hidden) found++;
            if (editing && canPin) item.setAttribute('aria-label','Pin '+shortcuts.get(href).label);
            else item.removeAttribute('aria-label');
        }
        for (const section of list.children) section.hidden = !section.querySelector('.phone-item:not([hidden])');
        empty.hidden = !!found;
    }
    function drawPins() {
        slots.replaceChildren(...draft.map(href=>shortcut(href,true)));
        if (editing && draft.length<3) slots.append(make('span','phone-vacancy','Choose below'));
        note.textContent = editing ? (draft.length===3 ? 'Remove a shortcut to make room for another.' : 'Choose '+(3-draft.length)+' more to fill the bar.') : '';
        edit.textContent = editing ? 'Done' : 'Edit';
        edit.disabled = editing && draft.length!==3;
        panel.classList.toggle('is-editing',editing);
        filter();
    }
    function changePin(href) {
        if (draft.includes(href)) draft = draft.filter(value=>value!==href);
        else if (draft.length<3) draft.push(href);
        else { note.textContent='Tap a shortcut above to remove it first.'; return; }
        if (draft.length === 3) {
            input.value='';
            scroll.scrollTop=0;
        }
        drawPins();
        if (draft.length === 3) edit.focus({preventScroll:true});
    }
    function reset() {
        if (editing) { editing=false; drawPages(); }
        input.value='';
        draft=[...selected];
        scroll.scrollTop=0;
        drawPins();
    }
    edit.addEventListener('click',()=>{
        if (!editing) { editing=true; drawPages(); drawPins(); return; }
        selected=[...draft];
        reset(); drawBar();
        try { storage.setItem(storageKey,JSON.stringify(selected)); }
        catch { note.textContent='Shortcuts updated for this page only.'; }
    });
    input.addEventListener('input',()=>{filter();scroll.scrollTop=0;});
    input.addEventListener('keydown',event=>{
        if (event.key==='Enter') {
            event.preventDefault();
            if (input.value.trim()) list.querySelector('a.phone-item:not([hidden])')?.click();
        }
    });
    toggle.addEventListener('click',reset);
    drawBar(); reset();
    shell.classList.add('phone-sheet');
    document.body.classList.add('phone-layout');
    return () => {
        if (shell.open || shell.hasAttribute('aria-modal')) close.click();
        toggle.removeEventListener('click', reset);
        menuIcon.remove();
        marker.replaceWith(toggle);
        bar.remove(); panel.remove(); restoreSections();
        shell.classList.remove('phone-sheet');
        document.body.classList.remove('phone-layout');
    };
}

export function wirePhoneNavigation() {
    const shell = document.querySelector('#app-sidebar,#audience-sidebar,#mm-mobile-menu');
    const toggle = document.querySelector('[data-nav-toggle],[data-audience-nav-toggle],[data-mm-menu-open]');
    const config = document.querySelector('[data-phone-pages]');
    if (!shell || !toggle || !config) return;
    // MOED switches to its desktop sidebar above 860px. MessageMonkey keeps its
    // touch drawer on wide landscape phones as well.
    const landscape = shell.id==='app-sidebar' ? 860 : 1024;
    const phone = matchMedia(`(max-width:600px) and (pointer:coarse), (max-width:${landscape}px) and (max-height:500px) and (pointer:coarse)`);
    let teardown;
    function sync() {
        teardown?.();
        teardown = phone.matches ? mount(shell,toggle,config) : null;
    }
    phone.addEventListener('change',sync);
    sync();
}
