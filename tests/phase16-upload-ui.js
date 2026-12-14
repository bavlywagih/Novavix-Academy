'use strict';

/**
 * Phase 16A — real browser checks for the lesson-media upload queue.
 *
 * Requires:
 *   - test server on http://127.0.0.1:8099 (tests/server.php)
 *   - headless Chrome with --remote-debugging-port=9333
 *   - the visual fixtures (visual.admin@novavix.test)
 *
 * Run: node tests/phase16-upload-ui.js
 *
 * The test drives the real admin dialog, File API, XHR upload and the private
 * media pipeline. It creates a temporary course/lesson and removes it again.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const ADMIN = {
  email: 'visual.admin@novavix.test',
  password: 'VisualPass123!',
};
const PHP = 'C:/xampp/php/php.exe';
const FIXTURES = path.join(__dirname, 'support', 'phase16-upload-fixtures.php');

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
    await sleep(450);
  }

  async viewport(width, height, mobile) {
    await this.send('Emulation.setDeviceMetricsOverride', {
      width,
      height: height || 900,
      deviceScaleFactor: 1,
      mobile: !!mobile,
    });
  }

  async login() {
    await this.navigate('/ar/login');
    await this.waitFor("document.querySelector('form.auth-form') !== null");

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(ADMIN.email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(ADMIN.password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    if (!ok) {
      throw new Error('fixture login failed');
    }
    await sleep(500);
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
  } catch (error) { /* the database may already be gone */ }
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
  await page.login();

  const statePath = path.join(__dirname, '..', 'storage', 'temp', 'p16u-browser-' + process.pid + '.json');
  let fixture = null;
  process.on('exit', function () { cleanupFixture(statePath); });
  fixture = seedFixture(statePath);

  const contentPath = '/ar/admin/courses/' + fixture.course_id + '/content';
  const dataPath = contentPath + '/data';

  const fileCount = () => page.evaluate(`(function(){
    return fetch(${JSON.stringify(dataPath)}, {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function(response){ return response.json(); }).then(function(payload){
      var sections = payload && payload.data && payload.data.sections ? payload.data.sections : [];
      for (var s = 0; s < sections.length; s++) {
        var lessons = sections[s].lessons || [];
        for (var l = 0; l < lessons.length; l++) {
          if (Number(lessons[l].id) === ${Number(fixture.lesson_id)}) {
            return (lessons[l].files || []).length;
          }
        }
      }
      return -1;
    });
  })()`);

  await check('admin content page renders the upload queue controls', async () => {
    await page.navigate(contentPath);
    const ready = await page.waitFor("document.querySelector('[data-action=\\\"lesson-files\\\"]') !== null && document.querySelector('#admin-lesson-files') !== null");
    expect(ready, 'admin content did not render');

    const ui = await page.evaluate(`(function(){
      return {
        uploadButton: document.querySelector('[data-action="upload-files"]') !== null,
        picker: document.querySelector('.admin-file-pick') !== null,
        queue: document.querySelector('[data-upload-queue]') !== null,
        accept: document.querySelector('#admin-lesson-files').getAttribute('accept') || ''
      };
    })()`);

    expect(!ui.uploadButton, 'the old blocking upload button is still present');
    expect(ui.picker, 'the file picker label is missing');
    expect(ui.queue, 'the upload queue container is missing');
    expect(ui.accept.indexOf('video/webm') !== -1, 'video/webm is not accepted');
    return 'instant picker, no upload button';
  });

  await check('selecting files starts per-file uploads immediately', async () => {
    await page.evaluate("document.querySelector('[data-action=\\\"lesson-files\\\"]').click()");
    const opened = await page.waitFor("document.querySelector('#admin-files-dialog').open === true");
    expect(opened, 'files dialog did not open');

    await page.setFiles('#admin-lesson-files', [fixture.image_path, fixture.video_path]);
    const rowsReady = await page.waitFor("document.querySelectorAll('#admin-files-dialog .admin-upload-row').length === 2", 10000);
    expect(rowsReady, 'the queue did not receive both files');

    const queue = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('#admin-files-dialog .admin-upload-row')).map(function(row){
        return {
          name: row.querySelector('strong').textContent,
          status: row.querySelector('[data-field="status"]').textContent,
          value: row.querySelector('progress').value
        };
      });
    })()`);

    expect(queue.length === 2, 'expected two queue rows');
    expect(queue[0].name.length > 0 && queue[1].name.length > 0, 'queue rows are missing names');
    expect(queue[0].status !== '' && queue[1].status !== '', 'queue rows are missing statuses');
    expect(queue.some((row) => ['جارٍ الرفع والتحويل…', 'جارٍ المعالجة…', 'في الانتظار'].indexOf(row.status) !== -1),
      'no row reported an active/queued state: ' + JSON.stringify(queue));

    const badge = await page.evaluate(`(function(){
      var node = document.querySelector('[data-upload-badge]');
      return { hidden: node.hidden, text: node.textContent };
    })()`);
    expect(!badge.hidden && /قيد الرفع|جارٍ|رفع/.test(badge.text), 'the background upload badge is missing: ' + JSON.stringify(badge));
    return queue.map((row) => row.status).join(' / ');
  });

  await check('closing the dialog does not abort the uploads', async () => {
    const closed = await page.evaluate(`(function(){
      document.querySelector('[data-action="close-files"]').click();
      return document.querySelector('#admin-files-dialog').open === false;
    })()`);
    expect(closed, 'the files dialog did not close');

    const done = await page.waitFor("document.querySelector('[data-upload-badge]').hidden === true", 45000);
    expect(done, 'the background queue never reported completion');

    const count = await fileCount();
    expect(count === 2, 'expected two stored files after closing the dialog, got ' + count);
    return '2 files stored after close';
  });

  await check('the background refresh is tracked per lesson', async () => {
    await page.evaluate(`(function(){
      var button = document.querySelector('[data-action="lesson-select"][data-lesson-id="${Number(fixture.lesson2_id)}"]');
      if (!button) { throw new Error('second lesson button missing'); }
      button.click();
      return true;
    })()`);
    await sleep(250);

    await page.evaluate("document.querySelector('[data-action=\\\"lesson-files\\\"]').click()");
    const opened = await page.waitFor("document.querySelector('#admin-files-dialog').open === true");
    expect(opened, 'files dialog did not open for the second lesson');

    const empty = await page.waitFor("document.querySelectorAll('#admin-files-list [data-file-id]').length === 0");
    expect(empty, 'the second lesson inherited stale files');

    await page.evaluate("document.querySelector('[data-action=\\\"close-files\\\"]').click()");
    await page.evaluate(`(function(){
      document.querySelector('[data-action="lesson-select"][data-lesson-id="${Number(fixture.lesson_id)}"]').click();
      return true;
    })()`);
    await sleep(250);
    await page.evaluate("document.querySelector('[data-action=\\\"lesson-files\\\"]').click()");
    expect(await page.waitFor("document.querySelector('#admin-files-dialog').open === true"), 'files dialog did not reopen');

    const rendered = await page.waitFor("document.querySelectorAll('#admin-files-list [data-file-id]').length === 2", 15000);
    expect(rendered, 'opening the other lesson cleared the upload lesson refresh');
    return 'lesson 2 empty, lesson 1 refreshed';
  });

  await check('reopening the dialog shows the refreshed private files', async () => {
    const opened = await page.waitFor("document.querySelector('#admin-files-dialog').open === true");
    expect(opened, 'files dialog is not open');

    const rendered = await page.waitFor("document.querySelectorAll('#admin-files-list [data-file-id]').length === 2", 15000);
    expect(rendered, 'the refreshed file list did not render both files');

    const cards = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('#admin-files-list [data-file-id]')).map(function(card){
        return {
          name: card.querySelector('[data-field="name"]').textContent,
          kind: card.querySelector('img') ? 'image' : 'video',
          src: (card.querySelector('img') || card.querySelector('source')).getAttribute('src') || ''
        };
      });
    })()`);

    expect(cards.length === 2, 'expected two file cards');
    expect(cards.some((card) => card.kind === 'image'), 'the image was not stored');
    expect(cards.some((card) => card.kind === 'video'), 'the video was not stored');
    expect(cards.every((card) => card.src.indexOf('/media/') !== -1), 'a file is not served through the private media route');
    return cards.map((card) => card.kind).join(', ');
  });

  await check('a rejected file reports failure and can be retried or dismissed', async () => {
    await page.setFiles('#admin-lesson-files', [fixture.invalid_path]);
    const failed = await page.waitFor("document.querySelector('#admin-files-dialog .admin-upload-row.is-failed') !== null", 20000);
    expect(failed, 'the invalid file did not report a failed state');

    const before = await fileCount();
    expect(before === 2, 'the rejected file created a database row');

    const failure = await page.evaluate(`(function(){
      var row = document.querySelector('#admin-files-dialog .admin-upload-row.is-failed');
      var retry = row.querySelector('[data-action="upload-retry"]');
      var dismiss = row.querySelector('[data-action="upload-dismiss"]');
      return {
        status: row.querySelector('[data-field="status"]').textContent,
        error: (row.querySelector('.admin-upload-error') || {}).textContent || '',
        retry: !!retry,
        dismiss: !!dismiss
      };
    })()`);

    expect(failure.retry && failure.dismiss, 'retry/dismiss controls are missing');
    expect(failure.error.length > 0, 'the failure reason is not shown');

    await page.evaluate("document.querySelector('#admin-files-dialog [data-action=\\\"upload-retry\\\"]').click()");
    const failedAgain = await page.waitFor("document.querySelector('#admin-files-dialog .admin-upload-row.is-failed') !== null", 20000);
    expect(failedAgain, 'retry did not settle back to failed');

    const afterRetry = await fileCount();
    expect(afterRetry === 2, 'the retry of an invalid file created a row');

    await page.evaluate("document.querySelector('#admin-files-dialog .admin-upload-row.is-failed [data-action=\\\"upload-dismiss\\\"]').click()");
    await sleep(500);
    const remaining = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('#admin-files-dialog .admin-upload-row.is-failed')).map(function(row){
        return {
          id: row.getAttribute('data-upload-id'),
          status: (row.querySelector('[data-field="status"]') || {}).textContent || '',
          text: row.textContent
        };
      });
    })()`);

    expect(remaining.length === 0, 'the failed row was not dismissed: ' + JSON.stringify(remaining));
    return failure.status;
  });

  await check('a lost upload response is reconciled without duplicating the file', async () => {
    const before = await fileCount();
    expect(before === 2, 'expected two files before the reconciliation check');

    const injected = await page.evaluate(`(function(){
      window.__p16NativeSend = XMLHttpRequest.prototype.send;
      window.__p16FailNextUpload = true;
      XMLHttpRequest.prototype.send = function(body){
        if (window.__p16FailNextUpload && typeof FormData !== 'undefined' && body instanceof FormData) {
          window.__p16FailNextUpload = false;
          var successHandler = this.onload;
          var errorHandler = this.onerror;
          this.onload = null;
          this.addEventListener('load', function(){
            if (typeof errorHandler === 'function') {
              errorHandler.call(this, new Event('error'));
            }
          }, { once: true });
          void successHandler;
        }
        return window.__p16NativeSend.apply(this, arguments);
      };
      return true;
    })()`);

    expect(injected, 'the response-loss fault could not be injected');

    await page.setFiles('#admin-lesson-files', [fixture.image_path]);

    const settled = await page.waitFor(`(function(){
      var rows = Array.from(document.querySelectorAll('#admin-files-dialog .admin-upload-row'));
      return rows.some(function(row){
        return row.querySelector('[data-field="status"]').textContent === 'جاهز';
      });
    })()`, 30000);

    expect(settled, 'the lost response did not reconcile to Ready');

    const count = await page.waitFor(`(function(){
      return fetch(${JSON.stringify(dataPath)}, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function(response){ return response.json(); }).then(function(payload){
        var sections = payload && payload.data && payload.data.sections ? payload.data.sections : [];
        for (var s = 0; s < sections.length; s++) {
          var lessons = sections[s].lessons || [];
          for (var l = 0; l < lessons.length; l++) {
            if (Number(lessons[l].id) === ${Number(fixture.lesson_id)}) {
              return (lessons[l].files || []).length === ${before + 1};
            }
          }
        }
        return false;
      });
    })()`, 20000);

    expect(count, 'the reconciled upload was not stored exactly once');

    await page.evaluate("XMLHttpRequest.prototype.send = window.__p16NativeSend; window.__p16FailNextUpload = false; true");

    const rendered = await page.waitFor(`document.querySelectorAll('#admin-files-list [data-file-id]').length === ${before + 1}`, 15000);
    expect(rendered, 'the refreshed list did not include the reconciled file');
    return 'response lost, file stored once';
  });

  await check('queue controls keep 44px touch targets on a phone viewport', async () => {
    await page.viewport(390, 844, true);
    await sleep(250);

    const sizes = await page.evaluate(`(function(){
      var pick = document.querySelector('#admin-files-dialog .admin-file-pick .btn');
      var dialog = document.querySelector('#admin-files-dialog').getBoundingClientRect();
      return {
        pick: pick ? Math.round(pick.getBoundingClientRect().height) : 0,
        width: Math.round(dialog.width),
        viewport: (document.documentElement.clientWidth || window.innerWidth)
      };
    })()`);

    expect(sizes.pick >= 44, 'file picker is only ' + sizes.pick + 'px high');
    expect(sizes.width <= sizes.viewport, 'the dialog overflows the phone viewport');

    await page.setFiles('#admin-lesson-files', [fixture.invalid_path]);
    await page.waitFor("document.querySelector('#admin-files-dialog .admin-upload-row.is-failed') !== null", 20000);

    const actions = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('#admin-files-dialog .admin-upload-action')).map(function(button){
        return Math.round(button.getBoundingClientRect().height);
      });
    })()`);

    expect(actions.length >= 2, 'expected retry and dismiss actions');
    expect(actions.every((height) => height >= 44), 'an upload action is shorter than 44px: ' + actions.join(', '));

    await page.evaluate("document.querySelector('#admin-files-dialog .admin-upload-row.is-failed [data-action=\\\"upload-dismiss\\\"]').click()");
    await page.evaluate("document.querySelector('[data-action=\\\"close-files\\\"]').click()");
    return 'picker and actions >= 44px at 390px';
  });

  await check('no uncaught JavaScript errors were recorded', async () => {
    expect(page.errors.length === 0, page.errors.join(' | '));
    return '0 errors';
  });

  cleanupFixture(statePath);

  console.log('----------------------------------------------------------------');
  const passed = results.filter((result) => result.ok).length;
  const failed = results.length - passed;
  console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + results.length + ' total');

  await browserSend('Target.closeTarget', { targetId });
  await browserSend('Target.disposeBrowserContext', { browserContextId }).catch(() => {});
  socket.close();

  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.error('[FATAL] ' + error.stack);
  process.exit(1);
});
