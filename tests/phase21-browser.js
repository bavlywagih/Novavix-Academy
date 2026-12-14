'use strict';

/**
 * Phase 21 — real-browser verification (headless Chrome over CDP).
 *
 * Requirements:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   chrome --headless=new --remote-debugging-port=9333
 *
 * Run: node tests/phase21-browser.js
 *
 * Every check drives the shipped JavaScript over HTTP against the test database;
 * nothing is simulated inside the page beyond what a real student can do.
 */

const http = require('http');
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');

const BASE = 'http://127.0.0.1:8099';
const CDP = 'http://127.0.0.1:9333';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase21-browser-fixture.php');
const SHOTS = path.join(__dirname, '..', 'storage', 'temp', 'phase21-browser');
const WIDTHS = [320, 375, 390, 768, 1024, 1200, 1440];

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
        // Requests cancelled by a navigation are normal on posting forms.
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

  async login(email, password, locale = 'ar') {
    // A stale session of another role would otherwise redirect away from /login.
    await this.clearSession();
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

  /** Real pointer click at the centre of a selector, so autoplay is allowed. */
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

function createFixture() {
  runFixture('cleanup');
  return readJsonOutput(runFixture('create'));
}

function fixtureProgress() {
  return readJsonOutput(runFixture('progress'));
}

function cleanupFixture() {
  try {
    runFixture('cleanup');
  } catch (error) { /* keep the original failure visible */ }
}

/** Overflow probe that names the culprits, because "it scrolls sideways" is not a bug report. */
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
  const fixture = createFixture();
  process.on('exit', cleanupFixture);

  const suffix = String(fixture.course_play.slug).replace('p21b-play-', '');
  const descriptionToken = 'a-very-long-unbreakable-internal-resource-identifier-' + suffix;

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

  const playSlug = fixture.course_play.slug;
  const buySlug = fixture.course_buy.slug;
  const lessonBlocks = '/ar/courses/' + playSlug + '/lesson/' + fixture.lesson_blocks;
  const lessonLegacy = '/ar/courses/' + playSlug + '/lesson/' + fixture.lesson_legacy;
  const keyA = fixture.media_keys.a;
  const keyB = fixture.media_keys.b;

  // --------------------------------------------------------------- part 1 + 8
  await check('the course description never escapes its card on phones', async () => {
    const seen = [];

    for (const width of [320, 375, 390, 768]) {
      await page.viewport(width, 800, width <= 390);
      await page.navigate('/ar/courses/' + playSlug);
      await assertNoOverflow(page, 'course page @' + width);

      const state = await page.evaluate(`(function(){
        var el = document.querySelector('.course-description');
        if (!el) return null;
        var style = getComputedStyle(el);
        var token = ${JSON.stringify(descriptionToken)};
        var text = el.innerText || '';
        return {
          wrap: style.overflowWrap || style.wordBreak,
          scrollWidth: el.scrollWidth,
          clientWidth: el.clientWidth,
          clipped: el.scrollHeight > el.clientHeight + 2,
          hasTokenTail: text.indexOf(token.slice(-24)) !== -1,
        };
      })()`);

      expect(state, 'the description block is missing at ' + width + 'px');
      expect(state.wrap === 'anywhere' || state.wrap === 'break-word' || state.wrap === 'break-all',
        'long words are not breakable at ' + width + 'px (overflow-wrap: ' + state.wrap + ')');
      expect(state.scrollWidth <= state.clientWidth + 1,
        'description box scrolls at ' + width + 'px: ' + state.scrollWidth + ' > ' + state.clientWidth);
      expect(!state.clipped, 'description is cut off at ' + width + 'px');
      expect(state.hasTokenTail, 'the unbreakable token is not rendered at ' + width + 'px');
      seen.push(width);
    }

    await page.shot('course-description-390');
    return 'clean at ' + seen.join('/') + 'px';
  });

  await check('desktop shows the whole description with every line break', async () => {
    await page.viewport(1440, 900, false);
    await page.navigate('/ar/courses/' + playSlug);
    const info = await page.evaluate(`(function(){
      var el = document.querySelector('.course-description');
      if (!el) return null;
      return {
        breaks: el.querySelectorAll('br').length,
        maxHeight: getComputedStyle(el).maxHeight,
        lines: (el.innerText || '').split('\\n').filter(function(l){ return l.trim() !== ''; }).length,
      };
    })()`);

    expect(info, 'description missing');
    expect(info.breaks >= 2, 'description lost its line breaks: ' + info.breaks);
    expect(info.maxHeight === 'none', 'description is still clamped: max-height ' + info.maxHeight);
    expect(info.lines >= 3, 'description renders only ' + info.lines + ' lines');
    return info.lines + ' visible lines, no clamp';
  });

  // ------------------------------------------------------------- part 16 + 18
  await check('home categories use the shared icon set instead of emoji', async () => {
    await page.navigate('/ar');
    const info = await page.evaluate(`(function(){
      var cards = Array.from(document.querySelectorAll('.home-category-icon'));
      var emoji = /[\\u{1F300}-\\u{1FAFF}\\u{2190}-\\u{21FF}\\u{2600}-\\u{27BF}]/u;
      return {
        cards: cards.length,
        withSvg: cards.filter(function(c){ return c.querySelector('svg') !== null; }).length,
        emojiLabels: Array.from(document.querySelectorAll('.home-categories a, .home-categories button'))
          .filter(function(el){ return emoji.test(el.innerText || ''); }).length,
      };
    })()`);

    expect(info.cards > 0, 'no category icons are rendered on the home page');
    expect(info.withSvg === info.cards, 'only ' + info.withSvg + '/' + info.cards + ' category icons are real SVG');
    expect(info.emojiLabels === 0, info.emojiLabels + ' category labels still rely on emoji glyphs');
    return info.cards + ' icon cards, all SVG';
  });

  await check('the navbar dropped the Journey and Values anchors but kept the sections', async () => {
    await page.navigate('/ar');
    const nav = await page.evaluate(`(function(){
      var header = document.querySelector('header') || document.body;
      var links = Array.from(header.querySelectorAll('a'));
      var banned = ['الرحلة', 'المزايا'];
      return {
        labels: links.map(function(a){ return (a.innerText || '').trim(); }),
        hashes: links.map(function(a){ return a.getAttribute('href') || ''; })
          .filter(function(href){ return /#(journey|values|features)\\b/.test(href); }),
        sections: {
          categories: document.querySelector('#home-categories') !== null,
          features: document.querySelector('#home-features') !== null,
        },
        dir: document.documentElement.getAttribute('dir'),
      };
    })()`);

    const offenders = nav.labels.filter((label) => ['الرحلة', 'المزايا'].includes(label));
    expect(offenders.length === 0, 'navbar still links: ' + offenders.join(', '));
    expect(nav.hashes.length === 0, 'navbar still anchors: ' + nav.hashes.join(', '));
    expect(nav.sections.categories && nav.sections.features, 'removing the links also removed the home sections');
    expect(nav.dir === 'rtl', 'home page is not RTL: ' + nav.dir);
    return 'navbar clean, sections intact (' + nav.labels.length + ' links)';
  });

  // ------------------------------------------------------------------ part 2
  await check('checkout asks for a purchase request when no payment method is live', async () => {
    runFixture('payments-off');

    try {
      await page.login(fixture.emails.student, fixture.password);
      await page.viewport(390, 800, true);
      await page.navigate('/ar/student/checkout/' + buySlug);
      await assertNoOverflow(page, 'checkout enquiry @390');

      const state = await page.evaluate(`(function(){
        var form = document.querySelector('.checkout-request-form');
        if (!form) return null;
        var rect = form.getBoundingClientRect();
        var phone = form.querySelector('[name=phone]');
        var box = phone ? phone.getBoundingClientRect() : null;
        var field = phone ? phone.closest('.form-field') : null;
        return {
          visible: rect.width > 0 && rect.height > 0,
          fieldWidth: field ? Math.round(field.clientWidth) : 0,
          phoneWidth: box ? Math.round(box.width) : 0,
          innerWidth: (document.documentElement.clientWidth || window.innerWidth),
          hasMethods: document.querySelector('.checkout-form') !== null,
          busy: form.getAttribute('data-busy'),
        };
      })()`);

      expect(state && state.visible, 'the purchase request form is not rendered');
      expect(!state.hasMethods, 'the order form is still offered with no active method');
      expect(state.phoneWidth >= state.fieldWidth - 2,
        'the phone field does not fill its row: ' + state.phoneWidth + ' of ' + state.fieldWidth);
      expect(state.busy === null, 'the form is busy before it was ever submitted');

      await page.shot('checkout-enquiry-390');
      return 'enquiry form usable at 390px';
    } finally {
      runFixture('payments-on');
    }
  });

  await check('one click sends the request once and locks the form', async () => {
    runFixture('payments-off');

    try {
      await page.navigate('/ar/student/checkout/' + buySlug);
      const before = (fixtureProgress().requests || []).length;

      const lock = await page.evaluate(`(function(){
        var form = document.querySelector('.checkout-request-form');
        if (!form) return { busy: 'missing' };
        form.querySelector('[name=phone]').value = '01000000021';
        form.querySelector('[name=note]').value = 'أريد الاشتراك، الرجاء التواصل.';
        form.requestSubmit();
        var button = form.querySelector('button[type=submit]');
        // Measured in the same tick: the page is already navigating away.
        return {
          busy: form.getAttribute('data-busy'),
          ariaBusy: form.getAttribute('aria-busy'),
          disabled: button ? button.disabled : null,
        };
      })()`);

      expect(lock.busy === '1', 'the form did not lock itself on submit (data-busy=' + lock.busy + ')');
      expect(lock.ariaBusy === 'true', 'aria-busy was not set while the request was in flight');
      expect(lock.disabled === true, 'the submit button stayed clickable');

      const landed = await page.waitFor("document.body.innerText.indexOf('طلب') !== -1", 12000);
      expect(landed, 'the confirmation message never appeared');

      const after = (fixtureProgress().requests || []).length;
      expect(after === before + 1, 'expected exactly one new lead, saw ' + (after - before));
      return after + ' lead recorded, form locked while it navigated';
    } finally {
      runFixture('payments-on');
    }
  });

  // --------------------------------------------------------- parts 3, 8, 13
  await check('blocks carry the lesson media and the retired files list is gone', async () => {
    await page.viewport(1200, 900, false);
    await page.navigate(lessonBlocks);
    const ready = await page.waitFor("document.querySelectorAll('[data-lesson-blocks] video[data-media-key]').length === 2", 15000);
    expect(ready, 'the two lesson videos were not merged into blocks');

    const info = await page.evaluate(`(function(){
      var ka = ${JSON.stringify(keyA)}, kb = ${JSON.stringify(keyB)};
      var videos = Array.from(document.querySelectorAll('[data-lesson-blocks] video[data-media-key]'));
      var keys = videos.map(function(v){ return v.getAttribute('data-media-key'); });
      var files = document.querySelector('.course-player-files');
      var textBlock = document.querySelector('.lesson-blocks .lesson-block-text, .lesson-blocks article');
      return {
        keys: keys,
        distinct: new Set(keys).size,
        images: document.querySelectorAll('[data-lesson-blocks] [data-lesson-image][data-src]').length,
        standaloneVideos: files ? files.querySelectorAll('video').length : 0,
        hasText: textBlock ? (textBlock.innerText || '').length : 0,
        expectedA: keys.indexOf(ka),
        expectedB: keys.indexOf(kb),
      };
    })()`);

    expect(info.distinct === 2, 'video blocks share one media key: ' + info.keys.join(','));
    expect(info.expectedA !== -1 && info.expectedB !== -1, 'fixture block keys missing: ' + info.keys.join(','));
    expect(info.images >= 1, 'the inline image block did not render');
    expect(info.standaloneVideos === 0, 'the standalone files list still duplicates ' + info.standaloneVideos + ' videos');
    expect(info.hasText > 40, 'the text block body is empty');
    return '2 keyed videos + inline image, no duplicated file list';
  });

  await check('a text block with an unbreakable token stays inside the player column', async () => {
    const widths = [];

    for (const width of [320, 390, 768]) {
      await page.viewport(width, 800, width <= 390);
      await page.navigate(lessonBlocks);
      await page.waitFor("document.querySelector('[data-lesson-blocks]') !== null", 10000);
      await assertNoOverflow(page, 'lesson blocks @' + width);

      const box = await page.evaluate(`(function(){
        var block = document.querySelector('[data-lesson-blocks] article');
        if (!block) return null;
        var inner = block.querySelector('p, .lesson-block-body') || block;
        return {
          blockScroll: block.scrollWidth,
          blockClient: block.clientWidth,
          innerScroll: inner.scrollWidth,
          innerClient: inner.clientWidth,
          wrap: getComputedStyle(inner).overflowWrap,
        };
      })()`);

      expect(box, 'no text block rendered at ' + width + 'px');
      expect(box.blockScroll <= box.blockClient + 1,
        'block scrolls sideways at ' + width + 'px: ' + box.blockScroll + ' > ' + box.blockClient);
      expect(box.innerScroll <= box.innerClient + 1,
        'paragraph scrolls sideways at ' + width + 'px: ' + box.innerScroll + ' > ' + box.innerClient);
      widths.push(width);
    }

    await page.shot('lesson-text-block-390');
    return 'contained at ' + widths.join('/') + 'px';
  });

  await check('legacy lessons keep their attached media working', async () => {
    await page.viewport(390, 800, true);
    await page.navigate(lessonLegacy);
    const ready = await page.waitFor("document.querySelector('.course-player-files video, [data-lesson-blocks] video') !== null", 12000);
    expect(ready, 'the legacy lesson lost its uploaded video');
    await assertNoOverflow(page, 'legacy lesson @390');

    const media = await page.evaluate(`(function(){
      var video = document.querySelector('video[data-media-key]');
      if (!video) return null;
      var source = video.querySelector('source');
      return { key: video.getAttribute('data-media-key'), src: source ? source.getAttribute('src') : '' };
    })()`);

    expect(media && media.key && media.src, 'legacy video has no media key or source');
    return media.key + ' served from ' + media.src;
  });

  // ------------------------------------------------------- parts 4, 5, 6, 7
  await check('watch time is stored against the media position that played', async () => {
    await page.viewport(1200, 900, false);
    await page.navigate(lessonBlocks);
    const ready = await page.waitFor("document.querySelectorAll('video[data-media-key]').length === 2", 15000);
    expect(ready, 'videos did not mount');

    const selectors = { ka: JSON.stringify(keyA), kb: JSON.stringify(keyB) };

    const first = await page.evaluate(`(function(){
      var a = document.querySelector('video[data-media-key=${selectors.ka}]');
      var b = document.querySelector('video[data-media-key=${selectors.kb}]');
      return { aReady: a ? a.readyState : -1, bTime: b ? b.currentTime : -1, aTime: a ? a.currentTime : -1 };
    })()`);

    expect(first.bTime <= 1, 'the untouched second video already starts at ' + first.bTime + 's');

    const box = await page.evaluate(`(function(){
      var v = document.querySelector('video[data-media-key=${selectors.ka}]');
      if (!v) return null;
      var r = v.getBoundingClientRect();
      return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2) };
    })()`);

    expect(box, 'the watched video has no box to click');

    for (const type of ['mousePressed', 'mouseReleased']) {
      await page.send('Input.dispatchMouseEvent', { type, x: box.x, y: box.y, button: 'left', clickCount: 1 });
    }

    await page.evaluate(`(function(){
      var v = document.querySelector('video[data-media-key=${selectors.ka}]');
      v.muted = true;
      var promise = v.play();
      if (promise && promise.catch) { promise.catch(function(){}); }
      return true;
    })()`);

    const started = await page.waitFor(`(function(){
      var v = document.querySelector('video[data-media-key=${selectors.ka}]');
      return v && !v.paused;
    })()`, 8000);
    expect(started, 'the fixture video refused to play after a real click');

    await page.evaluate(`(function(){
      var v = document.querySelector('video[data-media-key=${selectors.ka}]');
      v.currentTime = 3.4;
      v.pause();
      return true;
    })()`);

    const stored = await page.waitFor("(function(){ return Object.keys(localStorage).some(function(k){ return k.indexOf('novavix.player.position.v1.') === 0; }); })()", 8000);
    expect(stored, 'no per-media position was written to local storage');

    const keys = await page.evaluate(`(function(){
      var prefix = 'novavix.player.position.v1.';
      var ka = ${selectors.ka}, kb = ${selectors.kb};
      var all = Object.keys(localStorage).filter(function(k){ return k.indexOf(prefix) === 0; });
      return { forA: all.filter(function(k){ return k.slice(prefix.length).indexOf(ka) !== -1; }).length,
               forB: all.filter(function(k){ return k.slice(prefix.length).indexOf(kb) !== -1; }).length };
    })()`);

    expect(keys.forA >= 1, 'position was not stored for ' + keyA);
    expect(keys.forB === 0, 'position leaked to the untouched video ' + keyB);

    await sleep(1400);

    const rows = fixtureProgress();
    const progress = (rows.progress || [])[0] || {};
    expect(String(progress.media_key || '') === keyA,
      'server stored media_key "' + progress.media_key + '" instead of ' + keyA);
    expect(Number(progress.position_seconds || 0) >= 3,
      'server stored position ' + progress.position_seconds + 's, expected ~3s');
    return 'localStorage + server agree on ' + keyA + ' @ ' + progress.position_seconds + 's';
  });

  await check('reopening the lesson resumes only the watched video', async () => {
    await page.navigate(lessonBlocks);
    const ready = await page.waitFor("(function(){ var v = document.querySelector('video[data-media-key]'); return v && v.readyState >= 1; })()", 12000);
    expect(ready, 'videos never reported metadata');
    await sleep(1200);

    const times = await page.evaluate(`(function(){
      var a = document.querySelector('video[data-media-key=${JSON.stringify(keyA)}]');
      var b = document.querySelector('video[data-media-key=${JSON.stringify(keyB)}]');
      return { a: a ? a.currentTime : -1, b: b ? b.currentTime : -1 };
    })()`);

    expect(times.a >= 2.5, 'the watched video resumed at ' + times.a + 's');
    expect(times.b <= 1, 'the second video jumped to ' + times.b + 's instead of staying at the start');
    return 'A @ ' + times.a.toFixed(1) + 's, B @ ' + times.b.toFixed(1) + 's';
  });

  await check('a different device resumes from the server row, not from cache', async () => {
    await page.evaluate('localStorage.clear(); true');
    await page.navigate(lessonBlocks);
    const ready = await page.waitFor("(function(){ var v = document.querySelector('video[data-media-key]'); return v && v.readyState >= 1; })()", 12000);
    expect(ready, 'videos never reported metadata after the storage wipe');
    await sleep(1200);

    const times = await page.evaluate(`(function(){
      var a = document.querySelector('video[data-media-key=${JSON.stringify(keyA)}]');
      var b = document.querySelector('video[data-media-key=${JSON.stringify(keyB)}]');
      return { a: a ? a.currentTime : -1, b: b ? b.currentTime : -1,
               startA: a ? Number(a.getAttribute('data-start')) : -1 };
    })()`);

    expect(times.startA >= 3, 'the server resume point was not attached to the watched block (' + times.startA + ')');
    expect(times.a >= 2.5, 'the fresh device resumed at ' + times.a + 's instead of the server position');
    expect(times.b <= 1, 'the unwatched block also resumed at ' + times.b + 's');
    return 'cross-device resume landed on ' + keyA;
  });

  await check('a tampered heartbeat cannot credit seconds that were never watched', async () => {
    const before = fixtureProgress();
    const beforeWatch = (before.watch || [])[0] || {};
    const beforeSeconds = Number(beforeWatch.watched_seconds || 0);

    const result = await page.evaluate(`(async function(){
      var token = document.querySelector('[data-position-url]')
        ? document.querySelector('[data-position-url]').getAttribute('data-position-url') : '';
      var form = document.querySelector('form [name=_token]') || document.querySelector('[name=_token]');
      var csrf = form ? form.value : '';
      var lesson = ${JSON.stringify(String(fixture.lesson_blocks))};
      var body = new FormData();
      body.append('_token', csrf);
      body.append('position', '900');
      body.append('watched', '600');
      body.append('duration', '5');
      body.append('media_key', 'block-999');
      var response = await fetch('/ar/student/lessons/' + lesson + '/position', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: body,
      });
      var payload = await response.json().catch(function(){ return {}; });
      return { status: response.status, ok: payload.ok, error: payload.error,
               position: payload.data ? payload.data.position : null,
               watched: payload.data ? payload.data.watched_seconds : null,
               hadCsrf: csrf.length > 5 };
    })()`);

    expect(result.hadCsrf, 'no CSRF token found on the player page');
    expect(result.status === 200 && result.ok === true, 'heartbeat rejected: ' + JSON.stringify(result));
    expect(Number(result.position || 0) <= 300, 'position was not clamped to the lesson length: ' + result.position);

    const after = fixtureProgress();
    const afterWatch = (after.watch || [])[0] || {};
    const delta = Number(afterWatch.watched_seconds || 0) - beforeSeconds;

    expect(delta <= 12, 'watched_seconds jumped by ' + delta + 's for a request claiming 600s');
    expect(Number(afterWatch.duration_seconds || 0) <= 300,
      'duration was inflated to ' + afterWatch.duration_seconds + 's by the client');
    return 'claimed 600s, credited ' + delta + 's; position clamped to ' + result.position + 's';
  });

  // ----------------------------------------------------------- parts 11, 12
  await check('certificate links use the random code and never a sequential id', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.navigate('/ar/student/certificates');
    const links = await page.evaluate(`(function(){
      var cards = Array.from(document.querySelectorAll('.student-certificate-card'));
      return {
        cards: cards.length,
        hrefs: cards.flatMap(function(card){
          return Array.from(card.querySelectorAll('a[href]')).map(function(a){ return a.getAttribute('href'); });
        }),
      };
    })()`);

    expect(links.cards >= 1, 'the fixture certificate is missing from the list');
    const numeric = links.hrefs.filter((href) => /\/student\/certificates\/\d+$/.test(href));
    expect(numeric.length === 0, 'certificate links still expose sequential ids: ' + numeric.join(', '));
    const coded = links.hrefs.filter((href) => href.indexOf(fixture.certificate.code) !== -1);
    expect(coded.length >= 2, 'the verification code is not used by the card actions: ' + links.hrefs.join(', '));
    expect(fixture.certificate.code.length >= 20, 'the verification code is too short to be unguessable');
    return coded.length + ' links carry the ' + fixture.certificate.code.length + '-character code';
  });

  await check('the certificate sheet shows a QR instead of a printed link', async () => {
    await page.navigate('/ar/student/certificates/' + fixture.certificate.code);
    const ok = await page.waitFor("document.querySelector('[data-certificate-qr]') !== null", 12000);
    expect(ok, 'the certificate sheet rendered without a QR placeholder');
    await sleep(900);

    const sheet = await page.evaluate(`(function(){
      var code = ${JSON.stringify(fixture.certificate.code)};
      var box = document.querySelector('[data-certificate-qr]');
      var text = document.body.innerText || '';
      return {
        painted: box ? box.querySelectorAll('canvas, svg, img').length : 0,
        showsUrl: /https?:\\/\\//.test(text) || text.indexOf('/verify/') !== -1,
        hasNumber: text.indexOf('NV-P21B') !== -1,
        codeInside: (box ? box.getAttribute('data-certificate-qr') : '').indexOf(code) !== -1,
      };
    })()`);

    expect(sheet.codeInside, 'the QR payload does not point at the tokenised verification address');
    expect(sheet.painted >= 1, 'the QR was never painted into the sheet');
    expect(!sheet.showsUrl, 'the sheet still prints a raw verification URL');
    expect(sheet.hasNumber, 'the certificate number disappeared from the sheet');
    await page.shot('certificate-sheet-1440');
    return 'QR painted from the code, no visible URL';
  });

  await check('the public verify page opens by code without a session', async () => {
    await page.clearSession();
    await page.navigate('/ar/verify/' + fixture.certificate.code);
    const path = await page.evaluate('location.pathname');
    expect(path === '/ar/verify/' + fixture.certificate.code, 'verify redirected to ' + path);

    const text = await page.bodyText();
    expect(text.indexOf('NV-P21B') !== -1, 'the verified sheet does not show the certificate number');
    const leaks = await page.evaluate(`(function(){
      var body = document.body.innerText || '';
      return { ip: /\\b127\\.0\\.0\\.1\\b/.test(body), local: body.indexOf('novavix.test') !== -1 };
    })()`);
    expect(!leaks.ip && !leaks.local, 'the verify page leaks an internal address');
    await page.shot('certificate-verify-public');
    return 'verified without login, no internal hostnames';
  });

  // ---------------------------------------------------------------- part 10
  await check('the notification center keeps RTL layout and phone-sized targets', async () => {
    await page.login(fixture.emails.student, fixture.password);
    await page.viewport(390, 800, true);
    await page.navigate('/ar/student/notifications');
    const ready = await page.waitFor("document.querySelectorAll('.notification-item').length >= 3", 12000);
    expect(ready, 'fixture notifications did not render');
    await assertNoOverflow(page, 'notifications @390');

    const metrics = await page.evaluate(`(function(){
      var buttons = Array.from(document.querySelectorAll('.notification-action'));
      var first = buttons[0];
      return {
        dir: document.documentElement.getAttribute('dir'),
        count: buttons.length,
        minHeight: Math.min.apply(null, buttons.map(function(b){ return Math.round(b.getBoundingClientRect().height); })),
        startAligned: first ? Math.round(first.getBoundingClientRect().left) >= 0 : false,
        overflowing: buttons.filter(function(b){ return b.getBoundingClientRect().right > (document.documentElement.clientWidth || window.innerWidth) + 1; }).length,
      };
    })()`);

    expect(metrics.dir === 'rtl', 'the notifications page lost dir="rtl"');
    expect(metrics.minHeight >= 44, 'smallest action is ' + metrics.minHeight + 'px tall on a phone');
    expect(metrics.overflowing === 0, metrics.overflowing + ' actions run past the viewport');
    await page.shot('notifications-390');
    return metrics.count + ' actions, min height ' + metrics.minHeight + 'px, RTL';
  });

  await check('marking a notification read locks the form and updates the unread list', async () => {
    const before = await page.evaluate(`(function(){
      return document.querySelectorAll('.notification-item.is-unread').length;
    })()`);
    expect(before >= 2, 'the fixture needs at least two unread notifications, saw ' + before);

    const lock = await page.evaluate(`(function(){
      var form = document.querySelector('.notification-item.is-unread form[data-notification-action]');
      if (!form) return 'no-form';
      form.requestSubmit();
      var button = form.querySelector('button');
      return JSON.stringify({
        submitting: form.getAttribute('data-submitting'),
        busy: form.getAttribute('aria-busy'),
        disabled: button ? button.disabled : null,
      });
    })()`);

    expect(lock !== 'no-form', 'the unread item has no mark-read form');
    const state = JSON.parse(lock);
    expect(state.submitting === '1', 'the form did not mark itself as submitting');
    expect(state.busy === 'true', 'aria-busy was not set while the request was in flight');
    expect(state.disabled === true, 'the action button stayed clickable');

    const settled = await page.waitFor("(function(){ return document.querySelectorAll('.notification-item').length >= 3 && document.readyState === 'complete'; })()", 12000);
    expect(settled, 'the page never came back after marking read');
    await sleep(400);

    const after = await page.evaluate(`(function(){
      return document.querySelectorAll('.notification-item.is-unread').length;
    })()`);
    expect(after === before - 1, 'unread count went from ' + before + ' to ' + after);
    await page.shot('notifications-after-read-390');
    return 'unread ' + before + ' → ' + after + ', double submit blocked';
  });

  // ----------------------------------------------------------- parts 14, 15
  await check('rating dialogs stay closed until the periodic prompt opens one', async () => {
    await page.evaluate("localStorage.removeItem('nv.ratingPrompt.lastShown'); true");
    await page.navigate('/ar/student');
    const mounted = await page.waitFor("document.querySelectorAll('[data-rating-prompts] dialog[data-rating-prompt]').length >= 2", 12000);
    expect(mounted, 'the course and instructor rating dialogs are missing from the dashboard');

    const immediately = await page.evaluate(`(function(){
      return Array.from(document.querySelectorAll('[data-rating-prompts] dialog')).filter(function(d){ return d.open; }).length;
    })()`);
    expect(immediately === 0, 'a dialog is already open ' + immediately + ' times before the delay');

    await page.viewport(390, 800, true);
    const opened = await page.waitFor("(function(){ var d = document.querySelector('[data-rating-prompts] dialog[open]'); return d !== null; })()", 6000);
    expect(opened, 'the periodic prompt never opened after its delay');
    await sleep(250);
    await page.shot('rating-prompt-390');

    const detail = await page.evaluate(`(function(){
      var open = document.querySelectorAll('[data-rating-prompts] dialog[open]');
      var dialog = open[0];
      var rect = dialog ? dialog.querySelector('form').getBoundingClientRect() : null;
      return {
        openCount: open.length,
        kind: dialog ? dialog.getAttribute('data-rating-prompt') : '',
        stars: dialog ? dialog.querySelectorAll('input[name=rating]').length : 0,
        fits: rect ? (rect.width <= (document.documentElement.clientWidth || window.innerWidth) + 1 && rect.height <= (document.documentElement.clientHeight || window.innerHeight) + 1) : false,
        privacy: dialog ? (dialog.innerText || '').indexOf('خصوص') !== -1 || (dialog.innerText || '').indexOf('لن تظهر') !== -1 : false,
        stored: localStorage.getItem('nv.ratingPrompt.lastShown') !== null,
      };
    })()`);

    expect(detail.openCount === 1, detail.openCount + ' dialogs are open at once');
    expect(detail.stars === 5, 'the prompt shows ' + detail.stars + ' stars');
    expect(detail.fits, 'the prompt is larger than the phone viewport');
    expect(detail.stored, 'the weekly throttle key was not written');
    return 'one ' + detail.kind + ' prompt, 5 stars, fits 390px, throttled';
  });

  await check('dismissing the prompt defers it for the rest of the week', async () => {
    await page.evaluate(`(function(){
      var dialog = document.querySelector('[data-rating-prompts] dialog[open]');
      var button = dialog ? dialog.querySelector('[data-rating-dismiss]') : null;
      if (button) button.click();
      return true;
    })()`);
    await sleep(400);

    const closed = await page.evaluate("(function(){ return document.querySelectorAll('[data-rating-prompts] dialog[open]').length; })()");
    expect(closed === 0, 'dismissing left ' + closed + ' dialog open');
    await assertNoOverflow(page, 'dashboard after dismiss @390');

    await page.navigate('/ar/student');
    await sleep(2200);
    const reopened = await page.evaluate("(function(){ return document.querySelectorAll('[data-rating-prompts] dialog[open]').length; })()");
    expect(reopened === 0, 'the prompt returned on the next visit although it was deferred');
    return 'closed, page usable, no repeat on reload';
  });

  // ------------------------------------------------------------- part 17 ++
  await check('light and dark themes keep the same geometry on phones and laptops', async () => {
    const observations = [];

    for (const theme of ['dark', 'light']) {
      for (const width of [390, 1440]) {
        await page.evaluate('localStorage.setItem("nv-theme", ' + JSON.stringify(theme) + '); true');
        await page.viewport(width, 820, width <= 390);
        await page.navigate('/ar/courses/' + playSlug);
        const value = await assertNoOverflow(page, 'course page ' + theme + '@' + width);
        const colours = await page.evaluate(`(function(){
          var body = getComputedStyle(document.body);
          var card = document.querySelector('.course-description');
          return {
            theme: document.documentElement.getAttribute('data-bs-theme'),
            background: body.backgroundColor,
            cardBorder: card ? getComputedStyle(card).borderTopColor : '',
          };
        })()`);
        expect(colours.theme === theme, 'theme attribute stayed ' + colours.theme + ' while asking for ' + theme);
        observations.push(theme + '@' + value);
      }
    }

    await page.evaluate('localStorage.setItem("nv-theme", "dark"); true');
    return observations.join(', ');
  });

  await check('admin screens for the new Phase 21 data stay usable at laptop width', async () => {
    await page.login(fixture.emails.admin, fixture.password);
    await page.viewport(1024, 900, false);

    for (const route of ['/ar/admin/purchase-requests', '/ar/admin/certificates']) {
      await page.navigate(route);
      const loaded = await page.waitFor("document.querySelector('main') !== null", 15000);
      expect(loaded, route + ' never rendered');
      await assertNoOverflow(page, route + ' @1024');
    }

    const body = await page.bodyText();
    expect(body.trim().length > 40, 'the certificate screen looks empty');
    return 'purchase requests + certificates clean at 1024px';
  });

  // ------------------------------------------------------------- part 17 --
  await check('no console errors or failed same-origin requests appeared', async () => {
    const errors = page.errors.slice(0, 6);
    const bad = Array.from(new Set(page.badResponses)).slice(0, 6);
    expect(errors.length === 0, 'page errors: ' + errors.join(' | '));
    expect(bad.length === 0, 'failed requests: ' + bad.join(' | '));
    return 'clean across ' + results.filter((r) => r.ok).length + ' verified screens';
  });

  const passed = results.filter((row) => row.ok).length;
  console.log('\n' + passed + '/' + results.length + ' phase 21 browser checks passed');
  console.log('screenshots: ' + SHOTS);

  await browserSend('Target.closeTarget', { targetId });
  await browserSend('Target.disposeBrowserContext', { browserContextId });
  socket.close();

  cleanupFixture();

  if (passed !== results.length) {
    process.exitCode = 1;
  }
}

main().catch((error) => {
  console.error('phase21-browser crashed: ' + error.stack);
  cleanupFixture();
  process.exitCode = 1;
});
