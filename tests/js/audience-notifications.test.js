'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../../src/assets/js/audience-notifications.js'), 'utf8');

function fixture(items = ['inbox-1', 'job-1'], scope = 'account-a-user-a', storage = new Map(), transport = null, page = {}) {
    const badge = {};
    const trigger = { dataset: { notificationScope: scope, notificationHistoryUrl: 'audience.php?view=notifications', notificationPageReady: page.pageReady === false ? '0' : '1', ...(transport?{notificationEndpoint:'audience.php?api=notifications',notificationCsrf:'test-token'}:{}) }, events: {}, addEventListener(k, fn) { this.events[k] = fn; }, attrs: {}, querySelector: () => badge, setAttribute(k, v) { this.attrs[k] = v; }, focus() { this.focused = true; } };
    const events = {};
    const control = () => ({ events: {}, addEventListener(k, fn) { this.events[k] = fn; }, focus() { this.focused = true; } });
    const rows = items.map(key => {
        const button = control(), link = control();
        link.href = `https://app.test/audience.php?view=job&id=${key}`;
        return { dataset: { notificationKey: key }, button, link, querySelector: selector => selector === 'a[href]' ? link : button };
    });
    const empty = {}, actions = {}, list = {}, clearAll = control(), close = control();
    const panel = { open: true, hidePopover() { this.open = false; }, querySelectorAll: () => rows, querySelector: selector => ({ '[data-notification-empty]': empty, '[data-notification-actions]': actions, '[data-notification-list]': list, '[data-notification-clear-all]': clearAll, '[popovertargetaction="hide"]': close }[selector]), addEventListener(k, fn) { events[k] = fn; } };
    const windowEvents = {};
    const documentEvents = {}, frames = [];
    const location = new URL(page.url || 'https://app.test/audience.php?view=home');
    location.assign = href => { location.href = new URL(href, location).href; };
    const document = { hidden: page.hidden || false, readyState: page.readyState || 'complete', addEventListener(k, fn) { documentEvents[k] = fn; }, querySelector: () => trigger, getElementById: () => panel };
    const history = { state: null, replaceState(state, title, url) { location.href = url; } };
    const localStorage = { getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value) };
    vm.runInNewContext(source, { document, window: { location, history, requestAnimationFrame(fn) { frames.push(fn); }, setInterval() {}, addEventListener(k, fn) { windowEvents[k] = fn; } }, localStorage, fetch:transport, URL, URLSearchParams, AbortSignal });
    return { badge, trigger, panel, events, windowEvents, documentEvents, document, location, storage, rows, empty, actions, list, clearAll, close,
        paint() { frames.splice(0).forEach(fn => fn()); } };
}

test('badge counts uncleared items and opening the bell keeps it visible after reload', () => {
    const f = fixture();
    assert.equal(f.badge.textContent, '2');
    assert.equal(f.badge.hidden, false);
    assert.equal(f.trigger.attrs['aria-label'], 'Notifications, 2 uncleared');
    f.events.toggle?.({ newState: 'open' });
    assert.equal(f.badge.hidden, false);
    assert.equal(fixture(undefined, undefined, f.storage).badge.textContent, '2');
});

test('Control-click and macOS Control-contextmenu open history without dismissing items', () => {
    for (const type of ['click', 'contextmenu']) {
        const f = fixture();
        let prevented = false;
        f.trigger.events[type]({ type, button: type === 'click' ? 0 : 2, ctrlKey: true, preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        assert.equal(f.location.searchParams.get('view'), 'notifications');
        assert.equal(f.badge.textContent, '2');
    }
    const f = fixture();
    f.trigger.events.click({ type: 'click', button: 0, ctrlKey: false, preventDefault() { assert.fail('An ordinary bell click opens the popover'); } });
    assert.equal(f.location.searchParams.get('view'), 'home');
});

test('old seen state does not hide existing notifications', () => {
    const storage = new Map([['moed:audience:notifications:account-a-user-a', '["inbox-1","job-1"]']]);
    assert.equal(fixture(undefined, undefined, storage).badge.textContent, '2');
});

test('new items and job versions restore the badge after older activity is cleared', () => {
    const f = fixture();
    f.clearAll.events.click();
    const updated = fixture(['inbox-1', 'job-1-completed', 'inbox-2'], undefined, f.storage);
    assert.equal(updated.badge.textContent, '2');
});

test('cleared state is isolated between users and accounts', () => {
    const f = fixture();
    f.clearAll.events.click();
    assert.equal(fixture(undefined, 'account-a-user-b', f.storage).badge.textContent, '2');
    assert.equal(fixture(undefined, 'account-b-user-a', f.storage).badge.textContent, '2');
});

test('other tabs synchronize dismissals and an empty list has no badge', () => {
    const first = fixture(), second = fixture(undefined, undefined, first.storage);
    first.clearAll.events.click();
    second.windowEvents.storage({ key: 'moed:audience:notifications:account-a-user-a:cleared' });
    assert.equal(second.badge.hidden, true);
    assert.equal(fixture([]).badge.hidden, true);
});

test('blocked or corrupt browser storage does not break notifications', () => {
    const storage = { get() { throw new Error('Blocked'); }, set() { throw new Error('Blocked'); } };
    const f = fixture(undefined, undefined, storage);
    assert.equal(f.badge.textContent, '2');
    f.clearAll.events.click();
    assert.equal(f.badge.hidden, true);
    assert.equal(fixture(undefined, undefined, new Map([['moed:audience:notifications:account-a-user-a:cleared', 'null']])).badge.textContent, '2');
});

test('clearing one notification hides only that item and keeps it cleared after navigation', () => {
    const f = fixture();
    f.rows[0].button.events.click();
    assert.equal(f.rows[0].hidden, true);
    assert.equal(f.rows[1].hidden, false);
    assert.equal(f.rows[1].button.focused, true);
    assert.equal(f.badge.textContent, '1');
    const next = fixture(undefined, undefined, f.storage);
    assert.equal(next.rows[0].hidden, true);
    assert.equal(next.rows[1].hidden, false);
    assert.equal(fixture(undefined, 'another-user', f.storage).rows[0].hidden, false);
});

test('clicking and leaving the source page keep the notification until its destination displays', async () => {
    const backend = server();
    const f = fixture(undefined, undefined, new Map(), backend.fetch);
    await settled();
    f.rows[0].link.events.click?.({ type: 'click' });
    f.rows[0].link.events.auxclick?.({ type: 'auxclick', button: 1 });
    f.windowEvents.pagehide();
    await settled();
    assert.deepEqual(f.rows.map(row => row.hidden), [false, false]);
    assert.equal(f.badge.textContent, '2');
    assert.equal(backend.cleared.size, 0);
    assert.equal(backend.requests.includes('POST'), false);
    assert.deepEqual(fixture(undefined, undefined, f.storage).rows.map(row => row.hidden), [false, false]);
});

test('the loaded destination dismisses only its item after a visible paint', async () => {
    const backend = server();
    const source = fixture();
    const f = fixture(undefined, undefined, source.storage, backend.fetch, { url: source.rows[0].link.href, readyState: 'loading' });
    await settled();
    f.paint(); f.paint();
    assert.equal(f.badge.textContent, '2');
    f.document.readyState = 'complete';
    f.windowEvents.pageshow();
    assert.equal(f.badge.textContent, '2');
    f.paint();
    assert.equal(f.badge.textContent, '2');
    f.paint();
    assert.deepEqual(f.rows.map(row => row.hidden), [true, false]);
    await settled();
    assert(backend.cleared.has('inbox-1'));
    assert.equal(f.location.searchParams.has('notification'), false);
    assert.deepEqual(fixture(undefined, undefined, source.storage).rows.map(row => row.hidden), [true, false]);
});

test('background destinations wait until visible and painted before dismissing', async () => {
    const backend = server();
    const source = fixture();
    const f = fixture(undefined, undefined, new Map(), backend.fetch, { url: source.rows[0].link.href, hidden: true });
    f.windowEvents.pageshow();
    f.paint(); f.paint();
    assert.equal(f.badge.textContent, '2');
    assert.equal(backend.cleared.size, 0);
    f.document.hidden = false;
    f.documentEvents.visibilitychange();
    f.paint();
    f.document.hidden = true;
    f.paint();
    assert.equal(f.badge.textContent, '2', 'Losing visibility before paint keeps the item');
    f.document.hidden = false;
    f.documentEvents.visibilitychange();
    f.paint(); f.paint();
    await settled();
    assert.equal(f.badge.textContent, '1');
    assert(backend.cleared.has('inbox-1'));
});

test('errors, other destinations, unmarked visits and other accounts do not dismiss an item', () => {
    const source = fixture();
    const url = source.rows[0].link.href;
    const redirected = new URL(url);
    redirected.searchParams.set('id', 'job-1');
    for (const [scope, page] of [
        [undefined, { url, pageReady: false }],
        [undefined, { url: redirected.href }],
        [undefined, { url: 'https://app.test/audience.php?view=job&id=inbox-1' }],
        ['other-account-user', { url }],
    ]) {
        const f = fixture(undefined, scope, new Map(), null, page);
        f.paint(); f.paint();
        assert.deepEqual(f.rows.map(row => row.hidden), [false, false]);
    }
});

test('Clear all closes the popup, persists, and allows new activity to appear', () => {
    const f = fixture();
    f.clearAll.events.click();
    assert.equal(f.empty.hidden, false);
    assert.equal(f.actions.hidden, true);
    assert.equal(f.list.hidden, true);
    assert.equal(f.badge.hidden, true);
    assert.equal(f.panel.open, false);
    assert.equal(f.trigger.focused, true);
    const next = fixture(['inbox-1', 'job-1', 'job-2'], undefined, f.storage);
    assert.deepEqual(next.rows.map(row => row.hidden), [true, true, false]);
    assert.equal(next.badge.textContent, '1');
    assert.equal(next.empty.hidden, true);
});

test('clearing from separate tabs merges dismissals and synchronizes the list', () => {
    const first = fixture(), second = fixture(undefined, undefined, first.storage);
    first.rows[0].button.events.click();
    second.rows[1].button.events.click();
    first.windowEvents.storage({ key: 'moed:audience:notifications:account-a-user-a:cleared' });
    assert.equal(first.empty.hidden, false);
    assert.equal(second.empty.hidden, false);
});

test('clearing the final item works even when browser storage is blocked', () => {
    const f = fixture(['only'], undefined, { get() { throw new Error('Blocked'); }, set() { throw new Error('Blocked'); } });
    f.rows[0].button.events.click();
    assert.equal(f.empty.hidden, false);
    assert.equal(f.badge.hidden, true);
    assert.equal(f.close.focused, true);
});

const settled = () => new Promise(resolve => setImmediate(resolve));
function server(keys = ['inbox-1','job-1']) {
    const cleared = new Set(), requests = [], batches = [];
    let offline = false;
    return {cleared, requests, batches, setOffline(value) { offline = value; }, async fetch(url, options) {
        requests.push(options.method || 'GET');
        if (offline) throw new Error('Offline');
        if (options.method === 'POST') {
            assert.equal(options.body.get('csrf_token'), 'test-token');
            const batch = JSON.parse(options.body.get('keys'));
            batches.push(batch);
            if (batch.length > 500) return {ok:false};
            batch.forEach(key => cleared.add(key));
        }
        return {ok:true, async json() { return {cleared:[...cleared],items:keys.map(key => ({key}))}; }};
    }};
}
test('independent browsers merge concurrent dismissals through server state', async () => {
    const backend=server();
    const a=fixture(undefined,undefined,new Map(),backend.fetch), b=fixture(undefined,undefined,new Map(),backend.fetch);
    await settled();
    a.rows[0].button.events.click();b.rows[1].button.events.click();await settled();
    a.windowEvents.focus();b.windowEvents.focus();await settled();
    assert.equal(backend.cleared.size,2);assert.equal(a.badge.hidden,true);assert.equal(b.badge.hidden,true);
});
test('legacy browser dismissals migrate to the server and another browser', async () => {
    const backend=server(),storage=new Map([['moed:audience:notifications:account-a-user-a:cleared','["inbox-1"]']]);
    fixture(undefined,undefined,storage,backend.fetch);await settled();
    const phone=fixture(undefined,undefined,new Map(),backend.fetch);await settled();
    assert(backend.cleared.has('inbox-1'));assert.equal(phone.badge.textContent,'1');assert.equal(phone.rows[0].hidden,true);
});
test('failed writes retain local dismissals and retry when connectivity returns', async () => {
    const backend=server();backend.setOffline(true);
    const f=fixture(undefined,undefined,new Map(),backend.fetch);await settled();
    f.rows[0].button.events.click();await settled();assert.equal(f.badge.textContent,'1');assert.equal(backend.cleared.size,0);
    backend.setOffline(false);f.windowEvents.online();await settled();
    assert(backend.cleared.has('inbox-1'));assert.equal(f.badge.textContent,'1');
});

test('Dismiss All saves more than 500 notifications in bounded batches and survives a fresh browser', async () => {
    const keys = Array.from({length:1207}, (_, i) => i.toString(16).padStart(64, '0'));
    const backend = server(keys), f = fixture(keys, undefined, new Map(), backend.fetch);
    await settled();
    assert.equal(f.badge.textContent, '1207');
    f.clearAll.events.click();
    assert.equal(f.badge.hidden, true);
    await settled();
    assert.deepEqual(backend.batches.map(batch => batch.length), [500, 500, 207]);
    assert.equal(backend.cleared.size, keys.length);
    const fresh = fixture(keys, undefined, new Map(), backend.fetch);
    await settled();
    assert.equal(fresh.badge.hidden, true);
});

test('an offline bulk dismissal retains every key across navigation and retries all batches', async () => {
    const keys = Array.from({length:1207}, (_, i) => i.toString(16).padStart(64, '0'));
    const backend = server(keys), storage = new Map(), requests = [];
    backend.setOffline(true);
    const f = fixture(keys, undefined, storage, async (url, options) => {
        requests.push(options);
        return backend.fetch(url, options);
    });
    await settled();
    f.clearAll.events.click();
    await settled();
    f.windowEvents.pagehide();
    await settled();
    const leaving = requests.at(-1);
    assert.equal(leaving.keepalive, true);
    assert.equal(JSON.parse(leaving.body.get('keys')).length, 500);
    assert(Buffer.byteLength(leaving.body.toString()) < 65536);
    const next = fixture(keys, undefined, storage, backend.fetch);
    assert.equal(next.badge.hidden, true, 'All offline dismissals survive a reload');
    await settled();
    backend.setOffline(false);
    next.windowEvents.online();
    await settled();
    assert.equal(backend.cleared.size, keys.length);
    assert.deepEqual(backend.batches.map(batch => batch.length), [500, 500, 207]);
});

test('a displayed destination saves dismissal with blocked storage and a background poll in flight', async () => {
    const backend = server();
    let releasePoll;
    const poll = new Promise(resolve => { releasePoll = resolve; });
    const requests = [];
    const storage = { get() { throw new Error('Blocked'); }, set() { throw new Error('Blocked'); } };
    const source = fixture();
    const f = fixture(undefined, undefined, storage, async (url, options) => {
        requests.push(options);
        if (options.method !== 'POST') await poll;
        return backend.fetch(url, options);
    }, { url: source.rows[0].link.href });
    f.paint(); f.paint();
    assert.equal(f.badge.textContent, '1');
    assert.equal(requests.length, 1, 'The background poll is still in flight');
    f.windowEvents.pagehide();
    assert.equal(requests[1].method, 'POST');
    assert.equal(requests[1].keepalive, true);
    assert.equal(requests[1].credentials, 'same-origin');
    assert.deepEqual(JSON.parse(requests[1].body.get('keys')), ['inbox-1']);
    await settled();
    const next = fixture(undefined, undefined, new Map(), backend.fetch);
    await settled();
    assert.deepEqual(next.rows.map(row => row.hidden), [true, false]);
    releasePoll();
    await settled();
});
