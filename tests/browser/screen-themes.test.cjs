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
        renderPageHead('Theme', $argv[2] ? [
            'styles'=>['assets/css/pages/audience.min.css'],
            'scripts'=>['assets/js/workspace.min.js']
        ] : []);
        echo '<body><script>window.initialDark = document.documentElement.classList.contains("dark-mode");</script>';
        echo '<aside class="'.($argv[2] ? 'audience-sidebar' : 'app-sidebar').'"><button data-theme-toggle>Theme</button>';
        include 'src/templates/quick-jump.php';
        echo '</aside>';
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
        const allScreens = 'Control+Meta+l';
        const thisScreen = 'Shift+Control+Meta+l';
        const giving = '/a/example/audience.php?view=analytics&section=giving';
        const visit = async (tab, url, dark) => {
            await tab.goto(origin + url);
            assert.equal(await tab.evaluate(() => window.initialDark),dark,'First paint on ' + url);
            assert.equal(await tab.locator('[data-theme-toggle]').getAttribute('aria-pressed'),String(dark));
        };
        await visit(page,giving,false);
        await visit(sibling,giving+'&range=30',false);
        await page.keyboard.press(thisScreen);
        await sibling.locator('html.dark-mode').waitFor({timeout:3000});
        await visit(sibling,'/a/example/audience.php?view=analytics&section=email',false);
        await visit(sibling,'/a/example/dashboard.php',false);
        await visit(sibling,'/a/other/audience.php?view=analytics&section=giving',false);
        user = 12;
        await visit(sibling,giving,false);
        await sibling.keyboard.press(thisScreen);
        user = 11;
        await visit(page,giving+'&range=today',true);
        await page.keyboard.press(thisScreen);
        await page.emulateMedia({colorScheme:'dark'});
        await visit(page,giving,false);
        await visit(page,'/a/example/tasks.php',true);

        // The active screen decides the new theme, even if other screens disagree.
        await visit(sibling,giving,false);
        await page.keyboard.press(allScreens);
        await visit(page,'/a/example/dashboard.php',false);
        await page.keyboard.press(allScreens);
        await sibling.locator('[data-theme-toggle][aria-pressed="true"]').waitFor({timeout:3000});
        await visit(sibling,'/a/example/audience.php?view=inbox&panel=labels',true);
        assert.equal(await page.evaluate(() => localStorage.getItem('theme')),null,'Keep the signed-out preference independent');

        // Reapply dark from a light exception while the account default is already dark.
        await page.keyboard.press(thisScreen);
        await sibling.keyboard.press(thisScreen);
        await visit(sibling,'/a/example/audience.php?view=inbox&panel=labels',false);
        // Clicking a theme icon resets other screens even if the account default is already dark.
        await sibling.locator('[data-theme-toggle]').click();
        await page.locator('[data-theme-toggle][aria-pressed="true"]').waitFor({timeout:3000});
        await visit(sibling,giving,true);
        await visit(sibling,'/a/other/audience.php?view=analytics&section=giving',false);
        user = 12;
        await visit(sibling,'/a/example/dashboard.php',false);
        await visit(sibling,giving,true);
        user = 11;
        await visit(sibling,giving,true);
        await sibling.keyboard.press(allScreens);
        await page.locator('[data-theme-toggle][aria-pressed="false"]').waitFor({timeout:3000});
        await visit(page,'/a/example/tasks.php',false);
        await visit(sibling,'/a/example/audience.php?view=inbox&panel=labels',false);
        await page.locator('[data-theme-toggle]').click();
        await sibling.locator('[data-theme-toggle][aria-pressed="true"]').waitFor({timeout:3000});
        await visit(sibling,giving,true);
        // The sibling tab still prefers light, so a leaked dark default would be visible here.
        await visit(sibling,'/a/other/dashboard.php',false);
    } finally {
        await browser.close();
    }
    console.log('Per-screen and all-screen themes passed first paint, tab sync, account and user separation, and system fallback.');
})().catch(error => { console.error(error); process.exitCode=1; });
