/* Native 460 DPI PNG capture from the disposable MessageMonkey guide preview. */
const fs = require('node:fs');
const {deviceScaleFactor, captureMetadata} = require('../manual/capture-png.cjs');
const captureWebExample = require('../manual/capture-web-example.cjs');
const path = require('node:path');
const crypto = require('node:crypto');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const work = process.env.DNR_MANUAL_WORK_DIR || path.join(root, 'tmp/pdfs/message-monkey-manual');
const output = process.env.DNR_MANUAL_OUTPUT_DIR || path.join(root, 'docs/message-monkey-user-guide');
const base = process.env.DNR_MANUAL_BASE_URL || 'http://127.0.0.1:18146';
if (!/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(base)) throw Error('Use a disposable loopback preview.');
const credentials = JSON.parse(fs.readFileSync(path.join(work, 'credentials.json')));
const priorShots = fs.existsSync(path.join(output, 'screenshots.json')) ? JSON.parse(fs.readFileSync(path.join(output, 'screenshots.json'))) : [];
const shots = JSON.parse(fs.readFileSync(path.join(root, 'docs/message-monkey-user-guide/screenshots.json'))).map(shot => {
  const prior = priorShots.find(item => item.id === shot.id);
  return prior ? {...prior, ...shot, file:prior.file, capture:prior.capture} : shot;
});
const only = process.env.DNR_MANUAL_ONLY?.split(',');
const examples = fs.existsSync(path.join(work, 'signup-examples.json'))
  ? JSON.parse(fs.readFileSync(path.join(work, 'signup-examples.json')))
  : null;
function captureRoute(shot) {
  if (shot.id === 'profile-archived') {
    const {archived} = JSON.parse(fs.readFileSync(path.join(work, 'archive-examples.json')));
    return 'audience.php?view=contact&id=' + Number(archived);
  }
  if (shot.id === 'campaign-giving' && process.env.DNR_MANUAL_RESPONSE_JSON) {
    const {campaign} = JSON.parse(fs.readFileSync(process.env.DNR_MANUAL_RESPONSE_JSON));
    return 'audience.php?view=campaign-delivery&id=' + Number(campaign);
  }
  if (shot.id === 'report-builder' && fs.existsSync(path.join(work, 'fixture.json'))) {
    const {report} = JSON.parse(fs.readFileSync(path.join(work, 'fixture.json')));
    if (report) return 'audience.php?view=analytics&section=custom&report=' + encodeURIComponent(report);
  }
  if (shot.id === 'public-signup-background' && examples?.public_key) {
    return 'audience_collect_public.php?key=' + encodeURIComponent(examples.public_key);
  }
  if (shot.id === 'pending-form-tags' && examples?.contact_id) {
    return 'audience.php?view=contact&id=' + Number(examples.contact_id);
  }
  return shot.route;
}
fs.mkdirSync(path.join(output, 'screenshots'), { recursive: true });
fs.mkdirSync(path.join(work, 'states'), { recursive: true });
function totp() {
  const bits = [...credentials.totp_secret.toUpperCase().replace(/=+$/, '')].map(c => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2)));
  const counter = Buffer.alloc(8); counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = crypto.createHmac('sha1', key).update(counter).digest();
  return ((h.readUInt32BE(h[19] & 15) & 0x7fffffff) % 1000000).toString().padStart(6, '0');
}
(async () => {
  const browser = await chromium.launch({ headless: true, ...(process.env.CHROMIUM_EXECUTABLE ? { executablePath: process.env.CHROMIUM_EXECUTABLE } : {}), ...(process.env.DNR_MANUAL_SOFTWARE_WEBGL === '1' ? {args:['--use-gl=angle','--use-angle=swiftshader','--enable-unsafe-swiftshader','--enable-webgl','--ignore-gpu-blocklist']} : {}) });
  const session = path.join(work, 'session.json');
  const context = await browser.newContext({ ...(fs.existsSync(session) ? { storageState: session } : {}), viewport: { width: 1280, height: 1000 }, deviceScaleFactor, reducedMotion: 'reduce' });
  await context.route('**/*', route => {
    const request = route.request(), url = new URL(request.url());
    const publicMapTile = request.method() === 'GET' && url.origin === 'https://tile.openstreetmap.org' && /^\/\d+\/\d+\/\d+\.png$/.test(url.pathname);
    if (url.origin !== base && !['data:', 'blob:'].includes(url.protocol) && !publicMapTile) return route.abort();
    if (request.method() === 'POST' && !['login.php', 'verify_2fa.php', 'admin_elevation.php'].includes(url.pathname.split('/').pop())) {
      const body = request.postData() || '';
      const action = request.headers()['content-type']?.includes('multipart/form-data')
        ? body.match(/name="action"\r?\n\r?\n([^\r\n]+)/)?.[1]
        : new URLSearchParams(body).get('action');
      // Preview rendering is read-only; read/presence records affect only this fictional preview.
      if (!['design_preview', 'design_people', 'collection_preview', 'inbox_read', 'inbox_presence'].includes(action)) return route.abort('blockedbyclient');
    }
    return route.continue();
  });
  const page = await context.newPage(); page.setDefaultTimeout(30000);
  let pageErrors = [], browserLogs = []; page.on('pageerror', error => pageErrors.push(error.stack || error.message));
  page.on('console', message => { if (message.type() === 'error') browserLogs.push(message.text()); });
  page.on('requestfailed', request => browserLogs.push(request.method() + ' ' + request.url().split('?')[0] + ': ' + request.failure()?.errorText));
  await page.goto(base + '/dashboard.php', {waitUntil:'domcontentloaded',timeout:30000});
  if (page.url().includes('login.php')) {
    await page.locator('[name=username]').fill(credentials.username);
    await page.locator('[name=password]').fill(credentials.password);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    if (page.url().includes('verify_2fa.php')) {
      await page.locator('[name=authentication_code]').fill(totp());
      await page.getByRole('button', { name: 'Verify', exact: true }).click();
    }
    if (/login\.php|verify_2fa\.php/.test(page.url())) throw Error('Preview sign-in failed');
  }
  await context.storageState({ path: session });
  const touch = await context.newCDPSession(page);
  const failures = [];
  for (const shot of shots) {
    if (only && !only.includes(shot.id)) continue;
    try {
      pageErrors = []; browserLogs = [];
      await touch.send('Emulation.setTouchEmulationEnabled', {enabled: shot.id === 'mobile'});
      await page.setViewportSize(shot.viewport || { width: 1280, height: 1000 });
      await page.mouse.move(0,0);
      await page.evaluate(theme => {
        localStorage.setItem('theme', theme);
        // The dark-mode walkthrough collapses the rail. Start each example expanded.
        localStorage.removeItem('moed:audience:sidebar-collapsed');
      }, shot.theme || 'light');
      let response = await page.goto(base + '/' + captureRoute(shot), { waitUntil: 'networkidle' });
      // Hash-only navigation does not rerun the theme initializer.
      if (!response) response = await page.reload({ waitUntil: 'networkidle' });
      if ((response && response.status() !== 200) || /login\.php|verify_2fa\.php/.test(page.url())) throw Error('HTTP or authentication error: ' + response?.status());
      for (const action of shot.actions || []) {
        const locator = action.role ? page.getByRole(action.role, { name: action.name, exact: true }) : page.locator(action.selector);
        if (action.op === 'fill') await locator.fill(action.value);
        else if (action.op === 'select') await locator.selectOption(action.value);
        else if (action.op === 'check') await locator.check();
        else if (action.op === 'scroll' && action.offset !== undefined) {
          // Position the chart before hovering so scrolling cannot dismiss its tooltip.
          await locator.evaluate((el, offset) => { el.scrollIntoView({block:'start'}); window.scrollBy(0,-offset); }, action.offset);
        }
        else if (action.op === 'scroll') await locator.scrollIntoViewIfNeeded();
        else if (action.op === 'hover') await locator.hover();
        else await locator.click();
      }
      if (shot.focus) await page.locator(shot.focus).first().evaluate((element, offset) => { element.scrollIntoView({block:'start'}); window.scrollBy(0,-offset); }, shot.focus_offset_css ?? 90);
      if (shot.id === 'connection-notes-pinned') await page.locator('.is-pinned .notes-compact-title').waitFor({state:'visible'});
      if (shot.id === 'interaction-locations') await page.waitForTimeout(2500);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(200);
      if (shot.id === 'home') {
        const home = page.locator('#audience-sidebar [aria-label="Home"]');
        await page.locator('#' + await home.getAttribute('aria-describedby')).waitFor({state:'visible'});
      }
      if (shot.id === 'subsplash-activity') {
        await page.locator('.subsplash-api-plot g[data-issues^="1 failed"] rect:first-child').hover();
        await page.locator('.subsplash-api-tip').filter({hasText:'1 rate limited'}).waitFor({state:'visible'});
      }
      if (shot.id === 'designer' && await page.locator('.designer-block').count() === 0) throw Error('The email canvas did not render its blocks.');
      if (shot.id === 'mobile') {
        await page.locator('.phone-bar .phone-home').waitFor();
        const overlaps = await page.locator('.audience-count-pill').evaluateAll(pills => {
          const bounds = pills.map(pill => {
            const rect = pill.getBoundingClientRect(), style = getComputedStyle(pill);
            const extra = style.outlineStyle === 'none' ? 0 : parseFloat(style.outlineWidth) + Math.max(0, parseFloat(style.outlineOffset));
            return { left: rect.left - extra, right: rect.right + extra, top: rect.top - extra, bottom: rect.bottom + extra };
          });
          return bounds.some((a, i) => bounds.slice(i + 1).some(b => Math.min(a.right, b.right) > Math.max(a.left, b.left) + 1 && Math.min(a.bottom, b.bottom) > Math.max(a.top, b.top) + 1));
        });
        if (overlaps) throw Error('Connection count selection outlines overlap in the mobile figure.');
      }
      const body = await page.locator('body').innerText();
      fs.writeFileSync(path.join(work, 'states', shot.id + '.txt'), body);
      fs.writeFileSync(path.join(work, 'states', shot.id + '.html'), await page.content());
      fs.writeFileSync(path.join(work, 'states', shot.id + '-errors.json'), JSON.stringify(pageErrors));
      fs.writeFileSync(path.join(work, 'states', shot.id + '-console.json'), JSON.stringify(browserLogs));
      if (shot.id === 'public-signup-background' && (!/Community newsletter signup/i.test(body) || /signup is temporarily unavailable/i.test(body))) throw Error('Fictional published form did not render.');
      if (shot.id === 'pending-form-tags' && !(/Pending/i.test(body) && /Community newsletter/i.test(body))) throw Error('Pending signup and published form tag are required.');
      if (shot.id === 'interaction-locations' && /map could not be loaded/i.test(body)) throw Error('The live interaction map did not render; inspect its browser log.');
      if (pageErrors.length) throw Error('Browser error: ' + pageErrors.join('; '));
      if (/Fatal error:|Warning:.*\.php on line|Uncaught .*Error:/.test(body)) throw Error('Application error in rendered page: ' + body.slice(-1300));
      // Panels near the bottom of a page may reach the scroll limit before the requested offset.
      if (shot.frame_focus) {
        const box = await page.locator(shot.focus).first().boundingBox();
        const padding = 12;
        const clip = {x:Math.floor(box.x)-padding, y:Math.floor(box.y)-padding,
          width:Math.ceil(box.width)+2*padding, height:Math.ceil(box.height)+2*padding};
        if (clip.x < 0 || clip.y < 0 || clip.x+clip.width > page.viewportSize().width || clip.y+clip.height > page.viewportSize().height)
          throw Error('The complete panel must fit inside the capture viewport.');
        shot.clip = clip;
      }
      const file = 'screenshots/' + shot.id + '.png';
      const png = await page.screenshot({ type: 'png', scale: 'device', animations: 'disabled', ...(shot.clip ? { clip: shot.clip } : {}) });
      if (shot.web_example) await captureWebExample(page, shot.id, png);
      shot.file = file;
      shot.capture = captureMetadata(path.join(output, file), png, {
        source: 'Native browser PNG; no resizing or sharpening', device_scale_factor: deviceScaleFactor,
        viewport_css: page.viewportSize(), clip_css: shot.clip || null, theme: shot.theme || 'light',
        captured_at: new Intl.DateTimeFormat('en-CA', {timeZone:'America/Chicago', year:'numeric', month:'2-digit', day:'2-digit'}).format(new Date())
      });
      console.log('Captured ' + shot.id);
    } catch (error) {
      fs.writeFileSync(path.join(work, 'states', shot.id + '-failed.txt'), await page.locator('body').innerText().catch(() => ''));
      fs.writeFileSync(path.join(work, 'states', shot.id + '-failed.html'), await page.content().catch(() => ''));
      failures.push({ id: shot.id, error: error.message }); console.error('Failed ' + shot.id + ': ' + error.message);
    }
  }
  fs.writeFileSync(path.join(output, 'screenshots.json'), JSON.stringify(shots, null, 2) + '\n');
  fs.writeFileSync(path.join(work, 'capture-failures.json'), JSON.stringify(failures, null, 2));
  await browser.close();
  if (failures.length) process.exitCode = 1;
})().catch(error => { console.error(error.message); process.exitCode = 1; });
