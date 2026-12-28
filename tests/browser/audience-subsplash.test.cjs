'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

async function checkManualSync(page, progress) {
    const start = page.getByRole('button', {name:'Sync Now'});
    const activity = page.locator('[data-subsplash-activity]');
    const bar = page.locator('.subsplash-progress progress');
    const version = page.locator('#subsplash-settings-form input[name=version]');
    const requests = [];
    const queued = {...progress, active:true, phase:'queued', activity:'Sync queued', donations:null, poll_ms:350};
    const profiles = {...queued, phase:'profiles', activity:'Downloading donor profiles',
        step:'Step 2 of 3 · Donor profiles', downloading:true, done:300, total:1393};
    const updates = [profiles, {...profiles, done:600},
        {...queued, phase:'publish', activity:'Validating and publishing', step:'Step 3 of 3 · Validating and publishing'},
        {...progress, completed_at:'2026-12-14 21:31:00', last_success:'Dec 14, 2026, 3:31 PM CST', poll_ms:30000}];
    // Hold each response until the preceding UI state has been checked, even on a busy CI host.
    const releases = [];
    const gates = [queued, ...updates].map(() => new Promise(resolve => releases.push(resolve)));
    await page.route('**/audience.php?status=1*', async route => {
        const request = route.request();
        requests.push(request.method());
        if (request.method() === 'POST') {
            if (requests.length > 1) return route.fulfill({status:400, json:{error:'Enable scheduled sync before choosing Sync Now.'}});
            await gates[0];
            return route.fulfill({json:{queued_version:2, progress:queued}});
        }
        await gates[requests.length - 1];
        return route.fulfill({json:{progress:updates.shift()}});
    });
    await page.locator('#subsplash-secret').fill('unsaved-secret');
    const posted = page.waitForRequest(request => request.method() === 'POST', {timeout:3000});
    await start.click();
    const body = (await posted).postData();
    assert.match(body, /fixture-token/);
    assert.match(body, /subsplash_sync/);
    assert.doesNotMatch(body, /client_secret|client_id|unsaved/);
    assert.equal(await activity.innerText(), 'Starting sync');
    assert.ok(await start.isDisabled());
    assert.ok(await page.locator('.subsplash-download-spinner').isVisible());
    await start.evaluate(button => button.click());
    releases.shift()();
    await activity.getByText('Sync queued').waitFor({timeout:3000});
    assert.equal(await bar.getAttribute('value'), null);
    for (const count of ['300 of 1,393 · 21%', '600 of 1,393 · 43%']) {
        releases.shift()();
        await page.locator('[data-subsplash-count]').getByText(count).waitFor({timeout:3000});
        assert.equal(await bar.getAttribute('max'), '1393');
        assert.ok(await start.isDisabled());
    }
    for (const phase of ['Validating and publishing', 'Sync complete']) {
        releases.shift()();
        await activity.getByText(phase).waitFor({timeout:3000});
    }
    assert.deepEqual(requests, ['POST','GET','GET','GET','GET']);
    assert.ok(await start.isEnabled());
    assert.ok(await bar.isHidden());
    assert.equal(await page.locator('[data-subsplash-success]').innerText(), 'Dec 14, 2026, 3:31 PM CST');
    assert.equal(await page.locator('#subsplash-client').inputValue(), 'unsaved');
    assert.equal(await page.locator('#subsplash-secret').inputValue(), 'unsaved-secret');
    assert.equal(await version.inputValue(), '2');
    await start.click();
    await page.locator('[data-subsplash-error]').getByText('Enable scheduled sync').waitFor({timeout:3000});
    assert.ok(await start.isEnabled());
    assert.equal(await version.inputValue(), '2');
}

(async () => {
    const html = execFileSync('php', ['tests/browser/audience-subsplash-fixture.php'], {cwd:root, encoding:'utf8'});
    assert.match(html, /data-audience-tooltip="Set up Subsplash API access,[^"]*donation totals[^"]*"/);
    assert.match(html, /<td>skipped-fixture<\/td><td>Missing donor<\/td>/);
    const editorHtml = execFileSync('php', ['tests/browser/audience-subsplash-fixture.php', 'editor'], {cwd:root, encoding:'utf8'});
    for (const role of ['editor','test-editor','test-admin']) {
        const page = role === 'editor' ? editorHtml : execFileSync('php', ['tests/browser/audience-subsplash-fixture.php', role], {cwd:root, encoding:'utf8'});
        assert.match(page, /view=subsplash" aria-current="page" data-audience-tooltip="[^"]*donation totals[^"]*">Subsplash Sync<\/a>/, role);
        assert.doesNotMatch(page, /Set up Subsplash API access/, role);
        assert.match(page, /subsplash-overview/, role);
        assert.match(page, /API Activity[\s\S]*Last Completed Sync/, role);
        assert.doesNotMatch(page, /data-subsplash-status-url|subsplash-settings-form|Connection verified|TEST0001|Review Connection Details/, role);
    }
    const browser = await chromium.launch();
    try {
        for (const width of [1440, 390]) {
            const page = await browser.newPage({viewport:{width, height:1000}, timeZoneId:'UTC', hasTouch:width < 500});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme', dark ? 'dark' : 'light'), width > 500);
            let progress, monitor;
            await page.route('http://subsplash.test/**', route => {
                const url = new URL(route.request().url());
                if (url.searchParams.has('status')) return route.fulfill({json:{progress,monitor}});
                if (url.pathname === '/audience.php') return route.fulfill({contentType:'text/html', body:url.searchParams.has('editor') ? editorHtml : html});
                const file = path.join(root, 'src', url.pathname);
                if (!fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({status:404});
                return route.fulfill({path:file});
            });
            const checkSyncHelp = async canConfigure => {
                const link = page.locator('#audience-sidebar a[href="audience.php?view=subsplash"]');
                await link.hover();
                const bubble = page.locator('#' + await link.getAttribute('aria-describedby'));
                await bubble.waitFor({state:'visible', timeout:3000});
                const text = await bubble.innerText();
                assert.match(text, /daily donation totals.*failed requests/);
                assert.equal(text.includes('Set up Subsplash API access'), canConfigure);
                assert.equal(await link.locator('kbd').isVisible(), true);
                await page.keyboard.press('Escape');
            };
            await page.goto('http://subsplash.test/audience.php?view=subsplash');
            if (width > 860) {
                await checkSyncHelp(true);
                const heading = await page.locator('.audience-page-heading').boundingBox();
                const panel = await page.locator('.subsplash-connection').boundingBox();
                assert.equal(panel.y - (heading.y + heading.height), panel.x - heading.x, 'Subsplash top and left gaps match');
            }
            const chart = page.locator('.subsplash-monitor .subsplash-donations');
            await chart.getByText('No synced donations in this period').waitFor({timeout:5000});
            assert.match(await chart.locator('[data-donations-detail]').textContent(), /^Daily totals.*3:30 PM CST/);
            assert.deepEqual(await chart.locator('.subsplash-donation-times span').allTextContents(),
                ['Sep 16', 'Oct 8', 'Oct 31', 'Nov 22', 'Dec 14']);
            assert.equal(await chart.locator('[data-donations-total]').textContent(), '0 donations totaling $0.00');
            assert.equal(await chart.locator('.amount-line').count(), 0);
            assert.equal(await chart.locator('.subsplash-donation-legend').isVisible(), false);
            progress = await page.locator('[data-subsplash-initial]').evaluate(node => JSON.parse(node.dataset.subsplashInitial));
            Object.assign(progress, {enabled:true, schedule:'Schedule enabled', poll_ms:30000});
            const bins = progress.donations.bins;
            bins[0] = 1; bins[8] = 3; bins[45] = 7; bins[89] = 4;
            const cents = progress.donations.cents;
            cents[0] = 1025; cents[8] = 1545; cents[45] = 12219651; cents[89] = 123457;
            progress.donations.total_label = '15 donations totaling $123,456.78';
            const adminApi = page.locator('.subsplash-api');
            monitor = html.match(/<section class="audience-panel subsplash-api"[\s\S]*?<\/section>/)[0]
                .replace('4 requests · 200 ms avg', '7 requests · 250 ms avg');
            await page.locator('#subsplash-client').fill('unsaved');
            await page.getByText('Refresh Status').click();
            await chart.getByText('15 donations totaling $123,456.78').waitFor({timeout:5000});
            assert.equal(await adminApi.getByRole('heading', {name:'Review Connection Details (2)'}).isVisible(), true);
            const profile = adminApi.getByRole('link', {name:'Casey Sample #17'});
            assert.equal(await profile.getAttribute('href'), 'audience.php?view=contact&id=17');
            assert.equal(await profile.getAttribute('target'), '_blank');
            assert.equal(await adminApi.getByText(/Linked profiles disagree/).isVisible(), true);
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
            await adminApi.locator('g[data-count^="7 requests"]').waitFor({state:'attached', timeout:5000});
            await adminApi.getByRole('slider').focus();
            await adminApi.getByRole('slider').press('End');
            assert.match(await adminApi.locator('.subsplash-api-tip').innerText(), /7 requests · 250 ms avg/);
            await adminApi.getByRole('slider').press('Escape');
            await checkManualSync(page, progress);
            await page.goto('http://subsplash.test/audience.php?view=subsplash&editor=1');
            if (width > 860) await checkSyncHelp(false);
            const overview = page.locator('.subsplash-overview');
            await overview.getByText('4 donations totaling $1,234.57').waitFor({timeout:5000});
            assert.equal(await overview.locator('details').count(), 2);
            assert.ok(await overview.getByRole('heading', {name:'API Activity'}).isVisible());
            assert.equal(await overview.locator('.subsplash-api svg g').count(), 24);
            assert.ok(await overview.locator('.amount-line').isVisible());
            assert.equal(await page.locator('[data-subsplash-status-url], .subsplash-issues, #subsplash-settings-form, .subsplash-monitor').count(), 0);
            const track = await overview.getByRole('slider', {name:'Donations by Calendar Day'}).boundingBox();
            await page.mouse.move(track.x + track.width - 1, track.y + track.height / 2);
            assert.match(await overview.locator('[data-donations-detail]').textContent(), /Dec 14, 2026.*4 donations so far totaling \$1,234\.57$/);
            await page.mouse.move(0, 0);
            assert.match(await overview.locator('[data-donations-detail]').textContent(), /^Daily totals/);
            const api = overview.locator('.subsplash-api-plot');
            const tip = api.locator('.subsplash-api-tip');
            const lastRequest = overview.locator('.subsplash-api-last');
            const hour = api.getByRole('slider', {name:'API Requests by Hour'});
            await api.scrollIntoViewIfNeeded();
            const bounds = await api.boundingBox();
            assert.equal(await api.locator('title').count(), 0);
            await page.mouse.move(bounds.x + 1, bounds.y + 2);
            assert.equal(await tip.isVisible(), true);
            assert.match(await tip.innerText(), /0 requests$/);
            const firstBox = await tip.boundingBox();
            assert.ok(Math.abs(firstBox.x + firstBox.width / 2 - (bounds.x + bounds.width / 2)) < 1);
            assert.ok(firstBox.y + firstBox.height < bounds.y);
            assert.equal(await api.locator('g:first-of-type.is-active').count(), 1);
            assert.equal(await lastRequest.isVisible(), width > 720);
            await page.mouse.move(bounds.x + bounds.width - 1, bounds.y + 1);
            assert.match(await tip.innerText(), /CST\s+4 requests · 200 ms avg\s+1 failed · 1 rate limited · 1 retry/);
            const rect = await tip.boundingBox();
            assert.deepEqual(rect, firstBox, 'Hourly data box stays fixed across empty and busy hours');
            assert.deepEqual(await api.boundingBox(), bounds);
            assert.equal(await api.locator('g:last-of-type.is-active').count(), 1);
            assert.ok(rect.x >= bounds.x - 1 && rect.x + rect.width <= bounds.x + bounds.width + 1);
            await page.mouse.move(0,0);
            assert.ok(await tip.isHidden());
            assert.ok(await lastRequest.isVisible());
            if (width < 500) await page.touchscreen.tap(bounds.x + 3, bounds.y + 20);
            else await hour.focus();
            assert.ok(await tip.isVisible());
            await hour.press('End');
            await hour.press('ArrowLeft');
            assert.match(await hour.getAttribute('aria-valuetext'), /2 requests · 200 ms avg/);
            assert.deepEqual(await tip.boundingBox(), firstBox);
            await hour.press('Escape');
            assert.ok(await tip.isHidden());
            await overview.getByText('How Donors Are Matched').click();
            assert.ok(await overview.locator('details').last().getAttribute('open') !== null);
            assert.deepEqual(errors, []);
            await page.close();
        }
        console.log('Subsplash live sync, error handling, donation and API charts passed on desktop and mobile.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
