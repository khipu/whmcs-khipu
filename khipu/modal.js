/*
 * Payment mode "modal": opens the Khipu payment over the invoice with Khipu's
 * web client (kws.js) instead of redirecting.
 *
 * The pay form (KhipuWhmcs\PayButton) keeps working on its own: where this
 * script cannot post it, the form redirects. Once it has posted, the payment may
 * exist at Khipu, so it is never posted again on its own.
 */
(function () {
    'use strict';

    var KWS = 'https://js.khipu.com/v1/kws.js';
    // Same ceiling as the payment creation behind the form (Client::CHECKOUT_TIMEOUTS).
    var KWS_TIMEOUT = 15000;
    // Same as kws.js's own start-up watchdog, which only runs inside Khipu's native SDKs.
    var BOOT_TIMEOUT = 30000;
    // Up to two Khipu calls behind the cancel action; past this the payer moves on regardless.
    var CANCEL_TIMEOUT = 20000;
    // Above the 15 s creation plus a 15 s delete behind the form: a proxy holding the request open must not keep every button disabled.
    var CREATE_TIMEOUT = 45000;
    var kws = null;
    // The modal on screen: {khipu, root, watchdog, onBlur, onMessage}.
    var shown = null;
    // Set once the page is navigating away: nothing may free the button after that.
    var leaving = false;
    // The form whose payment is in progress: with one button per method, only one at a time.
    var paying = null;

    // Loaded on the first click: invoice views that never pay make no request to Khipu.
    function loadKws() {
        if (!kws) {
            kws = new Promise(function (resolve) {
                if (window.Khipu) {
                    resolve(true);
                    return;
                }
                var script = document.createElement('script');
                script.src = KWS;
                script.onload = function () {
                    resolve(!!window.Khipu);
                };
                script.onerror = function () {
                    resolve(false);
                };
                // A request dropped without an answer never fires either handler.
                setTimeout(function () {
                    resolve(false);
                }, KWS_TIMEOUT);
                document.head.appendChild(script);
            });
        }

        return kws;
    }

    // Rejects past CREATE_TIMEOUT; an answer arriving later is ignored.
    function createPayment(form) {
        var body = new FormData(form);
        body.append('response', 'json');
        var controller = window.AbortController ? new AbortController() : null;
        var timer;
        var deadline = new Promise(function (resolve, reject) {
            timer = setTimeout(function () {
                if (controller) {
                    controller.abort();
                }
                reject(new Error('timeout'));
            }, CREATE_TIMEOUT);
        });
        var request = fetch(form.action, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: {Accept: 'application/json'},
            signal: controller ? controller.signal : undefined
        }).then(function (response) {
            return response.json();
        });

        return Promise.race([request, deadline]).then(function (answer) {
            clearTimeout(timer);
            return answer;
        }, function (error) {
            clearTimeout(timer);
            throw error;
        });
    }

    function go(url) {
        leaving = true;
        window.location.assign(url);
    }

    function isHttps(url) {
        return 'string' === typeof url && /^https:\/\//i.test(url);
    }

    // Deletes at Khipu the payment the payer cancelled, so a retry cannot leave two payable.
    // Always resolves: answered or not, the payer moves on.
    function cancelPayment(form, paymentId) {
        var status = texts(form).status;
        var mine = showStatus(form, 'Cancelando el pago…');

        return new Promise(function (resolve) {
            var body = new FormData(form);
            body.append('action', 'cancel');
            body.append('payment_id', paymentId);
            setTimeout(resolve, CANCEL_TIMEOUT);
            fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: {Accept: 'application/json'}
            }).then(resolve, resolve);
        }).then(function () {
            // Anything written since (a back-forward restore, a later cancel or notice) owns the text by now.
            if (status.khipuText === mine) {
                showStatus(form, '');
            }
        });
    }

    function removeModal() {
        if (!shown) {
            return;
        }
        clearTimeout(shown.watchdog);
        window.removeEventListener('blur', shown.onBlur);
        window.removeEventListener('message', shown.onMessage);
        if (shown.root.parentNode) {
            shown.root.parentNode.removeChild(shown.root);
        }
        shown = null;
    }

    function closeModal() {
        if (shown && shown.khipu) {
            try {
                shown.khipu.close();
            } catch (e) {
                // Already closed: removeModal() clears what is left.
            }
        }
        removeModal();
    }

    function open(form, answer, button) {
        var root = document.createElement('div');
        var khipu = null;
        var outcome = null;
        var continueUrl = null;
        var cancelling = null;
        var used = false;
        var onBlur = function () {
            // The page loses focus to the widget's iframe: it booted and the payer is using it.
            // activeElement only points at the iframe once the blur is over.
            setTimeout(function () {
                used = used || root.contains(document.activeElement);
            }, 0);
        };
        var onMessage = function (event) {
            // With autoHeight the widget reports its height once its first screen has content.
            // The same sender check as kws.js's own: its frame's window, from its frame's origin.
            var frame = root.querySelector('#khipu-web-frame');
            if (frame && event.source === frame.contentWindow && event.origin === new URL(frame.src, window.location.href).origin
                && event.data && 'RESIZE' === event.data.type
            ) {
                used = true;
            }
        };
        // Above any fixed header of the theme, which would cover the widget's close button.
        root.style.position = 'relative';
        root.style.zIndex = '2147483000';
        document.body.appendChild(root);
        window.addEventListener('blur', onBlur);
        window.addEventListener('message', onMessage);
        shown = {khipu: null, root: root, onBlur: onBlur, onMessage: onMessage, watchdog: setTimeout(function () {
            // No result, no first screen and never touched: a widget that did not boot would keep its overlay over the page.
            // A widget that rendered its first screen (RESIZE), or that the payer used, is never taken away.
            // The heartbeat (everBeat) only comes inside Khipu's native SDKs.
            var started = used || root.contains(document.activeElement) || (khipu && true === khipu.everBeat);
            if (null === outcome && !started) {
                closeModal();
                go(answer.payment_url);
            }
        }, BOOT_TIMEOUT)};

        // Stays on the invoice, ready to pay again, once any cancel under way has answered.
        function stay() {
            var cancelled = !!cancelling;
            (cancelling || Promise.resolve()).then(function () {
                if (!leaving && shown && shown.root === root) {
                    closeModal();
                    release(form, button);
                    // Closed without a cancel: the bank may already have the payment, and paying again now could pay twice.
                    if (!cancelled) {
                        showStatus(form, 'Si ya autorizaste el pago en tu banco, espera unos minutos antes de volver a intentarlo.');
                    }
                }
            });
        }

        try {
            khipu = new window.Khipu();
            shown.khipu = khipu;
            khipu.startOperation(answer.payment_id, function (result) {
                var next = (result && result.result) || 'ERROR';
                // A result that may still turn into a payment is never undone by a later ERROR.
                if (outcome && 'ERROR' !== outcome && 'ERROR' === next) {
                    return;
                }
                outcome = next;
                if ('CONTINUE' === next && isHttps(result.continueUrl)) {
                    continueUrl = result.continueUrl;
                }
                // Only the payer's own cancel deletes: after any other close the bank may already have authorized the payment.
                // A payment left pending expires at Khipu, and a second payment of the invoice still arrives by notification.
                if ('ERROR' === next && result && 'USER_CANCELED' === result.failureReason) {
                    cancelling = cancelling || cancelPayment(form, answer.payment_id);
                    stay();
                }
            }, {
                mountElement: root,
                modal: true,
                // Only for its RESIZE messages, the sign the widget booted: in modal mode kws.js ignores the heights.
                options: {style: {primaryColor: '#8347AD'}, autoHeight: true},
                // With a closeCallback kws.js hands over the exit URL of Khipu's result screens instead of following it.
                closeCallback: function (url) {
                    if (shown && shown.root === root) {
                        clearTimeout(shown.watchdog);
                    }
                    if (leaving) {
                        return;
                    }
                    if (url) {
                        leaving = true;
                        // Leaving would cut short a cancel the payer asked for.
                        (cancelling || Promise.resolve()).then(function () {
                            // A back-forward restore meanwhile freed the page, and the payer may be paying again.
                            if (shown && shown.root === root) {
                                go(url);
                            }
                        });
                    } else if (continueUrl) {
                        // The payment goes on outside the modal, e.g. at the payer's bank.
                        go(continueUrl);
                    } else if (outcome && 'ERROR' !== outcome) {
                        // Closed after a result that may still turn into a payment: no second click.
                        go(answer.return_url);
                    } else {
                        stay();
                    }
                }
            });
        } catch (e) {
            removeModal();
            go(answer.payment_url);
        }
    }

    // Under the whole group of Khipu buttons, not between the method forms: one status and one error per group.
    // Both exist from the start, so assistive technology announces their first message.
    function texts(form) {
        var parent = form.parentNode;
        if (!parent.khipuTexts) {
            var last = form;
            for (var k = 0; k < forms.length; k++) {
                if (forms[k].parentNode === parent) {
                    last = forms[k];
                }
            }
            // A div: empty, it takes no space, and a hidden live region would not be announced.
            var status = document.createElement('div');
            status.className = 'small';
            status.setAttribute('role', 'status');
            var error = document.createElement('p');
            error.className = 'text-danger small';
            error.setAttribute('role', 'alert');
            error.hidden = true;
            parent.insertBefore(error, last.nextSibling);
            parent.insertBefore(status, error);
            parent.khipuTexts = {status: status, error: error};
        }

        return parent.khipuTexts;
    }

    function showError(form, message) {
        var error = texts(form).error;
        error.textContent = message;
        error.hidden = '' === message;
    }

    // Returns the token of this text: whoever wrote last owns it.
    function showStatus(form, message) {
        var status = texts(form).status;
        var mine = {};
        status.khipuText = mine;
        status.textContent = message;

        return mine;
    }

    // One payment at a time: every Khipu button is dimmed and disabled until it is released.
    function setBusy(form, busy) {
        if (busy) {
            paying = form;
        } else if (paying === form) {
            paying = null;
        }
        for (var k = 0; k < forms.length; k++) {
            forms[k].style.opacity = paying ? '0.5' : '';
            var buttons = forms[k].querySelectorAll('button, input[type="submit"], input[type="image"]');
            for (var b = 0; b < buttons.length; b++) {
                buttons[b].disabled = !!paying;
            }
        }
    }

    function pay(form, button) {
        if (paying) {
            return;
        }
        // Where focus goes back once a cancel frees the buttons; with no click (auto-open), the form's own button.
        button = button || form.querySelector('button, input[type="submit"], input[type="image"]');
        setBusy(form, true);
        showError(form, '');
        showStatus(form, '');
        // Loads alongside the request, but only an answer that opens the modal waits for it.
        var sdk = loadKws();

        createPayment(form).then(function (answer) {
            answer = answer || {};

            // Errors come as 200 {"error"}, so they are read first.
            if (answer.error) {
                release(form, button);
                showError(form, answer.error);
            } else if (answer.location) {
                go(answer.location);
            } else if (answer.payment_id && isHttps(answer.payment_url)) {
                sdk.then(function (loaded) {
                    if (loaded) {
                        open(form, answer, button);
                    } else {
                        // Without kws.js, pay the payment just created at Khipu rather than create another.
                        go(answer.payment_url);
                    }
                });
            } else {
                unconfirmed(form, button);
            }
        }, function () {
            // Lost, cut, too slow or not JSON: Khipu may have created the payment, so the form is not posted again.
            // A network error before the request left looks the same from here.
            unconfirmed(form, button);
        });
    }

    // Frees the buttons and puts focus back on the one the payer pressed.
    function release(form, button) {
        setBusy(form, false);
        if (button) {
            button.focus();
        }
    }

    function unconfirmed(form, button) {
        release(form, button);
        showError(form, 'No pudimos confirmar el inicio del pago. Revisa el estado de la factura antes de intentarlo de nuevo.');
    }

    function supported(form) {
        // A System URL on another host than the page would make the request cross-origin.
        // Payments only open over pages served on https.
        return window.isSecureContext && window.fetch && window.Promise && window.FormData && window.URL && form.closest
            && new URL(form.action, window.location.href).origin === window.location.origin;
    }

    function setUp(form, autoOpen) {
        if (form.khipuReady || !supported(form)) {
            return;
        }
        form.khipuReady = true;

        texts(form);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            pay(form, event.submitter);
        });

        // WHMCS's post-checkout page would submit the form after 5 s: open the modal instead, right away.
        // With one button per method the payer picks; KhipuWhmcs\PayButton already stopped the auto-submit.
        if (form.closest('#frmPayment')) {
            window.noAutoSubmit = true;
            if (autoOpen) {
                pay(form);
            }
        }
    }

    var forms = document.querySelectorAll('form[data-khipu-modal]');
    var onCheckout = document.querySelectorAll('#frmPayment form[data-khipu-modal]').length;
    for (var i = 0; i < forms.length; i++) {
        setUp(forms[i], 1 === onCheckout);
    }

    // Back from Khipu can restore this page from the back-forward cache, modal and busy button included.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }
        closeModal();
        leaving = false;
        paying = null;
        setBusy(null, false);
        for (var j = 0; j < forms.length; j++) {
            if (forms[j].khipuReady) {
                showStatus(forms[j], '');
                showError(forms[j], '');
            }
        }
    });
}());
