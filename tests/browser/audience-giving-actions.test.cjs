'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const render = source => execFileSync('php', ['-r',source], {cwd:root, encoding:'utf8', maxBuffer:16*1024*1024});
const editor = render('$argv[1]="editor";$taskOwners=[["id"=>1,"username"=>"TestEditor"]];$givingFunds=["sample"=>"Education"];require "tests/browser/audience-mobile-flow-fixture.php";');
const designer = render('require "tests/browser/audience-designer-order-fixture.php";');
function report(days) {
    return render("require 'src/functions.php';require 'src/audience_store.php';require 'src/audience_campaign_giving.php';"+
        "$id=42;$givingDays="+Number(days)+";$draft=['tracking'=>['clicks'=>true]];"+
        "$givingResponse=['delivery'=>['label'=>'After Delivery','audience'=>4,'donors'=>1,'gifts'=>2,'first'=>1,'recurring'=>0,'per_email'=>500,'cents'=>2000]];"+
        "echo '<!doctype html><html lang=\"en\">';renderPageHead('Report',['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-ui-standards.min.css'],'scripts'=>['assets/js/audience.min.js']]);"+
        "echo '<body class=\"audience-app\"><main class=\"audience-content\">';require 'src/templates/audience/campaign-giving.php';echo '</main></body></html>';");
}

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport:{width:1500,height:1000}});
        page.setDefaultTimeout(4500);
        const errors = [], saves = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*',route=>{
            const req=route.request(),url=new URL(req.url());
            if (url.hostname!=='giving.test') return route.abort();
            if (url.pathname==='/audience.php') {
                if (req.method()==='GET') {
                    const view=url.searchParams.get('view');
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
        assert.deepEqual(errors,[]);
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
