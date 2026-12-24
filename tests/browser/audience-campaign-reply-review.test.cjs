'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.DNR_REVIEW_OUTPUT;
const fixture = execFileSync('php', ['tests/browser/audience-mobile-inbox-fixture.php', 'campaign-review'], {cwd:root});

(async () => {
    if (output) fs.mkdirSync(output, {recursive:true});
    const browser = await chromium.launch({headless:true});
    try {
        for (const theme of ['dark','light']) for (const width of [1580,390]) {
            const page = await browser.newPage({viewport:{width,height:width===390?844:920}, reducedMotion:'reduce'});
            const errors = [], submissions = [];
            page.setDefaultTimeout(5000);
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(theme => localStorage.setItem('theme',theme), theme);
            await page.route('**/*', route => {
                const request = route.request(), url = new URL(request.url());
                if (url.origin !== 'https://review.test') return route.abort();
                if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(root,'src',url.pathname)});
                if (url.pathname === '/profile_picture.php') return route.fulfill({contentType:'image/svg+xml',
                    body:'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><circle fill="#5146ce" cx="20" cy="20" r="20"/><text fill="white" text-anchor="middle" x="20" y="25" font-family="system-ui" font-size="14">EU</text></svg>'});
                if (url.searchParams.has('inbox_api') || !request.isNavigationRequest()) return route.fulfill({json:{items:[],settings:{},presence:[]}});
                if (url.pathname !== '/audience.php') return route.fulfill({json:{unlocked:false}});
                if (request.method()==='POST') {
                    submissions.push(Object.fromEntries(new URLSearchParams(request.postData())));
                    return route.fulfill({status:204});
                }
                return route.fulfill({contentType:'text/html',body:fixture});
            });
            await page.goto('https://review.test/audience.php?view=inbox&status=review&thread=1');
            await page.evaluate(() => document.fonts.ready);
            assert.equal(await page.locator('html.dark-mode').count(),theme==='dark'?1:0);
            const match = page.getByRole('form',{name:'Suggested Connection'});
            const confirm = match.getByRole('button',{name:'Confirm & Link'});
            await confirm.waitFor();
            assert.match(await match.innerText(),/Jamie Rivera[\s\S]*December Newsletter[\s\S]*SPF passed · DMARC none · Sender unverified/);
            assert.equal(await page.getByText('Review Sender',{exact:true}).count(),0);
            assert.ok(await match.evaluate(el => el.scrollWidth<=el.clientWidth+1 && el.getBoundingClientRect().right<=innerWidth));
            assert.ok(await confirm.evaluate(el => el.getBoundingClientRect().bottom<=innerHeight));
            assert.equal(submissions.length,0);
            if (output) {
                const box = await page.locator('.inbox-conversation-heading').boundingBox();
                const message = await page.locator('#message-1').boundingBox();
                const clip = width===390 ? undefined : {x:box.x,y:box.y,width:box.width,height:message.y+message.height-box.y+18};
                await page.screenshot({path:path.join(output,'reply-'+theme+'-'+width+'.png'),clip});
            }
            await Promise.all([page.waitForRequest(req => req.method()==='POST' && req.postData()?.includes('inbox_confirm_campaign_reply')),confirm.click()]);
            assert.equal(submissions.length,1);
            const [post]=submissions;
            assert.equal(post.action,'inbox_confirm_campaign_reply');
            assert.ok(post.csrf_token);
            assert.deepEqual([post.thread_id,post.version,post.contact_id,post.recipient_id],['1','1','17','42']);
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('Campaign reply review passed in both themes on desktop and mobile.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
