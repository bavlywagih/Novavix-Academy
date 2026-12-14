'use strict';

/**
 * Phase 25.3 — real-browser performance / Core Web Vitals audit.
 *
 * Measures TTFB, FCP, LCP, CLS, resource count/weight and verifies every
 * runtime asset is served locally (no external CDN) on representative pages.
 *
 * Run:
 *   php tests/phase24-ui-fixture.php create
 *   node tests/phase25-web-vitals.js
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

async function installVitals(page) {
  await page.send('Page.addScriptToEvaluateOnNewDocument', {
    source: `(function(){
      window.__p25vitals = { lcp: 0, cls: 0 };
      try {
        new PerformanceObserver(function(list){
          var entries = list.getEntries();
          if (entries.length) window.__p25vitals.lcp = entries[entries.length - 1].startTime;
        }).observe({ type: 'largest-contentful-paint', buffered: true });
      } catch (e) {}
      try {
        new PerformanceObserver(function(list){
          list.getEntries().forEach(function(entry){
            if (!entry.hadRecentInput) window.__p25vitals.cls += entry.value;
          });
        }).observe({ type: 'layout-shift', buffered: true });
      } catch (e) {}
    })();`,
  });
}

async function measure(page, pathname, width, height, mobile, label) {
  await page.viewport(width, height, mobile);
  await page.navigate(pathname);
  await page.waitFor("document.readyState === 'complete'", 10000);
  await sleep(900);

  const data = await page.evaluate(`(function(){
    var nav = performance.getEntriesByType('navigation')[0] || {};
    var paints = performance.getEntriesByType('paint') || [];
    var fcp = 0;
    paints.forEach(function(p){ if (p.name === 'first-contentful-paint') fcp = p.startTime; });
    var resources = performance.getEntriesByType('resource').map(function(r){
      return { name: r.name, type: r.initiatorType, bytes: r.transferSize || r.encodedBodySize || 0, ms: r.duration || 0 };
    });
    var external = resources.filter(function(r){
      try { return new URL(r.name).origin !== location.origin; } catch (e) { return false; }
    }).map(function(r){ return r.name; });
    return {
      ttfb: nav.responseStart || 0,
      dcl: nav.domContentLoadedEventEnd || 0,
      load: nav.loadEventEnd || 0,
      fcp: fcp,
      lcp: (window.__p25vitals || {}).lcp || 0,
      cls: (window.__p25vitals || {}).cls || 0,
      htmlBytes: (nav.transferSize || nav.encodedBodySize || 0),
      resources: resources,
      resourceBytes: resources.reduce(function(sum, r){ return sum + r.bytes; }, 0),
      external: external
    };
  })()`);

  console.log('METRIC ' + label + ' ' + pathname + ' @' + width + ' ' + JSON.stringify({
    ttfb: Math.round(data.ttfb), fcp: Math.round(data.fcp), lcp: Math.round(data.lcp),
    cls: Math.round(data.cls * 1000) / 1000, load: Math.round(data.load),
    resources: data.resources.length, resourceKB: Math.round(data.resourceBytes / 1024),
    htmlKB: Math.round(data.htmlBytes / 1024),
  }));

  ok(data.ttfb >= 0 && data.ttfb < 1500, label + ' TTFB under 1500ms', Math.round(data.ttfb) + 'ms');
  ok(data.fcp >= 0 && data.fcp < 2500, label + ' FCP under 2500ms', Math.round(data.fcp) + 'ms');
  ok(data.lcp >= 0 && data.lcp < 4000, label + ' LCP under 4000ms', Math.round(data.lcp) + 'ms');
  ok(data.cls >= 0 && data.cls < 0.25, label + ' CLS under 0.25', String(Math.round(data.cls * 1000) / 1000));
  ok(data.external.length === 0, label + ' assets are local only', JSON.stringify(data.external.slice(0, 2)));
  ok(data.htmlBytes < 350 * 1024, label + ' HTML under 350KB', Math.round(data.htmlBytes / 1024) + 'KB');
  ok(data.resources.length < 80, label + ' resource requests under 80', String(data.resources.length));
}

(async () => {
  const guest = await openPage({ base: BASE, width: 1280, height: 900 });
  const student = await openPage({ base: BASE, width: 1280, height: 900 });
  const admin = await openPage({ base: BASE, width: 1280, height: 900 });

  try {
    await installVitals(guest);
    await installVitals(student);
    await installVitals(admin);

    await measure(guest, '/ar', 1280, 900, false, 'guest home desktop');
    await measure(guest, '/ar', 390, 844, true, 'guest home mobile');
    await measure(guest, '/ar/courses', 1280, 900, false, 'guest catalog desktop');
    await measure(guest, '/ar/courses/' + slug, 390, 844, true, 'guest course mobile');

    await student.login(FX.emails.student, FX.password);
    await installVitals(student);
    await measure(student, '/ar/student', 1280, 900, false, 'student dashboard desktop');
    await measure(student, '/ar/student', 390, 844, true, 'student dashboard mobile');
    await measure(student, '/ar/code-lab', 390, 844, true, 'student code lab mobile');

    await admin.login(FX.emails.admin, FX.password);
    await installVitals(admin);
    await measure(admin, '/ar/admin', 1280, 900, false, 'admin dashboard desktop');
    await measure(admin, '/ar/admin/courses', 390, 844, true, 'admin courses mobile');
  } finally {
    await guest.close();
    await student.close();
    await admin.close();
  }

  console.log('Phase 25 web vitals: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('FATAL ' + (error && error.stack ? error.stack : error));
  process.exit(1);
});
