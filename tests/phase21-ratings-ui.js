'use strict';

/**
 * Phase 21 SP2 — instructor rating moderation in a real browser (CDP).
 *
 * Requirements:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   chrome --headless=new --remote-debugging-port=9333
 *
 * Run: node tests/phase21-ratings-ui.js
 *
 * Staff actions are performed with real pointer clicks, then the result is
 * re-read from the admin tabs, the public instructor page and the student view.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase21-ratings-fixture.php');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase21-ratings');
const ADMIN = '/ar/admin/instructor-ratings';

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
    this.badResponses = [];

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
        this.errors.push('exception: ' + (exception.description || details.text || '')
          + (details.url ? ' @ ' + details.url + ':' + (details.lineNumber + 1) : ''));
      }

      if (message.method === 'Runtime.consoleAPICalled' && message.params.type === 'error') {
        this.errors.push('console: ' + message.params.args.map((arg) => arg.value || arg.description || '').join(' '));
      }

      if (message.method === 'Network.responseReceived') {
        const response = message.params.response || {};
        const url = String(response.url || '');
        if (response.status >= 400 && url.indexOf(BASE) === 0 && !/\/favicon\.ico$/.test(url)) {
          this.badResponses.push(response.status + ' ' + url.replace(BASE, ''));
        }
      }

      if (message.method === 'Network.loadingFailed') {
        if (message.params.canceled === true || message.params.type === 'XHR') {
          return;
        }
        this.badResponses.push('failed ' + String(message.params.errorText || 'load failed'));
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
    await sleep(400);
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

  async clearSession() {
    await this.send('Network.clearBrowserCookies');
    // The very first call can land on about:blank, where localStorage access
    // throws; cookies are what actually end the session.
    await this.evaluate("(function(){ try { localStorage.clear(); return true; } catch (e) { return true; } })()");
  }

  async login(email, password) {
    await this.clearSession();
    await this.navigate('/ar/login');
    const ready = await this.waitFor("document.querySelector('form.auth-form [name=email]') !== null");
    expect(ready, 'login form did not render');

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    expect(ok, 'login failed for ' + email);
    await sleep(450);
  }

  async bodyText() {
    return this.evaluate('document.body.innerText');
  }

  async tap(selector) {
    const box = await this.evaluate(`(function(){
      var el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return null;
      var r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) return null;
      return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2) };
    })()`);

    expect(box, 'no clickable box for ' + selector);

    for (const type of ['mousePressed', 'mouseReleased']) {
      await this.send('Input.dispatchMouseEvent', { type, x: box.x, y: box.y, button: 'left', clickCount: 1 });
    }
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
    env: {
      ...process.env,
      NV_CONFIG_FILE: path.join(__dirname, '..', 'config', 'config.test.php'),
      NV_PAYMENTS_MOCK: '1',
    },
  }).trim();
}

function readJsonOutput(output) {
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

async function assertNoOverflow(page, label) {
  const layout = await page.evaluate('(function(){ return { scrollWidth: document.documentElement.scrollWidth, innerWidth: (document.documentElement.clientWidth || window.innerWidth) }; })()');

  expect(
    layout.scrollWidth <= layout.innerWidth + 1,
    label + ' overflows horizontally: ' + layout.scrollWidth + ' > ' + layout.innerWidth
      + ' — ' + (await page.evaluate(`(function(){
        var width = (document.documentElement.clientWidth || window.innerWidth);
        return Array.from(document.querySelectorAll('body *')).map(function(el){
          var rect = el.getBoundingClientRect();
          return { name: el.tagName.toLowerCase() + '.' + String(el.className || '').split(' ').slice(0, 2).join('.'),
                   left: Math.round(rect.left), right: Math.round(rect.right), width: Math.round(rect.width) };
        }).filter(function(row){
          return row.width > 0 && (row.right > width + 1 || row.left < -1);
        }).slice(0, 6).map(function(row){ return row.name + '[' + row.left + '..' + row.right + ']'; }).join(', ');
      })()`))
  );

  return layout.innerWidth;
}

/** Reads the moderation row for the fixture rating, if it is on this page. */
async function rowState(page, ratingId) {
  return page.evaluate(`(function(){
    var form = document.querySelector('form[action$="/admin/instructor-ratings/${ratingId}/status"]');
    if (!form) return null;
    var row = form.closest('tr');
    var button = form.querySelector('button[type=submit]');
    var badge = row.querySelector('.badge-nv');
    var body = row.querySelector('.admin-review-body');
    return {
      action: button.textContent.trim(),
      status: form.querySelector('[name=status]').value,
      badge: badge ? badge.textContent.trim() : '',
      text: body ? body.textContent.trim() : '',
      buttonHeight: Math.round(button.getBoundingClientRect().height),
      rowWidth: Math.round(row.getBoundingClientRect().width),
    };
  })()`);
}

async function main() {
  const fixture = readJsonOutput(runFixture('create'));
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
  const { targetId } = await browserSend('Target.createTarget', { url: 'about:blank', browserContextId });
  const { sessionId } = await browserSend('Target.attachToTarget', { targetId, flatten: true });

  const page = new Session(socket, sessionId);
  await page.send('Page.enable');
  await page.send('Runtime.enable');
  await page.send('Network.enable');
  await page.viewport(1440, 900, false);

  await check('the moderation page is unreachable without a staff session', async () => {
    await page.clearSession();
    await page.navigate(ADMIN);

    const landed = await page.evaluate('(function(){ return { path: location.pathname, text: document.body.innerText }; })()');
    expect(landed.path.indexOf('/login') !== -1, 'a guest reached the moderation page: ' + landed.path);
    expect(landed.text.indexOf('تقييمات المدربين') === -1, 'staff copy leaked to the login screen');

    return 'guest redirected to ' + landed.path;
  });

  await check('staff land on the rating with both names and live tab counts', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(ADMIN);

    const text = await page.bodyText();
    expect(text.includes('تقييمات المدربين'), 'page heading missing');
    expect(text.includes('منى'), 'instructor name missing');
    expect(text.includes('سارة'), 'student name missing for staff');

    const nav = await page.evaluate(`(function(){
      var link = document.querySelector('.admin-subnav-link[href$="/admin/instructor-ratings"]');
      var tabs = Array.from(document.querySelectorAll('.admin-filter-tab')).map(function(a){
        return { label: a.textContent.replace(/\\s+/g, ' ').trim(), active: a.classList.contains('is-active') };
      });
      return { nav: link ? link.textContent.trim() : '', href: link ? link.getAttribute('href') : '', tabs: tabs };
    })()`);

    expect(nav.nav.includes('تقييمات المدربين'), 'nav link missing: ' + nav.nav);
    expect(nav.tabs.length === 3, 'expected three tabs, found ' + nav.tabs.length);
    expect(nav.tabs.some((tab) => tab.active && tab.label.includes('الكل')), 'the all tab is not active');

    const row = await rowState(page, fixture.rating_id);
    expect(row, 'the fixture rating is not listed');
    expect(row.text.includes('الشرح واضح'), 'row body wrong: ' + row.text);
    expect(row.action === 'إخفاء', 'a published rating should offer hiding, got: ' + row.action);
    expect(row.badge === 'منشور', 'badge wrong: ' + row.badge);
    expect(row.status === 'hidden', 'the form should post the opposite state');

    await page.shot('ratings-admin-1440');
    return 'row, names, nav and tab counts visible';
  });

  await check('the moderation table holds its shape from 320px to a desktop', async () => {
    const seen = [];

    for (const width of [320, 375, 390, 768, 1024, 1440]) {
      await page.viewport(width, 860, width <= 390);
      await page.navigate(ADMIN);
      await assertNoOverflow(page, 'moderation page @' + width);

      const geometry = await page.evaluate(`(function(){
        var form = document.querySelector('form[action$="/admin/instructor-ratings/${fixture.rating_id}/status"]');
        var table = document.querySelector('.admin-ratings-table');
        var wrap = table ? table.closest('.table-wrap') : null;
        var button = form.querySelector('button[type=submit]');
        return {
          present: !!form,
          tableInsideWrap: wrap ? table.getBoundingClientRect().right <= wrap.getBoundingClientRect().right + 1 : false,
          wrapScrollable: wrap ? wrap.scrollWidth >= wrap.clientWidth : false,
          buttonHeight: Math.round(button.getBoundingClientRect().height),
          buttonInside: button.getBoundingClientRect().right <= document.documentElement.clientWidth + 1,
        };
      })()`);

      expect(geometry.present, 'the row disappeared at ' + width + 'px');
      expect(geometry.tableInsideWrap, 'the table escapes its scroll wrapper at ' + width + 'px');
      expect(geometry.buttonInside, 'the action button falls outside the viewport at ' + width + 'px');

      if (width <= 390) {
        expect(geometry.buttonHeight >= 44, 'tap target is only ' + geometry.buttonHeight + 'px at ' + width + 'px');
      }

      seen.push(width);
    }

    await page.viewport(390, 844, true);
    await page.navigate(ADMIN);
    await page.shot('ratings-admin-390');
    return 'clean at ' + seen.join('/') + 'px';
  });

  await check('clicking hide locks the form, moves the row and updates the counts', async () => {
    await page.viewport(1200, 900, false);
    await page.navigate(ADMIN);

    const before = await page.evaluate(`(function(){
      var tabs = Array.from(document.querySelectorAll('.admin-filter-tab')).map(function(a){
        return a.textContent.replace(/\\s+/g, ' ').trim();
      });
      return tabs;
    })()`);

    const counter = before.find((label) => label.startsWith('الكل'));
    expect(counter, 'no count on the all tab: ' + JSON.stringify(before));

    const locked = await page.evaluate(`(function(){
      var form = document.querySelector('form[action$="/admin/instructor-ratings/${fixture.rating_id}/status"]');
      var button = form.querySelector('button[type=submit]');
      button.click();
      return { busy: form.getAttribute('data-busy'), aria: form.getAttribute('aria-busy'), disabled: button.disabled };
    })()`);

    expect(locked.busy === '1', 'the moderation form was not marked busy after a real click');
    expect(locked.disabled === true, 'the button stayed clickable after the click');

    const moved = await page.waitFor(`(function(){
      return document.body.innerText.indexOf('أُخفي التقييم') !== -1;
    })()`);
    expect(moved, 'no confirmation after hiding');

    const afterHide = await rowState(page, fixture.rating_id);
    expect(afterHide, 'the row vanished from the all tab');
    expect(afterHide.action === 'إظهار', 'the row should now offer restore: ' + afterHide.action);
    expect(afterHide.badge === 'مخفي', 'badge did not switch: ' + afterHide.badge);

    const counts = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('.admin-filter-tab')).map(function(a){
        return a.textContent.replace(/\\s+/g, ' ').trim();
      });
    })()`);

    const hiddenTab = counts.find((label) => label.includes('المخفي'));
    expect(hiddenTab && /1/.test(hiddenTab), 'hidden tab count did not move: ' + hiddenTab);
    expect(counter === counts.find((label) => label.startsWith('الكل')),
      'hiding must not remove the row from the all tab: ' + counts.join(' / '));

    await page.navigate(ADMIN + '?status=hidden');
    const filtered = await rowState(page, fixture.rating_id);
    expect(filtered && filtered.badge === 'مخفي', 'hidden tab does not list the row');

    await page.shot('ratings-hidden');
    return 'hidden, counted and still listed under all';
  });

  await check('the public instructor page drops the hidden rating', async () => {
    await page.clearSession();
    await page.navigate('/ar/instructors/' + fixture.instructor);

    const text = await page.bodyText();
    expect(text.indexOf('الشرح واضح لكن الأمثلة تحتاج تحديثًا') === -1, 'the hidden rating is still public');
    expect(text.includes('تقييم المدرب'), 'ratings section missing');

    await page.shot('ratings-public-hidden');
    return 'hidden rating absent for visitors';
  });

  await check('the student is told their rating is under review, not deleted', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/instructors/' + fixture.instructor);

    const view = await page.evaluate(`(function(){
      var note = document.querySelector('.instructor-rating-hidden-note');
      var area = document.querySelector('#instructor-rating-body');
      return { note: note ? note.textContent.trim() : '', prefilled: area ? area.value : '' };
    })()`);

    expect(view.note.includes('الإدارة راجعته وأخفته'), 'no hidden-state hint: ' + view.note);
    expect(view.prefilled.includes('الشرح واضح'), 'the student lost their own text: ' + view.prefilled);

    await page.shot('ratings-student-note');
    return 'hint shown, own text preserved';
  });

  await check('staff search filters the list and a symbol-only query shows the empty state', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(ADMIN);

    await page.evaluate(`(function(){
      var input = document.querySelector('#admin-ratings-q');
      input.value = 'لا يوجد أحد بهذا الاسم';
      return true;
    })()`);
    await page.tap('.admin-ratings-filters button[type=submit]');
    const empty = await page.waitFor("(function(){ return document.body.innerText.indexOf('لا توجد تقييمات مطابقة') !== -1; })()");
    expect(empty, 'the search did not reach the empty state');

    await page.navigate(ADMIN + '?q=' + encodeURIComponent('منى'));
    const searched = await page.evaluate(`(function(){
      var input = document.querySelector('#admin-ratings-q');
      return { value: input ? input.value : '', rows: document.querySelectorAll('.admin-ratings-table tbody tr').length };
    })()`);
    expect(searched.value === 'منى', 'the search box did not keep the term: ' + searched.value);
    expect(searched.rows >= 1, 'search by instructor name returned nothing');

    await page.navigate(ADMIN + '?q=' + encodeURIComponent('%'));
    const symbol = await page.evaluate("(function(){ return document.body.innerText.indexOf('لا توجد تقييمات مطابقة') !== -1; })()");
    expect(symbol, 'a bare wildcard search listed everything');

    return 'search scoped, term preserved, symbols safe';
  });

  await check('restoring publishes the rating to visitors again', async () => {
    await page.navigate(ADMIN + '?status=hidden');

    await page.tap(`form[action$="/admin/instructor-ratings/${fixture.rating_id}/status"] button[type=submit]`);
    const done = await page.waitFor("(function(){ return document.readyState === 'complete' && document.body.innerText.indexOf('أُظهر التقييم مرة أخرى') !== -1; })()");
    expect(done, 'restore produced no confirmation');

    // The form asked to return to the hidden tab, so the row must be gone there.
    const stale = await rowState(page, fixture.rating_id);
    expect(stale === null, 'the restored row is still listed under hidden');

    await page.navigate(ADMIN);
    const row = await rowState(page, fixture.rating_id);
    expect(row && row.badge === 'منشور', 'the row is not published again: ' + (row ? row.badge : 'missing'));
    await page.clearSession();
    await page.navigate('/ar/instructors/' + fixture.instructor);
    const text = await page.bodyText();
    expect(text.includes('الشرح واضح لكن الأمثلة تحتاج تحديثًا'), 'restored rating never came back to the public page');
    expect(text.includes('طالب/ة س'), 'public view should show only the initial');

    await page.shot('ratings-public-restored');
    return 'restored end to end';
  });

  await check('both themes keep the moderation table legible on a phone', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.viewport(390, 844, true);

    const probes = {};
    for (const theme of ['light', 'dark']) {
      await page.evaluate(`(function(){
        localStorage.setItem('nv-theme', ${JSON.stringify(theme)});
        document.documentElement.setAttribute('data-bs-theme', ${JSON.stringify(theme)});
        return true;
      })()`);
      await page.navigate(ADMIN + '?status=published');

      probes[theme] = await page.evaluate(`(function(){
        var badge = document.querySelector('.admin-ratings-table .badge-nv');
        var cell = document.querySelector('.admin-ratings-table tbody td');
        if (!badge || !cell) return null;
        return {
          badgeColor: getComputedStyle(badge).color,
          badgeBg: getComputedStyle(badge).backgroundColor,
          textColor: getComputedStyle(cell).color,
          dir: document.documentElement.dir,
        };
      })()`);

      expect(probes[theme], 'the moderation table vanished in ' + theme + ' theme');
      expect(probes[theme].dir === 'rtl', 'not RTL in ' + theme + ' theme');
      expect(probes[theme].badgeColor !== probes[theme].badgeBg, 'badge text matches its background in ' + theme);
      await page.shot('ratings-' + theme);
    }

    await page.viewport(1200, 900, false);
    return 'legible in light and dark at 390px';
  });

  await check('no console errors or failing same-origin requests across moderation screens', async () => {
    const before = { errors: page.errors.length, responses: page.badResponses.length };

    await page.clearSession();
    await page.navigate('/ar');
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(ADMIN);
    await page.navigate(ADMIN + '?status=published');
    await page.navigate(ADMIN + '?status=hidden');
    await page.navigate('/ar/instructors/' + fixture.instructor);
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/instructors/' + fixture.instructor);

    const errors = page.errors.slice(before.errors);
    const bad = page.badResponses.slice(before.responses);

    expect(errors.length === 0, 'console errors: ' + errors.slice(0, 4).join(' | '));
    expect(bad.length === 0, 'failed requests: ' + bad.slice(0, 6).join(' | '));

    return 'clean over guest, staff and student screens';
  });

  cleanupFixture();

  const failed = results.filter((row) => !row.ok).length;
  console.log('\n' + (results.length - failed) + '/' + results.length + ' moderation browser checks passed');

  socket.close();
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.log('[FATAL] ' + error.message);
  cleanupFixture();
  process.exit(1);
});
