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
        // "Myself" (0) / "Someone else" (1) radios; required only while the chosen service allows a representative.
        var repInputs = root.querySelectorAll('[data-req-rep-toggle]');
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

        var selfOption = root.querySelector('[data-req-rep-self]');
        var otherLabel = root.querySelector('[data-req-rep-other-label]');

        function sync() {
            var service = currentService();
            var psaType = currentPsaType(service);
            var allowsRep = repServices.indexOf(service) !== -1;
            // PSA death certificate copies: only "I am an authorized representative" (no "Myself").
            var repOnly = allowsRep && service === 'request-psa-documents' && psaType === 'psa-death';
            if (repWrap) repWrap.classList.toggle('hidden', !allowsRep);
            if (selfOption) selfOption.classList.toggle('hidden', repOnly);
            if (otherLabel) {
                otherLabel.textContent = otherLabel.getAttribute(repOnly ? 'data-label-rep-only' : 'data-label-default') || otherLabel.textContent;
            }
            var rep = '0';
            repInputs.forEach(function (input) {
                input.disabled = !allowsRep || (repOnly && input.value === '0');
                if (!allowsRep) input.checked = false;
                if (repOnly) input.checked = input.value === '1';
                if (allowsRep && input.checked && input.value === '1') rep = '1';
            });
            var key = service + '|' + psaType + '|' + rep;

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
        repInputs.forEach(function (input) {
            // Browser validation (no choice yet): show the message under the choice, like the other fields.
            input.addEventListener('invalid', function () {
                var wrap = input.closest('[data-req-rep-wrap]');
                if (!wrap) return;
                var err = wrap.querySelector('.citizen-field-error');
                if (!err) {
                    err = document.createElement('p');
                    err.className = 'citizen-field-error';
                    err.setAttribute('role', 'alert');
                    wrap.appendChild(err);
                }
                err.textContent = 'Choose who this document is for (Myself or Someone else).';
                err.classList.remove('hidden');
                repInputs.forEach(function (other) {
                    other.classList.add('is-invalid');
                    other.setAttribute('aria-invalid', 'true');
                });
            });
            input.addEventListener('change', function () {
                sync();
                var wrap = input.closest('[data-req-rep-wrap]');
                var err = wrap ? wrap.querySelector('.citizen-field-error') : null;
                if (err) {
                    err.textContent = '';
                    err.classList.add('hidden');
                }
                repInputs.forEach(function (other) {
                    other.classList.remove('is-invalid');
                    other.removeAttribute('aria-invalid');
                });
            });
        });
        sync();
    }

    // Info icon on each document card and section heading: tap/click toggles the hint bubble; outside click or Escape closes it.
    function closeInfoTips(except) {
        document.querySelectorAll('.citizen-req-upload.is-info-open, .citizen-field-info.is-info-open').forEach(function (card) {
            if (card === except) return;
            card.classList.remove('is-info-open');
            var b = card.querySelector('[data-req-info]');
            if (b) b.setAttribute('aria-expanded', 'false');
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-req-info]');
        if (!btn) {
            if (!(e.target.closest && e.target.closest('.citizen-req-upload__tip'))) closeInfoTips(null);
            return;
        }
        e.preventDefault();
        var card = btn.closest('.citizen-field-info, .citizen-req-upload');
        if (!card) return;
        closeInfoTips(card);
        var open = !card.classList.contains('is-info-open');
        card.classList.toggle('is-info-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeInfoTips(null);
    });

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-req-uploads-root]').forEach(function (root) {
            if (window.AlcrosForms && typeof window.AlcrosForms.initIdUploadPreview === 'function') {
                window.AlcrosForms.initIdUploadPreview(inputIds(root));
            }
            initBookingSwitcher(root);
        });
    });
})();
