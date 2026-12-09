/**
 * Name fields marked data-capitalize-words: capitalize the first letter of each word while typing.
 * Only the first letter is changed; the rest is kept exactly as typed (e.g. "McArthur" stays).
 */
(function () {
    'use strict';

    function capitalizeWords(value) {
        return value.replace(/(^|[\s\-'.])(\p{Ll})/gu, function (match, sep, letter) {
            return sep + letter.toUpperCase();
        });
    }

    function apply(input) {
        var before = input.value;
        var after = capitalizeWords(before);
        if (after === before) return;
        var start = input.selectionStart;
        var end = input.selectionEnd;
        input.value = after;
        try {
            input.setSelectionRange(start, end);
        } catch (e) {}
    }

    function bind() {
        document.querySelectorAll('input[data-capitalize-words]').forEach(function (input) {
            if (input.dataset.capitalizeBound === '1') return;
            input.dataset.capitalizeBound = '1';
            input.setAttribute('autocapitalize', 'words');
            input.addEventListener('input', function () { apply(input); });
            apply(input);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
})();
