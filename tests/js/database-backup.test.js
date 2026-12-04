'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('./helpers/account-context.js');
const {create: createUserTime} = require('../../src/assets/js/user-time.js');
const source = fs.readFileSync(require.resolve('../../src/assets/js/database-backup.js'), 'utf8');
const job = { id: 'a'.repeat(32), status: 'running', created_at: Math.floor(Date.now()/1000)-30, message: 'Creating backup' };
function fixture(initial = null, factor = false) {
    const elements = {};
    for (const name of ['status','stage','message','progress','elapsed','download','checksum']) elements['database-backup-'+name] = { hidden: true, textContent: '', dataset: {} };
    elements['database-backup-status'].dataset.job = JSON.stringify(initial);
    const button = { disabled: false };
    const fields = ['admin_password', 'backup_password', 'backup_password_confirmation'].map(name => ({name, value: 'password', disabled: false}));
    const events = {}, factorEvents = {}, timers = new Map(), requests = [], replies = [];
    let next = 0;
    const form = elements['database-backup-form'] = { action: {name:'action', value:'backup'},
        getAttribute: name => name === 'action' ? 'database_maintenance.php' : null,
        querySelector: () => button, querySelectorAll: () => fields, setAttribute() {}, reportValidity: () => true,
        addEventListener(name, handler) { events[name] = handler; } };
    if (factor) {
        const code = elements.backup_admin_code = {value: '', valid: true, classList:{add(){}}, focus(){ this.focused = true; }};
        elements['database-backup-factor-fields'] = {querySelector: () => ({classList:{add(){}}})};
        elements['database-backup-factor-form'] = {
            prepend(){}, reportValidity: () => code.valid && code.value !== '',
            addEventListener(name, handler){ factorEvents[name] = handler; }
        };
        elements['database-backup-factor-dialog'] = {
            open: false, showModal(){ this.open = true; }, close(){ this.open = false; },
            addEventListener(name, handler){ factorEvents[name] = handler; }
        };
        elements['database-backup-factor-cancel'] = {addEventListener(name, handler){ factorEvents.cancelClick = handler; }};
    }
    const window = {
        DnrUserTime: createUserTime('America/Chicago'),
        async fetch(url, options) {
            requests.push({url, options});
            const reply = await replies.shift();
            if (reply instanceof Error) throw reply;
            if (!reply) throw new Error('No fixture response');
            return { ok: reply.code === undefined || reply.code === 200, status: reply.code || 200, json: async () => reply.data };
        },
        setTimeout(callback, delay) { timers.set(++next, {callback, delay}); return next; },
        clearTimeout(id) { timers.delete(id); }, addEventListener(name, handler) { events[name] = handler; }
    };
    vm.runInNewContext(source, {document:{ getElementById:id=>elements[id] }, window, Date, AbortController,
        FormData: class {
            constructor() { this.values = Object.fromEntries(fields.filter(field => !field.disabled).map(field => [field.name, field.value])); }
            set(key,value) { this.values[key]=value; }
        }});
    return { elements, button, fields, timers, requests, replies, events, factorEvents, form,
        async submit() { await events.submit({defaultPrevented:false, preventDefault(){}}); },
        async tick() { const [id, timer] = timers.entries().next().value; timers.delete(id); await timer.callback(); }
    };
}
test('reload resumes polling an existing job without submitting credentials', async () => {
    const f=fixture(job);
    assert.equal(f.button.disabled,true);
    assert.ok(f.fields.every(field => field.disabled));
    f.replies.push({data:{...job,status:'ready',message:'Ready for download',expires_at:Date.parse('2026-12-02T00:22:40Z')/1000,sha256:'b'.repeat(64)}});
    await f.tick();
    assert.equal(f.requests.length,1);
    assert.match(f.requests[0].url,/backup_status=1/);
    assert.equal(f.elements['database-backup-download'].href,'database_backup_download.php?job='+job.id);
    assert.equal(f.elements['database-backup-download'].hidden,false);
    assert.match(f.elements['database-backup-checksum'].textContent, /Available until Dec 1, 2026, 6:22:40 PM CST/);
    assert.equal(f.button.disabled,false);
    assert.ok(f.fields.every(field => !field.disabled));
    assert.equal(f.timers.size,0);
});
test('backup authentication opens after Create, cancels without posting, and requires a fresh code', async () => {
    const f = fixture(null, true);
    const dialog = f.elements['database-backup-factor-dialog'];
    const code = f.elements.backup_admin_code;
    await f.submit();
    assert.equal(dialog.open, true);
    assert.equal(code.focused, true);
    assert.ok(f.fields.every(field => !field.disabled));
    assert.equal(code.disabled, false);
    assert.equal(f.requests.length, 0);
    await f.factorEvents.submit({preventDefault(){}});
    assert.equal(f.requests.length, 0, 'An empty code must not start a backup.');
    code.value = '123456';
    f.factorEvents.cancelClick();
    assert.equal(dialog.open, false);
    assert.equal(code.value, '');
    assert.equal(f.fields[0].value, 'password', 'Cancel preserves the password fields.');
    assert.equal(f.requests.length, 0);
    await f.submit();
    code.value = 'ABCD-EFGH-JKLM';
    f.replies.push({data:job});
    await f.factorEvents.submit({preventDefault(){}});
    await f.factorEvents.submit({preventDefault(){}});
    assert.equal(f.requests.length, 1);
    assert.equal(f.requests[0].options.body.values.admin_code, 'ABCD-EFGH-JKLM');
    assert.equal(dialog.open, false);
    assert.equal(code.value, '');
    assert.equal(code.disabled, true);
    assert.ok(f.fields.every(field => field.disabled));
});
test('rejected authentication requires another confirmation with a cleared code', async () => {
    const f = fixture(null, true);
    await f.submit();
    f.elements.backup_admin_code.value = '123456';
    f.replies.push({code:403, data:{error:'Fresh confirmation required'}});
    await f.factorEvents.submit({preventDefault(){}});
    assert.equal(f.button.disabled, false);
    assert.ok(f.fields.every(field => !field.disabled));
    assert.equal(f.elements.backup_admin_code.disabled, false);
    assert.equal(f.elements.backup_admin_code.value, '');
    await f.submit();
    assert.equal(f.elements['database-backup-factor-dialog'].open, true);
    assert.equal(f.requests.length, 1);
});
test('submission queues once, clears credentials after acknowledgment, and blocks duplicates', async () => {
    const f=fixture();
    let acknowledge;
    f.replies.push(new Promise(resolve => { acknowledge = resolve; }));
    const submitting = f.submit();
    assert.ok(f.fields.every(field => field.disabled), 'Fields lock while the start request is pending.');
    await f.submit();
    acknowledge({data:job});
    await submitting;
    assert.equal(f.requests.length,1);
    assert.equal(f.requests[0].options.method,'POST');
    assert.equal(f.requests[0].url,'database_maintenance.php', 'A named action input must not mask the form destination.');
    for (const field of f.fields) assert.equal(f.requests[0].options.body.values[field.name], 'password', 'Credentials are captured before disabling fields.');
    assert.ok(f.fields.every(field=>field.value===''));
    assert.equal(f.button.disabled,true);
    assert.ok(f.fields.every(field => field.disabled));
});
test('a lost start response checks server state without submitting the password again', async () => {
    const f=fixture(); f.replies.push(new Error('Connection lost'));
    await f.submit();
    assert.equal(f.button.disabled,true);
    assert.ok(f.fields.every(field => field.disabled));
    f.replies.push({data:job}); await f.tick();
    assert.equal(f.requests.length,2);
    assert.equal(f.requests[1].options.method,undefined);
    assert.equal(f.button.disabled,true);
});
test('temporary polling failure backs off and keeps the active job', async () => {
    const f=fixture(job); f.replies.push({code:503,data:{error:'Unavailable'}}); await f.tick();
    assert.equal(f.button.disabled,true);
    assert.equal(f.timers.values().next().value.delay,4000);
    f.replies.push({data:{...job,status:'failed',message:'Worker interrupted'}}); await f.tick();
    assert.equal(f.button.disabled,false);
    assert.ok(f.fields.every(field => !field.disabled));
    assert.equal(f.elements['database-backup-message'].textContent,'Worker interrupted');
});
test('expiration removes the stale download and allows a fresh backup', async () => {
    const f=fixture(job); f.replies.push({code:410,data:{error:'Expired'}}); await f.tick();
    assert.equal(f.button.disabled,false);
    assert.ok(f.fields.every(field => !field.disabled));
    assert.equal(f.elements['database-backup-download'].hidden,true);
    assert.equal(f.timers.size,0);
});

test('queued, running, and verifying jobs lock credentials after reload, including the factor dialog', () => {
    for (const status of ['queued', 'running', 'verifying']) {
        const f = fixture({...job, status}, true);
        assert.ok(f.fields.every(field => field.disabled), status);
        assert.equal(f.elements.backup_admin_code.disabled, true, status);
        assert.equal(f.button.disabled, true, status);
    }
});
