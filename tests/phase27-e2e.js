'use strict';

/**
 * Phase 27 — real browser E2E journey (Chrome DevTools Protocol only) plus
 * real screenshots. Runs against the disposable *_test fixture only.
 *
 *   C:\xampp\php\php.exe tests\phase27-e2e-fixture.php create
 *   node tests\phase27-e2e.js
 *   C:\xampp\php\php.exe tests\phase27-e2e-fixture.php cleanup
 */

const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const { openPage, sleep } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase27-e2e-fixture.json');
const SHOTS = path.join(__dirname, '..', 'docs', 'phase27', 'screenshots');
const RESULTS_FILE = path.join(__dirname, 'storage', 'phase27-e2e-results.json');
const MANIFEST_FILE = path.join(__dirname, 'storage', 'phase27-screenshot-manifest.json');
const EXPORT_FILE = path.join(__dirname, 'storage', 'phase27-export.zip');
const INVOICE_PNG_FILE = path.join(__dirname, 'storage', 'phase27-invoice.png');

const results = [];
const manifest = [];
let group = 'setup';

function expect(condition, message) {
  if (!condition) throw new Error(message);
}

function writeJson(file, data) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, JSON.stringify(data, null, 2), 'utf8');
}

async function check(name, fn) {
  try {
    const detail = await fn();
    results.push({ group, name, ok: true, detail: detail || '' });
    console.log('PASS  [' + group + '] ' + name + (detail ? '  [' + detail + ']' : ''));
    return true;
  } catch (error) {
    results.push({ group, name, ok: false, detail: error.message });
    console.log('FAIL  [' + group + '] ' + name + '  [' + error.message + ']');
    return false;
  }
}

function recordNotPass(name, detail) {
  results.push({ group, name, ok: false, notPass: true, detail: detail || 'NOT PASS' });
  console.log('NOT PASS  [' + group + '] ' + name + '  [' + (detail || '') + ']');
}

async function fullShot(page, relFile, meta) {
  fs.mkdirSync(path.dirname(path.join(SHOTS, relFile)), { recursive: true });
  await page.evaluate("window.scrollTo({ top: 0, left: 0, behavior: 'instant' })");
  await sleep(180);
  const metrics = await page.send('Page.getLayoutMetrics');
  const size = metrics.cssContentSize || metrics.contentSize || { width: 1440, height: 900 };
  const width = Math.max(1, Math.ceil(size.width));
  const height = Math.min(20000, Math.max(1, Math.ceil(size.height)));
  const result = await page.send('Page.captureScreenshot', {
    format: 'png',
    fromSurface: true,
    captureBeyondViewport: true,
    clip: { x: 0, y: 0, width, height, scale: 1 },
  });
  const out = path.join(SHOTS, relFile);
  fs.writeFileSync(out, Buffer.from(result.data, 'base64'));
  const bytes = fs.statSync(out).size;
  manifest.push(Object.assign({ file: relFile, width, height, bytes }, meta));
  writeJson(MANIFEST_FILE, manifest);
  return out;
}

async function viewShot(page, relFile, meta) {
  fs.mkdirSync(path.dirname(path.join(SHOTS, relFile)), { recursive: true });
  await sleep(150);
  const result = await page.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
  const out = path.join(SHOTS, relFile);
  fs.writeFileSync(out, Buffer.from(result.data, 'base64'));
  const metrics = await page.send('Page.getLayoutMetrics');
  const view = metrics.cssVisualViewport || metrics.visualViewport || { clientWidth: 1440, clientHeight: 900 };
  manifest.push(Object.assign({
    file: relFile,
    width: Math.round(view.clientWidth),
    height: Math.round(view.clientHeight),
    bytes: fs.statSync(out).size,
  }, meta));
  writeJson(MANIFEST_FILE, manifest);
  return out;
}

async function setValue(page, selector, value) {
  const ok = await page.evaluate(`(function(){
    var el = document.querySelector(${JSON.stringify(selector)});
    if (!el) return false;
    var proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype
      : el.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
    var setter = Object.getOwnPropertyDescriptor(proto, 'value').set;
    setter.call(el, ${JSON.stringify(String(value))});
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    return true;
  })()`);
  expect(ok === true, 'field not found: ' + selector);
}

async function click(page, selector, wait = 250, scroll = true) {
  if (scroll) {
    const ok = await page.evaluate(`(function(){
      var el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return false;
      el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
      return true;
    })()`);
    expect(ok === true, 'click target not found: ' + selector);
    await sleep(220);
  }
  const hit = await page.evaluate(`(function(){
    var el = document.querySelector(${JSON.stringify(selector)});
    if (!el) return { ok: false, reason: 'missing' };
    var r = el.getBoundingClientRect();
    var x = Math.round(r.left + r.width / 2);
    var y = Math.round(r.top + r.height / 2);
    var at = document.elementFromPoint(x, y);
    return {
      ok: !!(at && (at === el || el.contains(at))),
      x: x, y: y,
      at: at ? at.tagName + '.' + String(at.className || '') : null,
      rect: { left: Math.round(r.left), top: Math.round(r.top), width: Math.round(r.width), height: Math.round(r.height) },
      viewport: { width: innerWidth, height: innerHeight, scrollY: Math.round(scrollY) }
    };
  })()`);
  if (!hit || hit.ok !== true) {
    throw new Error('click target not hittable: ' + selector + ' ' + JSON.stringify(hit));
  }
  await page.tap(selector);
  await sleep(wait);
}

async function waitReady(page, expression, timeout = 15000, label = '') {
  const ok = await page.waitFor(`(function(){ try { return document.readyState === 'complete' && (${expression}); } catch (e) { return false; } })()`, timeout);
  if (!ok) {
    const diag = await page.evaluate(`(function(){
      return {
        where: location.pathname + location.search,
        alerts: Array.prototype.slice.call(document.querySelectorAll('.alert-nv')).map(function(a){ return (a.innerText||'').replace(/\\s+/g,' ').slice(0,120); }),
        body: (document.body ? document.body.innerText : '').replace(/\\s+/g,' ').slice(0, 240)
      };
    })()`).catch(() => null);
    throw new Error('wait failed ' + (label || expression) + ' diag=' + JSON.stringify(diag));
  }
}

async function loginAs(page, email, password) {
  await page.navigate('/ar/login');
  await page.waitFor("document.querySelector('form.auth-form [name=email]') !== null", 12000);
  await setValue(page, 'form.auth-form [name=email]', email);
  await setValue(page, 'form.auth-form [name=password]', password);
  await click(page, 'form.auth-form .auth-submit', 400);
  const ok = await page.waitFor("location.pathname.indexOf('/login') === -1 && document.readyState === 'complete'", 15000);
  if (!ok) throw new Error('login failed for ' + email);
  await sleep(500);
}

async function cookieHeader(page) {
  const all = await page.send('Network.getAllCookies');
  return (all.cookies || []).map((c) => c.name + '=' + c.value).join('; ');
}

async function httpWith(page, pathname, options = {}) {
  const init = { method: options.method || 'GET', redirect: 'manual', headers: Object.assign({}, options.headers || {}) };
  if (page) init.headers.Cookie = await cookieHeader(page);
  if (options.form) {
    init.headers['Content-Type'] = 'application/x-www-form-urlencoded';
    init.headers['X-Requested-With'] = 'XMLHttpRequest';
    init.body = new URLSearchParams(options.form).toString();
  }
  if (options.body !== undefined) {
    init.body = options.body;
  }
  const res = await fetch(BASE + pathname, init);
  const text = await res.text();
  return { status: res.status, text, location: res.headers.get('location') || '', headers: res.headers };
}

async function httpBuffer(page, pathname, options = {}) {
  const init = { method: options.method || 'GET', redirect: 'manual', headers: Object.assign({}, options.headers || {}) };
  if (page) init.headers.Cookie = await cookieHeader(page);
  if (options.form) {
    init.headers['Content-Type'] = 'application/x-www-form-urlencoded';
    init.headers['X-Requested-With'] = 'XMLHttpRequest';
    init.body = new URLSearchParams(options.form).toString();
  }
  const res = await fetch(BASE + pathname, init);
  const buffer = Buffer.from(await res.arrayBuffer());
  return { status: res.status, buffer, headers: res.headers, location: res.headers.get('location') || '' };
}

async function pageToken(page) {
  return page.evaluate(`(function(){
    var input = document.querySelector('input[name="_token"]');
    if (input) return input.value;
    var lab = document.querySelector('#code-lab-csrf');
    if (lab) return lab.value;
    return '';
  })()`);
}

function parseZip(buffer) {
  let eocd = -1;
  for (let i = buffer.length - 22; i >= Math.max(0, buffer.length - 66000); i--) {
    if (buffer.readUInt32LE(i) === 0x06054b50) { eocd = i; break; }
  }
  if (eocd < 0) throw new Error('ZIP EOCD not found');
  const total = buffer.readUInt16LE(eocd + 10);
  let offset = buffer.readUInt32LE(eocd + 16);
  const entries = [];
  for (let n = 0; n < total; n++) {
    if (buffer.readUInt32LE(offset) !== 0x02014b50) throw new Error('bad central directory signature');
    const method = buffer.readUInt16LE(offset + 10);
    const compressedSize = buffer.readUInt32LE(offset + 20);
    const nameLen = buffer.readUInt16LE(offset + 28);
    const extraLen = buffer.readUInt16LE(offset + 30);
    const commentLen = buffer.readUInt16LE(offset + 32);
    const localOffset = buffer.readUInt32LE(offset + 42);
    const name = buffer.slice(offset + 46, offset + 46 + nameLen).toString('utf8');
    const lNameLen = buffer.readUInt16LE(localOffset + 26);
    const lExtraLen = buffer.readUInt16LE(localOffset + 28);
    const dataStart = localOffset + 30 + lNameLen + lExtraLen;
    const raw = buffer.slice(dataStart, dataStart + compressedSize);
    let content = Buffer.alloc(0);
    if (method === 0) content = raw;
    else if (method === 8) content = zlib.inflateRawSync(raw);
    else throw new Error('unsupported zip method ' + method + ' for ' + name);
    entries.push({ name, content, method });
    offset += 46 + nameLen + extraLen + commentLen;
  }
  return entries;
}

function pngInfo(buffer) {
  const sig = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];
  for (let i = 0; i < sig.length; i++) {
    if (buffer[i] !== sig[i]) throw new Error('not a PNG (bad signature)');
  }
  return {
    width: buffer.readUInt32BE(16),
    height: buffer.readUInt32BE(20),
    bytes: buffer.length,
  };
}

(async () => {
  if (!fs.existsSync(STATE)) {
    console.error('fixture missing; run tests/phase27-e2e-fixture.php create');
    process.exit(1);
  }
  const fx = JSON.parse(fs.readFileSync(STATE, 'utf8'));
  const suffix = fx.suffix;
  const password = fx.password;
  const emails = fx.emails;
  const courseId = String(fx.course_id);
  const lessonId = String(fx.lesson_id);
  const assignmentId = String(fx.assignment_id);
  const pathSlug = fx.path_slug;
  const pathId = String(fx.path_id);
  const orderId = String(fx.order_id);
  const courseTitle = fx.course_title;
  const pathTitle = fx.path_title;
  const studentEmail = emails.student;
  const adminEmail = emails.admin;
  const instructorEmail = emails.instructor;
  const outsiderInstructorEmail = emails.outsider_instructor;
  const outsiderStudentEmail = emails.outsider_student;
  const studentUserId = String(fx.roles.student);

  fs.mkdirSync(SHOTS, { recursive: true });
  fs.mkdirSync(path.dirname(RESULTS_FILE), { recursive: true });
  try { fs.unlinkSync(INVOICE_PNG_FILE); } catch (e) {}
  writeJson(MANIFEST_FILE, manifest);

  const pages = [];
  let guest = null;
  let admin = null;
  let student = null;
  let instructor = null;
  let outsiderStudent = null;
  let outsiderInstructor = null;

  let task1Id = '';
  let task2Id = '';
  let projectId = '';
  let submissionId = '';
  let submissionRowIds = [];
  let newStageId = '';
  let deleteStageId = '';

  try {
    guest = await openPage({ base: BASE, width: 1440, height: 900 });
    admin = await openPage({ base: BASE, width: 1440, height: 900 });
    student = await openPage({ base: BASE, width: 1440, height: 900 });
    instructor = await openPage({ base: BASE, width: 1440, height: 900 });
    outsiderStudent = await openPage({ base: BASE, width: 1440, height: 900 });
    outsiderInstructor = await openPage({ base: BASE, width: 1440, height: 900 });
    pages.push(guest, admin, student, instructor, outsiderStudent, outsiderInstructor);

    /* ============================================================
     * 27.13 / 27.14 — New Year 2027 theme + homepage order (guest)
     * ============================================================ */
    group = '27.newyear-home';

    await check('guest homepage shows scheduled newyear2027 theme with exact badge, 2027 logo badge, bounded particles and no canvas', async () => {
      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelector('.home-hero') !== null && document.documentElement.getAttribute('data-nv-theme') === 'newyear2027'", 15000, 'home theme');
      const info = await guest.evaluate(`(function(){
        var root = document.documentElement;
        var badge = document.querySelector('.ny-hero-badge');
        var logo = document.querySelector('.ny-logo-badge');
        var particles = document.querySelector('.ny-particles');
        var kids = particles ? Array.prototype.slice.call(particles.children) : [];
        var hasCanvas = document.querySelectorAll('canvas').length;
        return {
          theme: root.getAttribute('data-nv-theme'),
          source: root.getAttribute('data-nv-theme-source'),
          preview: root.getAttribute('data-nv-theme-preview'),
          badgeText: badge ? badge.textContent.replace(/\\s+/g, ' ').trim() : '',
          logoText: logo ? logo.textContent.replace(/\\s+/g, ' ').trim() : '',
          particleKids: kids.length,
          particleEls: particles ? particles.querySelectorAll('.ny-particle').length : 0,
          symbolEls: particles ? particles.querySelectorAll('.ny-symbol').length : 0,
          symbolTexts: particles ? Array.prototype.slice.call(particles.querySelectorAll('.ny-symbol')).map(function(s){ return s.textContent.trim(); }) : [],
          symbolCount: particles ? particles.querySelectorAll('.ny-particle-symbol').length : 0,
          hasCanvas: hasCanvas,
          toggle: !!document.querySelector('[data-ny-toggle]')
        };
      })()`);
      expect(info.theme === 'newyear2027', 'theme not newyear2027: ' + JSON.stringify(info));
      expect(info.source === 'scheduled' && info.preview === null, 'unexpected source/preview: ' + JSON.stringify(info));
      expect(info.badgeText === '✨ انطلاقة 2027 — ابدأ رحلتك في البرمجة', 'badge text mismatch: ' + info.badgeText);
      expect(info.logoText === '2027', 'logo badge mismatch: ' + info.logoText);
      expect(info.particleEls > 0 && info.particleEls <= 12 && info.symbolEls > 0 && info.symbolEls <= 5, 'particles/symbols not bounded: ' + JSON.stringify(info));
      expect(info.symbolTexts.every((t) => ['{ }', '</>', '★'].indexOf(t) !== -1), 'unexpected code symbols: ' + JSON.stringify(info.symbolTexts));
      expect(info.particleKids === info.particleEls + info.symbolEls && info.hasCanvas === 0, 'unexpected canvas/particles: ' + JSON.stringify(info));
      expect(info.toggle, 'missing theme toggle');
      const css = await guest.evaluate(`(function(){
        var el = document.querySelector('.course-card');
        if (!el) return '';
        var cs = getComputedStyle(el);
        return cs.transitionProperty + '|' + cs.transitionDuration;
      })()`);
      expect(css !== '' && /border|box-shadow/.test(css), 'course card hover transition missing: ' + css);
      return JSON.stringify({ particles: info.particleEls, symbols: info.symbolEls, symbolTexts: info.symbolTexts, canvas: info.hasCanvas, source: info.source });
    });

    await check('screenshot: homepage with New Year 2027 theme (desktop)', async () => {
      await fullShot(guest, '01-home-2027-desktop.png', {
        page: 'Homepage (New Year 2027 theme)', viewport: '1440x900 desktop',
        state: 'Guest, scheduled newyear2027 active (fixture window), particles and toggle visible',
        proves: 'Festive theme renders Arabic RTL homepage with exact 2027 badge and glow without canvas',
      });
      return '01-home-2027-desktop.png';
    });

    await check('homepage order: hero first, spotlight not first, all sections retained', async () => {
      const order = await guest.evaluate(`(function(){
        var main = document.querySelector('main#main');
        var first = main ? main.querySelector(':scope > section') : null;
        function el(sel){ return document.querySelector(sel); }
        function before(a, b){
          if (!a || !b) return null;
          return !!(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
        }
        var hero = el('.home-hero');
        var paths = el('#home-paths');
        var rail = el('.home-rail-featured');
        var spot = el('.home-spotlight-section');
        var features = el('#home-features');
        var how = el('#how-it-works');
        var reviews = el('#home-reviews');
        var cta = el('#home-cta-title');
        return {
          firstClass: first ? String(first.className) : '',
          heroFirst: hero === first,
          hero: !!hero, paths: !!paths, rail: !!rail, spot: !!spot,
          features: !!features, how: !!how, reviews: !!reviews, cta: !!cta,
          p1: before(hero, paths), p2: before(paths, rail), p3: before(rail, spot),
          p4: before(spot, features), p5: before(features, how),
          p6: reviews ? before(how, reviews) : before(how, cta),
          p7: reviews ? before(reviews, cta) : before(how, cta)
        };
      })()`);
      expect(order.heroFirst && /home-hero/.test(order.firstClass), 'hero not first: ' + JSON.stringify(order));
      expect(order.hero && order.paths && order.rail && order.spot && order.features && order.how && order.cta, 'missing section: ' + JSON.stringify(order));
      expect(order.p1 === true && order.p2 === true && order.p3 === true && order.p4 === true && order.p5 === true && order.p6 === true && order.p7 === true, 'section order wrong: ' + JSON.stringify(order));
      return 'hero first; paths > featured rail > spotlight > features > how > ' + (order.reviews ? 'reviews > ' : '') + 'CTA';
    });

    await check('mobile homepage (390) shows theme with reduced particles', async () => {
      await guest.viewport(390, 844, true);
      await guest.navigate('/ar');
      await waitReady(guest, "document.documentElement.getAttribute('data-nv-theme') === 'newyear2027' && document.querySelector('.home-hero') !== null");
      const info = await guest.evaluate(`(function(){
        var p = document.querySelector('.ny-particles');
        return {
          width: document.documentElement.clientWidth,
          particles: p ? p.querySelectorAll('.ny-particle').length : -1,
          badge: !!document.querySelector('.ny-hero-badge'),
          overflow: document.documentElement.scrollWidth - innerWidth
        };
      })()`);
      expect(info.width === 390 && info.particles > 0 && info.particles <= 5, 'mobile particles wrong: ' + JSON.stringify(info));
      expect(info.badge && info.overflow <= 1, 'mobile badge/overflow: ' + JSON.stringify(info));
      return JSON.stringify(info);
    });

    await check('screenshot: homepage New Year 2027 mobile (390)', async () => {
      await fullShot(guest, '02-home-2027-mobile.png', {
        page: 'Homepage (New Year 2027 theme, mobile)', viewport: '390x844 mobile emulation',
        state: 'Guest, mobile particle tier active',
        proves: 'Theme badge, toggle and bounded particles fit a 390px phone layout',
      });
      return '02-home-2027-mobile.png';
    });

    await check('theme toggle turns badge/particles off, persists across reload, and turns back on', async () => {
      await guest.viewport(1440, 900, false);
      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelector('[data-ny-toggle]') !== null && document.querySelector('.ny-hero-badge') !== null");
      await click(guest, '[data-ny-toggle]', 350);
      const off = await guest.evaluate(`(function(){
        var root = document.documentElement;
        var badge = document.querySelector('.ny-hero-badge');
        var p = document.querySelector('.ny-particles');
        var t = document.querySelector('[data-ny-toggle]');
        return {
          ny: root.getAttribute('data-nv-ny'),
          stored: localStorage.getItem('nv-newyear2027'),
          badgeDisplay: badge ? getComputedStyle(badge).display : '',
          particleDisplay: p ? getComputedStyle(p).display : '',
          pressed: t ? t.getAttribute('aria-pressed') : ''
        };
      })()`);
      expect(off.ny === 'off' && off.stored === 'off', 'off state not set: ' + JSON.stringify(off));
      expect(off.badgeDisplay === 'none' && off.particleDisplay === 'none', 'badge/particles not hidden: ' + JSON.stringify(off));
      expect(off.pressed === 'false', 'toggle aria-pressed not false: ' + JSON.stringify(off));

      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelector('[data-ny-toggle]') !== null");
      const persisted = await guest.evaluate(`(function(){
        var badge = document.querySelector('.ny-hero-badge');
        var p = document.querySelector('.ny-particles');
        return {
          ny: document.documentElement.getAttribute('data-nv-ny'),
          stored: localStorage.getItem('nv-newyear2027'),
          badgeDisplay: badge ? getComputedStyle(badge).display : 'absent',
          particlesDisplay: p ? getComputedStyle(p).display : 'absent',
          pressed: (document.querySelector('[data-ny-toggle]') || {}).getAttribute ? document.querySelector('[data-ny-toggle]').getAttribute('aria-pressed') : ''
        };
      })()`);
      expect(persisted.ny === 'off' && persisted.stored === 'off' && persisted.badgeDisplay === 'none' && persisted.particlesDisplay === 'none', 'off did not persist: ' + JSON.stringify(persisted));
      return 'off persisted; badge/particles display none';
    });

    await check('screenshot: homepage with theme disabled by user toggle', async () => {
      await viewShot(guest, '03-home-2027-toggle-off.png', {
        page: 'Homepage (user disabled 2027 effects)', viewport: '1440x900 desktop',
        state: 'Guest, localStorage nv-newyear2027=off after reload',
        proves: 'User personal toggle hides festive badge and particles without changing site settings',
      });
      return '03-home-2027-toggle-off.png';
    });

    await check('theme toggle re-enables effects and stores on', async () => {
      await click(guest, '[data-ny-toggle]', 350);
      const on = await guest.evaluate(`(function(){
        var badge = document.querySelector('.ny-hero-badge');
        var p = document.querySelector('.ny-particles');
        return {
          ny: document.documentElement.getAttribute('data-nv-ny'),
          stored: localStorage.getItem('nv-newyear2027'),
          badgeDisplay: badge ? getComputedStyle(badge).display : '',
          particles: p ? getComputedStyle(p).display : '',
          pressed: document.querySelector('[data-ny-toggle]').getAttribute('aria-pressed')
        };
      })()`);
      expect(on.stored === 'on' && on.ny === null && on.badgeDisplay !== 'none' && on.particles !== 'none' && on.pressed === 'true', 'on state wrong: ' + JSON.stringify(on));
      return 'on stored; effects visible';
    });

    await check('prefers-reduced-motion removes particle layer', async () => {
      await guest.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelector('.home-hero') !== null");
      const info = await guest.evaluate(`(function(){
        return {
          matches: matchMedia('(prefers-reduced-motion: reduce)').matches,
          particles: document.querySelectorAll('.ny-particle').length,
          badge: !!document.querySelector('.ny-hero-badge')
        };
      })()`);
      expect(info.matches === true, 'reduced motion emulation not active');
      expect(info.particles === 0, 'particles present under reduced motion: ' + JSON.stringify(info));
      expect(info.badge, 'hero badge missing under reduced motion');
      await guest.send('Emulation.setEmulatedMedia', { features: [] });
      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelectorAll('.ny-particle').length > 0");
      return JSON.stringify(info);
    });

    /* ============================================================
     * 27.12 — Admin Theme Manager (preview, scheduling)
     * ============================================================ */
    group = '27.admin-themes';

    await check('admin themes page lists base + newyear2027, Africa/Cairo time and real preview links', async () => {
      await loginAs(admin, adminEmail, password);
      await admin.navigate('/ar/admin/themes');
      await waitReady(admin, "document.querySelectorAll('.theme-card[data-theme-key]').length >= 2");
      const info = await admin.evaluate(`(function(){
        var base = document.querySelector('.theme-card[data-theme-key="base"]');
        var ny = document.querySelector('.theme-card[data-theme-key="newyear2027"]');
        function links(card){
          return card ? Array.prototype.slice.call(card.querySelectorAll('a[target="_blank"]')).map(function(a){ return a.getAttribute('href'); }) : [];
        }
        var current = document.querySelector('.theme-current-card');
        return {
          base: !!base, ny: !!ny,
          baseTitle: base ? (base.querySelector('.theme-card-title')||{}).textContent.trim() : '',
          nyTitle: ny ? (ny.querySelector('.theme-card-title')||{}).textContent.trim() : '',
          currentText: current ? current.textContent.replace(/\\s+/g,' ').trim() : '',
          baseLinks: links(base), nyLinks: links(ny),
          nowText: current ? current.textContent : ''
        };
      })()`);
      expect(info.base && info.ny && info.baseTitle.length > 0 && info.nyTitle.length > 0, 'theme cards missing: ' + JSON.stringify(info));
      expect(info.nowText.indexOf('Africa/Cairo') !== -1, 'timezone missing: ' + info.currentText);
      for (const [key, list] of [['base', info.baseLinks], ['newyear2027', info.nyLinks]]) {
        expect(list.length >= 5, key + ' preview links missing: ' + JSON.stringify(list));
        const parsed = list.map((h) => new URL(h, BASE));
        expect(parsed.some((u) => u.pathname === '/ar' && u.searchParams.get('theme_preview') === key), key + ' home preview link not fixed: ' + JSON.stringify(list));
        expect(list.some((h) => /#top$/.test(h)), key + ' header preview anchor missing');
        expect(list.some((h) => /#home-hero-title$/.test(h)), key + ' hero preview anchor missing');
        expect(list.some((h) => /#home-paths$/.test(h)), key + ' cards preview anchor missing');
        expect(list.some((h) => /#home-cta-title$/.test(h)), key + ' footer preview anchor missing');
        expect(!parsed.some((u) => u.pathname === '/ar/home'), key + ' broken /ar/home preview link: ' + JSON.stringify(list));
      }
      return 'cards=base,newyear2027; timezone Africa/Cairo; 5 preview links each';
    });

    await check('screenshot: admin theme manager', async () => {
      await fullShot(admin, '04-admin-themes.png', {
        page: 'Admin Theme Manager', viewport: '1440x900 desktop',
        state: 'Admin, base + newyear2027 cards with preview and scheduling forms',
        proves: 'Theme manager exposes preview links, activation, scheduling, and Cairo timezone state',
      });
      return '04-admin-themes.png';
    });

    await check('admin preview of base theme changes only admin session (not site-wide)', async () => {
      await admin.navigate('/ar/admin/themes');
      await waitReady(admin, "document.querySelector('.theme-card[data-theme-key=\"base\"] a[target=\"_blank\"]') !== null");
      const href = await admin.evaluate(`(function(){
        var links = Array.prototype.slice.call(document.querySelectorAll('.theme-card[data-theme-key="base"] a[target="_blank"]'));
        var hit = links.find(function(a){ return a.getAttribute('href').indexOf('theme_preview=base') !== -1 && a.getAttribute('href').indexOf('#') === -1; });
        return hit ? hit.getAttribute('href') : '';
      })()`);
      const parsedHref = new URL(href, BASE);
      expect(parsedHref.pathname === '/ar' && parsedHref.searchParams.get('theme_preview') === 'base', 'base preview href wrong: ' + href);
      await admin.navigate(parsedHref.pathname + parsedHref.search + parsedHref.hash);
      await waitReady(admin, "document.documentElement.getAttribute('data-nv-theme') === 'base' && document.querySelector('.nv-theme-preview-bar') !== null", 15000, 'base preview');
      const preview = await admin.evaluate(`(function(){
        var root = document.documentElement;
        var bar = document.querySelector('.nv-theme-preview-bar');
        var exit = bar ? bar.querySelector('a') : null;
        return {
          theme: root.getAttribute('data-nv-theme'),
          source: root.getAttribute('data-nv-theme-source'),
          preview: root.getAttribute('data-nv-theme-preview'),
          barVisible: bar ? getComputedStyle(bar).display !== 'none' : false,
          exitHref: exit ? exit.getAttribute('href') : '',
          hasHeader: !!document.querySelector('#top'),
          hasHero: !!document.querySelector('#home-hero-title'),
          hasPaths: !!document.querySelector('#home-paths'),
          hasCta: !!document.querySelector('#home-cta-title'),
          nyBadge: !!document.querySelector('.ny-hero-badge')
        };
      })()`);
      expect(preview.theme === 'base' && preview.source === 'preview' && preview.preview === '1', 'preview attrs wrong: ' + JSON.stringify(preview));
      expect(preview.barVisible && preview.exitHref.indexOf('/ar?theme_preview=off') !== -1, 'preview bar/exit wrong: ' + JSON.stringify(preview));
      expect(preview.hasHeader && preview.hasHero && preview.hasPaths && preview.hasCta, 'preview page sections missing');
      expect(!preview.nyBadge, 'newyear badge should not render in base preview');

      await guest.navigate('/ar');
      await waitReady(guest, "document.documentElement.getAttribute('data-nv-theme') === 'newyear2027' && document.querySelector('.ny-hero-badge') !== null");
      const guestTheme = await guest.evaluate("document.documentElement.getAttribute('data-nv-theme-source')");
      expect(guestTheme === 'scheduled', 'guest affected by admin preview: ' + guestTheme);
      return 'admin preview=base; guest remains newyear2027/scheduled';
    });

    await check('screenshot: theme preview base with preview bar', async () => {
      await admin.navigate('/ar?theme_preview=base');
      await waitReady(admin, "document.documentElement.getAttribute('data-nv-theme') === 'base' && document.querySelector('.nv-theme-preview-bar') !== null");
      await fullShot(admin, '05-theme-preview-base.png', {
        page: 'Theme Preview (base)', viewport: '1440x900 desktop',
        state: 'Admin session previewing base theme with preview bar and exit link',
        proves: 'Preview renders full homepage/header/hero/cards/footer without applying to other sessions',
      });
      return '05-theme-preview-base.png';
    });

    await check('preview exit ends session preview and restores scheduled theme', async () => {
      await click(admin, '.nv-theme-preview-bar a', 350);
      await waitReady(admin, "document.documentElement.getAttribute('data-nv-theme') === 'newyear2027' && !document.querySelector('.nv-theme-preview-bar')", 15000, 'preview exit');
      const info = await admin.evaluate(`(function(){
        return {
          path: location.pathname,
          theme: document.documentElement.getAttribute('data-nv-theme'),
          source: document.documentElement.getAttribute('data-nv-theme-source'),
          bar: !!document.querySelector('.nv-theme-preview-bar')
        };
      })()`);
      expect(info.path === '/ar' && info.theme === 'newyear2027' && info.source === 'scheduled' && !info.bar, 'exit state wrong: ' + JSON.stringify(info));
      return JSON.stringify(info);
    });

    await check('admin can disable then re-enable scheduled newyear2027 with real save + guest effect', async () => {
      await admin.navigate('/ar/admin/themes');
      await waitReady(admin, "document.querySelector('.theme-card[data-theme-key=\"newyear2027\"] form.theme-card-form') !== null");
      const pre = await admin.evaluate(`(function(){
        var card = document.querySelector('.theme-card[data-theme-key="newyear2027"]');
        var form = card.querySelector('form.theme-card-form');
        return {
          title: form.querySelector('[name="title_ar"]').value,
          desc: form.querySelector('[name="description_ar"]').value,
          start: form.querySelector('[name="starts_at"]').value,
          end: form.querySelector('[name="ends_at"]').value,
          enabled: form.querySelector('input[type="checkbox"][name="is_enabled"]').checked
        };
      })()`);
      expect(pre.enabled === true && pre.start === '2026-12-01T00:00' && pre.end === '2027-01-31T23:59', 'fixture schedule not present: ' + JSON.stringify(pre));

      await admin.evaluate(`(function(){
        var cb = document.querySelector('.theme-card[data-theme-key="newyear2027"] form.theme-card-form input[type="checkbox"][name="is_enabled"]');
        cb.click();
      })()`);
      await click(admin, '.theme-card[data-theme-key="newyear2027"] form.theme-card-form button[type="submit"]', 500);
      await waitReady(admin, "document.querySelector('.alert-nv.ok') !== null || document.querySelector('.alert-nv.error') !== null", 15000, 'save disabled');
      const savedOff = await admin.evaluate(`(function(){
        var alert = document.querySelector('.alert-nv');
        var cb = document.querySelector('.theme-card[data-theme-key="newyear2027"] form.theme-card-form input[type="checkbox"][name="is_enabled"]');
        return { alertClass: alert ? alert.className : '', alertText: alert ? alert.textContent.replace(/\\s+/g,' ').trim() : '', enabled: cb ? cb.checked : null };
      })()`);
      expect(/ok/.test(savedOff.alertClass) && savedOff.alertText.length > 0 && savedOff.enabled === false, 'disable save wrong: ' + JSON.stringify(savedOff));

      await guest.navigate('/ar');
      await waitReady(guest, "document.querySelector('.home-hero') !== null");
      const guestOff = await guest.evaluate(`(function(){
        return {
          theme: document.documentElement.getAttribute('data-nv-theme'),
          source: document.documentElement.getAttribute('data-nv-theme-source'),
          badge: !!document.querySelector('.ny-hero-badge')
        };
      })()`);
      expect(guestOff.theme === 'base' && guestOff.source === 'default' && !guestOff.badge, 'guest not back to base after disable: ' + JSON.stringify(guestOff));

      await admin.navigate('/ar/admin/themes');
      await waitReady(admin, "document.querySelector('.theme-card[data-theme-key=\"newyear2027\"] form.theme-card-form') !== null");
      await admin.evaluate(`(function(){
        var cb = document.querySelector('.theme-card[data-theme-key="newyear2027"] form.theme-card-form input[type="checkbox"][name="is_enabled"]');
        cb.click();
      })()`);
      await click(admin, '.theme-card[data-theme-key="newyear2027"] form.theme-card-form button[type="submit"]', 500);
      await waitReady(admin, "document.querySelector('.alert-nv.ok') !== null", 15000, 'save enabled');
      const savedOn = await admin.evaluate(`(function(){
        var card = document.querySelector('.theme-card[data-theme-key="newyear2027"]');
        var cb = card.querySelector('form.theme-card-form input[type="checkbox"][name="is_enabled"]');
        var s = card.querySelector('form.theme-card-form [name="starts_at"]').value;
        var e = card.querySelector('form.theme-card-form [name="ends_at"]').value;
        var alert = document.querySelector('.alert-nv');
        return { enabled: cb.checked, start: s, end: e, alert: alert ? alert.textContent.replace(/\\s+/g,' ').trim() : '' };
      })()`);
      expect(savedOn.enabled === true && savedOn.start === '2026-12-01T00:00' && savedOn.end === '2027-01-31T23:59' && savedOn.alert.length > 0, 'enable save wrong: ' + JSON.stringify(savedOn));

      await guest.navigate('/ar');
      await waitReady(guest, "document.documentElement.getAttribute('data-nv-theme') === 'newyear2027' && document.querySelector('.ny-hero-badge') !== null");
      const guestOn = await guest.evaluate("document.documentElement.getAttribute('data-nv-theme-source')");
      expect(guestOn === 'scheduled', 'guest not scheduled after re-enable: ' + guestOn);
      return 'disabled -> guest base/default; re-enabled -> guest newyear2027/scheduled';
    });

    /* ============================================================
     * 27.7 — PHP Runner settings + honest unavailable status
     * ============================================================ */
    group = '27.php-runner';

    await check('admin PHP runner page shows honest disabled/not-configured status, no token value in DOM, server-side fields', async () => {
      await admin.navigate('/ar/admin/php-runner');
      await waitReady(admin, "document.querySelector('.admin-php-runner-page form') !== null");
      const info = await admin.evaluate(`(function(){
        var badge = document.querySelector('.admin-php-runner-page .attendance-badge');
        var body = document.body.innerHTML;
        var fields = {
          endpoint: !!document.querySelector('#php-runner-endpoint'),
          timeout: !!document.querySelector('#php-runner-timeout'),
          memory: !!document.querySelector('#php-runner-memory'),
          output: !!document.querySelector('#php-runner-output'),
          version: !!document.querySelector('#php-runner-version'),
          tokenInput: !!document.querySelector('#php-runner-token, [name="runner_token"], [name*="token"]:not([name="_token"])')
        };
        var meta = {
          timeoutMin: (document.querySelector('#php-runner-timeout')||{}).min,
          timeoutMax: (document.querySelector('#php-runner-timeout')||{}).max,
          memMin: (document.querySelector('#php-runner-memory')||{}).min,
          memMax: (document.querySelector('#php-runner-memory')||{}).max,
          outMin: (document.querySelector('#php-runner-output')||{}).min,
          outMax: (document.querySelector('#php-runner-output')||{}).max,
          checked: !!document.querySelector('input[type="checkbox"][name="enabled"]:checked')
        };
        return {
          badge: badge ? badge.textContent.replace(/\\s+/g,' ').trim() : '',
          statusCard: (document.querySelector('.admin-php-runner-page .phase27-admin-card')||{}).innerText || '',
          fields: fields, meta: meta,
          leaksToken: /Bearer\\s+[A-Za-z0-9._-]{8,}/.test(body) || /runner[_-]?token\\s*[:=]\\s*["'][^"']+["']/i.test(body)
        };
      })()`);
      expect(info.badge.length > 0 && info.statusCard.indexOf('PHP') !== -1, 'status badge/card missing: ' + JSON.stringify(info));
      expect(info.fields.endpoint && info.fields.timeout && info.fields.memory && info.fields.output && info.fields.version && !info.fields.tokenInput, 'fields wrong: ' + JSON.stringify(info));
      expect(info.meta.timeoutMin === '1' && info.meta.timeoutMax === '30' && info.meta.memMin === '16' && info.meta.memMax === '512' && info.meta.outMin === '512' && info.meta.outMax === '100000', 'field bounds wrong: ' + JSON.stringify(info.meta));
      expect(info.meta.checked === false, 'runner unexpectedly enabled');
      expect(!info.leaksToken, 'token-like value leaked to DOM');
      return JSON.stringify({ badge: info.badge, checked: info.meta.checked });
    });

    await check('screenshot: admin PHP runner page (honest disabled state)', async () => {
      await fullShot(admin, '06-admin-php-runner.png', {
        page: 'Admin PHP Runner', viewport: '1440x900 desktop',
        state: 'Admin, runner disabled, no token present, validation bounds and security note visible',
        proves: 'Runner settings are server-side, token is never rendered, and status is honest when unavailable',
      });
      return '06-admin-php-runner.png';
    });

    await check('enabling runner with endpoint but no server-side token is rejected and settings stay disabled', async () => {
      await admin.navigate('/ar/admin/php-runner');
      await waitReady(admin, "document.querySelector('.admin-php-runner-page form') !== null");
      const preText = await admin.evaluate("document.querySelector('.admin-php-runner-page .phase27-admin-card').innerText");
      await admin.evaluate(`(function(){
        var cb = document.querySelector('input[type="checkbox"][name="enabled"]');
        if (!cb.checked) cb.click();
      })()`);
      await setValue(admin, '#php-runner-endpoint', 'https://runner.example.test/execute');
      await click(admin, '.admin-php-runner-page form button[type="submit"]', 500);
      await waitReady(admin, "document.querySelector('.alert-nv') !== null", 15000, 'runner validation');
      const after = await admin.evaluate(`(function(){
        var alert = document.querySelector('.alert-nv');
        var cb = document.querySelector('input[type="checkbox"][name="enabled"]');
        var ep = document.querySelector('#php-runner-endpoint');
        return {
          alertClass: alert ? alert.className : '',
          alertText: alert ? alert.textContent.replace(/\\s+/g,' ').trim() : '',
          enabled: cb ? cb.checked : null,
          endpoint: ep ? ep.value : '',
          status: (document.querySelector('.admin-php-runner-page .attendance-badge')||{}).textContent || ''
        };
      })()`);
      if (after.enabled === false) {
        expect(/error/.test(after.alertClass) && after.alertText.length > 0, 'missing error flash: ' + JSON.stringify(after));
        expect(after.endpoint === '', 'endpoint persisted despite rejection: ' + JSON.stringify(after));
      } else {
        // If the host unexpectedly supplied a server token, the save may be valid; the runner must still be
        // unavailable without a real tested endpoint and the student API must refuse it below.
        expect(after.alertText.length > 0, 'no feedback after save attempt');
      }
      return JSON.stringify({ enabled: after.enabled, alert: after.alertText.slice(0, 80), preStatus: preText.slice(0, 40) });
    });

    await check('guest PHP execute endpoint requires authentication', async () => {
      const res = await httpWith(guest, '/ar/code-lab/php/execute', { method: 'POST', form: { code: '<?php echo 1;' } });
      expect(res.status === 302 || res.status === 401 || res.status === 403, 'guest execute not blocked: ' + res.status);
      expect(/login/i.test(res.location) || /guest/i.test(res.text), 'guest execute response unexpected: ' + res.status + ' ' + res.location);
      return 'status=' + res.status + ' location=' + res.location;
    });

    /* ============================================================
     * 27.2/27.3/27.4 — Admin assignment builder (tasks + score validation)
     * ============================================================ */
    group = '27.admin-assignment-builder';

    await check('admin assignment builder validates task score sums, reorders and removes rows', async () => {
      await admin.navigate('/ar/admin/assignments');
      await waitReady(admin, "document.querySelector('[data-assign-form] [data-task-builder]') !== null", 15000, 'assignment builder');
      // Start from a clean builder state if rows exist.
      await admin.evaluate(`(function(){
        var rows = document.querySelectorAll('[data-task-builder] [data-task-row]');
        Array.prototype.forEach.call(rows, function(r){ var b = r.querySelector('[data-task-remove]'); if (b) b.click(); });
      })()`);
      await sleep(200);
      await click(admin, '[data-task-add]', 200);
      await click(admin, '[data-task-add]', 200);
      const rowSel1 = '[data-task-builder] [data-task-row]:nth-of-type(1)';
      const rowSel2 = '[data-task-builder] [data-task-row]:nth-of-type(2)';
      // rows are siblings in [data-task-rows]; make sure indices resolve.
      const count = await admin.evaluate("document.querySelectorAll('[data-task-builder] [data-task-row]').length");
      expect(count === 2, 'expected 2 rows after add, got ' + count);
      await setValue(admin, rowSel1 + ' [data-task-field="title_ar"]', 'مهمة أولى E2E');
      await setValue(admin, rowSel1 + ' [data-task-field="max_score"]', '60');
      await setValue(admin, rowSel1 + ' [data-task-field="required_files"]', 'index.html');
      await setValue(admin, rowSel2 + ' [data-task-field="title_ar"]', 'مهمة ثانية E2E');
      await setValue(admin, rowSel2 + ' [data-task-field="max_score"]', '50');
      await setValue(admin, rowSel2 + ' [data-task-field="required_files"]', 'index.html');
      await sleep(200);
      const bad = await admin.evaluate(`(function(){
        var sum = document.querySelector('[data-task-sum]');
        var err = document.querySelector('[data-task-error]');
        var hidden = document.querySelector('[data-tasks-json]');
        return {
          sum: sum ? sum.textContent.replace(/\\s+/g,' ').trim() : '',
          sumError: sum ? sum.classList.contains('is-error') : false,
          errVisible: err ? !err.hidden && err.textContent.trim().length > 0 : false,
          errText: err ? err.textContent.trim() : '',
          json: hidden ? hidden.value : ''
        };
      })()`);
      expect(bad.sumError === true && bad.errVisible, 'sum > max not flagged: ' + JSON.stringify(bad));
      await setValue(admin, rowSel2 + ' [data-task-field="max_score"]', '40');
      await sleep(200);
      const good = await admin.evaluate(`(function(){
        var sum = document.querySelector('[data-task-sum]');
        var err = document.querySelector('[data-task-error]');
        var hidden = document.querySelector('[data-tasks-json]');
        var parsed = [];
        try { parsed = JSON.parse(hidden.value || '[]'); } catch (e) {}
        return {
          sumError: sum ? sum.classList.contains('is-error') : false,
          errHidden: err ? err.hidden : false,
          count: parsed.length,
          titles: parsed.map(function(t){ return t.title_ar; }),
          scores: parsed.map(function(t){ return String(t.max_score); })
        };
      })()`);
      expect(good.sumError === false && good.errHidden === true, 'valid sum still flagged: ' + JSON.stringify(good));
      expect(good.count === 2 && good.titles[0] === 'مهمة أولى E2E' && good.titles[1] === 'مهمة ثانية E2E', 'hidden json wrong: ' + JSON.stringify(good));
      // Move second row up -> order reversed.
      await click(admin, rowSel2 + ' [data-task-move="up"]', 250);
      const moved = await admin.evaluate(`(function(){
        var titles = Array.prototype.slice.call(document.querySelectorAll('[data-task-builder] [data-task-row] [data-task-field="title_ar"]')).map(function(i){ return i.value; });
        var hidden = document.querySelector('[data-tasks-json]');
        var parsed = [];
        try { parsed = JSON.parse(hidden.value || '[]'); } catch (e) {}
        return { titles: titles, jsonTitles: parsed.map(function(t){ return t.title_ar; }) };
      })()`);
      expect(moved.titles[0] === 'مهمة ثانية E2E' && moved.titles[1] === 'مهمة أولى E2E', 'move up failed: ' + JSON.stringify(moved));
      expect(moved.jsonTitles[0] === 'مهمة ثانية E2E' && moved.jsonTitles[1] === 'مهمة أولى E2E', 'hidden json not synced after reorder: ' + JSON.stringify(moved));
      // Move it back down.
      await click(admin, rowSel1 + ' [data-task-move="down"]', 250);
      const back = await admin.evaluate("Array.prototype.slice.call(document.querySelectorAll('[data-task-builder] [data-task-row] [data-task-field=\"title_ar\"]')).map(function(i){ return i.value; })");
      expect(back[0] === 'مهمة أولى E2E' && back[1] === 'مهمة ثانية E2E', 'move down failed: ' + JSON.stringify(back));
      // Remove second row -> 1 row.
      await click(admin, rowSel2 + ' [data-task-remove]', 250);
      const removed = await admin.evaluate("document.querySelectorAll('[data-task-builder] [data-task-row]').length");
      expect(removed === 1, 'remove row failed: ' + removed);
      // Re-add so the screenshot shows a complete two-task builder (still unsaved; no submit).
      await click(admin, '[data-task-add]', 200);
      await sleep(150);
      return 'sum 110 flagged, 100 valid; reorder + remove + re-add real DOM/JSON sync';
    });

    await check('screenshot: admin assignment builder with task rows and sum validation UI', async () => {
      await fullShot(admin, '07-admin-assignment-builder.png', {
        page: 'Admin Assignments (create form / task builder)', viewport: '1440x900 desktop',
        state: 'Admin, two task rows added (unsaved draft; no assignment created)',
        proves: 'Admin assignment form includes instructions editor, publish/due fields and live task builder',
      });
      return '07-admin-assignment-builder.png';
    });

    /* ============================================================
     * 27.2 — Student assignments grid + modal + ZIP toggle
     * ============================================================ */
    group = '27.student-assignments';

    await check('student assignments grid shows fixture card with workflow status, meta and solve button', async () => {
      await loginAs(student, studentEmail, password);
      await student.navigate('/ar/student/assignments');
      await waitReady(student, "document.querySelector('#assignment-" + assignmentId + "[data-assignment-card]') !== null", 15000, 'student assignment card');
      const info = await student.evaluate(`(function(){
        var card = document.querySelector('#assignment-${assignmentId}[data-assignment-card]');
        var badge = card.querySelector('[data-workflow-badge]');
        var open = card.querySelector('[data-assignment-open="${assignmentId}"]');
        var text = card.textContent.replace(/\\s+/g,' ').trim();
        return {
          workflow: card.getAttribute('data-workflow'),
          status: card.getAttribute('data-status'),
          badge: badge ? badge.textContent.replace(/\\s+/g,' ').trim() : '',
          openText: open ? open.textContent.replace(/\\s+/g,' ').trim() : '',
          hasTitle: text.indexOf(${JSON.stringify('واجب المرحلة 27 ' + suffix)}) !== -1,
          hasCourse: text.indexOf(${JSON.stringify(courseTitle)}) !== -1,
          hasLesson: text.indexOf(${JSON.stringify('درس الحضور اليدوي ' + suffix)}) !== -1,
          hasMax: text.indexOf('100') !== -1,
          hasTasks: text.indexOf('2') !== -1,
          text: text.slice(0, 300)
        };
      })()`);
      expect(info.workflow === 'not_started', 'expected not_started workflow: ' + JSON.stringify(info));
      expect(info.badge === 'لم يبدأ', 'expected Arabic not started badge: ' + info.badge);
      expect(info.openText === 'حل الواجب', 'solve button text wrong: ' + info.openText);
      expect(info.hasTitle && info.hasCourse && info.hasLesson && info.hasMax && info.hasTasks, 'card meta missing: ' + JSON.stringify(info));
      return 'workflow=not_started badge="لم يبدأ" button="حل الواجب"';
    });

    await check('screenshot: student assignments grid (pre-submit)', async () => {
      await fullShot(student, '08-student-assignments-grid.png', {
        page: 'Student Assignments Grid', viewport: '1440x900 desktop',
        state: 'Student, fixture assignment not started with status badge and solve button',
        proves: 'Redesigned assignment card grid exposes course/lesson/publish/due/score/status and solve entry',
      });
      return '08-student-assignments-grid.png';
    });

    let codeLabPath = '/ar/code-lab/assignment/' + assignmentId;
    await check('assignment modal shows sanitized rich instructions, task list, Code Lab link and ZIP form toggle', async () => {
      await click(student, '[data-assignment-open="' + assignmentId + '"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]') && document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open", 5000, 'assignment dialog');
      const info = await student.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-dialog="${assignmentId}"]');
        var rich = dlg.querySelector('.assignment-rich');
        var tasks = dlg.querySelectorAll('.assignment-task-list li');
        var link = dlg.querySelector('[data-code-lab-link]');
        var zipBtn = dlg.querySelector('[data-assignment-zip-toggle="${assignmentId}"]');
        var form = dlg.querySelector('form[data-assignment-zip-form="${assignmentId}"]');
        var file = form ? form.querySelector('input[type="file"][name="files[]"]') : null;
        return {
          open: dlg.open,
          richText: rich ? rich.textContent.replace(/\\s+/g,' ').trim() : '',
          richHasStrong: !!(rich && rich.querySelector('strong')),
          tasks: tasks.length,
          linkHref: link ? link.getAttribute('href') : '',
          linkText: link ? link.textContent.replace(/\\s+/g,' ').trim() : '',
          zipBtn: zipBtn ? zipBtn.textContent.replace(/\\s+/g,' ').trim() : '',
          formHidden: form ? form.hidden : null,
          accept: file ? file.getAttribute('accept') : '',
          required: file ? file.required : false
        };
      })()`);
      expect(info.open && info.richText.length > 5 && info.richHasStrong, 'rich instructions missing: ' + JSON.stringify(info));
      expect(info.tasks === 2, 'task list count wrong: ' + info.tasks);
      const linkUrl = new URL(info.linkHref, BASE);
      expect(linkUrl.pathname === '/ar/code-lab/assignment/' + assignmentId && info.linkText.indexOf('Code Lab') !== -1, 'code lab link wrong: ' + JSON.stringify(info));
      expect(info.zipBtn.length > 0 && info.formHidden === true, 'zip toggle/form initial wrong: ' + JSON.stringify(info));
      expect(info.accept.indexOf('.zip') !== -1 && info.required === true, 'zip input validation attrs wrong: ' + JSON.stringify(info));
      codeLabPath = linkUrl.pathname + linkUrl.search;
      await click(student, '[data-assignment-zip-toggle="' + assignmentId + '"]', 300);
      const shown = await student.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-dialog="${assignmentId}"]');
        var form = dlg.querySelector('form[data-assignment-zip-form="${assignmentId}"]');
        return { hidden: form ? form.hidden : null, visible: form ? !!(form.offsetWidth || form.offsetHeight) : false };
      })()`);
      expect(shown.hidden === false && shown.visible === true, 'zip form did not open: ' + JSON.stringify(shown));
      return 'tasks=2; link=' + codeLabPath + '; zip form opened; accept=' + info.accept;
    });

    await check('screenshot: assignment requirements modal with ZIP submission form', async () => {
      await viewShot(student, '09-student-assignment-modal.png', {
        page: 'Student Assignment Requirements Modal', viewport: '1440x900 desktop',
        state: 'Student, modal open with instructions, tasks, Code Lab link and ZIP form revealed',
        proves: 'Assignment popup presents requirements and both Code Lab and real ZIP submission paths',
      });
      return '09-student-assignment-modal.png';
    });

    await check('closing assignment dialog works before opening Code Lab', async () => {
      await click(student, 'dialog[data-assignment-dialog="' + assignmentId + '"] [data-assignment-close]', 250);
      const open = await student.evaluate("document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open");
      expect(open === false, 'dialog still open');
      return 'dialog closed';
    });

    /* ============================================================
     * 27.4/27.5/27.7/27.8 — Code Lab assignment mode, preview, toolbar,
     * snapshot submit, ZIP export, PHP refusal
     * ============================================================ */
    group = '27.code-lab';

    await check('Code Lab assignment mode loads assignment context, starter task files and task switcher', async () => {
      await student.navigate(codeLabPath);
      await waitReady(student, "document.querySelector('[data-code-lab][data-assignment-mode=\"1\"]') !== null && document.querySelector('[data-lab-assignment-data]') !== null && document.querySelectorAll('[data-action=\"select-task\"]').length === 2", 20000, 'code lab assignment');
      await waitReady(student, "document.querySelector('.CodeMirror') !== null && document.querySelector('.CodeMirror').CodeMirror !== undefined", 15000, 'codemirror');
      const info = await student.evaluate(`(function(){
        var root = document.querySelector('[data-code-lab]');
        var data = JSON.parse(root.querySelector('[data-lab-assignment-data]').textContent);
        var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-action="select-task"]'));
        var states = Array.prototype.slice.call(document.querySelectorAll('[data-task-state]')).map(function(el){
          return { id: el.getAttribute('data-task-state'), text: el.textContent.replace(/\\s+/g,' ').trim(), cls: el.className };
        });
        var files = data.project && data.project.files ? data.project.files.map(function(f){ return f.path; }) : [];
        return {
          phpReady: root.getAttribute('data-php-ready'),
          assignmentId: data.assignment ? String(data.assignment.id) : '',
          projectId: data.project ? String(data.project.id) : '',
          tasks: (data.tasks || []).map(function(t){ return { id: String(t.id), title: (t.title || t.title_ar || '') }; }),
          taskButtons: buttons.map(function(b){ return { id: b.getAttribute('data-task-id'), active: b.classList.contains('is-active') || b.getAttribute('aria-pressed') === 'true' }; }),
          files: files,
          fileNames: Array.prototype.slice.call(document.querySelectorAll('[data-lab-files] [data-file-id], .code-lab-file-name')).map(function(el){ return el.textContent.trim(); }).filter(Boolean).slice(0, 10),
          activeName: (document.querySelector('[data-lab-file-name]') || {}).textContent || '',
          states: states,
          detailTitle: (document.querySelector('[data-task-detail-title]') || {}).textContent || '',
          detailRequired: (document.querySelector('[data-task-detail-required]') || {}).textContent || '',
          sandbox: (document.querySelector('[data-lab-frame]') || {}).getAttribute ? document.querySelector('[data-lab-frame]').getAttribute('sandbox') : null,
          submitDisabled: (document.querySelector('[data-action="submit-assignment"]') || {}).disabled
        };
      })()`);
      expect(info.assignmentId === assignmentId && info.projectId.length > 0, 'assignment/project context wrong: ' + JSON.stringify(info));
      expect(info.tasks.length === 2 && info.taskButtons.length === 2, 'task list wrong: ' + JSON.stringify(info));
      task1Id = info.tasks[0].id;
      task2Id = info.tasks[1].id;
      projectId = info.projectId;
      expect(info.files.indexOf('task-' + task1Id + '/index.html') !== -1 && info.files.indexOf('task-' + task2Id + '/index.html') !== -1, 'starter task files missing: ' + JSON.stringify(info.files));
      expect(info.activeName.indexOf('task-' + task1Id + '/index.html') !== -1, 'active file should be task1: ' + info.activeName);
      expect(info.phpReady === '0', 'expected php_ready=0 while runner unavailable: ' + info.phpReady);
      expect(info.detailTitle.length > 0 && info.detailRequired.indexOf('index.html') !== -1, 'task detail missing: ' + JSON.stringify(info));
      expect(info.states.length === 2, 'task states missing: ' + JSON.stringify(info));
      expect(info.sandbox && info.sandbox === 'allow-scripts', 'iframe sandbox not strict: ' + info.sandbox);
      return 'tasks=' + task1Id + ',' + task2Id + ' project=' + projectId + ' php_ready=0';
    });

    await check('screenshot: Code Lab assignment workspace (desktop)', async () => {
      await fullShot(student, '10-code-lab-workspace.png', {
        page: 'Code Lab — Assignment Mode', viewport: '1440x900 desktop',
        state: 'Student, task 1 open with task list, editor, preview pane, symbol toolbar and submit button',
        proves: 'Assignment Code Lab exposes per-task workspace, supporting files and task state UI',
      });
      return '10-code-lab-workspace.png';
    });

    const task1Html = [
      '<!doctype html>',
      '<html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>P27 Task One</title>',
      '<style>body{font-family:sans-serif;padding:16px}h1{color:#5b21b6}</style></head>',
      '<body><h1 id="p27-title">P27 TASK ONE CONTENT</h1>',
      '<script>console.log("P27_TASK_ONE_CONSOLE");</script></body></html>'
    ].join('\n');
    const task2Html = [
      '<!doctype html>',
      '<html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>P27 Task Two</title>',
      '<style>body{font-family:sans-serif;padding:16px;background:#f8fafc}h1{color:#0e7490}</style></head>',
      '<body><h1 id="p27-title">P27 TASK TWO STYLED</h1>',
      '<script>console.log("P27_TASK_TWO_CONSOLE");</script></body></html>'
    ].join('\n');

    function setCmValueJs(value) {
      return `(function(){ var cm = document.querySelector('.CodeMirror').CodeMirror; cm.setValue(${JSON.stringify(value)}); cm.focus(); return cm.getValue(); })()`;
    }

    await check('live preview updates without refresh, sandboxed iframe, console bridge and debounced save state', async () => {
      const before = await student.evaluate(`(function(){
        window.__p27NavCount = performance.getEntriesByType('navigation').length;
        window.__p27Href = location.href;
        return { navs: window.__p27NavCount, href: window.__p27Href };
      })()`);
      await student.evaluate(setCmValueJs(task1Html));
      await waitReady(student, "document.querySelector('[data-lab-frame]') !== null && !document.querySelector('[data-lab-frame]').hidden && document.querySelector('[data-lab-frame]').getAttribute('src').indexOf('/preview') !== -1", 12000, 'preview frame');
      const okConsole = await student.waitFor("(document.querySelector('[data-lab-console-output]') && document.querySelector('[data-lab-console-output]').textContent.indexOf('P27_TASK_ONE_CONSOLE') !== -1)", 12000);
      expect(okConsole, 'preview console token not received');
      await sleep(1400);
      const info = await student.evaluate(`(function(){
        var frame = document.querySelector('[data-lab-frame]');
        var save = document.querySelector('[data-lab-save-state]');
        var empty = document.querySelector('[data-lab-preview-empty]');
        return {
          sandbox: frame.getAttribute('sandbox'),
          src: frame.getAttribute('src'),
          emptyHidden: empty ? empty.hidden || getComputedStyle(empty).display === 'none' : true,
          console: document.querySelector('[data-lab-console-output]').textContent,
          saveClass: save ? save.className : '',
          saveText: save ? save.textContent.replace(/\\s+/g,' ').trim() : '',
          href: location.href,
          navs: performance.getEntriesByType('navigation').length,
          storedNavs: window.__p27NavCount
        };
      })()`);
      expect(info.sandbox === 'allow-scripts', 'sandbox missing: ' + info.sandbox);
      expect(info.src.indexOf('/ar/code-lab/preview') !== -1, 'preview src wrong: ' + info.src);
      expect(!/allow-same-origin/.test(info.sandbox), 'preview must not be same-origin');
      expect(info.console.indexOf('P27_TASK_ONE_CONSOLE') !== -1, 'console bridge missing token');
      expect(/is-saved/.test(info.saveClass), 'auto-save did not reach saved state: ' + JSON.stringify(info));
      expect(info.href === before.href && info.navs === before.navs, 'page navigated/reloaded during preview');
      // Mark the iframe DOM node to prove the next update reuses the same sandbox iframe (no page reload).
      await student.evaluate("document.querySelector('[data-lab-frame]').setAttribute('data-p27-mark','1')");
      return 'console token received; sandbox=allow-scripts; auto-saved; no navigation';
    });

    await check('editing code updates preview again without reload (debounced)', async () => {
      const html2 = task1Html.replace('P27 TASK ONE CONTENT', 'P27 TASK ONE VERSION TWO').replace('P27_TASK_ONE_CONSOLE', 'P27_TASK_ONE_CONSOLE_V2');
      await student.evaluate(setCmValueJs(html2));
      const okConsole = await student.waitFor("(document.querySelector('[data-lab-console-output]') && document.querySelector('[data-lab-console-output]').textContent.indexOf('P27_TASK_ONE_CONSOLE_V2') !== -1)", 12000);
      expect(okConsole, 'second live preview token not received');
      const info = await student.evaluate(`(function(){
        return {
          mark: document.querySelector('[data-lab-frame]').getAttribute('data-p27-mark'),
          console: document.querySelector('[data-lab-console-output]').textContent,
          href: location.href,
          navs: performance.getEntriesByType('navigation').length
        };
      })()`);
      expect(info.mark === '1', 'preview iframe was replaced instead of updated in place');
      expect(info.console.indexOf('P27_TASK_ONE_CONSOLE_V2') !== -1, 'new console token missing');
      expect(info.console.indexOf('P27_TASK_ONE_CONSOLE"') === -1 && info.console.indexOf('P27_TASK_ONE_CONSOLE\n') === -1, 'old console output not cleared: ' + info.console);
      expect(info.navs === 1, 'navigation count changed: ' + info.navs);
      return 'V2 rendered in same sandbox iframe; nav count unchanged';
    });

    await check('screenshot: Code Lab live preview after edit', async () => {
      await student.evaluate("window.scrollTo({ top: 0, left: 0, behavior: 'instant' })");
      await viewShot(student, '11-code-lab-live-preview.png', {
        page: 'Code Lab live preview', viewport: '1440x900 desktop',
        state: 'Student, task 1 edited; sandboxed preview updated without reload and console line visible',
        proves: 'Debounced live preview and console bridge update in place without refreshing the page',
      });
      return '11-code-lab-live-preview.png';
    });

    await check('JS error surfaces in preview error bar and console, then clears on safe run and reset preview', async () => {
      const errHtml = '<!doctype html><html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>Err</title></head><body><h1>P27 ERROR TEST</h1><script>console.log("P27_BEFORE_BOOM"); throw new Error("P27_BOOM");</script></body></html>';
      await student.evaluate(setCmValueJs(errHtml));
      const errShown = await student.waitFor("(function(){ var e = document.querySelector('.code-lab-run-error'); return e && getComputedStyle(e).display !== 'none' && e.textContent.indexOf('P27_BOOM') !== -1; })()", 12000);
      expect(errShown, 'JS error bar not shown');
      const errInfo = await student.evaluate(`(function(){
        var err = document.querySelector('.code-lab-run-error');
        var lines = Array.prototype.slice.call(document.querySelectorAll('.code-lab-console-line.is-error')).map(function(l){ return l.textContent; });
        return {
          barText: err ? err.textContent.replace(/\\s+/g,' ').trim() : '',
          errorLines: lines,
          consoleText: (document.querySelector('[data-lab-console-output]') || {}).textContent || ''
        };
      })()`);
      expect(errInfo.barText.indexOf('P27_BOOM') !== -1 && errInfo.errorLines.some((l) => l.indexOf('P27_BOOM') !== -1), 'error details missing: ' + JSON.stringify(errInfo));

      await student.evaluate("window.scrollTo({ top: 0, left: 0, behavior: 'instant' })");
      await viewShot(student, '12-code-lab-error.png', {
        page: 'Code Lab runtime error display', viewport: '1440x900 desktop',
        state: 'Student script throws P27_BOOM; preview error bar and error console line shown',
        proves: 'Preview sandbox reports JS errors clearly to the user without breaking the editor',
      });

      const safeHtml = '<!doctype html><html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>Safe</title></head><body><h1>P27 MANUAL RUN OK</h1><script>console.log("P27_MANUAL_OK");</script></body></html>';
      await student.evaluate(setCmValueJs(safeHtml));
      await click(student, '[data-action="run"]', 250);
      const manualOk = await student.waitFor("(document.querySelector('[data-lab-console-output]') && document.querySelector('[data-lab-console-output]').textContent.indexOf('P27_MANUAL_OK') !== -1 && !document.querySelector('.code-lab-run-error'))", 12000);
      expect(manualOk, 'manual run did not clear error/emit console');
      const cleared = await student.evaluate(`(function(){
        var err = document.querySelector('.code-lab-run-error');
        var errLines = document.querySelectorAll('.code-lab-console-line.is-error').length;
        return { err: err ? err.textContent : null, errLines: errLines, console: document.querySelector('[data-lab-console-output]').textContent };
      })()`);
      expect(!cleared.err && cleared.errLines === 0 && cleared.console.indexOf('P27_MANUAL_OK') !== -1, 'error state not cleared: ' + JSON.stringify(cleared));

      await click(student, '[data-action="reset-preview"]', 350);
      const reset = await student.evaluate(`(function(){
        var empty = document.querySelector('[data-lab-preview-empty]');
        var frame = document.querySelector('[data-lab-frame]');
        var cons = document.querySelector('[data-lab-console]');
        var err = document.querySelector('.code-lab-run-error');
        return {
          emptyVisible: empty ? !empty.hidden && getComputedStyle(empty).display !== 'none' : false,
          frameHidden: frame ? frame.hidden : true,
          consoleHidden: cons ? cons.hidden : true,
          hasError: !!err,
          errorLines: document.querySelectorAll('.code-lab-console-line').length
        };
      })()`);
      expect(reset.emptyVisible && reset.consoleHidden && !reset.hasError && reset.errorLines === 0, 'reset preview incomplete: ' + JSON.stringify(reset));

      await student.evaluate("window.scrollTo({ top: 0, left: 0, behavior: 'instant' })");
      await viewShot(student, '13-code-lab-reset-preview.png', {
        page: 'Code Lab preview reset', viewport: '1440x900 desktop',
        state: 'Student clicked Reset Preview; empty state shown, console cleared, errors cleared',
        proves: 'Reset Preview returns to clean empty preview state without touching editor code',
      });
      return 'error shown; manual run cleared it; reset cleared console/frame/errors';
    });

    await check('unsaved task code preserved across task switch and active-task preview scoped per task', async () => {
      await student.evaluate(setCmValueJs(task1Html));
      // Immediately switch task before the 900ms debounce save fires.
      await click(student, '[data-action="select-task"][data-task-id="' + task2Id + '"]', 450);
      await waitReady(student, "document.querySelector('[data-lab-file-name]').textContent.indexOf('task-" + task2Id + "/index.html') !== -1", 8000, 'task2 active file');
      const task2state = await student.evaluate(`(function(){
        return {
          fileName: document.querySelector('[data-lab-file-name]').textContent.trim(),
          detailTitle: (document.querySelector('[data-task-detail-title]') || {}).textContent || '',
          detailDesc: (document.querySelector('[data-task-detail-description]') || {}).textContent || '',
          detailRequired: (document.querySelector('[data-task-detail-required]') || {}).textContent || '',
          cm: document.querySelector('.CodeMirror').CodeMirror.getValue(),
          activeBtn: (document.querySelector('[data-action="select-task"].is-active, [data-task-state].is-active') || {}).id || ''
        };
      })()`);
      expect(task2state.fileName.indexOf('task-' + task2Id + '/index.html') !== -1, 'task2 file not opened: ' + JSON.stringify(task2state));
      expect(task2state.detailTitle.indexOf('التنسيق') !== -1 && task2state.detailDesc.length > 0 && task2state.detailRequired.indexOf('index.html') !== -1, 'task2 details not updated: ' + JSON.stringify(task2state));
      expect(task2state.cm.indexOf('P27 TASK ONE') === -1, 'task2 editor leaked task1 content');

      await student.evaluate(setCmValueJs(task2Html));
      const task2Preview = await student.waitFor("(document.querySelector('[data-lab-console-output]') && document.querySelector('[data-lab-console-output]').textContent.indexOf('P27_TASK_TWO_CONSOLE') !== -1)", 12000);
      expect(task2Preview, 'task2 preview did not use active task HTML');
      const task2Run = await student.evaluate(`(function(){
        var src = (document.querySelector('[data-lab-frame]') || {}).getAttribute ? document.querySelector('[data-lab-frame]').getAttribute('src') : '';
        var cons = document.querySelector('[data-lab-console-output]');
        return { src: src, console: cons ? cons.textContent : '' };
      })()`);
      expect(task2Run.console.indexOf('P27_TASK_ONE') === -1, 'task2 preview leaked task1 console: ' + task2Run.console);
      await sleep(1200);

      await click(student, '[data-action="select-task"][data-task-id="' + task1Id + '"]', 450);
      await waitReady(student, "document.querySelector('[data-lab-file-name]').textContent.indexOf('task-" + task1Id + "/index.html') !== -1", 8000, 'task1 active file');
      const task1Back = await student.evaluate(`(function(){
        var cm = document.querySelector('.CodeMirror').CodeMirror;
        var states = Array.prototype.slice.call(document.querySelectorAll('[data-task-state]')).map(function(el){ return { id: el.getAttribute('data-task-state'), cls: el.className, text: el.textContent.replace(/\\s+/g,' ').trim() }; });
        var submit = document.querySelector('[data-action="submit-assignment"]');
        return { cm: cm.getValue(), states: states, submitDisabled: submit ? submit.disabled : null };
      })()`);
      expect(task1Back.cm.indexOf('P27 TASK ONE CONTENT') !== -1, 'task1 unsaved code lost on switch: ' + task1Back.cm.slice(0, 120));
      expect(task1Back.states.length === 2, 'task states missing: ' + JSON.stringify(task1Back.states));
      expect(task1Back.submitDisabled === false, 'submit button disabled with complete tasks');
      return 'task1 unsaved content survived switch; task2 preview used task2 HTML';
    });

    async function mobileToolbarCheck(width, shotName) {
      await student.viewport(width, 820, true);
      await student.navigate(codeLabPath);
      await waitReady(student, "document.querySelector('[data-code-lab][data-assignment-mode=\"1\"]') !== null && document.querySelector('.CodeMirror') !== null && document.querySelectorAll('[data-action=\"select-task\"]').length === 2", 20000, 'mobile code lab ' + width);
      await sleep(500);
      const info = await student.evaluate(`(function(){
        var scroller = document.querySelector('.code-lab-symbols-scroll');
        var toolbar = document.querySelector('[data-lab-symbols]');
        var editor = document.querySelector('.code-lab-editor');
        var run = document.querySelector('[data-action="run"]');
        function r(el){ if (!el) return null; var b = el.getBoundingClientRect(); return { left: b.left, right: b.right, top: b.top, bottom: b.bottom, width: b.width, height: b.height }; }
        var tr = r(toolbar), er = r(editor), rr = r(run);
        function visible(el){ if (!el) return false; var cs = getComputedStyle(el); var b = el.getBoundingClientRect(); return cs.display !== 'none' && cs.visibility !== 'hidden' && b.width > 0 && b.height > 0; }
        var symbols = toolbar ? toolbar.querySelectorAll('[data-symbol]') : [];
        return {
          vw: document.documentElement.clientWidth,
          innerWidth: innerWidth,
          scroller: scroller ? { scrollWidth: scroller.scrollWidth, clientWidth: scroller.clientWidth, overflowX: getComputedStyle(scroller).overflowX } : null,
          toolbar: tr, editor: er, run: rr,
          runVisible: visible(run),
          symbolCount: symbols.length,
          toolbarVisible: visible(toolbar),
          firstSymbol: symbols[0] ? symbols[0].getAttribute('data-symbol') : '',
          lastSymbol: symbols[symbols.length - 1] ? symbols[symbols.length - 1].getAttribute('data-symbol') : '',
          pageOverflow: document.documentElement.scrollWidth - innerWidth
        };
      })()`);
      expect(info.vw === width, 'viewport width wrong: ' + JSON.stringify(info));
      expect(info.toolbarVisible && info.scroller && info.scroller.scrollWidth > info.scroller.clientWidth + 1, 'toolbar not scrollable: ' + JSON.stringify(info));
      expect(info.symbolCount >= 22 && info.firstSymbol === '{' && info.lastSymbol === '#', 'symbols missing: ' + JSON.stringify(info));
      expect(info.toolbar.left >= -1 && info.toolbar.right <= width + 1, 'toolbar outside viewport: ' + JSON.stringify(info.toolbar));
      if (info.editor) {
        const overlapEditor = !(info.toolbar.bottom <= info.editor.top + 1 || info.toolbar.top >= info.editor.bottom - 1);
        expect(!overlapEditor, 'toolbar overlaps editor: ' + JSON.stringify({ toolbar: info.toolbar, editor: info.editor }));
      }
      if (info.runVisible && info.run) {
        const overlapRun = !(info.toolbar.bottom <= info.run.top + 1 || info.toolbar.top >= info.run.bottom - 1 || info.toolbar.right <= info.run.left + 1 || info.toolbar.left >= info.run.right - 1);
        expect(!overlapRun, 'toolbar covers Run: ' + JSON.stringify({ toolbar: info.toolbar, run: info.run }));
      }
      await student.evaluate("(function(){ var t = document.querySelector('[data-lab-symbols]'); if (t) t.scrollIntoView({ block: 'center', behavior: 'instant' }); window.scrollBy(0, -40); })()");
      await sleep(200);
      await viewShot(student, shotName, {
        page: 'Code Lab mobile toolbar ' + width, viewport: width + 'x820 mobile emulation',
        state: 'Student, symbols toolbar visible and horizontally scrollable without covering editor/Run',
        proves: 'Mobile symbol toolbar inserts actions/symbols and stays scrollable at ' + width + 'px width',
      });
      return info;
    }

    await check('mobile toolbar at 360: horizontally scrollable, in-viewport, does not cover editor/Run', async () => {
      const info = await mobileToolbarCheck(360, '14-code-lab-mobile-360.png');
      return JSON.stringify({ scroll: info.scroller.scrollWidth + '/' + info.scroller.clientWidth, symbols: info.symbolCount, runVisible: info.runVisible });
    });

    await check('mobile toolbar at 390: symbol inserts at cursor preserving selection/focus; actions Tab/Undo/Redo work; end symbol reachable by scroll', async () => {
      const info = await mobileToolbarCheck(390, '15-code-lab-mobile-390.png');
      const original = await student.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
      await student.evaluate(`(function(){
        var cm = document.querySelector('.CodeMirror').CodeMirror;
        cm.setValue('abc');
        cm.setSelection({ line: 0, ch: 1 }, { line: 0, ch: 2 });
        cm.focus();
      })()`);
      await click(student, '[data-symbol="{"]', 250);
      const afterSymbol = await student.evaluate(`(function(){
        var cm = document.querySelector('.CodeMirror').CodeMirror;
        var ae = document.activeElement;
        return {
          value: cm.getValue(),
          focused: !!(ae && (ae.closest('.CodeMirror') || ae.classList.contains('CodeMirror'))),
          cursor: cm.getCursor()
        };
      })()`);
      expect(afterSymbol.value === 'a{c', 'symbol did not replace selection at cursor: ' + JSON.stringify(afterSymbol));
      expect(afterSymbol.focused, 'editor lost focus after symbol insertion');
      // Pause past CodeMirror's history event delay so Tab creates its own undo step.
      await sleep(1400);
      await click(student, '[data-symbol-action="tab"]', 250);
      const afterTab = await student.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
      expect(afterTab === 'a{  c', 'Tab action did not insert at cursor: ' + afterTab);
      await click(student, '[data-symbol-action="undo"]', 250);
      const afterUndo = await student.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
      expect(afterUndo === 'a{c', 'Undo action failed: ' + afterUndo);
      await click(student, '[data-symbol-action="redo"]', 250);
      const afterRedo = await student.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
      expect(afterRedo === 'a{  c', 'Redo action failed: ' + afterRedo);
      const scrolled = await student.evaluate(`new Promise(function(resolve){
        var scroller = document.querySelector('.code-lab-symbols-scroll');
        var last = document.querySelector('[data-symbol="#"]');
        if (!scroller || !last) { resolve({ scrollLeft: 0, inView: false, lastSymbol: '' }); return; }
        last.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'instant' });
        requestAnimationFrame(function(){ requestAnimationFrame(function(){
          var sr = scroller.getBoundingClientRect();
          var lr = last.getBoundingClientRect();
          resolve({
            scrollLeft: scroller.scrollLeft,
            scrollWidth: scroller.scrollWidth,
            clientWidth: scroller.clientWidth,
            inView: lr.left >= sr.left - 1 && lr.right <= sr.right + 1,
            lastSymbol: last.getAttribute('data-symbol') || ''
          });
        }); });
      })`);
      expect(scrolled.inView && scrolled.lastSymbol === '#' && scrolled.scrollWidth > scrolled.clientWidth + 1, 'last symbol not reachable by horizontal scroll: ' + JSON.stringify(scrolled));
      // Restore original task content.
      await student.evaluate(setCmValueJs(original));
      await sleep(1300);
      return JSON.stringify({ scroll: info.scroller.scrollWidth + '/' + info.scroller.clientWidth, afterSymbol: afterSymbol.value, afterRedo });
    });

    await check('mobile toolbar at 430 fits viewport without overflow', async () => {
      const info = await mobileToolbarCheck(430, '16-code-lab-mobile-430.png');
      return JSON.stringify({ scroll: info.scroller.scrollWidth + '/' + info.scroller.clientWidth, pageOverflow: info.pageOverflow });
    });

    await check('desktop keeps full editor layout with mobile symbol toolbar hidden by breakpoint', async () => {
      await student.viewport(1440, 900, false);
      await student.navigate(codeLabPath);
      await waitReady(student, "document.querySelector('[data-code-lab][data-assignment-mode=\"1\"]') !== null && document.querySelector('.CodeMirror') !== null && document.querySelectorAll('[data-action=\"select-task\"]').length === 2", 20000, 'desktop code lab');
      await sleep(500);
      const info = await student.evaluate(`(function(){
        var t = document.querySelector('[data-lab-symbols]');
        var cm = document.querySelector('.CodeMirror');
        var r = cm ? cm.getBoundingClientRect() : null;
        return {
          toolbarDisplay: t ? getComputedStyle(t).display : 'missing',
          editorVisible: !!(r && r.width > 200 && r.height > 100),
          hasRun: !!document.querySelector('[data-action="run"]')
        };
      })()`);
      expect(info.toolbarDisplay === 'none', 'symbol toolbar should be hidden on desktop: ' + JSON.stringify(info));
      expect(info.editorVisible && info.hasRun, 'desktop editor/run missing: ' + JSON.stringify(info));
      return 'desktop toolbar hidden (shown <=991px); editor width > 200 and Run present';
    });

    await check('PHP execute API refuses with 503 unavailable and never fakes output (no tested external runner)', async () => {
      const token = await pageToken(student);
      expect(token.length > 0, 'missing CSRF token');
      const res = await httpWith(student, '/ar/code-lab/php/execute', {
        method: 'POST',
        headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' },
        form: { code: '<?php echo "P27_SHOULD_NEVER_APPEAR";' },
      });
      let json = null;
      try { json = JSON.parse(res.text); } catch (e) {}
      expect(res.status === 503, 'expected 503 unavailable, got ' + res.status + ' body=' + res.text.slice(0, 200));
      expect(json && json.ok === false && json.error && json.error.code === 'unavailable', 'unexpected refusal payload: ' + res.text.slice(0, 240));
      expect(res.text.indexOf('P27_SHOULD_NEVER_APPEAR') === -1, 'response echoed/faked code output');
      expect(!json.data || !json.data.result, 'response contained execution result');
      return 'status=503 code=unavailable, no fake output';
    });

    recordNotPass('real isolated PHP execution (required test)', 'UNAVAILABLE: no tested isolated external PHP runner is configured; Code Lab settings stay server-side, UI shows php_ready=0, API returns 503 unavailable and never fabricates output. PHP editor/save/preview/export still work.');

    await check('submitting assignment opens confirm dialog and stores immutable snapshot (banner success)', async () => {
      await waitReady(student, "document.querySelectorAll('[data-action=\"select-task\"]').length === 2");
      const waitSaved = "document.querySelector('[data-lab-save-state]') !== null && /is-saved/.test(document.querySelector('[data-lab-save-state]').className)";
      // Explicitly persist final task 1 and task 2 content before submitting the snapshot.
      await click(student, '[data-action="select-task"][data-task-id="' + task1Id + '"]', 450);
      await waitReady(student, "document.querySelector('[data-lab-file-name]').textContent.indexOf('task-" + task1Id + "/index.html') !== -1", 8000);
      // Force a real change event even when the editor already holds this exact text,
      // so the server save state transitions unsaved -> saving -> saved deterministically.
      await student.evaluate(setCmValueJs(task1Html + '\n<!-- p27-force-save -->'));
      await sleep(150);
      await student.evaluate(setCmValueJs(task1Html));
      await sleep(150);
      const t1Saved = await student.waitFor(waitSaved, 12000);
      expect(t1Saved, 'task1 did not reach saved state before submit');
      await sleep(250);
      await click(student, '[data-action="select-task"][data-task-id="' + task2Id + '"]', 450);
      await waitReady(student, "document.querySelector('[data-lab-file-name]').textContent.indexOf('task-" + task2Id + "/index.html') !== -1", 8000);
      await student.evaluate(setCmValueJs(task2Html + '\n<!-- p27-force-save -->'));
      await sleep(150);
      await student.evaluate(setCmValueJs(task2Html));
      await sleep(150);
      const t2Saved = await student.waitFor(waitSaved, 12000);
      expect(t2Saved, 'task2 did not reach saved state before submit');
      await sleep(350);
      await click(student, '[data-action="submit-assignment"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-dialog=\"confirm\"][open]') !== null", 6000, 'submit confirm dialog');
      const dlg = await student.evaluate(`(function(){
        var d = document.querySelector('dialog[data-dialog="confirm"]');
        return {
          title: (d.querySelector('[data-confirm-title]') || {}).textContent || '',
          message: (d.querySelector('[data-confirm-message]') || {}).textContent || '',
          button: (d.querySelector('[data-confirm-button]') || {}).textContent || ''
        };
      })()`);
      expect(dlg.title.length > 0 && dlg.message.indexOf('task-' + task1Id + '/index.html') !== -1 && dlg.message.indexOf('task-' + task2Id + '/index.html') !== -1, 'confirm dialog missing file summary: ' + JSON.stringify(dlg));
      await click(student, 'dialog[data-dialog="confirm"][open] [data-confirm-button]', 500);
      const bannerOk = await student.waitFor("(function(){ var b = document.querySelector('[data-lab-banner]'); return b && !b.hidden && b.classList.contains('is-success') && b.textContent.trim().length > 0; })()", 15000);
      expect(bannerOk, 'submit success banner missing');
      await sleep(600);
      const after = await student.evaluate(`(function(){
        var root = document.querySelector('[data-code-lab]');
        var data = JSON.parse(root.querySelector('[data-lab-assignment-data]').textContent);
        var b = document.querySelector('[data-lab-banner]');
        return {
          status: data.assignment ? String(data.assignment.workflow_status || data.assignment.status || '') : '',
          label: data.assignment ? String(data.assignment.workflow_label || '') : '',
          banner: b ? b.textContent.replace(/\\s+/g,' ').trim() : '',
          url: location.pathname
        };
      })()`);
      expect(after.banner.length > 0, 'banner text empty');
      return 'confirm listed both files; submitted; banner="' + after.banner.slice(0, 80) + '"';
    });

    await check('ZIP export returns a real ZIP with task folders/files and README only (no secrets/traversal)', async () => {
      const res = await httpBuffer(student, '/ar/code-lab/projects/' + projectId + '/export');
      fs.writeFileSync(EXPORT_FILE, res.buffer);
      expect(res.status === 200, 'export status ' + res.status);
      const ct = res.headers.get('content-type') || '';
      const cd = res.headers.get('content-disposition') || '';
      expect(/application\/zip/i.test(ct), 'content-type not zip: ' + ct);
      expect(/attachment/i.test(cd) && /\.zip/i.test(cd) && /novavix|filename\*=UTF-8/i.test(cd), 'content-disposition not sensible: ' + cd);
      expect(res.buffer.slice(0, 4).toString('hex') === '504b0304', 'not a real ZIP local header');
      const entries = parseZip(res.buffer);
      const names = entries.map((e) => e.name);
      expect(names.indexOf('task-' + task1Id + '/index.html') !== -1, 'missing task1 index.html: ' + JSON.stringify(names));
      expect(names.indexOf('task-' + task2Id + '/index.html') !== -1, 'missing task2 index.html: ' + JSON.stringify(names));
      const readme = entries.find((e) => /^README(-NOVAVIX)?\.md$/i.test(e.name));
      expect(readme, 'README missing: ' + JSON.stringify(names));
      const readmeText = readme.content.toString('utf8');
      expect(readmeText.indexOf('task-' + task1Id) !== -1 && readmeText.indexOf('task-' + task2Id) !== -1, 'README missing task structure: ' + readmeText.slice(0, 200));
      const t1 = entries.find((e) => e.name === 'task-' + task1Id + '/index.html');
      const t2 = entries.find((e) => e.name === 'task-' + task2Id + '/index.html');
      expect(t1 && t1.content.toString('utf8').indexOf('P27 TASK ONE CONTENT') !== -1, 'task1 export content mismatch');
      expect(t2 && t2.content.toString('utf8').indexOf('P27 TASK TWO STYLED') !== -1, 'task2 export content mismatch');
      for (const name of names) {
        expect(name.indexOf('..') === -1 && !name.startsWith('/') && !/config\.local|\.env|password|secret/i.test(name), 'unsafe entry in zip: ' + name);
      }
      const exportBtn = await student.evaluate("(function(){ var b = document.querySelector('[data-action=\"export-project\"]'); return b ? { text: b.textContent.replace(/\\s+/g,' ').trim(), disabled: b.disabled } : null; })()");
      expect(exportBtn && exportBtn.text.length > 0 && exportBtn.disabled === false, 'export UI button missing: ' + JSON.stringify(exportBtn));
      return 'entries=' + names.join(', ') + ' size=' + res.buffer.length + ' name="' + cd.slice(0, 80) + '"';
    });

    await check('student assignments after submit: workflow submitted, attempt + snapshot shown, no correction yet', async () => {
      await student.navigate('/ar/student/assignments');
      await waitReady(student, "document.querySelector('#assignment-" + assignmentId + "[data-assignment-card]') !== null");
      const card = await student.evaluate(`(function(){
        var card = document.querySelector('#assignment-${assignmentId}[data-assignment-card]');
        var badge = card.querySelector('[data-workflow-badge]');
        var open = card.querySelector('[data-assignment-open="${assignmentId}"]');
        return {
          workflow: card.getAttribute('data-workflow'),
          badge: badge ? badge.textContent.replace(/\\s+/g,' ').trim() : '',
          openText: open ? open.textContent.trim() : ''
        };
      })()`);
      expect(card.workflow === 'submitted' && card.badge === 'تم التسليم', 'post-submit card wrong: ' + JSON.stringify(card));
      await click(student, '[data-assignment-open="' + assignmentId + '"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]') && document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open", 5000);
      const modal = await student.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-dialog="${assignmentId}"]');
        var attempts = dlg.querySelectorAll('.student-assignment-attempt-list > *');
        var text = dlg.textContent;
        return {
          hasCorrection: !!dlg.querySelector('[data-assignment-correction]'),
          attempts: attempts.length,
          hasCodeLabBadge: /Code Lab/.test(text),
          hasTask1File: text.indexOf('task-${task1Id}/index.html') !== -1,
          hasTask2File: text.indexOf('task-${task2Id}/index.html') !== -1
        };
      })()`);
      expect(!modal.hasCorrection, 'correction visible before instructor sent it');
      expect(modal.attempts >= 1, 'attempt list missing: ' + JSON.stringify(modal));
      expect(modal.hasTask1File && modal.hasTask2File, 'attempt snapshot file names missing: ' + JSON.stringify(modal));
      await click(student, 'dialog[data-assignment-dialog="' + assignmentId + '"] [data-assignment-close]', 250);
      return JSON.stringify(modal);
    });

    /* ============================================================
     * 27.3/27.6 — Instructor review workspace, correction send, history
     * ============================================================ */
    group = '27.instructor-review';

    await check('instructor review dialog shows snapshot code and per-task + final correction form with notes', async () => {
      await loginAs(instructor, instructorEmail, password);
      await instructor.navigate('/ar/instructor/assignments/' + assignmentId);
      await waitReady(instructor, "document.querySelector('[data-assignment-review-open]') !== null", 15000, 'instructor assignment detail');
      const attempts = await instructor.evaluate("Array.prototype.slice.call(document.querySelectorAll('[data-assignment-review-open]')).map(function(b){ return b.getAttribute('data-assignment-review-open'); })");
      expect(attempts.length >= 1, 'no attempt rows');
      submissionId = attempts[0];
      await click(instructor, '[data-assignment-review-open="' + submissionId + '"]', 400);
      await waitReady(instructor, "document.querySelector('dialog[data-assignment-review-dialog=\"" + submissionId + "\"]') && document.querySelector('dialog[data-assignment-review-dialog=\"" + submissionId + "\"]').open", 6000, 'review dialog');
      const info = await instructor.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-review-dialog="${submissionId}"]');
        var snapFiles = Array.prototype.slice.call(dlg.querySelectorAll('.assign-code-file summary')).map(function(s){ return s.textContent.replace(/\\s+/g,' ').trim(); });
        var pre = Array.prototype.slice.call(dlg.querySelectorAll('pre.assign-code-preview')).map(function(p){ return p.textContent; }).join('\\n');
        var rows = Array.prototype.slice.call(dlg.querySelectorAll('.assignment-review-task')).map(function(row){
          var input = row.querySelector('input[name^="task_scores["]');
          var m = input ? /task_scores\\[(\\d+)\\]/.exec(input.name) : null;
          return { rowId: m ? m[1] : '', text: row.textContent.replace(/\\s+/g,' ').trim().slice(0,120) };
        });
        var form = dlg.querySelector('form[data-correction-form]');
        return {
          dialogOpen: dlg.open,
          snapFiles: snapFiles,
          hasTask1: pre.indexOf('P27 TASK ONE CONTENT') !== -1,
          hasTask2: pre.indexOf('P27 TASK TWO STYLED') !== -1,
          rows: rows,
          formAction: form ? form.getAttribute('action') : '',
          scoreInputs: dlg.querySelectorAll('form[data-correction-form] input[name="score"]').length,
          noteAdd: !!dlg.querySelector('[data-note-add]'),
          hasConfirmAttr: form ? form.hasAttribute('data-confirm') : false,
          history: dlg.querySelectorAll('.assignment-history-list li').length
        };
      })()`);
      expect(info.dialogOpen && info.snapFiles.length >= 2, 'dialog/snapshot missing: ' + JSON.stringify(info));
      expect(info.snapFiles.some((s) => s.indexOf('task-' + task1Id + '/index.html') !== -1) && info.snapFiles.some((s) => s.indexOf('task-' + task2Id + '/index.html') !== -1), 'snapshot file names wrong: ' + JSON.stringify(info.snapFiles));
      expect(info.hasTask1 && info.hasTask2, 'snapshot code does not match submitted final code');
      expect(info.rows.length === 2 && info.rows.every((r) => r.rowId.length > 0), 'task review rows wrong: ' + JSON.stringify(info.rows));
      expect(info.formAction.indexOf('/submissions/' + submissionId + '/correction') !== -1, 'correction action wrong: ' + info.formAction);
      expect(info.scoreInputs >= 1 && info.noteAdd && info.hasConfirmAttr, 'correction form controls missing: ' + JSON.stringify(info));
      expect(info.history === 0, 'unexpected pre-existing history');
      submissionRowIds = info.rows.map((r) => r.rowId);
      return 'snapshot files=' + info.snapFiles.join(' | ') + ' rows=' + submissionRowIds.join(',');
    });

    const corrSel = 'dialog[data-assignment-review-dialog="' + submissionId + '"]';
    await check('instructor fills per-task scores/feedback, final score, deductions/mistakes/solutions/tips and two task-linked notes', async () => {
      await setValue(instructor, corrSel + ' input[name="task_scores[' + submissionRowIds[0] + ']"]', '45');
      await setValue(instructor, corrSel + ' textarea[name="task_feedback[' + submissionRowIds[0] + ']"]', 'عمل جيد في المهمة الأولى');
      await setValue(instructor, corrSel + ' input[name="task_scores[' + submissionRowIds[1] + ']"]', '40');
      await setValue(instructor, corrSel + ' textarea[name="task_feedback[' + submissionRowIds[1] + ']"]', 'تنسيق جيد يحتاج تحسينًا');
      await setValue(instructor, corrSel + ' input[name="score"]', '85');
      await setValue(instructor, corrSel + ' textarea[name="feedback"]', 'أداء جيد بشكل عام.');
      await setValue(instructor, corrSel + ' textarea[name="deductions"]', 'خصم 3 درجات لعدم استخدام دلالات HTML.\nخصم 2 لعدم وجود alt.');
      await setValue(instructor, corrSel + ' textarea[name="mistakes"]', 'نسيت إغلاق وسم div.\nاستخدمت h1 أكثر من مرة.');
      await setValue(instructor, corrSel + ' textarea[name="solutions"]', 'يمكن استخدام main و section بدل div.');
      await setValue(instructor, corrSel + ' textarea[name="tips"]', 'راجع دلالات HTML الدلالية.');
      const notesCount = await instructor.evaluate("document.querySelectorAll('" + corrSel + " [data-note-rows] [data-note-row]').length");
      for (let i = notesCount; i < 2; i++) {
        await click(instructor, corrSel + ' [data-note-add]', 220);
      }
      await sleep(200);
      await setValue(instructor, corrSel + ' [data-note-rows] [data-note-row]:nth-child(1) textarea[name="note_body[]"]', 'ملاحظة عامة للمهمة الأولى');
      await setValue(instructor, corrSel + ' [data-note-rows] [data-note-row]:nth-child(1) select[name="note_task[]"]', String(task1Id));
      await setValue(instructor, corrSel + ' [data-note-rows] [data-note-row]:nth-child(2) textarea[name="note_body[]"]', 'ملاحظة مرتبطة بالمهمة الثانية');
      await setValue(instructor, corrSel + ' [data-note-rows] [data-note-row]:nth-child(2) select[name="note_task[]"]', String(task2Id));
      const vals = await instructor.evaluate(`(function(){
        var dlg = document.querySelector('${corrSel}');
        var notes = Array.prototype.slice.call(dlg.querySelectorAll('[data-note-rows] [data-note-row]')).map(function(r){
          var ta = r.querySelector('textarea[name="note_body[]"]');
          var sel = r.querySelector('select[name="note_task[]"]');
          return { body: ta ? ta.value : '', task: sel ? sel.value : '' };
        });
        return {
          taskScores: Array.prototype.slice.call(dlg.querySelectorAll('input[name^="task_scores["]')).map(function(i){ return i.value; }),
          score: (dlg.querySelector('input[name="score"]') || {}).value,
          notes: notes,
          feedback: (dlg.querySelector('textarea[name="feedback"]') || {}).value
        };
      })()`);
      expect(vals.taskScores.join(',') === '45,40' && vals.score === '85', 'scores not filled: ' + JSON.stringify(vals));
      expect(vals.notes.length === 2 && vals.notes[0].task === task1Id && vals.notes[1].task === task2Id && vals.notes[0].body.length > 0 && vals.notes[1].body.length > 0, 'notes not filled: ' + JSON.stringify(vals.notes));
      return 'task scores 45/40, final 85, 2 linked notes';
    });

    await check('screenshot: instructor review/correction workspace', async () => {
      await instructor.evaluate("(function(){ var d = document.querySelector('" + corrSel + "'); var card = d.querySelector('form[data-correction-form]'); if (card) card.scrollIntoView({ block: 'start', behavior: 'instant' }); })()");
      await sleep(200);
      await viewShot(instructor, '17-instructor-assignment-workspace.png', {
        page: 'Instructor Assignment Review Modal', viewport: '1440x900 desktop',
        state: 'Instructor reviewing immutable Code Lab snapshot with per-task grades, feedback groups and linked notes',
        proves: 'Instructor grades each task, final score, deductions/mistakes/solutions/tips and task-linked notes before sending',
      });
      return '17-instructor-assignment-workspace.png';
    });

    await check('correction submit opens confirm dialog then redirects with flash and persisted history', async () => {
      await click(instructor, corrSel + ' form[data-correction-form] button[type="submit"]', 350);
      await waitReady(instructor, "document.querySelector('dialog.assign-confirm-dialog[open]') !== null", 6000, 'correction confirm dialog');
      const confirm = await instructor.evaluate(`(function(){
        var d = document.querySelector('dialog.assign-confirm-dialog[open]');
        return {
          title: (d.querySelector('[data-confirm-title]') || {}).textContent || '',
          text: (d.querySelector('[data-confirm-text]') || {}).textContent || '',
          yes: (d.querySelector('[data-confirm-yes]') || {}).textContent || ''
        };
      })()`);
      expect(confirm.title.length > 0 && confirm.text.length > 0 && confirm.yes.length > 0, 'confirm content empty: ' + JSON.stringify(confirm));
      await viewShot(instructor, '18-correction-confirm-dialog.png', {
        page: 'Send correction confirmation dialog', viewport: '1440x900 desktop',
        state: 'Instructor clicked send; modal confirm explains correction will be sent to student',
        proves: 'Correction sending requires explicit confirm dialog before native submit',
      });
      await click(instructor, 'dialog.assign-confirm-dialog[open] [data-confirm-yes]', 500);
      const done = await instructor.waitFor("document.readyState === 'complete' && location.pathname.indexOf('/instructor/assignments/" + assignmentId + "') !== -1 && document.querySelector('.alert-nv.ok') !== null", 16000);
      expect(done, 'correction submit did not navigate to detail with success flash');
      const flash = await instructor.evaluate("(document.querySelector('.alert-nv.ok') || {}).textContent || ''");
      expect(flash.replace(/\s+/g, ' ').trim().length > 0, 'flash empty');

      await click(instructor, '[data-assignment-review-open="' + submissionId + '"]', 400);
      await waitReady(instructor, "document.querySelector('dialog[data-assignment-review-dialog=\"" + submissionId + "\"]') && document.querySelector('dialog[data-assignment-review-dialog=\"" + submissionId + "\"]').open", 6000);
      const persisted = await instructor.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-review-dialog="${submissionId}"]');
        var history = Array.prototype.slice.call(dlg.querySelectorAll('.assignment-history-list li')).map(function(li){ return li.textContent.replace(/\\s+/g,' ').trim(); });
        var notes = Array.prototype.slice.call(dlg.querySelectorAll('[data-note-rows] [data-note-row]')).map(function(r){
          var ta = r.querySelector('textarea[name="note_body[]"]');
          var sel = r.querySelector('select[name="note_task[]"]');
          return { body: ta ? ta.value : '', task: sel ? sel.value : '', taskText: sel && sel.selectedOptions && sel.selectedOptions[0] ? sel.selectedOptions[0].textContent.trim() : '' };
        });
        return {
          taskScores: Array.prototype.slice.call(dlg.querySelectorAll('input[name^="task_scores["]')).map(function(i){ return i.value; }),
          score: (dlg.querySelector('input[name="score"]') || {}).value,
          feedback: (dlg.querySelector('textarea[name="feedback"]') || {}).value,
          history: history,
          notes: notes,
          historyCount: dlg.querySelectorAll('.assignment-history-list li').length
        };
      })()`);
      expect(Number(persisted.score) === 85 && persisted.taskScores.join(',') === '45,40', 'scores not persisted: ' + JSON.stringify(persisted));
      const joined = persisted.history.join('\n');
      expect(persisted.historyCount >= 8, 'history entries expected >= 8, got ' + persisted.historyCount + ' :: ' + joined.slice(0, 300));
      for (const needle of ['خصم 3 درجات', 'خصم 2 لعدم وجود alt', 'نسيت إغلاق وسم div', 'استخدمت h1 أكثر من مرة', 'يمكن استخدام main', 'راجع دلالات HTML', 'ملاحظة عامة للمهمة الأولى', 'ملاحظة مرتبطة بالمهمة الثانية']) {
        expect(joined.indexOf(needle) !== -1, 'history missing "' + needle + '": ' + joined.slice(0, 500));
      }
      expect(persisted.notes.length === 2 && persisted.notes[0].task === task1Id && persisted.notes[1].task === task2Id, 'note links not persisted: ' + JSON.stringify(persisted.notes));
      expect(persisted.notes[0].taskText.indexOf('المهمة الأولى') !== -1 && persisted.notes[1].taskText.indexOf('المهمة الثانية') !== -1, 'note task option labels wrong: ' + JSON.stringify(persisted.notes));

      await instructor.evaluate("(function(){ var d = document.querySelector('" + corrSel + "'); var h = d.querySelector('.assignment-history-list'); if (h) h.scrollIntoView({ block: 'center', behavior: 'instant' }); })()");
      await sleep(200);
      await viewShot(instructor, '19-instructor-assignment-history.png', {
        page: 'Instructor correction history', viewport: '1440x900 desktop',
        state: 'Instructor reopened submission; grade history lists deductions, mistakes, alternative solution, tip and task-linked notes',
        proves: 'Correction persisted with full structured history after send confirmation',
      });
      await click(instructor, corrSel + ' [data-assignment-review-close]', 250);
      return 'flash ok; history entries=' + persisted.historyCount + '; scores 85/45/40; notes linked';
    });

    /* ============================================================
     * 27.6 — Student sees correction only after send + revisit
     * ============================================================ */
    group = '27.student-correction';

    await check('student sees graded card, correction details, task-linked notes, and can revisit after reload', async () => {
      await student.navigate('/ar/student/assignments');
      await waitReady(student, "document.querySelector('#assignment-" + assignmentId + "[data-assignment-card]') !== null");
      const card = await student.evaluate(`(function(){
        var card = document.querySelector('#assignment-${assignmentId}[data-assignment-card]');
        var badge = card.querySelector('[data-workflow-badge]');
        var grade = card.querySelector('.student-assignment-grade-value');
        var text = card.textContent.replace(/\\s+/g,' ').trim();
        return {
          workflow: card.getAttribute('data-workflow'),
          badge: badge ? badge.textContent.replace(/\\s+/g,' ').trim() : '',
          grade: grade ? grade.textContent.replace(/\\s+/g,' ').trim() : '',
          text: text.slice(0, 260)
        };
      })()`);
      expect(card.workflow === 'reviewed' && card.badge === 'تم التصحيح', 'graded card wrong: ' + JSON.stringify(card));
      expect(card.grade.replace(/\s/g, '').indexOf('85/100') !== -1, 'grade value wrong: ' + card.grade);
      await click(student, '[data-assignment-open="' + assignmentId + '"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]') && document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open", 5000);
      const info = await student.evaluate(`(function(){
        var dlg = document.querySelector('dialog[data-assignment-dialog="${assignmentId}"]');
        var corr = dlg.querySelector('[data-assignment-correction]');
        if (!corr) return { missing: true };
        var groups = {};
        Array.prototype.forEach.call(corr.querySelectorAll('.assignment-correction-group'), function(g){
          groups[g.getAttribute('data-kind')] = Array.prototype.slice.call(g.querySelectorAll('li')).map(function(li){ return li.textContent.replace(/\\s+/g,' ').trim(); });
        });
        var taskItems = Array.prototype.slice.call(corr.querySelectorAll('.assignment-correction-tasks li')).map(function(li){ return li.textContent.replace(/\\s+/g,' ').trim(); });
        var noteBadges = Array.prototype.slice.call(corr.querySelectorAll('.assignment-correction-group[data-kind="note"] li .badge-nv')).map(function(b){ return b.textContent.replace(/\\s+/g,' ').trim(); });
        return {
          meta: (corr.querySelector('.assignment-correction-meta') || {}).textContent ? corr.querySelector('.assignment-correction-meta').textContent.replace(/\\s+/g,' ').trim() : '',
          taskItems: taskItems,
          groups: groups,
          noteBadges: noteBadges,
          counts: {
            deduction: (groups.deduction || []).length,
            mistake: (groups.mistake || []).length,
            alternative: (groups.alternative || []).length,
            tip: (groups.tip || []).length,
            note: (groups.note || []).length
          }
        };
      })()`);
      expect(!info.missing, 'correction missing after send');
      expect(info.meta.replace(/\s/g, '').indexOf('85/100') !== -1, 'correction meta score missing: ' + info.meta);
      expect(info.taskItems.length === 2 && info.taskItems.join(' ').indexOf('45 / 50') !== -1 && info.taskItems.join(' ').indexOf('40 / 50') !== -1, 'task correction results wrong: ' + JSON.stringify(info.taskItems));
      expect(info.taskItems.join(' ').indexOf('عمل جيد في المهمة الأولى') !== -1 && info.taskItems.join(' ').indexOf('تنسيق جيد يحتاج تحسينًا') !== -1, 'task feedback missing');
      expect(info.counts.deduction === 2 && info.counts.mistake === 2 && info.counts.alternative === 1 && info.counts.tip === 1 && info.counts.note === 2, 'feedback group counts wrong: ' + JSON.stringify(info.counts));
      expect(info.groups.note.join(' ').indexOf('ملاحظة عامة للمهمة الأولى') !== -1 && info.groups.note.join(' ').indexOf('ملاحظة مرتبطة بالمهمة الثانية') !== -1, 'notes not shown to student');
      expect(info.noteBadges.join(' ').indexOf('المهمة الأولى') !== -1 && info.noteBadges.join(' ').indexOf('المهمة الثانية') !== -1, 'note task badges missing: ' + JSON.stringify(info.noteBadges));

      await student.evaluate("(function(){ var d = document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]'); var c = d.querySelector('[data-assignment-correction]'); if (c) c.scrollIntoView({ block: 'start', behavior: 'instant' }); })()");
      await sleep(200);
      await viewShot(student, '20-student-assignment-correction.png', {
        page: 'Student correction view', viewport: '1440x900 desktop',
        state: 'Student, graded 85/100 with per-task feedback, deductions, mistakes, alternatives, tips and task-linked notes',
        proves: 'Student sees detailed correction only after instructor sends it, with revisit support',
      });

      // Revisit: close, reopen, then reload and open again.
      await click(student, 'dialog[data-assignment-dialog="' + assignmentId + '"] [data-assignment-close]', 250);
      await click(student, '[data-assignment-open="' + assignmentId + '"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]') && document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open", 5000);
      const reopened = await student.evaluate("!!document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"] [data-assignment-correction]')");
      expect(reopened, 'correction not present on reopen');
      await student.navigate('/ar/student/assignments');
      await waitReady(student, "document.querySelector('#assignment-" + assignmentId + "[data-assignment-card]') !== null");
      await click(student, '[data-assignment-open="' + assignmentId + '"]', 350);
      await waitReady(student, "document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]') && document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"]').open", 5000);
      const afterReload = await student.evaluate("!!document.querySelector('dialog[data-assignment-dialog=\"" + assignmentId + "\"] [data-assignment-correction]')");
      expect(afterReload, 'correction missing after reload revisit');
      return 'workflow=reviewed grade=85/100; groups 2/2/1/1/2; revisitable after reload';
    });

    /* ============================================================
     * 27.9 — Manual lesson attendance
     * ============================================================ */
    group = '27.attendance';

    await check('instructor attendance report lists fixture course/lesson with export link and roster entry', async () => {
      await instructor.navigate('/ar/attendance?course_id=' + courseId);
      await waitReady(instructor, "document.body.innerText.indexOf(" + JSON.stringify(courseTitle) + ") !== -1 && document.querySelector('a[href*=\"/attendance/lesson/" + lessonId + "\"]') !== null", 15000, 'attendance report');
      const info = await instructor.evaluate(`(function(){
        var exportLink = document.querySelector('[data-attendance-export]');
        var lessonLink = document.querySelector('a[href*="/attendance/lesson/${lessonId}"]');
        var filters = document.querySelector('form[data-attendance-filters]');
        return {
          exportHref: exportLink ? exportLink.getAttribute('href') : '',
          lessonHref: lessonLink ? lessonLink.getAttribute('href') : '',
          filters: filters ? { lesson: !!filters.querySelector('[name="lesson_id"]'), status: !!filters.querySelector('[name="status"]'), search: !!filters.querySelector('[name="search"]'), from: !!filters.querySelector('[data-nv-date="from"]'), to: !!filters.querySelector('[data-nv-date="to"]') } : null,
          hasCourse: document.body.innerText.indexOf(${JSON.stringify(courseTitle)}) !== -1
        };
      })()`);
      expect(info.hasCourse && info.lessonHref && info.lessonHref.indexOf('/attendance/lesson/' + lessonId) !== -1, 'course/lesson missing: ' + JSON.stringify(info));
      const exportUrl = new URL(info.exportHref, BASE);
      expect(exportUrl.pathname === '/ar/attendance/export' && exportUrl.searchParams.get('course_id') === String(courseId), 'export link wrong: ' + info.exportHref);
      expect(info.filters && info.filters.lesson && info.filters.status && info.filters.search && info.filters.from && info.filters.to, 'filters incomplete: ' + JSON.stringify(info.filters));
      return 'export=' + info.exportHref;
    });

    await check('roster shows only enrolled fixture student (not outsider), bulk buttons, saved state, and no record before save', async () => {
      await instructor.navigate('/ar/attendance/lesson/' + lessonId + '?date=2026-12-13');
      await waitReady(instructor, "document.querySelector('[data-attendance-form]') !== null && document.querySelectorAll('tr[data-student-row]').length >= 1", 15000, 'roster');
      const info = await instructor.evaluate(`(function(){
        var rows = Array.prototype.slice.call(document.querySelectorAll('tr[data-student-row]'));
        var ids = rows.map(function(r){ return r.getAttribute('data-student-row'); });
        var target = document.querySelector('tr[data-student-row="${studentUserId}"]');
        var state = document.querySelector('[data-attendance-state]');
        var save = document.querySelector('[data-attendance-save]');
        var dateText = document.querySelector('[data-nv-date="roster"]');
        var dateIso = document.querySelector('[data-nv-date-iso="roster"]');
        return {
          count: rows.length,
          ids: ids,
          outsiderPresent: !!document.querySelector('tr[data-student-row="' + ${JSON.stringify(String(fx.roles.outsider_student))} + '"]'),
          targetText: target ? target.textContent.replace(/\\s+/g,' ').trim().slice(0, 200) : '',
          hasEmail: target ? target.textContent.indexOf(${JSON.stringify(studentEmail)}) !== -1 : false,
          hasAvatar: !!(target && target.querySelector('.attendance-avatar')),
          stateText: state ? state.textContent.replace(/\\s+/g,' ').trim() : '',
          saveVisible: save ? !!(save.offsetWidth || save.offsetHeight) : false,
          bulk: Array.prototype.slice.call(document.querySelectorAll('[data-attendance-bulk]')).map(function(b){ return b.getAttribute('data-attendance-bulk'); }),
          dateText: dateText ? dateText.value : '',
          dateIso: dateIso ? dateIso.value : '',
          recordedMeta: !!document.querySelector('.attendance-recorded-meta'),
          selectValue: target && target.querySelector('[data-attendance-status]') ? target.querySelector('[data-attendance-status]').value : null
        };
      })()`);
      expect(info.count === 1 && info.ids[0] === studentUserId && !info.outsiderPresent, 'roster scope wrong: ' + JSON.stringify(info));
      expect(info.hasEmail && info.hasAvatar, 'student row missing email/avatar: ' + JSON.stringify(info));
      expect(info.bulk.join(',') === 'present,absent,clear', 'bulk buttons missing: ' + JSON.stringify(info.bulk));
      expect(info.stateText.length > 0 && info.saveVisible, 'save state/button missing');
      expect(info.dateText === '13/12/2026' && info.dateIso === '2026-12-13', 'date mask wrong: ' + JSON.stringify(info));
      expect(info.recordedMeta === false && info.selectValue === '', 'record exists before save: ' + JSON.stringify(info));

      const httpBefore = await httpWith(instructor, '/ar/attendance/lesson/' + lessonId + '?date=2026-12-13');
      expect(httpBefore.status === 200 && httpBefore.text.indexOf('attendance-recorded-meta') === -1, 'server already has record before save');
      expect(!/name="status\\[${studentUserId}\\]"[\\s\\S]{0,400}?<option value="(present|late|absent|excused)"[^>]*selected/.test(httpBefore.text), 'server rendered saved status before save');
      return 'rows=1; bulk present/absent/clear; date 13/12/2026; clean baseline';
    });

    await check('bulk present marks dirty but does not autosave server-side; explicit save persists late + note by reload', async () => {
      await click(instructor, '[data-attendance-bulk="present"]', 300);
      const dirty = await instructor.evaluate(`(function(){
        var sel = document.querySelector('tr[data-student-row="${studentUserId}"] [data-attendance-status]');
        var st = document.querySelector('[data-attendance-state]');
        return {
          value: sel ? sel.value : '',
          stateText: st ? st.textContent.replace(/\\s+/g,' ').trim() : '',
          dirtyClass: st ? st.classList.contains('is-dirty') : false,
          stats: {
            present: (document.querySelector('[data-stat="present"]') || {}).textContent || '',
            late: (document.querySelector('[data-stat="late"]') || {}).textContent || '',
            unrecorded: (document.querySelector('[data-stat="unrecorded"]') || {}).textContent || ''
          }
        };
      })()`);
      expect(dirty.value === 'present' && dirty.dirtyClass && dirty.stateText.length > 0, 'bulk present did not mark dirty: ' + JSON.stringify(dirty));
      expect(dirty.stats.present.trim() === '1' && dirty.stats.unrecorded.trim() === '0', 'bulk stats wrong: ' + JSON.stringify(dirty.stats));

      const httpMid = await httpWith(instructor, '/ar/attendance/lesson/' + lessonId + '?date=2026-12-13');
      expect(httpMid.status === 200 && httpMid.text.indexOf('attendance-recorded-meta') === -1, 'hidden autosave detected after bulk mark');

      await viewShot(instructor, '21-attendance-roster-dirty.png', {
        page: 'Attendance roster (dirty, unsaved)', viewport: '1440x900 desktop',
        state: 'Instructor selected all present; explicit unsaved-changes state shown, nothing stored yet',
        proves: 'Bulk marking is explicit and does not silently autosave attendance',
      });

      await setValue(instructor, 'tr[data-student-row="' + studentUserId + '"] [data-attendance-status]', 'late');
      await setValue(instructor, 'tr[data-student-row="' + studentUserId + '"] [data-attendance-note]', 'وصل متأخرًا 10 دقائق');
      const lateStats = await instructor.evaluate(`(function(){
        return {
          late: (document.querySelector('[data-stat="late"]') || {}).textContent || '',
          present: (document.querySelector('[data-stat="present"]') || {}).textContent || '',
          dirty: (document.querySelector('[data-attendance-state]') || {}).classList.contains('is-dirty')
        };
      })()`);
      expect(lateStats.late.trim() === '1' && lateStats.present.trim() === '0' && lateStats.dirty, 'late stats wrong: ' + JSON.stringify(lateStats));

      await click(instructor, '[data-attendance-save]', 500);
      const saved = await instructor.waitFor("document.readyState === 'complete' && document.querySelector('tr[data-student-row=\"" + studentUserId + "\"] [data-attendance-status]') !== null && document.querySelector('tr[data-student-row=\"" + studentUserId + "\"] [data-attendance-status]').value === 'late'", 15000, 'roster saved reload');
      expect(saved, 'saved roster did not reload with late status');
      const after = await instructor.evaluate(`(function(){
        var row = document.querySelector('tr[data-student-row="${studentUserId}"]');
        var sel = row ? row.querySelector('[data-attendance-status]') : null;
        var note = row ? row.querySelector('[data-attendance-note]') : null;
        var meta = document.querySelector('.attendance-recorded-meta');
        var st = document.querySelector('[data-attendance-state]');
        var alert = document.querySelector('.alert-nv');
        return {
          value: sel ? sel.value : '',
          note: note ? note.value : '',
          meta: meta ? meta.textContent.replace(/\\s+/g,' ').trim() : '',
          stateText: st ? st.textContent.replace(/\\s+/g,' ').trim() : '',
          dirtyClass: st ? st.classList.contains('is-dirty') : false,
          stats: {
            late: (document.querySelector('[data-stat="late"]') || {}).textContent || '',
            present: (document.querySelector('[data-stat="present"]') || {}).textContent || '',
            absent: (document.querySelector('[data-stat="absent"]') || {}).textContent || '',
            excused: (document.querySelector('[data-stat="excused"]') || {}).textContent || ''
          },
          alert: alert ? alert.textContent.replace(/\\s+/g,' ').trim() : '',
          rows: document.querySelectorAll('tr[data-student-row]').length
        };
      })()`);
      expect(after.value === 'late' && after.note === 'وصل متأخرًا 10 دقائق', 'late/note not persisted: ' + JSON.stringify(after));
      expect(after.meta.length > 0 && !after.dirtyClass, 'recorded meta/state wrong: ' + JSON.stringify(after));
      expect(after.stats.late.trim() === '1' && after.stats.present.trim() === '0' && after.stats.absent.trim() === '0', 'saved stats wrong: ' + JSON.stringify(after.stats));
      expect(after.rows === 1, 'duplicate rows: ' + after.rows);
      return 'saved late + note; meta shown; stats 1 late';
    });

    await check('screenshot: attendance roster saved state', async () => {
      await viewShot(instructor, '22-attendance-roster-saved.png', {
        page: 'Attendance roster (saved)', viewport: '1440x900 desktop',
        state: 'Instructor, explicit save reloaded with late status, note and recorded timestamp',
        proves: 'Explicit حفظ الحضور persists status/note with visible saved state and recorded metadata',
      });
      return '22-attendance-roster-saved.png';
    });

    await check('bulk absent + explicit save on second date persists independently and no duplicates', async () => {
      await instructor.navigate('/ar/attendance/lesson/' + lessonId + '?date=2026-12-12');
      await waitReady(instructor, "document.querySelector('tr[data-student-row=\"" + studentUserId + "\"]') !== null");
      await click(instructor, '[data-attendance-bulk="absent"]', 300);
      const dirty = await instructor.evaluate(`(function(){
        var sel = document.querySelector('tr[data-student-row="${studentUserId}"] [data-attendance-status]');
        var st = document.querySelector('[data-attendance-state]');
        return { value: sel ? sel.value : '', dirty: st ? st.classList.contains('is-dirty') : false, absent: (document.querySelector('[data-stat="absent"]') || {}).textContent || '' };
      })()`);
      expect(dirty.value === 'absent' && dirty.dirty && dirty.absent.trim() === '1', 'bulk absent failed: ' + JSON.stringify(dirty));
      await click(instructor, '[data-attendance-save]', 500);
      const ok = await instructor.waitFor("document.readyState === 'complete' && document.querySelector('tr[data-student-row=\"" + studentUserId + "\"] [data-attendance-status]') !== null && document.querySelector('tr[data-student-row=\"" + studentUserId + "\"] [data-attendance-status]').value === 'absent' && document.querySelector('.attendance-recorded-meta') !== null", 15000, 'absent saved');
      expect(ok, 'absent not saved');
      // Reload and confirm single row + absence persisted.
      await instructor.navigate('/ar/attendance/lesson/' + lessonId + '?date=2026-12-12');
      await waitReady(instructor, "document.querySelector('tr[data-student-row=\"" + studentUserId + "\"]') !== null");
      const reload = await instructor.evaluate(`(function(){
        var rows = document.querySelectorAll('tr[data-student-row]');
        var sel = document.querySelector('tr[data-student-row="${studentUserId}"] [data-attendance-status]');
        return { rows: rows.length, value: sel ? sel.value : '', meta: !!document.querySelector('.attendance-recorded-meta') };
      })()`);
      expect(reload.rows === 1 && reload.value === 'absent' && reload.meta, 'absent reload wrong: ' + JSON.stringify(reload));
      return '2026-12-12 absent saved; reload single row';
    });

    await check('staff report aggregates records, supports status/date/search filters and renders summary', async () => {
      await instructor.navigate('/ar/attendance?course_id=' + courseId);
      await waitReady(instructor, "document.body.innerText.indexOf(" + JSON.stringify(courseTitle) + ") !== -1");
      const full = await instructor.evaluate(`(function(){
        var rows = Array.prototype.slice.call(document.querySelectorAll('.attendance-table tbody tr, table tbody tr')).map(function(tr){ return tr.textContent.replace(/\\s+/g,' ').trim(); }).filter(function(t){ return t.length > 0; });
        var exportLink = document.querySelector('[data-attendance-export]');
        return {
          rows: rows,
          summary: (document.querySelector('.attendance-summary') || {}).textContent ? document.querySelector('.attendance-summary').textContent.replace(/\\s+/g,' ').trim() : '',
          exportHref: exportLink ? exportLink.getAttribute('href') : '',
          bodyHasStudent: document.body.innerText.indexOf(${JSON.stringify(studentEmail)}) !== -1,
          bodyHasLate: document.body.innerText.indexOf('متأخر') !== -1,
          bodyHasAbsent: document.body.innerText.indexOf('غائب') !== -1,
          text: document.body.innerText.replace(/\\s+/g,' ').slice(0, 400)
        };
      })()`);
      expect(full.bodyHasStudent && full.bodyHasLate && full.bodyHasAbsent, 'report missing records: ' + JSON.stringify(full));
      expect(full.summary.length > 0, 'summary missing');
      const fullExportUrl = new URL(full.exportHref, BASE);
      expect(fullExportUrl.pathname === '/ar/attendance/export' && fullExportUrl.searchParams.get('course_id') === String(courseId), 'export link wrong: ' + full.exportHref);

      // Filter by status=late
      await instructor.navigate('/ar/attendance?course_id=' + courseId + '&status=late');
      await waitReady(instructor, "document.body.innerText.indexOf(" + JSON.stringify(courseTitle) + ") !== -1");
      const lateOnly = await instructor.evaluate(`(function(){
        var rows = Array.prototype.slice.call(document.querySelectorAll('table tbody tr')).map(function(tr){ return tr.textContent.replace(/\\s+/g,' ').trim(); }).filter(function(t){ return t.indexOf(${JSON.stringify(studentEmail)}) !== -1; });
        var text = document.body.innerText;
        return {
          matchingRows: rows.length,
          row: rows[0] || '',
          hasAbsentRowForStudent: rows.some(function(t){ return t.indexOf('غائب') !== -1; })
        };
      })()`);
      expect(lateOnly.matchingRows >= 1 && lateOnly.row.indexOf('متأخر') !== -1 && !lateOnly.hasAbsentRowForStudent, 'status filter wrong: ' + JSON.stringify(lateOnly));

      // Filter by date range (2026-12-12 only) and search substring.
      await instructor.navigate('/ar/attendance?course_id=' + courseId + '&from=2026-12-12&to=2026-12-12&search=' + encodeURIComponent(suffix));
      await waitReady(instructor, "document.body.innerText.indexOf(" + JSON.stringify(courseTitle) + ") !== -1");
      const ranged = await instructor.evaluate(`(function(){
        var rows = Array.prototype.slice.call(document.querySelectorAll('table tbody tr')).map(function(tr){ return tr.textContent.replace(/\\s+/g,' ').trim(); }).filter(function(t){ return t.indexOf(${JSON.stringify(studentEmail)}) !== -1; });
        return { matchingRows: rows.length, row: rows[0] || '' };
      })()`);
      expect(ranged.matchingRows === 1 && ranged.row.indexOf('غائب') !== -1, 'date/search filter wrong: ' + JSON.stringify(ranged));

      await instructor.navigate('/ar/attendance?course_id=' + courseId);
      await waitReady(instructor, "document.body.innerText.indexOf(" + JSON.stringify(courseTitle) + ") !== -1");
      await fullShot(instructor, '23-attendance-staff-report.png', {
        page: 'Attendance staff report', viewport: '1440x900 desktop',
        state: 'Instructor report filtered to fixture course with two recorded sessions (late + absent), summary and CSV export',
        proves: 'Staff report aggregates attendance percentages/statuses with filters, search and export link',
      });
      return 'status filter + date range + search filter verified; summary + export link present';
    });

    await check('CSV export is UTF-8 BOM CSV with rows, statuses, notes and safe formula escaping', async () => {
      const res = await httpBuffer(instructor, '/ar/attendance/export?course_id=' + courseId);
      expect(res.status === 200, 'export status ' + res.status);
      const ct = res.headers.get('content-type') || '';
      const cd = res.headers.get('content-disposition') || '';
      expect(/text\/csv/i.test(ct) && /charset=utf-8/i.test(ct), 'csv content-type wrong: ' + ct);
      expect(/attachment/i.test(cd) && /attendance-report-.*\.csv/i.test(cd), 'csv disposition wrong: ' + cd);
      expect(res.buffer[0] === 0xEF && res.buffer[1] === 0xBB && res.buffer[2] === 0xBF, 'missing UTF-8 BOM');
      const text = res.buffer.toString('utf8');
      for (const needle of ['تاريخ', studentEmail, courseTitle, 'درس الحضور اليدوي ' + suffix, 'متأخر', 'غائب', 'وصل متأخرًا 10 دقائق', '2026-12-13', '2026-12-12']) {
        expect(text.indexOf(needle) !== -1, 'CSV missing "' + needle + '": ' + text.slice(0, 300));
      }
      return 'BOM=yes rows include both dates/statuses/note; disposition="' + cd + '"';
    });

    await check('student attendance log shows summary and both lesson records with status badges and notes', async () => {
      await student.navigate('/ar/student/attendance');
      await waitReady(student, "document.querySelector('.student-attendance-page') !== null && document.querySelectorAll('.student-attendance-page table tbody tr').length >= 2", 15000, 'student attendance');
      const info = await student.evaluate(`(function(){
        var stats = Array.prototype.slice.call(document.querySelectorAll('.attendance-summary .attendance-stat')).map(function(s){ return s.textContent.replace(/\\s+/g,' ').trim(); });
        var main = document.querySelector('.attendance-stat-main strong');
        var rows = Array.prototype.slice.call(document.querySelectorAll('#student-attendance-log-title') ? [] : []);
        var tables = Array.prototype.slice.call(document.querySelectorAll('.student-attendance-page table'));
        var logRows = [];
        tables.forEach(function(t){
          if (t.closest('.student-attendance-page') && t.textContent.indexOf('13/12/2026') !== -1) {
            Array.prototype.slice.call(t.querySelectorAll('tbody tr')).forEach(function(tr){ logRows.push(tr.textContent.replace(/\\s+/g,' ').trim()); });
          }
        });
        return {
          stats: stats,
          main: main ? main.textContent.replace(/\\s+/g,' ').trim() : '',
          body: document.body.innerText.replace(/\\s+/g,' ').slice(0, 600),
          logRows: logRows,
          hasCourse: document.body.innerText.indexOf(${JSON.stringify(courseTitle)}) !== -1,
          hasLesson: document.body.innerText.indexOf(${JSON.stringify('درس الحضور اليدوي ' + suffix)}) !== -1,
          hasLate: document.body.innerText.indexOf('متأخر') !== -1,
          hasAbsent: document.body.innerText.indexOf('غائب') !== -1,
          hasNote: document.body.innerText.indexOf('وصل متأخرًا 10 دقائق') !== -1,
          hasDate1: document.body.innerText.indexOf('13/12/2026') !== -1,
          hasDate2: document.body.innerText.indexOf('12/12/2026') !== -1,
          hasPercent: document.body.innerText.indexOf('%') !== -1
        };
      })()`);
      expect(info.hasCourse && info.hasLesson && info.hasLate && info.hasAbsent && info.hasNote && info.hasDate1 && info.hasDate2 && info.hasPercent, 'student log missing data: ' + JSON.stringify(info));
      expect(info.logRows.length >= 2, 'log rows missing: ' + JSON.stringify(info.logRows));
      const statsText = info.stats.join(' | ') + ' | ' + info.main;
      expect(/2/.test(statsText) && /1/.test(statsText), 'summary stats incomplete: ' + statsText);
      await fullShot(student, '24-student-attendance-log.png', {
        page: 'Student attendance log', viewport: '1440x900 desktop',
        state: 'Student, summary percentage + courses summary + log with late/absent records and note',
        proves: 'Student dashboard shows own attendance history with statuses, dates and notes',
      });
      return 'dates 12/12 + 13/12, late + absent + note; summary=' + statsText.slice(0, 100);
    });

    /* ============================================================
     * 27.11 — Learning paths public + admin stages
     * ============================================================ */
    group = '27.learning-paths';

    await check('guest learning path shows stages/timeline/progress/skills/courses and excludes hidden stage', async () => {
      await guest.navigate('/ar/paths/' + pathSlug);
      await waitReady(guest, "document.querySelector('.path-progress-panel') !== null && document.querySelectorAll('.path-stage-item').length === 2", 15000, 'public path');
      const info = await guest.evaluate(`(function(){
        var title = document.querySelector('.path-title');
        var pct = document.querySelector('.path-progress-percent');
        var bar = document.querySelector('.path-progress-bar');
        var skills = Array.prototype.slice.call(document.querySelectorAll('.path-skill-chip')).map(function(s){ return s.textContent.replace(/\\s+/g,' ').trim(); });
        var items = Array.prototype.slice.call(document.querySelectorAll('.path-stage-item')).map(function(li){
          var t = li.querySelector('.path-stage-title');
          return { title: t ? t.textContent.replace(/\\s+/g,' ').trim() : '', status: li.getAttribute('data-stage-status'), cls: li.className };
        });
        var courses = Array.prototype.slice.call(document.querySelectorAll('.path-stage-course a[href]')).map(function(a){ return a.getAttribute('href') || ''; });
        var cont = document.querySelector('.path-step-link');
        var home = document.querySelector('.course-breadcrumb a');
        return {
          title: title ? title.textContent.replace(/\\s+/g,' ').trim() : '',
          pct: pct ? pct.textContent.replace(/\\s+/g,' ').trim() : '',
          barNow: bar ? bar.getAttribute('aria-valuenow') : '',
          stats: (document.querySelector('.path-progress-stats') || {}).textContent ? document.querySelector('.path-progress-stats').textContent.replace(/\\s+/g,' ').trim() : '',
          skills: skills,
          items: items,
          courses: courses,
          contText: cont ? cont.textContent.replace(/\\s+/g,' ').trim() : '',
          contHref: cont ? cont.getAttribute('href') : '',
          homeHref: home ? home.getAttribute('href') : '',
          hasHidden: document.body.innerText.indexOf('محطة مخفية للمدرب') !== -1,
          body: document.body.innerText.replace(/\\s+/g,' ').slice(0, 250)
        };
      })()`);
      expect(info.title === pathTitle, 'path title mismatch: ' + info.title + ' vs ' + pathTitle);
      expect(info.pct.indexOf('%') !== -1 && /^\d+$/.test(info.barNow || ''), 'progress percent/bar wrong: ' + JSON.stringify(info));
      expect(info.stats.length > 0, 'progress stats missing');
      expect(info.skills.join(' ').indexOf('HTML') !== -1 && info.skills.join(' ').indexOf('CSS') !== -1, 'skills missing: ' + JSON.stringify(info.skills));
      expect(info.items.length === 2 && info.items.some((i) => i.title.indexOf('الأساسيات') !== -1) && info.items.some((i) => i.title.indexOf('التنسيق') !== -1), 'timeline items wrong: ' + JSON.stringify(info.items));
      expect(info.items.some((i) => i.status === 'current') && info.items.some((i) => i.status === 'upcoming' || i.status === 'completed'), 'stage statuses wrong: ' + JSON.stringify(info.items));
      expect(info.courses.some((c) => c.indexOf(pathSlug.replace('-path-', '-')) !== -1 || c.indexOf(fx.course_slug) !== -1), 'linked course links missing: ' + JSON.stringify(info.courses));
      expect(info.contText.length > 0 && info.contHref.length > 0, 'continue link missing: ' + JSON.stringify(info.contHref));
      expect(new URL(info.homeHref, BASE).pathname === '/ar', 'breadcrumb home link not fixed: ' + info.homeHref);
      expect(!info.hasHidden, 'hidden stage leaked to public path');
      await fullShot(guest, '25-learning-path-guest.png', {
        page: 'Learning Path (public)', viewport: '1440x900 desktop',
        state: 'Guest, staged timeline with progress panel, skills, linked courses and hidden stage excluded',
        proves: 'Learning path journey shows real progress/timeline/stages/skills and hides unpublished stages',
      });
      return 'stages=2; pct=' + info.pct + '; skills=' + info.skills.length + '; hidden excluded';
    });

    await check('student learning path shows owned progress state and continue link', async () => {
      await student.navigate('/ar/paths/' + pathSlug);
      await waitReady(student, "document.querySelector('.path-progress-panel') !== null && document.querySelectorAll('.path-stage-item').length === 2", 15000, 'student path');
      const info = await student.evaluate(`(function(){
        return {
          title: (document.querySelector('.path-title') || {}).textContent.replace(/\\s+/g,' ').trim(),
          pct: (document.querySelector('.path-progress-percent') || {}).textContent.replace(/\\s+/g,' ').trim(),
          cont: !!document.querySelector('.path-step-link'),
          owned: !!document.querySelector('.path-owned-summary') || /مساراتي|متابعة|تقدمك/.test(document.body.innerText),
          items: document.querySelectorAll('.path-stage-item').length,
          hidden: document.body.innerText.indexOf('محطة مخفية للمدرب') !== -1
        };
      })()`);
      expect(info.title === pathTitle && info.pct.indexOf('%') !== -1 && info.cont && info.items === 2 && !info.hidden, 'student path wrong: ' + JSON.stringify(info));
      await fullShot(student, '26-learning-path-student.png', {
        page: 'Learning Path (student)', viewport: '1440x900 desktop',
        state: 'Student, enrolled fixture course, progress panel and continue-learning link',
        proves: 'Signed-in student sees the same real path progress with ownership/continuation state',
      });
      return JSON.stringify(info);
    });

    await check('admin path stages: add published stage with linked course, edit, hide, reorder, delete test stage', async () => {
      await admin.navigate('/ar/admin/learning-paths/' + pathId + '/stages');
      await waitReady(admin, "document.querySelectorAll('.path-stage-admin-card').length === 3 && document.querySelector('.path-stage-new-card form.path-stage-form') !== null", 15000, 'admin stages');
      const pre = await admin.evaluate(`(function(){
        var cards = Array.prototype.slice.call(document.querySelectorAll('.path-stage-admin-card'));
        var first = cards[0];
        var last = cards[cards.length - 1];
        function moveBtn(card, idx){ var forms = card.querySelectorAll('form[action$="/move"]'); var f = forms[idx]; return f ? f.querySelector('button') : null; }
        return {
          count: cards.length,
          titles: cards.map(function(c){ return (c.querySelector('.path-stage-admin-title') || {}).textContent.trim(); }),
          hiddenBadge: cards.some(function(c){ return c.querySelector('.badge-nv.warn') !== null && c.textContent.indexOf('محطة مخفية للمدرب') !== -1; }),
          firstUpDisabled: first ? moveBtn(first, 0).disabled : null,
          lastDownDisabled: last ? moveBtn(last, 1).disabled : null
        };
      })()`);
      expect(pre.count === 3 && pre.hiddenBadge, 'initial stage cards wrong: ' + JSON.stringify(pre));
      expect(pre.firstUpDisabled === true && pre.lastDownDisabled === true, 'move boundaries wrong: ' + JSON.stringify(pre));

      const newForm = '.path-stage-new-card form.path-stage-form';
      await setValue(admin, newForm + ' input[name="title"]', 'محطة اختبار E2E');
      await setValue(admin, newForm + ' input[name="sort_order"]', '40');
      await setValue(admin, newForm + ' textarea[name="description"]', 'وصف محطة الاختبار');
      await setValue(admin, newForm + ' textarea[name="target_skills"]', 'مهارة E2E\nمهارة ثانية');
      await setValue(admin, newForm + ' textarea[name="prerequisites"]', 'إكمال المحطة الأولى');
      await admin.evaluate("(function(){ var cb = document.querySelector('.path-stage-new-card input[name=\"course_ids[]\"][value=\"" + courseId + "\"]'); if (cb && !cb.checked) cb.click(); })()");
      await click(admin, newForm + ' button[type="submit"]', 500);
      await waitReady(admin, "document.body.innerText.indexOf('محطة اختبار E2E') !== -1 && document.querySelector('.path-stages-page .alert-nv, .admin-path-stages-page .alert-nv') !== null", 15000, 'stage added');
      const added = await admin.evaluate(`(function(){
        var card = Array.prototype.slice.call(document.querySelectorAll('.path-stage-admin-card')).find(function(c){ return c.textContent.indexOf('محطة اختبار E2E') !== -1; });
        if (!card) return { missing: true };
        return {
          id: card.id.replace('stage-', ''),
          meta: (card.querySelector('.path-stage-admin-meta') || {}).textContent.replace(/\\s+/g,' ').trim(),
          published: !!(card.querySelector('.badge-nv.ok')),
          coursesChecked: card.querySelectorAll('input[name="course_ids[]"]:checked').length,
          sort: (card.querySelector('input[name="sort_order"]') || {}).value,
          flash: (document.querySelector('.admin-path-stages-page .alert-nv') || {}).textContent || ''
        };
      })()`);
      expect(!added.missing && added.published && added.coursesChecked === 1 && added.sort === '40', 'new stage not persisted: ' + JSON.stringify(added));
      expect(added.meta.indexOf('40') !== -1, 'meta order missing 40: ' + added.meta);
      newStageId = added.id;

      await fullShot(admin, '27-admin-path-stages.png', {
        page: 'Admin Learning Path Stages', viewport: '1440x900 desktop',
        state: 'Admin, fixture hidden stage + newly added published stage "محطة اختبار E2E" linked to course',
        proves: 'Admin can add stages with skills/prerequisites, order, linked courses and publish state',
      });

      // Edit (change title/description) & hide (unpublish)
      const editSel = '#stage-' + newStageId + ' form.path-stage-form';
      await setValue(admin, editSel + ' input[name="title"]', 'محطة اختبار E2E معدلة');
      await setValue(admin, editSel + ' textarea[name="description"]', 'وصف محطة الاختبار بعد التعديل');
      await admin.evaluate("(function(){ var cb = document.querySelector('#stage-" + newStageId + " form.path-stage-form input[name=\"is_published\"]'); if (cb && cb.checked) cb.click(); })()");
      await click(admin, editSel + ' button[type="submit"]', 500);
      await waitReady(admin, "document.body.innerText.indexOf('محطة اختبار E2E معدلة') !== -1 && document.body.innerText.indexOf('محطة اختبار E2E معدلة') !== -1", 15000, 'stage edited');
      const hidden = await admin.evaluate(`(function(){
        var card = document.getElementById('stage-${newStageId}');
        return {
          title: (card.querySelector('.path-stage-admin-title') || {}).textContent.trim(),
          hiddenBadge: card.querySelector('.badge-nv.warn') !== null && card.textContent.indexOf('مخفي') !== -1 || card.textContent.indexOf('غير منشور') !== -1 || card.querySelector('.badge-nv.warn') !== null,
          checked: card.querySelector('input[name="is_published"]').checked,
          desc: card.querySelector('textarea[name="description"]').value
        };
      })()`);
      expect(hidden.title === 'محطة اختبار E2E معدلة' && hidden.checked === false && hidden.desc.indexOf('بعد التعديل') !== -1, 'edit/hide failed: ' + JSON.stringify(hidden));

      await guest.navigate('/ar/paths/' + pathSlug);
      await waitReady(guest, "document.querySelector('.path-progress-panel') !== null");
      const guestAfterHide = await guest.evaluate(`(function(){ return { hidden: document.body.innerText.indexOf('محطة اختبار E2E') !== -1, count: document.querySelectorAll('.path-stage-item').length }; })()`);
      expect(!guestAfterHide.hidden && guestAfterHide.count === 2, 'hidden stage visible publicly: ' + JSON.stringify(guestAfterHide));

      // Reorder: move new stage up (it is last by sort 40).
      await admin.navigate('/ar/admin/learning-paths/' + pathId + '/stages');
      await waitReady(admin, "document.getElementById('stage-" + newStageId + "') !== null");
      const beforeMove = await admin.evaluate(`(function(){
        return Array.prototype.slice.call(document.querySelectorAll('.path-stage-admin-card')).map(function(c){ return { id: c.id.replace('stage-', ''), sort: Number((c.querySelector('input[name="sort_order"]') || {}).value || 0), title: (c.querySelector('.path-stage-admin-title') || {}).textContent.trim() }; });
      })()`);
      await click(admin, '#stage-' + newStageId + ' form[action$="/move"]:nth-of-type(1) button', 500);
      await waitReady(admin, "document.getElementById('stage-" + newStageId + "') !== null", 15000, 'stage moved');
      const afterMove = await admin.evaluate(`(function(){
        return Array.prototype.slice.call(document.querySelectorAll('.path-stage-admin-card')).map(function(c){ return { id: c.id.replace('stage-', ''), sort: Number((c.querySelector('input[name="sort_order"]') || {}).value || 0), title: (c.querySelector('.path-stage-admin-title') || {}).textContent.trim() }; });
      })()`);
      const newBefore = beforeMove.find((c) => c.id === newStageId);
      const newAfter = afterMove.find((c) => c.id === newStageId);
      expect(newBefore && newAfter && newAfter.sort !== newBefore.sort, 'move up did not swap sort order: ' + JSON.stringify({ beforeMove, afterMove }));

      // Delete another temporary stage (real delete with confirm).
      await setValue(admin, newForm + ' input[name="title"]', 'محطة حذف E2E');
      await setValue(admin, newForm + ' input[name="sort_order"]', '50');
      await click(admin, newForm + ' button[type="submit"]', 500);
      await waitReady(admin, "document.body.innerText.indexOf('محطة حذف E2E') !== -1", 15000, 'delete-stage created');
      const delId = await admin.evaluate(`(function(){
        var card = Array.prototype.slice.call(document.querySelectorAll('.path-stage-admin-card')).find(function(c){ return c.textContent.indexOf('محطة حذف E2E') !== -1; });
        return card ? card.id.replace('stage-', '') : '';
      })()`);
      expect(delId.length > 0, 'temporary stage id missing');
      await click(admin, '#stage-' + delId + ' form[action$="/delete"] button', 350);
      await waitReady(admin, "document.querySelector('dialog.nv-confirm[open]') !== null", 6000, 'stage delete confirm dialog');
      const deleteConfirm = await admin.evaluate("(document.querySelector('dialog.nv-confirm[open] .nv-confirm-message') || {}).textContent || ''");
      expect(deleteConfirm.trim().length > 0, 'stage delete confirm message empty');
      await click(admin, 'dialog.nv-confirm[open] [data-confirm-ok]', 500);
      await waitReady(admin, "document.getElementById('stage-" + delId + "') === null", 15000, 'stage deleted');
      return 'added id=' + newStageId + '; edited; hidden publicly; reorder swapped ' + newBefore.sort + '->' + newAfter.sort + '; delete real';
    });

    /* ============================================================
     * 27.10 — Invoice PNG export
     * ============================================================ */
    group = '27.invoice-png';

    await check('invoice page shows order details and Save PNG button; export produces real 1800px-wide PNG with safe filename and fallback', async () => {
      const orderNumber = 'P27-' + suffix.toUpperCase();
      const invoiceFilename = 'novavix-invoice-' + orderNumber + '.png';
      await student.navigate('/ar/student/orders/' + orderId);
      await waitReady(student, "document.querySelector('[data-invoice-export]') !== null && document.querySelector('[data-invoice]') !== null", 15000, 'invoice page');
      const pageInfo = await student.evaluate(`(function(){
        var root = document.querySelector('[data-invoice]');
        var btn = document.querySelector('[data-invoice-export]');
        var data = {};
        try { data = JSON.parse(root.getAttribute('data-invoice') || '{}'); } catch (e) {}
        return {
          text: document.body.innerText.replace(/\\s+/g,' ').slice(0, 500),
          btnText: btn ? btn.textContent.replace(/\\s+/g,' ').trim() : '',
          number: data.number || '',
          course: data.course || '',
          customer: data.customer || '',
          amount: data.amount || '',
          hasEmail: (data.email || '').indexOf('phase27.e2e.') === 0,
          hasOrderNumber: document.body.innerText.indexOf(${JSON.stringify(orderNumber)}) !== -1,
          hasCourse: document.body.innerText.indexOf(${JSON.stringify(courseTitle)}) !== -1,
          hasCustomer: (data.customer || '').indexOf('طالب') !== -1 || document.body.innerText.indexOf('طالب المرحلة') !== -1,
          hasAmount: document.body.innerText.indexOf('120') !== -1
        };
      })()`);
      expect(pageInfo.btnText.length > 0 && pageInfo.number === orderNumber, 'invoice header/button wrong: ' + JSON.stringify(pageInfo));
      expect(pageInfo.hasOrderNumber && pageInfo.hasCourse && pageInfo.hasCustomer && pageInfo.hasAmount, 'invoice details missing: ' + JSON.stringify(pageInfo));
      expect(pageInfo.course.indexOf('كورس المرحلة 27') !== -1 && pageInfo.hasEmail, 'invoice JSON wrong: ' + JSON.stringify(pageInfo));

      await student.evaluate(`(function(){
        window.__p27 = { blob: null, name: null, type: null, size: 0, clicks: 0 };
        if (!window.__p27OrigCreate) window.__p27OrigCreate = URL.createObjectURL;
        if (!window.__p27OrigClick) window.__p27OrigClick = HTMLAnchorElement.prototype.click;
        URL.createObjectURL = function(blob){ window.__p27.blob = blob; window.__p27.type = blob && blob.type; window.__p27.size = blob ? blob.size : 0; return 'blob:p27'; };
        HTMLAnchorElement.prototype.click = function(){ if (this.download) { window.__p27.name = this.download; window.__p27.clicks++; } };
      })()`);
      await click(student, '[data-invoice-export]', 300);
      const captured = await student.waitFor("window.__p27 && window.__p27.blob !== null && window.__p27.name !== null", 15000);
      expect(captured, 'PNG blob/name not captured');
      const first = await student.evaluate(`new Promise(function(resolve, reject){
        var fr = new FileReader();
        fr.onload = function(){ resolve({ dataUrl: fr.result, name: window.__p27.name, type: window.__p27.type, size: window.__p27.size, clicks: window.__p27.clicks }); };
        fr.onerror = function(){ reject(new Error('FileReader failed')); };
        fr.readAsDataURL(window.__p27.blob);
      })`);
      expect(first.name === invoiceFilename, 'filename wrong: ' + first.name);
      expect(first.type === 'image/png', 'blob type wrong: ' + first.type);
      expect(/^data:image\/png;base64,/.test(first.dataUrl), 'data URL not PNG');
      const png = Buffer.from(first.dataUrl.split(',')[1], 'base64');
      const meta = pngInfo(png);
      expect(meta.width === 1800 && meta.height > 400, 'PNG dimensions unexpected: ' + JSON.stringify(meta));
      expect(png.length > 15000, 'PNG too small: ' + png.length);
      fs.writeFileSync(INVOICE_PNG_FILE, png);
      const exportedRel = '29-invoice-exported.png';
      fs.writeFileSync(path.join(SHOTS, exportedRel), png);
      manifest.push({
        file: exportedRel, width: meta.width, height: meta.height, bytes: png.length,
        page: 'Exported invoice PNG (real Canvas output)', viewport: '1800px wide (2x of 900 logical)',
        state: 'Generated in browser from the displayed order; Arabic RTL, customer, order number, course, amounts and date',
        proves: 'Invoice export produces a real PNG matching the invoice content, excluding UI buttons',
      });
      writeJson(MANIFEST_FILE, manifest);

      // Screenshot the displayed invoice page.
      await fullShot(student, '28-invoice-page.png', {
        page: 'Student invoice page', viewport: '1440x900 desktop',
        state: 'Student, paid fixture order with Save PNG button and invoice details',
        proves: 'Invoice page shows order/course/customer/amount and the Save PNG export control',
      });

      // Fallback path: remove canvas.toBlob and re-run.
      await student.evaluate(`(function(){
        window.__p27 = { blob: null, name: null, type: null, size: 0, clicks: 0 };
        window.__p27OrigToBlob = HTMLCanvasElement.prototype.toBlob;
        HTMLCanvasElement.prototype.toBlob = undefined;
      })()`);
      await sleep(300);
      await click(student, '[data-invoice-export]', 300);
      const fallbackCaptured = await student.waitFor("window.__p27 && window.__p27.blob !== null && window.__p27.name !== null", 15000);
      expect(fallbackCaptured, 'fallback toDataURL export did not produce blob');
      const second = await student.evaluate(`new Promise(function(resolve, reject){
        var fr = new FileReader();
        fr.onload = function(){
          HTMLCanvasElement.prototype.toBlob = window.__p27OrigToBlob;
          resolve({ dataUrl: fr.result, name: window.__p27.name, type: window.__p27.type });
        };
        fr.onerror = function(){ reject(new Error('FileReader failed')); };
        fr.readAsDataURL(window.__p27.blob);
      })`);
      expect(second.name === invoiceFilename && second.type === 'image/png', 'fallback filename/type wrong: ' + JSON.stringify(second));
      const png2 = Buffer.from(second.dataUrl.split(',')[1], 'base64');
      const meta2 = pngInfo(png2);
      expect(meta2.width === 1800 && meta2.height === meta.height, 'fallback PNG differs: ' + JSON.stringify(meta2));
      return 'PNG ' + meta.width + 'x' + meta.height + ' ' + png.length + ' bytes; filename=' + first.name + '; fallback identical size';
    });

    /* ============================================================
     * Ownership / authorization negative checks
     * ============================================================ */
    group = '27.security-negative';

    await check('guest is redirected from admin pages, code lab assignment, attendance staff pages', async () => {
      const targets = ['/ar/admin/themes', '/ar/admin/php-runner', '/ar/admin/learning-paths/' + pathId + '/stages', '/ar/code-lab/assignment/' + assignmentId, '/ar/attendance?course_id=' + courseId, '/ar/student/attendance'];
      const details = [];
      for (const t of targets) {
        const res = await httpWith(guest, t);
        expect(res.status === 302 && /login/i.test(res.location), 'guest not redirected for ' + t + ': ' + res.status + ' ' + res.location);
        details.push(t + '->302');
      }
      return details.join(', ');
    });

    await check('outsider student cannot open fixture assignment, export another project, submit or view invoice', async () => {
      await loginAs(outsiderStudent, outsiderStudentEmail, password);
      const open = await httpWith(outsiderStudent, '/ar/code-lab/assignment/' + assignmentId);
      expect(open.status === 302 || open.status === 403 || open.status === 404, 'outsider opened assignment: ' + open.status);
      expect(open.text.indexOf('P27 TASK ONE') === -1 && open.text.indexOf(courseTitle) === -1, 'outsider assignment leaked content');

      const exp = await httpBuffer(outsiderStudent, '/ar/code-lab/projects/' + projectId + '/export');
      expect(exp.status === 404 || exp.status === 403, 'foreign export not denied: ' + exp.status);
      expect(exp.buffer.slice(0, 4).toString('hex') !== '504b0304', 'foreign export returned ZIP bytes');

      await outsiderStudent.navigate('/ar/code-lab');
      await waitReady(outsiderStudent, "document.querySelector('#code-lab-csrf') !== null || document.querySelector('input[name=\"_token\"]') !== null", 15000, 'outsider code lab');
      const token = await pageToken(outsiderStudent);
      const submit = await httpWith(outsiderStudent, '/ar/code-lab/assignment/' + assignmentId + '/submit', {
        method: 'POST',
        headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' },
        form: { project_id: projectId },
      });
      expect(submit.status === 403 || submit.status === 404 || submit.status === 422, 'outsider submit response unexpected: ' + submit.status + ' ' + submit.text.slice(0, 120));
      let sj = null;
      try { sj = JSON.parse(submit.text); } catch (e) {}
      expect(!sj || sj.ok !== true, 'outsider submit succeeded: ' + submit.text.slice(0, 160));

      const inv = await httpWith(outsiderStudent, '/ar/student/orders/' + orderId);
      expect(inv.status === 403 || inv.status === 404 || inv.status === 302, 'outsider invoice status unexpected: ' + inv.status);
      const outsiderOrderNumber = 'P27-' + suffix.toUpperCase();
      expect(inv.text.indexOf(outsiderOrderNumber) === -1 && inv.text.indexOf('data-invoice-export') === -1, 'outsider saw invoice data');
      return 'assignment open blocked=' + open.status + '; export=' + exp.status + '; submit=' + submit.status + '; invoice=' + inv.status;
    });

    await check('outsider instructor cannot view fixture assignment, roster, course report or export; main student cannot save attendance', async () => {
      await loginAs(outsiderInstructor, outsiderInstructorEmail, password);
      const detail = await httpWith(outsiderInstructor, '/ar/instructor/assignments/' + assignmentId);
      expect([302, 403, 404].indexOf(detail.status) !== -1, 'outsider instructor opened assignment: ' + detail.status);
      expect(detail.text.indexOf('P27 TASK ONE') === -1 && detail.text.indexOf(studentEmail) === -1, 'outsider instructor saw submission data');

      const roster = await httpWith(outsiderInstructor, '/ar/attendance/lesson/' + lessonId + '?date=2026-12-13');
      expect(roster.status === 404 || roster.status === 403, 'outsider roster not denied: ' + roster.status);
      expect(roster.text.indexOf(studentEmail) === -1, 'outsider roster leaked student data');

      const report = await httpWith(outsiderInstructor, '/ar/attendance?course_id=' + courseId);
      expect(report.text.indexOf(courseTitle) === -1 && report.text.indexOf(studentEmail) === -1, 'outsider report leaked fixture course/students');
      const exp = await httpBuffer(outsiderInstructor, '/ar/attendance/export?course_id=' + courseId);
      expect(exp.buffer.toString('utf8').indexOf(studentEmail) === -1 && exp.buffer.toString('utf8').indexOf(courseTitle) === -1, 'outsider CSV export leaked fixture data');

      // Main student attempting to POST attendance save must be rejected and log unchanged.
      const before = await httpWith(student, '/ar/student/attendance');
      expect(before.status === 200 && before.text.indexOf('متأخر') !== -1, 'student log baseline missing');
      const token = await pageToken(student);
      const save = await httpWith(student, '/ar/attendance/lesson/' + lessonId + '/save', {
        method: 'POST',
        form: { _token: token, date: '2026-12-13', ['status[' + studentUserId + ']']: 'present', ['note[' + studentUserId + ']']: 'student self edit' },
      });
      expect(save.status !== 200, 'student POST attendance returned 200: ' + save.status + ' ' + save.text.slice(0, 120));
      const after = await httpWith(student, '/ar/student/attendance');
      expect(after.text.indexOf('متأخر') !== -1 && after.text.indexOf('student self edit') === -1 && after.text.indexOf('13/12/2026') !== -1, 'student attendance changed after forbidden save');
      return 'instructor assignment=' + detail.status + ', roster=' + roster.status + '; student save=' + save.status + ' log unchanged';
    });

    await check('student cannot post instructor correction and cannot view other student invoice', async () => {
      const before = await httpWith(student, '/ar/student/assignments');
      const token = await pageToken(student);
      const post = await httpWith(student, '/ar/instructor/assignments/' + assignmentId + '/submissions/' + submissionId + '/correction', {
        method: 'POST',
        form: { _token: token, score: '100', feedback: 'hacked' },
      });
      expect(post.status !== 200 || post.text.indexOf('hacked') === -1, 'student correction POST not blocked: ' + post.status);
      const after = await httpWith(student, '/ar/student/assignments');
      expect(after.text.indexOf('85') !== -1 && before.text.indexOf('85') !== -1, 'student grade was altered by forbidden correction post');
      return 'student correction POST status=' + post.status + '; grade remains 85';
    });

    /* ============================================================
     * 27.15 — Responsive checks + screenshots
     * ============================================================ */
    group = '27.responsive';

    async function noOverflow(page, label) {
      const info = await page.evaluate(`(function(){
        return {
          vw: document.documentElement.clientWidth,
          innerWidth: innerWidth,
          docScroll: document.documentElement.scrollWidth,
          bodyScroll: document.body.scrollWidth,
          overflow: Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - innerWidth
        };
      })()`);
      expect(info.overflow <= 1, label + ' horizontal overflow: ' + JSON.stringify(info));
      return info;
    }

    await check('homepage renders at 360/768/1366/1920 with no horizontal overflow and full theme/header', async () => {
      const sizes = [[360, 800, true, '30-home-360.png', 'full'], [768, 1024, false, '31-home-768.png', 'full'], [1366, 900, false, '32-home-1366.png', 'view'], [1920, 1080, false, '33-home-1920.png', 'full']];
      const details = [];
      for (const [w, h, mobile, shot, mode] of sizes) {
        await guest.viewport(w, h, mobile);
        await guest.navigate('/ar');
        await waitReady(guest, "document.querySelector('.home-hero') !== null && document.querySelector('header') !== null", 15000, 'home ' + w);
        const of = await noOverflow(guest, 'home ' + w);
        const info = await guest.evaluate(`(function(){
          var hero = document.querySelector('.home-hero');
          var h1 = document.querySelector('h1');
          return {
            vw: document.documentElement.clientWidth,
            innerWidth: innerWidth,
            heroVisible: !!(hero && (hero.offsetWidth || hero.offsetHeight)),
            h1: h1 ? h1.textContent.trim().slice(0, 50) : '',
            theme: document.documentElement.getAttribute('data-nv-theme'),
            navToggle: document.querySelector('[data-nav-toggle], .navbar-toggler, .nav-toggle') ? true : false
          };
        })()`);
        expect(info.innerWidth === w && info.heroVisible && info.h1.length > 0, 'home layout wrong at ' + w + ': ' + JSON.stringify(info));
        const meta = {
          page: 'Homepage responsive ' + w, viewport: w + 'x' + h + (mobile ? ' mobile emulation' : ''),
          state: 'Guest, New Year 2027 theme scheduled active, no horizontal overflow',
          proves: 'Full homepage layout renders at ' + w + 'px without horizontal scrolling',
        };
        if (mode === 'full') await fullShot(guest, shot, meta);
        else await viewShot(guest, shot, meta);
        details.push(w + ':' + of.overflow);
      }
      return details.join(' ');
    });

    await check('student assignments, learning path, attendance log and invoice render on 360/390/430 with no overflow', async () => {
      const checks = [
        [student, '/ar/student/assignments', 360, "document.querySelector('#assignment-" + assignmentId + "') !== null", 'student assignments 360'],
        [student, '/ar/student/attendance', 390, "document.querySelector('.student-attendance-page') !== null", 'student attendance 390'],
        [student, '/ar/student/orders/' + orderId, 430, "document.querySelector('[data-invoice-export]') !== null", 'invoice 430'],
        [guest, '/ar/paths/' + pathSlug, 360, "document.querySelector('.path-progress-panel') !== null", 'learning path 360'],
        [student, codeLabPath, 430, "document.querySelector('[data-code-lab][data-assignment-mode=\"1\"]') !== null && document.querySelector('.CodeMirror') !== null", 'code lab 430'],
      ];
      const details = [];
      for (const [pg, url, w, expr, label] of checks) {
        await pg.viewport(w, 820, true);
        await pg.navigate(url);
        await waitReady(pg, expr, 20000, label);
        await sleep(400);
        const of = await noOverflow(pg, label);
        details.push(label + ':' + of.overflow);
      }
      await student.viewport(1440, 900, false);
      await guest.viewport(1440, 900, false);
      return details.join(' ');
    });

    /* ============================================================
     * JS health
     * ============================================================ */
    group = '27.js-health';

    await check('no unexpected uncaught JS errors on the exercised pages', async () => {
      const allErrors = [];
      for (const pg of pages) {
        const errs = (pg.errors || []).filter((e) => {
          const s = typeof e === 'string' ? e : JSON.stringify(e);
          if (s.indexOf('P27_BOOM') !== -1) return false;
          return true;
        });
        allErrors.push.apply(allErrors, errs);
      }
      expect(allErrors.length === 0, 'unexpected page errors: ' + JSON.stringify(allErrors.slice(0, 5)));
      return '0 unexpected errors across ' + pages.length + ' sessions (P27_BOOM preview error excluded)';
    });
  } catch (error) {
    console.error('E2E fatal error in group [' + group + ']: ' + error.stack);
    results.push({ group, name: 'fatal harness error', ok: false, detail: error.message });
  } finally {
    for (const pg of pages) {
      try { await pg.close(); } catch (e) {}
    }
    const passed = results.filter((r) => r.ok).length;
    const notPass = results.filter((r) => r.notPass).length;
    const failed = results.filter((r) => !r.ok && !r.notPass).length;
    const summary = {
      ranAt: new Date().toISOString(),
      base: BASE,
      fixtureSuffix: suffix,
      total: results.length,
      passed,
      failed,
      notPass,
      results,
      screenshots: manifest,
    };
    writeJson(RESULTS_FILE, summary);
    console.log('\nPhase 27 E2E: passed=' + passed + ' failed=' + failed + ' notPass=' + notPass + ' total=' + results.length + ' screenshots=' + manifest.length);
    process.exit(failed > 0 ? 1 : 0);
  }
})();
