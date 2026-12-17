'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{execFileSync}=require('node:child_process');
const {expandRowActions,assertActionGeometry}=require('./helpers/responsive-workspace.cjs');
const {chromium}=require(process.env.DNR_PLAYWRIGHT_MODULE||'playwright'),root=path.resolve(__dirname,'../..');
(async()=>{
 const browser=await chromium.launch({headless:true});let checks=0;
 try{
  for(const width of [390,1440])for(const dark of [false,true])for(const role of ['admin','editor','reviewer']){
   const page=await browser.newPage({viewport:{width,height:1000},timezoneId:'Asia/Tokyo'}),errors=[],posts=[];let unlocked=false,profileTimezone='America/Chicago';
   page.setDefaultTimeout(6000);page.on('pageerror',error=>errors.push(error.message));
   await page.addInitScript(dark=>localStorage.setItem('theme',dark?'dark':'light'),dark);
   await page.route('http://giving.test/**',route=>{
    const request=route.request(),url=new URL(request.url());
    if(['/admin_elevation.php','/admin_unlock_status.php'].includes(url.pathname)){
     if(request.method()==='POST')unlocked=true;
     return route.fulfill({json:{unlocked,csrf_token:unlocked?'rotated-token':'fixture-token',server_now:Date.now()/1000,expires_at:unlocked?Date.now()/1000+300:null}});
    }
    if(url.pathname==='/audience.php'){
     if(request.method()==='POST'){posts.push(Object.fromEntries(new URLSearchParams(request.postData())));return route.fulfill({contentType:'text/html',body:'<p>Fictional donation deleted</p>'});}
     if(url.searchParams.get('view')==='contact')url.searchParams.set('fixture_timezone',profileTimezone);
     const args=url.searchParams.get('view')==='contact'?['tests/browser/audience-tag-actions-fixture.php',role,'active','locked','2',url.searchParams.toString(),'','contact']:['tests/browser/audience-counts-fixture.php',url.searchParams.toString()];
     return route.fulfill({contentType:'text/html',body:execFileSync('php',args,{cwd:root,encoding:'utf8'})});
    }
    const file=path.join(root,'src',url.pathname);
    return fs.existsSync(file)&&fs.statSync(file).isFile()?route.fulfill({body:fs.readFileSync(file),contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':'image/svg+xml'}):route.fulfill({status:404,body:''});
   });
   await page.goto('http://giving.test/audience.php?view=contact&id=7&tab=giving');
   const history=page.locator('.person-giving-history'),edit=history.locator('[data-donation-edit]'),remove=history.locator('[data-donation-delete]');
   assert.deepEqual((await history.locator('[data-giving-running-total]').allTextContents()).map(text=>text.trim()),['$75.00','$25.00']);checks++;
   assert.equal(await history.locator('th[aria-sort]').getAttribute('aria-sort'),'descending');
   const toggleDateSort=async direction=>{
    if(width===390)await history.getByRole('combobox',{name:/^Sort/}).selectOption({label:'Date and Time '+direction});
    else await history.getByRole('link',{name:'Date and Time '+direction}).click();
    await page.waitForURL(url=>url.searchParams.get('giving_direction')===(direction==='↓'?'asc':'desc'));
   };
   await toggleDateSort('↓');
   assert.equal(await history.locator('th[aria-sort]').getAttribute('aria-sort'),'ascending');
   assert.deepEqual((await history.locator('[data-giving-running-total]').allTextContents()).map(text=>text.trim()),['$25.00','$75.00']);checks+=3;
   await toggleDateSort('↑');
   assert.equal(await history.locator(':scope > .mm-pagination, hr').count(),0);
   assert.equal(await history.evaluate(node=>getComputedStyle(node).borderWidth),'0px');
   assert.equal(await history.locator('tbody tr:last-child td').first().evaluate(node=>getComputedStyle(node).borderBottomWidth),'0px');
   assert.equal(await page.evaluate(()=>document.scrollingElement.scrollWidth>innerWidth),false);checks+=4;
   assert.equal(await edit.count(),role==='reviewer'?0:2);assert.equal(await remove.count(),role==='admin'?2:0);checks+=2;
   if(role!=='reviewer'){
    await expandRowActions(history.locator('.audience-actions').first());
    await assertActionGeometry(page,history.locator('.audience-actions').first().locator('.action-icon-button'),width===390);
    assert.equal(await edit.first().locator('svg').count(),1);await edit.first().click();
    const editor=page.getByRole('dialog',{name:'Edit Donation'});await editor.waitFor();
    assert.equal(await editor.getByLabel('Donation Amount (USD)').inputValue(),'50.00');
    assert.equal(await page.locator('#admin-unlock-dialog').isVisible(),false);
    for(const [instant,expected] of [['2026-12-04T03:04:05Z','2026-12-03 21:04:05-06:00'],['2026-07-01T05:00:00Z','2026-07-01 00:00:00-05:00']]){
     await page.clock.setFixedTime(new Date(instant));await editor.getByRole('button',{name:'Use Current Time',exact:true}).click();
     assert.equal(await editor.getByLabel('Donation Date and Time',{exact:true}).inputValue(),expected);
     assert.equal(await editor.getByLabel('Donation Amount (USD)').inputValue(),'50.00');assert.equal(posts.length,0);checks+=3;
    }
    assert.equal(await editor.evaluate(node=>node.scrollWidth>node.clientWidth),false);checks++;
    await editor.getByRole('button',{name:'Cancel',exact:true}).click();checks+=3;
    await page.getByRole('button',{name:'Add Donation',exact:true}).click();
    const add=page.getByRole('dialog',{name:'Add Donation',exact:true});
    assert.equal(await add.getByLabel('Donation Date and Time',{exact:true}).inputValue(),'');
    await add.getByRole('button',{name:'Use Current Time',exact:true}).click();
    assert.equal(await add.getByLabel('Donation Date and Time',{exact:true}).inputValue(),'2026-07-01 00:00:00-05:00');
    assert.equal(await add.getByLabel('Donation Amount (USD)').inputValue(),'');assert.equal(posts.length,0);checks+=4;
    await add.getByRole('button',{name:'Cancel',exact:true}).click();
   }
   if(role==='admin'){
    const unlock=page.locator('#admin-unlock-dialog'),confirm=page.locator('#donation-delete');
    const authorize=async()=>{
     await unlock.waitFor();
     await page.waitForFunction(()=>{const button=document.querySelector('#admin-unlock-dialog [data-unlock-submit]');return button&&!button.disabled&&!button.hasAttribute('aria-busy');});
     await unlock.locator('[name="admin_password"]').fill('fictional-password');await unlock.locator('[name="admin_code"]').fill('123456');
     await unlock.locator('[data-unlock-submit]').click();await unlock.waitFor({state:'hidden'});
    };
    await remove.first().click();await unlock.waitFor();assert.equal(await confirm.isVisible(),false);await unlock.locator('[data-unlock-cancel]').click();assert.equal(await confirm.isVisible(),false);checks+=2;
    await remove.first().click();await authorize();await confirm.waitFor();
    assert.match(await confirm.locator('[data-donation-delete-description]').textContent(),/50.00/);checks++;
    unlocked=false;await confirm.getByRole('button',{name:'Delete Donation',exact:true}).click();await unlock.waitFor();
    assert.equal(posts.length,0);await unlock.locator('[data-unlock-cancel]').click();assert.equal(posts.length,0);checks+=2;
    await confirm.getByRole('button',{name:'Delete Donation',exact:true}).click();await authorize();await page.getByText('Fictional donation deleted').waitFor();
    assert.equal(posts.length,1);assert.equal(posts[0].action,'delete_donation');assert.equal(posts[0].donation_id,'2');assert.equal(posts[0].csrf_token,'rotated-token');checks+=4;
   }
   if(role==='admin'){
    const schedules=page.locator('#giving-recurring');
    const givingUrl='http://giving.test/audience.php?view=contact&id=7&tab=giving';
    await page.goto(givingUrl+'&fixture_schedules=25&schedule_size=10&schedule_page=2');
    assert.equal(await schedules.locator('tbody tr').count(),25);
    assert.equal(await schedules.locator('.mm-pagination, hr').count(),0);
    assert.equal(await schedules.locator('tbody tr:last-child td').first().evaluate(node=>getComputedStyle(node).borderBottomWidth),'0px');
    await page.goto(givingUrl+'&fixture_schedules=26&schedule_size=25&schedule_page=2');
    assert.equal(await schedules.locator('tbody tr').count(),1);
    assert.equal(await schedules.locator('.mm-pagination-range').textContent(),'26–26 of 26');
    assert.equal(await history.locator('.mm-pagination').count(),0);checks+=6;
   }
   if(role==='admin'&&width===1440){
    for(const [zone,expected] of [['UTC','2026-07-01 05:00:00+00:00'],['Asia/Kathmandu','2026-07-01 10:45:00+05:45']]){
     profileTimezone=zone;await page.goto('http://giving.test/audience.php?view=contact&id=7&tab=giving');
     await page.getByRole('button',{name:'Add Donation',exact:true}).click();
     const add=page.getByRole('dialog',{name:'Add Donation',exact:true});await add.getByRole('button',{name:'Use Current Time',exact:true}).click();
     assert.equal(await add.getByLabel('Donation Date and Time',{exact:true}).inputValue(),expected);checks++;
     await add.getByRole('button',{name:'Cancel',exact:true}).click();
    }
    await page.goto('http://giving.test/audience.php?fixture_role=admin');
    await page.evaluate(()=>{const columns=['email','first_name','last_name','tags','email_status','source','created_at','updated_at'];localStorage.setItem('audience-columns:'+document.body.dataset.audienceKey,JSON.stringify({order:columns,visible:columns}));});
    await page.reload();const givingColumn=page.locator('th[data-column="all_time_giving"]');
    assert.equal(await givingColumn.isVisible(),true);checks++;
    await page.getByRole('button',{name:'Columns',exact:true}).click();await page.locator('[data-column-toggle="all_time_giving"]').uncheck();await page.getByRole('button',{name:'Apply',exact:true}).click();await page.reload();
    assert.equal(await givingColumn.isVisible(),false);checks++;
    await page.getByRole('button',{name:'Columns',exact:true}).click();await page.locator('[data-column-toggle="all_time_giving"]').check();await page.getByRole('button',{name:'Apply',exact:true}).click();
    await givingColumn.getByRole('link').click();assert.equal(await givingColumn.getAttribute('aria-sort'),'ascending');
    await givingColumn.getByRole('link').click();assert.equal(await givingColumn.getAttribute('aria-sort'),'descending');checks+=2;
   }
   assert.deepEqual(errors,[]);checks++;await page.close();
  }
  console.log('Giving history and columns: '+checks+' browser checks passed (icons, locked/expired deletion, totals, date sorting, current timestamps and profile timezones, pane borders, column preferences, themes and mobile).');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
