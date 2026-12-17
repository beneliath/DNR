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
        $givingData = ['known'=>0, 'count'=>0, 'net'=>0, 'previous'=>0, 'priorCount'=>0, 'priorDonors'=>0, 'retention'=>null, 'unmatchedCount'=>0,
            'cohorts'=>array_fill_keys(['all','first','returning','retained','lapsed'], []), 'summary'=>['mtd'=>0, 'ytd'=>0],
            'schedules'=>['available'=>false], 'groups'=>['Gift Type'=>[], 'Donor History'=>[]]];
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
        for (const width of [1500,390]) {
            await page.setViewportSize({width,height:800});
            await page.goto('https://giving.test/audience.php?view=analytics&section=giving&cohort=all#giving-donors');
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
            await checkQuestions('audience','2026-09-17');
            const prompts=await page.locator('.analytics-report-prompts').boundingBox();
            const reportArea=await page.locator('.giving-dashboard').boundingBox();
            assert.ok(width===390 ? prompts.y+prompts.height<=reportArea.y : prompts.x+prompts.width<=reportArea.x);
            assert.ok(await questions.evaluateAll(items=>items.every(el=>el.scrollWidth<=el.clientWidth)));
            const toggle=page.getByRole('switch',{name:'Hide Non-Attributable Gifts'});
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(await page.locator('.giving-scope-note').innerText(),'');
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
            assert.equal(await toggle.getAttribute('aria-checked'),'false');
            release();
            await page.waitForURL(/scope=subsplash/);
            await page.locator('.page-loading-indicator').waitFor({state:'detached'});
            assert.ok(await original.evaluate(el=>el.isConnected));
            assert.deepEqual(await toggle.boundingBox(),position);
            assert.equal((await page.locator('#giving-summary').boundingBox()).y,cards.y);
            assert.match(await page.locator('.giving-scope-note').innerText(),/No unmatched/);
            await page.locator('[data-giving-filters] select[name=range]').selectOption('30');
            await checkQuestions('subsplash','2026-09-17');
            await Promise.all([page.waitForURL(/range=30.*#giving-summary$/),apply.click()]);
            await checkQuestions('subsplash','2026-11-16');
            assert.equal(new URL(page.url()).searchParams.get('scope'),'subsplash');
            assert.ok(await page.locator('a[href*="cohort=retained"][href*="scope=subsplash"]').count());
            const gap=await page.evaluate(()=>document.querySelector('.giving-cards').getBoundingClientRect().top
                - document.querySelector('.audience-sticky-heading').getBoundingClientRect().bottom);
            assert.ok(gap>0 && gap<24, `Unexpected gap of ${gap}px above results at ${width}px`);
            await Promise.all([page.waitForURL(/scope=audience/),toggle.press('Space')]);
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(new URL(page.url()).searchParams.get('range'),'30');
            failGiving=true;
            await toggle.click();
            await page.locator('[data-giving-error]').waitFor({state:'visible'});
            assert.equal(await toggle.getAttribute('aria-checked'),'true');
            assert.equal(new URL(page.url()).searchParams.get('scope'),'audience');
            await checkQuestions('audience','2026-11-16');
            failGiving=false;
            await page.getByRole('textbox',{name:/Custom End/}).fill('11/01/2026');
            await Promise.all([page.waitForURL(/range=custom/),apply.click()]);
            assert.ok(await page.getByRole('alert').evaluate(el=>el.getBoundingClientRect().top
                >= document.querySelector('.audience-sticky-heading').getBoundingClientRect().bottom));
        }
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
