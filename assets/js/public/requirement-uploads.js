(function () {
    'use strict';

    function inputIds(scope) {
        var ids = [];
        scope.querySelectorAll('[data-req-upload-input-id]').forEach(function (card) {
            var id = card.getAttribute('data-req-upload-input-id');
            if (id) ids.push(id);
        });
        return ids;
    }

    function setGroupActive(group, active) {
        group.classList.toggle('hidden', !active);
        group.querySelectorAll('input[type="file"]').forEach(function (input) {
            input.disabled = !active;
        });
    }

    function initBookingSwitcher(root) {
        var groups = root.querySelectorAll('[data-req-group]');
        if (!groups.length) return;

        var form = root.closest('form');
        var section = root.querySelector('[data-req-uploads-section]');
        var repWrap = root.querySelector('[data-req-rep-wrap]');
        var repToggle = root.querySelector('[data-req-rep-toggle]');
        var repServices = String(root.getAttribute('data-rep-services') || '').split(',').filter(Boolean);
        var serviceSelect = form ? form.querySelector('#appointmentServiceSelect') : null;

        function currentService() {
            if (serviceSelect) return serviceSelect.value || '';
            return root.getAttribute('data-service') || '';
        }

        function currentPsaType(service) {
            if (service !== 'request-psa-documents' || !form) return '';
            var select = form.querySelector('[data-psa-type-select]');
            return select ? (select.value || '') : '';
        }

        function sync() {
            var service = currentService();
            var allowsRep = repServices.indexOf(service) !== -1;
            if (repWrap) repWrap.classList.toggle('hidden', !allowsRep);
            if (repToggle) {
                repToggle.disabled = !allowsRep;
                if (!allowsRep) repToggle.checked = false;
            }
            var rep = allowsRep && repToggle && repToggle.checked ? '1' : '0';
            var key = service + '|' + currentPsaType(service) + '|' + rep;

            var anyActive = false;
            groups.forEach(function (group) {
                var active = group.getAttribute('data-req-group') === key;
                if (active) anyActive = true;
                setGroupActive(group, active);
            });
            if (section) section.classList.toggle('hidden', !anyActive);
        }

        if (serviceSelect) serviceSelect.addEventListener('change', sync);
        if (form) {
            form.querySelectorAll('[data-psa-type-select]').forEach(function (select) {
                select.addEventListener('change', sync);
            });
        }
        if (repToggle) repToggle.addEventListener('change', sync);
        sync();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-req-uploads-root]').forEach(function (root) {
            if (window.AlcrosForms && typeof window.AlcrosForms.initIdUploadPreview === 'function') {
                window.AlcrosForms.initIdUploadPreview(inputIds(root));
            }
            initBookingSwitcher(root);
        });
    });
})();
