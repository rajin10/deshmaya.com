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


    // Double-tap guard (V62): slow net e payment/salary/broadcast button
    // dubar tap hole duplicate submit hote parto. POST form ekbar submit
    // hole lock; confirm cancel hole (defaultPrevented) lock hobe na.
    // Button disable setTimeout e, jate clicked button er name/value
    // form data theke bad na pore. 10s por / back page e unlock.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.tagName !== 'FORM' || event.defaultPrevented) return;
        if ((form.method || 'get').toLowerCase() !== 'post') return;
        if (form.dataset.dmSubmitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.dmSubmitting = '1';
        form.setAttribute('aria-busy', 'true');
        window.setTimeout(function () {
            form.querySelectorAll('button[type="submit"], input[type="submit"]')
                .forEach(function (btn) { btn.disabled = true; });
        }, 0);
        window.setTimeout(function () { unlockForm(form); }, 10000);
    });

    function unlockForm(form) {
        delete form.dataset.dmSubmitting;
        form.removeAttribute('aria-busy');
        form.querySelectorAll('button[type="submit"], input[type="submit"]')
            .forEach(function (btn) { btn.disabled = false; });
    }

    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-dm-submitting="1"]').forEach(unlockForm);
    });

    // Date range guard (V70): leave/export/market/correction form e "to"
    // date "from" er age diye submit hole server error ba faka result asto,
    // client e badha chilo na. Ekhon same form er pair e min/max link:
    // from bodlale to.min, to bodlale from.max. Check-out check-in er porei
    // hote hobe (server o tai bole), tai sekhane min = check-in + 1 minute.
    // User er value bodlano hoy na; ulta hole browser submit er somoy bole.
    // Server validation ager motoi thaklo.
    var dmRangePairs = [
        ['from_date', 'to_date', false],
        ['from', 'to', false],
        ['check_in_at', 'check_out_at', true]
    ];

    function dmPlusOneMinute(value) {
        var when = new Date(value);
        if (isNaN(when.getTime())) return value;
        when.setMinutes(when.getMinutes() + 1);
        function pad(n) { return String(n).padStart(2, '0'); }
        return when.getFullYear() + '-' + pad(when.getMonth() + 1) + '-' + pad(when.getDate())
            + 'T' + pad(when.getHours()) + ':' + pad(when.getMinutes());
    }

    function dmSyncRange(form, pair) {
        var from = form.querySelector('input[name="' + pair[0] + '"]');
        var to = form.querySelector('input[name="' + pair[1] + '"]');
        if (!from || !to) return;
        if (from.value) {
            to.min = pair[2] ? dmPlusOneMinute(from.value) : from.value;
        } else {
            to.removeAttribute('min');
        }
        if (to.value) {
            from.max = to.value;
        } else {
            from.removeAttribute('max');
        }
    }

    function dmSyncAllRanges() {
        document.querySelectorAll('form').forEach(function (form) {
            dmRangePairs.forEach(function (pair) { dmSyncRange(form, pair); });
        });
    }

    // Delegation, jate Livewire poll e DOM bodlaleo guard thake.
    ['input', 'change'].forEach(function (eventName) {
        document.addEventListener(eventName, function (event) {
            var input = event.target;
            if (!input || input.tagName !== 'INPUT' || !input.form) return;
            dmRangePairs.forEach(function (pair) {
                if (input.name === pair[0] || input.name === pair[1]) {
                    dmSyncRange(input.form, pair);
                }
            });
        });
    });

    // File size guard (V71): boro file ba beshi file select kore submit
    // korle server reject korto, user bujhto na keno (limit label e chilo
    // na). Ekhon select er somoyei check: limit server er tai
    // (data-dm-max-kb / data-dm-max-files), beshi hole short message diye
    // input clear, jate doomed submit na jay. Server validation ager motoi.
    document.addEventListener('change', function (event) {
        var input = event.target;
        if (!input || input.tagName !== 'INPUT' || input.type !== 'file') return;
        var maxKb = parseInt(input.getAttribute('data-dm-max-kb') || '0', 10);
        var maxFiles = parseInt(input.getAttribute('data-dm-max-files') || '0', 10);
        var allowedExt = (input.getAttribute('data-dm-ext') || '')
            .split(',').filter(Boolean);
        if (!maxKb && !maxFiles && !allowedExt.length) return;
        var files = input.files ? Array.prototype.slice.call(input.files) : [];
        var problem = '';
        // Type guard (V82): picker age image/*, audio/* bolto, kintu server
        // sudhu nirdishto type ney (HEIC/FLAC/SVG inbox e reject hoto).
        // Ekhon select er somoyei bola hoy, doomed submit jay na.
        if (allowedExt.length) {
            var badType = files.filter(function (file) {
                var ext = (file.name.split('.').pop() || '').toLowerCase();
                return allowedExt.indexOf(ext) === -1;
            });
            if (badType.length) {
                problem = '"' + badType[0].name + '" type is not allowed. '
                    + 'Please pick another file.';
            }
        }
        if (!problem && maxFiles && files.length > maxFiles) {
            problem = 'Up to ' + maxFiles + ' files. Please pick fewer.';
        } else if (maxKb) {
            var tooBig = files.filter(function (file) { return file.size > maxKb * 1024; });
            if (tooBig.length) {
                problem = '"' + tooBig[0].name + '" is too big. Max '
                    + Math.round(maxKb / 1024) + ' MB per file.';
            }
        }
        if (problem) {
            window.alert(problem);
            input.value = '';
        }
    });

    dmSyncAllRanges();

    send();
    window.setInterval(send, intervalMs);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && Date.now() - lastSentAt > 60000) {
            send();
        }
    });
})();
