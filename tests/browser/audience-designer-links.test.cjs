'use strict';
// Exercise the real designer with a disposable newsletter. Never follow a link or save to an account.
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const path=require('node:path');
const engines=require(process.env.DNR_PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.DNR_BROWSER_ENGINE||'chromium';
const {openDesignerTools}=require('./helpers/responsive-workspace.cjs');
const root=path.resolve(__dirname,'../..');
const html=execFileSync('php',['tests/browser/audience-designer-order-fixture.php','links'],{cwd:root,encoding:'utf8',maxBuffer:8*1024*1024});
const url='http://designer.test/audience.php?view=designer&kind=template&id=7';
const colorOf=node=>node.evaluate(el=>getComputedStyle(el).color);

async function checkEmail(browser,block){
    const output=JSON.parse(execFileSync('php',['tests/browser/audience-designer-order-fixture.php','render-links'],{cwd:root,encoding:'utf8',input:JSON.stringify(block)}));
    assert.ok(output.text.includes('https://example.org/new'));
    assert.doesNotMatch(output.text,/email-hover|data-link-hover|:hover/);
    assert.doesNotMatch(output.html,/data-link-hover/);
    const message=await browser.newPage();
    await message.route('**/*',route=>route.abort());
    for(const body of [output.preview,output.html]){
        await message.mouse.move(1,1);
        await message.setContent(body);
        const title=message.locator('strong');
        assert.equal(await colorOf(title),'rgb(255, 238, 153)');
        await title.hover();
        assert.equal(await colorOf(title),'rgb(102, 221, 255)');
        assert.equal(await colorOf(message.getByText('order here')),'rgb(0, 124, 137)');
    }
    assert.match(await message.locator('a:has(strong)').getAttribute('href'),/audience_track\.php/);
    await message.locator('style').evaluateAll(sheets=>sheets.forEach(sheet=>sheet.remove()));
    assert.equal(await colorOf(message.locator('strong')),'rgb(255, 238, 153)','inline fallback without stylesheets');
    await message.close();
}

async function selectText(rich,selector,collapsed){
    await rich.evaluate((editor,{selector,collapsed})=>{
        editor.focus();
        const node=editor.querySelector(selector).firstChild;
        const range=document.createRange();
        range.selectNodeContents(node);
        if(collapsed)range.collapse(true);
        const selection=window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        editor.dispatchEvent(new Event('mouseup'));
    },{selector,collapsed});
}

(async()=>{
    const browser=await engines[engine].launch();
    try{
        for(const width of [1920,390]){
            const touch=width===390;
            const page=await browser.newPage({viewport:{width,height:1050},hasTouch:touch});
            page.setDefaultTimeout(4500);
            const errors=[],saves=[];
            page.on('pageerror',error=>errors.push(error.message));
            await page.route('**/*',route=>{
                const request=route.request(),target=new URL(request.url());
                if(target.origin!=='http://designer.test'){errors.push('External navigation');return route.abort();}
                if(request.method()==='POST'){
                    const params=new URLSearchParams(request.postData());
                    if(params.get('action')==='design_save')saves.push(JSON.parse(params.get('design')));
                    return route.fulfill({json:{version:saves.length+1}});
                }
                if(target.pathname==='/audience.php')return route.fulfill({contentType:'text/html',body:html,
                    headers:{'Content-Security-Policy':"style-src 'self' 'nonce-fixture-nonce'; style-src-attr 'none'"}});
                if(target.pathname.startsWith('/assets/'))return route.fulfill({path:path.join(root,'src',target.pathname)});
                return route.fulfill({status:404});
            });
            await page.goto(url);
            const copy=page.locator('#email-canvas [data-email-text]').first();
            const title=copy.locator('strong');
            const destination=await copy.locator('a').first().getAttribute('href');
            assert.ok(destination.length>480 && destination.includes('&ref='));
            const dialog=page.locator('#design-link-dialog'),input=dialog.getByLabel('Link URL');
            const cancel=dialog.getByRole('button',{name:'Cancel'});
            const normal=dialog.getByRole('button',{name:'Link Color',exact:true});
            const hover=dialog.getByRole('button',{name:'Hover Color',exact:true});
            const pick=async(button,value)=>{
                await button.click();
                const studio=page.locator('.audience-color-studio[open]');
                assert.equal(await studio.locator('.color-studio-preview-text').evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(16, 32, 48)');
                if(value.startsWith('#')){
                    await studio.locator('.color-studio-hex').fill(value);
                    await studio.getByRole('button',{name:/Apply Color/}).click();
                }else await studio.getByRole('button',{name:value}).click();
            };
            const tip=page.locator('.designer-link-preview');
            if(!touch){
                await title.hover();
                assert.ok(await tip.isVisible());
                assert.equal(await tip.locator('bdi').textContent(),destination);
                await title.click();
                assert.equal(await input.inputValue(),destination);
                await cancel.click();
            }else{
                await copy.dispatchEvent('click');
                await openDesignerTools(page);
            }

            const rich=page.locator('.designer-rich-text');
            const toolbar=page.locator('.designer-rich-toolbar');
            await rich.waitFor();
            await page.evaluate(()=>document.fonts.ready);
            if(touch)assert.ok(await rich.evaluate(node=>node.clientWidth>=node.parentElement.clientWidth-1),'text fills the mobile editor when the canvas is hidden');
            if(!touch)assert.equal((await page.locator('.designer-inspector').boundingBox()).width,852);
            assert.ok(await toolbar.evaluate(node=>node.scrollWidth<=node.clientWidth));
            for(const [name,label] of [['Insert Merge Tag','Preferred Language'],['Selected Text Font','Ubuntu Light (Brand Kit)']]){
                const field=toolbar.getByLabel(name);
                assert.equal(await field.getByRole('option',{name:label,exact:true}).count(),1);
                const fit=await field.evaluate(select=>{
                    const style=getComputedStyle(select),ctx=document.createElement('canvas').getContext('2d');
                    ctx.font=style.fontSize+' '+style.fontFamily;
                    const longest=Math.max(...Array.from(select.options,o=>ctx.measureText(o.label).width));
                    return select.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight)>=longest-1;
                });
                assert.ok(fit,name+' fits its longest label');
            }
            assert.equal(await page.getByLabel('Whole Block Link URL').inputValue(),'');
            const titleInEditor=rich.locator('strong');
            if(touch)await titleInEditor.tap();
            else{
                await titleInEditor.hover();
                assert.equal(await tip.locator('bdi').textContent(),destination);
                assert.ok(await tip.isVisible());
                await titleInEditor.click();
            }
            assert.equal(await input.inputValue(),destination);
            assert.equal(await normal.innerText(),'#335577','the picker reflects nested formatting');
            assert.equal(await hover.innerText(),'#335577');
            assert.ok(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            assert.equal(saves.length,0);
            const update=dialog.getByRole('button',{name:'Update Link'});
            await input.fill('javascript:alert(1)');
            await update.click();
            assert.ok(await dialog.isVisible());
            assert.equal(await copy.locator('a').first().getAttribute('href'),destination);
            await input.fill(destination);
            await pick(normal,'#ffee99');
            assert.equal(await hover.innerText(),'#FFEE99');
            await pick(hover,'#66ddff');
            await update.click();
            assert.equal(await rich.locator('a[data-link-hover="#66ddff"]').count(),3,'color-only edit affects the whole formatted link');
            assert.equal(await rich.locator('a').last().getAttribute('style'),null);
            if(!touch){
                for(const label of [titleInEditor,title]){
                    await page.mouse.move(1,1);
                    assert.equal(await colorOf(label),'rgb(255, 238, 153)');
                    await label.hover();
                    assert.equal(await colorOf(label),'rgb(102, 221, 255)');
                }
            }
            await selectText(rich,'strong',true);
            await rich.press('Control+k');
            assert.equal(await normal.innerText(),'#FFEE99');
            assert.equal(await hover.innerText(),'#66DDFF');
            await input.fill('example.org/new');
            await update.click();
            const links=node=>node.locator('a').evaluateAll(nodes=>nodes.map(a=>a.getAttribute('href')));
            const updated=['https://example.org/new','https://example.org/new','https://example.org/new',destination];
            assert.deepEqual(await links(rich),updated);
            assert.deepEqual(await links(copy),updated);
            assert.equal(await copy.locator('a strong').textContent(),'latest book');
            await page.locator('#design-save-only').dispatchEvent('click');
            await page.waitForFunction(()=>document.getElementById('design-status').textContent==='Saved');
            const saved=saves.at(-1).rows[0].columns[0][0];
            assert.equal(saved.url,'');
            assert.equal(saved.html.match(/href="https:\/\/example.org\/new"/g).length,3);
            assert.doesNotMatch(saved.html,/designer-link-preview|Click to edit/);
            if(!touch)await checkEmail(browser,saved);

            await selectText(rich,'strong',true);
            await toolbar.getByRole('button',{name:'Edit Link'}).click();
            assert.equal(await input.inputValue(),updated[0]);
            await pick(normal,'#123456');
            await cancel.click();
            await rich.press('Control+k');
            assert.equal(await input.inputValue(),updated[0]);
            assert.equal(await normal.innerText(),'#FFEE99','Cancel discards the staged color');
            await pick(normal,'Use Campaign Color');
            await pick(hover,'Match Link Color');
            await update.click();
            assert.equal(await rich.locator('a[data-link-hover]').count(),0);
            assert.equal(await rich.locator('a').first().evaluate(link=>link.style.color),'');
            await toolbar.getByRole('button',{name:'Undo Text Change'}).click();
            assert.equal(await rich.locator('a[data-link-hover]').count(),3);
            await selectText(rich,'strong',true);
            await rich.press('Control+k');
            await dialog.getByRole('button',{name:'Remove Link'}).click();
            assert.deepEqual(await links(rich),[destination]);
            assert.equal(await rich.locator('strong').textContent(),'latest book');
            await toolbar.getByRole('button',{name:'Undo Text Change'}).click();
            assert.deepEqual(await links(rich),updated);
            await selectText(rich,'p',false);
            await toolbar.getByRole('button',{name:'Insert Link'}).click();
            assert.equal(await input.inputValue(),'');
            assert.ok(await dialog.getByRole('button',{name:'Remove Link'}).isHidden());
            assert.equal(await normal.innerText(),'#007C89');
            assert.equal(await hover.innerText(),'#007C89');
            await pick(normal,'#aabbcc');
            await pick(hover,'#ffddbb');
            await input.fill('reader@example.org');
            await input.press('Enter');
            assert.equal(await rich.locator('a').first().getAttribute('href'),'mailto:reader@example.org');
            for(const root of [rich,copy]){
                assert.equal(await root.locator('a').first().getAttribute('data-link-hover'),'#ffddbb');
                assert.equal(await root.locator('a').first().evaluate(el=>el.style.color),'rgb(170, 187, 204)');
            }

            const canvas=page.locator('#email-canvas');
            const showCanvas=async()=>{
                if(touch && !await canvas.isVisible())await page.getByRole('button',{name:'Email',exact:true}).click();
            };
            await showCanvas();
            const cover=canvas.locator('img[alt="Book cover"]');
            if(!touch){
                await cover.hover();
                assert.equal(await tip.locator('bdi').textContent(),destination);
            }
            await cover.click();
            await dialog.getByRole('heading',{name:'Edit Image Link'}).waitFor();
            assert.ok(await normal.isHidden()&&await hover.isHidden());
            assert.equal(await input.inputValue(),destination);
            await cancel.click();
            if(touch)await openDesignerTools(page);

            const inline=rich.locator('img[alt="Book cover"]');
            const imageTools=page.getByRole('group',{name:'Image Layout'});
            if(touch)await inline.tap();
            else{
                await inline.hover();
                assert.equal(await tip.locator('bdi').textContent(),destination);
                await inline.click();
            }
            assert.ok(!await dialog.isVisible(),'selecting an inline image keeps resizing available');
            assert.equal(await imageTools.locator('bdi').textContent(),destination);
            await imageTools.getByRole('button',{name:'Edit Image Link'}).click();
            await input.fill('example.org/cover');
            await update.click();
            assert.equal(await imageTools.locator('bdi').textContent(),'https://example.org/cover');
            await imageTools.getByRole('button',{name:'Edit Image Link'}).click();
            await dialog.getByRole('button',{name:'Remove Link'}).click();
            assert.equal(await rich.locator('a').count(),0);
            assert.equal(await inline.getAttribute('align'),'left');
            await imageTools.getByRole('button',{name:'Add Image Link'}).click();
            await input.fill('example.org/new-cover');
            await dialog.getByRole('button',{name:'Insert'}).click();
            assert.equal(await rich.locator('a img').count(),1);
            assert.equal(await inline.getAttribute('width'),'96');
            assert.equal(await cover.evaluate(img=>img.closest('a').getAttribute('href')),'https://example.org/new-cover');

            await showCanvas();
            const photo=canvas.locator('[data-block-id="photo"] img[alt="Photo"]');
            if(!touch){
                await photo.hover();
                assert.equal(await tip.locator('bdi').textContent(),'https://example.org/photo');
                await photo.press('Enter');
            }else await photo.tap();
            assert.equal(await input.inputValue(),'https://example.org/photo');
            await input.fill('example.org/new-photo');
            await update.click();
            assert.equal(await photo.getAttribute('data-image-link'),'https://example.org/new-photo');
            await showCanvas();
            await canvas.locator('img[alt="Map"]').click();
            assert.equal(await input.inputValue(),'https://example.org/map');
            await dialog.getByRole('button',{name:'Remove Link'}).click();
            await page.locator('#design-save-only').dispatchEvent('click');
            await page.waitForFunction(()=>document.getElementById('design-status').textContent==='Saved');
            const rows=saves.at(-1).rows;
            assert.ok(rows[0].columns[0][1].html.includes('href="https://example.org/new-cover"'));
            assert.equal(rows[1].columns[0][0].url,'https://example.org/new-photo');
            assert.deepEqual(rows[1].columns[0][1].images.map(image=>image.url),['https://example.org/photo','']);
            assert.equal(page.url(),url);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(engine+' designer links, undo and dropdown sizing passed at '+width+'px');
        }
    }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
