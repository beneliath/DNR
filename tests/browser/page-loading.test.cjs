'use strict';
const assert = require('node:assert/strict');
const http = require('node:http');
const path = require('node:path');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const assets = path.resolve(__dirname, '../../src/assets');
let origin;
const indicator = '.page-loading-indicator';
const locations = '/audience.php?view=analytics&section=locations';
const insights = '/audience.php?view=analytics&section=insights';
const pageDestinations = [
    '/dashboard.php', '/contacts.php', '/tasks.php',
    '/audience.php?view=campaigns', '/audience.php?view=contacts', locations, insights,
];

function documentFor(url, workspace) {
    return `<!doctype html><html><head><meta charset="utf-8">
        <script ${workspace ? '' : 'async'} src="/assets/js/${workspace ? 'audience-head' : 'page-loading'}.min.js"></script>
        <link rel="stylesheet" href="/assets/css/page-loading.min.css">
        <script defer src="/assets/js/button-feedback.min.js"></script><script defer src="/assets/js/audience-analytics.min.js"></script>
        </head><body>
        <a href="/slow">Next page</a><a href="#details">Details</a><a href="/export?download=csv" download>Export</a>
        <a href="/a/demo/database_backup_download.php?job=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa">Download Backup</a>
        <nav>${pageDestinations.map(destination => `<a href="${destination}">${destination}</a>`).join('')}</nav>
        <div id="details"></div><form method="post" action="/slow"><button>Save form</button></form>
        <button id="analytics-message-trigger">All messages</button>
        <form data-analytics-messages><input name="messages_mode" value="all" type="hidden"><input data-analytics-message-search>
            <input type="checkbox" data-analytics-all checked><div class="analytics-message-options"><label>
            <input type="checkbox" name="messages[]" value="1" checked>Message</label></div>
            <span data-analytics-filter-status></span></form><div data-analytics-results="email">Report</div>
        ${url.pathname === '/incoming' ? '<img src="/slow-image" alt="">' : ''}</body></html>`;
}

async function exercise(browser, fallback, workspace) {
    const page = await browser.newPage({reducedMotion:fallback?'reduce':'no-preference', hasTouch:true});
    page.setDefaultTimeout(6000);
    const errors = [];
    let nextIndicator;
    await page.exposeFunction('recordLoadingIndicator', event => {
        nextIndicator?.(event);
    });
    page.on('pageerror', e => errors.push(e.message));
    await page.addInitScript(fallback => {
        if (fallback) {
            Object.defineProperty(window, 'navigation', {value:undefined, configurable:true});
            Object.defineProperty(window, 'PerformanceObserver', {value:undefined, configurable:true});
        }
        window.spinnerTimes = [];
        new MutationObserver(changes => {
            for (const change of changes) for (const node of change.addedNodes) {
                if (node.classList?.contains('page-loading-indicator')) {
                    window.spinnerTimes.push(performance.now());
                    const box = node.getBoundingClientRect();
                    window.recordLoadingIndicator({role:node.getAttribute('role'), text:node.textContent,
                        elapsed:performance.now() - window.navigationStarted, motion:getComputedStyle(node,'::before').animationName,
                        x:box.x, y:box.y});
                }
            }
        }).observe(document, {subtree:true, childList:true});
    }, fallback);
    let release;
    const hold = () => new Promise(resolve => { release = resolve; });
    let failReport = false;
    await page.route(origin+'/**', async route => {
        const url = new URL(route.request().url());
        if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(assets, url.pathname.slice(8))});
        if (url.pathname.endsWith('/database_backup_download.php') || url.pathname === '/export') return route.continue();
        if (url.pathname === '/slow-image') {
            await hold();
            return route.fulfill({contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg"/>'});
        }
        if (url.pathname === '/slow' || pageDestinations.includes(url.pathname + url.search) || route.request().resourceType() === 'fetch') await hold();
        if (route.request().resourceType() === 'fetch' && failReport) return route.fulfill({status:500, body:''});
        return route.fulfill({contentType:'text/html', body:documentFor(url, workspace)});
    });
    const visible = page.locator(indicator);
    try {
        await page.goto(origin+'/fast');
        assert.deepEqual(await page.evaluate(() => window.spinnerTimes), []);
        const destinations = [['a[href="/slow"]', '/slow'], ['form[action="/slow"] button', '/slow']];
        destinations.push(...pageDestinations.map(destination => [`a[href="${destination}"]`, destination]));
        for (const [target, destination] of destinations) {
            const previousUrl = page.url();
            let link;
            const appeared = new Promise((resolve,reject) => {
                const timeout = setTimeout(() => reject(new Error('Outgoing page did not show the spinner')),5000);
                nextIndicator = event => { clearTimeout(timeout); resolve(event); };
            });
            if (target === 'a[href="/slow"]') {
                link = await page.locator(target).boundingBox();
                await page.evaluate(() => { window.navigationStarted = performance.now(); });
                await page.mouse.click(link.x + link.width / 2, link.y + link.height / 2);
            } else {
                await page.evaluate(selector => {
                    window.navigationStarted = performance.now();
                    document.querySelector(selector).click();
                }, target);
            }
            const event = await appeared;
            assert.ok(event.elapsed < 450, `Full-page navigation gives immediate feedback (${event.elapsed} ms)`);
            assert.equal(event.role, 'status');
            assert.equal(event.text, 'Loading');
            assert.equal(event.motion, fallback ? 'none' : 'page-loading-spin');
            assert.equal(page.url(), previousUrl, 'Feedback appears while the server response is still pending');
            if (link) {
                assert.ok(Math.abs(event.x - link.x - link.width / 2 - 16) < 2, 'Feedback appears beside the clicked link');
                assert.ok(Math.abs(event.y - link.y - link.height / 2 - 16) < 2);
            }
            nextIndicator = null;
            await page.waitForTimeout(250);
            assert.equal(page.url(), previousUrl);
            release();
            await page.waitForURL(origin+destination);
            await page.waitForLoadState('load');
            await page.waitForFunction(() => performance.getEntriesByType('paint').length > 0);
            await visible.waitFor({state:'detached'});
            assert.equal(await visible.count(), 0);
            if (destination === '/slow') await page.goto(origin+'/fast');
        }

        await page.goto(origin+'/incoming', {waitUntil:'domcontentloaded'});
        await page.waitForFunction(() => performance.getEntriesByType('paint').length > 0);
        await page.waitForTimeout(700);
        assert.equal(await page.evaluate(() => document.readyState), 'interactive', 'The image is still loading');
        assert.deepEqual(await page.evaluate(() => window.spinnerTimes), [], 'An already painted page needs no loading indicator');
        release();
        await page.waitForLoadState('load');
        assert.equal(await visible.count(), 0);

        await page.goto(origin+'/fast');
        await page.evaluate(() => {
            if (window.navigation) window.navigation.addEventListener('navigate', e => e.preventDefault(), {once:true});
            else window.addEventListener('click', e => e.preventDefault(), {once:true});
            document.querySelector('a[href="/slow"]').click();
        });
        // A canceled Navigation API event can leave WebKit's driver waiting
        // for a commit. Dispatch the actual fragment click in the document.
        await page.evaluate(() => document.querySelector('a[href="#details"]').click());
        await page.waitForURL(origin+'/fast#details');
        await Promise.all([page.waitForEvent('download'), page.getByText('Export', {exact:true}).click()]);
        await page.waitForTimeout(1100);
        assert.deepEqual(await page.evaluate(() => window.spinnerTimes), []);

        const backupLink = page.getByText('Download Backup', {exact:true});
        const previousUrl = page.url();
        const [backupDownload] = await Promise.all([page.waitForEvent('download'), backupLink.click()]);
        assert.equal(backupDownload.suggestedFilename(), 'backup.dnrbackup');
        assert.equal(page.url(), previousUrl);
        assert.equal(await backupLink.textContent(), 'Download Backup');
        assert.equal(await backupLink.getAttribute('aria-busy'), null);
        assert.deepEqual(await page.evaluate(() => window.spinnerTimes), [], 'Backup downloads must not show a loading spinner while waiting for headers.');

        for (const fail of [false,true]) {
            failReport = fail;
            await page.locator('[name="messages[]"]').click();
            await visible.waitFor();
            release();
            await visible.waitFor({state:'detached'});
            assert.match(await page.locator('[data-analytics-filter-status]').textContent(), fail ? /Unable to update/ : /Report updated/);
        }
        // Cancel a pending operation, then complete two overlapping slow operations independently.
        await page.evaluate(() => {
            window.DnrPageLoading.begin()();
            window.finishFirst = window.DnrPageLoading.begin();
            window.finishSecond = window.DnrPageLoading.begin();
        });
        await visible.waitFor();
        await page.evaluate(() => window.finishFirst());
        assert.equal(await visible.isVisible(), true);
        await page.evaluate(() => window.finishSecond());
        assert.equal(await visible.count(), 0);

        await page.goto(origin+'/fast');
        await page.setViewportSize({width:800, height:600});
        await page.evaluate(() => {
            document.body.style.height = '1600px';
            window.scrollTo(0, 500);
        });
        for (const [x, y] of [[400, 300], [1, 1], [799, 1], [1, 599], [799, 599]]) {
            await page.mouse.move(100, 100);
            await page.evaluate(() => { window.finishPosition = window.DnrPageLoading.begin(); });
            // Movement during the delay must update where the indicator will appear.
            await page.mouse.move(x, y);
            await visible.waitFor();
            const box = await visible.boundingBox();
            assert.ok(box.x >= 12 && box.y >= 12 && box.x + box.width <= 788 && box.y + box.height <= 588,
                'Pointer feedback stays inside the viewport, including after scrolling');
            const horizontalGap = box.x > x ? box.x - x : x - box.x - box.width;
            const verticalGap = box.y > y ? box.y - y : y - box.y - box.height;
            assert.ok(Math.abs(horizontalGap - 16) < 1 && Math.abs(verticalGap - 16) < 1,
                'Feedback appears beside the current pointer and flips at screen edges');
            assert.equal(await visible.evaluate(node => getComputedStyle(node).pointerEvents), 'none');
            await page.mouse.move(200, 150);
            assert.deepEqual(await visible.boundingBox(), box, 'Feedback stays where it first appeared');
            await page.evaluate(() => window.finishPosition());
            assert.equal(await visible.count(), 0);
        }
        // Keep the first link in view. WebKit emits a pointer move when
        // tabbing to an offscreen link scrolls the page under the mouse.
        await page.evaluate(() => window.scrollTo(0, 0));
        for (const input of ['keyboard', 'touch', 'outside']) {
            await page.mouse.move(400, 300);
            if (input === 'keyboard') await page.keyboard.press('Tab');
            if (input === 'touch') await page.touchscreen.tap(400, 300);
            if (input === 'outside') await page.mouse.move(-1, -1);
            await page.evaluate(() => { window.finishPosition = window.DnrPageLoading.begin(); });
            await visible.waitFor();
            const box = await visible.boundingBox();
            assert.ok(Math.abs(box.x + box.width / 2 - 400) < 1 && box.y === 12,
                `${input} input uses the top-center fallback`);
            await page.evaluate(() => window.finishPosition());
        }
        assert.deepEqual(errors, []);
    } finally {
        release?.();
        await page.close();
    }
}

async function newTabFeedback(browser, workspace) {
    const context = await browser.newContext({colorScheme:'light'});
    const source = origin+'/a/demo/'+(workspace ? 'audience.php?view=analytics&section=giving' : 'dashboard.php');
    const destination = origin+'/a/demo/'+(workspace ? 'audience.php?view=contacts&rules=test' : 'speakers.php');
    const errors = [];
    let release;
    const slowResponse = new Promise(resolve => { release = resolve; });
    let requests = 0;
    context.on('page', tab => tab.on('pageerror', e => errors.push(e.message)));
    await context.addInitScript(() => { if (location.protocol === 'http:') localStorage.setItem('theme', 'dark'); });
    await context.route(origin+'/**', async route => {
        const url = new URL(route.request().url());
        if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(assets, url.pathname.slice(8))});
        if (url.href === destination) {
            ++requests;
            await slowResponse;
        }
        const scripts = workspace ? ['audience-head'] : ['page-loading','theme-init'];
        return route.fulfill({contentType:'text/html',headers:{'Content-Security-Policy':"default-src 'self'; style-src-attr 'none'"},
            body:`<!doctype html><html><head>${scripts.map(script=>`<script src="/assets/js/${script}.min.js"></script>`).join('')}
            <link rel="stylesheet" href="/assets/css/page-loading.min.css">
            <link rel="stylesheet" href="/assets/css/pages/workspace.min.css"></head>
            <body><h1>${url.href === source ? 'Dashboard' : 'Ready'}</h1>
            <a href="${destination}" target="_blank" rel="noopener"><span>View records</span></a></body></html>`});
    });
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        await page.goto(source);
        // Playwright may wait for the first navigation to commit when evaluating
        // in a new tab. Inspect its initial document while the response is held.
        await page.evaluate(() => {
            const open = window.open;
            window.open = (...args) => window.openedTab = open(...args);
        });
        const [tab] = await Promise.all([page.waitForEvent('popup'),page.locator('a span').click()]);
        tab.setDefaultTimeout(5000);
        // Keep the response pending through several frames before sampling
        // the animation. WebKit can pause a tab under continuous inspection.
        await page.waitForTimeout(350);
        await page.waitForFunction(() => {
            const tab = window.openedTab;
            const pill = tab.document.querySelector('.page-loading-indicator');
            const spinner = tab.getComputedStyle(pill, '::before');
            return parseFloat(spinner.borderTopWidth) > 0 && spinner.animationName === 'page-loading-spin'
                && tab.document.getAnimations().some(animation => animation.currentTime > 0);
        }, null, {polling:50});
        const background = await page.evaluate(() => {
            const swatch = document.createElement('span');
            swatch.style.backgroundColor = getComputedStyle(document.body).getPropertyValue('--app-bg');
            return swatch.style.backgroundColor;
        });
        assert.deepEqual(await page.evaluate(() => {
            const tab = window.openedTab;
            const style = tab.getComputedStyle(tab.document.documentElement);
            return [tab.opener === null, style.colorScheme, style.backgroundColor, tab.document.querySelector('[role="status"]').textContent];
        }), [true, 'dark', background, 'Loading']);
        assert.equal(await page.locator(indicator).isVisible(), true);
        assert.equal(await page.locator('h1').textContent(), 'Dashboard');
        assert.equal(page.url(), source);
        release();
        await tab.waitForURL(destination);
        assert.equal(await tab.locator('h1').textContent(), 'Ready');
        assert.equal(await tab.evaluate(() => window.opener === null), true);
        assert.equal(requests, 1);
        await page.locator(indicator).waitFor({state:'detached'});
        await tab.locator(indicator).waitFor({state:'detached'});
        assert.deepEqual(errors, []);
    } finally { release(); await context.close(); }
}

// WebKit can request downloads outside Playwright's page routing.
const attachments = http.createServer((request, response) => {
    const url = new URL(request.url, origin);
    if (url.pathname.endsWith('/database_backup_download.php')) {
        return setTimeout(() => {
            response.setHeader('Content-Disposition', 'attachment; filename=backup.dnrbackup');
            response.end('backup fixture');
        }, 800);
    }
    if (url.pathname === '/export') {
        response.setHeader('Content-Disposition', 'attachment; filename=report.csv');
        return response.end('count\n1');
    }
    response.writeHead(404).end();
});

(async () => {
    await new Promise(resolve => attachments.listen(0, '127.0.0.1', resolve));
    origin = 'http://127.0.0.1:'+attachments.address().port;
    for (const engine of (process.env.DNR_BROWSER_ENGINES || 'chromium').split(',')) {
        const browser = await engines[engine].launch({timeout:30000});
        try {
            await newTabFeedback(browser, false);
            await newTabFeedback(browser, true);
            await exercise(browser, false, false);
            await exercise(browser, true, false);
            await exercise(browser, false, true);
            await exercise(browser, true, true);
            console.log(engine+': navigation, first paint, pointer placement, input fallbacks, report updates and downloads passed for MOED and MessageMonkey.');
        } finally { await browser.close(); }
    }
})().finally(() => attachments.close()).catch(e => { console.error(e); process.exitCode=1; });
