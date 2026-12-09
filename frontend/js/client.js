// =========================================
// Client page (2_client.html)
// Needs data.js (helpers, price preview) and Leaflet.
// Orders live in the database: the page talks to the PHP backend (backend/api/orders, backend/api/payments),
// so it only works when the site is opened through MAMP (http://localhost:8888/...).
//   - New shipment -> POST orders/create.php  (status 'Awaiting Payment', price calculated by the server)
//   - Orders / Tracking -> GET orders/mine.php
//   - Pay -> POST payments/create.php -> MockGateway -> return.php -> back here with ?paid=1&order=8 (WP1)
//   - WP4 re-weighting: an order on 'RTO Hold' shows why, the fee, and two choices:
//       pay the fee (payments/create.php with type 'rto_adjustment') or have it returned (rto/send_back.php)
// =========================================

document.addEventListener('DOMContentLoaded', () => {

    // Only logged-in clients can use this page (data-require-role="client", checked in data.js)
    if (!pdpHasAccess(['client'])) return;
    const ME = pdpCurrentUser();


    // --- BACKEND (PHP REST API) ---
    const API = '../../backend/api/';

    // Every request says who the client is.
    // TODO(login): remove the X-Demo-User header - PHP will use the session instead.
    function api(path, options) {
        const headers = { Accept: 'application/json', 'X-Demo-User': ME && ME.username ? ME.username : '' };
        if (options && options.body) headers['Content-Type'] = 'application/json';
        return fetch(API + path, Object.assign({ cache: 'no-store', credentials: 'same-origin' }, options, { headers: headers }))
            .then(response => response.json().catch(() => {
                throw new Error('The server did not answer. Open the site through MAMP (http://localhost:8888/...).');
            }));
    }

    // Database order 8 <-> tracking number RR-1008
    const toTrackingNumber = orderId => 'RR-' + (1000 + Number(orderId));
    const fromTrackingNumber = number => Number(String(number).trim().toUpperCase().replace('RR-', '')) - 1000;

    // Statuses from the database (WP1 adds the first two in front of the Sprint 1 ones)
    const AWAITING_PAYMENT = 'Awaiting Payment';      // created, not paid: no courier can see it
    const PAID_PENDING = 'Pending';                   // paid, offered to the nearest courier (WP3)
    const ACTIVE_STATUSES = [AWAITING_PAYMENT, PAID_PENDING, PDP_STATUS.INITIATED, PDP_STATUS.IN_PROGRESS, 'RTO Hold'];

    // MySQL "2026-12-08 10:12:00" -> "2026-12-08T10:12:00" (read as local time by every browser)
    const isoTime = value => value ? String(value).replace(' ', 'T') : null;

    // One order from orders/mine.php in the shape the Sprint 1 page uses
    function fromDb(o, rto) {
        return {
            id: toTrackingNumber(o.order_id),
            orderId: o.order_id,
            recipient: o.recipient || '—',
            address: o.address || '',
            originLat: o.origin.lat, originLng: o.origin.lon,
            destLat: o.destination.lat, destLng: o.destination.lon,
            product: {
                description: o.product.description, category: o.product.category,
                weightKg: o.product.weight_kg, volumeM3: o.product.volume_m3
            },
            status: o.status,
            attempt: o.attempt,
            canPay: o.can_pay,
            price: o.price,
            courier: o.courier,
            vehicle: o.vehicle ? o.vehicle.plate : null,
            vehicleInfo: o.vehicle,
            createdAt: isoTime(o.created_at),
            acceptedAt: isoTime(o.accepted_at),
            pickedUpAt: isoTime(o.picked_up_at),
            completedAt: isoTime(o.completed_at),
            cancelledAt: null,
            pod: o.pod_type ? { type: o.pod_type } : null,
            rto: rto || null        // WP4: latest re-weighting hold (open, paid or returned), or null
        };
    }

    // The client's own orders, newest first (always fresh from the database)
    function loadMyOrders() {
        return api('orders/mine.php').then(data => {
            if (!data.success) throw new Error(data.error || 'Your orders could not be loaded.');
            const rtoByOrder = {};
            (data.rto || []).forEach(r => { rtoByOrder[r.order_id] = r; });
            return data.orders.map(o => fromDb(o, rtoByOrder[o.order_id]));
        });
    }

    function showMessage(element, type, text) {
        element.className = 'form-msg ' + (type === 'error' ? 'msg-error' : 'msg-success');
        element.textContent = text;
        element.hidden = false;
    }

    // WP1: send the client to the MockGateway checkout for this order
    // (type 'rto_adjustment' = WP4 re-weighting fee; the server takes the amount from the database)
    function startPayment(orderId, button, messageElement, type) {
        if (button) button.disabled = true;
        showMessage(messageElement, 'success', 'Opening the secure payment page…');
        const body = { order_id: orderId };
        if (type) body.type = type;
        api('payments/create.php', { method: 'POST', body: JSON.stringify(body) })
            .then(data => {
                if (!data.success) throw new Error(data.error || 'The payment could not be started.');
                window.location.href = data.url;   // MockGateway sends the client back via return.php
            })
            .catch(error => {
                showMessage(messageElement, 'error', error.message);
                if (button) button.disabled = false;
            });
    }

    function payButton(o) {
        return `<button type="button" class="btn-pay" data-pay="${o.orderId}">Pay ${escapeHtml(pdpFormatEuro(o.price))}</button>`;
    }

    // --- WP4: re-weighting hold (Return to Origin) ---
    const onRtoHold = o => o.status === 'RTO Hold' && o.rto && o.rto.can_pay;
    const kg = value => Number(value).toFixed(2).replace(/\.?0+$/, '') + ' kg';

    function rtoButtons(o) {
        return `<button type="button" class="btn-pay" data-pay="${o.orderId}" data-pay-type="rto_adjustment">Pay fee ${escapeHtml(pdpFormatEuro(o.rto.total_fee))}</button>
                <button type="button" class="btn-rto-return" data-return="${o.orderId}">Return it to me</button>`;
    }

    // Why the parcel is on hold and how the fee is made up (spec §4.4 + §5)
    function rtoBox(o) {
        const r = o.rto;
        if (!r) return '';
        if (r.resolution === 'Paid') {
            return `<div class="rto-box rto-box-done"><p><strong>Re-weighting fee paid</strong> (${escapeHtml(pdpFormatEuro(r.total_fee))}` +
                (r.resolved_at ? ` on ${escapeHtml(pdpFormatDateTime(isoTime(r.resolved_at)))}` : '') +
                `). The courier measured ${escapeHtml(kg(r.measured_kg))} instead of ${escapeHtml(kg(r.declared_kg))}; the parcel was released for delivery.</p></div>`;
        }
        if (r.resolution === 'Returned') {
            return `<div class="rto-box rto-box-done"><p><strong>Returned to the sender</strong>` +
                (r.resolved_at ? ` on ${escapeHtml(pdpFormatDateTime(isoTime(r.resolved_at)))}` : '') +
                `, after the weight check (${escapeHtml(kg(r.measured_kg))} measured, ${escapeHtml(kg(r.declared_kg))} declared).</p></div>`;
        }
        const volumetric = Number(r.volume_m3) * 200;
        return `<div class="rto-box">
            <p class="rto-title">On hold – the parcel is heavier than declared</p>
            <p>You declared <strong>${escapeHtml(kg(r.declared_kg))}</strong>. At pickup the courier weighed
               <strong>${escapeHtml(kg(r.measured_kg))}</strong> (${escapeHtml(pdpFormatDateTime(isoTime(r.checked_at)))}).
               The courier has stopped the delivery until this is settled.</p>
            <table class="rto-fee">
                <tr><td>Chargeable weight before → now<br><span>MAX(real weight, volume ${escapeHtml(String(r.volume_m3))} m³ × 200 = ${escapeHtml(kg(volumetric))})</span></td>
                    <td>${escapeHtml(kg(r.chargeable_before))} → ${escapeHtml(kg(r.chargeable_after))}</td></tr>
                <tr><td>Extra weight charge<br><span>${escapeHtml(kg(Math.max(0, r.chargeable_after - r.chargeable_before)))} × ${escapeHtml(pdpFormatEuro(r.rate_kg))}/kg</span></td>
                    <td>${escapeHtml(pdpFormatEuro(r.weight_fee))}</td></tr>
                <tr><td>Distance adjustment<br><span>${escapeHtml(Number(r.distance_km).toFixed(2))} km origin → destination × ${escapeHtml(pdpFormatEuro(r.rate_km))}/km</span></td>
                    <td>${escapeHtml(pdpFormatEuro(r.distance_fee))}</td></tr>
                <tr class="rto-fee-total"><td>To pay</td><td>${escapeHtml(pdpFormatEuro(r.total_fee))}</td></tr>
            </table>
            <p>Pay the fee to release the parcel for delivery, or have it returned to the sender.</p>
            <div class="rto-actions">${rtoButtons(o)}</div>
            <div class="form-msg" role="status" hidden></div>
        </div>`;
    }

    // WP4: the client does not pay and wants the parcel back
    function sendBack(orderId, button, messageElement) {
        if (!window.confirm('Return ' + toTrackingNumber(orderId) + ' to the sender instead of paying the fee? ' +
                            'The delivery will not be completed.')) return;
        button.disabled = true;
        api('rto/send_back.php', { method: 'POST', body: JSON.stringify({ order_id: orderId }) })
            .then(data => {
                if (!data.success) throw new Error(data.error || 'The return could not be requested.');
                showMessage(messageElement, 'success', toTrackingNumber(orderId) + ' will be returned to the sender.');
                renderOrders();
                if (!document.getElementById('tracking-result').hidden) track(trackingInput.value);
            })
            .catch(error => {
                showMessage(messageElement, 'error', error.message);
                button.disabled = false;
            });
    }

    // UI Elements
    const btnTracking = document.getElementById('tab-tracking-btn');
    const btnOrders = document.getElementById('tab-orders-btn');
    const btnShipment = document.getElementById('tab-shipment-btn');

    const viewTracking = document.getElementById('view-tracking');
    const viewOrders = document.getElementById('view-orders');
    const viewShipment = document.getElementById('view-shipment');

    const bannerTitle = document.getElementById('banner-title');
    const bannerSubtitle = document.getElementById('banner-subtitle');

    // Map Variables
    const originLatitude = document.getElementById('origin-latitude');
    const originLongitude = document.getElementById('origin-longitude');
    const destinationLatitude = document.getElementById('destination-latitude');
    const destinationLongitude = document.getElementById('destination-longitude');
    const useCurrentLocationButton = document.getElementById('use-current-location');
    const locationFeedback = document.getElementById('location-feedback');
    const routeFeedback = document.getElementById('route-feedback');
    let orderMap;
    let originMarker;
    let destinationMarker = null;
    let routeLine = null;
    let routeRequestId = 0;
    let roadDistanceKm = null;   // road distance from OSRM (spec §5); null until a road route was found
    let routeRequestController = null;

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }


    // --- TAB SWITCHING LOGIC ---
    function switchTab(activeBtn, activeView, title, subtitle) {
        // Reset all buttons & hide all views
        [btnTracking, btnOrders, btnShipment].forEach(btn => btn.classList.remove('active'));
        [viewTracking, viewOrders, viewShipment].forEach(view => view.style.display = 'none');

        // Activate selected
        activeBtn.classList.add('active');
        activeView.style.display = 'block';

        // Update Banner text dynamically
        bannerTitle.textContent = title;
        bannerSubtitle.textContent = subtitle;
    }

    function showTrackingTab() {
        switchTab(btnTracking, viewTracking, 'TRACK YOUR PARCEL', "Follow your parcel's delivery status.");
    }

    btnTracking.addEventListener('click', showTrackingTab);

    function showOrdersTab() {
        renderOrders();
        switchTab(btnOrders, viewOrders, 'ORDERS', 'Everything you have sent with PDP.');
    }

    btnOrders.addEventListener('click', showOrdersTab);

    btnShipment.addEventListener('click', () => {
        switchTab(btnShipment, viewShipment, 'NEW SHIPMENT', 'Register a product and place a new order.');
        // Must initialize map AFTER the container is visible (display: block)
        setTimeout(initializeOrderMap, 100);
    });


    // --- TRACKING ---
    const trackingForm = document.getElementById('tracking-form');
    const trackingInput = document.getElementById('tracking-input');
    const trackingError = document.getElementById('tracking-input-error');

    // Each tracking step and the order field that holds its date
    const STEPS = [
        { label: 'Order received',      field: 'createdAt' },
        { label: 'Accepted by courier', field: 'acceptedAt' },
        { label: 'In progress',         field: 'pickedUpAt' },
        { label: 'Delivered',           field: 'completedAt' }
    ];

    // "45 min", "3 h 10 min", "2 d 4 h"
    function formatDuration(fromIso, toIso) {
        const minutes = Math.max(0, Math.round((new Date(toIso) - new Date(fromIso)) / 60000));
        if (!Number.isFinite(minutes)) return '—';
        if (minutes < 60) return minutes + ' min';
        const hours = Math.floor(minutes / 60);
        if (hours < 24) return hours + ' h ' + String(minutes % 60).padStart(2, '0') + ' min';
        return Math.floor(hours / 24) + ' d ' + (hours % 24) + ' h';
    }

    // Small stat cards shown above the tracking details
    function trackingStats(order) {
        const distance = distanceKm({ lat: order.originLat, lng: order.originLng },
                                    { lat: order.destLat, lng: order.destLng });
        const weight = Number(order.product.weightKg);
        const volumetric = Number(order.product.volumeM3) * 200;            // spec: volume (m³) × 200
        const chargeable = Math.max(weight, Number.isFinite(volumetric) ? volumetric : 0);

        let timeLabel = 'Time since order';
        let timeValue = formatDuration(order.createdAt, pdpNow());
        if (order.status === PDP_STATUS.COMPLETED && order.completedAt) {
            timeLabel = 'Delivery time';
            timeValue = formatDuration(order.createdAt, order.completedAt);
        } else if (order.status === PDP_STATUS.IN_PROGRESS && order.pickedUpAt) {
            timeLabel = 'On the road for';
            timeValue = formatDuration(order.pickedUpAt, pdpNow());
        }

        // Vehicle of the courier's route (from the database)
        const vehicle = order.vehicleInfo || null;
        let vehicleValue = '—';
        let vehicleNote = order.courier ? 'Assigned when the courier starts the route' : 'Waiting for a courier';
        if (order.vehicle) {
            vehicleValue = order.vehicle;
            vehicleNote = vehicle ? vehicle.type + ' · ' + vehicle.model : '';
        }

        const cards = [
            { title: 'Vehicle (licence plate)', value: vehicleValue, note: vehicleNote, wide: true },
            { title: 'Distance', value: distance.toFixed(1) + ' km', note: 'straight line, origin → destination' },
            { title: 'Chargeable weight', value: chargeable.toFixed(2) + ' kg', note: 'actual ' + weight + ' kg · volumetric ' + volumetric.toFixed(2) + ' kg' },
            { title: timeLabel, value: timeValue, note: 'placed ' + pdpFormatDateTime(order.createdAt) },
            { title: 'Delivery attempt', value: String(order.attempt || 1), note: order.attempt > 1 ? 'earlier attempt cancelled' : 'first attempt' }
        ];
        // Price fixed when the order was created (spec §5)
        if (typeof order.price === 'number') {
            const b = order.priceBreakdown;
            cards.splice(1, 0, { title: 'Price', value: pdpFormatEuro(order.price),
                note: b ? 'base ' + pdpFormatEuro(b.feeBase) + ' + distance ' + pdpFormatEuro(b.distanceCharge) +
                          ' + weight ' + pdpFormatEuro(b.weightCharge)
                        : (order.status === AWAITING_PAYMENT ? 'not paid yet' : 'paid') });
        }

        return '<div class="tracking-stats">' + cards.map(c => `
            <div class="tracking-stat${c.wide ? ' tracking-stat-wide' : ''}">
                <span class="tracking-stat-title">${escapeHtml(c.title)}</span>
                <strong class="tracking-stat-value${c.wide && order.vehicle ? ' plate' : ''}">${escapeHtml(c.value)}</strong>
                ${c.note ? `<span class="tracking-stat-note">${escapeHtml(c.note)}</span>` : ''}
            </div>`).join('') + '</div>';
    }

    function renderTracking(order) {
        const result = document.getElementById('tracking-result');
        const heading = document.getElementById('tracking-heading');
        const timeline = document.getElementById('tracking-timeline');
        const details = document.getElementById('tracking-details');

        let current = 0;
        if (order.status === PDP_STATUS.INITIATED && order.courier) current = 1;
        if (order.status === PDP_STATUS.IN_PROGRESS) current = 2;
        if (order.status === PDP_STATUS.COMPLETED) current = STEPS.length;   // all steps done
        if (order.status === 'RTO Hold' || order.status === 'Returned') current = order.pickedUpAt ? 2 : 1;   // WP4

        const headings = {
            [AWAITING_PAYMENT]: 'AWAITING PAYMENT',
            [PAID_PENDING]: 'PAID – FINDING A COURIER',
            [PDP_STATUS.COMPLETED]: 'DELIVERED',
            'RTO Hold': 'ON HOLD – WEIGHT CHECK',      // WP4
            'Returned': 'RETURNED TO SENDER'
        };
        heading.textContent = order.id + ' · ' + (order.status === PDP_STATUS.INITIATED
            ? (order.courier ? 'ACCEPTED BY COURIER' : 'ORDER RECEIVED')
            : headings[order.status] || order.status.toUpperCase());

        timeline.innerHTML = STEPS.map((step, i) => {
            let cls = 'timeline-step';
            if (order.status === PDP_STATUS.CANCELLED && i === 2) cls += ' is-cancelled';
            else if (i < current) cls += ' is-complete';
            else if (i === current) cls += ' is-current';
            // Only show a date for steps that really happened
            const at = i <= current ? order[step.field] : null;
            const time = at ? `<span class="timeline-time">${escapeHtml(pdpFormatDateTime(at))}</span>` : '';
            return `<li class="${cls}"${i === current ? ' aria-current="step"' : ''}>${step.label}${time}</li>`;
        }).join('');

        let html = '';
        // WP1: an unpaid order is invisible to couriers until it is paid
        if (order.canPay) {
            html += `<div class="pay-box">
                <p>This order is waiting for payment. Couriers only see it after it is paid.</p>
                ${payButton(order)}
                <div class="form-msg" role="status" hidden></div>
            </div>`;
        } else if (order.status === PAID_PENDING) {
            html += '<p>Paid – the order is being offered to the nearest courier.</p>';
        }
        html += rtoBox(order);   // WP4: why it is on hold (or how the hold ended)
        html += trackingStats(order) + `<p>To ${escapeHtml(order.recipient)} · ${escapeHtml(order.address)}</p>
            <p>From ${order.originLat.toFixed(4)}, ${order.originLng.toFixed(4)} → To ${order.destLat.toFixed(4)}, ${order.destLng.toFixed(4)}</p>
            <p>${escapeHtml(order.product.description)} (${escapeHtml(order.product.category)}) · ${escapeHtml(order.product.weightKg)} kg</p>`;
        if (order.courier) html += `<p>Courier: ${escapeHtml(order.courier)}${order.vehicle ? ' · Vehicle ' + escapeHtml(order.vehicle) : ''}</p>`;
        if (order.attempt > 1 && order.status !== PDP_STATUS.COMPLETED) {
            html += `<p>Delivery attempt ${order.attempt} – an earlier attempt was cancelled` +
                (order.cancelledAt ? ` on ${escapeHtml(pdpFormatDateTime(order.cancelledAt))}` : '') + `.</p>`;
        }
        if (order.status === PDP_STATUS.COMPLETED) html += `<p>Delivered on ${escapeHtml(pdpFormatDateTime(order.completedAt))} · Proof: ${escapeHtml(order.pod ? order.pod.type : '—')}</p>`;
        details.innerHTML = html;
        result.hidden = false;
    }

    function track(value) {
        const number = value.trim();
        trackingInput.classList.remove('input-error');
        trackingError.textContent = '';

        if (number === '') {
            trackingInput.classList.add('input-error');
            trackingError.textContent = 'Please enter a tracking number.';
            document.getElementById('tracking-result').hidden = true;
            return;
        }
        if (!PDP_TRACKING_PATTERN.test(number)) {
            trackingInput.classList.add('input-error');
            trackingError.textContent = 'Tracking numbers look like RR-1042 (RR- followed by 4 digits).';
            document.getElementById('tracking-result').hidden = true;
            return;
        }
        // A client can only track their own parcels (orders/mine.php only returns those)
        const orderId = fromTrackingNumber(number);
        loadMyOrders().then(orders => {
            const order = orders.find(o => o.orderId === orderId);
            if (!order) {
                trackingInput.classList.add('input-error');
                trackingError.textContent = 'No parcel ' + number.toUpperCase() + ' found in your orders.';
                document.getElementById('tracking-result').hidden = true;
                return;
            }
            renderTracking(order);
        }).catch(error => {
            trackingInput.classList.add('input-error');
            trackingError.textContent = error.message;
        });
    }

    // Pay button in the tracking details (order price, or the WP4 re-weighting fee), WP4 "Return it to me"
    document.getElementById('tracking-details').addEventListener('click', event => {
        const box = event.target.closest('.pay-box, .rto-box');
        const msg = box ? box.querySelector('.form-msg') : null;
        const ret = event.target.closest('.btn-rto-return');
        if (ret) {
            sendBack(Number(ret.dataset.return), ret, msg);
            return;
        }
        const button = event.target.closest('.btn-pay');
        if (!button) return;
        startPayment(Number(button.dataset.pay), button, msg, button.dataset.payType);
    });

    trackingForm.addEventListener('submit', event => {
        event.preventDefault();
        track(trackingInput.value);
    });

    trackingInput.addEventListener('input', () => {
        trackingInput.classList.remove('input-error');
        trackingError.textContent = '';
    });


    // --- ORDERS (active + history) ---
    function badgeClass(status) {
        if (status === AWAITING_PAYMENT) return 'st-awaiting';
        if (status === PAID_PENDING) return 'st-pending';
        if (status === PDP_STATUS.IN_PROGRESS) return 'st-progress';
        if (status === PDP_STATUS.COMPLETED) return 'st-completed';
        if (status === 'RTO Hold') return 'st-hold';   // WP4: waiting for the client
        if (status === PDP_STATUS.CANCELLED || status === 'Returned') return 'st-cancelled';
        return '';
    }

    // Placed date + the latest step, e.g. "Placed 24 Nov 2026, 10:15 · Delivered 25 Nov 2026, 09:40"
    function orderCardDates(o) {
        const events = pdpOrderEvents(o);
        const lines = ['Placed ' + pdpFormatDateTime(o.createdAt)];
        const latest = events[events.length - 1];
        if (latest && latest.label !== 'Placed') lines.push(latest.label + ' ' + pdpFormatDateTime(latest.at));
        return lines.map(escapeHtml).join('<br>');
    }

    function orderCard(o) {
        return `
            <div class="order-card">
                <div class="order-info">
                    <strong>${escapeHtml(o.recipient)} — ${escapeHtml(o.id)}</strong>
                    <span>${escapeHtml(o.address)}<br>${o.originLat.toFixed(4)}, ${o.originLng.toFixed(4)} → ${o.destLat.toFixed(4)}, ${o.destLng.toFixed(4)}</span>
                    <span class="order-dates">${orderCardDates(o)}</span>
                    ${typeof o.price === 'number' ? `<span class="order-price">Price ${escapeHtml(pdpFormatEuro(o.price))}</span>` : ''}
                    <span class="status-badge-inline ${badgeClass(o.status)}">${escapeHtml(o.status)}</span>
                    ${onRtoHold(o) ? `<span class="order-hold-note">Heavier than declared – fee ${escapeHtml(pdpFormatEuro(o.rto.total_fee))} to pay</span>` : ''}
                </div>
                <div class="order-actions">
                    ${o.canPay ? payButton(o) : ''}
                    ${onRtoHold(o) ? rtoButtons(o) : ''}
                    <button type="button" class="btn-view-status" data-id="${escapeHtml(o.id)}">View status</button>
                </div>
            </div>`;
    }

    const ordersMsg = document.getElementById('orders-msg');

    function renderOrders() {
        const activeBox = document.getElementById('active-orders');
        const historyBox = document.getElementById('history-orders');
        if (!activeBox.children.length) activeBox.innerHTML = '<p class="empty-text">Loading your orders…</p>';

        loadMyOrders().then(mine => {
            const active = mine.filter(o => ACTIVE_STATUSES.includes(o.status));
            const history = mine.filter(o => !ACTIVE_STATUSES.includes(o.status));

            document.getElementById('client-system-order-count').textContent = mine.length;
            activeBox.innerHTML = active.length
                ? active.map(orderCard).join('') : '<p class="empty-text">No active orders.</p>';
            historyBox.innerHTML = history.length
                ? history.map(orderCard).join('') : '<p class="empty-text">No completed orders yet.</p>';
        }).catch(error => {
            activeBox.innerHTML = `<p class="empty-text">${escapeHtml(error.message)}</p>`;
            historyBox.innerHTML = '';
        });
    }

    // "View status" opens the tracking tab for that order, "Pay" starts the payment (WP1)
    viewOrders.addEventListener('click', event => {
        const pay = event.target.closest('.btn-pay');
        if (pay) {
            startPayment(Number(pay.dataset.pay), pay, ordersMsg, pay.dataset.payType);
            return;
        }
        const ret = event.target.closest('.btn-rto-return');   // WP4
        if (ret) {
            sendBack(Number(ret.dataset.return), ret, ordersMsg);
            return;
        }
        const button = event.target.closest('.btn-view-status');
        if (!button) return;
        trackingInput.value = button.dataset.id;
        showTrackingTab();
        track(button.dataset.id);
    });

    // --- MAP LOGIC ---
    function saveCoordinates(latInput, lngInput, lat, lng) {
        latInput.value = lat.toFixed(6);
        lngInput.value = lng.toFixed(6);
        clearFieldError(latInput);
        clearFieldError(lngInput);
    }

    function showMapFeedback(element, text, state) {
        element.textContent = text;
        element.dataset.state = state || '';
    }

    function readPoint(latInput, lngInput) {
        if (latInput.value.trim() === '' || lngInput.value.trim() === '') return null;
        const lat = Number(latInput.value);
        const lng = Number(lngInput.value);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return null;
        return { lat, lng };
    }

    // Draws a road route when available, with a direct polyline as a fallback.
    function updateRoute() {
        if (!orderMap) return;
        const requestId = ++routeRequestId;
        if (routeRequestController) routeRequestController.abort();
        routeRequestController = null;

        const origin = readPoint(originLatitude, originLongitude);
        const destination = readPoint(destinationLatitude, destinationLongitude);
        roadDistanceKm = null;   // the old road distance no longer fits these points
        updatePrice();

        if (destination) {
            if (!destinationMarker) {
                destinationMarker = L.marker([destination.lat, destination.lng], {
                    draggable: true,
                    icon: new L.Icon.Default({ className: 'destination-marker' })
                }).addTo(orderMap).bindPopup('Destination');
                destinationMarker.on('dragend', event => {
                    const p = event.target.getLatLng();
                    saveCoordinates(destinationLatitude, destinationLongitude, p.lat, p.lng);
                    updateRoute();
                    updatePrice();
                });
            } else {
                destinationMarker.setLatLng([destination.lat, destination.lng]);
            }
        } else if (destinationMarker) {
            destinationMarker.remove();
            destinationMarker = null;
        }

        if (routeLine) {
            routeLine.remove();
            routeLine = null;
        }
        if (!origin || !destination) {
            showMapFeedback(routeFeedback, 'Set an origin and destination to preview the route.');
            return;
        }

        routeLine = L.polyline([[origin.lat, origin.lng], [destination.lat, destination.lng]],
            { color: '#0284c7', weight: 4, dashArray: '8 8' }).addTo(orderMap);
        orderMap.fitBounds(routeLine.getBounds(), { padding: [40, 40], maxZoom: 15 });

        if (origin.lat === destination.lat && origin.lng === destination.lng) {
            showMapFeedback(routeFeedback, 'Choose different origin and destination points.', 'error');
            return;
        }

        showMapFeedback(routeFeedback, 'Finding a road route…');
        routeRequestController = new AbortController();
        const routeUrl = 'https://router.project-osrm.org/route/v1/driving/' +
            origin.lng + ',' + origin.lat + ';' + destination.lng + ',' + destination.lat +
            '?overview=full&geometries=geojson&steps=false';

        fetch(routeUrl, { signal: routeRequestController.signal })
            .then(response => {
                if (!response.ok) throw new Error('Route service returned HTTP ' + response.status);
                return response.json();
            })
            .then(data => {
                if (requestId !== routeRequestId) return;
                const coordinates = data.routes && data.routes[0] && data.routes[0].geometry &&
                    data.routes[0].geometry.coordinates;
                if (!coordinates || coordinates.length < 2) {
                    throw new Error('No drivable route was found for these points.');
                }

                // OSRM gives the road distance in metres: this is what the price uses
                roadDistanceKm = Number(data.routes[0].distance) / 1000;
                updatePrice();
                routeLine.setLatLngs(coordinates.map(point => [point[1], point[0]]));
                routeLine.setStyle({ color: '#0284c7', weight: 5, dashArray: null });
                orderMap.fitBounds(routeLine.getBounds(), { padding: [40, 40], maxZoom: 15 });
                showMapFeedback(routeFeedback, 'Road route shown on the map.');
            })
            .catch(error => {
                if (error.name === 'AbortError' || requestId !== routeRequestId) return;
                showMapFeedback(routeFeedback, 'Road routing is unavailable; showing a direct line instead.', 'error');
                console.warn('Could not load a road route', error);
            });
    }

    useCurrentLocationButton.addEventListener('click', () => {
        if (!orderMap || !originMarker) {
            showMapFeedback(locationFeedback, 'The map is still loading. Please try again in a moment.', 'error');
            return;
        }
        if (!navigator.geolocation) {
            showMapFeedback(locationFeedback, 'Location is unavailable in this browser. You can set the origin on the map or enter coordinates.', 'error');
            return;
        }

        useCurrentLocationButton.disabled = true;
        showMapFeedback(locationFeedback, 'Requesting your location…');
        navigator.geolocation.getCurrentPosition(position => {
            const { latitude, longitude, accuracy } = position.coords;
            saveCoordinates(originLatitude, originLongitude, latitude, longitude);
            originMarker.setLatLng([latitude, longitude]).setPopupContent('Your current location');
            orderMap.setView([latitude, longitude], 15);
            updateRoute();
            updatePrice();
            showMapFeedback(locationFeedback, 'Origin set from your location (accuracy about ' +
                Math.round(accuracy) + ' m).', 'success');
            useCurrentLocationButton.disabled = false;
        }, error => {
            const messages = {
                1: 'Location permission was denied. Allow location access or set the origin on the map.',
                2: 'Your location could not be determined. Try again or set the origin on the map.',
                3: 'The location request timed out. Try again or set the origin on the map.'
            };
            const message = messages[error.code] ||
                'Could not get your location. Set the origin on the map or enter coordinates.';
            showMapFeedback(locationFeedback, message, 'error');
            useCurrentLocationButton.disabled = false;
        }, {
            enableHighAccuracy: true,
            timeout: 10000,
            maximumAge: 0
        });
    });

    function initializeOrderMap() {
        if (!window.L) {
            document.getElementById('client-order-map').innerHTML =
                '<p class="empty-text" style="padding:20px;">The map could not load. Check your internet connection – you can still type the coordinates.</p>';
            return;
        }
        if (orderMap) {
            orderMap.invalidateSize(); // Fixes map rendering gray tiles
            return;
        }

        // Default origin: the PDP depot at FEUP
        const origin = { lat: PDP_DEPOT.lat, lng: PDP_DEPOT.lng };
        if (originLatitude.value === '') {
            originLatitude.value = origin.lat;
            originLongitude.value = origin.lng;
        }

        // Load Leaflet Map
        orderMap = L.map('client-order-map').setView([origin.lat, origin.lng], 13);
        pdpAddTileLayer(orderMap);

        // Add draggable marker
        originMarker = L.marker([origin.lat, origin.lng], { draggable: true })
            .addTo(orderMap)
            .bindPopup('Order origin – ' + PDP_DEPOT.name)
            .openPopup();

        function updateOrigin(lat, lng) {
            originMarker.setLatLng([lat, lng]);
            saveCoordinates(originLatitude, originLongitude, lat, lng);
            updateRoute();
            updatePrice();
        }

        function updateDestination(lat, lng) {
            saveCoordinates(destinationLatitude, destinationLongitude, lat, lng);
            updateRoute();
            updatePrice();
        }

        // Map Click Event: sets origin or destination, depending on the radio button
        orderMap.on('click', event => {
            const mode = document.querySelector('input[name="map-mode"]:checked').value;
            if (mode === 'origin') updateOrigin(event.latlng.lat, event.latlng.lng);
            else updateDestination(event.latlng.lat, event.latlng.lng);
        });

        // Marker Drag Event
        originMarker.on('dragend', event => {
            const position = event.target.getLatLng();
            updateOrigin(position.lat, position.lng);
        });

        // Manual Input Sync
        [originLatitude, originLongitude].forEach(input => {
            input.addEventListener('change', () => {
                const p = readPoint(originLatitude, originLongitude);
                if (p) {
                    originMarker.setLatLng([p.lat, p.lng]);
                    orderMap.setView([p.lat, p.lng]);
                    updateRoute();
                }
            });
        });
        [destinationLatitude, destinationLongitude].forEach(input => {
            input.addEventListener('change', updateRoute);
        });
    }


    // --- PRICE ESTIMATE (spec §5, rates set by the admin) ---
    function positiveNumber(id) {
        const value = Number(document.getElementById(id).value);
        return document.getElementById(id).value.trim() !== '' && Number.isFinite(value) && value > 0 ? value : null;
    }

    function distanceKm(a, b) {
        const R = 6371;
        const toRad = d => d * Math.PI / 180;
        const dLat = toRad(b.lat - a.lat);
        const dLng = toRad(b.lng - a.lng);
        const h = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(a.lat)) * Math.cos(toRad(b.lat)) * Math.sin(dLng / 2) ** 2;
        return 2 * R * Math.asin(Math.sqrt(h));
    }

    // Road distance from OSRM; while it is loading or unavailable, the straight line is used
    function currentDistance(origin, destination) {
        if (roadDistanceKm !== null) return { km: roadDistanceKm, source: 'road' };
        if (origin && destination) return { km: distanceKm(origin, destination), source: 'straight' };
        return null;
    }

    // The price shown to the client – also stored with the order when it is created
    function currentQuote() {
        const l = positiveNumber('parcel-length');
        const w = positiveNumber('parcel-width');
        const h = positiveNumber('parcel-height');
        const kg = positiveNumber('parcel-weight');
        const distance = currentDistance(readPoint(originLatitude, originLongitude),
                                         readPoint(destinationLatitude, destinationLongitude));
        if (!l || !w || !h || !kg || !distance) return null;
        const quote = pdpCalculatePrice(distance.km, kg, (l * w * h) / 1000000);
        quote.distanceSource = distance.source;
        return quote;
    }

    function updatePrice() {
        const rates = pdpGetPricing();
        const set = (id, text) => { document.getElementById(id).textContent = text; };
        const distance = currentDistance(readPoint(originLatitude, originLongitude),
                                         readPoint(destinationLatitude, destinationLongitude));
        const kg = positiveNumber('parcel-weight');
        const l = positiveNumber('parcel-length');
        const w = positiveNumber('parcel-width');
        const h = positiveNumber('parcel-height');

        set('price-base', pdpFormatEuro(rates.feeBase));

        if (distance) {
            set('price-distance-detail', distance.km.toFixed(1) + ' km × ' + pdpFormatEuro(rates.rateKm) + '/km' +
                (distance.source === 'road' ? ' (road route)' : ' (straight line until the road route loads)'));
            set('price-distance-charge', pdpFormatEuro(pdpRoundMoney(distance.km * rates.rateKm)));
        } else {
            set('price-distance-detail', 'set origin and destination · ' + pdpFormatEuro(rates.rateKm) + '/km');
            set('price-distance-charge', '—');
        }

        if (kg && l && w && h) {
            const volumetric = (l * w * h) / 1000000 * PDP_VOLUMETRIC_FACTOR;
            const chargeable = Math.max(kg, volumetric);
            set('price-weight-detail', chargeable.toFixed(2) + ' kg × ' + pdpFormatEuro(rates.rateKg) + '/kg · ' +
                (volumetric > kg ? 'volumetric (' + volumetric.toFixed(2) + ' kg) is higher than actual ' + kg + ' kg'
                                 : 'actual weight (volumetric ' + volumetric.toFixed(2) + ' kg)'));
            set('price-weight-charge', pdpFormatEuro(pdpRoundMoney(chargeable * rates.rateKg)));
        } else {
            set('price-weight-detail', 'enter weight and size · ' + pdpFormatEuro(rates.rateKg) + '/kg');
            set('price-weight-charge', '—');
        }

        const quote = currentQuote();
        set('price-total', quote ? pdpFormatEuro(quote.total) : '—');
    }

    // The admin changed the rates in another tab
    window.addEventListener('storage', event => {
        if (event.key === 'pdpPricing') updatePrice();
    });
    // Spec §5: show the rates the server will charge (pricing_config), not an old browser copy
    pdpLoadPricing().then(updatePrice);

    ['parcel-length', 'parcel-width', 'parcel-height', 'parcel-weight',
     'origin-latitude', 'origin-longitude', 'destination-latitude', 'destination-longitude'].forEach(id => {
        document.getElementById(id).addEventListener('input', updatePrice);
    });


    // --- SHIPMENT FORM VALIDATION ---
    const shipmentForm = document.getElementById('shipment-form');
    const shipmentMsg = document.getElementById('shipment-msg');

    function setFieldError(input, text) {
        input.classList.add('input-error');
        input.setAttribute('aria-invalid', 'true');
        document.getElementById(input.id + '-error').textContent = text;
    }

    function clearFieldError(input) {
        input.classList.remove('input-error');
        input.removeAttribute('aria-invalid');
        const error = document.getElementById(input.id + '-error');
        if (error) error.textContent = '';
    }

    function showShipmentMessage(type, text) {
        showMessage(shipmentMsg, type, text);
    }

    // Field names of orders/create.php -> input ids on this page (to show a server error at the right field)
    const API_FIELDS = {
        recipient_name: 'recipient-name', delivery_address: 'delivery-address',
        description: 'product-description', category: 'product-category',
        weight_kg: 'parcel-weight', length_cm: 'parcel-length', width_cm: 'parcel-width', height_cm: 'parcel-height',
        origin: 'origin-latitude', destination: 'destination-latitude'
    };

    shipmentForm.querySelectorAll('input, select').forEach(input => {
        input.addEventListener('input', () => {
            clearFieldError(input);
            if (shipmentMsg.classList.contains('msg-error')) shipmentMsg.hidden = true;
        });
    });

    function checkText(id, label, minLength) {
        const input = document.getElementById(id);
        const value = input.value.trim();
        if (value === '') {
            setFieldError(input, 'Please enter the ' + label + '.');
            return false;
        }
        if (value.length < minLength) {
            setFieldError(input, 'The ' + label + ' must have at least ' + minLength + ' characters.');
            return false;
        }
        return true;
    }

    function checkNumber(id, label, min, max) {
        const input = document.getElementById(id);
        const raw = input.value.trim();
        const value = Number(raw);
        if (raw === '') {
            setFieldError(input, 'Please enter the ' + label + '.');
            return false;
        }
        if (!Number.isFinite(value)) {
            setFieldError(input, 'The ' + label + ' must be a number.');
            return false;
        }
        if (value < min || value > max) {
            setFieldError(input, 'The ' + label + ' must be between ' + min + ' and ' + max + '.');
            return false;
        }
        return true;
    }

    shipmentForm.addEventListener('submit', event => {
        event.preventDefault();
        shipmentForm.querySelectorAll('input, select').forEach(clearFieldError);

        // Run every check so all problems are shown at once
        const checks = [
            checkText('recipient-name', 'recipient name', 2),
            checkText('delivery-address', 'delivery address', 5),
            checkText('product-description', 'product description', 2),
            checkText('product-category', 'category', 1),
            checkNumber('parcel-length', 'length', 1, 300),
            checkNumber('parcel-width', 'width', 1, 300),
            checkNumber('parcel-height', 'height', 1, 300),
            checkNumber('parcel-weight', 'weight', 0.1, 1000),
            checkNumber('origin-latitude', 'origin latitude', -90, 90),
            checkNumber('origin-longitude', 'origin longitude', -180, 180),
            checkNumber('destination-latitude', 'destination latitude', -90, 90),
            checkNumber('destination-longitude', 'destination longitude', -180, 180)
        ];

        if (checks.every(Boolean)) {
            const o = readPoint(originLatitude, originLongitude);
            const d = readPoint(destinationLatitude, destinationLongitude);
            if (o.lat === d.lat && o.lng === d.lng) {
                setFieldError(destinationLatitude, 'Origin and destination cannot be the same place.');
                checks.push(false);
            }
        }

        if (!checks.every(Boolean)) {
            showShipmentMessage('error', 'Please fix the highlighted fields.');
            const firstInvalid = shipmentForm.querySelector('.input-error');
            if (firstInvalid) firstInvalid.focus();
            return;
        }

        // All valid: the backend creates the order ('Awaiting Payment') and calculates the price itself.
        // The preview above uses the same formula; the server's price is the one that is charged.
        const value = id => document.getElementById(id).value.trim();
        const payload = {
            recipient_name: value('recipient-name'),
            delivery_address: value('delivery-address'),
            description: value('product-description'),
            category: value('product-category'),
            weight_kg: Number(value('parcel-weight')),
            length_cm: Number(value('parcel-length')),
            width_cm: Number(value('parcel-width')),
            height_cm: Number(value('parcel-height')),
            origin: { lat: Number(value('origin-latitude')), lon: Number(value('origin-longitude')) },
            destination: { lat: Number(value('destination-latitude')), lon: Number(value('destination-longitude')) }
        };

        const submitButton = shipmentForm.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        showShipmentMessage('success', 'Creating your shipment…');

        api('orders/create.php', { method: 'POST', body: JSON.stringify(payload) })
            .then(data => {
                if (!data.success) {
                    const input = data.field && document.getElementById(API_FIELDS[data.field]);
                    if (input) {
                        setFieldError(input, data.error);
                        input.focus();
                    }
                    showShipmentMessage('error', data.error || 'The shipment could not be created.');
                    return;
                }
                const q = data.quote;
                showShipmentMessage('success', 'Shipment ' + toTrackingNumber(data.order_id) + ' created · Price ' +
                    pdpFormatEuro(data.price) + ' (base ' + pdpFormatEuro(q.fee_base) +
                    ' + ' + Number(q.distance_km).toFixed(1) + ' km ' + pdpFormatEuro(q.distance_charge) +
                    ' + weight ' + pdpFormatEuro(q.weight_charge) + '). Pay now so a courier can pick it up.');

                // WP1: pay straight away (it can also be paid later from Orders)
                const pay = document.createElement('button');
                pay.type = 'button';
                pay.className = 'btn-pay';
                pay.textContent = 'Pay ' + pdpFormatEuro(data.price) + ' now';
                pay.addEventListener('click', () => startPayment(data.order_id, pay, shipmentMsg));
                shipmentMsg.appendChild(document.createElement('br'));
                shipmentMsg.appendChild(pay);

                // Clear the form but keep the origin (the depot)
                ['recipient-name', 'delivery-address', 'product-description', 'product-category', 'parcel-length',
                 'parcel-width', 'parcel-height', 'parcel-weight', 'destination-latitude', 'destination-longitude']
                    .forEach(id => { document.getElementById(id).value = ''; });
                updateRoute();
                updatePrice();
            })
            .catch(error => showShipmentMessage('error', error.message))
            .finally(() => { submitButton.disabled = false; });
    });


    // Opening 2_client.html#RR-1008 tracks that parcel straight away
    if (PDP_TRACKING_PATTERN.test(location.hash.slice(1))) {
        trackingInput.value = location.hash.slice(1).toUpperCase();
        track(trackingInput.value);
    }

    // WP1: back from MockGateway - return.php sends the client to 2_client.html?paid=1&order=8 (or paid=0).
    // return.php already asked the gateway itself whether the payment succeeded; this only shows the result.
    const returnParams = new URLSearchParams(location.search);
    if (returnParams.has('paid')) {
        const paid = returnParams.get('paid') === '1';
        const isRto = returnParams.get('type') === 'rto';   // WP4 re-weighting fee
        const orderNumber = returnParams.get('order') ? toTrackingNumber(returnParams.get('order')) : 'your order';
        history.replaceState(null, '', location.pathname + location.hash);   // a refresh does not show it again
        showOrdersTab();
        showMessage(ordersMsg, paid ? 'success' : 'error', paid
            ? (isRto
                ? 'Re-weighting fee paid for ' + orderNumber + '. The parcel is released and the courier continues the delivery.'
                : 'Payment received for ' + orderNumber + '. It is now being offered to the nearest courier.')
            : 'The payment for ' + orderNumber + ' was not completed (declined, cancelled or timed out). ' +
              'Nothing was charged - you can try again with the Pay button.');
    }
});
