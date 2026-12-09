/**
 * Staff idle timeout: warns shortly before the server signs the user out for inactivity,
 * offers "Stay signed in", and sends the user to the login page once the session has ended.
 * The server is the source of truth; this script only asks it how much time is left.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'alcros_auth';

    function readConfig() {
        if (window.AlcrosPage && typeof AlcrosPage.readConfig === 'function') {
            return AlcrosPage.readConfig('alcros-staff-auth-sync') || {};
        }
        return {};
    }

    var cfg = readConfig();
    var idleSeconds = parseInt(cfg.sessionIdleSeconds, 10) || 0;
    if (!idleSeconds) {
        return;
    }
    var warnSeconds = parseInt(cfg.sessionWarnSeconds, 10) || 120;
    var initialRemaining = parseInt(cfg.sessionRemaining, 10);
    if (!(initialRemaining > 0)) {
        initialRemaining = idleSeconds;
    }

    var deadline = Date.now() + initialRemaining * 1000;
    var lastServerActivity = Date.now();
    var lastInteraction = 0;
    var checkTimer = null;
    var tickTimer = null;
    var modal = null;
    var countdownEl = null;
    var stayBtn = null;
    var finishing = false;

    function authToken() {
        try {
            return sessionStorage.getItem(STORAGE_KEY) || '';
        } catch (e) {
            return '';
        }
    }

    function apiUrl() {
        if (window.AlcrosPoll && typeof AlcrosPoll.buildUrl === 'function') {
            return AlcrosPoll.buildUrl('api/session.php', {});
        }
        var token = authToken();
        return 'api/session.php' + (token ? '?alcros_auth=' + encodeURIComponent(token) : '');
    }

    function csrfToken() {
        var el = document.querySelector('#alcros-staff-csrf input[name="csrf_token"]')
            || document.querySelector('input[name="csrf_token"]');
        return el && el.value ? el.value : '';
    }

    function currentPage() {
        return window.location.pathname.split('/').pop() || 'dashboard.php';
    }

    function noteInteraction() {
        if (!modal || modal.classList.contains('is-hidden')) {
            lastInteraction = Date.now();
        }
    }

    ['keydown', 'pointerdown', 'input', 'wheel', 'touchstart'].forEach(function (type) {
        document.addEventListener(type, noteInteraction, { capture: true, passive: true });
    });

    /** Ask the server how long is left. Marked automatic, so it does not count as activity. */
    function fetchStatus() {
        return fetch(apiUrl(), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json', 'X-Alcros-Background': '1' }
        }).then(function (res) {
            if (res.status === 401) {
                return { expired: true };
            }
            if (!res.ok) {
                throw new Error('http_' + res.status);
            }
            return res.json();
        });
    }

    /** Real activity: renews the session (and this tab's token). */
    function sendKeepAlive() {
        var body = new FormData();
        var csrf = csrfToken();
        if (csrf) {
            body.append('csrf_token', csrf);
        }
        var token = authToken();
        if (token) {
            body.append('alcros_auth', token);
        }
        var headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        if (csrf) {
            headers['X-CSRF-Token'] = csrf;
        }
        return fetch('api/session.php', {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: headers
        }).then(function (res) {
            if (res.status === 401 || res.status === 419) {
                return { expired: true, status: res.status };
            }
            if (!res.ok) {
                throw new Error('http_' + res.status);
            }
            return res.json();
        }).then(function (data) {
            if (data && !data.expired && data.token) {
                storeRenewedToken(data.token);
            }
            return data;
        });
    }

    function storeRenewedToken(token) {
        try {
            sessionStorage.setItem(STORAGE_KEY, token);
        } catch (e) {
            return;
        }
        document.querySelectorAll('input[name="alcros_auth"]').forEach(function (input) {
            input.value = token;
        });
        document.querySelectorAll('a[href*="alcros_auth="]').forEach(function (link) {
            try {
                var url = new URL(link.getAttribute('href'), window.location.href);
                if (url.origin !== window.location.origin) {
                    return;
                }
                url.searchParams.set('alcros_auth', token);
                link.setAttribute('href', url.href);
            } catch (e) { /* leave the link as it is */ }
        });
    }

    function setDeadline(remainingSeconds) {
        deadline = Date.now() + Math.max(0, remainingSeconds) * 1000;
    }

    function schedule() {
        if (checkTimer) {
            window.clearTimeout(checkTimer);
        }
        var wait = deadline - warnSeconds * 1000 - Date.now();
        checkTimer = window.setTimeout(check, Math.max(wait, 1000));
    }

    function retryLater() {
        if (checkTimer) {
            window.clearTimeout(checkTimer);
        }
        checkTimer = window.setTimeout(check, 15000);
    }

    function check() {
        if (finishing) {
            return;
        }
        // Typing or clicking on this page is real activity the server has not seen yet.
        if (lastInteraction > lastServerActivity) {
            sendKeepAlive().then(function (data) {
                if (data && data.expired) {
                    signedOut();
                    return;
                }
                lastServerActivity = Date.now();
                setDeadline(parseInt(data && data.remaining, 10) || idleSeconds);
                schedule();
            }).catch(retryLater);
            return;
        }

        fetchStatus().then(function (data) {
            if (!data || data.expired) {
                signedOut();
                return;
            }
            var remaining = parseInt(data.remaining, 10) || 0;
            setDeadline(remaining);
            if (remaining > warnSeconds + 5) {
                hideWarning();
                schedule();
                return;
            }
            showWarning();
        }).catch(retryLater);
    }

    function formatClock(totalSeconds) {
        var s = Math.max(0, Math.ceil(totalSeconds));
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    function buildModal() {
        modal = document.createElement('div');
        modal.className = 'alcros-confirm-modal is-hidden';
        modal.id = 'alcrosSessionTimeoutModal';
        modal.setAttribute('role', 'alertdialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'alcrosSessionTimeoutTitle');
        modal.setAttribute('aria-describedby', 'alcrosSessionTimeoutMessage');
        modal.innerHTML =
            '<div class="alcros-confirm-modal__panel">' +
                '<div class="alcros-confirm-modal__hero">' +
                    '<div class="alcros-confirm-modal__icon-wrap" aria-hidden="true">' +
                        '<div class="alcros-confirm-modal__icon">' +
                            '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>' +
                        '</div>' +
                    '</div>' +
                    '<p class="alcros-modal-badge alcros-modal-badge--warning">Session</p>' +
                    '<h3 id="alcrosSessionTimeoutTitle" class="alcros-confirm-modal__title">Are you still there?</h3>' +
                    '<p id="alcrosSessionTimeoutMessage" class="alcros-confirm-modal__message">' +
                        'For security, you will be signed out in <strong data-session-countdown>2:00</strong> because of inactivity.' +
                    '</p>' +
                '</div>' +
                '<div class="alcros-confirm-modal__actions">' +
                    '<button type="button" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--cancel" data-session-logout>Log out</button>' +
                    '<button type="button" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--ok" data-session-stay>Stay signed in</button>' +
                '</div>' +
            '</div>';
        document.body.appendChild(modal);

        countdownEl = modal.querySelector('[data-session-countdown]');
        stayBtn = modal.querySelector('[data-session-stay]');

        stayBtn.addEventListener('click', function () {
            stayBtn.disabled = true;
            sendKeepAlive().then(function (data) {
                stayBtn.disabled = false;
                if (data && data.expired) {
                    signedOut();
                    return;
                }
                lastServerActivity = Date.now();
                lastInteraction = 0;
                setDeadline(parseInt(data && data.remaining, 10) || idleSeconds);
                hideWarning();
                schedule();
            }).catch(function () {
                stayBtn.disabled = false;
            });
        });

        modal.querySelector('[data-session-logout]').addEventListener('click', function () {
            var link = document.getElementById('logoutConfirmBtn');
            window.location.href = link && link.getAttribute('href') ? link.getAttribute('href') : 'logout.php';
        });
    }

    function updateCountdown() {
        var left = (deadline - Date.now()) / 1000;
        if (countdownEl) {
            countdownEl.textContent = formatClock(left);
        }
        if (left <= 0) {
            stopTicking();
            confirmSignedOut();
        }
    }

    function stopTicking() {
        if (tickTimer) {
            window.clearInterval(tickTimer);
            tickTimer = null;
        }
    }

    function showWarning() {
        if (!modal) {
            buildModal();
        }
        if (modal.classList.contains('is-hidden')) {
            modal.classList.remove('is-hidden');
            document.body.classList.add('alcros-confirm-open');
            window.requestAnimationFrame(function () {
                if (stayBtn) {
                    stayBtn.focus();
                }
            });
        }
        stopTicking();
        updateCountdown();
        tickTimer = window.setInterval(updateCountdown, 1000);
    }

    function hideWarning() {
        stopTicking();
        if (modal && !modal.classList.contains('is-hidden')) {
            modal.classList.add('is-hidden');
            if (!document.querySelector('.alcros-confirm-modal:not(.is-hidden), #alcrosConfirmModal:not(.is-hidden)')) {
                document.body.classList.remove('alcros-confirm-open');
            }
        }
    }

    /**
     * The countdown reached zero. Leave only once the server agrees the session ended:
     * activity in another tab may have extended it.
     */
    function confirmSignedOut() {
        fetchStatus().then(function (data) {
            if (!data || data.expired) {
                signedOut();
                return;
            }
            var remaining = parseInt(data.remaining, 10) || 0;
            setDeadline(remaining);
            if (remaining > warnSeconds + 5) {
                hideWarning();
                schedule();
                return;
            }
            if (remaining > 0) {
                window.setTimeout(confirmSignedOut, (remaining + 2) * 1000);
                return;
            }
            window.setTimeout(confirmSignedOut, 2000);
        }).catch(function () {
            window.setTimeout(confirmSignedOut, 15000);
        });
    }

    function signedOut() {
        if (finishing) {
            return;
        }
        finishing = true;
        stopTicking();
        if (checkTimer) {
            window.clearTimeout(checkTimer);
        }
        if (typeof window.alcrosClearAuth === 'function') {
            window.alcrosClearAuth();
        } else {
            try { sessionStorage.removeItem(STORAGE_KEY); } catch (e) { /* ignore */ }
        }
        window.location.href = 'login.php?redirect=' + encodeURIComponent(currentPage());
    }

    // A tab hidden for a while may have missed its timer: check as soon as it is shown again.
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && !finishing && Date.now() >= deadline - warnSeconds * 1000) {
            check();
        }
    });

    schedule();
})();
