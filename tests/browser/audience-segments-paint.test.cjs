'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const {spawn, execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const previousPage = execFileSync('php', ['tests/browser/audience-navigation-fixture.php'], {cwd:root, encoding:'utf8'});

(async () => {
    const timings = [], serverErrors = [];
    const server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://fixture.test');
        if (url.pathname.startsWith('/assets/')) {
            const file = path.join(root, 'src', url.pathname);
            if (!file.startsWith(path.join(root,'src/assets')+path.sep) || !fs.existsSync(file)) {
                response.writeHead(404).end(); return;
            }
            response.writeHead(200, {'Content-Type':{'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml'}[path.extname(file)] || 'application/octet-stream'});
            response.end(fs.readFileSync(file)); return;
        }
        if (url.pathname !== '/audience.php') {
            response.writeHead(200, {'Content-Type':'application/json'}).end('{"unlocked":false}'); return;
        }
        if (url.searchParams.get('view') !== 'segments') {
            response.writeHead(200, {'Content-Type':'text/html'}).end(previousPage); return;
        }
        const started = performance.now();
        const child = spawn('php', ['-d','output_buffering=0','tests/browser/audience-segments-paint-fixture.php',url.searchParams.toString()], {cwd:root});
        child.stderr.on('data', data => serverErrors.push(String(data)));
        child.stdout.once('data', () => {
            timings.push(performance.now()-started);
            response.writeHead(200, {'Content-Type':'text/html'});
        });
        // Stream exactly what the production controller emits. With the old
        // template query, this sends the page shell before counts are ready.
        child.stdout.pipe(response);
        child.on('error', error => { serverErrors.push(error.message); response.destroy(error); });
        child.on('exit', code => { if (code) serverErrors.push(`Fixture exited ${code}`); });
    });
    await new Promise(resolve => server.listen(0,'127.0.0.1',resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    try {
        for (const engine of (process.env.DNR_BROWSER_ENGINES || 'firefox,chromium,webkit').split(',')) {
            const browser = await engines[engine].launch({headless:true});
            try {
                const page = await browser.newPage({viewport:{width:1280,height:900}});
                page.setDefaultTimeout(6000);
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                let loading;
                await page.exposeFunction('reportLoading', state => loading?.(state));
                await page.addInitScript(() => {
                    new MutationObserver(() => {
                        const indicator = document.querySelector('.page-loading-indicator');
                        if (!indicator || indicator.dataset.reported) return;
                        indicator.dataset.reported = '1';
                        window.reportLoading({url:location.href, heading:document.querySelector('h1')?.textContent,
                            width:indicator.getBoundingClientRect().width});
                    }).observe(document, {childList:true,subtree:true});
                });
                await page.goto(origin+'/audience.php?view=tags');
                const oldHeading = await page.locator('h1').innerText();
                const spinner = new Promise((resolve,reject) => {
                    const timeout = setTimeout(() => reject(new Error('The previous page did not show loading feedback')),5000);
                    loading = state => { clearTimeout(timeout); resolve(state); };
                });
                await page.evaluate(() => document.querySelector('a[href="audience.php?view=segments"]').click());
                const waiting = await spinner;
                assert.equal(new URL(waiting.url).searchParams.get('view'), 'tags', 'Loading feedback belongs to the still-visible previous page');
                assert.equal(waiting.heading, oldHeading);
                assert(waiting.width > 0, 'The loading indicator has a visible layout');
                await page.waitForURL('**/audience.php?view=segments');
                await page.waitForLoadState('load');
                assert.match(await page.locator('h1').innerText(), /Segments/);
                assert.deepEqual(await page.locator('td.segment-count,td.segment-archived').allTextContents(), ['128','3']);
                await page.waitForFunction(() => !document.querySelector('.page-loading-indicator'));
                await page.waitForLoadState('networkidle');
                await page.goBack();
                assert.equal(await page.locator('h1').innerText(), oldHeading, 'Back navigation retains the normal page history');
                assert.deepEqual(errors, [], `${engine} browser errors`);
                console.log(`${engine}: previous page and spinner retained until segment counts are ready; normal Back navigation passed.`);
            } finally { await browser.close(); }
        }
        assert(timings.length > 0 && timings.every(elapsed => elapsed >= 1100), 'No HTML is sent while the deliberately slow segment count is running');
        assert.deepEqual(serverErrors, []);
    } finally { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
})().catch(error => { console.error(error); process.exitCode = 1; });
