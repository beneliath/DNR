'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

function fixture(period) {
    return execFileSync('php', ['-r', `
        require 'src/functions.php';
        require 'src/audience_store.php';
        require_once 'src/audience_giving_dashboard.php';
        $monthly = $argv[1] === 'Month';
        $end = new DateTimeImmutable('2026-11-03', new DateTimeZone('America/Chicago'));
        $start = $end->modify($monthly ? '-4 months' : '-2 days');
        $w = ['start'=>$start, 'today'=>$end, 'end'=>$end, 'days'=>$start->diff($end)->days+1];
        $fmtDay = static fn($date) => $date->format('M j, Y');
        $g['timeline'] = $monthly
            ? ['2026-07'=>[1,100000], '2026-08'=>[8,58400], '2026-09'=>[2,4200], '2026-10'=>[1,800], '2026-11'=>[0,0]]
            : ['2026-11-01'=>[1,100000], '2026-11-02'=>[8,58400], '2026-11-03'=>[0,0]];
        echo '<!doctype html><html lang="en">';
        renderPageHead('Giving trend', ['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-analytics.min.css'],
            'scripts'=>['assets/js/audience.min.js']]);
        echo '<body class="audience-app" data-mm-workspace="workspace"><main class="audience-content">
            <div class="analytics-workspace giving-dashboard"><section class="analytics-card">
            <header><h2>Giving Over Time</h2></header>';
        require 'src/templates/audience/giving-trend.php';
        echo '</section></div></main></body></html>';
    `, period], {cwd:root, encoding:'utf8'});
}

(async () => {
    const browser = await chromium.launch();
    try {
        for (const [period, width] of [['Day', 1280], ['Month', 390]]) {
            const touch = width === 390;
            const page = await browser.newPage({viewport:{width, height:800}, hasTouch:touch});
            page.setDefaultTimeout(4000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            const html = fixture(period);
            await page.route('http://giving.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(root, 'src', url.pathname)});
                return route.fulfill({contentType:'text/html', body:html});
            });
            await page.goto('http://giving.test/audience.php?view=analytics&section=giving');
            const chart = page.locator('.giving-trend');
            const tip = chart.locator('.giving-tooltip');
            const slider = chart.getByRole('slider', {name:'Giving by ' + period});
            const plot = await chart.boundingBox();
            const bins = await chart.locator('.giving-hit').count();
            assert.equal(await chart.locator('title').count(), 0);
            assert.ok(await tip.isHidden());
            const labels = touch ? ['July 2026', 'August 2026', 'November 2026']
                : ['Sun, Nov 1, 2026', 'Mon, Nov 2, 2026', 'Tue, Nov 3, 2026'];
            // The first bin peaks in dollars, the second in gifts, and the last is empty.
            for (const [i, date, count, net] of [[0, labels[0], '1 gift', '$1,000.00 net'],
                [1, labels[1], '8 gifts', '$584.00 net'], [bins-1, labels[2], '0 gifts', '$0.00 net']]) {
                const x = plot.x + plot.width * (i + .5) / bins;
                if (touch) await page.touchscreen.tap(x, plot.y + 8);
                else await page.mouse.move(x, plot.y + 8);
                assert.ok(await tip.isVisible());
                assert.deepEqual(await tip.locator('strong, span').allTextContents(), [date, count, net]);
                assert.equal(await slider.getAttribute('aria-valuetext'), [date, count, net].join(', '));
                const box = await tip.boundingBox();
                assert.ok(box.x >= plot.x - 1 && box.x + box.width <= plot.x + plot.width + 1);
                if (i < 2) assert.ok(box.y + box.height < plot.y + plot.height * 10/170);
            }
            if (touch) await page.getByRole('heading').tap();
            else await page.mouse.move(plot.x, plot.y - 10);
            assert.ok(await tip.isHidden());
            await slider.focus();
            await slider.press('Home');
            assert.equal(await tip.locator('strong').innerText(), labels[0]);
            await slider.press('ArrowRight');
            assert.equal(await tip.locator('strong').innerText(), labels[1]);
            await slider.press('Escape');
            assert.ok(await tip.isHidden());
            assert.equal(await page.locator('.giving-hit.is-active, .giving-key .is-covered').count(), 0);
            assert.deepEqual(errors, []);
            await page.close();
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
