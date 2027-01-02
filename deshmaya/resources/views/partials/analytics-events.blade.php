{{-- dataLayer events: GTM e prottek event er jonno GA4 Event tag + Custom Event trigger banate hobe.
     Event: whatsapp_click, phone_click, email_click, quote_click, quote_submit, contact_submit, product_view --}}
<script>
(function () {
    window.dataLayer = window.dataLayer || [];
    function pushEvent(name, extra) {
        var payload = { event: name, page_path: window.location.pathname };
        if (extra) { for (var k in extra) payload[k] = extra[k]; }
        window.dataLayer.push(payload);
    }
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a) return;
        var href = a.getAttribute('href') || '';
        var text = (a.textContent || '').trim().slice(0, 80);
        if (/wa\.me|api\.whatsapp\.com|whatsapp:/i.test(href)) pushEvent('whatsapp_click', { link_url: href, link_text: text });
        else if (/^tel:/i.test(href)) pushEvent('phone_click', { link_url: href, link_text: text });
        else if (/^mailto:/i.test(href)) pushEvent('email_click', { link_url: href, link_text: text });
        else if (/request-quote|\/quote/i.test(href)) pushEvent('quote_click', { link_url: href, link_text: text });
    });
    document.addEventListener('submit', function (e) {
        var f = e.target;
        var action = (f.getAttribute && f.getAttribute('action')) || '';
        var isQuote = /request-quote|quote/i.test(action);
        var isContact = /contact/i.test(action);
        if (!isQuote && !isContact) return;
        // One event_id for browser + server copies (deduplication).
        var eventId = (window.crypto && crypto.randomUUID)
            ? crypto.randomUUID()
            : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                var r = Math.random() * 16 | 0;
                return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'analytics_event_id';
        hidden.value = eventId;
        f.appendChild(hidden);
        pushEvent(isQuote ? 'quote_submit' : 'contact_submit',
            { form_action: action, event_id: eventId });
    });
    var m = window.location.pathname.match(/^\/products\/([^\/]+)\/?$/);
    if (m && m[1] !== 'category') {
        pushEvent('product_view', { product_slug: decodeURIComponent(m[1]) });
    }
})();
</script>
