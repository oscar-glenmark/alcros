/**
 * New schedule popup for an overdue visit (Accept Request / Confirm appointment).
 *
 * AlcrosVisitReschedule.ask({ bookingType, oldSchedule, code }) resolves to
 *   { mode: 'new', date, time }  staff picked a free time,
 *   { mode: 'skip' }             citizen is told to visit on any working day,
 *   null                         cancelled.
 *
 * Only free times are listed (same check as the citizen booking page). The server checks the
 * time again when saving, so two staff cannot take the same time.
 */
(function (global) {
    'use strict';

    var API = 'api/appointment_availability.php';
    var modal = null;
    var state = null;
    var hiddenReviewModals = [];

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function todayIso() {
        var d = new Date();
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }

    function formatDay(iso) {
        var parts = String(iso || '').split('-');
        if (parts.length !== 3) return iso || '';
        var d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        return d.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
    }

    function blockedText(reason) {
        if (reason === 'weekend') return 'The office is closed on weekends.';
        if (reason === 'holiday') return 'This day is a holiday.';
        if (reason === 'full') return 'This day is fully booked.';
        return 'This day is not available.';
    }

    function hideReviewModals() {
        hiddenReviewModals = [];
        document.querySelectorAll('.manage-request-modal:not(.hidden):not(.is-hidden)').forEach(function (el) {
            hiddenReviewModals.push(el);
            el.classList.add('hidden');
        });
    }

    function restoreReviewModals() {
        hiddenReviewModals.forEach(function (el) { el.classList.remove('hidden'); });
        hiddenReviewModals = [];
    }

    function ensureModal() {
        if (modal) return modal;
        modal = document.createElement('div');
        modal.className = 'alcros-confirm-modal visit-reschedule-modal is-hidden';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'visitRescheduleTitle');
        modal.innerHTML =
            '<div class="alcros-confirm-modal__panel">' +
                '<button type="button" class="alcros-modal-close" data-vr-cancel aria-label="Close">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
                '</button>' +
                '<div class="alcros-confirm-modal__hero">' +
                    '<div class="alcros-confirm-modal__icon-wrap" aria-hidden="true"><div class="alcros-confirm-modal__icon">' +
                        '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>' +
                    '</div></div>' +
                    '<p class="alcros-modal-badge alcros-modal-badge--confirm">New schedule</p>' +
                    '<h3 id="visitRescheduleTitle" class="alcros-confirm-modal__title">The visit date has passed</h3>' +
                    '<p class="alcros-confirm-modal__message">Pick a new date and time. The citizen will be told the new schedule.</p>' +
                '</div>' +
                '<div class="visit-reschedule__body">' +
                    '<p class="visit-reschedule__old" data-vr-old></p>' +
                    '<label class="visit-reschedule__label" for="visitRescheduleDate">New date</label>' +
                    '<input type="date" id="visitRescheduleDate" class="visit-reschedule__date" data-vr-date>' +
                    '<p class="visit-reschedule__day-note" data-vr-day-note></p>' +
                    '<div class="visit-reschedule__slots" data-vr-slots></div>' +
                    '<button type="button" class="visit-reschedule__skip" data-vr-skip>Skip, tell the citizen to visit on any working day</button>' +
                '</div>' +
                '<div class="alcros-confirm-modal__actions">' +
                    '<button type="button" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--cancel" data-vr-cancel>Cancel</button>' +
                    '<button type="button" class="alcros-confirm-modal__btn alcros-confirm-modal__btn--ok" data-vr-ok disabled>Save new schedule</button>' +
                '</div>' +
            '</div>';
        document.body.appendChild(modal);

        modal.addEventListener('click', function (e) {
            if (e.target === modal || e.target.closest('[data-vr-cancel]')) {
                e.preventDefault();
                close(null);
                return;
            }
            if (e.target.closest('[data-vr-skip]')) {
                e.preventDefault();
                close({ mode: 'skip' });
                return;
            }
            var slot = e.target.closest('[data-vr-slot]');
            if (slot) {
                e.preventDefault();
                pickSlot(slot.getAttribute('data-vr-slot'));
                return;
            }
            if (e.target.closest('[data-vr-ok]')) {
                e.preventDefault();
                if (state && state.date && state.time) {
                    close({ mode: 'new', date: state.date, time: state.time });
                }
            }
        });
        modal.querySelector('[data-vr-date]').addEventListener('change', function () {
            var value = String(this.value || '');
            if (value) loadDay(value, false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) {
                close(null);
            }
        });

        return modal;
    }

    function okButton() {
        return modal.querySelector('[data-vr-ok]');
    }

    function pickSlot(value) {
        if (!state) return;
        state.time = value;
        modal.querySelectorAll('[data-vr-slot]').forEach(function (btn) {
            var on = btn.getAttribute('data-vr-slot') === value;
            btn.classList.toggle('is-selected', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        okButton().disabled = !state.time;
    }

    function renderSlots(payload) {
        var wrap = modal.querySelector('[data-vr-slots]');
        var note = modal.querySelector('[data-vr-day-note]');
        state.time = '';
        okButton().disabled = true;

        if (!payload || payload.ok === false) {
            wrap.innerHTML = '<p class="visit-reschedule__error">Could not load free times. Please try again.</p>';
            note.textContent = '';
            return;
        }

        state.date = payload.date;
        modal.querySelector('[data-vr-date]').value = payload.date;
        note.textContent = formatDay(payload.date);

        if (!payload.bookable) {
            wrap.innerHTML = '<p class="visit-reschedule__empty">' + esc(blockedText(payload.blocked_reason)) + ' Please pick another date.</p>';
            return;
        }

        var groups = [
            { title: 'Morning', slots: (payload.morning_slots || []).filter(function (s) { return s.available; }) },
            { title: 'Afternoon', slots: (payload.afternoon_slots || []).filter(function (s) { return s.available; }) }
        ];
        var html = '';
        groups.forEach(function (g) {
            if (!g.slots.length) return;
            html += '<p class="visit-reschedule__group-title">' + esc(g.title) + '</p><div class="visit-reschedule__grid">' +
                g.slots.map(function (s) {
                    return '<button type="button" class="visit-reschedule__slot" data-vr-slot="' + esc(s.value) + '" aria-pressed="false">' + esc(s.label) + '</button>';
                }).join('') + '</div>';
        });
        wrap.innerHTML = html || '<p class="visit-reschedule__empty">No free times left on this day. Please pick another date.</p>';
        if (payload.none_found) {
            note.textContent = 'No free day found in the next 60 days. Pick a date or skip.';
        }
    }

    function loadDay(date, findNext) {
        var wrap = modal.querySelector('[data-vr-slots]');
        wrap.innerHTML = '<p class="visit-reschedule__loading">Loading free times…</p>';
        okButton().disabled = true;
        var token = String(Date.now()) + Math.random();
        state.token = token;
        var url = API + '?date=' + encodeURIComponent(date) +
            '&type=' + encodeURIComponent(state.bookingType) +
            (findNext ? '&find_next=1' : '');
        fetch(url, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!state || state.token !== token) return;
                renderSlots(data);
            })
            .catch(function () {
                if (!state || state.token !== token) return;
                renderSlots(null);
            });
    }

    function close(result) {
        if (!modal || !state) return;
        var resolve = state.resolve;
        state = null;
        modal.classList.add('is-hidden');
        modal.classList.remove('is-open');
        document.body.classList.remove('alcros-confirm-open');
        if (!result) restoreReviewModals();
        resolve(result);
    }

    function ask(options) {
        options = options || {};
        ensureModal();
        if (state) close(null);
        if (global.AlcrosConfirm && typeof global.AlcrosConfirm.dismissBlockingLayers === 'function') {
            global.AlcrosConfirm.dismissBlockingLayers();
        }

        return new Promise(function (resolve) {
            state = {
                resolve: resolve,
                bookingType: options.bookingType === 'certificate' ? 'certificate' : 'standalone',
                date: '',
                time: '',
                token: ''
            };
            var old = String(options.oldSchedule || '').trim();
            modal.querySelector('[data-vr-old]').textContent = (options.code ? options.code + ' · ' : '') +
                'Old schedule: ' + (old && old !== '-' ? old : 'not set');
            var dateInput = modal.querySelector('[data-vr-date]');
            dateInput.min = todayIso();
            dateInput.value = '';

            hideReviewModals();
            document.body.classList.add('alcros-confirm-open');
            document.body.appendChild(modal);
            modal.classList.remove('is-hidden');
            modal.classList.add('is-open');

            // Open on the next day that still has a free time.
            loadDay(todayIso(), true);
            global.requestAnimationFrame(function () { dateInput.focus(); });
        });
    }

    /** Put the staff choice on the Accept / Confirm form before it is sent. */
    function applyToForm(form, choice) {
        if (!form || !choice) return;
        function set(name, value) {
            var el = form.querySelector('input[name="' + name + '"]');
            if (!el) {
                el = document.createElement('input');
                el.type = 'hidden';
                el.name = name;
                form.appendChild(el);
            }
            el.value = value || '';
        }
        set('visit_reschedule', choice.mode);
        set('visit_new_date', choice.mode === 'new' ? choice.date : '');
        set('visit_new_time', choice.mode === 'new' ? choice.time : '');
    }

    global.AlcrosVisitReschedule = { ask: ask, applyToForm: applyToForm };
})(window);
