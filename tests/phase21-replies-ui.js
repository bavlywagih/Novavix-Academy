'use strict';

/**
 * Phase 21 — review replies in a real browser (headless Chrome over CDP).
 *
 * Requirements:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   chrome --headless=new --remote-debugging-port=9333
 *
 * Run: node tests/phase21-replies-ui.js
 *
 * Everything below drives the shipped forms against the test database: the
 * reply is written by clicking the real button, then re-read from the public
 * page, the admin table and the student notification centre.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase21-replies-fixture.php');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase21-replies');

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

  /** Real pointer click at the centre of a selector. */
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
  const layout = await page.evaluate(`(function(){
    return { scrollWidth: document.documentElement.scrollWidth, innerWidth: (document.documentElement.clientWidth || window.innerWidth) };
  })()`);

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

async function main() {
  const fixture = readJsonOutput(runFixture('create'));
  process.on('exit', cleanupFixture);

  const pageUrl = '/ar/courses/' + fixture.slug;
  const ownerReply = 'أضفنا خمسة تمارين جديدة في الوحدة الثالثة، شكرًا لملاحظتك.';
  const adminReply = 'راجعت الإدارة الملاحظة مع المدرّب وستُحدَّث الأمثلة هذا الأسبوع.';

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

  // ------------------------------------------------------------------ guest
  await check('a visitor reads the review but sees no reply controls', async () => {
    await page.navigate(pageUrl);
    const text = await page.bodyText();
    expect(text.includes('الشرح ممتاز لكن الأمثلة قليلة'), 'the published review is missing');
    expect(!text.includes('كتابة رد'), 'a reply editor leaked to guests');

    const boxes = await page.evaluate(`(function(){
      return { cards: document.querySelectorAll('.review-card').length,
               forms: document.querySelectorAll('.review-reply-form').length,
               styled: document.querySelectorAll('.review-card').length > 0
                 ? getComputedStyle(document.querySelector('.review-card')).borderTopWidth
                 : 'none' };
    })()`);

    expect(boxes.cards === 1, 'expected one review card, found ' + boxes.cards);
    expect(boxes.forms === 0, 'guest can edit replies: ' + boxes.forms);
    expect(boxes.styled !== '0px', 'review cards are unstyled (no border)');

    return 'review readable, editor hidden, cards styled';
  });

  // ------------------------------------------------------------------ owner
  await check('the course owner publishes a reply by clicking the real button', async () => {
    await page.login(fixture.emails.owner, fixture.password);
    await page.navigate(pageUrl + '#reviews');

    const has = await page.evaluate(`(function(){
      var form = document.querySelector('.review-reply-form');
      if (!form) return null;
      var box = form.getBoundingClientRect();
      var card = form.closest('.review-card').getBoundingClientRect();
      return { inside: box.left >= card.left - 1 && box.right <= card.right + 1,
               action: form.getAttribute('action') };
    })()`);

    expect(has, 'the owner got no reply form');
    expect(has.inside, 'the reply form escapes the review card');
    expect(has.action.indexOf('/reviews/' + fixture.review_id + '/reply') !== -1,
      'unexpected form action: ' + has.action);

    await page.evaluate(`(function(){
      var area = document.querySelector('.review-reply-form [name=body]');
      area.value = ${JSON.stringify(ownerReply)};
      area.dispatchEvent(new Event('input', { bubbles: true }));
      return true;
    })()`);

    const lock = await page.evaluate(`(function(){
      var form = document.querySelector('.review-reply-form');
      var button = form.querySelector('button[type=submit]');
      form.requestSubmit();
      return { busy: form.getAttribute('data-busy'), aria: form.getAttribute('aria-busy'), disabled: button.disabled };
    })()`);

    expect(lock.busy === '1', 'the reply form was not marked busy on submit');
    expect(lock.aria === 'true', 'aria-busy missing while the reply is being saved');
    expect(lock.disabled === true, 'the save button stayed clickable');

    const landed = await page.waitFor("location.pathname.indexOf('/login') === -1 && !!document.querySelector('.review-card')");
    expect(landed, 'the page did not come back after saving the reply');

    const shown = await page.evaluate(`(function(){
      var reply = document.querySelector('.review-reply');
      if (!reply) return null;
      var badge = reply.querySelector('.review-reply-badge');
      return { text: reply.innerText.trim(), badge: badge ? badge.textContent.trim() : '' };
    })()`);

    expect(shown, 'the saved reply is not rendered');
    expect(shown.text.includes(ownerReply), 'reply text missing from the page');
    expect(shown.badge === 'رد المدرّب', 'wrong badge: ' + shown.badge);

    await page.shot('owner-reply-1440');
    return 'saved, locked, rendered with the instructor badge';
  });

  await check('a second click cannot submit the reply twice', async () => {
    await page.navigate(pageUrl + '#reviews');

    const state = await page.evaluate(`(function(){
      var form = document.querySelector('.review-reply-form');
      var button = form.querySelector('button[type=submit]');
      form.requestSubmit();
      var first = { busy: form.getAttribute('data-busy'), disabled: button.disabled };
      form.requestSubmit();
      var second = { busy: form.getAttribute('data-busy'), disabled: button.disabled };
      return { first: first, second: second };
    })()`);

    expect(state.first.busy === '1' && state.first.disabled === true, 'first submit was not locked');
    expect(state.second.busy === '1' && state.second.disabled === true, 'the form unlocked between two submits');

    await page.waitFor("document.readyState === 'complete' && !!document.querySelector('.review-reply')");
    return 'double submit held';
  });

  // ------------------------------------------------------------- geometry
  await check('the reply block holds its shape on phones and tablets', async () => {
    const seen = [];

    for (const width of [320, 375, 390, 768, 1024, 1440]) {
      await page.viewport(width, 820, width <= 390);
      await page.navigate(pageUrl + '#reviews');
      await assertNoOverflow(page, 'course page @' + width);

      const metrics = await page.evaluate(`(function(){
        var card = document.querySelector('.review-card');
        var reply = card.querySelector('.review-reply');
        if (!card || !reply) return null;
        var c = card.getBoundingClientRect();
        var r = reply.getBoundingClientRect();
        var area = card.querySelector('.review-reply-form [name=body]');
        var field = area ? area.closest('form') : null;
        var button = card.querySelector('.review-reply-actions .btn');
        var style = getComputedStyle(reply);
        return {
          inside: r.left >= c.left - 1 && r.right <= c.right + 1,
          width: Math.round(r.width),
          scroll: reply.scrollWidth <= reply.clientWidth + 1,
          buttonHeight: button ? Math.round(button.getBoundingClientRect().height) : 0,
          areaWidth: field ? Math.round(field.getBoundingClientRect().width) : 0,
          radius: style.borderTopLeftRadius,
          accentSide: style.borderInlineStartWidth,
        };
      })()`);

      expect(metrics, 'the reply block vanished at ' + width + 'px');
      expect(metrics.inside, 'the reply escapes its card at ' + width + 'px');
      expect(metrics.scroll, 'the reply scrolls sideways at ' + width + 'px');
      expect(metrics.radius !== '0px', 'reply card lost its radius at ' + width + 'px');

      if (width <= 390) {
        expect(metrics.buttonHeight >= 44, 'reply button is only ' + metrics.buttonHeight + 'px at ' + width + 'px');
      }

      seen.push(width);
    }

    await page.viewport(390, 844, true);
    await page.navigate(pageUrl + '#reviews');
    await page.shot('reply-390');
    return 'clean at ' + seen.join('/') + 'px';
  });

  // ------------------------------------------------------------- rtl + theme
  await check('the reply sits on the reading side in RTL and keeps contrast in both themes', async () => {
    await page.viewport(1200, 900, false);

    const probes = {};
    for (const theme of ['light', 'dark']) {
      await page.evaluate(`(function(){
        localStorage.setItem('nv-theme', ${JSON.stringify(theme)});
        document.documentElement.setAttribute('data-bs-theme', ${JSON.stringify(theme)});
        return true;
      })()`);
      await page.navigate(pageUrl + '#reviews');

      probes[theme] = await page.evaluate(`(function(){
        var reply = document.querySelector('.review-reply');
        var style = getComputedStyle(reply);
        var rect = reply.getBoundingClientRect();
        var card = reply.closest('.review-card').getBoundingClientRect();
        return {
          dir: document.documentElement.dir || document.body.dir,
          startInset: Math.round(card.right - rect.right),
          endInset: Math.round(rect.left - card.left),
          color: style.color,
          background: style.backgroundColor,
          borderStart: style.borderInlineStartWidth + ' ' + style.borderInlineStartStyle,
        };
      })()`);
    }

    expect(probes.light.dir === 'rtl', 'page is not RTL: ' + probes.light.dir);
    expect(probes.light.borderStart.indexOf('3px') === 0, 'accent rule missing: ' + probes.light.borderStart);
    expect(probes.light.color !== probes.light.background, 'light theme: reply text matches its background');
    expect(probes.dark.color !== probes.dark.background, 'dark theme: reply text matches its background');

    return 'rtl accent + both themes legible';
  });

  // ------------------------------------------------------------- other staff
  await check('a different instructor cannot see or edit this reply', async () => {
    await page.login(fixture.emails.other, fixture.password);
    await page.navigate(pageUrl + '#reviews');

    const view = await page.evaluate(`(function(){
      return { forms: document.querySelectorAll('.review-reply-form').length,
               replies: document.querySelectorAll('.review-reply').length,
               text: (document.querySelector('.review-reply') || {}).innerText || '' };
    })()`);

    expect(view.replies === 1, 'the reply should stay visible: ' + view.replies);
    expect(view.forms === 0, 'a foreign instructor was offered an editor');
    expect(view.text.includes(ownerReply), 'the visible reply text drifted');

    return 'reply visible, editor hidden';
  });

  // ------------------------------------------------------------- admin
  await check('the admin table edits the reply and relabels it as an admin answer', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate('/ar/admin/reviews');

    const editor = await page.evaluate(`(function(){
      var area = document.querySelector('#admin-reply-${fixture.review_id}');
      var box = area ? area.closest('.admin-reply-editor') : null;
      if (!box) return null;
      return {
        prefilled: area.value,
        open: box.hasAttribute('open'),
        header: document.body.innerText.indexOf('رد الأكاديمية') !== -1,
        listed: box.closest('tr') ? box.closest('tr').innerText.indexOf('كورس اختبار الردود') !== -1 : false,
      };
    })()`);

    expect(editor, 'no reply editor for this review in the admin table');
    expect(editor.header, 'the reply column header is missing');
    expect(editor.listed, 'the fixture row is not in the admin table');
    expect(editor.open, 'the editor is collapsed although a reply exists');
    expect(editor.prefilled === ownerReply, 'the editor did not prefill the stored reply');

    await page.evaluate(`(function(){
      var area = document.querySelector('#admin-reply-${fixture.review_id}');
      area.value = ${JSON.stringify(adminReply)};
      area.dispatchEvent(new Event('input', { bubbles: true }));
      var form = area.closest('form');
      form.requestSubmit();
      return true;
    })()`);

    const back = await page.waitFor("location.pathname.indexOf('/admin/reviews') !== -1 && document.readyState === 'complete'");
    expect(back, 'the admin was not returned to the reviews table');

    await page.navigate(pageUrl + '#reviews');
    const publicView = await page.evaluate(`(function(){
      var reply = document.querySelector('.review-reply');
      return { text: reply.innerText, badge: reply.querySelector('.review-reply-badge').textContent.trim() };
    })()`);

    expect(publicView.text.includes(adminReply), 'the admin edit is missing from the course page');
    expect(publicView.badge === 'رد الإدارة', 'badge did not switch to the admin label: ' + publicView.badge);

    await page.shot('admin-reply-1200');
    return 'admin edit stored and labelled';
  });

  // ------------------------------------------------------------- student side
  await check('the student is notified and the link lands on the reviews block', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/notifications');

    const found = await page.evaluate(`(function(){
      var items = Array.from(document.querySelectorAll('.notification-item'));
      var hit = items.filter(function(el){ return el.innerText.indexOf('وصلك رد على تقييمك') !== -1; })[0];
      if (!hit) return null;
      var link = hit.querySelector('a.notification-action.is-primary');
      return { href: link ? link.getAttribute('href') : '', unread: hit.className.indexOf('is-unread') !== -1 };
    })()`);

    expect(found, 'no reply notification in the centre');
    expect(found.href.indexOf(fixture.slug) !== -1 && found.href.indexOf('#reviews') !== -1,
      'notification link is wrong: ' + found.href);

    await page.navigate(found.href.replace(/^https?:\/\/[^/]+/, ''));
    const landed = await page.evaluate(`(function(){
      return { hash: location.hash, reply: !!document.querySelector('.review-reply') };
    })()`);
    expect(landed.hash === '#reviews', 'the link did not land on the reviews block: ' + landed.hash);
    expect(landed.reply, 'the reply is missing after following the notification');

    return 'notified and linked';
  });

  // ------------------------------------------------------------- deletion
  await check('the owner removes the reply and the form returns to its empty state', async () => {
    await page.login(fixture.emails.owner, fixture.password);
    await page.navigate(pageUrl + '#reviews');

    const before = await page.evaluate(`(function(){
      return { replies: document.querySelectorAll('.review-reply').length,
               label: (document.querySelector('.review-reply-form [name=body]') || {}).value };
    })()`);
    expect(before.replies === 1, 'no reply to delete');
    expect(before.label === adminReply, 'the editor lost the admin text');

    const deleted = await page.evaluate(`(function(){
      var form = document.querySelector('.review-reply-delete');
      if (!form) return false;
      form.dataset.confirmed = '1';   /* the confirm dialog is verified in phase14 suites */
      form.requestSubmit();
      return true;
    })()`);
    expect(deleted, 'the delete form is missing for the owner');

    const gone = await page.waitFor("(function(){ return document.querySelectorAll('.review-reply').length === 0; })()");
    expect(gone, 'the reply is still rendered after deletion');

    const after = await page.evaluate(`(function(){
      var area = document.querySelector('.review-reply-form [name=body]');
      return { label: (document.querySelector('.review-reply-form label') || {}).textContent || '', value: area ? area.value : 'none' };
    })()`);
    expect(after.label.indexOf('كتابة رد') !== -1, 'the form did not return to write mode: ' + after.label);
    expect(after.value === '', 'the old reply text survived in the editor');

    await page.shot('reply-deleted');
    return 'reply removed end to end';
  });

  // ------------------------------------------------------------- diagnostics
  await check('no console errors or failing same-origin requests across the reply screens', async () => {
    const before = { errors: page.errors.length, responses: page.badResponses.length };

    await page.clearSession();
    await page.navigate('/ar');
    await page.navigate(pageUrl);
    await page.login(fixture.emails.owner, fixture.password);
    await page.navigate(pageUrl + '#reviews');
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate('/ar/admin/reviews');
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/notifications');
    await page.navigate(pageUrl + '#reviews');

    const errors = page.errors.slice(before.errors);
    const bad = page.badResponses.slice(before.responses);

    expect(errors.length === 0, 'console errors: ' + errors.slice(0, 4).join(' | '));
    expect(bad.length === 0, 'failed requests: ' + bad.slice(0, 6).join(' | '));

    return 'clean over guest, owner, admin and student screens';
  });

  cleanupFixture();

  const failed = results.filter((row) => !row.ok).length;
  console.log('\n' + (results.length - failed) + '/' + results.length + ' reply browser checks passed');

  socket.close();
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.log('[FATAL] ' + error.message);
  cleanupFixture();
  process.exit(1);
});
