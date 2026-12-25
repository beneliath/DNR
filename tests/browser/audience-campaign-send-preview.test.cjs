'use strict';
// Preview the real send-review template without dispatching or modifying a campaign.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require(process.env.DNR_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'../..');
(async()=>{const browser=await chromium.launch({headless:true,...(process.env.DNR_BROWSER_EXECUTABLE?{executablePath:process.env.DNR_BROWSER_EXECUTABLE}:{})});try{
 for(const mode of ['send-html','send-html-scheduled','send-text','send-html-large','delivery'])for(const width of [390,1518]){
  const html=execFileSync('php',['tests/browser/audience-campaign-checklist-fixture.php',mode],{cwd:root,encoding:'utf8',maxBuffer:8*1024*1024});
  const page=await browser.newPage({viewport:{width,height:1000}}),errors=[],posts=[];
  await page.clock.install();
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
   const request=route.request(),url=new URL(request.url());
   if(url.origin!=='http://send-preview.test')return route.abort();
   if(request.method()==='POST'){posts.push(request.postData());return route.fulfill({contentType:'text/html',body:'Send accepted'});}
   if(url.pathname==='/audience.php')return route.fulfill({contentType:'text/html',body:html});
   const file=path.join(root,'src',url.pathname);
   return fs.existsSync(file)?route.fulfill({body:fs.readFileSync(file),contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':'image/svg+xml'}):route.fulfill({status:404,body:''});
  });
  if(mode==='delivery'){
   await page.goto('http://send-preview.test/audience.php?view=campaign-delivery&id=13');
   await page.evaluate(()=>document.fonts.ready);
   const meter=page.getByRole('progressbar',{name:'Campaign Processing Progress'});
   assert.equal(await meter.getAttribute('aria-valuetext'),'50.3% complete, 3,655 of 7,270 processed');
   assert.equal(await meter.evaluate(el=>el.position),3655/7270);
   const tracks=new Set();
   for(const theme of ['light','dark']){
    await page.evaluate(dark=>document.documentElement.classList.toggle('dark-mode',dark),theme==='dark');
    const progress=page.locator('.campaign-delivery-progress');
    assert.match(await progress.innerText(),/13\.3\s+messages\/sec\s+60-second average/);
    assert(await progress.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Progress and rate fit the delivery card');
    const bar=await meter.boundingBox(),box=await progress.boundingBox();
    assert(bar.height>=18 && Math.abs(bar.width-box.width)<1,'The progress bar spans the card at full height');
    tracks.add(await meter.evaluate(el=>getComputedStyle(el).backgroundColor));
    if(process.env.DNR_REVIEW_OUTPUT){
     fs.mkdirSync(process.env.DNR_REVIEW_OUTPUT,{recursive:true});
     await page.locator('.campaign-delivery-card').screenshot({path:path.join(process.env.DNR_REVIEW_OUTPUT,`delivery-${theme}-${width}.png`)});
    }
   }
   assert.equal(tracks.size,2,'Dark and light modes have distinct tracks');
   const refresh=page.waitForRequest(request=>request.isNavigationRequest()&&request.url()===page.url(),{timeout:5000});
   await page.clock.fastForward(20000);
   assert.equal((await refresh).method(),'GET','The 20-second status refresh requests fresh delivery data');
   assert.deepEqual(posts,[]);assert.deepEqual(errors,[]);await page.close();continue;
  }
  await page.goto('http://send-preview.test/audience.php?view=campaign-send&id=13');
  const large=mode==='send-html-large';
  assert.equal(await page.locator('.campaign-send-review [data-campaign-size-warning]').count(),large?1:0);
  assert.equal(await page.locator('#campaign-send-confirm [data-campaign-size-warning]').count(),large?1:0);
  if(large)assert.match(await page.locator('.campaign-send-review').innerText(),/120\.0 KB.*102 KB/s);
  assert(await page.locator('.campaign-send-review').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Size notice fits the review pane');
  const url=page.url();
  const recipientLink=page.getByRole('link',{name:'Preview Your Recipients'}),recipientDialog=page.getByRole('dialog',{name:'Preview Your Recipients'});
  await recipientLink.click();await recipientDialog.waitFor({state:'visible'});assert.equal(page.url(),url);
  assert.equal(await recipientDialog.locator('tbody tr').count(),2);
  assert.match(await recipientDialog.innerText(),/Ada Example/);
  assert.match(await recipientDialog.innerText(),/<script> Recipient/);
  assert.equal(await recipientDialog.locator('script').count(),0);
  await recipientDialog.getByRole('button',{name:'Close',exact:true}).click();await recipientDialog.waitFor({state:'hidden'});
  assert.equal(await recipientLink.evaluate(node=>node===document.activeElement),true);
  const link=page.getByRole('link',{name:'Preview Your Email'}),dialog=page.getByRole('dialog',{name:'Email Preview',exact:true});
  await link.click();await dialog.waitFor({state:'visible'});assert.equal(page.url(),url);
  if(mode.startsWith('send-html')){
   const frame=dialog.locator('iframe');assert.equal(await frame.getAttribute('sandbox'),'');
   await frame.contentFrame().locator('body').waitFor();assert((await frame.contentFrame().locator('body').innerText()).trim().length>20,'HTML content is rendered');
  }else{
   assert.match(await dialog.locator('pre').innerText(),/Hello recipient,\n\n/);
   assert.match(await dialog.locator('pre').innerText(),/<script>literal text<\/script>/);assert.equal(await dialog.locator('script').count(),0);
  }
  assert(await dialog.evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Preview fits its dialog');
  await dialog.getByRole('button',{name:'Close',exact:true}).click();await dialog.waitFor({state:'hidden'});assert.equal(await link.evaluate(node=>node===document.activeElement),true);
  await link.focus();await page.keyboard.press('Enter');await dialog.waitFor({state:'visible'});await page.keyboard.press('Escape');await dialog.waitFor({state:'hidden'});
  assert.equal(page.url(),url);assert.deepEqual(posts,[]);
  const openConfirmation=page.locator('.campaign-send-review [data-open-dialog="campaign-send-confirm"]');
  await openConfirmation.click();
  const confirmation=page.locator('#campaign-send-confirm'),sendButton=confirmation.locator('[data-campaign-dispatch-submit]');
  await page.mouse.click(2,2);
  await confirmation.waitFor({state:'hidden'});
  assert.deepEqual(posts,[],'A backdrop click cancels the send confirmation');
  await openConfirmation.click();
  if(large)assert.equal(await confirmation.locator('[data-campaign-size-warning]').isVisible(),true,'Clipping warning stays visible before confirmation');
  // Hold the form's dispatch timer while exercising the modal. Holding the
  // navigation response instead can block the very actions that release it.
  await page.clock.pauseAt(new Date(Date.now()+1000));
  await sendButton.evaluate(button=>{button.click();button.closest('form').requestSubmit();});
  const scheduled=mode==='send-html-scheduled';
  const progress=page.getByRole('dialog',{name:scheduled?'Scheduling your campaign':'Preparing to send your campaign',exact:true});
  await progress.waitFor({state:'visible'});
  assert.equal(await confirmation.isVisible(),false);
  assert.equal(await sendButton.isDisabled(),true);
  assert.match(await progress.innerText(),scheduled?/keep this page open until your schedule is confirmed/i:/keep this page open while MessageMonkey queues your email/i);
  assert(await progress.evaluate(node=>node.matches(':modal')&&node.scrollWidth<=node.clientWidth+1),'Progress is a modal dialog that fits the viewport');
  await page.keyboard.press('Escape');
  assert.equal(await progress.isVisible(),true,'Escape keeps the pending operation visible');
  await page.mouse.click(2,2);
  assert.equal(await progress.isVisible(),true,'The status stays visible while the send request is pending');
  if(process.env.DNR_REVIEW_OUTPUT&&(scheduled||mode==='send-html')){
   const directory=process.env.DNR_REVIEW_OUTPUT;
   fs.mkdirSync(directory,{recursive:true});
   const box=await progress.boundingBox(),pad=Math.min(28,Math.floor(box.x));
   await page.screenshot({path:path.join(directory,(scheduled?'schedule':'send-now')+'-'+(width===390?'mobile':'desktop')+'.png'),
    clip:{x:Math.floor(box.x)-pad,y:Math.floor(box.y)-pad,width:Math.ceil(box.width)+2*pad,height:Math.ceil(box.height)+2*pad}});
  }
  assert.deepEqual(posts,[],'Progress appears before the send request');
  await page.clock.resume();
  await page.getByText('Send accepted').waitFor();
  assert.equal(posts.length,1,'The two submit attempts produce one send request');
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('Send previews and delivery progress passed on desktop and mobile, including light and dark delivery cards.');
}finally{await browser.close();}})().catch(error=>{console.error(error);process.exitCode=1;});
