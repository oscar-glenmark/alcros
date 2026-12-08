<?php
/**
 * "Updated Announcement" pop-up for the citizen portal.
 * Shown once per announcement version (set when an admin saves a changed home announcement
 * in System Settings). Visitors who dismiss it will not see it again until the next update.
 */
if (!function_exists('getHomeLatestAnnouncement')) {
    require_once __DIR__ . '/helpers.php';
}

$announcementVersion = trim(getSetting('home_announcement_version', ''));
if ($announcementVersion === '') {
    return;
}

require_once __DIR__ . '/scripts.php';
$announcementPopup = getHomeLatestAnnouncement();
?>
<?= stylesheetTag('public/announcement-popup.css') ?>
<div id="alcros-announcement-overlay"
     class="hidden fixed inset-0 z-[9998] flex items-center justify-center p-4 bg-slate-900/70 backdrop-blur-sm opacity-0"
     role="dialog" aria-modal="true" aria-labelledby="alcros-announcement-title"
     data-version="<?= htmlspecialchars($announcementVersion, ENT_QUOTES, 'UTF-8') ?>">
    <div id="alcros-announcement-panel" class="bg-white rounded-2xl shadow-2xl w-full max-w-lg max-h-[90vh] flex flex-col overflow-hidden border border-blue-100 translate-y-4 scale-95 opacity-0">
        <div class="px-6 pt-6 pb-4 border-b border-blue-100 bg-blue-50">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-11 h-11 bg-blue-600 text-white rounded-xl flex items-center justify-center shrink-0">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                    </div>
                    <div class="min-w-0">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-blue-700">Updated Announcement</p>
                        <h2 id="alcros-announcement-title" class="text-lg font-extrabold text-slate-900 leading-snug"><?= htmlspecialchars($announcementPopup['title']) ?></h2>
                    </div>
                </div>
                <button type="button" id="alcros-announcement-close" class="shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-white transition" aria-label="Close">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
        </div>
        <div class="px-6 py-5 overflow-y-auto text-sm text-slate-600 leading-relaxed space-y-3 flex-1">
            <p class="text-xs font-semibold text-slate-500"><?= htmlspecialchars($announcementPopup['date']) ?></p>
            <p class="whitespace-pre-line"><?= htmlspecialchars($announcementPopup['body']) ?></p>
        </div>
        <div class="px-6 py-4 border-t border-slate-100 bg-white">
            <button type="button" id="alcros-announcement-ack" class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-xl py-3 text-sm font-bold transition">
                Got It
            </button>
        </div>
    </div>
</div>
<?= scriptTag('public/announcement-popup.js') ?>
