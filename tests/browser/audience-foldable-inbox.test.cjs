'use strict';
// Safari's published Duo CSS viewports, including expanded/collapsed browser UI.
// https://webkit.org/blog/18486/webkit-features-for-safari-27-1/
// Real Inbox templates with synthetic records; no database or outgoing mail.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {webkit} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const checkListReload = require('./helpers/list-reload.cjs');
const root = path.resolve(__dirname, '../..');
const render = (state, folder = '') => execFileSync('php', ['tests/browser/audience-mobile-inbox-fixture.php', state, folder], {cwd:root, encoding:'utf8'});
const views = {list:render(''), thread:render('send-ready'), linked:render('linked-notes')};
const poses = [[382,580,618], [594,368,406], [669,867,902], [951,585,620], [385,571,609]];
const settle = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

async function checkReplyAction(page) {
    const reply = page.getByRole('link', {name:'Reply', exact:true});
    const forward = page.getByRole('button', {name:'Forward Email', exact:true});
    const addNote = page.getByRole('button', {name:'Add an Internal Note', exact:true});
    assert.ok(await addNote.evaluate(el => el.previousElementSibling.querySelector('.inbox-mark-unread')
        && el.nextElementSibling.matches('.inbox-jump-reply')), 'Add an Internal Note sits between Mark as Unread and Reply');
    const appearance = action => action.evaluate(el => {
        const style = getComputedStyle(el);
        const icon = el.querySelector('svg[aria-hidden="true"]').getBoundingClientRect();
        return [style.fontFamily, style.fontSize, style.fontWeight, style.lineHeight, el.offsetHeight, icon.width, icon.height];
    });
    assert.deepEqual(await appearance(reply), await appearance(forward), 'Reply matches the toolbar typography, height and icon size');
    assert.deepEqual(await appearance(addNote), await appearance(reply), 'The note shortcut matches the other actions');
    assert.notEqual(await reply.locator('svg path').getAttribute('d'), await forward.locator('svg path').getAttribute('d'), 'Reply and Forward have distinct icons');
}

async function fits(page, selector) {
    const box = await page.locator(selector).boundingBox();
    const viewport = page.viewportSize();
    assert.ok(box && box.x >= 0 && box.y >= 0 && box.x + box.width <= viewport.width + 1
        && box.y + box.height <= viewport.height + 1, `${selector} fits ${JSON.stringify(viewport)}`);
}

(async () => {
    const browser = await webkit.launch({headless:true});
    let checks = 0;
    try {
        for (const theme of ['light','dark']) {
            const context = await browser.newContext({viewport:{width:382,height:580}, isMobile:true, hasTouch:true, reducedMotion:'reduce'});
            await context.addInitScript(theme => localStorage.setItem('theme', theme), theme);
            await context.route('https://foldable.test/**', route => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/assets/')) {
                    const file = path.join(root, 'src', url.pathname);
                    return fs.existsSync(file) ? route.fulfill({path:file}) : route.fulfill({status:404,body:''});
                }
                if (url.pathname === '/admin_unlock_status.php') return route.fulfill({json:{unlocked:false}});
                if (url.searchParams.has('inbox_api')) return route.fulfill({json:{items:[],settings:{}}});
                const view = url.searchParams.has('linked') ? 'linked' : url.searchParams.has('thread') ? 'thread' : 'list';
                return route.fulfill({contentType:'text/html',body:views[view]});
            });
            const page = await context.newPage();
            page.setDefaultTimeout(5000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.goto('https://foldable.test/audience.php?view=inbox&thread=1');
            const quote = page.locator('#message-1 .inbox-team-quote');
            const pill = quote.locator('summary');
            const quotedBody = quote.locator('.inbox-message-text');
            assert.ok(await page.locator('#message-1 > .inbox-message-text').getByText('Thank you for the update.', {exact:false}).isVisible());
            assert.equal(await pill.innerText(), '...');
            assert.equal(await quotedBody.isVisible(), false);
            await pill.tap();
            assert.ok(await quotedBody.isVisible());
            assert.match(await quotedBody.innerText(), /^On Dec 19,[\s\S]+Sample quoted reply and signature\.$/);
            await pill.focus();
            await page.keyboard.press('Enter');
            assert.equal(await quotedBody.isVisible(), false);
            const editNote = page.getByRole('button',{name:'Edit Note',exact:true});
            const noteDialog = page.getByRole('dialog',{name:'Edit Internal Note'});
            await editNote.tap();
            await fits(page, '#inbox-note-editor');
            const noteEditor = noteDialog.locator('.inbox-editor');
            assert.ok(await noteEditor.evaluate(el => el === document.activeElement));
            assert.equal(await noteEditor.innerText(), await page.locator('#message-2 .inbox-message-html').innerText());
            await noteEditor.fill('');
            await noteDialog.getByRole('button',{name:'Save Changes'}).tap();
            assert.ok(await noteDialog.getByRole('alert').isVisible());
            await noteDialog.getByRole('button',{name:'Cancel'}).tap();
            await editNote.tap();
            assert.match(await noteEditor.innerText(), /Please confirm/, 'Cancelling leaves the original note intact');
            await noteDialog.getByRole('button',{name:'Cancel'}).tap();
            await page.getByRole('button',{name:'Delete Note'}).tap();
            const actionDialog = page.locator('#inbox-action-dialog');
            const proceed = actionDialog.getByRole('button',{name:'Continue'});
            const cancelAction = actionDialog.getByRole('button',{name:'Cancel'});
            const redSaturation = () => proceed.evaluate(button => {
                const [r,g,b] = getComputedStyle(button).backgroundColor.match(/\d+/g).map(Number);
                return r ? (r - Math.max(g,b)) / r : 0;
            });
            await page.mouse.move(0,0);
            const normalRed = await redSaturation();
            assert.ok(normalRed > 0.4, `${theme} Delete Note has a red Continue button`);
            await proceed.hover();
            await settle(page);
            assert.ok(await redSaturation() > normalRed, `${theme} Continue becomes more red on hover`);
            await cancelAction.tap();
            assert.ok(await editNote.isVisible());
            await page.locator('[data-inbox-send]').tap();
            assert.equal(await actionDialog.locator('h2').innerText(), 'Send Message');
            const colors = () => proceed.evaluate(button => {
                const style = getComputedStyle(button);
                return [style.backgroundColor, style.color];
            });
            await page.mouse.move(0,0);
            const [resting] = await colors();
            await proceed.hover();
            await settle(page);
            const highlight = await colors();
            assert.notEqual(highlight[0], resting, `${theme} Send Message highlights Continue`);
            assert.equal(highlight[1], 'rgb(255, 255, 255)', `${theme} Continue maintains readable primary text`);
            await page.mouse.move(0,0);
            // WebKit can skip buttons on Tab. Focus Continue with a non-activating key.
            await proceed.press('ArrowRight');
            await settle(page);
            assert.deepEqual(await colors(), highlight, `${theme} keyboard focus matches hover`);
            await cancelAction.tap();
            await page.locator('#inbox-reply button[data-format="createLink"]').tap();
            assert.ok(await redSaturation() < 0.2, 'Add a Link reuses the dialog without the delete color');
            await proceed.hover();
            assert.deepEqual(await colors(), highlight, 'Link and send confirmations use the shared primary state');
            await cancelAction.tap();
            const editor = page.locator('.inbox-editor').first();
            await page.locator('.inbox-reply-composer > summary').tap();
            await checkReplyAction(page);
            const hideNote = page.getByRole('switch',{name:'Hide Internal Note',exact:true});
            const hideEmail = page.getByRole('switch',{name:'Hide Email',exact:true});
            assert.equal(await hideNote.locator('.inbox-history-badge').innerText(),'1');
            assert.equal(await hideEmail.locator('.inbox-history-badge').innerText(),'1');
            await hideNote.tap();
            assert.ok(await page.locator('#message-2').isHidden());
            assert.ok(await page.locator('#message-1').isVisible());
            await page.getByRole('button',{name:'Add an Internal Note',exact:true}).tap();
            const comment = page.locator('.inbox-comment-form .inbox-editor');
            assert.equal(await hideNote.getAttribute('aria-checked'),'false');
            assert.ok(await comment.evaluate(el => el === document.activeElement));
            await fits(page, '.inbox-comment-form .inbox-editor');
            await hideEmail.tap();
            assert.ok(await page.locator('#message-1').isHidden());
            await page.getByRole('link',{name:'Reply',exact:true}).tap();
            assert.equal(await hideEmail.getAttribute('aria-checked'),'false');
            assert.ok(await editor.evaluate(el => el === document.activeElement),'Reply opens and focuses the collapsed editor');
            await fits(page,'.inbox-inline-compose .inbox-editor');
            await editor.fill('Keep this unsent reply while folding and rotating.');
            for (const [width,small,large] of poses) {
                for (const height of [small,large]) {
                    await page.setViewportSize({width,height});
                    await settle(page);
                    assert.equal(await page.locator('.inbox-list').isVisible(), false, 'conversation uses the single pane');
                    assert.equal(await page.getByRole('link',{name:'Back to messages'}).isVisible(), true, 'single-pane conversation retains its return path');
                    assert.equal(await editor.innerText(), 'Keep this unsent reply while folding and rotating.', 'resizing preserves the unsent reply');
                    assert.ok(await page.evaluate(() => document.scrollingElement.scrollWidth <= innerWidth + 1), 'no horizontal page overflow');
                    await page.locator('[data-mm-menu-open]').tap();
                    await fits(page, '#mm-mobile-menu');
                    await page.locator('[data-mm-menu-close]').tap();
                    assert.equal(await page.locator('[data-mm-menu-open]').evaluate(node => node === document.activeElement), true, 'menu returns focus to its opener');
                    checks++;
                }
            }
            // A dialog must remain reachable when the already-open screen folds.
            await page.setViewportSize({width:951,height:585});
            for (const action of ['Forward Email','Assign Reply Task']) {
                await page.getByRole('button',{name:action,exact:true}).tap();
                const dialog = page.getByRole('dialog',{name:action});
                for (const [width,height] of [[951,620],[669,867],[385,571],[594,368],[951,585]]) {
                    await page.setViewportSize({width,height});
                    await settle(page);
                    await fits(page, 'dialog[open]');
                    if (action === 'Assign Reply Task') {
                        const due = await dialog.getByRole('textbox',{name:/Due Date/}).boundingBox();
                        const urgency = await dialog.getByRole('combobox',{name:'Urgency'}).boundingBox();
                        assert.equal(due.height,urgency.height,'Date and urgency controls match in height');
                        if (width >= 594) assert.equal(due.y,urgency.y,'Side-by-side controls line up');
                    }
                }
                await dialog.getByRole('button',{name:'Cancel',exact:true}).tap();
            }
            await page.waitForLoadState('networkidle');
            assert.deepEqual(errors, []);
            // WebKit reports the old document's cancelled status request as an
            // access error on unload. Check render/interaction errors before leaving.
            page.removeAllListeners('pageerror');
            await page.getByRole('link',{name:'Back to messages'}).tap();
            await page.waitForURL(url => !url.searchParams.has('thread'));
            await page.locator('.inbox-list').waitFor({state:'visible'});
            assert.equal(await page.locator('.inbox-list').isVisible(), true, 'return link actually opens the message list');
            assert.equal(new URL(page.url()).searchParams.has('thread'), false);
            await page.goto('https://foldable.test/audience.php?view=inbox&thread=1&linked=1');
            const hideNotes = page.getByRole('switch',{name:'Hide Internal Notes',exact:true});
            const hideEmails = page.getByRole('switch',{name:'Hide Emails',exact:true});
            assert.equal(await hideNotes.locator('.inbox-history-badge').innerText(),'6');
            assert.equal(await hideEmails.locator('.inbox-history-badge').innerText(),'3');
            await hideNotes.click();
            assert.equal(await page.locator('.inbox-messages article:visible').count(),3);
            assert.equal(await page.locator('.inbox-message-comment:visible').count(),0);
            const markedQuote = page.locator('#message-8 .inbox-team-quote');
            const markedBody = markedQuote.locator('.inbox-message-text');
            assert.deepEqual(await page.locator('#message-8 > .inbox-message-text').allInnerTexts(), ['Thank you!', 'One more question']);
            assert.ok(await markedBody.isHidden());
            await markedQuote.locator('summary').tap();
            assert.match(await markedBody.innerText(), /^> On Dec 18,[\s\S]+> Sample team message$/);
            await markedQuote.locator('summary').tap();
            assert.ok(await markedBody.isHidden());
            await hideEmails.click();
            assert.equal(await hideNotes.getAttribute('aria-checked'),'false');
            assert.equal(await page.locator('.inbox-messages article:visible').count(),6);
            assert.equal(await page.locator('.inbox-message-outbound:visible,.inbox-message-inbound:visible').count(),0);
            assert.equal(await page.locator('[data-inbox-history-count]').innerText(),'6 internal notes');
            await page.locator('#message-7 .inbox-message-html').hover();
            const lastNote = await page.locator('#message-2').boundingBox();
            const connector = await page.locator('.inbox-note-connector:visible').first().boundingBox();
            assert.ok(Math.abs(connector.y + connector.height - lastNote.y - 33) < 2, 'The connector skips hidden emails');
            await hideEmails.click();
            assert.equal(await page.locator('.inbox-messages article:visible').count(),9);
            for (const width of [382, 1440]) {
                await page.setViewportSize({width,height:820});
                await settle(page);
                const lines = await page.locator('.inbox-note-connector').evaluateAll(nodes => nodes.map(node => {
                    const style = getComputedStyle(node), box = node.getBoundingClientRect();
                    const cards = node.parentNode.querySelectorAll('article');
                    const reply = cards[style.gridRowStart - 1], parent = cards[style.gridRowEnd - 1];
                    return {color:style.color, x:box.left, inside:box.left >= node.closest('.inbox-main').getBoundingClientRect().left,
                        target:reply.querySelector('.inbox-note-parent a').hash === '#' + parent.id,
                        reaches:box.bottom > parent.getBoundingClientRect().top, branch:node.classList.contains('is-branch')};
                }));
                assert.equal(lines.length,4);
                assert.ok(lines.every(line => line.inside && line.target && line.reaches !== line.branch));
                const [first, other, nested, sibling] = lines;
                assert.notEqual(first.color,other.color);
                assert.equal(nested.color,first.color);
                assert.equal(sibling.color,first.color);
                assert.ok(sibling.branch && sibling.x === first.x);
                assert.ok(first.x < other.x && other.x < nested.x);
                if (width === 1440) assert.deepEqual([other.x-first.x,nested.x-other.x],[16,16]);
            }
            const highlightedNotes = () => page.locator('.inbox-message-comment.is-thread-highlighted')
                .evaluateAll(notes => notes.map(note => note.id));
            const visibleLines = () => page.locator('.inbox-note-connector:visible')
                .evaluateAll(lines => lines.map(line => getComputedStyle(line).gridRowStart));
            const collapsed = () => page.locator('.inbox-message.is-thread-collapsed')
                .evaluateAll(cards => cards.map(card => card.id));
            assert.deepEqual(await visibleLines(), [], 'The margin is clear until a note is hovered');
            await page.locator('#message-8 details').evaluate(quote => quote.open = true);
            await page.locator('#message-7 .inbox-message-html').hover();
            assert.deepEqual(await highlightedNotes(), ['message-5','message-4','message-2'], 'Hover includes the parent, sibling and nested reply');
            assert.deepEqual(await visibleLines(), ['1','3','4'], 'Only lines and branches of the hovered thread appear');
            assert.deepEqual(await collapsed(), ['message-6','message-3','message-9','message-8'], 'Only unrelated notes and mail inside the thread span collapse');
            assert.ok(await page.locator('.is-thread-collapsed').evaluateAll(cards => cards.every(card =>
                card.offsetHeight < 50 && card.querySelector('header').offsetHeight > 0 &&
                [...card.children].slice(1).every(child => !child.offsetHeight))), 'Collapsed cards show just a single header line');
            await page.locator('#message-6 header').hover();
            assert.deepEqual(await highlightedNotes(), ['message-3'], 'Moving to another thread clears the previous one');
            assert.deepEqual(await visibleLines(), ['2']);
            assert.deepEqual(await collapsed(), ['message-5','message-4']);
            await page.mouse.move(0,0);
            assert.deepEqual(await highlightedNotes(), []);
            assert.deepEqual(await visibleLines(), []);
            assert.deepEqual(await collapsed(), []);
            assert.ok(await page.locator('#message-8 details .inbox-message-text').isVisible(), 'Expanded quotes stay open');
            const parent = page.locator('#message-2');
            await parent.evaluate(card => card.scrollIntoView({block:'center',behavior:'instant'}));
            const before = await parent.boundingBox();
            await parent.hover();
            await settle(page);
            assert.equal((await collapsed()).length, 4);
            assert.ok(Math.abs((await parent.boundingBox()).y - before.y) < 2, 'Collapsing cards above the parent keeps it under the pointer');
            await page.mouse.move(0,0);
            assert.ok(Math.abs((await parent.boundingBox()).y - before.y) < 2, 'Restoring the conversation preserves reading position');
            // Reduced motion lets us check the final position after the toolbar wraps.
            for (const width of [1440, 1280]) {
                await page.setViewportSize({width,height:820});
                await settle(page);
                await page.locator('#message-7').getByRole('link', {name:/^Re Internal Note on /}).click();
                await page.waitForURL(/#message-2$/);
                await settle(page);
                const heading = await page.locator('.inbox-conversation-heading').boundingBox();
                const landed = await parent.boundingBox();
                assert.ok(landed.y >= heading.y + heading.height && landed.y + landed.height <= page.viewportSize().height,
                    `Parent note lands below the sticky toolbar at ${width}px`);
                assert.deepEqual(await collapsed(), [], 'Parent links navigate in the full conversation');
            }
            await context.close();
        }
        // Render actual templates and let the Inbox load adjacent pages in
        // both directions. All server requests are routed to local fixtures.
        const inboxContext = await browser.newContext({viewport:{width:1440,height:850}});
        const page = await inboxContext.newPage();
        const edges = [], errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.setDefaultTimeout(6000);
        await inboxContext.route(url => url.hostname === 'windows.test' && url.searchParams.get('view') === 'contact',
            route => route.fulfill({contentType:'text/html',body:'Connection profile'}));
        await page.route('https://windows.test/**', route => {
            const url = new URL(route.request().url());
            if (url.pathname.startsWith('/assets/')) {
                const file = path.join(root,'src',url.pathname);
                return fs.existsSync(file) ? route.fulfill({path:file}) : route.fulfill({status:404,body:''});
            }
            if (url.searchParams.has('inbox_api') || url.pathname==='/admin_unlock_status.php') {
                return route.fulfill({json:{items:[],settings:{},unlocked:false}});
            }
            if (route.request().method()==='POST') {
                return route.request().isNavigationRequest() ? route.fulfill({status:204}) : route.fulfill({json:{presence:[]}});
            }
            if (url.searchParams.has('inbox_edge')) edges.push(url.searchParams);
            const folder = url.searchParams.get('status') || '';
            const state = url.searchParams.has('draft') ? 'draft' : url.searchParams.has('saved') ? 'saved'
                : url.searchParams.has('thread') ? 'thread' : folder==='trash' ? '' : 'window-'+(url.searchParams.get('page')||'1');
            return route.fulfill({contentType:'text/html',body:render(state,folder)});
        });
        await page.goto('https://windows.test/audience.php?view=inbox&q=newsletter&sort=oldest&per_page=10');
        const list = page.locator('.inbox-thread-list');
        await page.evaluate(() => {
            const key = document.body.dataset.audienceKey;
            localStorage.setItem('moed:inbox:list-width:' + key, '710');
            sessionStorage.setItem('inbox-visible:' + key, JSON.stringify({thread:'7',top:160}));
        });
        await checkListReload(page, '.inbox-thread-list');
        assert.equal(await list.evaluate(el => el.scrollTop), 0, 'Reload does not scroll to an old selection');
        assert.equal(await page.locator('.inbox-list').evaluate(el => el.offsetWidth), 710, 'Restored pane width');
        const checkRows = async () => {
            await settle(page);
            const {cut, gap, divider} = await list.evaluate(el => {
                const end = el.getBoundingClientRect().top + el.clientTop + el.clientHeight;
                const last = Array.from(el.children).filter(row => row.getBoundingClientRect().top < end - 1).at(-1);
                const pager = el.parentElement.querySelector('.mm-pagination');
                const divider = parseFloat(getComputedStyle(last).borderBottomWidth)
                    + (getComputedStyle(pager).borderTopColor === 'rgba(0, 0, 0, 0)' ? 0 : parseFloat(getComputedStyle(pager).borderTopWidth));
                return {cut:last.getBoundingClientRect().bottom - end, divider, gap:el.parentElement.getBoundingClientRect().bottom - pager.getBoundingClientRect().bottom};
            });
            assert.equal(divider, 1, 'Only one rule separates the visible inbox previews from the pager');
            assert.ok(Math.abs(cut) < 1.5 && Math.abs(gap) < 1, 'Whole previews fill the area above the bottom pager ' + JSON.stringify({cut,gap}));
        };
        await checkRows();
        for (const [edge,target] of [['end',20],['end',30],['end',40],['start',1]]) {
            await list.evaluate((el,edge) => {el.scrollTop=edge==='end'?el.scrollHeight:0;},edge);
            await list.locator('[data-thread="'+target+'"]').waitFor({state:'attached'});
            const ids=await list.locator('[data-thread]').evaluateAll(items=>items.map(item=>Number(item.dataset.thread)));
            assert.ok(ids.length<=30);
            assert.deepEqual(ids,Array.from({length:ids.length},(_,i)=>i+ids[0]));
            await checkRows();
        }
        assert.deepEqual(edges.map(params=>params.get('inbox_edge').split(':').at(-1)),['10','20','30','11']);
        assert(edges.every(params=>params.get('q')==='newsletter' && params.get('sort')==='oldest' && !params.has('thread')));
        assert.equal(await page.locator('.inbox-list [data-mm-page-size]').inputValue(),'10');
        assert.equal(await list.getByRole('checkbox').count(),0);

        const bulk = page.locator('#inbox-thread-bulk');
        const selectAll = bulk.getByRole('checkbox');
        const boxes = list.getByRole('checkbox');
        const submitForm = async (button, action) => {
            const pending = page.waitForRequest(req => req.isNavigationRequest() && req.method()==='POST');
            await button.click();
            const data = new URLSearchParams((await pending).postData());
            assert.equal(data.get('action'),action);
            assert.ok(data.get('csrf_token'));
            return data;
        };
        const submitBatch = async (button, action, ids) => {
            const data = await submitForm(button, action);
            assert.deepEqual(data.getAll('threads[]'),ids);
        };
        await page.goto('https://windows.test/audience.php?view=inbox&status=done&per_page=10');
        const reopen = bulk.getByRole('button',{name:'Reopen Selected'});
        assert.ok(await reopen.isDisabled());
        await bulk.evaluate(form => { form.dataset.maxSelected = '5'; });
        await selectAll.check();
        assert.ok(await reopen.isDisabled());
        assert.match(await bulk.locator('[aria-live]').textContent(),/Select up to 5/);
        await selectAll.uncheck();
        await boxes.first().check();
        assert.ok(await selectAll.evaluate(el => el.indeterminate));
        for (const target of [20,30,40]) {
            await list.evaluate(el => { el.scrollTop = el.scrollHeight; });
            await list.locator('[data-thread="'+target+'"]').waitFor({state:'attached'});
        }
        await boxes.last().check();
        assert.equal(await bulk.locator('[aria-live]').textContent(),'2 Selected');
        await submitBatch(reopen,'inbox_thread_bulk_reopen',['1:1','40:1']);

        await list.locator('[data-thread="1"]').click();
        await checkReplyAction(page);
        await page.locator('.inbox-message-text').first().evaluate(el => { el.textContent = 'Long conversation.\n'.repeat(48); });
        assert.deepEqual(await page.locator('.inbox-messages > article').evaluateAll(nodes => nodes.map(el => el.id)),['message-2','message-1']);
        assert.deepEqual(await list.locator('.inbox-message-count').allTextContents(),['2 messages','1 message']);
        await settle(page);
        const pager = page.locator('.inbox-list .mm-pagination');
        await pager.hover();
        await page.mouse.wheel(0,400);
        await settle(page);
        assert.equal(await page.evaluate(() => document.scrollingElement.scrollHeight),page.viewportSize().height,'Reply fields stay inside the reader');
        assert.equal(await page.evaluate(() => scrollY),0,'Wheeling over the pager leaves the window in place');
        await page.locator('.inbox-main').hover();
        await page.mouse.wheel(0,300);
        await page.waitForFunction(() => document.querySelector('.inbox-main').scrollTop > 0);
        await page.getByRole('link',{name:'Reply',exact:true}).click();
        await page.waitForFunction(() => {
            const editor = document.querySelector('.inbox-inline-compose .inbox-editor');
            return document.activeElement === editor && editor.getBoundingClientRect().bottom <= innerHeight
                && editor.getBoundingClientRect().top >= document.querySelector('.inbox-conversation-heading').getBoundingClientRect().bottom;
        });
        assert.equal(await page.evaluate(() => scrollY),0,'Reply stays in the reader');

        await page.getByRole('button',{name:'Reply to Note',exact:true}).click();
        const parentLink = page.locator('[data-inbox-comment-parent] a');
        assert.equal(await parentLink.getAttribute('href'), '#message-2');
        assert.match(await parentLink.innerText(), /^Re Internal Note on /);
        assert.equal(await parentLink.locator('time').getAttribute('datetime'),
            await page.locator('#message-2 header time').getAttribute('datetime'));
        const comment = page.locator('.inbox-comment-form .inbox-editor');
        await comment.fill('Unsent team note');
        const connection = page.getByRole('link',{name:'View Connection',exact:true});
        const [profile] = await Promise.all([page.waitForEvent('popup'), connection.click()]);
        await profile.waitForURL(url => url.searchParams.get('view') === 'contact' && url.searchParams.get('id') === '1');
        assert.ok(await profile.evaluate(() => window.opener === null));
        await profile.close();
        assert.equal(await parentLink.getAttribute('href'), '#message-2');
        await page.getByRole('button',{name:'Add an Internal Note',exact:true}).click();
        assert.equal(await page.locator('.inbox-comment-form [name="parent_id"]').inputValue(),'0');
        assert.ok(await parentLink.isHidden());
        assert.ok(await page.getByRole('button',{name:'Cancel Note Reply'}).isHidden());
        assert.ok(await comment.evaluate(el => el === document.activeElement && el.innerText === 'Unsent team note'));
        await page.getByRole('button',{name:'Reply to Note',exact:true}).click();
        await page.getByRole('button',{name:'Cancel Note Reply'}).click();
        await page.getByRole('button',{name:'Edit Note'}).click();
        const noteDialog = page.locator('#inbox-note-editor');
        await noteDialog.locator('.inbox-editor').fill('Updated team note');
        const edit = await submitForm(noteDialog.getByRole('button',{name:'Save Changes'}),'inbox_comment_edit');
        assert.equal(edit.get('message_id'),'2');
        assert.equal(edit.get('body_html'),'<p>Updated team note</p>');
        await noteDialog.getByRole('button',{name:'Cancel'}).click();
        await page.getByRole('button',{name:'Delete Note'}).click();
        const remove = await submitForm(page.locator('#inbox-action-dialog').getByRole('button',{name:'Continue'}),'inbox_comment_delete');
        assert.equal(remove.get('message_id'),'2');
        assert.equal(remove.get('thread_id'),'1');

        await page.goto('https://windows.test/audience.php?view=inbox&thread=1&saved=1');
        await page.getByRole('link',{name:'Reply',exact:true}).click();
        const savedEditor = page.locator('.inbox-draft-content .inbox-editor');
        await savedEditor.waitFor();
        assert.ok(await savedEditor.evaluate(el => el === document.activeElement && el.textContent === 'Saved reply'),
            'The shortcut opens and focuses the existing reply draft without replacing its text');
        await page.goto('https://windows.test/audience.php?view=inbox&thread=1&status=trash');
        assert.equal(await page.locator('.inbox-jump-reply').count(),0,'Trash requires restore before replying');

        const trashUrl = 'https://windows.test/audience.php?view=inbox&status=trash';
        await page.goto(trashUrl);
        const restore = bulk.getByRole('button',{name:'Restore Selected'});
        const purge = bulk.getByRole('button',{name:'Delete Selected Permanently'});
        assert.ok(await restore.isDisabled() && await purge.isDisabled());
        await selectAll.check();
        assert.equal(await list.locator('input:checked').count(),2);
        await submitBatch(restore,'inbox_thread_bulk_restore',['1:1','2:1']);
        // A real successful POST redirects to a fresh list.
        await page.goto(trashUrl);
        await page.evaluate(() => {
            window.unlockRequests = 0;
            window.DnrAdminUnlock = {request:async () => { window.unlockRequests++; return true; }};
        });
        await boxes.first().check();
        await purge.click();
        const confirmation = page.locator('#inbox-action-dialog');
        await confirmation.getByRole('button',{name:'Cancel'}).click();
        assert.equal(await page.evaluate(() => window.unlockRequests),1);
        assert.ok(await boxes.first().isChecked());
        await purge.click();
        await submitBatch(confirmation.getByRole('button',{name:'Continue'}),'inbox_thread_bulk_purge',['1:1']);
        assert.deepEqual(errors,[]);
        await inboxContext.close();
        console.log(`Foldable Inbox passed (${checks} light/dark layouts, retained replies, resized dialogs, and return navigation).`);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
