(function (global) {
    'use strict';

    if (global.__alcrosActionResultModule) return;
    global.__alcrosActionResultModule = true;

    var modal = null;
    var iconWrapEl = null;
    var badgeEl = null;
    var titleEl = null;
    var messageEl = null;
    var okBtn = null;
    var pendingRedirect = null;
    var autoRedirectTimer = null;
    var pendingOnClose = null;

    function readConfig() {
        var el = document.getElementById('alcros-action-result');
        if (!el) return null;
        try {
            var data = JSON.parse(el.textContent || '{}');
            if (data.type && data.message) return data;
        } catch (err) {
            return null;
        }
        return null;
    }

    function consumeConfigElement() {
        var el = document.getElementById('alcros-action-result');
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    var ICONS = {
        success: '<polyline points="20 6 9 17 4 12"></polyline>',
        error: '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>',
        warning: '<line x1="12" y1="6" x2="12" y2="13"></line><line x1="12" y1="18" x2="12.01" y2="18"></line>',
        info: '<line x1="12" y1="11" x2="12" y2="18"></line><line x1="12" y1="6" x2="12.01" y2="6"></line>'
    };

    function iconSvg(tone) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
            (ICONS[tone] || ICONS.info) + '</svg>';
    }

    function ensureModal() {
        if (modal) return modal;

        modal = document.createElement('div');
        modal.id = 'alcrosActionResultModal';
        modal.className = 'alcros-action-result-modal is-hidden';
        modal.setAttribute('role', 'alertdialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'alcrosActionResultTitle');
        modal.setAttribute('aria-describedby', 'alcrosActionResultMessage');
        modal.innerHTML =
            '<div class="alcros-action-result-modal__panel">' +
                '<button type="button" class="alcros-modal-close" id="alcrosActionResultCloseBtn" aria-label="Close">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
                '</button>' +
                '<div class="alcros-action-result-modal__hero">' +
                    '<div id="alcrosActionResultIconWrap" class="alcros-action-result-modal__icon-wrap alcros-action-result-modal__icon-wrap--success"></div>' +
                    '<p id="alcrosActionResultBadge" class="alcros-modal-badge alcros-modal-badge--success">Success</p>' +
                    '<h3 id="alcrosActionResultTitle" class="alcros-action-result-modal__title">Success</h3>' +
                    '<p id="alcrosActionResultMessage" class="alcros-action-result-modal__message"></p>' +
                '</div>' +
                '<div class="alcros-action-result-modal__actions">' +
                    '<button type="button" id="alcrosActionResultOkBtn" class="alcros-action-result-modal__btn alcros-action-result-modal__btn--success">Done</button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(modal);

        iconWrapEl = modal.querySelector('#alcrosActionResultIconWrap');
        badgeEl = modal.querySelector('#alcrosActionResultBadge');
        titleEl = modal.querySelector('#alcrosActionResultTitle');
        messageEl = modal.querySelector('#alcrosActionResultMessage');
        okBtn = modal.querySelector('#alcrosActionResultOkBtn');

        okBtn.addEventListener('click', function (e) {
            e.preventDefault();
            closeModal(true);
        });
        modal.querySelector('#alcrosActionResultCloseBtn').addEventListener('click', function (e) {
            e.preventDefault();
            closeModal(true);
        });
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal(true);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('is-open')) closeModal(true);
        });

        return modal;
    }

    function normalizeTone(type) {
        return type === 'success' || type === 'warning' || type === 'info' ? type : 'error';
    }

    // A message that asks the person to fix something ("Please enter...", "Choose...") is a form check, not a failure.
    function isFormCheck(message) {
        return /^(please|choose|select|enter|upload)\b/i.test(String(message || '').trim());
    }

    var TITLES = {
        success: 'Success',
        warning: 'Saved with a warning',
        info: 'Nothing to change',
        error: 'Something went wrong'
    };
    var BUTTONS = {
        success: 'Done',
        warning: 'OK',
        info: 'Got it',
        error: 'Try again'
    };

    function applyType(type, message) {
        var tone = normalizeTone(type);
        var formCheck = tone === 'error' && isFormCheck(message);
        iconWrapEl.className = 'alcros-action-result-modal__icon-wrap alcros-action-result-modal__icon-wrap--' + tone;
        iconWrapEl.innerHTML = '<div class="alcros-action-result-modal__icon alcros-action-result-modal__icon--' + tone + '">' + iconSvg(tone) + '</div>';
        // Restart the icon pop animation each time the popup opens.
        iconWrapEl.style.animation = 'none';
        void iconWrapEl.offsetWidth;
        iconWrapEl.style.animation = '';
        if (badgeEl) {
            badgeEl.className = 'alcros-modal-badge alcros-modal-badge--' + tone;
            badgeEl.textContent = tone;
        }
        titleEl.textContent = formCheck ? 'Please check your details' : TITLES[tone];
        okBtn.textContent = formCheck ? 'Review form' : BUTTONS[tone];
        okBtn.className = 'alcros-action-result-modal__btn alcros-action-result-modal__btn--' + tone;
    }

    function followPendingRedirect() {
        if (!pendingRedirect) return;
        var target = pendingRedirect;
        pendingRedirect = null;
        window.location.href = target;
    }

    function openModal(type, message, options) {
        options = options || {};
        ensureModal();
        if (global.AlcrosLoading && typeof global.AlcrosLoading.page === 'function') {
            global.AlcrosLoading.page(false);
        }
        applyType(type, message);
        if (options.title) titleEl.textContent = options.title;
        if (options.badge && badgeEl) badgeEl.textContent = options.badge;
        if (options.buttonLabel) okBtn.textContent = options.buttonLabel;
        messageEl.style.whiteSpace = 'pre-line';
        messageEl.textContent = message || (type === 'success' ? 'All done.' : (type === 'warning' ? 'Saved, but some notifications were not sent.' : (type === 'info' ? '' : 'Please try again.')));
        document.body.appendChild(modal);
        modal.classList.remove('is-hidden');
        modal.classList.add('is-open');
        if (okBtn) okBtn.focus();
    }

    function closeModal(allowRedirect) {
        if (!modal) return;
        modal.classList.add('is-hidden');
        modal.classList.remove('is-open');
        if (autoRedirectTimer) {
            window.clearTimeout(autoRedirectTimer);
            autoRedirectTimer = null;
        }
        var afterClose = pendingOnClose;
        pendingOnClose = null;
        if (typeof afterClose === 'function') {
            afterClose();
        }
        if (allowRedirect) followPendingRedirect();
    }

    function show(type, message, options) {
        options = options || {};
        pendingOnClose = typeof options.onClose === 'function' ? options.onClose : null;
        openModal(normalizeTone(type), message, options);
    }

    function initFromConfig() {
        var cfg = readConfig();
        consumeConfigElement();
        if (!cfg) return;
        pendingRedirect = typeof cfg.redirect === 'string' && cfg.redirect ? cfg.redirect : null;
        show(cfg.type, cfg.message, {
            title: cfg.title,
            badge: cfg.badge,
            buttonLabel: cfg.buttonLabel
        });
        if (pendingRedirect && cfg.autoRedirectMs) {
            var ms = parseInt(cfg.autoRedirectMs, 10);
            if (!isNaN(ms) && ms > 0) {
                autoRedirectTimer = window.setTimeout(function () {
                    closeModal(true);
                }, ms);
            }
        }
    }

    global.AlcrosActionResult = {
        show: show,
        close: closeModal
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initFromConfig);
    } else {
        initFromConfig();
    }

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            consumeConfigElement();
            pendingRedirect = null;
            closeModal(false);
        }
    });
})(window);
