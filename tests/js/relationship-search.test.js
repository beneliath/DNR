'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
function harness(kind = 'organization', prerendered = false) {
    class Element {
        constructor(text = '', value = '') { this.textContent = text; this.value = value; this.listeners = {}; }
        addEventListener(event, callback) { this.listeners[event] = callback; }
        setAttribute(name, value) { this[name] = value; }
        cloneNode() { return new Element(this.textContent, this.value); }
    }
    const chosen = new Element('Saved ' + kind, '999');
    let input, status, timer;
    const formListeners = {};
    const documentListeners = {};
    const select = {form: {addEventListener: (event, listener) => { formListeners[event] = listener; }},
        name: 'related_id', value: '999', isConnected: true,
        dataset: kind === 'contact' ? {contactSearch: ''} : {},
        labels: [{textContent: kind === 'contact' ? 'Existing Contact' : 'Primary Organization'}],
        selectedOptions: [chosen], children: [chosen],
        before: (node) => { input = node; }, after: (node) => { status = node; },
        querySelector: () => new Element('None', ''),
        hasAttribute: name => kind === 'contact' && name === 'data-contact-search',
        get options() { return this.children; },
        add(option) { this.children.push(option); },
        replaceChildren(...options) { this.children = options; }};
    if (prerendered) {
        input = new Element(); status = new Element();
        input.matches = status.matches = () => true;
        select.previousElementSibling = input;
        select.nextElementSibling = status;
        select.before = select.after = () => { throw new Error('Existing search controls must stay in place'); };
        if (prerendered === 'linked') {
            select.previousElementSibling = null;
            select.dataset.relationshipSearchInputId = 'primary-organization-search';
        }
    }
    const pending = [];
    vm.runInNewContext(fs.readFileSync(require.resolve('../../src/assets/js/relationship-search.js'), 'utf8'), {
        document: {body: {}, querySelectorAll: () => [select], createElement: () => new Element(),
            addEventListener: (event, listener) => { documentListeners[event] = listener; },
            getElementById: id => id === 'primary-organization-search' ? input : null},
        MutationObserver: class { observe() {} }, Option: Element, URLSearchParams, AbortController,
        setTimeout(callback) { timer = callback; return 1; }, clearTimeout() {},
        fetch(url, options) { return new Promise((resolve, reject) => pending.push({url, options, resolve, reject})); },
    });
    return {
        select, pending, status, input,
        prepareDraft(value, enabled = true) {
            const requests = [];
            documentListeners['form-draft-restore']({target: {querySelectorAll: () => [select],
                hasAttribute: name => enabled && name === 'data-draft-relationships'},
                detail: {fields: [{name: select.name, value}], waitUntil: request => requests.push(request)}});
            return Promise.all(requests);
        },
        search(value) {
            input.value = value;
            input.listeners.input();
            timer();
            const requests = [];
            formListeners['form-draft-ready']({detail: {waitUntil: request => requests.push(request)}});
            assert.equal(requests.length, 1);
            return Promise.all(requests);
        },
    };
}
test('draft preparation loads only an available saved selection outside the initial options', async () => {
    const h = harness('contact');
    await h.prepareDraft('38', false);
    await h.prepareDraft('999');
    assert.equal(h.pending.length, 0);
    const unavailable = h.prepareDraft('38');
    assert.match(h.pending[0].url, /kind=contact&selected_id=38/);
    h.pending[0].resolve({ok: true, json: async () => ({selected: null})});
    await unavailable;
    assert.deepEqual(h.select.options.map(option => option.value), ['999']);
    const available = h.prepareDraft('39');
    h.pending[1].resolve({ok: true, json: async () => ({selected: {id: 39, contact_first_name: 'Draft', contact_last_name: 'Contact'}})});
    await available;
    assert.equal(h.select.options[1].textContent, 'Draft Contact');
    assert.equal(h.select.options[1].value, '39');
});
test('organization lookup preserves a selected record outside the first page and ignores stale responses', async () => {
    const h = harness();
    const first = h.search('one');
    const second = h.search('two');
    assert.equal(h.pending[0].options.signal.aborted, true);
    h.pending[1].resolve({ok:true,json:async()=>({results:[{id:2,organization_name:'New match'}],has_more:true})});
    await second;
    h.pending[0].resolve({ok:true,json:async()=>({results:[{id:3,organization_name:'Stale'}],has_more:false})});
    await first;
    assert.equal(h.select.value, '999');
    assert.deepEqual(h.select.children.map(o=>o.value), ['', '999', '2']);
    assert.match(h.status.textContent, /25 matches/);
});
test('failed organization lookup leaves saved choices intact', async () => {
    const h = harness(); const request = h.search('offline');
    h.pending[0].reject(new Error('offline')); await request;
    assert.equal(h.select.value, '999');
    assert.equal(h.select.children[0].textContent, 'Saved organization');
    assert.match(h.status.textContent, /unchanged/);
});
test('contact lookup keeps a selected contact and displays bounded results with identifying details', async () => {
    const h = harness('contact');
    const request = h.search('Taylor');
    assert.match(h.pending[0].url, /kind=contact/);
    h.pending[0].resolve({ok:true,json:async()=>({
        results:[{id:2,contact_first_name:'Taylor',contact_last_name:'Smith',contact_email:'taylor@example.test',organization_name:'Host'}],
        has_more:false
    })});
    await request;
    assert.equal(h.select.value, '999');
    assert.deepEqual(h.select.children.map(o=>o.value), ['', '999', '2']);
    assert.match(h.select.children[2].textContent, /Taylor Smith · taylor@example\.test · Host/);
    assert.equal(h.input['aria-label'], 'Find a Contact for Existing Contact');
    assert.equal(h.status.textContent, '1 matching contact.');
});

test('server-rendered search controls are reused and remain functional', async () => {
    const h = harness('organization', true);
    const request = h.search('Host');
    h.pending[0].resolve({ok:true,json:async()=>({results:[{id:2,organization_name:'Host'}],has_more:false})});
    await request;
    assert.equal(h.select.value, '999');
    assert.deepEqual(h.select.children.map(o=>o.value), ['', '999', '2']);
    assert.equal(h.input['aria-label'], 'Find an Organization for Primary Organization');
    assert.equal(h.status.textContent, '1 matching organization.');
});

test('a search field in a separate layout row binds without moving or duplicating controls', async () => {
    const h = harness('organization', 'linked');
    const request = h.search('Host');
    h.pending[0].resolve({ok:true,json:async()=>({results:[{id:2,organization_name:'Host'}],has_more:false})});
    await request;
    assert.equal(h.select.value, '999');
    assert.deepEqual(h.select.children.map(o=>o.value), ['', '999', '2']);
    assert.equal(h.status.textContent, '1 matching organization.');
});
