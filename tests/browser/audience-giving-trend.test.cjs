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
        $basis = $monthly ? 'gross' : 'net';
        $g[$monthly ? 'grossTimeline' : 'timeline'] = $monthly
            ? ['2026-07'=>[1,100000], '2026-08'=>[8,58400], '2026-09'=>[2,4200], '2026-10'=>[1,800], '2026-11'=>[0,0]]
            : ['2026-11-01'=>[1,100000], '2026-11-02'=>[8,58400], '2026-11-03'=>[0,0]];
        echo '<!doctype html><html lang="en">';
        renderPageHead('Giving trend', ['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-analytics.min.css'],
            'scripts'=>['assets/js/audience.min.js']]);
        echo '<body class="audience-app" data-mm-workspace="workspace"><main class="audience-content">
            <div class="analytics-workspace giving-dashboard"><section class="analytics-card">
            <header><h2>Giving Over Time</h2><span>'.($monthly ? 'Monthly' : 'Daily').' · USD</span></header>';
        require 'src/templates/audience/giving-trend.php';
        echo '</section></div></main></body></html>';
    `, period], {cwd:root, encoding:'utf8'});
}

(async () => {
    const browser = await chromium.launch();
    try {
        for (const [period, width] of [['Day', 1280], ['Day', 768], ['Month', 390], ['Day', 320]]) {
            const touch = width <= 390;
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
            const legend = page.locator('.giving-key').first();
            const heading = await page.locator('header h2').boundingBox();
            let firstBox;
            assert.equal(await chart.locator('title').count(), 0);
            assert.ok(await tip.isHidden());
            const labels = period === 'Month' ? ['July 2026', 'August 2026', 'November 2026']
                : ['Sun, Nov 1, 2026', 'Mon, Nov 2, 2026', 'Tue, Nov 3, 2026'];
            // The first bin peaks in dollars, the second in gifts, and the last is empty.
            const basis = period === 'Month' ? 'gross' : 'net';
            for (const [i, date, count, amount] of [[0, labels[0], '1 gift', '$1,000.00 ' + basis],
                [1, labels[1], '8 gifts', '$584.00 ' + basis], [bins-1, labels[2], '0 gifts', '$0.00 ' + basis]]) {
                const x = plot.x + plot.width * (i + .5) / bins;
                if (touch) await page.touchscreen.tap(x, plot.y + 8);
                else await page.mouse.move(x, plot.y + 8);
                assert.ok(await tip.isVisible());
                assert.deepEqual(await tip.locator('strong, span').allTextContents(), [date, count, amount]);
                assert.equal(await slider.getAttribute('aria-valuetext'), [date, count, amount].join(', '));
                const box = await tip.boundingBox();
                firstBox ??= box;
                assert.deepEqual(box, firstBox, 'Data box stays fixed across peaks and empty intervals');
                assert.ok(Math.abs(box.x + box.width / 2 - (plot.x + plot.width / 2)) < 1);
                assert.ok(box.width <= plot.width && box.y + box.height < plot.y);
                assert.ok(box.y >= heading.y + heading.height || box.x >= heading.x + heading.width);
                const highlight = await chart.locator('.giving-hit.is-active').boundingBox();
                assert.ok(Math.abs(highlight.x + highlight.width / 2 - x) < 1);
                const marker = await chart.locator('.giving-inspect').evaluate(el => parseFloat(getComputedStyle(el, '::before').left));
                assert.ok(Math.abs(plot.x + marker - x) < 1);
                assert.equal(await legend.isVisible(), width > 800);
            }
            if (touch) await page.getByRole('heading').tap();
            else await page.mouse.move(plot.x, plot.y - 10);
            assert.ok(await tip.isHidden());
            await slider.focus();
            await slider.press('Home');
            assert.equal(await tip.locator('strong').innerText(), labels[0]);
            await slider.press('ArrowRight');
            assert.equal(await tip.locator('strong').innerText(), labels[1]);
            assert.deepEqual(await tip.boundingBox(), firstBox);
            await slider.press('Escape');
            assert.ok(await tip.isHidden());
            assert.ok(await legend.isVisible());
            assert.equal(await page.locator('.giving-hit.is-active').count(), 0);
            assert.deepEqual(errors, []);
            await page.close();
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
