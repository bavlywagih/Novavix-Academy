'use strict';

/**
 * Phase 22 — course student management in a real browser (headless Chrome CDP).
 *
 * Run:
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase22-students-fixture.php create
 *   php tests/phase22-students-fixture.php bulk 45
 *   node tests/phase22-students-ui.js
 *   php tests/phase22-students-fixture.php cleanup
 *
 * The bulk step gives the course more than one page of students so the
 * pagination link is exercised for real.
 */

const fs = require('fs');
const path = require('path');
const { openPage } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase22-students-fixture.json');

if (!fs.existsSync(STATE)) {
  console.error('fixture json is missing; run tests/phase22-students-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const courseId = FX.course_ids[0];
const email = FX.emails && FX.emails.instructor;
const password = FX.password;
const hasBulk = Array.isArray(FX.bulk_ids) && FX.bulk_ids.length > 0;
const listPath = '/ar/instructor/courses/' + courseId + '/students';
const rel = (href) => (href.startsWith(BASE) ? href.slice(BASE.length) : href);

let fail = 0;
const ok = (condition, label, extra = '') => {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (!condition) fail++;
};

(async () => {
  const page = await openPage({ base: BASE, width: 1440, height: 900 });
  try {
    await page.login(email, password);

    await page.navigate(listPath);
    const text = await page.bodyText();
    ok(text.includes('طلاب الكورس') || text.includes('الطلاب'), 'desktop list rendered');
    ok(text.includes('صفحة 1 من'), 'pagination summary visible');

    for (const [width, mobile] of [[831, false], [390, true], [320, true]]) {
      await page.viewport(width, 900, mobile);
      let baselineSmall = new Set();
      if (mobile) {
        await page.navigate('/ar/instructor');
        const baseline = await page.layout();
        baselineSmall = new Set(baseline.small.map((item) => item.el));
      }
      await page.navigate(listPath);
      await page.theme('dark');
      const report = await page.layout();
      const extraSmall = report.small.filter((item) => !baselineSmall.has(item.el));
      ok(report.escapeCount === 0, width + 'px no escaping boxes', JSON.stringify(report.escapees));
      ok(extraSmall.length === 0, width + 'px tap targets ok (site nav baseline excluded)', JSON.stringify(extraSmall));
      ok(report.lowContrastCount === 0, width + 'px dark contrast ok', JSON.stringify(report.lowContrast));
      await page.theme('light');
      const light = await page.layout();
      ok(light.lowContrastCount === 0, width + 'px light contrast ok', JSON.stringify(light.lowContrast));
      ok(page.errors.length === 0, width + 'px no console errors', page.errors.join(' | '));
    }

    // Pagination via the real next link (needs the bulk fixture).
    await page.viewport(1440, 900, false);
    await page.navigate(listPath);
    if (hasBulk) {
      const nextHref = await page.evaluate(`(function(){
        var a = document.querySelector('.cs-pagination a[rel=next], .cs-pagination a[aria-label]');
        if (!a) { var links = document.querySelectorAll('.cs-pagination a'); a = links[links.length - 1]; }
        return a ? a.getAttribute('href') : '';
      })()`);
      ok(nextHref !== '', 'next page link exists', nextHref);
      if (nextHref) {
        await page.navigate(rel(nextHref));
        const p2 = await page.bodyText();
        ok(p2.includes('صفحة 2 من'), 'page 2 rendered');
      }
    } else {
      ok(true, 'next page link skipped (bulk fixture not created)', 'run bulk');
    }

    // State filter via URL.
    await page.navigate(listPath + '?class=completed&per_page=20');
    const filtered = await page.bodyText();
    ok(filtered.includes('صفحة 1 من'), 'filtered view renders');
    ok(!filtered.includes('طالب لم يبدأ'), 'not-started student filtered out');

    // Detail page.
    const detailHref = await page.evaluate(`(function(){
      var a = document.querySelector('.course-students-table a[href*="/students/"]');
      return a ? a.getAttribute('href') : '';
    })()`);
    ok(detailHref !== '', 'detail link exists', detailHref);
    if (detailHref) {
      await page.navigate(rel(detailHref));
      await page.theme('dark');
      const detail = await page.layout();
      ok(detail.escapeCount === 0, 'detail no escaping boxes', JSON.stringify(detail.escapees));
      ok(detail.lowContrastCount === 0, 'detail dark contrast ok', JSON.stringify(detail.lowContrast));

      await page.viewport(390, 900, true);
      await page.navigate('/ar/instructor');
      const baseline = await page.layout();
      const baselineSmall = new Set(baseline.small.map((item) => item.el));
      await page.navigate(rel(detailHref));
      const mdetail = await page.layout();
      const extraSmall = mdetail.small.filter((item) => !baselineSmall.has(item.el));
      ok(mdetail.escapeCount === 0 && extraSmall.length === 0, 'detail phone layout ok (site nav baseline excluded)', JSON.stringify([mdetail.escapees, extraSmall]));
      await page.viewport(1440, 900, false);
    }

    // Print stylesheet: filters/actions hidden, report heading shown.
    await page.navigate(listPath);
    await page.send('Emulation.setEmulatedMedia', { media: 'print' });
    const print = await page.evaluate(`(function(){
      var filters = document.querySelector('.course-students-filters');
      var printBlock = document.querySelector('.cs-print-only');
      var actions = document.querySelector('.course-students-actions');
      return {
        filters: filters ? getComputedStyle(filters).display : 'missing',
        printBlock: printBlock ? getComputedStyle(printBlock).display : 'missing',
        actions: actions ? getComputedStyle(actions).display : 'missing',
      };
    })()`);
    await page.send('Emulation.setEmulatedMedia', { media: 'screen' });
    ok(print.filters === 'none', 'print hides filters', JSON.stringify(print));
    ok(print.actions === 'none', 'print hides actions', print.actions);
    ok(print.printBlock !== 'none', 'print shows report heading', print.printBlock);

    ok(page.errors.length === 0, 'no console errors overall', page.errors.join(' | '));
    ok(page.badResponses.length === 0, 'no failed same-origin requests', page.badResponses.join(' | '));
  } finally {
    await page.close();
  }

  console.log(fail === 0 ? 'ALL PASS' : fail + ' FAILED');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('ERROR ' + error.message);
  process.exit(1);
});
