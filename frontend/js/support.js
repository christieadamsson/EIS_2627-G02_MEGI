// =========================================
// Staff panel (5_staff.html): "Customer Requests"
// Messages sent through the customer service form (7_customerservice.html), newest first,
// open ones on top. Staff mark a request as handled after answering the customer by email.
//   GET  backend/api/support/list.php            (staff session only)
//   POST backend/api/support/mark_handled.php    {request_id}
// Needs data.js (pdpApi, pdpFormatDbDateTime).
// =========================================
(function () {
    let requests = [];

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function orderNote(r) {
        if (!r.tracking) return '';
        if (r.order_id === null) return ` · ${escapeHtml(r.tracking)} <small>(no such order)</small>`;
        return ` · ${escapeHtml(r.tracking)} <small>(order ${escapeHtml(r.order_status)})</small>`;
    }

    function render() {
        const list = document.getElementById('support-list');
        document.getElementById('open-requests-count').textContent =
            requests.filter(function (r) { return r.status === 'Open'; }).length;

        if (requests.length === 0) {
            list.innerHTML = '<li class="empty-msg">No customer requests yet.</li>';
            return;
        }

        list.innerHTML = requests.map(function (r) {
            const open = r.status === 'Open';
            const right = open
                ? `<button class="btn-approve" data-request="${r.request_id}">Mark as handled</button>`
                : `<span class="support-done">Handled${r.handled_by ? ' by ' + escapeHtml(r.handled_by) : ''}` +
                  `<small>${escapeHtml(pdpFormatDbDateTime(r.handled_at))}</small></span>`;
            return `
                <li class="user-item support-item${open ? ' support-open' : ''}">
                    <div class="support-body">
                        <div class="user-name">#${r.request_id} · ${escapeHtml(r.name)}</div>
                        <div class="user-role">
                            <a href="mailto:${encodeURIComponent(r.email)}">${escapeHtml(r.email)}</a>${orderNote(r)}
                            · ${escapeHtml(pdpFormatDbDateTime(r.created_at))}
                        </div>
                        <p class="support-message">${escapeHtml(r.message)}</p>
                    </div>
                    <div class="approval-actions">${right}</div>
                </li>`;
        }).join('');
    }

    function load() {
        return pdpApi('support/list.php').then(function (result) {
            if (!result.ok) {
                document.getElementById('support-list').innerHTML =
                    `<li class="empty-msg">${escapeHtml(result.body.error || 'Could not load the customer requests.')}</li>`;
                return;
            }
            requests = result.body.requests;
            render();
        });
    }

    document.addEventListener('click', function (e) {
        const button = e.target.closest('#support-list [data-request]');
        if (!button) return;
        button.disabled = true;
        pdpApi('support/mark_handled.php', { request_id: Number(button.dataset.request) }).then(function (result) {
            if (!result.ok) alert(result.body.error || 'That did not work. Please try again.');
            load();
        });
    });

    document.addEventListener('DOMContentLoaded', function () {
        if (!pdpHasAccess(['staff'])) return;   // data.js already shows "No access"
        load();
    });
})();
