'use strict';
const assert = require('node:assert/strict'), fs = require('node:fs'), path = require('node:path'), {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
(async () => {
    const browser = await chromium.launch({headless: true});let checks = 0;
    try {
        for (const width of [1360, 390]) for (const dark of [false, true]) {
            const page = await browser.newPage({viewport: {width, height: 1040}}), errors = [], requests = [];
            const created = new Map([['news', {id: 12, name: 'news'}]]);let nextId = 100;
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(value => localStorage.setItem('theme', value ? 'dark' : 'light'), dark);
            await page.route('https://import.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname === '/audience.php' && route.request().method() === 'POST') {
                    const values = Array.from(route.request().postData().matchAll(/name="([^"]+)"\r\n\r\n([\s\S]*?)(?=\r\n--)/g), match => [match[1], match[2]]);
                    const payload = new URLSearchParams(values);requests.push(payload);
                    assert.equal(payload.get('action'), 'create_import_tag');assert.equal(payload.get('csrf_token'), 'fixture-csrf');assert.equal(payload.get('id'), '96');
                    const name = payload.get('name').trim();
                    if (name === 'Unavailable tag') return route.fulfill({status: 422, json: {error: 'This tag is archived. Restore it before assigning it.'}});
                    if (!created.has(name.toLowerCase())) created.set(name.toLowerCase(), {id: nextId++, name});
                    return route.fulfill({json: {tag: created.get(name.toLowerCase())}});
                }
                if (url.pathname === '/audience.php') return route.fulfill({contentType: 'text/html', body: execFileSync('php', ['tests/browser/audience-import-tagging-fixture.php', url.searchParams.has('empty') ? 'empty' : 'normal'], {cwd: root, encoding: 'utf8'})});
                const file = path.join(root, 'src', url.pathname);
                return fs.existsSync(file) && fs.statSync(file).isFile() ? route.fulfill({body: fs.readFileSync(file), contentType: file.endsWith('.css') ? 'text/css' : file.endsWith('.js') ? 'text/javascript' : 'image/svg+xml'}) : route.fulfill({status: 404, body: ''});
            });
            await page.goto('https://import.test/audience.php?view=import&step=tag');
            const form = page.locator('.audience-import-wizard'), search = page.getByRole('searchbox', {name: 'Find a Tag'});
            const tagCount = page.locator('[data-import-tag-count]'), groupCount = page.locator('[data-import-group-count]');
            const dialog = page.getByRole('dialog', {name: 'Create Tag'}), create = page.locator('[data-import-create-tag]');
            const createTag = async name => {
                await create.click();await dialog.getByRole('textbox', {name: 'Tag Name'}).fill(name);
                await dialog.getByRole('button', {name: 'Create Tag', exact: true}).click();
                await dialog.waitFor({state: 'hidden'});
            };
            await search.waitFor();assert.equal(await tagCount.textContent(), '4 selected');assert.equal(await groupCount.textContent(), '0 selected');assert.equal(await page.locator('.import-selected-tags button').count(), 4);checks += 3;
            assert.equal(await page.evaluate(() => document.scrollingElement.scrollWidth > innerWidth), false);checks++;
            await search.fill('donor');assert.equal(await page.locator('[data-import-tag-option]:visible').count(), 6);assert.equal(await form.evaluate(node => new FormData(node).getAll('tag_ids[]').length), 4);checks += 2;
            await page.getByRole('button', {name: 'Remove news Tag', exact: true}).click();assert.equal(await tagCount.textContent(), '3 selected');assert.equal(await form.evaluate(node => new FormData(node).getAll('tag_ids[]').includes('12')), false);checks += 2;
            await search.fill('does not exist');assert.equal(await page.getByText('No tags match your search.').isVisible(), true);assert.equal(await form.evaluate(node => new FormData(node).getAll('tag_ids[]').length), 3);checks += 2;
            await search.fill('');const sms = page.getByRole('checkbox', {name: 'SMS', exact: true});await sms.focus();await page.keyboard.press('Space');assert.equal(await tagCount.textContent(), '4 selected');checks++;
            await page.getByRole('checkbox', {name: 'News Alerts', exact: true}).check();assert.equal(await groupCount.textContent(), '1 selected');checks++;

            await create.click();assert.equal(await dialog.getByRole('textbox', {name: 'Tag Name'}).evaluate(node => node === document.activeElement), true);checks++;
            await dialog.getByRole('textbox', {name: 'Tag Name'}).fill('Cancelled tag');await dialog.getByRole('button', {name: 'Cancel', exact: true}).click();
            assert.equal(requests.length, 0);assert.equal(await tagCount.textContent(), '4 selected');checks += 2;
            await create.click();await page.keyboard.press('Escape');assert.equal(await dialog.isVisible(), false);checks++;
            await search.fill('no matching tag');await createTag('First new tag');
            assert.equal(await page.getByRole('checkbox', {name: 'First new tag', exact: true}).isChecked(), true);
            assert.equal(await search.inputValue(), '');assert.equal(await tagCount.textContent(), '5 selected');checks += 3;
            await createTag('Second "quoted" <tag>');
            assert.equal(await page.getByRole('checkbox', {name: 'Second "quoted" <tag>', exact: true}).isChecked(), true);
            assert.equal(await tagCount.textContent(), '6 selected');assert.equal(await groupCount.textContent(), '1 selected');
            assert.equal(requests.at(-1).getAll('tag_ids[]').includes('100'), true);assert.deepEqual(requests.at(-1).getAll('group_ids[]'), ['4']);checks += 5;
            await createTag('NEWS');assert.equal(await page.getByRole('checkbox', {name: 'news', exact: true}).isChecked(), true);assert.equal(await tagCount.textContent(), '7 selected');checks += 2;
            await createTag('First new tag');assert.equal(await page.getByRole('checkbox', {name: 'First new tag', exact: true}).count(), 1);assert.equal(await tagCount.textContent(), '7 selected');checks += 2;
            await create.click();await dialog.getByRole('textbox', {name: 'Tag Name'}).fill('Unavailable tag');await dialog.getByRole('button', {name: 'Create Tag', exact: true}).click();
            await dialog.getByRole('alert').waitFor();assert.match(await dialog.getByRole('alert').textContent(), /archived/);assert.equal(await tagCount.textContent(), '7 selected');assert.equal(await dialog.getByRole('textbox', {name: 'Tag Name'}).inputValue(), 'Unavailable tag');checks += 3;
            assert.equal(await dialog.evaluate(node => node.scrollWidth > node.clientWidth), false);checks++;
            if (width === 1360 && dark) {
                fs.mkdirSync(path.join(root, 'output/ui'), {recursive: true});
                await page.screenshot({path: path.join(root, 'output/ui/import-create-tag-dialog.png')});
            }
            await dialog.getByRole('button', {name: 'Cancel', exact: true}).click();
            await page.getByRole('button', {name: 'Continue', exact: true}).click();const data = await page.evaluate(() => window.fixtureSubmittedData);
            assert.deepEqual(data.filter(([name]) => name === 'tag_ids[]').map(([,value]) => Number(value)).sort((a,b) => a-b), [8,12,13,17,18,100,101]);
            assert.deepEqual(data.filter(([name]) => name === 'group_ids[]').map(([,value]) => value), ['4']);assert.equal(data.some(([name]) => name === 'name'), false);checks += 3;
            if (width === 1360 && dark) await page.screenshot({path: path.join(root, 'output/ui/import-created-tags-selected.png'), fullPage: true});

            await page.goto('https://import.test/audience.php?empty=1');
            assert.equal(await page.getByText('No tags yet. Create a tag to select it for this import.').isVisible(), true);
            assert.equal(await page.getByText('No groups available. You can add them after import.').isVisible(), true);checks += 2;
            await createTag('First catalog tag');assert.equal(await page.getByRole('checkbox', {name: 'First catalog tag'}).isChecked(), true);assert.equal(await tagCount.textContent(), '1 selected');
            assert.equal(await page.locator('[data-import-no-tags]').isVisible(), false);assert.deepEqual(errors, []);checks += 4;
            await page.close();
        }
        console.log('Import tagging: ' + checks + ' browser checks passed (multiple popup creations, duplicates, errors, preserved selections, keyboard, themes, mobile and empty catalogs).');
    } finally {await browser.close();}
})().catch(error => {console.error(error);process.exitCode = 1;});
