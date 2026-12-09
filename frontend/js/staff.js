// =========================================
// Staff panel (5_staff.html)
// Spec: pending courier & vehicle approvals, with visual alerts
//       for expired insurance / inspection.
//
// Sprint 2: everything comes from the database through the PHP API (staff session only):
//   accounts  -> people.js (backend/api/accounts/): approve / reject new couriers, edit,
//                disable / enable, remove; edit clients; PROPOSE new staff (pending until
//                the admin approves them on 4_admin.html).
//   vehicles  -> GET  vehicles/list.php     every vehicle with its document states
//                POST vehicles/review.php   {vehicle_id, action: 'approve' | 'reject'}
// Needs data.js (pdpApi) and people.js.
// =========================================
(function () {
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    let vehicles = [];
    let couriers = null;   // people.js manager for the courier accounts

    // --- 1. Rendering ---

    function documentCell(doc) {
        let note = 'Valid';
        if (doc.state === 'expired') note = 'Expired ' + Math.abs(doc.days_left) + ' days ago';
        if (doc.state === 'soon') note = 'Expires in ' + doc.days_left + ' days';
        return `<span class="doc-date doc-${doc.state}">${escapeHtml(doc.date)}<small>${note}</small></span>` +
            (doc.file ? `<small>File: ${escapeHtml(doc.file)}</small>` : '');
    }

    function renderAlerts() {
        const container = document.getElementById('vehicle-alerts');
        const alerts = [];

        vehicles.forEach(function (v) {
            if (v.status === 'Rejected') return;   // not in use, nothing to check
            [['Insurance', v.insurance], ['Inspection', v.inspection]].forEach(function (doc) {
                if (doc[1].state === 'expired') {
                    alerts.push({ level: 'expired', text: `${doc[0]} of ${v.plate} (${v.courier}) expired on ${doc[1].date}.` });
                } else if (doc[1].state === 'soon') {
                    alerts.push({ level: 'soon', text: `${doc[0]} of ${v.plate} (${v.courier}) expires in ${doc[1].days_left} days.` });
                }
            });
            if (v.status === 'Pending') {
                alerts.push({ level: 'updated', text: `${v.plate} (${v.courier}) is waiting for your approval.` });
            }
        });

        container.innerHTML = alerts.length
            ? alerts.map(function (a) { return `<div class="alert alert-${a.level}">${escapeHtml(a.text)}</div>`; }).join('')
            : '<p class="empty-msg">No alerts. All vehicle documents are valid.</p>';
    }

    function vehicleStatusCell(v, expired) {
        let badge = '<span class="badge-pending">Pending</span>';
        if (v.status === 'Approved') badge = expired ? '<span class="badge-expired">Blocked – expired</span>' : '<span class="badge-delivered">Approved</span>';
        if (v.status === 'Rejected') badge = '<span class="badge-expired">Rejected</span>';
        if (v.reviewed_by) badge += '<br><small>by ' + escapeHtml(v.reviewed_by) + '</small>';
        if (v.orders_on_route) badge += `<br><small>On a route now (${v.orders_on_route} order${v.orders_on_route > 1 ? 's' : ''})</small>`;
        return badge;
    }

    function renderVehicles() {
        const tbody = document.getElementById('vehicle-table-body');
        document.getElementById('pending-vehicles-count').textContent =
            vehicles.filter(function (v) { return v.status === 'Pending'; }).length;

        if (vehicles.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="empty-msg">No vehicles registered.</td></tr>';
            return;
        }

        tbody.innerHTML = vehicles.map(function (v) {
            const expired = v.insurance.state === 'expired' || v.inspection.state === 'expired';
            let actions = '';
            if (v.status === 'Pending') {
                // The server checks the same rules again (approve_problem comes from VehicleService)
                actions = `
                    <button class="btn-approve" data-action="approve" data-id="${v.vehicle_id}"
                        ${v.approve_problem ? 'disabled title="' + escapeHtml(v.approve_problem) + '"' : ''}>Approve</button>
                    <button class="btn-reject" data-action="reject" data-id="${v.vehicle_id}"
                        ${v.orders_on_route ? 'disabled title="In use on an active route"' : ''}>Reject</button>`;
                if (v.approve_problem) actions += `<br><small>${escapeHtml(v.approve_problem)}</small>`;
            }
            const courierNote = v.courier_status === 'pending' ? '<br><small>Courier pending</small>'
                : (v.courier_status === 'disabled' ? '<br><small>Courier disabled</small>' : '');

            return `
                <tr class="${expired && v.status !== 'Rejected' ? 'row-expired' : ''}">
                    <td class="order-id">${escapeHtml(v.plate)}</td>
                    <td><strong>${escapeHtml(v.model)}</strong><br><small>${escapeHtml(v.type)} · ${escapeHtml(v.max_weight_kg)} kg · ${escapeHtml(v.max_vol_m3)} m³</small></td>
                    <td>${escapeHtml(v.courier)}${courierNote}</td>
                    <td>${documentCell(v.insurance)}</td>
                    <td>${documentCell(v.inspection)}</td>
                    <td>${vehicleStatusCell(v, expired)}</td>
                    <td><div class="approval-actions">${actions}</div></td>
                </tr>`;
        }).join('');
    }

    function loadVehicles() {
        return pdpApi('vehicles/list.php').then(function (result) {
            if (!result.ok) {
                document.getElementById('vehicle-table-body').innerHTML =
                    `<tr><td colspan="7" class="empty-msg">${escapeHtml(result.body.error || 'Could not load the vehicles.')}</td></tr>`;
                document.getElementById('vehicle-alerts').innerHTML = '';
                return;
            }
            vehicles = result.body.vehicles;
            renderAlerts();
            renderVehicles();
        });
    }

    // --- 2. Approve / reject a vehicle ---

    document.addEventListener('click', function (e) {
        const button = e.target.closest('#vehicle-table-body [data-action]');
        if (!button) return;
        const action = button.dataset.action;
        const v = vehicles.find(function (x) { return String(x.vehicle_id) === button.dataset.id; });
        if (!v) return;
        if (action === 'reject' && !confirm(`Reject ${v.plate}? ${v.courier} cannot use it and has to register it again.`)) return;

        button.disabled = true;
        pdpApi('vehicles/review.php', { vehicle_id: v.vehicle_id, action: action }).then(function (result) {
            if (!result.ok) alert(result.body.error || 'That did not work. Please try again.');
            else if (action === 'approve') alert(`Vehicle ${v.plate} approved. ${v.courier} can now use it on the courier page.`);
            loadVehicles();
            if (couriers) couriers.render();   // the courier rows count approved vehicles
        });
    });

    // --- 3. Start ---

    document.addEventListener('DOMContentLoaded', function () {
        if (!pdpHasAccess(['staff'])) return;   // data.js already shows "No access"

        document.getElementById('pending-couriers-info').textContent =
            'New couriers register on the login page. After you approve them they can log in, ' +
            'and their vehicles appear below for approval.';

        couriers = pdpPeopleManager({
            role: 'courier',
            pendingListId: 'pending-couriers',
            pendingCountId: 'pending-couriers-count',
            listId: 'courier-list',
            countId: 'courier-count',
            onChange: loadVehicles   // approving / disabling a courier changes what can be approved below
        });

        // Staff can edit clients' personal details (clients need no approval, so only "Edit")
        pdpPeopleManager({
            role: 'client',
            listId: 'client-list',
            countId: 'client-count',
            memberActions: ['edit']
        });

        // Staff may propose new staff members; only the admin approves them (4_admin.html)
        pdpPeopleManager({
            role: 'staff',
            pendingListId: 'proposed-staff',
            pendingCountId: 'proposed-staff-count',
            addFormId: 'propose-staff-form',
            proposeOnly: true
        });

        loadVehicles();
    });
})();
