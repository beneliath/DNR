'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium, webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixture = (...args) => execFileSync('php', args, {cwd: root, encoding: 'utf8', maxBuffer: 8 * 1024 * 1024});
const pages = {
    '/dashboard.php': fixture('tests/browser/workspace-fixture.php', 'coach'),
    '/help.php': fixture('tests/browser/workspace-fixture.php', 'manual'),
    '/login.php': fixture('tests/browser/workspace-fixture.php', 'login'),
    '/verify_2fa.php': fixture('tests/browser/workspace-fixture.php', 'verify'),
    '/viewer.php': fixture('tests/browser/workspace-fixture.php', 'viewer'),
    '/reimbursements.php': fixture('tests/browser/workspace-fixture.php', 'coach'),
    '/audience.php?view=contacts': fixture('tests/browser/audience-mobile-workspace-fixture.php', 'view=contacts'),
    '/audience.php?view=inbox': fixture('tests/browser/audience-mobile-inbox-fixture.php'),
    '/audience.php?view=inbox&panel=labels': fixture('tests/browser/audience-mobile-inbox-fixture.php', 'labels'),
    '/audience.php?view=inbox&thread=1': fixture('tests/browser/audience-mobile-inbox-fixture.php', 'thread'),
    '/audience.php?view=designer': fixture('tests/browser/audience-designer-order-fixture.php'),
    '/audience.php?view=flow': fixture('tests/browser/audience-mobile-flow-fixture.php', 'editor'),
    '/audience.php?view=analytics&section=giving': fixture('tests/browser/audience-home-fixture.php', 'giving'),
    '/audience.php': fixture('tests/browser/audience-home-fixture.php')
};
// Exercise the real source checks that can prevent the panel from opening.
const walkthroughs = fixture('-r', 'require "src/ai_coach_helpers.php"; echo json_encode(aiCoachVerifiedWalkthroughs(), JSON_THROW_ON_ERROR);');

async function exercise(engine, width, theme) {
    const browser = await engine.launch();
    const mobile = width <= 800;
    const phone = width <= 600; // Portrait touch phones get Find a page instead of the sidebar drawer.
    try {
        const page = await browser.newPage({viewport: {width, height: 830}, hasTouch: mobile, reducedMotion: 'no-preference'});
        const errors = [];
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => errors.push(e.message));
        await page.addInitScript(value => {
            if (window !== window.top) return; // The designer preview is a sandboxed frame.
            if (localStorage.getItem('theme') === null) localStorage.setItem('theme', value);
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
            if (url.searchParams.has('inbox_api') || (url.searchParams.get('view') === 'inbox' && route.request().method() === 'POST')) {
                return route.fulfill({json: {items: [], ok: true}});
            }
            if (url.pathname === '/ai_coach.php' && url.search === '?walkthroughs=1') {
                return route.fulfill({contentType: 'application/json', body: walkthroughs});
            }
            const body = pages[url.pathname + url.search] || pages[url.pathname];
            if (body) return route.fulfill({contentType: 'text/html', body});
            if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', url.pathname)});
            return route.fulfill({status: 404, body: ''});
        });
        const visit = async pathname => {
            await page.goto('https://workspace.test' + pathname);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, pathname);
            assert.equal(await page.locator('html.dark-mode').count(), theme === 'dark' ? 1 : 0);
        };
        const assertReadable = async selector => {
            const ratio = await page.locator(selector).evaluate(el => {
                const luminance = rgb => {
                    const [r, g, b] = rgb.match(/[\d.]+/g).map(channel => {
                        const value = Number(channel) / 255;
                        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
                    });
                    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
                };
                const {color, backgroundColor} = getComputedStyle(el);
                if (!color.startsWith('rgb(') || !backgroundColor.startsWith('rgb(')) return 0;
                const fg = luminance(color), bg = luminance(backgroundColor);
                return (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05);
            });
            assert.ok(ratio >= 4.5, `${selector} contrast is ${ratio.toFixed(2)} in ${theme} mode`);
        };
        const checkSidebarShortcut = async (control, hint) => {
            await page.mouse.move(width / 2, 12);
            const badge = control.locator('kbd');
            assert.equal(await badge.textContent(), hint);
            assert.equal(await badge.isVisible(), true, `${hint} is visible without hovering`);
            assert.ok(await control.evaluate(el => el.scrollWidth <= el.clientWidth), `${hint} fits beside its label`);
        };
        const checkHoverShortcut = async (control, hint) => {
            const badge = control.locator('kbd');
            await page.mouse.move(width / 2, 12);
            assert.equal(await badge.textContent(), hint);
            assert.equal(await badge.isVisible(), false);
            await control.hover();
            assert.equal(await badge.isVisible(), true);
            await page.mouse.move(width / 2, 12);
            assert.equal(await badge.isVisible(), false);
        };
        const checkThemeHelp = async control => {
            const text = await control.evaluate(el => document.getElementById(el.getAttribute('aria-describedby'))?.textContent);
            assert.match(text, /all MOED and MessageMonkey screens \(Control \+ Command \+ L\)/);
            assert.match(text, /Shift \+ Control \+ Command \+ L for this screen only/);
        };
        const checkThemeShortcut = async (sidebar, reload = false) => {
            const button = page.locator(sidebar + ' [data-theme-toggle][aria-keyshortcuts="Control+Meta+L"]');
            const badge = button.locator('kbd');
            await checkThemeHelp(button);
            assert.equal(await badge.textContent(), '⌃ ⌘ L');
            if (mobile) {
                assert.equal(await badge.isVisible(), false);
            } else {
                await checkSidebarShortcut(button, '⌃ ⌘ L');
                const jump = page.locator(sidebar + ' [data-jump-open]');
                await checkSidebarShortcut(jump, await jump.locator('kbd').textContent());
            }
            assert.ok(await page.locator(sidebar + ' kbd').evaluateAll(keys =>
                keys.every(key => getComputedStyle(key).opacity === '0.75')
            ), 'All sidebar shortcuts, including Quick Jump, use 75% opacity');
            const other = theme === 'dark' ? 'light' : 'dark';
            await page.keyboard.press('Control+Meta+l');
            assert.equal(await page.evaluate(() => localStorage.getItem('theme')), theme, 'An account-wide change preserves the signed-out theme');
            if (reload) await page.reload();
            assert.equal(await page.locator('html.dark-mode').count(), other === 'dark' ? 1 : 0);
            assert.equal(await button.locator('.theme-label').textContent(), theme === 'light' ? 'Light Theme' : 'Dark Theme');
            assert.equal(await badge.textContent(), '⌃ ⌘ L');
            await page.keyboard.press('Control+Meta+l');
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
        const expectPeriwinkle = async locator => {
            assert.deepEqual(await locator.evaluate(el => [getComputedStyle(el).backgroundColor, getComputedStyle(el).color]),
                ['rgb(181, 174, 255)', 'rgb(33, 24, 95)'], 'Periwinkle control with a dark icon');
        };
        const expectDarkHeader = async selector => {
            assert.equal(await page.locator(selector).first().evaluate(el => getComputedStyle(el).backgroundColor),
                'rgb(28, 32, 52)', selector + ' stays dark in both themes');
        };
        const expectInboxControls = async wide => {
            const [heading, count, refresh, unread, sort, search] = await page.evaluate(() =>
                ['.inbox-list-heading h1', '.inbox-list-heading h1 > span', '.inbox-list-heading .inbox-icon-button', '.inbox-unread-filter', '#inbox-sort', '#inbox-search'].map(selector => {
                    const {top, bottom} = document.querySelector(selector).getBoundingClientRect();
                    return {top, bottom, center:(top+bottom)/2};
                }));
            assert.ok(Math.max(unread.bottom, sort.bottom) <= search.top, 'Both filters precede Search');
            const rows = wide ? [[heading, count, unread, sort, refresh]] : [[heading, count, refresh], [unread, sort]];
            for (const row of rows) {
                const centers = row.map(el => el.center);
                assert.ok(Math.max(...centers) - Math.min(...centers) < 1, 'Inbox controls share a vertical center ' + centers);
            }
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
        const overview = page.locator('.dashboard-heading');
        const dashboardDate = page.locator('.dashboard-header h1.dashboard-date');
        assert.equal(await dashboardDate.innerText(), 'Saturday, December 12, 2026');
        assert.equal(await dashboardDate.getByRole('link', {name: /Calendar/}).getAttribute('href'), 'view_calendar.php');
        assert.equal(await dashboardDate.locator('a svg, a time').count(), 2);
        const dateBox = await dashboardDate.boundingBox();
        const cardBox = await overview.boundingBox();
        assert.ok(Math.abs(dateBox.x - cardBox.x) < 1 && dateBox.y + dateBox.height < cardBox.y,
            'The date aligns with the left edge above the scenery card');
        const actions = page.locator('#dashboard-actions a');
        assert.deepEqual(await actions.evaluateAll(links => links.map(a => a.getAttribute('href'))),
            ['add_inquiry.php', 'add_task.php?return_to=dashboard.php', 'index.php']);
        assert.ok(await overview.evaluate(card => {
            const {top, right} = card.getBoundingClientRect();
            const buttons = [...document.querySelectorAll('#dashboard-actions a')].map(a => a.getBoundingClientRect());
            return buttons.every(box => box.bottom < top && box.top === buttons[0].top)
                && Math.abs(buttons.at(-1).right - right) < 1;
        }), 'The three actions line up above the right edge of the scenery card');
        const firstAction = await actions.first().boundingBox();
        if (width >= 768) {
            assert.ok(dateBox.x + dateBox.width < firstAction.x &&
                Math.abs(dateBox.y + dateBox.height / 2 - firstAction.y - firstAction.height / 2) < 1,
                'The date and actions share a row on desktop and tablet');
        } else {
            assert.ok(dateBox.y + dateBox.height < firstAction.y, 'The actions wrap together below the date on phones');
        }
        const background = selector => page.locator(selector).first().evaluate(el => getComputedStyle(el).backgroundColor);
        const dashboardPanelColor = await background('#my-work');
        const listColor = await background('.dashboard-task-list');
        assert.equal(await background('#my-work .task-row-overdue'), listColor);
        assert.equal(await background('#my-work .task-row-today'), listColor);
        const taskLinks = page.locator('#my-work .dashboard-task-list .record-link');
        assert.equal(await taskLinks.first().getAttribute('href'), 'audience.php?view=inbox&reply_email=731');
        assert.equal(await taskLinks.nth(1).getAttribute('href'), 'edit_task.php?id=2&return_to=dashboard.php');
        const metrics = overview.locator('a.dashboard-summary-card');
        assert.ok(await metrics.evaluateAll(([first, second]) =>
            second.getBoundingClientRect().left - first.getBoundingClientRect().right >= 8
        ), 'Adjacent counts leave room for the hover and focus outline');
        if (!mobile) {
            const engagement = actions.last();
            const buttonColors = () => engagement.evaluate(async el => {
                await Promise.all(el.getAnimations().map(animation => animation.finished));
                const style = getComputedStyle(el);
                return [style.backgroundColor, style.color];
            });
            const initial = await buttonColors();
            await engagement.hover();
            const hovered = await buttonColors();
            assert.notEqual(hovered[0], initial[0]);
            assert.equal(hovered[1], 'rgb(255, 255, 255)');
            const disabled = overview.locator('.dashboard-summary-card-disabled');
            const feedback = metric => metric.evaluate(async el => {
                await Promise.all(el.getAnimations().map(animation => animation.finished));
                const style = getComputedStyle(el);
                return [style.backgroundColor, style.outlineStyle, style.outlineWidth];
            });
            const resting = await feedback(metrics.first());
            await metrics.first().hover();
            const highlighted = await feedback(metrics.first());
            assert.notEqual(highlighted[0], resting[0]);
            assert.deepEqual(highlighted.slice(1), ['solid', '2px']);
            const inactive = await feedback(disabled);
            await disabled.hover();
            assert.deepEqual(await feedback(disabled), inactive, 'Disabled counts have no hover effect');
            await metrics.first().focus();
            await page.keyboard.press('Tab');
            assert.deepEqual(await feedback(metrics.nth(1)), highlighted, 'Keyboard focus highlights the next count');
        }
        const sidebar = page.locator('#app-sidebar');
        // The touch panel shares the sidebar container but renders separate, labeled controls.
        const missingHelp = await sidebar.locator(':is(a, summary, button:not([data-nav-close])):not(.phone-panel *)').evaluateAll(controls =>
            controls.filter(control => {
                const help = document.getElementById(control.getAttribute('aria-describedby'));
                return !help?.textContent.trim() || help.textContent === control.textContent.trim()
                    || help.getAttribute('role') !== 'tooltip' || control.hasAttribute('title');
            }).map(control => control.outerHTML.slice(0, 100))
        );
        assert.deepEqual(missingHelp, [], 'Every MOED sidebar control has descriptive help, including closed groups');
        if (!mobile) {
            const dashboard = sidebar.locator('a[href="dashboard.php"].nav-link');
            const help = page.getByRole('tooltip');
            await dashboard.hover();
            assert.match(await help.innerText(), /upcoming engagements/);
            assert.equal(await dashboard.locator('kbd').isVisible(), true);
            assert.equal(await help.getAttribute('id'), await dashboard.getAttribute('aria-describedby'));
            const palette = await help.evaluate(el => [getComputedStyle(el).backgroundColor, getComputedStyle(el).color]);
            assert.deepEqual(palette, theme === 'dark'
                ? ['rgb(243, 246, 251)', 'rgb(23, 32, 51)']
                : ['rgb(23, 32, 51)', 'rgb(255, 255, 255)']);
            const box = await help.boundingBox();
            const rail = await sidebar.boundingBox();
            assert.ok(box.x >= rail.x + rail.width && box.x + box.width <= width, 'The bubble clears the scrolling menu');
            await page.keyboard.press('Escape');
            assert.equal(await help.count(), 0);
            await page.mouse.move(width / 2, 12);
            await dashboard.focus();
            await page.keyboard.press('Tab');
            assert.match(await help.innerText(), /tasks assigned to you/i);
            await page.keyboard.press('Escape');
            await sidebar.locator('a[href^="tasks.php"]').blur();
        }
        await checkThemeShortcut('#app-sidebar', true);
        const shortcutStyles = () => page.locator('#app-sidebar [data-theme-toggle] kbd, #app-sidebar .quick-jump kbd').evaluateAll(keys =>
            keys.map(key => {
                const style = getComputedStyle(key);
                return [style.backgroundColor, style.color, style.borderColor, style.opacity, style.fontSize];
            }));
        const dashboardShortcuts = await shortcutStyles();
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
        if (phone) {
            const recordSearch = page.getByRole('link', {name: 'Search All Records'});
            assert.equal(await recordSearch.getAttribute('href'), 'search.php');
            const menu = page.locator('.phone-bar [data-nav-toggle]');
            await menu.tap();
            const panel = sidebar.locator('.phone-panel');
            const find = panel.getByRole('searchbox', {name: 'Find a page'});
            await find.waitFor();
            assert.deepEqual(await panel.locator('a, button').evaluateAll(controls =>
                controls.filter(el => !(el.getAttribute('aria-label') || el.textContent).trim()).map(el => el.outerHTML)
            ), [], 'Phone navigation controls have labels without relying on hover');
            assert.ok(await panel.getByRole('link', {name: 'MessageMonkey Home'}).isVisible());
            await find.fill('Tasks');
            const tasks = panel.getByRole('link', {name: /^Tasks/});
            assert.equal(await tasks.getAttribute('href'), 'tasks.php?owner=me');
            assert.equal(await tasks.locator('.nav-notification-badge').innerText(), '2');
            await sidebar.locator('[data-nav-close]').tap();
            assert.equal(await menu.getAttribute('aria-expanded'), 'false');
        } else {
            if (mobile) await page.locator('[data-nav-toggle]').click();
            const recordSearch = page.locator('#shell-query');
            await recordSearch.click();
            await page.keyboard.type('test');
            assert.equal(await recordSearch.inputValue(), 'test');
            assert.deepEqual(await recordSearch.evaluate(input => [
                getComputedStyle(input).outlineStyle, getComputedStyle(input).boxShadow, getComputedStyle(input.form).outlineStyle
            ]), ['none', 'none', 'solid'], 'Search Records shows one focus ring around the entire search control');
            await recordSearch.fill('');
            await recordSearch.blur();
            // The offline fixture has no inbox database. Reuse the count markup from Tasks.
            const inboxLink = page.locator('#app-sidebar [href="inbound_mail.php"]');
            const counts = await inboxLink.evaluate(inbox => {
                const tasks = document.querySelector('#app-sidebar [href^="tasks.php"] .nav-notification-badge');
                const count = tasks.cloneNode(true);
                count.setAttribute('aria-label', '2 Emails Awaiting Review');
                inbox.append(count);
                return [...document.querySelectorAll('#app-sidebar .nav-notification-badge')].map(badge => {
                    const link = badge.closest('a');
                    const style = getComputedStyle(badge);
                    const colors = () => [style.color, style.borderTopColor, style.backgroundColor];
                    const normal = colors();
                    const selected = link.classList.contains('active');
                    link.classList.add('active');
                    const active = colors();
                    link.classList.toggle('active', selected);
                    return {href: link.getAttribute('href'), normal, active};
                });
            });
            const teal = 'rgb(108, 252, 232)';
            assert.ok(counts.length >= 2);
            for (const {href, normal, active} of counts) {
                assert.deepEqual(normal, [teal, teal, 'rgba(0, 0, 0, 0)'], href + ' has a teal outlined count');
                assert.deepEqual(active, normal, href + ' keeps its outlined count when selected');
            }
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
        }
        const launcher = page.locator(mobile ? '.coach-navigation-entry' : '.coach-launcher');
        const coach = page.locator('#moed-coach');
        assert.equal(await page.locator('#app-sidebar .nav-link.active').first().evaluate(link =>
            getComputedStyle(link).backgroundImage), 'none', 'Selected navigation keeps a solid fill');
        assert.equal(await page.locator('.coach-launcher').evaluate(button =>
            getComputedStyle(button).backgroundImage), 'none', 'The AI Coach launcher keeps a solid fill');
        assert.equal(await launcher.getAttribute('aria-keyshortcuts'), 'Control+Meta+A');
        const coachHint = launcher.locator('kbd');
        if (mobile) {
            assert.equal(await coachHint.textContent(), '⌃ ⌘ A');
            assert.equal(await coachHint.isVisible(), false);
        } else {
            await checkHoverShortcut(launcher, '⌃ ⌘ A');
        }
        assert.equal(await coachHint.evaluate(key => getComputedStyle(key).opacity), '0.75');
        await page.keyboard.press('Control+Meta+a');
        await coach.waitFor({state: 'visible'});
        const question = coach.locator('textarea');
        await question.fill('Unsent question');
        await page.keyboard.press('Control+Meta+a');
        await coach.waitFor({state: 'hidden'});
        if (mobile) await page.locator('[data-nav-toggle]').click();
        if (phone) await sidebar.getByRole('button', {name: 'AI Coach'}).tap();
        else await launcher.click();
        await coach.waitFor({state: 'visible'});
        assert.equal(await question.inputValue(), 'Unsent question');
        assert.equal(await launcher.getAttribute('aria-expanded'), 'true');
        assert.ok(await coach.locator('[data-coach-workflow]').count() > 0);
        const colors = await coach.evaluate(panel => {
            const style = getComputedStyle(panel);
            const field = getComputedStyle(panel.querySelector('textarea'));
            return [style.backgroundImage, style.color, field.backgroundColor, field.color,
                getComputedStyle(panel.querySelector('label')).color];
        });
        assert.match(colors[0], /linear-gradient/);
        if (theme === 'dark') {
            // The phone menu keeps the navigation gradient on its account footer.
            const rail = phone ? sidebar.locator('.sidebar-account') : sidebar;
            assert.equal(colors[0], await rail.evaluate(nav => getComputedStyle(nav).backgroundImage));
        }
        await coach.getByRole('button', {name: 'Minimize AI Coach'}).click();
        await coach.waitFor({state: 'hidden'});
        assert.equal(await launcher.getAttribute('aria-expanded'), 'false');
        if (mobile && !phone) {
            await page.locator('[data-nav-toggle]').click();
            await page.locator('[data-jump-open]').click();
        } else {
            await page.keyboard.press('Control+k');
        }
        assert.ok(await search.evaluate(input => parseFloat(getComputedStyle(input).paddingInlineStart) >= 10),
            'Quick Jump leaves space between its text and the focus ring');
        await search.fill('New Engagement');
        assert.equal(await jump.getByRole('option', {name: /New Engagement/}).count(), 1);
        await search.fill('MessageMonkey');
        await page.keyboard.press('Control+Meta+a');
        assert.equal(await coach.isVisible(), false, 'Quick Jump keeps Coach closed');
        await page.keyboard.press('Control+Meta+l');
        assert.equal(await page.locator('html.dark-mode').count(), theme === 'dark' ? 1 : 0, 'Quick Jump keeps keyboard focus');
        await page.keyboard.press('Shift+Control+Meta+l');
        assert.equal(await page.locator('html.dark-mode').count(), theme === 'dark' ? 1 : 0, 'Quick Jump blocks the current-screen theme shortcut');
        assert.equal(await jump.getByRole('option').count(), 1);
        await page.keyboard.press('Enter');
        await page.waitForURL('**/audience.php?view=home');
        await checkThemeShortcut('#audience-sidebar');
        assert.equal(await background('.analytics-card:not(.audience-overview)'), dashboardPanelColor);
        assert.equal(await background('.analytics-metrics > div'), listColor);
        if (!mobile) {
            for (const selector of ['.audience-admin-unlock-trigger', '.audience-theme-trigger', '.audience-notification-trigger', '.audience-account']) {
                const trigger = page.locator(selector);
                await trigger.hover();
                assert.deepEqual(await trigger.evaluate(el => {
                    const tooltip = '[title], [data-tooltip], [data-audience-tooltip], svg title';
                    return [getComputedStyle(el).backgroundColor, getComputedStyle(el).color,
                        !!el.getAttribute('aria-label'), !!(el.closest(tooltip) || el.querySelector(tooltip))];
                }), ['rgb(100, 149, 237)', 'rgb(16, 27, 54)', true, selector === '.audience-theme-trigger'], `${selector} keeps its accessible name and expected tooltip`);
                if (selector === '.audience-theme-trigger') await checkThemeHelp(trigger);
            }
        }
        assert.equal(await page.locator('.audience-overview .ridge-flock').isVisible(), theme === 'light');
        assert.equal(await page.locator('.audience-overview .analytics-audience dd').first().innerText(), '10,000');
        assert.equal(await page.locator('.analytics-metrics meter').first().getAttribute('value'), '98');
        if (phone) {
            await page.keyboard.press('Control+k');
        } else {
            if (mobile) await page.locator('[data-audience-nav-toggle]').click();
            await page.locator('[data-jump-open]').click();
        }
        assert.ok(await jump.getByRole('listbox').evaluate(list => {
            const panel = getComputedStyle(list), dialog = getComputedStyle(list.closest('dialog'));
            return panel.borderTop === dialog.borderTop && panel.borderBottom === dialog.borderBottom
                && panel.borderLeftWidth === '0px' && panel.borderRightWidth === '0px'
                && panel.borderRadius === '0px' && panel.boxShadow === 'none';
        }), 'Quick Jump shares the outer border and has square, single-width dividers');
        await search.fill('absent page');
        assert.equal(await jump.getByRole('status').isVisible(), true);
        await search.fill('');
        await page.keyboard.press('ArrowDown');
        assert.equal(await search.getAttribute('aria-activedescendant'), 'jump-result-1');
        await page.keyboard.press('Meta+Shift+.');
        await page.keyboard.press('Control+Meta+s');
        assert.equal(await jump.isVisible(), true, 'Navigation shortcuts leave an open dialog alone');
        await page.keyboard.press('Escape');
        assert.equal(await jump.isVisible(), false);
        if (!mobile) {
            const link = keys => page.locator(`a[aria-keyshortcuts="${keys}"]`);
            await checkSidebarShortcut(link('Meta+C'), '⌘ C');
            await checkSidebarShortcut(link('Meta+.'), '⌘ .');
            await checkSidebarShortcut(link('Meta+Shift+.'), '⌘ ⇧ .');
            await checkHoverShortcut(link('Meta+Shift+,'), '⌘ ⇧ ,');
            await page.keyboard.press('Meta+Shift+,');
            await page.waitForURL('**/dashboard.php');
            await checkSidebarShortcut(link('Meta+Shift+,'), '⌘ ⇧ ,');
            await checkSidebarShortcut(link('Meta+Shift+.'), '⌘ ⇧ .');
            await checkSidebarShortcut(link('Meta+.'), '⌘ .');
            await checkSidebarShortcut(link('Control+Meta+R'), '⌃ ⌘ R');
            await page.locator('#shell-query').focus();
            await page.keyboard.press('Control+Meta+s');
            assert.ok(page.url().endsWith('/dashboard.php'), 'Subsplash navigation leaves typing alone');
            await page.keyboard.press('Meta+Shift+z');
            assert.ok(page.url().endsWith('/dashboard.php'), 'Typing retains the native Redo shortcut');
            await page.locator('#shell-query').blur();
            await page.locator('main h1').first().evaluate(el => window.getSelection().selectAllChildren(el));
            await page.keyboard.press('Meta+c');
            assert.ok(page.url().endsWith('/dashboard.php'), 'Selected text retains the native Copy shortcut');
            await page.evaluate(() => window.getSelection().removeAllRanges());
            await page.keyboard.press('Meta+c');
            await page.waitForURL('**/audience.php?view=campaigns');
            await page.keyboard.press('Control+Meta+r');
            await page.waitForURL('**/reimbursements.php');
            const openSubsplash = async () => {
                await page.keyboard.press('Control+Meta+s');
                await page.waitForURL('**/audience.php?view=subsplash');
            };
            await openSubsplash();
            await visit('/audience.php?view=contacts');
            await expectDarkHeader('.audience-topbar');
            await checkSidebarShortcut(link('Meta+Shift+I'), '⌘ ⇧ I');
            const sync = link('Control+Meta+S');
            assert.equal(await sync.getAttribute('href'), 'audience.php?view=subsplash');
            await checkSidebarShortcut(sync, '⌃ ⌘ S');
            await openSubsplash();
            for (const save of ['Meta+s', 'Control+s']) {
                await visit('/audience.php?view=flow');
                await page.keyboard.press(save);
                await page.locator('[data-flow-save-feedback]').waitFor({state: 'visible'});
            }
            await openSubsplash();
            await page.keyboard.press('Control+Meta+r');
            await page.waitForURL('**/reimbursements.php');
            await page.keyboard.press('Meta+Alt+g');
            assert.ok(page.url().endsWith('/reimbursements.php'), 'The previous Giving shortcut is inactive');
            await page.evaluate(() => {
                // The email designer handles Redo at the document level.
                const redo = event => {
                    if (event.metaKey && event.shiftKey && event.key.toLowerCase() === 'z') {
                        event.preventDefault();
                        document.removeEventListener('keydown', redo);
                    }
                };
                document.addEventListener('keydown', redo);
            });
            await page.keyboard.press('Meta+Shift+z');
            assert.ok(page.url().endsWith('/reimbursements.php'), 'Page-level Redo takes priority');
            await page.keyboard.press('Meta+Shift+z');
            await page.waitForURL('**/audience.php?view=analytics&section=giving');
            await checkSidebarShortcut(link('Meta+Shift+Z'), '⌘ ⇧ Z');
            assert.equal(await page.locator('.giving-dashboard').isVisible(), true);
            await openSubsplash(); // Editor, with the Audience submenu closed.
            await page.keyboard.press('Meta+Shift+.');
            await page.waitForURL('**/audience.php?view=home');
            await page.keyboard.press('Meta+Shift+z');
            await page.waitForURL('**/audience.php?view=analytics&section=giving');
            await page.keyboard.press('Meta+.');
            await page.waitForURL(url => url.pathname === '/audience.php' && !url.search);
            await page.keyboard.press('Meta+c');
            await page.waitForURL('**/audience.php?view=campaigns');

            const openInbox = async () => {
                await page.keyboard.press('Meta+Shift+i');
                await page.waitForURL('**/audience.php?view=inbox');
                await page.locator('.inbox-top').waitFor();
            };
            await openInbox();
            await page.locator('.inbox-layout').evaluate(el => el.style.setProperty('--inbox-list-width', '710px'));
            await expectInboxControls(true);
            const back = page.locator('.inbox-back');
            assert.equal(await back.evaluate(el => getComputedStyle(el).color), 'rgb(181, 174, 255)');
            await back.hover();
            await expectPeriwinkle(back);
            const compose = page.locator('a.inbox-compose');
            await compose.hover();
            await expectPeriwinkle(compose);
            await page.keyboard.press('/');
            assert.equal(await page.evaluate(() => document.activeElement.id), 'inbox-search');
            await page.keyboard.press('Meta+Shift+,');
            assert.ok(page.url().endsWith('?view=inbox'), 'Search retains keyboard input');
            await page.locator('#inbox-search').blur();
            await page.keyboard.press('Meta+k');
            await search.fill('Campaigns');
            assert.equal(await jump.getByRole('option').first().evaluate(el => el.firstChild.textContent), 'Campaigns');
            await page.keyboard.press('Enter');
            await page.waitForURL('**/audience.php?view=campaigns');
            await visit('/audience.php?view=inbox&thread=1');
            await page.locator('.inbox-layout').evaluate(el => el.style.setProperty('--inbox-list-width', '710px'));
            const selected = page.locator('.inbox-thread-item.selected');
            const other = page.locator('.inbox-thread-item:not(.selected)').first();
            assert.equal(await selected.locator('.inbox-thread-tags .inbox-source-tag').textContent(), 'Email Reply');
            assert.equal(await other.locator('.inbox-thread-tags .inbox-source-tag').textContent(), 'Direct Message');
            assert.equal(await selected.locator('.inbox-message-count').textContent(), '2 messages');
            assert.equal(await other.locator('.inbox-message-count').textContent(), '1 message');
            for (const item of [selected, other]) {
                assert.ok(await item.locator('.inbox-thread-tags').evaluate(row => {
                    const source = row.querySelector('.inbox-source-tag').getBoundingClientRect();
                    const tag = row.querySelector('.inbox-label-tag')?.getBoundingClientRect();
                    return Math.abs(row.getBoundingClientRect().right - source.right) < 1 &&
                        (!tag || (tag.right < source.left && Math.abs(tag.top - source.top) < 4));
                }), 'The source is flush right below the preview, alongside any label');
            }
            assert.equal(await other.locator('time').textContent(), '2026-10-28 2:00 PM UTC');
            assert.ok(await other.locator('time .inbox-clock svg[aria-hidden="true"]').isVisible());
            const note = page.locator('.inbox-message-comment');
            assert.equal(await note.evaluate(el => getComputedStyle(el).backgroundColor),
                theme === 'dark' ? 'rgb(28, 56, 62)' : 'rgb(230, 246, 244)');
            assert.notEqual(await page.locator('.inbox-send-explainer').evaluate(el => getComputedStyle(el).backgroundColor),
                await note.evaluate(el => getComputedStyle(el).backgroundColor));
            await other.hover();
            const background = el => getComputedStyle(el).backgroundColor;
            const highlight = await selected.evaluate(background);
            assert.notEqual(highlight, await other.evaluate(background));
            assert.match(await selected.evaluate(el => getComputedStyle(el).boxShadow), /inset/);
            await selected.hover();
            assert.equal(await selected.evaluate(background), highlight, 'Hover preserves the selected conversation');
            const reply = page.locator('.inbox-reply-composer .inbox-editor');
            await reply.focus();
            await page.keyboard.press('Meta+Shift+i');
            assert.ok(await reply.evaluate(el => el === document.activeElement), 'The Inbox shortcut never interrupts editing a reply');
            await reply.blur();
            await page.keyboard.press('Meta+Shift+,');
            await page.waitForURL('**/dashboard.php');
            await openInbox();
            await page.keyboard.press('Meta+.');
            await page.waitForURL('**/audience.php?view=contacts');
            await visit('/audience.php?view=designer');
            await expectDarkHeader('.designer-topbar');
            await assertReadable('.designer-hint');
            await page.keyboard.press('Meta+Shift+z');
            assert.ok(page.url().endsWith('?view=designer'), 'Designer keeps Redo');
            await page.keyboard.press('Control+Meta+l');
            assert.equal(await page.locator('html.dark-mode').count(), theme === 'light' ? 1 : 0);
            await page.keyboard.press('Control+Meta+l');
            await openInbox();
            await openSubsplash();
        }
        await visit('/audience.php?view=inbox&panel=labels');
        const [labelsHeader, labelsPanel, labelCard] = await page.evaluate(() =>
            ['.inbox-labels-library .inbox-library-heading', '.inbox-main', '.inbox-label-card']
                .map(selector => getComputedStyle(document.querySelector(selector)).backgroundColor));
        assert.equal(labelsHeader, labelsPanel, 'Labels heading matches the panel behind it');
        assert.notEqual(labelCard, labelsPanel, 'Label cards remain visually separate');
        await visit('/audience.php?view=inbox');
        await expectDarkHeader('.inbox-top');
        await expectInboxControls(false);
        const inboxColors = () => page.locator('.inbox-top').evaluate(header => {
            const style = selector => getComputedStyle(header.querySelector(selector));
            return [getComputedStyle(header).backgroundColor, style('.inbox-back').backgroundColor,
                style('.inbox-brand').color, style('.inbox-brand > span').color,
                style('.audience-theme-trigger').color, style('.audience-notification-trigger').color];
        });
        const before = await inboxColors();
        const panel = page.locator('.inbox-list');
        const panelColor = await panel.evaluate(el => getComputedStyle(el).backgroundColor);
        await page.keyboard.press('Shift+Control+Meta+l');
        assert.equal(await page.locator('html.dark-mode').count(), theme === 'light' ? 1 : 0);
        assert.deepEqual(await inboxColors(), before, 'Inbox header colors stay fixed when the theme changes');
        assert.notEqual(await panel.evaluate(el => getComputedStyle(el).backgroundColor), panelColor);
        await visit('/audience.php?view=analytics&section=giving');
        await page.goto('https://workspace.test/audience.php?view=inbox&thread=1');
        assert.equal(await page.locator('html.dark-mode').count(), theme === 'light' ? 1 : 0,
            'Opening a conversation restores the Inbox theme independently of Giving');
        await page.keyboard.press('Shift+Control+Meta+l');
        await page.keyboard.press('Control+Meta+l');
        assert.equal(await page.locator('html.dark-mode').count(), theme === 'light' ? 1 : 0, 'Inbox supports switching every screen');
        await page.keyboard.press('Control+Meta+l');
        await page.keyboard.press('Control+k');
        await search.fill('Connections');
        await page.keyboard.press('Enter');
        await page.waitForURL('**/audience.php?view=contacts');
        await visit('/viewer.php');
        assert.equal(await page.locator('#dashboard-actions').count(), 0);
        assert.equal(await dashboardDate.isVisible(), true);
        assert.equal(await taskLinks.first().getAttribute('href'), 'tasks.php', 'Viewers receive no Inbox message link');
        await page.keyboard.press('Meta+Shift+i');
        assert.ok(page.url().endsWith('/viewer.php'), 'MessageMonkey Inbox requires an Editor or Administrator');
        await page.keyboard.press('Control+Meta+s');
        assert.ok(page.url().endsWith('/viewer.php'), 'Subsplash Sync requires an Editor or Administrator');
        await page.keyboard.press('Meta+Shift+z');
        assert.ok(page.url().endsWith('/viewer.php'), 'Giving navigation requires an Editor or Administrator');
        await page.keyboard.press('Control+k');
        await search.fill('New Engagement');
        assert.equal(await jump.getByRole('option').count(), 0);
        if (!mobile) await page.setViewportSize({width: 2224, height: 1100});
        await visit('/help.php');
        await assertReadable('.manual-current-role > strong');
        assert.deepEqual(await shortcutStyles(), dashboardShortcuts, 'Manual key styling stays out of the sidebar');
        const themeRows = page.locator('.manual-container table tr').filter({hasText:'Switch the theme'});
        assert.deepEqual(await themeRows.locator('td').allTextContents(), [
            'Switch the theme on all MOED and MessageMonkey screens', 'Control + Command + L',
            'Switch the theme on this screen only', 'Shift + Control + Command + L'
        ]);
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
