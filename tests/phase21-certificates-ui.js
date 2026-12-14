'use strict';

/**
 * Phase 21 — certificate sheet in a real browser (SP5).
 *
 * Covers what only a browser can prove: the QR is actually drawn (and encodes the
 * verification link), no URL is printed as text, auto-print fires on the shared
 * link, revoked and unknown codes look identical, and the ivory sheet keeps its
 * own palette in both themes without overflowing at phone widths. The certificate
 * layout is standalone, so the app-wide phase21 sweep never measures it.
 *
 * Run:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   node tests/phase21-certificates-ui.js
 *
 * Fixtures come from the Phase 21 sweep fixture (test database only):
 *   NV_CONFIG_FILE=<project>/config/config.test.php php tests/phase21-sweep-fixture.php create
 */

const fs = require('fs');
const path = require('path');
const { openPage } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase21-sweep-fixture.json');
const WIDTHS = [320, 390, 768, 1440];
const GARBAGE = 'a'.repeat(24) + 'b'.repeat(24);

if (!fs.existsSync(STATE)) {
  console.error('sweep fixture json is missing; run tests/phase21-sweep-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const CODE = FX.certificate && FX.certificate.code;
const REVOKED = FX.certificate_revoked && FX.certificate_revoked.code;
const results = [];

function check(name, fn) {
  return (async () => {
    try {
      const detail = await fn();
      results.push({ name, ok: true, detail: detail || '' });
      console.log('PASS  ' + name + (detail ? '  [' + detail + ']' : ''));
    } catch (error) {
      results.push({ name, ok: false, detail: error.message });
      console.log('FAIL  ' + name + '  [' + error.message + ']');
    }
  })();
}

function expect(condition, message) {
  if (!condition) throw new Error(message);
}

async function httpStatus(page) {
  return page.evaluate('fetch(location.href, {cache: "no-store", credentials: "same-origin"}).then(function (r) { return r.status; })');
}

/** Installs a print spy before any page script runs. */
async function stubPrint(page) {
  const result = await page.send('Page.addScriptToEvaluateOnNewDocument', {
    source: 'window.__prints = 0; window.print = function () { window.__prints += 1; };',
  });
  return result && result.identifier;
}

async function unstub(page, identifier) {
  if (identifier) {
    try {
      await page.send('Page.removeScriptToEvaluateOnNewDocument', { identifier });
    } catch (error) { /* page already moved on */ }
  }
}

async function visibleText(page) {
  return page.evaluate(`(function(){
    var clone = document.body.cloneNode(true);
    Array.prototype.forEach.call(clone.querySelectorAll('script,style,noscript,svg'), function (n) { n.remove(); });
    return (clone.textContent || '').replace(/\\s+/g, ' ').trim();
  })()`);
}

async function cardClass(page) {
  return page.evaluate('(function(){var c=document.querySelector(".certificate-verify-card");return c?c.className:"none";})()');
}

(async () => {
  expect(CODE && REVOKED, 'fixture json has no certificate codes');
  const page = await openPage({ base: BASE, width: 1440, height: 900 });

  try {
    // ---------------------------------------------------------------- the sheet
    await check('the student sheet draws a QR that encodes the verification link', async () => {
      await page.login(FX.emails.student, FX.password);
      await page.viewport(1440, 900, false);
      await page.navigate('/ar/student/certificates/' + CODE);
      expect((await httpStatus(page)) === 200, 'sheet status ' + await httpStatus(page));
      expect(await page.waitFor('!!document.querySelector("[data-certificate-qr]")'), 'QR holder never appeared');

      const qr = await page.evaluate(`(function(){
        var holder = document.querySelector('[data-certificate-qr]');
        var canvas = holder.querySelector('canvas');
        var img = holder.querySelector('img');
        var dark = 0, size = 0;
        if (canvas && canvas.getContext) {
          size = canvas.width;
          var data = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
          for (var i = 0; i < data.length; i += 4) {
            if (data[i] < 128 && data[i + 1] < 128 && data[i + 2] < 128 && data[i + 3] > 0) dark++;
          }
        } else if (img) {
          size = img.naturalWidth;
          dark = img.complete && size > 0 ? 1 : 0;
        }
        return {
          target: holder.getAttribute('data-certificate-qr') || '',
          title: holder.getAttribute('title'),
          dark: dark, size: size, tag: canvas ? 'canvas' : (img ? 'img' : 'none'),
        };
      })()`);

      expect(qr.target.indexOf('/ar/verify/' + CODE) !== -1, 'QR payload is ' + qr.target);
      expect(qr.tag !== 'none', 'no canvas or img inside the QR holder');
      expect(qr.size >= 120, 'QR rendered at ' + qr.size + 'px');
      expect(qr.dark > 50, 'QR is blank (' + qr.dark + ' dark pixels)');
      expect(qr.title === null, 'the QR holder still carries the library title tooltip');

      return qr.tag + ' ' + qr.size + 'px, ' + qr.dark + ' dark modules, title removed';
    });

    await check('the sheet prints no URL and no raw code as text', async () => {
      const text = await visibleText(page);
      expect(!/https?:\/\//i.test(text), 'a raw URL is visible on the sheet');
      expect(text.indexOf(CODE) === -1, 'the verification code is printed as text');
      expect(text.indexOf('امسح للتحقق') !== -1, 'the QR scan caption is missing from the sheet');

      return 'no link and no code among ' + text.length + ' chars of sheet text';
    });

    await check('the student certificate links stay tokenized', async () => {
      await page.navigate('/ar/student/certificates');
      expect((await httpStatus(page)) === 200, 'list status ' + await httpStatus(page));
      const links = await page.evaluate(`(function(){
        var out = [];
        Array.prototype.forEach.call(document.querySelectorAll('a[href*="certificates"], a[href*="/verify/"]'), function (a) {
          out.push(a.getAttribute('href'));
        });
        return out;
      })()`);

      expect(links.length >= 1, 'no certificate links found on the list page');
      const numeric = links.filter((href) => /\/student\/certificates\/\d+(?:[/?#]|$)/.test(href)
        || /\/verify\/\d+(?:[/?#]|$)/.test(href));
      expect(numeric.length === 0, 'numeric certificate link exposed: ' + numeric.join(', '));

      return links.length + ' links, none numeric';
    });

    await check('the print button calls the browser print dialog', async () => {
      const identifier = await stubPrint(page);
      await page.navigate('/ar/student/certificates/' + CODE);
      expect(await page.waitFor('!!document.querySelector("[data-certificate-print]")'), 'print button never rendered');

      const before = await page.evaluate('window.__prints || 0');
      await page.tap('[data-certificate-print]');
      const fired = await page.waitFor('(window.__prints || 0) > ' + before, 5000);
      const after = await page.evaluate('window.__prints || 0');
      await unstub(page, identifier);
      expect(fired, 'print was not invoked by the button');

      return 'print invoked ' + (after - before) + 'x on real click';
    });

    await check('the shared print link auto-opens the print dialog', async () => {
      const identifier = await stubPrint(page);
      await page.navigate('/ar/verify/' + CODE + '/print?auto=1');
      expect((await httpStatus(page)) === 200, 'print sheet status ' + await httpStatus(page));
      expect(await page.evaluate('document.body.getAttribute("data-auto-print")') === '1', 'body is missing data-auto-print');
      const fired = await page.waitFor('(window.__prints || 0) > 0', 8000);
      const count = await page.evaluate('window.__prints || 0');
      await unstub(page, identifier);
      expect(fired, 'auto-print never fired');

      return 'auto-print fired ' + count + 'x';
    });

    await check('the plain print link does not auto-print', async () => {
      const identifier = await stubPrint(page);
      await page.navigate('/ar/verify/' + CODE + '/print');
      expect((await httpStatus(page)) === 200, 'print sheet status ' + await httpStatus(page));
      expect(await page.evaluate('document.body.getAttribute("data-auto-print")') === null, 'the plain link auto-printed');
      await page.waitFor('!!document.querySelector(".certificate-sheet")');
      const count = await page.evaluate('window.__prints || 0');
      await unstub(page, identifier);
      expect(count === 0, 'print fired without the auto flag');

      return 'plain sheet stays on screen';
    });

    // ------------------------------------------------------------ verify states
    await check('a revoked code shows the same generic result as an unknown code', async () => {
      await page.clearSession();
      await page.navigate('/ar/verify/' + REVOKED);
      const revokedText = await visibleText(page);
      const revokedCard = await cardClass(page);

      await page.navigate('/ar/verify/' + GARBAGE);
      const unknownText = await visibleText(page);
      const unknownCard = await cardClass(page);

      expect(revokedCard === unknownCard, 'card classes differ: ' + revokedCard + ' vs ' + unknownCard);
      expect(revokedCard.indexOf('is-invalid') !== -1, 'failed verification is not marked invalid: ' + revokedCard);
      expect(revokedText === unknownText, 'revoked and unknown pages say different things');
      expect(revokedText.indexOf('NV-') === -1, 'a failed check leaks a certificate number');

      return 'identical generic result, class ' + revokedCard;
    });

    await check('print pages for revoked and unknown codes render the same 404', async () => {
      await page.navigate('/ar/verify/' + REVOKED + '/print');
      const revokedStatus = await httpStatus(page);
      const revokedText = await visibleText(page);

      await page.navigate('/ar/verify/' + 'f'.repeat(48) + '/print');
      const unknownStatus = await httpStatus(page);
      const unknownText = await visibleText(page);

      expect(revokedStatus === 404, 'revoked print status ' + revokedStatus);
      expect(unknownStatus === 404, 'unknown print status ' + unknownStatus);
      expect(revokedText.replace(/[0-9]{3,}/g, 'N') === unknownText.replace(/[0-9]{3,}/g, 'N'), 'print 404 pages differ');
      expect(revokedText.indexOf(CODE) === -1, 'the 404 page leaks the real code');

      return 'both ' + revokedStatus + ' with the same text';
    });

    await check('the valid verify page points at the sheet without printing the link', async () => {
      await page.navigate('/ar/verify/' + CODE);
      expect((await httpStatus(page)) === 200, 'verify status ' + await httpStatus(page));
      const card = await cardClass(page);
      const text = await visibleText(page);
      const hrefs = await page.evaluate(`(function(){
        return Array.prototype.map.call(document.querySelectorAll('.certificate-verify-foot a'), function (a) { return a.getAttribute('href'); });
      })()`);

      expect(card.indexOf('is-valid') !== -1, 'card is ' + card);
      expect(!/https?:\/\//i.test(text), 'the verification URL is shown as text');
      expect(hrefs.some((h) => h && h.indexOf('/print') !== -1), 'no print link on a valid result: ' + hrefs.join(', '));

      return 'valid card, print link present, no visible URL';
    });

    // ------------------------------------------------------- layout and palette
    for (const width of WIDTHS) {
      await check('the sheet fits ' + width + 'px without sideways scroll', async () => {
        await page.viewport(width, 860, width <= 480);
        await page.navigate('/ar/verify/' + CODE + '/print');
        expect((await httpStatus(page)) === 200, 'sheet status ' + await httpStatus(page));
        expect(await page.waitFor('!!document.querySelector(".certificate-sheet")'), 'sheet never rendered');

        const report = await page.layout();
        const box = await page.evaluate(`(function(){
          var sheet = document.querySelector('.certificate-sheet').getBoundingClientRect();
          var qr = document.querySelector('.certificate-qr-box');
          var q = qr ? qr.getBoundingClientRect() : null;
          return {
            sheet: { w: Math.round(sheet.width), left: Math.round(sheet.left), right: Math.round(sheet.right) },
            qr: q ? { w: Math.round(q.width), right: Math.round(q.right) } : null,
            inner: (document.documentElement.clientWidth || window.innerWidth),
          };
        })()`);

        expect(report.escapeCount === 0, 'elements escape the viewport: ' + JSON.stringify(report.escapees.slice(0, 2)));
        expect(report.docScroll <= width + 1, 'document scrolls sideways (' + report.docScroll + 'px at ' + width + ')');
        expect(box.sheet.right <= box.inner + 1 && box.sheet.left >= -1, 'sheet box is ' + JSON.stringify(box.sheet) + ' at innerWidth ' + box.inner);
        expect(box.qr && box.qr.w >= 40, 'QR box missing at ' + width + 'px');
        expect(report.lowContrastCount === 0, 'sheet text below 3:1: ' + JSON.stringify(report.lowContrast.slice(0, 2)));

        return 'sheet ' + box.sheet.w + 'px, QR ' + box.qr.w + 'px, 0 escapes';
      });
    }

    await check('the sheet keeps the ivory palette in both themes', async () => {
      await page.viewport(1200, 900, false);
      await page.navigate('/ar/verify/' + CODE + '/print');
      expect(await page.waitFor('!!document.querySelector(".certificate-sheet")'), 'sheet never rendered');
      await page.theme('dark');
      const dark = await page.evaluate('getComputedStyle(document.querySelector(".certificate-sheet")).backgroundColor');
      await page.theme('light');
      const light = await page.evaluate('getComputedStyle(document.querySelector(".certificate-sheet")).backgroundColor');
      const ink = await page.evaluate('getComputedStyle(document.querySelector(".certificate-name")).color');

      expect(dark === light, 'the sheet follows the site theme: ' + dark + ' vs ' + light);
      expect(dark.indexOf('rgba(0, 0, 0, 0)') === -1, 'the sheet has no paper colour at all');
      expect(ink !== 'rgb(255, 255, 255)', 'sheet ink goes white in one theme');

      return 'paper ' + dark + ' in both themes, ink ' + ink;
    });

    await check('the sheet is a right-to-left document', async () => {
      const dir = await page.evaluate('document.querySelector(".certificate-sheet").getAttribute("dir")');
      const htmlDir = await page.evaluate('document.documentElement.getAttribute("dir")');
      expect(dir === 'rtl', 'sheet direction is ' + dir);
      expect(htmlDir === 'rtl', 'document direction is ' + htmlDir);

      return 'sheet dir=rtl, html dir=' + htmlDir;
    });
  } finally {
    await page.close();
  }

  const passed = results.filter((row) => row.ok).length;
  console.log('\n' + passed + '/' + results.length + ' browser checks passed');
  process.exit(passed === results.length ? 0 : 1);
})().catch(async (error) => {
  console.error('FAILED', error && error.message ? error.message : error);
  process.exit(1);
});
