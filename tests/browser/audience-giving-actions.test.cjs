'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium,webkit,firefox} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const render = (source, ...args) => execFileSync('php', ['-r',source,...args], {cwd:root, encoding:'utf8', maxBuffer:16*1024*1024});
const editor = render('$argv[1]="editor";$taskOwners=[["id"=>1,"username"=>"TestEditor"]];$givingFunds=["sample"=>"Education"];require "tests/browser/audience-mobile-flow-fixture.php";');
const designer = render('require "tests/browser/audience-designer-order-fixture.php";');
function contrast(a,b) {
    const luminance=rgb=>rgb.match(/\d+/g).slice(0,3).reduce((sum,channel,i)=>{
        const v=Number(channel)/255;
        const linear=v<=.04045 ? v/12.92 : ((v+.055)/1.055)**2.4;
        return sum+linear*[.2126,.7152,.0722][i];
    },0);
    const x=luminance(a),y=luminance(b);
    return (Math.max(x,y)+.05)/(Math.min(x,y)+.05);
}

function report(days) {
    return render("require 'src/functions.php';require 'src/audience_store.php';require 'src/audience_campaign_giving.php';"+
        "$id=42;$givingDays="+Number(days)+";$draft=['tracking'=>['clicks'=>true]];"+
        "$givingResponse=['delivery'=>['label'=>'After Delivery','audience'=>4,'donors'=>1,'gifts'=>2,'first'=>1,'recurring'=>0,'per_email'=>500,'cents'=>2000]];"+
        "echo '<!doctype html><html lang=\"en\">';renderPageHead('Report',['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-ui-standards.min.css'],'scripts'=>['assets/js/audience.min.js']]);"+
        "echo '<body class=\"audience-app\" data-mm-workspace=\"workspace\"><main class=\"audience-content\">';require 'src/templates/audience/campaign-giving.php';echo '</main></body></html>';");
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
        $canManage=$canDelete=true;
        $audience=['version'=>4,'settings_json'=>'{"giving_goals":{"monthly":80000,"annual":1200000}}'];
        $csrf='<input type="hidden" name="csrf_token" value="fixture">';
        $givingData = ['known'=>0, 'count'=>0, 'net'=>0, 'previous'=>0, 'priorCount'=>0, 'priorDonors'=>0, 'retention'=>null, 'unmatchedCount'=>0, 'grossPaymentMethods'=>[],
            'cohorts'=>array_fill_keys(['all','first','returning','retained','reactivated','other','lapsed','needs_thanks'], []), 'summary'=>['mtd'=>0, 'ytd'=>0],
            'thankYouEmails'=>['total'=>match ($givingWindow['range']) {'90'=>1234, '30'=>34, default=>0},'uniqueDonors'=>0],
            'schedules'=>['available'=>false], 'groups'=>['Donor History'=>[], 'Gift Type'=>[]]];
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
            $year=$givingWindow['compare']==='year';
            $givingData['cohorts']=['all'=>[1,2,3],'first'=>[1],'returning'=>[2,3],'retained'=>[2],'lapsed'=>[4],
                'reactivated'=>$year?[]:[3],'other'=>$year?[3]:[],'needs_thanks'=>[3]];
            $givingData['priorDonors']=2;
            $givingData['donorShares']=['first'=>33.3,'returning'=>66.7,'retained'=>33.3,'lapsed'=>50,'reactivated'=>$year?0:33.3,'other'=>$year?33.3:0,'needs_thanks'=>33.3,'unmatched_pending'=>0];
            $givingData['donors']=array_fill(1,4,['name'=>'Sample Donor','archived'=>false,'gifts'=>1,'net'=>100,'prior'=>0]);
            // These two report fixtures have a different status for the donor awaiting thanks.
            if ($year ? $givingWindow['hideCleaned'] : $givingWindow['hideNoEmail']) {
                $givingData['cohorts']['needs_thanks']=[];
                $givingData['donorShares']['needs_thanks']=0;
            }
            $emails['uniqueDonors']=2;
            $emails['percentages']=['all'=>66.7,'first'=>100,'returning'=>50,'retained'=>100,'lapsed'=>0,'reactivated'=>$year?null:0,'other'=>$year?0:null];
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
            foreach (['monthly','quarterly','annually'] as $index=>$frequency) {
                $number=($inclusive?2:1)+$index;
                $givingData['manualRecurring'][$frequency]=['count'=>$number,'forecast'=>$number*12000+7,'unknown'=>0];
            }
            $count=$inclusive?2:1;
            $net=$inclusive?126755:50000;
            $givingData['groups']['Funds and Sub-Funds']=[];
            $givingData['groups']['Hour of Day']=array_fill_keys(array_map(static fn($n)=>sprintf('%02d:00',$n),range(0,23)),0);
            $givingData['groups']['Hour of Day']['10:00']=$count;
            $givingData=array_replace($givingData,['count'=>$count,'net'=>$net,'pendingCount'=>$count,'pendingNet'=>$net,'recurringDonors'=>0,
                'previous'=>60000,'priorCount'=>1,'comparison'=>['known'=>1,'fees'=>100,
                    'net'=>['2026-12-14'=>60000,'2026-12-15'=>0],'gross'=>['2026-12-14'=>60100,'2026-12-15'=>0],
                    'ranges'=>['2026-12-14'=>['from'=>'2026-11-14','to'=>'2026-11-14'],'2026-12-15'=>['from'=>'2026-11-15','to'=>'2026-11-15']]],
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
                    $givingData['groups']['Net Gift Size']=['Under $25'=>0,'$100–249'=>1,'$250–499'=>1,'$1,000+'=>2];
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
        if (($_GET['review']??'')==='unmatched') {
            $profile=$_GET['profile']??null;
            $unmatchedReview=['synced'=>'2026-12-15 15:00:00','history'=>isset($_GET['history']),'showProviderIds'=>true,
                'summary'=>['profiles'=>1,'gifts'=>1,'net'=>12345],'profile'=>$profile,'search'=>'','size'=>25,'total'=>1,'page'=>1,'reconnected'=>0,
                'rows'=>[['id'=>8,'profile_id'=>'00000000-0000-4000-8000-000000000008','issue'=>'merged','gifts'=>1,'net'=>12345,
                    'donated_at'=>'2026-12-14 17:00:00','gift_id'=>'00000000-0000-4000-8000-000000000015','source_status'=>'paid','payment_method'=>'ach']]];
        }
        require 'src/templates/audience/giving-dashboard.php';
        echo '</div></main></body></html>';
    `, query);
}

async function checkPaymentHover(engine,serveFixture) {
    const browser=await engine.launch();
    try {
        const page=await browser.newPage({viewport:{width:2100,height:900},reducedMotion:'no-preference'});
        await page.route('**/*',serveFixture);
        await page.goto('https://giving.test/audience.php?view=analytics&section=giving&range=ytd');
        const chart=page.locator('.giving-method-chart:visible');
        await chart.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
        const checkSlices=async selected=>{
            // WebKit can report transform:none while still applying an SVG transform attribute.
            const offsets=await chart.evaluate(async el=>{
                await Promise.all(el.getAnimations({subtree:true}).map(a=>a.finished));
                const center=el.querySelector('svg').getScreenCTM();
                return [...el.querySelectorAll('svg a')].map(link=>{
                    const slice=link.querySelector('g').getScreenCTM();
                    return [link.dataset.givingMethod,Math.hypot(slice.e-center.e,slice.f-center.f)/center.a];
                });
            });
            assert.equal(offsets.length,5);
            for (const [method,distance] of offsets) {
                assert.ok(Math.abs(distance-(method===selected?6:0))<.1,
                    `${engine.name()} moved ${method} by ${distance} units with ${selected||'nothing'} hovered`);
            }
        };
        await checkSlices();
        const ring=await chart.locator('svg').boundingBox();
        await page.mouse.move(ring.x+ring.width*.875,ring.y+ring.height/2);
        await checkSlices('card');
        await chart.locator('.giving-method-label.giving-method-check').hover();
        await checkSlices('check');
        await page.mouse.move(0,0);
        await checkSlices();
    } finally { await browser.close(); }
}

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport:{width:1500,height:1000}});
        page.setDefaultTimeout(4500);
        const errors = [], saves = [];
        let waitForGiving, failGiving = false;
        page.on('pageerror', error => errors.push(error.message));
        const serveFixture=async route=>{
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
        };
        for (const engine of [webkit,firefox]) await checkPaymentHover(engine,serveFixture);
        await page.route('**/*',serveFixture);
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
        const checkWindowAlignment=async()=>{
            const [field,button]=await Promise.all([windowField.boundingBox(),apply.boundingBox()]);
            assert.ok(Math.abs(field.y-button.y)<1 && Math.abs(field.height-button.height)<1,
                'Attribution Window and Apply should share the same top and bottom edges');
        };
        await checkWindowAlignment();
        const animation=()=>apply.evaluate(button=>getComputedStyle(button).animationName);
        assert.equal(await animation(),'none');
        await windowField.selectOption('3');
        assert.equal(await apply.evaluate(button=>getComputedStyle(button).getPropertyValue('--btn-kind')),'pending');
        await windowField.selectOption('7');
        assert.equal(await animation(),'none');
        await page.setViewportSize({width:390,height:844});
        await checkWindowAlignment();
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
        const openSegmentRules=async action=>{
            const original=page.url();
            const [tab]=await Promise.all([page.waitForEvent('popup'),action()]);
            await tab.waitForURL('https://giving.test/audience.php?view=contacts&**');
            const query=new URL(tab.url()).searchParams;
            assert.equal(query.get('view'),'contacts');
            assert.equal(query.get('archived'),'all');
            assert.equal(await tab.evaluate(()=>window.opener),null);
            await tab.close();
            assert.equal(page.url(),original);
            return JSON.parse(query.get('rules')).rules;
        };
        const openSegment=async action=>{
            const rules=await openSegmentRules(action);
            assert.equal(rules.length,1);
            return rules[0];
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
        const donorPanel=page.locator('#giving-donors');
        const hideNoEmail=donorPanel.getByRole('switch',{name:'Hide No Email Address',exact:true});
        const hideCleaned=donorPanel.getByRole('switch',{name:'Hide Cleaned',exact:true});
        const donorCards=donorPanel.locator('.giving-growth');
        const list=donorPanel.locator('#giving-donor-list');
        const filters=list.locator('.giving-list-filters');
        const heading=donorPanel.getByRole('button',{name:'Donor Statistics and Appreciation',exact:true});
        const letters=donorPanel.locator('.giving-communication [data-giving-cohort=thank_you]');
        const allDonors=donorPanel.locator('.giving-all-donors');
        const reviewLink=donorPanel.getByRole('link',{name:'Review Duplicate Connections',exact:true});
        const checkReviewLink=async()=>{
            assert.equal(await reviewLink.getAttribute('target'),'_blank');
            assert.equal(await reviewLink.getAttribute('rel'),'noopener');
            assert.match(await reviewLink.getAttribute('href'),/review=duplicates/);
            assert.ok(await reviewLink.evaluate(a=>{
                const footer=a.parentElement, box=a.getBoundingClientRect();
                return footer===a.closest('#giving-donors').lastElementChild && box.width>0
                    && Math.abs(box.left-footer.getBoundingClientRect().left)<1;
            }),'Review stays at the bottom left of the donor pane');
        };
        const hours=page.locator('.giving-breakdowns section').filter({hasText:'Hour of Day'}).locator('.giving-bars');
        const checkNoon=async()=>{
            assert.ok(await hours.getByText('12:00',{exact:true}).evaluate(label=>{
                const list=label.closest('.giving-bars'), viewport=list.getBoundingClientRect();
                const row=label.parentElement.getBoundingClientRect();
                return list.scrollTop>0 && Math.abs((row.top+row.bottom-viewport.top-viewport.bottom)/2)<=1;
            }),'Noon sits in the center of the scrollable hours, even when no gifts were made at noon');
        };
        const checkDonorRow=async count=>{
            const cards=donorPanel.locator('.giving-donor-cards>.giving-summary-item');
            assert.equal(await cards.count(),count);
            assert.ok(await cards.evaluateAll(items=>items.every(item=>item.offsetTop===items[0].offsetTop
                && item.scrollWidth<=item.clientWidth+1 && item.offsetHeight===items[0].offsetHeight)),
                'All donor cards fit in one equal-height row on wide screens');
            assert.ok(await donorPanel.locator('.giving-follow-up small > span:last-child').evaluate(line=>
                line.closest('.giving-follow-up').offsetWidth>line.closest('.giving-donor-cards').firstElementChild.offsetWidth
                && line.offsetHeight<=Math.ceil(parseFloat(getComputedStyle(line).lineHeight))),
                'The wider follow-up card fits the posted and not thanked percentage on one line');
            const percentages=donorPanel.locator('.giving-donor-shares > span:last-child');
            assert.equal(await percentages.count(),count);
            assert.ok(await percentages.evaluateAll(items=>
                items.every(item=>Math.abs(item.getBoundingClientRect().bottom-items[0].getBoundingClientRect().bottom)<1
                    && (!item.previousElementSibling || item.previousElementSibling.getBoundingClientRect().bottom<=item.getBoundingClientRect().top))),
                'Thanked and unthanked percentages share a separate bottom line');
        };
        const fees=page.locator('#giving-summary .analytics-card').filter({hasText:'Processing Fees'});
        const feeShare=fees.locator('.giving-fee-share');
        for (const width of [1500,390]) {
            await page.setViewportSize({width,height:800});
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&cohort=all#giving-donors');
            assert.equal(await heading.count(),1);
            assert.ok(await list.isVisible());
            await checkReviewLink();
            const communication=donorPanel.locator('.giving-communication');
            assert.deepEqual(await communication.locator('.giving-growth-label').allTextContents(),['Thank You Emails','Needing Thank-You']);
            assert.equal(await hideNoEmail.getAttribute('aria-checked'),'true');
            assert.equal(await hideNoEmail.locator('.audience-status.no_email_address').innerText(),'No Email Address');
            assert.equal(await hideCleaned.getAttribute('aria-checked'),'true');
            assert.equal(await hideCleaned.locator('.audience-status.cleaned').innerText(),'Cleaned');
            assert.ok(await hideCleaned.evaluate(cleaned=>{
                const first=cleaned.previousElementSibling;
                const top=first.getBoundingClientRect(), bottom=cleaned.getBoundingClientRect();
                return bottom.top>=top.bottom && Math.abs(top.left-bottom.left)<1
                    && Math.abs(first.querySelector('span').getBoundingClientRect().left-cleaned.querySelector('span').getBoundingClientRect().left)<1;
            }),'The two switches and their pills line up on separate rows');
            assert.ok(await donorPanel.locator('.giving-follow-up small').evaluate(shares=>{
                const [a,b]=shares.querySelectorAll('b');
                const original=[a.textContent,b.textContent];
                const rightOfPercent=el=>{
                    const range=document.createRange();
                    range.selectNodeContents(el);
                    return range.getBoundingClientRect().right;
                };
                a.textContent='0.5%';
                b.textContent='93.3%';
                const aligned=Math.abs(rightOfPercent(a)-rightOfPercent(b))<1
                    && Math.abs(a.nextElementSibling.getBoundingClientRect().left-b.nextElementSibling.getBoundingClientRect().left)<1;
                [a.textContent,b.textContent]=original;
                return aligned;
            }),'Different-length percentages share a right edge and their labels start in the same column');
            const followUp=donorPanel.locator('.giving-follow-up a');
            await followUp.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
            await followUp.hover({position:{x:22,y:20}});
            assert.ok(await followUp.evaluate(link=>getComputedStyle(link).borderColor===getComputedStyle(link.querySelector('b')).color
                && getComputedStyle(link).borderWidth==='1px' && getComputedStyle(link).boxShadow==='none'));
            assert.ok(await hideNoEmail.evaluate(button=>{
                const card=button.closest('.giving-follow-up'), count=card.querySelector('strong');
                const initial=count.textContent, pill=button.querySelector('.audience-status');
                const range=document.createRange();
                range.selectNodeContents(button.firstChild);
                const fits=['43','431','12,345'].every(value=>{
                    count.textContent=value;
                    const box=button.getBoundingClientRect();
                    const label=range.getBoundingClientRect(), status=pill.getBoundingClientRect();
                    return label.top<status.bottom && label.bottom>status.top && label.right<=status.left
                        && button.scrollWidth<=button.clientWidth+1
                        && box.right<=card.getBoundingClientRect().right
                        && [count,card.querySelector('.giving-info'),card.querySelector('small')].every(el=>{
                            const other=el.getBoundingClientRect();
                            return box.left>=other.right || box.right<=other.left || box.top>=other.bottom || box.bottom<=other.top;
                        });
                });
                count.textContent=initial;
                return fits;
            }),'Hide No Email Address stays on one line and clears the count, help button and shares');
            assert.ok(await communication.locator('a').evaluateAll(links=>links.length===2 && links.every(link=>
                getComputedStyle(link).borderTopWidth==='1px' && link.offsetHeight===link.parentElement.offsetHeight
                && link.scrollWidth<=link.clientWidth+1)));
            assert.deepEqual(await donorCards.locator('.giving-growth-label').allTextContents(),['New Donors','Retained Donors','Reactivated Donors','Lapsed Donors']);
            assert.ok(await donorPanel.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            const goals=page.locator('#giving-goals');
            assert.ok(await goals.evaluate(el=>{
                const pane=document.querySelector('#giving-filters').closest('.analytics-card');
                const box=selector=>document.querySelector(selector).getBoundingClientRect();
                return pane.lastElementChild===el && !el.matches('.analytics-card')
                    && !pane.querySelector('hr,h2') && getComputedStyle(el).borderTopWidth==='0px'
                    && box('.giving-context').bottom<=box('#giving-goals').top
                    && box('#giving-goals').bottom<=box('#giving-summary').top
                    && box('.giving-charts').bottom<=box('#giving-donors').top
                    && el.scrollWidth<=el.clientWidth+1;
            }),'Goals finish the period pane above the summaries, with charts before the donors');
            const goalNames=['Monthly Net Goal','Annual Net Goal'];
            assert.deepEqual(await goals.locator('.giving-goal-amount b').allTextContents(),goalNames);
            assert.deepEqual(await goals.locator('progress').evaluateAll(bars=>bars.map(bar=>bar.getAttribute('aria-label'))),goalNames);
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
            const thankYou=letters;
            assert.equal(await thankYou.locator('strong').innerText(),'1,234');
            const period=page.locator('[data-giving-filters] select[name=range]');
            const comparison=page.getByRole('combobox',{name:'Compare With'});
            assert.equal(await period.locator('option').first().textContent(),'Today');
            assert.equal(await period.inputValue(),'90');
            assert.equal(await comparison.inputValue(),'previous');
            await comparison.press('ArrowDown');
            const comparisonMenu=page.getByRole('listbox',{name:'Compare With'});
            assert.ok(await comparisonMenu.isVisible());
            await page.keyboard.press('End');
            await page.keyboard.press('Enter');
            assert.equal(await comparison.inputValue(),'year');
            assert.ok(await comparisonMenu.isHidden());
            assert.ok(await apply.getAttribute('aria-description'));
            await comparison.click();
            await comparisonMenu.getByRole('option',{name:'Same Dates Last Year',selected:true}).waitFor();
            await comparisonMenu.getByRole('option',{name:'Previous Period'}).click();
            assert.equal(await apply.getAttribute('aria-description'),null);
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
            await period.click();
            const periodMenu=page.getByRole('listbox',{name:'Period'});
            await periodMenu.waitFor();
            assert.deepEqual(await periodMenu.getByRole('option').allTextContents(),
                ['Today','Last 7 Days','Last 30 Days','Last 60 Days','Last 90 Days','Last 180 Days','Last 365 Days','Month to Date','Year to Date','Custom Dates']);
            assert.ok(await periodMenu.evaluate(menu=>{
                const text=document.createRange();
                return menu.scrollWidth<=menu.clientWidth && [...menu.querySelectorAll('[role=option]')].every(option=>{
                    text.selectNodeContents(option.firstChild);
                    return text.getClientRects().length===1 && option.scrollWidth<=option.clientWidth;
                });
            }), 'Each period fits on one line without horizontal scrolling');
            await page.keyboard.press('Escape');
            assert.ok(await periodMenu.isHidden());
            assert.equal(await period.inputValue(),'90');
            await period.click();
            await periodMenu.getByRole('option',{name:'Last 30 Days'}).click();
            assert.equal(await period.inputValue(),'30');
            await checkQuestions('audience','2026-09-17');
            await page.evaluate(()=>window.scrollTo({top:120,behavior:'instant'}));
            await Promise.all([page.waitForURL(/range=30/),apply.click()]);
            await checkNoon();
            await hours.evaluate(el=>{el.scrollTop=0;});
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
            assert.deepEqual(await projections.allTextContents(),['0','3','$30.01','$360.07']);
            const includeManual=recurring.getByRole('switch',{name:'Include in Projections'});
            const automaticCard=recurring.getByRole('link',{name:/^Recurring Donors/});
            const manualCard=recurring.getByRole('link',{name:/^Manually Recurring Donors/});
            const frequency=recurring.getByRole('combobox',{name:'Minimum Giving Frequency'});
            assert.equal(await frequency.inputValue(),'annually');
            const manualRule={field:'giving:manual_recurring',operator:'as_of',value:'2026-12-15',timezone:'America/Chicago'};
            assert.equal(await includeManual.getAttribute('aria-checked'),'true');
            assert.match(await recurring.locator('.giving-projections small').innerText(),/Manual gifts only/);
            assert.deepEqual(await openSegment(()=>manualCard.press('Enter')),{...manualRule,operator:'annually'});
            await frequency.selectOption('monthly');
            await recurring.getByRole('button',{name:'About Manually Recurring Donors'}).click();
            assert.match(await page.locator('#giving-info-dates').innerText(),/Dec 2025 – Nov 2026/);
            await page.keyboard.press('Escape');
            await includeManual.press('Space');
            assert.deepEqual(await projections.allTextContents(),['0','1','—','—']);
            assert.deepEqual(await openSegment(()=>manualCard.press('Enter')),manualRule);
            assert.equal(await includeManual.getAttribute('aria-checked'),'false');
            await includeManual.click();
            assert.deepEqual(await projections.allTextContents(),['0','1','$10.01','$120.07']);
            assert.deepEqual(await clickCardEdge(manualCard),manualRule);
            const countBox=await manualCard.locator('strong').boundingBox();
            const frequencyBox=await frequency.boundingBox();
            assert.ok(countBox.x+countBox.width<=frequencyBox.x && Math.abs(countBox.y+countBox.height/2-frequencyBox.y-frequencyBox.height/2)<2,
                'Frequency fits beside the donor count at '+width);
            await frequency.click();
            const frequencyMenu=page.getByRole('listbox',{name:'Minimum Giving Frequency'});
            await frequencyMenu.waitFor();
            assert.deepEqual(await frequencyMenu.getByRole('option').allTextContents(),['Monthly','Quarterly','Annually']);
            await frequencyMenu.getByRole('option',{name:'Quarterly'}).click();
            assert.deepEqual(await projections.allTextContents(),['0','2','$20.01','$240.07']);
            assert.deepEqual(await openSegment(()=>manualCard.press('Enter')),{...manualRule,operator:'quarterly'});
            await includeManual.click();
            await frequency.selectOption('annually');
            assert.deepEqual(await projections.allTextContents(),['0','3','—','—']);
            await recurring.getByRole('button',{name:'About Manually Recurring Donors'}).click();
            assert.match(await page.locator('#giving-info-dates').innerText(),/Dec 2024 – Nov 2026/);
            await page.keyboard.press('Escape');
            assert.deepEqual(await openSegment(()=>manualCard.press('Enter')),{...manualRule,operator:'annually'});
            await includeManual.click();
            assert.deepEqual(await projections.allTextContents(),['0','3','$30.01','$360.07']);
            await frequency.selectOption('monthly');
            assert.equal(await includeManual.getAttribute('aria-checked'),'true');
            assert.match(await automaticCard.innerText(),/Recurring Donors.*Nov 16 – Dec 15, 2026/s);
            assert.deepEqual(await clickCardEdge(automaticCard),{
                field:'giving:recurring_payment',operator:'between',value:'2026-11-16',end_date:'2026-12-15',timezone:'America/Chicago'
            });
            const help=page.locator('#giving-summary button[data-giving-info],.giving-growth button[data-giving-info]');
            const metricDialog=page.locator('#giving-card-info');
            const growth=[
                ['New',/first recorded gift/,['between','not_before']],
                ['Retained',/both the comparison period and the selected period/,['between','between']],
                ['Reactivated',/before the comparison period, skipped/,['between','not_between','before']],
                ['Lapsed',/no recorded gifts in the selected period/,['between','not_between']]
            ];
            assert.equal(await help.count(),8+growth.length);
            for (const [i,button] of (await help.all()).entries()) {
                const title=(await button.getAttribute('aria-label')).slice('About '.length);
                if (i===2 || i===9) {await button.focus();await page.keyboard.press('Enter');}
                else await button.click();
                assert.equal(page.context().pages().length,1,'Opening help never follows the card link');
                assert.ok(await metricDialog.isVisible());
                assert.equal(await metricDialog.locator('h2').innerText(),title);
                const description=await metricDialog.locator('#giving-info-description').innerText();
                assert.ok(description.length>60);
                if (i>=8) {
                    const [label,definition]=growth[i-8];
                    assert.equal(title,label+' Donors');
                    assert.match(description,definition);
                    assert.equal(await button.locator('svg').count(),1);
                }
                const period=await metricDialog.locator('#giving-info-dates').innerText();
                assert.match(period,title==='Month to Date'?/Dec 1, 2026/:title==='Year to Date'?/Jan 1, 2026/:/Nov 16 – Dec 15, 2026 compared with/);
                if (i%2) await metricDialog.getByRole('button',{name:'Close'}).click();
                else await page.keyboard.press('Escape');
                assert.ok(await metricDialog.isHidden());
                assert.ok(await button.evaluate(el=>el===document.activeElement),'Closing help restores focus to its own icon');
            }
            for (const [label,,operators] of growth) {
                const link=page.locator('.giving-growth a.giving-segment').filter({hasText:label});
                const rules=await openSegmentRules(()=>link.locator('[aria-hidden="true"]').click());
                assert.deepEqual(rules.map(rule=>rule.operator),operators);
                assert.ok(rules.every(rule=>rule.field==='giving:activity'));
            }
            const summaryLinks=page.locator('#giving-summary a.giving-segment');
            assert.deepEqual(await page.locator('#giving-summary h2').allTextContents(),
                ['Gross Giving','Net Giving','Processing Fees','Donor Retention','Gifts','Average Gift','Month to Date','Year to Date']);
            assert.deepEqual(await summaryLinks.locator('h2').allTextContents(),
                ['Gross Giving','Net Giving','Donor Retention','Gifts','Month to Date','Year to Date']);
            const netCard=summaryLinks.filter({has:page.getByRole('heading',{name:'Net Giving',exact:true})});
            assert.equal(await netCard.locator('.giving-delta').innerText(),'↓ $100.00 · 16.7%');
            for(const link of await page.locator('.giving-results .giving-segment').all()){
                const q=new URL(await link.getAttribute('href'),page.url()).searchParams;
                assert.equal(q.get('archived'),'all');
                assert.equal(await link.getAttribute('target'),'_blank');
                assert.equal(await link.locator('[aria-hidden="true"]').first().textContent(),'↗');
            }
            assert.equal(await trendView.locator('.giving-comparison-line').count(),1);
            assert.doesNotMatch(await trendCard.locator('header').innerText(),/(Daily|Monthly) · USD/);
            const checkLegend=async()=>{
                const plot=await trendView.locator('.giving-plot').boundingBox();
                const [current,prior]=await trendView.locator('.giving-amount-keys>span').evaluateAll(rows=>rows.map(row=>{
                    const text=document.createRange();
                    text.selectNodeContents(row);
                    const {x,y,height}=row.getBoundingClientRect();
                    return {x,y,height,right:text.getBoundingClientRect().right};
                }));
                assert.ok(Math.abs(current.x-prior.x)<1,'The solid and dashed line samples start in the same column');
                for(const row of [current,prior]){
                    assert.ok(Math.abs(row.right-(plot.x+plot.width))<1,'Both amount labels align with the right edge of the chart');
                }
                assert.ok(prior.y>=current.y+current.height
                    && prior.y-current.y-current.height<10,'Comparison sits directly under the amount legend');
            };
            await checkLegend();
            const priorDates=trendView.locator('.giving-comparison-dates');
            const currentDates=trendView.locator('.giving-dates>div:first-child');
            const dates=await currentDates.boundingBox(), previousDates=await priorDates.boundingBox();
            assert.ok(previousDates.y>=dates.y+dates.height && previousDates.y-dates.y-dates.height<8);
            assert.equal(dates.width,previousDates.width);
            assert.deepEqual(await currentDates.locator('time').allTextContents(),['Nov 16, 2026','Dec 15, 2026']);
            assert.deepEqual(await priorDates.locator('time').allTextContents(),['Oct 17, 2026','Nov 15, 2026']);
            for(const dark of [true,false]){
                const colors=await trendView.evaluate((el,dark)=>{
                    document.documentElement.classList.toggle('dark-mode',dark);
                    const prior=el.querySelector('.giving-comparison-line');
                    const current=el.querySelector('.amount-line');
                    const halo=getComputedStyle(el.querySelector('.giving-comparison-halo'));
                    const bars=[...el.querySelectorAll('.giving-bar')].filter(b=>b.getBoundingClientRect().height);
                    const track=getComputedStyle(document.querySelector('#giving-goals progress'));
                    const dates=el.querySelector('.giving-dates');
                    return {
                        currentDate:getComputedStyle(dates).color,
                        priorDate:getComputedStyle(dates.querySelector('.giving-comparison-dates')).color,
                        surface:getComputedStyle(el.closest('.analytics-card')).backgroundColor,
                        prior:getComputedStyle(prior).stroke,current:getComputedStyle(current).stroke,
                        halo:halo.stroke,outline:(parseFloat(halo.strokeWidth)-parseFloat(getComputedStyle(prior).strokeWidth))/2,
                        legend:getComputedStyle(el.querySelector('.giving-comparison-key')).color,
                        bars:getComputedStyle(bars[0]).fill,
                        overlaid:bars.some(bar=>bar.getBoundingClientRect().top<current.getBoundingClientRect().bottom
                            && bar.getBoundingClientRect().bottom>current.getBoundingClientRect().top
                            && (bar.compareDocumentPosition(prior)&Node.DOCUMENT_POSITION_FOLLOWING)
                            && (bar.compareDocumentPosition(current)&Node.DOCUMENT_POSITION_FOLLOWING)),
                        track:track.getPropertyValue('--goal-track'),fill:track.getPropertyValue('--goal-fill')
                    };
                },dark);
                assert.equal(colors.prior,colors.legend);
                assert.equal(colors.currentDate,colors.current);
                for (const [arrow,color] of [['↓',dark?'rgb(248, 113, 113)':'rgb(185, 28, 28)'],
                                            ['↑',dark?'rgb(96, 219, 176)':'rgb(18, 116, 81)']]) {
                    const changes=await page.locator('#giving-summary .giving-delta').filter({hasText:arrow})
                        .evaluateAll(items=>items.map(item=>getComputedStyle(item).color));
                    assert.ok(changes.length && changes.every(actual=>actual===color),'Giving trend colors follow the arrow '+arrow);
                    assert.ok(contrast(color,colors.surface)>=4.5);
                }
                assert.deepEqual(await donorPanel.locator('.giving-follow-up small b').evaluateAll(items=>
                    items.map(item=>getComputedStyle(item).color)),[colors.current,colors.current],
                    'Both follow-up percentages use the orange amount color');
                assert.equal(colors.priorDate,colors.prior);
                if (!dark) assert.equal(colors.prior,'rgb(0, 103, 95)');
                assert.ok(contrast(colors.priorDate,colors.surface)>=4.5);
                assert.ok(colors.overlaid);
                // The dashed outline is the adjacent color at crossings with the bars and amount line.
                assert.equal(colors.halo,colors.surface);
                assert.ok(colors.outline>=(dark?1.5:2));
                assert.ok(contrast(colors.prior,colors.halo)>=(dark?9:6.5));
                assert.ok(contrast(colors.current,colors.surface)>=4.5);
                assert.ok(contrast(colors.bars,colors.surface)>=3);
                if (dark) assert.ok(contrast(colors.prior,colors.bars)>=3);
                const rgb=hex=>hex.trim().slice(1).match(/../g).map(pair=>parseInt(pair,16)).join(',');
                assert.ok(contrast(rgb(colors.track),rgb(colors.fill))>=4.5);
            }
            assert.equal(await trendView.locator('[data-comparison]').first().getAttribute('data-comparison'),'Nov 14, 2026 · $600.00');
            assert.equal(await page.locator('#giving-goals progress').count(),2);
            assert.ok(await page.locator('#giving-goals progress').evaluateAll(items=>items.every(el=>
                el.getBoundingClientRect().height>=16 && getComputedStyle(el).appearance==='none')));
            assert.ok(await page.locator('#giving-summary').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            assert.match(await page.locator('.giving-goal-grid').innerText(),/62.5%/);
            assert.equal(await page.locator('.giving-follow-up strong').innerText(),'0');
            assert.equal(await letters.locator('small span:last-child').innerText(),'No donors in this period');
            assert.deepEqual(await page.locator('.giving-follow-up small > span').allTextContents(),['— unmatched/pending','— posted and not thanked']);
            const compare=trendCard.getByRole('switch',{name:'Show Comparison',exact:true});
            const line=trendView.locator('.amount-line');
            const shared=await line.getAttribute('points');
            const solo=await line.getAttribute('data-solo-points');
            assert.ok(solo && solo!==shared);
            assert.equal(await compare.getAttribute('aria-checked'),'true');
            assert.ok(await trendCard.locator('header').evaluate(el=>el.scrollWidth<=el.clientWidth));
            await compare.click();
            assert.equal(await compare.getAttribute('aria-checked'),'false');
            assert.ok(await priorDates.isHidden() && await currentDates.isVisible());
            assert.ok(await trendView.locator('.giving-comparison-line').isHidden());
            assert.ok(await trendView.locator('.giving-comparison-key').isHidden());
            assert.equal(await line.getAttribute('points'),solo);
            assert.equal(await trendView.locator('.amount-halo').getAttribute('points'),solo);
            assert.ok(await trendView.locator('.giving-bar').last().isVisible());
            await trendCursor.focus();
            assert.doesNotMatch(await trendCursor.getAttribute('aria-valuetext'),/Comparison/);
            assert.ok(await trendView.locator('[data-giving-comparison]').isHidden());
            assert.equal(await hours.evaluate(el=>el.scrollTop),0,'The selected hour scroll position is left alone until reload');
            await hideNoEmail.click();
            await page.locator('.giving-results[data-hide-no-email="0"]').waitFor();
            await hideCleaned.click();
            await page.locator('.giving-results[data-hide-no-email="0"][data-hide-cleaned="0"]').waitFor();
            assert.equal(await compare.getAttribute('aria-checked'),'false','An in-page filter refresh keeps comparison off');
            assert.ok(!new URL(page.url()).searchParams.has('hide_no_email'));
            assert.ok(!new URL(page.url()).searchParams.has('hide_cleaned'));
            await page.reload();
            await checkNoon();
            assert.equal(await page.evaluate(()=>window.scrollY),0,'Reload returns to the top from the charts');
            assert.equal(await hideNoEmail.getAttribute('aria-checked'),'true');
            assert.equal(await hideCleaned.getAttribute('aria-checked'),'true');
            assert.equal(await compare.getAttribute('aria-checked'),'true');
            assert.equal(await line.getAttribute('points'),shared);
            await compare.click();
            assert.equal(await compare.getAttribute('aria-checked'),'false');
            assert.equal(await line.getAttribute('points'),solo);
            await trendGross.check();
            assert.ok(await trendView.locator('.giving-comparison-line').isHidden());
            await trendNet.check();
            await compare.press('Space');
            assert.equal(await compare.getAttribute('aria-checked'),'true');
            assert.ok(await priorDates.isVisible());
            assert.equal(await line.getAttribute('points'),shared);
            assert.ok(await trendView.locator('.giving-comparison-line').isVisible());
            await trendCursor.focus();
            assert.match(await trendCursor.getAttribute('aria-valuetext'),/Comparison/);
            const donations=summaryLinks.filter({has:page.getByRole('heading',{name:'Gifts',exact:true})});
            const arrow=donations.locator('span[aria-hidden="true"]');
            assert.equal(await donations.locator('h2').textContent(),'Gifts');
            assert.equal(await arrow.textContent(),'↗');
            const cardBox=await donations.boundingBox(),arrowBox=await arrow.boundingBox();
            assert.ok(arrowBox.x>cardBox.x+cardBox.width*.75 && arrowBox.y<cardBox.y+cardBox.height*.3,
                'The Gifts card shows the new-tab arrow at the upper right');
            assert.deepEqual(await clickCardEdge(donations),{
                field:'giving:payment_method',operator:'net',value:'any',period:'between',
                start_date:'2026-11-16',end_date:'2026-12-15',timezone:'America/Chicago'
            });
            assert.ok(await recurring.getByText('Check dates in Subsplash').isVisible());
            assert.ok(await recurring.locator('#giving-schedule-list').isHidden());
            const flagged=recurring.locator('tbody tr').first().locator('td');
            assert.match(await flagged.nth(6).textContent(),/2455.*Check date/s);
            assert.deepEqual((await flagged.allTextContents()).slice(-2),['—','—']);
            await checkQuestions('audience','2026-11-16');
            await goals.getByText('Edit Giving Goals').click();
            const monthly=goals.getByLabel('Monthly Net Goal (USD)');
            await monthly.fill('900.25');
            await includeManual.click();
            await frequency.selectOption('quarterly');
            await Promise.all([page.waitForURL(/scope=subsplash/),toggle.click()]);
            await checkNoon();
            assert.match(await goals.locator('.giving-goal-grid').innerText(),/158.4%/);
            assert.equal(await monthly.inputValue(),'900.25');
            const saveUrl=new URL(await goals.locator('form').getAttribute('action'),page.url());
            assert.equal(saveUrl.searchParams.get('scope'),'subsplash');
            assert.equal(saveUrl.hash,'');
            await goals.getByText('Edit Giving Goals').click();
            // Keep the hover tooltip from covering the legend as keyboard focus scrolls to the charts.
            await page.mouse.move(0,0);
            assert.equal(await toggle.getAttribute('aria-checked'),'false');
            await checkQuestions('subsplash','2026-11-16');
            assert.equal(await includeManual.getAttribute('aria-checked'),'false');
            assert.equal(await frequency.inputValue(),'quarterly');
            assert.deepEqual(await projections.allTextContents(),['0','3','$10.00','$120.00']);
            await includeManual.press('Space');
            assert.deepEqual(await projections.allTextContents(),['0','3','$40.01','$480.07']);
            await frequency.selectOption('monthly');
            assert.equal(await includeManual.getAttribute('aria-checked'),'true');
            assert.deepEqual(await projections.allTextContents(),['0','2','$30.01','$360.07']);
            await includeManual.press('Space');
            assert.deepEqual(await projections.allTextContents(),['0','2','$10.00','$120.00']);
            assert.ok(await recurring.locator('[data-manual-contribution]').isHidden());
            assert.match(await recurring.locator('.giving-projections small').innerText(),/1 of 2 active schedules at the last sync/);
            assert.equal(await thankYou.locator('strong').innerText(),'34');
            assert.deepEqual(await chart.locator('.giving-method-label > *').allTextContents(),['ACH','$1,267.55','(100.00%)']);
            const note=page.locator('.giving-scope-note');
            assert.match(await note.innerText(),/1 gift · \$767\.55 net without a matching Connection\./);
            assert.doesNotMatch(await note.innerText(),/Donor segments include/);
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
            await checkLegend();
            await trendCursor.focus();
            assert.equal(await trendCursor.getAttribute('aria-valuetext'),'Tue, Dec 15, 2026, 2 gifts, $1,272.60 gross, Comparison Nov 15, 2026 · $0.00');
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
            for (const [range,start,dates] of [
                ['7','2026-12-09',/Dec 9, 2026 – Dec 15, 2026 compared with Dec 2, 2026 – Dec 8, 2026/],
                ['60','2026-10-17',/Oct 17, 2026 – Dec 15, 2026 compared with Aug 18, 2026 – Oct 16, 2026/],
                ['180','2026-06-19',/Jun 19, 2026 – Dec 15, 2026 compared with Dec 21, 2025 – Jun 18, 2026/],
            ]) {
                await period.click();
                await periodMenu.getByRole('option',{name:`Last ${range} Days`}).click();
                await Promise.all([page.waitForURL(url=>url.searchParams.get('range')===range),apply.click()]);
                assert.equal(await period.inputValue(),range);
                await checkQuestions('audience',start);
                assert.match(await page.locator('.giving-context').innerText(),dates);
            }
            await period.selectOption('today');
            await Promise.all([page.waitForURL(/range=today/),apply.click()]);
            assert.equal(await period.inputValue(),'today');
            assert.equal(await thankYou.locator('strong').innerText(),'0');
            await checkQuestions('audience','2026-12-15');
            assert.match(await page.locator('.giving-context').innerText(),/Dec 15, 2026 – Dec 15, 2026 compared with Dec 14, 2026 – Dec 14, 2026/);
            await page.getByRole('textbox',{name:/Custom End/}).fill('11/01/2026');
            assert.equal(await period.inputValue(),'custom');
            await Promise.all([page.waitForURL(/range=custom/),apply.click()]);
            assert.ok(await page.getByRole('alert').evaluate(el=>el.getBoundingClientRect().top
                >= document.querySelector('.audience-sticky-heading').getBoundingClientRect().bottom));
        }
        await page.setViewportSize({width:2100,height:900});
        await page.goto('https://giving.test/audience.php?view=analytics&section=giving&range=custom&start=2026-12-14&end=2026-12-14&compare=year');
        await checkDonorRow(7);
        assert.equal(await donorPanel.locator('.giving-growth-label').nth(3).textContent(),'Other Returning Donors');
        await page.setViewportSize({width:390,height:800});
        await page.getByRole('button',{name:'About Other Returning Donors'}).click();
        assert.match(await page.locator('#giving-info-description').innerText(),/first recorded gift fell between the two periods/);
        assert.match(await page.locator('#giving-info-dates').innerText(),/Dec 14, 2026 compared with Dec 14, 2025/);
        await page.keyboard.press('Escape');
        for (const title of ['Thank You Emails','Needing Thank-You']) {
            await donorPanel.getByRole('button',{name:'About '+title}).click();
            assert.equal(await page.locator('#giving-info-title').innerText(),title);
            const explanation = await page.locator('#giving-info-description').innerText();
            assert.match(explanation,/thank-you email/);
            if (title === 'Thank You Emails') assert.match(explanation,/including gifts on other dates/);
            else {
                assert.match(explanation,/every gift made before/);
                assert.match(explanation,/at or after the send time/);
                assert.match(explanation,/Review Duplicate Connections/);
                assert.match(explanation,/Removing it restores separate matching/);
                assert.match(explanation,/Hide No Email Address/);
                assert.match(explanation,/Hide Cleaned/);
                assert.match(explanation,/hard bounce.*permanent delivery failure/);
                assert.ok(await page.locator('#giving-card-info').evaluate(dialog=>{
                    const body=dialog.querySelector('.giving-info-body');
                    body.scrollTop=body.scrollHeight;
                    return dialog.scrollWidth<=dialog.clientWidth+1 && body.scrollTop>0
                        && dialog.querySelector('button').getBoundingClientRect().top>0;
                }),'All help text fits on mobile with a reachable close button');
            }
            await page.keyboard.press('Escape');
        }
        await hideCleaned.press('Space');
        await page.locator('.giving-results[data-hide-no-email="1"][data-hide-cleaned="0"]').waitFor();
        assert.ok(await hideCleaned.evaluate(button=>document.activeElement===button));
        assert.equal(await page.locator('#giving-follow-up-count').innerText(),'1');
        const visibleRules=JSON.parse(new URL(await donorPanel.locator('.giving-follow-up a').getAttribute('href'),page.url()).searchParams.get('rules'));
        assert.deepEqual(visibleRules.rules.slice(1),[{field:'email_status',operator:'is_not',value:'no_email_address'}]);
        const checkDetailsPosition=async()=>{
            const top=(await filters.boundingBox()).y;
            const banner=await page.locator('.audience-sticky-heading').boundingBox();
            assert.ok(top>=banner.y+banner.height-1 && top<page.viewportSize().height/2,
                'The donor filters appear in view below the pinned heading on phones');
        };
        await heading.click();
        await checkDetailsPosition();
        await Promise.all([page.waitForURL(/cohort=other/),filters.locator('[data-giving-cohort=other]').click()]);
        await checkDetailsPosition();
        assert.equal(await list.locator('tbody tr').count(),1);
        assert.match(await list.locator('tbody tr a').getAttribute('href'),/id=3&/);
        for (const [range,lines] of [['365',4],['ytd',5],['mtd',0]]) {
            await page.setViewportSize({width:2100,height:900});
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&range='+range);
            if (range==='365') {
                await checkDonorRow(6);
                const sizes=page.locator('.giving-breakdowns section').filter({hasText:'Net Gift Size'});
                assert.deepEqual(await sizes.locator('progress').evaluateAll(bars=>bars.map(bar=>bar.position)),[0,0.5,0.5,1]);
                assert.deepEqual(await sizes.locator('.giving-share').allTextContents(),['(0.0%)','(25.0%)','(25.0%)','(50.0%)']);
            }
            const trend=await page.locator('.giving-time').boundingBox();
            const methods=await page.locator('.giving-methods').boundingBox();
            assert.ok(Math.abs(trend.width-2*methods.width)<1 && trend.y===methods.y);
            assert.equal(trend.height,methods.height,'Both chart cards share a bottom edge');
            const dates=await trendView.locator('.giving-trend + .giving-key').boundingBox();
            const dateGap=trend.y+trend.height-dates.y-dates.height;
            assert.ok(dateGap>=16 && dateGap<=32,'The dates sit just above the bottom padding');
            if (range==='ytd') {
                const cashLabel=await chart.locator('.giving-method-label.giving-method-cash').boundingBox();
                const labelGap=methods.y+methods.height-cashLabel.y-cashLabel.height;
                assert.ok(labelGap>=16 && labelGap<=36,'The bottom callout has room to move without an empty band below it');
            }
            const boxes=await chart.locator('path:visible').evaluateAll(paths=>paths.map(path=>path.getBoundingClientRect().toJSON()));
            assert.equal(boxes.length,lines);
            for (const [i,a] of boxes.entries()) for (const b of boxes.slice(i+1)) {
                assert.ok(Math.max(a.left-b.right,b.left-a.right,a.top-b.bottom,b.top-a.bottom)>5,
                    'All payment connectors have separate bounds with visible space between strokes');
            }
            assert.equal(await chart.locator('.giving-method-label').count(),range==='ytd'?5:4);
            if (lines) {
                const ring=await chart.locator('svg').boundingBox();
                const area=await chart.boundingBox();
                assert.ok(ring.width>=area.width*.42 && ring.width>170 && Math.abs(ring.width-ring.height)<1);
                assert.ok(await chart.evaluate(el=>[...el.querySelectorAll('.giving-method-label')].every(label=>{
                    const box=label.getBoundingClientRect();
                    const path=el.querySelector('svg a[data-giving-method="'+label.dataset.givingMethod+'"] path');
                    const end=path.getPointAtLength(path.getTotalLength()).matrixTransform(path.getScreenCTM());
                    const gap=label.dataset.side==='left'?end.x-box.right:box.left-end.x;
                    return gap>2 && gap<10 && Math.abs(end.y-(box.top+box.height/2))<1 && label.scrollWidth<=label.clientWidth;
                })),'Each connector finishes beside its own label without crossing the text');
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
            const checkCallout=async method=>{
                const delta=await chart.evaluate(async(el,method)=>{
                    const slice=el.querySelector('svg .giving-method-'+method+' g');
                    const label=el.querySelector('.giving-method-label.giving-method-'+method);
                    await Promise.all(el.getAnimations({subtree:true}).map(a=>a.finished));
                    const path=slice.querySelector('path');
                    const move=slice.getScreenCTM(), base=slice.ownerSVGElement.getScreenCTM();
                    const text=new DOMMatrix(getComputedStyle(label).transform);
                    const end=path.getPointAtLength(path.getTotalLength()).matrixTransform(path.getScreenCTM());
                    const box=label.getBoundingClientRect();
                    return {x:move.e-base.e,y:move.f-base.f,dx:text.e,dy:text.f,
                        gap:Math.min(Math.abs(end.x-box.left),Math.abs(end.x-box.right)),
                        offset:Math.abs(end.y-box.top-box.height/2)};
                },method);
                assert.ok(Math.hypot(delta.x,delta.y)>5 && Math.abs(delta.x-delta.dx)<.1 && Math.abs(delta.y-delta.dy)<.1,
                    'The label follows the slice and connector as a unit');
                assert.ok(delta.gap>2 && delta.gap<10 && delta.offset<1);
            };
            const cardLabel=chart.locator('.giving-method-label.giving-method-card');
            const cardSlice=chart.locator('svg a.giving-method-card');
            await cardLabel.hover();
            assert.equal(await chart.locator('a.is-highlighted').count(),2);
            assert.equal(await chart.locator('svg a.giving-method-card.is-highlighted').count(),1);
            await page.waitForFunction(()=>{
                const g=document.querySelector('.giving-method-chart svg a.is-highlighted g');
                return g && g.getCTM().e-g.ownerSVGElement.getCTM().e>4;
            });
            await checkCallout('card');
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
            await checkCallout('cash');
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
        const checkShares=async(hidden=true)=>{
            assert.equal(await donorPanel.locator('.giving-donor-summary').innerText(),'3 donors • 2 prior • Net +1');
            assert.deepEqual(await donorCards.locator('.giving-donor-shares span:first-child').allTextContents(),
                ['33.3% of donors','33.3% of donors','33.3% of donors','50% of prior donors']);
            assert.deepEqual(await donorCards.locator('.giving-donor-shares span:last-child').allTextContents(),
                ['100% thanked','100% thanked','0% thanked','0% thanked']);
            assert.ok(await donorCards.locator('.giving-donor-shares span').evaluateAll(items=>items.every(el=>
                el.getBoundingClientRect().height>0 && getComputedStyle(el).visibility==='visible')));
            assert.deepEqual(await letters.locator('small span').allTextContents(),['2 unique donors thanked','66.7% of all 3 donors']);
            assert.deepEqual(await donorPanel.locator('.giving-follow-up small > span').allTextContents(),
                ['0% unmatched/pending',hidden?'0% posted and not thanked':'33.3% posted and not thanked']);
        };
        assert.equal(await heading.getAttribute('aria-expanded'),'false');
        await checkReviewLink();
        await checkShares();
        await heading.press('Enter');
        assert.ok(await list.isVisible());
        await checkShares();
        await heading.click();
        assert.ok(await list.isHidden());
        await allDonors.click();
        assert.equal(await heading.getAttribute('aria-expanded'),'true');
        const checkList=async(key,ids)=>{
            const filter=filters.locator('[data-giving-cohort="'+key+'"]');
            await Promise.all([page.waitForURL(new RegExp('cohort='+key)),filter.click()]);
            assert.equal(await filter.getAttribute('aria-current'),'true');
            assert.deepEqual(await list.locator('tbody tr a').evaluateAll(links=>
                links.map(link=>Number(new URL(link.href).searchParams.get('id')))),ids);
        };
        await checkList('first',[1]);
        await checkList('retained',[2]);
        await checkList('returning',[2,3]);
        assert.match(await list.locator('header').innerText(),/2 donors · 66.7% of donors · 50% thanked/);
        await checkList('reactivated',[3]);
        await checkList('lapsed',[4]);
        await checkList('needs_thanks',[]);
        await Promise.all([page.waitForURL(/cohort=thank_you/),letters.click()]);
        await checkShares();
        assert.ok(await list.isVisible());
        const received=list.getByRole('link',{name:'Received Thank You Email(s)',exact:true});
        const missing=list.locator('.giving-email-lists').getByRole('link',{name:'Needing Thank-You',exact:true});
        assert.equal(await list.locator('.giving-email-lists > span').innerText(),'•');
        assert.equal(await missing.getAttribute('target'),'_blank');
        assert.equal(await missing.getAttribute('rel'),'noopener');
        assert.equal(await received.getAttribute('target'),null);
        assert.equal(await hideNoEmail.getAttribute('aria-checked'),'true');
        assert.equal(await page.locator('.giving-follow-up strong').innerText(),'0');
        const filteredLink=await missing.getAttribute('href');
        await hideNoEmail.press('Space');
        await page.locator('.giving-results[data-hide-no-email="0"]').waitFor();
        assert.ok(await hideNoEmail.evaluate(button=>document.activeElement===button));
        const cleanedRule={field:'email_status',operator:'is_not',value:'cleaned'};
        assert.deepEqual(JSON.parse(new URL(await missing.getAttribute('href'),page.url()).searchParams.get('rules')).rules.slice(1),[cleanedRule]);
        await hideCleaned.click();
        await page.locator('.giving-results[data-hide-cleaned="0"]').waitFor();
        const dates={value:'2026-12-14',end_date:'2026-12-14',timezone:'America/Chicago'};
        for (const [link,rules] of [
            [received,[{field:'giving:thank_you',operator:'between',...dates}]],
            [missing,[{field:'giving:unthanked',operator:'net',period:'between',start_date:dates.value,end_date:dates.end_date,timezone:dates.timezone}]]
        ]) {
            const params=new URL(await link.getAttribute('href'),page.url()).searchParams;
            assert.equal(params.get('view'),'contacts');
            assert.equal(params.get('archived'),'all');
            assert.deepEqual(JSON.parse(params.get('rules')),{match:'all',rules});
        }
        assert.equal(await page.locator('.giving-follow-up strong').innerText(),'1');
        assert.equal(await page.locator('.giving-follow-up a').getAttribute('href'),await missing.getAttribute('href'));
        assert.equal(await hideNoEmail.getAttribute('aria-checked'),'false');
        const unfilteredLink=await missing.getAttribute('href');
        await checkShares(false);
        await hideNoEmail.click();
        await page.locator('.giving-results[data-hide-no-email="1"]').waitFor();
        assert.equal(await hideNoEmail.getAttribute('aria-checked'),'true');
        assert.ok(await hideNoEmail.evaluate(button=>document.activeElement===button));
        assert.equal(await hideCleaned.getAttribute('aria-checked'),'false');
        await hideCleaned.click();
        await page.locator('.giving-results[data-hide-cleaned="1"]').waitFor();
        assert.equal(await page.locator('.giving-follow-up strong').innerText(),'0');
        assert.deepEqual(await page.locator('.giving-follow-up small > span').allTextContents(),['0% unmatched/pending','0% posted and not thanked']);
        assert.equal(await missing.getAttribute('href'),filteredLink);
        assert.equal(await page.locator('.giving-follow-up a').getAttribute('href'),filteredLink);
        assert.deepEqual(JSON.parse(new URL(filteredLink,page.url()).searchParams.get('rules')),{match:'all',rules:[
            {field:'giving:unthanked',operator:'net',period:'between',start_date:dates.value,end_date:dates.end_date,timezone:dates.timezone},
            {field:'email_status',operator:'is_not',value:'no_email_address'},cleanedRule
        ]});
        assert.notEqual(filteredLink,unfilteredLink);
        assert.equal(await page.locator('#giving-filters').evaluate(form=>new FormData(form).get('hide_no_email')),null);
        assert.ok(!new URL(await filters.locator('[data-giving-cohort=needs_thanks]').getAttribute('href'),page.url()).searchParams.has('hide_no_email'));
        await checkShares();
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
        await checkShares();
        await letters.click();
        assert.ok(await list.isVisible());
        await Promise.all([page.waitForURL(/cohort=all/),allDonors.click()]);
        assert.equal(await list.locator('tbody tr').count(),3);
        await page.reload();
        assert.ok(await list.isHidden());
        assert.equal(await page.evaluate(()=>window.scrollY),0,'Reload clears the donor jump');
        await checkShares();
        await page.evaluate(()=>{
            history.replaceState(null,'',location.pathname+location.search+'#giving-goals');
            window.scrollTo({top:400,behavior:'instant'});
        });
        await page.reload();
        assert.equal(new URL(page.url()).hash,'');
        assert.equal(await page.evaluate(()=>window.scrollY),0,'Old goal-save URLs reload at the top');
        for (const width of [1440,390]) {
            await page.setViewportSize({width,height:900});
            assert.equal(await page.locator('a[href*="review=unmatched"]').count(),0);
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&review=unmatched');
            const review=page.locator('.giving-review');
            await review.waitFor();
            assert.match(await review.innerText(),/Merged Subsplash Profile/);
            assert.ok(await review.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await review.getByRole('link',{name:'Show All Dates'}).click();
            await page.waitForURL(/history=all/);
            await review.getByRole('link',{name:/View Gifts/}).click();
            await page.waitForURL(/profile=8/);
            assert.match(await review.innerText(),/Subsplash still lists the old profile/);
            assert.match(await review.innerText(),/\$123\.45/);
            assert.ok(await review.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await review.getByRole('link',{name:'Back to Giving Dashboard'}).click();
            await page.locator('.giving-dashboard').waitFor();
        }
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
