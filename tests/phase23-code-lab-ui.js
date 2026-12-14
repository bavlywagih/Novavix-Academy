'use strict';

/**
 * Phase 23 — Code Lab in a real browser (headless Chrome CDP).
 *
 * Covers project create/open/edit/autosave/reload restore/duplicate/delete,
 * file create/delete, HTML+CSS+JS sandboxed preview + console, preview sizes,
 * SQL training execute + reset, ownership isolation between two students,
 * responsive RTL and light/dark contrast.
 *
 * Run:
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase23-code-lab-fixture.php create
 *   node tests/phase23-code-lab-ui.js
 *   php tests/phase23-code-lab-fixture.php cleanup
 */

const fs = require('fs');
const path = require('path');
const { openPage, sleep } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase23-code-lab-fixture.json');

if (!fs.existsSync(STATE)) {
  console.error('fixture json is missing; run tests/phase23-code-lab-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const PROJECT_NAME = 'مشروع المتصفح';
let pass = 0;
let fail = 0;

const ok = (condition, label, extra = '') => {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (condition) pass++;
  else fail++;
};

async function waitFor(page, expression, timeout = 15000) {
  const okWait = await page.waitFor(expression, timeout);
  if (!okWait) {
    throw new Error('timeout waiting for ' + expression);
  }
}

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
    ok(report.escapeCount === 0 && extraSmall.length === 0, label + ' layout', JSON.stringify([report.escapees, extraSmall]));
    ok(report.lowContrastCount === 0, label + ' dark contrast', JSON.stringify(report.lowContrast));
    await page.theme('light');
    report = await page.layout();
    ok(report.lowContrastCount === 0, label + ' light contrast', JSON.stringify(report.lowContrast));
  } else {
    await page.viewport(width, 900, false);
    await page.navigate(pathname);
    await page.theme('dark');
    let report = await page.layout();
    ok(report.escapeCount === 0, label + ' layout', JSON.stringify(report.escapees));
    ok(report.lowContrastCount === 0, label + ' dark contrast', JSON.stringify(report.lowContrast));
    await page.theme('light');
    report = await page.layout();
    ok(report.lowContrastCount === 0, label + ' light contrast', JSON.stringify(report.lowContrast));
  }
}

async function waitSaved(page) {
  await waitFor(page, `(function(){
    var el = document.querySelector('[data-lab-save-state]');
    return !!el && el.classList.contains('is-saved');
  })()`, 10000);
}

async function openFileByPath(page, fileName) {
  await page.evaluate(`(function(){
    var buttons = document.querySelectorAll('[data-action="open-file"]');
    for (var i = 0; i < buttons.length; i++) {
      if (buttons[i].textContent.trim() === ${JSON.stringify(fileName)}) {
        buttons[i].click();
        return true;
      }
    }
    return false;
  })()`);
  await waitFor(page, `(function(){
    var name = document.querySelector('[data-lab-file-name]');
    var cm = document.querySelector('.CodeMirror');
    return !!name && name.textContent.trim() === ${JSON.stringify(fileName)} && !!cm && !!cm.CodeMirror;
  })()`);
  await sleep(150);
}

async function setEditor(page, value) {
  await page.evaluate(`(function(){
    var cm = document.querySelector('.CodeMirror').CodeMirror;
    cm.setValue(${JSON.stringify(value)});
    return true;
  })()`);
  await waitFor(page, "document.querySelector('[data-lab-save-state]') && document.querySelector('[data-lab-save-state]').classList.contains('is-unsaved')", 5000);
}

async function editorValue(page) {
  return page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
}

async function confirmDialog(page) {
  await waitFor(page, "!!document.querySelector('dialog[data-dialog=\"confirm\"][open]')");
  await page.evaluate(`(function(){
    var form = document.querySelector('[data-dialog-form="confirm"]');
    form.requestSubmit();
    return true;
  })()`);
}

(async () => {
  const student = await openPage({ base: BASE, width: 1440, height: 900 });
  const other = await openPage({ base: BASE, width: 1440, height: 900 });

  let projectId = 0;

  try {
    await student.login(FX.emails.a, FX.password);
    await student.navigate('/ar/code-lab');
    await waitFor(student, `(function(){
      var root = document.querySelector('[data-code-lab]');
      return !!root && root.getAttribute('data-installed') === '1'
        && !!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror;
    })()`);

    ok(await student.evaluate("document.documentElement.getAttribute('dir') === 'rtl'"), 'workspace is RTL');
    const workspace = await student.evaluate(`(function(){
      var root = document.querySelector('[data-code-lab]');
      var sizeButtons = root.querySelectorAll('[data-action="preview-size"]');
      var frame = root.querySelector('[data-lab-frame]');
      return {
        installed: root.getAttribute('data-installed'),
        sqlReady: root.getAttribute('data-sql-ready'),
        sizes: sizeButtons.length,
        sandbox: frame ? frame.getAttribute('sandbox') : '',
        confirmOpen: !!root.querySelector('dialog[data-dialog="project"]')
      };
    })()`);
    ok(workspace.installed === '1', 'Code Lab tables are installed');
    ok(workspace.sqlReady === '1', 'SQL training database is available');
    ok(workspace.sizes === 3, 'three preview size controls exist', String(workspace.sizes));
    ok(workspace.sandbox === 'allow-scripts', 'preview frame sandbox is allow-scripts only', workspace.sandbox);

    /* ------------------------------------------------------ create project */

    await student.evaluate(`(function(){
      document.querySelector('[data-action="new-project"]').click();
      return true;
    })()`);
    await waitFor(student, "!!document.querySelector('dialog[data-dialog=\"project\"][open]')");
    await student.evaluate(`(function(){
      var form = document.querySelector('[data-dialog-form="project"]');
      form.elements.name.value = ${JSON.stringify(PROJECT_NAME)};
      form.elements.template.value = 'css';
      form.requestSubmit();
      return true;
    })()`);
    await waitFor(student, `(function(){
      var active = document.querySelector('.code-lab-project.is-active');
      var name = document.querySelector('[data-lab-file-name]');
      return !!active && active.querySelector('.code-lab-project-name').textContent.trim() === ${JSON.stringify(PROJECT_NAME)}
        && !!name && name.textContent.trim() === 'index.html' && !!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror;
    })()`);
    projectId = Number(await student.evaluate("document.querySelector('.code-lab-project.is-active').getAttribute('data-project-id')"));
    ok(projectId > 0, 'project created via dialog and opened', '#' + projectId);

    const fileList = await student.evaluate("Array.prototype.map.call(document.querySelectorAll('[data-action=\"open-file\"]'), function(b){return b.textContent.trim();}).sort()");
    ok(fileList.length === 2 && fileList.includes('index.html') && fileList.includes('style.css'), 'template files listed', JSON.stringify(fileList));

    /* ------------------------------------------------ edit HTML/CSS + file add */

    await openFileByPath(student, 'index.html');
    const html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Lab</title></head><body><h1 id="title">Start</h1><button id="go" type="button">Go</button></body></html>';
    await setEditor(student, html);
    await waitSaved(student);

    await openFileByPath(student, 'style.css');
    const css = 'body { background-color: rgb(1, 2, 3); }\nh1 { color: rgb(10, 20, 30); }\n';
    await setEditor(student, css);
    await waitSaved(student);

    await student.evaluate("document.querySelector('[data-action=\"new-file\"]').click(); true");
    await waitFor(student, "!!document.querySelector('dialog[data-dialog=\"file\"][open]')");
    await student.evaluate(`(function(){
      var form = document.querySelector('[data-dialog-form="file"]');
      form.elements.path.value = 'app.js';
      form.requestSubmit();
      return true;
    })()`);
    await waitFor(student, `(function(){
      var name = document.querySelector('[data-lab-file-name]');
      return name && name.textContent.trim() === 'app.js';
    })()`);
    ok(true, 'new file dialog created and opened app.js');

    const script = [
      "console.log('lab-console-ok');",
      "var title = document.getElementById('title');",
      "title.textContent = 'ChangedByJs';",
      "console.log('text:' + title.textContent);",
      "console.log('style:' + getComputedStyle(document.body).backgroundColor);",
      "try { void parent.document.title; console.log('parent-accessible'); } catch (e) { console.log('parent-blocked'); }",
      "try { console.log('cookie:' + document.cookie); } catch (e) { console.log('cookie-blocked'); }",
    ].join('\n');
    await setEditor(student, script);
    await waitSaved(student);

    /* ---------------------------------------------- restore last saved state */

    await setEditor(student, script + "\n// unsaved-draft");
    ok((await editorValue(student)).includes('unsaved-draft'), 'editor shows unsaved draft');
    await student.evaluate("document.querySelector('[data-action=\"reset-file\"]').click(); true");
    await sleep(150);
    await student.evaluate("document.querySelector('[data-action=\"reset-file\"]').click(); true");
    await sleep(200);
    const restored = await editorValue(student);
    ok(!restored.includes('unsaved-draft') && restored.includes('lab-console-ok'), 'reset file restored last saved content');

    /* -------------------------------------------------------- run preview */

    await student.evaluate("document.querySelector('[data-action=\"run\"]').click(); true");
    await waitFor(student, `(function(){
      var lines = Array.prototype.map.call(document.querySelectorAll('[data-lab-console-output] .code-lab-console-text'), function(el){ return el.textContent; });
      return lines.indexOf('lab-console-ok') !== -1 && lines.indexOf('parent-blocked') !== -1 && lines.some(function(l){ return l.indexOf('text:ChangedByJs') === 0; });
    })()`, 20000);
    const preview = await student.evaluate(`(function(){
      var frame = document.querySelector('[data-lab-frame]');
      var lines = Array.prototype.map.call(document.querySelectorAll('[data-lab-console-output] .code-lab-console-text'), function(el){ return el.textContent; });
      var readable = false;
      try {
        var doc = frame.contentDocument;
        readable = !!(doc && doc.body && doc.body.innerText);
      } catch (e) { readable = false; }
      return {
        hidden: frame.hidden,
        sandbox: frame.getAttribute('sandbox'),
        src: frame.getAttribute('src') || '',
        lines: lines,
        readable: readable,
        errorBars: document.querySelectorAll('.code-lab-run-error').length
      };
    })()`);
    ok(!preview.hidden && preview.src.indexOf('/code-lab/preview') !== -1, 'preview iframe visible with shell route', preview.src);
    ok(preview.sandbox === 'allow-scripts', 'preview frame has no allow-same-origin', preview.sandbox);
    ok(preview.readable === false, 'parent cannot read the sandboxed preview document');
    ok(preview.lines.includes('lab-console-ok'), 'console panel received script log', JSON.stringify(preview.lines));
    ok(preview.lines.some((line) => line.indexOf('style:rgb(1, 2, 3)') === 0), 'linked CSS was applied in preview');
    ok(preview.lines.some((line) => line.indexOf('text:ChangedByJs') === 0), 'HTML DOM was changed by JS in preview');
    ok(preview.lines.includes('parent-blocked'), 'preview script cannot access parent document');
    ok(!preview.lines.includes('parent-accessible'), 'parent document was never exposed');
    ok(preview.lines.some((line) => line === 'cookie:' || line === 'cookie-blocked'), 'preview script cannot read academy cookies', JSON.stringify(preview.lines.filter((l) => l.indexOf('cookie') === 0)));
    ok(preview.errorBars === 0, 'no preview run error shown');

    await student.evaluate("document.querySelector('[data-action=\"clear-console\"]').click(); true");
    await sleep(150);
    const cleared = await student.evaluate(`(function(){
      return {
        lines: document.querySelectorAll('[data-lab-console-output] .code-lab-console-line').length,
        emptyHidden: document.querySelector('[data-lab-console-empty]').hidden
      };
    })()`);
    ok(cleared.lines === 0 && cleared.emptyHidden === false, 'clear console resets the panel');

    /* ------------------------------------------------------ preview sizes */

    await student.evaluate("document.querySelector('[data-action=\"preview-size\"][data-size=\"mobile\"]').click(); true");
    await sleep(150);
    const sizes = await student.evaluate(`(function(){
      var wrap = document.querySelector('[data-lab-preview-wrap]');
      var frame = document.querySelector('[data-lab-frame]');
      return {
        size: wrap.getAttribute('data-preview-size'),
        stored: localStorage.getItem('nv-lab-preview-size'),
        active: document.querySelector('[data-action="preview-size"].is-active').getAttribute('data-size'),
        width: frame ? Math.round(frame.getBoundingClientRect().width) : 0
      };
    })()`);
    ok(sizes.size === 'mobile' && sizes.stored === 'mobile' && sizes.active === 'mobile', 'mobile preview size applies and is stored', JSON.stringify(sizes));

    await student.evaluate("document.querySelector('[data-action=\"preview-size\"][data-size=\"tablet\"]').click(); true");
    await sleep(150);
    const tabletWidth = await student.evaluate("Math.round(document.querySelector('[data-lab-frame]').getBoundingClientRect().width)");
    ok(tabletWidth > sizes.width, 'tablet preview is wider than mobile', sizes.width + ' -> ' + tabletWidth);

    /* ------------------------------------------------- reload + persistence */

    await student.evaluate('location.reload()');
    await student.waitLoad();
    await sleep(400);
    await waitFor(student, `(function(){
      var cm = document.querySelector('.CodeMirror');
      return !!cm && !!cm.CodeMirror && document.querySelector('[data-lab-file-name]') !== null;
    })()`);
    const reloaded = await student.evaluate(`(function(){
      var cm = document.querySelector('.CodeMirror');
      var wrap = document.querySelector('[data-lab-preview-wrap]');
      var active = document.querySelector('.code-lab-project.is-active');
      return {
        projectId: active ? active.getAttribute('data-project-id') : '',
        fileName: document.querySelector('[data-lab-file-name]').textContent.trim(),
        value: cm.CodeMirror.getValue(),
        previewSize: wrap.getAttribute('data-preview-size')
      };
    })()`);
    ok(reloaded.projectId === String(projectId) && reloaded.fileName === 'app.js', 'last project and file restored after reload', JSON.stringify([reloaded.projectId, reloaded.fileName]));
    ok(reloaded.value.includes('lab-console-ok') && !reloaded.value.includes('unsaved-draft'), 'saved content survived reload');
    ok(reloaded.previewSize === 'tablet', 'preview size restored after reload', reloaded.previewSize);

    /* ------------------------------------------------ duplicate + delete */

    await student.evaluate(`(function(){
      var active = document.querySelector('.code-lab-project.is-active');
      active.querySelector('[data-action="duplicate-project"]').click();
      return true;
    })()`);
    await waitFor(student, `(function(){
      var names = Array.prototype.map.call(document.querySelectorAll('.code-lab-project-name'), function(el){ return el.textContent.trim(); });
      var active = document.querySelector('.code-lab-project.is-active .code-lab-project-name');
      return names.length === 2 && names.indexOf(${JSON.stringify(PROJECT_NAME + ' - نسخة')}) !== -1
        && !!active && active.textContent.trim() === ${JSON.stringify(PROJECT_NAME + ' - نسخة')}
        && document.querySelector('[data-lab-file-name]') !== null;
    })()`, 15000);
    const copy = await student.evaluate(`(function(){
      var active = document.querySelector('.code-lab-project.is-active');
      var files = Array.prototype.map.call(document.querySelectorAll('[data-action="open-file"]'), function(el){ return el.textContent.trim(); }).sort();
      return {
        id: active.getAttribute('data-project-id'),
        name: active.querySelector('.code-lab-project-name').textContent.trim(),
        files: files,
        fileName: document.querySelector('[data-lab-file-name]').textContent.trim()
      };
    })()`);
    ok(copy.id !== String(projectId) && copy.name === PROJECT_NAME + ' - نسخة', 'duplicate project created with unique name and opened', copy.name);
    ok(copy.files.length === 3 && copy.files.includes('app.js'), 'duplicate copied all files', JSON.stringify(copy.files));

    await openFileByPath(student, 'app.js');
    await student.evaluate(`(function(){
      var item = document.querySelector('.code-lab-file.is-active');
      item.querySelector('[data-action="delete-file"]').click();
      return true;
    })()`);
    await confirmDialog(student);
    await waitFor(student, "document.querySelectorAll('[data-action=\"open-file\"]').length === 2");
    ok(true, 'delete file confirmed and removed from copy');

    await student.evaluate(`(function(){
      var active = document.querySelector('.code-lab-project.is-active');
      active.querySelector('[data-action="delete-project"]').click();
      return true;
    })()`);
    await confirmDialog(student);
    await waitFor(student, "document.querySelectorAll('.code-lab-project').length === 1");
    const remaining = await student.evaluate("document.querySelector('.code-lab-project-name').textContent.trim()");
    ok(remaining === PROJECT_NAME, 'delete project confirmed and original kept', remaining);

    /* ---------------------------------------------------------- SQL flow */

    await student.evaluate("document.querySelector('[data-action=\"new-project\"]').click(); true");
    await waitFor(student, "!!document.querySelector('dialog[data-dialog=\"project\"][open]')");
    await student.evaluate(`(function(){
      var form = document.querySelector('[data-dialog-form="project"]');
      form.elements.name.value = 'تدريب SQL';
      form.elements.template.value = 'sql';
      form.requestSubmit();
      return true;
    })()`);
    await waitFor(student, `(function(){
      var name = document.querySelector('[data-lab-file-name]');
      var root = document.querySelector('[data-code-lab]');
      return name && name.textContent.trim() === 'practice.sql' && root.querySelector('[data-lab-sql]').hidden === false;
    })()`);
    await setEditor(student, 'CREATE TABLE students (id INT PRIMARY KEY, name VARCHAR(60) NOT NULL);');
    await waitSaved(student);
    await student.evaluate("document.querySelector('[data-action=\"run\"]').click(); true");
    await waitFor(student, `(function(){
      var out = document.querySelector('[data-lab-sql-output]');
      var tables = document.querySelectorAll('[data-lab-tables] [data-action="open-table"]');
      return out && !out.hidden && out.textContent.indexOf('CREATE') !== -1 && tables.length >= 1;
    })()`, 15000);
    const sqlTable = await student.evaluate("document.querySelector('[data-lab-tables] [data-action=\"open-table\"]').textContent.trim()");
    ok(sqlTable.indexOf('students') === 0, 'SQL run created the training table', sqlTable);

    await student.evaluate("document.querySelector('[data-action=\"reset-sql\"]').click(); true");
    await confirmDialog(student);
    await waitFor(student, `(function(){
      return document.querySelectorAll('[data-lab-tables] [data-action="open-table"]').length === 0;
    })()`, 15000);
    const sqlAfterReset = await student.evaluate(`(function(){
      return {
        tables: document.querySelectorAll('[data-lab-tables] [data-action="open-table"]').length,
        emptyVisible: !document.querySelector('[data-lab-sql-empty]').hidden,
        outputHidden: document.querySelector('[data-lab-sql-output]').hidden
      };
    })()`);
    ok(sqlAfterReset.tables === 0 && sqlAfterReset.emptyVisible && sqlAfterReset.outputHidden, 'SQL reset cleared training tables and output');

    /* -------------------------------------------------- ownership isolation */

    await other.login(FX.emails.b, FX.password);
    await other.navigate('/ar/code-lab');
    await waitFor(other, `(function(){
      var root = document.querySelector('[data-code-lab]');
      return !!root && root.getAttribute('data-installed') === '1' && root.querySelector('[data-lab-projects]') !== null;
    })()`);
    await sleep(400);
    const otherState = await other.evaluate(`(function(){
      return {
        projects: Array.prototype.map.call(document.querySelectorAll('.code-lab-project-name'), function(el){ return el.textContent.trim(); }),
        emptyHidden: document.querySelector('[data-lab-projects-empty]').hidden,
        editorVisible: document.querySelector('[data-lab-editor-empty]').hidden === false,
        text: document.body.innerText
      };
    })()`);
    ok(otherState.projects.length === 0 && otherState.emptyHidden === false, 'second student sees no projects from the first student', JSON.stringify(otherState.projects));
    ok(!otherState.text.includes(PROJECT_NAME), 'first student project name never leaks to the second student');

    /* --------------------------------------------------------- layouts */

    await layoutCheck(student, '/ar/code-lab', 1440, false, 'workspace 1440');
    await layoutCheck(student, '/ar/code-lab', 390, true, 'workspace 390');
    await layoutCheck(other, '/ar/code-lab', 390, true, 'empty workspace 390');

    ok(student.errors.length === 0, 'student no console errors', student.errors.join(' | '));
    ok(other.errors.length === 0, 'other student no console errors', other.errors.join(' | '));
    ok(student.badResponses.length === 0, 'student no failed requests', student.badResponses.join(' | '));
    ok(other.badResponses.length === 0, 'other student no failed requests', other.badResponses.join(' | '));
  } finally {
    await student.close();
    await other.close();
  }

  console.log('Phase 23 Code Lab UI: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('ERROR ' + error.message);
  process.exit(1);
});
