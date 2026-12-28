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

async function readDedication(page) {
    await page.evaluate(() => document.fonts.ready);
    const themes = await page.locator('.footer-dedication').evaluate(block => {
        const first = block.querySelector('p');
        const close = block.querySelector('strong');
        const copyright = block.closest('.app-footer').querySelector(':scope > p');
        const gap = first.getBoundingClientRect().top - block.previousElementSibling.getBoundingClientRect().bottom;
        return [false, true].map(dark => {
            document.documentElement.classList.toggle('dark-mode', dark);
            const text = getComputedStyle(first);
            const bold = getComputedStyle(close);
            return {
                html: block.innerHTML, color: text.color, size: text.fontSize, lineHeight: text.lineHeight,
                copyrightSize: getComputedStyle(copyright).fontSize, closingSize: bold.fontSize,
                closingColor: bold.color, weight: bold.fontWeight, gap: Math.round(gap),
                lines: Math.round(first.getBoundingClientRect().height / parseFloat(text.lineHeight)),
                spacing: getComputedStyle(close.parentElement).marginTop,
            };
        });
    });
    for (const theme of themes) {
        assert.equal(theme.size, theme.copyrightSize);
        assert.equal(theme.closingSize, theme.copyrightSize);
    }
    return themes;
}

async function checkLayouts(browser) {
    const page = await browser.newPage({javaScriptEnabled:false});
    let html;
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== 'http://footer.test') return route.abort();
        if (['/audience.php', '/dashboard.php'].includes(url.pathname)) return route.fulfill({contentType:'text/html', body:html});
        if (url.pathname.startsWith('/assets/') && /\.(css|woff2)$/.test(url.pathname)) {
            return route.fulfill({path:path.join(root, 'src', url.pathname)});
        }
        return route.abort();
    });
    html = execFileSync('php', ['tests/browser/workspace-fixture.php'], {cwd:root, encoding:'utf8'});
    await page.setViewportSize({width:390, height:900});
    await page.goto('http://footer.test/dashboard.php');
    await readDedication(page);
    await page.setViewportSize({width:1440, height:900});
    const dashboard = await readDedication(page);
    assert.equal(dashboard[0].lines, 2);
    assert.equal(dashboard[0].gap, Math.round(parseFloat(dashboard[0].lineHeight)));
    let checks = 0;
    for (const [fixture, selector, ...args] of layouts) {
        html = execFileSync('php', ['tests/browser/audience-' + fixture + '-fixture.php', ...args],
            {cwd:root, encoding:'utf8', maxBuffer:8 * 1024 * 1024});
        await page.goto('http://footer.test/audience.php');
        assert.equal(await page.locator('.footer-dedication').count(), fixture === 'home' ? 1 : 0);
        if (fixture === 'home') assert.deepEqual(await readDedication(page), dashboard);
        for (const width of [2560, 2000, 1440, 1200, 1150, 820, 390]) {
            await page.setViewportSize({width, height:900});
            if (fixture === 'home' && width === 390) await readDedication(page);
            const positions = await page.evaluate(selector => {
                const text = document.createRange();
                text.selectNodeContents(document.querySelector('.app-footer p').firstChild);
                const pane = document.querySelector(selector);
                const dedication = document.querySelector('.footer-dedication p');
                return [false, true].map(collapsed => {
                    document.body.classList.toggle('audience-sidebar-collapsed', collapsed);
                    const paragraph = dedication?.getBoundingClientRect();
                    return {collapsed, pane:pane.getBoundingClientRect().left, copyright:text.getBoundingClientRect().left,
                        dedication:paragraph?.left, right:paragraph?.right,
                        visible:pane.getClientRects().length > 0 && text.getClientRects().length > 0};
                });
            }, selector);
            for (const position of positions) {
                assert(position.visible && Math.abs(position.pane - position.copyright) < 1,
                    [fixture, selector, width, JSON.stringify(position)].join(' '));
                if (fixture === 'home') {
                    assert(Math.abs(position.dedication - position.copyright) < 1 && position.right <= width,
                        'Home dedication at ' + width + 'px ' + JSON.stringify(position));
                }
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
