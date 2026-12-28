'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
// The fixture has 22 active connections with email, one without email and two archived.
const unfilteredCounts = ['23', '2'];

(async () => {
    const browser = await chromium.launch({headless: true});
    let checks = 0;
    try {
        for (const width of [390, 1440]) for (const dark of [false, true]) {
            const page = await browser.newPage({viewport: {width, height: 1000}});
            page.setDefaultTimeout(6000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme', dark ? 'dark' : 'light'), dark);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.hostname !== 'status-counts.test') return route.abort();
                if (url.pathname === '/audience.php') return route.fulfill({contentType: 'text/html', body: execFileSync('php', ['tests/browser/audience-counts-fixture.php', url.search.slice(1)], {cwd: root, encoding: 'utf8'})});
                if (url.pathname === '/admin_unlock_status.php') return route.fulfill({contentType: 'application/json', body: '{"unlocked":false}'});
                const file = path.join(root, 'src', url.pathname);
                return fs.existsSync(file) && fs.statSync(file).isFile() ? route.fulfill({path: file}) : route.fulfill({status: 404, body: ''});
            });
            const badges = page.locator('[aria-label="Connection Status"] .list-count-badge');
            await page.goto('https://status-counts.test/audience.php');
            assert.deepEqual(await badges.allTextContents(), unfilteredCounts);
            assert(await badges.evaluateAll(nodes => nodes.every(node => {
                const badge = node.getBoundingClientRect(), tab = node.parentElement.getBoundingClientRect();
                return badge.x > tab.x && badge.right <= tab.right + 1 && badge.bottom <= tab.bottom;
            })), 'Both badges remain visible beside their labels');
            checks += 2;
            for (const [status, count] of [['unsubscribed','1'], ['non-subscribed','2'], ['pending','2'], ['no_email_address','1']]) {
                if (!await page.locator(`[data-audience-count="${status}"]`).isVisible()) await page.getByRole('button', {name: 'Audience Breakdown'}).click();
                await page.locator(`[data-audience-count="${status}"]`).click();
                await page.waitForURL(url => url.searchParams.get('status[0]') === status);
                assert.deepEqual(await badges.allTextContents(), [count,'0']);
                checks++;
            }
            await page.goto('https://status-counts.test/audience.php');
            await page.evaluate(() => { window.countFilterMarker = true; });
            const search = page.locator('.audience-filter-popovers input[name=q]');
            await search.fill('person-24');
            await page.waitForURL(url => url.searchParams.get('q') === 'person-24');
            assert.deepEqual(await badges.allTextContents(), ['0','1']);
            assert.equal(await page.evaluate(() => window.countFilterMarker), true, 'Live search updates both badges without a document reload');
            checks += 2;
            await search.fill('absent');
            await page.waitForURL(url => url.searchParams.get('q') === 'absent');
            assert.deepEqual(await badges.allTextContents(), ['0','0']);
            await page.goto('https://status-counts.test/audience.php?archived=1');
            assert.deepEqual(await badges.allTextContents(), unfilteredCounts);
            assert.match(await page.locator('[aria-label="Connection Status"] [aria-current=page]').textContent(), /Archived\s+2/);
            assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false);
            assert.deepEqual(errors, []);
            checks += 5;
            if (process.env.DNR_STATUS_COUNT_SCREENSHOTS) await page.screenshot({path: path.join(process.env.DNR_STATUS_COUNT_SCREENSHOTS, `status-counts-${width}-${dark?'dark':'light'}.png`)});
            await page.close();
        }
        console.log(`Status count badges: ${checks} desktop/mobile and filter checks passed.`);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
