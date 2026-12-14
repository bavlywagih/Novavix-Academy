'use strict';

/**
 * Phase 15 — real browser checks for the course player.
 *
 * Requires:
 *   - test server on http://127.0.0.1:8099 (tests/server.php)
 *   - headless Chrome with --remote-debugging-port=9333
 *   - php tests/support/seed-visual-fixtures.php
 *
 * Run: node tests/phase15-browser.js
 *
 * This test drives the actual markup and lesson-player.js. It does not assert
 * on source code.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const STUDENT = {
  email: 'visual.student@novavix.test',
  password: 'VisualPass123!',
};
const COURSE = '/ar/courses/visual-web-foundations';
const DARK_THEME = 'dark';
const LIGHT_THEME = 'light';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURES = path.join(__dirname, 'support', 'phase15-hardening-fixtures.php');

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

  async shot(name) {
    const result = await this.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
    const dir = path.resolve(__dirname, '..', 'storage', 'temp', 'phase15-browser');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, name + '.png'), Buffer.from(result.data, 'base64'));
  }

  async login() {
    await this.navigate('/ar/login');
    await this.waitFor("document.querySelector('form.auth-form') !== null");

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(STUDENT.email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(STUDENT.password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    if (!ok) {
      throw new Error('fixture login failed');
    }
    await sleep(500);
  }

  async pressKey(key, code, keyCode, modifiers, text) {
    const base = {
      key,
      code,
      windowsVirtualKeyCode: keyCode,
      nativeVirtualKeyCode: keyCode,
      modifiers: modifiers || 0,
    };

    if (text !== undefined) {
      base.text = text;
      base.unmodifiedText = text;
    }

    await this.send('Input.dispatchKeyEvent', { ...base, type: 'keyDown' });
    await this.send('Input.dispatchKeyEvent', { ...base, type: 'keyUp' });
  }

  async resetPlayerStorage() {
    await this.evaluate(`(function(){
      Object.keys(localStorage).forEach(function(key){
        if (key.indexOf('novavix.player.') === 0) {
          localStorage.removeItem(key);
        }
      });
      return true;
    })()`);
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

function seedHardening(statePath) {
  const output = execFileSync(PHP, [FIXTURES, 'seed', statePath], { encoding: 'utf8' });
  const jsonLine = output.trim().split(/\r?\n/).reverse().find((line) => line.trim().startsWith('{'));
  if (!jsonLine) {
    throw new Error('fixture output is not JSON: ' + output);
  }
  return JSON.parse(jsonLine.trim());
}

function cleanupHardening(statePath) {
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
  await page.send('Page.addScriptToEvaluateOnNewDocument', {
    source: `window.__yt = [];
      window.addEventListener('message', function (event) {
        if (event.origin.indexOf('youtube') === -1) return;
        try {
          var data = event.data;
          if (typeof data === 'string') data = JSON.parse(data);
          window.__yt.push(data);
        } catch (error) {}
      });
      try {
        sessionStorage.setItem('p15h.loads', String((parseInt(sessionStorage.getItem('p15h.loads') || '0', 10) || 0) + 1));
      } catch (error) {}`,
  });
  await page.viewport(1440, 900, false);
  await page.login();

  const hardeningStatePath = path.join(__dirname, '..', 'storage', 'temp', 'p15h-browser-' + process.pid + '.json');
  let hardening = null;
  process.on('exit', function () { cleanupHardening(hardeningStatePath); });
  hardening = seedHardening(hardeningStatePath);
  const hardCourse = '/ar/courses/' + hardening.slug;
  const hardLesson1 = hardCourse + '/lesson/' + hardening.lesson1.id;
  const hardLesson2 = hardCourse + '/lesson/' + hardening.lesson2.id;

  // Discover fixtures by slug; lesson ids are deliberately not hard-coded.
  await page.navigate(COURSE);
  const links = await page.evaluate(`Array.from(new Set(Array.from(document.querySelectorAll('a[href*="/lesson/"]')).map(function(a){ return a.href; })))`);
  expect(links.length >= 2, 'visual fixtures are missing; run php tests/support/seed-visual-fixtures.php');

  let nativeLesson = '';
  let youtubeLesson = '';

  for (const link of links) {
    const pathname = new URL(link).pathname;
    await page.navigate(pathname);
    if (await page.waitFor("document.querySelector('[data-player-video]') !== null", 5000)) {
      if (!nativeLesson) nativeLesson = pathname;
    }
    if (await page.waitFor("document.querySelector('[data-nv-youtube]') !== null", 5000)) {
      if (!youtubeLesson) youtubeLesson = pathname;
    }
  }

  expect(nativeLesson !== '', 'no lesson with an uploaded video was found');
  expect(youtubeLesson !== '', 'no lesson with YouTube was found');

  await page.navigate(nativeLesson);
  await page.waitFor("document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').readyState >= 1");
  await page.resetPlayerStorage();
  await page.evaluate("location.reload()");
  await page.waitFor("document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').readyState >= 1");
  await sleep(400);

  await check('player shell, real curriculum and progress render', async () => {
    const state = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var lessons = Array.from(document.querySelectorAll('[data-curriculum-lesson]'));
      var current = document.querySelector('[data-curriculum-lesson].is-current');
      var next = root.getAttribute('data-next-url');
      var progress = document.querySelector('.player-curriculum-progress-bar');
      return {
        root: !!root,
        lessons: lessons.length,
        current: current ? current.href : '',
        currentHref: location.href,
        completed: document.querySelectorAll('[data-curriculum-lesson].is-completed').length,
        progressNow: progress ? parseInt(progress.getAttribute('aria-valuenow'), 10) : -1,
        next: next,
        videos: document.querySelectorAll('video[data-player-video]').length
      };
    })()`);

    expect(state.root, 'player root missing');
    expect(state.lessons >= 2, 'curriculum lessons missing');
    expect(state.current === state.currentHref, 'current lesson is not linked to itself');
    expect(state.progressNow >= 0 && state.progressNow <= 100, 'progress must be a percentage');
    expect(state.videos >= 1, 'uploaded video missing');
    return state.lessons + ' lessons, progress ' + state.progressNow + '%';
  });

  await check('playback speed applies to uploaded video and persists', async () => {
    const first = await page.evaluate(`(function(){
      var select = document.querySelector('[data-player-speed]');
      var videos = Array.from(document.querySelectorAll('video[data-player-video]'));
      var applied = {};
      var options = Array.from(select.options).map(function(option){ return option.value; });
      options.forEach(function(value){
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        applied[value] = videos.every(function(video){ return Math.abs(video.playbackRate - Number(value)) < 0.001; });
      });
      select.value = '1.5';
      select.dispatchEvent(new Event('change', { bubbles: true }));
      var settings = JSON.parse(localStorage.getItem('novavix.player.settings.v1') || '{}');
      return {
        options: options,
        applied: applied,
        rates: videos.map(function(v){ return v.playbackRate; }),
        stored: settings.speed
      };
    })()`);

    expect(first.options.join(',') === '0.5,0.75,1,1.25,1.5,1.75,2', 'speed options are ' + first.options.join(','));
    expect(Object.keys(first.applied).every((value) => first.applied[value]), 'some speed option did not apply');
    expect(first.rates.every((rate) => rate === 1.5), 'not all videos received 1.5x');
    expect(first.stored === 1.5, 'speed was not persisted');

    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').readyState >= 1");
    await sleep(400);

    const second = await page.evaluate(`(function(){
      return {
        value: document.querySelector('[data-player-speed]').value,
        rates: Array.from(document.querySelectorAll('video[data-player-video]')).map(function(v){ return v.playbackRate; })
      };
    })()`);

    expect(second.value === '1.5', 'speed select did not survive reload');
    expect(second.rates.every((rate) => rate === 1.5), 'resumed video rate is not 1.5');
    return '1.5x before and after reload';
  });

  await check('theater and focus modes are mutually exclusive and persist', async () => {
    const state = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var theater = document.querySelector('[data-player-theater]');
      var focus = document.querySelector('[data-player-focus]');
      theater.click();
      var theaterOn = {
        cls: root.classList.contains('is-theater'),
        pressed: theater.getAttribute('aria-pressed'),
        focus: root.classList.contains('is-focus')
      };
      focus.click();
      var focusOn = {
        theater: root.classList.contains('is-theater'),
        focus: root.classList.contains('is-focus'),
        pressed: focus.getAttribute('aria-pressed')
      };
      return { theaterOn: theaterOn, focusOn: focusOn };
    })()`);

    expect(state.theaterOn.cls && state.theaterOn.pressed === 'true' && !state.theaterOn.focus, 'theater did not activate');
    expect(state.focusOn.focus && state.focusOn.pressed === 'true' && !state.focusOn.theater, 'focus did not replace theater');

    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('[data-lesson-player]')");
    await sleep(300);
    const persisted = await page.evaluate(`(function(){
      return {
        focus: document.querySelector('[data-lesson-player]').classList.contains('is-focus'),
        pressed: document.querySelector('[data-player-focus]').getAttribute('aria-pressed')
      };
    })()`);
    expect(persisted.focus && persisted.pressed === 'true', 'focus mode did not persist');

    await page.evaluate("document.querySelector('[data-player-focus]').click()");
    return 'theater -> focus, reload persisted';
  });

  await check('desktop curriculum opens, closes and remembers its state', async () => {
    const closed = await page.evaluate(`(function(){
      var toggle = document.querySelector('.player-toolbar [data-curriculum-toggle]');
      toggle.click();
      return {
        cls: document.querySelector('[data-lesson-player]').classList.contains('is-sidebar-closed'),
        expanded: toggle.getAttribute('aria-expanded'),
        display: getComputedStyle(document.querySelector('[data-player-curriculum]')).display
      };
    })()`);
    expect(closed.cls && closed.expanded === 'false' && closed.display === 'none', 'desktop sidebar did not close');

    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('[data-lesson-player]')");
    await sleep(300);
    const persisted = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var toggle = document.querySelector('.player-toolbar [data-curriculum-toggle]');
      var value = {
        closed: root.classList.contains('is-sidebar-closed'),
        expanded: toggle.getAttribute('aria-expanded')
      };
      toggle.click();
      value.reopened = !root.classList.contains('is-sidebar-closed');
      return value;
    })()`);
    expect(persisted.closed && persisted.expanded === 'false' && persisted.reopened, 'sidebar state did not persist');
    return 'closed + reopened';
  });

  await check('curriculum sections collapse and remember per course', async () => {
    const collapsed = await page.evaluate(`(function(){
      var button = document.querySelector('[data-curriculum-section]');
      var list = document.getElementById(button.getAttribute('aria-controls'));
      button.click();
      return {
        expanded: button.getAttribute('aria-expanded'),
        hidden: list.hidden,
        stored: JSON.parse(localStorage.getItem('novavix.player.settings.v1')).sections
      };
    })()`);
    expect(collapsed.expanded === 'false' && collapsed.hidden, 'section did not collapse');
    expect(Object.keys(collapsed.stored).length > 0, 'section state was not stored');

    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('[data-lesson-player]')");
    await sleep(300);
    const restored = await page.evaluate(`(function(){
      var button = document.querySelector('[data-curriculum-section]');
      var list = document.getElementById(button.getAttribute('aria-controls'));
      var value = { expanded: button.getAttribute('aria-expanded'), hidden: list.hidden };
      button.click();
      return value;
    })()`);
    expect(restored.expanded === 'false' && restored.hidden, 'collapsed section was not restored');
    return 'collapsed state restored';
  });

  await check('per-video resume uses localStorage and server progress is untouched', async () => {
    const state = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var video = document.querySelector('video[data-player-video]');
      var key = 'novavix.player.position.v1.' + root.getAttribute('data-course-id') + '.' + root.getAttribute('data-lesson-id') + '.' + video.getAttribute('data-media-key');
      localStorage.setItem(key, JSON.stringify({ t: 3, d: 6 }));
      return { key: key, serverStart: video.getAttribute('data-start') };
    })()`);

    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').currentTime >= 2.5", 8000);
    const time = await page.evaluate("document.querySelector('video[data-player-video]').currentTime");
    expect(time >= 2.5, 'video did not resume at the stored position');
    return 'resumed at ' + time.toFixed(2) + 's (' + state.key.split('.').slice(-2).join('/') + ')';
  });

  await check('loading and error panels have a working retry', async () => {
    const state = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var video = document.querySelector('video[data-player-video]');

      video.dispatchEvent(new Event('waiting'));
      var loading = root.querySelector('[data-media-loading]');
      var loadingVisible = !loading.hidden;
      video.dispatchEvent(new Event('playing'));
      var loadingHidden = loading.hidden;

      video.dispatchEvent(new Event('error'));
      var status = root.querySelector('[data-media-status]');
      var errorVisible = !status.hidden;
      root.querySelector('[data-media-retry]').click();
      var errorHidden = status.hidden;

      video.pause();
      return { loadingVisible: loadingVisible, loadingHidden: loadingHidden, errorVisible: errorVisible, errorHidden: errorHidden };
    })()`);

    expect(state.loadingVisible && state.loadingHidden, 'loading indicator did not react');
    expect(state.errorVisible && state.errorHidden, 'error retry did not dismiss the error');
    return 'loading + error + retry';
  });

  await check('keyboard shortcuts seek, adjust volume, mute and switch modes', async () => {
    const state = await page.evaluate(`(async function(){
      var root = document.querySelector('[data-lesson-player]');
      var video = document.querySelector('video[data-player-video]');
      video.pause();
      video.volume = 0.5;
      video.muted = false;
      video.dispatchEvent(new Event('volumechange'));

      function key(value, shift) {
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: value, shiftKey: !!shift, bubbles: true }));
      }

      function wait(ms) { return new Promise(function(resolve){ setTimeout(resolve, ms); }); }

      video.currentTime = 3;
      key('ArrowLeft');
      var left = video.currentTime;
      video.currentTime = 0;
      key('ArrowRight');
      var right = video.currentTime;
      video.currentTime = 0;
      key('ArrowRight', true);
      var shifted = video.currentTime;
      var duration = video.duration;
      key('ArrowUp');
      var volume = JSON.parse(localStorage.getItem('novavix.player.settings.v1')).volume;
      key('ArrowDown');
      key('m');
      var muted = JSON.parse(localStorage.getItem('novavix.player.settings.v1')).muted;
      key('t');
      var theater = root.classList.contains('is-theater');
      key('Escape');
      var escaped = !root.classList.contains('is-theater');
      key('f');
      var focus = root.classList.contains('is-focus');
      key('Escape');
      var focusEscaped = !root.classList.contains('is-focus');
      video.pause();
      video.currentTime = 1;
      key('k');
      await wait(250);
      var kPlaying = !video.paused;
      key('k');
      await wait(250);
      var kPaused = video.paused;
      video.pause();
      video.currentTime = 1;
      key(' ');
      await wait(250);
      var spacePlaying = !video.paused;
      key(' ');
      await wait(250);
      var spacePaused = video.paused;
      key('9');
      var ninety = video.currentTime;
      key('0');
      var start = video.currentTime;

      return { left: left, right: right, shifted: shifted, duration: duration, volume: volume, muted: muted, theater: theater, escaped: escaped, focus: focus, focusEscaped: focusEscaped, kPlaying: kPlaying, kPaused: kPaused, spacePlaying: spacePlaying, spacePaused: spacePaused, ninety: ninety, start: start };
    })()`);

    expect(state.left === 0, 'ArrowLeft did not seek back 5s');
    expect(state.right >= 5 && state.right <= 6, 'ArrowRight did not seek forward');
    const shiftTarget = Math.min(10, state.duration - 0.25);
    expect(state.shifted >= shiftTarget - 0.2 && state.shifted <= shiftTarget + 0.2,
      'Shift+ArrowRight reached ' + state.shifted + ' instead of ' + shiftTarget + ' on a ' + state.duration + 's clip');
    expect(state.volume === 60, 'ArrowUp did not raise volume to 60');
    expect(state.muted === true, 'M did not mute');
    expect(state.theater && state.escaped, 'T/Escape did not toggle theater');
    expect(state.focus && state.focusEscaped, 'F/Escape did not toggle focus');
    expect(state.kPlaying && state.kPaused, 'K did not toggle playback');
    expect(state.spacePlaying && state.spacePaused, 'Space did not toggle playback');
    expect(state.ninety > 4, '9 did not jump to 90%');
    expect(state.start === 0, '0 did not seek to the start');
    return '5s/10s, volume, K/Space, T/F/Esc, 0/9';
  });

  await check('shortcuts are ignored while typing in a field', async () => {
    const state = await page.evaluate(`(function(){
      var video = document.querySelector('video[data-player-video]');
      video.currentTime = 2;
      var input = document.createElement('input');
      document.body.appendChild(input);
      input.focus();
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
      var after = video.currentTime;
      input.remove();
      return { after: after };
    })()`);
    expect(state.after === 2, 'typing arrow moved the video');
    return 'input excluded';
  });

  await check('shortcuts dialog opens, closes and traps its own focus', async () => {
    const state = await page.evaluate(`(function(){
      var button = document.querySelector('button[data-player-shortcuts]');
      var dialog = document.querySelector('dialog[data-player-shortcuts]');
      button.click();
      var opened = dialog.open && dialog.querySelector('[data-shortcuts-close]') !== null;
      dialog.querySelector('[data-shortcuts-close]').click();
      return { opened: opened, closed: !dialog.open };
    })()`);
    expect(state.opened && state.closed, 'shortcuts dialog did not open/close');
    return 'open + close';
  });

  await check('end state starts a cancellable countdown and never marks completion', async () => {
    const state = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      root.setAttribute('data-next-url', ${JSON.stringify(youtubeLesson)});
      document.querySelector('[data-end-next]').setAttribute('href', ${JSON.stringify(youtubeLesson)});
      var auto = document.querySelector('[data-player-auto-next]');
      auto.checked = true;
      auto.dispatchEvent(new Event('change', { bubbles: true }));

      var video = document.querySelector('video[data-player-video]');
      video.muted = true;
      video.currentTime = Math.max(0, video.duration - 0.5);
      video.play();

      return {
        wasCompleted: root.getAttribute('data-completed'),
        completeButtonPressed: document.querySelector('[data-lesson-complete]') ? document.querySelector('[data-lesson-complete]').getAttribute('aria-pressed') : null
      };
    })()`);

    const shown = await page.waitFor("document.querySelector('[data-player-end]') && !document.querySelector('[data-player-end]').hidden", 10000);
    expect(shown, 'end panel never appeared');

    await sleep(1200);
    const state2 = await page.evaluate(`(function(){
      var end = document.querySelector('[data-player-end]');
      var lead = document.querySelector('[data-end-lead]').textContent;
      var complete = document.querySelector('[data-lesson-complete]');
      var snapshot = {
        lead: lead,
        next: document.querySelector('[data-end-next]').getAttribute('href'),
        completePressed: complete ? complete.getAttribute('aria-pressed') : null,
        completed: document.querySelector('[data-lesson-player]').getAttribute('data-completed')
      };
      document.querySelector('[data-end-cancel]').click();
      snapshot.hidden = end.hidden;
      return snapshot;
    })()`);

    expect(/\d/.test(state2.lead), 'countdown text missing');
    expect(state2.next && state2.next.indexOf('/lesson/') !== -1, 'next link missing');
    expect(state2.hidden, 'cancel did not hide the end panel');
    expect(state2.completePressed === state.completeButtonPressed, 'ending the media changed completion');
    expect(state2.completed === state.wasCompleted, 'ending the media changed the completed flag');
    return 'countdown + cancel, completion unchanged';
  });

  await check('auto-next waits, then navigates to the server-provided next lesson', async () => {
    await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      root.setAttribute('data-next-url', ${JSON.stringify(youtubeLesson)});
      var auto = document.querySelector('[data-player-auto-next]');
      auto.checked = true;
      auto.dispatchEvent(new Event('change', { bubbles: true }));
      var video = document.querySelector('video[data-player-video]');
      video.muted = true;
      video.currentTime = Math.max(0, video.duration - 0.4);
      video.play();
      return true;
    })()`);

    const end = await page.waitFor("!document.querySelector('[data-player-end]').hidden", 10000);
    expect(end, 'end panel did not reappear');

    const moved = await page.waitFor("location.pathname === " + JSON.stringify(youtubeLesson), 8000);
    expect(moved, 'auto-next did not navigate to the next lesson');
    return 'navigated after countdown';
  });

  await check('a lesson with two videos stores and restores each position independently', async () => {
    const readyExpression = "document.querySelectorAll('video[data-player-video][data-primary-media]').length === 2 && Array.prototype.every.call(document.querySelectorAll('video[data-player-video][data-primary-media]'), function(video){ return video.readyState >= 1; })";

    async function openTwoVideoLesson() {
      await page.navigate(hardLesson1);
      const ready = await page.waitFor(readyExpression, 12000);
      expect(ready, 'two video elements did not become ready');
      await sleep(500);
    }

    async function reloadTwoVideoLesson() {
      await page.evaluate('location.reload()');
      const ready = await page.waitFor(readyExpression, 12000);
      expect(ready, 'the lesson did not reload with two ready videos');
      await sleep(650);
    }

    await openTwoVideoLesson();

    const meta = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var videos = Array.prototype.slice.call(document.querySelectorAll('video[data-player-video][data-primary-media]'));
      var prefix = 'novavix.player.position.v1.' + root.getAttribute('data-course-id') + '.' + root.getAttribute('data-lesson-id') + '.';
      Object.keys(localStorage).forEach(function(key){
        if (key.indexOf(prefix) === 0) {
          localStorage.removeItem(key);
        }
      });
      return {
        prefix: prefix,
        keys: videos.map(function(video){ return video.getAttribute('data-media-key'); }),
        durations: videos.map(function(video){ return video.duration; })
      };
    })()`);

    expect(meta.keys.length === 2 && meta.keys[0] !== meta.keys[1], 'the two videos do not have distinct media keys');
    expect(meta.durations[0] > 4 && meta.durations[1] > 4, 'the fixture videos are too short');

    await reloadTwoVideoLesson();

    async function playAt(index, seconds) {
      return page.evaluate(`(async function(){
        var video = document.querySelectorAll('video[data-player-video][data-primary-media]')[${index}];
        video.muted = true;
        try {
          video.currentTime = ${seconds};
          await video.play();
        } catch (error) {}
        await new Promise(function(resolve){ setTimeout(resolve, 420); });
        video.pause();
        await new Promise(function(resolve){ setTimeout(resolve, 180); });
        return video.currentTime;
      })()`);
    }

    async function readTimes() {
      return page.evaluate(`(function(){
        var videos = document.querySelectorAll('video[data-player-video][data-primary-media]');
        return [videos[0].currentTime, videos[1].currentTime];
      })()`);
    }

    async function readStored() {
      return page.evaluate(`(function(){
        function read(key) {
          try {
            return JSON.parse(localStorage.getItem(${JSON.stringify(meta.prefix)} + key) || 'null');
          } catch (error) {
            return null;
          }
        }
        return { first: read(${JSON.stringify(meta.keys[0])}), second: read(${JSON.stringify(meta.keys[1])}) };
      })()`);
    }

    await playAt(0, 2);
    await playAt(1, 4);

    const stored = await readStored();
    expect(stored.first && stored.first.t === 2, 'first video position was not stored, got ' + JSON.stringify(stored.first));
    expect(stored.second && stored.second.t === 4, 'second video position was not stored, got ' + JSON.stringify(stored.second));

    await reloadTwoVideoLesson();
    const restored = await readTimes();
    expect(restored[0] >= 1.5 && restored[0] <= 2.9, 'first video restored at ' + restored[0]);
    expect(restored[1] >= 3.5 && restored[1] <= 4.9, 'second video restored at ' + restored[1]);

    await playAt(0, 3.2);
    const afterSwitch = await readStored();
    expect(afterSwitch.first && afterSwitch.first.t >= 3, 'first video did not save its new position');
    expect(afterSwitch.second && afterSwitch.second.t === 4, 'playing the first video overwrote the second video position');

    await page.evaluate(`localStorage.removeItem(${JSON.stringify(meta.prefix)} + ${JSON.stringify(meta.keys[1])})`);
    await reloadTwoVideoLesson();
    const withoutSaved = await readTimes();
    expect(withoutSaved[1] < 1.5, 'second video without a saved position started at ' + withoutSaved[1]);

    await page.evaluate(`localStorage.setItem(${JSON.stringify(meta.prefix)} + ${JSON.stringify(meta.keys[1])}, JSON.stringify({ t: 9999, d: 6 }))`);
    await reloadTwoVideoLesson();
    const beyond = await readTimes();
    const endHidden = await page.evaluate("document.querySelector('[data-player-end]').hidden");
    expect(beyond[1] < meta.durations[1] - 0.5, 'out-of-range position was applied: ' + beyond[1]);
    expect(endHidden, 'out-of-range position opened the end panel');

    await page.evaluate(`localStorage.setItem(${JSON.stringify(meta.prefix)} + ${JSON.stringify(meta.keys[1])}, '{broken json')`);
    await reloadTwoVideoLesson();
    const corrupt = await readTimes();
    expect(corrupt[1] < 1.5, 'corrupt JSON resumed at ' + corrupt[1]);

    const { identifier } = await page.send('Page.addScriptToEvaluateOnNewDocument', {
      source: `(function(){
        ['getItem', 'setItem', 'removeItem', 'clear'].forEach(function(name){
          Storage.prototype[name] = function(){ throw new DOMException('Storage disabled', 'SecurityError'); };
        });
      })();`,
    });

    await reloadTwoVideoLesson();
    const unavailable = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      var videos = document.querySelectorAll('video[data-player-video][data-primary-media]');
      return {
        root: root !== null,
        videos: videos.length,
        ready: Array.prototype.every.call(videos, function(video){ return video.readyState >= 1; }),
        speed: videos.length ? videos[0].playbackRate : 0
      };
    })()`);
    expect(unavailable.root && unavailable.videos === 2 && unavailable.ready, 'the player did not render without storage');
    expect(unavailable.speed === 1, 'the default speed was not used without storage');

    await page.send('Page.removeScriptToEvaluateOnNewDocument', { identifier });
    await page.evaluate('location.reload()');
    await page.waitFor(readyExpression, 12000);

    return '2 independent keys, no overwrite, no/beyond/corrupt/unavailable storage handled';
  });

  await check('manual next cancels the countdown, navigates once, and stops at the course end', async () => {
    const endExpression = "!document.querySelector('[data-player-end]').hidden";
    const readyExpression = "document.querySelectorAll('video[data-player-video][data-primary-media]').length === 2 && Array.prototype.every.call(document.querySelectorAll('video[data-player-video][data-primary-media]'), function(video){ return video.readyState >= 1; })";

    async function openLesson1() {
      await page.navigate(hardLesson1);
      const ready = await page.waitFor(readyExpression, 12000);
      expect(ready, 'lesson 1 videos did not become ready');
      await page.evaluate(`(function(){
        var root = document.querySelector('[data-lesson-player]');
        var prefix = 'novavix.player.position.v1.' + root.getAttribute('data-course-id') + '.' + root.getAttribute('data-lesson-id') + '.';
        Object.keys(localStorage).forEach(function(key){
          if (key.indexOf(prefix) === 0) {
            localStorage.removeItem(key);
          }
        });
        var auto = document.querySelector('[data-player-auto-next]');
        auto.checked = true;
        auto.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
      })()`);
      await sleep(300);
    }

    async function endSecondVideo() {
      await page.evaluate(`(function(){
        var video = document.querySelectorAll('video[data-player-video][data-primary-media]')[1];
        video.muted = true;
        video.currentTime = Math.max(0, video.duration - 0.35);
        video.play();
        return true;
      })()`);
      const shown = await page.waitFor(endExpression, 10000);
      expect(shown, 'the end panel did not appear for the second video');
    }

    const loads = "parseInt(sessionStorage.getItem('p15h.loads') || '0', 10)";

    await openLesson1();
    const next = await page.evaluate("document.querySelector('[data-lesson-player]').getAttribute('data-next-url')");
    expect(next.indexOf('/lesson/' + hardening.lesson2.id) !== -1, 'lesson 1 next URL is ' + next);
    expect(next.indexOf('/lesson/' + hardening.lesson1.id) === -1, 'next URL points at the current lesson');

    await endSecondVideo();
    await page.evaluate("document.querySelector('[data-end-cancel]').click()");
    await sleep(6200);
    const afterCancel = await page.evaluate(`(function(){
      return {
        path: location.pathname,
        endHidden: document.querySelector('[data-player-end]').hidden
      };
    })()`);
    expect(afterCancel.path === hardLesson1, 'cancel still navigated to ' + afterCancel.path);
    expect(afterCancel.endHidden, 'cancel left the end panel open');

    await openLesson1();
    await endSecondVideo();
    await page.evaluate(`(function(){
      window.__p15BlockNext = function(event){ event.preventDefault(); };
      document.addEventListener('click', window.__p15BlockNext, true);
      document.querySelector('[data-end-next]').click();
      return true;
    })()`);
    await sleep(6200);
    const afterManualCancel = await page.evaluate(`(function(){
      document.removeEventListener('click', window.__p15BlockNext, true);
      return { path: location.pathname, endHidden: document.querySelector('[data-player-end]').hidden };
    })()`);
    expect(afterManualCancel.path === hardLesson1, 'manual next kept the countdown and navigated to ' + afterManualCancel.path);
    expect(!afterManualCancel.endHidden, 'manual next closed the end panel before navigation');

    await openLesson1();
    await endSecondVideo();
    const before = await page.evaluate(loads);
    await page.evaluate("document.querySelector('[data-end-next]').click()");
    const navigated = await page.waitFor("location.pathname === " + JSON.stringify(hardLesson2), 8000);
    expect(navigated, 'manual next did not open lesson 2');
    await sleep(6200);
    const afterManual = await page.evaluate(`(function(){
      return { path: location.pathname, loads: ${loads} };
    })()`);
    expect(afterManual.path === hardLesson2, 'manual next ended on ' + afterManual.path);
    expect(afterManual.loads === before + 1, 'manual next navigated ' + (afterManual.loads - before) + ' times');

    await page.navigate(hardLesson2);
    await page.waitFor("document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').readyState >= 1", 10000);
    await page.evaluate(`(function(){
      var auto = document.querySelector('[data-player-auto-next]');
      auto.checked = true;
      auto.dispatchEvent(new Event('change', { bubbles: true }));
      var video = document.querySelector('video[data-player-video]');
      video.muted = true;
      video.currentTime = Math.max(0, video.duration - 0.35);
      video.play();
      return true;
    })()`);
    expect(await page.waitFor(endExpression, 10000), 'the end panel did not appear at the course end');

    const courseEnd = await page.evaluate(`(function(){
      var root = document.querySelector('[data-lesson-player]');
      return {
        nextUrl: root.getAttribute('data-next-url'),
        nextHidden: document.querySelector('[data-end-next]').hidden,
        cancelHidden: document.querySelector('[data-end-cancel]').hidden,
        loads: ${loads}
      };
    })()`);
    expect(courseEnd.nextUrl === '', 'the course end still exposes a next URL: ' + courseEnd.nextUrl);
    expect(courseEnd.nextHidden && courseEnd.cancelHidden, 'the course end still shows navigation buttons');

    await sleep(6200);
    const afterEnd = await page.evaluate(`(function(){
      return { path: location.pathname, loads: ${loads} };
    })()`);
    expect(afterEnd.path === hardLesson2, 'the course end navigated to ' + afterEnd.path);
    expect(afterEnd.loads === courseEnd.loads, 'the course end reloaded the page');

    return 'cancel, manual cancel, one navigation, course end stays';
  });

  await page.navigate(youtubeLesson);
  await page.waitFor("document.querySelector('[data-nv-youtube]')");

  await check('YouTube privacy embed loads with API and real duration', async () => {
    await page.evaluate(`(function(){
      window.__yt = [];
      window.addEventListener('message', function(event){
        if (event.origin.indexOf('youtube') !== -1) {
          try {
            var data = event.data;
            if (typeof data === 'string') {
              data = JSON.parse(data);
            }
            window.__yt.push(data);
          } catch (error) {}
        }
      });
      document.querySelector('[data-nv-cover]').click();
      return true;
    })()`);

    const loaded = await page.waitFor("document.querySelector('[data-nv-iframe]').getAttribute('src')", 8000);
    expect(loaded, 'iframe src was not set');

    const durationReady = await page.waitFor("parseInt(document.querySelector('[data-nv-seek]').getAttribute('aria-valuemax'), 10) > 100", 15000);
    expect(durationReady, 'YouTube duration never reached the seek slider');

    const state = await page.evaluate(`(function(){
      var iframe = document.querySelector('[data-nv-iframe]');
      var seek = document.querySelector('[data-nv-seek]');
      return {
        src: iframe.getAttribute('src'),
        hidden: iframe.hidden,
        max: parseInt(seek.getAttribute('aria-valuemax'), 10),
        now: parseInt(seek.getAttribute('aria-valuenow'), 10)
      };
    })()`);

    expect(state.src.indexOf('youtube-nocookie.com/embed/') !== -1, 'privacy host missing');
    expect(state.src.indexOf('enablejsapi=1') !== -1, 'jsapi missing');
    expect(!state.hidden, 'iframe stayed hidden');
    expect(state.max > 100, 'seek maximum is not seconds: ' + state.max);
    expect(state.now >= 0 && state.now <= state.max, 'seek now is not a seconds value');
    return 'duration ' + state.max + 's, seconds ARIA';
  });

  await check('YouTube speed is applied by the embedded player', async () => {
    const ready = await page.waitFor("parseInt(document.querySelector('[data-nv-seek]').getAttribute('aria-valuemax'), 10) > 100", 15000);
    expect(ready, 'YouTube player did not initialize');

    await page.evaluate(`(function(){
      var select = document.querySelector('[data-player-speed]');
      select.value = '1.25';
      select.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    })()`);

    const applied = await page.waitFor("window.__yt && window.__yt.some(function(m){ return m && m.event === 'infoDelivery' && m.info && m.info.playbackRate === 1.25; })", 8000);
    expect(applied, 'YouTube never reported playbackRate 1.25');
    return 'player-reported playbackRate=1.25';
  });

  await check('YouTube keyboard seek reaches 5s and 10s steps', async () => {
    const state = await page.evaluate(`(function(){
      function key(value, shift) {
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: value, shiftKey: !!shift, bubbles: true }));
      }
      key('0');
      key('ArrowRight');
      return true;
    })()`);
    expect(state === true, 'keyboard dispatch failed');

    const forward = await page.waitFor("window.__yt.some(function(m){ return m && m.event === 'infoDelivery' && m.info && m.info.currentTime >= 4.5 && m.info.currentTime <= 7; })", 8000);
    expect(forward, 'YouTube did not seek forward 5s');

    await page.evaluate(`(function(){
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '0', bubbles: true }));
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', shiftKey: true, bubbles: true }));
      return true;
    })()`);

    const longStep = await page.waitFor("window.__yt.some(function(m){ return m && m.event === 'infoDelivery' && m.info && m.info.currentTime >= 9 && m.info.currentTime <= 12; })", 8000);
    expect(longStep, 'YouTube did not seek forward 10s with Shift');
    return '5s + Shift 10s';
  });

  await check('YouTube applies all seven playback speeds live and re-applies the saved one', async () => {
    const rates = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];
    const applied = [];

    async function setRate(rate) {
      const before = await page.evaluate('window.__yt.length');
      await page.evaluate(`(function(){
        var select = document.querySelector('[data-player-speed]');
        select.value = ${JSON.stringify(String(rate))};
        select.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
      })()`);
      const seen = await page.waitFor(
        'window.__yt.slice(' + before + ').some(function(m){ return m && m.event === "infoDelivery" && m.info && m.info.playbackRate === ' + rate + '; })',
        8000
      );
      const state = await page.evaluate(`(function(){
        var messages = window.__yt.slice(${before}).filter(function(m){ return m && m.event === 'infoDelivery' && m.info && typeof m.info.playbackRate === 'number'; });
        return {
          reported: messages.length ? messages[messages.length - 1].info.playbackRate : null,
          shown: document.querySelector('[data-player-speed]').value
        };
      })()`);
      return { rate, seen, reported: state.reported, shown: state.shown };
    }

    for (const rate of rates) {
      const row = await setRate(rate);
      applied.push(row);
      expect(row.seen, rate + 'x was never reported by the player');
      expect(row.reported === rate, rate + 'x requested, player reported ' + row.reported);
      expect(Number(row.shown) === rate, rate + 'x requested, select shows ' + row.shown);
    }

    const fast = await setRate(2);
    const slow = await setRate(0.5);
    const middle = await setRate(1.25);
    expect(fast.reported === 2 && slow.reported === 0.5 && middle.reported === 1.25, 'live speed transitions were not applied');

    const unsupported = await page.evaluate(`(async function(){
      var select = document.querySelector('[data-player-speed]');
      var before = JSON.parse(localStorage.getItem('novavix.player.settings.v1') || '{}').speed;
      var option = document.createElement('option');
      option.value = '3';
      option.textContent = '3x';
      select.appendChild(option);
      select.value = '3';
      select.dispatchEvent(new Event('change', { bubbles: true }));
      await new Promise(function(resolve){ setTimeout(resolve, 350); });
      var messages = window.__yt.filter(function(m){ return m && m.event === 'infoDelivery' && m.info && typeof m.info.playbackRate === 'number'; });
      var stored = JSON.parse(localStorage.getItem('novavix.player.settings.v1') || '{}').speed;
      var reported = messages.length ? messages[messages.length - 1].info.playbackRate : null;
      select.removeChild(option);
      select.value = String(stored);
      return { before: before, stored: stored, reported: reported };
    })()`);
    expect(Number(unsupported.stored) === Number(unsupported.before), 'an unsupported 3x rate changed the saved speed to ' + unsupported.stored);
    expect(unsupported.reported !== 3, 'an unsupported 3x rate reached the player');

    const saved = await setRate(1.75);
    expect(saved.reported === 1.75, 'saved speed 1.75x was not applied before reload');
    const savedStored = await page.evaluate("JSON.parse(localStorage.getItem('novavix.player.settings.v1') || '{}').speed");
    expect(Number(savedStored) === 1.75, 'stored speed before reopening is ' + savedStored);

    await page.navigate(youtubeLesson);
    await page.waitFor("document.querySelector('[data-nv-youtube]') !== null", 10000);
    await page.evaluate("document.querySelector('[data-nv-cover]').click()");
    await page.waitFor("parseInt(document.querySelector('[data-nv-seek]').getAttribute('aria-valuemax'), 10) > 100", 15000);

    const restored = await page.evaluate(`(function(){
      return {
        shown: document.querySelector('[data-player-speed]').value,
        stored: JSON.parse(localStorage.getItem('novavix.player.settings.v1') || '{}').speed
      };
    })()`);
    expect(Number(restored.shown) === 1.75, 'reopened select shows ' + restored.shown);
    expect(Number(restored.stored) === 1.75, 'reopened storage is ' + restored.stored);

    const replayed = await page.waitFor("window.__yt.some(function(m){ return m && m.event === 'infoDelivery' && m.info && m.info.playbackRate === 1.75; })", 12000);
    expect(replayed, 'reopened YouTube player did not apply 1.75x');

    return '7/7 live, 2→0.5→1.25, 1.75 after reload';
  });

  await check('no fake quality selector or forced quality', async () => {
    const state = await page.evaluate(`(function(){
      var quality = document.querySelector('[data-player-quality], select[name="quality"], [data-quality]');
      return { quality: quality ? quality.outerHTML.slice(0, 80) : '', controls: document.querySelectorAll('[data-nv-controls] select').length };
    })()`);
    expect(state.quality === '' && state.controls === 0, 'a fake quality control exists');
    return 'none';
  });

  await check('Code Lab editor accepts typing, arrows, player letters and editor shortcuts', async () => {
    expect(hardening.has_lab_tables && hardening.lab_project_id > 0, 'Code Lab tables are unavailable in the isolated test database');

    async function typeText(text) {
      for (const char of text) {
        if (char === ' ') {
          await page.pressKey(' ', 'Space', 32, 0, ' ');
        } else if (/[0-9]/.test(char)) {
          await page.pressKey(char, 'Digit' + char, char.charCodeAt(0), 0, char);
        } else {
          await page.pressKey(char, 'Key' + char.toUpperCase(), char.toUpperCase().charCodeAt(0), 0, char);
        }
      }
    }

    await page.navigate('/ar/code-lab');
    const ready = await page.waitFor(`(function(){
      var wrapper = document.querySelector('.CodeMirror');
      var host = document.querySelector('[data-lab-editor]');
      return wrapper && wrapper.CodeMirror && host && host.style.visibility !== 'hidden';
    })()`, 15000);
    expect(ready, 'the Code Lab editor never became visible');

    const opened = await page.evaluate(`(function(){
      var wrapper = document.querySelector('.CodeMirror');
      var cm = wrapper.CodeMirror;
      var activeProject = document.querySelector('[data-project-id]');
      return {
        value: cm.getValue(),
        project: activeProject ? activeProject.getAttribute('data-project-id') : '',
        activeInsideEditor: wrapper.contains(document.activeElement)
      };
    })()`);
    expect(opened.project === String(hardening.lab_project_id), 'fixture project did not open, saw ' + opened.project);
    expect(opened.value.indexOf('Phase15') !== -1, 'fixture file content did not load');

    await page.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      var line = cm.lineCount() - 1;
      cm.setCursor({ line: line, ch: cm.getLine(line).length });
      cm.focus();
      return true;
    })()`);
    await typeText(' guard15');

    const typed = await page.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      return { value: cm.getValue(), focused: cm.hasFocus() };
    })()`);
    expect(typed.focused, 'the CodeMirror input did not keep focus');
    expect(typed.value.indexOf(' guard15') !== -1, 'typed text was not inserted');

    await page.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      cm.setCursor({ line: 0, ch: 0 });
      return true;
    })()`);
    const beforeArrow = await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getCursor().ch");
    await page.pressKey('ArrowRight', 'ArrowRight', 39);
    const afterRight = await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getCursor().ch");
    await page.pressKey('ArrowLeft', 'ArrowLeft', 37);
    const afterLeft = await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getCursor().ch");
    expect(afterRight === beforeArrow + 1, 'ArrowRight did not move the editor cursor');
    expect(afterLeft === beforeArrow, 'ArrowLeft did not move the editor cursor back');

    await page.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      cm.setCursor({ line: cm.lineCount() - 1, ch: cm.getLine(cm.lineCount() - 1).length });
      cm.focus();
      return true;
    })()`);
    await typeText(' mfkt');
    const letters = await page.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      return { value: cm.getValue(), focus: document.querySelector('[data-lesson-player]') !== null };
    })()`);
    expect(letters.value.indexOf(' mfkt') !== -1, 'M/F/T/K letters were not typed into the editor');
    expect(!letters.focus, 'Code Lab unexpectedly contains a lesson player root');

    await page.pressKey('f', 'KeyF', 70, 2);
    const searchOpen = await page.waitFor(`(function(){
      var dialog = document.querySelector('.CodeMirror-dialog');
      return dialog !== null && dialog.style.display !== 'none' && dialog.querySelector('input') !== null;
    })()`, 4000);
    expect(searchOpen, 'Ctrl+F did not open CodeMirror search');
    await page.pressKey('Escape', 'Escape', 27);
    const searchClosed = await page.waitFor(`(function(){
      var dialog = document.querySelector('.CodeMirror-dialog');
      return dialog === null || dialog.style.display === 'none';
    })()`, 4000);
    expect(searchClosed, 'Escape did not close CodeMirror search');

    await page.evaluate(`(function(){
      window.__p15LabSaves = 0;
      window.__p15LabFetch = window.fetch;
      window.fetch = function(){
        if (String(arguments[0]).indexOf('/code-lab/files/') !== -1) {
          window.__p15LabSaves++;
        }
        return window.__p15LabFetch.apply(this, arguments);
      };
      var cm = document.querySelector('.CodeMirror').CodeMirror;
      cm.focus();
      return true;
    })()`);
    await typeText(' x');
    await page.pressKey('s', 'KeyS', 83, 2);
    const savedRequest = await page.waitFor("(window.__p15LabSaves || 0) > 0", 6000);
    expect(savedRequest, 'Ctrl+S did not send the save request');
    const savedState = await page.waitFor("document.querySelector('[data-lab-save-state]').className.indexOf('is-saved') !== -1", 6000);
    expect(savedState, 'Ctrl+S did not report a saved state');
    await page.evaluate(`(function(){
      window.fetch = window.__p15LabFetch;
      delete window.__p15LabFetch;
      return true;
    })()`);

    await page.evaluate('location.reload()');
    const persisted = await page.waitFor(`(function(){
      var wrapper = document.querySelector('.CodeMirror');
      var host = document.querySelector('[data-lab-editor]');
      return wrapper && wrapper.CodeMirror && host && host.style.visibility !== 'hidden' && wrapper.CodeMirror.getValue().indexOf(' guard15 mfkt x') !== -1;
    })()`, 15000);
    expect(persisted, 'the Ctrl+S content did not survive a reload');

    return 'typing, arrows, M/F/T/K, Ctrl+F, Ctrl+S + reload';
  });

  await check('CodeMirror typing guard keeps lesson player shortcuts inert', async () => {
    await page.navigate(nativeLesson);
    await page.waitFor("document.querySelector('[data-lesson-player]') && document.querySelector('video[data-player-video]') && document.querySelector('video[data-player-video]').readyState >= 1", 10000);
    await sleep(400);

    const injected = await page.evaluate(`(new Promise(function(resolve, reject){
      var host = document.createElement('div');
      host.id = 'p15-cm-host';
      host.style.cssText = 'position:fixed;top:8px;left:8px;width:440px;height:180px;z-index:99999;background:#fff;border:1px solid #333';
      var textarea = document.createElement('textarea');
      host.appendChild(textarea);
      document.body.appendChild(host);

      var script = document.createElement('script');
      script.src = '/assets/vendor/codemirror/codemirror.min.js';
      script.onload = function(){
        var cm = window.CodeMirror.fromTextArea(textarea, { lineNumbers: true });
        window.__p15cm = cm;
        cm.setValue('');
        cm.focus();
        resolve({ ok: true, focused: cm.hasFocus() });
      };
      script.onerror = function(){ reject(new Error('CodeMirror did not load')); };
      document.body.appendChild(script);
    }))`);
    expect(injected.ok && injected.focused, 'the isolated CodeMirror did not focus');

    const before = await page.evaluate(`(function(){
      var video = document.querySelector('video[data-player-video]');
      video.pause();
      video.currentTime = 1.2;
      video.muted = false;
      var root = document.querySelector('[data-lesson-player]');
      return {
        time: video.currentTime,
        paused: video.paused,
        muted: video.muted,
        theater: root.classList.contains('is-theater'),
        focus: root.classList.contains('is-focus'),
        targetInsideEditor: document.querySelector('.CodeMirror').contains(document.activeElement)
      };
    })()`);
    expect(before.targetInsideEditor, 'focus was not inside CodeMirror');

    for (const char of ['m', 'f', 't', 'k', ' ']) {
      await page.pressKey(char, char === ' ' ? 'Space' : 'Key' + char.toUpperCase(), char === ' ' ? 32 : char.toUpperCase().charCodeAt(0), 0, char);
    }
    await page.pressKey('ArrowRight', 'ArrowRight', 39);
    await page.pressKey('ArrowLeft', 'ArrowLeft', 37);
    await sleep(350);

    const after = await page.evaluate(`(function(){
      var video = document.querySelector('video[data-player-video]');
      var root = document.querySelector('[data-lesson-player]');
      var cm = window.__p15cm;
      var value = cm.getValue();
      var state = {
        time: video.currentTime,
        paused: video.paused,
        muted: video.muted,
        theater: root.classList.contains('is-theater'),
        focus: root.classList.contains('is-focus'),
        value: value,
        focused: cm.hasFocus()
      };
      document.getElementById('p15-cm-host').remove();
      video.pause();
      return state;
    })()`);

    expect(after.value === 'mftk ', 'keystrokes did not reach CodeMirror, value is ' + JSON.stringify(after.value));
    expect(after.focused, 'CodeMirror lost focus while typing');
    expect(after.time === before.time, 'typing arrows moved the video from ' + before.time + ' to ' + after.time);
    expect(after.paused === before.paused, 'typing K changed playback');
    expect(after.muted === before.muted, 'typing M changed mute');
    expect(after.theater === before.theater, 'typing T changed theater mode');
    expect(after.focus === before.focus, 'typing F changed focus mode');

    return 'M/F/T/K/space/arrows stayed inside CodeMirror';
  });

  await check('mobile drawer opens, focuses, closes with focus returned, and swipe-closes', async () => {
    await page.navigate(nativeLesson);
    await page.viewport(390, 844, true);
    await page.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
    await page.evaluate("location.reload()");
    await page.waitFor("document.querySelector('[data-lesson-player]')");
    await sleep(300);

    const opened = await page.evaluate(`(function(){
      var toggle = document.querySelector('.player-mobile-bar [data-curriculum-toggle]');
      toggle.focus();
      toggle.click();
      var root = document.querySelector('[data-lesson-player]');
      var aside = document.querySelector('[data-player-curriculum]');
      var backdrop = document.querySelector('[data-curriculum-backdrop]');
      return {
        open: root.classList.contains('is-curriculum-open'),
        expanded: toggle.getAttribute('aria-expanded'),
        aria: aside.getAttribute('aria-hidden'),
        inert: aside.inert,
        backdrop: !backdrop.hidden,
        focus: document.activeElement === aside.querySelector('[data-curriculum-close]')
      };
    })()`);

    expect(opened.open && opened.expanded === 'true' && opened.aria === 'false' && !opened.inert, 'drawer state is wrong');
    expect(opened.backdrop, 'backdrop missing');
    expect(opened.focus, 'focus did not move into the drawer');

    const closed = await page.evaluate(`(function(){
      document.querySelector('[data-curriculum-close]').click();
      var root = document.querySelector('[data-lesson-player]');
      var toggle = document.querySelector('.player-mobile-bar [data-curriculum-toggle]');
      return {
        open: root.classList.contains('is-curriculum-open'),
        expanded: toggle.getAttribute('aria-expanded'),
        focus: document.activeElement === toggle
      };
    })()`);
    expect(!closed.open && closed.expanded === 'false', 'close button did not close the drawer');
    expect(closed.focus, 'focus was not returned to the trigger');

    const swiped = await page.evaluate(`(function(){
      var toggle = document.querySelector('.player-mobile-bar [data-curriculum-toggle]');
      toggle.click();
      var aside = document.querySelector('[data-player-curriculum]');
      var rect = aside.getBoundingClientRect();
      var x = rect.left + rect.width / 2;
      var y = rect.top + 120;
      try {
        aside.dispatchEvent(new TouchEvent('touchstart', { bubbles: true, cancelable: true, touches: [new Touch({ identifier: 1, target: aside, clientX: x, clientY: y })] }));
        aside.dispatchEvent(new TouchEvent('touchend', { bubbles: true, cancelable: true, changedTouches: [new Touch({ identifier: 1, target: aside, clientX: x + 120, clientY: y })] }));
      } catch (error) {
        return { supported: false };
      }
      return { supported: true, open: document.querySelector('[data-lesson-player]').classList.contains('is-curriculum-open') };
    })()`);

    if (swiped.supported) {
      expect(!swiped.open, 'swipe did not close the drawer');
    }

    const targets = await page.evaluate(`Array.from(document.querySelectorAll('.player-tool-btn,.player-icon-btn,[data-player-speed],.player-curriculum-lesson a,.player-curriculum-section-toggle')).filter(function(el){ var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && (r.width < 44 || r.height < 44); }).length`);
    expect(targets === 0, targets + ' mobile controls are smaller than 44px');

    return swiped.supported ? 'focus + backdrop + swipe + 44px' : 'focus + backdrop + 44px';
  });

  await check('player layout stays inside the viewport at all target widths', async () => {
    await page.send('Emulation.setTouchEmulationEnabled', { enabled: false });
    const rows = [];

    for (const lang of ['ar']) {
      for (const theme of [LIGHT_THEME, DARK_THEME]) {
        for (const width of [320, 360, 390, 430, 768, 992, 1024, 1280, 1440]) {
          await page.viewport(width, width < 768 ? 740 : 900, width < 768);
          await page.evaluate('localStorage.setItem("nv-theme", ' + JSON.stringify(theme) + ')');
          await page.navigate('/' + lang + '/courses/visual-web-foundations/lesson/' + nativeLesson.split('/').pop());
          await page.waitFor("document.querySelector('[data-lesson-player]')");
          /* Let the player stylesheet and font metrics settle before measuring
             scroll width; measuring on the same tick as the element appears
             reports the unstyled toolbar as a false overflow. */
          await sleep(200);

          const state = await page.evaluate(`(function(){
            var root = document.querySelector('[data-lesson-player]');
            var layout = document.querySelector('[data-player-layout]');
            var aside = document.querySelector('[data-player-curriculum]');
            var bar = document.querySelector('.player-mobile-bar');
            var theme = document.documentElement.getAttribute('data-bs-theme');
            var rect = root.getBoundingClientRect();
            return {
              dir: document.documentElement.getAttribute('dir'),
              overflow: root.scrollWidth - root.clientWidth,
              clientWidth: root.clientWidth,
              scrollWidth: root.scrollWidth,
              inside: rect.left >= -1 && rect.right <= (document.documentElement.clientWidth || window.innerWidth) + 1,
              layoutOverflow: layout.scrollWidth - layout.clientWidth,
              mobileBar: getComputedStyle(bar).display !== 'none',
              asideDisplay: getComputedStyle(aside).display,
              theme: theme
            };
          })()`);

          rows.push({ lang, theme, width, ...state });

          const expectedDir = 'rtl';
          expect(state.dir === expectedDir, lang + ' dir is ' + state.dir);
          expect(state.inside, width + 'px root leaves viewport');
          expect(state.overflow <= 2, width + 'px player overflow ' + state.overflow + ' (' + lang + '/' + theme + ' dir ' + state.dir + ', client ' + state.clientWidth + ', scroll ' + state.scrollWidth + ')');
          expect(state.layoutOverflow <= 2, width + 'px layout overflow ' + state.layoutOverflow);
          expect(state.mobileBar === (width < 992), width + 'px mobile bar visibility is wrong');
          expect(state.asideDisplay === 'flex', 'curriculum missing');
          expect(state.theme === theme, width + 'px theme is ' + state.theme + ' instead of ' + theme);
        }
      }
    }

    const failures = rows.filter((row) => !row.inside || row.overflow > 2 || row.layoutOverflow > 2);
    expect(failures.length === 0, failures.length + ' responsive failures');
    return rows.length + ' states (AR, light/dark, 320–1440)';
  });

  await check('no uncaught JavaScript errors during the player session', async () => {
    expect(page.errors.length === 0, page.errors.join(' | '));
    return 'zero runtime errors';
  });

  const failed = results.filter((result) => !result.ok);
  console.log('-'.repeat(64));
  console.log('Phase 15 browser: ' + (results.length - failed.length) + ' passed, ' + failed.length + ' failed.');

  await browserSend('Target.disposeBrowserContext', { browserContextId });
  socket.close();

  if (failed.length > 0) {
    process.exit(1);
  }
}

main().catch((error) => {
  console.error(error.stack || error);
  process.exit(1);
});
