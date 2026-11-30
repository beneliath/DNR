'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const test = require('node:test');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');

const script = path.resolve(__dirname, '../../src/assets/js/form-ux.min.js');

test('form validation clears resolved errors through ordinary browser events', async t => {
    const browser = await chromium.launch({headless: true});
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        async function load(markup) {
            await page.goto('about:blank');
            await page.setContent(markup);
            await page.addScriptTag({path: script});
        }

        await t.test('each correction updates the summary while unmet requirements remain visible', async () => {
            await load(`<form id="backup">
                <label for="password">New Backup Encryption Password</label>
                <p id="password-help">Use at least eight characters.</p>
                <input id="password" type="password" required minlength="8" aria-describedby="password-help">
                <label for="confirmation">Confirm Backup Encryption Password</label>
                <input id="confirmation" type="password" required minlength="8">
                <label for="account">Account</label>
                <select id="account" required><option value="">Choose an Account</option><option value="demo">Demo</option></select>
                <button>Save</button>
            </form>`);
            await page.getByRole('button', {name: 'Save'}).click();
            await page.locator('[data-client-errors]').waitFor();
            assert.equal(await page.locator('[data-client-errors] li').count(), 3);
            assert.equal(await page.evaluate(() => document.activeElement.id), 'password');
            await page.locator('#password').fill('short');
            assert.equal(await page.locator('[data-client-errors] li').count(), 3);
            assert.equal(await page.locator('#password').getAttribute('aria-invalid'), 'true');
            const message = await page.locator('#password').evaluate(field => field.validationMessage);
            assert.ok((await page.locator('[data-client-errors]').textContent()).includes(message));
            await page.locator('#password').fill('valid password');
            assert.equal(await page.locator('[data-client-errors] li').count(), 2);
            assert.equal(await page.locator('#password').getAttribute('aria-describedby'), 'password-help');
            assert.equal(await page.locator('#password').getAttribute('aria-invalid'), null);
            await page.locator('#confirmation').fill('valid password');
            assert.equal(await page.locator('[data-client-errors] li').count(), 1);
            await page.locator('#account').focus();
            await page.locator('#account').selectOption('demo');
            assert.equal(await page.locator('[data-client-errors], .form-field-error').count(), 0);
            assert.equal(await page.locator('[aria-invalid="true"]').count(), 0);
            assert.equal(await page.evaluate(() => document.activeElement.id), 'account');
        });

        await t.test('a related field can resolve a custom error without clearing another form', async () => {
            await load(`<form id="range">
                <label for="start">Start</label><input id="start" type="number" value="5">
                <label for="end">End</label><input id="end" type="number" value="3">
            </form><form id="other"><input id="other-value" required aria-label="Name"></form>`);
            await page.evaluate(() => {
                const start = document.getElementById('start');
                const end = document.getElementById('end');
                const validate = () => end.setCustomValidity(Number(end.value) < Number(start.value) ? 'End must follow start.' : '');
                start.addEventListener('input', validate);
                validate();
                document.getElementById('range').reportValidity();
                document.getElementById('other').reportValidity();
            });
            await page.locator('#other [data-client-errors]').waitFor();
            await page.locator('#start').fill('2');
            assert.equal(await page.locator('#range [data-client-errors], #range .form-field-error').count(), 0);
            assert.equal(await page.locator('#end').getAttribute('aria-invalid'), null);
            assert.equal(await page.locator('#other [data-client-errors] li').count(), 1);
        });

        await t.test('turning off a conditional field removes its validation errors', async () => {
            await load(`<form><label>Include details<input id="include" type="checkbox" checked></label>
                <fieldset id="details"><input id="detail" required aria-label="Details"></fieldset></form>`);
            await page.evaluate(() => {
                document.getElementById('include').addEventListener('change', event => {
                    document.getElementById('details').disabled = !event.target.checked;
                });
                document.querySelector('form').reportValidity();
            });
            await page.locator('[data-client-errors]').waitFor();
            await page.locator('#include').uncheck();
            assert.equal(await page.locator('[data-client-errors], .form-field-error').count(), 0);
            assert.equal(await page.locator('#detail').getAttribute('aria-invalid'), null);
        });

        await t.test('linked toolbar errors clear for controls associated with a form from outside it', async () => {
            await load(`<form id="record"></form><div data-sticky-toolbar>
                <button id="record-picker" type="button">Choose a Record</button>
                <select id="record-value" form="record" data-error-target="record-picker" required hidden aria-label="Record">
                    <option value=""></option><option value="one">One</option>
                </select></div>`);
            await page.locator('#record').evaluate(form => form.reportValidity());
            await page.locator('[data-client-errors]').waitFor();
            assert.equal(await page.locator('#record-picker').getAttribute('aria-invalid'), 'true');
            assert.equal(await page.locator('.form-field-error').count(), 0);
            await page.locator('#record-value').evaluate(field => {
                field.value = 'one';
                field.dispatchEvent(new Event('change', {bubbles: true}));
            });
            assert.equal(await page.locator('[data-client-errors]').count(), 0);
            assert.equal(await page.locator('#record-picker').getAttribute('aria-invalid'), null);
            assert.equal(await page.locator('#record-picker').getAttribute('aria-describedby'), null);
        });

        await t.test('valid submission clears errors before an async handler empties and disables fields', async () => {
            await load('<form><label>Password<input id="password" type="password" required></label><button>Save</button></form>');
            await page.evaluate(() => {
                document.querySelector('form').addEventListener('submit', event => {
                    event.preventDefault();
                    const field = document.getElementById('password');
                    field.value = '';
                    field.disabled = true;
                });
            });
            await page.getByRole('button', {name: 'Save'}).click();
            await page.locator('[data-client-errors]').waitFor();
            // Password managers and scripts can supply values without input/change events.
            await page.locator('#password').evaluate(field => { field.value = 'valid password'; });
            await page.getByRole('button', {name: 'Save'}).click();
            assert.equal(await page.locator('#password').isDisabled(), true);
            assert.equal(await page.locator('[data-client-errors], .form-field-error').count(), 0);
            assert.equal(await page.locator('#password').getAttribute('aria-invalid'), null);
        });

        await t.test('editing a valid field preserves a general server failure', async () => {
            await load(`<main><div class="error">The server could not save these changes.</div>
                <form><input aria-label="Name" required><button>Save</button></form></main>`);
            await page.locator('form').evaluate(form => form.addEventListener('submit', event => event.preventDefault()));
            await page.getByRole('textbox', {name: 'Name'}).fill('Updated');
            await page.getByRole('button', {name: 'Save'}).click();
            assert.equal(await page.locator('.error').textContent(), 'The server could not save these changes.');
        });
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});
