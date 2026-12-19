(function (global) {
    'use strict';

    var API = 'api/requirement_uploads.php';
    var cache = {};
    var QUICK_REASONS = ['Blurry or unreadable', 'Wrong document', 'Incomplete or cut off', 'Expired', 'Name does not match'];

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function authToken() {
        try {
            return sessionStorage.getItem('alcros_auth') || '';
        } catch (e) {
            return '';
        }
    }

    function getUrl(context, id) {
        var params = { context: context, id: String(id) };
        if (global.AlcrosPoll && typeof global.AlcrosPoll.buildUrl === 'function') {
            return global.AlcrosPoll.buildUrl(API, params);
        }
        var url = API + '?context=' + encodeURIComponent(context) + '&id=' + encodeURIComponent(id);
        var token = authToken();
        return token ? url + '&alcros_auth=' + encodeURIComponent(token) : url;
    }

    function cacheKey(context, id) {
        return context + ':' + id;
    }

    function previewUrl(url) {
        if (global.AlcrosIdPreview && typeof global.AlcrosIdPreview.resolveUrl === 'function') {
            return global.AlcrosIdPreview.resolveUrl(url);
        }
        return url;
    }

    function statusBadge(item) {
        var map = {
            accepted: ['Accepted', 'is-accepted'],
            reupload: ['Needs re-upload', 'is-reupload'],
            missing: ['Not uploaded', 'is-missing'],
            pending: ['Not reviewed', 'is-pending']
        };
        var s = map[item.status] || map.pending;
        return '<span class="admin-req-uploads__badge ' + s[1] + '">' + s[0] + '</span>';
    }

    function thumb(item) {
        if (!item.url) {
            return '<div class="admin-req-uploads__thumb admin-req-uploads__thumb--empty">No file</div>';
        }
        var src = previewUrl(item.url);
        var isPdf = /\.pdf(?=[&#]|$)/i.test(String(item.url));
        var open = ' data-staff-id-open data-staff-id-src="' + esc(src) + '" data-staff-id-label="' + esc(item.label) + '"' + (isPdf ? ' data-staff-id-pdf="1"' : '');
        if (isPdf) {
            return '<a href="#" class="admin-req-uploads__thumb admin-req-uploads__thumb--pdf"' + open + ' title="View full size">' +
                '<i data-lucide="file-text" class="w-6 h-6"></i><span>PDF</span></a>';
        }
        return '<a href="#" class="admin-req-uploads__thumb"' + open + ' title="View full size">' +
            '<img src="' + esc(src) + '" alt="' + esc(item.label) + '" loading="lazy" decoding="async" draggable="false"></a>';
    }

    function itemHtml(item, readOnly) {
        var tag = item.required
            ? '<span class="admin-req-uploads__tag is-required">Required</span>'
            : '<span class="admin-req-uploads__tag">Optional</span>';
        var note = item.status === 'reupload' && item.note
            ? '<p class="admin-req-uploads__note">Reason: ' + esc(item.note) + '</p>'
            : '';
        if (item.status === 'reupload') {
            note += '<p class="admin-req-uploads__sent">' +
                (item.notified_at ? 'Citizen notified ' + esc(item.notified_at) : 'Citizen not notified yet') + '</p>';
        }
        var fresh = item.reuploaded
            ? ' <span class="admin-req-uploads__badge is-reuploaded">Re-uploaded by citizen</span>'
            : '';
        var actions = '';
        if (!readOnly && item.url) {
            actions = '<div class="admin-req-uploads__actions">' +
                (item.status !== 'accepted'
                    ? '<button type="button" class="admin-req-uploads__btn is-accept" data-req-review="accepted" data-req-id="' + item.id + '">Accept</button>'
                    : '') +
                (item.status !== 'reupload'
                    ? '<button type="button" class="admin-req-uploads__btn is-reupload" data-req-review="reupload" data-req-id="' + item.id + '">Needs re-upload</button>'
                    : '') +
                (item.status === 'accepted' || item.status === 'reupload'
                    ? '<button type="button" class="admin-req-uploads__btn" data-req-review="pending" data-req-id="' + item.id + '">Undo</button>'
                    : '') +
                '</div>';
        }
        return '<li class="admin-req-uploads__item is-' + esc(item.status) + '">' +
            thumb(item) +
            '<div class="admin-req-uploads__info">' +
            '<p class="admin-req-uploads__label">' + esc(item.label) + ' ' + tag + '</p>' +
            '<p class="admin-req-uploads__meta">' + statusBadge(item) + fresh + '</p>' +
            note + actions +
            '</div></li>';
    }

    /** The IDs list rendered by id-preview.js in the same container (valid ID rows get review buttons there). */
    function idListFor(section) {
        var container = section && section.parentElement;
        return container ? container.querySelector(':scope > .admin-id-list') : null;
    }

    function renderIdRows(section, idItems, readOnly) {
        var list = idListFor(section);
        if (!list || !idItems.length) return;
        var ul = list.querySelector('.admin-req-uploads__list');
        if (!ul) return;
        ul.innerHTML = idItems.map(function (item) { return itemHtml(item, readOnly); }).join('');
        if (typeof lucide !== 'undefined' && typeof lucide.createIcons === 'function') {
            lucide.createIcons({ nodes: [list] });
        }
    }

    /** Open document count per owner, from the last render. */
    var docState = {};

    var GATED_ACTION = { request: 'verified', appointment: 'confirmed' };
    var OWNER_FIELD = { request: 'request_id', appointment: 'appointment_id' };

    /**
     * Grey out Accept Request / Confirm while uploaded documents are not all accepted.
     * The server checks too; this only saves the staff a refused click.
     */
    function gateActions(root, context, id) {
        var action = GATED_ACTION[context];
        var field = OWNER_FIELD[context];
        if (!action || !id || !root) return;
        var open = docState[cacheKey(context, id)] || 0;
        var buttons = root.querySelectorAll('.manage-action-trigger[data-manage-action="' + action + '"]');
        Array.prototype.forEach.call(buttons, function (btn) {
            var form = btn.closest('form');
            var input = form ? form.querySelector('input[name="' + field + '"]') : null;
            if (!input || String(input.value) !== String(id)) return;
            var wrap = form.parentElement && form.parentElement.parentElement;
            var hint = wrap ? wrap.querySelector(':scope > .manage-detail-actions__docs-wait') : null;
            if (open > 0) {
                var text = 'Review all documents first: ' + open + ' left.';
                btn.disabled = true;
                btn.setAttribute('aria-disabled', 'true');
                btn.setAttribute('title', text);
                btn.setAttribute('data-docs-wait', '1');
                if (wrap && !hint) {
                    hint = document.createElement('p');
                    hint.className = 'manage-detail-actions__docs-wait';
                    wrap.insertBefore(hint, form.parentElement);
                }
                if (hint) hint.textContent = text;
            } else if (btn.getAttribute('data-docs-wait') === '1') {
                btn.disabled = false;
                btn.removeAttribute('aria-disabled');
                btn.removeAttribute('title');
                btn.removeAttribute('data-docs-wait');
                if (hint) hint.remove();
            }
        });
    }

    /** Uploaded documents not accepted yet (Not reviewed or Needs re-upload). */
    function openCount(all) {
        return all.filter(function (item) { return item.url && item.status !== 'accepted'; }).length;
    }

    /** Tell the request / appointment screen so it can enable Accept / Confirm. */
    function announce(section, payload, all) {
        var detail = {
            context: section.getAttribute('data-req-context') || '',
            id: section.getAttribute('data-req-owner') || '',
            open: openCount(all),
            locked: !!(payload && payload.locked)
        };
        section.setAttribute('data-req-open', String(detail.open));
        docState[cacheKey(detail.context, detail.id)] = detail.open;
        gateActions(document, detail.context, detail.id);
        try {
            document.dispatchEvent(new CustomEvent('alcros:req-docs-state', { detail: detail }));
        } catch (e) { /* old browsers: the server still checks */ }
    }

    function render(section, payload, readOnly) {
        var all = (payload && payload.items) || [];
        var idItems = all.filter(function (item) { return item.is_id; });
        var items = all.filter(function (item) { return !item.is_id; });
        var s = payload && payload.summary ? payload.summary : {};
        var locked = !!(payload && payload.locked);
        readOnly = readOnly || locked;

        announce(section, payload, all);
        renderIdRows(section, idItems, readOnly);

        var notifyBar = '';
        if (!readOnly && payload && payload.can_notify && (s.reupload || 0) > 0) {
            var unsent = s.reupload_unnotified || 0;
            notifyBar = '<div class="admin-req-uploads__notify">' +
                '<span>' + (unsent
                    ? unsent + ' document' + (unsent === 1 ? '' : 's') + ' marked for re-upload. The citizen has not been told yet.'
                    : 'The citizen was sent the re-upload request.') + '</span>' +
                '<button type="button" class="admin-req-uploads__btn ' + (unsent ? 'is-reupload' : '') + '" data-req-notify>' +
                (unsent ? 'Send re-upload request' : 'Send again') + '</button>' +
                '</div>';
        }

        var lockNote = locked && payload.lock_message
            ? '<p class="admin-req-uploads__locked">' + esc(payload.lock_message) + '</p>'
            : '';

        if (!items.length && !notifyBar && !(lockNote && idItems.length)) {
            section.innerHTML = '';
            section.classList.add('hidden');
            return;
        }

        var docsHtml = '';
        if (items.length) {
            var required = 0;
            var acceptedRequired = 0;
            var accepted = 0;
            items.forEach(function (item) {
                if (item.status === 'accepted') accepted++;
                if (item.required) {
                    required++;
                    if (item.status === 'accepted') acceptedRequired++;
                }
            });
            var pct = required ? Math.round((acceptedRequired / required) * 100) : 100;
            var progress = required
                ? acceptedRequired + ' of ' + required + ' required accepted'
                : accepted + ' of ' + items.length + ' accepted';
            docsHtml =
                '<div class="admin-req-uploads__head">' +
                '<span class="admin-req-uploads__title">Requirement documents</span>' +
                '<span class="admin-req-uploads__progress">' + esc(progress) + '</span>' +
                '</div>' +
                '<div class="admin-req-uploads__bar"><span style="width:' + pct + '%"></span></div>';
        }

        section.classList.remove('hidden');
        section.classList.toggle('is-notify-only', !items.length);
        section.innerHTML = lockNote + docsHtml + notifyBar +
            (items.length ? '<ul class="admin-req-uploads__list">' + items.map(function (item) { return itemHtml(item, readOnly); }).join('') + '</ul>' : '');

        if (typeof lucide !== 'undefined' && typeof lucide.createIcons === 'function') {
            lucide.createIcons({ nodes: [section] });
        }
    }

    function ensureSection(container) {
        var section = container.querySelector(':scope > .admin-req-uploads');
        if (!section) {
            section = document.createElement('div');
            section.className = 'admin-req-uploads hidden';
            container.appendChild(section);
        }
        return section;
    }

    function load(container, context, id, options) {
        if (!container || !context || !id) return;
        options = options || {};
        var section = ensureSection(container);
        var token = String(Date.now()) + Math.random();
        section.setAttribute('data-req-token', token);
        section.setAttribute('data-req-context', context);
        section.setAttribute('data-req-owner', String(id));
        section.setAttribute('data-req-readonly', options.readOnly ? '1' : '0');

        var key = cacheKey(context, id);
        if (cache[key]) {
            render(section, cache[key], !!options.readOnly);
        }

        fetch(getUrl(context, id), { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                if (!data || data.ok === false) return;
                cache[key] = data;
                if (section.getAttribute('data-req-token') !== token || !section.isConnected) return;
                render(section, data, !!options.readOnly);
            })
            .catch(function () { /* keep the ID previews usable when this fails */ });
    }

    function csrfToken() {
        var el = document.querySelector('#requestActionAuthFields input[name="csrf_token"], #appointmentActionAuthFields input[name="csrf_token"], input[name="csrf_token"]');
        return el ? el.value : '';
    }

    var BADGE_TONES = ['is-reupload', 'is-reuploaded', 'is-accepted', 'is-pending'];

    /** Keep the list row badge in step after a review. */
    function updateRowBadge(context, id, badge) {
        var nodes = document.querySelectorAll('[data-req-badge-for="' + context + ':' + id + '"]');
        Array.prototype.forEach.call(nodes, function (el) {
            BADGE_TONES.forEach(function (c) { el.classList.remove(c); });
            if (!badge) {
                el.textContent = '';
                el.classList.add('hidden');
                return;
            }
            el.textContent = badge.label;
            el.classList.remove('hidden');
            el.classList.add('is-' + badge.tone);
        });
    }

    function showResult(type, message) {
        if (global.AlcrosActionResult && typeof global.AlcrosActionResult.show === 'function') {
            global.AlcrosActionResult.show(type, message);
        } else if (type === 'error') {
            global.alert(message);
        }
    }

    function postReview(section, uploadId, status, note, noteDetail) {
        return postFields(section, { upload_id: String(uploadId), status: status, note: note || '', note_detail: noteDetail || '' });
    }

    function postFields(section, fields) {
        var context = section.getAttribute('data-req-context');
        var id = section.getAttribute('data-req-owner');
        var fd = new FormData();
        fd.set('context', context);
        fd.set('id', id);
        Object.keys(fields).forEach(function (k) { fd.set(k, fields[k]); });
        if (global.AlcrosStaffLocks && typeof global.AlcrosStaffLocks.syncStaffPostAuth === 'function') {
            global.AlcrosStaffLocks.syncStaffPostAuth(fd);
        } else {
            fd.set('csrf_token', csrfToken());
            if (authToken()) fd.set('alcros_auth', authToken());
        }

        setBusy(section, true);
        return fetch(API, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (res) {
                return res.json().catch(function () { return { ok: false, error: 'Could not save. Please try again.' }; });
            })
            .then(function (data) {
                setBusy(section, false);
                if (!data || data.ok === false) {
                    showResult('error', (data && (data.error || data.message)) || 'Could not save. Please try again.');
                    return;
                }
                cache[cacheKey(context, id)] = data;
                updateRowBadge(context, id, data.badge || null);
                if (section.isConnected) {
                    render(section, data, section.getAttribute('data-req-readonly') === '1');
                }
                if (data.notice) {
                    showResult(data.notice.ok ? 'success' : 'error', data.notice.message);
                }
            })
            .catch(function () {
                setBusy(section, false);
                showResult('error', 'Could not save. Please check your connection and try again.');
            });
    }

    var NOTE_MAX = 150;

    /** Resolves { reason, note } (reason from the fixed list, optional note for the citizen), or null when cancelled. */
    function askReason() {
        var msg = 'Why does this document need to be uploaded again?';
        if (global.AlcrosConfirm && typeof global.AlcrosConfirm.askWithReason === 'function') {
            return global.AlcrosConfirm.askWithReason(msg, {
                label: 'Reason for re-upload',
                placeholder: 'Choose a reason',
                choices: QUICK_REASONS,
                note: {
                    label: 'Note to the citizen (optional)',
                    placeholder: 'e.g. The date of birth is cut off. Please include the whole page.',
                    maxLength: NOTE_MAX
                },
                okLabel: 'Save'
            }).then(function (result) {
                if (!result || !result.reason) return null;
                return { reason: String(result.reason), note: String(result.note || '').slice(0, NOTE_MAX) };
            });
        }
        var reason = global.prompt(msg + ' (' + QUICK_REASONS.join(', ') + ')', QUICK_REASONS[0]);
        reason = reason ? String(reason).trim() : '';
        if (QUICK_REASONS.indexOf(reason) === -1) return Promise.resolve(null);
        var extra = global.prompt('Note to the citizen (optional)', '') || '';
        return Promise.resolve({ reason: reason, note: String(extra).trim().slice(0, NOTE_MAX) });
    }

    function sectionForButton(btn) {
        var section = btn.closest('.admin-req-uploads');
        if (section) return section;
        var list = btn.closest('.admin-id-list');
        return list && list.parentElement ? list.parentElement.querySelector(':scope > .admin-req-uploads') : null;
    }

    function setBusy(section, busy) {
        section.classList.toggle('is-busy', busy);
        var list = idListFor(section);
        if (list) list.classList.toggle('is-busy', busy);
    }

    document.addEventListener('click', function (e) {
        var notifyBtn = e.target.closest('[data-req-notify]');
        if (notifyBtn) {
            var notifySection = notifyBtn.closest('.admin-req-uploads');
            if (!notifySection || notifySection.classList.contains('is-busy')) return;
            e.preventDefault();
            e.stopPropagation();
            var ask = 'Send the citizen an email (and SMS if they opted in) listing the documents to upload again, with a re-upload link?';
            var confirmed = global.AlcrosConfirm && typeof global.AlcrosConfirm.ask === 'function'
                ? global.AlcrosConfirm.ask(ask, { okLabel: 'Send' })
                : Promise.resolve(global.confirm(ask));
            Promise.resolve(confirmed).then(function (ok) {
                if (ok) postFields(notifySection, { action: 'notify' });
            });
            return;
        }

        var btn = e.target.closest('[data-req-review]');
        if (!btn) return;
        var section = sectionForButton(btn);
        if (!section || section.classList.contains('is-busy')) return;
        e.preventDefault();
        e.stopPropagation();

        var status = btn.getAttribute('data-req-review');
        var uploadId = btn.getAttribute('data-req-id');
        if (status === 'reupload') {
            askReason().then(function (picked) {
                if (!picked) return;
                postReview(section, uploadId, status, picked.reason, picked.note);
            });
            return;
        }
        postReview(section, uploadId, status, '');
    });

    /** Text to prepend to an accept/confirm prompt when required documents are not all accepted. */
    function warningFor(context, id) {
        var data = cache[cacheKey(context, id)];
        if (!data || !data.summary) return '';
        var open = data.summary.required_open || 0;
        if (!open) return '';
        return 'Note: ' + open + ' required document' + (open === 1 ? ' is' : 's are') +
            ' missing or not yet accepted. ';
    }

    global.AlcrosRequirementUploads = {
        load: load,
        warningFor: warningFor,
        gateActions: gateActions
    };
})(window);
