'use strict';
const assert = require('node:assert/strict');

// Hold the font long enough for a fallback-font layout to be observable.
// Track the rows and columns from the first visible frame, not just at load.
module.exports = async function checkListReload(page, selector) {
    await page.addInitScript(selector => {
        const frames = window.listFrames = [];
        function sample() {
            if (!window.listFrames) return;
            const list = document.querySelector(selector);
            if (list && getComputedStyle(list).visibility === 'visible') {
                const rows = list.querySelectorAll('tbody tr, .inbox-thread-item');
                const columns = list.querySelectorAll('thead th:not([hidden])');
                frames.push([list.scrollTop, list.clientWidth, list.clientHeight,
                    ...Array.from(rows).slice(0, 12).map(row => row.getBoundingClientRect().top),
                    ...Array.from(columns, cell => cell.getBoundingClientRect().left)]);
            }
            requestAnimationFrame(sample);
        }
        requestAnimationFrame(sample);
    }, selector);
    let release;
    const font = new Promise(resolve => { release = resolve; });
    await page.route('**/fonts/inter-variable-4.1.woff2', async route => {
        await font;
        await route.fallback();
    }, {times:1});
    try {
        await page.reload({waitUntil:'domcontentloaded'});
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    } finally { release(); }
    await page.waitForLoadState('load');
    await page.evaluate(() => document.fonts.ready);
    await page.waitForFunction(() => window.listFrames.length >= 2);
    const frames = await page.evaluate(() => {
        const frames = window.listFrames;
        delete window.listFrames;
        return frames;
    });
    for (const frame of frames) {
        assert.ok(frame.length === frames[0].length && frame.every((n,i) => Math.abs(n - frames[0][i]) < 1),
            selector + ' moved after first render ' + JSON.stringify([frames[0],frame]));
    }
};
