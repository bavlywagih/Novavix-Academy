'use strict';

/**
 * Phase 21 SP6 — measured watch progress in a real browser.
 *
 * The unit and HTTP suites prove the server banks watched seconds and returns a
 * percentage; only a browser can prove what the student actually sees:
 *   - the watch line and the auto-complete rule render from the stored setting,
 *   - sidebar meters show measured watching and stay hidden for unwatched or
 *     already completed lessons,
 *   - the fill grows from the RTL inline start,
 *   - a real playback heartbeat rewrites the DOM in place — no reload, no
 *     navigation — and the auto-completion state arrives the same way,
 *   - a reload proves the client displayed exactly what the server stored,
 *   - the layout stays clean at phone and desktop widths in both themes.
 *
 * Run:
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   NV_CONFIG_FILE=<project>/config/config.test.php php tests/phase21-progress-fixture.php create
 *   node tests/phase21-progress-ui.js
 */

const fs = require('fs');
const path = require('path');
const { openPage, sleep } = require('./support/browser-session');

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8099';
const STATE = path.join(__dirname, 'storage', 'phase21-progress-fixture.json');
const QUICK = Number(process.env.QUICK || 0) === 1;
const PLAY_BUDGET_MS = Number(process.env.PLAY_BUDGET_MS || (QUICK ? 75000 : 180000));

if (!fs.existsSync(STATE)) {
  console.error('fixture json is missing; run tests/phase21-progress-fixture.php create');
  process.exit(1);
}

const FX = JSON.parse(fs.readFileSync(STATE, 'utf8'));
const results = [];
const liveSamples = [];

const playerPath = (lessonId) => '/ar/courses/' + FX.course.slug + '/lesson/' + lessonId;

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

/** Everything the student can see about watching on the current player page. */
const READ = `(function () {
  var root = document.querySelector('[data-lesson-player]');
  if (!root) return { error: 'no player root' };
  var lessonId = root.getAttribute('data-lesson-id');
  var line = root.querySelector('[data-lesson-watch-current]');
  var slot = root.querySelector('[data-lesson-watch="' + lessonId + '"]');
  var rule = line ? line.querySelector('[data-lesson-watch-rule]') : null;
  var bar = line ? line.querySelector('.lesson-watch-bar') : null;
  var video = root.querySelector('video[data-lesson-video]');
  var button = root.querySelector('[data-lesson-complete]');
  var value = slot ? slot.querySelector('.player-curriculum-watch-value') : null;
  var gauge = slot ? slot.querySelector('.player-curriculum-watch-bar') : null;
  return {
    mark: window.__p21mark || null,
    url: location.pathname,
    lessonId: lessonId,
    rootWatch: root.getAttribute('data-watch-percent'),
    autoCompleteAt: root.getAttribute('data-auto-complete-at'),
    completed: root.getAttribute('data-completed'),
    announce: (root.querySelector('[data-lesson-announce]') || {}).textContent || '',
    line: line ? {
      hidden: line.hidden,
      text: ((line.querySelector('[data-lesson-watch-text]') || {}).textContent || '').trim(),
      rule: rule ? rule.textContent.trim() : '',
      ruleHidden: rule ? rule.hidden : null,
      fillWidth: bar ? Math.round(parseFloat(getComputedStyle(bar, '::after').width) || 0) : 0,
      trackWidth: bar ? Math.round(bar.getBoundingClientRect().width) : 0,
      dir: bar ? getComputedStyle(bar).direction : null
    } : null,
    slot: slot ? {
      hidden: slot.hidden,
      value: (value ? value.textContent : '').trim(),
      now: gauge ? gauge.getAttribute('aria-valuenow') : null,
      watch: (slot.style.getPropertyValue('--watch') || '').trim()
    } : null,
    button: button ? { cls: button.className, pressed: button.getAttribute('aria-pressed'), h: Math.round(button.getBoundingClientRect().height) } : null,
    video: video ? { paused: video.paused, ended: video.ended, t: Math.round(video.currentTime * 10) / 10, d: Math.round(video.duration * 10) / 10 } : null
  };
})()`;

function percentOf(sample) {
  if (!sample || !sample.line) return -1;
  const match = /(\d+)\s*%/.exec(sample.line.text || '');
  return match ? Number(match[1]) : 0;
}

function describe(sample) {
  if (!sample) return 'no sample';
  const video = sample.video || {};
  return 'percent ' + percentOf(sample) + '%, playhead ' + video.t + '/' + video.d + 's paused=' + video.paused
    + ', completed=' + sample.completed + ', mark=' + sample.mark;
}

(async () => {
  expect(FX.lessons && FX.lessons.live, 'fixture json is incomplete');
  const page = await openPage({ base: BASE, width: 1440, height: 900 });

  try {
    await page.login(FX.emails.student, FX.password);

    // ------------------------------------------------------- server -> rendered UI
    await check('the player renders the measured percentage and the configured rule', async () => {
      await page.navigate(playerPath(FX.lessons.partial));
      await page.waitFor("document.querySelector('[data-lesson-watch-current]')", 8000);
      const state = await page.evaluate(READ);

      expect(state.line, 'the watch line is missing from the page');
      expect(state.line.hidden === false, 'a lesson with measured watching hides its watch line');
      expect(state.autoCompleteAt === '85', 'data-auto-complete-at is ' + state.autoCompleteAt + ', expected the stored 85');
      expect(/^4\d$/.test(String(state.rootWatch)), 'data-watch-percent is ' + state.rootWatch + ', expected 4x from 450/1000s');
      expect(state.line.text.indexOf('شاهدت') === 0 && state.line.text.indexOf('45') !== -1,
        'watch text is "' + state.line.text + '"');
      expect(state.line.rule.indexOf('يُكمل الدرس تلقائيًا') === 0 && state.line.rule.indexOf('85') !== -1,
        'rule text is "' + state.line.rule + '"');

      return state.line.text + ' / ' + state.line.rule;
    });

    await check('sidebar meters follow measured watching, not the playhead', async () => {
      const slots = await page.evaluate(`(function () {
        var out = {};
        Array.prototype.forEach.call(document.querySelectorAll('[data-lesson-watch]'), function (el) {
          out[el.getAttribute('data-lesson-watch')] = {
            hidden: el.hidden,
            watch: (el.style.getPropertyValue('--watch') || '').trim(),
            value: ((el.querySelector('.player-curriculum-watch-value') || {}).textContent || '').trim(),
            now: ((el.querySelector('.player-curriculum-watch-bar') || {}).getAttribute('aria-valuenow') || '')
          };
        });
        return out;
      })()`);
      const ids = FX.lessons;

      expect(slots[String(ids.partial)], 'no meter slot for the partially watched lesson');
      expect(slots[String(ids.partial)].hidden === false, 'the watched lesson hides its meter');
      expect(slots[String(ids.partial)].watch === '45%', 'meter --watch is ' + slots[String(ids.partial)].watch);
      expect(slots[String(ids.partial)].value === '45%', 'meter text is ' + slots[String(ids.partial)].value);
      expect(slots[String(ids.partial)].now === '45', 'aria-valuenow is ' + slots[String(ids.partial)].now);

      ['fresh', 'live'].forEach((key) => {
        const slot = slots[String(ids[key])];
        expect(slot, 'no meter slot rendered for ' + key);
        expect(slot.hidden === true, 'the unwatched ' + key + ' lesson shows a meter');
        expect(slot.value === '0%', 'the ' + key + ' lesson meter reads ' + slot.value);
      });

      const done = slots[String(ids.done)];
      expect(!done || done.hidden === true, 'a completed lesson still offers a watch meter (' + JSON.stringify(done) + ')');

      return 'partial 45%, fresh/live hidden, completed lesson has no meter slot';
    });

    await check('the watch fill grows from the RTL inline start', async () => {
      const geometry = await page.evaluate(`(function () {
        var bar = document.querySelector('[data-lesson-watch-current] .lesson-watch-bar');
        if (!bar) return null;
        var after = getComputedStyle(bar, '::after');
        var track = bar.getBoundingClientRect();
        return {
          dir: getComputedStyle(bar).direction,
          track: track.width,
          fill: parseFloat(after.width) || 0,
          left: parseFloat(after.left),
          right: parseFloat(after.right)
        };
      })()`);

      expect(geometry, 'no .lesson-watch-bar to measure');
      expect(geometry.dir === 'rtl', 'the meter track direction is ' + geometry.dir);
      const ratio = geometry.fill / geometry.track;
      expect(Math.abs(ratio - 0.45) < 0.03, 'the fill covers ' + ratio.toFixed(3) + ' of the track, expected ~0.45');
      expect(geometry.right === 0, 'the fill is ' + geometry.right + 'px from the right edge; in RTL it must start there');
      expect(Math.abs(geometry.left - (geometry.track - geometry.fill)) < 1.5,
        'the fill starts at ' + geometry.left + ' instead of ' + (geometry.track - geometry.fill).toFixed(1));

      return 'fill ' + Math.round(ratio * 100) + '% anchored right (right: 0, left: ' + geometry.left.toFixed(0) + 'px)';
    });

    // ------------------------------------------------------------- live playback
    await check('a real heartbeat rewrites the watch line without reloading the page', async () => {
      await page.navigate(playerPath(FX.lessons.live));
      await page.waitFor("document.querySelector('[data-lesson-player]')", 8000);
      await page.evaluate('window.__p21mark = "in-place"; true;');
      const start = await page.evaluate(READ);
      const startedUrl = start.url;

      expect(start.line && start.line.hidden === true, 'the watch line is visible before anything is watched');
      expect(start.rootWatch === '0', 'data-watch-percent starts at ' + start.rootWatch);
      expect(start.video, 'the lesson has no playable video element');
      expect(start.video.d > 20 && start.video.d < 30, 'the fixture clip reports ' + start.video.d + 's, expected ~25s');

      const run = await drive(page, (s) => s.line && !s.line.hidden && percentOf(s) > 0, PLAY_BUDGET_MS);

      expect(run.reached, 'watching the clip never produced a visible percentage (' + describe(run.last) + ')');
      expect(run.last.mark === 'in-place', 'the page reloaded: the in-page marker is gone');
      expect(run.last.url === startedUrl, 'the page navigated to ' + run.last.url);
      expect(run.last.line.text.indexOf(String(percentOf(run.last))) !== -1, 'the watch text lost its percentage');
      expect(run.last.slot && run.last.slot.hidden === false, 'the sidebar meter stayed hidden while the body line updated');
      expect(run.last.slot.value === percentOf(run.last) + '%', 'sidebar reads ' + run.last.slot.value + ' but the body reads ' + percentOf(run.last) + '%');

      return percentOf(run.last) + '% after ' + run.samples.length + ' polls, both meters agree';
    });

    await check('crossing the configured percentage completes the lesson in place', async () => {
      const run = await drive(page, (s) => s.completed === '1', PLAY_BUDGET_MS);

      expect(run.reached, 'watching the whole clip never auto-completed (' + describe(run.last) + ')');
      expect(run.last.mark === 'in-place', 'the completion arrived after a reload, not in place');
      expect(run.last.announce.indexOf('أكملت أغلب الدرس') === 0, 'announce text is "' + run.last.announce + '"');
      expect(run.last.button && /is-completed/.test(run.last.button.cls), 'the complete button did not adopt the completed state');
      expect(run.last.button && run.last.button.pressed === 'true', 'aria-pressed is ' + (run.last.button || {}).pressed);
      expect(run.last.line && run.last.line.ruleHidden === true, 'the auto-complete rule is still offered after completion');
      expect(run.last.slot && run.last.slot.hidden === true, 'the sidebar meter survives completion');

      const sidebar = await page.evaluate(`(function () {
        var link = document.querySelector('.player-curriculum-lesson[data-lesson-id="${FX.lessons.live}"]');
        return link ? { cls: link.className, state: ((link.querySelector('.player-curriculum-state') || {}).textContent || '').trim() } : null;
      })()`);
      expect(sidebar && /is-completed/.test(sidebar.cls), 'the sidebar row did not mark the lesson complete');

      return percentOf(run.last) + '% -> announced "' + run.last.announce + '"';
    });

    await check('displayed percentages only increase and stay inside the clip', async () => {
      const seen = liveSamples.map(percentOf).filter((v) => v >= 0);
      expect(seen.length > 2, 'too few samples to judge: ' + seen.length);
      let previous = -1;

      for (const value of seen) {
        expect(value >= previous, 'the percentage went backwards: ' + previous + '% then ' + value + '%');
        expect(value <= 100, 'the percentage exceeded the clip: ' + value + '%');
        previous = value;
      }

      return 'monotonic across ' + seen.length + ' samples, max ' + Math.max(...seen) + '%';
    });

    await check('a reload shows exactly what the server stored', async () => {
      await page.navigate(playerPath(FX.lessons.live));
      await page.waitFor("document.querySelector('[data-lesson-player]')", 8000);
      const after = await page.evaluate(READ);
      const stored = Number(after.rootWatch);

      expect(after.completed === '1', 'the completion did not survive a reload');
      expect(stored >= 85 && stored <= 100, 'server-rendered watch percent is ' + after.rootWatch + ' after a live completion');
      expect(after.line === null || after.line.rule === '' || after.line.ruleHidden === true,
        'a completed lesson still advertises the auto-complete rule');
      expect(!after.slot || after.slot.hidden === true, 'the completed lesson still shows a sidebar meter (' + JSON.stringify(after.slot) + ')');
      expect(Math.max(...liveSamples.map(percentOf)) <= stored,
        'the live UI showed ' + Math.max(...liveSamples.map(percentOf)) + '% but the server stored ' + stored + '%');

      return 'stored ' + stored + '%, completed=' + after.completed;
    });

    // ------------------------------------------------------------- the surrounding
    await check('the admin rule value drives the student wording on the next load', async () => {
      const admin = await openPage({ base: BASE, width: 1440, height: 900 });

      try {
        await admin.login(FX.emails.admin, FX.password);
        await admin.navigate('/ar/admin/certificates');
        await admin.waitFor('input[name="auto_complete_percent"]', 8000);
        const seeded = await admin.evaluate("document.querySelector('input[name=\"auto_complete_percent\"]').value");
        expect(seeded === '85', 'the admin field is seeded with ' + seeded + ', expected the stored 85');

        await submitPolicy(admin, '70');
        await admin.navigate('/ar/admin/certificates');
        await admin.waitFor('input[name="auto_complete_percent"]', 8000);
        const saved = await admin.evaluate("document.querySelector('input[name=\"auto_complete_percent\"]').value");
        expect(saved === '70', 'after saving the field reads ' + saved);

        await page.navigate(playerPath(FX.lessons.fresh));
        await page.waitFor("document.querySelector('[data-lesson-player]')", 8000);
        const onPlayer = await page.evaluate("document.querySelector('[data-lesson-player]').getAttribute('data-auto-complete-at')");
        expect(onPlayer === '70', 'the student page still reports ' + onPlayer + ' after the admin changed the rule to 70');

        await admin.navigate('/ar/admin/certificates');
        await admin.waitFor('input[name="auto_complete_percent"]', 8000);
        await submitPolicy(admin, '85');

        return '85 → saved 70 → student page 70 → restored 85';
      } finally {
        await admin.close();
      }
    });

    await check('guests see no watch meters and no rule promise', async () => {
      const guest = await openPage({ base: BASE, width: 1440, height: 900 });

      try {
        await guest.navigate(playerPath(FX.lessons.partial));
        await guest.waitFor("document.querySelector('[data-lesson-player]')", 8000);
        const state = await guest.evaluate(READ);

        expect(state.rootWatch === '0', 'a guest page reports watch percent ' + state.rootWatch);
        expect(state.line === null || state.line.hidden === true, 'the watch line is visible to a guest');
        const visible = await guest.evaluate("Array.prototype.filter.call(document.querySelectorAll('[data-lesson-watch]'), function (el) { return !el.hidden; }).length");
        expect(visible === 0, visible + ' watch meters are visible to a guest');

        return 'guest: 0%, no visible meters';
      } finally {
        await guest.close();
      }
    });

    const widths = QUICK ? [320, 1440] : [320, 390, 768, 1440];

    for (const width of widths) {
      await check('the watch meters keep the player layout clean at ' + width + 'px', async () => {
        await page.viewport(width, width <= 420 ? 800 : 900);
        await page.navigate(playerPath(FX.lessons.partial));
        await page.waitFor("document.querySelector('[data-lesson-watch-current]')", 8000);
        const layout = await page.layout();

        expect(layout.escapeCount === 0, layout.escapeCount + ' elements escape the viewport: ' + layout.escapees.slice(0, 3).join(' | '));
        expect(layout.docScroll <= width + 1, 'sideways scroll: ' + layout.docScroll + 'px at ' + width);
        expect(layout.lowContrastCount === 0, layout.lowContrastCount + ' low-contrast nodes: ' + layout.lowContrast.slice(0, 2).join(' | '));

        const geometry = await page.evaluate(`(function () {
          var bar = document.querySelector('[data-lesson-watch-current] .lesson-watch-bar');
          var track = bar ? bar.getBoundingClientRect() : null;
          var button = document.querySelector('[data-lesson-complete]');
          return {
            width: track ? Math.round(track.width) : 0,
            right: track ? Math.round(track.right) : 0,
            button: button ? Math.round(button.getBoundingClientRect().height) : 0
          };
        })()`);

        expect(geometry.width > 0, 'the watch meter did not render at ' + width + 'px');
        expect(geometry.right <= width, 'the meter ends at ' + geometry.right + ' in a ' + width + 'px viewport');

        if (width <= 390) {
          expect(geometry.button >= 44, 'the complete control is ' + geometry.button + 'px tall on a phone');
        }

        return 'meter ' + geometry.width + 'px, complete ' + geometry.button + 'px, soft ' + layout.softContrastCount;
      });
    }

    await check('dark theme keeps the meters legible', async () => {
      await page.viewport(1440, 900);
      await page.navigate(playerPath(FX.lessons.partial));
      await page.waitFor("document.querySelector('[data-lesson-watch-current]')", 8000);
      await page.theme('dark');
      const layout = await page.layout();
      const colors = await page.evaluate(`(function () {
        var value = document.querySelector('[data-lesson-watch="${FX.lessons.partial}"] .player-curriculum-watch-value');
        var rule = document.querySelector('[data-lesson-watch-rule]');
        return {
          value: value ? getComputedStyle(value).color : null,
          rule: rule ? getComputedStyle(rule).color : null,
          page: getComputedStyle(document.querySelector('.lesson-watch')).color
        };
      })()`);

      expect(layout.lowContrastCount === 0, layout.lowContrastCount + ' low-contrast nodes in dark: ' + layout.lowContrast.slice(0, 2).join(' | '));
      expect(colors.value && colors.rule, 'meter text has no computed colour');
      await page.theme('light');

      return 'value ' + colors.value + ', rule ' + colors.rule;
    });
  } finally {
    await page.close();
  }

  const failed = results.filter((r) => r.ok !== true);
  console.log('\n' + (results.length - failed.length) + '/' + results.length + ' checks passed');

  if (failed.length) {
    failed.forEach((f) => console.log('  FAIL ' + f.name + ' -> ' + f.detail));
  }

  process.exit(failed.length ? 1 : 0);
})().catch((error) => {
  console.error('suite crashed: ' + (error && error.stack ? error.stack : error));
  process.exit(1);
});

/** Polls the live page until the predicate holds, keeping the real clip playing. */
async function drive(page, until, budgetMs) {
  const deadline = Date.now() + budgetMs;
  const samples = [];
  let reached = false;

  while (Date.now() < deadline) {
    const sample = await page.evaluate(READ);
    samples.push(sample);
    liveSamples.push(sample);

    if (until(sample)) {
      reached = true;
      break;
    }

    await page.evaluate(`(function () {
      var video = document.querySelector('[data-lesson-player] video[data-lesson-video]');
      if (!video) return 'no-video';
      video.muted = true;
      if (video.ended || video.currentTime >= (video.duration || 0) - 0.2) video.currentTime = 0;
      var playing = video.play();
      return playing && playing.catch ? playing.then(function () { return 'playing'; }).catch(function (e) { return 'rejected:' + e.name; }) : 'playing';
    })()`);
    await sleep(2500);
  }

  return { reached, samples, last: samples[samples.length - 1] || null };
}

/** Submits the certificate policy form the way the admin screen does. */
async function submitPolicy(page, value) {
  await page.evaluate(`(function () {
    var input = document.querySelector('input[name="auto_complete_percent"]');
    input.focus();
    input.value = ${JSON.stringify(value)};
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    var form = input.closest('form');
    if (form.requestSubmit) form.requestSubmit(); else form.submit();
    return true;
  })()`);
  await sleep(1500);
}
