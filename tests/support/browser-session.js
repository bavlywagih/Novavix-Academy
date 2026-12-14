'use strict';

/**
 * Shared Chrome DevTools Protocol harness for the Phase 18-21 browser suites.
 *
 * A page is a throwaway target inside a private browser context, so cookies and
 * localStorage never leak into the user's own Chrome tabs. Everything here is
 * plain CDP (no Playwright) because only the DevTools port is guaranteed.
 *
 * Usage:
 *   const { openPage } = require('./support/browser-session');
 *   const page = await openPage({ base: 'http://127.0.0.1:8099' });
 *   await page.login('admin@example.test', 'secret');
 *   await page.navigate('/ar/admin');
 *   const report = await page.layout();
 *   await page.close();
 */

const http = require('http');
const fs = require('fs');
const path = require('path');

const DEFAULT_CDP = 'http://127.0.0.1:9333';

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

/** Elements that are deliberately invisible or off-canvas. */
const IGNORE = '[hidden],template,script,style,noscript,.visually-hidden,.sr-only,.skip-link,[aria-hidden="true"]';

/**
 * In-page layout probe. Returns, for the current document:
 *  - escapees: visible boxes that leave the viewport and cannot be reached.
 *    A box inside a horizontal scroller (.insight-table-wrap on a phone) is fine
 *    because the user can scroll to it; a box hidden by an overflow:hidden
 *    container that never scrolls (.admin-table-wrap) is a real defect;
 *  - small: touch controls below 44px, but only while the viewport is phone-sized;
 *  - lowContrast: text whose painted background fails 4.5:1 (3:1 for large text);
 *  - metrics: document/body scroll widths and the viewport size.
 *
 * Three measured facts shape this probe:
 *  - body{overflow-x:hidden} (app.css) makes documentElement.scrollWidth useless,
 *    so every box is compared with window.innerWidth;
 *  - theme surfaces are translucent (rgba(255,255,255,.035)), so contrast must be
 *    computed against the composited stack, otherwise every heading scores 1:1;
 *  - CodeMirror sizes its scroll box deliberately wider than the wrapper
 *    (negative margin + padding), so the editor internals are excluded.
 */
const LAYOUT_PROBE = `(function(){
  /*
   * The measuring stick must be the layout viewport, not window.innerWidth.
   * Under mobile emulation Chrome widens the visual viewport to whatever the
   * document overflows to (a 900px box on a 320px phone reports innerWidth 900),
   * so an escapee would silently compare against the very overflow it causes and
   * nothing would ever be flagged. documentElement.clientWidth keeps reporting
   * the emulated device width, which is what the user actually sees.
   */
  var W = document.documentElement.clientWidth || window.innerWidth;

  var ignore = ${JSON.stringify(IGNORE)};
  function describe(el) {
    var cls = String(el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className || '')
      .split(/\\s+/).filter(Boolean).slice(0, 3).join('.');
    var id = el.id ? '#' + el.id : '';
    var text = (el.getAttribute && (el.getAttribute('aria-label') || '')) || String(el.textContent || '').replace(/\\s+/g, ' ').trim().slice(0, 26);
    return el.tagName.toLowerCase() + id + (cls ? '.' + cls : '') + (text ? ' «' + text + '»' : '');
  }
  function shortName(el) {
    var cls = String(el.className || '').split(/\\s+/).filter(Boolean)[0];
    return el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (cls ? '.' + cls : '');
  }
  function visible(el) {
    var cs = getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) return false;
    var r = el.getBoundingClientRect();
    return r.width >= 1 && r.height >= 1;
  }
  // Is the escaping box reachable by scrolling some ancestor?
  function container(el, rect) {
    for (var p = el.parentElement; p && p !== document.documentElement.parentElement; p = p.parentElement) {
      var cs = getComputedStyle(p);
      var ox = cs.overflowX;
      var pr = p.getBoundingClientRect();
      if ((ox === 'auto' || ox === 'scroll') && p.scrollWidth > p.clientWidth + 1) {
        var slack = p.scrollWidth - p.clientWidth;
        if (rect.right > pr.left - slack - 2 && rect.left < pr.right + slack + 2) {
          return { kind: 'scrolled', name: shortName(p) };
        }
      }
      if (ox === 'hidden' || ox === 'clip') {
        if (p === document.body) return { kind: 'clipped', name: 'body' };
        // A clipper that fully contains the box hides nothing; keep walking up.
        if (rect.left >= pr.left - 2 && rect.right <= pr.right + 2) continue;
        return { kind: 'clipped', name: shortName(p) };
      }
    }
    return { kind: 'escape', name: '' };
  }
  function colorFrom(value) {
    var m = /rgba?\\(\\s*([\\d.]+)\\s*,\\s*([\\d.]+)\\s*,\\s*([\\d.]+)\\s*(?:,\\s*([\\d.]+))?\\s*\\)/.exec(String(value || ''));
    if (!m) return null;
    var a = m[4] === undefined ? 1 : parseFloat(m[4]);
    return a === 0 ? null : { r: +m[1], g: +m[2], b: +m[3], a: a };
  }
  function over(top, bottom) {
    var a = top.a === undefined ? 1 : top.a;
    return { r: top.r * a + bottom.r * (1 - a), g: top.g * a + bottom.g * (1 - a), b: top.b * a + bottom.b * (1 - a) };
  }
  function luminance(c) {
    var f = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
  }
  function ratio(a, b) {
    var l1 = luminance(a), l2 = luminance(b);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
  }
  // Every painted background the text can sit on, composited down to an opaque base.
  // CSS paints background-image OVER background-color on the same element, so each
  // ancestor contributes both, and the certificate sheet (paper + gradient texture)
  // is only measured correctly when both layers are kept.
  //
  // A background-image is itself a stack: the first comma-separated layer is painted
  // on top of the next one. Treating those layers as alternatives instead is what
  // made a tinted chip read as its raw gradient stop — «الكل» is a 42% ink veil over
  // the brand gradient, but the flat list still offered the unwashed indigo stop,
  // which fails 4.5:1 on its own and reported a contrast defect that nobody can see.
  function layersOf(image) {
    var chunks = [];
    var depth = 0, start = 0;
    for (var i = 0; i < image.length; i++) {
      var ch = image.charAt(i);
      if (ch === '(') depth++;
      else if (ch === ')') depth--;
      else if (ch === ',' && depth === 0) { chunks.push(image.slice(start, i)); start = i + 1; }
    }
    chunks.push(image.slice(start));
    var layers = [];
    for (var c = 0; c < chunks.length; c++) {
      var stops = [];
      var re = /rgba?\\([^)]*\\)/g, m;
      while ((m = re.exec(chunks[c]))) { var col = colorFrom(m[0]); if (col) stops.push(col); }
      if (stops.length) layers.push(stops);
    }
    return layers;
  }

  function paintOf(el) {
    var chain = [];
    for (var p = el; p && p.nodeType === 1; p = p.parentElement) {
      var cs = getComputedStyle(p);
      var image = cs.backgroundImage && cs.backgroundImage !== 'none' ? cs.backgroundImage : '';
      if (image && image.indexOf('url(') !== -1) return null;
      var layers = image ? layersOf(image) : [];
      for (var l = 0; l < layers.length && l < 4; l++) chain.push(layers[l]);
      var bg = colorFrom(cs.backgroundColor);
      if (bg) {
        chain.push([bg]);
        if (bg.a >= 0.999 && (!layers.length || layers[0][0].a >= 0.999)) break;
      }
      if (p === document.documentElement) break;
    }
    if (!chain.length) {
      var root = colorFrom(getComputedStyle(document.body).backgroundColor)
        || colorFrom(getComputedStyle(document.documentElement).backgroundColor);
      return [root ? over(root, { r: 0, g: 0, b: 0 }) : { r: 0, g: 0, b: 0 }];
    }
    var list = [{ r: 0, g: 0, b: 0 }];
    for (var i = chain.length - 1; i >= 0; i--) {
      var next = [];
      for (var b = 0; b < list.length; b++) {
        for (var s = 0; s < chain[i].length; s++) next.push(over(chain[i][s], list[b]));
      }
      // Layer stacks multiply, but text contrast only cares about the extremes, so
      // duplicates are dropped and the palette is trimmed to its darkest and
      // lightest pixels instead of whatever the loop happened to reach first.
      var seen = {}, unique = [];
      for (var u = 0; u < next.length; u++) {
        var key = Math.round(next[u].r) + ',' + Math.round(next[u].g) + ',' + Math.round(next[u].b);
        if (!seen[key]) { seen[key] = 1; unique.push(next[u]); }
      }
      if (unique.length > 12) {
        unique.sort(function (x, y) { return luminance(x) - luminance(y); });
        unique = unique.slice(0, 6).concat(unique.slice(-6));
      }
      list = unique;
    }
    return list;
  }

  var escapees = [];
  var small = [];
  var lowContrast = [];
  var softContrast = [];
  var phone = W <= 480;
  var nodes = document.querySelectorAll('body *');
  var controlSel = 'a,button,input:not([type=hidden]),select,textarea,summary,[role=button],[role=tab],[role=checkbox]';

  for (var i = 0; i < nodes.length; i++) {
    var el = nodes[i];
    if (el.matches(ignore) || el.closest(ignore) || el.closest('.CodeMirror') || el.closest('.cm-s-nv-lab')) continue;
    if (!visible(el)) continue;
    var rect = el.getBoundingClientRect();
    if (rect.right > W + 1 || rect.left < -1) {
      var place = container(el, rect);
      if (place.kind !== 'scrolled') {
        escapees.push({ el: describe(el), left: Math.round(rect.left), right: Math.round(rect.right), how: place.kind, in: place.name });
      }
    }
  }

  var controls = document.querySelectorAll(controlSel);
  for (var c = 0; c < controls.length; c++) {
    var ctrl = controls[c];
    if (ctrl.matches(ignore) || ctrl.closest(ignore)) continue;
    if (ctrl.closest('.CodeMirror') || ctrl.closest('[contenteditable="true"]')) continue;
    var outer = ctrl.closest('a[href],button,[role=button]');
    if (outer && outer !== ctrl) continue;
    var ccs = getComputedStyle(ctrl);
    // Inline prose links follow the text flow; only real tap targets are audited.
    if (ctrl.tagName === 'A' && ccs.display === 'inline') continue;
    if (!visible(ctrl)) continue;
    var cr = ctrl.getBoundingClientRect();
    var box = cr;
    if (ctrl.tagName === 'INPUT' || ctrl.tagName === 'SELECT' || ctrl.tagName === 'TEXTAREA') {
      var lbl = ctrl.closest('label');
      if (lbl) {
        var lr = lbl.getBoundingClientRect();
        if (visible(lbl) && lr.width > 0 && lr.height > 0) {
          box = {
            left: Math.min(cr.left, lr.left), right: Math.max(cr.right, lr.right),
            width: Math.max(cr.right, lr.right) - Math.min(cr.left, lr.left),
            height: Math.max(cr.bottom, lr.bottom) - Math.min(cr.top, lr.top),
          };
        }
      }
    }
    var input = /^(BUTTON|INPUT|SELECT|TEXTAREA)$/.test(ctrl.tagName) || ccs.display === 'inline-flex' || /\\bbtn\\b/.test(ctrl.className || '');
    var floor = input ? 44 : 34;
    var boxFloor = input ? 26 : 24;
    if (ctrl.type === 'checkbox' || ctrl.type === 'radio') { floor = 22; boxFloor = 22; }
    // A wrapping <label> is part of the hit area: clicking the text toggles the
    // control, so the measurable target is the label box, not the 16px glyph.
    if (phone && (box.height < floor - 4 || box.width < boxFloor)) {
      small.push({ el: describe(ctrl), h: Math.round(box.height), w: Math.round(box.width), need: floor });
    }
  }

  var textNodes = document.querySelectorAll('h1,h2,h3,h4,p,a,button,li,span,strong,label,th,td,figcaption');
  for (var t = 0; t < textNodes.length; t++) {
    var node = textNodes[t];
    if (node.closest(ignore) || node.closest('.CodeMirror')) continue;
    var own = '';
    for (var n = 0; n < node.childNodes.length; n++) {
      if (node.childNodes[n].nodeType === 3) own += node.childNodes[n].nodeValue;
    }
    own = own.replace(/\\s+/g, ' ').trim();
    if (own.length < 3) continue;
    if (!visible(node)) continue;
    /*
     * WCAG 1.4.3 exempts inactive user-interface components. A disabled button is
     * deliberately washed out, so grading its label against AA invents a defect the
     * user cannot act on — which is exactly what the Code Lab run button looked like
     * until the site also started painting that label in theme ink.
     */
    if (node.closest('button[disabled],input[disabled],select[disabled],textarea[disabled],fieldset[disabled],[aria-disabled="true"]')) continue;
    var paints = paintOf(node);
    if (!paints) continue;
    var color = colorFrom(getComputedStyle(node).color);
    if (!color) continue;
    var style = getComputedStyle(node);
    var size = parseFloat(style.fontSize) || 16;
    var bold = (parseInt(style.fontWeight, 10) || 400) >= 700;
    var large = size >= 24 || (size >= 18.66 && bold);
    var best = 0;
    var bestPaint = paints[0];
    for (var q = 0; q < paints.length; q++) {
      var ink = color.a < 1 ? over(color, paints[q]) : color;
      var score = ratio(ink, paints[q]);
      if (score > best) { best = score; bestPaint = paints[q]; }
    }
    var mark = {
      el: describe(node), ratio: Number(best.toFixed(2)), text: own.slice(0, 26),
      size: Math.round(size), weight: parseInt(style.fontWeight, 10) || 400, large: large,
      color: 'rgb(' + Math.round(color.r) + ',' + Math.round(color.g) + ',' + Math.round(color.b) + ')',
      bg: 'rgb(' + Math.round(bestPaint.r) + ',' + Math.round(bestPaint.g) + ',' + Math.round(bestPaint.b) + ')',
    };
    if (best < (large ? 3 : 4.5)) {
      if (best < 3) lowContrast.push(mark); else softContrast.push(mark);
    }
  }

  return {
    width: W,
    theme: document.documentElement.getAttribute('data-bs-theme'),
    docScroll: document.documentElement.scrollWidth,
    bodyScroll: document.body.scrollWidth,
    escapees: escapees.slice(0, 8),
    escapeCount: escapees.length,
    small: small.slice(0, 8),
    smallCount: small.length,
    lowContrast: lowContrast.slice(0, 8),
    lowContrastCount: lowContrast.length,
    softContrastCount: softContrast.length,
    softContrast: softContrast.slice(0, 8),
  };
})()`;

class Session {
  constructor(socket, sessionId, options = {}) {
    this.socket = socket;
    this.sessionId = sessionId;
    this.base = options.base || '';
    this.shots = options.shots || null;
    this.nextId = 1;
    this.pending = new Map();
    this.loadWaiters = [];
    this.errors = [];
    this.badResponses = [];
    this.requestUrls = new Map();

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

      if (message.method === 'Network.requestWillBeSent') {
        const req = message.params.request || {};
        if (message.params.requestId) {
          this.requestUrls.set(message.params.requestId, String(req.url || ''));
        }
      }

      if (message.method === 'Network.loadingFinished') {
        this.requestUrls.delete(message.params.requestId);
      }

      if (message.method === 'Network.responseReceived') {
        const response = message.params.response || {};
        const url = String(response.url || '');
        const sameOrigin = this.base === '' || url.indexOf(this.base) === 0;
        if (response.status >= 400 && sameOrigin && !/\/favicon\.ico$/.test(url)) {
          this.badResponses.push(response.status + ' ' + url.replace(this.base, ''));
        }
      }

      if (message.method === 'Network.loadingFailed') {
        if (message.params.canceled === true || message.params.type === 'XHR') {
          return;
        }
        const failedUrl = this.requestUrls.get(message.params.requestId) || '';
        const failedType = String(message.params.type || '');
        this.badResponses.push('failed ' + String(message.params.errorText || 'load failed')
          + (failedType ? ' [' + failedType + ']' : '') + (failedUrl ? ' ' + failedUrl.replace(this.base, '') : ''));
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
    await this.send('Page.navigate', { url: this.base + pathname });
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
    if (!this.shots) {
      return null;
    }
    fs.mkdirSync(this.shots, { recursive: true });
    const result = await this.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
    const file = path.join(this.shots, name + '.png');
    fs.writeFileSync(file, Buffer.from(result.data, 'base64'));
    return file;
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
    if (!ready) {
      throw new Error('login form did not render');
    }

    await this.evaluate(`(function(){
      document.querySelector('[name=email]').value = ${JSON.stringify(email)};
      document.querySelector('[name=password]').value = ${JSON.stringify(password)};
      document.querySelector('form.auth-form').submit();
      return true;
    })()`);

    const ok = await this.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'");
    if (!ok) {
      throw new Error('login failed for ' + email);
    }
    await sleep(400);
  }

  async bodyText() {
    return this.evaluate('document.body.innerText');
  }

  async path() {
    return this.evaluate('location.pathname + location.search');
  }

  async status() {
    return this.evaluate(`(function(){
      return { path: location.pathname + location.search, title: document.title, text: (document.body.innerText || '').slice(0, 200) };
    })()`);
  }

  /**
   * Applies a theme without a reload, so both palettes are measured per visit.
   * Transitions are switched off first: many surfaces animate their background
   * and colour over 150ms, and a probe that runs mid-transition measures a
   * blended grey instead of the palette under test.
   */
  async theme(name) {
    await this.evaluate(`(function(){
      if (!document.getElementById('nv-probe-no-motion')) {
        var style = document.createElement('style');
        style.id = 'nv-probe-no-motion';
        style.textContent = '*,*::before,*::after{transition:none !important;}';
        document.head.appendChild(style);
      }
      document.documentElement.setAttribute('data-bs-theme', ${JSON.stringify(name)});
      document.documentElement.style.colorScheme = ${JSON.stringify(name)};
      try { localStorage.setItem('nv-theme', ${JSON.stringify(name)}); } catch (e) {}
      return true;
    })()`);
    await sleep(80);
  }

  async layout() {
    return this.evaluate(LAYOUT_PROBE);
  }

  async tap(selector) {
    const box = await this.evaluate(`(function(){
      var el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return null;
      var r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) return null;
      return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2) };
    })()`);

    if (!box) {
      throw new Error('no clickable box for ' + selector);
    }

    await this.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: box.x, y: box.y });
    for (const type of ['mousePressed', 'mouseReleased']) {
      await this.send('Input.dispatchMouseEvent', { type, x: box.x, y: box.y, button: 'left', clickCount: 1 });
    }
  }
}

/**
 * Opens a private page and returns it. Callers own `close()`.
 */
async function openPage(options = {}) {
  const base = options.base || '';
  const cdp = options.cdp || DEFAULT_CDP;
  const version = await getJson(cdp + '/json/version');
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

  const page = new Session(socket, sessionId, { base, shots: options.shots || null });
  await page.send('Page.enable');
  await page.send('Runtime.enable');
  await page.send('Network.enable');
  await page.viewport(options.width || 1440, options.height || 900, options.mobile === true);

  page.close = async () => {
    try {
      await browserSend('Target.closeTarget', { targetId });
      await browserSend('Target.disposeBrowserContext', { browserContextId });
    } catch (error) { /* the browser may already be gone */ }
    try { socket.close(); } catch (error) { /* already closed */ }
  };

  return page;
}

module.exports = { Session, openPage, getJson, LAYOUT_PROBE, sleep };
