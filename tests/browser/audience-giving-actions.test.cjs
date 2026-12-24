'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const render = (source, ...args) => execFileSync('php', ['-r',source,...args], {cwd:root, encoding:'utf8', maxBuffer:16*1024*1024});
const editor = render('$argv[1]="editor";$taskOwners=[["id"=>1,"username"=>"TestEditor"]];$givingFunds=["sample"=>"Education"];require "tests/browser/audience-mobile-flow-fixture.php";');
const designer = render('require "tests/browser/audience-designer-order-fixture.php";');
function report(days) {
    return render("require 'src/functions.php';require 'src/audience_store.php';require 'src/audience_campaign_giving.php';"+
        "$id=42;$givingDays="+Number(days)+";$draft=['tracking'=>['clicks'=>true]];"+
        "$givingResponse=['delivery'=>['label'=>'After Delivery','audience'=>4,'donors'=>1,'gifts'=>2,'first'=>1,'recurring'=>0,'per_email'=>500,'cents'=>2000]];"+
        "echo '<!doctype html><html lang=\"en\">';renderPageHead('Report',['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-ui-standards.min.css'],'scripts'=>['assets/js/audience.min.js']]);"+
        "echo '<body class=\"audience-app\"><main class=\"audience-content\">';require 'src/templates/audience/campaign-giving.php';echo '</main></body></html>';");
}

function dashboard(query) {
    return render(`
        require 'src/functions.php';
        require 'src/audience_store.php';
        require_once 'src/audience_giving_dashboard.php';
        parse_str($argv[1], $_GET);
        $h = 'htmlspecialchars';
        $url = static fn($params) => 'audience.php?'.http_build_query($params);
        $now = new DateTimeImmutable('2026-12-15', new DateTimeZone('America/Chicago'));
        $error = '';
        try { $givingWindow = givingWindow($_GET, $now); }
        catch (InvalidArgumentException $e) { $error = $e->getMessage(); $givingWindow = givingWindow([], $now); }
        $givingData = ['known'=>0, 'count'=>0, 'net'=>0, 'previous'=>0, 'priorCount'=>0, 'priorDonors'=>0, 'retention'=>null, 'unmatchedCount'=>0, 'grossPaymentMethods'=>[],
            'cohorts'=>array_fill_keys(['all','first','returning','retained','lapsed'], []), 'summary'=>['mtd'=>0, 'ytd'=>0],
            'thankYouEmails'=>['total'=>match ($givingWindow['range']) {'90'=>1234, '30'=>34, default=>0}],
            'schedules'=>['available'=>false], 'groups'=>['Gift Type'=>[], 'Donor History'=>[]]];
        if ($givingWindow['range']==='custom' && $givingWindow['start']->format('Y-m-d')==='2026-12-14') {
            $size=audiencePageSize($_GET,'thank_you_size');
            $emails=paginationState(103,$size,$_GET['thank_you_page']??1)+['size'=>$size,'rows'=>[]];
            for ($i=$emails['offset']+1; $i<=min($emails['total'],$emails['offset']+$size); ++$i) {
                $emails['rows'][]=['id'=>$i,'recipient'=>$i===7?'reader@example.test':"donor$i@example.test",
                    'subject'=>match ($i) {
                        7=>'Thank you <reader>',
                        63=>substr(str_repeat('Thank you for your support. ',10),0,250),
                        64=>str_repeat('X',250),
                        default=>'Thank you.',
                    },'occurred_at'=>'2026-12-14 14:30:00'];
            }
            $givingData['cohorts']=['all'=>[1,2,3],'first'=>[1],'returning'=>[2,3],'retained'=>[2],'lapsed'=>[4]];
            $givingData['donorShares']=['first'=>33.3,'returning'=>66.7,'retained'=>33.3,'lapsed'=>0,'thank_you'=>66.7];
            $givingData['donors']=array_fill(1,4,['name'=>'Sample Donor','archived'=>false,'gifts'=>1,'net'=>100,'prior'=>0]);
            $emails['percentages']=['all'=>66.7,'first'=>100,'returning'=>50,'retained'=>100,'lapsed'=>0];
            $givingData['thankYouEmails']=$emails;
        }
        if ($givingWindow['range']==='30') {
            $inclusive=$givingWindow['scope']==='subsplash';
            $view='analytics';
            $givingFunds=[];
            $monthly=['amount_cents'=>1000,'status'=>'active','cadence'=>'FREQ=MONTHLY','started_at'=>null,
                'previous_cents'=>null,'designations'=>null,'contact_id'=>null];
            $rows=[['contact_id'=>7,'donor'=>'Example Donor','next_at'=>'2455-03-10 12:00:00']+$monthly];
            if ($inclusive) $rows[]=['next_at'=>'2027-01-10 12:00:00']+$monthly;
            $givingData['schedules']=['available'=>true]+givingScheduleProjections($rows,$now);
            $count=$inclusive?2:1;
            $net=$inclusive?126755:50000;
            $givingData=array_replace($givingData,['count'=>$count,'net'=>$net,'pendingCount'=>$count,'pendingNet'=>$net,'recurringDonors'=>0,
                'known'=>$count,'gross'=>$net+505,'fees'=>505,'grossPaymentMethods'=>['ach'=>$net+505],
                'unmatchedCount'=>$inclusive?1:0,'unmatchedNet'=>$inclusive?76755:0,
                'summary'=>['mtd'=>$net,'ytd'=>$net,'pending_mtd'=>$net,'pending_ytd'=>$net],
                'grossTimeline'=>['2026-12-14'=>[0,0],'2026-12-15'=>[$count,$net+505]],
                'timeline'=>['2026-12-14'=>[0,0],'2026-12-15'=>[$count,$net]],'paymentMethods'=>['ach'=>$net]]);
        }
        $methods=match ($givingWindow['range']) {
            '365'=>['card'=>500700,'check'=>441100,'ach'=>40900,'other'=>17300],
            'ytd'=>['card'=>474000,'check'=>455400,'ach'=>41600,'other'=>24300,'cash'=>4700],
            'mtd'=>['card'=>500000,'check'=>499997,'ach'=>2,'other'=>1],
            default=>[],
        };
        if ($methods) {
            $net=array_sum($methods);
            $day=$givingWindow['days']>120 ? '2026-12' : '2026-12-15';
            $givingData=array_replace($givingData,['count'=>count($methods),'net'=>$net,'paymentMethods'=>$methods,
                'timeline'=>[$day=>[count($methods),$net]]]);
            if ($givingWindow['range']!=='mtd') {
                $grossMethods=$methods;
                $grossMethods['card']+=15000;
                if ($givingWindow['range']==='365') {
                    unset($grossMethods['other']);
                    $givingData['timeline']=['2026-11'=>[1,$methods['other']],$day=>[3,$net-$methods['other']]];
                }
                $givingData=array_replace($givingData,['known'=>count($grossMethods),'gross'=>array_sum($grossMethods),
                    'grossTimeline'=>array_replace(array_fill_keys(array_keys($givingData['timeline']),[0,0]),
                        [$day=>[count($grossMethods),array_sum($grossMethods)]]),
                    'fees'=>15000,'grossPaymentMethods'=>$grossMethods]);
            }
        }
        echo '<!doctype html><html lang="en">';
        renderPageHead('Giving Dashboard', ['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-analytics.min.css'],
            'scripts'=>['assets/js/audience.min.js']]);
        echo '<body class="audience-app" data-mm-workspace="workspace"><section class="account-identity-banner">Account</section>
            <header class="audience-topbar">Search</header><main class="audience-content">
            <div class="audience-page-heading audience-sticky-heading"><h1>Giving Dashboard</h1></div><div class="audience-page-body">';
        if ($error) echo '<p role="alert">'.htmlspecialchars($error).'</p>';
        require 'src/templates/audience/giving-dashboard.php';
        echo '</div></main></body></html>';
    `, query);
}

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport:{width:1500,height:1000}});
        page.setDefaultTimeout(4500);
        const errors = [], saves = [];
        let waitForGiving, failGiving = false;
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*',async route=>{
            const req=route.request(),url=new URL(req.url());
            if (url.hostname!=='giving.test') return route.abort();
            if (url.pathname==='/audience.php') {
                if (req.method()==='GET') {
                    const view=url.searchParams.get('view');
                    if (view==='analytics') {
                        if (url.searchParams.get('api')==='thank_you_email') {
                            const id=url.searchParams.get('id');
                            if (id!=='7' && id!=='64') return route.fulfill({status:404});
                            return route.fulfill({json:{subject:id==='7'?'Thank you <reader>':'X'.repeat(250),sender:'gratitude@example.test',
                                contact_id:id==='7'?42:null,
                                recipient:id==='7'?'reader@example.test':'donor64@example.test',sent:'Dec 14, 2026',body_text:'Thank you <b>reader</b>'}});
                        }
                        if (req.resourceType()==='fetch') {
                            if (failGiving) return route.fulfill({status:503});
                            await waitForGiving;
                        }
                        return route.fulfill({contentType:'text/html',body:dashboard(url.search.slice(1))});
                    }
                    return route.fulfill({contentType:'text/html',body:view==='flow'?editor:view==='designer'?designer:report(url.searchParams.get('giving_days')||7)});
                }
                const data=Object.fromEntries(new URLSearchParams(req.postData()));
                saves.push(data);
                return route.fulfill({json:{version:2,errors:[],document:data.document?JSON.parse(data.document):undefined}});
            }
            const file=path.join(root,'src',url.pathname);
            if (url.pathname.startsWith('/assets/')&&fs.existsSync(file)) return route.fulfill({path:file});
            return route.fulfill({status:404});
        });
        await page.goto('https://giving.test/audience.php?view=flow');
        const trigger=page.locator('.flow-trigger-list select').first();
        await trigger.selectOption('gift_fund');
        await page.getByLabel('Fund or Sub-Fund').selectOption('sample');
        await trigger.selectOption('gift_large');
        await page.getByLabel('Net Gift Over (USD)').fill('1000.50');
        await page.locator('[data-flow-add=task]').click();
        await page.getByRole('combobox',{name:'Assign To'}).selectOption('1');
        await page.getByLabel('Due in Days').fill('2');
        await page.waitForResponse(r=>r.request().method()==='POST' && r.request().postData().includes('flow_save'));
        const doc=JSON.parse(saves.at(-1).document);
        assert.equal(doc.trigger.value,'1000.5');
        assert.equal(doc.nodes[0].assignee,1);
        assert.equal(doc.nodes[0].due_days,2);
        assert.ok(!saves.some(data=>data.operation==='activate'));

        await page.goto('https://giving.test/audience.php?view=designer&kind=template&id=7');
        await page.getByRole('button',{name:'Add Donate Block',exact:true}).click();
        const link='https://example.invalid/giving?fund=education&amount=25';
        await page.getByLabel('Subsplash Giving Link').fill(link);
        await page.waitForResponse(r=>r.request().method()==='POST' && r.request().postData().includes('design_save'));
        const blocks=JSON.parse(saves.at(-1).design).rows.flatMap(row=>row.columns.flat());
        assert.ok(blocks.some(b=>b.type==='button' && b.donate && b.url===link));
        await page.goto('https://giving.test/audience.php?view=campaign-delivery&id=42');
        const apply=page.getByRole('button',{name:'Apply'}), windowField=page.getByLabel('Attribution Window');
        const animation=()=>apply.evaluate(button=>getComputedStyle(button).animationName);
        assert.equal(await animation(),'none');
        await windowField.selectOption('3');
        assert.equal(await animation(),'mm-control-outline-blink');
        await windowField.selectOption('7');
        assert.equal(await animation(),'none');
        await page.setViewportSize({width:390,height:844});
        await page.emulateMedia({reducedMotion:'reduce'});
        await windowField.selectOption('14');
        assert.equal(await animation(),'none');
        assert.equal(await apply.evaluate(button=>getComputedStyle(button).outlineStyle),'solid');
        await Promise.all([page.waitForURL(/giving_days=14#giving-response/),apply.click()]);
        assert.equal(await windowField.inputValue(),'14');
        assert.equal(await apply.getAttribute('aria-description'),null);
        const paymentCard=page.locator('.giving-methods');
        const net=paymentCard.getByRole('radio',{name:'Net',exact:true});
        const gross=paymentCard.getByRole('radio',{name:'Gross',exact:true});
        const trendCard=page.locator('.giving-time');
        const trendNet=trendCard.getByRole('radio',{name:'Net',exact:true});
        const trendGross=trendCard.getByRole('radio',{name:'Gross',exact:true});
        const trendCursor=trendCard.getByRole('slider');
        const trendView=trendCard.locator('.giving-chart-view:visible');
        const chart=page.locator('.giving-method-chart:visible');
        await page.context().route('https://giving.test/audience.php?view=contacts&**',route=>route.fulfill({contentType:'text/html',body:'Connections'}));
        const openSegment=async action=>{
            const original=page.url();
            const [tab]=await Promise.all([page.waitForEvent('popup'),action()]);
            await tab.waitForLoadState();
            const query=new URL(tab.url()).searchParams;
            assert.equal(query.get('view'),'contacts');
            assert.equal(query.get('archived'),'all');
            assert.equal(await tab.evaluate(()=>window.opener),null);
            await tab.close();
            assert.equal(page.url(),original);
            const filters=JSON.parse(query.get('rules'));
            assert.equal(filters.rules.length,1);
            return filters.rules[0];
        };
        const clickCardEdge=async card=>{
            assert.equal(await card.getAttribute('title'),null);
            await page.mouse.move(0,0);
            await card.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
            const border=()=>card.evaluate(el=>getComputedStyle(el).borderColor);
            const normal=await border();
            const box=await card.boundingBox();
            const x=box.x+box.width-11,y=box.y+box.height-13;
            await page.mouse.move(x,y);
            assert.notEqual(await border(),normal);
            return openSegment(()=>page.mouse.click(x,y));
        };
        const donorHelp=page.locator('#giving-donors > .giving-cards + .audience-help');
        const fees=page.locator('#giving-summary .analytics-card').filter({hasText:'Processing Fees'});
        const feeShare=fees.locator('.giving-fee-share');
        for (const width of [1500,390]) {
            await page.setViewportSize({width,height:800});
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&cohort=all#giving-donors');
            assert.ok(await donorHelp.isVisible());
            assert.deepEqual(await donorHelp.locator('strong').allTextContents(),
                ['All Donors','First-Time Donors','Returning Donors','Retained Donors','Lapsed Donors','Thank You Emails']);
            assert.ok(await donorHelp.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await page.evaluate(()=>window.scrollTo({top:0,behavior:'instant'}));
            const questions=page.locator('.analytics-report-prompts .analytics-ai-question');
            const checkQuestions=async (scope,start) => {
                const links=await questions.evaluateAll(items=>items.map(item=>[item.textContent.trim(),item.href]));
                assert.deepEqual(links.map(([text])=>text),['How did net giving change?',
                    'How much did we pay in processing fees?','What share of net giving came from recurring gifts?']);
                for (const [prompt,href] of links) {
                    assert.deepEqual(Object.fromEntries(new URL(href).searchParams),{view:'assistant',mode:'analytics',
                        dataset:'giving',start,end:'2026-12-15',compare:'previous',scope,prompt});
                }
            };
            await checkQuestions('subsplash','2026-09-17');
            const thankYou=page.locator('#giving-donors .giving-cards > a').filter({hasText:'Thank You Emails'});
            assert.equal(await thankYou.locator('strong').innerText(),'1,234');
            const period=page.locator('[data-giving-filters] select[name=range]');
            assert.equal(await period.locator('option').first().textContent(),'Today');
            assert.equal(await period.inputValue(),'90');
            assert.equal(await feeShare.count(),0,'No fee percentage for an empty period');
            assert.match(await page.locator('.giving-methods').innerText(),/No gifts in this period/);
            assert.equal(await page.locator('#giving-recurring a.giving-segment').count(),0);
            assert.match(await trendCard.innerText(),/No gifts in this period/);
            const prompts=await page.locator('.analytics-report-prompts').boundingBox();
            const reportArea=await page.locator('.giving-dashboard').boundingBox();
            assert.ok(width===390 ? prompts.y+prompts.height<=reportArea.y : prompts.x+prompts.width<=reportArea.x);
            assert.ok(await questions.evaluateAll(items=>items.every(el=>el.scrollWidth<=el.clientWidth)));
            const toggle=page.getByRole('switch',{name:'Hide Non-Attributable Gifts'});
            assert.equal(await toggle.getAttribute('aria-checked'),'false');
            assert.match(await page.locator('.giving-scope-note').innerText(),/No unmatched/);
            assert.ok(await toggle.evaluate(el=>Math.abs(el.getBoundingClientRect().right-el.form.getBoundingClientRect().right)<2));
            const original=await toggle.elementHandle();
            const position=await toggle.boundingBox();
            const cards=await page.locator('#giving-summary').boundingBox();
            if (width===390) {
                // Mobile tables add disclosure controls that aren't in the server response.
                await page.locator('#giving-donor-list').evaluate(list=>{
                    const button=document.createElement('button');
                    button.setAttribute('aria-controls','mobile-donor-details');
                    list.append(button);
                });
            }
            let release;
            waitForGiving=new Promise(resolve=>{release=resolve;});
            await toggle.click();
            await page.locator('.page-loading-indicator').waitFor({state:'visible'});
            assert.deepEqual(await toggle.boundingBox(),position);
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            // Keep the viewport on the filters for the position checks below.
            await gross.evaluate(input=>input.click());
            assert.ok(await trendGross.isChecked());
            release();
            await page.waitForURL(/scope=audience/);
            await page.locator('.page-loading-indicator').waitFor({state:'detached'});
            assert.ok(await gross.isChecked() && await trendGross.isChecked());
            await trendNet.evaluate(input=>input.click());
            assert.ok(await net.isChecked());
            assert.ok(await original.evaluate(el=>el.isConnected));
            assert.deepEqual(await toggle.boundingBox(),position);
            assert.equal((await page.locator('#giving-summary').boundingBox()).y,cards.y);
            assert.equal(await page.locator('.giving-scope-note').innerText(),'');
            await period.selectOption('30');
            await checkQuestions('audience','2026-09-17');
            await page.evaluate(()=>window.scrollTo({top:120,behavior:'instant'}));
            await Promise.all([page.waitForURL(/range=30/),apply.click()]);
            assert.equal(new URL(page.url()).hash,'');
            assert.equal(await page.evaluate(()=>window.scrollY),0, `Apply should return to the top at ${width}px`);
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(await chart.locator('.giving-method-label strong').innerText(),'$500.00');
            assert.equal(await fees.locator('strong').innerText(),'$5.05');
            assert.equal(await feeShare.innerText(),'1.0% of gross','Use $505.05 gross, including pending ACH');
            const amountBox=await fees.locator('strong').boundingBox();
            const rateBox=await feeShare.boundingBox();
            const totalBox=await fees.locator('.giving-card-total').boundingBox();
            if (width===390) {
                assert.ok(rateBox.y>=amountBox.y+amountBox.height,'Narrow cards stack the percentage below the amount');
                assert.ok(await fees.locator('h2,strong,small').evaluateAll(items=>
                    items.every(el=>getComputedStyle(el).textAlign==='center')),'The stacked card is centered');
                assert.ok(Math.abs(rateBox.x+rateBox.width/2-totalBox.x-totalBox.width/2)<1,'The stacked percentage is centered');
            } else {
                assert.ok(Math.abs(rateBox.x+rateBox.width-totalBox.x-totalBox.width)<1,'The fee percentage sits at the right edge');
                assert.ok(rateBox.x>amountBox.x+amountBox.width && rateBox.y<amountBox.y+amountBox.height,
                    'The percentage sits alongside the fee amount');
            }
            assert.ok(await fees.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'The rate fits the card');
            assert.equal(await thankYou.locator('strong').innerText(),'34');
            const recurring=page.locator('#giving-recurring');
            const projections=recurring.locator('.giving-cards strong');
            assert.deepEqual(await projections.allTextContents(),['0','—','—']);
            assert.match(await recurring.locator('a.giving-segment').innerText(),/Recurring Donors.*Nov 16 – Dec 15, 2026/s);
            assert.deepEqual(await clickCardEdge(recurring.locator('a.giving-segment')),{
                field:'giving:recurring_payment',operator:'between',value:'2026-11-16',end_date:'2026-12-15',timezone:'America/Chicago'
            });
            assert.deepEqual(await clickCardEdge(page.locator('#giving-summary a.giving-segment')),{
                field:'giving:payment_method',operator:'net',value:'any',period:'between',
                start_date:'2026-11-16',end_date:'2026-12-15',timezone:'America/Chicago'
            });
            assert.ok(await recurring.getByText('Check dates in Subsplash').isVisible());
            assert.ok(await recurring.locator('#giving-schedule-list').isHidden());
            const flagged=recurring.locator('tbody tr').first().locator('td');
            assert.match(await flagged.nth(6).textContent(),/2455.*Check date/s);
            assert.deepEqual((await flagged.allTextContents()).slice(-2),['—','—']);
            await checkQuestions('audience','2026-11-16');
            await Promise.all([page.waitForURL(/scope=subsplash/),toggle.click()]);
            // Keep the hover tooltip from covering the legend as keyboard focus scrolls to the charts.
            await page.mouse.move(0,0);
            assert.equal(await toggle.getAttribute('aria-checked'),'false');
            await checkQuestions('subsplash','2026-11-16');
            assert.deepEqual(await projections.allTextContents(),['0','$10.00','$120.00']);
            assert.match(await recurring.locator('.giving-projections small').innerText(),/1 of 2 active schedules at the last sync/);
            assert.equal(await thankYou.locator('strong').innerText(),'34');
            assert.deepEqual(await chart.locator('.giving-method-label > *').allTextContents(),['ACH','$1,267.55','(100.00%)']);
            const note=page.locator('.giving-scope-note');
            assert.match(await note.innerText(),/1 gift · \$767\.55 net without a matching audience email/);
            assert.match(await note.innerText(),/Includes 2 pending ACH gifts totaling \$1,267\.55 net, subject to bank clearance\./);
            assert.ok(await note.evaluate(el=>el.scrollWidth<=el.clientWidth));
            assert.equal(await page.locator('#giving-summary small').filter({hasText:'$1,267.55 pending ACH'}).count(),2);
            assert.equal(await feeShare.innerText(),'0.4% of gross','The rate follows the updated gift scope');
            assert.equal(new URL(page.url()).searchParams.get('scope'),'subsplash');
            assert.ok(await page.locator('a[href*="cohort=retained"][href*="scope=subsplash"]').count());
            assert.ok(await trendNet.isChecked());
            assert.match(await trendView.innerText(),/Net giving · peak \$1,267\.55/);
            await trendNet.press('ArrowRight');
            assert.ok(await trendGross.isChecked());
            assert.ok(await gross.isChecked());
            assert.match(await trendView.innerText(),/Gross giving · peak \$1,272\.60/);
            await trendCursor.focus();
            assert.equal(await trendCursor.getAttribute('aria-valuetext'),'Tue, Dec 15, 2026, 2 gifts, $1,272.60 gross');
            assert.equal(await chart.locator('.giving-method-label strong').innerText(),'$1,272.60');
            await Promise.all([page.waitForURL(/scope=audience/),toggle.press('Space')]);
            assert.ok(await gross.isChecked());
            assert.ok(await trendGross.isChecked());
            await trendCursor.focus();
            assert.equal(await trendView.locator('[data-giving-amount]').innerText(),'$505.05 gross');
            assert.equal(await chart.locator('.giving-method-label strong').innerText(),'$505.05');
            await gross.press('ArrowLeft');
            assert.ok(await trendNet.isChecked());
            assert.ok(await net.isChecked());
            await trendCursor.focus();
            assert.equal(await trendView.locator('[data-giving-amount]').innerText(),'$500.00 net');
            assert.equal(await chart.locator('.giving-method-label strong').innerText(),'$500.00');
            assert.equal(await note.innerText(),'Includes 1 pending ACH gift totaling $500.00 net, subject to bank clearance.');
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(new URL(page.url()).searchParams.get('range'),'30');
            failGiving=true;
            await toggle.click();
            await page.locator('[data-giving-error]').waitFor({state:'visible'});
            assert.equal(await note.innerText(),'Includes 1 pending ACH gift totaling $500.00 net, subject to bank clearance.');
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(new URL(page.url()).searchParams.get('scope'),'audience');
            await checkQuestions('audience','2026-11-16');
            failGiving=false;
            await period.selectOption('today');
            await Promise.all([page.waitForURL(/range=today/),apply.click()]);
            assert.equal(await period.inputValue(),'today');
            assert.equal(await thankYou.locator('strong').innerText(),'0');
            await checkQuestions('audience','2026-12-15');
            assert.match(await page.locator('.giving-context').innerText(),/Dec 15, 2026 – Dec 15, 2026 compared with Dec 14, 2026 – Dec 14, 2026/);
            await page.getByRole('textbox',{name:/Custom End/}).fill('11/01/2026');
            await Promise.all([page.waitForURL(/range=custom/),apply.click()]);
            assert.ok(await page.getByRole('alert').evaluate(el=>el.getBoundingClientRect().top
                >= document.querySelector('.audience-sticky-heading').getBoundingClientRect().bottom));
        }
        for (const [range,lines] of [['365',4],['ytd',5],['mtd',0]]) {
            await page.setViewportSize({width:2100,height:900});
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&range='+range);
            const trend=await page.locator('.giving-time').boundingBox();
            const methods=await page.locator('.giving-methods').boundingBox();
            assert.ok(Math.abs(trend.width-2*methods.width)<1 && trend.y===methods.y);
            const boxes=await chart.locator('path:visible').evaluateAll(paths=>paths.map(path=>path.getBoundingClientRect().toJSON()));
            assert.equal(boxes.length,lines);
            for (const [i,a] of boxes.entries()) for (const b of boxes.slice(i+1)) {
                assert.ok(Math.max(a.left-b.right,b.left-a.right,a.top-b.bottom,b.top-a.bottom)>5,
                    'All payment connectors have separate bounds with visible space between strokes');
            }
            assert.equal(await chart.locator('.giving-method-label').count(),range==='ytd'?5:4);
            if (lines) {
                assert.ok(Math.abs((await chart.locator('svg').boundingBox()).width-120)<1);
                assert.ok(await chart.locator('path').evaluateAll(paths=>paths.every(p=>p.getAttribute('d').includes('C')
                    && getComputedStyle(p).strokeWidth==='1.5px')));
            }
            assert.ok(await net.isChecked());
            assert.ok(await trendNet.isChecked());
            const points=await trendView.locator('.amount-line').getAttribute('points');
            await gross.check();
            assert.ok(await trendGross.isChecked());
            if (range==='mtd') {
                assert.equal(await feeShare.count(),0,'No percentage when fee details are unavailable');
                assert.equal(await chart.count(),0);
                assert.match(await page.locator('.giving-methods').innerText(),/Gross amounts are unavailable/);
                assert.match(await trendView.innerText(),/Gross amounts are unavailable/);
                assert.equal(await trendCursor.count(),0);
                continue;
            }
            if (range==='365') {
                assert.equal(await fees.locator('small').innerText(),'3 of 4 gifts with fee details');
                assert.equal(await feeShare.innerText(),'1.5% of gross','Use only the $9,977 with fee details');
                assert.equal(await chart.locator('.giving-method-label').count(),3);
                assert.match(await paymentCard.locator('.giving-chart-view:visible small').innerText(),/Partial · 3 of 4 gifts/);
                assert.match(await trendView.innerText(),/Partial · 3 of 4 gifts/);
                assert.notEqual(await trendView.locator('.amount-line').getAttribute('points'),points);
                await trendCursor.focus();
                assert.equal(await trendCursor.getAttribute('aria-valuetext'),'December 2026, 3 gifts, $9,977.00 gross');
                await page.locator('[data-giving-filters] select[name=range]').selectOption('ytd');
                await Promise.all([page.waitForURL(/range=ytd/),apply.click()]);
                assert.ok(await gross.isChecked());
                assert.ok(await trendGross.isChecked());
                assert.match(await trendView.innerText(),/Gross giving · peak \$10,150\.00/);
                assert.equal(await feeShare.innerText(),'1.5% of gross','Round the new period’s fee percentage to one decimal');
                continue;
            }
            assert.deepEqual(await chart.locator('.giving-method-label.giving-method-card > *').allTextContents(),['Card','$4,890.00','(48.18%)']);
            const cardLabel=chart.locator('.giving-method-label.giving-method-card');
            const cardSlice=chart.locator('svg a.giving-method-card');
            await cardLabel.hover();
            assert.equal(await chart.locator('a.is-highlighted').count(),2);
            assert.equal(await chart.locator('svg a.giving-method-card.is-highlighted').count(),1);
            await page.waitForFunction(()=>{
                const g=document.querySelector('.giving-method-chart svg a.is-highlighted g');
                return g && g.getCTM().e-g.ownerSVGElement.getCTM().e>4;
            });
            assert.equal(await cardSlice.getAttribute('href'),await cardLabel.getAttribute('href'));
            assert.deepEqual(await openSegment(()=>cardLabel.click()),{
                field:'giving:payment_method',operator:'gross',value:'card',period:'between',
                start_date:'2026-01-01',end_date:'2026-12-15',timezone:'America/Chicago'
            });
            await trendNet.check();
            assert.ok(await net.isChecked());
            assert.deepEqual(await chart.locator('.giving-method-label.giving-method-cash > *').allTextContents(),['Cash','$47.00','(0.47%)']);
            await chart.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
            const cash=await chart.locator('svg a.giving-method-cash g').evaluate(group=>{
                const move=group.transform.baseVal.getItem(0).matrix;
                const point=new DOMPoint(move.e*45/6,move.f*45/6).matrixTransform(group.ownerSVGElement.getScreenCTM());
                return {x:point.x,y:point.y};
            });
            await page.mouse.move(cash.x,cash.y);
            assert.equal(await chart.locator('.giving-method-label.giving-method-cash.is-highlighted').count(),1);
            const sliceRule=await openSegment(()=>page.mouse.click(cash.x,cash.y));
            assert.equal(sliceRule.value,'cash');
            assert.equal(sliceRule.operator,'net');
            await page.mouse.move(0,0);
            for (const dark of [false,true]) {
                await page.evaluate(dark=>document.documentElement.classList.toggle('dark-mode',dark),dark);
                const colors=await chart.evaluate(el=>({
                    lines:[...el.querySelectorAll('path')].map(path=>getComputedStyle(path).stroke),
                    labels:[...el.querySelectorAll('.giving-method-label')].map(label=>
                        [...label.children].map(item=>getComputedStyle(item).color).join(' '))
                }));
                assert.equal(new Set(colors.lines).size,5);
                assert.equal(new Set(colors.labels).size,1,'All legend text follows the theme, regardless of payment method');
            }
            for (const width of [1440,390,320]) {
                await page.setViewportSize({width,height:850});
                assert.ok(await chart.evaluate(el=>el.scrollWidth<=el.clientWidth));
                assert.ok(await trendCard.locator('header').evaluate(el=>el.scrollWidth<=el.clientWidth));
                if (width<=390) {
                    if (width===320) assert.equal(await chart.locator('path:visible').count(),0);
                    assert.ok(await page.locator('.giving-charts').evaluate(charts=>
                        charts.querySelector('.giving-methods').getBoundingClientRect().top
                        >=charts.querySelector('.giving-time').getBoundingClientRect().bottom));
                }
            }
        }
        await page.setViewportSize({width:1500,height:900});
        await page.goto('https://giving.test/audience.php?view=analytics&section=giving&range=custom&start=2026-12-14&end=2026-12-14');
        const list=page.locator('#giving-donor-list');
        const heading=page.getByRole('button',{name:'Donor Activity & Communication in Selected Period'});
        const letters=page.locator('#giving-donors .giving-cards a[href*="cohort=thank_you"]');
        const allDonors=page.locator('[data-giving-cohort=all]');
        const shares=page.locator('#giving-donors .giving-donor-shares > span:visible');
        const orange=await page.locator('.giving-scope-note').evaluate(el=>getComputedStyle(el).color);
        const blue=await allDonors.evaluate(el=>getComputedStyle(el).color);
        assert.notEqual(blue,orange);
        assert.notEqual(blue,await letters.evaluate(el=>getComputedStyle(el).color));
        const checkShares=async(card)=>{
            const expected=card===allDonors?blue:orange;
            assert.deepEqual(await shares.allTextContents(),card===allDonors
                ? ['33.3%','66.7%','33.3%','0%','66.7%'] : ['66.7%','100%','50%','100%','0%']);
            assert.ok(await card.evaluate((a,color)=>[a,a.querySelector('strong')].every(el=>getComputedStyle(el).color===color),expected));
            assert.ok(await shares.evaluateAll((nodes,color)=>nodes.every(el=>{
                const box=el.getBoundingClientRect();
                const figures=el.closest('.giving-donor-figures');
                return getComputedStyle(el).color===color && box.left>figures.querySelector('strong').getBoundingClientRect().right
                    && Math.abs(box.right-figures.getBoundingClientRect().right)<1;
            }),expected));
        };
        assert.equal(await heading.getAttribute('aria-expanded'),'false');
        assert.ok(await donorHelp.isVisible());
        await checkShares(allDonors);
        await letters.hover();
        await checkShares(letters);
        await heading.hover();
        await checkShares(allDonors);
        await page.locator('[data-giving-cohort=lapsed]').focus();
        await page.keyboard.press('Tab');
        await checkShares(letters);
        await Promise.all([page.waitForURL(/cohort=thank_you/),letters.click()]);
        await page.mouse.move(0,0);
        await checkShares(letters);
        await allDonors.hover();
        await checkShares(allDonors);
        await heading.hover();
        await checkShares(letters);
        assert.ok(await list.isVisible());
        assert.ok(await donorHelp.isVisible());
        const received=list.getByRole('link',{name:'Received Thank You Email(s)',exact:true});
        const missing=list.getByRole('link',{name:'Did NOT Receive Thank You Email',exact:true});
        assert.equal(await list.locator('.giving-email-lists > span').innerText(),'•');
        assert.equal(await missing.locator('strong').innerText(),'NOT');
        assert.equal(await missing.getAttribute('target'),'_blank');
        assert.equal(await missing.getAttribute('rel'),'noopener');
        assert.equal(await received.getAttribute('target'),null);
        const dates={value:'2026-12-14',end_date:'2026-12-14',timezone:'America/Chicago'};
        for (const [link,rules] of [
            [received,[{field:'giving:thank_you',operator:'between',...dates}]],
            [missing,[{field:'giving:date',operator:'between',...dates},{field:'giving:thank_you',operator:'not_between',...dates}]]
        ]) {
            const params=new URL(await link.getAttribute('href'),page.url()).searchParams;
            assert.equal(params.get('view'),'contacts');
            assert.deepEqual(JSON.parse(params.get('rules')),{match:'all',rules});
        }
        const readerRow=list.locator('[data-thank-you-email="7"]');
        const shading=()=>readerRow.evaluate(row=>[row,row.cells[0]].map(el=>getComputedStyle(el).backgroundColor));
        await page.mouse.move(0,0);
        const normalRow=await shading();
        await readerRow.hover();
        assert.notDeepEqual(await shading(),normalRow);
        await list.getByText('Thank you <reader>').click();
        const reader=page.locator('#giving-email-reader');
        await reader.locator('article').waitFor({state:'visible'});
        assert.equal(await reader.locator('[data-email-field=body_text]').textContent(),'Thank you <b>reader</b>');
        assert.equal(await reader.locator('button,input,textarea,[contenteditable]').count(),1);
        const profile=reader.getByRole('link',{name:'reader@example.test'});
        assert.equal(await profile.getAttribute('href'),'audience.php?view=contact&id=42');
        assert.equal(await profile.getAttribute('target'),'_blank');
        assert.equal(await profile.getAttribute('rel'),'noopener');
        await reader.getByRole('button',{name:'Close'}).click();
        await reader.waitFor({state:'hidden'});
        await page.mouse.move(0,0);
        assert.deepEqual(await shading(),normalRow,'Closing the reader clears the row highlight');
        assert.ok(await readerRow.locator('button[aria-haspopup=dialog]').evaluate(el=>el===document.activeElement));
        await readerRow.locator('button[aria-haspopup=dialog]').click();
        await reader.locator('article').waitFor({state:'visible'});
        await page.keyboard.press('Escape');
        await reader.waitFor({state:'hidden'});
        assert.deepEqual(await shading(),normalRow,'Escape clears the row even with the pointer over it');
        await page.mouse.move(0,0);
        await readerRow.hover();
        assert.notDeepEqual(await shading(),normalRow,'Hover works again after leaving the row');
        const emails=list.locator('.giving-emails');
        const columns=()=>emails.locator('thead th').evaluateAll(cells=>cells.map(cell=>cell.offsetWidth));
        const initial=await columns();
        for (let n=1;n<=5;n++) {
            if (n>1) await Promise.all([page.waitForURL(new RegExp('thank_you_page='+n)),list.locator('[aria-label="Next Page"]').click()]);
            assert.equal(await emails.locator('tbody tr').count(),n===5?3:25);
            assert.deepEqual(await columns(),initial,'Recipient, Subject and Sent must stay aligned on page '+n);
            assert.ok(await emails.evaluate(table=>{
                const {clientWidth,scrollWidth}=table.parentElement;
                return scrollWidth<=clientWidth+1 && table.rows[0].cells[0].offsetWidth>clientWidth/4
                    && [...table.rows].every(row=>[...row.cells].every(cell=>cell.scrollWidth<=cell.clientWidth+1));
            }),'All three columns must fit without clipping or horizontal scrolling on page '+n);
            if (n===3) {
                const subject=emails.locator('[data-thank-you-email="64"] td:nth-child(2)');
                assert.equal(await subject.textContent(),'X'.repeat(74)+' [...]');
                await subject.click();
                await reader.locator('article').waitFor({state:'visible'});
                assert.equal(await reader.locator('h2').textContent(),'X'.repeat(250));
                assert.equal(await reader.locator('[data-email-field=recipient]').textContent(),'donor64@example.test');
                assert.equal(await reader.getByRole('link').count(),0,'An unavailable profile must not reuse the previous link');
                assert.ok(await reader.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
                await reader.getByRole('button',{name:'Close'}).click();
            }
        }
        await page.reload();
        assert.ok(await list.isHidden());
        assert.equal(await heading.getAttribute('aria-expanded'),'false');
        assert.ok(await donorHelp.isVisible());
        await checkShares(letters);
        await letters.click();
        assert.ok(await list.isVisible());
        await page.locator('[data-giving-cohort=first]').click();
        await page.mouse.move(0,0);
        assert.equal(await shares.count(),0);
        await allDonors.hover();
        await checkShares(allDonors);
        await allDonors.click();
        await page.mouse.move(0,0);
        await checkShares(allDonors);
        await page.reload();
        await checkShares(allDonors);
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
