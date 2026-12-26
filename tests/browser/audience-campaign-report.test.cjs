'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.DNR_REVIEW_OUTPUT;
const example = [{accepted:7269, delivered:7205, opens:2434, clicks:100, failed:64,
    bounced:64, delayed:27, rejected:0, complaints:0, unsubscribed:14}];

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.DNR_BROWSER_EXECUTABLE});
    try {
        const page = await browser.newPage({deviceScaleFactor:output ? 2 : 1});
        await page.clock.install();
        let html;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== 'http://campaign.test') return route.abort();
            if (url.pathname === '/audience.php') return route.fulfill({contentType:'text/html', body:html});
            const file = path.join(root, 'src', url.pathname);
            return fs.existsSync(file) ? route.fulfill({path:file}) : route.fulfill({status:404});
        });
        const report = page.getByRole('region', {name:'Email Report'});
        const cards = report.getByRole('link');
        const render = async rows => {
            html = execFileSync('php', ['tests/browser/audience-campaign-checklist-fixture.php',
                'delivery', JSON.stringify(rows)], {cwd:root, encoding:'utf8'});
            await page.goto('http://campaign.test/audience.php?view=campaign-delivery&id=13');
            await page.evaluate(() => document.fonts.ready);
            assert.equal(await cards.count(), 8);
            return cards.locator('.campaign-report-detail').allTextContents();
        };
        assert.deepEqual(await render(example),
            ['0 pending','33.78%','1.39%','0.89%','0.37%','0.00%','0.00%','0.19%']);
        assert.deepEqual(await cards.locator('strong').allTextContents(),
            ['7,205','2,434','100','64','27','0','0','14']);
        const metrics = ['delivered','opens','clicks','bounced','delayed','rejected','complaints','unsubscribed'];
        for (const [i,metric] of metrics.entries()) {
            const link = cards.nth(i);
            assert.equal(await link.locator('.campaign-report-label [aria-hidden="true"]').textContent(),'↗');
            const target = new URL(await link.getAttribute('href'),page.url());
            assert.equal(target.searchParams.get('view'),'contacts');
            assert.equal(target.searchParams.get('archived'),'all');
            assert.deepEqual(JSON.parse(target.searchParams.get('rules')),
                {match:'all',rules:[{field:'email_report',operator:metric,value:'501'}]});
            assert.equal(await link.getAttribute('target'),'_blank');
            assert.equal(await link.getAttribute('rel'),'noopener');
        }
        for (const [width,columns] of [[1518,8],[1024,4],[390,2],[320,2]]) {
            await page.setViewportSize({width,height:1100});
            for (const theme of ['dark','light']) {
                await page.evaluate(dark => document.documentElement.classList.toggle('dark-mode',dark), theme==='dark');
                const layout = await cards.evaluateAll(items => items.map(el => ({
                    left:el.getBoundingClientRect().left, overflow:el.scrollWidth > el.clientWidth + 1
                })));
                assert.equal(new Set(layout.map(item => item.left)).size,columns);
                assert(!layout.some(item => item.overflow), 'Report cards fit at '+width);
                if (output) {
                    fs.mkdirSync(output,{recursive:true});
                    await report.screenshot({path:path.join(output,`email-report-${theme}-${width}.png`)});
                }
            }
        }
        // Accepted less failed is 140, but the 40 pending receipts are excluded from this comparison.
        assert.deepEqual(await render([{accepted:120, delivered:80, failed:10, bounced:10, delayed:2, opens:36},
            {accepted:32, delivered:20, failed:2, rejected:2, delayed:1, clicks:5, complaints:1, unsubscribed:3}]),
            ['40 pending','36.00%','5.00%','10.00%','3.00%','2.00%','1.00%','3.00%']);
        assert.deepEqual(await render([{accepted:4, failed:1, bounced:1}]), ['3 pending',...Array(7).fill('—')]);
        assert.equal((await render([{accepted:50000, delivered:50000, clicks:1}]))[2],'<0.01%');
        console.log('Email Report counts, receipt percentages, pending and empty states, and responsive layouts passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode=1; });
