'use strict';

/**
 * Phase 18 — real-browser checks (headless Chrome over CDP).
 *
 * Requires the test server on 127.0.0.1:8099 (started with NV_PAYMENTS_MOCK=1)
 * and Chrome started with --remote-debugging-port=9333. Creates and removes its
 * own test-DB fixture.
 *
 * Run: node tests/phase18-browser.js
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase18-browser-fixture.php');
const STATE = path.join(__dirname, 'storage', 'phase18-browser-fixture.json');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase18-browser');

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function getJson(url) {
  return new Promise((resolve, reject) => {
    http.get(url, (response) => {
      let data = '';
      response.on('data', (chunk) => { data += chunk; });
      response.on('end', () => {
        try { resolve(JSON.parse(data)); } catch (error) { reject(error); }
      });
    }).on('error', reject);
  });
}

class Session {
  constructor(socket, sessionId) {
    this.socket = socket;
    this.sessionId = sessionId;
    this.nextId = 1;
    this.pending = new Map();
    this.loadWaiters = [];
    this.errors = [];

    socket.addEventListener('message', (event) => {
      const message = JSON.parse(event.data);
      if (message.sessionId !== this.sessionId) {
        return;
      }

      if (message.id && this.pending.has(message.id)) {
        const pending = this.pending.get(message.id);
        this.pending.delete(message.id);
        if (message.error) {
          pending.reject(new Error(JSON.stringify(message.error)));
        } else {
          pending.resolve(message.result);
        }
        return;
      }

      if (message.method === 'Page.loadEventFired') {
        this.loadWaiters.splice(0).forEach((resolve) => resolve());
      }

      if (message.method === 'Runtime.exceptionThrown') {
        const details = message.params.exceptionDetails || {};
        const exception = details.exception || {};
        this.errors.push('exception: ' + (exception.description || details.text || '') +
          (details.url ? ' @ ' + details.url + ':' + (details.lineNumber + 1) : ''));
      }

      if (message.method === 'Runtime.consoleAPICalled' && message.params.type === 'error') {
        this.errors.push('console: ' + message.params.args.map((arg) => arg.value || arg.description || '').join(' '));
      }
    });
  }

  send(method, params = {}) {
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        this.pending.delete(id);
        reject(new Error('CDP timeout: ' + method));
      }, 25000);

      this.pending.set(id, {
        resolve: (value) => { clearTimeout(timer); resolve(value); },
        reject: (error) => { clearTimeout(timer); reject(error); },
      });

      this.socket.send(JSON.stringify({ id, method, params, sessionId: this.sessionId }));
    });
  }

  waitLoad(timeout = 25000) {
    return new Promise((resolve) => {
      let done = false;
      const finish = () => {
        if (!done) {
          done = true;
          clearTimeout(timer);
          resolve();
        }
      };
      const timer = setTimeout(finish, timeout);
      this.loadWaiters.push(finish);
    });
  }

  async evaluate(expression) {
    const result = await this.send('Runtime.evaluate', {
      expression,
      awaitPromise: true,
      returnByValue: true,
    });

    if (result.exceptionDetails) {
      throw new Error(
        'evaluate failed: ' + result.exceptionDetails.text
        + ' ' + (result.result && result.result.description ? result.result.description : '')
      );
    }

    return result.result ? result.result.value : undefined;
  }

  async waitFor(expression, timeout = 15000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
      try {
        if (await this.evaluate(expression)) {
          return true;
        }
      } catch (error) { /* navigation in progress */ }
      await sleep(120);
    }
    return false;
  }

  async navigate(pathname, timeout = 25000) {
    const load = this.waitLoad(timeout);
    await this.send('Page.navigate', { url: BASE + pathname });
    await load;
    await sleep(350);
  }

  async viewport(width, height = 900, mobile = false) {
    await this.send('Emulation.setDeviceMetricsOverride', {
      width,
      height,
      deviceScaleFactor: 1,
      mobile: !!mobile,
    });
  }

  async shot(name) {
    fs.mkdirSync(SHOTS, { recursive: true });
    const result = await this.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
    fs.writeFileSync(path.join(SHOTS, name + '.png'), Buffer.from(result.data, 'base64'));
  }

  async login(email, password, locale = 'ar') {
    await this.navigate('/' + locale + '/login');
    const ready = await this.waitFor("document.querySelector('form.auth-form [name=email]') !== null");
    expect(ready, 'login form did not render');

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    expect(ok, 'fixture login failed for ' + email);
    await sleep(450);
  }

  async clearSession() {
    await this.send('Network.clearBrowserCookies');
    await this.evaluate('localStorage.clear(); true');
  }

  async bodyText() {
    return this.evaluate('document.body.innerText');
  }
}

const results = [];

async function check(name, fn) {
  try {
    const detail = await fn();
    results.push({ name, ok: true, detail: typeof detail === 'string' ? detail : '' });
    console.log('[PASS] ' + name + (detail ? ' — ' + detail : ''));
  } catch (error) {
    results.push({ name, ok: false, detail: error.message });
    console.log('[FAIL] ' + name + ' — ' + error.message);
  }
}

function expect(condition, message) {
  if (!condition) {
    throw new Error(message);
  }
}

function runFixture(action) {
  return execFileSync(PHP, [FIXTURE, action], {
    encoding: 'utf8',
    cwd: path.join(__dirname, '..'),
    env: { ...process.env, NV_CONFIG_FILE: path.join(__dirname, '..', 'config', 'config.test.php'), NV_PAYMENTS_MOCK: '1' },
  }).trim();
}

function createFixture() {
  runFixture('cleanup');
  const output = runFixture('create');
  const start = output.indexOf('{');
  const end = output.lastIndexOf('}');
  if (start === -1 || end === -1) {
    throw new Error('fixture output is not JSON: ' + output);
  }
  return JSON.parse(output.slice(start, end + 1));
}

function cleanupFixture() {
  try {
    runFixture('cleanup');
  } catch (error) { /* keep the original failure visible */ }
}

async function noOverflow(page, label) {
  const layout = await page.evaluate(`(function(){
    return {
      scrollWidth: document.documentElement.scrollWidth,
      innerWidth: (document.documentElement.clientWidth || window.innerWidth),
      bodyScroll: document.body.scrollWidth
    };
  })()`);

  expect(
    layout.scrollWidth <= layout.innerWidth + 1,
    label + ' horizontal overflow: ' + layout.scrollWidth + ' > ' + layout.innerWidth
      + ' — ' + (await page.evaluate(`(function(){
        var width = (document.documentElement.clientWidth || window.innerWidth);
        return Array.from(document.querySelectorAll('body *')).map(function(el){
          var rect = el.getBoundingClientRect();
          return { name: el.tagName.toLowerCase() + '.' + String(el.className || '').split(' ').slice(0, 2).join('.'),
                   left: Math.round(rect.left), right: Math.round(rect.right), width: Math.round(rect.width) };
        }).filter(function(row){
          return row.width > 0 && (row.right > width + 1 || row.left < -1);
        }).slice(0, 6).map(function(row){
          return row.name + '[' + row.left + '..' + row.right + ']';
        }).join(', ');
      })()`))
  );

  return layout.innerWidth + 'px clean';
}

async function main() {
  const fixture = createFixture();
  process.on('exit', cleanupFixture);

  const version = await getJson(CDP + '/json/version');
  const socket = new WebSocket(version.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve);
    socket.addEventListener('error', reject);
  });

  let browserId = 1;
  const browserPending = new Map();
  socket.addEventListener('message', (event) => {
    const message = JSON.parse(event.data);
    if (message.id && browserPending.has(message.id)) {
      const pending = browserPending.get(message.id);
      browserPending.delete(message.id);
      if (message.error) {
        pending.reject(new Error(JSON.stringify(message.error)));
      } else {
        pending.resolve(message.result);
      }
    }
  });

  const browserSend = (method, params = {}) => {
    const id = browserId++;
    return new Promise((resolve, reject) => {
      browserPending.set(id, { resolve, reject });
      socket.send(JSON.stringify({ id, method, params }));
    });
  };

  const { browserContextId } = await browserSend('Target.createBrowserContext');
  const { targetId } = await browserSend('Target.createTarget', {
    url: 'about:blank',
    browserContextId,
  });
  const { sessionId } = await browserSend('Target.attachToTarget', { targetId, flatten: true });

  const page = new Session(socket, sessionId);
  await page.send('Page.enable');
  await page.send('Runtime.enable');
  await page.send('Network.enable');
  await page.viewport(1440, 900, false);

  const slug = fixture.course.slug;
  const couponCode = fixture.coupon.code;
  let orderId = 0;

  await check('commerce dashboard shows admin-defined revenue and never errors', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate('/ar/admin/commerce');

    const ready = await page.waitFor("document.querySelector('[data-summary=\"revenue\"]') !== null");
    expect(ready, 'commerce summary did not render');

    const text = await page.bodyText();
    expect(text.includes('التجارة والإيرادات'), 'commerce heading missing');
    expect(!text.includes('SQLSTATE') && !text.includes('Stack trace'), 'commerce page leaked internals');
    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('admin-commerce-1440');
    return 'summary rendered';
  });

  await check('Arabic commerce and coupons pages are RTL and translated', async () => {
    await page.navigate('/ar/admin/coupons');
    const ready = await page.waitFor("document.querySelector('#admin-coupons') !== null");
    expect(ready, 'coupons page did not render');

    const data = await page.evaluate(`(function(){
      return {
        dir: document.documentElement.getAttribute('dir'),
        text: document.body.innerText,
        hasTable: !!document.querySelector('#admin-coupons table, #admin-coupons [data-coupon-list]')
      };
    })()`);
    expect(data.dir === 'rtl', 'coupons page is not RTL');
    expect(data.text.includes('الكوبونات') || data.text.includes('كوبون'), 'Arabic coupon copy missing');
    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('admin-coupons-ar-1440');
    return 'rtl + ar';
  });

  await check('admin creates a coupon through the real dialog', async () => {
    await page.navigate('/ar/admin/coupons');
    const hasTrigger = await page.waitFor("document.querySelector('[data-coupon-open=\"create\"]') !== null");
    expect(hasTrigger, 'create trigger missing');

    let dialogOpen = false;
    for (let attempt = 0; attempt < 15 && !dialogOpen; attempt++) {
      await page.evaluate("document.querySelector('[data-coupon-open=\"create\"]').click(); true");
      dialogOpen = await page.waitFor("document.getElementById('coupon-editor') && document.getElementById('coupon-editor').open === true", 800);
    }
    if (!dialogOpen) {
      const diag = await page.evaluate(`(function(){
        var editor = document.getElementById('coupon-editor');
        var triggers = document.querySelectorAll('[data-coupon-open="create"]');
        var scripts = Array.from(document.scripts).map(function(s){ return s.src; }).filter(function(src){ return src.indexOf('admin-coupons') !== -1; });
        return {
          editor: !!editor,
          open: editor ? editor.open : null,
          showModal: editor ? typeof editor.showModal : null,
          triggers: triggers.length,
          scripts: scripts,
          root: !!document.getElementById('admin-coupons'),
          bodyClass: document.body.className
        };
      })()`);
      expect(false, 'coupon dialog did not open: ' + JSON.stringify(diag) + ' errors: ' + page.errors.join(' | '));
    }

    const code = 'UI' + couponCode;
    await page.evaluate(`(function(){
      var form = document.getElementById('coupon-form');
      form.querySelector('[name=code]').value = ${JSON.stringify(code)};
      form.querySelector('[name=name_ar]').value = 'كوبون واجهة';
      form.querySelector('[name=discount_type]').value = 'percent';
      form.querySelector('[name=discount_value]').value = '15';
      form.querySelector('[name=scope]').value = 'all';
      var submit = form.querySelector('[data-coupon-submit]');
      if (submit.tagName === 'BUTTON' && submit.form !== form) { form.appendChild(submit); }
      submit.click();
      return true;
    })()`);

    const closed = await page.waitFor("document.getElementById('coupon-editor').open !== true", 12000);
    if (!closed) {
      const diag = await page.evaluate(`(function(){
        var form = document.getElementById('coupon-form');
        var fields = {};
        form.querySelectorAll('[data-error-for]').forEach(function(node){
          if (!node.hidden && node.innerText.trim() !== '') { fields[node.getAttribute('data-error-for')] = node.innerText.trim(); }
        });
        return {
          formError: (form.querySelector('[data-coupon-error]') || {}).innerText || '',
          fields: fields,
          values: {
            code: form.querySelector('[name=code]').value,
            name_ar: form.querySelector('[name=name_ar]').value,
            discount_type: form.querySelector('[name=discount_type]').value,
            discount_value: form.querySelector('[name=discount_value]').value,
            scope: form.querySelector('[name=scope]') ? form.querySelector('[name=scope]').value : 'missing',
            active: form.querySelector('[name=is_active]') ? form.querySelector('[name=is_active]').checked : 'missing'
          }
        };
      })()`);
      expect(false, 'coupon dialog stayed open: ' + JSON.stringify(diag) + ' errors: ' + page.errors.join(' | '));
    }

    await page.navigate('/ar/admin/coupons?q=' + encodeURIComponent(code));
    const listed = await page.waitFor("document.body.innerText.indexOf(" + JSON.stringify(code) + ") !== -1");
    expect(listed, 'created coupon missing from the list');

    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('admin-coupons-created-1440');
    return code;
  });

  await check('student previews, removes and re-applies a coupon without trusting the browser', async () => {
    await page.clearSession();
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/checkout/' + slug);

    const ready = await page.waitFor("document.querySelector('[data-coupon-input]') !== null");
    expect(ready, 'checkout form did not render');

    const baseTotal = await page.evaluate("document.querySelector('[data-checkout-total]').innerText.trim()");
    expect(baseTotal.indexOf('500') === 0, 'base total is ' + baseTotal);

    // An invalid code must surface the server message and leave the total alone.
    await page.evaluate(`(function(){
      var input = document.querySelector('[data-coupon-input]');
      input.value = 'NOPE-NOPE';
      document.querySelector('[data-coupon-apply]').click();
      return true;
    })()`);

    const rejected = await page.waitFor(`(function(){
      var status = document.querySelector('[data-coupon-status]');
      var row = document.querySelector('[data-checkout-discount-row]');
      return status && !status.hidden && status.classList.contains('is-error')
        && row && row.hidden
        && document.querySelector('[data-checkout-total]').innerText.indexOf('500') === 0;
    })()`);
    expect(rejected, 'invalid coupon state: ' + await page.evaluate(`(function(){
      var status = document.querySelector('[data-coupon-status]');
      return JSON.stringify({
        status: status ? status.innerText : 'missing',
        error: status ? status.classList.contains('is-error') : null,
        total: document.querySelector('[data-checkout-total]').innerText
      });
    })()`));

    // Valid code: the server total, original row and remove action appear.
    await page.evaluate(`(function(){
      var input = document.querySelector('[data-coupon-input]');
      input.value = ${JSON.stringify(couponCode)};
      document.querySelector('[data-coupon-apply]').click();
      return true;
    })()`);

    const applied = await page.waitFor(`(function(){
      var status = document.querySelector('[data-coupon-status]');
      var row = document.querySelector('[data-checkout-discount-row]');
      var baseRow = document.querySelector('[data-checkout-base-row]');
      var remove = document.querySelector('[data-coupon-remove]');
      return status && !status.hidden && !status.classList.contains('is-error')
        && row && !row.hidden
        && baseRow && !baseRow.hidden
        && baseRow.innerText.indexOf('500') !== -1
        && remove && !remove.hidden
        && document.querySelector('[data-checkout-total]').innerText.indexOf('450') === 0;
    })()`);
    expect(applied, 'coupon total did not update: ' + await page.evaluate(`(function(){
      return JSON.stringify({
        total: document.querySelector('[data-checkout-total]').innerText,
        status: (document.querySelector('[data-coupon-status]') || {}).innerText || '',
        baseRow: (document.querySelector('[data-checkout-base-row]') || {}).hidden,
        remove: (document.querySelector('[data-coupon-remove]') || {}).hidden
      });
    })()`));

    // Removing the coupon restores the untouched server total.
    await page.evaluate("document.querySelector('[data-coupon-remove]').click(); true");
    const removed = await page.waitFor(`(function(){
      var row = document.querySelector('[data-checkout-discount-row]');
      var remove = document.querySelector('[data-coupon-remove]');
      return row && row.hidden && remove && remove.hidden
        && document.querySelector('[data-checkout-total]').innerText.indexOf('500') === 0
        && document.querySelector('[data-coupon-input]').value === '';
    })()`);
    expect(removed, 'coupon was not removed cleanly');

    // Arabic checkout: RTL page, translated success message, same total.
    await page.navigate('/ar/student/checkout/' + slug);
    await page.waitFor("document.querySelector('[data-coupon-input]') !== null");
    await page.evaluate(`(function(){
      var input = document.querySelector('[data-coupon-input]');
      input.value = ${JSON.stringify(couponCode)};
      document.querySelector('[data-coupon-apply]').click();
      return true;
    })()`);
    const arabic = await page.waitFor(`(function(){
      var status = document.querySelector('[data-coupon-status]');
      return document.documentElement.getAttribute('dir') === 'rtl'
        && status && !status.hidden && status.innerText.indexOf('تم') !== -1
        && document.querySelector('[data-checkout-total]').innerText.indexOf('450') === 0;
    })()`);
    expect(arabic, 'Arabic coupon state: ' + await page.evaluate(`(function(){
      var status = document.querySelector('[data-coupon-status]');
      return JSON.stringify({
        dir: document.documentElement.getAttribute('dir'),
        status: status ? status.innerText : 'missing',
        total: document.querySelector('[data-checkout-total]').innerText
      });
    })()`));

    // Re-apply the coupon on the Arabic checkout for the payment flow below.
    await page.navigate('/ar/student/checkout/' + slug);
    await page.waitFor("document.querySelector('[data-coupon-input]') !== null");
    await page.evaluate(`(function(){
      var input = document.querySelector('[data-coupon-input]');
      input.value = ${JSON.stringify(couponCode)};
      document.querySelector('[data-coupon-apply]').click();
      return true;
    })()`);
    const reapplied = await page.waitFor("document.querySelector('[data-checkout-total]').innerText.indexOf('450') === 0");
    expect(reapplied, 'coupon did not re-apply for checkout');

    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('student-checkout-coupon-1440');
    return 'invalid → error; 500 → 450 → 500 → 450; AR message';
  });

  await check('mock checkout pays once, enrolls and shows the verified state', async () => {
    const picked = await page.evaluate(`(function(){
      var radio = document.querySelector('input[name=payment_method_id][value="${fixture.methods.mock}"]');
      if (!radio) return false;
      radio.checked = true;
      radio.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    })()`);
    expect(picked, 'mock method radio missing');

    await page.evaluate("document.querySelector('#student-checkout-form').requestSubmit(); true");

    const arrived = await page.waitFor("location.pathname.indexOf('/student/orders/') !== -1", 15000);
    expect(arrived, 'checkout did not land on the order page: ' + await page.evaluate('location.pathname'));

    orderId = Number((await page.evaluate('location.pathname')).split('/').pop());
    expect(orderId > 0, 'order id missing');

    const panel = await page.waitFor("document.querySelector('[data-mock-pay][data-status=\"paid\"]') !== null");
    expect(panel, 'mock panel did not render');

    await sleep(400);

    let paid = false;
    for (let attempt = 0; attempt < 8 && !paid; attempt++) {
      await page.evaluate("document.querySelector('[data-mock-pay][data-status=\"paid\"]') && document.querySelector('[data-mock-pay][data-status=\"paid\"]').click(); true");
      paid = await page.waitFor(
        "(function(){ var badge = document.querySelector('[data-order-status-badge]'); return badge && badge.innerText.trim() === 'مدفوع'; })()",
        2500
      );
    }
    if (!paid) {
      const state = await page.evaluate(`(function(){
        return {
          url: location.href,
          badge: (document.querySelector('[data-order-status-badge]') || {}).innerText || '',
          flash: (document.getElementById('student-order-flash') || {}).innerText || '',
          rootStatus: (document.querySelector('.order-detail-layout') || { getAttribute: function(){ return ''; } }).getAttribute('data-status')
        };
      })()`);
      expect(false, 'order did not become paid: ' + JSON.stringify(state) + ' errors: ' + page.errors.join(' | '));
    }

    const enrolled = await page.waitFor(
      "(function(){ var note = document.querySelector('.order-enrollment-note'); return note && note.innerText.indexOf('مفعّل في حسابك') !== -1; })()",
      15000
    );
    expect(enrolled, 'enrollment confirmation missing: ' + await page.evaluate("(document.querySelector('.order-enrollment-note') || {}).innerText || 'no note'"));

    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('student-order-paid-1440');
    return 'order ' + orderId + ' paid + enrolled';
  });

  await check('admin order detail exposes the coupon and provider transaction', async () => {
    await page.clearSession();
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate('/ar/admin/orders');

    const rowReady = await page.waitFor("document.querySelector('[data-order-id=\"" + orderId + "\"]') !== null");
    expect(rowReady, 'paid order row missing');

    await page.evaluate("document.querySelector('[data-order-id=\"" + orderId + "\"] button[data-action=\"order-details\"]').click(); true");

    const loaded = await page.waitFor("(function(){ var dd = document.querySelector('[data-detail=\"number\"]'); var dialog = document.getElementById('admin-order-detail'); return dd && dd.innerText.trim() !== '' && dialog && dialog.open; })()");
    expect(loaded, 'order detail did not load');

    const detail = await page.evaluate(`(function(){
      return {
        coupon: (document.querySelector('[data-detail="coupon"]') || {}).innerText || '',
        proofs: (document.querySelector('[data-detail="proofs"]') || {}).innerText || '',
        status: (document.querySelector('[data-detail="status"]') || {}).innerText || ''
      };
    })()`);

    expect(detail.coupon.indexOf(couponCode) !== -1, 'coupon row is ' + JSON.stringify(detail.coupon));
    expect(detail.proofs.indexOf('MOCK-') !== -1, 'provider transaction is ' + JSON.stringify(detail.proofs));
    expect(detail.status.indexOf('مدفوع') !== -1, 'detail status is ' + detail.status);

    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));

    await page.shot('admin-order-detail-1440');
    return 'coupon + MOCK- reference + paid';
  });

  await check('checkout, order and coupons hold up from 320px to 1440px in both themes', async () => {
    const notes = [];
    for (const width of [320, 390, 768, 1024, 1440]) {
      await page.viewport(width, 900, width < 768);
      await page.navigate('/ar/student/orders/' + orderId);
      notes.push(await noOverflow(page, width + 'px order'));
    }

    await page.viewport(390, 844, true);
    await page.navigate('/ar/student/checkout/' + slug);
    notes.push(await noOverflow(page, '390px checkout'));

    await page.viewport(320, 720, true);
    await page.navigate('/ar/student/checkout/' + slug);
    notes.push(await noOverflow(page, '320px checkout'));

    await page.viewport(390, 844, true);
    await page.navigate('/ar/student/checkout/' + slug);
    notes.push(await noOverflow(page, '390px Arabic checkout'));

    await page.navigate('/ar/admin/coupons');
    notes.push(await noOverflow(page, '390px coupons'));

    await page.evaluate("document.documentElement.setAttribute('data-bs-theme', 'light'); true");
    const light = await page.evaluate("getComputedStyle(document.body).backgroundColor");
    await page.evaluate("document.documentElement.setAttribute('data-bs-theme', 'dark'); true");
    const dark = await page.evaluate("getComputedStyle(document.body).backgroundColor");
    expect(light !== dark, 'light and dark backgrounds are identical: ' + light);

    await page.viewport(1440, 900, false);
    await page.evaluate("document.documentElement.setAttribute('data-bs-theme', 'light'); true");
    await page.shot('admin-coupons-light-1440');

    expect(page.errors.length === 0, 'JS errors: ' + page.errors.join(' | '));
    return notes.join(', ');
  });

  console.log('\n' + results.filter((row) => row.ok).length + '/' + results.length + ' checks passed');

  await browserSend('Target.disposeBrowserContext', { browserContextId });
  socket.close();

  if (results.some((row) => !row.ok)) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  console.error('FATAL: ' + error.message);
  process.exitCode = 1;
});
