'use strict';

/**
 * Phase 16C — real browser checks for assignments.
 *
 * Requires:
 *   - test server on http://127.0.0.1:8099 (tests/server.php)
 *   - headless Chrome with --remote-debugging-port=9333
 *
 * Run: node tests/phase16-assignment-ui.js
 *
 * Drives the real admin create/grade forms, student multipart submission,
 * multiple attempts, best-score display and private download rules. Fixtures
 * are removed at the end.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURES = path.join(__dirname, 'support', 'phase16-assignment-fixtures.php');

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
      }, 30000);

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
      await sleep(150);
    }

    return false;
  }

  async navigate(pathname, timeout = 25000) {
    const load = this.waitLoad(timeout);
    await this.send('Page.navigate', { url: BASE + pathname });
    await load;
    await sleep(400);
  }

  async viewport(width, height, mobile) {
    await this.send('Emulation.setDeviceMetricsOverride', {
      width,
      height: height || 900,
      deviceScaleFactor: 1,
      mobile: !!mobile,
    });
  }

  async httpStatus(url) {
    await this.send('Network.enable');
    const cookieResult = await this.send('Network.getCookies', { urls: [url] });
    const cookie = (cookieResult.cookies || [])
      .map((entry) => entry.name + '=' + entry.value)
      .join('; ');

    return new Promise((resolve, reject) => {
      const target = new URL(url);
      http.get({
        hostname: target.hostname,
        port: target.port,
        path: target.pathname + target.search,
        headers: cookie ? { Cookie: cookie } : {},
      }, (response) => {
        response.resume();
        resolve({
          status: response.statusCode,
          type: response.headers['content-type'] || '',
          length: Number(response.headers['content-length'] || 0),
        });
      }).on('error', reject);
    });
  }

  async login(email, password) {
    await this.navigate('/en/login');
    await this.waitFor("document.querySelector('form.auth-form') !== null");

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    if (!ok) {
      throw new Error('fixture login failed for ' + email);
    }
    await sleep(450);
  }

  async setFiles(selector, files) {
    const documentNode = await this.send('DOM.getDocument', { depth: -1, pierce: true });
    const node = await this.send('DOM.querySelector', {
      nodeId: documentNode.root.nodeId,
      selector,
    });

    if (!node.nodeId) {
      throw new Error('file input not found: ' + selector);
    }

    await this.send('DOM.setFileInputFiles', {
      nodeId: node.nodeId,
      files,
    });
  }

  async submit(selector, index = 0) {
    const load = this.waitLoad(30000);
    const submitted = await this.evaluate(`(function(){
      var forms = document.querySelectorAll(${JSON.stringify(selector)});
      var form = forms[${index}];
      if (!form) { return false; }
      if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
      return true;
    })()`);

    if (!submitted) {
      throw new Error('form not found: ' + selector + ' #' + index);
    }

    await load;
    await sleep(500);
  }
}

const results = [];

function check(name, fn) {
  return Promise.resolve()
    .then(fn)
    .then((detail) => {
      results.push({ name, ok: true, detail: typeof detail === 'string' ? detail : '' });
      console.log('[PASS] ' + name + (detail ? ' — ' + detail : ''));
    })
    .catch((error) => {
      results.push({ name, ok: false, detail: error.message });
      console.log('[FAIL] ' + name + ' — ' + error.message);
    });
}

function expect(condition, message) {
  if (!condition) {
    throw new Error(message);
  }
}

function seedFixture(statePath) {
  const output = execFileSync(PHP, [FIXTURES, 'seed', statePath], { encoding: 'utf8' });
  const jsonLine = output.trim().split(/\r?\n/).reverse().find((line) => line.trim().startsWith('{'));
  if (!jsonLine) {
    throw new Error('fixture output is not JSON: ' + output);
  }
  return JSON.parse(jsonLine.trim());
}

function cleanupFixture(statePath) {
  if (!fs.existsSync(statePath)) {
    return;
  }

  try {
    execFileSync(PHP, [FIXTURES, 'cleanup', statePath], { encoding: 'utf8', stdio: 'ignore' });
  } catch (error) { /* cleanup is best-effort */ }
}

async function main() {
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

  const openPage = async () => {
    const { browserContextId } = await browserSend('Target.createBrowserContext');
    const { targetId } = await browserSend('Target.createTarget', {
      url: 'about:blank',
      browserContextId,
    });
    const { sessionId } = await browserSend('Target.attachToTarget', { targetId, flatten: true });
    const page = new Session(socket, sessionId);
    await page.send('Page.enable');
    await page.send('Runtime.enable');
    await page.send('DOM.enable');
    await page.viewport(1280, 900, false);

    return { page, targetId, browserContextId };
  };

  const statePath = path.join(__dirname, '..', 'storage', 'temp', 'p16c-browser-' + process.pid + '.json');
  let fixture = null;
  process.on('exit', function () { cleanupFixture(statePath); });
  fixture = seedFixture(statePath);

  const admin = await openPage();
  const student = await openPage();
  const outsider = await openPage();
  let assignmentId = 0;

  await admin.page.login(fixture.admin_email, fixture.password);

  await check('the admin assignments page renders the create form and navigation', async () => {
    await admin.page.navigate('/en/admin/assignments');
    const ready = await admin.page.waitFor("document.querySelector('#admin-assignment-form') !== null");
    expect(ready, 'admin assignments page did not render');
    const nav = await admin.page.evaluate("document.querySelector('.admin-subnav-link.is-active') ? document.querySelector('.admin-subnav-link.is-active').textContent.trim() : ''");
    expect(nav.toLowerCase().indexOf('assignment') !== -1, 'assignments tab is not active: ' + nav);

    return 'form + active tab';
  });

  await check('the admin creates a published assignment through the real form', async () => {
    await admin.page.evaluate(`(function(){
      var form = document.querySelector('#admin-assignment-form');
      form.querySelector('[name=course_id]').value = ${JSON.stringify(String(fixture.course_id))};
      form.querySelector('[name=title_ar]').value = 'واجب المتصفح';
      form.querySelector('[name=title_en]').value = 'Browser assignment';
      form.querySelector('[name=max_score]').value = '100';
      form.querySelector('[name=due_at]').value = '';
      form.querySelector('[name=instructions_ar]').value = 'سلّم ملفين على الأقل.';
      form.querySelector('[name=is_published]').checked = true;
      return true;
    })()`);
    await admin.page.submit('#admin-assignment-form');

    const created = await admin.page.waitFor("document.querySelector('.alert-nv') !== null && document.body.textContent.indexOf('Browser assignment') !== -1", 20000);
    expect(created, 'the created assignment is not listed');

    const href = await admin.page.evaluate(`(function(){
      var links = Array.from(document.querySelectorAll('a[href*="/admin/assignments/"]'));
      for (var i = 0; i < links.length; i++) {
        var match = links[i].getAttribute('href').match(/\\/admin\\/assignments\\/(\\d+)/);
        if (match) { return match[1]; }
      }
      return '';
    })()`);
    expect(href !== '', 'assignment detail link missing');
    assignmentId = Number(href);

    return 'assignment #' + assignmentId;
  });

  await check('the student sees the assignment and submits two private files', async () => {
    await student.page.login(fixture.student_email, fixture.password);
    await student.page.navigate('/en/student/assignments');

    const card = await student.page.waitFor("document.querySelector('.student-assignment-card') !== null");
    expect(card, 'the student does not see the assignment');
    const title = await student.page.evaluate("document.querySelector('.student-assignment-title').textContent.trim()");
    expect(title === 'Browser assignment', 'wrong assignment title: ' + title);
    const best = await student.page.evaluate("document.querySelector('.student-assignment-grade-value').textContent.trim()");
    expect(best === '—', 'unexpected initial grade: ' + best);

    await student.page.setFiles('#assignment-files-' + assignmentId, [fixture.text_path, fixture.pdf_path]);
    await student.page.submit('.student-assignment-submit');

    const submitted = await student.page.waitFor("document.querySelector('.alert-nv') !== null", 20000);
    const flashText = await student.page.evaluate("document.querySelector('.alert-nv') ? document.querySelector('.alert-nv').textContent.trim() : ''");
    expect(submitted && flashText.length > 0, 'submission flash is missing: ' + flashText);
    expect(flashText.toLowerCase().indexOf('submitted') !== -1, 'unexpected submission flash: ' + flashText);
    const attempts = await student.page.evaluate("document.querySelectorAll('.student-assignment-attempt-list > li').length");
    expect(attempts === 1, 'expected one attempt, got ' + attempts);
    const links = await student.page.evaluate("Array.from(document.querySelectorAll('.student-assignment-files a')).map(function(a){ return a.getAttribute('href'); })");
    expect(links.length === 2, 'expected two file links, got ' + links.length);

    const statuses = await student.page.evaluate(`(function(){
      return Promise.all(${JSON.stringify(links)}.map(function(url){
        return fetch(url, { credentials: 'same-origin' }).then(function(response){
          return { url: url, status: response.status, type: response.headers.get('content-type') || '' };
        });
      }));
    })()`);
    const server = await Promise.all(links.map((url) => student.page.httpStatus(url)));
    expect(
      server.every((entry) => entry.status === 200 && entry.length > 0),
      'server did not serve the owner downloads: ' + JSON.stringify(server)
    );
    expect(
      statuses[0].status === 200,
      'owner text download failed in the browser: ' + JSON.stringify(statuses[0])
    );

    return 'attempt 1 with 2 files';
  });

  await check('the admin grades the first attempt from the detail screen', async () => {
    await admin.page.navigate('/en/admin/assignments/' + assignmentId);
    const ready = await admin.page.waitFor("document.querySelector('form.admin-assignment-grade') !== null");
    expect(ready, 'grade form missing');

    await admin.page.evaluate(`(function(){
      var form = document.querySelectorAll('form.admin-assignment-grade')[0];
      form.querySelector('[name=score]').value = '60';
      form.querySelector('[name=feedback]').value = 'First attempt feedback';
      return true;
    })()`);
    await admin.page.submit('form.admin-assignment-grade', 0);

    const graded = await admin.page.waitFor("document.body.textContent.indexOf('Grade saved') !== -1", 20000);
    expect(graded, 'grading flash missing');
    const badges = await admin.page.evaluate("document.querySelectorAll('form.admin-assignment-grade').length");
    expect(badges === 1, 'expected one attempt row');

    return 'score 60 saved';
  });

  await check('a second attempt is kept and the best grade uses the highest score', async () => {
    await student.page.navigate('/en/student/assignments');
    const best = await student.page.waitFor("document.querySelector('.student-assignment-grade-value').textContent.trim() === '60 / 100'", 15000);
    expect(best, 'best grade did not show 60 / 100');

    await student.page.setFiles('#assignment-files-' + assignmentId, [fixture.second_path]);
    await student.page.submit('.student-assignment-submit');
    const submitted = await student.page.waitFor("document.querySelectorAll('.student-assignment-attempt-list > li').length === 2", 20000);
    expect(submitted, 'second attempt not shown');
    const bestStill = await student.page.evaluate("document.querySelector('.student-assignment-grade-value').textContent.trim()");
    expect(bestStill === '60 / 100', 'best grade changed before grading: ' + bestStill);

    await admin.page.navigate('/en/admin/assignments/' + assignmentId);
    await admin.page.waitFor("document.querySelectorAll('form.admin-assignment-grade').length === 2");
    await admin.page.evaluate(`(function(){
      var form = document.querySelectorAll('form.admin-assignment-grade')[1];
      form.querySelector('[name=score]').value = '95.5';
      form.querySelector('[name=feedback]').value = 'Excellent second attempt';
      return true;
    })()`);
    await admin.page.submit('form.admin-assignment-grade', 1);
    await admin.page.waitFor("document.body.textContent.indexOf('Grade saved') !== -1", 20000);

    await student.page.navigate('/en/student/assignments');
    const bestFinal = await student.page.waitFor("document.querySelector('.student-assignment-grade-value').textContent.trim() === '95.5 / 100'", 15000);
    expect(bestFinal, 'best grade is not 95.5 / 100');
    const feedback = await student.page.evaluate("document.body.textContent.indexOf('Excellent second attempt') !== -1");
    expect(feedback, 'best feedback is not shown');

    return 'attempts 60 + 95.5, best 95.5';
  });

  await check('another student cannot download the submission', async () => {
    const links = await student.page.evaluate("Array.from(document.querySelectorAll('.student-assignment-files a')).map(function(a){ return a.getAttribute('href'); })");
    expect(links.length > 0, 'no submission link to test');

    await outsider.page.login(fixture.outsider_email, fixture.password);
    await outsider.page.navigate('/en/student/assignments');
    const visible = await outsider.page.evaluate("document.querySelectorAll('.student-assignment-card').length");
    expect(visible === 0, 'outsider sees a published assignment from a course they are not enrolled in');

    const status = await outsider.page.evaluate(`fetch(${JSON.stringify(links[0])}, { credentials: 'same-origin' }).then(function(response){ return response.status; })`);
    expect(status === 404, 'outsider download returned ' + status);

    const adminStatus = await admin.page.evaluate(`fetch(${JSON.stringify(links[0])}, { credentials: 'same-origin' }).then(function(response){ return response.status; })`);
    expect(adminStatus === 200, 'admin download returned ' + adminStatus);

    return 'owner/admin 200, outsider 404';
  });

  await check('phone controls keep 44px targets and no horizontal overflow', async () => {
    await student.page.viewport(390, 844, true);
    await student.page.navigate('/en/student/assignments');
    await sleep(300);

    const sizes = await student.page.evaluate(`(function(){
      var button = document.querySelector('.student-assignment-submit .btn');
      var card = document.querySelector('.student-assignment-card');
      return {
        button: button ? Math.round(button.getBoundingClientRect().height) : 0,
        width: card ? Math.round(card.getBoundingClientRect().width) : 0,
        viewport: window.innerWidth,
        scroll: document.documentElement.scrollWidth
      };
    })()`);

    expect(sizes.button >= 44, 'submit button is only ' + sizes.button + 'px high');
    expect(sizes.width <= sizes.viewport, 'assignment card overflows the phone viewport');
    expect(sizes.scroll <= sizes.viewport + 1, 'page scrolls horizontally: ' + sizes.scroll + ' > ' + sizes.viewport);

    return '44px button at 390px';
  });

  await check('no uncaught JavaScript errors were recorded', async () => {
    const errors = admin.page.errors.concat(student.page.errors, outsider.page.errors);
    expect(errors.length === 0, errors.join(' | '));
    return '0 errors';
  });

  cleanupFixture(statePath);

  console.log('----------------------------------------------------------------');
  const passed = results.filter((result) => result.ok).length;
  const failed = results.length - passed;
  console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + results.length + ' total');

  await browserSend('Target.closeTarget', { targetId: admin.targetId });
  await browserSend('Target.closeTarget', { targetId: student.targetId });
  await browserSend('Target.closeTarget', { targetId: outsider.targetId });
  await browserSend('Target.disposeBrowserContext', { browserContextId: admin.browserContextId }).catch(() => {});
  await browserSend('Target.disposeBrowserContext', { browserContextId: student.browserContextId }).catch(() => {});
  await browserSend('Target.disposeBrowserContext', { browserContextId: outsider.browserContextId }).catch(() => {});
  socket.close();

  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.error('[FATAL] ' + error.stack);
  process.exit(1);
});
