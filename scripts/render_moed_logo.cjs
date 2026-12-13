'use strict';

// Run with node scripts/render_moed_logo.cjs, then npm run build:manifest.
// Keep the standalone artwork usable in email and by the manual's PDF renderer.
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.resolve(__dirname, '../src/assets');

const day = {sun: '#f6a62e', west: '#7875ff', east: '#4933c6', ink: '#191940'};
const night = {sun: '#ffca6b', west: '#9a94ff', east: '#d7d8ff', ink: '#f3f3ff'};

// The gaps between the peaks and the horizon let the background show through.
const mark = [
    ['sun', 'M60 0C67.73 0 74 6.27 74 14C74 21.73 67.73 28 60 28C52.27 28 46 21.73 46 14C46 6.27 52.27 0 60 0Z'],
    ['west', 'M0 99L22 15C24 7 29 5 35 12L56 38L42 56L35 48L28 78C16 84 6.67 91 0 99Z'],
    ['east', 'M34 75L86 11C90 6 95 6 97 14L120 99C108 89 101 84 92 81L84 48L65 72C54 71 44 72 34 75Z'],
    ['ink', 'M6 100C30 76 72 67 112 100C83 87 58 86 42 100Z'],
];
const letters = [
    ['ink', 'M159 92L159 8L181 8L208 50L235 8L257 8L257 92L236 92L236 42L210 81L206 81L180 42L180 92Z'],
    ['ink', 'M326 6C354 6 374 24 374 50C374 76 354 94 326 94C298 94 278 76 278 50C278 24 298 6 326 6ZM326 25C311 25 300 35 300 50C300 65 311 75 326 75C341 75 352 65 352 50C352 35 341 25 326 25Z'],
    ['ink', 'M395 8L469 8L469 26L416 26L416 41L464 41L458 58L416 58L416 74L470 74L470 92L395 92Z'],
    ['ink', 'M493 8L532 8C562 8 582 25 582 50C582 75 562 92 532 92L493 92ZM515 26L515 74L531 74C549 74 560 65 560 50C560 35 549 26 531 26Z'],
];

function paths(parts, palette) {
    return parts.map(([color, d]) => `  <path class="${color}" fill="${palette[color]}" d="${d}"/>`).join('\n');
}

function logo(palette) {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 582 100" width="582" height="100" role="img" aria-label="MOED">
${paths([...mark, ...letters], palette)}
</svg>\n`;
}

const favicon = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 -11 120 120" role="img" aria-label="MOED">
  <style>
    @media (prefers-color-scheme: dark) {
${Object.entries(night).map(([key, color]) => `      .${key} { fill: ${color}; }`).join('\n')}
    }
  </style>
${paths(mark, day)}
</svg>\n`;

(async () => {
    const browser = await chromium.launch();
    try {
        // A transparent 2x fallback for clients that do not display inline SVG.
        const page = await browser.newPage({viewport: {width: 227, height: 39}, deviceScaleFactor: 2});
        await page.setContent(`<style>body{margin:0}svg{display:block;width:100%;height:100%}</style>${logo(day)}`);
        await page.screenshot({path: path.join(assets, 'dnr-logo-email.png'), omitBackground: true});
        fs.writeFileSync(path.join(assets, 'dnr-logo.svg'), logo(day));
        fs.writeFileSync(path.join(assets, 'dnr-logo-dark.svg'), logo(night));
        fs.writeFileSync(path.join(assets, 'dnr-logo-email.svg'), logo(day));
        fs.writeFileSync(path.join(assets, 'favicon.svg'), favicon);
    } finally {
        await browser.close();
    }
})();
