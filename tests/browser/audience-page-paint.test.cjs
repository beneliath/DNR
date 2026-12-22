'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const {spawn, execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixture = 'tests/browser/audience-page-paint-fixture.php';
const previousPage = execFileSync('php', ['tests/browser/audience-navigation-fixture.php'], {cwd:root, encoding:'utf8'})
    .replace('</body>', '<a id="paint-target">Open report</a></body>');
const cases = [
    ['timing', 'view=analytics&section=insights&slow=timing', 'Send-Time Insights'],
    ['patterns', 'view=analytics&section=insights&slow=patterns', 'Content Performance Patterns'],
    ['growth', 'view=home&slow=growth', 'Audience Growth'],
    ['imports', 'view=jobs&slow=imports', 'Fixture Import'],
    ['notifications', 'view=manual&slow=notifications', 'User Manual'],
];

(async () => {
    // A failure in a late partial must leave a clean response for the error handler.
    assert.equal(execFileSync('php', ['-d','output_buffering=0',fixture,
        'view=analytics&section=insights&slow=timing&fail=1'], {cwd:root,encoding:'utf8'}), 'Synthetic data failure');
    const csv = execFileSync('php', [fixture,'view=analytics&download=csv'], {cwd:root,encoding:'utf8'});
    assert(csv.startsWith('"UTC day"') && !csv.includes('<!doctype'), 'CSV downloads bypass workspace rendering');
    const timings = [], serverErrors = [];
    const server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://fixture.test');
        if (url.pathname.startsWith('/assets/')) {
            const file = path.join(root,'src',url.pathname);
            if (!file.startsWith(path.join(root,'src/assets')+path.sep) || !fs.existsSync(file)) {
                response.writeHead(404).end(); return;
            }
            response.writeHead(200, {'Content-Type':{'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml'}[path.extname(file)] || 'application/octet-stream'});
            response.end(fs.readFileSync(file)); return;
        }
        if (url.pathname !== '/audience.php' || url.searchParams.has('api')) {
            response.writeHead(200, {'Content-Type':'application/json'}).end('{"unlocked":false,"items":[],"cleared":[]}'); return;
        }
        if (!url.searchParams.has('slow')) {
            response.writeHead(200, {'Content-Type':'text/html'}).end(previousPage); return;
        }
        const started = performance.now();
        const child = spawn('php', ['-d','output_buffering=0',fixture,url.searchParams.toString()], {cwd:root});
        child.stderr.on('data', data => serverErrors.push(String(data)));
        child.stdout.once('data', () => {
            timings.push({kind:url.searchParams.get('slow'),elapsed:performance.now()-started});
            response.writeHead(200, {'Content-Type':'text/html'});
        });
        child.stdout.pipe(response);
        child.on('error', error => {serverErrors.push(error.message);response.destroy(error);});
        child.on('exit', code => {if (code) serverErrors.push(`Fixture exited ${code}`);});
    });
    await new Promise(resolve => server.listen(0,'127.0.0.1',resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    try {
        for (const engine of (process.env.DNR_BROWSER_ENGINES || 'firefox,chromium,webkit').split(',')) {
            const browser = await engines[engine].launch({headless:true});
            try {
                for (const [kind,query,content] of cases) {
                    const page = await browser.newPage({viewport:{width:1280,height:900}});
                    page.setDefaultTimeout(8000);
                    const errors = [];
                    page.on('pageerror', error => errors.push(error.message));
                    let reportLoading;
                    await page.exposeFunction('reportLoading', state => reportLoading?.(state));
                    await page.addInitScript(() => {
                        new MutationObserver(() => {
                            const indicator = document.querySelector('.page-loading-indicator');
                            if (!indicator || indicator.dataset.reported) return;
                            indicator.dataset.reported = '1';
                            window.reportLoading({url:location.href,heading:document.querySelector('h1')?.textContent,
                                width:indicator.getBoundingClientRect().width});
                        }).observe(document,{childList:true,subtree:true});
                    });
                    try {
                        await page.goto(origin+'/audience.php?view=tags');
                        const oldHeading = await page.locator('h1').innerText();
                        const spinner = new Promise((resolve,reject) => {
                            const timeout = setTimeout(() => reject(new Error('Missing loading indicator for '+kind)),6000);
                            reportLoading = state => {clearTimeout(timeout);resolve(state);};
                        });
                        await page.evaluate(query => {
                            const link = document.querySelector('#paint-target');
                            link.href = 'audience.php?'+query;link.click();
                        },query);
                        const waiting = await spinner;
                        assert.equal(new URL(waiting.url).searchParams.get('view'),'tags');
                        assert.equal(waiting.heading,oldHeading);
                        assert(waiting.width>0,'Previous page has visible loading feedback');
                        await page.waitForURL(url => url.searchParams.get('slow')===kind);
                        await page.waitForLoadState('load');
                        assert((await page.locator('body').innerText()).includes(content));
                        await page.waitForFunction(() => !document.querySelector('.page-loading-indicator'));
                        await page.goBack();
                        assert.equal(await page.locator('h1').innerText(),oldHeading);
                        assert.deepEqual(errors,[],engine+' '+kind+' browser errors');
                    } finally {await page.close();}
                }
                console.log(engine+': late analytics, growth, import and notification reads preserve the previous page, spinner and Back navigation.');
            } finally {await browser.close();}
        }
        assert(timings.length>0 && timings.every(item => item.elapsed>=1100),JSON.stringify(timings));
        assert.deepEqual(serverErrors,[]);
    } finally {server.closeAllConnections();await new Promise(resolve => server.close(resolve));}
})().catch(error => {console.error(error);process.exitCode=1;});
