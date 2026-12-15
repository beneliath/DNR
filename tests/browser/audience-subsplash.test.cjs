'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

(async () => {
    const html = execFileSync('php', ['tests/browser/audience-subsplash-fixture.php'], {cwd:root, encoding:'utf8'});
    const editorHtml = execFileSync('php', ['tests/browser/audience-subsplash-fixture.php', 'editor'], {cwd:root, encoding:'utf8'});
    for (const role of ['editor','test-editor','test-admin']) {
        const page = role === 'editor' ? editorHtml : execFileSync('php', ['tests/browser/audience-subsplash-fixture.php', role], {cwd:root, encoding:'utf8'});
        assert.match(page, /view=subsplash" aria-current="page">Subsplash Sync<\/a>/, role);
        assert.match(page, /subsplash-overview/, role);
        assert.match(page, /API Activity[\s\S]*Last Completed Sync/, role);
        assert.doesNotMatch(page, /data-subsplash-status-url|subsplash-settings-form|Connection verified|TEST0001/, role);
    }
    const browser = await chromium.launch();
    try {
        for (const width of [1440, 390]) {
            const page = await browser.newPage({viewport:{width, height:1000}, timeZoneId:'UTC', hasTouch:width < 500});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme', dark ? 'dark' : 'light'), width > 500);
            let progress;
            await page.route('http://subsplash.test/**', route => {
                const url = new URL(route.request().url());
                if (url.searchParams.has('status')) return route.fulfill({json:{progress}});
                if (url.pathname === '/audience.php') return route.fulfill({contentType:'text/html', body:url.searchParams.has('editor') ? editorHtml : html});
                const file = path.join(root, 'src', url.pathname);
                if (!fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({status:404});
                return route.fulfill({path:file});
            });
            await page.goto('http://subsplash.test/audience.php?view=subsplash');
            const chart = page.locator('.subsplash-monitor .subsplash-donations');
            await chart.getByText('No synced donations in this period').waitFor({timeout:5000});
            assert.match(await chart.locator('[data-donations-detail]').textContent(), /^Daily totals.*3:30 PM CST/);
            assert.deepEqual(await chart.locator('.subsplash-donation-times span').allTextContents(),
                ['Sep 16', 'Oct 8', 'Oct 31', 'Nov 22', 'Dec 14']);
            assert.equal(await chart.locator('[data-donations-total]').textContent(), '0 donations totaling $0.00');
            assert.equal(await chart.locator('.amount-line').count(), 0);
            assert.equal(await chart.locator('.subsplash-donation-legend').isVisible(), false);
            progress = await page.locator('[data-subsplash-initial]').evaluate(node => JSON.parse(node.dataset.subsplashInitial));
            const bins = progress.donations.bins;
            bins[0] = 1; bins[8] = 3; bins[45] = 7; bins[89] = 4;
            const cents = progress.donations.cents;
            cents[0] = 1025; cents[8] = 1545; cents[45] = 12219651; cents[89] = 123457;
            progress.donations.total_label = '15 donations totaling $123,456.78';
            await page.locator('#subsplash-client').fill('unsaved');
            await page.getByText('Refresh Status').click();
            await chart.getByText('15 donations totaling $123,456.78').waitFor({timeout:5000});
            const bars = chart.locator('svg rect:not(.interval-marker)');
            assert.equal(await bars.count(), 90);
            assert.equal(await chart.locator('.subsplash-donation-legend').isVisible(), true);
            const line = chart.locator('.amount-line');
            const points = await line.evaluate(node => Array.from(node.points, p => [p.x, p.y]));
            assert.equal(points.length, 90);
            assert.deepEqual(points[1], [15, 100]);
            assert.equal(points[45][0], 455);
            assert.deepEqual(await chart.locator('.amount-scale span').allTextContents(), ['$160,000', '$120,000', '$80,000', '$40,000', '$0']);
            assert.ok(Math.abs(points[45][1] - 100 * (1 - 122196.51 / 160000)) < .001);
            assert.notEqual(await line.evaluate(n => getComputedStyle(n).stroke), await bars.first().evaluate(n => getComputedStyle(n).fill));
            assert.equal(await bars.nth(1).getAttribute('height'), '0');
            assert.ok(Number(await bars.nth(45).getAttribute('height')) > Number(await bars.last().getAttribute('height')));
            assert.equal(await page.locator('#subsplash-client').inputValue(), 'unsaved');
            const cursor = chart.getByRole('slider', {name:'Donations by Calendar Day'});
            const box = await cursor.boundingBox();
            await page.mouse.move(box.x + box.width * 45.5 / bins.length, box.y + box.height / 2);
            assert.match(await chart.locator('[data-donations-detail]').textContent(), /Oct 31.*7 donations totaling \$122,196\.51$/);
            if (width < 500) {
                await page.touchscreen.tap(box.x + box.width * 8.5 / bins.length, box.y + box.height / 2);
                assert.match(await chart.locator('[data-donations-detail]').textContent(), /3 donations totaling \$15\.45$/);
            }
            await cursor.press('End');
            assert.match(await cursor.getAttribute('aria-valuetext'), /Dec 14, 2026.*4 donations so far totaling \$1,234\.57$/);
            await cursor.press('Home');
            assert.match(await cursor.getAttribute('aria-valuetext'), /Sep 16, 2026.*1 donation totaling \$10\.25$/);
            await cursor.press('ArrowRight');
            assert.match(await chart.locator('[data-donations-detail]').textContent(), /Sep 17, 2026.*0 donations totaling \$0\.00$/);
            assert.ok(await chart.evaluate(node => node.scrollWidth <= node.clientWidth && node.getBoundingClientRect().right <= innerWidth));
            await page.goto('http://subsplash.test/audience.php?view=subsplash&editor=1');
            const overview = page.locator('.subsplash-overview');
            await overview.getByText('4 donations totaling $1,234.57').waitFor({timeout:5000});
            assert.equal(await overview.locator('details').count(), 2);
            assert.ok(await overview.getByRole('heading', {name:'API Activity'}).isVisible());
            assert.equal(await overview.locator('.subsplash-api svg g').count(), 24);
            assert.ok(await overview.locator('.amount-line').isVisible());
            assert.equal(await page.locator('[data-subsplash-status-url], .subsplash-issues, #subsplash-settings-form, .subsplash-monitor').count(), 0);
            const track = await overview.getByRole('slider').boundingBox();
            await page.mouse.move(track.x + track.width - 1, track.y + track.height / 2);
            assert.match(await overview.locator('[data-donations-detail]').textContent(), /Dec 14, 2026.*4 donations so far totaling \$1,234\.57$/);
            await page.mouse.move(0, 0);
            assert.match(await overview.locator('[data-donations-detail]').textContent(), /^Daily totals/);
            await overview.getByText('How Donors Are Matched').click();
            assert.ok(await overview.locator('details').last().getAttribute('open') !== null);
            assert.deepEqual(errors, []);
            await page.close();
        }
        console.log('Subsplash donation chart passed for empty data, refresh, counts, time zone, keyboard and narrow layouts.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
