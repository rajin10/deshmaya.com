/*
 * Desh Maya presence heartbeat (dashboard Step 3).
 * Sends a passive "active now" signal on load, every 5 minutes and
 * when the tab becomes visible again. Tracks only THAT interaction
 * happened (timestamp/boolean) - never keystroke content, never
 * screenshots. Presence is not attendance.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    var url = (script && script.dataset.heartbeatUrl) || '/presence/heartbeat';
    var intervalMinutes = parseInt((script && script.dataset.heartbeatMinutes) || '5', 10);
    if (!intervalMinutes || intervalMinutes < 1) intervalMinutes = 5;
    var intervalMs = intervalMinutes * 60 * 1000;

    var activitySinceLastSend = true; // page load itself is activity
    var lastSentAt = 0;

    function markActivity() {
        activitySinceLastSend = true;
    }

    ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach(function (eventName) {
        window.addEventListener(eventName, markActivity, { passive: true });
    });

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.content) return meta.content;
        var match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        return match ? decodeURIComponent(match[1]) : '';
    }

    function send() {
        if (document.hidden) return; // no beat from hidden tab
        var now = Date.now();
        if (now - lastSentAt < 30000) return; // avoid bursts
        lastSentAt = now;

        var payload = {
            activity_recent: activitySinceLastSend,
            path: window.location.pathname
        };
        activitySinceLastSend = false;

        fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload)
        }).then(function (response) {
            if (!response.ok) {
                // Session expired / server error: keep activity for retry.
                activitySinceLastSend = true;
            }
        }).catch(function () {
            // Offline or session expired: stay quiet, next beat retries.
            activitySinceLastSend = true;
        });
    }

    send();
    window.setInterval(send, intervalMs);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && Date.now() - lastSentAt > 60000) {
            send();
        }
    });
})();
