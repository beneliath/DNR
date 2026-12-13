'use strict';

// Rasterize the shared illustration at 2x for mail readers without SVG.
// Generate these static assets at build time, never while sending a message.
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.resolve(__dirname, '../src/assets');
const css = fs.readFileSync(path.join(assets, 'css/landscape.css'), 'utf8');
const scene = fs.readFileSync(path.join(assets, 'landscape.svg'), 'utf8');

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({
            viewport: {width: 720, height: 176}, deviceScaleFactor: 2, reducedMotion: 'reduce',
        });
        for (const dark of [false, true]) {
            // Fade into the banner's solid background along the top and behind live text.
            const base = dark ? '#222443' : '#eeedff';
            await page.setContent(`<!doctype html><html class="${dark ? 'dark-mode' : ''}"><style>
                ${css}
                body { margin: 0; background: ${base}; }
                .landscape { inset: 0 0 0 auto; width: 432px; }
                html:not(.dark-mode) .ridge-stars { display: none; }
                body::after {
                    content: ""; position: absolute; inset: 0;
                    background: linear-gradient(90deg, ${base} 40%, ${base}dc 48%, transparent 69%),
                                linear-gradient(${base}, transparent 13%);
                }
            </style><body>${scene}</body></html>`);
            const asset = dark ? 'daily-email-landscape.png' : 'daily-email-landscape-light.png';
            await page.screenshot({path: path.join(assets, asset)});
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
