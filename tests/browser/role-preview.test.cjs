'use strict';
// Exercise the rendered SuperAdmin shortcut without submitting a role change.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

(async () => {
    const markup = execFileSync('php', ['-r',
        'ob_start(); require "tests/header_scope_test.php"; ob_end_clean(); echo $admin_preview_markup;'
    ], {cwd: root, encoding: 'utf8'});
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 1000}});
        await page.route('**/*', route => route.abort());
        await page.setContent('<!doctype html><body>' + markup + '</body>');
        for (const sheet of ['style', 'modern']) await page.addStyleTag({path: path.join(root, 'src/assets/css/' + sheet + '.min.css')});
        await page.addScriptTag({path: path.join(root, 'src/assets/js/app-shell.min.js')});
        const heading = page.locator('#nav-administration');
        const trigger = page.locator('[data-preview-trigger]');
        const dialog = page.getByRole('dialog', {name: 'Preview Access'});
        const expanded = () => trigger.evaluate(node => node.parentElement.open);
        const original = await expanded();
        await heading.click();
        assert.equal(await expanded(), !original);
        assert.equal(await dialog.isVisible(), false);
        await heading.click({modifiers: ['Control']});
        assert.equal(await dialog.isVisible(), true);
        assert.equal(await expanded(), !original);
        await dialog.locator('select').selectOption('reviewer');
        await dialog.getByText('Cancel').click();
        await page.waitForFunction(() => document.activeElement.matches('[data-preview-trigger]'));
        await trigger.press('Control+Enter');
        assert.equal(await dialog.locator('select').inputValue(), 'admin');
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('#role-preview-dialog').open);
        await heading.evaluate(node => node.dispatchEvent(new MouseEvent('contextmenu', {ctrlKey: true, bubbles: true, cancelable: true})));
        assert.equal(await dialog.isVisible(), true);
        assert.equal(await expanded(), !original);
        console.log('Preview Access dialog and normal Administration navigation passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
