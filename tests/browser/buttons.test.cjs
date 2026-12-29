'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium, webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');

function fixture(audience) {
    const head = execFileSync('php', ['-r', `
        require 'src/functions.php';
        renderPageHead('Buttons', ${audience ? "['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-inbox.min.css']]" : '[]'});
    `], {cwd:root, encoding:'utf8'});
    return `<!doctype html><html>${head}<body class="${audience ? 'audience-app' : 'has-app-shell'}">
        <div id="icons">
          <button type="button" aria-label="Edit" aria-pressed="true" class="action-button action-icon-button edit-button"><svg width="18" height="18"></svg></button>
          <button type="button" aria-label="Delete" class="action-icon-button delete-button"><svg width="18" height="18"></svg></button>
          <button type="button" aria-label="Close" class="mm-close-button">×</button>
          <button type="button" aria-label="Archive" class="inbox-icon-button"><svg width="18" height="18"></svg></button>
        </div>
        <div class="dialog-actions">
          <button data-button="destructive">Delete</button>
          <button data-button="tertiary">Cancel</button>
          <button data-button="primary"><svg aria-hidden="true" width="16" height="16"></svg>Save Changes</button>
        </div>
        <div><button data-button="toggle" aria-pressed="true">Selected</button>
          <button data-button="secondary" disabled>Unavailable</button></div>
        <form method="post"><input name="query" aria-label="Filter" value="initial">
          <button data-button="secondary" data-pending-reminder="fixture" data-pending-local>Apply</button>
        </form>
        <div class="designer-topbar"><details open class="designer-save-menu"><summary>Preview</summary>
          <div><button data-button="menu">Open Preview</button></div>
        </details></div>
        <div id="choices">
          <a class="sort-button" aria-current="true" href="#">Scheduled</a>
          <button class="filter-button active">Today</button>
          <button class="button-secondary is-active">Week</button>
          <button class="mm-filter-choice is-selected">Sent</button>
          <button class="button selected" aria-disabled="true">All</button>
          <button class="button" role="tab" aria-selected="true">Details</button>
          <span class="page-control page-number" aria-current="page">2</span>
          <button role="menuitemradio" aria-checked="true">Newest first</button>
          ${audience ? '<button class="inbox-unread-filter" aria-pressed="true">Unread</button>' : ''}
        </div></body></html>`;
}

function luminance(rgb) {
    return rgb.map(n=>n / 255).map(n=>n <= .04045 ? n / 12.92 : ((n + .055) / 1.055) ** 2.4)
        .reduce((sum, n, i)=>sum + n * [.2126, .7152, .0722][i], 0);
}

async function style(control) {
    return control.evaluate(el=>{
        const s = getComputedStyle(el), box = el.getBoundingClientRect();
        const canvas = document.createElement('canvas').getContext('2d');
        const rgb = color => {
            canvas.fillStyle = color;
            canvas.fillRect(0,0,1,1);
            return Array.from(canvas.getImageData(0,0,1,1).data).slice(0,3);
        };
        // Composite transparent actions over the normal workspace surface.
        rgb(s.getPropertyValue('--btn-face'));
        return {kind:s.getPropertyValue('--btn-kind'), bg:rgb(s.backgroundColor), fg:rgb(s.color),
            shadow:s.boxShadow, outline:s.outlineWidth, size:[box.width,box.height], opacity:Number(s.opacity)};
    });
}

async function contrast(control, state) {
    const {kind,bg,fg} = await style(control);
    const [low,high] = [luminance(bg),luminance(fg)].sort((a,b)=>a-b);
    assert.ok((high+.05)/(low+.05) >= 4.5, `${kind} ${state}: foreground ${fg}, background ${bg}`);
}

async function checkSelected(page) {
    const selections = await page.locator('#choices > *, [data-button="toggle"]').evaluateAll(els =>
        els.map(el => {
            const s = getComputedStyle(el);
            return {label:el.textContent, border:s.borderWidth, color:s.borderColor, shadow:s.boxShadow};
        }));
    for (const {label,border,color,shadow} of selections) {
        assert.equal(border,'1px',label);
        assert.ok(shadow.includes('inset') && shadow.includes(color),label + ' ' + shadow);
        assert.match(shadow,/\b0px 0px 0px 1px\b/,label);
    }
}

async function check(page, width, dark) {
    await page.setViewportSize({width,height:960});
    await page.goto('https://buttons.test/fixture.php');
    await page.evaluate(async dark => {
        document.documentElement.classList.toggle('dark-mode',dark);
        document.body.classList.toggle('dark-mode',dark);
        document.querySelector('form').addEventListener('submit',e=>e.preventDefault());
        await document.fonts.ready;
    }, dark);
    await contrast(page.locator('[data-button="menu"]'),'menu on editor header');
    const icons = page.locator('#icons button');
    const iconStyles = () => icons.evaluateAll(async els => {
        // Some existing icon colors transition independently during theme changes.
        await Promise.all(els.flatMap(el=>el.getAnimations()).map(animation=>animation.finished));
        return els.map(el=>{
            const {x,y,width,height} = el.getBoundingClientRect(), s=getComputedStyle(el);
            return [x,y,width,height,s.backgroundColor,s.color,s.border,s.padding,s.boxShadow,s.getPropertyValue('--btn-kind')];
        });
    });
    const sheet = page.locator('link[href*="buttons.min.css"]');
    const reference = await iconStyles();
    assert.ok(reference.every(row => !row.at(-1)));
    await sheet.evaluate(link=>link.disabled=true);
    assert.deepEqual(await iconStyles(),reference);
    await sheet.evaluate(link=>link.disabled=false);
    await page.waitForFunction(()=>!!getComputedStyle(document.querySelector('[data-button]')).getPropertyValue('--btn-kind'));
    const action = role=>page.locator('[data-button="'+role+'"]:enabled');
    const apply = action('secondary'), save = action('primary');
    await icons.last().focus();
    for (const role of ['destructive','tertiary','primary','toggle']) {
        await page.keyboard.press(page.context().browser().browserType().name() === 'webkit' ? 'Alt+Tab' : 'Tab');
        const control = action(role);
        assert.ok(await control.evaluate(el=>el.matches(':focus-visible')),role+' in keyboard order');
        assert.equal((await style(control)).outline,'3px');
    }
    await checkSelected(page);
    const toggle=action('toggle'), selected=await style(toggle);
    await toggle.evaluate(el=>el.setAttribute('aria-pressed','false'));
    assert.equal((await style(toggle)).shadow,'none');
    assert.deepEqual((await style(toggle)).size,selected.size);
    await toggle.evaluate(el=>el.setAttribute('aria-pressed','true'));
    assert.ok((await style(page.locator('button:disabled'))).opacity < 1);
    const input=page.locator('[name=query]');
    await input.focus();
    for (const role of ['primary','secondary','tertiary','destructive','toggle','pending']) {
        const control = role==='pending' ? apply : action(role);
        if (role==='pending') await input.fill('draft');
        await page.mouse.move(1,1);
        const rest=await style(control);
        assert.equal(rest.kind,role);
        assert.ok(rest.size[1] >= (width < 700 ? 44 : 40));
        await contrast(control,'rest');
        await control.hover();
        if (role==='toggle') await checkSelected(page);
        await contrast(control,'hover');
        assert.notDeepEqual((await style(control)).bg,rest.bg);
        await page.mouse.down();
        await contrast(control,'pressed');
        assert.deepEqual((await style(control)).size,rest.size);
        await page.mouse.up();
        await input.focus();
    }
    assert.equal((await style(apply)).kind,'pending','A prevented submission must stay pending');
    assert.match(await apply.getAttribute('aria-description'),/Unsaved/);
    await input.fill('initial');
    assert.equal((await style(apply)).kind,'secondary');
    await input.fill('submitted');
    const submitted=await apply.evaluate(b=>DnrFormReminders.snapshot(b.form));
    await input.fill('newer');
    await apply.evaluate((b,values)=>DnrFormReminders.reset(b.form,values),submitted);
    assert.equal((await style(apply)).kind,'pending','A successful response must preserve newer edits');
    await input.fill('submitted');
    assert.equal((await style(apply)).kind,'secondary');
    assert.equal(await page.locator('[name=_form_reminder]').count(),0);
    const original = await save.boundingBox();
    await save.evaluate(b=>{window.finishFeedback=DnrButtonFeedback.begin(b,'Saving…');});
    assert.deepEqual(await save.boundingBox(),original);
    assert.equal(await save.textContent(),'Save Changes');
    assert.equal(await save.locator('svg').count(),1);
    assert.equal(await save.getAttribute('aria-busy'),'true');
    await page.evaluate(()=>window.finishFeedback());
    assert.equal(await save.getAttribute('aria-busy'),null);
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
}

(async()=>{
    for (const engine of [chromium,webkit]) {
        const browser=await engine.launch();
        try {
            const page=await browser.newPage({reducedMotion:'reduce'});
            page.setDefaultTimeout(5000);
            let markup;
            await page.route('**/*', route=>{
                const url=new URL(route.request().url());
                if (url.pathname==='/fixture.php') return route.fulfill({contentType:'text/html',body:markup});
                const file=path.join(root,'src',url.pathname);
                if (file.startsWith(path.join(root,'src/assets/'))) return route.fulfill({path:file});
                return route.abort();
            });
            for (const audience of [false,true]) {
                markup=fixture(audience);
                for (const width of [1440,390]) for (const dark of [false,true]) await check(page,width,dark);
            }
            console.log(engine.name()+' button states, contrast, keyboard, busy and pending behavior, layout and icon isolation passed.');
        } finally {await browser.close();}
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
