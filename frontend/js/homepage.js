// Homepage numbers that ANYONE may see, also without logging in (spec §3):
// routes made today, number of couriers and vehicles by type - live from the database
// through GET backend/api/public/stats.php (only totals, no personal data).
// Opened without the PHP server (Live Server / file), the boxes show "—".
(function () {
    const PUBLIC_STATS_API = '../../backend/api/public/stats.php';

    function set(id, text) {
        const element = document.getElementById(id);
        if (element) element.textContent = text;
    }

    function render(stats) {
        set('metric-routes-today', stats.routes_today.created);
        set('metric-routes-detail', stats.routes_today.completed + ' finished');
        set('metric-couriers', stats.couriers);
        set('metric-vehicles', stats.vehicles.total);

        const list = document.getElementById('metric-vehicle-types');
        list.innerHTML = '';
        stats.vehicles.by_type.forEach(function (row) {
            const item = document.createElement('li');
            const name = document.createElement('span');
            const total = document.createElement('strong');
            name.textContent = row.type;          // textContent: never HTML from the server
            total.textContent = row.total;
            item.append(name, total);
            list.appendChild(item);
        });
    }

    function loadMetrics() {
        fetch(PUBLIC_STATS_API, { cache: 'no-store' })
            .then(function (response) {
                if ((response.headers.get('Content-Type') || '').indexOf('application/json') === -1) throw new Error('no-backend');
                return response.json();
            })
            .then(function (data) {
                if (!data.success) throw new Error(data.error);
                render(data.stats);
            })
            .catch(function () {
                set('metric-routes-detail', 'live numbers need the PHP server');
            });
    }

    document.addEventListener('DOMContentLoaded', loadMetrics);
    window.addEventListener('pageshow', function (event) { if (event.persisted) loadMetrics(); });
})();
