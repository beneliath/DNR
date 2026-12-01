'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const {execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const origin = 'https://dropdown-scroll.test';
const fixture = (name, ...args) => execFileSync('php', ['tests/browser/' + name, ...args], {cwd: root, encoding: 'utf8'});
const pages = {
    '/audience.php': fixture('audience-segment-actions-fixture.php', 'editor', 'active', 'locked', '27'),
    '/index.php': fixture('new-engagement-location-fixture.php', '0')
        .replace('<main class="container">', '<div style="height:420px"></div><main class="container">')
        .replace('</main>', '</main><div style="height:1200px"></div>'),
};

async function openPage(browser, url) {
    const page = await browser.newPage({viewport: {width: 1440, height: 800}});
    page.setDefaultTimeout(5000);
    await page.route(origin + '/**', route => {
        const {pathname} = new URL(route.request().url());
        if (Object.hasOwn(pages, pathname)) return route.fulfill({contentType: 'text/html', body: pages[pathname]});
        const file = path.join(root, 'src', pathname);
        if (pathname.startsWith('/assets/') && fs.existsSync(file)) return route.fulfill({path: file});
        return route.fulfill({status: 404, body: ''});
    });
    await page.goto(origin + url);
    await page.evaluate(() => scrollTo(0, 450));
    return page;
}

const scrollOffsets = page => page.evaluate(() => ({
    viewport: scrollY,
    body: document.body.scrollTop,
    dialog: document.querySelector('dialog:modal')?.scrollTop ?? null,
}));

async function wheel(page, delta) {
    await page.mouse.wheel(0, delta);
    await page.waitForTimeout(180);
}

async function verifyListScroll(page, list) {
    assert.ok(await list.evaluate(element => element.scrollHeight > element.clientHeight));
    await list.evaluate(element => { element.scrollTop = 0; });
    await page.mouse.move(2, 2);
    await list.hover();
    const before = await scrollOffsets(page);
    await wheel(page, 140);
    assert.ok(await list.evaluate(element => element.scrollTop > 0), 'wheel scrolls through the options');
    assert.deepEqual(await scrollOffsets(page), before);

    for (const delta of [-480, 480]) {
        await list.evaluate((element, delta) => { element.scrollTop = delta < 0 ? 0 : element.scrollHeight; }, delta);
        await page.mouse.move(2, 2);
        await list.hover();
        const before = await scrollOffsets(page);
        await wheel(page, delta);
        assert.equal(await list.isVisible(), true, 'the dropdown stays open at its scroll boundary');
        assert.deepEqual(await scrollOffsets(page), before, 'wheel movement stays inside the dropdown');
    }
}

for (const engine of (process.env.DNR_BROWSER_ENGINES || 'chromium').split(',')) {
    test(`${engine} contains wheel scrolling in dropdowns and dialogs`, async t => {
        const browser = await engines[engine].launch();
        try {
            await t.test('MessageMonkey Segment Builder selection and dropdown scrolling', async () => {
                const page = await openPage(browser, '/audience.php?view=segments');
                try {
                    await page.getByRole('button', {name: 'Create Segment', exact: true}).click();
                    const dialog = page.locator('#segment-builder');
                    await dialog.locator('.segment-dialog-body').evaluate(body => { body.style.minHeight = '850px'; });
                    assert.ok(await dialog.evaluate(element => element.scrollHeight > element.clientHeight));
                    const field = dialog.getByRole('combobox', {name: 'Filter Field', exact: true}).first();
                    const value = dialog.getByRole('combobox', {name: 'Condition Value', exact: true});
                    await value.selectOption('unsubscribed');
                    await field.click();
                    const list = dialog.getByRole('listbox', {name: 'Filter Fields'});
                    const selected = list.getByRole('option', {selected: true});
                    const selectedId = await selected.getAttribute('id');
                    assert.equal(await selected.textContent(), 'Email Subscription Status');
                    assert.equal(await field.getAttribute('aria-activedescendant'), selectedId);
                    await field.press('ArrowDown');
                    assert.notEqual(await field.getAttribute('aria-activedescendant'), selectedId);
                    assert.equal(await selected.getAttribute('id'), selectedId);
                    await field.press('Escape');
                    await list.waitFor({state: 'hidden'});

                    await field.click();
                    await field.press('Enter');
                    await list.waitFor({state: 'hidden'});
                    assert.equal(await value.inputValue(), 'unsubscribed');
                    await field.click();
                    await verifyListScroll(page, list);

                    await field.fill('Tags');
                    await dialog.getByRole('option', {name: 'Tags', exact: true}).click();
                    await dialog.getByText('Choose Values', {exact: true}).click();
                    await verifyListScroll(page, dialog.locator('.rule-membership-options'));
                } finally {
                    await page.close();
                }
            });

            await t.test('MOED country and state lists', async () => {
                const page = await openPage(browser, '/index.php');
                try {
                    await page.locator('[data-address-country-toggle]').click();
                    await verifyListScroll(page, page.locator('[data-address-country-menu]'));
                    await page.getByRole('option', {name: /United States/}).click();
                    await page.locator('[data-address-region-toggle]').click();
                    await verifyListScroll(page, page.locator('[data-address-region-menu]'));
                } finally {
                    await page.close();
                }
            });

            await t.test('MOED desktop account scroll position while a modal is open', async () => {
                const page = await openPage(browser, '/index.php');
                try {
                    const saved = await page.evaluate(() => {
                        document.body.classList.add('has-app-shell', 'account-context-active');
                        document.body.scrollTop = 450;
                        const saved = document.body.scrollTop;
                        const dialog = document.createElement('dialog');
                        dialog.style.cssText = 'width:400px;max-height:320px';
                        dialog.innerHTML = '<div style="height:900px"><button autofocus>Dialog control</button></div>';
                        document.body.append(dialog);
                        dialog.showModal();
                        return saved;
                    });
                    assert.equal(saved, 450);
                    await page.mouse.move(4, 200);
                    await wheel(page, 480);
                    assert.equal((await scrollOffsets(page)).body, saved);
                    const dialog = page.locator('dialog:modal');
                    await dialog.hover();
                    await wheel(page, 140);
                    const after = await scrollOffsets(page);
                    assert.ok(after.dialog > 0, 'the modal content can scroll');
                    assert.equal(after.body, saved);

                    await page.keyboard.press('Escape');
                    await dialog.waitFor({state: 'hidden'});
                    assert.equal((await scrollOffsets(page)).body, saved);
                    await page.mouse.move(4, 200);
                    await wheel(page, 140);
                    assert.ok((await scrollOffsets(page)).body > saved, 'the page scrolls again after closing the modal');
                } finally {
                    await page.close();
                }
            });
        } finally {
            await browser.close();
        }
    });
}
