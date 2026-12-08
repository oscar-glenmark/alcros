/**
 * Elements marked data-stop-propagation keep clicks to themselves (e.g. row checkboxes and action
 * buttons inside clickable table rows). Replaces inline onclick="event.stopPropagation()", which the
 * Content-Security-Policy blocks. Also binds elements added to the page later (live table updates).
 */
(function () {
    'use strict';

    var SELECTOR = '[data-stop-propagation]';

    function stop(e) {
        e.stopPropagation();
    }

    function bind(el) {
        if (!el || el.__alcrosStopPropagation) return;
        el.__alcrosStopPropagation = true;
        el.addEventListener('click', stop);
    }

    function bindWithin(root) {
        if (!root || root.nodeType !== 1) return;
        if (root.matches && root.matches(SELECTOR)) bind(root);
        if (root.querySelectorAll) root.querySelectorAll(SELECTOR).forEach(bind);
    }

    function init() {
        bindWithin(document.body);
        if (typeof MutationObserver === 'undefined') return;
        new MutationObserver(function (mutations) {
            mutations.forEach(function (m) {
                m.addedNodes.forEach(bindWithin);
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
