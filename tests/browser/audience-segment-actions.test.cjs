'use strict';
const {expandRowActions, assertActionGeometry}=require('./helpers/responsive-workspace.cjs');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{execFileSync}=require('node:child_process');
const {chromium}=require(process.env.DNR_PLAYWRIGHT_MODULE||'playwright');const root=path.resolve(__dirname,'../..');
(async()=>{const browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_EXECUTABLE});let checks=0;try{
 for(const dark of [false,true])for(const width of [320,390,768,1600])for(const role of ['admin','editor','reviewer']){
  const page=await browser.newPage({viewport:{width,height:1000}});page.setDefaultTimeout(5000);const posts=[],errors=[];let unlocked=false;page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(dark=>localStorage.setItem('theme',dark?'dark':'light'),dark);
  await page.route('http://segments.test/**',route=>{const request=route.request(),url=new URL(request.url());
   if(['/admin_elevation.php','/admin_unlock_status.php'].includes(url.pathname)){if(request.method()==='POST')unlocked=true;return route.fulfill({contentType:'application/json',body:JSON.stringify({unlocked,csrf_token:unlocked?'rotated-token':'fixture-token',server_now:Date.now()/1000,expires_at:unlocked?Date.now()/1000+300:null})});}
   if(url.pathname==='/audience.php'){if(request.method()==='POST'){posts.push(Object.fromEntries(new URLSearchParams(request.postData())));return route.fulfill({contentType:'text/html',body:'<!doctype html><p>Fixture deletion submitted</p>'});}return route.fulfill({contentType:'text/html',body:execFileSync('php',['tests/browser/audience-segment-actions-fixture.php',role,'active','locked',url.searchParams.get('segment_size')==='10'?'12':'2',url.searchParams.toString()],{cwd:root,encoding:'utf8'})});}
   const file=path.join(root,'src',url.pathname);return fs.existsSync(file)?route.fulfill({body:fs.readFileSync(file),contentType:file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':'image/svg+xml'}):route.fulfill({status:404,body:''});
  });
  const segmentsUrl='http://segments.test/audience.php?view=segments';
  if(!dark&&width===1600&&role==='admin'){
   await page.goto(segmentsUrl);
   const modified=page.locator('th.segment-modified'),dates=page.locator('td.segment-modified time');
   for(const [direction,newestFirst] of [['descending',true],['ascending',false]]){
    await modified.getByRole('link').click();
    assert.equal(await modified.getAttribute('aria-sort'),direction);
    assert.equal(await dates.first().getAttribute('datetime'),newestFirst?'2026-10-24T12:00:00Z':'2026-10-23T12:00:00Z');
   }
   const connections=page.locator('th.segment-count'),counts=page.locator('td.segment-count');
   await connections.getByRole('link').click();
   assert.equal(await connections.getAttribute('aria-sort'),'ascending');
   assert.deepEqual(await counts.allTextContents(),['24','128']);
   await connections.getByRole('link').click();
   assert.equal(await connections.getAttribute('aria-sort'),'descending');
   assert.deepEqual(await counts.allTextContents(),['128','24']);
   const archived=page.locator('th.segment-archived'),archivedCounts=page.locator('td.segment-archived');
   for(const [direction,expected] of [['ascending',['3','17']],['descending',['17','3']]]){
    await archived.getByRole('link').click();
    assert.equal(await archived.getAttribute('aria-sort'),direction);
    assert.deepEqual(await archivedCounts.allTextContents(),expected);
   }
   await page.goto(segmentsUrl+'&segment_size=10');
   await page.locator('#segment-sort').selectOption('connections_asc');
   await page.waitForURL('**/*segment_order=connections_asc*');
   assert.deepEqual(await counts.allTextContents(),Array(10).fill('0'));
   await page.getByRole('link',{name:'Next Page',exact:true}).click();
   assert.deepEqual(await counts.allTextContents(),['24','128']);
   await page.goto(segmentsUrl+'&segment_size=10&segment_order=archived_asc');
   assert.deepEqual(await archivedCounts.allTextContents(),Array(10).fill('0'));
   await page.getByRole('link',{name:'Next Page',exact:true}).click();
   assert.deepEqual(await archivedCounts.allTextContents(),['3','17']);
  }
  const go=async(expand=true)=>{await page.goto(segmentsUrl);if(expand)await expandRowActions(page.locator('.audience-segment-actions').first());};await go(false);
  assert.match(await page.locator('th.segment-count').textContent(),/^Active\s/);
  assert.match(await page.locator('th.segment-archived').textContent(),/^Archived\s/);
  assert.match(await page.locator('th.segment-modified').textContent(),/^Last Modified\s/);
  assert.equal(await page.locator('.segment-created').count(),0);
  assert.equal(await page.locator('td.segment-archived').first().evaluate(n=>getComputedStyle(n).textAlign),'right');
  assert.equal(await page.locator('td.segment-archived a').first().evaluate(n=>getComputedStyle(n).color),
   await page.locator('td.segment-modified').first().evaluate(n=>getComputedStyle(n).color),
   'Archived counts use the same readable secondary color as the modification date');
  for(const column of ['segment-count','segment-archived'])assert.equal(await page.locator(`th.${column} a`).evaluate(n=>getComputedStyle(n).flexDirection),'row-reverse');
  for(const [column,archivedFlag] of [['segment-count','0'],['segment-archived','1']]){
   const countLink=page.locator(`td.${column} a`).first();
   assert.equal(await countLink.isVisible(),true);
   const destination=new URL(await countLink.getAttribute('href'),segmentsUrl);
   assert.equal(destination.searchParams.get('segment'),'7');assert.equal(destination.searchParams.get('archived'),archivedFlag);
  }
  const deletion=page.locator('.audience-segment-actions [data-segment-delete-form]');assert.equal(await deletion.count(),role==='admin'?2:0);assert.equal(await page.locator('[data-definition-item]').count(),role==='admin'?2:0);
  const rowActions=page.locator('.audience-segment-actions').first(),icons=rowActions.locator('.action-icon-button');
  assert.equal(await page.locator('.audience-segment-table tbody tr').count(),2);assert.equal(await icons.count(),role==='admin'?7:role==='editor'?6:1);const mobile=width<861;await expandRowActions(rowActions,true);assert.equal(await icons.filter({visible:true}).count(),await icons.count());await assertActionGeometry(page,icons,mobile);assert.match(await page.locator('.audience-segment-table tbody .segment-count').first().textContent(),/128/);
  assert.match(await page.locator('.audience-segment-table tbody .segment-name a').first().getAttribute('href'),/segment=7/);
  let previous=null;for(const icon of await icons.all()){assert.ok(await icon.getAttribute('aria-label'));assert.ok(await icon.getAttribute('data-tooltip'));const box=await icon.boundingBox();if(previous){if(!mobile)assert.equal(box.y,previous.y,'Desktop action icons share one row');if(box.y===previous.y)assert.ok(box.x-previous.x-previous.width>=(mobile?7.9:15.9),'Action icons preserve the mobile/desktop spacing');}assert(box.x>=0&&box.x+box.width<=width,'Action icons remain reachable on small screens');previous=box;}
  if(role==='admin'){assert.equal(await icons.last().getAttribute('data-admin-unlock-required'),'','Delete is the final action');assert.equal(await icons.last().getAttribute('data-tooltip'),'Delete');}
  if(role==='admin'){const selection=page.locator('#definition-selection');assert.equal(await selection.getByText('Select All on This Page',{exact:true}).isVisible(),true);await selection.locator('[data-definition-all]').check();assert.equal(await page.locator('[data-definition-item]:checked').count(),2);assert.equal(await selection.locator('[data-definition-count]').textContent(),'2 Selected');await selection.getByRole('button',{name:'Clear Selection',exact:true}).click();assert.equal(await page.locator('[data-definition-item]:checked').count(),0);assert.equal(await selection.locator('[data-definition-all]').isVisible(),true);}
  assert.equal(await page.evaluate(()=>document.scrollingElement.scrollWidth>innerWidth),false);
  if(width===1600){
   const lastIcon=await icons.last().boundingBox();
   const cellEdge=await rowActions.evaluate(n=>{const cell=n.closest('td');return cell.getBoundingClientRect().right-parseFloat(getComputedStyle(cell).paddingRight);});
   assert.ok(Math.abs(lastIcon.x+lastIcon.width-cellEdge)<2,`${role} action icons align with the right edge of their column`);
   if(role==='admin'&&process.env.DNR_SEGMENT_SCREENSHOTS){fs.mkdirSync(process.env.DNR_SEGMENT_SCREENSHOTS,{recursive:true});await page.screenshot({path:path.join(process.env.DNR_SEGMENT_SCREENSHOTS,`segments-${dark?'dark':'light'}.png`),fullPage:true});}
  }
  if(role!=='reviewer'){
   await icons.first().focus();await page.keyboard.press('Tab');const renameButton=rowActions.locator('[data-segment-rename]');assert.equal(await renameButton.evaluate(n=>n===document.activeElement),true);await page.locator('#'+await renameButton.getAttribute('aria-describedby')).waitFor({state:'visible'});
   await renameButton.click();const rename=page.locator('#rename-segment');await rename.waitFor({state:'visible'});assert.equal(await rename.locator('[name=id]').inputValue(),'7');assert.equal(await rename.locator('[name=version]').inputValue(),'3');await rename.getByRole('button',{name:'Cancel',exact:true}).click();
   for(const [selector,expectedId,expectedName]of [['[data-segment-edit]','7','Newsletter subscribers'],['[data-segment-copy]','0','Newsletter subscribers (copy)']]){await rowActions.locator(selector).click();const builder=page.locator('#segment-builder');await builder.waitFor({state:'visible'});assert.equal(await builder.locator('[name=id]').inputValue(),expectedId);assert.equal(await builder.locator('[name=name]').inputValue(),expectedName);await builder.getByRole('button',{name:'Cancel',exact:true}).click();}
   for(const type of ['regular','plain-text'])assert.match(await rowActions.locator(`a[href*="email_type=${type}"]`).getAttribute('href'),new RegExp(`target=segment%3A7&email_type=${type}`));
   await icons.first().hover();await page.waitForTimeout(180);assert.equal(await icons.first().evaluate(n=>getComputedStyle(n).backgroundColor),dark?'rgb(19, 78, 74)':'rgb(204, 251, 241)');
   await rowActions.locator('[data-tooltip="Export as ZIP"]').click();await page.getByText('Fixture deletion submitted').waitFor();assert.equal(posts.at(-1).action,'queue_export');assert.equal(JSON.parse(posts.at(-1).rules).rules[0].value,'subscribed');posts.length=0;await go();
  }
  if(role==='admin'){
   const unlock=page.locator('#admin-unlock-dialog'),confirm=page.getByRole('dialog',{name:'Confirm Action'}),remove=deletion.first().locator('button');
   const removeTag=()=>remove.click();
   await removeTag();await unlock.waitFor({state:'visible'});assert.equal(await confirm.isVisible(),false);await unlock.locator('[data-unlock-cancel]').click();assert.equal(posts.length,0);
   // The initial access check sets focus; finish it before entering credentials.
   const enter=async()=>{await unlock.waitFor({state:'visible'});await page.waitForFunction(()=>{const submit=document.querySelector('#admin-unlock-dialog [data-unlock-submit]');return submit&&!submit.disabled&&!submit.hasAttribute('aria-busy');});await unlock.locator('[name=admin_password]').fill('fixture-password');await unlock.locator('[name=admin_code]').fill('123456');await unlock.locator('[data-unlock-submit]').click();};
   await removeTag();await enter();await confirm.waitFor({state:'visible'});assert.match(await confirm.textContent(),/connections will be kept/i);await confirm.getByRole('button',{name:'Cancel',exact:true}).click();assert.equal(posts.length,0);
   await removeTag();await confirm.waitFor({state:'visible'});unlocked=false;await confirm.getByRole('button',{name:'Continue',exact:true}).click();await unlock.waitFor({state:'visible'});assert.equal(posts.length,0,'Expiry is checked again at final submission');await unlock.locator('[data-unlock-cancel]').click();
   await removeTag();await enter();await confirm.waitFor({state:'visible'});await confirm.getByRole('button',{name:'Continue',exact:true}).click();await page.getByText('Fixture deletion submitted').waitFor();assert.equal(posts.length,1);assert.equal(posts[0].action,'delete_segment');assert.equal(posts[0].id,'7');assert.equal(posts[0].version,'3');assert.equal(posts[0].csrf_token,'rotated-token');
   await go();unlocked=false;await page.locator('[data-definition-item]').first().check();const bulk=page.locator('#definition-selection button[type=submit]');await bulk.click();await unlock.waitFor({state:'visible'});await unlock.locator('[data-unlock-cancel]').click();assert.equal(posts.length,1);
   await bulk.click();await enter();await confirm.waitFor({state:'visible'});await confirm.getByRole('button',{name:'Continue',exact:true}).click();await page.getByText('Fixture deletion submitted').waitFor();assert.equal(posts.length,2);assert.equal(posts[1].action,'delete_selected_definitions');assert.equal(posts[1].kind,'segments');assert.equal(posts[1]['selected_ids[]'],'7');assert.equal(posts[1]['versions[7]'],'3');assert.equal(posts[1].csrf_token,'rotated-token');
  }
  assert.deepEqual(errors,[]);checks++;await page.close();
 }
 console.log(`Segment actions browser: ${checks} role/theme/layout checks passed (visible icons, spacing, Delete last, tooltips, keyboard, rename, export, draft links, single/bulk deletion, unlock cancellation, expiry and CSRF rotation)`);
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
