// =========================================
// Admin panel (4_admin.html) – analytics dashboard + managing STAFF
//
// Dashboard (spec §6): live from the database through GET backend/api/admin/stats.php
//   orders by state, gains by month, delivery speed, RTO incident rate,
//   active couriers, vehicles by type, deliveries of the last 7 days.
//   The page only DISPLAYS these numbers – every count/sum is done in SQL (StatsRepository.php).
//   Opened without the PHP server (Live Server / file), it falls back to the Sprint 1 prototype
//   numbers from localStorage, like the courier page does.
//
// Still from localStorage (not on the database yet):
//   "registeredUsers" -> all accounts (data.js). The admin approves, edits,
//                        disables and removes staff (shared component in people.js).
//   "pdpOrders"       -> orders shared with client/courier pages (data.js) – prototype fallback only
//   "pdpVehicles"     -> vehicles audited by staff (data.js, staff.js) – prototype fallback only
// =========================================
(function () {
    const DAY = 24 * 60 * 60 * 1000;
    const WARNING_DAYS = 30;
    const ADMIN_API = '../../backend/api/admin/';
    const STATS_API = ADMIN_API + 'stats.php';

    // TEMPORARY until the backend login exists: tell PHP which demo admin this is (like WP1–WP4).
    // TODO(login): remove the X-Demo-User header – PHP will use the session instead.
    function demoHeaders() {
        const me = pdpCurrentUser();
        return { 'X-Demo-User': me && me.username ? me.username : '' };
    }

    // --- 1. Helpers ---

    function daysUntil(dateString) {
        const today = new Date(new Date().toISOString().slice(0, 10));
        return Math.round((new Date(dateString) - today) / DAY);
    }

    // --- 2. Operational KPIs ---

    function calculateKpis() {
        const orders = pdpGetOrders();
        const users = pdpGetUsers();
        // Only vehicles of real courier accounts (same list as the staff page)
        const vehicles = pdpCourierVehicles();
        function count(role, status) {
            return users.filter(function (u) { return u.role === role && (!status || u.status === status); }).length;
        }

        const delivered = orders.filter(function (o) { return o.status === PDP_STATUS.COMPLETED; }).length;
        const inTransit = orders.filter(function (o) { return o.status === PDP_STATUS.IN_PROGRESS; }).length;
        // Waiting under "Available orders" on the courier page
        const unassigned = orders.filter(function (o) { return !o.courier && o.status === PDP_STATUS.INITIATED; }).length;
        const deliveryRate = orders.length ? Math.round((delivered / orders.length) * 100) : 0;

        const activeCouriers = count('courier', PDP_USER_STATUS.ACTIVE);
        const pendingCouriers = count('courier', PDP_USER_STATUS.PENDING);
        const activeStaff = count('staff', PDP_USER_STATUS.ACTIVE);
        const pendingStaff = count('staff', PDP_USER_STATUS.PENDING);
        const disabledStaff = count('staff', PDP_USER_STATUS.DISABLED);
        const clients = count('client');

        let expiredDocs = 0;
        let expiringDocs = 0;
        vehicles.forEach(function (v) {
            [v.insuranceExpiry, v.inspectionExpiry].forEach(function (date) {
                const left = daysUntil(date);
                if (left < 0) expiredDocs++;
                else if (left <= WARNING_DAYS) expiringDocs++;
            });
        });
        const approvedVehicles = vehicles.filter(function (v) { return v.status === 'Approved'; }).length;
        const pendingVehicles = vehicles.filter(function (v) { return v.status === 'Pending'; }).length;

        return [
            { group: 'Orders', items: [
                { title: 'Orders in system', value: orders.length },
                { title: 'In transit', value: inTransit },
                { title: 'Delivered', value: deliveryRate + '%', note: delivered + ' of ' + orders.length },
                { title: 'Unassigned', value: unassigned, warn: unassigned > 0 }
            ] },
            { group: 'Fleet', items: [
                { title: 'Approved vehicles', value: approvedVehicles },
                { title: 'Vehicles to review', value: pendingVehicles, warn: pendingVehicles > 0 },
                { title: 'Expired documents', value: expiredDocs, danger: expiredDocs > 0 },
                { title: 'Expiring in 30 days', value: expiringDocs, warn: expiringDocs > 0 }
            ] },
            { group: 'People', items: [
                { title: 'Active couriers', value: activeCouriers },
                { title: 'Couriers to approve', value: pendingCouriers, warn: pendingCouriers > 0 },
                { title: 'Active staff', value: activeStaff, note: disabledStaff ? disabledStaff + ' disabled' : '' },
                { title: 'Staff to approve', value: pendingStaff, warn: pendingStaff > 0 },
                { title: 'Clients', value: clients }
            ] }
        ];
    }

    function renderKpis() {
        renderKpiGroups(calculateKpis());
    }

    function renderKpiGroups(groups) {
        const container = document.getElementById('kpi-container');
        if (!container) return;

        container.innerHTML = groups.map(function (group) {
            return `
                <div class="kpi-group">
                    <h3 class="kpi-group-title">${group.group}</h3>
                    <div class="kpi-grid">
                        ${group.items.map(function (k) {
                            const state = k.danger ? 'kpi-danger' : (k.warn ? 'kpi-warn' : '');
                            return `
                                <div class="kpi-item ${state}">
                                    <div class="stat-title">${k.title}</div>
                                    <div class="kpi-value">${k.value}</div>
                                    ${k.note ? `<div class="kpi-note">${k.note}</div>` : ''}
                                </div>`;
                        }).join('')}
                    </div>
                </div>`;
        }).join('');
    }

    // --- 2b. Deliveries chart: completed orders per day, last 7 days ---
    // Same orders as the "Delivered" KPI (status Completed, day = completedAt).

    function deliveriesLastWeek() {
        const orders = pdpGetOrders().filter(function (o) { return o.status === PDP_STATUS.COMPLETED; });
        const days = [];
        for (let i = 6; i >= 0; i--) {
            const date = pdpDaysFromToday(-i);
            days.push({
                label: i === 0 ? 'Today' : new Date(date + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short' }),
                date: date,
                count: orders.filter(function (o) { return pdpDayOf(o.completedAt) === date; }).length
            });
        }
        return days;
    }

    function renderDeliveryChart() {
        const container = document.getElementById('chart-container');
        if (!container) return;

        const days = deliveriesLastWeek();
        const total = days.reduce(function (sum, d) { return sum + d.count; }, 0);
        const max = Math.max(1, Math.max.apply(null, days.map(function (d) { return d.count; })));

        document.getElementById('chart-total').textContent =
            total + ' order(s) delivered in the last 7 days · same data as the "Delivered" KPI above';

        container.innerHTML = days.map(function (d) {
            return `
                <div class="bar-group" title="${d.date}: ${d.count} delivered">
                    <span class="bar-count">${d.count}</span>
                    <div class="bar ${d.count === 0 ? 'bar-zero' : ''}" style="--bar-height: ${(d.count / max) * 100}%;"></div>
                    <span class="bar-day">${d.label}</span>
                </div>`;
        }).join('');
    }

    // --- 2b'. Dashboard from the database (spec §6) ---

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    // One bar chart, using the same look as the deliveries chart. items: [{label, value, shown, title}]
    function renderBars(containerId, items) {
        const container = document.getElementById(containerId);
        if (!container) return;
        const max = Math.max.apply(null, items.map(function (i) { return i.value; }).concat([0]));
        container.innerHTML = items.map(function (i) {
            const height = max > 0 ? (i.value / max) * 100 : 0;
            return `
                <div class="bar-group" title="${escapeHtml(i.title)}">
                    <span class="bar-count">${escapeHtml(i.shown)}</span>
                    <div class="bar ${i.value === 0 ? 'bar-zero' : ''}" style="--bar-height: ${height}%;"></div>
                    <span class="bar-day">${escapeHtml(i.label)}</span>
                </div>`;
        }).join('');
    }

    // 684 -> "11 h 24 min"
    function formatMinutes(minutes) {
        if (minutes == null) return '–';
        const h = Math.floor(minutes / 60);
        const m = minutes % 60;
        if (h >= 24) return Math.floor(h / 24) + ' d ' + (h % 24) + ' h';
        return h > 0 ? h + ' h ' + m + ' min' : m + ' min';
    }

    function setSource(text, warn) {
        const el = document.getElementById('kpi-source');
        if (!el) return;
        el.className = 'data-source' + (warn ? ' data-source-warn' : '');
        el.textContent = text;
    }

    // The KPI boxes, built from the backend's numbers (no counting here)
    function databaseKpis(s) {
        const st = s.orders.by_status;
        const people = s.people;
        const docs = s.vehicles.documents;
        const now = s.revenue.by_month[s.revenue.by_month.length - 1];
        return [
            { group: 'Orders', items: [
                { title: 'Orders in system', value: s.orders.total },
                { title: 'Delivered', value: st['Completed'] || 0 },
                { title: 'In transit', value: st['In Progress'] || 0 },
                { title: 'Accepted, not picked up', value: st['Initiated'] || 0 },
                { title: 'Waiting for a courier', value: st['Pending'] || 0, warn: (st['Pending'] || 0) > 0, note: 'paid, in the dispatch queue' },
                { title: 'Awaiting payment', value: st['Awaiting Payment'] || 0 },
                { title: 'On RTO hold', value: st['RTO Hold'] || 0, warn: (st['RTO Hold'] || 0) > 0 },
                { title: 'Returned to origin', value: st['Returned'] || 0 }
            ] },
            { group: 'Performance', items: [
                { title: 'Gains this month', value: pdpFormatEuro(now ? now.total : 0) },
                { title: 'Gains in total', value: pdpFormatEuro(s.revenue.total), note: 'all successful payments' },
                { title: 'Average delivery time', value: formatMinutes(s.delivery_speed.avg_minutes), note: 'from accepted to delivered' },
                { title: 'RTO incident rate', value: s.rto.rate_pct == null ? '–' : s.rto.rate_pct + '%',
                  note: s.rto.rto + ' of ' + s.rto.weighed + ' weighed order(s)', warn: s.rto.rto > 0 }
            ] },
            { group: 'Fleet', items: [
                { title: 'Approved vehicles', value: s.vehicles.approved },
                { title: 'Vehicles to review', value: s.vehicles.pending, warn: s.vehicles.pending > 0 },
                { title: 'Expired documents', value: docs.expired, danger: docs.expired > 0 },
                { title: 'Expiring in ' + s.vehicles.warning_days + ' days', value: docs.expiring, warn: docs.expiring > 0 }
            ] },
            { group: 'People', items: [
                { title: 'Active couriers', value: people.courier.active },
                { title: 'Couriers to approve', value: people.courier.pending, warn: people.courier.pending > 0 },
                { title: 'Active staff', value: people.staff.active, note: people.staff.disabled ? people.staff.disabled + ' disabled' : '' },
                { title: 'Staff to approve', value: people.staff.pending, warn: people.staff.pending > 0 },
                { title: 'Clients', value: people.client.active }
            ] }
        ];
    }

    function renderDatabaseDashboard(s) {
        renderKpiGroups(databaseKpis(s));

        const days = s.deliveries_by_day;
        const delivered = days.reduce(function (sum, d) { return sum + d.total; }, 0);
        document.getElementById('chart-total').textContent = delivered + ' order(s) delivered in the last 7 days';
        renderBars('chart-container', days.map(function (d, i) {
            const date = new Date(d.date + 'T12:00:00');
            return {
                label: i === days.length - 1 ? 'Today' : date.toLocaleDateString('en-GB', { weekday: 'short' }),
                value: d.total, shown: d.total, title: d.date + ': ' + d.total + ' delivered'
            };
        }));

        const months = s.revenue.by_month;
        const lastSix = months.reduce(function (sum, m) { return sum + m.total; }, 0);
        document.getElementById('gains-total').textContent =
            pdpFormatEuro(lastSix) + ' received in the last ' + months.length + ' months (successful payments, incl. RTO fees)';
        renderBars('gains-chart', months.map(function (m) {
            const date = new Date(m.month + '-01T12:00:00');
            return {
                label: date.toLocaleDateString('en-GB', { month: 'short', year: '2-digit' }),
                value: m.total, shown: pdpFormatEuro(m.total), title: m.month + ': ' + pdpFormatEuro(m.total)
            };
        }));

        const types = s.vehicles.by_type;
        document.getElementById('types-total').textContent = s.vehicles.approved + ' approved vehicle(s)';
        renderBars('types-chart', types.map(function (t) {
            return { label: t.type, value: t.total, shown: t.total, title: t.type + ': ' + t.total + ' approved' };
        }));
    }

    // Sprint 1 prototype numbers (no PHP server): the two new charts need the database
    function renderPrototypeDashboard(reason) {
        renderKpis();
        renderDeliveryChart();
        ['gains', 'types'].forEach(function (id) {
            document.getElementById(id + '-total').textContent = 'Needs the PHP backend and the cms database.';
            document.getElementById(id + '-chart').innerHTML = '';
        });
        setSource(reason, true);
    }

    function loadDashboard() {
        fetch(STATS_API, {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: demoHeaders()
        }).then(function (res) {
            const type = res.headers.get('Content-Type') || '';
            if (type.indexOf('application/json') === -1) throw new Error('no-backend');
            return res.json();
        }).then(function (data) {
            if (!data.success) {
                renderPrototypeDashboard('Could not load the database numbers: ' + data.error + ' Showing the browser prototype instead.');
                return;
            }
            renderDatabaseDashboard(data.stats);
            setSource('Live from the database · updated ' + new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }));
        }).catch(function () {
            renderPrototypeDashboard('Browser prototype numbers: open the site through MAMP/XAMPP with the cms database ' +
                'imported to see the live dashboard.');
        });
    }

    // --- 2b''. CSV import / export (spec §6) ---
    // The browser only sends the file and shows the answer: reading, checking and saving every row
    // happens in PHP (CsvService.php), in one transaction.

    function setupCsv() {
        const exportForm = document.getElementById('csv-export-form');
        const importForm = document.getElementById('csv-import-form');
        if (!exportForm || !importForm) return;
        const exportMsg = document.getElementById('csv-export-msg');
        const importMsg = document.getElementById('csv-import-msg');
        const errorList = document.getElementById('csv-errors');
        const columnsBox = document.getElementById('csv-columns');
        const importBtn = document.getElementById('csv-import-btn');
        let columns = null;   // {users: {required, optional}, ...} from csv_columns.php

        function say(el, type, text) {
            el.className = 'profile-msg' + (type ? ' profile-msg-' + type : '');
            el.textContent = text;
        }

        function noBackend() {
            say(exportMsg, 'error', 'Needs the PHP backend (MAMP/XAMPP).');
            columnsBox.textContent = 'CSV import and export need the PHP backend and the cms database.';
            exportForm.querySelectorAll('button, select').forEach(function (el) { el.disabled = true; });
            importForm.querySelectorAll('button, select, input').forEach(function (el) { el.disabled = true; });
        }

        function showColumns() {
            const table = importForm.elements.table.value;
            if (!columns || !columns[table]) return;
            const c = columns[table];
            const code = function (list) { return list.map(function (n) { return '<code>' + escapeHtml(n) + '</code>'; }).join(' '); };
            columnsBox.innerHTML = 'Columns (first line of the file): ' + code(c.required) +
                (c.optional.length ? '<br>Optional: ' + code(c.optional) : '') +
                (table === 'orders' ? '<br>Give either the three sizes in cm or <code>volume_m3</code>. Orders start as "Awaiting Payment".' : '') +
                (table === 'users' ? '<br>role = client, courier or staff. Passwords are hashed on import.' : '');
        }

        // A CSV comes back as a file; an error comes back as JSON
        function download(url, msgEl) {
            say(msgEl, '', 'Preparing…');
            fetch(url, { cache: 'no-store', credentials: 'same-origin', headers: demoHeaders() })
                .then(function (res) {
                    const type = res.headers.get('Content-Type') || '';
                    if (type.indexOf('text/csv') !== -1) {
                        const match = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
                        return res.blob().then(function (blob) {
                            const link = document.createElement('a');
                            link.href = URL.createObjectURL(blob);
                            link.download = match ? match[1] : 'export.csv';
                            document.body.appendChild(link);
                            link.click();
                            link.remove();
                            setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
                            say(msgEl, 'success', 'Downloaded ' + link.download);
                        });
                    }
                    if (type.indexOf('application/json') === -1) throw new Error('no-backend');
                    return res.json().then(function (data) { say(msgEl, 'error', data.error || 'Download failed'); });
                })
                .catch(function () { say(msgEl, 'error', 'The server could not be reached.'); });
        }

        exportForm.addEventListener('submit', function (e) {
            e.preventDefault();
            download(ADMIN_API + 'export.php?table=' + encodeURIComponent(exportForm.elements.table.value), exportMsg);
        });

        document.getElementById('csv-template-btn').addEventListener('click', function () {
            download(ADMIN_API + 'export.php?template=1&table=' + encodeURIComponent(importForm.elements.table.value), importMsg);
        });

        importForm.elements.table.addEventListener('change', function () {
            showColumns();
            say(importMsg, '', '');
            errorList.innerHTML = '';
        });

        importForm.addEventListener('submit', function (e) {
            e.preventDefault();
            errorList.innerHTML = '';
            const file = importForm.elements.file.files[0];
            if (!file) { say(importMsg, 'error', 'Choose a .csv file first.'); return; }
            if (!/\.csv$/i.test(file.name)) { say(importMsg, 'error', 'Only .csv files can be imported.'); return; }

            const body = new FormData();
            body.append('table', importForm.elements.table.value);
            body.append('file', file);
            importBtn.disabled = true;
            say(importMsg, '', 'Importing… (checking every row)');

            fetch(ADMIN_API + 'import.php', { method: 'POST', credentials: 'same-origin', headers: demoHeaders(), body: body })
                .then(function (res) {
                    const type = res.headers.get('Content-Type') || '';
                    if (type.indexOf('application/json') === -1) throw new Error('no-backend');
                    return res.json();
                })
                .then(function (data) {
                    if (data.success) {
                        say(importMsg, 'success', 'Imported ' + data.imported + ' row(s) into ' + data.table + '.');
                        importForm.elements.file.value = '';
                        loadDashboard();   // the KPIs change with the new data
                        return;
                    }
                    say(importMsg, 'error', data.error);
                    errorList.innerHTML = (data.errors || []).map(function (msg) { return '<li>' + escapeHtml(msg) + '</li>'; }).join('');
                })
                .catch(function () { say(importMsg, 'error', 'The server could not be reached – nothing was imported.'); })
                .then(function () { importBtn.disabled = false; });
        });

        fetch(ADMIN_API + 'csv_columns.php', { cache: 'no-store', credentials: 'same-origin', headers: demoHeaders() })
            .then(function (res) {
                const type = res.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) throw new Error('no-backend');
                return res.json();
            })
            .then(function (data) {
                if (!data.success) { columnsBox.textContent = data.error; return; }
                columns = data.tables;
                showColumns();
            })
            .catch(noBackend);
    }

    // --- 2c. Pricing (spec §5): the admin sets base fee, rate per km and rate per kg ---
    // Saved in the database (pricing_config) through POST backend/api/pricing/update.php - the server
    // prices every new order with these rates. New prices only apply to NEW orders; existing orders
    // keep the price they were created with. Without the PHP server the form works on the browser copy.

    function setupPricing() {
        const form = document.getElementById('pricing-form');
        if (!form) return;
        const msg = document.getElementById('pricing-msg');
        const fields = ['feeBase', 'rateKm', 'rateKg'];

        function readForm() {
            const rates = {};
            fields.forEach(function (f) { rates[f] = form.elements[f].value.trim() === '' ? NaN : Number(form.elements[f].value); });
            return rates;
        }

        // Every rate: a number from 0 to the field's max, with at most 2 decimals (cents)
        function problem(rates) {
            const labels = { feeBase: 'Base fee', rateKm: 'Rate per km', rateKg: 'Rate per kg' };
            for (let i = 0; i < fields.length; i++) {
                const f = fields[i];
                const max = Number(form.elements[f].max);
                if (!Number.isFinite(rates[f])) return labels[f] + ' must be a number.';
                if (rates[f] < 0 || rates[f] > max) return labels[f] + ' must be between €0 and €' + max + '.';
                if (Math.abs(rates[f] * 100 - Math.round(rates[f] * 100)) > 1e-6) {
                    return labels[f] + ' can have at most 2 decimals (cents).';
                }
            }
            return '';
        }

        // The worked example from the specification, with the rates in the form
        function renderExample() {
            const rates = readForm();
            const box = document.getElementById('pricing-example');
            if (problem(rates)) { box.textContent = ''; return; }
            const q = pdpCalculatePrice(15, 3, 0.02, rates);
            box.textContent = 'Example (15 km, 3 kg, 0.02 m³ → ' + q.chargeableKg.toFixed(1) + ' kg chargeable): ' +
                pdpFormatEuro(q.feeBase) + ' + ' + pdpFormatEuro(q.distanceCharge) + ' + ' +
                pdpFormatEuro(q.weightCharge) + ' = ' + pdpFormatEuro(q.total);
        }

        function fill(rates) {
            fields.forEach(function (f) { form.elements[f].value = Number(rates[f]).toFixed(2); });
            renderExample();
        }

        let backendPricing = false;   // true once the rates came from the database

        function renderUpdated() {
            const saved = pdpGetPricing();
            document.getElementById('pricing-updated').textContent = saved.updatedAt
                ? 'Last changed by ' + (saved.updatedBy || 'admin') + ' on ' + pdpFormatDateTime(saved.updatedAt) + '. Applies to new orders only.'
                : 'Using the default prices from the specification. Changes apply to new orders only.';
        }

        form.addEventListener('input', function () { msg.textContent = ''; renderExample(); });
        document.getElementById('pricing-defaults').addEventListener('click', function () {
            fill(PDP_DEFAULT_PRICING);
            msg.className = 'profile-msg';
            msg.textContent = 'Spec defaults filled in – click "Save prices" to use them.';
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            const rates = readForm();
            const error = problem(rates);
            if (error) {
                msg.className = 'profile-msg profile-msg-error';
                msg.textContent = error;
                return;
            }
            if (!pdpHasAccess(['admin'])) {
                msg.className = 'profile-msg profile-msg-error';
                msg.textContent = 'Only a logged-in admin can change prices.';
                return;
            }
            if (!backendPricing) {
                // Prototype mode (no PHP server): browser copy only
                const me = pdpCurrentUser();
                pdpSavePricing(rates, me ? me.name : 'Admin');
                fill(pdpGetPricing());
                renderUpdated();
                msg.className = 'profile-msg profile-msg-success';
                msg.textContent = 'Prices saved in this browser only (no server). New orders here use them.';
                return;
            }
            const button = form.querySelector('button[type=submit]');
            button.disabled = true;
            fetch(PDP_PRICING_API + 'update.php', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ fee_base: rates.feeBase, rate_km: rates.rateKm, rate_kg: rates.rateKg })
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.success) {
                        const names = { fee_base: 'feeBase', rate_km: 'rateKm', rate_kg: 'rateKg' };
                        if (data.field && names[data.field]) form.elements[names[data.field]].focus();
                        throw new Error(data.error || 'The prices could not be saved.');
                    }
                    pdpSave('pdpPricing', pdpPricingFromDb(data.pricing));   // browser copy = database
                    fill(pdpGetPricing());
                    renderUpdated();
                    msg.className = 'profile-msg profile-msg-success';
                    msg.textContent = 'Prices saved in the database. New orders use them from now on.';
                })
                .catch(function (error) {
                    msg.className = 'profile-msg profile-msg-error';
                    msg.textContent = error.message === 'Failed to fetch' ? 'The server could not be reached.' : error.message;
                })
                .finally(function () { button.disabled = false; });
        });

        fill(pdpGetPricing());
        renderUpdated();
        // The real rates come from the database (the browser copy may be old)
        fetch(PDP_PRICING_API + 'rates.php', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (response) {
                if ((response.headers.get('Content-Type') || '').indexOf('application/json') === -1) throw new Error('no-backend');
                return response.json();
            })
            .then(function (data) {
                if (!data.success) throw new Error('no-backend');
                backendPricing = true;
                pdpSave('pdpPricing', pdpPricingFromDb(data.pricing));
                fill(pdpGetPricing());
                renderUpdated();
            })
            .catch(function () { /* prototype mode: keep the browser copy */ });
    }

    // --- 3. Start ---

    document.addEventListener('DOMContentLoaded', function () {
        // Not a logged-in admin: data.js already shows "No access", so do not ask the backend
        if (pdpHasAccess(['admin'])) {
            loadDashboard();
            setupCsv();
        }
        setupPricing();
        // The admin manages staff accounts; every change reloads the KPIs
        pdpPeopleManager({
            role: 'staff',
            pendingListId: 'pending-staff',
            pendingCountId: 'pending-staff-count',
            listId: 'staff-list',
            countId: 'staff-count',
            addFormId: 'add-staff-form',
            formRole: 'admin',   // only the admin adds staff directly
            onChange: loadDashboard
        });
    });
})();
