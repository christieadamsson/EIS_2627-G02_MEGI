// =========================================
// Client page (2_client.html)
// Needs data.js (sample data + storage helpers) and Leaflet.
// =========================================

document.addEventListener('DOMContentLoaded', () => {

    // Only logged-in clients can use this page (data-require-role="client", checked in data.js)
    if (!pdpHasAccess(['client'])) return;
    const CLIENT = pdpCurrentUser().name;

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

    btnOrders.addEventListener('click', () => {
        renderOrders();
        switchTab(btnOrders, viewOrders, 'ORDERS', 'Everything you have sent with PDP.');
    });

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

        // Vehicle details come from the vehicle list (plate is set when the courier starts the route)
        const vehicle = order.vehicle ? pdpGetVehicles().find(v => v.plate === order.vehicle) : null;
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
                          ' + weight ' + pdpFormatEuro(b.weightCharge) : '' });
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

        heading.textContent = order.id + ' · ' + (order.status === PDP_STATUS.INITIATED
            ? (order.courier ? 'ACCEPTED BY COURIER' : 'ORDER RECEIVED')
            : order.status === PDP_STATUS.COMPLETED ? 'DELIVERED' : order.status.toUpperCase());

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

        let html = trackingStats(order) + `<p>To ${escapeHtml(order.recipient)} · ${escapeHtml(order.address)}</p>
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
        // A client can only track their own parcels
        const order = pdpFindClientOrder(number, CLIENT);
        if (!order) {
            trackingInput.classList.add('input-error');
            trackingError.textContent = 'No parcel ' + number.toUpperCase() + ' found in your orders.';
            document.getElementById('tracking-result').hidden = true;
            return;
        }
        renderTracking(order);
    }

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
        if (status === PDP_STATUS.IN_PROGRESS) return 'st-progress';
        if (status === PDP_STATUS.COMPLETED) return 'st-completed';
        if (status === PDP_STATUS.CANCELLED) return 'st-cancelled';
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
                </div>
                <button type="button" class="btn-view-status" data-id="${escapeHtml(o.id)}">View status</button>
            </div>`;
    }

    function renderOrders() {
        const orders = pdpGetOrders();
        // Newest orders first
        const mine = orders.filter(o => o.client === CLIENT)
            .sort((a, b) => String(b.createdAt || '').localeCompare(String(a.createdAt || '')));
        const active = mine.filter(o => o.status === PDP_STATUS.INITIATED || o.status === PDP_STATUS.IN_PROGRESS);
        const history = mine.filter(o => o.status === PDP_STATUS.COMPLETED || o.status === PDP_STATUS.CANCELLED);

        document.getElementById('client-system-order-count').textContent = orders.length;
        document.getElementById('active-orders').innerHTML = active.length
            ? active.map(orderCard).join('') : '<p class="empty-text">No active orders.</p>';
        document.getElementById('history-orders').innerHTML = history.length
            ? history.map(orderCard).join('') : '<p class="empty-text">No completed orders yet.</p>';
    }

    // "View status" opens the tracking tab for that order
    viewOrders.addEventListener('click', event => {
        const button = event.target.closest('.btn-view-status');
        if (!button) return;
        trackingInput.value = button.dataset.id;
        showTrackingTab();
        track(button.dataset.id);
    });

    window.addEventListener('storage', event => {
        if (event.key === 'pdpOrders') renderOrders();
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
        shipmentMsg.className = 'form-msg ' + (type === 'error' ? 'msg-error' : 'msg-success');
        shipmentMsg.textContent = text;
        shipmentMsg.hidden = false;
    }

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

        // All valid: create the order (status Initiated) and save it
        const value = id => document.getElementById(id).value.trim();
        const l = Number(value('parcel-length'));
        const w = Number(value('parcel-width'));
        const h = Number(value('parcel-height'));
        const order = {
            id: pdpNextOrderId(),
            client: CLIENT,
            recipient: value('recipient-name'),
            address: value('delivery-address'),
            originLat: Number(value('origin-latitude')),
            originLng: Number(value('origin-longitude')),
            destLat: Number(value('destination-latitude')),
            destLng: Number(value('destination-longitude')),
            product: {
                description: value('product-description'),
                category: value('product-category'),
                weightKg: Number(value('parcel-weight')),
                volumeM3: Number(((l * w * h) / 1000000).toFixed(4))
            },
            status: PDP_STATUS.INITIATED,
            attempt: 1,
            courier: null,
            vehicle: null,
            createdAt: pdpNow(),
            acceptedAt: null,
            pickedUpAt: null,
            completedAt: null,
            cancelledAt: null,
            pod: null
        };
        // Price at the moment of ordering (later rate changes do not change it)
        const quote = currentQuote();
        if (quote) {
            order.price = quote.total;
            order.distanceKm = Number(quote.distanceKm.toFixed(2));
            order.priceBreakdown = {
                feeBase: quote.feeBase, distanceCharge: quote.distanceCharge,
                weightCharge: quote.weightCharge, chargeableKg: Number(quote.chargeableKg.toFixed(2)),
                distanceSource: quote.distanceSource
            };
        }
        const orders = pdpGetOrders();
        orders.push(order);
        pdpSaveOrders(orders);

        showShipmentMessage('success', 'Shipment created! Your tracking number is ' + order.id +
            (typeof order.price === 'number' ? ' · Price ' + pdpFormatEuro(order.price) +
                (order.priceBreakdown ? ' (base ' + pdpFormatEuro(order.priceBreakdown.feeBase) +
                    ' + distance ' + pdpFormatEuro(order.priceBreakdown.distanceCharge) +
                    ' + weight ' + pdpFormatEuro(order.priceBreakdown.weightCharge) + ')' : '') : '') + '.');

        // Clear the form but keep the origin (the depot)
        ['recipient-name', 'delivery-address', 'product-description', 'product-category', 'parcel-length',
         'parcel-width', 'parcel-height', 'parcel-weight', 'destination-latitude', 'destination-longitude']
            .forEach(id => { document.getElementById(id).value = ''; });
        updateRoute();
        updatePrice();
    });


    // Opening 2_client.html#RR-1042 tracks that parcel straight away
    if (PDP_TRACKING_PATTERN.test(location.hash.slice(1))) {
        trackingInput.value = location.hash.slice(1).toUpperCase();
        track(trackingInput.value);
    }
});
