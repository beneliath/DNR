'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixtureDefinitions = `$fixtureSegmentFields=[['id'=>1,'label'=>'Score','field_type'=>'number'],['id'=>2,'label'=>'Anniversary','field_type'=>'date'],['id'=>3,'label'=>'Birthday','field_type'=>'birthday'],['id'=>4,'label'=>'Interests','field_type'=>'checkboxes']];$fixtureSegmentGroups=[['id'=>1,'name'=>'Preferences','options'=>[['id'=>3,'name'=>'News']]]];$fixtureSegmentCampaigns=[7=>'Example Campaign'];$fixtureSegmentLinks=[str_repeat('a',64)=>'Example Link'];`;
const fixture = execFileSync('php', ['-r', fixtureDefinitions+'require "tests/browser/audience-segment-actions-fixture.php";', 'editor'], {cwd:root,encoding:'utf8'});
const flowFixture = execFileSync('php', ['-r', fixtureDefinitions+'require "tests/browser/audience-mobile-flow-fixture.php";', 'editor'], {cwd:root,encoding:'utf8'});

async function alignedCondition(row) {
    await row.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    const boxes = await row.evaluate(row => [...row.querySelectorAll(':scope>select:not([multiple]),:scope>input,:scope>.date-picker-field .date-picker-box>input,:scope>.rule-field-picker>input,:scope>.rule-membership>summary')].filter(node => node.getClientRects().length).map(node => {
        let item=node; while (item.parentElement!==row) item=item.parentElement;
        const box=node.getBoundingClientRect();
        return {label:node.getAttribute('aria-label')||node.tagName,row:item.getBoundingClientRect().top,top:box.top,height:box.height};
    }));
    for (const box of boxes) for (const other of boxes.filter(other => Math.abs(box.row-other.row)<1)) assert.ok(Math.abs(box.top-other.top)<1 && Math.abs(box.height-other.height)<1, `Condition controls align: ${JSON.stringify([box,other])}`);
}

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.CHROMIUM_EXECUTABLE});
    try {
        for (const width of [390,768,1440]) for (const dark of [false,true]) {
            const page = await browser.newPage({viewport:{width,height:1000}});
            page.setDefaultTimeout(7000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme', dark ? 'dark' : 'light'), dark);
            await page.route('http://giving-segments.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname === '/audience.php') {
                    if (route.request().method() === 'POST') {
                        const input=Object.fromEntries(new URLSearchParams(route.request().postData()));
                        return route.fulfill({contentType:'application/json',body:JSON.stringify({id:1,version:Number(input.version)+1,errors:[]})});
                    }
                    return route.fulfill({contentType:'text/html',body:url.searchParams.get('view')==='flow' ? flowFixture : fixture});
                }
                const file = path.join(root, 'src', url.pathname);
                return fs.existsSync(file) ? route.fulfill({body:fs.readFileSync(file),contentType:file.endsWith('.js') ? 'text/javascript' : file.endsWith('.css') ? 'text/css' : 'image/svg+xml'}) : route.fulfill({status:404,body:''});
            });
            await page.goto('http://giving-segments.test/audience.php?view=segments');
            await page.locator('[data-segment-new]').click();
            const dialog = page.getByRole('dialog', {name:'Segment Builder',exact:true});
            const row = dialog.locator('.segment-condition').first();
            const choose = async label => {
                await row.getByRole('combobox', {name:'Filter Field',exact:true}).fill(label);
                await page.getByRole('option', {name:label,exact:true}).click();
            };
            const rules = async () => JSON.parse(await dialog.locator('[name=rules]').inputValue()).rules;
            const aligned = async () => {
                await row.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                const boxes = await row.locator('.giving-rule-values>label').evaluateAll(labels => labels.map(label => {
                    const control = [...label.querySelectorAll('input,select')].find(node => node.getClientRects().length);
                    const box = control.getBoundingClientRect();
                    return {label:label.firstChild.textContent, row:label.getBoundingClientRect().top, top:box.top, height:box.height};
                }));
                for (const box of boxes) for (const other of boxes.filter(other => Math.abs(box.row-other.row)<1)) {
                    assert.ok(Math.abs(box.top-other.top)<1 && Math.abs(box.height-other.height)<1, `Giving fields align: ${JSON.stringify([box,other])}`);
                }
            };
            const fillDate = async (label, value) => {
                // The shared calendar enhances the original date value input asynchronously.
                const input = row.locator(`input[aria-label="${label}"][data-date-picker]`);
                await input.evaluate((node, value) => { node.value=value; node.dispatchEvent(new Event('input',{bubbles:true})); node.dispatchEvent(new Event('date-picker:refresh')); }, value);
            };
            await choose('Gift Date');
            await fillDate('Start Date', '2026-03-01');
            await fillDate('End Date', '2026-03-31');
            await row.getByLabel('Time Zone', {exact:true}).selectOption('America/Chicago');
            await aligned();
            assert.deepEqual((await rules())[0], {field:'giving:date',operator:'between',value:'2026-03-01',timezone:'America/Chicago',end_date:'2026-03-31'});
            await choose('Gift Activity Including Pending ACH');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('not_between');
            await fillDate('Start Date','2026-03-01');
            await fillDate('End Date','2026-03-31');
            assert.equal((await rules())[0].field,'giving:activity');
            assert.equal((await rules())[0].end_date,'2026-03-31');
            await choose('Gift Payment Method');
            assert.equal((await rules())[0].value, 'any');
            await row.getByLabel('Payment Method', {exact:true}).selectOption('check');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('gross');
            await fillDate('Start Date', '2026-03-01');
            await fillDate('End Date', '2026-03-31');
            await aligned();
            assert.equal((await rules())[0].operator, 'gross');
            assert.equal((await rules())[0].value, 'check');
            assert.equal((await rules())[0].start_date, '2026-03-01');
            await choose('All-Time Giving (USD)');
            await row.getByLabel('Amount (USD)', {exact:true}).fill('500.25');
            assert.equal((await rules())[0].value, '500.25');
            assert.equal((await rules())[0].end_date, undefined);
            await choose('Total Given in Period (USD)');
            await aligned();
            await row.getByLabel('Amount (USD)', {exact:true}).fill('100');
            await row.getByLabel('Giving Period', {exact:true}).selectOption('last_days');
            await row.getByLabel('Number of Days', {exact:true}).fill('90');
            await aligned();
            assert.equal((await rules())[0].days, '90');
            assert.equal((await rules())[0].value, '100');
            await choose('Gift Count');
            await row.getByLabel('Number of Gifts', {exact:true}).fill('2');
            await aligned();
            assert.equal((await rules())[0].period, 'all');
            await choose('First Gift Date');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('last_days');
            await row.getByLabel('Number of Days', {exact:true}).fill('30');
            assert.equal((await rules())[0].value, '30');
            await choose('Last Gift Date');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('older_days');
            await row.getByLabel('Number of Days', {exact:true}).fill('365');
            assert.equal((await rules())[0].operator, 'older_days');
            await choose('Largest Gift (USD)');
            await row.getByLabel('Amount (USD)', {exact:true}).fill('1000');
            await choose('Giving History');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('never');
            assert.equal((await rules())[0].operator, 'never');
            await choose('Giving Changes');
            await row.getByLabel('Condition Operator', {exact:true}).selectOption('decreased');
            await fillDate('Start Date', '2026-03-01');
            await fillDate('End Date', '2026-03-31');
            await row.getByLabel('Time Zone', {exact:true}).selectOption('America/Chicago');
            assert.equal((await rules())[0].period, 'between');
            assert.equal((await rules())[0].end_date, '2026-03-31');
            await aligned();
            for (const input of await row.locator('input:visible, select:visible, button:visible').all()) {
                const box = await input.boundingBox();
                assert.ok(box.x >= 0 && box.x+box.width <= width+1, 'Giving controls fit the viewport');
            }
            for (const [label,operator] of [['Email Address','contains'],['Email Subscription Status','is'],['Date Added','is'],['Tags','any'],['Group Membership','any'],['Score','gt'],['Anniversary','is'],['Birthday','is'],['Interests','contains'],['Connection Added','before'],['Connection Added','last_days'],['Email Link Clicked','before'],['Email Opened','last_days']]) {
                await choose(label);
                await row.getByLabel('Condition Operator', {exact:true}).selectOption(operator);
                await alignedCondition(row);
                for (const control of await row.locator('input:visible,select:visible,summary:visible').all()) {
                    const box=await control.boundingBox();
                    assert.ok(box.x>=0 && box.x+box.width<=width+1, `${label} fits the viewport`);
                }
            }
            assert.deepEqual(errors, []);
            await dialog.getByRole('button', {name:'Cancel',exact:true}).click();
            await page.goto('http://giving-segments.test/audience.php?view=flow');
            await page.getByRole('button', {name:'Settings',exact:true}).click();
            const flowGroup=page.locator('[data-flow-settings] .flow-rule-group').first();
            await flowGroup.getByRole('button', {name:'Add Condition',exact:true}).click();
            const flowRow=flowGroup.locator('.flow-rule-row').first();
            for (const [field,operator] of [['email','contains'],['created_at','is'],['custom:3','is'],['email_status','is'],['custom:1','gt'],['engagement:click','before'],['giving:period_total','gt']]) {
                await flowRow.locator(':scope>select').nth(0).selectOption(field);
                await flowRow.locator(':scope>select').nth(1).selectOption(operator);
                await alignedCondition(flowRow);
                if (field==='giving:period_total') {
                    await flowRow.getByLabel('Giving Period', {exact:true}).selectOption('last_days');
                    await flowRow.getByLabel('Number of Days', {exact:true}).fill('30');
                    await flowRow.getByLabel('Amount (USD)', {exact:true}).fill('100.25');
                }
            }
            assert.deepEqual(errors, []);
            await page.close();
        }
        console.log('Segment and automation conditions passed giving, text, date, birthday, numeric, membership and engagement alignment at mobile/tablet/desktop widths in both themes');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
