'use strict';

/**
 * Phase 24 — browser checks for the new pages (RTL, layout, contrast and
 * real interactions) using headless Chrome CDP, no extra libraries.
 *
 * Run:
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase24-ui-fixture.php create
 *   node tests/phase24-ui.js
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
let fail = 0;
let pass = 0;

const ok = (condition, label, extra = '') => {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (condition) pass++;
  else fail++;
};

async function checkLayout(page, pathname, width, height, mobile, label) {
  const problems = [];
  await page.viewport(width, height, mobile);
  await page.navigate(pathname);
  for (const theme of ['light', 'dark']) {
    await page.theme(theme);
    const report = await page.layout();
    if (report.theme !== theme) problems.push('theme ' + theme + ' not applied');
    if (report.escapeCount !== 0) problems.push(theme + ' escapes=' + JSON.stringify(report.escapees));
    if (report.lowContrastCount !== 0) problems.push(theme + ' contrast=' + JSON.stringify(report.lowContrast));
  }
  ok(problems.length === 0, label + ' @' + width + ' light/dark', problems.join('; '));
}

async function submitAndWait(page, expression) {
  const load = page.waitLoad();
  await page.evaluate(expression);
  await load;
  await sleep(300);
}

(async () => {
  const instructor = await openPage({ base: BASE, width: 1440, height: 900 });
  const admin = await openPage({ base: BASE, width: 1440, height: 900 });
  const student = await openPage({ base: BASE, width: 1440, height: 900 });
  let createdId = 0;

  try {
    /* ---------------------------------------------------------- instructor */

    await instructor.login(FX.emails.instructor, FX.password);
    await instructor.navigate('/ar/instructor/assignments');
    ok(await instructor.evaluate("document.documentElement.getAttribute('dir') === 'rtl'"), 'instructor assignments is RTL');

    const formState = await instructor.evaluate(`(function(){
      var form = document.getElementById('admin-assignment-form');
      if (!form) return null;
      return {
        types: form.querySelectorAll('input[name="allowed_types[]"]').length,
        hasSize: !!form.querySelector('[name=max_file_mb]'),
        resubmit: !!form.querySelector('input[type=checkbox][name=allow_resubmission]'),
        resubmitHidden: !!form.querySelector('input[type=hidden][name=allow_resubmission]'),
        hasCourse: !!form.querySelector('option[value="${FX.course_id}"]')
      };
    })()`);
    ok(!!formState && formState.types === 10 && formState.hasSize && formState.resubmit && formState.resubmitHidden && formState.hasCourse,
      'policy controls on instructor create form', JSON.stringify(formState));

    await submitAndWait(instructor, `(function(){
      var form = document.getElementById('admin-assignment-form');
      form.querySelector('[name=course_id]').value = '${FX.course_id}';
      form.querySelector('[name=title_ar]').value = 'واجب إنشاء المتصفح';
      form.querySelector('[name=max_score]').value = '30';
      form.querySelector('[name=max_file_mb]').value = '3';
      form.querySelectorAll('input[name="allowed_types[]"]').forEach(function(box){
        box.checked = (box.value === 'pdf' || box.value === 'zip');
      });
      var resub = form.querySelector('input[type=checkbox][name=allow_resubmission]');
      resub.checked = false;
      form.requestSubmit();
    })()`);
    const listText = await instructor.bodyText();
    ok(listText.includes('واجب إنشاء المتصفح'), 'created assignment listed');
    const createdHref = await instructor.evaluate(`(function(){
      var links = document.querySelectorAll('.admin-assignment-table a');
      for (var i = 0; i < links.length; i++) {
        if ((links[i].textContent || '').indexOf('واجب إنشاء المتصفح') !== -1) return links[i].getAttribute('href');
      }
      return '';
    })()`);
    const idMatch = /\/instructor\/assignments\/(\d+)$/.exec(createdHref || '');
    createdId = idMatch ? parseInt(idMatch[1], 10) : 0;
    ok(createdId > 0, 'created assignment link has id', createdHref);

    await instructor.navigate('/ar/instructor/assignments/' + createdId);
    const detailText = await instructor.bodyText();
    ok(detailText.includes('PDF') && detailText.includes('ZIP'), 'detail shows selected allowed types');
    ok(detailText.includes('3 ميجابايت'), 'detail shows per-assignment size');
    ok(detailText.includes('محاولة واحدة فقط'), 'detail shows single-attempt policy');

    await checkLayout(instructor, '/ar/instructor/assignments', 1440, 900, false, 'instructor assignments desktop');
    await checkLayout(instructor, '/ar/instructor/assignments', 390, 844, true, 'instructor assignments phone');
    await checkLayout(instructor, '/ar/instructor', 390, 844, true, 'instructor dashboard phone');

    /* --------------------------------------------------------------- admin */

    await admin.login(FX.emails.admin, FX.password);
    await admin.navigate('/ar/admin/activity-log?action=assignment.update');
    const auditText = await admin.bodyText();
    ok(auditText.includes('#' + createdId), 'audit log lists created assignment target', '#' + createdId);
    ok(auditText.includes('تحديث واجب') || auditText.includes('واجب'), 'audit log shows localized action label');
    const filters = await admin.evaluate(`(function(){
      return {
        form: !!document.querySelector('.audit-filters'),
        action: !!document.querySelector('#audit-action'),
        actor: !!document.querySelector('#audit-actor'),
        from: !!document.querySelector('#audit-from'),
        to: !!document.querySelector('#audit-to')
      };
    })()`);
    ok(filters.form && filters.action && filters.actor && filters.from && filters.to, 'audit filter controls present', JSON.stringify(filters));
    await checkLayout(admin, '/ar/admin/activity-log', 1440, 900, false, 'audit log desktop');
    await checkLayout(admin, '/ar/admin/activity-log', 430, 932, true, 'audit log phone 430');
    await checkLayout(admin, '/ar/admin/activity-log', 768, 1024, false, 'audit log tablet');
    await checkLayout(admin, '/ar/admin/assignments', 390, 844, true, 'admin assignments phone');

    /* ------------------------------------------------------------- student */

    await student.login(FX.emails.student, FX.password);
    await student.navigate('/ar/student/assignments');
    const assignText = await student.bodyText();
    ok(assignText.includes('واجب المتصفح ' + FX.suffix), 'student sees published assignment');
    ok(assignText.includes('الأنواع المسموحة'), 'student sees dynamic allowed types hint');
    ok(assignText.includes('2 ميجابايت'), 'student sees per-assignment max size');
    ok(assignText.includes('محاولة واحدة فقط'), 'student sees single-attempt badge');
    ok(await student.evaluate("(document.querySelector('#assignment-" + FX.assignment_id + " input[type=file]') || {}).accept === '.pdf,.jpg'"), 'file input accept matches policy');

    await student.navigate('/ar/student/notifications?type=assignment&status=unread');
    const notifText = await student.bodyText();
    ok(notifText.includes('إشعار المتصفح ' + FX.suffix), 'filtered notification visible');
    const filterState = await student.evaluate(`(function(){
      var type = document.querySelector('#notification-type');
      var activeChip = document.querySelector('.notification-chip.is-active');
      return {
        type: type ? type.value : '',
        chip: activeChip ? activeChip.textContent.trim() : '',
        unreadRows: document.querySelectorAll('.notification-item.is-unread').length,
        readAll: !!document.querySelector('form[action$="/notifications/read-all"]')
      };
    })()`);
    ok(filterState.type === 'assignment' && filterState.chip === 'غير مقروء' && filterState.unreadRows > 0 && filterState.readAll,
      'notification filters apply type and status, mark-all visible', JSON.stringify(filterState));

    await submitAndWait(student, `(function(){
      var form = document.querySelector('form[action$="/notifications/read-all"]');
      if (form) form.requestSubmit();
    })()`);
    const afterRead = await student.evaluate(`(function(){
      return {
        path: location.pathname,
        unread: document.querySelectorAll('.notification-item.is-unread').length,
        notice: (document.querySelector('.alert-nv') || {}).textContent || ''
      };
    })()`);
    ok(afterRead.path === '/ar/student/notifications' && afterRead.unread === 0 && afterRead.notice.trim() !== '',
      'mark-all-read redirects, clears unread rows and shows notice', JSON.stringify(afterRead));

    await student.navigate('/ar/student/activity?type=lessons');
    const activityText = await student.bodyText();
    ok(activityText.includes('درس المتصفح ' + FX.suffix), 'timeline shows completed lesson event');
    ok(activityText.includes('أكمل الدرس') && activityText.includes('سجل النشاط التعليمي'), 'timeline labels and title rendered');
    ok(await student.evaluate(`(function(){
      var active = document.querySelector('.timeline-filter.is-active');
      return !!active && active.getAttribute('href').indexOf('/ar/student/activity?type=lessons') !== -1
        && active.textContent.indexOf('الدروس') !== -1;
    })()`), 'timeline filter marks lessons active');

    await student.navigate('/ar/student/goals');
    const goalsText = await student.bodyText();
    ok(goalsText.includes('خطة التعلم الأسبوعية') && goalsText.includes('هدفك الأسبوعي'), 'goals page rendered');

    await student.navigate('/ar/search?q=' + encodeURIComponent(FX.token) + '&type=questions');
    const searchText = await student.bodyText();
    ok(searchText.includes('سؤال المتصفح ' + FX.token), 'enrolled search shows question');
    ok(searchText.includes('1 إجابة'), 'question answer count renders');

    await checkLayout(student, '/ar/student/assignments', 360, 800, true, 'student assignments phone 360');
    await checkLayout(student, '/ar/student/assignments', 390, 844, true, 'student assignments phone 390');
    await checkLayout(student, '/ar/student/notifications', 430, 932, true, 'notifications phone 430');
    await checkLayout(student, '/ar/student/activity', 390, 844, true, 'activity phone');
    await checkLayout(student, '/ar/student/goals', 390, 844, true, 'goals phone');
    await checkLayout(student, '/ar/search?q=' + encodeURIComponent(FX.token) + '&type=questions', 390, 844, true, 'search phone');

    ok(instructor.errors.length === 0, 'instructor no console errors', instructor.errors.join(' | '));
    ok(admin.errors.length === 0, 'admin no console errors', admin.errors.join(' | '));
    ok(student.errors.length === 0, 'student no console errors', student.errors.join(' | '));
    ok(instructor.badResponses.length === 0, 'instructor no failed requests', instructor.badResponses.join(' | '));
    ok(admin.badResponses.length === 0, 'admin no failed requests', admin.badResponses.join(' | '));
    ok(student.badResponses.length === 0, 'student no failed requests', student.badResponses.join(' | '));
  } catch (error) {
    ok(false, 'unexpected browser error', String(error && error.stack ? error.stack : error));
  } finally {
    await instructor.close();
    await admin.close();
    await student.close();
  }

  console.log('-'.repeat(72));
  console.log('Phase 24 UI: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})();
