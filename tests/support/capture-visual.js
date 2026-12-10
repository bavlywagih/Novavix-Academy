/**
 * Phase 10.1 — headless Chrome screenshot capture over raw CDP (no deps).
 *
 * Requires Chrome started with --remote-debugging-port=9333 and the test HTTP
 * server listening on 127.0.0.1:8099 with the seeded visual fixtures.
 *
 * Output: storage/temp/phase10.1-visual/*.png and report.json
 */
'use strict';

const fs = require('fs');
const path = require('path');
const http = require('http');

const ROOT = path.resolve(__dirname, '..', '..');
const OUT = path.join(ROOT, 'storage', 'temp', 'phase10.1-visual');
const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const fixtures = JSON.parse(fs.readFileSync(path.join(ROOT, 'storage', 'temp', 'phase10.1-visual-fixtures.json'), 'utf8'));

fs.mkdirSync(OUT, { recursive: true });

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function getJson(url, method = 'GET') {
  return new Promise((resolve, reject) => {
    const request = http.request(url, { method }, (response) => {
      let data = '';
      response.on('data', (chunk) => { data += chunk; });
      response.on('end', () => {
        try { resolve(JSON.parse(data)); } catch (error) { reject(error); }
      });
    });
    request.on('error', reject);
    request.end();
  });
}

class Session {
  constructor(socket, sessionId) {
    this.socket = socket;
    this.sessionId = sessionId;
    this.nextId = 1;
    this.pending = new Map();
    this.loadWaiters = [];
    this.consoleErrors = [];
    socket.addEventListener('message', (event) => {
      const message = JSON.parse(event.data);
      if (message.sessionId !== this.sessionId) return;
      if (message.id && this.pending.has(message.id)) {
        const { resolve, reject } = this.pending.get(message.id);
        this.pending.delete(message.id);
        if (message.error) reject(new Error(JSON.stringify(message.error)));
        else resolve(message.result);
        return;
      }
      if (message.method === 'Page.loadEventFired') {
        const waiters = this.loadWaiters.splice(0);
        waiters.forEach((resolve) => resolve());
      }
      if (message.method === 'Runtime.exceptionThrown') {
        this.consoleErrors.push('exception: ' + (message.params.exceptionDetails.text || ''));
      }
      if (message.method === 'Runtime.consoleAPICalled' && message.params.type === 'error') {
        this.consoleErrors.push('console: ' + message.params.args.map((a) => a.value || a.description || '').join(' '));
      }
    });
  }

  send(method, params = {}) {
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        this.pending.delete(id);
        reject(new Error('CDP timeout: ' + method));
      }, 12000);
      this.pending.set(id, {
        resolve: (value) => { clearTimeout(timer); resolve(value); },
        reject: (error) => { clearTimeout(timer); reject(error); },
      });
      this.socket.send(JSON.stringify({ id, method, params, sessionId: this.sessionId }));
    });
  }

  waitLoad(timeout = 15000) {
    return new Promise((resolve) => {
      let done = false;
      const finish = () => { if (!done) { done = true; clearTimeout(timer); resolve(); } };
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
      throw new Error('evaluate failed: ' + result.exceptionDetails.text);
    }
    return result.result ? result.result.value : undefined;
  }

  async waitFor(expression, timeout = 12000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
      try {
        if (await this.evaluate(expression)) return true;
      } catch (error) { /* page may be navigating */ }
      await sleep(200);
    }
    return false;
  }

  async navigate(pathname) {
    console.log('navigate ' + pathname);
    const load = this.waitLoad();
    await this.send('Page.navigate', { url: BASE + pathname });
    await load;
    await sleep(350);
  }

  async viewport(width, height = 900, mobile = false) {
    await this.send('Emulation.setDeviceMetricsOverride', {
      width, height, deviceScaleFactor: 1, mobile,
    });
  }

  async theme(mode) {
    const current = await this.evaluate("localStorage.getItem('nv-theme')");
    if (current === mode) return false;
    await this.evaluate(`localStorage.setItem('nv-theme', ${JSON.stringify(mode)})`);
    const load = this.waitLoad();
    await this.send('Page.reload');
    await load;
    await sleep(450);
    return true;
  }

  async login(persona) {
    const account = fixtures[persona];
    await this.navigate('/en/login');
    await this.waitFor("document.querySelector('form.auth-form') !== null");
    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(account.email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(account.password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);
    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'", 15000);
    if (!ok) throw new Error('login failed for ' + persona);
    await sleep(400);
  }

  async screenshotViewport(name) {
    const shot = await this.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
    fs.writeFileSync(path.join(OUT, name + '.png'), Buffer.from(shot.data, 'base64'));
    return { name, viewportOnly: true };
  }

  async screenshot(name, width, themeMode) {
    const mobile = width < 900;
    await this.viewport(width, mobile ? 844 : 900, mobile);
    if (themeMode) await this.theme(themeMode);
    await this.evaluate('document.fonts && document.fonts.ready ? document.fonts.ready.then(()=>true) : true');

    // Trigger lazy-loaded images before the full-page capture.
    await this.evaluate(`(async function(){
      Array.from(document.images).forEach(function(img){ img.loading = 'eager'; });
      var step = Math.round(window.innerHeight * 0.8);
      for (var y = 0; y < document.documentElement.scrollHeight; y += step) {
        window.scrollTo(0, y);
        await new Promise(function(resolve){ setTimeout(resolve, 60); });
      }
      window.scrollTo(0, 0);
      await new Promise(function(resolve){ setTimeout(resolve, 700); });
      return true;
    })()`);
    await sleep(500);

    const metrics = await this.send('Page.getLayoutMetrics');
    const size = metrics.cssContentSize || metrics.contentSize;
    const height = Math.min(Math.max(size.height, 400), 20000);

    const shot = await this.send('Page.captureScreenshot', {
      format: 'png',
      captureBeyondViewport: true,
      clip: { x: 0, y: 0, width, height, scale: 1 },
    });

    fs.writeFileSync(path.join(OUT, name + '.png'), Buffer.from(shot.data, 'base64'));

    const check = await this.evaluate(`(function(){
      var de = document.documentElement;
      var overflow = de.scrollWidth - de.clientWidth;
      var wrong = Array.from(document.querySelectorAll('body *')).filter(function(el){
        var r = el.getBoundingClientRect();
        return r.width > 0 && (r.right > de.clientWidth + 2 || r.left < -2) && getComputedStyle(el).position !== 'fixed';
      }).slice(0, 3).map(function(el){ return el.tagName + '.' + (el.className && el.className.toString ? el.className.toString().split(' ')[0] : ''); });
      var broken = Array.from(document.images).filter(function(img){ return img.hasAttribute('src') && img.complete && img.naturalWidth === 0; }).length;
      var i18n = de.getAttribute('dir');
      return { overflow: overflow, offenders: wrong, broken: broken, dir: i18n, title: document.title };
    })()`);

    return { name, width, theme: themeMode, height: Math.round(height), ...check };
  }
}

async function main() {
  console.log('connecting');
  const version = await getJson(CDP + '/json/version');
  const socket = new WebSocket(version.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve);
    socket.addEventListener('error', reject);
  });
  console.log('connected');

  let browserId = 1;
  const browserPending = new Map();
  socket.addEventListener('message', (event) => {
    const message = JSON.parse(event.data);
    if (message.id && browserPending.has(message.id)) {
      const { resolve, reject } = browserPending.get(message.id);
      browserPending.delete(message.id);
      if (message.error) reject(new Error(JSON.stringify(message.error)));
      else resolve(message.result);
    }
  });

  const browserSend = (method, params = {}) => {
    const id = browserId++;
    return new Promise((resolve, reject) => {
      browserPending.set(id, { resolve, reject });
      socket.send(JSON.stringify({ id, method, params }));
    });
  };

  async function newPersona() {
    console.log('creating browser context');
    const { browserContextId } = await browserSend('Target.createBrowserContext');
    console.log('context ' + browserContextId);
    const { targetId } = await browserSend('Target.createTarget', { url: 'about:blank', browserContextId });
    console.log('target ' + targetId);
    const { sessionId } = await browserSend('Target.attachToTarget', { targetId, flatten: true });
    console.log('session ' + sessionId);
    const session = new Session(socket, sessionId);
    await session.send('Page.enable');
    await session.send('Runtime.enable');
    await session.send('Page.setLifecycleEventsEnabled', { enabled: true });
    console.log('session ready');
    return { session, browserContextId, targetId };
  }

  const results = [];
  const errors = [];

  async function capture(session, name, width, theme) {
    try {
      const result = await session.screenshot(name, width, theme);
      results.push(result);
      console.log((result.overflow > 2 ? '[OVERFLOW] ' : '[ok] ') + name + ' ' + width + ' (' + result.height + 'px)' + (result.offenders.length ? ' ' + result.offenders.join(',') : ''));
    } catch (error) {
      errors.push(name + ': ' + error.message);
      console.log('[ERR] ' + name + ': ' + error.message);
    }
  }

  async function captureViewport(session, name) {
    try {
      await session.screenshotViewport(name);
      results.push({ name, viewportOnly: true });
      console.log('[ok] ' + name + ' (viewport)');
    } catch (error) {
      errors.push(name + ': ' + error.message);
      console.log('[ERR] ' + name + ': ' + error.message);
    }
  }

  // ---------------------------------------------------------------- guest
  const guest = await newPersona();
  {
    const s = guest.session;
    await s.navigate('/ar');
    await s.theme('dark');

    for (const width of [320, 360, 390, 430, 768, 992, 1024, 1280, 1440]) {
      await s.navigate('/ar');
      await capture(s, 'home-ar-' + width + '-dark', width, 'dark');
    }

    await s.navigate('/en');
    await capture(s, 'home-en-1440-dark', 1440, 'dark');
    await s.navigate('/en');
    await capture(s, 'home-en-390-dark', 390, 'dark');
    await s.navigate('/ar');
    await capture(s, 'home-ar-390-light', 390, 'light');

    const course = '/ar/courses/visual-web-foundations';
    await s.navigate(course);
    await capture(s, 'course-ar-1440-dark', 1440, 'dark');
    await s.navigate(course);
    await capture(s, 'course-ar-390-dark', 390, 'dark');
    await s.navigate('/en/courses/visual-web-foundations');
    await capture(s, 'course-en-1440-dark', 1440, 'dark');
    await s.navigate('/en/courses/visual-web-foundations');
    await capture(s, 'course-en-390-dark', 390, 'dark');

    const freeLesson = '/ar/courses/visual-web-foundations/lesson/' + fixtures.lesson1;
    await s.navigate(freeLesson);
    await capture(s, 'lesson-free-ar-1440-dark', 1440, 'dark');
    await s.navigate(freeLesson);
    await capture(s, 'lesson-free-ar-390-dark', 390, 'dark');
    await s.navigate('/en/courses/visual-web-foundations/lesson/' + fixtures.lesson1);
    await capture(s, 'lesson-free-en-1440-dark', 1440, 'dark');
    await s.navigate(freeLesson);
    await capture(s, 'lesson-free-ar-390-light', 390, 'light');
  }
  await browserSend('Target.disposeBrowserContext', { browserContextId: guest.browserContextId });

  // -------------------------------------------------------------- student
  const student = await newPersona();
  {
    const s = student.session;
    await s.navigate('/ar');
    await s.theme('dark');
    await s.login('student');

    await s.navigate('/ar/student');
    await capture(s, 'dashboard-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student');
    await capture(s, 'dashboard-ar-390-dark', 390, 'dark');
    await s.navigate('/en/student');
    await capture(s, 'dashboard-en-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student');
    await capture(s, 'dashboard-ar-390-light', 390, 'light');

    const paidLesson = '/ar/courses/visual-web-foundations/lesson/' + fixtures.lesson2;
    await s.navigate(paidLesson);
    await s.waitFor("document.querySelector('video') !== null", 8000);
    await capture(s, 'lesson-paid-ar-1440-dark', 1440, 'dark');
    await s.navigate(paidLesson);
    await s.waitFor("document.querySelector('video') !== null", 8000);
    await capture(s, 'lesson-paid-ar-390-dark', 390, 'dark');
    await s.navigate(paidLesson);
    await s.waitFor("document.querySelector('video') !== null", 8000);
    await capture(s, 'lesson-paid-ar-390-light', 390, 'light');

    await s.navigate('/ar/student/orders');
    await capture(s, 'orders-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student/orders');
    await capture(s, 'orders-ar-390-dark', 390, 'dark');
    await s.navigate('/en/student/orders');
    await capture(s, 'orders-en-390-dark', 390, 'dark');
    await s.navigate('/ar/student/orders/' + fixtures.order);
    await capture(s, 'order-detail-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student/orders/' + fixtures.order);
    await capture(s, 'order-detail-ar-390-dark', 390, 'dark');

    await s.navigate('/ar/student/certificates');
    await capture(s, 'certificates-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student/certificates');
    await capture(s, 'certificates-ar-390-dark', 390, 'dark');
    await s.navigate('/ar/student/certificates/' + fixtures.certificate);
    await capture(s, 'certificate-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/student/certificates/' + fixtures.certificate);
    await capture(s, 'certificate-ar-390-dark', 390, 'dark');
    await s.navigate('/ar/student/certificates/' + fixtures.certificate);
    await capture(s, 'certificate-ar-390-light', 390, 'light');

    await s.navigate('/ar/student/courses');
    await capture(s, 'my-courses-ar-390-dark', 390, 'dark');

    await s.navigate('/ar/code-lab');
    await capture(s, 'code-lab-ar-1440-dark', 1440, 'dark');
    await s.navigate('/ar/code-lab');
    await capture(s, 'code-lab-ar-390-dark', 390, 'dark');
    await s.navigate('/en/code-lab');
    await capture(s, 'code-lab-en-1440-dark', 1440, 'dark');
    await s.navigate('/ar/code-lab');
    await capture(s, 'code-lab-ar-390-light', 390, 'light');
  }
  await browserSend('Target.disposeBrowserContext', { browserContextId: student.browserContextId });

  // ---------------------------------------------------------------- admin
  const admin = await newPersona();
  {
    const s = admin.session;
    await s.navigate('/ar');
    await s.theme('dark');
    await s.login('admin');

    await s.navigate('/ar/admin');
    await capture(s, 'admin-home-ar-1440-dark', 1440, 'dark');

    await s.navigate('/en/admin/courses');
    await s.waitFor("document.querySelector('[data-action=\"edit\"]') !== null", 12000);
    await capture(s, 'admin-courses-en-1440-dark', 1440, 'dark');
    await s.navigate('/ar/admin/courses');
    await s.waitFor("document.querySelector('[data-action=\"edit\"]') !== null", 12000);
    await capture(s, 'admin-courses-ar-390-dark', 390, 'dark');

    await s.navigate('/ar/admin/courses');
    await s.waitFor("document.querySelector('[data-action=\"edit\"]') !== null", 12000);
    await s.viewport(1440, 900, false);
    await s.evaluate("document.querySelector('[data-action=\"edit\"]').click(); true");
    await sleep(1000);
    await captureViewport(s, 'course-editor-ar-1440-dark');
    await s.navigate('/ar/admin/courses');
    await s.waitFor("document.querySelector('[data-action=\"edit\"]') !== null", 12000);
    await s.viewport(390, 844, true);
    await s.evaluate("document.querySelector('[data-action=\"edit\"]').click(); true");
    await sleep(1000);
    await captureViewport(s, 'course-editor-ar-390-dark');

    const builder = '/ar/admin/courses/' + fixtures.course1 + '/content';
    await s.navigate(builder);
    await s.waitFor("document.querySelector('[data-section-id]') !== null", 12000);
    await capture(s, 'content-builder-ar-1440-dark', 1440, 'dark');
    await s.navigate(builder);
    await s.waitFor("document.querySelector('[data-section-id]') !== null", 12000);
    await capture(s, 'content-builder-ar-390-dark', 390, 'dark');
    await s.navigate(builder);
    await s.waitFor("document.querySelector('[data-section-id]') !== null", 12000);
    await capture(s, 'content-builder-ar-390-light', 390, 'light');

    // Open the rich-text editor dialog for the first text block.
    await s.navigate(builder);
    await s.viewport(1440, 900, false);
    await s.theme('dark');
    const blockReady = await s.waitFor("document.querySelector('[data-block-type=\"text\"] [data-action=\"block-edit\"]') !== null", 15000);
    if (blockReady) {
      await s.evaluate("document.querySelector('[data-block-type=\"text\"] [data-action=\"block-edit\"]').click(); true");
      await sleep(1800);
      const modal = await s.evaluate("({open: document.querySelectorAll('dialog[open]').length, trumbo: !!document.querySelector('.trumbowyg-editor')})");
      console.log('[rte] dialogs=' + modal.open + ' trumbowyg=' + modal.trumbo);
      await captureViewport(s, 'rte-ar-1440-dark');

      await s.viewport(390, 844, true);
      await s.theme('light');
      await s.waitFor("document.querySelector('[data-block-type=\"text\"] [data-action=\"block-edit\"]') !== null", 15000);
      await s.evaluate("document.querySelector('[data-block-type=\"text\"] [data-action=\"block-edit\"]').click(); true");
      await sleep(1500);
      await captureViewport(s, 'rte-ar-390-light');
    } else {
      errors.push('rte dialog: text block edit button never appeared');
    }

    await s.navigate('/en/admin/orders');
    await s.waitFor("document.querySelector('tbody tr') !== null || document.querySelector('[data-order-id]') !== null", 12000);
    await capture(s, 'admin-orders-en-1440-dark', 1440, 'dark');

    await s.navigate('/ar/admin/payment-methods');
    await capture(s, 'admin-payment-methods-ar-390-dark', 390, 'dark');
  }
  await browserSend('Target.disposeBrowserContext', { browserContextId: admin.browserContextId });

  const report = {
    total: results.length,
    overflow: results.filter((r) => r.overflow > 2).map((r) => ({ name: r.name, overflow: r.overflow, offenders: r.offenders })),
    brokenImages: results.filter((r) => r.broken > 0).map((r) => ({ name: r.name, broken: r.broken })),
    consoleErrors: [].concat(guest.session.consoleErrors, student.session.consoleErrors, admin.session.consoleErrors),
    errors,
    screens: results,
  };
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));

  console.log('----');
  console.log(
    'captured=' + results.length
    + ' overflow=' + report.overflow.length
    + ' brokenImages=' + report.brokenImages.length
    + ' consoleErrors=' + report.consoleErrors.length
    + ' errors=' + errors.length
  );
  socket.close();
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
