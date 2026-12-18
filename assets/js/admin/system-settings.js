(function () {
    'use strict';

    function getAdminScrollContainer() {
        var main = document.querySelector('.admin-main');
        if (!main) return null;
        return main.querySelector(':scope > .admin-header + *, :scope > header + *') || main;
    }

    function switchTab(tabId) {
        var nav = document.querySelector('.settings-tab-nav');
        var scrollEl = getAdminScrollContainer();
        var navTop = nav ? nav.getBoundingClientRect().top : null;

        document.querySelectorAll('.tab-content').forEach(function (el) { el.classList.add('hidden'); });
        document.querySelectorAll('.tab-btn').forEach(function (btn) { btn.classList.remove('active'); });
        var target = document.getElementById('tab-' + tabId);
        var btn = document.getElementById('btn-' + tabId);
        if (target) target.classList.remove('hidden');
        if (btn) btn.classList.add('active');
        var url = new URL(window.location);
        if (tabId === 'my-account') url.searchParams.delete('tab');
        else url.searchParams.set('tab', tabId);
        if (tabId !== 'admin-tools') url.searchParams.delete('admin_sub');
        window.history.replaceState({}, '', url);

        if (nav && scrollEl && navTop !== null && window.matchMedia('(min-width: 1024px)').matches) {
            requestAnimationFrame(function () {
                var nextTop = nav.getBoundingClientRect().top;
                if (Math.abs(nextTop - navTop) > 1) {
                    scrollEl.scrollTop += (nextTop - navTop);
                }
            });
        }
    }

    window.switchTab = switchTab;

    document.querySelectorAll('.tab-btn[data-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            switchTab(btn.getAttribute('data-tab'));
        });
    });

    function openModal(id) {
        document.getElementById(id).classList.remove('hidden');
        document.getElementById(id).classList.add('flex');
    }

    function closeModals() {
        document.querySelectorAll('#editStaffModal, #resetStaffModal').forEach(function (el) {
            el.classList.add('hidden');
            el.classList.remove('flex');
        });
    }

    document.querySelectorAll('.edit-staff-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editStaffId').value = btn.dataset.staffId;
            document.getElementById('editStaffFirstName').value = btn.dataset.staffFirstName || '';
            document.getElementById('editStaffMiddleName').value = btn.dataset.staffMiddleName || '';
            document.getElementById('editStaffLastName').value = btn.dataset.staffLastName || '';
            var emailInput = document.getElementById('editStaffEmail');
            emailInput.value = btn.dataset.staffEmail || '';
            emailInput.dataset.originalEmail = btn.dataset.staffEmail || '';
            emailInput.dataset.staff2svConfirmed = btn.dataset.staff2svConfirmed || '0';
            document.getElementById('editStaffRole').value = btn.dataset.staffRole;
            var checkbox = document.getElementById('editStaff2svCheckbox');
            if (checkbox) checkbox.checked = false;
            updateRecovery2svField(emailInput, document.getElementById('editStaff2svField'), checkbox);
            openModal('editStaffModal');
        });
    });

    function normalizeEmail(value) {
        return (value || '').trim().toLowerCase();
    }

    function recovery2svRequired(emailInput) {
        var current = normalizeEmail(emailInput.value);
        var original = normalizeEmail(emailInput.dataset.originalEmail || '');
        var confirmed = emailInput.dataset.staff2svConfirmed === '1' || emailInput.dataset['2svConfirmed'] === '1';
        if (current === '') return true;
        if (current !== original) return true;
        return !confirmed;
    }

    function updateRecovery2svField(emailInput, fieldEl, checkboxEl) {
        if (!emailInput || !fieldEl) return;
        var required = recovery2svRequired(emailInput);
        fieldEl.classList.toggle('hidden', !required);
        if (checkboxEl) {
            checkboxEl.required = required;
            if (!required) checkboxEl.checked = false;
        }
    }

    var profileEmail = document.getElementById('profileEmail');
    if (profileEmail) {
        var profile2svField = document.getElementById('profile2svField');
        var profileCheckbox = profile2svField ? profile2svField.querySelector('.recovery-2sv-checkbox') : null;
        profileEmail.addEventListener('input', function () {
            updateRecovery2svField(profileEmail, profile2svField, profileCheckbox);
        });
    }

    var editStaffEmail = document.getElementById('editStaffEmail');
    if (editStaffEmail) {
        editStaffEmail.addEventListener('input', function () {
            updateRecovery2svField(editStaffEmail, document.getElementById('editStaff2svField'), document.getElementById('editStaff2svCheckbox'));
        });
    }

    document.querySelectorAll('.reset-staff-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('resetStaffId').value = btn.dataset.staffId;
            document.getElementById('resetStaffLabel').textContent = btn.dataset.staffId;
            openModal('resetStaffModal');
        });
    });

    document.querySelectorAll('.staff-photo-form').forEach(function (form) {
        var input = form.querySelector('.staff-photo-input');
        var trigger = form.querySelector('.staff-photo-trigger');
        if (!input || !trigger) return;

        trigger.addEventListener('click', function () { input.click(); });
        input.addEventListener('change', function () {
            if (input.files && input.files.length > 0) form.submit();
        });
    });

    document.querySelectorAll('.close-modal').forEach(function (btn) {
        btn.addEventListener('click', closeModals);
    });

    var maintenanceToggle = document.getElementById('maintenanceModeToggle');
    var allowRequestsToggle = document.getElementById('allowPublicRequestsToggle');

    var clearDataForm = document.getElementById('clearOperationalDataForm');
    if (clearDataForm) {
        clearDataForm.addEventListener('submit', function (event) {
            var checked = clearDataForm.querySelectorAll('input[name="clear_data_types[]"]:checked');
            var errorEl = document.getElementById('clearOperationalDataError');
            if (checked.length === 0) {
                event.preventDefault();
                event.stopPropagation();
                if (errorEl) {
                    errorEl.classList.remove('hidden');
                }
                return;
            }
            if (errorEl) {
                errorEl.classList.add('hidden');
            }
        });
    }

    function bindSavedSecretPasswordField(secretInput) {
        if (!secretInput) return;

        var savedMask = secretInput.dataset.savedMask || '';
        var savedValue = secretInput.dataset.savedValue || '';

        function secretWrap() {
            return secretInput.closest('.alcros-password-wrap');
        }

        function secretToggleBtn() {
            var wrap = secretWrap();
            return wrap ? wrap.querySelector('.alcros-password-toggle') : null;
        }

        function showsSavedMask() {
            return savedMask !== '' && secretInput.value === savedMask;
        }

        function setRevealed(toggleBtn, revealed) {
            toggleBtn.classList.toggle('is-revealed', revealed);
            toggleBtn.setAttribute('aria-pressed', revealed ? 'true' : 'false');
            toggleBtn.setAttribute('aria-label', revealed ? 'Hide password' : 'Show password');
        }

        function syncSecretToggle() {
            var toggleBtn = secretToggleBtn();
            if (!toggleBtn) {
                return;
            }

            var focused = document.activeElement === secretInput;
            var revealed = toggleBtn.classList.contains('is-revealed');
            var hideToggle = savedMask !== '' && showsSavedMask() && !focused && !revealed;
            toggleBtn.hidden = hideToggle;
            toggleBtn.classList.toggle('hidden', hideToggle);
        }

        function bindSecretToggle(toggleBtn) {
            toggleBtn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });

            toggleBtn.addEventListener('click', function (e) {
                e.preventDefault();
                var revealed = toggleBtn.classList.contains('is-revealed');

                if (revealed) {
                    if (savedValue && secretInput.value === savedValue) {
                        secretInput.value = savedMask;
                        secretInput.setAttribute('type', 'password');
                    } else {
                        secretInput.setAttribute('type', 'password');
                    }
                    setRevealed(toggleBtn, false);
                    syncSecretToggle();
                    return;
                }

                if (savedValue && showsSavedMask()) {
                    secretInput.value = savedValue;
                    secretInput.setAttribute('type', 'text');
                    setRevealed(toggleBtn, true);
                    syncSecretToggle();
                    return;
                }

                secretInput.setAttribute('type', 'text');
                setRevealed(toggleBtn, true);
                syncSecretToggle();
            });
        }

        var initialToggleBtn = secretToggleBtn();
        if (initialToggleBtn) {
            var boundToggleBtn = initialToggleBtn.cloneNode(true);
            initialToggleBtn.parentNode.replaceChild(boundToggleBtn, initialToggleBtn);
            bindSecretToggle(boundToggleBtn);
        }

        secretInput.addEventListener('focus', syncSecretToggle);
        secretInput.addEventListener('blur', function (e) {
            var toggleBtn = secretToggleBtn();
            if (toggleBtn && e.relatedTarget === toggleBtn) {
                return;
            }

            window.setTimeout(function () {
                if (toggleBtn && toggleBtn.classList.contains('is-revealed')) {
                    syncSecretToggle();
                    return;
                }

                if (savedValue && secretInput.value === savedValue) {
                    secretInput.value = savedMask;
                    secretInput.setAttribute('type', 'password');
                    if (toggleBtn) {
                        setRevealed(toggleBtn, false);
                    }
                }
                syncSecretToggle();
            }, 0);
        });
        syncSecretToggle();
    }

    bindSavedSecretPasswordField(document.getElementById('smtpPassInput'));
    bindSavedSecretPasswordField(document.getElementById('iprogApiTokenInput'));
    bindSavedSecretPasswordField(document.getElementById('gdriveOAuthClientSecretInput'));

    if (allowRequestsToggle && maintenanceToggle) {
        allowRequestsToggle.addEventListener('change', function () {
            if (allowRequestsToggle.checked) {
                maintenanceToggle.checked = false;
            }
        });

        maintenanceToggle.addEventListener('change', function () {
            if (maintenanceToggle.checked) {
                allowRequestsToggle.checked = false;
            }
        });

        if (maintenanceToggle.checked && allowRequestsToggle.checked) {
            allowRequestsToggle.checked = false;
        }
    }

    document.querySelectorAll('.backup-scope-info').forEach(function (details) {
        details.addEventListener('toggle', function () {
            if (!details.open) {
                return;
            }
            document.querySelectorAll('.backup-scope-info').forEach(function (other) {
                if (other !== details) {
                    other.open = false;
                }
            });
        });
    });

    document.addEventListener('click', function (e) {
        if (e.target.closest('.backup-scope-info')) {
            return;
        }
        document.querySelectorAll('.backup-scope-info[open]').forEach(function (details) {
            details.open = false;
        });
    });
})();

/* Settings defaults: "Default" / "Customized" tag and "Reset to default" for each group of fields. */
(function () {
    'use strict';

    function norm(value) {
        return String(value == null ? '' : value)
            .replace(/\r\n?/g, '\n')
            .split('\n')
            .map(function (line) { return line.replace(/\s+$/, ''); })
            .join('\n')
            .trim();
    }

    function fieldsOf(group) {
        return Array.prototype.filter.call(group.querySelectorAll('[data-default-value]'), function (el) {
            return !el.disabled;
        });
    }

    function isCustomized(group) {
        return fieldsOf(group).some(function (el) {
            return norm(el.value) !== norm(el.getAttribute('data-default-value'));
        });
    }

    /** The tag and button that belong to this group (not to a nested group). */
    function ownTool(group, selector) {
        var found = null;
        Array.prototype.some.call(group.querySelectorAll(selector), function (el) {
            if (el.closest('[data-default-group]') === group) {
                found = el;
                return true;
            }
            return false;
        });
        return found;
    }

    function refresh(group) {
        var tag = ownTool(group, '[data-default-tag]');
        var reset = ownTool(group, '[data-default-reset]');
        var custom = isCustomized(group);
        if (tag) {
            tag.textContent = custom ? 'Customized' : 'Default';
            tag.classList.toggle('is-custom', custom);
        }
        if (reset) {
            reset.disabled = !custom;
        }
    }

    function refreshAll() {
        document.querySelectorAll('[data-default-group]').forEach(refresh);
    }

    function askReset(message) {
        if (window.AlcrosConfirm && typeof window.AlcrosConfirm.ask === 'function') {
            return Promise.resolve(window.AlcrosConfirm.ask(message));
        }
        return Promise.resolve(window.confirm(message));
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!document.querySelector('[data-default-group]')) return;
        refreshAll();

        document.addEventListener('input', function (e) {
            if (e.target && e.target.closest && e.target.closest('[data-default-group]')) {
                refreshAll();
            }
        });

        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-default-reset]');
            if (!btn) return;
            e.preventDefault();
            var group = btn.closest('[data-default-group]');
            if (!group || !isCustomized(group)) return;
            var all = group.querySelectorAll('[data-default-group]').length > 0;
            var msg = all
                ? 'Put back the built-in default for every item in this section? Your changes here will be replaced. Click Save at the bottom to apply.'
                : 'Put back the built-in default for this item? Your changes here will be replaced. Click Save at the bottom to apply.';
            askReset(msg).then(function (ok) {
                if (!ok) return;
                fieldsOf(group).forEach(function (el) {
                    el.value = el.getAttribute('data-default-value') || '';
                });
                refreshAll();
                group.classList.add('settings-default-pending');
            });
        });
    });
})();
