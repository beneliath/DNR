'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium, webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

function fixture(view, role, status) {
    const collection = ['surveys', 'preferences'].includes(view);
    const file = collection ? 'collection-lifecycle' : view === 'segments' ? 'segment-actions' : 'tag-actions';
    const query = 'definition_status=' + status + '&list_size=25&segment_size=25';
    const args = collection ? [view] : ['27', query, '', view];
    return execFileSync('php', ['tests/browser/audience-' + file + '-fixture.php', role, status, 'locked', ...args],
        {cwd: root, encoding: 'utf8'});
}

async function exercise(browser, width, theme, role) {
    const page = await browser.newPage({viewport: {width, height: 840}, hasTouch: width < 900, reducedMotion: 'reduce'});
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(value => {
        localStorage.setItem('theme', value);
        // Answer locally, including the session check fired during WebKit page teardown.
        const fetch = window.fetch.bind(window);
        window.fetch = (resource, options) => resource === 'admin_unlock_status.php'
            ? Promise.resolve(Response.json({unlocked: false, server_now: Date.now() / 1000})) : fetch(resource, options);
    }, theme);
    const origin = 'https://lists.test';
    const status = theme === 'dark' ? 'archived' : 'active';
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/audience.php') {
            return route.fulfill({contentType: 'text/html', body: fixture(url.searchParams.get('view'), role, status)});
        }
        if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', url.pathname)});
        return route.fulfill({status: 404, body: ''});
    });

    const heading = page.locator('.audience-page-heading');
    const bar = page.locator('.definition-list-bar');
    const center = box => box.y + box.height / 2;
    for (const view of ['tags', 'segments', 'groups', 'surveys', 'preferences']) {
        await page.goto(origin + '/audience.php?view=' + view);
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, view);
        const title = await heading.locator('h1').boundingBox();
        const tabs = await heading.locator('nav').boundingBox();
        if (width >= 768 || tabs.x >= title.x + title.width) {
            assert.ok(Math.abs(center(title) - center(tabs)) < 1, view + ' title and status should align');
        }
        for (const badge of await heading.locator('nav .list-count-badge').all()) {
            assert.ok(Math.abs(center(await badge.boundingBox()) - center(tabs)) < 1, view + ' count alignment');
        }
        if (!['tags', 'segments'].includes(view)) continue;

        const header = await heading.boundingBox();
        const initial = await bar.boundingBox();
        assert.ok(initial.y > header.y + header.height);
        const search = bar.getByLabel(view === 'tags' ? 'Search Tags' : 'Search Segments', {exact: true});
        await search.fill('community');
        await page.evaluate(() => window.scrollTo({top: 500, behavior: 'instant'}));
        await page.waitForSelector('.definition-list-bar.is-pinned');
        const pinned = await bar.boundingBox();
        if (width >= 1920) {
            assert.ok(Math.abs(center(pinned) - center(header)) < 1);
            assert.ok(pinned.x > tabs.x + tabs.width);
            assert.ok(pinned.x + pinned.width < (await heading.locator('.audience-actions').boundingBox()).x);
        } else {
            assert.ok(Math.abs(pinned.y - header.y - header.height) < 1, 'Controls pin below the title');
        }
        assert.equal(await search.evaluate(el => el === document.activeElement), true);
        assert.equal(await search.inputValue(), 'community');
        assert.equal(await page.locator('.mm-select-menu').count(), 0, 'Stale search suggestions do not cover pinned controls');
        for (const control of await bar.locator('input[type=search], select, button:visible, .mm-clear-all').all()) {
            await control.click({trial: true});
        }
        const all = bar.locator('[data-definition-all]');
        assert.equal(await all.count(), role === 'admin' ? 1 : 0);
        if (role === 'admin') {
            await all.check();
            assert.equal(await page.locator('[data-definition-item]:checked').count(), 25);
            await bar.getByRole('button', {name: 'Clear Selection'}).click();
            assert.equal(await page.locator('[data-definition-item]:checked').count(), 0);
        }
        await page.evaluate(() => window.scrollTo({top: 0, behavior: 'instant'}));
        await page.waitForSelector('.definition-list-bar.is-pinned', {state: 'detached'});
        assert.ok(Math.abs((await bar.boundingBox()).y - initial.y) < 1, 'Original row is restored');
    }
    assert.deepEqual(errors, []);
    await page.close();
}

(async () => {
    for (const engine of [chromium, webkit]) {
        const browser = await engine.launch();
        try {
            await exercise(browser, 1920, 'dark', 'admin');
            await exercise(browser, 1440, 'light', 'editor');
            await exercise(browser, 768, 'dark', 'reviewer');
            await exercise(browser, 390, 'light', 'admin');
        } finally {
            await browser.close();
        }
    }
    console.log('List titles, sticky Tags and Segments controls, selection and scroll restoration passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
