// Homepage public numbers (spec §3): what unregistered visitors may see - routes made today,
// active couriers and vehicles by type. Live from the database (GET backend/api/public/stats.php,
// no login needed); the page only displays them. Without the PHP server (Live Server) it shows "—".
(function () {
    const API = '../../backend/api/public/stats.php';

    function setText(id, value) {
        const el = document.getElementById(id);
        if (el) el.textContent = value;
    }

    function renderTypes(types) {
        const list = document.getElementById('metric-vehicle-types');
        if (!list) return;
        list.textContent = '';
        types.forEach(function (t) {
            const item = document.createElement('li');
            const count = document.createElement('strong');
            count.textContent = t.total;
            item.append(t.type + ' ', count);
            list.appendChild(item);
        });
    }

    function renderMetrics() {
        fetch(API, { cache: 'no-store' })
            .then(function (res) {
                const type = res.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) throw new Error('no-backend');
                return res.json();
            })
            .then(function (data) {
                if (!data.success) throw new Error(data.error);
                const s = data.stats;
                setText('metric-routes-today', s.routes_today);
                setText('metric-couriers', s.active_couriers);
                setText('metric-vehicles', s.vehicles.total);
                renderTypes(s.vehicles.by_type);
            })
            .catch(function () { /* no PHP server: the tiles keep showing "—" */ });
    }

    document.addEventListener('DOMContentLoaded', renderMetrics);
    window.addEventListener('pageshow', function (e) { if (e.persisted) renderMetrics(); });
})();
