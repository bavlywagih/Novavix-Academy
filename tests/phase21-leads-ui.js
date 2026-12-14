'use strict';

/**
 * Phase 21 SP3 — purchase enquiry notifications in a real browser (CDP).
 *
 * Requirements:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   chrome --headless=new --remote-debugging-port=9333
 *
 * Run: node tests/phase21-leads-ui.js
 *
 * A student sends the enquiry with a real click, staff move it with a real
 * click, and the student side is re-read from the notification centre and the
 * checkout page. Database effects are read through the fixture's inspect action.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase21-leads-fixture.php');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase21-leads');
const QUEUE = '/ar/admin/purchase-requests';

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

function runFixture(action, arg) {
  const args = [FIXTURE, action];
  if (arg !== undefined && arg !== null && arg !== '') {
    args.push(String(arg));
  }

  return execFileSync(PHP, args, {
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

const inspect = (id) => readJsonOutput(runFixture('inspect', id));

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

/** Snapshot of the checkout enquiry surface. */
async function checkoutState(page, slug) {
  return page.evaluate(`(function(){
    var form = document.querySelector('form.checkout-request-form');
    var pending = document.querySelector('.checkout-request-pending');
    var button = form ? form.querySelector('button[type=submit]') : null;
    return {
      form: !!form,
      guarded: form ? (form.className.indexOf('checkout-request-form') !== -1) : false,
      pending: pending ? { cls: pending.className, text: pending.textContent.replace(/\\s+/g, ' ').trim(),
                           date: (pending.querySelector('.checkout-request-date') || {}).textContent || '' } : null,
      buttonHeight: button ? Math.round(button.getBoundingClientRect().height) : 0,
      phoneWidth: form ? Math.round(form.querySelector('[name=phone]').getBoundingClientRect().width) : 0,
    };
  })()`);
}

/** Everything staff can see and do about one enquiry row. */
async function leadRow(page, id) {
  return page.evaluate(`(function(){
    var row = document.getElementById('purchase-${id}');
    if (!row) return null;
    var form = row.querySelector('form');
    var select = form ? form.querySelector('select[name=status]') : null;
    var note = form ? form.querySelector('[name=admin_note]') : null;
    var button = form ? form.querySelector('button[type=submit]') : null;
    var tabs = Array.from(document.querySelectorAll('.admin-filter-tab')).map(function(a){
      return a.textContent.replace(/\\s+/g, ' ').trim();
    });
    var badge = document.querySelector('.admin-subnav-count');
    return {
      phone: (row.querySelector('td:nth-child(3)') || {}).textContent || '',
      note: (row.querySelector('.admin-purchase-note') || {}).textContent || '',
      student: (row.querySelector('td:nth-child(1) strong') || {}).textContent || '',
      status: select ? select.value : '',
      adminNote: note ? note.value : '',
      guarded: form ? form.hasAttribute('data-guard-submit') : false,
      buttonHeight: button ? Math.round(button.getBoundingClientRect().height) : 0,
      tabs: tabs,
      badge: badge ? badge.textContent.trim() : '',
      navHref: badge ? badge.closest('a').getAttribute('href') : '',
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

  const CHECKOUT = '/ar/student/checkout/' + fixture.slug;
  let leadId = 0;
  let secondLeadId = 0;

  await check('the checkout enquiry and the staff queue are closed to guests', async () => {
    await page.clearSession();
    await page.navigate(CHECKOUT);
    const landed = await page.evaluate('(function(){ return { path: location.pathname, text: document.body.innerText }; })()');
    expect(landed.path.indexOf('/login') !== -1, 'a guest reached checkout: ' + landed.path);

    await page.navigate(QUEUE);
    const staff = await page.evaluate('(function(){ return { path: location.pathname, text: document.body.innerText }; })()');
    expect(staff.path.indexOf('/login') !== -1, 'a guest reached the staff queue: ' + staff.path);
    expect(staff.text.indexOf('طلبات الشراء') === -1, 'staff copy leaked to the login screen');

    return 'guest sent to login on both surfaces';
  });

  await check('a paid course without live payment methods offers the enquiry form', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate(CHECKOUT);

    const state = await checkoutState(page, fixture.slug);
    expect(state.form, 'the enquiry form is missing');
    expect(state.pending === null, 'a pending panel appeared before any enquiry');

    const text = await page.bodyText();
    expect(text.includes('لا توجد'), 'no explanation for the missing methods: ' + text.slice(0, 120));
    expect(text.includes('إرسال طلب الشراء'), 'submit label missing');

    await page.viewport(390, 844, true);
    await page.navigate(CHECKOUT);
    const phone = await checkoutState(page, fixture.slug);
    expect(phone.buttonHeight >= 44, 'submit tap target is only ' + phone.buttonHeight + 'px on a phone');
    expect(phone.phoneWidth > 200, 'phone field is unusably narrow on a phone: ' + phone.phoneWidth);

    await page.shot('leads-checkout-form-390');
    await page.viewport(1440, 900, false);
    return 'form offered with a 44px submit on a phone';
  });

  await check('a real click sends the enquiry, locks the form and reaches staff', async () => {
    await page.navigate(CHECKOUT);

    const filled = await page.evaluate(`(function(){
      var form = document.querySelector('form.checkout-request-form');
      form.querySelector('[name=phone]').value = '01012345678';
      form.querySelector('[name=note]').value = 'أفضل التحويل البنكي';
      var button = form.querySelector('button[type=submit]');
      button.click();
      return { busy: form.getAttribute('data-busy'), aria: form.getAttribute('aria-busy'), disabled: button.disabled };
    })()`);

    expect(filled.busy === '1', 'the enquiry form was not locked in the click tick: ' + JSON.stringify(filled));
    expect(filled.disabled === true, 'the submit button stayed clickable');

    const landed = await page.waitFor("(function(){ return document.body.innerText.indexOf('تم إرسال طلبك') !== -1 || document.querySelector('.checkout-request-pending') !== null; })()");
    expect(landed, 'no confirmation after the enquiry was sent');

    const db = inspect();
    expect(db.total === 1, 'expected one stored enquiry, found ' + db.total);
    leadId = Number((db.request || {}).id || 0);
    expect(leadId > 0, 'fixture inspect did not report the enquiry id');

    const after = await checkoutState(page, fixture.slug);
    expect(after.pending, 'the pending panel is missing after sending');
    expect(after.pending.text.includes('قيد المتابعة'), 'wrong pending wording: ' + after.pending.text);
    expect(after.pending.date.length >= 8, 'the pending panel does not show when it was sent: ' + JSON.stringify(after.pending));

    // Database truth: both staff members were told, nobody else was.
    expect(db.admin === 1, 'admin1 notifications: ' + db.admin);
    expect(db.admin2 === 1, 'admin2 notifications: ' + db.admin2);
    expect(db.instructor === 0, 'the instructor was notified about a lead');
    expect(db.student_lead === 0, 'the student received the staff copy');

    await page.shot('leads-pending');
    return 'row ' + leadId + ' stored, locked, and reported to ' + db.admin + '+1 staff';
  });

  await check('a double click cannot create a second enquiry', async () => {
    await page.login(fixture.emails.other, fixture.password);
    await page.navigate(CHECKOUT);

    const twice = await page.evaluate(`(function(){
      var form = document.querySelector('form.checkout-request-form');
      form.querySelector('[name=phone]').value = '01098765432';
      var button = form.querySelector('button[type=submit]');
      button.click();
      button.click();
      return { busy: form.getAttribute('data-busy'), disabled: button.disabled };
    })()`);

    expect(twice.busy === '1', 'the guard did not arm on the first click');

    const settled = await page.waitFor("(function(){ return document.readyState === 'complete' && location.pathname.indexOf('checkout') !== -1; })()");
    expect(settled, 'the second student never landed back on checkout');

    const db = inspect();
    expect(db.total === 2, 'expected two enquiries (one per student), found ' + db.total);
    secondLeadId = Number((db.request || {}).id || 0);
    expect(secondLeadId > 0 && secondLeadId !== leadId, 'the second lead was not recorded');

    const text = await page.bodyText();
    expect(text.includes('قيد المتابعة') || text.includes('تم إرسال طلبك'), 'the second student saw no confirmation');

    return 'two students, two rows, no duplicate from the double click';
  });

  await check('staff see the leads, the badge count and a deep link to the row', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(QUEUE + '?status=new');

    const row = await leadRow(page, leadId);
    expect(row, 'the enquiry row is missing from the new tab');
    expect(row.phone.includes('01012345678'), 'phone missing: ' + row.phone);
    expect(row.note.includes('التحويل البنكي'), 'note missing: ' + row.note);
    expect(row.student.includes('سارة'), 'student name missing: ' + row.student);
    expect(row.guarded, 'the staff form is not double-submit guarded');
    expect(row.status === 'new', 'the select does not show the current status: ' + row.status);

    expect(Number(row.badge) >= 2, 'sidebar badge shows ' + row.badge);
    expect(row.navHref.indexOf('status=new') !== -1, 'the badge does not open the new tab: ' + row.navHref);

    const tabs = row.tabs.join(' / ');
    expect(/جديد\s*2/.test(row.tabs[0] || ''), 'the new tab count is wrong: ' + tabs);


    const bell = await page.evaluate("(function(){ return document.querySelector('.header-bell') !== null; })()");
    expect(bell, 'no notification bell in the site header');

    await page.navigate('/ar/student/notifications');
    const noticeText = await page.bodyText();
    expect(noticeText.includes('طلب شراء جديد'), 'staff notification is not in the centre');

    const link = await page.evaluate(`(function(){
      var items = Array.from(document.querySelectorAll('.notification-item a, .notification-item [data-notification-url], .notification-item'));
      var hit = items.find(function(el){ return el.textContent.indexOf('طلب شراء جديد') !== -1; });
      if (!hit) return '';
      var anchor = hit.matches('a') ? hit : hit.querySelector('a');
      return anchor ? anchor.getAttribute('href') : '';
    })()`);
    // The centre lists newest-first, so the newest lead may be the other
    // student's; what matters is that the link lands on one of our rows.
    const anchored = /#purchase-(\d+)$/.exec(String(link));
    expect(anchored, 'staff notification does not deep link to a row: ' + link);
    expect([leadId, secondLeadId].includes(Number(anchored[1])), 'the notification anchors an unrelated lead: ' + link);
    expect(String(link).indexOf('status=new') !== -1, 'the notification does not open the new tab: ' + link);

    await page.navigate(QUEUE + '?status=new#purchase-' + secondLeadId);
    const highlighted = await page.evaluate(`(function(){
      var row = document.getElementById('purchase-${secondLeadId}');
      return row ? getComputedStyle(row).backgroundColor : '';
    })()`);
    expect(highlighted, 'jumping to the anchor lost the row');

    await page.shot('leads-queue-1440');
    return 'queue, badge and deep link all work';
  });

  await check('staff moving the lead to contacted tells the student once', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(QUEUE + '?status=new');

    const picked = await page.evaluate(`(function(){
      var row = document.getElementById('purchase-${leadId}');
      var form = row.querySelector('form');
      form.querySelector('select[name=status]').value = 'contacted';
      form.querySelector('[name=admin_note]').value = 'اتصلنا بها، ستدفع تحويلًا.';
      var button = form.querySelector('button[type=submit]');
      button.click();
      return { busy: form.getAttribute('data-busy'), disabled: button.disabled };
    })()`);

    expect(picked.busy === '1', 'the staff form was not locked on submit');
    expect(picked.disabled === true, 'the staff button stayed clickable');

    const done = await page.waitFor("(function(){ return document.body.innerText.indexOf('تم تحديث طلب الشراء') !== -1; })()");
    expect(done, 'no confirmation for the staff decision');

    const db = inspect(leadId);
    expect((db.request || {}).status === 'contacted', 'the row is not contacted in the database: ' + JSON.stringify(db.request));
    expect(db.student === 1, 'the student has ' + db.student + ' update notifications');
    expect(Number(db.admin) >= 2, 'the second lead should still be reported to staff: ' + db.admin);

    await page.navigate(QUEUE + '?status=new');
    const gone = await leadRow(page, leadId);
    expect(gone === null, 'the moved lead is still listed under new');

    await page.navigate(QUEUE + '?status=contacted');
    const moved = await leadRow(page, leadId);
    expect(moved, 'the contacted tab does not list the lead');
    expect(moved.status === 'contacted', 'the select did not keep the decision: ' + moved.status);
    expect(moved.adminNote.includes('اتصلنا بها'), 'the internal note was lost: ' + moved.adminNote);

    await page.shot('leads-contacted-tab');
    return 'contacted, recounted and told to the student';
  });

  await check('the student sees the update in the centre and on checkout', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/notifications');

    const centre = await page.evaluate(`(function(){
      var items = Array.from(document.querySelectorAll('.notification-item'));
      var hit = items.find(function(el){ return el.textContent.indexOf('تحديث طلب الشراء') !== -1; });
      return { found: !!hit, total: items.length, text: hit ? hit.textContent.replace(/\\s+/g, ' ').trim() : '' };
    })()`);
    expect(centre.found, 'the student notification is not listed: ' + centre.total + ' items');
    expect(centre.text.includes('كورس تنبيهات الطلبات'), 'notification missing the course: ' + centre.text);

    await page.navigate(CHECKOUT);
    const state = await checkoutState(page, fixture.slug);
    expect(state.pending && state.pending.cls.indexOf('is-contacted') !== -1, 'checkout does not show the contacted stage: ' + JSON.stringify(state.pending));
    expect(state.pending.text.includes('تابع فريق الأكاديمية'), 'contacted wording missing: ' + state.pending.text);

    await page.shot('leads-student-contacted');
    return 'one student notification, stage visible on checkout';
  });

  await check('the other student is untouched by that decision', async () => {
    await page.login(fixture.emails.other, fixture.password);
    await page.navigate('/ar/student/notifications');

    const mine = await page.bodyText();
    expect(mine.indexOf('تحديث طلب الشراء') === -1, 'the other student was told about someone else’s lead');

    await page.navigate(CHECKOUT);
    const state = await checkoutState(page, fixture.slug);
    expect(state.pending && state.pending.cls.indexOf('is-contacted') === -1, 'the other lead was marked contacted too');

    await page.login(fixture.emails.inst, fixture.password);
    await page.navigate('/ar/student/notifications');
    const teacher = await page.bodyText();
    expect(teacher.indexOf('طلب شراء') === -1, 'the instructor can see lead notifications');

    return 'leads stay private to the student and staff';
  });

  await check('closing the lead notifies again and frees the form', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(QUEUE + '?status=contacted');

    const closed = await page.evaluate(`(function(){
      var row = document.getElementById('purchase-${leadId}');
      var form = row.querySelector('form');
      form.querySelector('select[name=status]').value = 'closed';
      form.querySelector('button[type=submit]').click();
      return form.getAttribute('data-busy');
    })()`);
    expect(closed === '1', 'closing did not lock the staff form');

    const done = await page.waitFor("(function(){ return document.body.innerText.indexOf('تم تحديث طلب الشراء') !== -1; })()");
    expect(done, 'closing produced no confirmation');

    const db = inspect(leadId);
    expect((db.request || {}).status === 'closed', 'the lead is not closed: ' + JSON.stringify(db.request));
    expect(db.student === 2, 'expected two student updates after closing, got ' + db.student);

    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/notifications');
    const centre = await page.bodyText();
    expect(centre.includes('أُغلق طلب الشراء'), 'the closing notification is missing');

    await page.navigate(CHECKOUT);
    const state = await checkoutState(page, fixture.slug);
    expect(state.form && state.pending === null, 'a closed lead still blocks the form');

    await page.shot('leads-form-freed');
    return 'closed, notified twice and the student can ask again';
  });

  await check('the queue and the checkout panel hold their shape from 320px up', async () => {
    const seen = [];
    const problems = [];

    /** Viewport + box geometry, so a failure says which container escapes. */
    const probe = (selector, wrapSelector) => page.evaluate(`(function(){
      var el = document.querySelector(${JSON.stringify(selector)});
      if (el && ${JSON.stringify(wrapSelector || '')}) { el = el.closest(${JSON.stringify(wrapSelector)}) || el; }
      if (!el) return null;
      var box = el.getBoundingClientRect();
      var clipper = '';
      for (var node = el.parentElement; node && node !== document.body; node = node.parentElement) {
        var ox = getComputedStyle(node).overflowX;
        if (ox !== 'visible') { clipper = node.tagName.toLowerCase() + '.' + String(node.className || '').split(' ')[0] + ':' + ox; break; }
      }
      return {
        left: Math.round(box.left), right: Math.round(box.right), width: Math.round(box.width),
        view: document.documentElement.clientWidth, inner: (document.documentElement.clientWidth || window.innerWidth),
        docScroll: document.documentElement.scrollWidth,
        scrollable: el.scrollWidth > el.clientWidth ? el.scrollWidth + '>' + el.clientWidth : '',
        clipper: clipper,
      };
    })()`);

    for (const width of [320, 375, 390, 768, 1024, 1440]) {
      await page.viewport(width, 860, width <= 390);

      await page.login(fixture.emails.admin, fixture.password);
      await page.navigate(QUEUE + '?status=new');
      await assertNoOverflow(page, 'queue @' + width);

      const staff = await page.evaluate(`(function(){
        var table = document.querySelector('.admin-purchase-table');
        var wrap = table ? table.closest('.admin-table-wrap') : null;
        var row = document.getElementById('purchase-${secondLeadId}');
        var button = row ? row.querySelector('form button[type=submit]') : null;
        var badge = document.querySelector('.admin-subnav-count');
        if (!table || !wrap || !row || !button) return null;
        return {
          buttonHeight: Math.round(button.getBoundingClientRect().height),
          badgeShape: badge ? badge.offsetHeight : 0,
          badgeText: badge ? badge.textContent.trim() : '',
        };
      })()`);
      const wrapBox = await probe('.admin-purchase-table', '.admin-table-wrap');

      expect(staff && wrapBox, 'the lead row disappeared from the queue at ' + width + 'px');

      if (wrapBox.right > Math.max(wrapBox.view, wrapBox.inner) + 1) {
        problems.push('queue wrapper @' + width + 'px escapes the viewport: right=' + wrapBox.right
          + ' view=' + wrapBox.view + ' inner=' + wrapBox.inner + ' doc=' + wrapBox.docScroll
          + ' box=' + wrapBox.left + '..' + wrapBox.right + ' clips=' + (wrapBox.clipper || 'none')
          + ' scrolls=' + (wrapBox.scrollable || 'no'));
      }
      if (!(staff.badgeShape > 0 && Number(staff.badgeText) >= 1)) {
        problems.push('sidebar badge missing @' + width + 'px: ' + staff.badgeShape + '/' + (staff.badgeText || 'empty'));
      }
      if (width <= 390 && staff.buttonHeight < 44) {
        problems.push('staff update button is only ' + staff.buttonHeight + 'px at ' + width + 'px');
      }

      await page.login(fixture.emails.other, fixture.password);
      await page.navigate(CHECKOUT);
      await assertNoOverflow(page, 'checkout @' + width);

      const pendingBox = await probe('.checkout-request-pending');
      const geometry = await page.evaluate(`(function(){
        var pending = document.querySelector('.checkout-request-pending');
        var form = document.querySelector('form.checkout-request-form');
        var phone = form ? form.querySelector('[name=phone]') : null;
        return {
          hasPending: !!pending,
          pendingText: pending ? pending.textContent.replace(/\\s+/g, ' ').trim() : '',
          phoneHeight: phone ? Math.round(phone.getBoundingClientRect().height) : 0,
        };
      })()`);

      if (!geometry.hasPending || !pendingBox) {
        problems.push('the pending panel disappeared at ' + width + 'px');
      } else if (pendingBox.right > Math.max(pendingBox.view, pendingBox.inner) + 1) {
        problems.push('pending panel @' + width + 'px escapes the viewport: right=' + pendingBox.right
          + ' view=' + pendingBox.view + ' inner=' + pendingBox.inner
          + ' box=' + pendingBox.left + '..' + pendingBox.right + ' clips=' + (pendingBox.clipper || 'none'));
      }
      if (String(geometry.pendingText).trim().length <= 20) {
        problems.push('the pending panel lost its wording at ' + width + 'px');
      }
      if (width <= 390 && geometry.phoneHeight > 0 && geometry.phoneHeight < 40) {
        problems.push('the phone input is only ' + geometry.phoneHeight + 'px tall at ' + width + 'px');
      }

      // The student whose lead was closed gets the form back; check the live
      // controls at the same width instead of only the pending panel.
      await page.login(fixture.emails.student, fixture.password);
      await page.navigate(CHECKOUT);
      await assertNoOverflow(page, 'checkout form @' + width);

      const formBox = await page.evaluate(`(function(){
        var form = document.querySelector('form.checkout-request-form');
        var phone = form ? form.querySelector('[name=phone]') : null;
        var submit = form ? form.querySelector('button[type=submit]') : null;
        if (!form || !phone || !submit) return null;
        var rect = form.getBoundingClientRect();
        return {
          right: Math.round(rect.right),
          view: document.documentElement.clientWidth,
          phoneHeight: Math.round(phone.getBoundingClientRect().height),
          phoneWidth: Math.round(phone.getBoundingClientRect().width),
          submitHeight: Math.round(submit.getBoundingClientRect().height),
          closedHint: String((document.querySelector('.checkout-request-pending') || {}).textContent || ''),
        };
      })()`);

      if (!formBox) {
        problems.push('a closed lead does not free the enquiry form at ' + width + 'px');
      } else {
        if (formBox.right > formBox.view + 1) {
          problems.push('enquiry form @' + width + 'px escapes the viewport: right=' + formBox.right + ' view=' + formBox.view);
        }
        if (width <= 390 && Math.min(formBox.phoneHeight, formBox.submitHeight) < 40) {
          problems.push('form controls are ' + formBox.phoneHeight + '/' + formBox.submitHeight + 'px tall at ' + width + 'px');
        }
        if (formBox.phoneWidth < 180) {
          problems.push('the phone field is only ' + formBox.phoneWidth + 'px wide at ' + width + 'px');
        }
      }

      seen.push(width);
    }

    await page.viewport(390, 844, true);
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(QUEUE + '?status=new');
    const mobileRow = await leadRow(page, secondLeadId);
    expect(mobileRow && mobileRow.buttonHeight >= 44, 'staff controls are too small on a phone: ' + (mobileRow ? mobileRow.buttonHeight : 'missing'));
    await page.shot('leads-queue-390');
    await page.viewport(1440, 900, false);

    expect(problems.length === 0, problems.join(' | '));

    return 'clean at ' + seen.join('/') + 'px';
  });

  await check('both themes keep the lead surfaces legible on a phone', async () => {
    const probes = {};

    for (const theme of ['light', 'dark']) {
      await page.login(fixture.emails.admin, fixture.password);
      await page.viewport(390, 844, true);

      const checked = await page.evaluate(`(function(){ return document.documentElement.getAttribute('data-bs-theme'); })()`);
      if (checked !== theme) {
        await page.evaluate(`(function(){
          localStorage.setItem('nv-theme', ${JSON.stringify(theme)});
          document.documentElement.setAttribute('data-bs-theme', ${JSON.stringify(theme)});
          return true;
        })()`);
      }
      await page.navigate(QUEUE + '?status=new');

      probes[theme] = await page.evaluate(`(function(){
        var badge = document.querySelector('.admin-subnav-count');
        var row = document.getElementById('purchase-${secondLeadId}');
        var phone = row ? row.querySelector('td:nth-child(3) a') : null;
        if (!badge || !phone) return null;
        return {
          badgeColor: getComputedStyle(badge).color,
          badgeBg: getComputedStyle(badge).backgroundColor,
          linkColor: getComputedStyle(phone).color,
          rowBg: getComputedStyle(row).backgroundColor,
          dir: document.documentElement.dir,
        };
      })()`);

      expect(probes[theme], 'the lead row vanished in ' + theme + ' theme');
      expect(probes[theme].dir === 'rtl', 'not RTL in ' + theme + ' theme');
      expect(probes[theme].badgeColor !== probes[theme].badgeBg, 'badge text matches its background in ' + theme);

      await page.login(fixture.emails.other, fixture.password);
      await page.navigate(CHECKOUT);
      const pending = await page.evaluate(`(function(){
        var box = document.querySelector('.checkout-request-pending');
        if (!box) return null;
        return { color: getComputedStyle(box.querySelector('p')).color, bg: getComputedStyle(box).backgroundColor };
      })()`);
      expect(pending, 'the pending panel vanished in ' + theme + ' theme');
      expect(pending.color !== pending.bg, 'pending text matches its background in ' + theme);

      await page.shot('leads-' + theme);
    }

    await page.viewport(1440, 900, false);
    return 'legible in light and dark at 390px';
  });

  await check('no console errors or failing same-origin requests across lead screens', async () => {
    const before = { errors: page.errors.length, responses: page.badResponses.length };

    await page.clearSession();
    await page.navigate('/ar');
    await page.login(fixture.emails.admin, fixture.password);
    await page.navigate(QUEUE);
    await page.navigate(QUEUE + '?status=contacted');
    await page.navigate(QUEUE + '?status=closed');
    await page.navigate('/ar/student/notifications');
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate(CHECKOUT);
    await page.navigate('/ar/student/notifications');
    await page.login(fixture.emails.inst, fixture.password);
    await page.navigate('/ar/courses');

    const errors = page.errors.slice(before.errors);
    const bad = page.badResponses.slice(before.responses);

    expect(errors.length === 0, 'console errors: ' + errors.slice(0, 4).join(' | '));
    expect(bad.length === 0, 'failed requests: ' + bad.slice(0, 6).join(' | '));

    return 'clean over guest, staff, student and instructor screens';
  });

  cleanupFixture();

  const failed = results.filter((row) => !row.ok).length;
  console.log('\n' + (results.length - failed) + '/' + results.length + ' purchase-lead browser checks passed');

  socket.close();
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.log('[FATAL] ' + error.message);
  cleanupFixture();
  process.exit(1);
});
