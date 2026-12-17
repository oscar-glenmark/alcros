(function (global) {
    'use strict';

    function escapeAttr(value) {
        return String(value || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
    }

    function sideLabel(label) {
        return label.replace(/\s*ID\s*$/i, '').trim() || label;
    }

    function appRootPath() {
        var path = window.location.pathname || '/';
        var slash = path.lastIndexOf('/');
        return slash >= 0 ? path.slice(0, slash + 1) : '/';
    }

    function resolveStaffUploadUrl(path) {
        if (!path) return '';

        try {
            var url = new URL(String(path), window.location.origin + appRootPath());

            if (!/\/file\.php$/i.test(url.pathname)) {
                return String(path);
            }

            var root = appRootPath().replace(/\/$/, '');
            if (root && !url.pathname.startsWith(root + '/')) {
                url.pathname = root + '/file.php';
            }

            url.searchParams.set('raw', '1');

            var token = sessionStorage.getItem('alcros_auth') || '';
            if (token) {
                url.searchParams.set('alcros_auth', token);
            }

            return url.pathname + '?' + url.searchParams.toString();
        } catch (e) {
            return String(path);
        }
    }

    function openAttrs(label, src, isPdf) {
        return ' data-staff-id-open data-staff-id-src="' + escapeAttr(src) + '" data-staff-id-label="' + escapeAttr(label) + '"' +
            (isPdf ? ' data-staff-id-pdf="1"' : '');
    }

    /** One ID row, same layout as the requirement documents checklist. */
    function idPreviewItem(label, path, eager) {
        if (!path) return '';

        var embedPath = resolveStaffUploadUrl(path);
        if (!embedPath) return '';

        var isPdf = /\.pdf(\?|$)/i.test(embedPath);
        var loadAttr = eager ? ' loading="eager" fetchpriority="high" decoding="async"' : ' loading="lazy" decoding="async"';
        var attrs = openAttrs(label, embedPath, isPdf);

        var thumb = isPdf
            ? '<a href="#" class="admin-req-uploads__thumb admin-req-uploads__thumb--pdf"' + attrs + ' title="View full size">' +
                '<i data-lucide="file-text" class="w-6 h-6"></i><span>PDF</span></a>'
            : '<a href="#" class="admin-req-uploads__thumb"' + attrs + ' title="View full size">' +
                '<img src="' + escapeAttr(embedPath) + '" alt="' + escapeAttr(label) + '" class="admin-id-list__image" draggable="false"' + loadAttr + '></a>';

        return '<li class="admin-req-uploads__item">' +
            thumb +
            '<div class="admin-req-uploads__info">' +
            '<p class="admin-req-uploads__label">' + escapeAttr(label) + ' <span class="admin-req-uploads__tag is-required">Required</span></p>' +
            '<div class="admin-req-uploads__actions">' +
            '<button type="button" class="admin-req-uploads__btn" data-id-view-full title="View full size">View full size</button>' +
            '</div></div></li>';
    }

    function renderIdPreviewGrid(frontPath, backPath) {
        var html = idPreviewItem('Valid ID (front)', frontPath, true) + idPreviewItem('Valid ID (back)', backPath, false);
        if (!html) {
            return '<span class="text-xs text-gray-400 italic">No ID files uploaded.</span>';
        }
        return '<div class="admin-id-preview-grid admin-id-list"><ul class="admin-req-uploads__list">' + html + '</ul></div>';
    }

    // "View full size" opens the same viewer as the thumbnail (one trigger per ID keeps Next/Previous right).
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-id-view-full]');
        if (!btn) return;
        var item = btn.closest('.admin-req-uploads__item');
        var thumb = item ? item.querySelector('[data-staff-id-open]') : null;
        if (!thumb) return;
        e.preventDefault();
        thumb.click();
    });

    // Broken ID image → show the "unavailable" state (replaces inline onerror, blocked by CSP).
    // Image error events don't bubble, so listen in the capture phase.
    document.addEventListener('error', function (e) {
        var img = e.target;
        if (!img || img.tagName !== 'IMG') return;
        if (!img.classList.contains('admin-id-preview-image') && !img.classList.contains('admin-id-list__image')) return;
        img.classList.add('admin-id-preview-image--error');
        img.alt = 'Preview unavailable';
    }, true);

    global.AlcrosIdPreview = {
        renderGrid: renderIdPreviewGrid,
        wireCards: function () { /* handled by staff-id-view.js */ },
        resolveUrl: resolveStaffUploadUrl
    };
})(window);
