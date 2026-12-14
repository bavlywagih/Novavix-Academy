/* ============================================================
   Novavix Academy — Phase 14 client helpers
   Header typeahead, AJAX search results, confirm dialogs and the
   lightweight analytics chart. No framework, no external calls.
   ============================================================ */

(function () {
    'use strict';

    var debounce = function (fn, wait) {
        var timer = null;
        return function () {
            var args = arguments;
            var context = this;
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                fn.apply(context, args);
            }, wait);
        };
    };

    var endpointUrl = function (form, params) {
        var endpoint = form.getAttribute('data-search-endpoint') || '';
        if (!endpoint) {
            return '';
        }
        var query = new URLSearchParams(params).toString();
        return endpoint + (query ? '?' + query : '');
    };

    var fetchJson = function (url, signal) {
        return window.fetch(url, {
            signal: signal,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json();
        });
    };

    /* ---------- Header typeahead ---------- */

    var headerForm = document.querySelector('[data-header-search]');
    if (headerForm) {
        var headerInput = headerForm.querySelector('[data-header-search-input]');
        var headerResults = headerForm.querySelector('[data-header-search-results]');
        var headerController = null;

        var hideHeaderResults = function () {
            if (headerResults) {
                headerResults.hidden = true;
                headerResults.innerHTML = '';
            }
        };

        var runHeaderSearch = function () {
            if (!headerInput || !headerResults) {
                return;
            }
            var term = headerInput.value.trim();
            if (term.length < 2) {
                hideHeaderResults();
                return;
            }

            if (headerController) {
                headerController.abort();
            }
            headerController = new AbortController();

            fetchJson(endpointUrl(headerForm, { q: term, type: 'courses' }), headerController.signal)
                .then(function (payload) {
                    var data = payload && payload.data ? payload.data : null;
                    if (!data || !data.html) {
                        hideHeaderResults();
                        return;
                    }
                    headerResults.innerHTML = data.html;
                    headerResults.hidden = false;
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    hideHeaderResults();
                });
        };

        if (headerInput) {
            headerInput.addEventListener('input', debounce(runHeaderSearch, 250));
            headerInput.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    hideHeaderResults();
                }
            });
        }

        var headerToggle = document.querySelector('[data-search-toggle]');
        var setHeaderOpen = function (open) {
            headerForm.classList.toggle('is-open', open);
            if (headerToggle) {
                headerToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
            if (open && headerInput) {
                window.setTimeout(function () { headerInput.focus(); }, 30);
            } else if (!open) {
                hideHeaderResults();
            }
        };

        if (headerToggle) {
            headerToggle.addEventListener('click', function (event) {
                event.preventDefault();
                setHeaderOpen(!headerForm.classList.contains('is-open'));
            });
        }

        document.addEventListener('click', function (event) {
            if (headerForm.contains(event.target)) {
                return;
            }
            if (headerToggle && headerToggle.contains(event.target)) {
                return;
            }
            hideHeaderResults();
            if (headerForm.classList.contains('is-open')) {
                setHeaderOpen(false);
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !headerForm.classList.contains('is-open')) {
                return;
            }
            setHeaderOpen(false);
            if (headerToggle) {
                headerToggle.focus();
            }
        });
    }

    /* ---------- Search page live results ---------- */

    var searchForm = document.querySelector('[data-search-page-form]');
    var searchResults = document.querySelector('[data-search-results]');

    if (searchForm && searchResults) {
        var searchInput = searchForm.querySelector('input[name="q"]');
        var searchController = null;
        var lastUrl = window.location.href;

        var collectSearchParams = function () {
            var params = {};
            var data = new FormData(searchForm);
            data.forEach(function (value, key) {
                if (value !== '') {
                    params[key] = value;
                }
            });
            return params;
        };

        var runSearch = function () {
            var params = collectSearchParams();
            var term = (params.q || '').trim();

            if (term === '') {
                window.location.href = searchForm.action;
                return;
            }

            if (searchController) {
                searchController.abort();
            }
            searchController = new AbortController();

            fetchJson(endpointUrl(searchForm, params), searchController.signal)
                .then(function (payload) {
                    var data = payload && payload.data ? payload.data : null;
                    if (!data || typeof data.html !== 'string') {
                        return;
                    }
                    searchResults.innerHTML = data.html;

                    var target = new URL(searchForm.action, window.location.origin);
                    Object.keys(params).forEach(function (key) {
                        target.searchParams.set(key, params[key]);
                    });
                    if (target.href !== lastUrl) {
                        lastUrl = target.href;
                        window.history.replaceState({}, '', target.href);
                    }
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    searchResults.innerHTML = '';
                });
        };

        if (searchInput) {
            searchInput.addEventListener('input', debounce(runSearch, 300));
            searchInput.addEventListener('search', function () {
                if (searchInput.value === '') {
                    window.location.href = searchForm.action;
                }
            });
        }

        searchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            runSearch();
        });
    }

    /* ---------- Confirm dialogs ---------- */

    var dialog = null;

    var ensureDialog = function () {
        if (dialog) {
            return dialog;
        }
        dialog = document.createElement('dialog');
        dialog.className = 'nv-confirm';
        dialog.innerHTML = '<form method="dialog" class="nv-confirm-inner">'
            + '<p class="nv-confirm-message"></p>'
            + '<div class="nv-confirm-actions">'
            + '<button class="btn btn-ghost btn-sm" value="cancel" type="submit" data-confirm-cancel></button>'
            + '<button class="btn btn-nv btn-sm" value="confirm" type="submit" data-confirm-ok></button>'
            + '</div></form>';
        document.body.appendChild(dialog);
        return dialog;
    };

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) {
            return;
        }
        if (form.dataset.confirmed === '1') {
            delete form.dataset.confirmed;
            return;
        }
        if (typeof document.createElement('dialog').showModal !== 'function') {
            return;
        }

        event.preventDefault();

        var box = ensureDialog();
        box.querySelector('.nv-confirm-message').textContent = form.getAttribute('data-confirm') || '';
        box.querySelector('[data-confirm-cancel]').textContent = (box.getAttribute('data-cancel') || 'إلغاء');
        box.querySelector('[data-confirm-ok]').textContent = (box.getAttribute('data-ok') || 'تأكيد');

        var cancelLabel = 'إلغاء';
        var okLabel = 'تأكيد';
        box.querySelector('[data-confirm-cancel]').textContent = cancelLabel;
        box.querySelector('[data-confirm-ok]').textContent = okLabel;

        box.returnValue = '';
        box.showModal();

        box.addEventListener('close', function onClose() {
            box.removeEventListener('close', onClose);
            if (box.returnValue === 'confirm') {
                form.dataset.confirmed = '1';
                form.requestSubmit();
            }
        });
    });

    /* ---------- Lesson bookmark toggle ---------- */

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-bookmark-form')) {
            return;
        }

        var button = form.querySelector('[data-bookmark-button]');
        var label = form.querySelector('[data-bookmark-label]');
        var status = form.querySelector('[data-bookmark-status]');
        if (!button || typeof window.fetch !== 'function') {
            return;
        }

        event.preventDefault();

        if (button.disabled) {
            return;
        }

        button.disabled = true;

        window.fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            body: new FormData(form)
        }).then(function (response) {
            return response.json().then(function (data) {
                return { ok: response.ok, data: data };
            });
        }).then(function (result) {
            var data = result.data || {};
            if (!result.ok || data.ok !== true) {
                throw new Error(data.message || 'error');
            }

            var active = data.bookmarked === true;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
            if (label) {
                label.textContent = active
                    ? button.getAttribute('data-label-remove')
                    : button.getAttribute('data-label-add');
            }
            if (status) {
                status.textContent = data.message || '';
            }
        }).catch(function (error) {
            if (status) {
                status.textContent = error && error.message ? error.message : '';
            }
        }).then(function () {
            button.disabled = false;
        });
    });

    /* ---------- Analytics chart ---------- */

    var chart = document.querySelector('[data-analytics-chart]');
    if (chart) {
        try {
            var series = JSON.parse(chart.getAttribute('data-analytics-chart') || '{}');
            var labels = series.labels || [];
            var enrollments = series.enrollments || [];
            var completions = series.completions || [];
            var max = 1;

            enrollments.forEach(function (value) { max = Math.max(max, Number(value) || 0); });
            completions.forEach(function (value) { max = Math.max(max, Number(value) || 0); });

            if (labels.length > 0) {
                var shell = document.createElement('div');
                shell.className = 'chart-shell';

                labels.forEach(function (label, index) {
                    var column = document.createElement('div');
                    column.className = 'chart-col';

                    var bars = document.createElement('div');
                    bars.className = 'chart-bars';

                    var enrollBar = document.createElement('span');
                    enrollBar.className = 'chart-bar';
                    enrollBar.style.height = Math.round(((Number(enrollments[index]) || 0) / max) * 100) + '%';
                    enrollBar.title = label + ': ' + (enrollments[index] || 0);

                    var doneBar = document.createElement('span');
                    doneBar.className = 'chart-bar chart-bar-complete';
                    doneBar.style.height = Math.round(((Number(completions[index]) || 0) / max) * 100) + '%';
                    doneBar.title = label + ': ' + (completions[index] || 0);

                    bars.appendChild(enrollBar);
                    bars.appendChild(doneBar);
                    column.appendChild(bars);

                    if (index % 2 === 0 || index === labels.length - 1) {
                        var caption = document.createElement('span');
                        caption.className = 'chart-label';
                        caption.textContent = label;
                        column.appendChild(caption);
                    }

                    shell.appendChild(column);
                });

                chart.innerHTML = '';
                chart.appendChild(shell);
            }
        } catch (error) {
            /* Leave the fallback text in place. */
        }
    }

    /* Periodic rating prompt. One dialog per visit at most, and at most once a
       week per browser; dismissing it never blocks the page. */
    var ratingDialogs = document.querySelectorAll('[data-rating-prompts] dialog[data-rating-prompt]');
    if (ratingDialogs.length) {
        var promptKey = 'nv.ratingPrompt.lastShown';
        var weekMs = 7 * 24 * 60 * 60 * 1000;
        var lastShown = 0;

        try {
            lastShown = parseInt(window.localStorage.getItem(promptKey) || '0', 10) || 0;
        } catch (error) {
            lastShown = 0;
        }

        ratingDialogs.forEach(function (dialog) {
            var dismiss = dialog.querySelectorAll('[data-rating-dismiss]');
            dismiss.forEach(function (button) {
                button.addEventListener('click', function () {
                    dialog.close();
                });
            });
        });

        if ((!lastShown || Date.now() - lastShown > weekMs) && typeof ratingDialogs[0].showModal === 'function') {
            var firstDialog = ratingDialogs[0];
            window.setTimeout(function () {
                try {
                    firstDialog.showModal();
                    window.localStorage.setItem(promptKey, String(Date.now()));
                } catch (error) {
                    /* Storage or dialog unavailable; leave the page untouched. */
                }
            }, 1400);
        }
    }

    /* ------------------------------------------------------------------ *
     * Navigation-bound forms: one submit per click (phase 21).
     *
     * This is delegated and lives in the script that loads on every page,
     * because the same forms appear on the public course page (review replies),
     * the checkout enquiry and the student dashboard. Keeping it in one owner
     * also avoids two handlers fighting over the same submit event.
     * ------------------------------------------------------------------ */
    var guardSelector = '[data-enroll-form], .checkout-request-form, .review-prompt form, [data-guard-submit]';

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!(form instanceof HTMLFormElement) || !form.matches(guardSelector)) {
            return;
        }

        /* Another handler already refused this submit. */
        if (event.defaultPrevented) {
            return;
        }

        if (form.getAttribute('data-busy') === '1') {
            event.preventDefault();
            return;
        }

        form.setAttribute('data-busy', '1');
        form.setAttribute('aria-busy', 'true');

        Array.prototype.slice.call(form.querySelectorAll('button[type="submit"]')).forEach(function (button) {
            button.disabled = true;
            button.classList.add('is-busy');
        });
    });
})();
