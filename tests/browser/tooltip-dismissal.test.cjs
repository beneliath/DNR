'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const {execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const origin = 'https://tooltip-dismissal.test';
const fixture = (name, ...args) => execFileSync('php', ['tests/browser/' + name, ...args], {cwd: root, encoding: 'utf8'});
const pages = {
    '/audience.php': fixture('audience-segment-actions-fixture.php', 'editor', 'active', 'locked'),
    '/engagements.php': fixture('engagement-cancel-fixture.php')
        .replace('</body>', '<script src="assets/js/page-actions.min.js"></script></body>'),
};

async function openPage(browser, pathname, touch) {
    const page = await browser.newPage({viewport: {width: 1440, height: 900}, hasTouch: touch});
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route(origin + '/**', route => {
        const {pathname} = new URL(route.request().url());
        if (Object.hasOwn(pages, pathname)) return route.fulfill({contentType: 'text/html', body: pages[pathname]});
        const file = path.join(root, 'src', pathname);
        if (pathname.startsWith('/assets/') && fs.existsSync(file)) return route.fulfill({path: file});
        return route.fulfill({status: 404, body: ''});
    });
    await page.goto(origin + pathname);
    return {page, errors};
}

async function tooltipVisible(icon, visible) {
    await icon.page().waitForFunction(({selector, visible}) => {
        const icon = document.querySelector(selector);
        const tip = document.getElementById(icon.getAttribute('aria-describedby'));
        const shown = tip ? tip.matches(':popover-open') : getComputedStyle(icon, '::after').opacity === '1';
        return shown === visible;
    }, {selector: await icon.evaluate(node => {
        node.setAttribute('data-tooltip-test', '');
        return '[data-tooltip-test]';
    }), visible});
}

for (const engine of (process.env.DNR_BROWSER_ENGINES || 'chromium').split(',')) {
    test(`${engine} dismisses action tooltips before dialogs and on restored focus`, async t => {
        const browser = await engines[engine].launch();
        try {
            for (const app of [
                {name: 'MessageMonkey', path: '/audience.php?view=segments', icon: '[data-segment-edit]', dialog: '#segment-builder'},
                {name: 'MOED', path: '/engagements.php', icon: '[data-cancel-engagement="11"]', dialog: '#engagement-cancel-dialog'},
            ]) for (const activation of ['mouse', 'Enter', 'Space', 'touch']) {
                await t.test(`${app.name} ${activation}`, async () => {
                    const {page, errors} = await openPage(browser, app.path, activation === 'touch');
                    try {
                        const icon = page.locator(app.icon).first(), dialog = page.locator(app.dialog);
                        await icon.evaluate(node => { node.setAttribute('data-tooltip-test', ''); });
                        await dialog.evaluate(dialog => {
                            const showModal = dialog.showModal;
                            dialog.showModal = function () {
                                const icon = document.querySelector('[data-tooltip-test]');
                                const tip = document.getElementById(icon.getAttribute('aria-describedby'));
                                window.tooltipAtDialogOpen = tip ? tip.matches(':popover-open') : getComputedStyle(icon, '::after').opacity !== '0';
                                return showModal.call(this);
                            };
                        });
                        if (activation === 'mouse') await icon.hover();
                        else await icon.focus();
                        await tooltipVisible(icon, true);
                        if (activation === 'mouse') await icon.click();
                        else if (activation === 'touch') await icon.tap();
                        else await icon.press(activation);
                        await dialog.waitFor({state: 'visible'});
                        assert.equal(await page.evaluate(() => window.tooltipAtDialogOpen), false, 'tooltip closes before showModal');
                        await tooltipVisible(icon, false);
                        await page.keyboard.press('Escape');
                        await dialog.waitFor({state: 'hidden'});
                        if (app.name === 'MOED' || ['Enter', 'Space'].includes(activation)) {
                            assert.equal(await icon.evaluate(node => document.activeElement === node), true, 'dialog restores action focus');
                        }
                        await page.waitForTimeout(200);
                        await tooltipVisible(icon, false);

                        // Deliberately revisiting an action must still reveal its help.
                        await icon.focus();
                        // WebKit on macOS uses Option+Tab to include buttons and links.
                        await page.keyboard.press(engine === 'webkit' ? 'Alt+Tab' : 'Tab');
                        await page.keyboard.press(engine === 'webkit' ? 'Alt+Shift+Tab' : 'Shift+Tab');
                        await tooltipVisible(icon, true);
                        await icon.press('Enter');
                        await dialog.waitFor({state: 'visible'});
                        await page.keyboard.press('Escape');
                        await dialog.waitFor({state: 'hidden'});
                        await tooltipVisible(icon, false);
                        if (activation !== 'touch') {
                            await page.mouse.move(1, 1);
                            await icon.hover();
                            await tooltipVisible(icon, true);
                        }
                        assert.deepEqual(errors, []);
                    } finally {
                        await page.close();
                    }
                });
            }
        } finally {
            await browser.close();
        }
    });
}
