window.MapUtils = (function() {
    const C = window.MapConfig;

    const norm = (s) => (s || '').toString().toLowerCase().replace(/ё/g, 'е').replace(/\s+/g, ' ').trim();
    const prettyVillage = (raw) => String(raw || '').trim().toLowerCase().replace(/(^|[\s\-])([а-яё])/g, (_, p, c) => p + c.toUpperCase());
    const escapeHtml = (s) => String(s == null ? '' : s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '\x27');

    const displayDistrictName = (rawKey) => {
        const k = String(rawKey || '').trim().toLowerCase();
        if (C.DISTRICT_MAP[k]) return C.DISTRICT_MAP[k];
        let s = k.replace(/^городской округ\s+/i, '').replace(/^муниципальный округ\s+/i, '').replace(/^муниципальный район\s+/i, '').replace(/\s+/g, ' ').trim();
        return s.replace(/(^|\s)([а-яё])/g, (_, p, c) => p + c.toUpperCase());
    };

    const normalizeRegionName = (rawName) => {
        if (!rawName) return '';
        const key = String(rawName).trim().toLowerCase().replace(/ё/g, 'е');
        if (C.DISTRICT_MAP[key]) return C.DISTRICT_MAP[key];
        const strip = (s) => s.replace(/^городской округ\s+/i, '').replace(/^муниципальный округ\s+/i, '').replace(/^муниципальный район\s+/i, '').replace(/\s+муниципальный округ$/i, '').replace(/\s+муниципальный район$/i, '').replace(/\s+городской округ$/i, '').replace(/\s+район$/i, '').replace(/\s+округ$/i, '').replace(/\s+/g, ' ').trim();
        const stripped = strip(key);
        for (const [rawKey, display] of Object.entries(C.DISTRICT_MAP)) { if (strip(rawKey) === stripped) return display; }
        if (/^(нижний новгород|н\.?\s*новгород|нновгород|ниж\.?\s*новгород)$/i.test(key)) return 'Нижний Новгород';
        return stripped.replace(/(^|\s)([а-яё])/g, (_, p, c) => p + c.toUpperCase());
    };

    const normDistrict = (s) => {
        const base = norm(s).replace(/муниципальный округ/g, '').replace(/городской округ/g, '').replace(/муниципальный район/g, '').replace(/\bрайон\b/g, '').replace(/\bокруг\b/g, '').replace(/\bмо\b/g, '').replace(/\bг\.?о\.?\b/g, '').replace(/\s+/g, ' ').trim();
        const ALIASES = { 'первомайск': 'первомайский', 'арзамас': 'арзамасский', 'саров': 'саров', 'выкса': 'выксунский', 'кулебаки': 'кулебакский', 'богородск': 'богородский', 'шатки': 'шатковский', 'лукоянов': 'лукояновский', 'сергач': 'сергачский', 'перевоз': 'перевозский', 'починки': 'починковский', 'гагино': 'гагинский', 'большое болдино': 'большеболдинский', 'дивеево': 'дивеевский', 'вознесенское': 'вознесенский' };
        return ALIASES[base] || base;
    };

    const findVillage = (name, district, villagesDict) => {
        if (!villagesDict) return null;
        const nName = norm(name);
        const nDist = normDistrict(district);
        if (nDist) {
            let fallback = null;
            for (const key of Object.keys(villagesDict)) {
                const [keyDist, keyName] = key.split('|');
                if (norm(keyName) !== nName) continue;
                const kd = normDistrict(keyDist);
                if (kd === nDist) return villagesDict[key];
                if (!fallback && (kd.startsWith(nDist) || nDist.startsWith(kd))) fallback = villagesDict[key];
            }
            return fallback;
        }
        for (const key of Object.keys(villagesDict)) {
            const [, keyName] = key.split('|');
            if (norm(keyName) === nName) return villagesDict[key];
        }
        return null;
    };

    const distanceSq = (a, b) => { const dLat = a[0] - b[0]; const dLon = a[1] - b[1]; return dLat * dLat + dLon * dLon; };
    const pickNearest = (coordsList, prevPoint) => {
        if (!coordsList || coordsList.length === 0) return null;
        const points = coordsList.map(c => Array.isArray(c) && c.length >= 2 ? c : null).filter(Boolean);
        if (points.length === 0) return null;
        if (points.length === 1 || !prevPoint) return points[0];
        let best = points[0]; let bestDist = distanceSq(best, prevPoint);
        for (let i = 1; i < points.length; i++) { const d = distanceSq(points[i], prevPoint); if (d < bestDist) { bestDist = d; best = points[i]; } }
        return best;
    };

    const parseDate = (val) => {
        if (!val) return null;
        const s = String(val).trim();
        let m = s.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/); if (m) return new Date(parseInt(m[3]), parseInt(m[2])-1, parseInt(m[1]));
        m = s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/); if (m) return new Date(parseInt(m[3]), parseInt(m[2])-1, parseInt(m[1]));
        m = s.match(/^(\d{4})-(\d{2})-(\d{2})$/); if (m) return new Date(parseInt(m[1]), parseInt(m[2])-1, parseInt(m[3]));
        const d = new Date(s); return isNaN(d) ? null : d;
    };

    const formatDate = (d) => { if (!d) return ''; return `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth()+1).padStart(2, '0')}.${d.getFullYear()}`; };

    const getWeekRange = (today) => {
        const d = new Date(today); const day = d.getDay(); const diff = (day === 0 ? -6 : 1 - day);
        const monday = new Date(d); monday.setDate(d.getDate() + diff); monday.setHours(0,0,0,0);
        const sunday = new Date(monday); sunday.setDate(monday.getDate() + 6); sunday.setHours(23,59,59,999);
        return { monday, sunday };
    };

    const getAptekaStatus = (raw) => {
        const v = String(raw || '').toLowerCase().trim();
        if (/^(да|есть|1|yes|true|\+)$/.test(v)) return { color: '#10b981', text: 'Аптека есть', code: 'yes' };
        if (/^(нет|0|no|false|-)$/.test(v)) return { color: '#ef4444', text: 'Аптеки нет', code: 'no' };
        return { color: '#64748b', text: 'Статус не указан', code: 'unknown' };
    };

    return {
        norm, prettyVillage, escapeHtml, displayDistrictName, normalizeRegionName, normDistrict,
        findVillage, pickNearest, parseDate, formatDate, getWeekRange, getAptekaStatus
    };
})();
