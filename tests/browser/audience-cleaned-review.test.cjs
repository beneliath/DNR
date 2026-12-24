'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.DNR_REVIEW_OUTPUT;

(async () => {
    if (output) fs.mkdirSync(output, {recursive:true});
    const browser = await chromium.launch({headless:true});
    try {
        for (const width of [390, 1518]) for (const theme of ['light','dark']) {
            const page = await browser.newPage({viewport:{width,height:1000}});
            const errors = [];
            page.setDefaultTimeout(5000);
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(theme => localStorage.setItem('theme',theme), theme);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== 'https://review.test' || route.request().method() !== 'GET') return route.abort();
                if (url.pathname === '/audience.php') {
                    const args = url.searchParams.get('view') === 'contact'
                        ? ['tests/browser/audience-tag-actions-fixture.php','editor','active','locked','2',
                            'fixture_review=1&fixture_timezone=America%2FChicago','','contact']
                        : ['tests/browser/audience-counts-fixture.php','fixture_role=admin&fixture_review=1&'+url.searchParams];
                    return route.fulfill({contentType:'text/html',body:execFileSync('php',args,{cwd:root})});
                }
                if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(root,'src',url.pathname)});
                return route.fulfill({status:404});
            });
            await page.goto('https://review.test/audience.php');
            const cleaned = page.locator('[data-audience-count="cleaned"]');
            if (!await cleaned.isVisible()) await page.getByRole('button',{name:'Audience Breakdown'}).click();
            assert.match(await cleaned.innerText(),/1 to review/);
            await cleaned.click();
            await page.getByRole('link',{name:'Review Next'}).waitFor();
            assert.equal(await page.getByRole('link',{name:'Review person-22@example.test'}).count(),1);
            if (output) await page.screenshot({path:path.join(output,`queue-${theme}-${width}.png`)});
            await page.getByRole('link',{name:'Review Next'}).click();
            const panel = page.locator('#cleaned-address-review');
            await panel.waitFor();
            assert(await panel.locator('h2').evaluate(el=>{
                const rect = el.getBoundingClientRect();
                return el.contains(document.elementFromPoint(rect.x+8,rect.y+rect.height/2));
            }), 'Sticky navigation leaves the review title visible');
            assert.equal(await page.locator('html').evaluate(node=>node.classList.contains('dark-mode')),theme==='dark');
            assert.match(await panel.innerText(),/December newsletter/);
            assert.match(await panel.innerText(),/Holiday greetings/);
            assert.equal(await panel.locator('[name="cleaning_id"]').inputValue(),'115');
            await panel.locator('summary').click();
            assert.match(await panel.innerText(),/550 5.1.1 <Unknown user>/);
            assert(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+1 && el.getBoundingClientRect().right<=innerWidth+1));
            if (output) await panel.screenshot({path:path.join(output,`panel-${theme}-${width}.png`)});
            await panel.getByRole('button',{name:'Review Subscription'}).click();
            const dialog = page.locator('#edit-marketing');
            await dialog.waitFor({state:'visible'});
            assert.equal(await dialog.locator('[name="cleaning_id"]').inputValue(),'115');
            for (const name of ['address_verified','email_consent']) {
                const box = dialog.locator(`input[name="${name}"]`);
                assert.equal(await box.isChecked(),false);
                await box.check();
            }
            await dialog.getByLabel('Permission Record').fill('Verified in person with permission.');
            assert(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await page.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden'});
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('Cleaned review list, profile evidence and verification dialog passed on desktop and mobile in both themes.');
    } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1;});
