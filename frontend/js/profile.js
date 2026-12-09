// =========================================
// My account (8_profile.html) – every logged-in user sees and edits their OWN details
// Sprint 2: through the PHP API, which only works on the account of the login session:
//   GET  profile/me.php        POST profile/update.php        POST profile/password.php
// The password is checked with password_verify() and stored with password_hash() on the server.
// Needs data.js (pdpApi, pdpHasAccess, pdpFormatCitizenCard, pdpFormatDbDateTime).
// =========================================
(function () {
    // Wrong role / not logged in: data.js already shows the "No access" message
    if (!pdpHasAccess(['client', 'courier', 'staff', 'admin'])) return;

    // Form field name -> name in the API
    const FIELDS = { name: 'name', username: 'username', email: 'email', phone: 'phone', nif: 'nif', citizenCard: 'citizen_card' };
    const API_TO_FIELD = { name: 'name', username: 'username', email: 'email', phone: 'phone', nif: 'nif', citizen_card: 'citizenCard' };
    const STATUS_LABELS = { active: 'Active', pending: 'Waiting for approval', disabled: 'Disabled' };
    const form = document.getElementById('profile-form');
    const msg = document.getElementById('profile-msg');
    const passwordForm = document.getElementById('password-form');
    const passwordMsg = document.getElementById('password-msg');
    let account = null;   // last saved values from the server

    function showMsg(element, type, text) {
        element.className = 'profile-msg ' + (type === 'error' ? 'profile-msg-error' : 'profile-msg-success');
        element.textContent = text;
    }

    function setFieldError(field, text) {
        const input = form.elements[field];
        const error = document.getElementById('profile-' + field + '-error');
        input.classList.toggle('input-error', !!text);
        if (text) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
        if (error) error.textContent = text || '';
    }

    function clearErrors() {
        Object.keys(FIELDS).forEach(function (field) { setFieldError(field, ''); });
    }

    function renderFacts(user) {
        const facts = [
            ['Role', PDP_ROLE_LABELS[user.role] || user.role],
            ['Status', STATUS_LABELS[user.status] || user.status],
            ['Member since', pdpFormatDbDateTime(user.created_at) || '—']
        ];
        if (user.approved_by) facts.push(['Approved by', user.approved_by]);

        const list = document.getElementById('account-facts');
        list.innerHTML = '';
        facts.forEach(function (fact) {
            const item = document.createElement('div');
            const term = document.createElement('dt');
            const value = document.createElement('dd');
            term.textContent = fact[0];
            value.textContent = fact[1];
            item.append(term, value);
            list.append(item);
        });
        document.getElementById('profile-heading').textContent = user.name;
    }

    function fillForm(user) {
        Object.keys(FIELDS).forEach(function (field) {
            const value = user[FIELDS[field]] || '';
            form.elements[field].value = field === 'citizenCard' ? pdpFormatCitizenCard(value) : value;
        });
        clearErrors();
    }

    function show(user) {
        account = user;
        renderFacts(user);
        fillForm(user);
        // Keep the browser copy (header, other pages) in step with a new name / username
        pdpSave('currentUser', { name: user.name, username: user.username, role: user.role });
        document.querySelectorAll('.btn-login, .btn-account').forEach(function (el) { el.title = user.name; });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearErrors();
        const data = {};
        Object.keys(FIELDS).forEach(function (field) { data[FIELDS[field]] = form.elements[field].value.trim(); });

        pdpApi('profile/update.php', data).then(function (result) {
            if (!result.ok) {
                const field = API_TO_FIELD[result.body.field];
                if (field) setFieldError(field, result.body.error);
                showMsg(msg, 'error', field ? 'Please fix the highlighted field.' : (result.body.error || 'Could not save.'));
                return;
            }
            show(result.body.account);
            showMsg(msg, 'success', 'Your details were saved.');
        });
    });

    // Undo: back to the saved values
    document.getElementById('profile-reset').addEventListener('click', function () {
        if (account) fillForm(account);
        msg.textContent = '';
    });

    // Remove a field's error as soon as the user types
    Object.keys(FIELDS).forEach(function (field) {
        form.elements[field].addEventListener('input', function () { setFieldError(field, ''); });
    });

    passwordForm.addEventListener('submit', function (e) {
        e.preventDefault();
        const current = passwordForm.elements.current.value;
        const next = passwordForm.elements.next.value;
        if (next !== passwordForm.elements.confirm.value) {
            showMsg(passwordMsg, 'error', 'The new passwords do not match.');
            return;
        }
        pdpApi('profile/password.php', { current: current, next: next }).then(function (result) {
            if (!result.ok) {
                showMsg(passwordMsg, 'error', result.body.error || 'Could not change the password.');
                return;
            }
            passwordForm.reset();
            showMsg(passwordMsg, 'success', 'Your password was changed. Use it the next time you log in.');
        });
    });

    pdpApi('profile/me.php').then(function (result) {
        if (!result.ok) {
            showMsg(msg, 'error', result.body.error || 'Could not load your account.');
            return;
        }
        show(result.body.account);
    });
})();
