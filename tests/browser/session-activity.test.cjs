const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.clock.install({time:new Date('2026-12-13T12:00:00Z')});
        const requests = [];
        let limits = {remaining:241, maximum:1200};
        await page.route('**/*', route => {
            const request = route.request();
            if (request.url().endsWith('/a/sample/session_activity.php')) {
                const body = new URLSearchParams(request.postData());
                requests.push([request.method(), body.get('csrf_token'), body.get('activity')]);
                return route.fulfill({json:limits});
            }
            const config = JSON.stringify({...limits, csrf:'sample'});
            return route.fulfill({contentType:'text/html', body:
                '<meta name="session-limits" content=\'' + config + '\'><textarea>private draft</textarea>'});
        });
        await page.goto('https://moed.example.test/a/sample/editor.php');
        await page.addScriptTag({path:path.join(__dirname,'../../src/assets/js/session-activity.min.js')});
        const stay = page.getByRole('button', {name:'Stay signed in'});
        async function advance(ms) {
            const response = page.waitForResponse(r => r.url().endsWith('session_activity.php'));
            await page.clock.fastForward(ms);
            await (await response).finished();
        }
        // Another tab already extended the idle window. A timer can only read it.
        limits = {remaining:250, maximum:800};
        await advance(122000);
        assert.equal(await page.locator('dialog').isVisible(), false);
        limits = {remaining:100, maximum:600};
        await advance(133000);
        await stay.waitFor();
        assert.deepEqual(requests, [['POST','sample','0'], ['POST','sample','0']]);
        limits = {remaining:245, maximum:500};
        await stay.click();
        await page.locator('dialog').waitFor({state:'hidden'});
        assert.deepEqual(requests.at(-1), ['POST','sample','1']);
        limits = {remaining:60, maximum:60};
        await advance(126000);
        await page.locator('dialog').waitFor();
        assert.equal(await stay.isVisible(), false);
        limits = {remaining:0, maximum:0};
        await advance(62000);
        await page.getByText(/may have expired/).waitFor();
        await page.getByText('Return to draft').click();
        assert.equal(await page.locator('textarea').inputValue(), 'private draft');
        assert.equal(await page.evaluate(() => localStorage.length + sessionStorage.length), 0);
        assert.deepEqual(requests.map(row => row[2]), ['0','0','1','0','0']);
        console.log('Session warning, multi-tab activity, hard expiry and draft preservation passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
