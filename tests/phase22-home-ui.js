'use strict';

/**
 * Phase 22 — homepage in a real browser (B.10).
 *
 * Run (test server + headless Chrome CDP must already be running):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   node tests/phase22-home-ui.js
 *
 * The test seeds and removes its own published review fixture in the test database.
 *
 * Guest view: checks metadata, real sections, links, responsive layouts,
 * both themes, image loading, console and network errors.
 */

const path = require('path');
const { execFileSync } = require('child_process');
const { openPage } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const PHP = process.env.PHP_BIN || 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase22-home-fixture.php');

let fail = 0;
const ok = (condition, label, extra = '') => {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (!condition) fail++;
};

(async () => {
  execFileSync(PHP, [FIXTURE, 'create'], { stdio: 'inherit' });
  const page = await openPage({ base: BASE, width: 1440, height: 900 });
  try {
    await page.navigate('/ar');
    const meta = await page.evaluate(`(function(){
      var m = function(sel) { var el = document.querySelector(sel); return el ? (el.getAttribute('content') || el.getAttribute('href') || '') : ''; };
      return {
        lang: document.documentElement.lang,
        dir: document.documentElement.dir,
        title: document.title,
        desc: m('meta[name=description]'),
        canonical: m('link[rel=canonical]'),
        ogTitle: m('meta[property="og:title"]'),
        ogDesc: m('meta[property="og:description"]'),
        ogType: m('meta[property="og:type"]'),
        h1: (document.querySelector('h1') || {}).innerText || '',
      };
    })()`);
    ok(meta.lang === 'ar' && meta.dir === 'rtl', 'arabic RTL document', meta.lang + '/' + meta.dir);
    ok(meta.title !== '' && meta.desc !== '' && meta.canonical !== '', 'title/description/canonical', meta.title);
    ok(meta.ogTitle !== '' && meta.ogDesc !== '' && meta.ogType !== '', 'Open Graph tags', meta.ogType);
    ok(meta.h1 !== '', 'hero h1 present', meta.h1.slice(0, 40));

    const sections = await page.evaluate(`(function(){
      return {
        hero: !!document.querySelector('.home-hero'),
        stats: document.querySelectorAll('.home-stat').length,
        featured: document.querySelectorAll('.home-rail-featured .course-card').length,
        rails: document.querySelectorAll('.home-rail').length,
        railCards: document.querySelectorAll('.home-rail .course-card').length,
        categories: document.querySelectorAll('.home-category-card').length,
        how: !!document.getElementById('how-it-works'),
        howSteps: document.querySelectorAll('.home-how-step').length,
        features: document.querySelectorAll('.home-feature-card').length,
        reviews: document.querySelectorAll('.home-review-card').length,
        cta: !!document.querySelector('.home-cta-panel'),
        register: !!document.querySelector('a[href$="/register"]'),
        searchForm: !!document.querySelector('form.home-search[action$="/courses"]'),
        footerLinks: document.querySelectorAll('footer a[href]').length,
        deadAnchors: Array.prototype.slice.call(document.querySelectorAll('a[href="#"], a[href^="javascript:"]')).length,
        externalAssets: performance.getEntriesByType('resource').map(function(e){ return e.name; }).filter(function(u){ return u.indexOf(location.origin) !== 0; }).length,
        images: Array.prototype.slice.call(document.querySelectorAll('img')).map(function(img){
          return { src: img.getAttribute('src'), ok: img.complete && img.naturalWidth > 0, eager: img.getAttribute('loading') !== 'lazy' };
        }).filter(function(i){ return i.eager; }),
      };
    })()`);
    ok(sections.hero && sections.cta && sections.how && sections.searchForm, 'hero / search / how / cta sections');
    ok(sections.stats === 4, 'four real stat cards', String(sections.stats));
    ok(sections.rails >= 1 && sections.railCards > 0, 'available course rails render', sections.rails + ' rails / ' + sections.railCards + ' cards');
    ok(sections.categories > 0, 'category cards rendered', String(sections.categories));
    ok(sections.howSteps > 0 && sections.features > 0, 'how steps and features render', sections.howSteps + '/' + sections.features);
    ok(sections.reviews > 0, 'published reviews render', String(sections.reviews));
    ok(sections.register, 'register CTA present');
    ok(sections.footerLinks >= 4, 'footer navigation present', String(sections.footerLinks));
    ok(sections.deadAnchors === 0, 'no dead placeholder anchors', String(sections.deadAnchors));
    ok(sections.externalAssets === 0, 'no external asset requests', String(sections.externalAssets));
    ok(sections.images.every((img) => img.ok), 'eager images loaded', JSON.stringify(sections.images));

    // Every same-origin link on the page must resolve without a server error.
    const links = await page.evaluate(`(function(){
      var seen = {}, out = [];
      var anchors = document.querySelectorAll('a[href]');
      for (var i = 0; i < anchors.length; i++) {
        var raw = anchors[i].getAttribute('href');
        if (!raw || raw.charAt(0) === '#') continue;
        var u = new URL(raw, location.href);
        if (u.origin !== location.origin) continue;
        var key = u.pathname + u.search;
        if (!seen[key]) { seen[key] = 1; out.push(key); }
      }
      return out;
    })()`);
    const broken = [];
    for (const path of links) {
      const status = await page.evaluate(`fetch(${JSON.stringify(path)}, { redirect: 'manual', credentials: 'same-origin' }).then(function(r){ return r.status; }).catch(function(){ return 0; })`);
      if (status >= 400 || status === 0) broken.push(status + ' ' + path);
    }
    ok(broken.length === 0, 'all homepage links resolve', broken.slice(0, 6).join(' | '));
    ok(links.length >= 10, 'homepage has real navigation links', String(links.length));

    // Responsive + themes. The site-wide header nav is measured on a neutral
    // page first so only homepage-specific defects fail the check.
    for (const [width, mobile] of [[831, false], [390, true], [320, true]]) {
      await page.viewport(width, 900, mobile);
      let baselineSmall = new Set();
      if (mobile) {
        await page.navigate('/ar/courses');
        const baseline = await page.layout();
        baselineSmall = new Set(baseline.small.map((item) => item.el));
      }
      await page.navigate('/ar');
      await page.theme('dark');
      const report = await page.layout();
      const extraSmall = report.small.filter((item) => !baselineSmall.has(item.el));
      ok(report.escapeCount === 0, width + 'px no escaping boxes', JSON.stringify(report.escapees));
      ok(extraSmall.length === 0, width + 'px tap targets ok (site nav baseline excluded)', JSON.stringify(extraSmall));
      ok(report.lowContrastCount === 0, width + 'px dark contrast ok', JSON.stringify(report.lowContrast));
      await page.theme('light');
      const light = await page.layout();
      ok(light.lowContrastCount === 0, width + 'px light contrast ok', JSON.stringify(light.lowContrast));
    }

    ok(page.errors.length === 0, 'no console errors', page.errors.join(' | '));
    ok(page.badResponses.length === 0, 'no failed same-origin requests', page.badResponses.join(' | '));
  } finally {
    await page.close();
    execFileSync(PHP, [FIXTURE, 'cleanup'], { stdio: 'inherit' });
  }

  console.log(fail === 0 ? 'ALL PASS' : fail + ' FAILED');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('ERROR ' + error.message);
  process.exit(1);
});
