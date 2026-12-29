/* Verify the guide download, theme layout, and live editor regression in the disposable preview. */
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'../..'),work=process.env.DNR_MANUAL_WORK_DIR||path.join(root,'tmp/pdfs/message-monkey-manual');
const base=process.env.DNR_MANUAL_BASE_URL||'http://127.0.0.1:18146';
if(!/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(base))throw Error('Use the disposable loopback preview.');
async function verifyGivingShares(page) {
  const shares=await page.locator('.giving-share-bars').evaluateAll(groups=>groups.map(group=>({
    title:group.closest('section').querySelector('h2').textContent,
    rows:Array.from(group.children,row=>{
      const share=row.querySelector('.giving-share');
      const bar=row.querySelector('progress');
      return {text:share.textContent,amount:bar.value,max:bar.max,color:getComputedStyle(share).color};
    })
  })));
  const orange=await page.locator('.giving-plot:visible .amount-line').evaluate(line=>getComputedStyle(line).stroke);
  assert.deepEqual(shares.map(group=>group.title),['Donor History','Gift Type','Funds and Sub-Funds','Net Gift Size']);
  for(const {title,rows} of shares){
    const denominator=rows.reduce((sum,row)=>sum+row.amount,0);
    const max=title==='Net Gift Size'?Math.max(...rows.map(row=>row.amount)):denominator;
    assert.ok(denominator>0,title);
    for(const row of rows){
      assert.equal(row.max,max,title);
      assert.equal(row.text,'('+(Math.round(row.amount*1000/denominator)/10).toFixed(1)+'%)',title);
      assert.equal(row.color,orange,title);
    }
  }
}
async function verifyGivingDashboard(page) {
  await page.goto(base+'/audience.php?view=analytics&section=giving',{waitUntil:'networkidle'});
  const form=page.locator('[data-giving-filters]');
  const apply=form.getByRole('button',{name:'Apply',exact:true});
  const field=name=>form.locator('[name="'+name+'"]');
  const editDate=async (input,iso)=>{
    const display=form.locator('#'+await input.getAttribute('data-error-target'));
    const [year,month,day]=iso.split('-');
    await display.fill([month,day,year].join('/'));
    await display.blur();
    assert.equal(await input.inputValue(),iso);
  };
  const pending=async expected=>{
    assert.equal(await apply.evaluate(button=>button.classList.contains('content-filter-apply-reminder')),expected);
    assert.equal(Boolean(await apply.getAttribute('aria-description')),expected);
  };
  await pending(false);
  await verifyGivingShares(page);
  assert.deepEqual(await field('range').locator('option').allTextContents(),
    ['Today','Last 7 Days','Last 30 Days','Last 60 Days','Last 90 Days','Last 180 Days','Last 365 Days','Month to Date','Year to Date','Custom Dates']);
  assert.equal(await field('range').inputValue(),'90');
  const manual=page.locator('#giving-recurring .giving-manual-recurring');
  const frequency=manual.locator('#giving-manual-frequency');
  assert.deepEqual(await frequency.locator('option').allTextContents(),['Monthly','Quarterly','Annually']);
  assert.equal(await frequency.inputValue(),'annually');
  const include=manual.getByRole('switch',{name:'Include in Projections'});
  assert.equal(await include.getAttribute('aria-checked'),'true');
  const totalsWithManual=page.locator('#giving-projections [data-projection]');
  const combined=await totalsWithManual.allTextContents();
  const countBefore=await manual.locator('strong').innerText();
  await include.click();
  assert.deepEqual(await totalsWithManual.allTextContents(),await totalsWithManual.evaluateAll(items=>items.map(el=>el.dataset.scheduled)));
  assert.equal(await manual.locator('strong').innerText(),countBefore,'Excluding manual gifts leaves the donor list unchanged');
  await include.click();
  assert.deepEqual(await totalsWithManual.allTextContents(),combined);
  const donors=page.locator('#giving-donors');
  const count=(await donors.locator('.giving-growth-heading>span').innerText()).split(' ')[0];
  assert.ok((await donors.locator('.giving-email-card small span:last-child').innerText()).endsWith('% of all '+count+' donors'),
    'The percentage uses all donors shown in the selected period');
  const type=await page.locator('.giving-cards strong').first().evaluate(async el=>{
    const fonts=await document.fonts.load('700 16px Inter');
    const style=getComputedStyle(el);
    return [fonts.some(font=>font.status==='loaded'),style.fontFamily.split(',')[0],style.fontWeight,style.fontVariantNumeric];
  });
  assert.deepEqual(type,[true,'Inter','700','tabular-nums'],'Local variable font and aligned giving totals');
  const totals=page.locator('#giving-summary');
  const before=await totals.innerText();
  for(const name of ['range','start','end','compare']){
    const input=field(name);
    const original=await input.inputValue();
    if(name==='range'||name==='compare') {
      await input.selectOption(name==='range'?'365':'year');
    } else {
      const date=new Date(original+'T00:00:00Z');
      date.setUTCDate(date.getUTCDate()+(name==='start'?1:-1));
      await editDate(input,date.toISOString().slice(0,10));
      assert.equal(await field('range').inputValue(),'custom');
    }
    await pending(true);
    assert.deepEqual(await apply.evaluate(button=>{
      const style=getComputedStyle(button);
      return [style.getPropertyValue('--btn-kind'),style.animationName,style.outlineStyle];
    }),['pending','none','solid']);
    if(name==='range'||name==='compare') await input.selectOption(original);
    else await editDate(input,original);
    await pending(false);
  }
  await field('range').selectOption('30');
  await field('compare').selectOption('year');
  await pending(true);
  assert.equal(await totals.innerText(),before);
  await page.emulateMedia({reducedMotion:'reduce'});
  assert.deepEqual(await apply.evaluate(button=>[getComputedStyle(button).animationName,getComputedStyle(button).outlineStyle]),['none','solid']);
  await Promise.all([page.waitForNavigation(),apply.click()]);
  await pending(false);
  assert.equal(await field('range').inputValue(),'30');
  assert.equal(await field('compare').inputValue(),'year');
  await verifyGivingShares(page);
  for(const name of ['giving-donors','giving-recurring']){
    const section=page.locator('#'+name);
    const toggle=section.locator('h2 button');
    const summary=section.locator('.giving-cards');
    const list=page.locator('#'+await toggle.getAttribute('aria-controls'));
    for(const [index,expanded] of [false,true,false].entries()){
      assert.equal(await summary.isVisible(),true);
      assert.equal(await toggle.getAttribute('aria-expanded'),String(expanded));
      assert.equal(await list.isVisible(),expanded);
      if(index===2) break;
      await toggle.press('Enter');
    }
  }
  await page.emulateMedia({reducedMotion:'no-preference'});
  await page.goto(base+'/audience.php?view=analytics&section=giving&range=custom&start=2000-01-01&end=2000-01-01');
  assert.equal(await page.locator('.giving-breakdowns .giving-share').count(),0);
  assert.equal(await page.locator('.giving-breakdowns .audience-help').count(),7);
  assert.doesNotMatch(await page.locator('body').innerText(),/NaN|Fatal error|Warning:/);
}
(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_EXECUTABLE});
 try {
 const session=path.join(work,'session.json');
 const context=await browser.newContext({...(fs.existsSync(session)?{storageState:session}:{}),viewport:{width:1280,height:1000}});
 await context.route('**/*',route=>{const req=route.request(),url=new URL(req.url());const authentication=req.method()==='POST'&&['login.php','verify_2fa.php'].includes(url.pathname.split('/').pop());if(url.origin!==base||(req.method()!=='GET'&&!authentication))return route.abort();return route.continue();});
 const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto(base+'/dashboard.php',{waitUntil:'domcontentloaded'});
 if(page.url().includes('login.php')){
  const credentials=JSON.parse(fs.readFileSync(path.join(work,'credentials.json')));
  await page.locator('[name=username]').fill(credentials.username);await page.locator('[name=password]').fill(credentials.password);await page.getByRole('button',{name:'Sign In',exact:true}).click();
  if(page.url().includes('verify_2fa.php')){
   let bits='';for(const ch of credentials.totp_secret.toUpperCase().replace(/=+$/,''))bits+='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(ch).toString(2).padStart(5,'0');const key=Buffer.from(bits.match(/.{8}/g).map(b=>parseInt(b,2))),counter=Buffer.alloc(8);counter.writeBigUInt64BE(BigInt(Math.floor(Date.now()/30000)));const digest=crypto.createHmac('sha1',key).update(counter).digest();const code=((digest.readUInt32BE(digest[19]&15)&0x7fffffff)%1000000).toString().padStart(6,'0');
   await page.locator('[name=authentication_code]').fill(code);await page.getByRole('button',{name:'Verify',exact:true}).click();
  }
  assert.ok(!/login\.php|verify_2fa\.php/.test(page.url()),'Disposable preview sign-in must finish');await context.storageState({path:session});
 }
 const shots=JSON.parse(fs.readFileSync(path.join(root,'docs/message-monkey-user-guide/screenshots.json')));
 const results=[];
 for(const theme of ['light','dark'])for(const width of [1280,390]){
  await page.goto(base+'/audience.php?view=manual');await page.evaluate(t=>localStorage.setItem('theme',t),theme);
  await page.setViewportSize({width,height:1000});await page.reload({waitUntil:'networkidle'});
  for(const {id:example,capture} of shots.filter(shot=>shot.web_example)){
    const image=page.locator('.manual-screenshot img[src*="/'+example+'.png"]');
    await image.scrollIntoViewIfNeeded();
    // Scrolling starts the lazy request. Wait for it to finish before asking Chromium to decode.
    await page.waitForFunction(img=>img.complete,await image.elementHandle());
    await image.evaluate(img=>img.decode());
    // Quick Jump uses a native capture of the dialog alone in the online manual.
    const expected=example==='message-jump'
      ? await image.evaluate(img=>['width','height'].map(name=>Number(img.getAttribute(name))))
      : capture.native_pixels;
    assert.deepEqual(await image.evaluate(img=>[img.naturalWidth,img.naturalHeight]),expected,example+' native screenshot dimensions');
  }
  assert.equal(await page.locator('html').evaluate(e=>e.classList.contains('dark-mode')),theme==='dark');
  const pdf=page.getByRole('link',{name:/^View Comprehensive User Guide \(PDF, Opens in a New Tab\)$/i});
  assert.equal(await pdf.count(),1);assert.equal(await pdf.getAttribute('target'),'_blank');
  const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth);assert.equal(overflow,false);
  const dimensions=await page.locator('.manual-pdf-link').evaluate(e=>({height:e.getBoundingClientRect().height,color:getComputedStyle(e.querySelector('a')).color}));
  results.push({theme,width,overflow,link:dimensions});
 }
 await page.setViewportSize({width:1280,height:1000});await page.goto(base+'/audience.php?view=manual');
 const url=await page.locator('.manual-pdf-link a').getAttribute('href');const response=await context.request.get(base+'/'+url);
 assert.equal(response.status(),200);assert.match(response.headers()['content-type'],/application\/pdf/);
 const body=await response.body();assert.ok(body.equals(fs.readFileSync(path.join(root,'output/pdf/message-monkey-comprehensive-user-guide.pdf'))));
 await verifyGivingDashboard(page);
 await page.goto(base+'/audience.php?view=designer&kind=campaign&id=1',{waitUntil:'networkidle'});
 assert.ok(await page.locator('.designer-block').count()>0,'Email editor must render native blocks');
 assert.equal(await page.locator('.designer-email-footer').count(),1,'Footer normalization must finish');
 await page.locator('.designer-block').first().click();
 assert.ok(await page.locator('.designer-block.selected').count()>0,'A block can be selected for editing');
 assert.deepEqual(errors,[]);
 fs.writeFileSync(path.join(root,'docs/message-monkey-user-guide/ui-verification.json'),JSON.stringify({checks:results,pdf_download:'200 application/pdf; identical to output',giving_dashboard:'apply reminders, reduced motion, comparison, percentage breakdowns and collapsible summaries',email_editor:'renders blocks and footer; block selection works',browser_errors:errors},null,2)+'\n');
 console.log('PASS: manual light/dark at 1280/390px, PDF download, Giving Dashboard, email editor rendering and block selection.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
