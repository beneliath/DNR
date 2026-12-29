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
        require_once 'src/audience_rendering_helpers.php';
        require_once 'src/audience_giving_dashboard.php';
        $monthly = $argv[1] === 'Month';
        $end = new DateTimeImmutable('2026-11-03', new DateTimeZone('America/Chicago'));
        $start = $end->modify($monthly ? '-4 months' : '-2 days');
        $w = ['start'=>$start, 'today'=>$end, 'end'=>$end, 'days'=>$start->diff($end)->days+1];
        $url = static fn($p) => 'audience.php?'.http_build_query($p);
        $h = 'htmlspecialchars';
        $givingParams = ['scope'=>'subsplash', 'start'=>$start->format('Y-m-d'), 'end'=>$end->format('Y-m-d')];
        $fmtDay = static fn($date) => $date->format('M j, Y');
        $basis = $monthly ? 'gross' : 'net';
        $g[$monthly ? 'grossTimeline' : 'timeline'] = $monthly
            ? ['2026-07'=>[1,100000], '2026-08'=>[8,58400], '2026-09'=>[2,4200], '2026-10'=>[1,800], '2026-11'=>[0,0]]
            : ['2026-11-01'=>[1,100000], '2026-11-02'=>[8,58400], '2026-11-03'=>[0,0]];
        echo '<!doctype html><html lang="en">';
        renderPageHead('Giving trend', ['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-analytics.min.css','assets/css/pages/audience-mobile.min.css'],
            'scripts'=>['assets/js/audience.min.js']]);
        echo '<body class="audience-app" data-mm-workspace="workspace"><main class="audience-content">
            <div class="analytics-workspace giving-dashboard"><section class="analytics-card">
            <header><h2>Giving Over Selected Time</h2><span>'.($monthly ? 'Monthly' : 'Daily').' · USD</span></header>';
        echo '<div class="giving-chart-view" data-giving-basis="'.$basis.'">';
        require 'src/templates/audience/giving-trend.php';
        echo '</div>';
        require 'src/templates/audience/giving-trend-dialog.php';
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
            const requests = [];
            await page.context().route('http://giving.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/assets/')) return route.fulfill({path:path.join(root, 'src', url.pathname)});
                if (url.searchParams.get('api') === 'trend_gifts') {
                    const params = Object.fromEntries(url.searchParams);
                    requests.push(params);
                    const empty = ['2026-11-03','2026-11'].includes(params.bin);
                    const gift = {name:'Avery <Guest>',contact_id:7,donation_id:1,recurring:true,timestamp:'Nov 1, 2026, 6:00:00 AM CST',
                        method:'Card',net:'$25.00',gross:'$26.25',lifetime:'$75.00'};
                    const gifts = empty ? [] : [{...gift,thanked:true,cleaned:period==='Month',thank_you:{gift:gift.timestamp,
                        sent:'Nov 4, 2026, 9:00:00 AM CST',linked:true,recipient_id:17}},
                        {...gift,recurring:false,name:'Anonymous',contact_id:null,donation_id:null,lifetime:'—'},
                        {...gift,unmatched:true,name:'Subsplash Profile Unavailable',contact_id:null,donation_id:null}];
                    const unthanked = ['2026-11-02','2026-08'].includes(params.bin);
                    if (unthanked) {
                        for (const [i,manual_frequency] of ['monthly','quarterly','annually'].entries()) {
                            gifts.push({...gift,contact_id:8+i,donation_id:2+i,recurring:false,manually_recurring:true,
                                manual_frequency,no_email:i===0,cleaned:i===1,name:['Taylor','Blake','Drew'][i]});
                        }
                        gifts.push({...gift,contact_id:11,donation_id:5,recurring:false,name:'Casey'},...Array(17).fill(gifts[1]));
                    }
                    return route.fulfill({json:{gifts,net:unthanked?'$600.00':'$75.00',gross:unthanked?'$630.00':'$78.75',
                        known:gifts.length,unthanked_count:unthanked?2:0,
                        unthanked_url:unthanked?'audience.php?view=contacts&archived=all&rules=fixture':null}});
                }
                if (url.searchParams.get('view') === 'contacts') return route.fulfill({contentType:'text/html',body:'Connections'});
                if (url.searchParams.get('view') === 'contact') {
                    const body = execFileSync('php',['tests/browser/audience-tag-actions-fixture.php','editor','active','locked','2',
                        url.searchParams.toString(),'','contact'],{cwd:root,encoding:'utf8'});
                    return route.fulfill({contentType:'text/html',body});
                }
                if (url.pathname !== '/audience.php') return route.fulfill({status:404});
                return route.fulfill({contentType:'text/html', body:html});
            });
            await page.goto('http://giving.test/audience.php?view=analytics&section=giving');
            const chart = page.locator('.giving-trend');
            const tip = chart.locator('.giving-tooltip');
            const slider = chart.getByRole('slider', {name:'Giving by ' + period});
            const dialog = page.locator('#giving-trend-gifts');
            const previous = dialog.getByRole('button', {name:'Previous ' + period});
            const next = dialog.getByRole('button', {name:'Next ' + period});
            const segment = dialog.locator('.giving-segment-unthanked');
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
                if (touch) {
                    await page.touchscreen.tap(x, plot.y + 8);
                    await dialog.waitFor({state:'visible'});
                    assert.equal(await dialog.locator('h2').innerText(), 'Gifts · ' + date);
                    if (i === bins-1) await dialog.getByText('No gifts in this period.').waitFor();
                    else await dialog.locator('tbody tr').first().waitFor();
                    assert.equal(await segment.isVisible(),i===1);
                    if (i!==1) assert.equal(await segment.getAttribute('href'),null);
                    await dialog.getByRole('button',{name:'Close'}).tap();
                } else await page.mouse.move(x, plot.y + 8);
                assert.ok(await tip.isVisible());
                assert.deepEqual(await tip.locator('strong, span').allTextContents(), [date, count, amount]);
                assert.equal(await slider.getAttribute('aria-valuetext'), [date, count, amount].join(', '));
                const box = await tip.boundingBox();
                firstBox ??= box;
                assert.deepEqual(box, firstBox, 'Data box stays fixed across peaks and empty intervals');
                assert.ok(Math.abs(box.x + box.width / 2 - (plot.x + plot.width / 2)) < 1);
                assert.ok(box.width <= plot.width && plot.y - box.y - box.height >= 13,'Readout clears the chart and focus outline');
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
            if (touch) await slider.press('Enter');
            else await chart.locator('.giving-hit').nth(1).click();
            const row = dialog.locator('tbody tr').first();
            await row.waitFor();
            if (width <= 860) await dialog.locator('tbody tr[data-mm-card-row]').first().waitFor();
            assert.equal(requests.at(-1).bin, period === 'Month' ? '2026-08' : '2026-11-02');
            assert.equal(requests.at(-1).trend_basis,basis);
            assert.equal(requests.at(-1).scope,'subsplash');
            assert.equal(requests.at(-1).end,'2026-11-03');
            assert.deepEqual(await row.locator('td').allTextContents(),['Avery <Guest>','Nov 1, 2026, 6:00:00 AM CST','Card','$25.00','$26.25','$75.00']);
            assert.equal(await dialog.locator('tr a').count(),5);
            assert.ok(await dialog.getByRole('link',{name:'Segment Unthanked (2)',exact:true}).isVisible());
            assert.equal(await segment.locator('[aria-hidden=true]').textContent(),'↗');
            assert.equal(await segment.getAttribute('target'),'_blank');
            assert.equal(await segment.getAttribute('rel'),'noopener');
            assert.equal(await row.locator('guest').count(),0);
            const recurring = row.getByRole('img',{name:'Recurring gift'});
            assert.equal(await dialog.getByRole('img',{name:'Recurring gift'}).count(),2);
            const key = dialog.locator('.dialog-heading .giving-gift-legend');
            assert.ok(await key.isVisible());
            const legendRows = key.locator(':scope > span');
            assert.deepEqual(await legendRows.evaluateAll(rows=>rows.map(row=>Array.from(row.children,item=>item.lastChild.textContent))),
                [['Recurring','Thanked','No Email Address','Cleaned'],['Manually Recurring:','Monthly','Quarterly','Annual']]);
            assert.equal(await key.locator('[title],svg title,[data-tooltip]').count(),0,'Legend icons have no hover tooltips');
            const manualBadge = frequency=>dialog.getByRole('img',{name:'Manually recurring donor · '+frequency,exact:true});
            for (const frequency of ['monthly','quarterly','annually']) {
                for (const icon of [manualBadge(frequency),key.locator('[data-frequency="'+frequency+'"]')]) {
                    assert.equal(await icon.textContent(),frequency[0]);
                    assert.deepEqual(await icon.evaluate(el=>{
                        const s=getComputedStyle(el);
                        return [s.backgroundColor,s.borderStyle,s.borderRadius,s.width,s.height,s.fontSize];
                    }),['rgba(0, 0, 0, 0)','solid','50%','19px','19px','11px']);
                }
            }
            const manual = manualBadge('monthly');
            const manualBox = await manual.boundingBox();
            const manualLink = await dialog.getByRole('link',{name:'Taylor'}).boundingBox();
            assert.ok(manualBox.x + manualBox.width < manualLink.x);
            const missing = dialog.getByRole('img',{name:'No Email Address'});
            assert.equal(await missing.count(),1,'An unknown donor alone does not imply a missing email');
            assert.equal(await missing.getAttribute('title'),'No Email Address');
            const missingBox = await missing.boundingBox();
            assert.ok(manualBox.x + manualBox.width < missingBox.x && missingBox.x + missingBox.width < manualLink.x);
            const cleaned = dialog.getByRole('img',{name:'Cleaned email address'});
            assert.equal(await cleaned.count(),1);
            assert.equal(await cleaned.getAttribute('title'),'Cleaned email address');
            const cleanedBox = await cleaned.boundingBox();
            assert.equal(cleanedBox.x,missingBox.x);
            assert.equal(cleanedBox.width,missingBox.width);
            const envelope = row.getByRole('button',{name:'Why is this gift marked thanked?'});
            assert.equal(await dialog.locator('tbody .giving-thanked-badge').count(),1);
            assert.equal(await row.locator('.giving-mail-badge').count(),1,'Thanked and Cleaned share one icon slot');
            assert.equal((await envelope.getAttribute('aria-label')).includes('Cleaned email address'),period==='Month');
            assert.ok(await envelope.locator('svg').isVisible());
            if (touch) await envelope.tap();
            else await envelope.click();
            const match = page.getByRole('dialog',{name:'Why This Gift Is Marked as Thanked'});
            assert.match(await match.innerText(),/approved linked connection/);
            assert.match(await match.innerText(),/Nov 4, 2026/);
            assert.equal(await match.locator('a').getAttribute('href'),'audience.php?view=contact&id=17&tab=correspondence');
            await page.keyboard.press('Escape');
            assert.ok(await dialog.isVisible());
            assert.ok(await envelope.evaluate(el => el === document.activeElement));
            assert.ok(await key.locator('.giving-thanked-badge svg').isVisible());
            const keyBox = await key.boundingBox();
            const closeBox = await dialog.getByRole('button',{name:'Close'}).boundingBox();
            const segmentBox = await segment.boundingBox();
            const dialogBox = await dialog.boundingBox();
            const giftList = dialog.getByRole('region',{name:'Gift Details'});
            const scroll = await giftList.boundingBox();
            const note = await dialog.locator('.giving-gift-footer .audience-help').boundingBox();
            assert.ok(Math.min(segmentBox.y,note.y) >= scroll.y+scroll.height+24,
                'Leave at least 24px between the scrolling gift list and the footer');
            assert.ok(Math.abs(segmentBox.x+segmentBox.width-closeBox.x-closeBox.width)<1,
                'Segment Unthanked aligns with the dialog’s right edge');
            assert.ok(segmentBox.y+segmentBox.height <= dialogBox.y+dialogBox.height,'The segment link fits in the dialog');
            const legendBounds=await legendRows.evaluateAll(rows=>rows.map(row=>row.getBoundingClientRect()));
            assert.ok(legendBounds[1].top > legendBounds[0].bottom,'The legend separates gift status and manual frequency');
            if (width>=768) {
                assert.ok(note.x+note.width <= segmentBox.x);
                assert.ok(Math.abs(segmentBox.y+segmentBox.height/2-note.y-note.height/2)<1);
                assert.ok(legendBounds.every(r=>r.height<=22),'Each group fits on one line');
            } else {
                assert.ok(segmentBox.y >= note.y+note.height);
            }
            assert.ok(keyBox.y + keyBox.height <= (await dialog.locator('[role=status]').boundingBox()).y);
            if (width > 1000) {
                const title = await dialog.locator('h2').boundingBox();
                assert.ok(title.x+title.width <= keyBox.x);
                assert.ok(Math.abs(keyBox.y+keyBox.height/2-title.y-title.height/2)<1);
                assert.ok(closeBox.x - (keyBox.x + keyBox.width) >= 48, 'Leave space between the legend and the close button');
            } else {
                assert.ok(Math.abs(keyBox.x + keyBox.width - closeBox.x - closeBox.width) < 1);
            }
            const keyBadge = key.locator('.giving-recurring-badge');
            for (const icon of [recurring,keyBadge]) {
                assert.deepEqual(await icon.evaluate(el=>{
                    const letter=getComputedStyle(el,'::before');
                    return [letter.content,letter.fontSize];
                }),['"r"','11px']);
            }
            const badge = await recurring.boundingBox();
            assert.equal((await keyBadge.boundingBox()).width,badge.width);
            const name = await row.getByRole('link').boundingBox();
            const mail = await envelope.boundingBox();
            assert.ok(mail.x - (badge.x + badge.width) >= 12 && mail.x + mail.width < name.x,
                'Both icons fit beside the donor without covering the profile link');
            assert.equal(badge.height,badge.width);
            const rowBox = await row.boundingBox();
            assert.ok(badge.x >= rowBox.x && badge.x + badge.width < name.x,
                'Badge is in the left gutter ' + JSON.stringify({width,badge,name,rowBox}));
            for (const dark of [false,true]) {
                await page.evaluate(dark=>document.documentElement.classList.toggle('dark-mode',dark),dark);
                await segment.evaluate(el=>Promise.all(el.getAnimations().map(a=>a.finished)));
                assert.equal(await segment.evaluate(el=>getComputedStyle(el).backgroundColor), dark?'rgb(28, 32, 52)':'rgb(255, 255, 255)');
                const colors = await recurring.evaluate(el=>[getComputedStyle(el).backgroundColor,
                    getComputedStyle(el.parentNode.querySelector('a')).color,getComputedStyle(el).color]);
                assert.equal(colors[0],colors[1], 'Badge fill matches the donor name');
                assert.equal(await keyBadge.evaluate(el=>getComputedStyle(el).backgroundColor),colors[0], 'Legend matches the recurring badge');
                assert.equal(await manual.evaluate(el=>getComputedStyle(el).color),colors[1]);
                assert.equal(await envelope.locator('svg').evaluate(el=>getComputedStyle(el).stroke),colors[1]);
                assert.equal(await key.locator('.giving-thanked-badge svg').evaluate(el=>getComputedStyle(el).stroke),colors[1]);
                for (const icon of [missing,key.locator('.giving-no-email-badge')]) {
                    assert.equal(await icon.locator('svg').evaluate(el=>getComputedStyle(el).stroke),
                        dark?'rgb(255, 193, 109)':'rgb(173, 75, 8)','No Email uses the amber accent');
                }
                const red = dark ? 'rgb(255, 133, 138)' : 'rgb(186, 44, 67)';
                for (const icon of [cleaned,key.locator('.giving-cleaned-badge')]) {
                    assert.equal(await icon.locator('svg').evaluate(el=>getComputedStyle(el).stroke),red);
                }
                if (period==='Month') {
                    assert.equal(await envelope.locator('circle').first().evaluate(el=>getComputedStyle(el).fill),red,
                        'The clickable Thanked envelope retains a red alert for a cleaned address');
                }
                assert.notEqual(colors[0],colors[2], 'The letter contrasts with the circle');
            }
            assert.equal(await dialog.evaluate(el => el.scrollWidth > el.clientWidth),false);
            for (const position of [0,0.5,1]) {
                const gap = await giftList.evaluate(async (el,fraction)=>{
                    el.scrollTo({top:(el.scrollHeight-el.clientHeight)*fraction,behavior:'instant'});
                    await new Promise(requestAnimationFrame);
                    const bottom=el.getBoundingClientRect().top+el.clientHeight;
                    const rows=Array.from(el.querySelectorAll('tbody tr'),tr=>tr.getBoundingClientRect());
                    return bottom-rows.filter(r=>r.top<bottom-1).at(-1).bottom;
                },position);
                assert.ok(Math.abs(gap)<=1,'The last visible gift fits in full at width '+width+' and position '+position);
            }
            await giftList.evaluate(el=>el.scrollTo({top:0,behavior:'instant'}));
            const unmatched = dialog.locator('.giving-unmatched-donor');
            assert.equal(await unmatched.innerText(),'Subsplash Profile Unavailable');
            assert.ok(await unmatched.evaluate(label => {
                const style = getComputedStyle(label);
                return !label.closest('a') && !label.getAnimations().length && style.opacity === '1'
                    && style.color === getComputedStyle(label.closest('table').querySelector('th')).color;
            }), 'Unmatched gifts use the muted text color and never blink');
            await page.emulateMedia({reducedMotion:'reduce'});
            assert.equal(await unmatched.evaluate(el=>getComputedStyle(el).animationName),'none');
            assert.equal(await unmatched.evaluate(el=>getComputedStyle(el).opacity),'1');
            const [profile] = await Promise.all([page.context().waitForEvent('page'),
                touch ? row.locator('td').last().tap() : row.locator('td').nth(3).click()]);
            profile.setDefaultTimeout(4000);
            await profile.waitForURL('http://giving.test/audience.php?view=contact&id=7&tab=giving&donation=1#giving-gift-1');
            await profile.locator('.person-giving-history tr.activity-donation-match:target').waitFor();
            assert.equal(await profile.locator('.activity-donation-match').count(),1);
            assert.ok(await profile.locator('.activity-donation-match').evaluate(el=>{
                const bounds=el.getBoundingClientRect();
                return bounds.bottom > 0 && bounds.top < innerHeight;
            }),'The selected gift is in view');
            if (touch) await profile.locator('.activity-donation-match [data-giving-running-total]').waitFor();
            assert.equal(await profile.evaluate(() => window.opener),null);
            await profile.close();
            assert.ok(await dialog.isVisible());
            const [connections] = await Promise.all([page.waitForEvent('popup'),touch ? segment.tap() : segment.click()]);
            await connections.waitForURL('http://giving.test/audience.php?view=contacts&archived=all&rules=fixture');
            assert.equal(await connections.evaluate(()=>window.opener),null);
            await connections.close();
            assert.ok(await dialog.isHidden());
            assert.ok(await slider.evaluate(el => el === document.activeElement));
            await slider.press('Enter');
            await segment.waitFor();
            const selected = requests.at(-1);
            const position = await previous.boundingBox();
            await giftList.evaluate(el => el.scrollTop = el.scrollHeight);
            if (touch) await previous.tap();
            else await previous.click();
            await dialog.getByText('3 gifts · $75.00 net · $78.75 gross').waitFor();
            assert.equal(await dialog.locator('h2').innerText(), 'Gifts · ' + labels[0]);
            assert.deepEqual(requests.at(-1), {...selected,bin:period === 'Month' ? '2026-07' : '2026-11-01'});
            assert.equal(await dialog.locator('tbody tr').count(),3);
            assert.equal(await giftList.evaluate(el=>el.scrollTop),0);
            assert.ok(await segment.isHidden());
            assert.equal(await segment.getAttribute('href'),null);
            assert.ok(await previous.isDisabled());
            assert.deepEqual(await previous.boundingBox(),position,'Controls stay in place for shorter lists');
            const atStart = requests.length;
            await page.keyboard.press('ArrowLeft');
            assert.equal(await dialog.locator('h2').innerText(), 'Gifts · ' + labels[0]);
            if (touch) await next.tap();
            else await next.click();
            await segment.waitFor();
            assert.equal(requests.length,atStart+1);
            assert.deepEqual(requests.at(-1),selected);
            assert.equal(await dialog.locator('tbody tr').count(),24);
            assert.ok(await previous.isEnabled());
            for (let i=2; i<bins; i++) await page.keyboard.press('ArrowRight');
            await dialog.getByText('No gifts in this period.').waitFor();
            assert.equal(await dialog.locator('h2').innerText(), 'Gifts · ' + labels[2]);
            assert.equal(await dialog.locator('tbody tr').count(),0);
            assert.equal(await segment.getAttribute('href'),null);
            assert.ok(await next.isDisabled());
            await page.keyboard.press('ArrowRight');
            await page.keyboard.press('ArrowLeft');
            await row.waitFor();
            const lastViewed = await chart.locator('.giving-hit').nth(bins-2).getAttribute('data-date');
            assert.equal(await dialog.locator('h2').innerText(),'Gifts · ' + lastViewed);
            await page.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden'});
            assert.ok(await slider.evaluate(el => el === document.activeElement));
            assert.equal(await slider.inputValue(), String(bins-2));
            assert.equal(await tip.locator('strong').innerText(),lastViewed);
            assert.deepEqual(errors, []);
            await page.close();
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
