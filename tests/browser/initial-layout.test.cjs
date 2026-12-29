'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const delayed = new Set(['task-form.min.js', 'workflow-ui.min.js', 'record-workspace.min.js', 'inquiry-workflow.min.js', 'page-actions.min.js', 'form-reminders.min.js']);
const fixtures = [
    ['task', '.form-section, #task-selected-record, .engagement-page-actions'],
    ['task-linked', '.form-section, #task-selected-record, .engagement-page-actions'],
    ['task-duplicate', '.form-section, #task-selected-record, .engagement-page-actions'],
    ...['tasks', 'contacts', 'organizations', 'speakers', 'engagements', 'email_templates', 'standard_tasks', 'inquiries', 'reimbursements', 'reimbursement_requests', 'reimbursement_cost_centers', 'audit_log'].flatMap(page =>
        (page === 'reimbursements' ? ['none', 'archived', 'saved', 'saved-legacy']
            : ['speakers', 'audit_log'].includes(page) ? ['none'] : ['none', 'archived']).map(state =>
            ['list:' + page, '.page-heading, .summary-grid, .list-context-tabs, .list-context-tabs a, .list-controls, .list-filter-summary, .list-search-form input[type=search], .engagement-date-window label, .engagement-filter-group, .reimbursement-selection-summary, .inquiry-filter-bar, table, tbody tr, tbody td, #after-content', state])),
    ['affiliations', '.contact-affiliation-row, .contact-affiliation-actions, [data-add-affiliation], #after-content'],
    ['inquiry', '.form-draft-panel, .form-section, .engagement-page-actions'],
    ...['draft', 'draft-chron'].flatMap(name => ['none', 'saved', 'stale', 'cleared'].map(state => [name, '.form-draft-panel, #after-content', state]))
].filter(([name]) => !process.env.DNR_LAYOUT_CASE || name === process.env.DNR_LAYOUT_CASE);

(async () => {
    const browser = await chromium.launch({headless: true});
    let checks = 0;
    const activeLayouts = new Map();
    try {
        for (const width of [390, 1440]) {
            for (const [name, selector, draftState = 'none'] of fixtures) {
                const html = execFileSync('php', ['tests/browser/initial-layout-fixture.php', name, draftState], {cwd: root, encoding: 'utf8'});
                const page = await browser.newPage({viewport: {width, height: 1000}});
                page.setDefaultTimeout(8000);
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.addInitScript(({state, name}) => {
                    localStorage.setItem('theme', 'dark');
                    if (name.startsWith('list:') || state === 'none') return;
                    localStorage.setItem('dnr.form-draft.layout-fixture.layout', JSON.stringify({
                        fields: [{name: 'name', type: 'text', value: 'A saved name'}],
                        version: state === 'stale' ? 'older-version' : (name === 'draft-chron'
                            ? '[["engagement_version","1"],["chron_entry_versions[8]","2"],["chron_entry_versions[9]","3"],["record",""]]'
                            : '[["version","1"],["record",""]]'),
                        at: Date.now(), expires: Date.now() + 60000
                    }));
                }, {state: draftState, name});
                let release, hold;
                await page.route('https://initial-layout.test/**', async route => {
                    const url = new URL(route.request().url());
                    if (url.pathname.startsWith('/assets/')) {
                        if (delayed.has(path.basename(url.pathname)) || (name.startsWith('list:')
                            && ['date-picker.min.js', 'reimbursements.js'].includes(path.basename(url.pathname)))) await hold;
                        return route.fulfill({path: path.join(root, 'src', url.pathname)});
                    }
                    return route.fulfill({contentType: 'text/html', body: html});
                });
                const geometry = () => page.locator(selector).evaluateAll(nodes => nodes.filter(node => node.getClientRects().length).map(node => {
                    const rect = node.getBoundingClientRect();
                    return [node.tagName, Math.round(rect.x), Math.round(rect.y), Math.round(rect.width), Math.round(rect.height)];
                }));
                try {
                    const url = 'https://initial-layout.test/' + (name.startsWith('list:') ? name.slice(5) : name) + '.php';
                    for (const reload of [false, true]) {
                        hold = new Promise(resolve => { release = resolve; });
                        if (reload) await page.reload({waitUntil: 'commit'});
                        else await page.goto(url, {waitUntil: 'commit'});
                        await page.locator('[data-initial-layout-parsed]').waitFor({state: 'attached'});
                        // Compare deferred-script effects with the same fonts on both sides.
                        await page.evaluate(async () => {
                            await new Promise(requestAnimationFrame);
                            await document.fonts.ready;
                        });
                        const initial = await geometry();
                        const fields = name === 'inquiry' ? await page.locator('.inquiry-form [id]').evaluateAll(nodes => Object.fromEntries(nodes.map(node => {
                            const rect = node.getBoundingClientRect();
                            return [node.id, [Math.round(rect.y), Math.round(rect.height)]];
                        }))) : null;
                        assert.ok(initial.length > 0, name + ' has visible content while deferred scripts load');
                        release();
                        await page.waitForLoadState('load');
                        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                        if (fields && JSON.stringify(await geometry()) !== JSON.stringify(initial)) {
                            const changed = await page.locator('.inquiry-form [id]').evaluateAll((nodes, fields) => nodes.map(node => {
                                const rect = node.getBoundingClientRect(), next = [Math.round(rect.y), Math.round(rect.height)];
                                return JSON.stringify(next) === JSON.stringify(fields[node.id]) ? null : [node.id, fields[node.id], next];
                            }).filter(Boolean), fields);
                            console.error('Changed inquiry controls', changed);
                        }
                        assert.deepEqual(await geometry(), initial, name + ' / ' + draftState + ' / ' + width + ' keeps its first rendered positions');
                        if (name.startsWith('draft')) {
                            const status = await page.locator('.form-draft-panel [role=status]').textContent();
                            assert.match(status, draftState === 'saved' ? /^Draft available/ : draftState === 'stale' ? /^The record changed/ : /^No saved draft/);
                        }
                        checks++;
                    }
                    if (name.startsWith('list:') && name !== 'list:audit_log') {
                        if (name === 'list:engagements') {
                            const group = page.locator('.engagement-filter-group');
                            const selected = group.locator('[aria-current="true"]');
                            assert.equal(await selected.innerText(), draftState === 'archived' ? 'Completed' : 'Scheduled');
                            const layout = await group.evaluate(el => {
                                const strip = el.querySelector('.engagement-filter-options');
                                const current = strip.querySelector('[aria-current="true"]');
                                const view = strip.getBoundingClientRect(), choice = current.getBoundingClientRect();
                                const centers = [...el.querySelectorAll('.control-label, .sort-button')].map(item => {
                                    const box = item.getBoundingClientRect();
                                    return box.top + box.height / 2;
                                });
                                return {centers, visible: choice.left >= view.left - 1 && choice.right <= view.right + 1,
                                    overflow: strip.scrollWidth - strip.clientWidth, shadow: getComputedStyle(current).boxShadow};
                            });
                            assert.equal(layout.centers.length, 6);
                            assert.ok(Math.max(...layout.centers) - Math.min(...layout.centers) <= 1, 'Lifecycle stays on one row');
                            assert.ok(layout.visible, 'The selected lifecycle is in view');
                            if (width === 1440) assert.equal(layout.overflow, 0, 'All lifecycle choices fit on desktop');
                            assert.match(layout.shadow, /0px 0px 0px 1px inset/, 'Selected lifecycle has an even inset stroke');
                        }
                        const filters = name === 'list:tasks' ? ['all', 'overdue', 'today', 'upcoming', 'waiting', 'completed']
                            : name === 'list:engagements' ? ['active', 'postponed', 'canceled', 'completed'] : [];
                        assert.equal(await page.locator('main .landscape').count(), filters.length ? 1 : 0, name + ' scenery');
                        if (filters.length) {
                            const links = page.locator('.dashboard-heading a.summary-card');
                            const parameter = name === 'list:tasks' ? 'view' : 'lifecycle';
                            const values = await links.evaluateAll((nodes, key) =>
                                nodes.map(node => new URL(node.href).searchParams.get(key)), parameter);
                            assert.deepEqual(values, filters, name + ' preserves each summary filter');
                            assert(await links.evaluateAll(nodes => nodes.every(node => {
                                const label = node.querySelector('small').getBoundingClientRect();
                                const card = node.getBoundingClientRect();
                                return label.width > 0 && label.right <= card.right + 1 && label.bottom <= card.bottom + 1;
                            })), name + ' keeps each filter label within its link');
                        }
                        if (name === 'list:inquiries' && width === 390) {
                            const search = await page.locator('.inquiry-search-field input').boundingBox();
                            const owner = await page.locator('.inquiry-filter-controls select[name=owner]').boundingBox();
                            assert.ok(Math.abs(owner.x - search.x) < 1 && Math.abs(owner.width - search.width) < 1,
                                'Stacked pipeline filters align with the search field');
                        }
                        if (name !== 'list:speakers') {
                            const badges = page.locator('.list-context-tabs .list-count-badge');
                            assert.deepEqual(await badges.allTextContents(), name === 'list:reimbursement_cost_centers' ? ['1,234','12','0'] : ['1,234','0']);
                            assert(await badges.evaluateAll(nodes => nodes.every(node => {
                                const badge = node.getBoundingClientRect(), tab = node.parentElement.getBoundingClientRect();
                                const label = node.previousElementSibling.getBoundingClientRect();
                                return badge.x >= label.right + 7 && badge.right <= tab.right + 1 && badge.bottom <= tab.bottom;
                            })), name + ' keeps count badges beside their labels without clipping');
                        }
                        // Content and action availability may change, but the controls used
                        // to switch visibility must stay under the pointer after navigation.
                        const stable = await page.locator('.page-heading, .summary-grid, .list-context-tabs, .list-context-tabs a, .list-search-form input[type=search], .engagement-date-window label, .engagement-filter-group').evaluateAll(nodes => nodes.map(node => {
                            const rect = node.getBoundingClientRect();
                            return [Math.round(rect.x), Math.round(rect.y), Math.round(rect.width), Math.round(rect.height)];
                        }));
                        const key = name + '/' + width;
                        if (draftState === 'none') activeLayouts.set(key, stable);
                        else assert.deepEqual(stable, activeLayouts.get(key), name + ' keeps controls in place when visibility changes');
                    }
                    if (name.startsWith('draft') && draftState === 'saved') {
                        if (name === 'draft-chron') await page.locator('.form-draft-panel > summary').click();
                        await page.getByRole('button', {name: 'Restore Draft', exact: true}).click();
                        assert.equal(await page.locator('[name="name"]').inputValue(), 'A saved name');
                        assert.match(await page.locator('.form-draft-panel [role=status]').textContent(), /^Draft restored\./);
                    }
                    assert.deepEqual(errors, []);
                } finally {
                    release();
                    await page.close();
                }
            }
        }
        console.log('Initial layout passed for ' + checks + ' desktop/phone cases with deferred scripts held during the first paint.');
    } finally {
        await browser.close();
    }
})().catch(error => {console.error(error.stack || error); process.exitCode = 1;});
