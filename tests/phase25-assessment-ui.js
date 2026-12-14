'use strict';

/**
 * Phase 25.8 — real browser checks for the admin assessment-policy form
 * (course switch loads saved/default policy, save persists, JS runs without
 * errors) and the student eligibility breakdown at phone width (no overflow).
 *
 * Run:
 *   C:\xampp\php\php.exe tests/phase25-assessment-ui-fixture.php create
 *   node tests/phase25-assessment-ui.js
 *   C:\xampp\php\php.exe tests/phase25-assessment-ui-fixture.php cleanup
 */

const fs = require('fs');
const path = require('path');
const { openPage } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase25-assessment-ui-fixture.json');
const results = [];

function expect(condition, message) {
  if (!condition) throw new Error(message);
}

async function check(name, fn) {
  try {
    const detail = await fn();
    results.push({ name, ok: true, detail: detail || '' });
    console.log('PASS  ' + name + (detail ? '  [' + detail + ']' : ''));
  } catch (error) {
    results.push({ name, ok: false, detail: error.message });
    console.log('FAIL  ' + name + '  [' + error.message + ']');
  }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

(async () => {
  if (!fs.existsSync(STATE)) {
    console.error('fixture missing; run tests/phase25-assessment-ui-fixture.php create');
    process.exit(1);
  }
  const fx = JSON.parse(fs.readFileSync(STATE, 'utf8'));
  const courseId = String(fx.course_ids[0]);
  const page = await openPage({ base: BASE, width: 1440, height: 900 });

  try {
    await page.login(fx.emails.admin, fx.password);
    await page.navigate('/ar/admin/certificates');
    await page.waitFor('!!document.querySelector("[data-assessment-policy] [data-assessment-course]")');

    await check('admin policy form loads default policy when choosing a course', async () => {
      await page.evaluate(`(function(){
        var form = document.querySelector('[data-assessment-policy-form]');
        var select = form.querySelector('[data-assessment-course]');
        select.value = ${JSON.stringify(courseId)};
        select.dispatchEvent(new Event('change', { bubbles: true }));
      })()`);
      const defaultLabel = await page.evaluate(`document.querySelector('[data-assessment-policy]').getAttribute('data-label-default')`);
      await page.waitFor(`document.querySelector('[data-assessment-source]').textContent.indexOf(${JSON.stringify(defaultLabel)}) !== -1`);
      await page.waitFor(`document.querySelector('[name="lessons_weight"]').value === '40'`);
      const source = await page.evaluate(`document.querySelector('[data-assessment-source]').textContent.trim()`);
      expect(source.indexOf(defaultLabel) !== -1, 'source label did not show default: ' + source);
      return 'defaults 40/30/30 loaded, label=' + source;
    });

    await check('admin policy form saves per-course weights and thresholds through the real UI', async () => {
      await page.evaluate(`(function(){
        var form = document.querySelector('[data-assessment-policy-form]');
        function set(name, value) {
          var el = form.querySelector('[name="' + name + '"]');
          el.value = value;
          el.dispatchEvent(new Event('input', { bubbles: true }));
          el.dispatchEvent(new Event('change', { bubbles: true }));
        }
        set('lessons_weight', '50');
        set('assignments_weight', '30');
        set('quizzes_weight', '20');
        set('assignment_average_policy', 'zero_ungraded');
        set('resubmission_scoring', 'latest');
        set('min_progress', '50');
        set('min_assignment_avg', '60');
        set('min_quiz_avg', '60');
        set('min_final_grade', '0');
        var requireAssignments = form.querySelector('input[type="checkbox"][name="require_assignments"]');
        requireAssignments.checked = true;
        var requireQuizzes = form.querySelector('input[type="checkbox"][name="require_quizzes"]');
        requireQuizzes.checked = false;
        form.requestSubmit();
      })()`);
      await sleep(900);
      await page.navigate('/ar/admin/certificates');
      await page.waitFor('!!document.querySelector("[data-assessment-policy] [data-assessment-course]")');
      await page.evaluate(`(function(){
        var form = document.querySelector('[data-assessment-policy-form]');
        var select = form.querySelector('[data-assessment-course]');
        select.value = ${JSON.stringify(courseId)};
        select.dispatchEvent(new Event('change', { bubbles: true }));
      })()`);
      await page.waitFor(`document.querySelector('[name="lessons_weight"]').value === '50'`);
      const state = await page.evaluate(`(function(){
        var form = document.querySelector('[data-assessment-policy-form]');
        return {
          l: form.querySelector('[name="lessons_weight"]').value,
          a: form.querySelector('[name="assignments_weight"]').value,
          q: form.querySelector('[name="quizzes_weight"]').value,
          avg: form.querySelector('[name="assignment_average_policy"]').value,
          scoring: form.querySelector('[name="resubmission_scoring"]').value,
          minP: form.querySelector('[name="min_progress"]').value,
          source: document.querySelector('[data-assessment-source]').textContent.trim()
        };
      })()`);
      expect(state.l === '50' && state.a === '30' && state.q === '20', 'weights not persisted: ' + JSON.stringify(state));
      expect(state.avg === 'zero_ungraded' && state.scoring === 'latest' && state.minP === '50', 'policy fields not persisted: ' + JSON.stringify(state));
      const storedLabel = await page.evaluate(`document.querySelector('[data-assessment-policy]').getAttribute('data-label-stored')`);
      expect(state.source.indexOf(storedLabel) !== -1, 'source label did not show stored: ' + state.source);
      return 'saved 50/30/20 zero_ungraded latest min_progress=50; label=' + state.source;
    });

    await check('admin policy card fits phone width without horizontal overflow', async () => {
      await page.viewport(390, 844, true);
      await page.navigate('/ar/admin/certificates');
      await page.waitFor('!!document.querySelector("[data-assessment-policy]")');
      const probe = await page.evaluate(`(function(){
        var card = document.querySelector('[data-assessment-policy]');
        var rect = card.getBoundingClientRect();
        var W = document.documentElement.clientWidth;
        var inputs = Array.prototype.slice.call(card.querySelectorAll('input:not([type="hidden"]),select'));
        var overflow = inputs.filter(function(el){
          var r = el.getBoundingClientRect();
          return r.right > W + 1 || r.left < -1;
        }).length;
        return {left: rect.left, right: rect.right, W: W, overflow: overflow};
      })()`);
      expect(probe.left >= -1 && probe.right <= probe.W + 1, 'policy card escapes viewport: ' + JSON.stringify(probe));
      expect(probe.overflow === 0, 'policy inputs overflow on phone: ' + JSON.stringify(probe));
      await page.viewport(1440, 900, false);
      return 'card ' + Math.round(probe.left) + '..' + Math.round(probe.right) + ' of ' + probe.W;
    });

    await page.login(fx.emails.student, fx.password);
    await page.viewport(390, 844, true);
    await page.navigate('/ar/student/certificates');

    await check('student assessment breakdown renders at 390px without overflow', async () => {
      await page.waitFor('!!document.querySelector(".student-assessment-card")');
      const probe = await page.evaluate(`(function(){
        var section = document.querySelector('.student-assessment-section');
        var card = document.querySelector('.student-assessment-card');
        var W = document.documentElement.clientWidth;
        var r = card.getBoundingClientRect();
        var s = section.getBoundingClientRect();
        var text = card.textContent.replace(/\\s+/g, ' ').trim();
        return {
          W: W,
          cardOk: r.left >= -1 && r.right <= W + 1,
          sectionOk: s.left >= -1 && s.right <= W + 1,
          hasWatch: text.indexOf('نسبة مشاهدة ومتابعة الدروس') !== -1,
          hasFinal: text.indexOf('الدرجة النهائية') !== -1,
          hasRemaining: text.indexOf('المتبقي') !== -1,
          hasWeights: text.indexOf('أوزان التقييم') !== -1,
          hasMetrics: !!card.querySelector('.student-assessment-metrics'),
          hasChecks: !!card.querySelector('.student-assessment-checks li')
        };
      })()`);
      expect(probe.cardOk && probe.sectionOk, 'assessment card overflows phone: ' + JSON.stringify(probe));
      expect(probe.hasWatch && probe.hasFinal && probe.hasRemaining && probe.hasWeights, 'breakdown labels missing: ' + JSON.stringify(probe));
      expect(probe.hasMetrics && probe.hasChecks, 'metrics/checks missing');
      await page.viewport(1440, 900, false);
      return '390px card fits; metrics/checks/labels present';
    });
  } finally {
    await page.close();
  }

  const failed = results.filter((r) => !r.ok).length;
  console.log('\n' + (results.length - failed) + '/' + results.length + ' checks passed');
  process.exit(failed === 0 ? 0 : 1);
})().catch((error) => {
  console.error(error);
  process.exit(1);
});
