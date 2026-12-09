// =========================================
// Login & register page (1_login.html)
// Sprint 2: accounts are in the database. The PHP backend (backend/api/auth/) checks the
// password against a password_hash() value and keeps the login in a PHP session.
// The browser only keeps a copy of {name, username, role} in localStorage ("currentUser")
// so the pages know who is logged in; data.js checks that copy against the server (me.php).
// =========================================

const AUTH_API = '../../backend/api/auth/';

// Sends JSON to an auth endpoint. Always resolves to {status, body}.
function authPost(endpoint, data) {
    return fetch(AUTH_API + endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data)
    }).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (body) {
            return { status: response.status, body: body };
        });
    }).catch(function () {
        return { status: 0, body: { error: 'Could not reach the server. Is MAMP running?' } };
    });
}

// Page each role is sent to after logging in
const rolePages = {
    client: '2_client.html',
    courier: '3_courier.html',
    staff: '5_staff.html',
    admin: '4_admin.html'
};

const roleNames = { client: 'Client', courier: 'Courier', staff: 'Staff', admin: 'Admin' };

const loginForm = document.getElementById('login-form');
const registerForm = document.getElementById('register-form');
const tabLogin = document.getElementById('tab-login');
const tabRegister = document.getElementById('tab-register');
const message = document.getElementById('auth-msg');

const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;


// --- 2. Messages and field errors ---

function showMessage(type, text) {
    message.className = 'auth-msg ' + (type === 'error' ? 'msg-error' : 'msg-success');
    message.textContent = text;
    message.hidden = false;
}

function hideMessage() {
    message.hidden = true;
}

function setFieldError(input, text) {
    input.classList.add('input-error');
    input.setAttribute('aria-invalid', 'true');
    document.getElementById(input.id + '-error').textContent = text;
}

function clearFieldError(input) {
    input.classList.remove('input-error');
    input.removeAttribute('aria-invalid');
    document.getElementById(input.id + '-error').textContent = '';
}

function clearForm(form) {
    form.querySelectorAll('input, select').forEach(clearFieldError);
}

// Remove a field's error as soon as the user changes it
document.querySelectorAll('.auth-form input, .auth-form select').forEach(function (input) {
    input.addEventListener('input', function () {
        clearFieldError(input);
    });
});


// --- 3. Switching between Login and Register ---

function showForm(name) {
    const isLogin = name === 'login';
    loginForm.hidden = !isLogin;
    registerForm.hidden = isLogin;
    tabLogin.classList.toggle('active', isLogin);
    tabRegister.classList.toggle('active', !isLogin);
    tabLogin.setAttribute('aria-selected', isLogin);
    tabRegister.setAttribute('aria-selected', !isLogin);
    hideMessage();
}

tabLogin.addEventListener('click', function () { showForm('login'); });
tabRegister.addEventListener('click', function () { showForm('register'); });

document.querySelectorAll('[data-switch]').forEach(function (link) {
    link.addEventListener('click', function (e) {
        e.preventDefault();
        showForm(link.dataset.switch);
    });
});

// 1_login.html#register opens the register form directly
if (location.hash === '#register') {
    showForm('register');
}


// --- 4. Login ---

loginForm.addEventListener('submit', function (e) {
    e.preventDefault();
    clearForm(loginForm);

    const emailInput = document.getElementById('login-email');
    const passwordInput = document.getElementById('login-password');
    const email = emailInput.value.trim();
    const password = passwordInput.value;
    let valid = true;

    if (email === '') {
        setFieldError(emailInput, 'Please enter your email.');
        valid = false;
    } else if (!emailPattern.test(email)) {
        setFieldError(emailInput, 'Please enter a valid email address.');
        valid = false;
    }

    if (password === '') {
        setFieldError(passwordInput, 'Please enter your password.');
        valid = false;
    }

    if (!valid) {
        showMessage('error', 'Please fill in the highlighted fields.');
        return;
    }

    // The server checks the password and the account status (pending / disabled)
    const button = loginForm.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
    authPost('login.php', { email: email, password: password }).then(function (result) {
        if (button) button.disabled = false;
        if (!result.body.success) {
            passwordInput.value = '';
            showMessage('error', result.body.error || 'Login failed. Please try again.');
            return;
        }
        loggedIn(result.body.user);
    });
});

function loggedIn(user) {
    // Remember who is logged in, so the pages know it (the server keeps the real session)
    pdpSave('currentUser', { name: user.name, username: user.username, role: user.role });

    showMessage('success', 'Welcome, ' + user.name + '! Opening the ' + roleNames[user.role] + ' page…');
    // Came from a link like 1_login.html?next=2_client.html#RR-1042 -> go back there,
    // but only if it is this role's own page
    const next = pdpSafeNext(new URLSearchParams(location.search).get('next'));
    const target = next && next.split('#')[0] === rolePages[user.role] ? next : rolePages[user.role];
    setTimeout(function () {
        window.location.href = target;
    }, 1200);
}


// --- 5. Register ---

registerForm.addEventListener('submit', function (e) {
    e.preventDefault();
    clearForm(registerForm);

    const nameInput = document.getElementById('reg-name');
    const usernameInput = document.getElementById('reg-username');
    const emailInput = document.getElementById('reg-email');
    const phoneInput = document.getElementById('reg-phone');
    const nifInput = document.getElementById('reg-nif');
    const citizenCardInput = document.getElementById('reg-citizen-card');
    const roleInput = document.getElementById('reg-role');
    const passwordInput = document.getElementById('reg-password');
    const confirmInput = document.getElementById('reg-confirm');
    const termsInput = document.getElementById('reg-terms');

    const name = nameInput.value.trim();
    const username = usernameInput.value.trim();
    const email = emailInput.value.trim();
    const phone = phoneInput.value.replace(/\s/g, '');
    const nif = nifInput.value.trim();
    const citizenCard = pdpNormalizeCitizenCard(citizenCardInput.value);
    const role = roleInput.value;
    const password = passwordInput.value;
    let valid = true;

    if (name === '') {
        setFieldError(nameInput, 'Please enter your full name.');
        valid = false;
    }

    if (username === '') {
        setFieldError(usernameInput, 'Please choose a username.');
        valid = false;
    } else if (!/^[A-Za-z0-9._]{3,20}$/.test(username)) {
        setFieldError(usernameInput, '3–20 characters: letters, numbers, dot or underscore.');
        valid = false;
    }

    if (email === '') {
        setFieldError(emailInput, 'Please enter your email.');
        valid = false;
    } else if (!emailPattern.test(email)) {
        setFieldError(emailInput, 'Please enter a valid email address.');
        valid = false;
    }

    if (phone === '') {
        setFieldError(phoneInput, 'Please enter your phone number.');
        valid = false;
    } else if (!/^(\+351)?\d{9}$/.test(phone)) {
        setFieldError(phoneInput, 'Enter 9 digits (optionally starting with +351).');
        valid = false;
    }

    if (nif === '') {
        setFieldError(nifInput, 'Please enter your NIF.');
        valid = false;
    } else if (!/^\d{9}$/.test(nif)) {
        setFieldError(nifInput, 'The NIF must have exactly 9 digits.');
        valid = false;
    }

    if (citizenCard === '') {
        setFieldError(citizenCardInput, 'Please enter your citizen card number.');
        valid = false;
    } else if (!pdpIsValidCitizenCard(citizenCard)) {
        setFieldError(citizenCardInput, 'Use the format on your card, e.g. 12345678 9 ZZ4.');
        valid = false;
    }

    if (role === '') {
        setFieldError(roleInput, 'Please choose a role.');
        valid = false;
    }

    if (password === '') {
        setFieldError(passwordInput, 'Please choose a password.');
        valid = false;
    } else if (password.length < 8 || password.length > 72 || !/[A-Za-z]/.test(password) || !/\d/.test(password)) {
        setFieldError(passwordInput, '8–72 characters, with letters and numbers.');
        valid = false;
    }

    if (confirmInput.value === '') {
        setFieldError(confirmInput, 'Please repeat your password.');
        valid = false;
    } else if (confirmInput.value !== password) {
        setFieldError(confirmInput, 'The passwords do not match.');
        valid = false;
    }

    if (!termsInput.checked) {
        setFieldError(termsInput, 'Please accept the terms to continue.');
        valid = false;
    }

    if (!valid) {
        showMessage('error', 'Please fix the highlighted fields.');
        return;
    }

    // The server checks everything again (and if the username, email or citizen card is taken),
    // stores the password only as a hash, and decides the status:
    // clients can log in right away, couriers and staff need approval first
    const fieldInputs = {
        name: nameInput, username: usernameInput, email: emailInput, phone: phoneInput, nif: nifInput,
        citizen_card: citizenCardInput, role: roleInput, password: passwordInput
    };
    const button = registerForm.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
    authPost('register.php', {
        name: name, username: username, email: email, phone: phone, nif: nif,
        citizen_card: citizenCard, role: role, password: password
    }).then(function (result) {
        if (button) button.disabled = false;
        if (!result.body.success) {
            const input = fieldInputs[result.body.field];
            if (input) setFieldError(input, result.body.error);
            showMessage('error', input ? 'Please fix the highlighted fields.' : (result.body.error || 'Registration failed. Please try again.'));
            return;
        }

        registerForm.reset();
        showForm('login');
        document.getElementById('login-email').value = email;

        if (!result.body.needs_approval) {
            showMessage('success', 'Account created. You can log in now.');
        } else {
            const approver = role === 'courier' ? 'a staff member' : 'an administrator';
            showMessage('success', 'Account created. It must be approved by ' + approver + ' before you can log in.');
        }
    });
});
