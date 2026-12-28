'use strict';
// Synthetic pages only. Exercise the actual shell, profile tabs and Giving controls.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const php = (...args) => execFileSync('php',args,{cwd:root,encoding:'utf8',maxBuffer:8*1024*1024});
const fixture = (name,...args) => php('tests/browser/audience-'+name+'-fixture.php',...args);
const pages = {
    dashboard:php('-r',`require 'src/functions.php';
        $_SERVER['PHP_SELF']='/dashboard.php';
        $_SESSION=['user_id'=>11,'role'=>'editor','username'=>'Example User'];
        $request_reminder_counts=['dashboard_overdue'=>0,'dashboard_today'=>0];
        echo '<!doctype html><html>';
        renderPageHead('Dashboard',['styles'=>['assets/css/style.min.css','assets/css/modern.min.css']]);
        echo '<body>'; require 'src/templates/header.php';
        echo '<main>Dashboard</main></body></html>';`),
    contacts:fixture('mobile-workspace'),
    contact:fixture('tag-actions','admin','active','locked','2','fixture_badge=annually','','contact'),
    history:fixture('tag-actions','admin','active','locked','2','tab=giving','','contact'),
    analytics:fixture('home','giving','workspace'),
    reviewer:fixture('template-lifecycle','reviewer','saved'),
    inbox:fixture('mobile-inbox'),
    designer:fixture('designer-order'),
};

(async()=>{
    for (const name of (process.env.DNR_BROWSER_ENGINES || 'chromium,webkit').split(',')) {
        const browser = await engines[name].launch();
        try {
            const phone = {width:390,height:844};
            const page = await browser.newPage({viewport:phone,isMobile:true,hasTouch:true,reducedMotion:'reduce'});
            const errors = [];
            page.on('pageerror',error=>errors.push(error.message));
            page.setDefaultTimeout(4000);
            await page.route('**/*',route=>{
                const {pathname,searchParams} = new URL(route.request().url());
                const file = pathname.replace(/^\/a\/[^/]+\//,'/');
                if (file.startsWith('/assets/')) {
                    const asset = path.join(root,'src',file);
                    return fs.existsSync(asset) ? route.fulfill({path:asset}) : route.abort();
                }
                if (file==='/admin_unlock_status.php') return route.fulfill({json:{unlocked:false}});
                if (searchParams.has('inbox_api')) return route.fulfill({json:{items:[],settings:{}}});
                const view = file==='/dashboard.php' ? 'dashboard' : searchParams.get('tab')==='giving' ? 'history' : searchParams.get('view');
                if (pages[view]) return route.fulfill({contentType:'text/html',body:pages[view]});
                return route.fulfill({status:404,body:''});
            });
            const base = 'https://phone.test/a/alpha/';
            const visit = view=>page.goto(base+'audience.php?view='+view);
            const bar = page.locator('.phone-bar');
            const menu = bar.locator('button');
            const sheet = page.locator('.phone-sheet');
            const search = sheet.getByRole('searchbox',{name:'Find a page'});
            const open = async()=>{await menu.tap();await search.waitFor();};
            const tapLink = async(target,url)=>{
                await Promise.all([page.waitForURL(url),target.tap()]);
                await bar.waitFor();
            };
            const checkAlignment = async()=>{
                const positions = await bar.evaluate(async nav=>{
                    await document.fonts.ready;
                    await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
                    const center = el=>{
                        const box = el.getBoundingClientRect();
                        return box.y + box.height/2;
                    };
                    return Array.from(nav.children,control=>{
                        const item = control.querySelector('.phone-menu-icon') || control;
                        return [center(item.querySelector('img,svg')),center(item.querySelector('span'))];
                    });
                });
                for (const [icon,label] of positions) {
                    assert.ok(Math.abs(icon-positions[0][0])<1 && Math.abs(label-positions[0][1])<1,
                        name+' phone icons and labels align: '+JSON.stringify(positions));
                }
            };
            await page.goto(base+'dashboard.php');
            for (const theme of ['light','dark','light']) {
                if (await page.locator('html.dark-mode').count() !== Number(theme==='dark')) {
                    await page.locator('.mobile-theme-button').tap();
                }
                const header = page.locator('.mobile-brand-logo');
                const expected = await header.getAttribute('data-'+theme+'-src');
                await page.waitForFunction(src=>document.querySelector('.mobile-brand-logo').getAttribute('src')===src,expected);
                for (const mark of [bar.locator('.phone-home img'),sheet.locator('.phone-home img')]) {
                    assert.equal(await mark.getAttribute('src'),expected,'The phone mark follows the header theme');
                    await mark.evaluate(img=>img.decode());
                }
                await checkAlignment();
            }
            await page.setViewportSize({width:844,height:390});
            await checkAlignment();
            await page.setViewportSize(phone);
            assert.equal(await sheet.isVisible(),false);
            await open();
            await search.fill('giving');
            await tapLink(sheet.getByRole('link',{name:'Giving Dashboard'}),base+'audience.php?view=analytics&section=giving');
            await page.locator('.phone-adjust').tap();
            assert.ok(await page.locator('#giving-filters').isVisible());
            await page.locator('.phone-giving').getByText('Donors').tap();
            assert.ok(await page.locator('#giving-donor-list').isVisible());
            await tapLink(bar.locator('.phone-home'),base+'dashboard.php');
            await visit('contacts');
            await open();
            await search.fill('MOED dashboard');
            assert.ok(await sheet.locator('.phone-pages a[href="dashboard.php"]').isVisible());
            await tapLink(sheet.locator('.phone-home'),base+'dashboard.php');
            await visit('contacts');
            await tapLink(page.locator('.mm-mobile-person-name a').first(),/view=contact&id=/);
            assert.equal(await page.locator('.phone-person .audience-tabs a:visible').count(),6);
            await tapLink(page.locator('.phone-person a[href*="tab=giving"]'),/tab=giving/);
            assert.ok((await page.locator('.audience-person-main').boundingBox()).y<phone.height);
            await open();
            await sheet.getByText('Edit',{exact:true}).tap();
            await sheet.getByRole('button',{name:'Remove Inbox'}).tap();
            await sheet.getByRole('button',{name:'Pin Campaigns',exact:true}).tap();
            await sheet.getByText('Done',{exact:true}).tap();
            await page.keyboard.press('Escape');
            assert.ok(await menu.evaluate(node=>node===document.activeElement));
            await page.reload();
            assert.ok(await bar.getByRole('link',{name:'Campaigns'}).isVisible());
            await page.goto('https://phone.test/a/bravo/audience.php?view=contacts');
            assert.ok(await bar.getByRole('link',{name:'Inbox'}).isVisible());
            await visit('reviewer');
            await open();
            for (const tool of ['Inbox','Giving Dashboard','Import Connections','Email Delivery','Write with AI']) {
                await search.fill(tool);
                assert.equal(await sheet.getByRole('link',{name:tool,exact:true}).count(),0);
            }
            for (const view of ['contact','inbox','designer','contacts']) {
                await visit(view);
                for (const size of [{width:320,height:650},{width:844,height:390},phone]) {
                    await page.setViewportSize(size);
                    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
                    await bar.waitFor();
                    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),view+' fits '+size.width);
                    const bounds = await bar.locator('.phone-home').boundingBox();
                    assert.ok(bounds.width>=44 && bounds.height>=44 && bounds.y+bounds.height<=size.height, JSON.stringify({view,size,bounds}));
                    await checkAlignment();
                }
                await open();
                await page.setViewportSize({width:1280,height:900});
                await bar.waitFor({state:'detached'});
                assert.equal(await page.locator('.phone-sheet,.phone-person,.phone-panel').count(),0);
                assert.equal(await page.locator('body > [inert]:not(#audience-sidebar)').count(),0);
                if (view==='contact') assert.ok(await page.locator('.audience-person-main > .audience-tabs').isVisible());
                await page.setViewportSize(phone);
            }
            assert.deepEqual(errors,[]);
            console.log(name+': phone navigation, roles, shortcuts, profile tabs and desktop restoration passed.');
        } finally {await browser.close();}
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
