'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const {visualDifference} = require('./helpers/visual-difference.cjs');
const root = path.resolve(__dirname, '../..');

(async () => {
    const browser = await chromium.launch({headless: true});
    let checks = 0;
    try {
        for (const dark of [false, true]) for (const width of [390, 1440]) {
            const page = await browser.newPage({viewport: {width, height: 1000}});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme', dark ? 'dark' : 'light'), dark);
            await page.route('http://notes.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname === '/audience.php') return route.fulfill({contentType: 'text/html', body: execFileSync('php', ['tests/browser/audience-notes-fixture.php', url.searchParams.toString()], {cwd: root, encoding: 'utf8', maxBuffer: 16 * 1024 * 1024})});
                const file = path.join(root, 'src', url.pathname);
                return fs.existsSync(file) && fs.statSync(file).isFile() ? route.fulfill({body: fs.readFileSync(file), contentType: file.endsWith('.css') ? 'text/css' : /\.(m?js)$/.test(file) ? 'text/javascript' : 'image/svg+xml'}) : route.fulfill({status: 404, body: ''});
            });
            await page.goto('http://notes.test/audience.php?view=notes&per_page=10');
            if (width === 1440) {
                const link = page.locator('#audience-sidebar').getByRole('link', {name: 'Notes', exact: true});
                await link.hover();
                const tooltip = page.locator('#' + await link.getAttribute('aria-describedby'));
                await tooltip.waitFor({state: 'visible', timeout: 3000});
                assert.match(await tooltip.innerText(), /Search notes by keyword, connection name, email address, or author/);
                await page.mouse.move(width / 2, 10);
            }
            const notes = page.locator('.audience-notes');
            const bar = notes.locator('.mm-search-row');
            assert.equal(await bar.evaluate(element => getComputedStyle(element).borderBottomWidth), '0px', 'No divider below search and sort');
            const nav = page.getByRole('navigation', {name: 'Connection Notes Pages'});
            const label = notes.locator('.notes-compact-title');
            assert.equal(await label.isVisible(), false);
            assert.equal(await page.getByRole('heading', {name: 'Connection Notes'}).isVisible(), true);
            const firstNote = notes.locator('article').first();
            assert.equal(await notes.locator('article').count(), 10);
            assert.equal(await firstNote.getAttribute('data-note-id'), '27');
            assert.equal(await nav.getByRole('button', {name: 'Previous Page', exact: true}).isDisabled(), true);
            assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false, 'Long note text must wrap within mobile and desktop layouts');
            assert.equal(await firstNote.locator('.audience-notes-body').evaluate(element => getComputedStyle(element).whiteSpace), 'pre-wrap');
            assert.equal(await notes.locator('article').last().evaluate(element => getComputedStyle(element).borderBottomWidth), '0px', 'Pagination owns the bottom separator');
            assert.equal(await nav.evaluate(element => getComputedStyle(element).borderTopWidth), '1px');
            assert.equal(await firstNote.locator('a').getAttribute('href'), 'audience.php?view=contact&id=1&tab=notes');
            await page.evaluate(() => window.scrollTo(0, 650));
            await page.waitForFunction(() => window.scrollY > 500);
            const position = await page.evaluate(() => {
                const header = document.querySelector('.audience-page-heading');
                const stack = getComputedStyle(header).position === 'sticky'
                    ? header : document.querySelector('.audience-topbar');
                return Math.round(document.querySelector('.audience-notes .mm-search-row').getBoundingClientRect().top
                    - stack.getBoundingClientRect().bottom);
            });
            assert.ok(Math.abs(position) <= 1, 'Search should stay immediately below the visible navigation');
            await page.waitForSelector('.mm-search-row.is-pinned');
            assert.equal(await label.isVisible(), width === 1440);
            if (width === 1440) {
                const centers = await bar.locator('.notes-compact-title, input[type=search], button, label[for], select, .mm-clear-all')
                    .evaluateAll(elements => elements.map(e => { const r = e.getBoundingClientRect(); return r.y + r.height / 2; }));
                assert.ok(Math.max(...centers) - Math.min(...centers) < 2, 'All Notes controls share one line');
            }
            const box = await bar.boundingBox();
            const clip = {x: Math.ceil(box.x) + 5, y: Math.floor(box.y) - 2,
                width: Math.floor(box.width) - 10, height: Math.ceil(box.height) + 5};
            const list = notes.locator('.audience-notes-list');
            const paint = () => page.screenshot({clip, animations: 'disabled'});
            const normal = await paint();
            await list.evaluate(el => el.style.visibility = 'hidden');
            // Repainting rounded corners can shift a channel by one level. Check every pixel.
            assert.equal(await visualDifference(page, normal, await paint(), 1), 0,
                'List text must not bleed through the toolbar edges');
            await list.evaluate(el => el.style.visibility = '');
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.waitForSelector('.mm-search-row.is-pinned', {state: 'detached'});
            if (process.env.DNR_REVIEW_OUTPUT) {
                fs.mkdirSync(process.env.DNR_REVIEW_OUTPUT, {recursive: true});
                await page.screenshot({path: path.join(process.env.DNR_REVIEW_OUTPUT, `notes-${width}${dark ? '-dark' : ''}.png`)});
            }
            await notes.getByRole('combobox', {name: 'Sort By'}).selectOption('oldest');
            await page.waitForURL(url => url.searchParams.get('note_order') === 'oldest');
            assert.equal(await firstNote.getAttribute('data-note-id'), '1');
            assert.match(await firstNote.textContent(), /Archived/);
            await notes.getByRole('searchbox', {name: 'Search Connection Notes'}).fill('community event');
            await notes.getByRole('button', {name: 'Search', exact: true}).click();
            await page.waitForURL(url => url.searchParams.get('note_search') === 'community event');
            assert.equal(new URL(page.url()).searchParams.get('note_order'), 'oldest');
            await nav.getByRole('link', {name: 'Next Page', exact: true}).click();
            await page.waitForURL(url => url.searchParams.get('page') === '2');
            assert.equal(await nav.locator('.mm-pagination-range').textContent(), '11–20 of 27');
            assert.equal(new URL(page.url()).searchParams.get('note_search'), 'community event');
            await nav.getByRole('combobox', {name: 'Items Per Page'}).selectOption('25');
            await page.waitForURL(url => url.searchParams.get('per_page') === '25');
            assert.equal(await nav.locator('.mm-pagination-page').textContent(), '1 / 2');
            assert.equal(new URL(page.url()).searchParams.get('note_order'), 'oldest');
            await nav.getByRole('link', {name: 'Next Page', exact: true}).click();
            await page.waitForURL(url => url.searchParams.get('page') === '2');
            assert.equal(await notes.locator('article').count(), 2);
            assert.equal(await nav.getByRole('button', {name: 'Next Page', exact: true}).isDisabled(), true);
            await notes.getByRole('link', {name: 'Clear All'}).click();
            await page.waitForURL(url => !url.searchParams.has('note_search'));
            assert.equal(await notes.getByRole('searchbox').inputValue(), '');
            assert.equal(await notes.getByRole('combobox', {name: 'Sort By'}).inputValue(), 'newest');
            await notes.getByRole('searchbox').fill('missing');
            await notes.getByRole('button', {name: 'Search', exact: true}).click();
            await page.waitForURL(url => url.searchParams.get('note_search') === 'missing');
            assert.equal(await notes.locator('article').count(), 0);
            assert.equal(await nav.locator('.mm-pagination-range').textContent(), '0 of 0');
            assert.equal(await nav.locator('button:disabled').count(), 2);
            assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false);
            assert.deepEqual(errors, []);
            checks++;
            await page.close();
        }
        console.log(`Connection notes browser: ${checks} viewport/theme scenarios passed (search, sorting, paging, boundaries, wrapping, profile links).`);
    } finally {
        await browser.close();
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
