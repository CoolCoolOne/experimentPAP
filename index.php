<?
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/header.php");
$APPLICATION->SetTitle("Эксперимент по розничной торговле лекарствами через передвижные аптечные пункты");
$APPLICATION->SetAdditionalCSS("https://unpkg.com/leaflet@1.9.4/dist/leaflet.css");
$APPLICATION->SetAdditionalCSS("/dokumenty/provision/version_updated/main.css");
?>

<?php
global $USER;

$error = "";
$uploadDir = "/dokumenty/provision/version_updated/data/";
$fullUploadPath = $_SERVER["DOCUMENT_ROOT"] . $uploadDir;
$recordsPath = $fullUploadPath . "records.json";
$pharmaciesPath = $fullUploadPath . "pharmacies.json";
$archiveDir = $fullUploadPath . "archive/";

function readRecords(string $path): array {
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function writeRecords(string $path, array $rows): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $json = json_encode(array_values($rows), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return @file_put_contents($path, $json, LOCK_EX) !== false;
}

function readPharmacies(string $path): array {
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function writePharmacies(string $path, array $map): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return @file_put_contents($path, $json, LOCK_EX) !== false;
}

function sanitizeStr($v): string {
    return trim((string)$v);
}

function sanitizeYesNo($v): string {
    $v = trim((string)$v);
    return in_array($v, ["да","нет",""], true) ? $v : "";
}

if ($USER->IsAuthorized() && $_SERVER["REQUEST_METHOD"] === "POST" && check_bitrix_sessid()) {
    $action = $_POST["action"] ?? "";

    if ($action === "save_pharmacies") {
        $incoming = json_decode($_POST["pharmacies_data"] ?? "{}", true);
        if (!is_array($incoming)) {
            $error = "Некорректные данные справочника.";
        } else {
            $clean = [];
            foreach ($incoming as $key => $v) {
                if (!is_string($key) || !is_array($v)) continue;

                $apteka = sanitizeYesNo($v["apteka"] ?? "");
                $ip     = sanitizeYesNo($v["ip"] ?? "");
                $mo     = sanitizeYesNo($v["mo"] ?? "");

                $list = [];
                if ($apteka === "да") {
                    foreach (($v["pharmacies"] ?? []) as $p) {
                        if (!is_array($p)) continue;
                        $n = sanitizeStr($p["name"] ?? "");
                        $a = sanitizeStr($p["address"] ?? "");
                        if ($n === "" && $a === "") continue;
                        $list[] = [
                            "name"    => $n,
                            "address" => $a,
                            "phone"   => sanitizeStr($p["phone"] ?? ""),
                            "note"    => sanitizeStr($p["note"] ?? ""),
                        ];
                    }
                }

                $clean[$key] = [
                    "apteka"     => $apteka,
                    "pharmacies" => $list,
                    "ip"         => $ip,
                    "mo"         => $mo,
                    "note"       => sanitizeStr($v["note"] ?? ""),
                ];
            }

            if (writePharmacies($pharmaciesPath, $clean)) {
                LocalRedirect($APPLICATION->GetCurPage() . '?pharm_saved=1');
            } else {
                $error = "Ошибка записи справочника аптек";
            }
        }
    }

    if ($action === "save_all") {
        $incoming = json_decode($_POST["rows_data"] ?? "[]", true);
        if (!is_array($incoming)) {
            $error = "Некорректные данные.";
        } else {
            $existing = readRecords($recordsPath);
            $byId = [];
            foreach ($existing as $r) {
                if (!empty($r["id"])) $byId[$r["id"]] = $r;
            }

            foreach ($incoming as $r) {
                if (!is_array($r)) continue;
                $district = sanitizeStr($r["district"] ?? "");
                $name     = sanitizeStr($r["name"] ?? "");
                if ($district === "" || $name === "") continue;

                $id = sanitizeStr($r["id"] ?? "");
                if (!$id) $id = bin2hex(random_bytes(6));

                $byId[$id] = [
                    "id"         => $id,
                    "district"   => $district,
                    "name"       => $name,
                    "routeNum"   => sanitizeStr($r["routeNum"] ?? ""),
                    "date"       => sanitizeStr($r["date"] ?? ""),
                    "time"       => sanitizeStr($r["time"] ?? ""),
                    "member"     => sanitizeStr($r["member"] ?? ""),
                    "inn"        => sanitizeStr($r["inn"] ?? ""),
                    "permit"     => sanitizeStr($r["permit"] ?? ""),
                    "permitEnd"  => sanitizeStr($r["permitEnd"] ?? ""),
                    "phone"      => sanitizeStr($r["phone"] ?? ""),
                    "note"       => sanitizeStr($r["note"] ?? ""),
                ];
            }

            if (writeRecords($recordsPath, array_values($byId))) {
                LocalRedirect($APPLICATION->GetCurPage() . '?saved=1');
            } else {
                $error = "Ошибка записи файла";
            }
        }
    }

    if ($action === "clear_records" && $USER->IsAdmin()) {
        if (!is_dir($archiveDir)) {
            @mkdir($archiveDir, 0775, true);
        }

        if (is_file($recordsPath) && filesize($recordsPath) > 2) {
            $archiveFile = $archiveDir . 'records_' . date('Y-m-d_His') . '.json';
            @copy($recordsPath, $archiveFile);
        }

        if (writeRecords($recordsPath, [])) {
            LocalRedirect($APPLICATION->GetCurPage() . '?cleared=1');
        } else {
            $error = "Ошибка очистки";
        }
    }

    if ($action === "check_coverage" && $USER->IsAdmin()) {
        $villages = json_decode(@file_get_contents($fullUploadPath . "villages.json"), true) ?: [];
        $pharm = readPharmacies($pharmaciesPath);
        $missing = [];
        foreach (array_keys($villages) as $k) {
            if (!isset($pharm[$k])) $missing[] = $k;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'total'   => count($villages),
            'filled'  => count($pharm),
            'missing' => $missing,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
}
?>
<div class="map-page">

<?php if ($USER->IsAuthorized()): ?>

    <?php if (isset($_GET['saved']) && $_GET['saved'] == '1'): ?>
        <div class="map-alert-success">Данные успешно сохранены!</div>
    <?php endif; ?>
    <?php if (isset($_GET['cleared']) && $_GET['cleared'] == '1'): ?>
        <div class="map-alert-success">Карта очищена. Копия сохранена в архив.</div>
    <?php endif; ?>
    <?php if (isset($_GET['pharm_saved']) && $_GET['pharm_saved'] == '1'): ?>
        <div class="map-alert-success">Справочник аптек сохранён!</div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="map-alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <details class="map-details" id="pharmDetails">
        <summary class="map-details__summary">
            Справочник аптек по населённым пунктам
            <span class="map-details__counter" id="pharmCounter"></span>
        </summary>

        <div class="map-form-card">
            <div class="map-form__grid">
                <label class="map-field">
                    <span class="map-field__label">Район <b>*</b></span>
                    <select id="phDistrict"><option value="">Выберите район</option></select>
                </label>
                <label class="map-field">
                    <span class="map-field__label">Населённый пункт <b>*</b></span>
                    <select id="phName" disabled><option value="">Сначала выберите район</option></select>
                </label>
            </div>

            <div class="map-form__grid" id="phStatusBlock" style="display:none;">
                <label class="map-field">
                    <span class="map-field__label">Аптека</span>
                    <span class="map-radio-group">
                        <label><input type="radio" name="phApteka" value="no" checked> Нет</label>
                        <label><input type="radio" name="phApteka" value="yes"> Да</label>
                        <label><input type="radio" name="phApteka" value="unknown"> Не указано</label>
                    </span>
                </label>
                <label class="map-field map-field--full">
                    <span class="map-field__label">Примечание к НП</span>
                    <input type="text" id="phNote" placeholder="необязательно">
                </label>
            </div>

            <div id="phPharmaciesBlock" style="display:none; margin-top:12px;">
                <h4 class="map-heading map-heading--small">Аптеки в населённом пункте</h4>
                <table class="map-pending">
                    <thead>
                        <tr>
                            <th>Название</th>
                            <th>Адрес</th>
                            <th>Телефон</th>
                            <th>Примечание</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="phPharmaciesBody"></tbody>
                </table>
                <div class="map-form__actions" style="margin-top:8px;">
                    <button type="button" class="map-btn map-btn--outline" id="phAddPharmacyBtn">+ Добавить аптеку</button>
                </div>
            </div>

            <div class="map-form__actions" style="margin-top:12px;">
                <button type="button" class="map-btn" id="phSaveBtn" disabled>Сохранить НП в справочник</button>
                <button type="button" class="map-btn map-btn--outline" id="phReloadBtn" disabled>Загрузить текущую запись</button>
                <button type="button" class="map-btn map-btn--outline" id="phDownloadBtn">Скачать справочник (Excel)</button>
            </div>
        </div>
    </details>

    <h2 class="map-heading">Добавить выезд передвижного аптечного пункта</h2>

    <div class="map-form-card">
        <form id="recordForm" class="map-form" autocomplete="off">
            <div class="map-form__grid">
                <label class="map-field">
                    <span class="map-field__label">Район <b>*</b></span>
                    <select name="district" id="fDistrict" required>
                        <option value="">Сначала выберите район</option>
                    </select>
                </label>
                <label class="map-field">
                    <span class="map-field__label">Населённый пункт <b>*</b></span>
                    <select name="name" id="fName" required disabled>
                        <option value="">Сначала выберите район</option>
                    </select>
                </label>
                <label class="map-field">
                    <span class="map-field__label">Номер маршрута</span>
                    <input type="text" name="routeNum" id="fRouteNum" placeholder="например, 3">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Дата выезда</span>
                    <input type="date" name="date" id="fDate">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Время работы</span>
                    <input type="text" name="time" id="fTime" placeholder="9:00–14:00">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Участник эксперимента</span>
                    <input type="text" name="member" id="fMember" placeholder="ООО «Аптека №1»">
                </label>
                <label class="map-field">
                    <span class="map-field__label">ИНН</span>
                    <input type="text" name="inn" id="fInn" placeholder="5212345678">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Реквизиты разрешения</span>
                    <input type="text" name="permit" id="fPermit" placeholder="№ 12-3-2026">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Срок действия разрешения</span>
                    <input type="date" name="permitEnd" id="fPermitEnd">
                </label>
                <label class="map-field">
                    <span class="map-field__label">Телефон</span>
                    <input type="text" name="phone" id="fPhone" placeholder="+7 (831) 000-00-00">
                </label>
                <label class="map-field map-field--full">
                    <span class="map-field__label">Примечание</span>
                    <input type="text" name="note" id="fNote" placeholder="необязательно">
                </label>
            </div>

            <div class="map-form__actions" style="display: flex; justify-content: space-between; align-items: center;">
                <div style="display: flex; gap: 8px;">
                    <button type="button" class="map-btn" id="addRowBtn">Добавить в таблицу</button>
                    <button type="button" class="map-btn map-btn--outline" id="resetFormBtn">Очистить поля</button>
                </div>
            </div>
        </form>

        <h3 class="map-heading map-heading--small" id="pendingTitle" style="display:none;">
            Добавленные строки (<span id="pendingCount">0</span>)
        </h3>

        <div class="map-pending-wrap" id="pendingWrap" style="display:none;">
            <table class="map-pending">
                <thead>
                    <tr>
                        <th>НП</th>
                        <th>Район</th>
                        <th>Маршрут</th>
                        <th>Дата</th>
                        <th>Время</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="pendingBody"></tbody>
            </table>

            <div class="map-form__actions">
                <form method="POST" id="mainSaveForm" style="display: flex; gap: 8px; margin: 0;">
                    <?= bitrix_sessid_post() ?>
                    <input type="hidden" name="action" value="save_all">
                    <input type="hidden" name="rows_data" id="rowsDataInput" value="[]">
                    <button type="submit" class="map-btn" id="saveAllBtn">Сохранить и обновить карту</button>
                </form>
                <button type="button" class="map-btn map-btn--outline" id="downloadXlsxBtn">Скачать Excel</button>
                <button type="button" class="map-btn map-btn--danger" id="clearPendingBtn">Убрать все строки</button>

                <?php if ($USER->IsAdmin()): ?>
                <form method="POST" style="margin: 0 0 0 auto;" onsubmit="return confirm('Очистить карту? Старые данные уйдут в архив.');">
                    <?= bitrix_sessid_post() ?>
                    <input type="hidden" name="action" value="clear_records">
                    <button type="submit" class="map-btn map-btn--danger">Очистить карту</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<h2 class="map-heading">Карта сельских населённых пунктов</h2>

<!-- Легенда -->
<div class="map-legend" id="legendAll" style="display: flex; gap: 15px; margin-bottom: 15px; font-size: 14px; font-weight: 600;">
    <span class="map-legend__item" style="display: flex; align-items: center; gap: 5px;">
        <span style="display:inline-block; width:12px; height:12px; background:#004EA6; border-radius:50%;"></span>
        Маршруты
    </span>
    <span class="map-legend__item" style="display: flex; align-items: center; gap: 5px;">
        <span style="display:inline-block; width:12px; height:12px; background:#10b981; border-radius:50%;"></span>
        Аптеки 
    </span>
    <span class="map-legend__item" style="display: flex; align-items: center; gap: 5px;">
        <span style="display:inline-block; width:12px; height:12px; background:#94a3b8; border-radius:50%;"></span>
        Все населённые пункты
    </span>
</div>

<div class="map-wrapper">
    <div id="map"></div>
    <div class="map-zoom-controls">
        <button type="button" class="map-zoom-btn" id="zoomIn">+</button>
        <button type="button" class="map-zoom-btn" id="zoomOut">−</button>
    </div>
</div>

<div id="weekStatus" class="week-status"></div>
<div id="mapStatus" class="map-status"></div>




<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js"></script>
<script src="map-config.js"></script>
<script src="map-utils.js"></script>
<script src="map-render.js"></script>
<script src="map-main.js"></script>
<script>
// Ждем, пока map-main.js загрузит словари и объявит window.MapUtilsData
document.addEventListener('DOMContentLoaded', async () => {
    let attempts = 0;
    // Ждем до 10 секунд
    while (!window.MapUtilsData && attempts < 100) {
        await new Promise(r => setTimeout(r, 100));
        attempts++;
    }

    if (window.MapUtilsData) {
        initForms(window.MapUtilsData); // Передаем данные в формы
    } else {
        console.error('Ошибка: window.MapUtilsData так и не появился. Проверьте консоль (F12).');
    }
});

function initForms(utils) {
    // Достаем данные из переданного объекта
    const { villagesDict, displayDistrictName, prettyVillage, escapeHtml, pharmaciesMap, DATA_DIR, IGNORED_DISTRICTS } = utils;

    if (!villagesDict) {
        console.error('Ошибка: villagesDict пуст! Проверьте, лежит ли data/villages.json на месте.');
        return;
    }

    // ==========================================
    // 1. ЛОГИКА ДОБАВЛЕНИЯ ВЫЕЗДОВ
    // ==========================================
    const formEl = document.getElementById('recordForm');
    if (formEl) {
        const fDistrict = document.getElementById('fDistrict');
        const fName = document.getElementById('fName');
        const pendingBody = document.getElementById('pendingBody');
        const pendingWrap = document.getElementById('pendingWrap');
        const pendingTitle = document.getElementById('pendingTitle');
        const pendingCount = document.getElementById('pendingCount');
        let pendingRows = [];

        const fillDistricts = () => {
            const displaySet = new Set();
            Object.keys(villagesDict).forEach(key => {
                const [dist] = key.split('|');
                if (!dist || IGNORED_DISTRICTS.has(dist.toLowerCase())) return;
                displaySet.add(displayDistrictName(dist));
            });
            const arr = [...displaySet].sort((a, b) => a.localeCompare(b));
            fDistrict.innerHTML = '<option value="">Выберите район</option>';
            arr.forEach(name => {
                const opt = document.createElement('option');
                opt.value = name;
                opt.textContent = name;
                fDistrict.appendChild(opt);
            });
        };

        const fillVillages = (displayName) => {
            fName.innerHTML = '';
            if (!displayName) {
                fName.disabled = true;
                fName.innerHTML = '<option value="">Сначала выберите район</option>';
                return;
            }
            fName.disabled = false;
            fName.innerHTML = '<option value="">Выберите населённый пункт</option>';
            const items = [];
            Object.keys(villagesDict || {}).forEach(key => {
                const [rawDist, n] = key.split('|');
                if (!rawDist || !n || IGNORED_DISTRICTS.has(rawDist.toLowerCase())) return;
                if (displayDistrictName(rawDist) !== displayName) return;
                if (items.some(it => it.name === n)) return;
                items.push({ key, name: n });
            });
            items.sort((a, b) => a.name.localeCompare(b.name)).forEach(it => {
                const opt = document.createElement('option');
                opt.value = it.key;
                opt.textContent = prettyVillage(it.name);
                fName.appendChild(opt);
            });
        };

        const renderPending = () => {
            pendingBody.innerHTML = '';
            pendingRows.forEach((r, idx) => {
                const tr = document.createElement('tr');
                tr.innerHTML = `<td>${escapeHtml(prettyVillage(r.name))}</td>
                                <td>${escapeHtml(displayDistrictName(r.district))}</td>
                                <td>${escapeHtml(r.routeNum || '—')}</td>
                                <td>${escapeHtml(r.date || '—')}</td>
                                <td>${escapeHtml(r.time || '—')}</td>
                                <td>
                                    <button type="button" class="map-pending__edit" data-idx="${idx}" title="Редактировать">✎</button>
                                    <button type="button" class="map-pending__del" data-idx="${idx}" title="Удалить">×</button>
                                </td>`;
                pendingBody.appendChild(tr);
            });
            const n = pendingRows.length;
            pendingCount.textContent = n;
            pendingWrap.style.display = n ? '' : 'none';
            pendingTitle.style.display = n ? '' : 'none';
            document.getElementById('rowsDataInput').value = JSON.stringify(pendingRows);

            pendingBody.querySelectorAll('.map-pending__edit').forEach(btn => {
                btn.addEventListener('click', () => {
                    const i = parseInt(btn.dataset.idx, 10);
                    const r = pendingRows[i];
                    fDistrict.value = displayDistrictName(r.district);
                    fillVillages(displayDistrictName(r.district));
                    fName.value = `${r.district}|${r.name}`;
                    document.getElementById('fRouteNum').value = r.routeNum;
                    document.getElementById('fDate').value = r.date;
                    document.getElementById('fTime').value = r.time;
                    document.getElementById('fMember').value = r.member;
                    document.getElementById('fInn').value = r.inn;
                    document.getElementById('fPermit').value = r.permit;
                    document.getElementById('fPermitEnd').value = r.permitEnd;
                    document.getElementById('fPhone').value = r.phone;
                    document.getElementById('fNote').value = r.note;
                    pendingRows.splice(i, 1);
                    renderPending();
                    fName.focus();
                });
            });
            pendingBody.querySelectorAll('.map-pending__del').forEach(btn => {
                btn.addEventListener('click', () => {
                    const i = parseInt(btn.dataset.idx, 10);
                    pendingRows.splice(i, 1);
                    renderPending();
                });
            });
        };

        const readForm = () => {
            const nameKey = fName.value;
            if (!nameKey) { alert('Выберите район и населённый пункт.'); return null; }
            const [rawDistrict, name] = nameKey.split('|');
            const getVal = (id) => document.getElementById(id)?.value?.trim() || '';
            return {
                district: rawDistrict, name,
                routeNum: getVal('fRouteNum'), date: getVal('fDate'), time: getVal('fTime'),
                member: getVal('fMember'), inn: getVal('fInn'),
                permit: getVal('fPermit'), permitEnd: getVal('fPermitEnd'),
                phone: getVal('fPhone'), note: getVal('fNote')
            };
        };

        document.getElementById('addRowBtn').addEventListener('click', () => {
            const row = readForm();
            if (!row) return;
            pendingRows.push(row);
            renderPending();
            fName.value = '';
            ['fRouteNum','fDate','fTime','fMember','fInn','fPermit','fPermitEnd','fPhone','fNote'].forEach(id => {
                const el = document.getElementById(id);
                if (el) el.value = '';
            });
            fName.focus();
        });

        document.getElementById('resetFormBtn').addEventListener('click', () => {
            formEl.reset();
            fName.disabled = true;
            fName.innerHTML = '<option value="">Сначала выберите район</option>';
        });
        
        document.getElementById('clearPendingBtn').addEventListener('click', () => {
            if (!pendingRows.length) return;
            if (!confirm('Убрать все добавленные строки?')) return;
            pendingRows = [];
            renderPending();
        });

        document.getElementById('downloadXlsxBtn').addEventListener('click', () => {
            if (!pendingRows.length) { alert('Нет строк для выгрузки.'); return; }
            const headers = ['Наименование сельского населённого пункта','Наименование муниципального района (городского округа)','Номер маршрута следования','Дата выезда','Время работы передвижного аптечного пункта','Наименование аптечной организации — участника Эксперимента','ИНН аптечной организации — участника Эксперимента','Реквизиты разрешения Федеральной службы по надзору в сфере здравоохранения','Срок действия разрешения','Контактный телефон ответственного лица','Примечание'];
            const data = pendingRows.map(r => {
                const dt = parseDate(r.date);
                const dateStr = dt ? formatDate(dt) : r.date;
                const pe = parseDate(r.permitEnd);
                const permitEndStr = pe ? formatDate(pe) : r.permitEnd;
                return [prettyVillage(r.name), displayDistrictName(r.district), r.routeNum, dateStr, r.time, r.member, r.inn, r.permit, permitEndStr, r.phone, r.note];
            });
            const ws = XLSX.utils.aoa_to_sheet([headers, ...data]);
            ws['!cols'] = headers.map(h => ({ wch: Math.max(h.length + 2, 18) }));
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'Выезды');
            XLSX.writeFile(wb, 'выезды_' + new Date().toISOString().slice(0,10) + '.xlsx');
        });

        fillDistricts();
        fDistrict.addEventListener('change', () => fillVillages(fDistrict.value));

        // ==========================================
        // 2. ЛОГИКА СПРАВОЧНИКА АПТЕК
        // ==========================================
        let phPharmacies = [];
        const phDistrict = document.getElementById('phDistrict');
        const phName = document.getElementById('phName');
        const phStatusBlock = document.getElementById('phStatusBlock');
        const phPharmBlock = document.getElementById('phPharmaciesBlock');
        const phPharmBody = document.getElementById('phPharmaciesBody');
        const phNote = document.getElementById('phNote');
        const phSaveBtn = document.getElementById('phSaveBtn');
        const phReloadBtn = document.getElementById('phReloadBtn');
        const phCounter = document.getElementById('pharmCounter');

        if (phDistrict) {
            const phGetRadio = (name) => {
                const el = document.querySelector(`input[name="${name}"]:checked`);
                return el ? el.value : 'unknown';
            };
            const phSetRadio = (name, v) => {
                const val = v === 'да' ? 'yes' : (v === 'нет' ? 'no' : 'unknown');
                const el = document.querySelector(`input[name="${name}"][value="${val}"]`);
                if (el) el.checked = true;
            };
            const phYesNo = (v) => v === 'yes' ? 'да' : (v === 'no' ? 'нет' : '');

            const updatePharmCounter = () => {
                const total = Object.keys(villagesDict).filter(k => {
                    const [d] = k.split('|');
                    return d && !IGNORED_DISTRICTS.has(d.toLowerCase());
                }).length;
                const filled = Object.keys(pharmaciesMap).filter(k => {
                    const [d] = k.split('|');
                    return d && !IGNORED_DISTRICTS.has(d.toLowerCase());
                }).length;
                phCounter.textContent = `заполнено ${filled} из ${total}`;
            };

            const phRenderPharmacies = () => {
                phPharmBody.innerHTML = '';
                phPharmacies.forEach((p, i) => {
                    const tr = document.createElement('tr');
                    tr.innerHTML = `
                        <td><input type="text" data-idx="${i}" data-f="name"    value="${escapeHtml(p.name||'')}"></td>
                        <td><input type="text" data-idx="${i}" data-f="address" value="${escapeHtml(p.address||'')}"></td>
                        <td><input type="text" data-idx="${i}" data-f="phone"   value="${escapeHtml(p.phone||'')}"></td>
                        <td><input type="text" data-idx="${i}" data-f="note"    value="${escapeHtml(p.note||'')}"></td>
                        <td><button type="button" class="map-pending__del" data-del="${i}" title="Удалить">×</button></td>
                    `;
                    phPharmBody.appendChild(tr);
                });
                phPharmBody.querySelectorAll('input[data-f]').forEach(inp => {
                    inp.addEventListener('input', () => {
                        const i = parseInt(inp.dataset.idx, 10);
                        const f = inp.dataset.f;
                        if (phPharmacies[i]) phPharmacies[i][f] = inp.value;
                    });
                });
                phPharmBody.querySelectorAll('button[data-del]').forEach(btn => {
                    btn.addEventListener('click', () => {
                        phPharmacies.splice(parseInt(btn.dataset.del, 10), 1);
                        phRenderPharmacies();
                    });
                });
            };

            const phUpdateVisibility = () => {
                const hasKey = !!phName.value;
                phStatusBlock.style.display = hasKey ? '' : 'none';
                phSaveBtn.disabled = !hasKey;
                phReloadBtn.disabled = !hasKey;
                const isYes = phGetRadio('phApteka') === 'yes';
                phPharmBlock.style.display = (hasKey && isYes) ? '' : 'none';
            };

            const phFillDistricts = () => {
                const set = new Set();
                Object.keys(villagesDict).forEach(k => {
                    const [d] = k.split('|');
                    if (!d || IGNORED_DISTRICTS.has(d.toLowerCase())) return;
                    set.add(displayDistrictName(d));
                });
                const arr = [...set].sort((a,b)=>a.localeCompare(b));
                phDistrict.innerHTML = '<option value="">Выберите район</option>';
                arr.forEach(n => {
                    const o = document.createElement('option');
                    o.value = n;
                    o.textContent = n;
                    phDistrict.appendChild(o);
                });
            };

            const phFillVillages = (displayName) => {
                phName.innerHTML = '';
                if (!displayName) {
                    phName.disabled = true;
                    phName.innerHTML = '<option value="">Сначала выберите район</option>';
                    phUpdateVisibility();
                    return;
                }
                phName.disabled = false;
                phName.innerHTML = '<option value="">Выберите населённый пункт</option>';
                const items = [];
                Object.keys(villagesDict || {}).forEach(k => {
                    const [rd, n] = k.split('|');
                    if (!rd || !n || IGNORED_DISTRICTS.has(rd.toLowerCase())) return;
                    if (displayDistrictName(rd) !== displayName) return;
                    if (items.some(it => it.name === n)) return;
                    items.push({ key: k, name: n });
                });
                items.sort((a,b)=>a.name.localeCompare(b.name)).forEach(it => {
                    const o = document.createElement('option');
                    o.value = it.key;
                    o.textContent = prettyVillage(it.name);
                    phName.appendChild(o);
                });
                phUpdateVisibility();
            };

            const phLoadExisting = () => {
                const key = phName.value;
                const rec = key ? pharmaciesMap[key] : null;
                if (!rec) {
                    phSetRadio('phApteka','');
                    phSetRadio('phIp','');
                    phSetRadio('phMo','');
                    phNote.value = '';
                    phPharmacies = [];
                } else {
                    phSetRadio('phApteka', rec.apteka);
                    phSetRadio('phIp', rec.ip);
                    phSetRadio('phMo', rec.mo);
                    phNote.value = rec.note || '';
                    phPharmacies = Array.isArray(rec.pharmacies)
                        ? rec.pharmacies.map(p => ({ name: p.name||'', address: p.address||'', phone: p.phone||'', note: p.note||'' }))
                        : [];
                }
                phRenderPharmacies();
                phUpdateVisibility();
            };

            phDistrict.addEventListener('change', () => {
                phFillVillages(phDistrict.value);
                phLoadExisting();
            });
            phName.addEventListener('change', phLoadExisting);
            document.querySelectorAll('input[name="phApteka"]').forEach(r => r.addEventListener('change', phUpdateVisibility));

            document.getElementById('phAddPharmacyBtn').addEventListener('click', () => {
                phPharmacies.push({ name:'', address:'', phone:'', note:'' });
                phRenderPharmacies();
            });
            phReloadBtn.addEventListener('click', phLoadExisting);

            phSaveBtn.addEventListener('click', () => {
                const key = phName.value;
                if (!key) { alert('Выберите район и населённый пункт.'); return; }
                const apteka = phYesNo(phGetRadio('phApteka'));
                
                pharmaciesMap[key] = {
                    apteka,
                    ip: '', 
                    mo: '',
                    note: phNote.value.trim(),
                    pharmacies: apteka === 'да'
                        ? phPharmacies.filter(p => (p.name||'').trim() !== '' || (p.address||'').trim() !== '')
                        : []
                };

                const existingSess = document.querySelector('input[name="sessid"]');
                if (!existingSess) { alert('Сессия не найдена, обновите страницу.'); return; }
                
                const form = document.createElement('form');
                form.method = 'POST';
                form.style.display = 'none';
                
                const s = document.createElement('input');
                s.type='hidden'; s.name='sessid'; s.value=existingSess.value; form.appendChild(s);
                
                const a = document.createElement('input');
                a.type='hidden'; a.name='action'; a.value='save_pharmacies'; form.appendChild(a);
                
                const d = document.createElement('input');
                d.type='hidden'; d.name='pharmacies_data'; d.value=JSON.stringify(pharmaciesMap); form.appendChild(d);
                
                document.body.appendChild(form);
                form.submit();
            });

            document.getElementById('phDownloadBtn').addEventListener('click', () => {
                const headers = ['Район','Населённый пункт','Аптека (да/нет)','Название аптеки','Адрес','Телефон','ИП','МО','Примечание к НП'];
                const rows = [];
                Object.keys(pharmaciesMap).sort().forEach(key => {
                    const rec = pharmaciesMap[key];
                    const [rd, n] = key.split('|');
                    const district = displayDistrictName(rd);
                    const name = prettyVillage(n);
                    if (rec.apteka === 'да' && Array.isArray(rec.pharmacies) && rec.pharmacies.length) {
                        rec.pharmacies.forEach(p => {
                            rows.push([district, name, 'да', p.name||'', p.address||'', p.phone||'', rec.ip||'', rec.mo||'', rec.note||'']);
                        });
                    } else {
                        rows.push([district, name, rec.apteka||'', '', '', '', rec.ip||'', rec.mo||'', rec.note||'']);
                    }
                });
                if (!rows.length) { alert('Справочник пуст.'); return; }
                const ws = XLSX.utils.aoa_to_sheet([headers, ...rows]);
                ws['!cols'] = headers.map(h => ({ wch: Math.max(h.length + 2, 18) }));
                const wb = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(wb, ws, 'Справочник аптек');
                XLSX.writeFile(wb, 'справочник_аптек_' + new Date().toISOString().slice(0,10) + '.xlsx');
            });

            phFillDistricts();
            phRenderPharmacies();
            updatePharmCounter();
        }
    }

    // Вспомогательные функции для Excel
    function parseDate(val) {
        if (!val) return null;
        const s = String(val).trim();
        let m = s.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/);
        if (m) return new Date(parseInt(m[3]), parseInt(m[2]) - 1, parseInt(m[1]));
        m = s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
        if (m) return new Date(parseInt(m[3]), parseInt(m[2]) - 1, parseInt(m[1]));
        m = s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (m) return new Date(parseInt(m[1]), parseInt(m[2]) - 1, parseInt(m[3]));
        const d = new Date(s); return isNaN(d) ? null : d;
    }
    
    function formatDate(d) {
        if (!d) return '';
        return `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`;
    }
}
</script>

<br>
<?require($_SERVER["DOCUMENT_ROOT"]."/bitrix/footer.php");?>