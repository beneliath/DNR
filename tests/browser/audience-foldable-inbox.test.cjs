'use strict';
// Safari's published Duo CSS viewports, including expanded/collapsed browser UI.
// https://webkit.org/blog/18486/webkit-features-for-safari-27-1/
// Real Inbox templates with synthetic records; no database or outgoing mail.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const render = state => execFileSync('php', ['tests/browser/audience-mobile-inbox-fixture.php', state], {cwd:root, encoding:'utf8'});
const views = {list:render(''), thread:render('thread')};
const poses = [[382,580,618], [594,368,406], [669,867,902], [951,585,620], [385,571,609]];
const settle = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

async function fits(page, selector) {
    const box = await page.locator(selector).boundingBox();
    const viewport = page.viewportSize();
    assert.ok(box && box.x >= 0 && box.y >= 0 && box.x + box.width <= viewport.width + 1
        && box.y + box.height <= viewport.height + 1, `${selector} fits ${JSON.stringify(viewport)}`);
}

(async () => {
    const browser = await webkit.launch({headless:true});
    let checks = 0;
    try {
        for (const theme of ['light','dark']) {
            const context = await browser.newContext({viewport:{width:382,height:580}, isMobile:true, hasTouch:true, reducedMotion:'reduce'});
            await context.addInitScript(theme => localStorage.setItem('theme', theme), theme);
            await context.route('https://foldable.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/assets/')) {
                    const file = path.join(root, 'src', url.pathname);
                    return fs.existsSync(file) ? route.fulfill({path:file}) : route.fulfill({status:404,body:''});
                }
                if (url.pathname === '/admin_unlock_status.php') return route.fulfill({json:{unlocked:false}});
                if (url.searchParams.has('inbox_api')) return route.fulfill({json:{items:[],settings:{}}});
                return route.fulfill({contentType:'text/html',body:views[url.searchParams.has('thread') ? 'thread' : 'list']});
            });
            const page = await context.newPage();
            page.setDefaultTimeout(5000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.goto('https://foldable.test/audience.php?view=inbox&thread=1');
            const editor = page.locator('.inbox-editor').first();
            await editor.fill('Keep this unsent reply while folding and rotating.');
            for (const [width,small,large] of poses) {
                for (const height of [small,large]) {
                    await page.setViewportSize({width,height});
                    await settle(page);
                    assert.equal(await page.locator('.inbox-list').isVisible(), false, 'conversation uses the single pane');
                    assert.equal(await page.getByRole('link',{name:'Back to messages'}).isVisible(), true, 'single-pane conversation retains its return path');
                    assert.equal(await editor.innerText(), 'Keep this unsent reply while folding and rotating.', 'resizing preserves the unsent reply');
                    assert.ok(await page.evaluate(() => document.scrollingElement.scrollWidth <= innerWidth + 1), 'no horizontal page overflow');
                    await page.locator('[data-mm-menu-open]').tap();
                    await fits(page, '#mm-mobile-menu');
                    await page.locator('[data-mm-menu-close]').tap();
                    assert.equal(await page.locator('[data-mm-menu-open]').evaluate(node => node === document.activeElement), true, 'menu returns focus to its opener');
                    checks++;
                }
            }
            // A dialog must remain reachable when the already-open screen folds.
            await page.setViewportSize({width:951,height:585});
            await page.getByRole('button',{name:'Forward Email',exact:true}).tap();
            for (const [width,height] of [[951,620],[669,867],[385,571],[594,368],[951,585]]) {
                await page.setViewportSize({width,height});
                await settle(page);
                await fits(page, 'dialog[open]');
            }
            await page.getByRole('dialog',{name:'Forward Email'}).getByRole('button',{name:'Cancel',exact:true}).tap();
            await page.waitForLoadState('networkidle');
            assert.deepEqual(errors, []);
            // WebKit reports the old document's cancelled status request as an
            // access error on unload. Check render/interaction errors before leaving.
            page.removeAllListeners('pageerror');
            await page.getByRole('link',{name:'Back to messages'}).tap();
            await page.waitForURL(url => !url.searchParams.has('thread'));
            await page.locator('.inbox-list').waitFor({state:'visible'});
            assert.equal(await page.locator('.inbox-list').isVisible(), true, 'return link actually opens the message list');
            assert.equal(new URL(page.url()).searchParams.has('thread'), false);
            await context.close();
        }
        console.log(`Foldable Inbox passed (${checks} light/dark layouts, retained replies, resized dialogs, and return navigation).`);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
