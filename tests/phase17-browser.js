'use strict';

/**
 * Phase 17 — real-browser checks (headless Chrome over CDP).
 *
 * Requires the test server on 127.0.0.1:8099 and Chrome started with
 * --remote-debugging-port=9333. Creates and removes its own test-DB fixture.
 *
 * Run: node tests/phase17-browser.js
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase17-browser-fixture.php');
const STATE = path.join(__dirname, 'storage', 'phase17-browser-fixture.json');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase17-browser');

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

  async clearCookies() {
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
  return execFileSync(PHP, [FIXTURE, action], { encoding: 'utf8', cwd: path.join(__dirname, '..') }).trim();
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

  const { emails, password, slug, student_id: studentId, slow_id: slowId } = fixture;
  const upcomingId = fixture.assignment_ids[1];
  const gradedId = fixture.assignment_ids[0];
  const lessonUrl = '/ar/courses/' + slug + '/lesson/' + fixture.lesson_id;

  await check('student dashboard shows real feeds, scores and notifications', async () => {
    await page.login(emails.student, password);
    await page.navigate('/ar/student');

    const text = await page.bodyText();
    for (const needle of [
      'الواجبات القادمة', 'الواجب القادم', 'أحدث الدرجات',
      'الواجب المصحح', '88 / 100', 'الإشعارات',
      'واجب جديد في', 'تم تصحيح',
    ]) {
      expect(text.includes(needle), 'dashboard missing: ' + needle);
    }
    expect(text.includes('دورة المتصفح'), 'Arabic dashboard is missing the Arabic course title');

    const unread = await page.evaluate("document.querySelector('.student-notice-badge strong')?.textContent.trim()");
    expect(unread === '3', 'unread badge is ' + unread);

    const linkOk = await page.evaluate(`Array.from(document.querySelectorAll('a[href]')).some(function(a){
      return a.getAttribute('href').indexOf('/student/assignments#assignment-${upcomingId}') !== -1;
    })`);
    expect(linkOk, 'upcoming assignment link is missing');

    const gradeLink = await page.evaluate(`Array.from(document.querySelectorAll('a[href]')).some(function(a){
      return a.getAttribute('href').indexOf('/student/assignments#assignment-${gradedId}') !== -1;
    })`);
    expect(gradeLink, 'grade assignment link is missing');

    await page.shot('student-dashboard-1440');
    return '3 unread, upcoming + 88/100';
  });

  await check('notification Open link reaches the assignment anchor', async () => {
    await page.navigate('/ar/student/notifications');
    const clicked = await page.evaluate(`(function(){
      var item = Array.from(document.querySelectorAll('.notification-item')).find(function(row){
        return row.innerText.indexOf('تم تصحيح') !== -1;
      });
      if (!item) return false;
      var link = item.querySelector('a.notification-action[href]');
      if (!link) return false;
      link.click();
      return true;
    })()`);
    expect(clicked, 'grade notification link not found');

    const arrived = await page.waitFor(
      "location.pathname === '/ar/student/assignments' && location.hash === '#assignment-" + gradedId + "'"
    );
    expect(arrived, 'notification link landed on ' + await page.evaluate('location.href'));

    await page.shot('student-notification-target');
    return 'assignment-' + gradedId;
  });

  await check('mark all read clears the unread state across pages', async () => {
    await page.navigate('/ar/student/notifications');
    const clicked = await page.evaluate(`(function(){
      var form = document.querySelector('form[action$="/student/notifications/read-all"]');
      if (!form) return false;
      form.querySelector('button').click();
      return true;
    })()`);
    expect(clicked, 'mark-all form not found');

    const cleared = await page.waitFor(
      "document.querySelector('.notifications-summary') === null && document.querySelectorAll('.notification-item.is-unread').length === 0"
    );
    expect(cleared, 'notifications still look unread');

    await page.navigate('/ar/student');
    const unread = await page.evaluate("document.querySelector('.student-notice-badge strong')?.textContent.trim()");
    expect(unread === '0', 'dashboard unread badge is ' + unread);

    return '3 → 0';
  });

  await check('lesson completion updates the player and dashboard progress', async () => {
    await page.navigate(lessonUrl);
    const ready = await page.waitFor("document.querySelector('[data-lesson-complete]') !== null");
    expect(ready, 'completion button did not render');

    const before = await page.evaluate("document.querySelector('[data-lesson-complete]').closest('[data-completed]')?.getAttribute('data-completed')");
    expect(before === '0', 'lesson started completed: ' + before);

    await page.evaluate("document.querySelector('[data-lesson-complete]').click(); true");
    const completed = await page.waitFor(
      "document.querySelector('[data-lesson-complete]').closest('[data-completed]')?.getAttribute('data-completed') === '1'"
    );
    expect(completed, 'completion state did not change');

    await page.navigate('/ar/student');
    const completedLessons = await page.evaluate(`(function(){
      var stat = Array.from(document.querySelectorAll('.student-stat')).find(function(row){
        return row.innerText.indexOf('دروس مكتملة') !== -1;
      });
      return stat ? stat.querySelector('strong').innerText.trim() : '';
    })()`);
    expect(completedLessons === '2', 'completed lessons stat is ' + completedLessons);

    await page.navigate(lessonUrl);
    const stillCompleted = await page.evaluate("document.querySelector('[data-lesson-complete]').closest('[data-completed]')?.getAttribute('data-completed')");
    expect(stillCompleted === '1', 'completion was not persisted');

    return '0 → 1, dashboard 2';
  });

  await check('student dashboard stacks cleanly from 320px to 1440px', async () => {
    const notes = [];
    for (const width of [320, 390, 768, 1024, 1200, 1280, 1440]) {
      await page.viewport(width, 900, width < 768);
      await page.navigate('/ar/student');
      notes.push(await noOverflow(page, width + 'px dashboard'));

      if (width === 320) {
        const stacked = await page.evaluate(`(function(){
          var first = document.querySelector('.student-dashboard-split .student-split-panel');
          var second = document.querySelectorAll('.student-dashboard-split .student-split-panel')[1];
          if (!first || !second) return false;
          return second.getBoundingClientRect().top >= first.getBoundingClientRect().bottom - 2;
        })()`);
        expect(stacked, 'dashboard panels are not stacked at 320px');

        const headerClear = await page.evaluate(`(function(){
          var brand = document.querySelector('.site-header .brand-link');
          var controls = document.querySelector('.site-header .header-controls');
          if (!brand || !controls) return false;
          var b = brand.getBoundingClientRect();
          var c = controls.getBoundingClientRect();
          /* RTL places the brand on the right, LTR on the left; either way the
             two boxes must not intersect. */
          return b.right <= c.left + 1 || b.left >= c.right - 1;
        })()`);
        expect(headerClear, 'brand and header controls overlap at 320px');

        const menuOpened = await page.evaluate("document.querySelector('.nav-toggle').click(); true");
        expect(menuOpened, 'mobile menu toggle missing');
        expect(await page.waitFor("document.getElementById('nvNav').classList.contains('show')"), 'mobile menu did not open');
        await page.evaluate("document.querySelector('.nav-toggle').click(); true");
        expect(
          await page.waitFor("!document.getElementById('nvNav').classList.contains('show')"),
          'mobile menu did not close'
        );

        await page.shot('student-dashboard-320');
      }

      if (width === 1440) {
        const desktopNav = await page.evaluate(`(function(){
          var nav = document.querySelector('.nv-nav');
          var toggle = document.querySelector('.nav-toggle');
          return !!nav && !!toggle
            && getComputedStyle(nav).display === 'flex'
            && getComputedStyle(toggle).display === 'none';
        })()`);
        expect(desktopNav, 'desktop navigation is not restored at 1440px');
      }

      if (width === 1440) {
        const sideBySide = await page.evaluate(`(function(){
          var first = document.querySelector('.student-dashboard-split .student-split-panel');
          var second = document.querySelectorAll('.student-dashboard-split .student-split-panel')[1];
          if (!first || !second) return false;
          var a = first.getBoundingClientRect();
          var b = second.getBoundingClientRect();
          /* RTL puts the second panel to the left of the first. */
          return b.left > a.left + 10 || b.right < a.left - 10;
        })()`);
        expect(sideBySide, 'dashboard panels are not side by side at 1440px');
      }
    }

    return notes.join(', ');
  });

  await check('light/dark theme toggle and Arabic RTL dashboard work', async () => {
    await page.viewport(390, 844, true);
    await page.navigate('/ar/student');
    await page.evaluate("localStorage.setItem('nv-theme', 'dark'); true");
    await page.navigate('/ar/student');

    const toLight = await page.evaluate(`(function(){
      var button = document.querySelector('[data-theme-toggle]');
      if (!button) return false;
      button.click();
      return true;
    })()`);
    expect(toLight, 'theme toggle missing');
    expect(await page.waitFor("document.documentElement.getAttribute('data-bs-theme') === 'light'"), 'light theme did not apply');

    await page.evaluate("document.querySelector('[data-theme-toggle]').click(); true");
    expect(await page.waitFor("document.documentElement.getAttribute('data-bs-theme') === 'dark'"), 'dark theme did not return');

    await page.navigate('/ar/student');
    const rtl = await page.evaluate("document.documentElement.getAttribute('dir')");
    expect(rtl === 'rtl', 'document dir is ' + rtl);
    const arabic = await page.evaluate('document.body.textContent');
    for (const needle of ['الواجبات القادمة', 'أحدث الدرجات', 'الإشعارات', 'الواجب القادم']) {
      expect(arabic.includes(needle), 'Arabic dashboard missing: ' + needle);
    }
    await noOverflow(page, 'AR 390px dashboard');
    await page.shot('student-dashboard-ar-390');

    await page.navigate('/ar/student/notifications');
    const arabicNotices = await page.evaluate('document.body.textContent');
    expect(arabicNotices.includes('تم تصحيح'), 'Arabic notifications missing the grade title');

    return 'light/dark + RTL';
  });

  await check('instructor insights are scoped and drill into a student', async () => {
    await page.clearCookies();
    await page.viewport(1440, 900, false);
    await page.login(emails.instructor, password);
    await page.navigate('/ar/instructor');

    const text = await page.bodyText();
    for (const needle of [
      'رؤى تقدم التعلم', 'الطلاب الأكثر تقدمًا', 'طلاب متأخرون عن إكمال المحتوى',
      'واجبات بانتظار التصحيح', 'دورة المتصفح', 'الواجب المصحح',
    ]) {
      expect(text.includes(needle), 'instructor dashboard missing: ' + needle);
    }

    const href = await page.evaluate(`(function(){
      var link = document.querySelector('a[href*="/instructor/students/${studentId}"]');
      return link ? link.getAttribute('href') : '';
    })()`);
    expect(href !== '', 'student detail link missing');

    await page.evaluate("document.querySelector('a[href*=\"/instructor/students/" + studentId + "\"]').click(); true");
    const arrived = await page.waitFor("location.pathname === '/ar/instructor/students/" + studentId + "'");
    expect(arrived, 'student detail was not reached');

    const detail = await page.bodyText();
    for (const needle of ['دورة المتصفح', 'الواجب المصحح', '88 / 100']) {
      expect(detail.includes(needle), 'student detail missing: ' + needle);
    }

    await page.viewport(320, 900, true);
    await page.navigate('/ar/instructor');
    await noOverflow(page, 'instructor 320px');
    await page.shot('instructor-dashboard-320');
    for (const width of [768, 1024, 1440]) {
      await page.viewport(width, 900, false);
      await page.navigate('/ar/instructor');
      await noOverflow(page, 'instructor ' + width + 'px');
    }

    return 'scoped course + detail';
  });

  await check('admin analytics shows all courses and drilldown links', async () => {
    await page.clearCookies();
    await page.viewport(1440, 900, false);
    await page.login(emails.admin, password);
    await page.navigate('/ar/admin/analytics');

    const text = await page.bodyText();
    for (const needle of [
      'رؤى تقدم التعلم', 'دورة المتصفح', 'واجبات بانتظار التصحيح',
      'الواجب المصحح',
    ]) {
      expect(text.includes(needle), 'admin analytics missing: ' + needle);
    }

    const adminStudentLink = await page.evaluate(`Array.from(document.querySelectorAll('a[href]')).some(function(a){
      return a.getAttribute('href').indexOf('/admin/users/${studentId}') !== -1;
    })`);
    expect(adminStudentLink, 'admin student drilldown missing');

    const pendingLink = await page.evaluate(`Array.from(document.querySelectorAll('a[href]')).some(function(a){
      return a.getAttribute('href').indexOf('/admin/assignments/${gradedId}') !== -1;
    })`);
    expect(pendingLink, 'admin pending-assignment action missing');

    await page.shot('admin-analytics-1440');

    for (const width of [320, 768, 1024, 1440]) {
      await page.viewport(width, 900, width < 768);
      await page.navigate('/ar/admin/analytics');
      await noOverflow(page, 'admin analytics ' + width + 'px');
    }

    return 'all courses + drilldowns';
  });

  await check('no browser console errors or uncaught exceptions', async () => {
    expect(page.errors.length === 0, page.errors.join(' | '));
    return '0 errors';
  });

  const passed = results.filter((row) => row.ok).length;
  const failed = results.length - passed;
  console.log('----------------------------------------------');
  console.log('Phase 17 browser: ' + passed + ' passed, ' + failed + ' failed.');

  try {
    await browserSend('Target.closeTarget', { targetId });
    await browserSend('Target.disposeBrowserContext', { browserContextId });
  } catch (error) { /* target already closed */ }

  socket.close();
  cleanupFixture();
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.error('[FATAL] ' + error.message);
  process.exitCode = 1;
});
