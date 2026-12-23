'use strict';
// DNR_PLAYWRIGHT_MODULE may point to a locally installed Playwright package.
// Run directly with node; the actual workspace is rendered without a database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixtures = Object.fromEntries(['editor', 'reviewer'].map(role => [role,
    execFileSync('php', ['tests/browser/audience-navigation-fixture.php', role], {cwd: root, encoding: 'utf8'})
]));
const render = (name, ...args) => execFileSync('php', [`tests/browser/audience-${name}-fixture.php`, ...args], {cwd:root, encoding:'utf8'});
const menus = {
    tags: fixtures.editor,
    contacts: render('counts', 'fixture_role=admin'),
    campaigns: render('campaign-lifecycle', 'admin'),
    automations: render('mobile-flow'),
    content: render('tag-actions', 'admin', 'active', 'locked', '', '', '', 'content'),
    analytics: render('home', 'giving'),
};
const toggle = '[data-audience-nav-toggle]';
const close = '[data-audience-nav-close]';
const sidebar = '#audience-sidebar';
const backdrop = '[data-audience-nav-backdrop]';

async function frame(page) {
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

(async () => {
    let layouts = 0;
    for (const engine of (process.env.DNR_BROWSER_ENGINES || 'webkit,chromium').split(',')) {
        const browser = await engines[engine].launch({headless: true});
        try {
            const page = await browser.newPage({reducedMotion: 'reduce'});
            page.setDefaultTimeout(5000);
            const flyoutTitle = page.locator(`${sidebar} .audience-subnav-title:first-child`);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.route('http://navigation.test/**', route => {
                const url = new URL(route.request().url());
                if (!url.pathname.startsWith('/assets/')) {
                    const role = url.searchParams.get('role') || 'editor';
                    return route.fulfill({contentType: 'text/html', body: menus[url.searchParams.get('view')] ?? fixtures[role]});
                }
                const file = path.join(root, 'src', url.pathname);
                const type = {'.css':'text/css', '.js':'text/javascript', '.svg':'image/svg+xml'}[path.extname(file)];
                return fs.existsSync(file) ? route.fulfill({body: fs.readFileSync(file), contentType: type || 'application/octet-stream'}) : route.abort();
            });
            for (const width of [320, 390, 680, 768, 844, 860]) {
                await page.setViewportSize({width, height: width === 844 ? 390 : 844});
                await page.goto('http://navigation.test/audience.php');
                await frame(page);
                assert.equal(await page.locator(sidebar).isVisible(), false, 'mobile navigation starts closed');
                assert.equal(await page.locator(toggle).getAttribute('aria-expanded'), 'false');
                assert.equal(await page.locator(sidebar).evaluate(node => node.inert), true);
                assert.ok(await page.evaluate(() => document.scrollingElement.scrollWidth <= innerWidth + 1), `${width}px shell fits the viewport`);
                const target = await page.locator(toggle).boundingBox();
                assert.ok(Math.min(target.width, target.height) >= 44, 'hamburger has a 44px touch target');
                assert.equal(await page.locator('main').evaluate(node => node.getBoundingClientRect().left), 0, 'content uses the full width');
                await page.evaluate(() => window.scrollTo({top: 500, behavior: 'instant'}));
                await page.waitForFunction(() => window.scrollY >= 499);
                await page.locator(toggle).click();
                assert.equal(await page.locator(sidebar).getAttribute('aria-modal'), 'true');
                assert.equal(await page.locator(close).evaluate(node => node === document.activeElement), true);
                assert.equal(await page.locator('main').evaluate(node => node.inert), true);
                assert.equal(await page.evaluate(() => getComputedStyle(document.documentElement).overflowY), 'hidden');
                for (const label of ['Home', 'Campaigns', 'Automations', 'Forms', 'Audience', 'Content', 'Analytics']) {
                    assert.equal(await page.locator(`${sidebar} .audience-nav-item[aria-label="${label}"]`).isVisible(), true, `${label} is available`);
                }
                assert.equal(await page.locator(`${sidebar} .audience-create`).isVisible(), true);
                assert.equal(await page.locator(`${sidebar} .audience-subnav a[href="audience.php?view=notes"]`).isVisible(), true);
                assert.equal(await flyoutTitle.isVisible(), false, 'Mobile navigation already shows the section label');
                const last = page.locator(`${sidebar} [data-jump-open]`);
                await last.focus();
                await page.keyboard.press('Tab');
                assert.equal(await page.locator(close).evaluate(node => node === document.activeElement), true, 'Tab wraps to the first drawer control');
                await page.keyboard.press('Shift+Tab');
                assert.equal(await last.evaluate(node => node === document.activeElement), true, 'Shift+Tab wraps to the last drawer control');
                await page.keyboard.press('Escape');
                assert.equal(await page.locator(sidebar).isVisible(), false);
                assert.equal(await page.locator(toggle).evaluate(node => node === document.activeElement), true, 'closing restores hamburger focus');
                assert.equal(await page.locator('main').evaluate(node => node.inert), false);
                assert.notEqual(await page.evaluate(() => getComputedStyle(document.documentElement).overflowY), 'hidden');
                await page.locator(toggle).click();
                await page.locator(backdrop).click({position: {x: width - 5, y: 10}});
                assert.equal(await page.locator(toggle).getAttribute('aria-expanded'), 'false');
                await page.locator(toggle).click();
                await page.locator(close).click();
                assert.equal(await page.locator(toggle).getAttribute('aria-expanded'), 'false');
                await page.locator(toggle).click();
                await page.locator(`${sidebar} .audience-nav-item[aria-label="Home"]`).click();
                await page.waitForURL('**/audience.php?view=home');
                assert.equal(await page.locator(toggle).getAttribute('aria-expanded'), 'false');
                layouts++;
            }
            await page.setViewportSize({width: 1600, height: 900});
            await page.goto('http://navigation.test/audience.php?view=contacts');
            await frame(page);
            assert.equal(await page.locator(toggle).isVisible(), false);
            assert.equal(await page.locator(sidebar).isVisible(), true);
            await page.locator('[data-sidebar-toggle]').click();
            const collapsedWidth = await page.locator(sidebar).evaluate(node => node.getBoundingClientRect().width);
            assert.ok(collapsedWidth < 100, 'desktop collapse leaves the icon rail');
            await page.locator(`${sidebar} .audience-nav-item[aria-label="Audience"]`).hover();
            const sync = page.locator(`${sidebar} a[href="audience.php?view=subsplash"]`);
            assert.equal(await sync.isVisible(), true, 'The active icon opens its flyout');
            assert.equal(await page.getByRole('tooltip').count(), 0, 'A tooltip must not cover the flyout');
            const visibleShortcuts = page.locator(`${sidebar} .audience-subnav kbd:visible`);
            assert.deepEqual(await visibleShortcuts.allTextContents(), ['⌘ .', '⌃ ⌘ S', '⌘ ⇧ I'],
                'The flyout shows all shortcuts before the pointer enters it');
            const table = page.getByRole('region', {name: 'Connections Table'});
            for (const offset of [0, 240]) {
                await table.evaluate((el, top) => { el.scrollTop = top; }, offset);
                await frame(page);
                assert.equal(await table.evaluate(el => el.scrollTop > 0), offset > 0);
                const front = await sync.evaluate(link => {
                    const flyout = link.closest('.audience-subnav');
                    const menu = flyout.getBoundingClientRect();
                    const header = document.querySelector('[data-people-table] thead').getBoundingClientRect();
                    const x = (Math.max(menu.left, header.left) + Math.min(menu.right, header.right)) / 2;
                    const y = (header.top + header.bottom) / 2;
                    if (x <= header.left || x >= menu.right || y <= menu.top || y >= menu.bottom) return 'no overlap';
                    const target = document.elementFromPoint(x, y);
                    return flyout.contains(target) ? 'flyout' : target.tagName;
                });
                assert.equal(front, 'flyout', 'The Audience flyout must receive pointer events over the sticky Connections header');
            }
            const linkBox = await sync.boundingBox();
            await page.mouse.move(linkBox.x + linkBox.width / 2, linkBox.y + linkBox.height / 2, {steps: 24});
            assert.equal(await sync.isVisible(), true, 'Moving across the rail padding must keep the flyout open');
            assert.match(await page.getByRole('tooltip').innerText(), /donation totals/i);
            assert.equal(await visibleShortcuts.count(), 3, 'Hovering one link keeps the other shortcuts visible');
            await page.keyboard.press('Escape');
            await page.setViewportSize({width: 390, height: 844});
            await page.locator(toggle).click();
            assert.ok(await page.locator(sidebar).evaluate(node => node.getBoundingClientRect().width) > 200, 'desktop collapse preference does not shrink the mobile drawer');
            assert.equal(await page.locator(`${sidebar} .audience-nav-item[aria-label="Audience"] span`).last().isVisible(), true);
            await page.setViewportSize({width: 1200, height: 900});
            await frame(page);
            assert.equal(await page.locator(sidebar).evaluate(node => node.inert), false);
            assert.equal(await page.locator('main').evaluate(node => node.inert), false);
            assert.equal(await page.locator(sidebar).getAttribute('aria-modal'), null);
            assert.equal(await page.locator(sidebar).evaluate(node => node.getBoundingClientRect().width), collapsedWidth, 'desktop collapse preference survives resizing');
            await page.setViewportSize({width: 390, height: 844});
            await page.goto('http://navigation.test/audience.php?role=reviewer');
            await page.locator(toggle).click();
            assert.equal(await page.locator(`${sidebar} .audience-create`).count(), 0, 'reviewers retain permission-based navigation');
            assert.equal(await sync.count(), 0, 'Subsplash Sync is only available to managers');
            await page.setViewportSize({width: 1440, height: 1500});
            await page.locator('[data-sidebar-toggle]').click();
            for (const view of Object.keys(menus)) {
                await page.goto('http://navigation.test/audience.php?view=' + view);
                const controls = page.locator(sidebar).locator('a:visible, button:visible');
                const descriptions = await controls.evaluateAll(items => items.map(item => ({
                    name: item.getAttribute('aria-label') || item.firstChild.textContent.trim(),
                    help: document.getElementById(item.getAttribute('aria-describedby'))?.textContent,
                })));
                assert.ok(descriptions.length > 0);
                for (const {name, help} of descriptions) {
                    assert.ok(help && help !== name, `${view} needs a description for ${name}`);
                }
                if (view === 'campaigns') {
                    await page.locator(`${sidebar} a[href="audience.php?view=delivery"]`).hover();
                    assert.match(await page.getByRole('tooltip').innerText(), /sending settings/i);
                }
                if (view === 'analytics') {
                    const audience = descriptions.filter(item => item.name === 'Audience');
                    assert.equal(audience.length, 2);
                    assert.notEqual(audience[0].help, audience[1].help, 'Audience and its growth report have different purposes');
                }
                assert.equal(await flyoutTitle.isVisible(), false, 'Expanded navigation already shows the section label');
                const selected = page.locator(`${sidebar} .audience-nav-item.selected`);
                await page.locator('[data-sidebar-toggle]').click();
                await selected.hover();
                const label = await selected.getAttribute('aria-label');
                assert.ok(await flyoutTitle.and(page.getByRole('link', {name: label, exact: true})).isVisible(),
                    `${view} has a flyout link named ${label}`);
                const iconMask = node => getComputedStyle(node.querySelector('.audience-sidebar-icon')).maskImage;
                assert.equal(await flyoutTitle.evaluate(iconMask), await selected.evaluate(iconMask), `${view} repeats the active icon`);
                const destination = await selected.evaluate(link => link.href);
                assert.equal(await flyoutTitle.evaluate(link => link.href), destination);
                const shortcut = await selected.getAttribute('aria-keyshortcuts');
                assert.equal(await flyoutTitle.getAttribute('aria-keyshortcuts'), shortcut);
                if (shortcut) {
                    assert.equal(await flyoutTitle.locator('kbd:visible').textContent(), await selected.locator('kbd').textContent());
                    assert.equal(await selected.locator('kbd').isVisible(), false, 'The rail keeps its compact width');
                }
                assert.ok(await flyoutTitle.evaluate(link => link.parentElement.scrollWidth <= link.parentElement.clientWidth),
                    `${view} flyout shortcuts fit without horizontal scrolling`);
                await flyoutTitle.hover();
                assert.equal(await page.getByRole('tooltip').innerText(), await selected.getAttribute('data-audience-tooltip'));
                if (view === 'contacts' || view === 'tags') {
                    const target = view === 'contacts' ? flyoutTitle.locator('.audience-sidebar-icon') : flyoutTitle;
                    await target.click();
                    await page.waitForURL(destination);
                } else if (view === 'campaigns') {
                    await selected.focus();
                    await page.mouse.move(500, 100);
                    // WebKit on macOS uses Option+Tab to include links.
                    await page.keyboard.press(engine === 'webkit' ? 'Alt+Tab' : 'Tab');
                    assert.ok(await flyoutTitle.evaluate(link => link === document.activeElement), 'Tab reaches the flyout link');
                    assert.equal(await page.getByRole('tooltip').innerText(), await selected.getAttribute('data-audience-tooltip'));
                }
                await page.locator('[data-sidebar-toggle]').click();
            }
            assert.deepEqual(errors, [], `${engine} has no browser errors`);
        } finally {
            await browser.close();
        }
    }
    console.log(`MessageMonkey navigation passed (${layouts} mobile layouts, keyboard dismissal, and desktop resizing).`);
})().catch(error => { console.error(error); process.exitCode = 1; });
