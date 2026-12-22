'use strict';

const fs = require('node:fs');
const {captureMetadata} = require('./capture-png.cjs');
const path = require('node:path');

// The web manuals share these previews. The print captures keep their own framing.
module.exports = async function captureWebExample(page, id, png) {
    const folder = process.env.DNR_MANUAL_EXAMPLES_DIR || path.resolve(__dirname, '../../src/assets/docs/examples');
    fs.mkdirSync(folder, {recursive: true});
    const file = path.join(folder, id + '.png');
    if (id !== 'quick-jump' && id !== 'message-jump') {
        captureMetadata(file, png);
        return;
    }

    // Both web manuals show Quick Jump in light mode. Preserve the print preview's theme.
    const wasDark = await page.evaluate(() => document.documentElement.classList.contains('dark-mode'));
    const setDark = dark => page.evaluate(value => document.documentElement.classList.toggle('dark-mode', value), dark);
    try {
        await setDark(false);
        const dialog = await page.locator('dialog.jump-dialog[open]').screenshot({
            scale: 'device', animations: 'disabled', omitBackground: true,
            style: `html:root, html:root body { background: transparent !important; }
                    body > :not(.jump-dialog) { visibility: hidden !important; }
                    .jump-dialog::backdrop { background: transparent !important; backdrop-filter: none !important; }
                    .jump-dialog { box-shadow: none !important; }`
        });
        captureMetadata(file, dialog);
    } finally {
        await setDark(wasDark);
    }
};
