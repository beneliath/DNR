'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {mkdtempSync, rmSync} = require('node:fs');
const {tmpdir} = require('node:os');
const path = require('node:path');
const {pathToFileURL} = require('node:url');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
test('Report emails keep the correct scenery, text and responsive layout', async t => {
    const tmp = mkdtempSync(path.join(tmpdir(), 'moed-email-'));
    t.after(() => rmSync(tmp, {recursive: true, force: true}));
    execFileSync('php', ['scripts/generate_daily_digest_preview.php', '--check'], {cwd: root});
    const browser = await chromium.launch();
    t.after(() => browser.close());
    const page = await browser.newPage();
    await page.route(/^https?:/, route => route.abort());
    for (const sample of ['daily-digest', 'daily-audience-summary', 'submission', 'void']) {
        const daily = sample.startsWith('daily-');
        const file = daily ? path.join(root, 'docs', sample + '-preview.html') : path.join(tmp, sample + '.html');
        if (!daily) {
            execFileSync('php', ['scripts/generate_reimbursement_' + sample + '_preview.php', file], {cwd: root});
        }
        await page.goto(pathToFileURL(file).href);
        assert.equal(await page.locator('img').count(), 1);
        assert.ok(await page.locator('img.masthead-logo').evaluate(img => img.complete && img.naturalWidth > 0));
        const banner = page.locator('.report-banner');
        const night = sample === 'daily-audience-summary';
        const color = await banner.evaluate(async el => {
            const img = new Image();
            img.src = el.getAttribute('background');
            await img.decode();
            return getComputedStyle(el).backgroundColor;
        });
        assert.equal(color, night ? 'rgb(34, 36, 67)' : 'rgb(238, 237, 255)', sample);
        for (const width of [840, 621, 600, 390, 320]) {
            await page.setViewportSize({width, height: 844});
            const overflow = await page.evaluate(() => Array.from(document.querySelectorAll('html,td,th,h1,a,p,div'))
                .filter(node => node.clientWidth && node.scrollWidth > node.clientWidth + 2)
                .map(node => node.textContent.trim().slice(0, 24)));
            assert.deepEqual(overflow, [], sample + ' at ' + width);
            if (width <= 620) {
                const space = await banner.evaluate(el => el.getBoundingClientRect().bottom
                    - el.querySelector('.report-copy').getBoundingClientRect().bottom);
                assert.ok(space >= 107, 'The scenery sits below the mobile heading');
            }
            if (sample === 'submission') {
                assert.equal(await page.locator('.reimbursement-email-label').first().isVisible(), width <= 620);
                assert.equal(await page.locator('.reimbursement-email-expenses thead').isVisible(), width > 620);
            }
        }
        await page.locator('h1').evaluate(el => el.textContent = 'LongName'.repeat(18));
        if (sample === 'submission') {
            await page.locator('.reimbursement-email-expenses td:nth-child(2) div').last()
                .evaluate(el => el.textContent = 'VeryLongFilename'.repeat(10) + '.pdf');
        }
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320);
    }
});
