// =========================================
// Courier page (3_courier.html) – navigation cockpit
// Needs data.js (sample data + storage helpers) and Leaflet.
//
// Rules from the specification:
// - the courier picks an approved vehicle for the route
// - one active route at a time; a route can hold one or more orders
// - status flow: Initiated -> In Progress -> Completed / Cancelled
// - completing needs a proof of delivery (canvas signature or photo)
// - a cancelled order goes back to the list of available orders
// =========================================

// Logged-in courier (falls back to the demo courier)
let currentUser = null;
try { currentUser = JSON.parse(localStorage.getItem('currentUser')); } catch (e) { currentUser = null; }
let ME = (currentUser && currentUser.role === 'courier') ? currentUser.name : 'Constantino Courier';
document.getElementById('courier-name').textContent = ME;

const message = document.getElementById('courier-msg');
const vehicleSelect = document.getElementById('vehicle-select');
let messageTimer;
let map = null;
let mapLayer = null;
let mapRouteRequestId = 0;
let mapRouteController = null;
const selectedIds = new Set();   // WP2: orders ticked in "Available orders"
let weighOpenId = null;          // WP4: order whose "Weigh" form is open, e.g. '#9'


// --- 0. WP2 backend: PHP REST API in backend/api/routes ---
// When the site runs on the PHP server (MAMP), route data comes from the database and every change is
// checked by the backend (RouteService.php: capacity of the vehicle type, one active route, ...).
// Opened directly as a file, the page keeps using the browser prototype data (data.js) as in Sprint 1.

const ROUTE_API = '../../backend/api/routes/';
const RTO_WEIGH = '../rto/weigh.php';   // WP4 endpoint (backend/api/rto/weigh.php), relative to ROUTE_API
let backend = null;   // last answer of state.php, or null in prototype mode
let busy = false;     // one request at a time (no double clicks)

// GET (no body) or POST with a JSON body; resolves with "data", rejects with the backend's message
// Who the courier is comes from the login session cookie (credentials: 'same-origin'), like dispatch.js (WP3).
function apiRequest(endpoint, body) {
    const headers = { Accept: 'application/json' };
    const options = { cache: 'no-store', credentials: 'same-origin', headers: headers };
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        options.method = 'POST';
        options.body = JSON.stringify(body);
    }
    return fetch(ROUTE_API + endpoint, options).then(function (response) {
        const type = response.headers.get('Content-Type') || '';
        if (type.indexOf('application/json') === -1) throw new Error('no-backend');   // e.g. Live Server: no PHP
        return response.json()
            .catch(function () { throw new Error('The server answered HTTP ' + response.status + ' without data.'); })
            .then(function (answer) {
                if (!answer.success) throw new Error(answer.error || 'The server answered HTTP ' + response.status + '.');
                return answer.data;
            });
    });
}

function loadBackendState() {
    return apiRequest('state.php').then(function (state) {
        backend = state;
        ME = state.courier.name;
        document.getElementById('courier-name').textContent = ME;
        return state;
    });
}

// Runs one change on the server, then reloads everything from the database
function backendAction(endpoint, body, successText) {
    if (busy) return Promise.resolve();
    busy = true;
    document.body.classList.add('is-busy');
    return apiRequest(endpoint, body)
        .then(function (result) {
            return loadBackendState().then(function () {
                render();
                // successText: a text, or a function returning a text or {type, text}
                const text = typeof successText === 'function' ? successText(result) : successText;
                if (text && typeof text === 'object') showMessage(text.type, text.text);
                else showMessage('success', text);
            });
        })
        .catch(function (error) {
            showMessage('error', error.message);
            // Show the real state again (e.g. the vehicle select after a refused change)
            return loadBackendState().then(render).catch(function () { /* keep the last state */ });
        })
        .finally(function () {
            busy = false;
            document.body.classList.remove('is-busy');
        });
}

// Database rows -> the same object shape the prototype uses, so every render function works for both
function dbTime(value) {
    return value ? String(value).replace(' ', 'T') : null;
}

function fromDbOrder(o) {
    return {
        id: '#' + o.order_id,
        dbId: o.order_id,
        // Recipient and address from the order; coordinates only if an (old) order has no address
        recipient: o.recipient || 'Recipient not given',
        address: o.address || 'Drop-off ' + o.dest_lat.toFixed(4) + ', ' + o.dest_lon.toFixed(4),
        product: { description: o.description, category: o.category, weightKg: o.weight_kg, volumeM3: o.volume_m3 },
        status: o.status,
        attempt: o.attempt,
        courierId: o.courier_id,
        courier: o.courier_id === null ? null : (o.courier_id === backend.courier.courier_id ? ME : (o.courier_name || 'Courier ' + o.courier_id)),
        vehicle: o.license_plate || null,
        originLat: o.origin_lat,
        originLng: o.origin_lon,
        destLat: o.dest_lat,
        destLng: o.dest_lon,
        createdAt: dbTime(o.created_at),
        acceptedAt: dbTime(o.accepted_at),
        pickedUpAt: dbTime(o.picked_up_at),
        completedAt: dbTime(o.completed_at),
        pod: o.pod_type ? { type: o.pod_type } : null
    };
}

function fromDbVehicle(v) {
    return {
        dbId: v.vehicle_id,
        plate: v.license_plate,
        model: v.model,
        type: v.type,
        courier: ME,
        maxWeightKg: v.max_weight_kg,   // limits of the vehicle TYPE (WP2)
        maxVolM3: v.max_vol_m3,
        insuranceExpiry: v.insurance_expiry_date,
        inspectionExpiry: v.inspection_expiry_date,
        status: v.approval_status
    };
}

function dbIdOf(id) {
    return Number(String(id).replace('#', ''));
}


// --- 1. Helpers ---

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text == null ? '' : String(text);
    return div.innerHTML;
}

function statusClass(status) {
    if (status === PDP_STATUS.IN_PROGRESS) return 'status-progress';
    if (status === PDP_STATUS.COMPLETED) return 'status-completed';
    if (status === PDP_STATUS.CANCELLED) return 'status-cancelled';
    return 'status-initiated';
}

function showMessage(type, text) {
    message.className = 'courier-msg ' + (type === 'error' ? 'msg-error' : 'msg-success');
    message.textContent = text;
    message.hidden = false;
    clearTimeout(messageTimer);
    messageTimer = setTimeout(function () { message.hidden = true; }, 5000);
    message.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function myVehicles() {
    if (backend) return backend.vehicles.map(fromDbVehicle);
    return pdpGetVehicles().filter(function (v) { return v.courier === ME; });
}

// A vehicle can be used only if staff approved it and its documents are valid
function vehicleProblem(v) {
    if (v.status !== 'Approved') return 'waiting for staff approval';
    if (pdpDaysUntil(v.insuranceExpiry) < 0) return 'insurance expired';
    if (pdpDaysUntil(v.inspectionExpiry) < 0) return 'inspection expired';
    return '';
}

function selectedVehicle() {
    return myVehicles().find(function (v) { return v.plate === vehicleSelect.value; }) || null;
}

function routeOrders(orders) {
    return orders.filter(function (o) {
        return o.courier === ME && (o.status === PDP_STATUS.INITIATED || o.status === PDP_STATUS.IN_PROGRESS);
    });
}

function availableOrders(orders) {
    return orders.filter(function (o) { return !o.courier && o.status === PDP_STATUS.INITIATED; });
}

function completedOrders(orders) {
    return orders.filter(function (o) { return o.courier === ME && o.status === PDP_STATUS.COMPLETED; });
}

function routeWeight(route) {
    return route.reduce(function (sum, o) { return sum + Number(o.product.weightKg); }, 0);
}

function routeVolume(route) {
    return route.reduce(function (sum, o) {
        const volume = Number(o.product.volumeM3);
        return Number.isFinite(volume) && volume >= 0 ? sum + volume : NaN;
    }, 0);
}

function exceedsVolumeCapacity(volume, vehicle, orderCount) {
    const capacity = Number(vehicle.maxVolM3);
    const tolerance = Number.EPSILON * Math.max(1, orderCount) * Math.max(1, capacity);
    return volume > capacity + tolerance;
}

function updateOrder(id, changes) {
    const orders = pdpGetOrders();
    const order = orders.find(function (o) { return o.id === id; });
    Object.assign(order, changes);
    pdpSaveOrders(orders);
    return order;
}


// --- 2. Rendering ---

function renderVehicleSelect(route, started) {
    const vehicles = myVehicles();
    const saved = localStorage.getItem('pdpCourierVehicle');
    const routeVehicle = started ? route[0].vehicle : null;

    vehicleSelect.innerHTML = '';
    if (vehicles.length === 0) {
        vehicleSelect.innerHTML = '<option value="">No vehicles registered</option>';
    }

    vehicles.forEach(function (v) {
        const problem = vehicleProblem(v);
        const option = document.createElement('option');
        option.value = v.plate;
        option.textContent = v.plate + ' – ' + v.type + ', ' + v.model + ' (max ' + v.maxWeightKg + ' kg)' +
            (problem ? ' – ' + problem : '');
        option.disabled = problem !== '';
        vehicleSelect.appendChild(option);
    });

    if (backend) {
        // The database knows the active vehicle (courier.active_vehicle_id)
        vehicleSelect.value = backend.vehicle ? backend.vehicle.license_plate : '';
        if (!backend.vehicle) {
            vehicleSelect.insertAdjacentHTML('afterbegin', '<option value="" disabled>Choose a vehicle…</option>');
            vehicleSelect.value = '';
        }
        vehicleSelect.disabled = started;
        return;
    }

    // Keep the vehicle of a running route, else the saved choice, else the first usable one
    const usable = vehicles.filter(function (v) { return vehicleProblem(v) === ''; });
    let value = routeVehicle || saved;
    if (!routeVehicle && !usable.some(function (v) { return v.plate === value; })) {
        value = usable.length ? usable[0].plate : '';
    }
    vehicleSelect.value = value || '';
    vehicleSelect.disabled = started;   // no vehicle change during a route
}

// One load bar: "used / limit unit", red when the limit is exceeded
function renderLoadBar(labelId, fillId, used, max, unit, digits) {
    const percent = max ? Math.min(100, (used / max) * 100) : 0;
    document.getElementById(labelId).textContent = used.toFixed(digits) + ' / ' + max + ' ' + unit;
    const fill = document.getElementById(fillId);
    fill.style.width = percent + '%';
    fill.classList.toggle('over', max > 0 && used > max);
}

// WP2: the cumulative weight AND volume of the route against the vehicle's limits
function renderLoad(route) {
    const vehicle = selectedVehicle();
    const volume = routeVolume(route);
    renderLoadBar('load-label', 'load-fill', routeWeight(route), vehicle ? Number(vehicle.maxWeightKg) : 0, 'kg', 1);
    renderLoadBar('volume-label', 'volume-fill', Number.isFinite(volume) ? volume : 0,
        vehicle ? Number(vehicle.maxVolM3) : 0, 'm³', 3);
}

// "Placed 24 Nov 2026, 10:15 · Accepted 24 Nov 2026, 11:02 · ..."
function orderRowDates(order) {
    const parts = ['Placed ' + pdpFormatDateTime(order.createdAt)];
    if (order.acceptedAt) parts.push('Accepted ' + pdpFormatDateTime(order.acceptedAt));
    if (order.pickedUpAt) parts.push('Picked up ' + pdpFormatDateTime(order.pickedUpAt));
    return escapeHtml(parts.join(' · '));
}

// Everything the courier needs to know about the parcel before taking it
function productDetails(product) {
    const p = product || {};
    const weight = Number(p.weightKg);
    const volume = Number(p.volumeM3);
    const volumetric = Number.isFinite(volume) ? volume * 200 : NaN;   // spec: volume (m³) × 200
    const fragile = String(p.category || '').toLowerCase() === 'fragile';

    const chips = [
        { label: 'Category', value: p.category || '—', fragile: fragile },
        { label: 'Weight', value: Number.isFinite(weight) ? weight + ' kg' : '—' },
        { label: 'Volume', value: Number.isFinite(volume) ? volume + ' m³' : '—' },
        { label: 'Volumetric', value: Number.isFinite(volumetric) ? volumetric.toFixed(2) + ' kg' : '—' }
    ];
    return `
        <div class="order-row-product">
            <strong>${escapeHtml(p.description || 'Parcel')}</strong>
            <div class="product-chips">
                ${chips.map(function (c) {
                    return `<span class="product-chip${c.fragile ? ' product-chip-fragile' : ''}">${escapeHtml(c.label)}: ${escapeHtml(c.value)}</span>`;
                }).join('')}
            </div>
        </div>`;
}

function orderRow(order, buttonsHtml) {
    return `
        <div class="order-row">
            <div>
                <div class="order-row-id">${escapeHtml(order.id)}</div>
                <div class="order-row-name">${escapeHtml(order.recipient)}</div>
                <div class="order-row-meta">${escapeHtml(order.address)}${order.attempt > 1 ? ' · attempt ' + order.attempt : ''}</div>
                ${productDetails(order.product)}
                ${weighInfo(order)}
                <div class="order-row-meta">${orderRowDates(order)}</div>
                <span class="status-badge ${statusClass(order.status)}">${escapeHtml(order.status)}</span>
                ${weighForm(order)}
            </div>
            <div class="order-row-actions">${buttonsHtml}${weighButton(order)}</div>
        </div>`;
}


// --- WP4: re-weighting at pickup (backend mode only) ---
// The courier weighs a parcel that is theirs ('Initiated' or 'In Progress'). Heavier than declared ->
// the backend recalculates the price, puts the order on 'RTO Hold' and takes it out of the route.

function canWeigh(order) {
    return !!backend && order.courierId === backend.courier.courier_id &&
        (order.status === PDP_STATUS.INITIATED || order.status === PDP_STATUS.IN_PROGRESS);
}

function lastWeighing(order) {
    if (!backend || !backend.rto) return null;
    return backend.rto.weighed.find(function (w) { return w.order_id === order.dbId; }) || null;
}

function weighButton(order) {
    if (!canWeigh(order)) return '';
    return `<button type="button" class="btn-secondary" data-action="weigh" data-id="${escapeHtml(order.id)}">Weigh</button>`;
}

function weighInfo(order) {
    const w = canWeigh(order) ? lastWeighing(order) : null;
    if (!w) return '';
    const note = w.outcome === 'OK' ? 'not heavier than declared' : 'heavier – the client paid the extra fee';
    return `<div class="weigh-info">Weighed ${escapeHtml(String(w.measured_kg))} kg · ${escapeHtml(pdpFormatDateTime(dbTime(w.checked_at)))}` +
        ` · ${note}</div>`;
}

function weighForm(order) {
    if (!canWeigh(order) || weighOpenId !== order.id) return '';
    return `
        <form class="weigh-form" data-weigh-form="${escapeHtml(order.id)}" novalidate>
            <label>Real weight on the scale (kg)
                <input type="number" name="kg" min="0.01" max="5000" step="0.01" inputmode="decimal" required
                       placeholder="declared ${escapeHtml(String(order.product.weightKg))}">
            </label>
            <button type="submit" class="btn-primary">Save weight</button>
            <button type="button" class="btn-secondary" data-action="weigh-cancel" data-id="${escapeHtml(order.id)}">Cancel</button>
        </form>`;
}

function submitWeight(form) {
    const id = form.dataset.weighForm;
    const input = form.elements.kg;
    const value = input.value.trim().replace(',', '.');
    if (!/^\d+(\.\d{1,2})?$/.test(value) || Number(value) <= 0) {
        input.classList.add('input-error');
        showMessage('error', 'Enter the weight in kg, e.g. 3.25 (at most 2 decimals).');
        return;
    }
    weighOpenId = null;
    backendAction(RTO_WEIGH, { order_id: dbIdOf(id), measured_kg: Number(value) }, function (r) {
        if (r.outcome === 'OK') {
            return 'Order ' + id + ': ' + r.measured_kg + ' kg measured – not heavier than declared (' +
                r.declared_kg + ' kg). Carry on.';
        }
        return { type: 'error', text: 'STOP – order ' + id + ' weighs ' + r.measured_kg + ' kg instead of ' + r.declared_kg +
            ' kg. Do not deliver it: it is on hold until the client pays ' + pdpFormatEuro(r.fee.total_fee) +
            ' or asks for the return.' };
    });
}

// Orders this courier must NOT deliver until the client has decided (shown above "My route")
function renderHolds() {
    const box = document.getElementById('rto-holds');
    const holds = backend && backend.rto ? backend.rto.on_hold : [];
    box.hidden = holds.length === 0;
    box.innerHTML = holds.length === 0 ? '' : '<p class="rto-holds-title">On hold after weighing – do not deliver</p>' +
        holds.map(function (h) {
            return `<div class="rto-hold">
                <strong>#${h.order_id} · ${escapeHtml(h.description)}</strong>
                <span>${escapeHtml(String(h.measured_kg))} kg measured, ${escapeHtml(String(h.declared_kg))} kg declared ·
                      waiting for the client to pay ${escapeHtml(pdpFormatEuro(h.total_fee))} or to ask for the return</span>
            </div>`;
        }).join('');
}

function renderRoute(route, started) {
    const list = document.getElementById('route-list');
    const badge = document.getElementById('route-status');
    const startButton = document.getElementById('btn-start-route');

    if (route.length === 0) {
        list.innerHTML = '<p class="empty-text">Your route is empty. Add orders from the list below.</p>';
    } else {
        list.innerHTML = route.map(function (o) {
            const buttons = o.status === PDP_STATUS.IN_PROGRESS
                ? `<button type="button" class="btn-primary" data-action="complete" data-id="${o.id}">Complete</button>
                   <button type="button" class="btn-danger" data-action="cancel" data-id="${o.id}">Cancel</button>`
                : `<button type="button" class="btn-secondary" data-action="remove" data-id="${o.id}">Remove</button>`;
            return orderRow(o, buttons);
        }).join('');
    }

    badge.textContent = route.length === 0 ? 'No active route' : (started ? 'In Progress' : 'Being planned');
    badge.className = 'status-badge ' + (started ? 'status-progress' : 'status-initiated');
    startButton.hidden = started || route.length === 0;
}

function renderAvailable(available, started) {
    const list = document.getElementById('available-list');
    // Forget ticks of orders that are no longer available
    const ids = available.map(function (o) { return o.id; });
    Array.from(selectedIds).forEach(function (id) { if (ids.indexOf(id) === -1 || started) selectedIds.delete(id); });

    if (available.length === 0) {
        list.innerHTML = '<p class="empty-text">No orders waiting at the moment.</p>';
        renderPoolSelection(available, started);
        return;
    }
    const blocked = started ? 'disabled title="Finish your current route first"' : '';
    list.innerHTML = available.map(function (o) {
        return orderRow(o, `
            <label class="pool-check">
                <input type="checkbox" data-select="${escapeHtml(o.id)}" ${selectedIds.has(o.id) ? 'checked' : ''} ${blocked}>
                Select
            </label>
            <button type="button" class="btn-secondary" data-action="add" data-id="${o.id}" ${blocked}>Add to route</button>`);
    }).join('');
    renderPoolSelection(available, started);
}

// WP2: what the route would weigh with the ticked orders (a preview only - the backend decides)
function renderPoolSelection(available, started) {
    const info = document.getElementById('pool-selection');
    const button = document.getElementById('btn-add-selected');
    const picked = available.filter(function (o) { return selectedIds.has(o.id); });
    button.disabled = started || picked.length === 0;
    button.textContent = picked.length > 1 ? 'Add ' + picked.length + ' selected to route' : 'Add selected to route';
    info.classList.remove('pool-over');

    if (started) {
        info.textContent = 'Finish your current route before planning a new one.';
        return;
    }
    if (picked.length === 0) {
        info.textContent = 'Tick orders to combine them into one route.';
        return;
    }
    const route = currentRoute();
    const vehicle = selectedVehicle();
    const kg = routeWeight(route) + routeWeight(picked);
    const m3 = routeVolume(route) + routeVolume(picked);
    let text = picked.length + ' selected · route would carry ' + kg.toFixed(1) + ' kg and ' + m3.toFixed(3) + ' m³';
    if (vehicle) {
        text += ' (limit ' + vehicle.maxWeightKg + ' kg / ' + vehicle.maxVolM3 + ' m³)';
        if (kg > Number(vehicle.maxWeightKg) || m3 > Number(vehicle.maxVolM3) + 1e-9) {
            text += ' – too much for ' + vehicle.plate + '.';
            info.classList.add('pool-over');
        }
    }
    info.textContent = text;
}

// Every open order of every courier, so colleagues can see who has what.
// WP3 (backend): "Offered to X – 42 s left" comes from dispatch_offer (query 9 in database/wp3_queries.sql).
function deliveryState(o) {
    if (o.status === PDP_STATUS.IN_PROGRESS) return { label: 'On the road', css: 'status-progress', since: o.pickedUpAt };
    if (o.courier) return { label: 'Accepted', css: 'status-initiated', since: o.acceptedAt };
    return { label: 'Waiting for a courier', css: 'status-waiting', since: o.createdAt };
}

function renderAllDeliveries(orders) {
    const body = document.getElementById('all-deliveries-body');
    const open = orders.filter(function (o) {
        // 'Pending' = paid and waiting in the database (backend mode)
        return o.status === PDP_STATUS.INITIATED || o.status === PDP_STATUS.IN_PROGRESS || o.status === 'Pending';
    });
    if (open.length === 0) {
        body.innerHTML = '<tr><td colspan="7" class="empty-text">No open deliveries right now.</td></tr>';
        return;
    }
    // Waiting orders first, then on the road, then accepted; oldest first inside each group
    const rank = function (o) { return !o.courier ? 0 : (o.status === PDP_STATUS.IN_PROGRESS ? 1 : 2); };
    open.sort(function (a, b) {
        return rank(a) - rank(b) || String(a.createdAt || '').localeCompare(String(b.createdAt || ''));
    });
    body.innerHTML = open.map(function (o) {
        const state = deliveryState(o);
        const mine = o.courier === ME;
        const courier = o.courier ? (mine ? o.courier + ' (you)' : o.courier) : '—';
        return `<tr class="${mine ? 'row-mine' : ''}">
            <td><strong>${escapeHtml(o.id)}</strong></td>
            <td>${escapeHtml(o.product.description)} · ${escapeHtml(o.product.weightKg)} kg</td>
            <td>${escapeHtml(o.address)}</td>
            <td>${escapeHtml(courier)}</td>
            <td>${escapeHtml(o.vehicle || '—')}</td>
            <td><span class="status-badge ${state.css}">${escapeHtml(state.label)}</span></td>
            <td>${escapeHtml(pdpFormatDateTime(state.since))}</td>
        </tr>`;
    }).join('');
}

function renderCompleted(completed) {
    const body = document.getElementById('completed-body');
    if (completed.length === 0) {
        body.innerHTML = '<tr><td colspan="6" class="empty-text">No completed orders yet.</td></tr>';
        return;
    }
    body.innerHTML = completed.map(function (o) {
        return `<tr>
            <td><strong>${escapeHtml(o.id)}</strong></td>
            <td>${escapeHtml(o.recipient)}</td>
            <td>${escapeHtml(o.address)}</td>
            <td>${escapeHtml(pdpFormatDateTime(o.completedAt))}</td>
            <td>${escapeHtml(o.vehicle || '')}</td>
            <td><span class="status-badge status-completed">${escapeHtml(o.pod ? o.pod.type : '')}</span></td>
        </tr>`;
    }).join('');
}

function getDestinationPoint(order) {
    if (order.destLat === null || order.destLat === undefined || String(order.destLat).trim() === '' ||
        order.destLng === null || order.destLng === undefined || String(order.destLng).trim() === '') {
        return null;
    }

    const lat = Number(order.destLat);
    const lng = Number(order.destLng);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) {
        return null;
    }
    return [lat, lng];
}

// The route stops of the current mode: route orders in the browser prototype, or the
// backend's ordered waypoints (pickups first, then drop-offs, nearest next stop each time)
function currentRoute() {
    if (backend) return backend.route ? backend.route.orders.map(fromDbOrder) : [];
    return routeOrders(pdpGetOrders());
}

function completedList() {
    return backend ? backend.completed.map(fromDbOrder) : completedOrders(pdpGetOrders());
}

function formatKm(meters) {
    return (meters / 1000).toFixed(1) + ' km';
}

function formatMinutes(seconds) {
    const minutes = Math.max(1, Math.round(seconds / 60));
    return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
}

function waypointLabel(w) {
    const orders = w.order_ids.map(function (id) { return '#' + id; }).join(', ');
    if (w.type === 'pickup') {
        const atDepot = Math.abs(w.lat - PDP_DEPOT.lat) < 1e-4 && Math.abs(w.lon - PDP_DEPOT.lng) < 1e-4;
        return 'Pick up ' + orders + (atDepot ? ' at ' + PDP_DEPOT.name : '');
    }
    const order = backend.route.orders.find(function (o) { return o.order_id === w.order_ids[0]; });
    return 'Deliver ' + orders + (order ? ' – ' + order.description : '');
}

// Numbered marker: dark = pickup, blue = drop-off
function waypointMarker(w) {
    const icon = L.divIcon({
        className: 'stop-marker stop-' + w.type,
        html: '<span>' + w.sequence + '</span>',
        iconSize: [28, 28],
        iconAnchor: [14, 14]
    });
    return L.marker([w.lat, w.lon], { icon: icon, title: waypointLabel(w) }).bindPopup(
        '<strong>Stop ' + w.sequence + '</strong><br>' + escapeHtml(waypointLabel(w)));
}

function renderLegs(waypoints, legs) {
    const list = document.getElementById('route-legs');
    if (!waypoints.length) {
        list.hidden = true;
        list.innerHTML = '';
        return;
    }
    list.innerHTML = waypoints.map(function (w, i) {
        const leg = i > 0 && legs ? legs[i - 1] : null;
        const meta = i === 0 ? 'Start' : (leg ? formatKm(leg.distance) + ' · ' + formatMinutes(leg.duration) : '');
        return `<li class="route-leg route-leg-${w.type}">
            <span class="route-leg-number">${w.sequence}</span>
            <span class="route-leg-text">${escapeHtml(waypointLabel(w))}</span>
            <span class="route-leg-meta">${escapeHtml(meta)}</span>
        </li>`;
    }).join('');
    list.hidden = false;
}

// WP2: multi-waypoint road route from the OSRM API through all pickup and drop-off points
function renderWaypointMap() {
    const routeFeedback = document.getElementById('courier-route-feedback');
    const requestId = ++mapRouteRequestId;
    if (mapRouteController) mapRouteController.abort();
    mapRouteController = null;

    if (!window.L) {
        document.getElementById('courier-map').innerHTML =
            '<p class="empty-text" style="padding:20px;">The map could not load. Check your internet connection.</p>';
        return;
    }
    if (!map) {
        map = L.map('courier-map').setView([PDP_DEPOT.lat, PDP_DEPOT.lng], 14);
        pdpAddTileLayer(map);
    }
    if (mapLayer) mapLayer.remove();
    mapLayer = L.layerGroup().addTo(map);

    const waypoints = backend.route ? backend.route.waypoints : [];
    function drawBase() {
        mapLayer.clearLayers();
        L.marker([PDP_DEPOT.lat, PDP_DEPOT.lng]).addTo(mapLayer)
            .bindPopup('<strong>' + escapeHtml(PDP_DEPOT.name) + '</strong><br>Depot');
        completedList().forEach(function (o) {
            L.circleMarker([o.destLat, o.destLng], { radius: 6, color: '#ffffff', weight: 2, fillColor: '#16a34a', fillOpacity: 1 })
                .addTo(mapLayer).bindPopup(escapeHtml(o.id) + ' – delivered');
        });
    }
    function drawStops() {
        waypoints.forEach(function (w) { waypointMarker(w).addTo(mapLayer); });
    }

    drawBase();
    renderLegs(waypoints, null);
    if (waypoints.length < 2) {
        map.setView([PDP_DEPOT.lat, PDP_DEPOT.lng], 14);
        routeFeedback.textContent = 'Add orders to see the road route through all pickup and drop-off points.';
        routeFeedback.dataset.state = '';
        setTimeout(function () { map.invalidateSize(); }, 100);
        return;
    }

    // Straight dashed line first, so something is visible even if OSRM cannot be reached
    const points = waypoints.map(function (w) { return [w.lat, w.lon]; });
    L.polyline(points, { color: '#0284c7', weight: 4, dashArray: '8 8' }).addTo(mapLayer);
    drawStops();
    map.fitBounds(L.latLngBounds(points), { padding: [40, 40] });
    routeFeedback.textContent = 'Finding the road route through ' + waypoints.length + ' stops…';
    routeFeedback.dataset.state = '';

    const coordinates = points.map(function (p) { return p[1] + ',' + p[0]; }).join(';');
    const routeUrl = 'https://router.project-osrm.org/route/v1/driving/' + coordinates +
        '?overview=full&geometries=geojson&steps=false';
    mapRouteController = new AbortController();
    fetch(routeUrl, { signal: mapRouteController.signal })
        .then(function (response) {
            if (!response.ok) throw new Error('Route service returned HTTP ' + response.status);
            return response.json();
        })
        .then(function (data) {
            if (requestId !== mapRouteRequestId) return;
            const osrmRoute = data.code === 'Ok' && data.routes && data.routes[0];
            if (!osrmRoute || !osrmRoute.geometry || osrmRoute.geometry.coordinates.length < 2) {
                throw new Error('No drivable route was found for these stops.');
            }
            const road = osrmRoute.geometry.coordinates.map(function (p) { return [p[1], p[0]]; });
            drawBase();
            L.polyline(road, { color: '#0284c7', weight: 5 }).addTo(mapLayer);
            drawStops();
            map.fitBounds(L.latLngBounds(road), { padding: [40, 40] });
            renderLegs(waypoints, osrmRoute.legs);
            routeFeedback.textContent = 'Road route through ' + waypoints.length + ' stops: ' +
                formatKm(osrmRoute.distance) + ', about ' + formatMinutes(osrmRoute.duration) + '.';
            routeFeedback.dataset.state = '';
        })
        .catch(function (error) {
            if (error.name === 'AbortError' || requestId !== mapRouteRequestId) return;
            routeFeedback.textContent = 'Road routing is unavailable; showing direct lines between the stops in order.';
            routeFeedback.dataset.state = 'error';
            console.warn('Could not load the courier road route', error);
        });

    setTimeout(function () { map.invalidateSize(); }, 100);
}

function renderMap(route) {
    if (backend) {
        renderWaypointMap();
        return;
    }
    document.getElementById('route-legs').hidden = true;
    const container = document.getElementById('courier-map');
    const routeFeedback = document.getElementById('courier-route-feedback');
    const requestId = ++mapRouteRequestId;
    if (mapRouteController) mapRouteController.abort();
    mapRouteController = null;

    if (!window.L) {
        container.innerHTML = '<p class="empty-text" style="padding:20px;">The map could not load. Check your internet connection.</p>';
        return;
    }

    if (!map) {
        map = L.map('courier-map').setView([PDP_DEPOT.lat, PDP_DEPOT.lng], 14);
        pdpAddTileLayer(map);
    }

    if (mapLayer) mapLayer.remove();
    mapLayer = L.layerGroup().addTo(map);

    // Depot marker (FEUP)
    const depot = [PDP_DEPOT.lat, PDP_DEPOT.lng];
    L.marker(depot).addTo(mapLayer).bindPopup('<strong>' + PDP_DEPOT.name + '</strong><br>Start of every route');

    // Orders already delivered by this courier, in green
    completedOrders(pdpGetOrders()).forEach(function (o) {
        L.circleMarker([o.destLat, o.destLng], { radius: 6, color: '#ffffff', weight: 2, fillColor: '#16a34a', fillOpacity: 1 })
            .addTo(mapLayer)
            .bindPopup(escapeHtml(o.id) + ' – delivered');
    });

    // Order coordinates are selected on the client map and are the route's destination points.
    const stops = route.map(function (order, index) {
        return {
            order: order,
            index: index,
            point: getDestinationPoint(order)
        };
    }).filter(function (stop) { return stop.point !== null; });

    stops.forEach(function (stop) {
        const o = stop.order;
        L.circleMarker(stop.point, { radius: 9, color: '#ffffff', weight: 2, fillColor: '#101923', fillOpacity: 1 })
            .addTo(mapLayer)
            .bindPopup('<strong>Stop ' + (stop.index + 1) + ': ' + escapeHtml(o.id) + '</strong><br>' +
                       escapeHtml(o.recipient) + '<br>' + escapeHtml(o.address));
    });

    const points = [depot].concat(stops.map(function (stop) { return stop.point; }));
    if (stops.length > 0) {
        // Keep a visible direct line if the public routing service is temporarily unavailable.
        const routeLine = L.polyline(points, {
            color: '#0284c7',
            weight: 4,
            dashArray: '8 8'
        }).addTo(mapLayer);
        map.fitBounds(routeLine.getBounds(), { padding: [40, 40] });
    } else {
        map.setView(depot, 14);
    }

    if (route.length !== stops.length) {
        routeFeedback.textContent = 'One or more route stops have no valid destination coordinates. Update the order location to route to those addresses.';
        routeFeedback.dataset.state = 'error';
    } else if (stops.length === 0) {
        routeFeedback.textContent = 'Add an order to preview its road route from the FEUP depot.';
        routeFeedback.dataset.state = '';
    } else {
        routeFeedback.textContent = 'Finding the road route through ' + stops.length + ' stop' +
            (stops.length === 1 ? '' : 's') + '…';
        routeFeedback.dataset.state = '';

        const coordinates = points.map(function (point) {
            return point[1] + ',' + point[0];
        }).join(';');
        const routeUrl = 'https://router.project-osrm.org/route/v1/driving/' + coordinates +
            '?overview=full&geometries=geojson&steps=false';

        mapRouteController = new AbortController();
        fetch(routeUrl, { signal: mapRouteController.signal })
            .then(function (response) {
                if (!response.ok) throw new Error('Route service returned HTTP ' + response.status);
                return response.json();
            })
            .then(function (data) {
                if (requestId !== mapRouteRequestId) return;
                const roadCoordinates = data.code === 'Ok' && data.routes &&
                    data.routes[0] && data.routes[0].geometry && data.routes[0].geometry.coordinates;
                if (!roadCoordinates || roadCoordinates.length < 2) {
                    throw new Error('No drivable route was found for these stops.');
                }

                const roadRoute = roadCoordinates.map(function (point) {
                    return [point[1], point[0]];
                });
                mapLayer.clearLayers();
                L.marker(depot).addTo(mapLayer)
                    .bindPopup('<strong>' + escapeHtml(PDP_DEPOT.name) + '</strong><br>Start of every route');
                completedOrders(pdpGetOrders()).forEach(function (o) {
                    L.circleMarker([o.destLat, o.destLng], {
                        radius: 6, color: '#ffffff', weight: 2, fillColor: '#16a34a', fillOpacity: 1
                    }).addTo(mapLayer).bindPopup(escapeHtml(o.id) + ' – delivered');
                });
                L.polyline(roadRoute, { color: '#0284c7', weight: 5 }).addTo(mapLayer);
                stops.forEach(function (stop) {
                    const o = stop.order;
                    L.circleMarker(stop.point, {
                        radius: 9, color: '#ffffff', weight: 2, fillColor: '#101923', fillOpacity: 1
                    }).addTo(mapLayer).bindPopup('<strong>Stop ' + (stop.index + 1) + ': ' +
                        escapeHtml(o.id) + '</strong><br>' + escapeHtml(o.recipient) + '<br>' +
                        escapeHtml(o.address));
                });
                map.fitBounds(L.latLngBounds(roadRoute), { padding: [40, 40] });
                routeFeedback.textContent = 'Road route shown through the listed stops. Stop markers use each order\'s saved destination coordinates.';
                routeFeedback.dataset.state = '';
            })
            .catch(function (error) {
                if (error.name === 'AbortError' || requestId !== mapRouteRequestId) return;
                routeFeedback.textContent = 'Road routing is unavailable; showing direct lines to the saved destination coordinates.';
                routeFeedback.dataset.state = 'error';
                console.warn('Could not load the courier road route', error);
            });
    }

    setTimeout(function () { map.invalidateSize(); }, 100);
}

function render() {
    let orders, route, available, completed, started, systemOrders;
    if (backend) {
        // WP2: everything from the database (state.php)
        route = currentRoute();
        available = backend.available.map(fromDbOrder);
        completed = backend.completed.map(fromDbOrder);
        orders = backend.open_deliveries.map(fromDbOrder);
        started = !!backend.route && backend.route.status === 'In Progress';
        systemOrders = backend.system_orders;
    } else {
        orders = pdpGetOrders();
        route = routeOrders(orders);
        available = availableOrders(orders);
        completed = completedOrders(orders);
        started = route.some(function (o) { return o.status === PDP_STATUS.IN_PROGRESS; });
        systemOrders = orders.length;
    }

    document.getElementById('stat-route').textContent = route.length;
    document.getElementById('stat-available').textContent = available.length;
    document.getElementById('stat-completed').textContent = completed.length;
    document.getElementById('stat-system-orders').textContent = systemOrders;

    renderVehicleSelect(route, started);
    renderMyVehicles(route, started);
    renderLoad(route);
    renderRoute(route, started);
    renderAvailable(available, started);
    renderCompleted(completed);
    renderAllDeliveries(orders);
    renderMap(route);
    renderHolds();
}


// --- 3. Actions ---

// WP2: pool several ticked orders at once. In backend mode the server checks the combined weight
// and volume and adds all of them or none.
function addSelectedToRoute() {
    const ids = Array.from(selectedIds);
    if (ids.length === 0) return;
    if (backend) {
        backendAction('add.php', { order_ids: ids.map(dbIdOf) }, function (load) {
            selectedIds.clear();
            return ids.length + ' order(s) pooled into your route: ' + load.weight_kg + ' / ' + load.max_weight_kg +
                ' kg and ' + load.volume_m3 + ' / ' + load.max_vol_m3 + ' m³.';
        });
        return;
    }
    // Prototype: check the combined load first, then add all of them (or none)
    const orders = pdpGetOrders();
    const picked = orders.filter(function (o) { return ids.indexOf(o.id) !== -1; });
    const route = routeOrders(orders);
    const vehicle = selectedVehicle();
    if (route.some(function (o) { return o.status === PDP_STATUS.IN_PROGRESS; })) {
        showMessage('error', 'Finish your current route first – only one active route at a time.');
        return;
    }
    if (!vehicle) {
        showMessage('error', 'Please select an approved vehicle first.');
        return;
    }
    const kg = routeWeight(route) + routeWeight(picked);
    const m3 = routeVolume(route) + routeVolume(picked);
    if (kg > vehicle.maxWeightKg) {
        showMessage('error', 'These orders do not fit: the route would weigh ' + kg.toFixed(1) + ' kg, but ' +
            vehicle.plate + ' carries at most ' + vehicle.maxWeightKg + ' kg.');
        return;
    }
    if (!Number.isFinite(m3) || exceedsVolumeCapacity(m3, vehicle, route.length + picked.length)) {
        showMessage('error', 'These orders do not fit: the route would need ' + m3.toFixed(3) + ' m³, but ' +
            vehicle.plate + ' carries at most ' + vehicle.maxVolM3 + ' m³.');
        return;
    }
    const acceptedAt = pdpNow();
    picked.forEach(function (o) { updateOrder(o.id, { courier: ME, acceptedAt: acceptedAt }); });
    selectedIds.clear();
    showMessage('success', picked.length + ' order(s) added to your route.');
    render();
}

function addToRoute(id) {
    if (backend) {
        selectedIds.delete(id);
        backendAction('add.php', { order_ids: [dbIdOf(id)] }, function (load) {
            return id + ' added to your route (' + load.weight_kg + ' / ' + load.max_weight_kg + ' kg, ' +
                load.volume_m3 + ' / ' + load.max_vol_m3 + ' m³).';
        });
        return;
    }
    const orders = pdpGetOrders();
    const route = routeOrders(orders);
    const order = orders.find(function (o) { return o.id === id; });
    const vehicle = selectedVehicle();

    if (route.some(function (o) { return o.status === PDP_STATUS.IN_PROGRESS; })) {
        showMessage('error', 'Finish your current route first – only one active route at a time.');
        return;
    }
    if (!vehicle) {
        showMessage('error', 'Please select an approved vehicle first.');
        return;
    }
    if (routeWeight(route) + Number(order.product.weightKg) > vehicle.maxWeightKg) {
        showMessage('error', order.id + ' does not fit: ' + vehicle.plate + ' (' + vehicle.type +
            ') carries at most ' + vehicle.maxWeightKg + ' kg.');
        return;
    }
    const volume = Number(order.product.volumeM3);
    const routeVolumeM3 = routeVolume(route);
    if (!Number.isFinite(volume) || volume < 0 || !Number.isFinite(routeVolumeM3)) {
        showMessage('error', 'This order or route is missing valid parcel volume information.');
        return;
    }
    if (!Number.isFinite(Number(vehicle.maxVolM3)) || Number(vehicle.maxVolM3) <= 0) {
        showMessage('error', 'The selected vehicle has no valid volume capacity recorded.');
        return;
    }
    if (exceedsVolumeCapacity(routeVolumeM3 + volume, vehicle, route.length + 1)) {
        showMessage('error', order.id + ' does not fit: ' + vehicle.plate + ' (' + vehicle.type +
            ') carries at most ' + vehicle.maxVolM3 + ' m³.');
        return;
    }
    updateOrder(id, { courier: ME, acceptedAt: pdpNow() });
    showMessage('success', id + ' added to your route.');
    render();
}

function removeFromRoute(id) {
    if (backend) {
        backendAction('remove.php', { order_id: dbIdOf(id) }, id + ' removed from your route.');
        return;
    }
    updateOrder(id, { courier: null, acceptedAt: null });
    showMessage('success', id + ' removed from your route.');
    render();
}

function startRoute() {
    if (backend) {
        backendAction('start.php', {}, function (result) {
            return 'Route started with ' + result.orders_started + ' order(s) using ' + result.vehicle + '.';
        });
        return;
    }
    const route = routeOrders(pdpGetOrders());
    const vehicle = selectedVehicle();

    if (route.length === 0) {
        showMessage('error', 'Add at least one order before starting the route.');
        return;
    }
    if (!vehicle) {
        showMessage('error', 'Please select an approved vehicle before starting the route.');
        return;
    }
    if (routeWeight(route) > vehicle.maxWeightKg) {
        showMessage('error', 'The route is too heavy for ' + vehicle.plate + '. Remove an order or choose a bigger vehicle.');
        return;
    }
    const volume = routeVolume(route);
    if (!Number.isFinite(volume)) {
        showMessage('error', 'The route is missing valid parcel volume information.');
        return;
    }
    if (!Number.isFinite(Number(vehicle.maxVolM3)) || Number(vehicle.maxVolM3) <= 0) {
        showMessage('error', 'The selected vehicle has no valid volume capacity recorded.');
        return;
    }
    if (exceedsVolumeCapacity(volume, vehicle, route.length)) {
        showMessage('error', 'The route needs ' + volume.toFixed(4) + ' m³, but ' + vehicle.plate +
            ' carries at most ' + vehicle.maxVolM3 + ' m³. Remove an order or choose a bigger vehicle.');
        return;
    }

    const pickedUpAt = pdpNow();
    route.forEach(function (o) {
        updateOrder(o.id, { status: PDP_STATUS.IN_PROGRESS, vehicle: vehicle.plate, pickedUpAt: pickedUpAt });
    });
    showMessage('success', 'Route started with ' + route.length + ' order(s) using ' + vehicle.plate + '.');
    render();
}

function cancelOrder(id) {
    if (!confirm('Cancel delivery of ' + id + '? The order goes back to the list of available orders.')) return;
    if (backend) {
        backendAction('cancel.php', { order_id: dbIdOf(id) }, function (result) {
            return id + ' was cancelled and returned to the queue.' +
                (result.route_completed ? ' Route finished – you can plan a new one.' : '');
        });
        return;
    }
    const order = pdpGetOrders().find(function (o) { return o.id === id; });
    // This attempt is cancelled; the order returns to the list for a new attempt
    updateOrder(id, { status: PDP_STATUS.INITIATED, courier: null, vehicle: null, attempt: order.attempt + 1,
                      acceptedAt: null, pickedUpAt: null, cancelledAt: pdpNow() });
    showMessage('success', id + ' was cancelled and returned to the available orders (attempt ' + (order.attempt + 1) + ').');
    render();
}


// --- 4. Proof of delivery (signature on a canvas or photo upload) ---

const overlay = document.getElementById('pod-overlay');
const canvas = document.getElementById('signature-canvas');
const ctx = canvas.getContext('2d');
const photoInput = document.getElementById('pod-photo');
const photoPreview = document.getElementById('pod-photo-preview');
const podError = document.getElementById('pod-error');
let podOrderId = null;
let podMode = 'Signature';
let hasSignature = false;
let drawing = false;

function setPodMode(mode) {
    podMode = mode;
    document.getElementById('pod-tab-signature').classList.toggle('active', mode === 'Signature');
    document.getElementById('pod-tab-photo').classList.toggle('active', mode === 'Photo');
    document.getElementById('pod-signature-panel').hidden = mode !== 'Signature';
    document.getElementById('pod-photo-panel').hidden = mode !== 'Photo';
    podError.textContent = '';
}

function clearSignature() {
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    hasSignature = false;
}

function openPod(id) {
    const source = backend ? currentRoute() : pdpGetOrders();
    const order = source.find(function (o) { return o.id === id; });
    if (!order) return;
    podOrderId = id;
    document.getElementById('pod-order-info').textContent = order.id + ' · ' + order.recipient + ' · ' + order.address;
    clearSignature();
    photoInput.value = '';
    photoPreview.hidden = true;
    setPodMode('Signature');
    overlay.hidden = false;
}

function closePod() {
    overlay.hidden = true;
    podOrderId = null;
}

function canvasPoint(e) {
    const rect = canvas.getBoundingClientRect();
    return {
        x: (e.clientX - rect.left) * (canvas.width / rect.width),
        y: (e.clientY - rect.top) * (canvas.height / rect.height)
    };
}

canvas.addEventListener('pointerdown', function (e) {
    drawing = true;
    canvas.setPointerCapture(e.pointerId);
    const p = canvasPoint(e);
    ctx.beginPath();
    ctx.moveTo(p.x, p.y);
});

canvas.addEventListener('pointermove', function (e) {
    if (!drawing) return;
    const p = canvasPoint(e);
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.strokeStyle = '#0f172a';
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    hasSignature = true;
    podError.textContent = '';
});

['pointerup', 'pointercancel'].forEach(function (type) {
    canvas.addEventListener(type, function () { drawing = false; });
});

photoInput.addEventListener('change', function () {
    const file = photoInput.files[0];
    podError.textContent = '';
    if (!file) {
        photoPreview.hidden = true;
        return;
    }
    if (!file.type.startsWith('image/')) {
        podError.textContent = 'Please choose an image file (JPG or PNG).';
        photoInput.value = '';
        photoPreview.hidden = true;
        return;
    }
    photoPreview.src = URL.createObjectURL(file);
    photoPreview.hidden = false;
});

function submitPod() {
    let pod;
    if (podMode === 'Signature') {
        if (!hasSignature) {
            podError.textContent = 'Please ask the recipient to sign before submitting.';
            return;
        }
        pod = { type: 'Signature' };
    } else {
        if (!photoInput.files[0]) {
            podError.textContent = 'Please choose a delivery photo before submitting.';
            return;
        }
        pod = { type: 'Photo', fileName: photoInput.files[0].name };   // upload is simulated: only the name is kept
    }

    const id = podOrderId;
    if (backend) {
        closePod();
        backendAction('complete.php', { order_id: dbIdOf(id), pod_type: pod.type, pod_file: pod.fileName || null },
            function (result) {
                return id + ' completed with ' + pod.type.toLowerCase() + ' proof.' +
                    (result.route_completed ? ' Route finished – you can plan a new one.' : '');
            });
        return;
    }
    updateOrder(id, { status: PDP_STATUS.COMPLETED, completedAt: pdpNow(), pod: pod });
    closePod();

    const remaining = routeOrders(pdpGetOrders()).length;
    showMessage('success', id + ' completed with ' + pod.type.toLowerCase() + ' proof.' +
        (remaining === 0 ? ' Route finished – you can plan a new one.' : ''));
    render();
}

document.getElementById('pod-tab-signature').addEventListener('click', function () { setPodMode('Signature'); });
document.getElementById('pod-tab-photo').addEventListener('click', function () { setPodMode('Photo'); });
document.getElementById('btn-clear-signature').addEventListener('click', clearSignature);
document.getElementById('btn-pod-cancel').addEventListener('click', closePod);
document.getElementById('btn-pod-submit').addEventListener('click', submitPod);
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !overlay.hidden) closePod();
});


// --- 4b. My vehicles: register a vehicle / renew documents ---
// Everything sent here gets status 'Pending' (in the database, or in pdpVehicles without the PHP server)
// and shows up under "Vehicle Approvals" and "Document Alerts" on the staff page (5_staff.html).
// The vehicle can only be used for a route after staff approves it.

const vehicleForm = document.getElementById('vehicle-form');
const vfError = document.getElementById('vf-error');
// With the PHP server the form saves in the database (backend/api/vehicles/register.php, renew.php);
// without it (Live Server) it keeps the Sprint 1 browser copy.
let renewPlate = null;   // null = registering a new vehicle, else the plate being renewed

function documentText(label, dateString) {
    const days = pdpDaysUntil(dateString);
    if (days < 0) return `<span class="doc-expired-text">${label} expired ${escapeHtml(dateString)}</span>`;
    if (days <= 30) return `<span class="doc-warning">${label} expires in ${days} days</span>`;
    return `${label} until ${escapeHtml(dateString)}`;
}

function vehicleBadge(v) {
    if (v.status !== 'Approved') {
        return '<span class="status-badge status-initiated">Waiting for staff</span>';
    }
    if (vehicleProblem(v)) return '<span class="status-badge status-cancelled">Blocked – documents expired</span>';
    return '<span class="status-badge status-completed">Approved</span>';
}

function renderMyVehicles(route, started) {
    const list = document.getElementById('my-vehicles-list');
    const vehicles = myVehicles();
    const routeVehicle = started ? route[0].vehicle : null;

    if (vehicles.length === 0) {
        list.innerHTML = '<p class="empty-text">You have no vehicles yet. Register one to start taking orders.</p>';
        return;
    }

    list.innerHTML = vehicles.map(function (v) {
        const inUse = v.plate === routeVehicle;
        return `
            <div class="order-row">
                <div>
                    <div class="order-row-id">${escapeHtml(v.plate)}</div>
                    <div class="order-row-name">${escapeHtml(v.model)}</div>
                    <div class="order-row-meta">${escapeHtml(v.type)} · max ${escapeHtml(v.maxWeightKg)} kg · ${escapeHtml(v.maxVolM3)} m³</div>
                    <div class="order-row-meta">${documentText('Insurance', v.insuranceExpiry)} · ${documentText('Inspection', v.inspectionExpiry)}</div>
                    ${vehicleBadge(v)}
                </div>
                <div class="order-row-actions">
                    <button type="button" class="btn-secondary" data-vehicle-action="renew" data-plate="${escapeHtml(v.plate)}"
                        ${inUse ? 'disabled title="Finish your current route first"' : ''}>Renew documents</button>
                </div>
            </div>`;
    }).join('');
}

function openVehicleForm(plate) {
    renewPlate = plate || null;
    vehicleForm.reset();
    vfError.textContent = '';

    const today = pdpDaysFromToday(0);
    document.getElementById('vf-insurance').min = today;
    document.getElementById('vf-inspection').min = today;

    document.getElementById('vf-details').hidden = renewPlate !== null;
    // Database: the capacity comes from the vehicle type (WP2), so there is nothing to type in
    ['vf-weight', 'vf-volume'].forEach(function (id) {
        document.getElementById(id).parentElement.hidden = !!backend;
    });
    document.getElementById('vehicle-form-title').textContent =
        renewPlate ? 'Renew documents – ' + renewPlate : 'Register a vehicle';

    if (renewPlate) {
        const v = myVehicles().find(function (x) { return x.plate === renewPlate; });
        document.getElementById('vf-insurance').value = v.insuranceExpiry;
        document.getElementById('vf-inspection').value = v.inspectionExpiry;
    }

    vehicleForm.hidden = false;
    vehicleForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function closeVehicleForm() {
    vehicleForm.hidden = true;
    renewPlate = null;
}

function submitVehicleForm(e) {
    e.preventDefault();
    vfError.textContent = '';

    function fail(text) { vfError.textContent = text; }

    const insurance = document.getElementById('vf-insurance').value;
    const inspection = document.getElementById('vf-inspection').value;
    const file = document.getElementById('vf-certificate').files[0];

    if (backend) return submitVehicleToServer(insurance, inspection, file, fail);

    const vehicles = pdpGetVehicles();
    let vehicle;

    if (renewPlate === null) {
        const plate = document.getElementById('vf-plate').value.trim().toUpperCase();
        const model = document.getElementById('vf-model').value.trim();
        const weight = Number(document.getElementById('vf-weight').value);
        const volume = Number(document.getElementById('vf-volume').value);

        if (!/^[A-Z0-9-]{5,10}$/.test(plate)) return fail('Please enter a valid plate (letters, digits and "-").');
        if (vehicles.some(function (v) { return v.plate === plate; })) return fail('A vehicle with plate ' + plate + ' is already registered.');
        if (model.length < 2) return fail('Please enter the vehicle model.');
        if (!(weight > 0)) return fail('Please enter the maximum weight in kg.');
        if (!(volume > 0)) return fail('Please enter the maximum volume in m³.');

        vehicle = { plate: plate, model: model, type: document.getElementById('vf-type').value, courier: ME,
                    maxWeightKg: weight, maxVolM3: volume };
        vehicles.push(vehicle);
    } else {
        vehicle = vehicles.find(function (v) { return v.plate === renewPlate; });
    }

    if (!insurance || !inspection) return fail('Please enter both expiry dates.');
    if (pdpDaysUntil(insurance) < 0 || pdpDaysUntil(inspection) < 0) return fail('The documents must still be valid (date today or later).');
    if (!file) return fail('Please attach the certificate.');

    // Staff has to (re)approve the vehicle before it can be used
    Object.assign(vehicle, {
        insuranceExpiry: insurance,
        inspectionExpiry: inspection,
        certificateFile: file.name,     // upload is simulated: only the name is kept
        status: 'Pending',
        newDocument: true
    });
    pdpSaveVehicles(vehicles);

    showMessage('success', (renewPlate ? 'New documents for ' : 'Vehicle ') + vehicle.plate +
        ' sent to staff for approval. You can use it once it is approved.');
    closeVehicleForm();
    render();
}

// Database mode: the server checks everything again (plate free, type, dates) and saves the vehicle
// as 'Pending'. Only the certificate's file name is sent - the upload itself is simulated, like the e-POD photo.
function submitVehicleToServer(insurance, inspection, file, fail) {
    if (busy) return;
    const renewing = renewPlate !== null;
    const payload = { insurance: insurance, inspection: inspection, certificate: file ? file.name : '' };
    let path;
    if (renewing) {
        const v = myVehicles().find(function (x) { return x.plate === renewPlate; });
        if (!v) return fail('This vehicle is no longer in your list.');
        payload.vehicle_id = v.dbId;
        path = 'vehicles/renew.php';
    } else {
        payload.plate = document.getElementById('vf-plate').value.trim().toUpperCase();
        payload.model = document.getElementById('vf-model').value.trim();
        payload.type = document.getElementById('vf-type').value;
        path = 'vehicles/register.php';
    }

    const submit = document.getElementById('btn-vehicle-submit');
    busy = true;
    submit.disabled = true;
    pdpApi(path, payload).then(function (result) {
        if (!result.ok) {
            fail(result.body.error || 'Could not save the vehicle.');
            return;
        }
        const plate = result.body.vehicle.plate;
        closeVehicleForm();
        return loadBackendState().then(function () {
            render();
            showMessage('success', (renewing ? 'New documents for ' : 'Vehicle ') + plate +
                ' sent to staff for approval. You can use it once it is approved.');
        });
    }).catch(function () {
        fail('Saved, but the page could not reload. Please refresh.');
    }).finally(function () {
        busy = false;
        submit.disabled = false;
    });
}

document.getElementById('btn-new-vehicle').addEventListener('click', function () { openVehicleForm(null); });
document.getElementById('btn-vehicle-cancel').addEventListener('click', closeVehicleForm);
vehicleForm.addEventListener('submit', submitVehicleForm);
document.getElementById('my-vehicles-list').addEventListener('click', function (e) {
    const button = e.target.closest('button[data-vehicle-action="renew"]');
    if (button) openVehicleForm(button.dataset.plate);
});

// Staff approves vehicles on 5_staff.html: refresh when that happens in another tab
window.addEventListener('storage', function (e) {
    if (backend) return;   // backend mode: the data is in the database, not in this browser
    if (e.key === 'pdpVehicles' || e.key === 'pdpOrders') render();
});


// --- 5. Event wiring ---

// One listener for all order buttons (they are re-created on every render)
document.querySelector('.courier-section').addEventListener('click', function (e) {
    const button = e.target.closest('button[data-action]');
    if (!button) return;
    const id = button.dataset.id;
    if (button.dataset.action === 'add') addToRoute(id);
    if (button.dataset.action === 'remove') removeFromRoute(id);
    if (button.dataset.action === 'complete') openPod(id);
    if (button.dataset.action === 'cancel') cancelOrder(id);
    if (button.dataset.action === 'weigh') { weighOpenId = id; render(); focusWeighForm(id); }   // WP4
    if (button.dataset.action === 'weigh-cancel') { weighOpenId = null; render(); }
});

// WP4: "Save weight"
document.querySelector('.courier-section').addEventListener('submit', function (e) {
    const form = e.target.closest('form[data-weigh-form]');
    if (!form) return;
    e.preventDefault();
    submitWeight(form);
});

function focusWeighForm(id) {
    const form = document.querySelector('form[data-weigh-form="' + id + '"]');
    if (form) form.elements.kg.focus();
}

vehicleSelect.addEventListener('change', function () {
    if (backend) {
        // The backend checks that a planned route still fits the new vehicle type
        const vehicle = myVehicles().find(function (v) { return v.plate === vehicleSelect.value; });
        if (vehicle) backendAction('vehicle.php', { vehicle_id: vehicle.dbId }, vehicle.plate + ' is now your active vehicle.');
        return;
    }
    localStorage.setItem('pdpCourierVehicle', vehicleSelect.value);
    renderLoad(routeOrders(pdpGetOrders()));
    renderPoolSelection(availableOrders(pdpGetOrders()), false);
});

// WP2: tick / untick orders to pool them together
document.getElementById('available-list').addEventListener('change', function (e) {
    const box = e.target.closest('input[data-select]');
    if (!box) return;
    if (box.checked) selectedIds.add(box.dataset.select);
    else selectedIds.delete(box.dataset.select);
    const available = backend ? backend.available.map(fromDbOrder) : availableOrders(pdpGetOrders());
    const started = backend ? !!backend.route && backend.route.status === 'In Progress'
        : routeOrders(pdpGetOrders()).some(function (o) { return o.status === PDP_STATUS.IN_PROGRESS; });
    renderPoolSelection(available, started);
});
document.getElementById('btn-add-selected').addEventListener('click', addSelectedToRoute);

document.getElementById('btn-start-route').addEventListener('click', startRoute);

document.getElementById('btn-reset').addEventListener('click', function () {
    if (confirm('Reset all sample data (orders, vehicles, registrations) on every page?')) {
        pdpResetData();
        location.reload();
    }
});

// WP3 -> WP2: an order accepted in "Delivery proposals" (dispatch.js) is now this courier's and can be
// pooled, so reload the route data from the database.
document.addEventListener('pdp:order-accepted', function () {
    if (!backend || busy) return;
    loadBackendState().then(render).catch(function () { /* keep the last state */ });
});

// Start: use the PHP backend when the page is served by the server, else the browser prototype
function showDataMode(text) {
    const note = document.getElementById('data-mode');
    note.textContent = text;
    note.hidden = false;
}

function init() {
    if (!/^https?:$/.test(location.protocol)) {
        showDataMode('Prototype mode: data is kept in this browser. Open the site through the PHP server (MAMP) to use the database.');
        render();
        return;
    }
    loadBackendState()
        .then(function () {
            showDataMode('Route data comes from the database. Weight and volume are checked by the server.');
            document.getElementById('btn-reset').hidden = true;   // resets browser data only
            document.querySelector('.map-legend').innerHTML =
                '<span class="legend-dot legend-depot"></span> Depot (FEUP)' +
                '<span class="legend-dot legend-stop"></span> Pickup' +
                '<span class="legend-dot legend-dropoff"></span> Drop-off' +
                '<span class="legend-dot legend-done"></span> Delivered';
            render();
        })
        .catch(function (error) {
            console.warn('Route API not reachable, using the browser prototype', error);
            backend = null;
            showDataMode('Prototype mode: the route API could not be reached, so data is kept in this browser.');
            render();
        });
}

init();
