'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const {test} = require('node:test');
const {chromium} = require('playwright');

test('qualified browser workflows', {timeout: 120_000}, async t => {
    const base = new URL(process.env.DNR_TEST_BASE_URL);
    const project = process.env.DNR_INTEGRATION_PROJECT;
    if (base.protocol !== 'http:' || !['127.0.0.1', 'localhost'].includes(base.hostname)
        || !/^dnr-test-[a-f0-9]{12}$/.test(project)) {
        throw new Error('Browser workflows require the disposable loopback integration environment.');
    }
    const suffix = randomBytes(6).toString('hex');
    const fixture = (script, action) => execFileSync('docker', [
        'exec', '-u', 'www-data', '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', project + '-web-1',
        'php', '/opt/dnr/tests/' + script, action, suffix,
    ], {encoding: 'utf8', timeout: 20_000});
    fixture('http_fixture.php', 'setup');
    const data = JSON.parse(fixture('browser/release-workflows-fixture.php', 'seed'));
    const browser = await chromium.launch();
    try {
        const login = async role => {
            const context = await browser.newContext({baseURL: base.href});
            const page = await context.newPage();
            page.setDefaultTimeout(15_000);
            await page.goto('login.php');
            await page.locator('#username').fill('http-' + role + '-' + suffix);
            await page.locator('#password').fill('HttpTestPassword!123');
            await Promise.all([
                page.waitForURL('**/verify_2fa.php'),
                page.getByRole('button', {name: 'Sign In', exact: true}).click({noWaitAfter: true}),
            ]);
            await page.locator('#authentication_code').fill('ABCD-EFGH-JKLM');
            await page.getByRole('button', {name: 'Verify', exact: true}).click();
            await page.waitForURL('**/dashboard.php');
            return page;
        };

        const reviewer = await login('reviewer');
        assert.equal((await reviewer.goto('add_inquiry.php')).status(), 403);

        const editor = await login('editor');
        const planning = '#upcoming-engagements li:has(a.record-link[href="view_engagement.php?id=' + data.planning + '"])';
        const venueLink = planning + ' .dashboard-readiness-links a[href$="#event_address_line_1"]';
        await reviewer.goto('dashboard.php');
        assert.match(await reviewer.locator(planning + ' .dashboard-readiness-links a').first().getAttribute('href'), /^view_engagement/);
        for (const id of ['engagement-overview', 'engagement-contacts', 'engagement-presentations']) {
            await reviewer.locator(planning + ' a[href$="#' + id + '"]').click();
            await reviewer.locator('#' + id).waitFor();
            await reviewer.waitForFunction(id => {
                const shell = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--account-shell-height')) || 0;
                const top = document.getElementById(id).getBoundingClientRect().top;
                return top >= shell && top < innerHeight;
            }, id);
            assert.ok(await reviewer.locator('#' + id).evaluate(pane => {
                const style = getComputedStyle(pane);
                return style.outlineStyle === 'solid' && style.outlineWidth === '3px'
                    && (pane.getAttribute('role') !== 'tabpanel' || parseFloat(style.outlineOffset) < 0);
            }), id + ' should show a visible readiness outline');
            await reviewer.goto('dashboard.php');
        }
        await reviewer.goto('view_engagement.php?id=' + data.event + '&mode=event-day');
        assert.equal(await reviewer.getByRole('link', {name:'Record Attendance'}).count(), 0);
        assert.equal(await reviewer.getByRole('link', {name:'Add Expense'}).count(), 0);
        for (const width of [1440, 390]) {
            await editor.setViewportSize({width, height:900});
            await editor.goto('dashboard.php');
            const issue = editor.locator(venueLink);
            for (const panel of ['#upcoming-engagements', '#event-readiness']) {
                assert.equal(await editor.locator(panel + ' .dashboard-readiness-links > span').first().textContent(), 'Still needed:');
            }
            for (const dark of [true, false]) {
                await editor.mouse.move(0, 0);
                await editor.evaluate(dark => document.documentElement.classList.toggle('dark-mode', dark), dark);
                await issue.scrollIntoViewIfNeeded();
                const resting = await issue.evaluate(el => getComputedStyle(el).color);
                assert.equal(await issue.evaluate(el => getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)');
                const bounds = await issue.boundingBox();
                await issue.hover();
                await editor.waitForFunction(({selector, resting}) => {
                    const style = getComputedStyle(document.querySelector(selector));
                    return style.color !== resting && style.backgroundColor !== 'rgba(0, 0, 0, 0)';
                }, {selector: venueLink, resting});
                assert.deepEqual(await issue.boundingBox(), bounds);
            }
            for (const [id, section] of [
                ['event_address_line_1', '.engagement-location-section'],
                ['engagement-contact-selector', '#engagement-contact-selector'],
                ['presentations-container', '#presentations-container'],
            ]) {
                await editor.locator(planning + ' .dashboard-readiness-links a[href$="#' + id + '"]').click();
                await editor.waitForURL('**/edit_engagement.php?*#' + id);
                const gap = await editor.locator(section).evaluate(async pane => {
                    await document.fonts.ready;
                    return pane.getBoundingClientRect().top - document.querySelector('[data-sticky-toolbar]').getBoundingClientRect().bottom;
                });
                assert.ok(gap > 0 && gap < 48, id + ' pane gap at ' + width + 'px was ' + gap);
                await editor.goto('dashboard.php');
            }
            await editor.locator('#upcoming-engagements a.dashboard-event-day[href*="id='+data.event+'&"]').click();
            await editor.getByRole('heading',{name:'Presentation Schedule'}).waitFor();
            assert.equal(await editor.locator('#engagement-overview a[href^="tel:"]').getAttribute('href'), 'tel:+13125550117');
            assert.match(await editor.getByRole('link',{name:'Get Directions'}).getAttribute('href'), /123%20Main%20Street/);
            const checkEventDayColumns = async () => {
                const [schedule, contacts, after] = await editor.locator('.event-day-layout .engagement-card')
                    .evaluateAll(cards => cards.map(card => card.getBoundingClientRect().toJSON()));
                if (width === 390) {
                    assert.ok(schedule.bottom < contacts.top && contacts.bottom < after.top);
                } else {
                    assert.ok(schedule.right < contacts.left);
                    // Nested grid tracks can round differently by a fraction of a CSS pixel.
                    assert.ok(Math.abs(schedule.top - contacts.top) < 0.1);
                    assert.ok(Math.abs(schedule.bottom - after.bottom) < 0.1);
                }
            };
            await checkEventDayColumns();
            await editor.locator('.presentation-resources summary').click();
            await editor.locator('.presentation-view-qr-button img').first().waitFor();
            await checkEventDayColumns();
            assert.ok(await editor.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            const fav = editor.getByRole('button', {name:'Favorite Record'});
            if (width===1440) await fav.click();
            assert.equal(await fav.getAttribute('aria-pressed'), 'true');
            await editor.getByRole('link',{name:'Record Attendance'}).click();
            await editor.waitForURL('**/edit_engagement.php?*#actual_attendance_1');
            await editor.locator('#actual_attendance_1').waitFor();
        }
        await editor.goto('search.php');
        await editor.locator('[data-record-list=favorites] a').filter({hasText:'Community Gathering'}).waitFor();
        await editor.getByRole('button',{name:'Clear Recent Records'}).click();
        await editor.getByText('No recently viewed records').waitFor();
        await editor.locator('[data-record-list=favorites] button').click();
        await editor.getByText(/Select ☆ Favorite/).waitFor();
        await editor.goto('search.php?q='+suffix);
        await editor.locator('#results-connections').waitFor();
        await editor.locator('#results-organizations').waitFor();
        await editor.setViewportSize({width:1440,height:900});
        t.diagnostic('Event day, readiness, record shortcuts and cross-workspace search passed.');
        const organizationURL = 'view_organization.php?id=' + data.church;
        const contactURL = 'view_contact.php?id=' + data.contact;
        await reviewer.goto(contactURL);
        const readOnly = reviewer.locator('#relationship-briefing');
        assert.match(await readOnly.innerText(), /Community Outreach Workshop/);
        assert.doesNotMatch(await readOnly.textContent(), /MessageMonkey|resources for new volunteers|Workshop materials for our volunteer team/);
        for (const [url, width, dark] of [[organizationURL, 1200, false], [contactURL, 1200, true], [contactURL, 390, false]]) {
            await editor.setViewportSize({width, height: 950});
            await editor.goto(url);
            await editor.evaluate(dark => document.documentElement.classList.toggle('dark-mode', dark), dark);
            const briefing = editor.locator('#relationship-briefing');
            const history = briefing.locator('.briefing-history');
            assert.equal(await history.locator('ol').isVisible(), false);
            await history.locator('summary').click();
            await editor.evaluate(() => document.fonts.ready);
            assert.equal(await briefing.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().right <= innerWidth), true);
            const datesTop = await briefing.locator('.briefing-facts dd span')
                .evaluateAll(nodes => nodes.map(el => el.getBoundingClientRect().top));
            assert.equal(new Set(datesTop).size, width === 390 ? 3 : 1, 'Align the dates in each row of briefing facts');
            assert.equal(await briefing.locator('.briefing-facts a[href*="task_id=' + data.promise + '"]').count(), 1);
            const dates = await history.locator('time').evaluateAll(nodes => nodes.map(el => el.dateTime));
            assert.deepEqual(dates, [...dates].sort().reverse());
            if (url === organizationURL) {
                assert.match(await briefing.innerText(), /4 Past Engagements/);
                assert.doesNotMatch(await briefing.textContent(), /MessageMonkey/);
                await history.locator('a[href$="#chron-log-entry-' + data.note + '"]').click();
                await editor.locator('#chron-log-entry-' + data.note + ':target').waitFor();
            } else {
                assert.match(await briefing.innerText(), /1 Past Engagement/);
                assert.match(await history.innerText(), /Workshop materials for our volunteer team/);
                assert.doesNotMatch(await briefing.textContent(), /Private message body/);
                assert.equal(await history.locator('a[href*="tab=notes#note-"]').count(), 1);
                await briefing.locator('.briefing-facts a[href*="task_id="]').click();
                await editor.waitForURL('**/tasks.php?*task_id=' + data.promise);
                assert.match(await editor.locator('body').innerText(), /Send the revised workshop guide/);
            }
        }
        await editor.setViewportSize({width:1440,height:900});
        t.diagnostic('Organization and contact briefings, history links, mobile layout and role limits passed.');
        await editor.goto('add_inquiry.php');
        const title = 'Browser Engagement ' + suffix;
        await editor.locator('#inquiry-title').fill(title);
        await editor.locator('#inquiry-organization').selectOption(String(data.organization));
        await editor.locator('#inquiry-summary').fill('Initial booking request.');
        await editor.locator('#preferred-start-display').fill('07/17/2098');
        await editor.locator('#preferred-end-display').fill('07/18/2098');
        await editor.getByRole('button', {name: 'Create Inquiry', exact: true}).click();
        await editor.waitForURL('**/view_inquiry.php?id=*');
        const inquiryUrl = editor.url();
        await editor.getByRole('link', {name: 'Convert to Engagement'}).click();
        await editor.getByRole('button', {name: /^Book Engagement/}).click();
        await editor.getByRole('dialog').getByRole('button', {name: /^Book Engagement/}).click();
        await editor.waitForURL('**/view_engagement.php?id=*');
        const engagementUrl = new URL(editor.url());
        await editor.reload();
        await editor.getByRole('heading', {name: title, exact: true}).waitFor();
        await editor.goto(inquiryUrl);
        assert.equal(new URL(await editor.getByRole('link', {name: 'Open Engagement'}).getAttribute('href'), base).href, engagementUrl.href);

        t.diagnostic('Inquiry created, converted, and linked back to the booked source.');
        const editUrl = 'edit_engagement.php' + engagementUrl.search;
        await reviewer.goto(editUrl);
        assert.notEqual(new URL(reviewer.url()).pathname, '/edit_engagement.php');
        await editor.goto(editUrl);
        const updatedTitle = title + ' Restored';
        await editor.locator('#event_title').fill(updatedTitle);
        await editor.locator('.form-draft-panel > summary').click();
        await editor.getByRole('button', {name: 'Save Draft', exact: true}).click();
        await editor.reload();
        assert.equal(await editor.locator('#event_title').inputValue(), title);
        await editor.locator('.form-draft-panel > summary').click();
        await editor.getByRole('button', {name: 'Restore Draft', exact: true}).click();
        await editor.waitForFunction(() => document.querySelector('.form-draft-panel [role=status]').textContent.startsWith('Draft restored'));
        assert.equal(await editor.locator('#event_title').inputValue(), updatedTitle);
        await editor.getByRole('button', {name: 'Save Changes', exact: true}).click();
        await editor.waitForURL('**/engagements.php');
        await editor.goto(engagementUrl.href);
        await editor.getByRole('heading', {name: updatedTitle, exact: true}).waitFor();

        t.diagnostic('Engagement draft restored, saved, and reloaded as an editor.');
        const sendUrl = 'audience.php?view=campaign-send&id=' + data.campaign;
        await reviewer.goto(sendUrl);
        assert.equal(await reviewer.locator('[data-campaign-dispatch-submit]:enabled').count(), 0);
        await editor.goto(sendUrl);
        const reviewError = editor.locator('.campaign-send-review [role=alert]');
        if (await reviewError.count()) throw new Error(await reviewError.innerText());
        await editor.getByRole('link', {name: 'Preview Your Recipients'}).click();
        await editor.locator('#campaign-send-recipients').getByText(data.recipient, {exact: true}).waitFor();
        await editor.getByRole('button', {name: 'Close Recipient Preview'}).click();
        await editor.getByRole('button', {name: 'Send Now', exact: true}).click();
        await editor.locator('#campaign-send-confirm').getByRole('button', {name: 'Send Now', exact: true}).click();
        await editor.waitForURL('**/audience.php?view=campaign-delivery&id=' + data.campaign);
        await editor.reload();
        await editor.getByRole('heading', {name: 'Your Email Is on Its Way', exact: true}).waitFor();
        fixture('browser/release-workflows-fixture.php', 'dispatch');
        await editor.reload();
        await editor.getByRole('heading', {name: 'Email Processing Complete', exact: true}).waitFor();
        t.diagnostic('Campaign reviewed, queued, and completed by the simulated provider.');

        const admin = await login('admin');
        const backupPosts = [];
        await admin.route('**/database_maintenance.php', route => {
            if (route.request().method() !== 'POST') return route.continue();
            backupPosts.push(route.request().postData());
            return route.fulfill({status:403, contentType:'application/json', body:JSON.stringify({error:'Fixture rejected the confirmation code.'})});
        });
        for (const width of [1440, 768, 390]) {
            await admin.setViewportSize({width, height:900});
            await admin.goto('database_maintenance.php');
            const create = admin.getByRole('button', {name:'Create Encrypted Backup', exact:true});
            const dialog = admin.getByRole('dialog', {name:'Confirm Backup Creation'});
            await create.click();
            assert.equal(await dialog.isVisible(), false, 'Password validation precedes the dialog.');
            await admin.locator('#backup_admin_password').fill('FixturePassword!123');
            await admin.locator('#backup_password').fill('FixtureBackupPassword!123');
            await admin.locator('#backup_password_confirmation').fill('FixtureBackupPassword!123');
            await create.click();
            await dialog.waitFor();
            assert.equal(await admin.locator('#backup_admin_code').evaluate(e => document.activeElement === e), true);
            const box = await dialog.boundingBox();
            assert.ok(box.x >= 0 && box.x + box.width <= width, 'Dialog fits the viewport.');
            await dialog.getByRole('button', {name:'Verify and Create Backup'}).click();
            assert.equal(await dialog.isVisible(), true, 'An empty code must keep the dialog open.');
            await admin.locator('#backup_admin_code').fill('123456');
            await admin.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden'});
            assert.equal(await admin.locator('#backup_admin_code').inputValue(), '');
            assert.equal(await admin.locator('#backup_password').inputValue(), 'FixtureBackupPassword!123');
            await create.click();
            await dialog.getByRole('button', {name:'Cancel', exact:true}).click();
            await dialog.waitFor({state:'hidden'});
            assert.equal(backupPosts.length, 0, 'Cancel and Escape do not submit a backup.');
        }
        await admin.getByRole('button', {name:'Create Encrypted Backup', exact:true}).click();
        await admin.locator('#backup_admin_code').fill('ABCD-EFGH-JKLM');
        const rejected = admin.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/database_maintenance.php'));
        await admin.getByRole('button', {name:'Verify and Create Backup'}).click();
        await rejected;
        await admin.getByText('Fixture rejected the confirmation code.', {exact:true}).waitFor();
        assert.equal(backupPosts.length, 1);
        assert.match(backupPosts[0], /ABCD-EFGH-JKLM/);
        assert.equal(await admin.locator('#backup_admin_code').inputValue(), '');
        t.diagnostic('Backup code dialog validates, cancels, and submits once across desktop, unfolded, and phone widths.');
    } finally {
        await browser.close();
    }
});
