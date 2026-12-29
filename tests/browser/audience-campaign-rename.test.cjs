'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {test} = require('node:test');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const {expandRowActions} = require('./helpers/responsive-workspace.cjs');
const root = path.resolve(__dirname, '../..');

test('campaign rename controls allow drafts and exclude sent campaigns', async () => {
    const browser = await chromium.launch({headless: true});
    const errors = [];
    async function open(width, role, status, mode = '', view = 'campaign') {
        const page = await browser.newPage({viewport: {width, height: 1050}});
        page.setDefaultTimeout(5000);
        page.on('pageerror', error => errors.push(error.message));
        const html = execFileSync('php', ['tests/browser/audience-campaign-lifecycle-fixture.php', role, status, mode, view], {cwd: root, encoding: 'utf8'});
        assert.ok(!/(?:Warning|Fatal error):/.test(html));
        await page.addInitScript(() => {
            window.submissions = [];
            document.addEventListener('submit', event => {
                if (event.defaultPrevented || event.target.method === 'dialog') return;
                event.preventDefault();
                window.submissions.push(Object.fromEntries(new FormData(event.target)));
            });
        });
        await page.route('http://campaigns.test/**', route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/admin_unlock_status.php') return route.fulfill({json: {unlocked: false}});
            if (url.pathname.startsWith('/assets/')) {
                const file = path.join(root, 'src', url.pathname);
                return fs.existsSync(file) ? route.fulfill({path: file}) : route.fulfill({status: 404});
            }
            return route.fulfill({contentType: 'text/html', body: html});
        });
        await page.goto('http://campaigns.test/audience.php?view=' + view + (view === 'campaign' ? '&id=7' : ''));
        return page;
    }
    try {
        for (const width of [390, 1600]) {
            for (const role of ['admin', 'editor', 'reviewer']) {
                for (const status of ['draft', 'scheduled', 'sent', 'paused']) {
                    const page = await open(width, role, status);
                    const rename = page.locator('.campaign-editor-title [data-campaign-op="rename"]');
                    const editable = status === 'draft' && role !== 'reviewer';
                    assert.equal(await rename.count(), editable ? 1 : 0, role + ' / ' + status);
                    if (editable) {
                        assert.equal(await rename.textContent(), 'Rename');
                        const title = await page.locator('.campaign-editor-title h1').boundingBox();
                        const button = await rename.boundingBox();
                        const gap = button.x - title.x - title.width;
                        assert.ok(gap >= 15 && gap <= 18, 'Rename sits beside the title with a 16px gap');
                        await rename.click();
                        const dialog = page.getByRole('dialog', {name: 'Rename Campaign'});
                        const name = dialog.getByRole('textbox', {name: 'Campaign Name'});
                        assert.equal(await name.inputValue(), 'Draft newsletter');
                        assert.equal(await dialog.locator('form').getAttribute('action'), 'audience.php?view=campaign&id=7');
                        await name.fill('Unsaved name');
                        await dialog.getByRole('button', {name: 'Cancel', exact: true}).click();
                        assert.equal(await page.locator('.campaign-editor-title h1').textContent(), 'Draft newsletter');
                        assert.equal(await page.evaluate(() => window.submissions.length), 0);
                        await rename.click();
                        assert.equal(await name.inputValue(), 'Draft newsletter');
                        await name.fill('');
                        await dialog.getByRole('button', {name: 'Save', exact: true}).click();
                        assert.equal(await page.evaluate(() => window.submissions.length), 0);
                        await name.fill('Renamed & revised campaign');
                        await dialog.getByRole('button', {name: 'Save', exact: true}).click();
                        const {_form_reminder, ...fields} = await page.evaluate(() => window.submissions.at(-1));
                        assert.equal(JSON.parse(_form_reminder).pending, true);
                        assert.deepEqual(fields, {
                            csrf_token: 'fixture-token', action: 'campaign_operation', operation: 'rename',
                            'selected[]': '7', 'versions[7]': '3', name: 'Renamed & revised campaign',
                        });
                    }
                    assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false);
                    await page.close();
                }
            }
        }
        for (const mode of ['long-name', 'rename-error']) {
            const page = await open(390, 'editor', 'draft', mode);
            if (mode === 'rename-error') {
                const dialog = page.getByRole('dialog', {name: 'Rename Campaign'});
                await dialog.waitFor({state: 'visible'});
                assert.equal(await dialog.getByRole('textbox', {name: 'Campaign Name'}).inputValue(), 'Renamed & revised campaign');
                assert.equal(await dialog.locator('[name="versions[7]"]').inputValue(), '2');
                assert.match(await dialog.getByRole('alert').textContent(), /campaign changed/);
            } else {
                assert.equal(await page.locator('.campaign-editor-title [data-campaign-op="rename"]').isVisible(), true);
                assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false);
            }
            await page.close();
        }
        for (const width of [390, 1600]) {
            for (const role of ['admin', 'editor', 'reviewer']) {
                const page = await open(width, role, 'active', '', 'campaigns');
                for (const name of ['Draft newsletter', 'Scheduled newsletter', 'Sent newsletter']) {
                    const row = page.getByRole('row').filter({has: page.locator('.campaign-name', {hasText: name})});
                    await expandRowActions(row.locator('.campaign-row-actions'));
                    const rename = row.locator('[data-campaign-op="rename"]');
                    assert.equal(await rename.count(), role !== 'reviewer' && name !== 'Sent newsletter' ? 1 : 0, role + ' / ' + name);
                    if (name === 'Draft newsletter' && role !== 'reviewer') {
                        await rename.click();
                        const dialog = page.getByRole('dialog', {name: 'Rename Campaign'});
                        assert.equal(await dialog.getByRole('textbox', {name: 'Campaign Name'}).inputValue(), name);
                        await dialog.getByRole('button', {name: 'Cancel', exact: true}).click();
                    }
                    assert.equal(await row.locator('[data-campaign-op="replicate"]').count(), role !== 'reviewer' ? 1 : 0);
                }
                await page.close();
            }
        }
        for (const mode of ['sent-history', 'sent-without-date']) {
            const page = await open(1600, 'editor', 'active', mode, 'campaigns');
            const name = mode === 'sent-history' ? 'Draft newsletter' : 'Sent newsletter';
            const row = page.getByRole('row').filter({has: page.locator('.campaign-name', {hasText: name})});
            assert.equal(await row.locator('[data-campaign-op="rename"]').count(), 0, mode);
            await page.close();
        }
        const sentHistory = await open(390, 'editor', 'draft', 'sent-history');
        assert.equal(await sentHistory.locator('.campaign-editor-title [data-campaign-op="rename"]').count(), 0);
        await sentHistory.close();
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});
