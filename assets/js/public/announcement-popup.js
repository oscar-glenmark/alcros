/**
 * "Updated Announcement" pop-up - shown once per announcement version.
 * Waits for the maintenance notice and the first-visit privacy consent so pop-ups never stack.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'alcros_announcement_seen';
    var overlay = document.getElementById('alcros-announcement-overlay');
    if (!overlay) return;

    var version = overlay.getAttribute('data-version') || '';
    var ackBtn = document.getElementById('alcros-announcement-ack');
    var closeBtn = document.getElementById('alcros-announcement-close');
    var isVisible = false;

    function alreadySeen() {
        try {
            return localStorage.getItem(STORAGE_KEY) === version;
        } catch (e) {
            return false;
        }
    }

    function markSeen() {
        try {
            localStorage.setItem(STORAGE_KEY, version);
        } catch (e) {}
    }

    function openModal() {
        overlay.classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
        requestAnimationFrame(function () {
            overlay.classList.add('is-open');
        });
        isVisible = true;
        if (ackBtn) ackBtn.focus();
    }

    function closeModal() {
        if (!isVisible) return;
        markSeen();
        overlay.classList.remove('is-open');
        isVisible = false;
        window.setTimeout(function () {
            overlay.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
        }, 250);
    }

    if (ackBtn) ackBtn.addEventListener('click', closeModal);
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    overlay.addEventListener('click', function (e) {
        if (e.target === overlay) closeModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && isVisible) closeModal();
    });

    if (alreadySeen()) {
        overlay.remove();
        return;
    }

    function privacyConsentOpen() {
        var privacy = document.getElementById('alcros-privacy-overlay');
        return !!privacy && !privacy.classList.contains('hidden');
    }

    // Show after the privacy consent (if it is open), otherwise right away.
    function showWhenClear() {
        window.setTimeout(function () {
            if (privacyConsentOpen()) {
                document.addEventListener('alcros:privacy-accepted', function () {
                    window.setTimeout(openModal, 350);
                }, { once: true });
                return;
            }
            openModal();
        }, 400);
    }

    if (document.getElementById('alcros-maintenance-overlay')) {
        document.addEventListener('alcros:maintenance-acknowledged', showWhenClear, { once: true });
    } else {
        showWhenClear();
    }
})();
