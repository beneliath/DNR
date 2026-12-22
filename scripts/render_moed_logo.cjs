'use strict';

// Run with node scripts/render_moed_logo.cjs, then npm run build:manifest.
// Keep the standalone artwork usable in email and by the manual's PDF renderer.
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.resolve(__dirname, '../src/assets');

const daylight = sun => ({sun, ink: sun});
const day = {...daylight('#f6a62e'), west: '#7875ff', east: '#4933c6', letters: '#525576'};
const night = {sun: '#ffffff', west: '#9a94ff', east: '#d7d8ff', ink: '#f3f3ff', letters: '#b7bcdf'};
const sidebarDay = {...night, ...daylight('#ffca6b')};

// The gaps between the peaks and the horizon let the background show through.
const mark = [
    ['sun', 'M60 0C67.73 0 74 6.27 74 14C74 21.73 67.73 28 60 28C52.27 28 46 21.73 46 14C46 6.27 52.27 0 60 0Z'],
    ['west', 'M0 99L22 15C24 7 29 5 35 12L56 38L42 56L35 48L28 78C16 84 6.67 91 0 99Z'],
    ['east', 'M34 75L86 11C90 6 95 6 97 14L120 99C108 89 101 84 92 81L84 48L65 72C54 71 44 72 34 75Z'],
    ['ink', 'M6 100C30 76 72 67 112 100C83 87 58 86 42 100Z'],
];
// Keep the M dominant with a lower cap height and lighter strokes for OED.
// The PDF renderer needs absolute paths and explicit fill colors.
const oed = [
    ['letters', 'M176 10C202 10 220 27 220 50C220 73 202 90 176 90C150 90 132 73 132 50C132 27 150 10 176 10ZM176 22C158 22 146 34 146 50C146 66 158 78 176 78C194 78 206 66 206 50C206 34 194 22 176 22Z'],
    ['letters', 'M249 12L316 12L316 24L260 24L260 44L311 44L307 55.5L260 55.5L260 76L317 76L317 88L249 88C247 88 246 87 246 85L246 15C246 13 247 12 249 12Z'],
    ['letters', 'M348 12L384 12C413 12 432 27 432 50C432 73 413 88 384 88L348 88C346 88 345 87 345 85L345 15C345 13 346 12 348 12ZM359 24L359 76L383 76C405 76 418 66 418 50C418 34 405 24 383 24Z'],
];

function paths(parts, palette) {
    return parts.map(([color, d]) => `  <path class="${color}" fill="${palette[color]}" d="${d}"/>`).join('\n');
}

function logo(palette) {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 432 100" width="432" height="100" role="img" aria-label="MOED">
${paths([...mark, ...oed], palette)}
</svg>\n`;
}

const favicon = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 -11 120 120" role="img" aria-label="MOED">
  <style>
    @media (prefers-color-scheme: dark) {
${mark.map(([key]) => `      .${key} { fill: ${night[key]}; }`).join('\n')}
    }
  </style>
${paths(mark, day)}
</svg>\n`;

(async () => {
    const browser = await chromium.launch();
    try {
        // A transparent 2x fallback for clients that do not display inline SVG.
        const page = await browser.newPage({viewport: {width: 227, height: 53}, deviceScaleFactor: 2});
        await page.setContent(`<style>body{margin:0}svg{display:block;width:100%;height:100%}</style>${logo(day)}`);
        await page.screenshot({path: path.join(assets, 'dnr-logo-email.png'), omitBackground: true});
        fs.writeFileSync(path.join(assets, 'dnr-logo.svg'), logo(day));
        fs.writeFileSync(path.join(assets, 'dnr-logo-dark.svg'), logo(night));
        fs.writeFileSync(path.join(assets, 'dnr-logo-sidebar.svg'), logo(sidebarDay));
        fs.writeFileSync(path.join(assets, 'dnr-logo-email.svg'), logo(day));
        fs.writeFileSync(path.join(assets, 'favicon.svg'), favicon);
    } finally {
        await browser.close();
    }
})();
