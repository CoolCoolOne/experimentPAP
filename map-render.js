window.MapRender = (function() {
    const C = window.MapConfig;
    const U = window.MapUtils;

    let mapRef = null;
    let markersLayer = null;
    let routesLayer = null;
    const routePolylines = {};

    const init = (map, mLayer, rLayer) => {
        mapRef = map;
        markersLayer = mLayer;
        routesLayer = rLayer;
    };

    const makeMarkerIcon = (num, color, size = 18) => {
        const isTiny = size <= 8;
        const font = isTiny ? 0 : Math.max(10, Math.round(size * 0.55));
        const label = isTiny ? '' : String(num).replace(/[<>]/g, '');
        return L.divIcon({
            className: 'route-marker-wrapper',
            html: `<div class="route-marker" style="background:${color};width:${size}px;height:${size}px;font-size:${font}px;line-height:${size}px;">${label}</div>`,
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
            popupAnchor: [0, -size / 2]
        });
    };

    const makeRouteLabel = (num, color) => L.divIcon({
        className: 'route-label-wrapper',
        html: `<div class="route-label" style="border-color:${color};color:${color};">№${String(num).replace(/[<>]/g, '')}</div>`,
        iconSize: L.point(44, 20),
        iconAnchor: L.point(22, 10)
    });

    const smoothPolyline = (latlngs, segments = 12) => {
        if (latlngs.length < 3) return latlngs;
        const points = latlngs.map(p => ({ lat: p[0], lng: p[1] }));
        const result = [];
        const extended = [points[0], ...points, points[points.length - 1]];
        for (let i = 1; i < extended.length - 2; i++) {
            const p0 = extended[i - 1], p1 = extended[i], p2 = extended[i + 1], p3 = extended[i + 2];
            for (let t = 0; t <= 1; t += 1 / segments) {
                const t2 = t * t, t3 = t2 * t;
                const lat = 0.5 * (2 * p1.lat + (-p0.lat + p2.lat) * t + (2 * p0.lat - 5 * p1.lat + 4 * p2.lat - p3.lat) * t2 + (-p0.lat + 3 * p1.lat - 3 * p2.lat + p3.lat) * t3);
                const lng = 0.5 * (2 * p1.lng + (-p0.lng + p2.lng) * t + (2 * p0.lng - 5 * p1.lng + 4 * p2.lng - p3.lng) * t2 + (-p0.lng + 3 * p1.lng - 3 * p2.lng + p3.lng) * t3);
                result.push([lat, lng]);
            }
        }
        result.push([points[points.length - 1].lat, points[points.length - 1].lng]);
        return result;
    };

    const highlightRoute = (num, moveMap) => {
        const polyline = routePolylines[num];
        if (!polyline) return;
        Object.keys(routePolylines).forEach(key => {
            const pl = routePolylines[key];
            const baseColor = C.ROUTE_COLORS[(parseInt(key, 10) - 1) % C.ROUTE_COLORS.length];
            const isActive = key === num;
            pl.setStyle({ color: isActive ? '#004EA6' : baseColor, weight: isActive ? 5 : 3, opacity: isActive ? 1 : 0.6 });
        });
        if (!moveMap || !mapRef) return;
        const bounds = polyline.getBounds();
        if (bounds.isValid()) mapRef.fitBounds(bounds, { padding: L.point(80, 80), maxZoom: Math.min(mapRef.getZoom() + 1, 10) });
    };

    const resetHighlight = () => {
        Object.keys(routePolylines).forEach(key => {
            const pl = routePolylines[key];
            const baseColor = C.ROUTE_COLORS[(parseInt(key, 10) - 1) % C.ROUTE_COLORS.length];
            pl.setStyle({ color: baseColor, weight: 3, opacity: 0.6 });
        });
    };

    const renderPharmList = (d) => {
        if (!Array.isArray(d.aptekaList) || !d.aptekaList.length) return '';
        let html = `<div class="map-popup__row"><span class="map-popup__label">Аптеки:</span><span class="map-popup__value"></span></div><ul class="map-popup__pharm-list">`;
        d.aptekaList.forEach(p => {
            const line = [U.escapeHtml(p.name || ''), U.escapeHtml(p.address || '')].filter(Boolean).join(' — ');
            html += `<li>${line || '—'}</li>`;
        });
        return html + `</ul>`;
    };

    const getRowData = (row, pharmaciesMap) => {
        const key = (row.district && row.name) ? (U.norm(row.district) + '|' + U.norm(row.name)) : '';
        const pharm = key ? (pharmaciesMap[key] || null) : null;
        let aptekaRaw = 'unknown';
        if (pharm && pharm.apteka) aptekaRaw = pharm.apteka;
        else if (row.apteka) aptekaRaw = row.apteka;

        return {
            name: row.name || '',
            district: row.district || '',
            aptekaRaw,
            aptekaList: (pharm && pharm.apteka === 'да' && Array.isArray(pharm.pharmacies)) ? pharm.pharmacies : [],
            ipRaw: (pharm && pharm.ip) ? pharm.ip : (row.ip || ''),
            moRaw: (pharm && pharm.mo) ? pharm.mo : (row.mo || ''),
            routeNum: String(row.routeNum || '').trim(),
            dateRaw: row.date || '',
            time: row.time || '',
            member: row.member || '',
            inn: row.inn || '',
            permit: row.permit || '',
            permitEnd: row.permitEnd || '',
            phone: row.phone || '',
            note: row.note || ''
        };
    };
    // 1. Отрисовка Аптек (Зелёные кружки на Canvas)
    const renderPharmacies = (points) => {
        if (!Array.isArray(points)) return;
        const batch = [];

        points.forEach(p => {
            const lat = parseFloat(p.lat);
            const lon = parseFloat(p.lon);
            if (isNaN(lat) || isNaN(lon)) return;

            const circle = L.circleMarker([lat, lon], {
                radius: 8,
                fillColor: '#10b981',
                color: '#ffffff',
                weight: 2,
                fillOpacity: 1
            }).bindPopup(() => {
                let popup = `<div class="map-popup">
                    <div class="map-popup__title" style="color:#10b981;">${U.escapeHtml(p.name || 'Без названия')}</div>`;
                if (p.pharmacy_name) popup += `<div class="map-popup__row"><span class="map-popup__label">Аптека:</span> ${U.escapeHtml(p.pharmacy_name)}</div>`;
                if (p.street) popup += `<div class="map-popup__row"><span class="map-popup__label">Адрес:</span> ${U.escapeHtml(p.street)} ${p.house ? 'д. ' + p.house : ''}</div>`;
                return popup + `</div>`;
            });

            batch.push(circle);
        });

        if (batch.length > 0) {
            markersLayer.addLayer(L.layerGroup(batch));
        }
    };

    // 2. Отрисовка НП без аптек (Серые кружки на Canvas)
    const renderNoPharmacies = (points) => {
        if (!Array.isArray(points)) return;
        const batch = [];

        points.forEach(p => {
            const lat = parseFloat(p.lat);
            const lon = parseFloat(p.lon);
            if (isNaN(lat) || isNaN(lon)) return;

            const circle = L.circleMarker([lat, lon], {
                radius: 3.5,
                fillColor: '#94a3b8',
                color: '#94a3b8',
                weight: 1,
                fillOpacity: 0.85
            }).bindPopup(() => {
                let popup = `<div class="map-popup">
                    <div class="map-popup__title" style="color:#64748b;">${U.escapeHtml(p.name || 'Без названия')}</div>`;
                if (p.district) popup += `<div class="map-popup__row"><span class="map-popup__label">Район:</span> ${U.escapeHtml(p.district)}</div>`;
                return popup + `</div>`;
            });

            batch.push(circle);
        });

        if (batch.length > 0) {
            markersLayer.addLayer(L.layerGroup(batch));
        }
    };

    // 3. Отрисовка Маршрутов (Синие линии и точки поверх всех)
    const renderRoutes = (rows, villagesDict, pharmaciesMap) => {
        const stats = { missing: [], routes: 0, points: new Set() };
        const plotted = new Set();
        const routeBuckets = {};
        const rowsByRoute = {};

        rows.forEach(row => {
            const d = getRowData(row, pharmaciesMap);
            if (!d.routeNum) return;
            if (!rowsByRoute[d.routeNum]) rowsByRoute[d.routeNum] = [];
            rowsByRoute[d.routeNum].push(row);
        });

        Object.keys(rowsByRoute).forEach(routeNum => {
            let prevPoint = null;
            rowsByRoute[routeNum].sort((a, b) => {
                const ta = U.parseDate(getRowData(a, pharmaciesMap).dateRaw);
                const tb = U.parseDate(getRowData(b, pharmaciesMap).dateRaw);
                if (ta && tb) return ta - tb;
                if (ta) return -1;
                if (tb) return 1;
                return 0;
            });
            rowsByRoute[routeNum].forEach(row => {
                const d = getRowData(row, pharmaciesMap);
                if (!d.name) return;
                const coordsList = U.findVillage(d.name, d.district, villagesDict);
                if (!coordsList || coordsList.length === 0) {
                    stats.missing.push(`${d.name} (${d.district || '—'})`);
                    return;
                }
                const coord = U.pickNearest(coordsList, prevPoint);
                if (!coord) return;
                prevPoint = coord;
                const [lat, lon] = coord;
                const dateObj = U.parseDate(d.dateRaw);
                const dateStr = dateObj ? U.formatDate(dateObj) : String(d.dateRaw || '');
                const scheduleText = [dateStr, d.time].filter(Boolean).join(', ');

                const key = U.normDistrict(d.district) + '|' + U.norm(d.name);
                if (!plotted.has(key)) {
                    const marker = L.marker([lat, lon], {
                        icon: makeMarkerIcon(routeNum, '#004EA6', 18),
                        zIndexOffset: 1000
                    }).bindPopup(() => {
                        let popup = `<div class="map-popup"><div class="map-popup__title">${U.escapeHtml(U.prettyVillage(d.name))}</div>`;
                        popup += `<div class="map-popup__row"><span class="map-popup__label">Район:</span><span class="map-popup__value">${U.escapeHtml(U.displayDistrictName(d.district)) || '—'}</span></div>`;
                        popup += `<div class="map-popup__row"><span class="map-popup__label">Маршрут:</span><span class="map-popup__value">№${U.escapeHtml(routeNum)}</span></div>`;
                        if (scheduleText) popup += `<div class="map-popup__row"><span class="map-popup__label">Выезд:</span><span class="map-popup__value">${U.escapeHtml(scheduleText)}</span></div>`;
                        if (d.note) popup += `<div class="map-popup__note">${U.escapeHtml(d.note)}</div>`;
                        return popup + `</div>`;
                    });

                    marker.on('popupopen', () => highlightRoute(routeNum, false));
                    marker.on('popupclose', () => resetHighlight());

                    markersLayer.addLayer(marker);
                    plotted.add(key);
                    stats.points.add(key);
                }
                if (!routeBuckets[routeNum]) routeBuckets[routeNum] = [];
                routeBuckets[routeNum].push({ name: d.name, lat, lon, dateObj, dateStr, time: d.time });
            });
        });

        Object.keys(routeBuckets).forEach(num => {
            const points = routeBuckets[num];
            stats.routes++;
            if (points.length >= 2) {
                const rawLatLngs = points.map(p => [p.lat, p.lon]);
                const smoothLatLngs = smoothPolyline(rawLatLngs, 12);
                const polyline = L.polyline(smoothLatLngs, { color: '#004EA6', weight: 3, opacity: 0.6 });
                polyline.on('popupopen', () => highlightRoute(num, true));
                polyline.on('popupclose', () => resetHighlight());

                routesLayer.addLayer(polyline);
                routePolylines[num] = polyline;

                const midIdx = Math.floor(smoothLatLngs.length / 2);
                const midPoint = smoothLatLngs[midIdx];
                routesLayer.addLayer(L.marker(midPoint, { icon: makeRouteLabel(num, '#004EA6'), interactive: false }));
            }
        });

        const { monday, sunday } = U.getWeekRange(new Date());
        let weekCount = 0;
        rows.forEach(row => {
            const d = getRowData(row, pharmaciesMap);
            if (!d.routeNum) return;
            const dt = U.parseDate(d.dateRaw);
            if (dt && dt >= monday && dt <= sunday) weekCount++;
        });
        const weekStatusEl = document.getElementById('weekStatus');
        if (weekStatusEl) {
            if (weekCount === 0) weekStatusEl.innerHTML = `На этой неделе (${U.formatDate(monday)}–${U.formatDate(sunday)}) выездов не запланировано.`;
            else weekStatusEl.innerHTML = `На этой неделе (${U.formatDate(monday)}–${U.formatDate(sunday)}): <b>${weekCount}</b> ${weekCount === 1 ? 'выезд' : (weekCount < 5 ? 'выезда' : 'выездов')}.`;
            weekStatusEl.classList.add('visible');
        }

        return stats;
    };

    return { init, makeMarkerIcon, makeRouteLabel, renderPharmacies, renderNoPharmacies, renderRoutes, highlightRoute, resetHighlight, smoothPolyline, getRowData };
})();
