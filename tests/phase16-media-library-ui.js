'use strict';

/**
 * Phase 16B — real browser checks for the reusable private media library.
 *
 * Requires:
 *   - test server on http://127.0.0.1:8099 (tests/server.php)
 *   - headless Chrome with --remote-debugging-port=9333
 *   - the visual fixtures (visual.admin@novavix.test)
 *
 * Run: node tests/phase16-media-library-ui.js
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

  await check('the files dialog exposes the media library', async () => {
    await page.navigate(contentPath);
    const ready = await page.waitFor("document.querySelector('[data-action=\\\"lesson-files\\\"]') !== null");
    expect(ready, 'admin content did not render');

    await page.evaluate("document.querySelector('[data-action=\\\"lesson-files\\\"]').click()");
    await page.waitFor("document.querySelector('#admin-files-dialog').open === true");
    const hasButton = await page.evaluate("document.querySelector('[data-action=\\\"open-library\\\"]') !== null");
    expect(hasButton, 'the library button is missing from the files dialog');

    await page.evaluate("document.querySelector('[data-action=\\\"open-library\\\"]').click()");
    const opened = await page.waitFor("document.querySelector('#admin-library-dialog').open === true");
    expect(opened, 'the library dialog did not open');

    return 'library button + dialog';
  });

  await check('library uploads use the private WebP/WebM pipeline and previews are served', async () => {
    await page.setFiles('#admin-library-files', [fixture.image_path, fixture.video_path]);
    const loaded = await page.waitFor("document.querySelectorAll('#admin-library-list .admin-library-card').length === 2", 30000);
    expect(loaded, 'the library list did not receive both uploads');

    const items = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('#admin-library-list .admin-library-card')).map(function(card){
        var img = card.querySelector('img');
        var video = card.querySelector('video source');
        return {
          name: card.querySelector('[data-field="name"]').textContent,
          state: card.querySelector('[data-field="state"]').textContent,
          image: img ? img.getAttribute('src') : '',
          video: video ? video.getAttribute('src') : '',
          mime: video ? video.getAttribute('type') : ''
        };
      });
    })()`);

    expect(items.length === 2, 'expected two library cards');
    expect(items.every((item) => item.state.length > 0), 'library cards have no state badge');
    const image = items.find((item) => item.image);
    const video = items.find((item) => item.video);
    expect(image, 'image preview missing');
    expect(video, 'video preview missing');
    expect(video.mime === 'video/webm', 'video is not WebM');

    const statuses = await page.evaluate(`(function(){
      var urls = [${JSON.stringify(image.image)}, ${JSON.stringify(video.video)}];
      return Promise.all(urls.map(function(url){
        return fetch(url, { credentials: 'same-origin' }).then(function(response){
          return { status: response.status, type: response.headers.get('content-type') || '' };
        });
      }));
    })()`);
    expect(statuses.every((entry) => entry.status === 200), 'a private preview was not served');
    expect(statuses[0].type.indexOf('image/webp') !== -1, 'image preview is not WebP');

    return '2 items, private 200s';
  });

  await check('attaching a library item copies it into the lesson', async () => {
    await page.evaluate("document.querySelector('#admin-library-list [data-action=\\\"library-attach\\\"]').click()");
    const closed = await page.waitFor("document.querySelector('#admin-library-dialog').open === false", 10000);
    expect(closed, 'the library dialog did not close after attaching');

    const stored = await page.waitFor(`(function(){
      return fetch(${JSON.stringify(dataPath)}, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function(response){ return response.json(); }).then(function(payload){
        var sections = payload && payload.data && payload.data.sections ? payload.data.sections : [];
        for (var s = 0; s < sections.length; s++) {
          var lessons = sections[s].lessons || [];
          for (var l = 0; l < lessons.length; l++) {
            if (Number(lessons[l].id) === ${Number(fixture.lesson_id)}) {
              return (lessons[l].files || []).length === 1;
            }
          }
        }
        return false;
      });
    })()`, 20000);
    expect(stored, 'the attached copy is not in the lesson');

    const file = await page.evaluate(`(function(){
      return fetch(${JSON.stringify(dataPath)}, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function(response){ return response.json(); }).then(function(payload){
        var sections = payload.data.sections || [];
        for (var s = 0; s < sections.length; s++) {
          var lessons = sections[s].lessons || [];
          for (var l = 0; l < lessons.length; l++) {
            if (Number(lessons[l].id) === ${Number(fixture.lesson_id)}) {
              var row = (lessons[l].files || [])[0] || null;
              return row ? { name: row.name, url: row.url, thumb: row.thumb_url } : null;
            }
          }
        }
        return null;
      });
    })()`);
    expect(file && file.url, 'the lesson file URL is missing');
    const served = await page.evaluate(`fetch(${JSON.stringify(file.url)}, { credentials: 'same-origin' }).then(function(r){ return r.status; })`);
    expect(served === 200, 'the attached lesson copy is not served');

    return 'independent lesson copy';
  });

  await check('the files dialog shows the attached item and it survives library deletion', async () => {
    const rendered = await page.waitFor("document.querySelectorAll('#admin-files-list [data-file-id]').length === 1", 15000);
    expect(rendered, 'the attached file did not appear in the lesson dialog');

    await page.evaluate("document.querySelector('[data-action=\\\"open-library\\\"]').click()");
    await page.waitFor("document.querySelector('#admin-library-dialog').open === true");
    await page.evaluate("window.confirm = function(){ return true; }; true");

    const before = await page.evaluate("document.querySelectorAll('#admin-library-list .admin-library-card').length");
    await page.evaluate("document.querySelector('#admin-library-list [data-action=\\\"library-delete\\\"]').click()");
    const after = await page.waitFor(`document.querySelectorAll('#admin-library-list .admin-library-card').length === ${before - 1}`, 15000);
    expect(after, 'the library item was not removed from the list');

    const stillThere = await page.evaluate(`(function(){
      return fetch(${JSON.stringify(dataPath)}, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function(response){ return response.json(); }).then(function(payload){
        var sections = payload.data.sections || [];
        for (var s = 0; s < sections.length; s++) {
          var lessons = sections[s].lessons || [];
          for (var l = 0; l < lessons.length; l++) {
            if (Number(lessons[l].id) === ${Number(fixture.lesson_id)}) {
              return (lessons[l].files || []).length === 1;
            }
          }
        }
        return false;
      });
    })()`);
    expect(stillThere, 'deleting the library item removed the lesson copy');

    return 'library delete is reference-safe';
  });

  await check('library controls keep 44px touch targets on a phone viewport', async () => {
    await page.viewport(390, 844, true);
    await sleep(250);

    const sizes = await page.evaluate(`(function(){
      var pick = document.querySelector('#admin-library-dialog .admin-file-pick .btn');
      var actions = Array.from(document.querySelectorAll('#admin-library-list .admin-library-actions .btn'));
      var dialog = document.querySelector('#admin-library-dialog').getBoundingClientRect();
      return {
        pick: pick ? Math.round(pick.getBoundingClientRect().height) : 0,
        actions: actions.map(function(button){ return Math.round(button.getBoundingClientRect().height); }),
        width: Math.round(dialog.width),
        viewport: (document.documentElement.clientWidth || window.innerWidth)
      };
    })()`);

    expect(sizes.pick >= 44, 'library picker is only ' + sizes.pick + 'px high');
    expect(sizes.actions.length >= 2, 'expected attach and delete actions');
    expect(sizes.actions.every((height) => height >= 44), 'a library action is shorter than 44px: ' + sizes.actions.join(', '));
    expect(sizes.width <= sizes.viewport, 'the library dialog overflows the phone viewport');

    await page.evaluate("document.querySelector('[data-action=\\\"close-library\\\"]').click()");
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
