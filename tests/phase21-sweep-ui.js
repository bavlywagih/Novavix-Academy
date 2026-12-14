'use strict';

/**
 * Phase 21 SP4 — site-wide responsive/visual sweep (real Chrome over CDP).
 *
 * Requirements:
 *   NV_CONFIG_FILE=<project>/config/config.test.php php tests/phase21-sweep-fixture.php create
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   chrome --headless=new --remote-debugging-port=9333
 *
 * Run: node tests/phase21-sweep-ui.js            (full sweep)
 *      node tests/phase21-sweep-ui.js courses    (only pages matching a filter)
 *      SET=320 node tests/phase21-sweep-ui.js    (only one width, for a fix loop)
 *      ALL=1 node tests/phase21-sweep-ui.js      (every width for every page)
 *
 * Every screen a role can reach is opened at phone and desktop width and probed
 * in both palettes. Findings land in storage/temp/phase21-sweep/findings.json.
 */

const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');
const { openPage, sleep } = require('./support/browser-session');

const BASE = 'http://127.0.0.1:8099';
const PHP = 'C:/xampp/php/php.exe';
const FIXTURE = path.join(__dirname, 'phase21-sweep-fixture.php');
const OUT = path.join(__dirname, '..', 'storage', 'temp', 'phase21-sweep');
const ALL_WIDTHS = [320, 375, 390, 768, 1024, 1200, 1440];
const WIDTHS = process.env.SET ? [Number(process.env.SET)]
  : process.env.ALL ? ALL_WIDTHS
    : [320, 1440];
const FILTER = process.argv[2] ? String(process.argv[2]) : '';
const EXTENDED = !process.env.SET && !process.env.ALL && !FILTER;

const STATE = path.join(__dirname, 'storage', 'phase21-sweep-fixture.json');

function readFixture() {
  if (!fs.existsSync(STATE)) {
    execFileSync(PHP, [FIXTURE, 'create'], { encoding: 'utf8' });
  }
  return JSON.parse(fs.readFileSync(STATE, 'utf8'));
}

/** Pages per role. Paths are real app routes, resolved with fixture ids. */
function pageMap(fx) {
  const teach = fx.course.teach.slug;
  const buy = fx.course.buy.slug;

  const guest = [
    ['home', '/ar'],
    ['courses', '/ar/courses'],
    ['course-free', '/ar/courses/' + teach],
    ['course-paid', '/ar/courses/' + buy],
    ['paths', '/ar/paths'],
    ['path-detail', '/ar/paths/' + fx.path.slug],
    ['instructor-page', '/ar/instructors/' + fx.ids.instructor],
    ['search', '/ar/search?q=' + encodeURIComponent('دورة')],
    ['login', '/ar/login'],
    ['register', '/ar/register'],
    ['forgot', '/ar/forgot-password'],
    ['verify', '/ar/verify/' + fx.certificate.code],
    ['verify-print', '/ar/verify/' + fx.certificate_revoked.code + '/print'],
    ['not-found', '/ar/definitely-not-a-page'],
  ];

  const student = [
    ['student-dashboard', '/ar/student'],
    ['student-courses', '/ar/student/courses'],
    ['student-certificates', '/ar/student/certificates'],
    // Swept by token, the way the app now links it.
    ['student-certificate', '/ar/student/certificates/' + fx.certificate.code],
    ['student-profile', '/ar/student/profile'],
    ['student-checkout', '/ar/student/checkout/' + buy],
    ['student-orders', '/ar/student/orders'],
    ['student-workspace', '/ar/student/workspace'],
    ['student-notifications', '/ar/student/notifications'],
    ['student-achievements', '/ar/student/achievements'],
    ['student-goals', '/ar/student/goals'],
    ['student-assignments', '/ar/student/assignments'],
    ['player', '/ar/courses/' + teach + '/lesson/' + fx.lessons.text],
    ['player-blocks', '/ar/courses/' + teach + '/lesson/' + fx.lessons.blocks],
    ['code-lab', '/ar/code-lab'],
  ];

  const instructor = [
    ['instructor-dashboard', '/ar/instructor'],
    ['instructor-profile', '/ar/instructor/profile'],
    ['instructor-student', '/ar/instructor/students/' + fx.ids.student],
    ['instructor-announcements', '/ar/instructor/courses/' + fx.course.teach.id + '/announcements'],
  ];

  const admin = [
    ['admin-dashboard', '/ar/admin'],
    ['admin-users', '/ar/admin/users'],
    ['admin-courses', '/ar/admin/courses'],
    ['admin-categories', '/ar/admin/course-categories'],
    ['admin-content', '/ar/admin/courses/' + fx.course.teach.id + '/content'],
    ['admin-assignments', '/ar/admin/assignments'],
    ['admin-assignment', '/ar/admin/assignments/' + fx.assignment_id],
    ['admin-certificates', '/ar/admin/certificates'],
    ['admin-orders', '/ar/admin/orders'],
    ['admin-commerce', '/ar/admin/commerce'],
    ['admin-coupons', '/ar/admin/coupons'],
    ['admin-purchase-requests', '/ar/admin/purchase-requests'],
    ['admin-payment-methods', '/ar/admin/payment-methods'],
    ['admin-learning-paths', '/ar/admin/learning-paths'],
    ['admin-analytics', '/ar/admin/analytics'],
    ['admin-reviews', '/ar/admin/reviews'],
    ['admin-instructor-ratings', '/ar/admin/instructor-ratings'],
    ['admin-questions', '/ar/admin/questions'],
  ];

  return { guest, student, instructor, admin };
}

const findings = [];
const seen = [];

function note(entry) {
  findings.push(entry);
}

async function probePage(page, role, name, pathname, width, expected) {
  await page.navigate(pathname);
  const here = await page.path();

  if (here.split('?')[0] !== expected.split('?')[0]) {
    note({ role, page: name, width, problem: 'redirected to ' + here, expected });
    return;
  }

  for (const theme of ['dark', 'light']) {
    await page.theme(theme);
    const report = await page.layout();

    if (report.escapeCount > 0) {
      note({ role, page: name, width, theme, problem: 'escapes viewport', count: report.escapeCount, samples: report.escapees });
    }
    if (report.lowContrastCount > 0) {
      note({ role, page: name, width, theme, problem: 'low contrast text', count: report.lowContrastCount, samples: report.lowContrast });
    }
    if (report.softContrastCount > 0) {
      note({ role, page: name, width, theme, problem: 'soft contrast text', count: report.softContrastCount, samples: report.softContrast });
    }
    if (report.smallCount > 0) {
      note({ role, page: name, width, theme, problem: 'small touch target', count: report.smallCount, samples: report.small });
    }
    if (report.docScroll > report.width + 1) {
      note({ role, page: name, width, theme, problem: 'document scrolls sideways', count: 1, samples: [report.docScroll + '>' + report.width] });
    }

    seen.push(role + '/' + name + '@' + width + theme);
  }
}

async function main() {
  const fx = readFixture();
  if (!fx.emails) {
    throw new Error('sweep fixture is missing; run: php tests/phase21-sweep-fixture.php create');
  }

  fs.mkdirSync(OUT, { recursive: true });
  const page = await openPage({ base: BASE, shots: OUT });
  const pages = pageMap(fx);

  const roles = [
    ['guest', pages.guest, null],
    ['student', pages.student, fx.emails.student],
    ['instructor', pages.instructor, fx.emails.inst],
    ['admin', pages.admin, fx.emails.admin],
  ];

  try {
    for (const width of WIDTHS) {
      await page.viewport(width, width <= 480 ? 780 : 900, width <= 480);

      for (const [role, list, email] of roles) {
        if (email) {
          await page.login(email, fx.password);
        } else {
          await page.clearSession();
        }

        for (const [name, pathname] of list) {
          if (FILTER && name.indexOf(FILTER) === -1 && pathname.indexOf(FILTER) === -1) {
            continue;
          }
          await probePage(page, role, name, pathname, width, pathname);
        }
      }
    }

    // The remaining breakpoints only run for pages that already failed, so a
    // fix loop stays fast; EXTENDED sweeps every page at every width.
    const failing = Array.from(new Set(findings.filter((f) => f.problem === 'escapes viewport' || f.problem === 'document scrolls sideways').map((f) => f.page)));
    if (EXTENDED && failing.length > 0) {
      for (const width of [375, 390, 768, 1024, 1200]) {
        await page.viewport(width, width <= 480 ? 780 : 900, width <= 480);
        for (const [role, list, email] of roles) {
          if (email) {
            await page.login(email, fx.password);
          } else {
            await page.clearSession();
          }
          for (const [name, pathname] of list) {
            if (!failing.includes(name)) continue;
            await probePage(page, role, name, pathname, width, pathname);
          }
        }
      }
    }
  } finally {
    fs.writeFileSync(path.join(OUT, 'findings.json'), JSON.stringify({
      generated: new Date().toISOString(),
      widths: WIDTHS,
      probed: seen.length,
      findings,
    }, null, 2));
    await page.close();
  }

  const hard = findings.filter((f) => f.problem === 'escapes viewport' || f.problem === 'document scrolls sideways');
  const contrast = findings.filter((f) => f.problem === 'low contrast text');
  const soft = findings.filter((f) => f.problem === 'soft contrast text');
  const small = findings.filter((f) => f.problem === 'small touch target');
  /* problem is stored as "redirected to <actual path>", so match the prefix —
     comparing against the *expected* path made every redirect invisible here. */
  const redirects = findings.filter((f) => String(f.problem).indexOf('redirected to ') === 0);

  console.log('probed ' + seen.length + ' page/theme combinations');

  const group = (rows) => {
    const map = new Map();
    for (const row of rows) {
      const key = row.role + '/' + row.page + ' [' + row.problem + ']';
      map.set(key, (map.get(key) || 0) + (row.count || 1));
    }
    return Array.from(map.entries()).sort((a, b) => b[1] - a[1]);
  };

  for (const [label, rows] of [['LAYOUT', hard], ['CONTRAST', contrast], ['SOFT CONTRAST', soft], ['TOUCH', small]]) {
    const rows2 = group(rows);
    console.log('---- ' + label + ': ' + rows.length + ' findings, ' + rows2.length + ' pages');
    for (const [key, count] of rows2.slice(0, 30)) {
      console.log('  ' + key + ' x' + count);
      const sample = (rows.find((row) => (row.role + '/' + row.page + ' [' + row.problem + ']') === key) || {}).samples || [];
      console.log('      ' + JSON.stringify(sample.slice(0, 2)));
    }
  }

  console.log('---- redirects/off-cases: ' + redirects.length);
  for (const row of group(redirects).slice(0, 10)) console.log('  ' + row[0] + ' x' + row[1]);

  if (hard.length + contrast.length + small.length + redirects.length > 0) {
    console.log('RESULT: defects present — see findings.json');
    process.exitCode = 1;
  }
}

main().catch((error) => {
  console.error('SWEEP ERROR: ' + error.message);
  process.exitCode = 1;
});
