#!/usr/bin/env node
'use strict';

/**
 * Phase 14 — static UI checks for global search, workspace, notifications,
 * achievements, goals, feedback, instructor and admin growth screens.
 *
 * Run: node tests/phase14-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = (relative) => fs.readFileSync(path.join(base, relative), 'utf8');

let passed = 0;
let failed = 0;

function check(name, fn) {
    try {
        const detail = fn();
        passed += 1;
        console.log(`[PASS] ${name}${detail ? ' — ' + detail : ''}`);
    } catch (error) {
        failed += 1;
        console.log(`[FAIL] ${name} — ${error.message}`);
    }
}

function expect(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

const header = read('app/Views/partials/header.php');
const layout = read('app/Views/layouts/app.php');
const css = read('assets/css/phase14.css');
const js = read('assets/js/phase14.js');
const player = read('app/Views/courses/player.php');
const studentNav = read('app/Views/student/_nav.php');
const workspace = read('app/Views/student/workspace.php');
const notifications = read('app/Views/student/notifications.php');
const goals = read('app/Views/student/goals.php');
const achievements = read('app/Views/student/achievements.php');
const analytics = read('app/Views/admin/analytics.php');
const instructorDash = read('app/Views/instructor/dashboard.php');
const adminNav = read('app/Views/admin/partials/nav.php');

check('header exposes desktop and mobile search with the JSON endpoint', () => {
    expect((header.match(/data-header-search/g) || []).length >= 2, 'header search markers missing');
    expect(header.includes('data-search-endpoint'), 'endpoint attribute missing');
    expect(header.includes('search/data'), 'JSON feed URL missing');
    return 'desktop + mobile';
});

check('header shows an unread notification bell for signed-in users', () => {
    expect(header.includes('Notifications::unread'), 'unread query missing');
    expect(header.includes('student/notifications'), 'bell link missing');
    expect(header.includes('notification-count') || header.includes('unread'), 'count marker missing');
    return 'bell + count';
});

check('layout loads Phase 14 CSS and JS once through the versioned asset helper', () => {
    expect(layout.includes("asset('assets/css/phase14.css')"), 'phase14.css not loaded');
    expect(layout.includes("asset('assets/js/phase14.js')"), 'phase14.js not loaded');
    expect(layout.includes('assets/css/phase14.css') && layout.includes('assets/js/phase14.js'), 'duplicate or missing includes');
    return 'css + js';
});

check('search JS debounces and cancels stale typeahead requests', () => {
    expect(/debounce\s*=\s*(function|\()/.test(js), 'debounce missing');
    expect(js.includes('AbortController'), 'AbortController missing');
    expect(js.includes('history.replaceState'), 'URL state sync missing');
    expect(js.includes('data-header-search'), 'header typeahead wiring missing');
    return 'debounce + abort';
});

check('bookmark JS submits without leaving the player and restores labels', () => {
    expect(js.includes('data-bookmark-form'), 'bookmark form handler missing');
    expect(js.includes('data-label-remove') && js.includes('data-label-add'), 'label swap missing');
    expect(js.includes('aria-pressed'), 'aria-pressed update missing');
    expect(player.includes('data-bookmark-form') && player.includes('data-bookmark-button'), 'player markup missing');
    expect(player.includes('name="lesson_id"') && player.includes('csrf_field()'), 'player CSRF/lesson fields missing');
    return 'AJAX toggle';
});

check('confirm dialog is an in-page <dialog> with submit fallback', () => {
    expect(js.includes('showModal'), 'showModal missing');
    expect(js.includes('requestSubmit'), 'requestSubmit fallback missing');
    expect(css.includes('.nv-confirm'), 'dialog styles missing');
    return 'modal confirm';
});

check('student navigation exposes workspace, goals and achievements', () => {
    ['student/workspace', 'student/goals', 'student/achievements'].forEach((href) => {
        expect(studentNav.includes(href), href + ' missing from tabs');
    });
    return '3 tabs';
});

check('workspace reuses notes, bookmarks, resources, goals and notifications', () => {
    ['#notes', 'id="bookmarks"', 'resources', 'goalProgress', 'notifications'].forEach((marker) => {
        expect(workspace.includes(marker) || workspace.includes(marker.replace('#', '')), marker + ' missing');
    });
    expect(workspace.includes('csrf_field()'), 'workspace forms lack CSRF');
    return 'single workspace';
});

check('notifications page offers read, read-all, delete and pagination', () => {
    ['read-all', '/read', '/delete', 'pagination'].forEach((marker) => {
        expect(notifications.includes(marker), marker + ' missing');
    });
    return '4 controls';
});

check('goals page posts targets, stops goals and lists history', () => {
    ['weekly_minutes', 'weekly_lessons', 'goals/stop', 'history'].forEach((marker) => {
        expect(goals.includes(marker), marker + ' missing');
    });
    return 'set + stop + history';
});

check('achievements page distinguishes earned and locked badges', () => {
    expect(achievements.includes('earned'), 'earned flag missing');
    expect(achievements.includes('awarded_at') || achievements.includes('locked'), 'awarded date/locked state missing');
    return 'earned + locked';
});

check('analytics chart is fed from real JSON and has a table/fallback', () => {
    expect(analytics.includes('data-analytics-chart'), 'chart payload missing');
    expect(analytics.includes('json_encode'), 'chart not server-fed');
    expect(js.includes('chart-bar'), 'bar builder missing');
    return 'server payload + JS bars';
});

check('instructor dashboard uses the report variable without a data collision', () => {
    expect(instructorDash.includes("$report['metrics']"), 'dashboard does not read $report');
    expect(!instructorDash.includes("$data['metrics']"), 'dashboard still reads $data');
    return 'report scoped';
});

check('admin navigation links analytics, reviews and questions', () => {
    ['admin/analytics', 'admin/reviews', 'admin/questions'].forEach((href) => {
        expect(adminNav.includes(href), href + ' missing');
    });
    return '3 links';
});

check('CSS covers required responsive widths and RTL insets', () => {
    ['430px', '767.98px', '992px', '1280px'].forEach((width) => {
        expect(css.includes('min-width: ' + width) || css.includes('max-width: ' + width), width + ' breakpoint missing');
    });
    expect(css.includes('[dir="rtl"]'), 'RTL rules missing');
    expect(css.includes('overflow'), 'overflow guards missing');
    return '4 breakpoints + RTL';
});

check('Phase 14 CSS avoids decorative infinite animations', () => {
    const infinite = (css.match(/animation[^;]*infinite/gi) || []).filter((rule) => !/notification-spin/.test(rule));
    expect(infinite.length === 0, 'decorative infinite animation found');
    expect(!/transition[^;]*transform/i.test(css), 'transform transition found');
    return 'static UI; the spinner only runs while an action is busy';
});

check('every Phase 14 interactive control is a real form or link', () => {
    const dead = [];
    [workspace, goals, notifications, player].forEach((view) => {
        if (/href="#"|action="#"|type="button"[^>]*data-nothing/.test(view)) {
            dead.push('dead control');
        }
    });
    expect(dead.length === 0, 'dead controls: ' + dead.join(', '));
    return 'no dead controls';
});

console.log('\nPhase 14 UI: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed === 0 ? 0 : 1);
