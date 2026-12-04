// =========================================
// WP3 – Delivery proposals with a 60-second response window (3_courier.html)
// Talks to the PHP backend (backend/api/dispatch/*.php), so it only works when the site
// is opened through MAMP (http://localhost:8888/...). On Live Server it shows a short note.
//
//  - every 3 s: GET offer.php  -> my current proposal (the backend also expires old offers
//                                 and sends new ones – there is no cron job)
//  - countdown runs in the browser between two checks and is corrected on every check
//  - Accept / Decline: POST accept.php / decline.php with {offer_id}
//  - GET board.php -> who has what (Waiting / Offered to X – 42 s / Accepted / On the road)
//  - a small Leaflet map in the proposal shows where the courier is (last drop-off),
//    the pickup and the drop-off – the courier page's route map (WP2) is not touched
// Needs data.js (pdpCurrentUser, pdpFormatDateTime).
// =========================================
(function () {
    const API = '../../backend/api/dispatch/';
    const POLL_MS = 3000;

    const panel = document.getElementById('dispatch-panel');
    // Not a logged-in courier: data.js already shows "No access", so do not poll the backend
    if (!panel || !pdpHasAccess(['courier'])) return;
    const offerBox = document.getElementById('dispatch-offer');
    const statusLine = document.getElementById('dispatch-status');
    const boardBody = document.getElementById('dispatch-board');

    let offer = null;          // the proposal shown right now
    let deadline = 0;          // Date.now() value when its 60 s are over
    let busy = false;          // an Accept/Decline request is running
    let pollTimer = null;
    let tickTimer = null;
    let offerMap = null;       // the small Leaflet map inside the proposal card

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function setStatus(type, text) {
        statusLine.className = 'dispatch-status' + (type ? ' dispatch-status-' + type : '');
        statusLine.textContent = text || '';
    }

    // ---------- talking to the backend ----------

    // TEMPORARY until the backend login exists: tell PHP which demo courier this is.
    // TODO(login): remove the header – PHP will use the session instead.
    function request(file, options) {
        const me = pdpCurrentUser();
        const headers = Object.assign({ 'X-Demo-User': me && me.username ? me.username : '' },
            options && options.body ? { 'Content-Type': 'application/json' } : {});
        return fetch(API + file, Object.assign({ cache: 'no-store', credentials: 'same-origin' }, options, { headers: headers }))
            .then(function (res) {
                const type = res.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) throw new Error('no-backend');
                return res.json().then(function (data) { return { status: res.status, data: data }; });
            });
    }

    function backendMissing() {
        clearInterval(pollTimer);
        clearInterval(tickTimer);
        removeOfferMap();
        offerBox.innerHTML = '';
        boardBody.innerHTML = '';
        setStatus('info', 'Live delivery proposals need the PHP backend. Open the site through MAMP ' +
            '(http://localhost:8888) with the cms database imported.');
    }

    // ---------- the proposal card ----------

    function removeOfferMap() {
        if (offerMap) {
            offerMap.remove();
            offerMap = null;
        }
    }

    // You -> pickup (dashed: the straight-line distance dispatch used) and pickup -> drop-off
    function drawOfferMap() {
        if (typeof L === 'undefined' || !offer || !document.getElementById('dispatch-map')) return;
        const you = offer.courier_location ? [offer.courier_location.lat, offer.courier_location.lon] : null;
        const pickup = [offer.pickup.lat, offer.pickup.lon];
        const dropoff = [offer.dropoff.lat, offer.dropoff.lon];

        offerMap = L.map('dispatch-map', { scrollWheelZoom: false, attributionControl: true });
        pdpAddTileLayer(offerMap);

        function pin(latlng, label, css, popup) {
            return L.marker(latlng, {
                icon: L.divIcon({ className: 'dispatch-pin ' + css, html: label, iconSize: [34, 34], iconAnchor: [17, 17] }),
                title: popup
            }).bindPopup(popup).addTo(offerMap);
        }

        const points = [pickup, dropoff];
        if (you) {
            points.push(you);
            L.polyline([you, pickup], { color: '#0369a1', weight: 3, dashArray: '6 8' })
                .bindTooltip(offer.distance_km.toFixed(2) + ' km', { permanent: true, direction: 'center', className: 'dispatch-distance' })
                .addTo(offerMap);
            pin(you, 'You', 'dispatch-pin-you', 'You are here (' + offer.courier_location.source + ')');
        }
        L.polyline([pickup, dropoff], { color: '#0f172a', weight: 3, opacity: 0.7 }).addTo(offerMap);
        pin(pickup, 'P', 'dispatch-pin-pickup', 'Pickup');
        pin(dropoff, 'D', 'dispatch-pin-dropoff', 'Drop-off');
        offerMap.fitBounds(L.latLngBounds(points), { padding: [30, 30], maxZoom: 15 });
    }

    function renderOffer() {
        removeOfferMap();
        if (!offer) {
            offerBox.innerHTML = '<p class="empty-text">No proposal for you right now. New paid orders are offered to the nearest courier with room in their vehicle.</p>';
            return;
        }
        const p = offer.product;
        offerBox.innerHTML = `
            <article class="dispatch-offer" aria-label="Delivery proposal for order ${offer.order_id}">
                <div class="dispatch-offer-main">
                    <p class="dispatch-offer-label">New delivery proposal</p>
                    <h4 class="dispatch-offer-title">Order #${escapeHtml(offer.order_id)} · ${escapeHtml(p.description)}</h4>
                    <div class="product-chips">
                        <span class="product-chip${String(p.category).toLowerCase() === 'fragile' ? ' product-chip-fragile' : ''}">${escapeHtml(p.category)}</span>
                        <span class="product-chip">${escapeHtml(p.weight_kg)} kg</span>
                        <span class="product-chip">${escapeHtml(p.volume_m3)} m³</span>
                        <span class="product-chip">${escapeHtml(offer.distance_km.toFixed(2))} km from your last drop-off</span>
                    </div>
                    <p class="dispatch-offer-route">Pickup ${offer.pickup.lat.toFixed(4)}, ${offer.pickup.lon.toFixed(4)}
                        → Drop-off ${offer.dropoff.lat.toFixed(4)}, ${offer.dropoff.lon.toFixed(4)}</p>
                </div>
                <div class="dispatch-offer-timer">
                    <span class="dispatch-seconds" id="dispatch-seconds">${offer.seconds_left}</span>
                    <span class="dispatch-seconds-label">seconds left</span>
                    <div class="dispatch-bar"><div class="dispatch-bar-fill" id="dispatch-bar-fill"></div></div>
                </div>
                <div class="dispatch-map-wrap">
                    <div class="dispatch-map" id="dispatch-map" role="img"
                         aria-label="Map: your location, the pickup and the drop-off of order ${escapeHtml(offer.order_id)}"></div>
                    <ul class="dispatch-map-legend">
                        <li><span class="legend-pin legend-you">You</span> your ${escapeHtml(offer.courier_location ? offer.courier_location.source : 'location')}</li>
                        <li><span class="legend-pin legend-pickup">P</span> pickup · ${escapeHtml(offer.distance_km.toFixed(2))} km away (straight line, as dispatch measures it)</li>
                        <li><span class="legend-pin legend-dropoff">D</span> drop-off</li>
                    </ul>
                </div>
                <div class="dispatch-offer-actions">
                    <button type="button" class="btn-primary" id="dispatch-accept">Accept</button>
                    <button type="button" class="btn-danger" id="dispatch-decline">Decline</button>
                </div>
            </article>`;
        document.getElementById('dispatch-accept').addEventListener('click', function () { respond('accept'); });
        document.getElementById('dispatch-decline').addEventListener('click', function () { respond('decline'); });
        drawOfferMap();
        tick();
    }

    // Updates the countdown four times a second (between two checks with the backend)
    function tick() {
        if (!offer) return;
        const secondsEl = document.getElementById('dispatch-seconds');
        const fill = document.getElementById('dispatch-bar-fill');
        if (!secondsEl) return;
        const left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        secondsEl.textContent = left;
        fill.style.width = (100 * left / (offer.window || 60)) + '%';
        fill.classList.toggle('dispatch-bar-low', left <= 10);
        if (left === 0 && !busy) {
            offer = null;
            setStatus('warn', 'Time is up – the order was offered to the next courier.');
            renderOffer();
            poll();
        }
    }

    // ---------- checking for proposals ----------

    function poll() {
        if (busy || document.hidden) return;
        request('offer.php').then(function (res) {
            if (!res.data.success) { setStatus('error', res.data.error); return; }
            const next = res.data.offer;
            const changed = (next && next.offer_id) !== (offer && offer.offer_id);
            offer = next;
            if (offer) deadline = Date.now() + offer.seconds_left * 1000;   // corrected on every check
            if (changed) {
                renderOffer();
                if (offer) setStatus('', '');
            }
            loadBoard();
        }).catch(function (e) {
            if (e.message === 'no-backend') backendMissing();
            else setStatus('error', 'Cannot reach the dispatch service right now – retrying…');
        });
    }

    function respond(action) {
        if (!offer || busy) return;
        busy = true;
        const current = offer;
        panel.querySelectorAll('.dispatch-offer-actions button').forEach(function (b) { b.disabled = true; });
        request(action + '.php', { method: 'POST', body: JSON.stringify({ offer_id: current.offer_id }) })
            .then(function (res) {
                busy = false;
                offer = null;
                renderOffer();
                if (!res.data.success) {
                    setStatus('error', res.data.error);
                } else if (action === 'accept') {
                    setStatus('success', 'Order #' + res.data.order_id + ' is yours. It is now "Initiated" in the database.');
                    // WP2: courier.js reloads "Available orders" so the order can be pooled into a route
                    document.dispatchEvent(new CustomEvent('pdp:order-accepted', { detail: { orderId: res.data.order_id } }));
                } else {
                    const n = res.data.next;
                    setStatus('info', 'Declined. ' + (n ? 'Order #' + n.order_id + ' was offered to ' + n.courier + '.'
                                                       : 'No other courier has room right now – the order waits in the queue.'));
                }
                poll();
            })
            .catch(function () {
                busy = false;
                setStatus('error', 'The answer could not be sent – please try again.');
                renderOffer();
            });
    }

    // ---------- the shared queue ----------

    function loadBoard() {
        request('board.php').then(function (res) {
            if (!res.data.success) return;
            const me = pdpCurrentUser();
            const rows = res.data.orders;
            if (!rows.length) {
                boardBody.innerHTML = '<tr><td colspan="5" class="empty-text">No open orders in the database.</td></tr>';
                return;
            }
            boardBody.innerHTML = rows.map(function (o) {
                const mine = me && o.courier === me.name;
                let state = o.state;
                let css = 'status-initiated';
                if (o.state === 'Waiting') css = 'status-waiting';
                if (o.state === 'Offered') { state = 'Offered · ' + o.seconds_left + ' s left'; css = 'status-offered'; }
                if (o.state === 'On the road') css = 'status-progress';
                return `<tr class="${mine ? 'row-mine' : ''}">
                    <td><strong>#${escapeHtml(o.order_id)}</strong></td>
                    <td>${escapeHtml(o.description)} · ${escapeHtml(o.weight_kg)} kg</td>
                    <td>${escapeHtml(o.courier ? o.courier + (mine ? ' (you)' : '') : '—')}</td>
                    <td><span class="status-badge ${css}">${escapeHtml(state)}</span></td>
                    <td>${escapeHtml(pdpFormatDateTime(String(o.created_at).replace(' ', 'T')))}</td>
                </tr>`;
            }).join('');
        }).catch(function () { /* the offer check already reports problems */ });
    }

    // ---------- start ----------

    renderOffer();
    poll();
    pollTimer = setInterval(poll, POLL_MS);
    tickTimer = setInterval(tick, 250);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
