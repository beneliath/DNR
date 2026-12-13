'use strict';

// Compare actual rendered text and panel positions using the production PHP views and CSS.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const layouts = [
    ['home', '.analytics-workspace > .analytics-card:last-of-type'],
    ['manual', '.manual-chapter:last-of-type'],
    ['collection-lifecycle', '.collection-starters', 'admin', 'active', 'locked', 'landing-pages'],
    ['tag-actions', '.audience-tags-card'],
    ['segments-paint', '.audience-segments-card'],
    ['mobile-inbox', '.inbox-messages', 'thread'],
    ['mobile-flow', '.flow-report', 'report-outcomes'],
];
for (const section of ['email','audience','conversions','reports','custom','activity','links','devices','insights','locations']) {
    layouts.push(['page-paint', '[data-analytics-results="' + section + '"]', 'view=analytics&section=' + section]);
}

async function checkLayouts(browser) {
    const page = await browser.newPage({javaScriptEnabled:false});
    let html;
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== 'http://footer.test') return route.abort();
        if (url.pathname === '/audience.php') return route.fulfill({contentType:'text/html', body:html});
        if (url.pathname.startsWith('/assets/') && url.pathname.endsWith('.css')) {
            return route.fulfill({path:path.join(root, 'src', url.pathname)});
        }
        return route.abort();
    });
    let checks = 0;
    for (const [fixture, selector, ...args] of layouts) {
        html = execFileSync('php', ['tests/browser/audience-' + fixture + '-fixture.php', ...args],
            {cwd:root, encoding:'utf8', maxBuffer:8 * 1024 * 1024});
        await page.goto('http://footer.test/audience.php');
        assert.equal(await page.locator('.footer-ascii-cat').count(), 0);
        for (const width of [2560, 1440, 1200, 1150, 820, 390]) {
            await page.setViewportSize({width, height:900});
            const positions = await page.evaluate(selector => {
                const text = document.createRange();
                text.selectNodeContents(document.querySelector('.app-footer p').firstChild);
                const pane = document.querySelector(selector);
                return [false, true].map(collapsed => {
                    document.body.classList.toggle('audience-sidebar-collapsed', collapsed);
                    return {collapsed, pane:pane.getBoundingClientRect().left, copyright:text.getBoundingClientRect().left,
                        visible:pane.getClientRects().length > 0 && text.getClientRects().length > 0};
                });
            }, selector);
            for (const position of positions) {
                assert(position.visible && Math.abs(position.pane - position.copyright) < 1,
                    [fixture, selector, width, JSON.stringify(position)].join(' '));
                checks++;
            }
        }
    }
    await page.close();
    return checks;
}

(async () => {
    for (const name of (process.env.DNR_BROWSER_ENGINES || 'chromium').split(',')) {
        const browser = await engines[name].launch();
        try {
            console.log(name + ' passed ' + await checkLayouts(browser) + ' MessageMonkey footer alignment checks.');
        } finally { await browser.close(); }
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
