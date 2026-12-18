(function (global) {
    'use strict';

    if (global.__alcrosConfirmModule) return;
    global.__alcrosConfirmModule = true;

    var modal = null;
    var messageEl = null;
    var pendingResolve = null;
    var pendingInputResolve = null;
    var pendingForm = null;
    var pendingSubmitter = null;
    var hiddenReviewModals = [];
    var inputWrapEl = null;
    var inputFieldEl = null;
    var inputTextEl = null;
    var inputSelectEl = null;
    var inputErrorEl = null;
    var okBtnEl = null;
    var inputRequired = false;
    // Choice list with an extra optional note: resolves { reason, note } instead of a string.
    var inputNoteMode = false;
    var noteLabelEl = null;
    var titleEl = null;
    var iconWrapEl = null;

    var ICON_QUESTION = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round"><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>';
    var ICON_TRASH = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>';

    // "Delete this record? This can't be undone." -> title "Delete this record?", message "This can't be undone."
    function splitMessage(message) {
        var text = String(message || '').trim();
        if (text === '') return { title: 'Are you sure?', body: '' };
        var q = text.indexOf('?');
        if (q === -1) return { title: 'Please confirm', body: text };
        return { title: text.slice(0, q + 1).trim(), body: text.slice(q + 1).trim() };
    }

    function dangerVerb(message) {
        var m = String(message || '').match(/\b(delete|remove|clear|purge|reject)\b/i);
        return m ? m[1].toLowerCase() : '';
    }

    function hiddenValue(form, name) {
        var el = form.querySelector('[name="' + name + '"]');
        return el ? String(el.value || '').trim() : '';
    }

    function submitterText(submitter) {
        if (!submitter) return '';
        return String(submitter.textContent || submitter.value || '').replace(/\s+/g, ' ').trim();
    }

    function formMethod(form) {
        return String(form.getAttribute('method') || 'get').toLowerCase();
    }

    function queueActionValue(form, submitter) {
        if (submitter && submitter.name === 'action') {
            return String(submitter.value || '').trim().toLowerCase();
        }
        return hiddenValue(form, 'action').toLowerCase();
    }

    function isQueueForm(form, submitter) {
        if (form.classList.contains('kiosk-form')) return true;
        if (document.body && document.body.dataset.realtime === 'queue') return true;

        var action = queueActionValue(form, submitter);
        if (!action) return false;

        var queueActions = ['next', 'call_again', 'serve', 'complete', 'skip', 'no_show'];
        if (queueActions.indexOf(action) === -1) return false;
        if (form.querySelector('[name="ticket_id"]')) return true;
        if (form.querySelector('[name="purpose"]') && !form.querySelector('[name="step"]')) return true;

        return false;
    }

    function shouldSkipForm(form, submitter) {
        if (form.dataset.noConfirm !== undefined) return true;
        if (form.dataset.alcrosConfirmed === '1') {
            delete form.dataset.alcrosConfirmed;
            return true;
        }
        if (submitter && submitter.dataset.noConfirm !== undefined) return true;
        if (formMethod(form) === 'get') return true;
        if (submitter && submitter.name === 'action' && submitter.value === 'back') return true;
        if (isQueueForm(form, submitter)) return true;

        var actionPath = String(form.getAttribute('action') || '').toLowerCase();
        if (/login\.php|forgot_password\.php/.test(actionPath)) return true;
        if (form.id === 'loginForm' || form.id === 'forgotPasswordForm') return true;
        if (form.id === 'requestStartForm' || form.id === 'identificationForm' || form.id === 'requirementsForm' || form.id === 'requestScheduleForm') return true;
        if (form.id === 'bookAppointmentForm') return true;

        if (form.id === 'entryForm') {
            var entryActionEl = form.querySelector('#entryAction') || form.querySelector('[name="action"]');
            var entryAction = entryActionEl ? String(entryActionEl.value || '').trim().toLowerCase() : '';
            if (entryAction === 'update') {
                return true;
            }
        }

        return false;
    }

    function resolveSubmitter(form, submitter) {
        if (submitter && submitter instanceof HTMLElement) return submitter;
        return form.querySelector('button[type="submit"]:focus, input[type="submit"]:focus')
            || form.querySelector('button[type="submit"], input[type="submit"]');
    }

    function inferMessage(form, submitter) {
        if (submitter && submitter.dataset.confirm) return submitter.dataset.confirm;
        if (form.dataset.confirm) return form.dataset.confirm;

        if (form.querySelector('[name="delete_request"]')) {
            return 'Delete this completed request? This cannot be undone.';
        }
        if (form.querySelector('[name="delete_appointment"]')) {
            return 'Move this completed appointment to recently deleted?';
        }

        var settingsAction = hiddenValue(form, 'settings_action');
        if (settingsAction) {
            var settingsMessages = {
                update_profile: 'Save your profile changes?',
                change_password: 'Change your password?',
                add_staff: 'Add this staff member?',
                update_staff: 'Save staff account changes?',
                reset_staff_password: 'Reset this staff member\'s password?',
                upload_staff_photo: 'Upload this profile photo?',
                remove_staff_photo: 'Remove profile photo for this account?',
                remove_staff: 'Remove this staff account permanently?',
                save_settings: 'Save system settings?',
                clear_old_logs: 'Delete old activity logs permanently?',
                clear_data: 'Permanently delete the selected operational data? This cannot be undone.'
            };
            if (settingsMessages[settingsAction]) {
                return settingsMessages[settingsAction];
            }
        }

        var queueAction = queueActionValue(form, submitter);

        if (queueAction === 'import_csv') {
            return 'Import records from this CSV file?';
        }
        if (queueAction === 'create') {
            return 'Add this civil record?';
        }
        if (queueAction === 'update') {
            return 'Save changes to this record?';
        }

        if (form.querySelector('select[name="status"]')) {
            var select = form.querySelector('select[name="status"]');
            if (select && select.value) {
                var label = select.options[select.selectedIndex].text.replace(/\s+/g, ' ').trim();
                return 'Save status as "' + label + '"?';
            }
        }

        if (submitter && submitter.name === 'action' && submitter.value === 'next') {
            if (form.id === 'identificationForm' || form.id === 'requirementsForm') {
                return 'Continue to the next step?';
            }
            if (submitter.hasAttribute('data-appointment-submit')) {
                return 'Submit this document request?';
            }
        }

        if (form.id === 'bookAppointmentForm') {
            return 'Book this appointment?';
        }

        var text = submitterText(submitter).toLowerCase();
        if (/delete|remove|clear|reset password/.test(text)) {
            return (submitterText(submitter) || 'Are you sure') + '? This cannot be undone.';
        }
        if (/save|update|submit|book|add|import|apply|send|continue|sign in|signing in/.test(text)) {
            return submitterText(submitter) + '?';
        }

        return 'Are you sure you want to continue?';
    }

    function hideReviewModalsForConfirm() {
        hiddenReviewModals = [];
        document.querySelectorAll('.manage-request-modal:not(.hidden):not(.is-hidden)').forEach(function (el) {
            hiddenReviewModals.push(el);
            el.classList.add('hidden');
            el.setAttribute('data-alcros-hidden-for-confirm', '1');
        });
    }

    function restoreReviewModalsAfterConfirm() {
        hiddenReviewModals.forEach(function (el) {
            if (el.getAttribute('data-alcros-hidden-for-confirm') === '1') {
                el.classList.remove('hidden');
                el.removeAttribute('data-alcros-hidden-for-confirm');
            }
        });
        hiddenReviewModals = [];
    }

    function ensureModal() {
        if (modal) return modal;

        modal = document.createElement('div');
        modal.id = 'alcrosConfirmModal';
        modal.className = 'alcros-confirm-modal is-hidden';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'alcrosConfirmTitle');
        modal.innerHTML =
            '<div class="alcros-confirm-modal__panel">' +
                '<button type="button" class="alcros-modal-close" id="alcrosConfirmCloseBtn" aria-label="Close">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
                '</button>' +
                '<div class="alcros-confirm-modal__hero">' +
                    '<div class="alcros-confirm-modal__icon-wrap" id="alcrosConfirmIconWrap" aria-hidden="true"></div>' +
                    '<p class="alcros-modal-badge alcros-modal-badge--confirm">Confirmation</p>' +
                    '<h3 id="alcrosConfirmTitle" class="alcros-confirm-modal__title">Are you sure?</h3>' +
                    '<p id="alcrosConfirmMessage" class="alcros-confirm-modal__message"></p>' +
                    '<div id="alcrosConfirmInputWrap" class="alcros-confirm-modal__input-wrap hidden">' +
                        '<label id="alcrosConfirmInputLabel" class="alcros-confirm-modal__input-label" for="alcrosConfirmInputField">Reason</label>' +
                        '<select id="alcrosConfirmInputSelect" class="alcros-confirm-modal__input alcros-confirm-modal__select hidden"></select>' +
                        '<label id="alcrosConfirmNoteLabel" class="alcros-confirm-modal__input-label alcros-confirm-modal__note-label hidden" for="alcrosConfirmInputField">Note</label>' +
                        '<textarea id="alcrosConfirmInputField" class="alcros-confirm-modal__input" rows="3" maxlength="2000"></textarea>' +
                        '<p id="alcrosConfirmInputError" class="alcros-confirm-modal__input-error hidden" role="alert"></p>' +
                    '</div>' +
                '</div>' +
                '<div class="alcros-confirm-modal__actions">' +
                    '<button type="button" id="alcrosConfirmCancelBtn" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--cancel">Cancel</button>' +
                    '<button type="button" id="alcrosConfirmOkBtn" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--ok">Confirm</button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(modal);

        messageEl = modal.querySelector('#alcrosConfirmMessage');
        titleEl = modal.querySelector('#alcrosConfirmTitle');
        iconWrapEl = modal.querySelector('#alcrosConfirmIconWrap');
        okBtnEl = modal.querySelector('#alcrosConfirmOkBtn');
        var cancelBtn = modal.querySelector('#alcrosConfirmCancelBtn');
        var closeBtn = modal.querySelector('#alcrosConfirmCloseBtn');
        var panel = modal.querySelector('.alcros-confirm-modal__panel');
        inputWrapEl = modal.querySelector('#alcrosConfirmInputWrap');
        inputFieldEl = modal.querySelector('#alcrosConfirmInputField');
        inputTextEl = inputFieldEl;
        inputSelectEl = modal.querySelector('#alcrosConfirmInputSelect');
        inputErrorEl = modal.querySelector('#alcrosConfirmInputError');
        var inputLabelEl = modal.querySelector('#alcrosConfirmInputLabel');
        noteLabelEl = modal.querySelector('#alcrosConfirmNoteLabel');

        function onInputChange() {
            if (inputErrorEl) {
                inputErrorEl.classList.add('hidden');
                inputErrorEl.textContent = '';
            }
            syncInputOkButton();
        }
        if (inputTextEl) {
            inputTextEl.addEventListener('input', onInputChange);
        }
        if (inputSelectEl) {
            inputSelectEl.addEventListener('change', onInputChange);
        }

        okBtnEl.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (pendingInputResolve) {
                var value = inputFieldEl ? String(inputFieldEl.value || '').trim() : '';
                if (inputRequired && value === '') {
                    if (inputErrorEl) {
                        inputErrorEl.textContent = inputFieldEl === inputSelectEl
                            ? 'Please choose a reason before continuing.'
                            : 'Please enter a reason before continuing.';
                        inputErrorEl.classList.remove('hidden');
                    }
                    if (inputFieldEl) {
                        inputFieldEl.focus();
                    }
                    return;
                }
                if (inputNoteMode) {
                    var noteText = inputTextEl ? String(inputTextEl.value || '').trim() : '';
                    closeInputModal({ reason: value, note: noteText });
                    return;
                }
                closeInputModal(value);
                return;
            }
            closeModal(true);
        });
        cancelBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (pendingInputResolve) {
                closeInputModal(null);
                return;
            }
            closeModal(false);
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (pendingInputResolve) {
                    closeInputModal(null);
                    return;
                }
                closeModal(false);
            });
        }
        if (panel) {
            panel.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        }
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal(false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('is-open')) {
                if (pendingInputResolve) {
                    closeInputModal(null);
                    return;
                }
                closeModal(false);
            }
        });

        if (inputLabelEl) {
            modal._inputLabelEl = inputLabelEl;
        }

        return modal;
    }

    function syncInputOkButton() {
        if (!okBtnEl || !inputRequired || !inputFieldEl) {
            return;
        }
        var value = String(inputFieldEl.value || '').trim();
        okBtnEl.disabled = value === '';
    }

    function resetInputArea() {
        inputRequired = false;
        inputNoteMode = false;
        if (noteLabelEl) {
            noteLabelEl.classList.add('hidden');
        }
        if (inputTextEl) {
            inputTextEl.value = '';
            inputTextEl.setAttribute('maxlength', '2000');
            inputTextEl.removeAttribute('placeholder');
        }
        if (inputWrapEl) {
            inputWrapEl.classList.add('hidden');
        }
        if (inputSelectEl) {
            inputSelectEl.classList.add('hidden');
            inputSelectEl.innerHTML = '';
        }
        if (inputTextEl) {
            inputTextEl.classList.remove('hidden');
            inputFieldEl = inputTextEl;
        }
        if (inputFieldEl) {
            inputFieldEl.value = '';
        }
        if (inputErrorEl) {
            inputErrorEl.textContent = '';
            inputErrorEl.classList.add('hidden');
        }
        if (okBtnEl) {
            okBtnEl.disabled = false;
            okBtnEl.textContent = 'Confirm';
            okBtnEl.className = 'alcros-confirm-modal__btn alcros-confirm-modal__btn--ok';
        }
    }

    function dismissBlockingLayers() {
        if (global.AlcrosActionResult && typeof global.AlcrosActionResult.close === 'function') {
            global.AlcrosActionResult.close();
        }
        if (global.AlcrosLoading && typeof global.AlcrosLoading.page === 'function') {
            global.AlcrosLoading.page(false);
        }
    }

    function openModal(message, inputOptions) {
        ensureModal();
        dismissBlockingLayers();
        resetInputArea();
        var parts = splitMessage(message);
        var verb = dangerVerb(message);
        if (titleEl) titleEl.textContent = parts.title;
        messageEl.textContent = parts.body;
        if (iconWrapEl) {
            iconWrapEl.className = 'alcros-confirm-modal__icon-wrap' + (verb ? ' alcros-confirm-modal__icon-wrap--danger' : '');
            iconWrapEl.innerHTML = '<div class="alcros-confirm-modal__icon' + (verb ? ' alcros-confirm-modal__icon--danger' : '') + '">' + (verb ? ICON_TRASH : ICON_QUESTION) + '</div>';
            iconWrapEl.style.animation = 'none';
            void iconWrapEl.offsetWidth;
            iconWrapEl.style.animation = '';
        }
        if (okBtnEl && verb) {
            okBtnEl.className = 'alcros-confirm-modal__btn alcros-confirm-modal__btn--danger';
            okBtnEl.textContent = verb.charAt(0).toUpperCase() + verb.slice(1);
        }
        hideReviewModalsForConfirm();
        document.body.classList.add('alcros-confirm-open');
        document.body.appendChild(modal);
        modal.classList.remove('is-hidden');
        modal.classList.add('is-open');

        if (inputOptions && inputWrapEl && inputFieldEl) {
            inputRequired = inputOptions.required !== false;
            inputWrapEl.classList.remove('hidden');
            if (modal._inputLabelEl && inputOptions.label) {
                modal._inputLabelEl.textContent = inputOptions.label;
            }
            var choices = Array.isArray(inputOptions.choices) ? inputOptions.choices : null;
            if (choices && choices.length && inputSelectEl && inputTextEl) {
                // Fixed list: staff pick one option instead of typing.
                inputSelectEl.innerHTML = '';
                var blank = document.createElement('option');
                blank.value = '';
                blank.textContent = inputOptions.placeholder || 'Choose a reason';
                inputSelectEl.appendChild(blank);
                choices.forEach(function (choice) {
                    var opt = document.createElement('option');
                    opt.value = String(choice);
                    opt.textContent = String(choice);
                    inputSelectEl.appendChild(opt);
                });
                inputSelectEl.value = '';
                inputTextEl.classList.add('hidden');
                inputSelectEl.classList.remove('hidden');
                inputFieldEl = inputSelectEl;
                if (inputOptions.note) {
                    // Optional free-text note under the list (the list stays required).
                    inputNoteMode = true;
                    inputTextEl.classList.remove('hidden');
                    inputTextEl.setAttribute('maxlength', String(inputOptions.note.maxLength || 150));
                    if (inputOptions.note.placeholder) {
                        inputTextEl.setAttribute('placeholder', inputOptions.note.placeholder);
                    }
                    if (noteLabelEl) {
                        noteLabelEl.textContent = inputOptions.note.label || 'Note (optional)';
                        noteLabelEl.classList.remove('hidden');
                    }
                }
            } else if (inputOptions.placeholder) {
                inputFieldEl.setAttribute('placeholder', inputOptions.placeholder);
            } else {
                inputFieldEl.removeAttribute('placeholder');
            }
            if (okBtnEl && inputOptions.okLabel) {
                okBtnEl.textContent = inputOptions.okLabel;
            }
            syncInputOkButton();
            window.requestAnimationFrame(function () {
                inputFieldEl.focus();
            });
            return;
        }

        if (okBtnEl) {
            window.requestAnimationFrame(function () {
                okBtnEl.focus();
            });
        }
    }

    function closeModal(result) {
        if (!modal) return;
        modal.classList.add('is-hidden');
        modal.classList.remove('is-open');
        document.body.classList.remove('alcros-confirm-open');
        resetInputArea();
        if (!result) {
            restoreReviewModalsAfterConfirm();
        }
        var resolve = pendingResolve;
        var form = pendingForm;
        var submitter = pendingSubmitter;
        pendingResolve = null;
        pendingForm = null;
        pendingSubmitter = null;
        if (resolve) resolve(!!result);
        if (result && form) {
            resubmitForm(form, submitter);
        }
    }

    function closeInputModal(value) {
        if (!modal) return;
        modal.classList.add('is-hidden');
        modal.classList.remove('is-open');
        document.body.classList.remove('alcros-confirm-open');
        resetInputArea();
        restoreReviewModalsAfterConfirm();
        var resolve = pendingInputResolve;
        pendingInputResolve = null;
        if (resolve) {
            resolve(value);
        }
    }

    function ask(message) {
        return new Promise(function (resolve) {
            pendingResolve = resolve;
            openModal(message);
        });
    }

    function askWithReason(message, options) {
        options = options || {};
        return new Promise(function (resolve) {
            pendingInputResolve = resolve;
            openModal(message, {
                label: options.label || 'Reason for rejection',
                placeholder: options.placeholder || 'Explain why this is being rejected…',
                required: options.required !== false,
                okLabel: options.okLabel || 'Reject',
                choices: Array.isArray(options.choices) ? options.choices : null,
                note: options.note && typeof options.note === 'object' ? options.note : null
            });
        });
    }

    function markConfirmed(form) {
        if (form) {
            form.dataset.alcrosConfirmed = '1';
        }
    }

    function resubmitForm(form, submitter) {
        if (!form) return;
        markConfirmed(form);
        if (typeof form.requestSubmit === 'function') {
            try {
                form.requestSubmit(submitter || undefined);
                return;
            } catch (err) {
                /* fall through */
            }
        }
        form.submit();
    }

    function initConfirm() {
        if (global.__alcrosConfirmInit) return;
        global.__alcrosConfirmInit = true;
        initFormConfirm();
        initClickConfirm();
    }

    function initFormConfirm() {
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!(form instanceof HTMLFormElement)) return;

            var submitter = resolveSubmitter(form, e.submitter);
            if (shouldSkipForm(form, submitter)) return;

            if (form.id === 'entryForm' && typeof global.__alcrosValidateEntryForm === 'function') {
                if (global.__alcrosValidateEntryForm(form)) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    return;
                }
            }

            e.preventDefault();
            e.stopImmediatePropagation();

            pendingForm = form;
            pendingSubmitter = submitter;

            ask(inferMessage(form, submitter));
        }, true);
    }

    function initClickConfirm() {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-confirm-click]');
            if (!btn) return;
            if (btn.dataset.alcrosConfirmBypass === '1') {
                delete btn.dataset.alcrosConfirmBypass;
                return;
            }

            e.preventDefault();
            e.stopImmediatePropagation();

            var msg = btn.dataset.confirmClick || btn.dataset.confirm || 'Are you sure you want to continue?';
            ask(msg).then(function (ok) {
                if (!ok) return;
                btn.dataset.alcrosConfirmBypass = '1';
                btn.click();
            });
        }, true);
    }

    global.AlcrosConfirm = {
        ask: ask,
        askWithReason: askWithReason,
        markConfirmed: markConfirmed,
        inferMessage: inferMessage,
        dismissBlockingLayers: dismissBlockingLayers
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initConfirm);
    } else {
        initConfirm();
    }
})(window);
