'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {test} = require('node:test');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname,'../..');

function fixture(bundle) {
    const head=execFileSync('php',['-r',`
        require 'src/functions.php';
        renderPageHead('Dropdowns',['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/'.$argv[1].'.min.js']]);
    `,bundle],{cwd:root,encoding:'utf8'});
    return `<!doctype html><html>${head}<body class="audience-app" data-mm-workspace="workspace">
        <form><label>Period<select name="range">
          <option value="90">Last 90 Days</option><option disabled>Unavailable</option>
          <option hidden>Hidden</option><option value="today">Today</option>
        </select></label><button type="button">Next</button></form>
        <form id="search"><label>Search Connections<input type="search" list="suggestions" name="q"></label>
          <datalist id="suggestions"><option value="Willow Creek"><option value="West Lake"></datalist>
          <button type="submit">Search</button></form>
        <select multiple><option>Multiple</option></select><select size="3"><option>List</option></select>
        <div popover id="filters"><label>Sort<select><option>Name</option><option>Date</option></select></label></div>
        <dialog></dialog></body></html>`;
}

for (const engine of (process.env.DNR_BROWSER_ENGINES || 'chromium,firefox,webkit').split(',')) {
    test(engine+' uses the shared MessageMonkey popup for selects and suggestions',async()=>{
        const browser=await engines[engine].launch();
        try {
            for (const mobile of [false,true]) {
                const page=await browser.newPage({viewport:{width:mobile?390:1280,height:760},hasTouch:mobile});
                page.setDefaultTimeout(4000);
                const errors=[];
                page.on('pageerror',error=>errors.push(error.message));
                const html=fixture(mobile?'audience-home':'audience');
                await page.route('https://dropdown.test/**',route=>{
                    const {pathname}=new URL(route.request().url());
                    if (pathname==='/') return route.fulfill({contentType:'text/html',body:html});
                    return route.fulfill({path:path.join(root,'src',pathname)});
                });
                await page.goto('https://dropdown.test/');
                await page.evaluate(dark=>{
                    document.documentElement.classList.toggle('dark-mode',dark);
                    window.changes=[];
                    for (const type of ['input','change']) document.querySelector('form').addEventListener(type,e=>changes.push([type,e.target.value]));
                },mobile);
                const press=el=>mobile?el.tap():el.click();
                const field=page.getByRole('combobox',{name:'Period'});
                const list=page.locator('.mm-select-menu');
                await press(field);
                await list.waitFor();
                assert.equal(await list.getByRole('option').count(),3);
                assert.ok(await list.getByRole('option',{selected:true,name:'Last 90 Days'}).isVisible());
                assert.ok(await list.evaluate(el=>{
                    const style=getComputedStyle(el),box=el.getBoundingClientRect();
                    return style.borderRadius==='12px' && style.boxShadow!=='none' && box.left>=0 && box.right<=innerWidth;
                }));
                await press(list.getByRole('option',{name:'Today'}));
                assert.equal(await field.inputValue(),'today');
                assert.deepEqual(await page.evaluate(()=>window.changes),[['input','today'],['change','today']]);
                assert.equal(await field.evaluate(el=>new FormData(el.form).get('range')),'today');
                await field.press('Space');
                await field.press('ArrowUp');
                await field.press('Escape');
                assert.equal(await field.inputValue(),'today');
                await field.press('ArrowDown');
                await field.press('ArrowUp');
                await field.press('Enter');
                assert.equal(await field.inputValue(),'90');
                await press(field);
                await press(page.getByRole('button',{name:'Next'}));
                assert.ok(await list.isHidden());
                for(const other of await page.locator('select[multiple], select[size]').all()){
                    await other.press('ArrowDown');
                    assert.ok(await list.isHidden());
                }
                const search=page.locator('#search input');
                await page.locator('#search').evaluate(form=>form.addEventListener('submit',event=>{
                    event.preventDefault();
                    form.dataset.submitted=new FormData(form).get('q');
                }));
                await press(search);
                assert.equal(await list.getByRole('option').count(),2);
                await search.fill('creek');
                assert.deepEqual(await list.getByRole('option').allTextContents(),['Willow Creek']);
                await press(list.getByRole('option',{name:'Willow Creek'}));
                assert.equal(await search.inputValue(),'Willow Creek');
                assert.ok(await list.isHidden());
                await search.fill('West');
                await search.press('Space');
                await search.press('Enter');
                assert.equal(await page.locator('#search').getAttribute('data-submitted'),'West ');
                await search.fill('new');
                assert.ok(await list.isHidden());
                await page.locator('#suggestions').evaluate(el=>el.replaceChildren(new Option('','New Place')));
                await list.getByRole('option',{name:'New Place'}).waitFor();
                await search.press('Escape');
                assert.equal(await search.inputValue(),'new');
                await search.press('ArrowDown');
                await search.press('Enter');
                assert.equal(await search.inputValue(),'New Place');
                assert.ok(await list.isHidden());
                await page.evaluate(()=>document.querySelector('#filters').showPopover());
                await press(page.locator('#filters select'));
                await press(list.getByRole('option',{name:'Date'}));
                assert.ok(await page.locator('#filters').isVisible());
                await page.evaluate(()=>{
                    document.querySelector('#filters').hidePopover();
                    const dialog=document.querySelector('dialog'),select=document.createElement('select');
                    select.setAttribute('aria-label','Added later');
                    for(let i=0;i<50;i++) select.add(new Option('Choice '+i,String(i)));
                    select.value='49';
                    dialog.append(select);
                    dialog.showModal();
                });
                const added=page.getByRole('combobox',{name:'Added later'});
                await press(added);
                assert.ok(await list.evaluate(el=>el.scrollTop>0 && el.scrollHeight>el.clientHeight));
                await added.press('Escape');
                assert.ok(await page.getByRole('dialog').isVisible());
                await added.press('ArrowDown');
                await added.press('Home');
                await added.press('Enter');
                assert.equal(await added.inputValue(),'0');
                assert.deepEqual(errors,[]);
                await page.close();
            }
        } finally { await browser.close(); }
    });
}
