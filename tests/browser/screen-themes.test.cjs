'use strict';

// Exercise both production head scripts before the deferred theme controls run.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const origin = 'https://themes.test';

function render(user, account, audience) {
    return execFileSync('php', ['-r', `
        require 'src/functions.php';
        $_SESSION['user_id'] = (int)$argv[1];
        echo '<!doctype html><html>';
        renderPageHead('Theme', $argv[2] ? ['styles'=>['assets/css/pages/audience.min.css']] : []);
        echo '<body><script>window.initialDark = document.documentElement.classList.contains("dark-mode");</script>';
        echo '<button data-theme-toggle>Theme</button>';
        renderScript('assets/js/theme.min.js');
        echo '</body></html>';
    `, String(user), audience ? '1' : '0'], {cwd:root, env:{...process.env,DNR_ACCOUNT_KEY:account}});
}

(async () => {
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({colorScheme:'light'});
        let user = 11;
        await context.route(origin + '/**', route => {
            const url = new URL(route.request().url());
            const [,account,file] = url.pathname.match(/^\/a\/([a-z-]+)\/(.+)$/) || [];
            if (file?.startsWith('assets/')) return route.fulfill({path:path.join(root,'src',file)});
            if (!file?.endsWith('.php')) return route.abort();
            return route.fulfill({contentType:'text/html',body:render(user,account,file==='audience.php')});
        });
        const page = await context.newPage();
        const sibling = await context.newPage();
        const giving = '/a/example/audience.php?view=analytics&section=giving';
        const visit = async (tab, url, dark) => {
            await tab.goto(origin + url);
            assert.equal(await tab.evaluate(() => window.initialDark),dark,'First paint on ' + url);
            assert.equal(await tab.locator('[data-theme-toggle]').getAttribute('aria-pressed'),String(dark));
        };
        await visit(page,giving,false);
        await visit(sibling,giving+'&range=30',false);
        await page.getByRole('button').click();
        await sibling.locator('html.dark-mode').waitFor({timeout:3000});
        await visit(sibling,'/a/example/audience.php?view=analytics&section=email',false);
        await visit(sibling,'/a/example/dashboard.php',false);
        await visit(sibling,'/a/other/audience.php?view=analytics&section=giving',false);
        user = 12;
        await visit(sibling,giving,false);
        user = 11;
        await visit(page,giving+'&range=today',true);
        await page.getByRole('button').click();
        await page.emulateMedia({colorScheme:'dark'});
        await visit(page,giving,false);
        await visit(page,'/a/example/tasks.php',true);
    } finally {
        await browser.close();
    }
    console.log('Per-screen themes passed first paint, tab sync, account and user separation, and system fallback.');
})().catch(error => { console.error(error); process.exitCode=1; });
