// =========================================
// People manager – one component for both management pages:
//   4_admin.html: the admin manages STAFF (only the admin approves new staff)
//   5_staff.html: staff manage COURIERS, edit CLIENTS and can PROPOSE new staff for the admin
// Sprint 2: the accounts are in the database. Everything goes through the PHP API
// (backend/api/accounts/), which checks the login session and who may do what:
//   GET  accounts/list.php?role=...      POST accounts/action.php  {user_id, action}
//   POST accounts/update.php             POST accounts/create_staff.php
// Needs data.js (pdpApi, pdpFormatDbDateTime, pdpFormatCitizenCard, pdpNormalizeCitizenCard).
//
// Usage:
//   pdpPeopleManager({
//       role: 'staff' | 'courier' | 'client', // which accounts this page manages
//       pendingListId, pendingCountId,    // "waiting for approval" list (approve / reject)
//       listId, countId,                  // approved accounts (edit / disable / enable / remove)
//       addFormId,                        // optional: form to create a new staff account
//       proposeOnly: true,                // optional: the form only PROPOSES an account (the server makes it
//                                         //   pending, the admin approves it); pending rows get no buttons
//       memberActions: ['edit', 'disable', 'remove'],  // optional: buttons per account (default: all three)
//       onChange: function () {...}       // optional: called after every change
//   });
// The extra line per row (vehicles, orders, ...) comes from the server ("details").
// =========================================
function pdpPeopleManager(options) {
    const role = options.role;
    const roleName = { staff: 'staff member', courier: 'courier', client: 'client' }[role] || role;
    const memberActions = options.memberActions || ['edit', 'disable', 'remove'];
    const pendingList = document.getElementById(options.pendingListId);
    const list = document.getElementById(options.listId);
    const addForm = options.addFormId ? document.getElementById(options.addFormId) : null;
    let accounts = [];     // last list from the server
    let editing = null;    // user_id of the row open in the edit form
    let loadError = '';

    function escapeHtml(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // --- rendering ---

    // "912000001" or "+351912000001" -> "+351 912 000 001" (Portuguese country code by default)
    function formatPhone(phone) {
        const digits = String(phone || '').replace(/[^\d+]/g, '');
        if (!digits) return '';
        const match = digits.match(/^(\+\d{1,3})?(\d{9})$/);
        if (!match) return digits;   // unexpected format: show as entered
        const code = match[1] || '+351';
        return code + ' ' + match[2].replace(/(\d{3})(\d{3})(\d{3})/, '$1 $2 $3');
    }

    // Row 1: username + email   ·   Row 2: phone + NIF + citizen card
    function contactLine(u) {
        const first = [u.username ? '@' + u.username : '', u.email].filter(Boolean).map(escapeHtml).join(' · ');
        const second = [u.phone ? 'Phone ' + formatPhone(u.phone) : '', u.nif ? 'NIF ' + u.nif : '',
                        u.citizen_card ? 'Citizen card ' + pdpFormatCitizenCard(u.citizen_card) : '']
            .filter(Boolean).map(escapeHtml).join(' · ');
        return first + (second ? '</div><div class="user-role">' + second : '');
    }

    function pendingRow(u) {
        // A page that only proposes accounts cannot approve them
        const actionsHtml = options.proposeOnly
            ? '<span class="badge-pending">Waiting for admin</span>'
            : `<button type="button" class="btn-approve" data-people-action="approve" data-user="${u.user_id}">Approve</button>
               <button type="button" class="btn-reject" data-people-action="reject" data-user="${u.user_id}">Reject</button>`;
        return `
            <li class="user-item">
                <div>
                    <div class="user-name">${escapeHtml(u.name)}</div>
                    <div class="user-role">${contactLine(u)}</div>
                    <div class="user-role">${escapeHtml('Waiting since ' + pdpFormatDbDateTime(u.created_at))}</div>
                </div>
                <div class="approval-actions">${actionsHtml}</div>
            </li>`;
    }

    function memberRow(u) {
        const active = u.status === 'active';
        const history = [];
        if (u.approved_by) history.push('Approved by ' + u.approved_by);
        if (u.created_at) history.push('Member since ' + pdpFormatDbDateTime(u.created_at));
        return `
            <li class="user-item${active ? '' : ' user-disabled'}">
                <div>
                    <div class="user-name">${escapeHtml(u.name)}</div>
                    <div class="user-role">${contactLine(u)}</div>
                    ${history.length ? `<div class="user-role">${escapeHtml(history.join(' · '))}</div>` : ''}
                    ${u.details ? `<div class="user-role">${escapeHtml(u.details)}</div>` : ''}
                </div>
                <div class="user-actions">
                    <span class="badge ${active ? 'badge-active' : 'badge-disabled'}">${active ? 'ACTIVE' : 'DISABLED'}</span>
                    ${memberActions.indexOf('edit') !== -1 ? `<button type="button" class="btn-edit" data-people-action="edit" data-user="${u.user_id}">Edit</button>` : ''}
                    ${memberActions.indexOf('disable') !== -1 ? `<button type="button" class="btn-edit" data-people-action="${active ? 'disable' : 'enable'}" data-user="${u.user_id}">${active ? 'Disable' : 'Enable'}</button>` : ''}
                    ${memberActions.indexOf('remove') !== -1 ? `<button type="button" class="btn-remove" data-people-action="remove" data-user="${u.user_id}">Remove</button>` : ''}
                </div>
            </li>`;
    }

    // The username is not editable here: only its owner changes it (8_profile.html)
    function editRow(u) {
        return `
            <li class="user-item user-editing">
                <form class="profile-form user-edit-form" data-user="${u.user_id}" novalidate>
                    <div class="profile-field">
                        <label>Full name</label>
                        <input type="text" name="name" value="${escapeHtml(u.name)}" required>
                    </div>
                    <div class="profile-field">
                        <label>Email</label>
                        <input type="email" name="email" value="${escapeHtml(u.email)}" required>
                    </div>
                    <div class="profile-field">
                        <label>Phone</label>
                        <input type="tel" name="phone" value="${escapeHtml(u.phone)}" placeholder="9 digits">
                    </div>
                    <div class="profile-field">
                        <label>NIF</label>
                        <input type="text" name="nif" value="${escapeHtml(u.nif)}" placeholder="9 digits">
                    </div>
                    <div class="profile-field">
                        <label>Citizen card number</label>
                        <input type="text" name="citizenCard" value="${escapeHtml(pdpFormatCitizenCard(u.citizen_card))}" placeholder="e.g. 12345678 9 ZZ4" maxlength="16">
                    </div>
                    <div class="profile-actions">
                        <button type="submit" class="btn-save">Save</button>
                        <button type="button" class="btn-edit" data-people-action="cancel">Cancel</button>
                        <span class="profile-msg" role="status"></span>
                    </div>
                </form>
            </li>`;
    }

    function render() {
        const pending = accounts.filter(function (u) { return u.status === 'pending'; });
        const members = accounts.filter(function (u) { return u.status !== 'pending'; });

        if (options.pendingCountId) document.getElementById(options.pendingCountId).textContent = pending.length;
        if (options.countId) {
            const activeCount = members.filter(function (u) { return u.status === 'active'; }).length;
            document.getElementById(options.countId).textContent = activeCount + ' / ' + members.length;
        }

        const errorHtml = `<p class="empty-msg">${escapeHtml(loadError)}</p>`;
        if (pendingList) {
            pendingList.innerHTML = loadError ? errorHtml : (pending.length
                ? pending.map(pendingRow).join('')
                : `<p class="empty-msg">No ${roleName}s waiting for approval.</p>`);
        }
        if (list) {
            list.innerHTML = loadError ? errorHtml : (members.length
                ? members.map(function (u) { return u.user_id === editing ? editRow(u) : memberRow(u); }).join('')
                : `<p class="empty-msg">No ${roleName}s yet.</p>`);
        }
    }

    // Reads the accounts from the server again and redraws
    function load() {
        return pdpApi('accounts/list.php?role=' + encodeURIComponent(role)).then(function (result) {
            loadError = result.ok ? '' : (result.body.error || 'Could not load the accounts.');
            accounts = result.ok ? result.body.accounts : [];
            render();
        });
    }

    function changed() {
        return load().then(function () {
            if (options.onChange) options.onChange();
        });
    }

    // --- actions ---

    const confirmText = {
        reject: function (u) { return `Reject ${u.name}? The account will be deleted.`; },
        disable: function (u) { return `Disable ${u.name}? They will not be able to log in until enabled again.`; },
        remove: function (u) {
            return `Remove ${u.name} permanently?\n\nOnly accounts without any history can be removed ` +
                   `(no orders, deliveries or approvals). Otherwise disable the account instead.`;
        }
    };

    function runAction(action, u) {
        if (confirmText[action] && !confirm(confirmText[action](u))) return;
        pdpApi('accounts/action.php', { user_id: u.user_id, action: action }).then(function (result) {
            if (!result.ok) alert(result.body.error || 'That did not work. Please try again.');
            else if (action === 'approve') alert(result.body.message);
            changed();
        });
    }

    function onClick(e) {
        const button = e.target.closest('[data-people-action]');
        if (!button) return;
        const action = button.dataset.peopleAction;
        const user = accounts.find(function (u) { return String(u.user_id) === button.dataset.user; }) || null;
        if (action === 'cancel') { editing = null; render(); return; }
        if (!user) return;
        if (action === 'edit') { editing = user.user_id; render(); return; }
        editing = null;
        runAction(action, user);
    }

    function showFormMessage(msg, type, text) {
        msg.className = 'profile-msg ' + (type === 'error' ? 'profile-msg-error' : 'profile-msg-success');
        msg.textContent = text;
    }

    function saveEdit(form) {
        const msg = form.querySelector('.profile-msg');
        const data = {
            user_id: Number(form.dataset.user),
            name: form.elements.name.value.trim(),
            email: form.elements.email.value.trim(),
            phone: form.elements.phone.value.replace(/\s/g, ''),
            nif: form.elements.nif.value.trim(),
            citizen_card: pdpNormalizeCitizenCard(form.elements.citizenCard.value)
        };
        pdpApi('accounts/update.php', data).then(function (result) {
            if (!result.ok) return showFormMessage(msg, 'error', result.body.error || 'Could not save.');
            editing = null;
            changed();
        });
    }

    // Admin: the new staff member is active straight away. Staff: the server makes it pending (proposed).
    function addAccount(form) {
        const msg = form.querySelector('.profile-msg');
        const v = function (name) { return form.elements[name].value.trim(); };
        const data = {
            name: v('name'), username: v('username'), email: v('email'),
            phone: v('phone').replace(/\s/g, ''), nif: v('nif'),
            citizen_card: pdpNormalizeCitizenCard(v('citizenCard')), password: form.elements.password.value
        };
        const button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        pdpApi('accounts/create_staff.php', data).then(function (result) {
            if (button) button.disabled = false;
            if (!result.ok) return showFormMessage(msg, 'error', result.body.error || 'Could not add the account.');
            form.reset();
            showFormMessage(msg, 'success', result.body.account.status === 'pending'
                ? `${data.name} was proposed. The admin has to approve the account before they can log in.`
                : `${data.name} was added and can log in with ${data.email}.`);
            changed();
        });
    }

    // --- start ---

    [pendingList, list].forEach(function (el) {
        if (el) el.addEventListener('click', onClick);
    });
    if (list) {
        list.addEventListener('submit', function (e) {
            if (!e.target.classList.contains('user-edit-form')) return;
            e.preventDefault();
            saveEdit(e.target);
        });
    }
    if (addForm) {
        addForm.addEventListener('submit', function (e) {
            e.preventDefault();
            addAccount(addForm);
        });
    }

    load();
    return { render: load };
}
