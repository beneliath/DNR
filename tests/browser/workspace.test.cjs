'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium, webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixture = (...args) => execFileSync('php', args, {cwd: root, encoding: 'utf8'});
const pages = {
    '/dashboard.php': fixture('tests/browser/workspace-fixture.php'),
    '/login.php': fixture('tests/browser/workspace-fixture.php', 'login'),
    '/viewer.php': fixture('tests/browser/workspace-fixture.php', 'viewer'),
    '/notes.php': fixture('tests/browser/audience-home-fixture.php', 'notes'),
    '/audience.php': fixture('tests/browser/audience-home-fixture.php')
};

async function exercise(engine, width, theme) {
    const browser = await engine.launch();
    const mobile = width <= 800;
    try {
        const page = await browser.newPage({viewport: {width, height: 830}, hasTouch: mobile});
        const errors = [];
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => errors.push(e.message));
        await page.addInitScript(value => {
            localStorage.setItem('theme', value);
            // The banner checks the session even during page teardown. Answer
            // synchronously in this offline fixture to avoid a canceled fetch.
            const fetch = window.fetch.bind(window);
            window.fetch = (resource, options) => resource === 'admin_unlock_status.php'
                ? Promise.resolve(Response.json({unlocked: false, server_now: Date.now() / 1000}))
                : fetch(resource, options);
        }, theme);
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== 'https://workspace.test') return route.abort();
            if (pages[url.pathname]) return route.fulfill({contentType: 'text/html', body: pages[url.pathname]});
            if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', url.pathname)});
            return route.fulfill({status: 404, body: ''});
        });
        const visit = async pathname => {
            await page.goto('https://workspace.test' + pathname);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, pathname);
            assert.equal(await page.locator('html.dark-mode').count(), theme === 'dark' ? 1 : 0);
        };
        await visit('/login.php');
        await page.locator('#password').fill('fixture');
        for (const type of ['text', 'password']) {
            await page.locator('[data-show-password]').click();
            assert.equal(await page.locator('#password').getAttribute('type'), type);
            assert.equal(await page.locator('#password').inputValue(), 'fixture');
        }
        await visit('/dashboard.php');
        for (const [filter, count] of [['overdue', 1], ['today', 1], ['all', 3]]) {
            await page.locator('[data-focus-tasks="' + filter + '"]').click();
            assert.equal(await page.locator('.dashboard-task-list li:visible').count(), count);
            if (filter !== 'all') assert.equal(await page.locator('.task-row-' + filter + ':visible').count(), 1);
        }
        const jump = page.locator('.jump-dialog');
        const search = jump.getByRole('combobox');
        if (mobile) {
            await page.locator('[data-nav-toggle]').click();
            await page.locator('[data-jump-open]').click();
        } else {
            await page.keyboard.press('Control+k');
        }
        await search.fill('MessageMonkey');
        assert.equal(await jump.getByRole('option').count(), 1);
        await page.keyboard.press('Enter');
        await page.waitForURL('**/audience.php?view=home');
        assert.equal(await page.locator('.audience-overview .analytics-audience dd').first().innerText(), '10,000');
        assert.equal(await page.locator('.analytics-metrics meter').first().getAttribute('value'), '98');
        if (mobile) await page.locator('[data-audience-nav-toggle]').click();
        await page.locator('[data-jump-open]').click();
        await search.fill('absent page');
        assert.equal(await jump.getByRole('status').isVisible(), true);
        await search.fill('');
        await page.keyboard.press('ArrowDown');
        assert.equal(await search.getAttribute('aria-activedescendant'), 'jump-result-1');
        await page.keyboard.press('Escape');
        assert.equal(await jump.isVisible(), false);
        await visit('/notes.php');
        const title = page.locator('.audience-page-heading');
        for (const height of [72.75, 79.25]) {
            if (!mobile) await title.evaluate((el, h) => el.style.height = h + 'px', height);
            await page.evaluate(() => window.scrollTo({top: 310, behavior: 'instant'}));
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const anchor = await (mobile ? page.locator('.audience-topbar') : title).boundingBox();
            const toolbar = await page.locator('.audience-notes .mm-search-row').boundingBox();
            const gap = toolbar.y - (anchor.y + anchor.height);
            assert.ok(gap <= 0 && gap >= -1, 'Notes toolbar gap: ' + gap + 'px');
            if (mobile) break;
        }
        await visit('/viewer.php');
        await page.keyboard.press('Control+k');
        await search.fill('New Engagement');
        assert.equal(await jump.getByRole('option').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

(async () => {
    for (const theme of ['light', 'dark']) {
        await exercise(chromium, 1366, theme);
        await exercise(chromium, 768, theme);
        await exercise(webkit, 390, theme);
    }
    console.log('Workspace navigation, task filters, permission visibility and password controls passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
