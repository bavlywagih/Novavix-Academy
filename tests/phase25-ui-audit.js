'use strict';

/**
 * Phase 25.1/25.2 — real-browser audit of public, student, instructor and
 * admin pages across 360/390/430/tablet/desktop widths.
 *
 * Checks layout escapes, light/dark contrast, structural issues (duplicate
 * ids, dead anchors, POST forms without CSRF, images without alt) and real
 * internal link targets. Uses the Phase 24 disposable fixture.
 *
 * Run:
 *   php tests/phase24-ui-fixture.php create
 *   node tests/phase25-ui-audit.js
 *   php tests/phase24-ui-fixture.php cleanup
 */

const fs = require('fs');
const path = require('path');
const { openPage, sleep } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase24-ui-fixture.json');

if (!fs.existsSync(STATE)) {
  console.error('fixture json is missing; run tests/phase24-ui-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const slug = FX.course_slug || ('p24ui-' + FX.suffix);
let pass = 0;
let fail = 0;

function ok(condition, label, extra = '') {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (condition) pass++;
  else fail++;
}

async function auditPage(page, pathname, widths, label, actor) {
  const geometryProblems = [];
  for (const cfg of widths) {
    await page.viewport(cfg.w, cfg.h, cfg.mobile);
    await page.navigate(pathname);
    const ready = await page.waitFor("document.readyState === 'complete'", 10000);
    if (!ready) geometryProblems.push(cfg.w + ':not-ready');
    await sleep(120);
    for (const theme of ['light', 'dark']) {
      await page.theme(theme);
      const report = await page.layout();
      if (report.escapeCount !== 0) {
        geometryProblems.push(cfg.w + '/' + theme + ' escape=' + JSON.stringify(report.escapees.slice(0, 2)));
      }
      if (report.lowContrastCount !== 0) {
        geometryProblems.push(cfg.w + '/' + theme + ' contrast=' + JSON.stringify(report.lowContrast.slice(0, 2)));
      }
    }
  }
  await page.theme('light');
  ok(geometryProblems.length === 0, actor + ' ' + label + ' layout light/dark @' + widths.map((w) => w.w).join('/'), geometryProblems.slice(0, 4).join(' | '));

  await page.viewport(1280, 900, false);
  await page.navigate(pathname);
  await page.waitFor("document.readyState === 'complete'", 10000);
  const structure = await page.evaluate(`(function(){
    var issues = [];
    var ids = {};
    var all = document.querySelectorAll('[id]');
    for (var i = 0; i < all.length; i++) {
      var id = all[i].id;
      if (!id) continue;
      ids[id] = (ids[id] || 0) + 1;
    }
    Object.keys(ids).forEach(function(key){ if (ids[key] > 1) issues.push('dup-id:' + key); });

    var anchors = document.querySelectorAll('a[href]');
    for (var a = 0; a < anchors.length; a++) {
      var el = anchors[a];
      var cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden') continue;
      var href = (el.getAttribute('href') || '').trim();
      if (href === '' || href === '#' || /^javascript:/i.test(href)) {
        issues.push('dead-anchor:' + href + ':' + String(el.textContent || '').trim().slice(0, 20));
      }
    }

    var forms = document.querySelectorAll('form');
    for (var f = 0; f < forms.length; f++) {
      var form = forms[f];
      var method = String(form.getAttribute('method') || 'get').toLowerCase();
      if (method === 'post' && !form.querySelector('input[name="_token"], input[name="csrf_token"], meta[name="csrf-token"]')) {
        issues.push('post-form-no-csrf:' + (form.getAttribute('action') || location.pathname));
      }
    }

    var imgs = document.querySelectorAll('img');
    for (var im = 0; im < imgs.length; im++) {
      if (!imgs[im].hasAttribute('alt')) issues.push('img-no-alt:' + (imgs[im].getAttribute('src') || '').slice(0, 40));
    }

    return { issues: issues, title: document.title || '', lang: document.documentElement.getAttribute('lang') || '', dir: document.documentElement.getAttribute('dir') || '' };
  })()`);
  ok(structure.issues.length === 0, actor + ' ' + label + ' structure', structure.issues.slice(0, 5).join(' | '));
  ok(structure.dir === 'rtl' && /^ar/i.test(structure.lang), actor + ' ' + label + ' rtl/ar', structure.dir + '/' + structure.lang);
  ok(structure.title.trim().length > 0, actor + ' ' + label + ' has a title', structure.title);
}

async function collectLinks(page, pathname) {
  await page.navigate(pathname);
  await page.waitFor("document.readyState === 'complete'", 10000);
  return page.evaluate(`(function(){
    var out = [];
    var anchors = document.querySelectorAll('a[href]');
    for (var i = 0; i < anchors.length; i++) {
      var raw = anchors[i].href;
      if (!raw || raw.indexOf(location.origin) !== 0) continue;
      if (/\\/logout|auth\\/google/i.test(raw)) continue;
      var url = new URL(raw);
      out.push(url.pathname + url.search);
    }
    var uniq = {};
    return out.filter(function(item){ if (uniq[item]) return false; uniq[item] = 1; return true; });
  })()`);
}

async function checkLinks(page, links) {
  const result = await page.evaluate(`(async function(list){
    var bad = [];
    for (var i = 0; i < list.length; i++) {
      try {
        var r = await fetch(list[i], { credentials: 'same-origin', headers: { 'Accept': 'text/html' } });
        if (r.status >= 400) bad.push(r.status + ' ' + list[i]);
      } catch (e) {
        bad.push('ERR ' + list[i]);
      }
    }
    return bad;
  })(${JSON.stringify(links)})`);
  return result;
}

const PHONE = [{ w: 360, h: 800, mobile: true }, { w: 390, h: 844, mobile: true }, { w: 430, h: 932, mobile: true }];
const ALL = [{ w: 360, h: 800, mobile: true }, { w: 390, h: 844, mobile: true }, { w: 430, h: 932, mobile: true }, { w: 768, h: 1024, mobile: false }, { w: 1280, h: 900, mobile: false }];

(async () => {
  const guest = await openPage({ base: BASE, width: 1280, height: 900 });
  const student = await openPage({ base: BASE, width: 1280, height: 900 });
  const instructor = await openPage({ base: BASE, width: 1280, height: 900 });
  const admin = await openPage({ base: BASE, width: 1280, height: 900 });
  const verifiedLinks = new Set();
  const brokenLinks = [];

  async function linksFor(page, pathname, actor) {
    const links = await collectLinks(page, pathname);
    const todo = links.filter((link) => !verifiedLinks.has(link));
    todo.forEach((link) => verifiedLinks.add(link));
    if (todo.length) {
      const bad = await checkLinks(page, todo);
      bad.forEach((item) => brokenLinks.push(actor + ' ' + pathname + ' -> ' + item));
    }
  }

  try {
    /* ------------------------------------------------------------- guest */

    const guestPages = [
      ['/', '/ar', 'home'],
      ['/', '/ar/courses', 'course catalog'],
      ['/', '/ar/courses/' + slug, 'course detail'],
      ['/', '/ar/paths', 'paths'],
      ['/', '/ar/search?q=' + encodeURIComponent('المرحلة'), 'search'],
      ['/', '/ar/login', 'login'],
      ['/', '/ar/register', 'register'],
    ];
    for (const [actor, pathname, label] of guestPages) {
      await auditPage(guest, pathname, ALL, label, actor);
      await linksFor(guest, pathname, actor);
    }

    /* ----------------------------------------------------------- student */

    await student.login(FX.emails.student, FX.password);
    const studentPages = [
      ['student', '/ar/student', 'dashboard'],
      ['student', '/ar/student/courses', 'courses'],
      ['student', '/ar/student/certificates', 'certificates'],
      ['student', '/ar/student/assignments', 'assignments'],
      ['student', '/ar/student/notifications', 'notifications'],
      ['student', '/ar/student/goals', 'goals'],
      ['student', '/ar/student/activity', 'activity'],
      ['student', '/ar/code-lab', 'code lab'],
      ['student', '/ar/courses/' + slug + '/lesson/' + FX.lesson_id, 'course player'],
    ];
    for (const [actor, pathname, label] of studentPages) {
      await auditPage(student, pathname, ALL, label, actor);
      await linksFor(student, pathname, actor);
    }

    /* -------------------------------------------------------- instructor */

    await instructor.login(FX.emails.instructor, FX.password);
    const instructorPages = [
      ['instructor', '/ar/instructor', 'dashboard'],
      ['instructor', '/ar/instructor/assignments', 'assignments'],
      ['instructor', '/ar/instructor/courses/' + FX.course_id + '/students', 'course students'],
    ];
    for (const [actor, pathname, label] of instructorPages) {
      await auditPage(instructor, pathname, ALL, label, actor);
      await linksFor(instructor, pathname, actor);
    }

    /* ------------------------------------------------------------- admin */

    await admin.login(FX.emails.admin, FX.password);
    const adminPages = [
      ['admin', '/ar/admin', 'dashboard'],
      ['admin', '/ar/admin/users', 'users'],
      ['admin', '/ar/admin/courses', 'courses'],
      ['admin', '/ar/admin/course-categories', 'categories'],
      ['admin', '/ar/admin/certificates', 'certificates'],
      ['admin', '/ar/admin/seo', 'seo'],
      ['admin', '/ar/admin/assignments', 'assignments'],
      ['admin', '/ar/admin/quizzes', 'quizzes'],
      ['admin', '/ar/admin/learning-paths', 'learning paths'],
      ['admin', '/ar/admin/analytics', 'analytics'],
      ['admin', '/ar/admin/activity-log', 'activity log'],
      ['admin', '/ar/admin/courses/' + FX.course_id + '/students', 'course students'],
      ['admin', '/ar/admin/courses/' + FX.course_id + '/content', 'course content'],
    ];
    for (const [actor, pathname, label] of adminPages) {
      await auditPage(admin, pathname, ALL, label, actor);
      await linksFor(admin, pathname, actor);
    }

    ok(brokenLinks.length === 0, 'all internal link targets resolve', brokenLinks.slice(0, 10).join(' | ') + ' (checked ' + verifiedLinks.size + ')');

    ok(guest.errors.length === 0 && student.errors.length === 0 && instructor.errors.length === 0 && admin.errors.length === 0,
      'no browser console errors across actors',
      JSON.stringify([guest.errors, student.errors, instructor.errors, admin.errors].flat().slice(0, 5)));

    const unexpected = []
      .concat(guest.badResponses.map((x) => 'guest ' + x))
      .concat(student.badResponses.map((x) => 'student ' + x))
      .concat(instructor.badResponses.map((x) => 'instructor ' + x))
      .concat(admin.badResponses.map((x) => 'admin ' + x))
      .filter((line) => !/\/favicon\.ico$/.test(line));
    ok(unexpected.length === 0, 'no failed same-origin responses across actors', unexpected.slice(0, 8).join(' | '));
  } finally {
    await guest.close();
    await student.close();
    await instructor.close();
    await admin.close();
  }

  console.log('Phase 25 UI audit: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('FATAL ' + (error && error.stack ? error.stack : error));
  process.exit(1);
});
