'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

(async () => {
    const browser = await chromium.launch({headless: true});
    try {
        for (const [width, height] of [[320, 568], [390, 768], [1440, 900]]) {
            const page = await browser.newPage({viewport: {width, height}});
            page.setDefaultTimeout(5000);
            const posts = [], errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(() => localStorage.setItem('theme', 'dark'));
            await page.route('https://profile.test/**', route => {
                const request = route.request(), url = new URL(request.url());
                if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'src', url.pathname)});
                if (url.pathname !== '/audience.php') return route.fulfill({status: 404, body: ''});
                if (request.method() === 'POST') {
                    posts.push(new URLSearchParams(request.postData()));
                    return route.fulfill({contentType: 'text/html', body: '<p>Saved</p>'});
                }
                const body = execFileSync('php', ['tests/browser/audience-tag-actions-fixture.php', 'editor', 'active', 'locked', '20', '', '', 'contact'], {cwd: root});
                return route.fulfill({contentType: 'text/html', body});
            });
            await page.goto('https://profile.test/audience.php?view=contact&id=7');
            const trigger = page.locator('.person-add-tag'), panel = page.locator('#person-add-tag');
            const search = panel.getByRole('searchbox'), submit = panel.locator('button[type=submit]');
            await trigger.evaluate(button => button.scrollIntoView({block: 'center'}));
            await trigger.click();
            await search.waitFor();
            assert.ok(await submit.isDisabled());
            assert.ok(await panel.evaluate(p => p.scrollHeight <= p.clientHeight && p.getBoundingClientRect().bottom <= innerHeight),
                'Only the list scrolls, leaving the save button in view');
            await search.fill('prayer');
            await search.press('ArrowDown');
            await page.keyboard.press('Space');
            await search.fill('devotion');
            await panel.getByRole('checkbox', {name: 'Devotions'}).check();
            assert.equal(await submit.innerText(), 'Add 2 Tags');
            await search.fill('no matches');
            assert.ok(await panel.getByText('No matching tags').isVisible());
            assert.equal(posts.length, 0);
            await panel.getByRole('button', {name: 'Cancel'}).click();
            await panel.waitFor({state: 'hidden'});
            await trigger.click();
            await search.waitFor();
            assert.equal(await search.inputValue(), '');
            assert.ok(await submit.isDisabled());
            await panel.getByRole('checkbox', {name: 'Prayer team'}).check();
            await search.fill('devotion');
            await panel.getByRole('checkbox', {name: 'Devotions'}).check();
            await panel.getByLabel('New Tags').fill('One, with comma\nAnother\nDevotions');
            assert.equal(await submit.innerText(), 'Add 4 Tags');
            assert.ok(await panel.evaluate(p => p.scrollWidth <= p.clientWidth));
            await submit.click();
            await page.getByText('Saved', {exact: true}).waitFor();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].get('action'), 'save_profile_section');
            assert.equal(posts[0].get('section'), 'tags');
            assert.equal(posts[0].get('version'), '1');
            assert.deepEqual(posts[0].getAll('tag_ids[]'), ['9', '11']);
            assert.equal(posts[0].get('new_tags').replaceAll('\r', ''), 'One, with comma\nAnother\nDevotions');
            assert.deepEqual(errors, []);
            await page.close();
        }
        console.log('Contact tag selection, search, cancel, and single submission passed on desktop and mobile.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
