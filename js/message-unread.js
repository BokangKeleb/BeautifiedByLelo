/* Recipient-scoped badges. Read only the messages present when a thread was rendered. */
(function () {
    'use strict';
    var config = document.querySelector('[data-message-endpoint]');
    if (!config || !window.fetch) return;
    var endpoint = config.getAttribute('data-message-endpoint');
    var csrf = config.getAttribute('data-message-csrf') || '';
    var refreshRunning = false;
    var mutationRunning = false;
    var refreshAgain = false;
    var stateRevision = 0;

    function update(payload) {
        var state = payload.state || payload;
        if (payload.csrf) csrf = payload.csrf;
        if (state.csrf) csrf = state.csrf;
        if (typeof state.unread !== 'number') return;
        var total = Math.max(0, state.unread);
        document.querySelectorAll('[data-message-unread]').forEach(function (node) {
            node.hidden = total === 0;
            if (node.tagName !== 'LI') node.textContent = String(total);
        });
        document.querySelectorAll('[data-message-total]').forEach(function (node) { node.textContent = String(total); });
        document.querySelectorAll('[data-message-account-label]').forEach(function (node) {
            node.setAttribute('aria-label', 'Account menu' + (total ? ', ' + total + ' unread messages and updates' : ''));
        });
        document.querySelectorAll('[data-message-thread-unread]').forEach(function (node) {
            var count = Math.max(0, Number((state.conversations || {})[node.getAttribute('data-message-thread-unread')]) || 0);
            node.hidden = count === 0;
            node.textContent = count + ' new';
        });
        document.querySelectorAll('[data-message-thread]').forEach(function (node) {
            node.classList.toggle('unread', !!Number((state.conversations || {})[node.getAttribute('data-message-thread')]));
        });
        document.querySelectorAll('[data-message-notification-unread]').forEach(function (node) {
            node.hidden = !Number((state.updates || {})[node.getAttribute('data-message-notification-unread')]);
        });
        document.querySelectorAll('[data-message-notification-row]').forEach(function (node) {
            node.classList.toggle('is-unread', !!Number((state.updates || {})[node.getAttribute('data-message-notification-row')]));
        });
    }

    function refresh() {
        if (document.hidden) return;
        if (refreshRunning || mutationRunning) { refreshAgain = true; return; }
        refreshRunning = true;
        var requestRevision = stateRevision;
        fetch(endpoint, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(function (response) { if (!response.ok) throw new Error('Unavailable'); return response.json(); })
            .then(function (payload) { if (requestRevision === stateRevision) update(payload); })
            .catch(function () { /* Keep the last confirmed count if the connection is unavailable. */ })
            .finally(function () {
                refreshRunning = false;
                if (refreshAgain) { refreshAgain = false; refresh(); }
            });
    }

    var mutations = Promise.resolve();
    function markRead(values) {
        mutations = mutations.then(function () {
            mutationRunning = true;
            stateRevision++;
            var body = new URLSearchParams(values);
            body.set('csrf', csrf);
            return fetch(endpoint, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, body: body })
                .then(function (response) { if (!response.ok) throw new Error('Unavailable'); return response.json(); })
                .then(update)
                .catch(function () { /* A failed request leaves the messages unread. */ })
                .finally(function () { mutationRunning = false; refresh(); });
        });
    }

    document.querySelectorAll('details[data-message-id]').forEach(function (thread) {
        // A server-opened thread has already been marked from this same snapshot.
        var wasOpen = thread.open;
        thread.addEventListener('toggle', function () {
            if (thread.open && !wasOpen) {
                markRead({ action: 'read', message_id: thread.getAttribute('data-message-id'), through_reply_id: thread.getAttribute('data-message-through') || '0' });
            }
            wasOpen = thread.open;
        });
    });
    document.querySelectorAll('form[data-message-notification-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            markRead({ action: 'notification_read', notification_id: form.getAttribute('data-message-notification-form') });
        });
    });
    window.addEventListener('focus', refresh);
    window.addEventListener('pageshow', refresh);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
    window.setInterval(refresh, 15000);
    refresh();
})();
