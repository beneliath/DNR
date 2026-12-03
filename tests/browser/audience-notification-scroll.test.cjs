'use strict';
// Real workspace markup/assets; synthetic API records never touch account data.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..'), origin = 'http://notification-scroll.test';
const html = execFileSync('php', ['tests/browser/audience-home-fixture.php'], {cwd:root,encoding:'utf8'})
    .replace(/data-notification-scope="([^"]+)"/, '$& data-notification-endpoint="audience.php?api=notifications" data-notification-csrf="fixture-token" data-notification-page-ready="1"');

(async () => {
    const browser = await chromium.launch({headless:true});
    try {
        for (const width of [390, 1440]) for (const theme of ['light','dark']) {
            const context = await browser.newContext({viewport:{width,height:844}});
            const page = await context.newPage(), cleared = new Set(), batches = [], errors = [];
            const records = Array.from({length:675}, (_, i) => ({key:i.toString(16).padStart(64,'0'),
                label:'Export complete',description:`Scrolling fixture ${i+1} of 675`,time:'Dec 3, 2026, 3:30 PM',href:`audience.php?view=job&id=${i+1}`}));
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(theme => localStorage.setItem('theme',theme), theme);
            await page.route(origin+'/**', async route => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/assets/')) {
                    const file = path.resolve(root, 'src', '.'+url.pathname);
                    assert(file.startsWith(path.join(root,'src/assets')+path.sep));
                    if (!fs.existsSync(file)) return route.fulfill({status:404,body:''});
                    return route.fulfill({path:file,contentType:({'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml'})[path.extname(file)] || 'application/octet-stream'});
                }
                if (url.searchParams.get('api') === 'notifications') {
                    if (route.request().method() === 'POST') {
                        const form = new URLSearchParams(route.request().postData());
                        assert.equal(form.get('csrf_token'),'fixture-token');
                        const batch = JSON.parse(form.get('keys'));
                        assert(batch.length <= 500);
                        batches.push(batch.length);batch.forEach(key => cleared.add(key));
                    }
                    return route.fulfill({json:{items:records,cleared:[...cleared]}});
                }
                if (url.pathname === '/admin_unlock_status.php') return route.fulfill({json:{unlocked:false}});
                if (url.pathname === '/audience.php') return route.fulfill({contentType:'text/html',body:html});
                return route.fulfill({status:204,body:''});
            });
            await page.goto(origin+'/audience.php?view=home');
            await page.waitForFunction(() => document.querySelector('[data-notification-count]').textContent === '675');
            await page.locator('.audience-notification-trigger').click();
            const list = page.locator('[data-notification-list]');
            assert.equal(await list.locator('li:not([hidden])').count(),675);
            assert(await list.evaluate(node => node.scrollHeight > node.clientHeight && node.clientHeight > 0));
            const dismiss = page.getByRole('button',{name:'Dismiss All',exact:true});
            const before = await dismiss.boundingBox();
            await list.locator('li').last().scrollIntoViewIfNeeded();
            assert(await list.evaluate(node => node.scrollTop > 0));
            assert.deepEqual(await dismiss.boundingBox(),before,'Dismiss All stays visible at the bottom of a long list');
            const panel = await page.locator('#audience-notifications').boundingBox();
            assert(panel.x >= 0 && panel.x+panel.width <= width+1 && panel.y+panel.height <= 845,`Popover fits ${width}/${theme}: ${JSON.stringify(panel)}`);
            await dismiss.click();
            await page.waitForFunction(() => document.querySelector('[data-notification-count]').hidden);
            await page.waitForLoadState('networkidle');
            assert.equal(cleared.size,675);
            assert.deepEqual(batches,[500,175]);
            await page.evaluate(() => localStorage.clear());
            await page.reload();
            await page.waitForLoadState('networkidle');
            assert.equal(await page.locator('[data-notification-count]').isVisible(),false,'Server dismissals survive a reload without browser storage');
            await page.locator('.audience-notification-trigger').click();
            assert.equal(await page.getByText('You’re all caught up',{exact:true}).isVisible(),true);
            assert.deepEqual(errors,[]);
            await context.close();
        }
        console.log('Notification scrolling: 675 items, fixed Dismiss All, bounded saves and persisted reload passed on desktop/mobile in both themes.');
    } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1;});
