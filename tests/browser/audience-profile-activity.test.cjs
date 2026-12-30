'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const {assertFilterChevronAlignment} = require('./helpers/responsive-workspace.cjs');
const root = path.resolve(__dirname, '../..');

async function checkProfileBadge(badge, identity) {
    const icon = await badge.boundingBox();
    const name = await identity.boundingBox();
    assert.equal(icon.width, 24);
    assert.equal(icon.height, 24);
    assert.ok(icon.x + icon.width < name.x);
    assert.ok(Math.abs((icon.y + icon.height / 2) - (name.y + name.height / 2)) < 1,
        'Recurrence badge centers on the profile name or fallback email');
}

(async () => {
    const fixture = query => execFileSync('php', ['tests/browser/audience-tag-actions-fixture.php',
        'editor', 'active', 'locked', '2', query, '', 'contact'],
        {cwd: root, env: {...process.env, DNR_AI_COACH_ENABLED: '1'}});
    let scenario = 'fixture_activity=1&fixture_timezone=America%2FChicago&fixture_badge=quarterly';
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport: {width: 1880, height: 1050}});
        page.setDefaultTimeout(5000);
        await page.route('https://profile.test/**', route => {
            const {pathname, searchParams} = new URL(route.request().url());
            if (pathname === '/audience.php') return route.fulfill({contentType: 'text/html', body: fixture(scenario + '&' + searchParams)});
            if (pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', pathname)});
            return route.fulfill({status: 404});
        });
        await page.goto('https://profile.test/audience.php?view=contact&id=7');
        assert.equal(await page.locator('.person-identity').textContent(), 'Example Subscriber');
        assert.ok(await page.locator('.person-heading .person-briefing-trigger').isVisible());
        const badge = page.locator('.person-heading').getByRole('img',{name:'Manually Recurring Donor · Quarterly'});
        assert.equal(await badge.innerText(),'q');
        await checkProfileBadge(badge, page.locator('.person-identity'));
        assert.equal(await page.locator('.person-email').textContent(), 'subscribed@example.test');
        const info = page.getByRole('button', {name: 'What Do These Statuses Mean?'});
        assert.ok(await info.locator('svg[aria-hidden=true]').isVisible());
        await info.click();
        await page.locator('#marketing-status-help').waitFor({state: 'visible'});
        await page.keyboard.press('Escape');
        const activity = page.locator('.profile-activity');
        const cards = activity.locator('article');
        assert.equal(await activity.locator('.activity-heading span').textContent(), '9 events');
        assert.equal(await cards.first().locator('time').textContent(), 'Dec 15, 2026 · 10:57 AM CST');
        assert.equal(await cards.first().locator('a').getAttribute('href'), 'audience.php?view=campaign-delivery&id=57');
        assert.equal(await cards.nth(4).locator('a').getAttribute('href'), 'audience.php?view=inbox&thread=31');
        assert.match(await cards.nth(4).textContent(), /Forwarded To: team@example.test/);
        assert.equal(await cards.nth(5).locator('[data-icon=dollar]').textContent(), '$');
        const gift = cards.nth(5).getByRole('link', {name: 'Donation added: $50 USD — View Giving'});
        assert.equal(await gift.textContent(), 'Donation added: $50 USD');
        assert.equal(await gift.getAttribute('href'), 'audience.php?view=contact&id=7&tab=giving&donation=2');
        assert.equal(await cards.nth(6).locator('[data-icon=heart] svg').count(), 1);
        assert.equal(await cards.nth(6).locator('a').getAttribute('href'), 'audience.php?view=contact&id=7&tab=correspondence&letter=32');
        await activity.getByText('Delivery Diagnostics').click();
        assert.ok(await activity.getByText('5.1.1').isVisible());

        const order = activity.getByRole('radiogroup', {name: 'Activity Order'});
        const reverse = order.getByRole('radio', {name: 'Reverse Chronological'});
        const forward = order.getByRole('radio', {name: 'Chronological', exact: true});
        assert.ok(await reverse.isChecked());
        const newestFirst = await cards.locator('time').allTextContents();
        for (const chronological of [false, true]) {
            if (chronological) {
                await Promise.all([page.waitForNavigation(), order.locator('.activity-order-switch').click()]);
                assert.ok(await forward.isChecked());
                assert.deepEqual(await cards.locator('time').allTextContents(), [...newestFirst].reverse());
            }
            for (const [width, columns] of [[2556, 6], [2160, 5], [1880, 4], [1640, 3], [1366, 2], [390, 1]]) {
                await page.setViewportSize({width, height: 1050});
                await assertFilterChevronAlignment(activity.locator('.audience-filter-trigger'), 2);
                const layout = await cards.evaluateAll((items, chronological) => {
                    const rects = items.map(item => item.getBoundingClientRect());
                    return items.map((item, i) => {
                        const turn = item.querySelector('.activity-turn');
                        const across = item.querySelector('.activity-across');
                        const bounds = rects[i];
                        const rowStart = !i || bounds.top !== rects[i - 1].top;
                        const newer = chronological ? bounds : rects[i - 1];
                        const wraps = getComputedStyle(turn).display !== 'none';
                        // The shaft ends at the arrow tip, just shy of the newer card's edge.
                        const shaft = (wraps ? turn : across).querySelector('path:last-child');
                        const tip = i && shaft.getPointAtLength(shaft.getTotalLength()).matrixTransform(shaft.getScreenCTM());
                        const border = getComputedStyle(item);
                        const matches = [turn, across].every(el => {
                            const arrow = getComputedStyle(el);
                            return arrow.strokeWidth === border.borderTopWidth && arrow.stroke === border.borderTopColor;
                        });
                        return {
                            rowStart,
                            turn: wraps,
                            straight: getComputedStyle(across).display !== 'none',
                            pointsToNewer: !i || Math.hypot(
                                tip.x - (rowStart ? newer.left + newer.width / 2 : chronological ? newer.left : newer.right),
                                tip.y - (rowStart ? (chronological ? newer.top : newer.bottom) : newer.top + newer.height / 2)
                            ) < 4,
                            matches,
                            fits: [...item.querySelectorAll('p, h3, time, details, dd')].every(node =>
                                node.scrollWidth <= node.clientWidth + 1 && node.getBoundingClientRect().right <= bounds.right)
                        };
                    });
                }, chronological);
                assert.equal(layout.length, 9);
                layout.forEach((item, i) => {
                    const rowStart = i % columns === 0;
                    const turn = i > 0 && rowStart && columns > 1;
                    assert.deepEqual(item, {rowStart, turn, straight: i > 0 && !turn, pointsToNewer: true, matches: true, fits: true},
                        `Activity card ${i + 1} at ${width}px`);
                });
                assert.ok(await activity.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
            }
        }
        const trigger = activity.locator('#activity-trigger');
        const picker = activity.locator('#activity-types');
        const range = activity.locator('#activity-range-trigger');
        const ranges = activity.locator('#activity-range');
        assert.equal((await trigger.textContent()).trim(), 'All Activity');
        assert.equal((await range.textContent()).trim(), 'Last 90 Days');
        await page.setViewportSize({width: 1880, height: 1050});
        // Open inside a frame so we also catch a flash before the native toggle event.
        const initialBox = await trigger.evaluate(button => new Promise(resolve => {
            requestAnimationFrame(() => {
                button.click();
                const panel = button.popoverTargetElement;
                const {left, top, width, height} = panel.getBoundingClientRect();
                resolve(getComputedStyle(panel).visibility === 'hidden' ? null : [left, top, width, height]);
            });
        }));
        await picker.waitFor({state: 'visible'});
        const {x, y, width, height} = await picker.boundingBox();
        if (initialBox) assert.deepEqual(initialBox, [x, y, width, height], 'The first visible frame is already positioned');
        assert.ok(x > 0 && y > 0 && x + width <= 1880 && y + height <= 1050);
        const search = picker.getByRole('searchbox');
        assert.ok(await search.evaluate(input => input === document.activeElement));
        const checked = picker.locator('input[type=checkbox]:checked');
        const total = await picker.getByRole('checkbox').count();
        const clear = picker.getByRole('button', {name: 'Clear All'});
        const apply = picker.getByRole('button', {name: 'Apply'});
        assert.equal(await checked.count(), total);
        assert.equal(await picker.getByRole('checkbox', {name: 'Dates Restored'}).count(), 1);
        await search.fill('donation');
        assert.equal(await picker.getByRole('checkbox').count(), 3);
        const donation = picker.getByRole('checkbox', {name: 'Donation Added'});
        await donation.uncheck();
        assert.equal(await checked.count(), total - 1);
        await clear.click();
        assert.equal(await checked.count(), 0, 'Clear All includes options hidden by search');
        assert.ok(await apply.isDisabled());
        await picker.getByRole('button', {name: 'Select All'}).click();
        assert.equal(await checked.count(), total);
        await donation.uncheck();
        await page.keyboard.press('Escape');
        await trigger.press('ArrowDown');
        assert.ok(await search.evaluate(input => input === document.activeElement));
        await page.keyboard.press('Escape');
        await trigger.click();
        assert.equal(await search.inputValue(), '');
        assert.equal(await donation.isChecked(), true);
        await clear.click();
        await donation.check();
        await search.fill('thank');
        await picker.getByRole('checkbox', {name: 'Thank You Email Sent'}).check();
        await Promise.all([page.waitForNavigation(), apply.click()]);
        const params = new URL(page.url()).searchParams;
        assert.deepEqual(params.getAll('activity_type[]'), ['donation_added', 'thank_you_sent']);
        assert.equal(params.get('activity_range'), '90');
        assert.equal(params.get('activity_direction'), 'asc');
        await range.click();
        await ranges.waitFor({state: 'visible'});
        assert.ok(await ranges.getByRole('radio', {name: 'Last 90 Days'}).isChecked());
        assert.ok(await ranges.locator('.filter-option').evaluateAll(rows => rows.every(row => {
            const center = node => { const rect = node.getBoundingClientRect(); return rect.y + rect.height / 2; };
            return Math.abs(center(row) - center(row.querySelector('input'))) <= 1;
        })));
        await page.keyboard.press('ArrowDown');
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        assert.equal(new URL(page.url()).searchParams.get('activity_range'), '0');
        assert.equal((await range.textContent()).trim(), 'All Time');
        assert.equal(new URL(page.url()).searchParams.has('activity_type[]'), false);
        assert.equal(new URL(page.url()).searchParams.get('activity_direction'), 'asc');
        await Promise.all([page.waitForNavigation(), forward.press('ArrowRight')]);
        assert.ok(await reverse.isChecked());
        assert.deepEqual(await cards.locator('time').allTextContents(), newestFirst);
        scenario = 'fixture_no_name=1&fixture_badge=recurring';
        await page.setViewportSize({width: 390, height: 844});
        await page.reload();
        const fallback = page.locator('.person-identity.person-email');
        await checkProfileBadge(page.locator('.person-heading .giving-recurring-badge'), fallback);
        assert.equal(await fallback.textContent(), 'long-address-for-a-connection-without-a-name@example.test');
        assert.ok(await fallback.evaluate(el => el.clientHeight <= Math.ceil(parseFloat(getComputedStyle(el).lineHeight))
            && document.documentElement.scrollWidth <= innerWidth));
        console.log('Profile activity links, ordering, multi-select, diagnostics and responsive connectors passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
