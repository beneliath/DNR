// Exercise real browser encoding, verified user presence and signed assertions, offline.
const {chromium} = require(process.env.DNR_PLAYWRIGHT_MODULE || 'playwright');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'moed-key-'));
const origin = 'https://moed.example.test';
let state = null;
function php(action, value = null, extra = {}) {
    const result = JSON.parse(execFileSync('php',[path.join(__dirname, 'passkey-fixture.php')], {
        input:JSON.stringify([action,value,state]),encoding:'utf8',
        env:{...process.env,DNR_PUBLIC_BASE_URL:origin + '/a/sample',DNR_PASSKEY_DIRECTORY:dir,
            DNR_ACCOUNTS_ENABLED:'0', DNR_FILE_STORAGE_PATH:dir, ...extra},
    }));
    state = result[1];
    return result[0];
}
(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('WebAuthn.enable');
        await cdp.send('WebAuthn.addVirtualAuthenticator', {options:{
            protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,
            isUserVerified:true, automaticPresenceSimulation:true
        }});
        await page.route('**/*', route => route.fulfill({contentType:'text/html', body:
            '<form><input type="hidden" name="passkey"><button data-passkey-start hidden>Start</button><p role="status"></p></form>'}));
        async function respond(op) {
            const args = php(op);
            assert.ok(args?.options, 'No options for '+op);
            await page.goto(origin);
            await page.evaluate(options => {
                const form = document.querySelector('form');
                form.dataset.passkey = options;
                form.addEventListener('submit', event => event.preventDefault());
            }, args.options);
            await page.addScriptTag({path:path.resolve(__dirname,'../../src/assets/js/passkey.min.js')});
            await page.locator('button').click();
            await page.waitForFunction(() => document.querySelector('input').value || document.querySelector('p').textContent, null, {timeout:5000});
            const response = await page.locator('input').inputValue();
            assert.ok(response, await page.locator('p').textContent());
            return response;
        }
        assert.equal(php('editor'),null);
        assert.equal(php('get'),null);
        assert.equal(php('create',await respond('create')),true);
        assert.equal(php('revoke'),null);
        assert.equal(php('get',null,{DNR_ACCOUNT_KEY:'different-account'}),null);
        const assertion = await respond('get');
        assert.equal(php('get',assertion),true);
        assert.equal(php('get',assertion),false);
        const bad = JSON.parse(await respond('get'));
        const client = JSON.parse(Buffer.from(bad.clientDataJSON,'base64'));
        client.origin = 'https://other.example.test';
        bad.clientDataJSON = Buffer.from(JSON.stringify(client)).toString('base64');
        assert.equal(php('get',JSON.stringify(bad)),false);
        assert.equal(php('remove',''),true);
        assert.equal(php('get'),null);
        console.log('Passkey registration, login, replay, origin, revocation and removal passed.');
    } finally {
        await browser.close();
    }
})().finally(() => fs.rmSync(dir,{recursive:true,force:true})).catch(e=>{console.error(e);process.exitCode=1});
