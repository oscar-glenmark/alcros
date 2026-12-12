/**
 * Background CSV import (Records > Import), on every staff page.
 *
 * - Uploads the CSV in pieces, then keeps the server-side job moving ("tick") from whatever
 *   staff page is open, so staff can use the whole system while it imports.
 * - Shows a small progress box (bottom-right) while the job runs and the import window is closed.
 * - Shows the result pop-up (AlcrosActionResult) when the job ends, on any page.
 * Only the upload needs the Records page to stay open; the import itself does not.
 */
(function (global) {
    'use strict';

    if (global.AlcrosImportJobs) return;

    var API_URL = 'api/records_import_job.php';
    var STORE_KEY = 'alcros_import_job_id';
    var CHUNK_BYTES = 1024 * 1024;

    var job = null;               // last job state from the server
    var uploading = null;         // {loaded, total} while this page uploads the file
    var listeners = [];
    var loopTimer = null;
    var loopRunning = false;
    var failCount = 0;
    var connectionNote = '';
    var dockSuppressed = false;
    var resultShownFor = null;
    var dockEl = null;
    var openHandler = null;       // set by the Records page (records.js) to open its import window

    function csrfToken() {
        var el = document.querySelector('#alcros-staff-csrf input[name="csrf_token"]')
            || document.querySelector('input[name="csrf_token"]');
        return el ? el.value : '';
    }

    function storeId(id) {
        try {
            if (id) {
                localStorage.setItem(STORE_KEY, String(id));
            } else {
                localStorage.removeItem(STORE_KEY);
            }
        } catch (e) { /* storage unavailable */ }
    }

    function storedId() {
        try {
            return parseInt(localStorage.getItem(STORE_KEY) || '', 10) || 0;
        } catch (e) {
            return 0;
        }
    }

    function request(action, options) {
        options = options || {};
        var url = new URL(API_URL, window.location.href);
        url.searchParams.set('action', action);
        Object.keys(options.query || {}).forEach(function (key) {
            url.searchParams.set(key, options.query[key]);
        });
        var headers = {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        };
        var method = options.method || 'POST';
        if (method === 'POST') {
            headers['X-CSRF-TOKEN'] = csrfToken();
            headers['Content-Type'] = options.raw ? 'application/octet-stream' : 'application/json';
        }
        return fetch(url.toString(), {
            method: method,
            credentials: 'same-origin',
            headers: headers,
            body: method === 'POST' ? (options.raw || JSON.stringify(options.body || {})) : undefined
        }).then(function (res) {
            return res.text().then(function (text) {
                var data = null;
                try {
                    data = text ? JSON.parse(text) : null;
                } catch (e) {
                    data = null;
                }
                if (!res.ok || !data || data.ok === false) {
                    var err = new Error((data && (data.error || data.message)) || ('Request failed (HTTP ' + res.status + ').'));
                    err.status = res.status;
                    throw err;
                }
                return data;
            });
        });
    }

    function isActive(j) {
        return !!(j && j.active);
    }

    function typeLabel(type) {
        type = String(type || 'civil');
        return type.charAt(0).toUpperCase() + type.slice(1);
    }

    function formatMb(bytes) {
        return (bytes / 1048576).toFixed(1) + ' MB';
    }

    function snapshot() {
        return { job: job, uploading: uploading, connectionNote: connectionNote };
    }

    function emit() {
        renderDock();
        var snap = snapshot();
        listeners.slice().forEach(function (fn) {
            try {
                fn(snap);
            } catch (e) { /* listener error must not stop others */ }
        });
    }

    /* ---------- progress text ---------- */

    function progressText(long) {
        if (uploading) {
            var pct = uploading.total > 0 ? Math.floor((uploading.loaded / uploading.total) * 100) : 0;
            return long
                ? 'Uploading file… ' + pct + '% (' + formatMb(uploading.loaded) + ' of ' + formatMb(uploading.total) + '). Keep this page open until the upload finishes.'
                : 'Uploading ' + pct + '% · keep this page open';
        }
        if (!job) return '';
        if (job.status === 'uploading') {
            return long ? 'Waiting for the file upload…' : 'Uploading…';
        }
        var text = job.imported.toLocaleString() + ' imported';
        if (job.skipped > 0) {
            text += ', ' + job.skipped.toLocaleString() + ' skipped';
        }
        text += ' · ' + job.percent + '%';
        if (job.stop_requested) {
            text += ' · stopping…';
        }
        if (connectionNote) {
            text += ' · ' + connectionNote;
        }
        if (long) {
            text += '. You can close this window and keep working anywhere in the system; the import continues.';
        }
        return text;
    }

    function progressPercent() {
        if (uploading) {
            return uploading.total > 0 ? Math.floor((uploading.loaded / uploading.total) * 100) : 0;
        }
        return job ? job.percent : 0;
    }

    /* ---------- progress box ---------- */

    function ensureDock() {
        if (dockEl) return dockEl;
        dockEl = document.createElement('div');
        dockEl.className = 'alcros-import-dock';
        dockEl.setAttribute('role', 'status');
        dockEl.setAttribute('aria-live', 'polite');
        dockEl.hidden = true;
        dockEl.innerHTML =
            '<div class="alcros-import-dock__head">' +
                '<p class="alcros-import-dock__title"></p>' +
                '<button type="button" class="alcros-import-dock__open">Open</button>' +
            '</div>' +
            '<p class="alcros-import-dock__text"></p>' +
            '<div class="alcros-import-dock__bar"><div class="alcros-import-dock__fill"></div></div>';
        dockEl.querySelector('.alcros-import-dock__open').addEventListener('click', function () {
            openImportWindow();
        });
        document.body.appendChild(dockEl);
        return dockEl;
    }

    function renderDock() {
        var show = (uploading || isActive(job)) && !dockSuppressed;
        if (!show) {
            if (dockEl) dockEl.hidden = true;
            return;
        }
        var el = ensureDock();
        var type = job ? job.import_type : (uploading && uploading.type);
        el.querySelector('.alcros-import-dock__title').textContent = 'Importing ' + String(type || '') + ' records';
        el.querySelector('.alcros-import-dock__text').textContent = progressText(false);
        el.querySelector('.alcros-import-dock__fill').style.width = Math.max(0, Math.min(100, progressPercent())) + '%';
        el.hidden = false;
    }

    /** Opens the import window (it has the Stop button). Other pages go to Records and open it there. */
    function openImportWindow() {
        var type = job ? job.import_type : (uploading && uploading.type);
        if (typeof openHandler === 'function') {
            openHandler(type || '');
            return;
        }
        if (/\/records\.php$/.test(window.location.pathname)) return; // Records page without the import window

        var url = new URL('records.php', window.location.href);
        url.searchParams.set('import', 'open');
        window.location.href = url.toString();
    }

    /* ---------- leaving the page during upload ---------- */

    // Closing the tab, reloading or Back: browsers only allow their own "Leave site?" box.
    function uploadUnloadGuard(e) {
        e.preventDefault();
        e.returnValue = '';
        return '';
    }

    var leavePromptOpen = false;

    /** ALCROS pop-up for links/forms inside the system while the file uploads. Resolves true = leave. */
    function askLeaveDuringUpload() {
        var msg = 'The CSV file is still uploading. If you leave this page now, the upload stops and nothing is imported. Stay until "Uploading" finishes, then you can go anywhere.';
        if (!global.AlcrosConfirm || typeof global.AlcrosConfirm.ask !== 'function') {
            return Promise.resolve(window.confirm(msg));
        }
        var promise = global.AlcrosConfirm.ask(msg);
        var okBtn = document.getElementById('alcrosConfirmOkBtn');
        var cancelBtn = document.getElementById('alcrosConfirmCancelBtn');
        var title = document.getElementById('alcrosConfirmTitle');
        var oldTitle = title ? title.textContent : '';
        if (okBtn) okBtn.textContent = 'Leave Page';
        if (cancelBtn) cancelBtn.textContent = 'Stay';
        if (title) title.textContent = 'Leave this page?';
        return promise.then(function (ok) {
            // Put the shared confirm window back as other features expect it.
            if (cancelBtn) cancelBtn.textContent = 'Cancel';
            if (title) title.textContent = oldTitle || 'Confirm Action';
            return ok;
        });
    }

    /** Stops the upload, then runs go() (the navigation the user asked for). */
    function leaveAfterStoppingUpload(go) {
        window.removeEventListener('beforeunload', uploadUnloadGuard);
        stop().catch(function () {}).then(go, go);
    }

    function isPlainNavigationClick(e, link) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return false;
        if (link.hasAttribute('download')) return false;
        var target = (link.getAttribute('target') || '').toLowerCase();
        if (target !== '' && target !== '_self') return false;
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#' || /^javascript:/i.test(href) || /^(mailto|tel):/i.test(href)) return false;
        var url;
        try {
            url = new URL(link.href, window.location.href);
        } catch (err) {
            return false;
        }
        // Same page, only the #hash differs: the page is not left.
        if (url.origin === window.location.origin && url.pathname === window.location.pathname
            && url.search === window.location.search && url.hash !== '') return false;
        return true;
    }

    // Bubble phase on window: features that handle a click/submit themselves (preventDefault) are left alone.
    window.addEventListener('click', function (e) {
        if (!uploading || leavePromptOpen) return;
        var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!link || !isPlainNavigationClick(e, link)) return;
        e.preventDefault();
        var href = link.href;
        leavePromptOpen = true;
        askLeaveDuringUpload().then(function (leave) {
            leavePromptOpen = false;
            if (!leave || !uploading) {
                if (leave) window.location.href = href; // upload finished meanwhile
                return;
            }
            leaveAfterStoppingUpload(function () { window.location.href = href; });
        });
    });

    window.addEventListener('submit', function (e) {
        if (!uploading || leavePromptOpen || e.defaultPrevented) return;
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        var target = (form.getAttribute('target') || '').toLowerCase();
        if (target !== '' && target !== '_self') return;
        e.preventDefault();
        var submitter = e.submitter || null;
        leavePromptOpen = true;
        askLeaveDuringUpload().then(function (leave) {
            leavePromptOpen = false;
            if (!leave) return;
            leaveAfterStoppingUpload(function () {
                // Keep the clicked button's name/value, then submit without re-running handlers.
                if (submitter && submitter.name) {
                    var hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = submitter.name;
                    hidden.value = submitter.value;
                    form.appendChild(hidden);
                }
                HTMLFormElement.prototype.submit.call(form);
            });
        });
    });

    /* ---------- result pop-up ---------- */

    function resultMessage(j) {
        var label = String(j.import_type || '');
        var msg = j.imported.toLocaleString() + ' ' + label + ' record(s) imported.';
        if (j.sample_skipped > 0) {
            msg += ' Skipped ' + j.sample_skipped.toLocaleString() + ' template sample row(s).';
        }
        if (j.skipped > 0) {
            msg += ' Skipped ' + j.skipped.toLocaleString() + ' invalid or duplicate row(s).';
        }
        if (j.errors && j.errors.length) {
            msg += ' ' + j.errors.slice(0, 2).join(' ');
        }
        if (j.status !== 'done' && j.message) {
            msg += ' ' + j.message;
        }
        return msg;
    }

    function showResult(j) {
        if (!j || isActive(j) || j.notified || resultShownFor === j.id) return;
        if (document.visibilityState === 'hidden') return; // shown when this tab becomes visible
        resultShownFor = j.id;
        // Mark as shown right away so other open tabs do not show it again.
        request('ack', { query: { id: j.id } }).catch(function () {});
        storeId(0);

        var type = j.status === 'done' ? 'success' : (j.status === 'stopped' ? 'warning' : 'error');
        if (j.status === 'done' && j.imported === 0) {
            type = 'warning';
        }
        var title = j.status === 'done' ? 'Import Finished' : (j.status === 'stopped' ? 'Import Stopped' : 'Import Failed');
        var onRecords = /\/records\.php$/.test(window.location.pathname);
        var reloadAfter = onRecords && j.imported > 0;
        var message = resultMessage(j);

        if (global.AlcrosActionResult && typeof global.AlcrosActionResult.show === 'function') {
            global.AlcrosActionResult.show(type, message, {
                title: title,
                badge: typeLabel(j.import_type) + ' import',
                buttonLabel: 'OK',
                onClose: function () {
                    if (reloadAfter) window.location.reload();
                }
            });
        } else {
            window.alert(title + ': ' + message);
            if (reloadAfter) window.location.reload();
        }
    }

    /* ---------- keeping the job moving ---------- */

    function stopLoop() {
        loopRunning = false;
        if (loopTimer) {
            window.clearTimeout(loopTimer);
            loopTimer = null;
        }
    }

    function scheduleLoop(ms) {
        if (loopTimer) window.clearTimeout(loopTimer);
        loopTimer = window.setTimeout(loopStep, ms);
    }

    function handleJob(j) {
        job = j;
        if (!j) {
            storeId(0);
            stopLoop();
            emit();
            return;
        }
        // Remember the job only while there is something left to do or to show.
        storeId(isActive(j) || !j.notified ? j.id : 0);
        emit();
        if (!isActive(j)) {
            stopLoop();
            showResult(j);
        }
    }

    function loopStep() {
        loopTimer = null;
        if (!loopRunning || !job || !isActive(job)) {
            loopRunning = false;
            return;
        }
        if (job.status === 'uploading') {
            // Upload happens on the page that started it; others just watch.
            request('status', { method: 'GET', query: { id: job.id } }).then(function (data) {
                failCount = 0;
                handleJob(data.job);
                if (loopRunning) scheduleLoop(3000);
            }).catch(onLoopError);
            return;
        }
        request('tick', { query: { id: job.id } }).then(function (data) {
            failCount = 0;
            connectionNote = '';
            handleJob(data.job);
            if (loopRunning && isActive(job)) {
                // busy = another tab is processing this job right now: check back later.
                scheduleLoop(data.busy ? 3000 : 250);
            }
        }).catch(onLoopError);
    }

    function onLoopError(err) {
        if (err && (err.status === 401 || err.status === 403 || err.status === 419)) {
            connectionNote = 'paused (signed out)';
            emit();
            stopLoop();
            return;
        }
        if (err && err.status === 404) {
            handleJob(null);
            return;
        }
        failCount++;
        connectionNote = 'reconnecting…';
        emit();
        scheduleLoop(Math.min(30000, 2000 * failCount));
    }

    function startLoop() {
        if (loopRunning) return;
        loopRunning = true;
        scheduleLoop(0);
    }

    /* ---------- public actions ---------- */

    function uploadFile(file) {
        var offset = 0;
        var tries = 0;
        uploading.total = file.size;

        function sendNext() {
            if (!uploading) {
                return Promise.reject(new Error('Upload cancelled.'));
            }
            if (offset >= file.size) {
                return Promise.resolve();
            }
            var piece = file.slice(offset, Math.min(file.size, offset + CHUNK_BYTES));
            return piece.arrayBuffer().then(function (buf) {
                return request('chunk', { query: { id: job.id, offset: offset }, raw: buf });
            }).then(function (data) {
                tries = 0;
                job = data.job;
                offset = data.job.uploaded_bytes; // server is the source of truth (resends if a piece was lost)
                if (uploading) uploading.loaded = offset;
                emit();
                return sendNext();
            }, function (err) {
                tries++;
                if (tries > 3 || (err && err.status && err.status < 500 && err.status !== 409)) {
                    throw err;
                }
                return new Promise(function (resolve) {
                    window.setTimeout(resolve, 1500 * tries);
                }).then(sendNext);
            });
        }

        return sendNext();
    }

    /** Starts a background import. Resolves once the file is uploaded and the job is queued. */
    function start(file, importType) {
        if (uploading || isActive(job)) {
            return Promise.reject(new Error('An import is already running. Wait for it to finish or stop it first.'));
        }
        uploading = { loaded: 0, total: file.size, type: importType };
        connectionNote = '';
        resultShownFor = null;
        window.addEventListener('beforeunload', uploadUnloadGuard);
        emit();

        return request('create', {
            body: { import_type: importType, file_name: file.name, file_size: file.size }
        }).then(function (data) {
            job = data.job;
            storeId(job.id);
            emit();
            return uploadFile(file);
        }).then(function () {
            return request('start', { query: { id: job.id } });
        }).then(function (data) {
            uploading = null;
            window.removeEventListener('beforeunload', uploadUnloadGuard);
            handleJob(data.job);
            if (isActive(job)) startLoop();
            return job;
        }).catch(function (err) {
            var failedJob = job;
            uploading = null;
            window.removeEventListener('beforeunload', uploadUnloadGuard);
            if (failedJob && failedJob.status === 'uploading') {
                request('stop', { query: { id: failedJob.id } }).catch(function () {});
                job = null;
                storeId(0);
            }
            emit();
            throw err;
        });
    }

    function stop() {
        if (uploading && job) {
            var j = job;
            uploading = null;
            window.removeEventListener('beforeunload', uploadUnloadGuard);
            return request('stop', { query: { id: j.id } }).then(function (data) {
                handleJob(data.job);
            });
        }
        if (!job || !isActive(job)) return Promise.resolve();
        return request('stop', { query: { id: job.id } }).then(function (data) {
            handleJob(data.job);
            if (isActive(job)) startLoop();
        });
    }

    function confirmStop() {
        var msg = uploading
            ? 'Stop the upload? Nothing has been imported yet.'
            : 'Stop the import after the current batch? Rows already imported stay saved.';
        var ask = global.AlcrosConfirm && typeof global.AlcrosConfirm.ask === 'function'
            ? global.AlcrosConfirm.ask(msg)
            : Promise.resolve(window.confirm(msg));
        return ask.then(function (ok) {
            if (!ok) return false;
            return stop().then(function () { return true; }, function (err) {
                if (global.AlcrosActionResult) {
                    global.AlcrosActionResult.show('error', (err && err.message) || 'Could not stop the import.');
                }
                return false;
            });
        });
    }

    function subscribe(fn) {
        listeners.push(fn);
        fn(snapshot());
        return function () {
            listeners = listeners.filter(function (f) { return f !== fn; });
        };
    }

    function setDockSuppressed(value) {
        dockSuppressed = !!value;
        renderDock();
    }

    /* ---------- page load: resume a running job ---------- */

    function init() {
        var id = storedId();
        var onRecords = /\/records\.php$/.test(window.location.pathname);
        // Ask the server only when this browser started an import, or on the Records page.
        if (!id && !onRecords) return;
        request('status', { method: 'GET', query: id ? { id: id } : {} }).then(function (data) {
            // An upload still running in another tab is only watched here (never stopped);
            // the server stops uploads that receive no data for 10 minutes.
            handleJob(data.job);
            if (isActive(job)) startLoop();
        }).catch(function () { /* no access to Records or offline: stay quiet */ });

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState !== 'visible' || !job || isActive(job) || job.notified) return;
            // Re-check: another tab may already have shown the result.
            request('status', { method: 'GET', query: { id: job.id } }).then(function (data) {
                if (data.job && !data.job.notified) showResult(data.job);
            }).catch(function () {});
        });
    }

    global.AlcrosImportJobs = {
        start: start,
        stop: stop,
        confirmStop: confirmStop,
        subscribe: subscribe,
        setDockSuppressed: setDockSuppressed,
        setOpenHandler: function (fn) { openHandler = typeof fn === 'function' ? fn : null; },
        isBusy: function () { return !!uploading || isActive(job); },
        progressText: progressText,
        progressPercent: progressPercent
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window);
