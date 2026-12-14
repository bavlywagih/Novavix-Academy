'use strict';

/**
 * Phase 23 — quizzes in a real browser (headless Chrome CDP).
 *
 * Run:
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase23-quizzes-fixture.php create
 *   node tests/phase23-quizzes-ui.js
 *   php tests/phase23-quizzes-fixture.php cleanup
 */

const fs = require('fs');
const path = require('path');
const { openPage, sleep } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase23-quizzes-fixture.json');

if (!fs.existsSync(STATE)) {
  console.error('fixture json is missing; run tests/phase23-quizzes-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const courseId = FX.course_id;
let fail = 0;
let pass = 0;

const ok = (condition, label, extra = '') => {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (condition) pass++;
  else fail++;
};

async function layoutCheck(page, pathname, width, mobile, label) {
  if (mobile) {
    await page.viewport(width, 900, true);
    await page.navigate('/ar/student');
    const baseline = await page.layout();
    const baseSmall = new Set(baseline.small.map((item) => item.el));
    await page.theme('dark');
    await page.navigate(pathname);
    let report = await page.layout();
    const extraSmall = report.small.filter((item) => !baseSmall.has(item.el));
    ok(report.escapeCount === 0 && extraSmall.length === 0, label + ' landscape', JSON.stringify([report.escapees, extraSmall]));
    ok(report.lowContrastCount === 0, label + ' dark contrast', JSON.stringify(report.lowContrast));
    await page.theme('light');
    report = await page.layout();
    ok(report.lowContrastCount === 0, label + ' light contrast', JSON.stringify(report.lowContrast));
  } else {
    await page.viewport(width, 900, false);
    await page.navigate(pathname);
    await page.theme('dark');
    let report = await page.layout();
    ok(report.escapeCount === 0, label + ' landscape', JSON.stringify(report.escapees));
    ok(report.lowContrastCount === 0, label + ' dark contrast', JSON.stringify(report.lowContrast));
    await page.theme('light');
    report = await page.layout();
    ok(report.lowContrastCount === 0, label + ' light contrast', JSON.stringify(report.lowContrast));
  }
}

async function submitAndWait(page, expression) {
  const load = page.waitLoad();
  await page.evaluate(expression);
  await load;
  await sleep(300);
}

(async () => {
  const instructor = await openPage({ base: BASE, width: 1440, height: 900 });
  const student = await openPage({ base: BASE, width: 1440, height: 900 });
  const admin = await openPage({ base: BASE, width: 1440, height: 900 });

  let quizId = 0;
  let attemptId = 0;

  try {
    /* ---------------------------------------------------------- instructor */

    await instructor.login(FX.emails.instructor, FX.password);
    await instructor.navigate('/ar/instructor/quizzes');
    ok(await instructor.evaluate("document.documentElement.getAttribute('dir') === 'rtl'"), 'instructor page is RTL');
    ok((await instructor.bodyText()).includes('الاختبارات') || (await instructor.bodyText()).includes('اختبارات'), 'instructor quizzes page rendered');

    const hasCreate = await instructor.evaluate(`(function(){
      var form = document.querySelector('.quiz-settings-form');
      if (!form) return false;
      var course = form.querySelector('[name=course_id]');
      return !!(course && course.querySelector('option[value="${courseId}"]'));
    })()`);
    ok(hasCreate, 'create form lists the owned course');

    await submitAndWait(instructor, `(function(){
      var form = document.querySelector('.quiz-settings-form');
      form.querySelector('[name=course_id]').value = ${JSON.stringify(String(courseId))};
      form.querySelector('[name=title_ar]').value = 'اختبار المتصفح';
      form.querySelector('[name=description]').value = 'وصف اختبار المتصفح';
      form.querySelector('[name=duration_minutes]').value = '5';
      form.querySelector('[name=max_attempts]').value = '2';
      form.querySelector('[name=pass_percent]').value = '50';
      form.querySelector('[name=show_answers]').checked = true;
      form.querySelector('[name=is_published]').checked = false;
      form.requestSubmit();
    })()`);

    const managePath = await instructor.path();
    const manageMatch = /\/instructor\/quizzes\/(\d+)$/.exec(managePath);
    ok(!!manageMatch, 'quiz create redirected to manage page', managePath);
    quizId = manageMatch ? parseInt(manageMatch[1], 10) : 0;
    ok((await instructor.bodyText()).includes('اختبار المتصفح'), 'manage page shows the new quiz title');

    const jsState = await instructor.evaluate(`(function(){
      var form = document.getElementById('quiz-add-question');
      if (!form) return null;
      var type = form.querySelector('[data-quiz-type]');
      var tf = form.querySelector('[data-quiz-tf]');
      var choices = form.querySelector('[data-quiz-choices]');
      var rowsBefore = form.querySelectorAll('[data-quiz-option]').length;
      type.value = 'multiple';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      var multipleVisible = !choices.hidden && tf.hidden;
      var add = form.querySelector('[data-add-option]');
      add.click();
      var rowsAfter = form.querySelectorAll('[data-quiz-option]').length;
      type.value = 'single';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      var boxes = form.querySelectorAll('[data-quiz-correct]');
      boxes[0].click();
      boxes[1].click();
      var singleEnforced = boxes[0].checked === false && boxes[1].checked === true;
      type.value = 'true_false';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      var tfVisible = !tf.hidden && choices.hidden;
      type.value = 'single';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      return { multipleVisible: multipleVisible, rowsBefore: rowsBefore, rowsAfter: rowsAfter, singleEnforced: singleEnforced, tfVisible: tfVisible };
    })()`);
    ok(!!jsState, 'add-question form present');
    ok(jsState && jsState.multipleVisible && jsState.tfVisible, 'question type toggles show right controls', JSON.stringify(jsState));
    ok(jsState && jsState.rowsAfter === jsState.rowsBefore + 1, 'add option button appends a row', JSON.stringify(jsState));
    ok(jsState && jsState.singleEnforced, 'single-choice enforces one correct answer', JSON.stringify(jsState));

    await submitAndWait(instructor, `(function(){
      var form = document.getElementById('quiz-add-question');
      var type = form.querySelector('[data-quiz-type]');
      type.value = 'single';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      form.querySelector('[name=prompt]').value = 'ما عاصمة مصر؟';
      form.querySelector('[name=points]').value = '5';
      var opts = form.querySelectorAll('[name^="options["]');
      opts[0].value = 'الإسكندرية';
      opts[1].value = 'القاهرة';
      opts[2].value = 'أسوان';
      var boxes = form.querySelectorAll('[data-quiz-correct]');
      boxes[0].checked = false;
      boxes[1].checked = true;
      form.requestSubmit();
    })()`);
    let manageText = await instructor.bodyText();
    ok(manageText.includes('ما عاصمة مصر؟') && manageText.includes('القاهرة'), 'single question saved and listed');

    await submitAndWait(instructor, `(function(){
      var form = document.getElementById('quiz-add-question');
      var type = form.querySelector('[data-quiz-type]');
      type.value = 'true_false';
      type.dispatchEvent(new Event('change', { bubbles: true }));
      form.querySelector('[name=prompt]').value = 'القاهرة عاصمة مصر';
      form.querySelector('[name=points]').value = '5';
      form.querySelector('[name=correct_tf]').value = '1';
      form.requestSubmit();
    })()`);
    manageText = await instructor.bodyText();
    ok(manageText.includes('القاهرة عاصمة مصر') && manageText.includes('صح أو خطأ'), 'true/false question saved and listed');
    const stats = await instructor.evaluate(`(function(){
      return Array.prototype.map.call(document.querySelectorAll('.quiz-stat strong'), function(el){ return el.textContent.trim(); });
    })()`);
    ok(stats[0] === '2' && stats[1] === '10', 'question count and max score updated', JSON.stringify(stats));

    await submitAndWait(instructor, `(function(){
      var forms = document.querySelectorAll('.quiz-danger-row form');
      for (var i = 0; i < forms.length; i++) {
        if (/\\/status$/.test(forms[i].getAttribute('action') || '')) { forms[i].submit(); return; }
      }
    })()`);
    manageText = await instructor.bodyText();
    ok(manageText.includes('إلغاء النشر') || manageText.includes('منشور'), 'quiz published from manage page');

    await layoutCheck(instructor, '/ar/instructor/quizzes/' + quizId, 1440, false, 'instructor manage 1440');
    await layoutCheck(instructor, '/ar/instructor/quizzes/' + quizId, 390, true, 'instructor manage 390');

    /* ------------------------------------------------------------- student */

    await student.login(FX.emails.student, FX.password);
    await student.navigate('/ar/student/quizzes');
    let studentText = await student.bodyText();
    ok(studentText.includes('اختبار المتصفح'), 'student quiz list shows published quiz');
    ok(await student.evaluate("document.querySelector('form[action$=\"/start\"]') !== null"), 'start form present on list');

    await layoutCheck(student, '/ar/student/quizzes', 1440, false, 'student list 1440');
    await layoutCheck(student, '/ar/student/quizzes', 390, true, 'student list 390');

    await student.navigate('/ar/student/quizzes');
    await submitAndWait(student, `(function(){
      var form = document.querySelector('form[action$="/start"]');
      form.submit();
    })()`);
    const attemptPath = await student.path();
    const attemptMatch = new RegExp('/student/quizzes/' + quizId + '/attempts/(\\d+)$').exec(attemptPath);
    ok(!!attemptMatch, 'start attempt redirected to attempt page', attemptPath);
    attemptId = attemptMatch ? parseInt(attemptMatch[1], 10) : 0;

    const timerBefore = await student.evaluate(`(function(){
      var value = document.querySelector('[data-quiz-timer-value]');
      var timer = document.querySelector('[data-quiz-timer]');
      return {
        visible: !!timer && !timer.hidden && getComputedStyle(timer).display !== 'none',
        value: value ? value.textContent.trim() : '',
        deadline: timer ? timer.getAttribute('data-deadline-ts') : ''
      };
    })()`);
    ok(timerBefore.visible && /^\d{2}:\d{2}$/.test(timerBefore.value) && timerBefore.deadline !== '', 'countdown timer rendered with deadline', JSON.stringify(timerBefore));
    await sleep(1250);
    const timerAfter = await student.evaluate("document.querySelector('[data-quiz-timer-value]').textContent.trim()");
    ok(timerAfter !== timerBefore.value && /^\d{2}:\d{2}$/.test(timerAfter), 'countdown timer ticks down', timerBefore.value + ' -> ' + timerAfter);

    const leak = await student.evaluate(`(function(){
      var html = document.documentElement.outerHTML;
      return {
        flag: html.indexOf('is_correct') !== -1,
        correctHint: /data-correct|correct_answer/.test(html),
        prompt: document.body.innerText.includes('ما عاصمة مصر؟')
      };
    })()`);
    ok(!leak.flag && !leak.correctHint, 'attempt markup leaks no correct-answer flags', JSON.stringify(leak));
    ok(leak.prompt, 'attempt shows the first question prompt');

    const answered = await student.evaluate(`(function(){
      function pick(text) {
        var labels = document.querySelectorAll('.quiz-attempt-option');
        for (var i = 0; i < labels.length; i++) {
          if (labels[i].textContent.indexOf(text) !== -1) {
            var input = labels[i].querySelector('input');
            input.checked = true;
            input.dispatchEvent(new Event('change', { bubbles: true }));
            return true;
          }
        }
        return false;
      }
      return pick('القاهرة') && pick('صح');
    })()`);
    ok(answered, 'student selected the right answers');

    await layoutCheck(student, '/ar/student/quizzes/' + quizId + '/attempts/' + attemptId, 390, true, 'attempt 390');
    await student.navigate('/ar/student/quizzes/' + quizId + '/attempts/' + attemptId);

    await student.evaluate(`(function(){
      var labels = document.querySelectorAll('.quiz-attempt-option');
      for (var i = 0; i < labels.length; i++) {
        if (labels[i].textContent.indexOf('القاهرة') !== -1) {
          var input = labels[i].querySelector('input');
          input.checked = true;
          input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (labels[i].textContent.trim() === 'صح') {
          var tf = labels[i].querySelector('input');
          tf.checked = true;
          tf.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }
    })()`);
    await submitAndWait(student, "document.getElementById('quiz-attempt-form').submit();");
    const resultPath = await student.path();
    ok(new RegExp('/student/quizzes/' + quizId + '/attempts/' + attemptId + '/result$').test(resultPath), 'submit redirected to result', resultPath);
    studentText = await student.bodyText();
    ok(studentText.includes('ناجح') && studentText.includes('10 / 10') && studentText.includes('100%'), 'result shows passed 10/10 100%');
    ok(studentText.includes('ما عاصمة مصر؟') && studentText.includes('القاهرة'), 'result review lists prompt and answers');

    await layoutCheck(student, '/ar/student/quizzes/' + quizId + '/attempts/' + attemptId + '/result', 1440, false, 'result 1440');
    await layoutCheck(student, '/ar/student/quizzes/' + quizId + '/attempts/' + attemptId + '/result', 390, true, 'result 390');

    await student.navigate('/ar/student/quizzes/' + quizId);
    studentText = await student.bodyText();
    ok(studentText.includes('100%') && studentText.includes('عرض النتيجة'), 'quiz detail shows attempt history and result link');

    /* ----------------------------------------------------------- instructor results */

    await instructor.navigate('/ar/instructor/quizzes/' + quizId + '/results');
    let resultsText = await instructor.bodyText();
    ok(resultsText.includes('طالب') && resultsText.includes('100%'), 'instructor results lists the student attempt');
    await layoutCheck(instructor, '/ar/instructor/quizzes/' + quizId + '/results', 390, true, 'instructor results 390');

    /* ---------------------------------------------------------------- admin */

    await admin.login(FX.emails.admin, FX.password);
    await admin.navigate('/ar/admin/quizzes');
    let adminText = await admin.bodyText();
    ok(adminText.includes('اختبار المتصفح'), 'admin quiz list shows the quiz');
    await admin.navigate('/ar/admin/quizzes/' + quizId + '/results');
    adminText = await admin.bodyText();
    ok(adminText.includes('100%') && adminText.includes('طالب'), 'admin results page shows the attempt');
    await layoutCheck(admin, '/ar/admin/quizzes', 1440, false, 'admin quizzes 1440');
    await layoutCheck(admin, '/ar/admin/quizzes', 390, true, 'admin quizzes 390');

    ok(instructor.errors.length === 0, 'instructor no console errors', instructor.errors.join(' | '));
    ok(student.errors.length === 0, 'student no console errors', student.errors.join(' | '));
    ok(admin.errors.length === 0, 'admin no console errors', admin.errors.join(' | '));
    ok(instructor.badResponses.length === 0, 'instructor no failed requests', instructor.badResponses.join(' | '));
    ok(student.badResponses.length === 0, 'student no failed requests', student.badResponses.join(' | '));
    ok(admin.badResponses.length === 0, 'admin no failed requests', admin.badResponses.join(' | '));
  } finally {
    await instructor.close();
    await student.close();
    await admin.close();
  }

  console.log('Phase 23 quizzes UI: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('ERROR ' + error.message);
  process.exit(1);
});
