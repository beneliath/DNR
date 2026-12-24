'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const {deviceScaleFactor, captureMetadata} = require('../../scripts/manual/capture-png.cjs');
const root = path.resolve(__dirname, '../..');
const output = process.env.DNR_REVIEW_OUTPUT;

const groups = [
    {key:'connections',label:'Connections',more:'audience.php?view=contacts&q=Bennett',more_archived:'audience.php?view=contacts&q=Bennett&archived=1',items:[
        {title:'nora.bennett@example.org',description:'Nora Bennett · Subscribed',icon:'person',archived:false,href:'audience.php?view=contact&id=7'},
        {title:'sam.bennett@example.org',description:'Sam Bennett · Subscribed',icon:'person',archived:true,href:'audience.php?view=contact&id=8'},
    ]},
    {key:'notes',label:'Notes',more:'audience.php?view=notes&note_search=Bennett',items:[
        {title:'Sam Bennett · Dec 14, 2026, 10:30 AM CST',description:'Sam Bennett asked for a copy of the winter volunteer schedule.',icon:'page',archived:true,href:'audience.php?view=contact&id=8&tab=notes#note-3'},
    ]},
    {key:'correspondence',label:'Correspondence',items:[
        {title:'Sam Bennett · Volunteer schedule',description:'Hi Sam Bennett, here are the dates we discussed for January.',icon:'campaign',archived:true,href:'audience.php?view=contact&id=8&tab=correspondence&letter=1'},
    ]},
    {key:'flows',label:'Flows',items:[
        {title:'Bennett Center volunteer welcome',description:'Automation flow',status:'paused',updated_at:'2026-11-18 12:00:00',icon:'action',archived:true,href:'audience.php?view=flow-report&id=2'},
    ]},
    {key:'campaigns',label:'Campaigns',more:'audience.php?view=campaigns&search=Bennett',more_archived:'audience.php?view=campaigns&search=Bennett&trash=1',items:[
        {title:'Bennett Center winter drive',description:'Regular Email',status:'sent',updated_at:'2026-11-17 12:00:00',icon:'campaign',archived:true,href:'audience.php?view=campaign-delivery&id=4'},
    ]},
];

(async () => {
    const browser = await chromium.launch();
    try {
        for (const width of [1512, 390]) for (const dark of [false, true]) {
            const capture = output && width === 1512 && !dark;
            const page = await browser.newPage({viewport:{width,height:1280},deviceScaleFactor:capture ? deviceScaleFactor : 1});
            page.setDefaultTimeout(5000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.addInitScript(dark => localStorage.setItem('theme',dark ? 'dark' : 'light'),dark);
            await page.route('https://search.test/**', route => {
                const {pathname,searchParams} = new URL(route.request().url());
                if (searchParams.get('api') === 'workspace_search') {
                    return route.fulfill({json:{groups:searchParams.get('q') === 'Bennett' ? groups : []}});
                }
                if (pathname === '/audience.php') {
                    const query = 'fixture_activity=1&fixture_search=1&fixture_timezone=America%2FChicago&' + searchParams;
                    const body = execFileSync('php',['tests/browser/audience-tag-actions-fixture.php','editor','active','locked','2',query,'','contact'],{cwd:root});
                    return route.fulfill({contentType:'text/html',body});
                }
                if (pathname === '/profile_picture.php') {
                    const body = execFileSync('php',['-r','require "src/profile_helpers.php"; echo profileInitialsSvg(["first_name"=>"Example","last_name"=>"User"]);'],{cwd:root});
                    return route.fulfill({contentType:'image/svg+xml',body});
                }
                if (pathname.startsWith('/assets/')) return route.fulfill({path:path.join(root,'src',pathname)});
                return route.fulfill({status:404});
            });
            const profile = async (state, name) => {
                const badge = page.locator('.audience-page-heading .audience-record-state');
                await badge.waitFor({state:'visible'});
                assert.equal(await page.locator('html.dark-mode').count(),dark ? 1 : 0);
                assert.equal(await badge.innerText(),state);
                assert.equal(await page.locator('.person-identity').innerText(),name);
                assert.equal(await page.locator('.person-marketing-details .audience-status').innerText(),'Subscribed');
                assert.equal(await page.locator('.profile-inbox-message').count(),state === 'Active' ? 1 : 0);
                assert.ok(await badge.evaluate(el => el.getBoundingClientRect().right <= innerWidth));
                if (capture) {
                    fs.mkdirSync(output,{recursive:true});
                    const png = await page.screenshot({clip:{x:0,y:0,width,height:620},animations:'disabled'});
                    captureMetadata(path.join(output,'profile-' + state.toLowerCase() + '.png'),png);
                }
                return badge.evaluate(el => getComputedStyle(el).backgroundColor);
            };
            await page.goto('https://search.test/audience.php?view=contact&id=7');
            const active = await profile('Active','Nora Bennett');
            await page.locator('[data-global-search-open]').click();
            const dialog = page.locator('#audience-search');
            await dialog.locator('input[name=q]').fill('Bennett');
            const rows = dialog.locator('a.audience-search-row');
            await rows.nth(5).waitFor();
            assert.equal(await rows.first().locator('.audience-record-state').count(),0);
            assert.deepEqual(await rows.locator('.audience-record-state').allTextContents(),
                ['Archived','Archived Connection','Archived Connection','Archived','Archived']);
            assert.deepEqual(await rows.locator('.audience-search-status').allTextContents(),['Paused','Sent']);
            assert.deepEqual(await dialog.locator('.audience-search-more').allTextContents(),
                ['View Active Connections','View Archived Connections','View All Notes','View Archived Campaigns']);
            assert.equal(await dialog.getByRole('link',{name:'View Archived Connections'}).getAttribute('href'),groups[0].more_archived);
            assert.equal(await dialog.getByRole('link',{name:'View Archived Campaigns'}).getAttribute('href'),groups[4].more_archived);
            assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth));
            if (capture) captureMetadata(path.join(output,'search.png'),await dialog.screenshot({animations:'disabled'}));
            await rows.nth(1).click();
            await page.waitForURL('**/audience.php?view=contact&id=8');
            assert.notEqual(await profile('Archived','Sam Bennett'),active);
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('MessageMonkey search and profile archive badges passed on desktop and mobile in both themes.');
    } finally {
        await browser.close();
    }
})().catch(error => {console.error(error);process.exitCode = 1;});
