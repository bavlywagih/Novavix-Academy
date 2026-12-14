'use strict';

/**
 * Phase 25.4 — Code Lab real-browser audit (editor interactions, PHP adapter
 * unavailable path, autosave/restore, sandbox preview, phone layout).
 *
 * Run:
 *   php -S 127.0.0.1:8099 tests/server.php   (test configuration)
 *   php tests/phase23-code-lab-fixture.php create
 *   node tests/phase25-code-lab-ui.js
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
let pass = 0;
let fail = 0;

function ok(condition, label, extra = '') {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (extra !== '' ? ' — ' + extra : ''));
  if (condition) pass++;
  else fail++;
}

async function waitFor(page, expression, timeout = 15000) {
  const done = await page.waitFor(expression, timeout);
  if (!done) {
    throw new Error('timeout waiting for ' + expression.slice(0, 120));
  }
}

async function pressKey(page, key, code, vk, modifiers = 0) {
  const base = {
    key,
    code,
    windowsVirtualKeyCode: vk,
    nativeVirtualKeyCode: vk,
    modifiers,
  };
  await page.send('Input.dispatchKeyEvent', Object.assign({ type: 'rawKeyDown' }, base));
  await page.send('Input.dispatchKeyEvent', Object.assign({ type: 'keyUp' }, base));
}

async function ctrlKey(page, letter, vk) {
  await pressKey(page, letter, 'Key' + letter.toUpperCase(), vk, 2);
}

async function createProject(page, name, template) {
  await page.evaluate(`(function(){
    document.querySelector('[data-action="new-project"]').click();
    return true;
  })()`);
  await waitFor(page, "!!document.querySelector('dialog[data-dialog=\"project\"][open]')");
  await page.evaluate(`(function(){
    var form = document.querySelector('[data-dialog-form="project"]');
    form.elements.name.value = ${JSON.stringify(name)};
    form.elements.template.value = ${JSON.stringify(template)};
    form.requestSubmit();
    return true;
  })()`);
  await waitFor(page, `(function(){
    var active = document.querySelector('.code-lab-project.is-active');
    return !!active && active.querySelector('.code-lab-project-name').textContent.trim() === ${JSON.stringify(name)}
      && !!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror;
  })()`);
  await sleep(250);
}

async function openFile(page, fileName) {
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
  await sleep(200);
}

async function editorValue(page) {
  return page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getValue()");
}

async function focusEditor(page) {
  await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.focus(); true");
  await sleep(80);
}

async function waitSaved(page) {
  await waitFor(page, `(function(){
    var el = document.querySelector('[data-lab-save-state]');
    return !!el && el.classList.contains('is-saved');
  })()`, 10000);
}

(async () => {
  const page = await openPage({ base: BASE, width: 1440, height: 900 });

  try {
    await page.login(FX.emails.a, FX.password);
    await page.navigate('/ar/code-lab');
    await waitFor(page, `(function(){
      var root = document.querySelector('[data-code-lab]');
      return !!root && root.getAttribute('data-installed') === '1'
        && !!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror;
    })()`);

    /* -------------------------------------------- editor interaction project */

    await createProject(page, 'Phase25 Editor', 'html');
    await openFile(page, 'index.html');

    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setValue(''); true");
    await focusEditor(page);
    await page.send('Input.insertText', { text: 'first line' });
    await waitFor(page, "document.querySelector('.CodeMirror').CodeMirror.getValue().indexOf('first line') !== -1", 5000);
    const typed = await editorValue(page);
    ok(typed.includes('first line'), 'real keyboard typing reaches the editor', JSON.stringify(typed));

    await waitFor(page, `(function(){
      var el = document.querySelector('[data-lab-save-state]');
      return !!el && el.classList.contains('is-saved');
    })()`, 10000);
    ok(true, 'typing auto-saves without a save button');

    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setSelection({line:0,ch:0},{line:0,ch:5}); true");
    const selection = await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getSelection()");
    ok(selection === 'first', 'selection returns the selected text', JSON.stringify(selection));
    await focusEditor(page);
    await page.send('Input.insertText', { text: 'second' });
    await waitFor(page, "document.querySelector('.CodeMirror').CodeMirror.getValue().indexOf('second line') === 0", 5000);
    ok((await editorValue(page)).indexOf('second line') === 0, 'typing replaces the selected range');

    await focusEditor(page);
    await ctrlKey(page, 'z', 90);
    await waitFor(page, "document.querySelector('.CodeMirror').CodeMirror.getValue().indexOf('first line') === 0", 5000);
    ok((await editorValue(page)).indexOf('first line') === 0, 'Ctrl+Z undoes the last edit');

    await focusEditor(page);
    await ctrlKey(page, 'y', 89);
    await sleep(150);
    const redone = await editorValue(page);
    ok(redone.indexOf('second line') === 0, 'Ctrl+Y redoes the undone edit', JSON.stringify(redone));

    /* --------------------------------------------------------- copy + paste */

    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setValue('alpha beta'); true");
    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setSelection({line:0,ch:0},{line:0,ch:5}); true");
    await focusEditor(page);
    await ctrlKey(page, 'c', 67);
    await sleep(200);
    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setCursor({line:0,ch:10}); true");
    await focusEditor(page);
    await ctrlKey(page, 'v', 86);
    await sleep(250);
    const pasted = await editorValue(page);
    ok(pasted === 'alpha betaalpha', 'Ctrl+C/Ctrl+V copies and pastes through the clipboard', JSON.stringify(pasted));

    /* ------------------------------------------------------------ search */

    await focusEditor(page);
    await ctrlKey(page, 'f', 70);
    await waitFor(page, "!!document.querySelector('.CodeMirror dialog input, .CodeMirror-dialog input')", 5000);
    ok(true, 'Ctrl+F opens the in-editor search dialog');
    await page.send('Input.insertText', { text: 'beta' });
    await sleep(150);
    const query = await page.evaluate("(document.querySelector('.CodeMirror-dialog input') || {}).value || ''");
    ok(query === 'beta', 'search field accepts typing', JSON.stringify(query));
    await pressKey(page, 'Enter', 'Enter', 13, 0);
    await sleep(200);
    const found = await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.getSelection()");
    ok(found === 'beta', 'search moves the selection to the match', JSON.stringify(found));
    await pressKey(page, 'Escape', 'Escape', 27, 0);
    await sleep(150);
    const dialogClosed = await page.evaluate("!document.querySelector('.CodeMirror-dialog')");
    ok(dialogClosed, 'Escape closes the search dialog');

    /* ------------------------------------------- save shortcut + run shortcut */

    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setValue('<!doctype html><html><body><h1 id=\"t\">Shortcut</h1></body></html>'); true");
    await waitFor(page, `(function(){
      var el = document.querySelector('[data-lab-save-state]');
      return !!el && el.classList.contains('is-unsaved');
    })()`, 5000);
    await focusEditor(page);
    await ctrlKey(page, 's', 83);
    await waitSaved(page);
    const savedAfterShortcut = await page.evaluate(`fetch('/ar/code-lab/projects/' + document.querySelector('.code-lab-project.is-active').getAttribute('data-project-id'), {
      credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function(r){ return r.json(); }).then(function(j){
      var files = (j && j.data && j.data.project && j.data.project.files) || [];
      var html = files.filter(function(f){ return f.path === 'index.html'; })[0] || {};
      return String(html.content || '');
    })`, 10000);
    ok(savedAfterShortcut.includes('Shortcut'), 'Ctrl+S saves immediately to the server');

    await focusEditor(page);
    await ctrlKey(page, 'Enter', 13);
    await waitFor(page, `(function(){
      var frame = document.querySelector('[data-lab-frame]');
      return !!frame && !frame.hidden && (frame.getAttribute('src') || '').indexOf('/code-lab/preview') !== -1;
    })()`, 15000);
    ok(true, 'Ctrl+Enter runs the sandboxed preview');

    /* ------------------------------------------------------ PHP unavailable */

    const phpLanguage = await page.evaluate(`(function(){
      var root = document.querySelector('[data-code-lab]');
      var langs = JSON.parse(root.getAttribute('data-languages'));
      return langs.php || {};
    })()`);
    ok(phpLanguage.support === 'edit' && phpLanguage.run === 'none', 'PHP reports editing-only support in default hosting', JSON.stringify(phpLanguage));
    ok(phpLanguage.reason === 'php_unavailable' && String(phpLanguage.reason_text || '').indexOf('PHP') !== -1,
      'PHP reason explains why execution is unavailable', String(phpLanguage.reason_text || '').slice(0, 60));

    await createProject(page, 'Phase25 PHP', 'php');
    await openFile(page, 'index.php');
    const phpState = await page.evaluate(`(function(){
      var run = document.querySelector('[data-action="run"]');
      var badge = document.querySelector('[data-lab-support-badge]');
      var pane = document.querySelector('[data-lab-static]');
      return {
        file: (document.querySelector('[data-lab-file-name]') || {}).textContent || '',
        runDisabled: !!run && run.disabled,
        paneHidden: !pane || pane.hidden,
        title: (document.querySelector('[data-lab-static-title]') || {}).textContent || '',
        reason: (document.querySelector('[data-lab-static-reason]') || {}).textContent || '',
        badge: badge ? badge.textContent.trim() : '',
        bodyHasMarker: document.body.innerText.indexOf('PHP_MARKER_SHOULD_NOT_RUN') !== -1
      };
    })()`);
    ok(phpState.file.trim() === 'index.php' && phpState.runDisabled, 'PHP project opens with the run button disabled', JSON.stringify(phpState));
    ok(!phpState.paneHidden && phpState.title.indexOf('PHP') !== -1 && phpState.reason.indexOf('PHP') !== -1,
      'PHP pane shows the explicit unavailable message', phpState.title + ' — ' + phpState.reason.slice(0, 50));
    ok(phpState.badge.length > 0 && !phpState.bodyHasMarker, 'PHP badge is visible and nothing executed', phpState.badge);

    await page.evaluate("document.querySelector('.CodeMirror').CodeMirror.setValue(''); true");
    await focusEditor(page);
    await page.send('Input.insertText', { text: '<?php echo "PHP_MARKER_SHOULD_NOT_RUN";' });
    await waitFor(page, "document.querySelector('.CodeMirror').CodeMirror.getValue().indexOf('PHP_MARKER_SHOULD_NOT_RUN') !== -1", 5000);
    await waitFor(page, `(function(){
      var el = document.querySelector('[data-lab-save-state]');
      return !!el && el.classList.contains('is-saved');
    })()`, 10000);
    ok(true, 'PHP code is typed and auto-saved as text');

    const phpEndpoint = await page.evaluate(`(function(){
      var token = (document.getElementById('code-lab-csrf') || {}).value || '';
      return fetch('/ar/code-lab/php/execute', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'X-CSRF-Token': token
        },
        body: new URLSearchParams({ code: '<?php echo "PHP_MARKER_SHOULD_NOT_RUN";' }).toString()
      }).then(function(r){ return r.text().then(function(t){ return { status: r.status, body: t }; }); });
    })()`);
    let phpJson = null;
    try { phpJson = JSON.parse(phpEndpoint.body); } catch (e) { phpJson = null; }
    ok(phpEndpoint.status === 503 && phpJson && phpJson.ok === false && (phpJson.error || {}).code === 'unavailable'
      && phpEndpoint.body.indexOf('PHP_MARKER_SHOULD_NOT_RUN') === -1,
      'PHP execute endpoint refuses with 503 unavailable and never runs the code',
      phpEndpoint.status + ' ' + phpEndpoint.body.slice(0, 100));

    /* ------------------------------------------------- reload persists PHP */

    await page.evaluate('location.reload()');
    await waitFor(page, `(function(){
      var root = document.querySelector('[data-code-lab]');
      return !!root && root.getAttribute('data-installed') === '1'
        && !!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror;
    })()`);
    await openFile(page, 'index.php');
    const restored = await editorValue(page);
    ok(restored.indexOf('PHP_MARKER_SHOULD_NOT_RUN') !== -1, 'PHP file content survives a reload');
    const noRender = await page.evaluate(`(function(){
      var clone = document.body.cloneNode(true);
      var editors = clone.querySelectorAll('.CodeMirror');
      for (var i = 0; i < editors.length; i++) { editors[i].parentNode.removeChild(editors[i]); }
      var outputs = clone.querySelectorAll('[data-lab-php-output], [data-lab-console-output], [data-lab-static]');
      for (var j = 0; j < outputs.length; j++) {
        if (String(outputs[j].textContent || '').indexOf('PHP_MARKER_SHOULD_NOT_RUN') !== -1) { return false; }
      }
      return String(clone.textContent || '').indexOf('PHP_MARKER_SHOULD_NOT_RUN') === -1;
    })()`);
    ok(noRender, 'saved PHP is never echoed as rendered output');

    /* ---------------------------------------------------------- phone 360 */

    await page.viewport(360, 800, true);
    await page.navigate('/ar/code-lab');
    await waitFor(page, "!!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror");
    await openFile(page, 'index.php');
    const layout = await page.layout();
    ok(layout.escapeCount === 0, 'Code Lab fits 360px without horizontal overflow', JSON.stringify(layout.escapees.slice(0, 3)));
    ok(layout.lowContrastCount === 0, 'Code Lab keeps readable contrast on a phone', JSON.stringify(layout.lowContrast.slice(0, 3)));
    await page.viewport(390, 800, true);
    await page.navigate('/ar/code-lab');
    await waitFor(page, "!!document.querySelector('.CodeMirror') && !!document.querySelector('.CodeMirror').CodeMirror");
    await openFile(page, 'index.php');
    const layout390 = await page.layout();
    ok(layout390.escapeCount === 0, 'Code Lab fits 390px without horizontal overflow', JSON.stringify(layout390.escapees.slice(0, 3)));
    ok(layout390.lowContrastCount === 0, 'Code Lab keeps readable contrast at 390px', JSON.stringify(layout390.lowContrast.slice(0, 3)));

    ok(page.errors.length === 0, 'no browser console errors', JSON.stringify(page.errors.slice(0, 3)));
    const unexpectedBad = page.badResponses.filter((line) => line !== '503 /ar/code-lab/php/execute');
    ok(unexpectedBad.length === 0, 'no unexpected failed same-origin requests', JSON.stringify(unexpectedBad.slice(0, 3)));
  } finally {
    await page.close();
  }

  console.log('Phase 25.4 Code Lab UI: ' + pass + ' passed, ' + fail + ' failed.');
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.error('FATAL ' + (error && error.stack ? error.stack : error));
  process.exit(1);
});
