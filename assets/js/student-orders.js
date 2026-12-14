(function () {
    'use strict';

    function jsonFetch(url, options) {
        return fetch(url, options)
            .then(function (response) {
                return response.json().then(function (payload) {
                    return { status: response.status, payload: payload };
                }).catch(function () {
                    return { status: response.status, payload: null };
                });
            });
    }

    function attr(node, name) {
        return node ? String(node.getAttribute(name) || '') : '';
    }

    function initCheckout(form) {
        var endpoint = attr(form, 'data-endpoint');
        var couponEndpoint = attr(form, 'data-coupon-endpoint');
        var labelError = attr(form, 'data-error');
        var labelRequired = attr(form, 'data-label-required');
        var labelCouponApplied = attr(form, 'data-label-coupon-applied');
        var submit = form.querySelector('[data-checkout-submit]');
        var submitLabel = submit ? submit.textContent : '';
        var busy = false;
        var errorBox = null;

        var couponInput = form.querySelector('[data-coupon-input]');
        var couponApply = form.querySelector('[data-coupon-apply]');
        var couponRemove = form.querySelector('[data-coupon-remove]');
        var couponStatus = form.querySelector('[data-coupon-status]');
        var totalEl = form.querySelector('[data-checkout-total]')
            || document.querySelector('[data-checkout-total]');
        var discountRow = document.querySelector('[data-checkout-discount-row]');
        var discountEl = document.querySelector('[data-checkout-discount]');
        var baseRow = document.querySelector('[data-checkout-base-row]');
        var baseEl = document.querySelector('[data-checkout-base]');
        var baseTotal = attr(form, 'data-base-total');
        var labelCouponChecking = attr(form, 'data-label-coupon-checking');
        var labelCouponRemoved = attr(form, 'data-label-coupon-removed');
        var couponBusy = false;
        var appliedCode = '';

        if (endpoint === '') {
            return;
        }

        function setCouponStatus(message, isError) {
            if (!couponStatus) {
                return;
            }

            couponStatus.textContent = message;
            couponStatus.classList.toggle('is-error', !!isError);
            couponStatus.classList.toggle('is-success', message !== '' && !isError);
            couponStatus.hidden = message === '';
        }

        function setCouponTone(isError) {
            if (!couponStatus) {
                return;
            }

            couponStatus.classList.remove('is-error', 'is-success');

            if (isError) {
                couponStatus.classList.add('is-error');
            }
        }

        function showRemove(show) {
            if (couponRemove) {
                couponRemove.hidden = !show;
            }
        }

        /**
         * Back to the untouched server-rendered total. Only the server response
         * may ever set a discounted total.
         */
        function resetCouponTotals() {
            appliedCode = '';

            if (totalEl && baseTotal !== '') {
                totalEl.textContent = baseTotal;
            }

            if (discountRow) {
                discountRow.hidden = true;
            }

            if (discountEl) {
                discountEl.textContent = '';
            }

            if (baseRow) {
                baseRow.hidden = true;
            }

            showRemove(false);
        }

        function applyCoupon() {
            if (!couponEndpoint || !couponInput || couponBusy) {
                return;
            }

            var code = String(couponInput.value || '').trim();

            if (code === '') {
                resetCouponTotals();
                setCouponStatus('', false);
                return;
            }

            couponBusy = true;
            form.setAttribute('aria-busy', 'true');

            if (couponApply) {
                couponApply.disabled = true;
            }

            if (couponInput) {
                couponInput.readOnly = true;
            }

            setCouponStatus(labelCouponChecking, false);
            setCouponTone(false);

            jsonFetch(couponEndpoint, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
                .then(function (result) {
                    var payload = result.payload || {};
                    var data = payload.data || {};

                    if (result.status === 200 && payload.ok === true && data.valid === true) {
                        var finalDisplay = String(data.final_display || data.total || '');
                        var discountDisplay = String(data.discount_display || data.discount || '');
                        var originalDisplay = String(data.original_display || baseTotal);

                        if (totalEl && finalDisplay !== '') {
                            totalEl.textContent = finalDisplay;
                        }

                        if (discountRow && discountEl) {
                            discountEl.textContent = '- ' + discountDisplay;
                            discountRow.hidden = false;
                        }

                        if (baseRow && baseEl) {
                            baseEl.textContent = originalDisplay;
                            baseRow.hidden = false;
                        }

                        appliedCode = String(data.coupon_code || code);
                        showRemove(true);
                        setCouponStatus(
                            String(data.message || labelCouponApplied),
                            false
                        );
                    } else {
                        resetCouponTotals();
                        setCouponStatus(
                            (payload.error && payload.error.message) || labelError,
                            true
                        );
                    }
                })
                .catch(function () {
                    resetCouponTotals();
                    setCouponStatus(labelError, true);
                })
                .then(function () {
                    couponBusy = false;
                    form.removeAttribute('aria-busy');

                    if (couponApply) {
                        couponApply.disabled = false;
                    }

                    if (couponInput) {
                        couponInput.readOnly = false;
                    }
                });
        }

        if (couponApply) {
            couponApply.addEventListener('click', applyCoupon);
        }

        if (couponRemove) {
            couponRemove.addEventListener('click', function () {
                if (couponBusy) {
                    return;
                }

                if (couponInput) {
                    couponInput.value = '';
                }

                resetCouponTotals();
                setCouponStatus(labelCouponRemoved, false);
            });
        }

        if (couponInput) {
            couponInput.addEventListener('input', function () {
                var value = String(couponInput.value || '').trim().toUpperCase();

                if (value === '') {
                    resetCouponTotals();
                    setCouponStatus('', false);
                    return;
                }

                if (appliedCode !== '' && value !== appliedCode.toUpperCase()) {
                    resetCouponTotals();
                    setCouponStatus('', false);
                }
            });

            couponInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    applyCoupon();
                }
            });
        }

        function showError(message) {
            if (!errorBox) {
                errorBox = document.createElement('p');
                errorBox.className = 'alert-nv error checkout-form-error';
                errorBox.setAttribute('role', 'alert');

                var anchor = form.querySelector('.checkout-actions');

                if (anchor) {
                    form.insertBefore(errorBox, anchor);
                } else {
                    form.appendChild(errorBox);
                }
            }

            errorBox.textContent = message;
            errorBox.hidden = false;
        }

        function clearError() {
            if (errorBox) {
                errorBox.hidden = true;
            }
        }

        function setBusy(value) {
            busy = value;

            if (submit) {
                submit.disabled = value;
                submit.classList.toggle('is-loading', value);
            }
        }

        form.addEventListener('change', function (event) {
            if (event.target && event.target.name === 'payment_method_id') {
                clearError();
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (busy) {
                return;
            }

            clearError();

            var selected = form.querySelector('input[name="payment_method_id"]:checked');

            if (!selected) {
                showError(labelRequired);
                return;
            }

            setBusy(true);
            submitLabel = submit ? submit.textContent : submitLabel;

            jsonFetch(endpoint, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
                .then(function (result) {
                    var payload = result.payload || {};

                    if (result.status === 200 && payload.ok === true && payload.data && payload.data.redirect) {
                        window.location.href = String(payload.data.redirect);
                        return;
                    }

                    setBusy(false);
                    showError(
                        (payload.error && payload.error.message) || labelError
                    );
                })
                .catch(function () {
                    setBusy(false);
                    showError(labelError);
                });
        });
    }

    function initOrder(root) {
        var proofEndpoint = attr(root, 'data-proof-endpoint');
        var cancelEndpoint = attr(root, 'data-cancel-endpoint');
        var labelError = attr(root, 'data-label-error');
        var labelRequired = attr(root, 'data-label-required');
        var labelUploading = attr(root, 'data-label-uploading');
        var labelCanceling = attr(root, 'data-label-canceling');
        var labelUncertain = attr(root, 'data-label-uncertain');
        var labelReview = attr(root, 'data-label-review');
        var labelCancelled = attr(root, 'data-label-cancelled');
        var labelProofPending = attr(root, 'data-label-proof-pending');

        var flash = document.getElementById('student-order-flash');
        var badge = root.querySelector('[data-order-status-badge]');
        var summaryCard = root.querySelector('.order-summary-card');
        var tokenInput = root.querySelector('input[name="_token"]');
        var csrf = tokenInput ? tokenInput.value : '';

        var proofForm = document.getElementById('student-proof-form');
        var proofFile = document.getElementById('student-proof-file');
        var proofError = proofForm ? proofForm.querySelector('[data-proof-error]') : null;
        var proofSubmit = proofForm ? proofForm.querySelector('[data-proof-submit]') : null;
        var proofLabel = proofForm ? proofForm.querySelector('[data-proof-label]') : null;
        var proofList = document.getElementById('student-proof-list');
        var proofEmpty = document.getElementById('student-proof-empty');
        var proofSubmitText = proofLabel ? proofLabel.textContent : '';

        var cancelTrigger = root.querySelector('[data-order-cancel]');
        var cancelDialog = document.getElementById('student-order-cancel-dialog');
        var cancelConfirm = cancelDialog ? cancelDialog.querySelector('[data-order-cancel-confirm]') : null;
        var cancelConfirmText = cancelConfirm ? cancelConfirm.textContent : '';

        var busy = false;

        function showFlash(message, tone) {
            if (!flash) {
                return;
            }

            flash.textContent = message;
            flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok');
            flash.hidden = false;
        }

        function openDialog(dialog) {
            if (!dialog) {
                return;
            }

            if (typeof dialog.showModal === 'function') {
                if (!dialog.open) {
                    dialog.showModal();
                }
            } else {
                dialog.setAttribute('open', '');
            }
        }

        function closeDialog(dialog) {
            if (!dialog) {
                return;
            }

            if (typeof dialog.close === 'function') {
                if (dialog.open) {
                    dialog.close();
                }
            } else {
                dialog.removeAttribute('open');
            }
        }

        function setStatus(status, label) {
            root.setAttribute('data-status', status);

            if (badge) {
                badge.textContent = label;
                badge.className = 'badge-nv order-status-badge tone-' + status;
            }

            if (summaryCard) {
                summaryCard.className = summaryCard.className.replace(/\bstatus-[a-z_]+/g, '').trim();
                summaryCard.classList.add('status-' + status);
            }
        }

        function appendProof(proof) {
            if (!proof || !proof.url || !proofList) {
                return;
            }

            var item = document.createElement('li');
            item.className = 'order-proof-item';

            var link = document.createElement('a');
            link.className = 'order-proof-link';
            link.href = String(proof.url);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';

            var name = document.createElement('span');
            name.setAttribute('dir', 'auto');
            name.textContent = String(proof.name || '');
            link.appendChild(name);

            var status = document.createElement('span');
            status.className = 'badge-nv muted';
            status.textContent = labelProofPending;

            item.appendChild(link);
            item.appendChild(status);
            proofList.appendChild(item);
            proofList.hidden = false;

            if (proofEmpty) {
                proofEmpty.hidden = true;
            }
        }

        function setProofBusy(value) {
            busy = value;

            if (proofSubmit) {
                proofSubmit.disabled = value;
            }

            if (proofLabel) {
                proofLabel.textContent = value ? labelUploading : proofSubmitText;
            }
        }

        if (proofForm) {
            proofForm.addEventListener('submit', function (event) {
                event.preventDefault();

                if (busy) {
                    return;
                }

                if (proofError) {
                    proofError.textContent = '';
                    proofError.hidden = true;
                }

                if (!proofFile || !proofFile.files || proofFile.files.length === 0) {
                    if (proofError) {
                        proofError.textContent = labelRequired;
                        proofError.hidden = false;
                    }

                    return;
                }

                setProofBusy(true);

                jsonFetch(proofEndpoint, {
                    method: 'POST',
                    body: new FormData(proofForm),
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                    .then(function (result) {
                        setProofBusy(false);

                        var payload = result.payload || {};

                        if (result.status === 200 && payload.ok === true) {
                            var data = payload.data || {};
                            setStatus(String(data.status || 'payment_submitted'), labelReview);
                            appendProof(data.proof);
                            showFlash(String(data.message || ''), 'ok');
                            proofForm.reset();
                            return;
                        }

                        if (proofError) {
                            proofError.textContent = (payload.error && payload.error.message) || labelError;
                            proofError.hidden = false;
                        }
                    })
                    .catch(function () {
                        setProofBusy(false);

                        if (proofError) {
                            proofError.textContent = labelUncertain;
                            proofError.hidden = false;
                        }
                    });
            });
        }

        if (cancelTrigger) {
            cancelTrigger.addEventListener('click', function () {
                if (!busy) {
                    openDialog(cancelDialog);
                }
            });
        }

        if (cancelDialog) {
            cancelDialog.addEventListener('click', function (event) {
                if (event.target.closest('[data-order-cancel-close]')) {
                    closeDialog(cancelDialog);
                }
            });
        }

        if (cancelConfirm) {
            cancelConfirm.addEventListener('click', function () {
                if (busy) {
                    return;
                }

                busy = true;
                cancelConfirm.disabled = true;
                cancelConfirm.textContent = labelCanceling;

                var body = new FormData();
                body.append('_token', csrf);

                jsonFetch(cancelEndpoint, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                    .then(function (result) {
                        busy = false;
                        cancelConfirm.disabled = false;
                        cancelConfirm.textContent = cancelConfirmText;

                        closeDialog(cancelDialog);

                        var payload = result.payload || {};

                        if (result.status === 200 && payload.ok === true) {
                            var data = payload.data || {};
                            setStatus(String(data.status || 'cancelled'), labelCancelled);
                            showFlash(String(data.message || ''), 'ok');

                            if (cancelTrigger) {
                                cancelTrigger.remove();
                            }

                            if (proofForm) {
                                proofForm.remove();
                                proofForm = null;
                            }

                            return;
                        }

                        showFlash((payload.error && payload.error.message) || labelError, 'error');
                    })
                    .catch(function () {
                        busy = false;
                        cancelConfirm.disabled = false;
                        closeDialog(cancelDialog);
                        showFlash(labelUncertain, 'error');
                    });
            });
        }

        var mockEndpoint = attr(root, 'data-mock-endpoint');

        if (mockEndpoint !== '') {
            root.addEventListener('click', function (event) {
                var trigger = event.target.closest('[data-mock-pay]');

                if (!trigger || busy) {
                    return;
                }

                busy = true;
                trigger.disabled = true;

                var body = new FormData();
                body.append('_token', csrf);
                body.append('status', String(trigger.getAttribute('data-status') || 'paid'));

                jsonFetch(mockEndpoint, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                }).then(function (result) {
                    var payload = result.payload || {};

                    if (result.status === 200 && payload.ok === true) {
                        showFlash(String((payload.data && payload.data.message) || ''), 'ok');
                        window.setTimeout(function () { window.location.reload(); }, 500);
                        return;
                    }

                    busy = false;
                    trigger.disabled = false;
                    showFlash((payload.error && payload.error.message) || labelError, 'error');
                }).catch(function () {
                    busy = false;
                    trigger.disabled = false;
                    showFlash(labelUncertain, 'error');
                });
            });
        }
    }

    var checkoutForm = document.getElementById('student-checkout-form');

    if (checkoutForm) {
        initCheckout(checkoutForm);
    }

    var orderRoot = document.getElementById('student-order');

    if (orderRoot) {
        initOrder(orderRoot);
    }
})();
