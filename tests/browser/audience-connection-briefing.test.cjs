'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

(async () => {
    const fixture = (role = 'editor', enabled = '1') => execFileSync('php',
        ['tests/browser/audience-tag-actions-fixture.php', role, 'active', 'locked', '2', 'fixture_activity=1', '', 'contact'],
        {cwd: root, env: {...process.env, DNR_AI_COACH_ENABLED: enabled}, encoding: 'utf8'});
    assert.ok(!fixture('reviewer').includes('data-connection-briefing'));
    assert.ok(!fixture('editor', '0').includes('data-connection-briefing'));
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 1000}});
        page.setDefaultTimeout(5000);
        const url = 'https://profile.test/audience.php?view=contact&id=7';
        const brief = {name: 'Example Subscriber', contact_id: 7, location: '',
            giving: {lifetime: '$75 USD', last: '$75 USD · Dec 16, 2026', span: 'One gift · First gift Dec 16, 2026'}};
        let response = {state: 'pending'}, requestId, cancelled, saved;
        await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', {
            value: {writeText: async text => { window.copied = text; }},
        }));
        await page.route('https://profile.test/**', route => {
            const req = route.request();
            const {pathname, searchParams} = new URL(req.url());
            if (pathname === '/audience.php') {
                if (req.method() === 'POST') {
                    saved = new URLSearchParams(req.postData());
                    return route.fulfill({status: 204});
                }
                return route.fulfill({contentType: 'text/html', body: fixture()});
            }
            if (pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', pathname)});
            if (pathname !== '/audience_ai_api.php') return route.fulfill({status: 404});
            if (req.method() === 'POST') {
                const data = req.postDataJSON();
                assert.ok(req.headers()['x-csrf-token']);
                if (data.action === 'cancel') {
                    cancelled = data.request_id;
                    return route.fulfill({json: {saved: true}});
                }
                requestId = data.request_id;
                assert.deepEqual(data, {mode: 'briefing', contact_id: 7, request_id: requestId});
                return route.fulfill({status: 202, json: {state: 'pending'}});
            }
            assert.equal(searchParams.get('contact_id'), '7');
            assert.equal(searchParams.get('request_id'), requestId);
            return route.fulfill({json: response});
        });
        await page.goto(url);
        const trigger = page.getByRole('button', {name: 'Generate AI Connection Briefing'});
        const dialog = page.locator('#connection-briefing');
        const pill = dialog.locator('.ai-thinking-dots');
        const copy = dialog.getByRole('button', {name: 'Copy to Clipboard'});
        const save = dialog.getByRole('button', {name: 'Save as Note'});
        await trigger.click();
        await dialog.waitFor({state: 'visible'});
        assert.ok(await pill.isVisible());
        assert.equal(await pill.getAttribute('aria-hidden'), 'true');
        assert.ok(await dialog.getByRole('status').getByText('Preparing your briefing…').isVisible());
        const wave = () => pill.locator('i').evaluateAll(dots => dots.map(dot => {
            const style = getComputedStyle(dot);
            return [style.animationName, style.animationDelay];
        }));
        assert.deepEqual(await wave(), ['0s', '0.15s', '0.3s'].map(delay => ['ai-thinking-bounce', delay]));
        await page.emulateMedia({reducedMotion: 'reduce'});
        assert.ok((await wave()).every(([name]) => name === 'none'));
        await page.emulateMedia({reducedMotion: 'no-preference'});
        assert.ok(await copy.isDisabled() && await save.isDisabled());
        const cancellation = page.waitForResponse(r => r.request().postData()?.includes('"cancel"'));
        await page.keyboard.press('Escape');
        await cancellation;
        assert.equal(await dialog.locator('[data-briefing-content]').getAttribute('aria-busy'), null);
        assert.equal(cancelled, requestId);
        assert.equal(saved, undefined);
        // The dialog restores focus to the trigger. A later hover still ends on mouse leave.
        const tooltip = page.locator('#' + await trigger.getAttribute('aria-describedby'));
        await page.mouse.move(1, 1);
        await trigger.hover();
        await tooltip.waitFor({state: 'visible'});
        await page.mouse.move(1, 1);
        await tooltip.waitFor({state: 'hidden'});
        assert.ok(await trigger.evaluate(el => el === document.activeElement));
        response = {state: 'complete', response: {message: 'Temporary failure', reason: 'unavailable'}};
        await trigger.click();
        await dialog.getByText('Temporary failure').waitFor();
        assert.ok(await pill.isHidden());
        response = {state: 'complete', response: {briefing: brief}};
        await dialog.getByRole('button', {name: 'Try Again'}).click();
        assert.ok(await pill.isVisible());
        await dialog.getByText('No notes available to review.').waitFor();
        assert.ok(await pill.isHidden());
        await dialog.getByText('No correspondence available to review.').waitFor();
        const oneRow = () => dialog.locator('dd').evaluateAll(items => items.length === 3 &&
            items.every(e => e.offsetTop === items[0].offsetTop && e.offsetHeight < 1.5 * parseFloat(getComputedStyle(e).lineHeight)));
        assert.ok(await oneRow());
        await copy.click();
        assert.ok(await pill.isHidden());
        const emptyText = await page.evaluate(() => window.copied);
        assert.match(emptyText, /No notes available to review\./);
        assert.match(emptyText, /No correspondence available to review\./);
        await dialog.getByRole('button', {name: 'Close', exact: true}).click();
        brief.giving.span = '12 years, 10 months, 22 days · First gift Feb 14, 2014';
        brief.notes = 'Jo likes gardening.';
        brief.highlights = ["Jo’s birthday is May 1."];
        await trigger.click();
        await dialog.getByText(brief.highlights[0]).waitFor();
        assert.ok(await oneRow());
        assert.equal(await dialog.getByText('No notes available to review.').count(), 0);
        assert.ok(await dialog.getByText('No correspondence available to review.').isVisible());
        await page.setViewportSize({width: 390, height: 800});
        assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth));
        await copy.click();
        const copied = await page.evaluate(() => window.copied);
        assert.ok(copied.includes(brief.notes) && copied.includes(brief.highlights[0]));
        const note = page.waitForResponse(r => r.url().includes('tab=notes') && r.request().method() === 'POST');
        await save.click();
        await note;
        assert.equal(saved.get('id'), '7');
        assert.equal(saved.get('action'), 'save_note');
        assert.ok(saved.get('csrf_token'));
        assert.equal(saved.get('body').replaceAll('\r\n', '\n'), copied);
        console.log('Connection briefing dialog, milestones, missing sources, clipboard, note and close passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
