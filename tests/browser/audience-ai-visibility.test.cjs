'use strict';
// Real assistant templates/bundle with synthetic responses; no AI calls or database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const engines = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const markup = execFileSync('php', ['tests/browser/audience-mobile-workspace-fixture.php', 'view=assistant&ai_enabled=1'], {cwd: root, encoding: 'utf8'});
const analyticsMarkup = execFileSync('php', ['tests/browser/audience-mobile-workspace-fixture.php', 'view=assistant&mode=analytics&ai_enabled=1'], {cwd: root, encoding: 'utf8'});
const checks = {facts: [{label: 'Word Count', value: 12, note: 'Counted from the supplied text'}], findings: [], note: 'Text checks only'};
const reply = {purpose: 'audience-ai', mode: 'content', reason: '', headline: 'A community update', text: 'Thank you for being part of our community.',
    subjects: ['Community news', 'An update for you', 'Staying connected'], recommendations: ['Review the facts'], checks};
const savedRequestId = 'saved-invitation';
const savedReply = {...reply, headline: 'An invitation', text: 'Please join our next community gathering.',
    checks: {...checks, facts: [{label: 'Word Count', value: 7, note: 'Counted from the supplied text'}]}};
const analyticsReply = {purpose: 'audience-ai', mode: 'analytics', reason: '', interpretation: 'information', summary: 'Saved report details. '.repeat(120), recommendations: []};
const campaignReply = {...analyticsReply, interpretation: 'data-only', summary: 'Campaign summary', observations: [{text: 'Check the comparison.', evidence_id: 'accepted'}],
    evidence: {window: {dataset: 'email'}, scope_description: 'Last week', calculations: {}, limitations: [],
        series: [{day: '2026-11-02', accepted: 19}], facts: [
            {id: 'accepted', label: 'Accepted messages', value: 19, previous: 20, change: -5, unit: 'messages'},
            {id: 'opens', label: 'Opened messages', value: 11, previous: 10, change: 10, unit: 'messages'}]}};
const givingReply = {...analyticsReply, interpretation: 'calculated', summary: 'One matching donor.', observations: [], recommendations: ['Review <b>details</b> & follow up.'],
    evidence: {window: {}, scope_description: 'Posted gifts', facts: [], series: [], calculations: {Population: 'Current connections.'}, limitations: ['Posted gifts only.'],
        tables: [{id: 'query_0_contacts', title: 'Connections', total: 1,
            columns: ['Name', 'Email', 'Gifts', 'Net giving', 'Largest gift', 'Lifetime giving', 'First gift', 'Last gift'].map(label => ({key: label.toLowerCase(), label})),
            rows: [{name: 'Foundation for Friends <img src=x> & Community', email: 'foundation.office@example.invalid', gifts: '29', 'net giving': '$14,023.40',
                'largest gift': '$2,075.83', 'lifetime giving': '$18,349.07', 'first gift': 'Jul 15, 2024', 'last gift': 'Dec 14, 2026'}]}]}};
const visibleInPane = (page, selector, paneSelector = '.writing-ai-content') => page.waitForFunction(({selector, paneSelector}) => {
    const element = document.querySelector(selector), pane = document.querySelector(paneSelector);
    if (!element || !pane) return false;
    const r = element.getBoundingClientRect(), p = pane.getBoundingClientRect();
    return r.height > 0 && r.top >= Math.max(0, p.top) - 2 && r.bottom <= Math.min(innerHeight, p.bottom) + 2;
}, {selector, paneSelector}, {timeout: 5000});

(async () => {
    for (const name of (process.env.DNR_BROWSER_ENGINES || 'chromium,webkit').split(',')) {
        const browser = await engines[name].launch({headless: true});
        try {
            for (const viewport of [{width: 1600, height: 900}, {width: 390, height: 844}]) {
                let page = await browser.newPage({viewport});
                let completed = false, submitted = false, requestId, analytics = false;
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                const handleRoute = route => {
                    const url = new URL(route.request().url());
                    if (url.pathname.endsWith('admin_unlock_status.php')) return route.fulfill({contentType: 'application/json', body: JSON.stringify({unlocked: false, server_now: 0, expires_at: 0})});
                    if (url.pathname.startsWith('/assets/')) {
                        const file = path.join(root, 'src', url.pathname);
                        return route.fulfill({body: fs.readFileSync(file), contentType: {'.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.woff2': 'font/woff2'}[path.extname(file)] || 'application/octet-stream'});
                    }
                    if (url.pathname.endsWith('audience_ai_api.php')) {
                        let data;
                        if (url.searchParams.get('action') === 'history') {
                            const items = completed || analytics ? [{client_request_id: requestId, question: 'A saved request', manual_topic: `audience-ai:${analytics ? 'analytics' : 'content'}`, created_at: '2026-10-29 21:49:00', outcome: 'complete'}] : [];
                            if (completed && !analytics) items.push({client_request_id: savedRequestId, question: 'Write a warm invitation', manual_topic: 'audience-ai:content', created_at: '2026-10-29 21:48:00', outcome: 'complete'});
                            if (analytics) for (const id of ['second','third']) items.push({client_request_id: id, question: `Saved ${id} analysis`, manual_topic: 'audience-ai:analytics', created_at: '2026-10-29 21:48:00', outcome: 'complete'});
                            data = {items, can_remove_history: true};
                        } else if (route.request().method() === 'POST') {
                            const body = route.request().postDataJSON();
                            if (body.action === 'checks') data = checks;
                            else { submitted = true; requestId = body.request_id; data = {state: 'pending'}; }
                        } else if (analytics && completed && url.searchParams.get('request_id') === 'third') {
                            data = {state: 'complete', response: givingReply};
                        } else if (analytics && completed && url.searchParams.get('request_id') === 'second') {
                            data = {state: 'complete', response: campaignReply};
                        } else data = completed ? {state: 'complete', response: analytics ? analyticsReply : url.searchParams.get('request_id') === savedRequestId ? savedReply : reply} : {state: 'pending', stage: 'generating'};
                        return route.fulfill({contentType: 'application/json', body: JSON.stringify(data)});
                    }
                    return route.fulfill({contentType: 'text/html', body: analytics ? analyticsMarkup : markup});
                };
                await page.route('https://ai.test/**', handleRoute);
                await page.goto('https://ai.test/audience.php?view=assistant');
                await page.evaluate(() => { const banner=document.createElement('div');banner.textContent='Account banner';banner.style.cssText='height:64px;flex:none';document.body.prepend(banner); });
                await page.evaluate(() => document.documentElement.classList.add('dark-mode'));
                await page.locator('[data-ai-checks]').click();
                await visibleInPane(page, '[data-ai-check-result] h3');
                assert.match(await page.locator('[data-ai-check-result]').textContent(), /Word Count/);
                await page.locator('[name=prompt]').fill('Help me share a community update');
                await page.locator('[data-ai-generate]').click();
                await visibleInPane(page, '[data-ai-thinking]');
                assert.equal(await page.locator('.ai-thinking-dots i').count(), 3);
                assert.equal(await page.locator('.ai-thinking-dots i').first().evaluate(el => getComputedStyle(el).animationName), 'ai-thinking-bounce');
                assert.ok(await page.locator('[data-ai-generate]').isDisabled());
                completed = true;
                await visibleInPane(page, '[data-ai-result] h3');
                assert.ok(submitted);
                assert.equal(await page.locator('[data-ai-text]').inputValue(), reply.text);
                assert.ok(await page.locator('[data-ai-thinking]').isHidden());
                assert.ok(await page.locator('[data-ai-generate]').isHidden());
                assert.ok(await page.locator('[data-ai-checks]').isHidden());
                for (const [question, expected] of [['A saved request', reply], ['Write a warm invitation', savedReply], ['A saved request', reply]]) {
                    await page.locator('.writing-ai-content').evaluate(el => { el.scrollTop = 0; });
                    if (await page.locator('[data-ai-history-panel]').isHidden()) {
                        await page.locator(viewport.width < 700 ? '.mm-mobile-history-toggle' : '[data-ai-history-toggle]').click();
                    }
                    const saved = page.locator('[data-ai-history]').getByRole('button', {name: question, exact: true});
                    await saved.evaluate(element => element.scrollIntoView({block:'nearest'}));
                    const pageScroll = await page.evaluate(() => window.scrollY);
                    await saved.click();
                    await visibleInPane(page, '[data-ai-check-result] h3');
                    if (viewport.width > 700) {
                        assert.ok(Math.abs(await page.evaluate(() => window.scrollY) - pageScroll) <= 1, 'Opening writing history must not scroll the document');
                        await visibleInPane(page, '[data-ai-history] .ai-history-open.is-current', '[data-ai-history-panel]');
                        assert.equal(await page.locator('[data-ai-history] li').count(), 2);
                    }
                    assert.equal(await page.locator('[data-ai-check-result] dd').textContent(), String(expected.checks.facts[0].value));
                    assert.equal(await page.locator('[data-ai-text]').inputValue(), expected.text);
                    assert.ok(await page.locator('[data-ai-generate]').isHidden());
                }
                await page.locator('[data-ai-new]').click();
                assert.ok(await page.locator('[data-ai-generate]').isVisible());
                await page.locator('[data-ai-history-reset]').click();
                await page.locator('[data-ai-history-confirm-submit]').click();
                await page.waitForFunction(() => document.querySelector('[data-ai-status]').textContent.startsWith('Request list reset.'));
                const statusGap = await page.evaluate(() => {
                    const status = document.querySelector('[data-ai-status]'), text = document.createRange();
                    text.selectNodeContents(status);
                    return text.getBoundingClientRect().top - document.querySelector('.ai-actions').getBoundingClientRect().bottom;
                });
                assert.ok(statusGap >= 24, `Reset message should be separated from buttons; got ${statusGap}px`);
                assert.equal(await page.locator('.analytics-ai-footer').count(), 0);
                assert.equal(await page.locator('[data-ai-status]').evaluate(el => getComputedStyle(el).paddingTop), '24px');

                await page.close();
                analytics = true; completed = false;
                page = await browser.newPage({viewport});
                page.on('pageerror', error => errors.push(error.message));
                await page.route('https://ai.test/**', handleRoute);
                await page.goto('https://ai.test/audience.php?view=assistant&mode=analytics', {waitUntil: 'networkidle'});
                // Use the browser's ClipboardItem implementation without touching the system clipboard.
                await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {value: {
                    async write([item]) {
                        const html = await (await item.getType('text/html')).text();
                        const plain = await (await item.getType('text/plain')).text();
                        const body = new DOMParser().parseFromString(html, 'text/html').body;
                        window.copied = {plain, text: body.textContent, rows: body.querySelectorAll('tbody tr').length,
                            headers: body.querySelectorAll('th[style]').length, steps: body.querySelectorAll('li').length,
                            unsafe: !!body.querySelector('img, b, a, button, input, select, script, [id], [class]')};
                    }
                }}));
                await page.evaluate(() => { const banner=document.createElement('div');banner.textContent='Account banner';banner.style.cssText='height:64px;flex:none';document.body.prepend(banner); });
                assert.equal(await page.locator('.analytics-ai-compose-area').evaluate(el => getComputedStyle(el).marginBottom), '50px');
                const prompt = page.locator('[name=prompt]');
                const send = page.locator('[data-ai-generate]');
                const errorsInPrompt = page.locator('.analytics-ai-composer :is(.form-field-error, [data-client-errors], [aria-invalid="true"])');
                await prompt.press('Enter');
                await prompt.fill('   ');
                await prompt.press('Enter');
                assert.ok(await send.isDisabled());
                assert.equal(await errorsInPrompt.count(), 0);
                await page.locator('[name=prompt]').fill('How can I improve my email performance? '.repeat(24));
                assert.ok(await send.isEnabled());
                await prompt.press('Enter');
                await prompt.press('Enter');
                await visibleInPane(page, '[data-ai-thinking]', '.analytics-ai-conversation');
                assert.equal(await errorsInPrompt.count(), 0);
                assert.equal(await page.locator('.ai-thinking-dots i').first().evaluate(el => getComputedStyle(el).animationName), 'ai-thinking-bounce');
                await page.locator('[data-ai-stop]').click();
                await page.waitForLoadState('networkidle');
                assert.ok(await page.locator('[data-ai-thinking]').isHidden());
                if (await page.locator('[data-ai-history-panel]').isHidden()) {
                    await page.locator(viewport.width < 700 ? '.mm-mobile-history-toggle' : '[data-ai-history-toggle]').click();
                }
                completed = true;
                for (const index of [2,0,1,2]) {
                    const saved = page.locator('[data-ai-history] .ai-history-open').nth(index);
                    await saved.evaluate(element => element.scrollIntoView({block:'nearest'}));
                    const pageScroll = await page.evaluate(() => window.scrollY);
                    await saved.click();
                    await page.waitForLoadState('networkidle');
                    await visibleInPane(page, '.analytics-ai-answer h3', '.analytics-ai-conversation');
                    assert.equal(await page.locator('[data-ai-history] li').count(), 3);
                    if (index === 2) {
                        const report = page.locator('.analytics-ai-answer').last();
                        const gifts = report.locator('th').filter({hasText: /^Gifts$/});
                        assert.equal(await report.locator('[data-mm-pagination]').count(), 0);
                        assert.equal(await gifts.evaluate(cell => {
                            const text = document.createRange();
                            text.selectNodeContents(cell);
                            return text.getClientRects().length;
                        }), 1, 'The Gifts heading must stay on one line');
                        const copy = report.getByRole('button', {name: 'Copy as HTML'});
                        await copy.click();
                        await report.getByText('Copied', {exact: true}).waitFor();
                        const copied = await page.evaluate(() => window.copied);
                        assert.equal(copied.rows, 1);
                        assert.equal(copied.headers, 8);
                        assert.equal(copied.steps, 1);
                        assert.equal(copied.unsafe, false);
                        for (const content of [copied.text, copied.plain]) {
                            assert.ok(content.includes(givingReply.evidence.tables[0].rows[0].name));
                            assert.ok(content.includes(givingReply.recommendations[0]));
                            assert.ok(content.includes('$14,023.40'));
                            assert.doesNotMatch(content, /Posted gifts only|Copy as HTML|Saved third analysis|Items Per Page/);
                        }
                        await report.locator('summary').click();
                        await report.locator('.analytics-ai-copy-response').click();
                        await page.waitForFunction(() => window.copied.plain.includes('Posted gifts only.'));
                    } else if (index === 0) {
                        const answer = page.locator('.analytics-ai-answer').last();
                        await answer.getByRole('button', {name: 'Copy as HTML'}).click();
                        await page.waitForFunction(() => window.copied?.plain.includes('Saved report details.'));
                        assert.equal(await page.evaluate(() => window.copied.rows), 0);
                    } else {
                        const answer = page.locator('.analytics-ai-answer').last();
                        await answer.getByRole('button', {name: 'Copy as HTML'}).click();
                        await page.waitForFunction(() => window.copied?.plain.includes('Campaign summary'));
                        const campaign = await page.evaluate(() => window.copied);
                        const dark = await page.locator('html').evaluate(el=>el.classList.contains('dark-mode'));
                        assert.deepEqual(await answer.locator('.ai-facts small span').evaluateAll(items=>
                            items.map(item=>[item.textContent,getComputedStyle(item).color])),[
                            ['↓ 5%',dark?'rgb(248, 113, 113)':'rgb(185, 28, 28)'],
                            ['↑ 10%',dark?'rgb(96, 219, 176)':'rgb(18, 116, 81)']
                        ]);
                        assert.equal(campaign.rows, 3, 'Chart data and comparisons both paste as tables');
                        assert.equal(campaign.unsafe, false);
                        assert.match(campaign.plain, /2026-11-02\t19/);
                        assert.match(campaign.text, /Previous: 20 · ↓ 5%/);
                        assert.match(campaign.text, /Check the comparison/);
                        assert.doesNotMatch(campaign.text, /Saved report details|Source:|example.invalid/);
                    }
                    if (viewport.width > 700) {
                        assert.ok(Math.abs(await page.evaluate(() => window.scrollY) - pageScroll) <= 1, 'Opening analytics history must not scroll the document');
                        await visibleInPane(page, '[data-ai-history] .ai-history-open.is-current', '[data-ai-history-panel]');
                    }
                }
                await page.evaluate(() => {
                    navigator.clipboard.write = undefined;
                    navigator.clipboard.writeText = async text => { window.textFallback = text; };
                });
                const copyAgain = page.locator('.analytics-ai-copy-response').last();
                await copyAgain.click();
                await page.waitForFunction(() => window.textFallback?.includes('Posted gifts only.'));
                assert.equal(await copyAgain.textContent(), 'Copied as Text');
                await page.evaluate(() => { navigator.clipboard.writeText = async () => { throw new Error('Denied'); }; });
                await copyAgain.click();
                await page.getByText('Copy Failed', {exact: true}).waitFor();
                await page.locator('[data-ai-history-reset]').click();
                await page.locator('[data-ai-history-confirm-submit]').click();
                await page.locator('[data-ai-welcome]').waitFor({state: 'visible'});
                assert.ok(await page.locator('[data-ai-chat-transcript]').isHidden());
                assert.equal(await page.locator('[data-ai-history] li').count(), 0);
                assert.equal(await page.locator('[name=prompt]').inputValue(), '');
                assert.equal(await page.locator('.analytics-ai-footer').count(), 0);
                assert.deepEqual(errors, []);
                await page.close();
                console.log(`${name} ${viewport.width}px: saved writing and analytics results load with history retained; desktop page position stable; new results, working dots and Reset list verified`);
            }
        } finally { await browser.close(); }
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
