'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium, webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixture = (...args) => execFileSync('php', args, {cwd: root, encoding: 'utf8'});
const pages = {
    '/dashboard.php': fixture('tests/browser/workspace-fixture.php', 'coach'),
    '/help.php': fixture('tests/browser/workspace-fixture.php', 'manual'),
    '/login.php': fixture('tests/browser/workspace-fixture.php', 'login'),
    '/verify_2fa.php': fixture('tests/browser/workspace-fixture.php', 'verify'),
    '/viewer.php': fixture('tests/browser/workspace-fixture.php', 'viewer'),
    '/audience.php': fixture('tests/browser/audience-home-fixture.php')
};
// Exercise the real source checks that can prevent the panel from opening.
const walkthroughs = fixture('-r', 'require "src/ai_coach_helpers.php"; echo json_encode(aiCoachVerifiedWalkthroughs(), JSON_THROW_ON_ERROR);');

async function exercise(engine, width, theme) {
    const browser = await engine.launch();
    const mobile = width <= 800;
    try {
        const page = await browser.newPage({viewport: {width, height: 830}, hasTouch: mobile, reducedMotion: 'no-preference'});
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
            if (url.pathname === '/ai_coach.php' && url.search === '?walkthroughs=1') {
                return route.fulfill({contentType: 'application/json', body: walkthroughs});
            }
            if (pages[url.pathname]) return route.fulfill({contentType: 'text/html', body: pages[url.pathname]});
            if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', url.pathname)});
            return route.fulfill({status: 404, body: ''});
        });
        const visit = async pathname => {
            await page.goto('https://workspace.test' + pathname);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, pathname);
            assert.equal(await page.locator('html.dark-mode').count(), theme === 'dark' ? 1 : 0);
        };
        const expectIrisTint = async locator => {
            await page.waitForFunction(element => {
                const style = getComputedStyle(element);
                const swatch = document.createElement('span');
                swatch.style.color = style.getPropertyValue('--iris-tint');
                return style.backgroundColor === swatch.style.color;
            }, await locator.elementHandle());
        };
        await visit('/login.php');
        const scene = page.locator('.auth-scene .landscape');
        const moving = () => scene.evaluate(svg => svg.getAnimations({subtree: true}).some(a => a.playState === 'running'));
        const shimmering = () => page.locator('.ridge-shimmer use').evaluateAll(crests =>
            crests.length >= 20 && crests.every(crest => crest.getAnimations().some(a => a.playState === 'running'))
        );
        assert.equal(await shimmering(), theme === 'dark');
        assert.equal(await scene.locator('.ridge-flock').isVisible(), theme === 'light');
        assert.equal(await scene.locator('.ridge-stars').isVisible(), theme === 'dark');
        assert.equal(await moving(), true);
        if (theme === 'dark') {
            const profiles = await scene.locator('.ridge-stars use, .ridge-stars circle').evaluateAll(stars =>
                stars.map(star => {
                    const effect = star.getAnimations()[0].effect;
                    return [effect.getTiming().duration, effect.getKeyframes().map(frame => frame.opacity).join(',')];
                })
            );
            assert.ok(profiles.length > 1);
            assert.equal(new Set(profiles.map(([duration]) => duration)).size, profiles.length);
            assert.equal(new Set(profiles.map(([, brightness]) => brightness)).size, profiles.length);
        }
        await page.locator('#password').fill('fixture');
        for (const type of ['text', 'password']) {
            await page.locator('[data-show-password]').click();
            assert.equal(await page.locator('#password').getAttribute('type'), type);
            assert.equal(await page.locator('#password').inputValue(), 'fixture');
        }
        await page.getByRole('button', {name: 'Pause Animation'}).click();
        await visit('/verify_2fa.php');
        await page.locator('#authentication_code:focus').waitFor();
        const backdrop = await page.locator('.verification-art').boundingBox();
        const card = await page.locator('.login-container').boundingBox();
        assert.equal(backdrop.width, width);
        assert.ok(backdrop.height >= page.viewportSize().height, JSON.stringify(backdrop));
        assert.ok(Math.abs(card.x + card.width / 2 - backdrop.width / 2) < 1);
        assert.ok(Math.abs(card.y + card.height / 2 - backdrop.height / 2) < 1);
        assert.equal(await moving(), false);
        assert.equal(await shimmering(), false);
        await page.getByRole('button', {name: 'Play Animation'}).click();
        assert.equal(await moving(), true);
        assert.equal(await shimmering(), theme === 'dark');
        await page.emulateMedia({reducedMotion: 'reduce'});
        await page.locator('#landscape-motion[hidden]').waitFor({state: 'attached'});
        assert.equal(await moving(), false);
        assert.equal(await shimmering(), false);
        assert.equal(await scene.locator('.ridge-flock').isVisible(), theme === 'light');
        await page.emulateMedia({reducedMotion: 'no-preference'});
        await visit('/dashboard.php');
        assert.equal(await page.locator('.dashboard-heading .ridge-flock').isVisible(), theme === 'light');
        assert.equal(await shimmering(), theme === 'dark');
        if (theme === 'dark') {
            assert.equal(await page.locator('.ridge-reflection > path:visible, .ridge-shimmer rect:visible').count(), 0);
            assert.equal(await page.locator('.ridge-shimmer').evaluate(group =>
                group.getAnimations({subtree:true}).every(a => a.effect.getKeyframes().some(frame => Number(frame.opacity) === 0))
            ), true, 'Every moonlit crest fades completely away');
        } else {
            const turns = await page.locator('.ridge-flock').evaluate(flock => {
                const flight = flock.getAnimations()[0];
                const {duration, delay} = flight.effect.getTiming();
                const frame = flock.ownerSVGElement.getBoundingClientRect();
                flight.pause();
                return [0, .5, 1, 1.5, 2].map(position => {
                    // Sample a full round trip beyond the initial negative delay.
                    flight.currentTime = delay + duration * (2 + position);
                    const birds = flock.getBoundingClientRect();
                    return birds.right < frame.left ? 'left' : birds.left > frame.right ? 'right' : 'in view';
                });
            });
            assert.deepEqual(turns, ['left', 'in view', 'right', 'in view', 'left']);
        }
        for (const [filter, count] of [['overdue', 1], ['today', 1], ['all', 3]]) {
            await page.locator('[data-focus-tasks="' + filter + '"]').click();
            assert.equal(await page.locator('.dashboard-task-list li:visible').count(), count);
            if (filter !== 'all') assert.equal(await page.locator('.task-row-' + filter + ':visible').count(), 1);
        }
        const jump = page.locator('.jump-dialog');
        const search = jump.getByRole('combobox');
        if (mobile) await page.locator('[data-nav-toggle]').click();
        assert.ok((await page.locator('.app-brand-logo').getAttribute('src')).includes(
            theme === 'light' ? 'dnr-logo-sidebar.svg' : 'dnr-logo-dark.svg'
        ));
        const offset = await page.locator('.app-brand-logo').evaluate(img => {
            const rail = img.closest('.app-sidebar').getBoundingClientRect();
            const logo = img.getBoundingClientRect();
            return Math.abs((logo.left + logo.right - rail.left - rail.right) / 2);
        });
        assert.ok(offset <= 1, 'MOED should be centered in the navigation sidebar');
        const monkey = page.locator('.app-sidebar a[href="audience.php?view=home"]');
        assert.equal(await monkey.locator('img, svg').count(), 1);
        assert.equal(await monkey.locator('svg.message-monkey-nav-icon').isVisible(), true);
        assert.equal(await monkey.evaluate(link =>
            getComputedStyle(link.querySelector('svg g')).fill === getComputedStyle(link).color
        ), true);
        const launcher = page.locator(mobile ? '.coach-navigation-entry' : '.coach-launcher');
        const coach = page.locator('#moed-coach');
        await launcher.click();
        await coach.waitFor({state: 'visible'});
        assert.equal(await launcher.getAttribute('aria-expanded'), 'true');
        assert.ok(await coach.locator('[data-coach-workflow]').count() > 0);
        const colors = await coach.evaluate(panel => {
            const style = getComputedStyle(panel);
            const field = getComputedStyle(panel.querySelector('textarea'));
            return [style.backgroundImage, style.color, field.backgroundColor, field.color,
                getComputedStyle(panel.querySelector('label')).color];
        });
        if (theme === 'dark') {
            assert.equal(colors[0], await page.locator('.app-sidebar').evaluate(nav => getComputedStyle(nav).backgroundImage));
        }
        await coach.getByRole('button', {name: 'Minimize AI Coach'}).click();
        await coach.waitFor({state: 'hidden'});
        assert.equal(await launcher.getAttribute('aria-expanded'), 'false');
        if (mobile) {
            await page.locator('[data-nav-toggle]').click();
            await page.locator('[data-jump-open]').click();
        } else {
            await page.keyboard.press('Control+k');
        }
        assert.ok(await search.evaluate(input => parseFloat(getComputedStyle(input).paddingInlineStart) >= 10),
            'Quick Jump leaves space between its text and the focus ring');
        await search.fill('MessageMonkey');
        assert.equal(await jump.getByRole('option').count(), 1);
        await page.keyboard.press('Enter');
        await page.waitForURL('**/audience.php?view=home');
        if (!mobile) {
            const themeButton = page.locator('.audience-theme-trigger');
            await themeButton.hover();
            await expectIrisTint(themeButton);
        }
        assert.equal(await page.locator('.audience-overview .ridge-flock').isVisible(), theme === 'light');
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
        await visit('/viewer.php');
        await page.keyboard.press('Control+k');
        await search.fill('New Engagement');
        assert.equal(await jump.getByRole('option').count(), 0);
        if (!mobile) await page.setViewportSize({width: 2224, height: 1100});
        await visit('/help.php');
        const example = page.locator('#manual-topic-orientation-quick-jump ~ .manual-screenshot');
        assert.equal(await example.locator('a').count(), 0, 'Quick Jump is an inline illustration');
        assert.equal(await example.locator('figcaption').innerText(), 'Quick Jump with Matching Destinations');
        await example.scrollIntoViewIfNeeded();
        const image = example.locator('img');
        assert.equal(await image.count(), 1, 'Quick Jump uses one illustration in both themes');
        const dialogUrl = await image.getAttribute('src');
        assert.ok(dialogUrl.includes('/quick-jump.png'), 'The manual uses the light Quick Jump capture');
        assert.ok(await image.evaluate(img => {
            const style = getComputedStyle(img);
            return style.outlineStyle === 'solid' && parseFloat(style.outlineWidth) >= 1 && parseFloat(style.borderTopLeftRadius) > 0;
        }), 'A rounded outline separates the dialog from the manual background');
        assert.equal(await image.getAttribute('alt'), '', 'The caption appears only below the illustration');
        await page.waitForFunction(img => img.complete && img.naturalWidth > 0, await image.elementHandle());
        assert.ok(await image.evaluate(img => {
            return +img.getAttribute('width') === img.naturalWidth && +img.getAttribute('height') === img.naturalHeight;
        }), 'The manual reserves the exact image proportions while loading');
        const preview = await image.boundingBox();
        const instructions = await page.locator('#manual-topic-orientation-quick-jump').boundingBox();
        assert.ok(preview.width > 0 && preview.width <= 504 && preview.x + preview.width <= page.viewportSize().width);
        if (!mobile) {
            assert.equal(preview.width, 504, 'Quick Jump has a larger preview on a wide screen');
            assert.ok(preview.x >= instructions.x + instructions.width, 'The preview sits beside the instructions');
            const chapter = page.locator('[data-manual-toc]').nth(1);
            await chapter.hover();
            await expectIrisTint(chapter);
            await expectIrisTint(page.locator('[data-manual-toc].is-active'));
            await page.locator('.theme-toggle-button').click();
            assert.equal(await page.locator('html.dark-mode').count(), theme === 'light' ? 1 : 0);
            assert.equal(await image.getAttribute('src'), dialogUrl, 'Changing the theme keeps the light illustration');
            assert.equal((await image.boundingBox()).height, preview.height, 'Changing the theme preserves the dialog layout');
        }
        assert.deepEqual(errors, []);
        return colors;
    } finally {
        await browser.close();
    }
}

(async () => {
    for (const [engine, width] of [[chromium, 1366], [chromium, 768], [webkit, 390]]) {
        const dark = await exercise(engine, width, 'dark');
        const light = await exercise(engine, width, 'light');
        assert.deepEqual(light, dark, 'AI Coach keeps the dark palette in light mode');
    }
    console.log('Sign-in and verification scenes, password controls, workspace navigation, AI Coach, task filters and permission visibility passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
