'use strict';

const fs = require('node:fs');
const path = require('node:path');

// The web manuals share these previews. The print captures keep their own framing.
module.exports = async function captureWebExample(page, id, clip) {
    const folder = process.env.DNR_MANUAL_EXAMPLES_DIR || path.resolve(__dirname, '../../src/assets/docs/examples');
    fs.mkdirSync(folder, {recursive: true});
    const file = name => path.join(folder, name + '.png');
    if (id !== 'quick-jump' && id !== 'message-jump') {
        await page.screenshot({path: file(id), scale: 'css', animations: 'disabled', ...(clip ? {clip} : {})});
        return;
    }

    // Capture just the dialog, including its transparent corners.
    const captureDialog = name => page.locator('dialog.jump-dialog[open]').screenshot({
        path: file(name), scale: 'device', animations: 'disabled', omitBackground: true,
        style: `html:root, html:root body { background: transparent !important; }
                body > :not(.jump-dialog) { visibility: hidden !important; }
                .jump-dialog::backdrop { background: transparent !important; backdrop-filter: none !important; }
                .jump-dialog { box-shadow: none !important; }`
    });
    if (id === 'message-jump') return captureDialog(id);

    // MOED displays the contrasting dialog. Leave the preview's saved preference intact.
    const wasDark = await page.evaluate(() => document.documentElement.classList.contains('dark-mode'));
    const setDark = dark => page.evaluate(value => document.documentElement.classList.toggle('dark-mode', value), dark);
    try {
        await setDark(false);
        await captureDialog(id);
        await setDark(true);
        await captureDialog(id + '-dark');
    } finally {
        await setDark(wasDark);
    }
};
