(function() {
    'use strict';

    const C = window.MapConfig;
    const U = window.MapUtils;
    const R = window.MapRender;

    let villagesDict = null;
    let pharmaciesMap = {};
    let allRows = [];
    let pointsApteki = [];
    let pointsNoApteki = [];

    let map, layerMarkers, layerLines;

    const showStatus = (data) => {
        const statusEl = document.getElementById('mapStatus');
        if (!statusEl) return;
        let html = `<div class="map-status__row">Найдено населённых пунктов: <b>${data.found}</b>`;
        if (data.missing.length > 0) {
            html += `. Не найдено: <b>${data.missing.length}</b>. <span class="map-status__link" id="toggleMissing">Показать список</span>`;
        }
        html += `</div>`;
        if (data.routes > 0) html += `<div class="map-status__row">Маршрутов: <b>${data.routes}</b></div>`;
        if (data.missing.length > 0) {
            html += `<div class="map-status__missing" id="missingList">${data.missing.map(m => `— ${U.escapeHtml(m)}`).join('<br>')}</div>`;
        }
        statusEl.innerHTML = html;
        statusEl.classList.add('visible');
        const toggle = document.getElementById('toggleMissing');
        if (toggle) toggle.addEventListener('click', () => document.getElementById('missingList').classList.toggle('visible'));
    };

    const clearStatus = () => {
        const statusEl = document.getElementById('mapStatus');
        const weekStatusEl = document.getElementById('weekStatus');
        if (statusEl) { statusEl.innerHTML = ''; statusEl.classList.remove('visible'); }
        if (weekStatusEl) { weekStatusEl.innerHTML = ''; weekStatusEl.classList.remove('visible'); }
    };

    const drawAll = () => {
        if (layerMarkers) layerMarkers.clearLayers();
        if (layerLines) layerLines.clearLayers();
        clearStatus();

        // 1. Серые точки (фоновый слой)
        R.renderNoPharmacies(pointsNoApteki);

        // 2. Зелёные точки (аптеки поверх серых)
        R.renderPharmacies(pointsApteki);

        // 3. Синие маршруты поверх всех
        const s = R.renderRoutes(allRows, villagesDict, pharmaciesMap);

        // Вывод статистики
        const totalPoints = pointsApteki.length + pointsNoApteki.length + s.points.size;
        showStatus({ found: totalPoints, missing: s.missing, routes: s.routes });
    };

    const loadData = async () => {
        try {
            const bust = '?_=' + Date.now();
            const [regRes, resRec, resPharm, resNoPharm, vRes, pRes] = await Promise.all([
                fetch(C.DATA_DIR + 'regions.geojson').catch(() => null),
                fetch(C.DATA_DIR + 'records.json' + bust).catch(() => null),
                fetch(C.DATA_DIR + 'points.json').catch(() => null),
                fetch(C.DATA_DIR + 'points_aptek_net.json').catch(() => null),
                fetch(C.DATA_DIR + 'villages.json').catch(() => null),
                fetch(C.DATA_DIR + 'pharmacies.json' + bust).catch(() => null)
            ]);

            if (regRes && regRes.ok) {
                const geoData = await regRes.json();
                const regionsLayer = L.geoJSON(geoData, {
                    filter: (f) => f.geometry && (f.geometry.type === 'Polygon' || f.geometry.type === 'MultiPolygon'),
                    style: { color: '#94a3b8', weight: 0.7, fillColor: '#f1f5f9', fillOpacity: 0.5 }
                }).addTo(map);
                const bounds = regionsLayer.getBounds();
                if (bounds.isValid()) {
                    map.fitBounds(bounds, { padding: L.point(20, 20) });
                    map.setMaxBounds(bounds.pad(0.05));
                    map.setMinZoom(map.getZoom() - 1);
                }
            }

            if (vRes && vRes.ok) villagesDict = await vRes.json();
            if (pRes && pRes.ok) pharmaciesMap = await pRes.json();

            if (resRec && resRec.ok) {
                const rows = await resRec.json();
                allRows = Array.isArray(rows) ? rows : [];
            }
            if (resPharm && resPharm.ok) pointsApteki = await resPharm.json();
            if (resNoPharm && resNoPharm.ok) pointsNoApteki = await resNoPharm.json();

            drawAll();

            if (window.MapUtilsData) {
                window.MapUtilsData.villagesDict = villagesDict;
                window.MapUtilsData.pharmaciesMap = pharmaciesMap;
            }
        } catch (err) {
            console.error('Ошибка загрузки данных:', err);
        }
    };

    document.addEventListener('DOMContentLoaded', async () => {
        map = L.map('map', {
            zoomControl: false,
            attributionControl: false,
            minZoom: 7,
            maxZoom: 12,
            maxBoundsViscosity: 1.0
        }).setView([56.0, 44.5], 7);

        map.invalidateSize();

        document.getElementById('zoomIn').addEventListener('click', () => map.zoomIn());
        document.getElementById('zoomOut').addEventListener('click', () => map.zoomOut());

        layerMarkers = L.layerGroup().addTo(map);
        layerLines = L.layerGroup().addTo(map);
        R.init(map, layerMarkers, layerLines);

        await loadData();

        window.MapUtilsData = {
            villagesDict,
            pharmaciesMap,
            displayDistrictName: U.displayDistrictName,
            prettyVillage: U.prettyVillage,
            escapeHtml: U.escapeHtml,
            loadData,
            applyLayer: drawAll,
            DATA_DIR: C.DATA_DIR,
            IGNORED_DISTRICTS: C.IGNORED_DISTRICTS
        };
    });
})();
