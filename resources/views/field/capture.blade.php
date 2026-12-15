<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#111827">
    <link rel="manifest" href="/manifest.webmanifest">
    <title>ManPro Lapangan — Tangkap Laporan</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 1rem; max-width: 52rem; line-height: 1.5; color: #111827; padding-bottom: 2rem; }
        label { display: block; margin-top: .75rem; font-weight: 600; }
        input, select, textarea, button { min-height: 48px; box-sizing: border-box; font-size: 1rem; }
        input, select, textarea { width: 100%; margin-top: .25rem; padding: .5rem; }
        fieldset { margin-top: 1rem; }
        button { margin-top: 1rem; padding: .5rem 1rem; cursor: pointer; }
        :focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
        .pwa-header { background: #111827; color: #f9fafb; margin: -1rem -1rem 1rem; padding: 1rem; }
        .pwa-header h1 { margin: 0; font-size: 1.25rem; line-height: 1.3; }
        .pwa-header p { margin: .25rem 0 0; color: #d1d5db; }
        .pwa-required-note { margin: .5rem 0 0; font-size: .875rem; color: #6b7280; }
        .pwa-connection { margin: 0 0 1rem; padding: .625rem .75rem; border: 1px solid #86efac; border-radius: .5rem; background: #f0fdf4; color: #14532d; font-weight: 600; }
        .pwa-connection.is-offline { border-color: #fca5a5; background: #fef2f2; color: #991b1b; }
        .pwa-actions { position: sticky; bottom: 0; margin-top: 1rem; padding: .75rem 0 env(safe-area-inset-bottom); border-top: 1px solid #d1d5db; background: #ffffff; }
        .pwa-actions button { margin-top: .5rem; }
        .pwa-actions-help { margin: .5rem 0 0; font-size: .875rem; color: #6b7280; }
        .pwa-status { margin-top: 1rem; padding: .75rem; border: 1px solid #eab308; border-radius: .5rem; background: #fef9c3; color: #713f12; font-weight: 600; }
        .pwa-status:empty { display: none; }
        .pwa-queue-summary { margin-top: 1rem; font-weight: 600; color: #374151; }
        .pwa-file-name { display: block; margin-top: .25rem; font-size: .875rem; font-weight: 400; color: #374151; overflow-wrap: anywhere; }
        .pwa-clear-form { background: #ffffff; }
        .row { border: 1px solid #9ca3af; border-radius: .5rem; background: #f9fafb; padding: .75rem; margin-top: .75rem; }
        .conflict { display: inline-block; padding: .125rem .375rem; border: 1px solid #f87171; border-radius: .375rem; background: #fef2f2; color: #991b1b; font-weight: 600; }
    </style>
</head>
<body>
    <header class="pwa-header">
        <h1>ManPro Lapangan</h1>
        <p>Dicatat oleh: {{ $actorName }}</p>
    </header>
    <p id="pwaConnection" class="pwa-connection" role="status">Online — laporan bisa dikirim ke kantor</p>

    <form id="captureForm">
        <p class="pwa-required-note">* Wajib diisi</p>
        <label for="projectSelect">Proyek *</label>
        <select id="projectSelect" required>
            <option value="">— Pilih proyek —</option>
            @foreach ($projectsData as $project)
                <option value="{{ $project['id'] }}">{{ $project['code'] }} — {{ $project['name'] }}</option>
            @endforeach
        </select>

        <label for="reportDate">Tanggal laporan *</label>
        <input type="date" id="reportDate" required>

        <label for="weather">Cuaca</label>
        <input type="text" id="weather" placeholder="Cerah, berawan, hujan, dsb.">

        <label for="workSummary">Ringkasan pekerjaan</label>
        <textarea id="workSummary" rows="3" placeholder="Contoh: galian pondasi selesai 80%, pengecoran mulai besok"></textarea>

        <label for="obstacles">Kendala</label>
        <textarea id="obstacles" rows="2" placeholder="Kendala hari ini, atau tulis tidak ada"></textarea>

        <label for="instructions">Instruksi</label>
        <textarea id="instructions" rows="2" placeholder="Arahan lanjutan untuk tim"></textarea>

        <fieldset>
            <legend>Progres pekerjaan</legend>
            <div id="progressRows"></div>
            <button type="button" id="addProgress">Tambah baris progres pekerjaan</button>
        </fieldset>

        <fieldset>
            <legend>Tenaga kerja</legend>
            <div id="manpowerRows"></div>
            <button type="button" id="addManpower">Tambah baris tenaga kerja</button>
        </fieldset>

        <fieldset>
            <legend>Peralatan</legend>
            <div id="equipmentRows"></div>
            <button type="button" id="addEquipment">Tambah baris peralatan</button>
        </fieldset>

        <div class="pwa-actions">
            <button type="button" id="saveOffline">Simpan di HP (offline)</button>
            <button type="button" id="syncNow">Kirim ke kantor</button>
            <button type="button" id="pwaClearForm" class="pwa-clear-form">Laporan baru (kosongkan form)</button>
            <p class="pwa-actions-help">Simpan dulu di HP; kirim ke kantor saat ada sinyal.</p>
        </div>
    </form>

    <p id="syncStatus" class="pwa-status" role="status"></p>

    <h2>Antrean offline</h2>
    <p id="pwaQueueSummary" class="pwa-queue-summary" role="status">Belum ada laporan tersimpan di HP.</p>
    <ul id="queueList"></ul>

    <script type="application/json" id="field-data">@json($projectsData)</script>
    <script>
        // Di-cap dari sesi server saat halaman dimuat (ruling K6
        // owner-guard): setiap item antrean membawa owner_user_id
        // dan owner_company_id ini. Item milik pemilik lain di
        // device yang sama ditahan tersembunyi di IndexedDB —
        // tidak dirender dan tidak disinkronkan sebagai user
        // sekarang; pemiliknya melihatnya lagi saat login kembali.
        const OWNER = {
            owner_user_id: {{ (int) $actorId }},
            owner_company_id: {{ $actorCompanyId === null ? 'null' : (int) $actorCompanyId }},
            measured_by_name: @json($actorName),
        };
        const PROJECTS = JSON.parse(document.getElementById('field-data').textContent);
        const DB_NAME = 'manpro-field';
        const DB_VERSION = 1;
        const STORE = 'queue';
        const EVIDENCE_TYPES = ['backup_quantity', 'photo_before', 'photo_during', 'photo_after'];

        let dbPromise = null;

        function openDb() {
            if (!dbPromise) {
                dbPromise = new Promise((resolve, reject) => {
                    const request = indexedDB.open(DB_NAME, DB_VERSION);
                    request.onupgradeneeded = () => {
                        request.result.createObjectStore(STORE, { keyPath: 'client_uuid' });
                    };
                    request.onsuccess = () => resolve(request.result);
                    request.onerror = () => reject(request.error);
                });
            }
            return dbPromise;
        }

        function newUuid() {
            if (window.crypto && crypto.randomUUID) {
                return crypto.randomUUID();
            }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
                const r = Math.random() * 16 | 0;
                return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        }

        function storeAction(mode, action) {
            return openDb().then((db) => new Promise((resolve, reject) => {
                const tx = db.transaction(STORE, mode);
                const store = tx.objectStore(STORE);
                const request = action(store);
                tx.oncomplete = () => resolve(request ? request.result : undefined);
                tx.onerror = () => reject(tx.error);
                tx.onabort = () => reject(tx.error);
            }));
        }

        function putItem(item) {
            return storeAction('readwrite', (store) => store.put(item));
        }

        function deleteItem(clientUuid) {
            return storeAction('readwrite', (store) => store.delete(clientUuid));
        }

        function allItems() {
            return storeAction('readonly', (store) => store.getAll());
        }

        function isOwnItem(item) {
            return item.owner_user_id === OWNER.owner_user_id
                && item.owner_company_id === OWNER.owner_company_id;
        }

        // Item asing (pemilik lain di device sama) ditahan
        // tersembunyi: tetap tersimpan di IndexedDB untuk
        // pemiliknya — tidak dirender, tidak disinkronkan oleh
        // sesi sekarang, dan tidak dihapus. Bukti foto yang
        // belum tersinkron tidak boleh hilang hanya karena
        // device dipakai orang lain.

        function currentProject() {
            const id = Number(document.getElementById('projectSelect').value || 0);
            return PROJECTS.find((project) => project.id === id) || null;
        }

        function fillOptions(select, options, emptyLabel) {
            // Pertahankan seleksi baris lama bila masih ada di
            // opsi (refresh dipanggil setiap tambah baris baru);
            // seleksi dari proyek lain yang tak lagi ada di opsi
            // memang harus reset.
            const previousValue = select.value;
            select.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = emptyLabel;
            select.appendChild(empty);
            options.forEach((option) => {
                const el = document.createElement('option');
                el.value = option.id;
                el.textContent = option.code + ' — ' + option.name;
                select.appendChild(el);
            });
            if (previousValue !== '' && options.some((option) => String(option.id) === previousValue)) {
                select.value = previousValue;
            }
        }

        function refreshRowSelects() {
            const project = currentProject();
            document.querySelectorAll('[data-role="rab_item_id"]').forEach((select) => {
                fillOptions(select, project ? project.rab_items : [], '— Pilih item RAB —');
            });
            document.querySelectorAll('[data-role="manpower_person"]').forEach((select) => {
                const row = select.closest('.row');
                const kind = row.querySelector('[data-role="manpower_kind"]').value;
                const options = !project ? [] : (kind === 'subcontractor' ? project.subcontractors : project.workers);
                fillOptions(select, options, '— Pilih pekerja / subkontraktor —');
            });
            document.querySelectorAll('[data-role="equipment_id"]').forEach((select) => {
                fillOptions(select, project ? project.equipment : [], '— Pilih peralatan —');
            });
        }

        function addProgressRow() {
            const reportDate = document.getElementById('reportDate').value;
            const row = document.createElement('div');
            row.className = 'row';
            row.innerHTML = `
                <label>Item RAB <select data-role="rab_item_id" required></select></label>
                <label>Tanggal progres <input type="date" data-role="progress_date" value="${reportDate}"></label>
                <label>Volume periode <input type="text" inputmode="decimal" data-role="period_volume" required></label>
                <label>Pengukur <input type="text" data-role="measured_by_label" value="${OWNER.measured_by_name}" readonly></label>
                <label>Foto sebelum <input type="file" data-file-type="photo_before" accept="image/*" capture="environment"><span class="pwa-file-name"></span></label>
                <label>Foto saat pelaksanaan <input type="file" data-file-type="photo_during" accept="image/*" capture="environment"><span class="pwa-file-name"></span></label>
                <label>Foto sesudah <input type="file" data-file-type="photo_after" accept="image/*" capture="environment"><span class="pwa-file-name"></span></label>
                <label>Bukti volume (foto/PDF) <input type="file" data-file-type="backup_quantity" accept="image/*,.pdf"><span class="pwa-file-name"></span></label>`;
            const removeProgress = document.createElement('button');
            removeProgress.type = 'button';
            removeProgress.textContent = 'Hapus baris';
            removeProgress.addEventListener('click', () => row.remove());
            row.appendChild(removeProgress);
            document.getElementById('progressRows').appendChild(row);
            refreshRowSelects();
        }

        function addManpowerRow() {
            const row = document.createElement('div');
            row.className = 'row';
            row.innerHTML = `
                <label>Jenis <select data-role="manpower_kind">
                    <option value="worker">Pekerja</option>
                    <option value="subcontractor">Subkontraktor</option>
                </select></label>
                <label>Nama pekerja / subkontraktor <select data-role="manpower_person"></select></label>
                <label>Jumlah orang <input type="number" min="1" value="1" data-role="headcount"></label>
                <label>Keahlian <input type="text" data-role="trade"></label>`;
            row.querySelector('[data-role="manpower_kind"]').addEventListener('change', refreshRowSelects);
            const removeManpower = document.createElement('button');
            removeManpower.type = 'button';
            removeManpower.textContent = 'Hapus baris';
            removeManpower.addEventListener('click', () => row.remove());
            row.appendChild(removeManpower);
            document.getElementById('manpowerRows').appendChild(row);
            refreshRowSelects();
        }

        function addEquipmentRow() {
            const row = document.createElement('div');
            row.className = 'row';
            row.innerHTML = `
                <label>Peralatan <select data-role="equipment_id"></select></label>
                <label>Jam operasi <input type="text" inputmode="decimal" data-role="operating_hours"></label>
                <label>Catatan <input type="text" data-role="notes"></label>`;
            const removeEquipment = document.createElement('button');
            removeEquipment.type = 'button';
            removeEquipment.textContent = 'Hapus baris';
            removeEquipment.addEventListener('click', () => row.remove());
            row.appendChild(removeEquipment);
            document.getElementById('equipmentRows').appendChild(row);
            refreshRowSelects();
        }

        function collectEntries(row) {
            const files = [];
            EVIDENCE_TYPES.forEach((type) => {
                const input = row.querySelector(`[data-file-type="${type}"]`);
                if (input && input.files && input.files.length > 0) {
                    const file = input.files[0];
                    // Blob/File disimpan apa adanya di IndexedDB,
                    // bukan base64 di memory.
                    files.push({ type: type, blob: file, name: file.name });
                }
            });
            return {
                client_uuid: newUuid(),
                rab_item_id: Number(row.querySelector('[data-role="rab_item_id"]').value || 0),
                progress_date: row.querySelector('[data-role="progress_date"]').value,
                period_volume: row.querySelector('[data-role="period_volume"]').value,
                measured_by: OWNER.owner_user_id,
                files: files,
            };
        }

        function rowHasFile(row) {
            return [...row.querySelectorAll('[data-file-type]')]
                .some((input) => input.files && input.files.length > 0);
        }

        // Baris yang benar-benar kosong (tak disentuh pengguna)
        // boleh dilewati; progress_date dikecualikan karena
        // terisi otomatis dari tanggal laporan.
        function isEmptyProgressRow(row) {
            return row.querySelector('[data-role="rab_item_id"]').value === ''
                && row.querySelector('[data-role="period_volume"]').value.trim() === ''
                && !rowHasFile(row);
        }

        // Baris parsial — punya berkas atau sebagian field,
        // termasuk foto pada baris tanpa item/volume — tidak
        // pernah dibuang senyap: collectItem mengembalikan
        // null dengan pesan status terlihat dan item tidak
        // disimpan, sampai pengguna melengkapi/mengosongkannya.
        function collectItem() {
            const progressRows = [...document.querySelectorAll('#progressRows .row')];
            for (const row of progressRows) {
                if (isEmptyProgressRow(row)) continue;
                if (row.querySelector('[data-role="rab_item_id"]').value === ''
                    || row.querySelector('[data-role="progress_date"]').value === ''
                    || row.querySelector('[data-role="period_volume"]').value.trim() === '') {
                    setStatus('Baris progres belum lengkap: item RAB, tanggal progres, dan volume periode wajib terisi bila baris punya berkas/isi. Item tidak disimpan — lengkapi atau kosongkan baris itu.');
                    return null;
                }
            }
            const entries = progressRows
                .filter((row) => !isEmptyProgressRow(row))
                .map(collectEntries);

            const manpowerRows = [...document.querySelectorAll('#manpowerRows .row')];
            const manpower = [];
            for (const row of manpowerRows) {
                const kind = row.querySelector('[data-role="manpower_kind"]').value;
                const personId = Number(row.querySelector('[data-role="manpower_person"]').value || 0);
                const headcountRaw = row.querySelector('[data-role="headcount"]').value;
                const trade = row.querySelector('[data-role="trade"]').value.trim();
                if (personId === 0 && trade === '' && headcountRaw === '1') continue;
                const headcount = Number(headcountRaw);
                if (personId === 0 || !Number.isInteger(headcount) || headcount < 1) {
                    setStatus('Baris tenaga kerja belum lengkap: nama pekerja/subkontraktor dan jumlah orang (minimal 1) wajib terisi bila baris punya isi. Item tidak disimpan — lengkapi atau kosongkan baris itu.');
                    return null;
                }
                manpower.push({
                    kind: kind,
                    worker_id: kind === 'worker' ? personId : null,
                    subcontractor_id: kind === 'subcontractor' ? personId : null,
                    headcount: headcount,
                    trade: trade || null,
                    notes: null,
                });
            }

            const equipmentRows = [...document.querySelectorAll('#equipmentRows .row')];
            const equipment = [];
            for (const row of equipmentRows) {
                const equipmentId = Number(row.querySelector('[data-role="equipment_id"]').value || 0);
                const hours = row.querySelector('[data-role="operating_hours"]').value.trim();
                const notes = row.querySelector('[data-role="notes"]').value.trim();
                if (equipmentId === 0 && hours === '' && notes === '') continue;
                if (equipmentId === 0 || hours === '') {
                    setStatus('Baris peralatan belum lengkap: peralatan dan jam operasi wajib terisi bila baris punya isi. Item tidak disimpan — lengkapi atau kosongkan baris itu.');
                    return null;
                }
                equipment.push({
                    equipment_id: equipmentId,
                    operating_hours: hours,
                    notes: notes || null,
                });
            }

            return {
                client_uuid: newUuid(),
                owner_user_id: OWNER.owner_user_id,
                owner_company_id: OWNER.owner_company_id,
                fields: {
                    project_id: Number(document.getElementById('projectSelect').value || 0),
                    report_date: document.getElementById('reportDate').value,
                    weather: document.getElementById('weather').value.trim() || null,
                    work_summary: document.getElementById('workSummary').value.trim() || null,
                    obstacles: document.getElementById('obstacles').value.trim() || null,
                    instructions: document.getElementById('instructions').value.trim() || null,
                },
                entries: entries,
                manpower: manpower,
                equipment: equipment,
                status: 'pending',
                reason: null,
                created_at: new Date().toISOString(),
            };
        }

        // Peta penjelasan reason code server untuk manusia;
        // kode asli tetap ditampilkan di belakang penjelasan
        // dan item.reason di IndexedDB tidak diubah.
        const REASON_LABELS = {
            PROGRESS_VOLUME_EXCEEDED: 'Volume progres melebihi yang tersedia pada opname/periode terkait',
            AUTHORIZATION_FAILED: 'Tidak berhak mengirim laporan ini — hubungi kantor',
        };

        function renderQueue(items) {
            const list = document.getElementById('queueList');
            list.innerHTML = '';
            if (items.length === 0) {
                const empty = document.createElement('li');
                empty.className = 'pwa-queue-empty';
                empty.textContent = 'Belum ada laporan tersimpan di HP.';
                list.appendChild(empty);
                return;
            }
            items.forEach((item) => {
                const li = document.createElement('li');
                const project = PROJECTS.find((candidate) => Number(candidate.id) === Number(item.fields?.project_id));
                const projectLabel = project ? `${project.code} — ${project.name}` : 'Proyek';
                const entries = Array.isArray(item.entries) ? item.entries : [];
                const fileCount = entries.reduce(
                    (total, entry) => total + (Array.isArray(entry?.files) ? entry.files.length : 0), 0);
                const statusLabel = item.status === 'conflict' ? 'Perlu diperiksa kantor' : 'Menunggu dikirim';
                const reason = item.status === 'conflict' && item.reason
                    ? ` — ${REASON_LABELS[item.reason] ?? 'Gagal diproses server'} (${item.reason})` : '';
                const span = document.createElement('span');
                if (item.status === 'conflict') span.className = 'conflict';
                span.textContent = `${projectLabel} · ${item.fields?.report_date ?? ''} · `
                    + `${entries.length} progres · ${fileCount} file · ${statusLabel}${reason}`;
                li.appendChild(span);
                const del = document.createElement('button');
                del.type = 'button';
                del.textContent = 'Hapus antrean';
                del.addEventListener('click', () => {
                    if (!window.confirm('Hapus laporan ini dari antrean HP? Foto yang belum terkirim ikut terhapus permanen.')) {
                        return;
                    }
                    deleteItem(item.client_uuid).then(renderQueueFromDb);
                });
                li.appendChild(document.createTextNode(' '));
                li.appendChild(del);
                list.appendChild(li);
            });
        }

        function renderQueueFromDb() {
            return allItems().then((items) => {
                renderQueue(items.filter(isOwnItem).sort(
                    (a, b) => String(a.created_at).localeCompare(String(b.created_at))));
                return items;
            });
        }

        function setStatus(message) {
            document.getElementById('syncStatus').textContent = message;
        }

        // FormData persis kontrak endpoint Task 6:
        // items.{i}.progress_entries.{j}.files.{type}, client_uuid
        // item/entry dari antrean (tidak pernah dibuat ulang per
        // percobaan kirim — replay server menyelesaikan duplikat).
        function buildFormData(items) {
            const form = new FormData();
            items.forEach((item, i) => {
                const base = `items[${i}]`;
                form.append(`${base}[client_uuid]`, item.client_uuid);
                form.append(`${base}[project_id]`, item.fields.project_id);
                form.append(`${base}[report_date]`, item.fields.report_date);
                ['weather', 'work_summary', 'obstacles', 'instructions'].forEach((key) => {
                    if (item.fields[key]) form.append(`${base}[${key}]`, item.fields[key]);
                });
                item.entries.forEach((entry, j) => {
                    const entryBase = `${base}[progress_entries][${j}]`;
                    form.append(`${entryBase}[client_uuid]`, entry.client_uuid);
                    form.append(`${entryBase}[rab_item_id]`, entry.rab_item_id);
                    form.append(`${entryBase}[progress_date]`, entry.progress_date);
                    form.append(`${entryBase}[period_volume]`, entry.period_volume);
                    if (entry.measured_by) form.append(`${entryBase}[measured_by]`, entry.measured_by);
                    entry.files.forEach((file) => {
                        form.append(`${entryBase}[files][${file.type}]`, file.blob, file.name);
                    });
                });
                item.manpower.forEach((row, k) => {
                    const rowBase = `${base}[manpower_entries][${k}]`;
                    if (row.worker_id) form.append(`${rowBase}[worker_id]`, row.worker_id);
                    if (row.subcontractor_id) form.append(`${rowBase}[subcontractor_id]`, row.subcontractor_id);
                    form.append(`${rowBase}[headcount]`, row.headcount);
                    if (row.trade) form.append(`${rowBase}[trade]`, row.trade);
                });
                item.equipment.forEach((row, k) => {
                    const rowBase = `${base}[equipment_entries][${k}]`;
                    form.append(`${rowBase}[equipment_id]`, row.equipment_id);
                    form.append(`${rowBase}[operating_hours]`, row.operating_hours);
                    if (row.notes) form.append(`${rowBase}[notes]`, row.notes);
                });
            });
            return form;
        }

        function applyResults(results, sentItems) {
            const byUuid = new Map(sentItems.map((item) => [item.client_uuid, item]));
            const actions = results.map((result) => {
                const item = byUuid.get(result.client_uuid);
                if (!item) return Promise.resolve();
                // Item hanya dihapus sesudah server menyatakan
                // created/replayed untuk client_uuid itu.
                if (result.status === 'created' || result.status === 'replayed') {
                    return deleteItem(item.client_uuid);
                }
                if (result.status === 'conflict') {
                    // Konflik mempertahankan item terlihat untuk
                    // koreksi manual: tidak dihapus, tidak
                    // dikirim ulang otomatis (sync hanya pending).
                    item.status = 'conflict';
                    item.reason = result.reason || 'conflict';
                    return putItem(item);
                }
                return Promise.resolve();
            });
            return Promise.all(actions);
        }

        function syncPending() {
            // Hanya item pending milik sesi sekarang yang
            // dikirim; item asing ditahan tersembunyi apa adanya.
            return allItems()
                .then((items) => {
                    const pending = items.filter((item) => isOwnItem(item) && item.status === 'pending');
                    if (pending.length === 0) {
                        setStatus('Belum ada laporan yang menunggu dikirim.');
                        return null;
                    }
                    setStatus('Mengirim ' + pending.length + ' laporan ke kantor…');
                    const token = document.querySelector('meta[name="csrf-token"]').content;
                    return fetch('/field-sync/batch', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': token },
                        credentials: 'same-origin',
                        body: buildFormData(pending),
                    }).then((response) => {
                        if (!response.ok) {
                            throw new Error('HTTP ' + response.status);
                        }
                        return response.json();
                    }).then((data) => {
                        const results = data.results || [];
                        const sent = results.filter((result) => result.status === 'created' || result.status === 'replayed').length;
                        const conflicts = results.filter((result) => result.status === 'conflict').length;

                        return applyResults(results, pending).then(() => {
                            setStatus(conflicts > 0
                                ? 'Selesai sebagian: ' + sent + ' terkirim, ' + conflicts + ' konflik dan tetap tersimpan untuk diperiksa kantor.'
                                : 'Sinkron selesai.');
                        });
                    });
                })
                .then(renderQueueFromDb)
                .catch(() => {
                    // Kegagalan jaringan membiarkan seluruh
                    // antrean pending apa adanya.
                    setStatus('Tidak ada sinyal. Laporan tetap tersimpan di HP.');
                    return renderQueueFromDb();
                });
        }

        document.getElementById('saveOffline').addEventListener('click', () => {
            const item = collectItem();
            if (item === null) {
                // collectItem sudah menulis pesan baris parsial.
                return;
            }
            if (!item.fields.project_id || !item.fields.report_date) {
                setStatus('Pilih proyek dan isi tanggal laporan terlebih dahulu.');
                return;
            }
            // client_uuid dibuat sekali di sini dan stabil pada
            // semua retry selama item antrean hidup.
            putItem(item).then(renderQueueFromDb).then(() => {
                setStatus('Tersimpan di HP untuk ' + item.fields.report_date + ' (belum terkirim).');
            });
        });

        // Pembungkus presentasional tombol manual: syncPending()
        // mengembalikan Promise (rantai allItems().then(...)),
        // jadi tombol dapat dinonaktifkan selama pengiriman
        // manual berjalan dan selalu diaktifkan kembali.
        async function pwaManualSync() {
            const button = document.getElementById('syncNow');
            button.disabled = true;
            try {
                await syncPending();
            } finally {
                button.disabled = false;
            }
        }

        document.getElementById('syncNow').addEventListener('click', pwaManualSync);
        document.getElementById('addProgress').addEventListener('click', addProgressRow);
        document.getElementById('addManpower').addEventListener('click', addManpowerRow);
        document.getElementById('addEquipment').addEventListener('click', addEquipmentRow);
        document.getElementById('projectSelect').addEventListener('change', refreshRowSelects);
        document.getElementById('reportDate').addEventListener('change', () => {
            document.querySelectorAll('[data-role="progress_date"]').forEach((input) => {
                if (!input.value) input.value = document.getElementById('reportDate').value;
            });
        });
        window.addEventListener('online', syncPending);

        // Registrasi service worker hanya pada halaman tangkap ini.
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/sw.js');
        }

        // Tanggal laporan default hari ini; progress_date baris
        // mengikuti tanggal laporan saat baris dibuat.
        document.getElementById('reportDate').value = new Date().toISOString().slice(0, 10);
        addProgressRow();

        // Saat halaman dimuat: render antrean milik sesi
        // sekarang (item asing tetap tersembunyi di
        // IndexedDB), lalu sinkronkan bila ada antrean
        // pending milik sendiri.
        renderQueueFromDb()
            .then((items) => {
                if (items.some((item) => isOwnItem(item) && item.status === 'pending')) {
                    return syncPending();
                }
                return null;
            })
            .catch(() => setStatus('IndexedDB tidak tersedia di browser ini.'));
    </script>
    <script>
        // Blok PRESENTASIONAL saja (Task poles UX): banner koneksi,
        // ringkasan antrean dari DOM, nama file terpilih, dan reset
        // form. Blok ini tidak menyentuh IndexedDB, payload,
        // token, maupun jaringan — semua logika itu tetap di
        // script utama di atas apa adanya.
        function pwaUpdateConnection() {
            const banner = document.getElementById('pwaConnection');
            if (!banner) return;
            const online = navigator.onLine;
            banner.textContent = online
                ? 'Online — laporan bisa dikirim ke kantor'
                : 'Offline — laporan tersimpan aman di HP';
            banner.classList.toggle('is-offline', !online);
        }

        pwaUpdateConnection();
        window.addEventListener('online', pwaUpdateConnection);
        window.addEventListener('offline', pwaUpdateConnection);

        // Nama file terpilih di samping inputnya (delegasi
        // change murni presentasional; Blob tidak dibaca di sini).
        document.addEventListener('change', (event) => {
            const input = event.target.closest ? event.target.closest('[data-file-type]') : null;
            if (!input) return;
            const label = input.closest('label');
            const nameSpan = label ? label.querySelector('.pwa-file-name') : null;
            if (nameSpan) {
                nameSpan.textContent = input.files && input.files[0] ? input.files[0].name : '';
            }
        });

        // Ringkasan antrean dari DOM: item konflik menandai
        // span.conflict; sisanya (selain baris empty-state)
        // adalah laporan yang menunggu dikirim.
        function pwaUpdateQueueSummary() {
            const summary = document.getElementById('pwaQueueSummary');
            const list = document.getElementById('queueList');
            if (!summary || !list) return;
            const conflicts = list.querySelectorAll('li .conflict').length;
            const total = list.querySelectorAll('li:not(.pwa-queue-empty)').length;
            const pending = Math.max(total - conflicts, 0);
            if (total === 0) {
                summary.textContent = 'Belum ada laporan tersimpan di HP.';
            } else if (conflicts > 0) {
                summary.textContent = pending + ' laporan menunggu dikirim · ' + conflicts + ' perlu diperiksa kantor.';
            } else {
                summary.textContent = pending === 1
                    ? '1 laporan menunggu dikirim.'
                    : pending + ' laporan menunggu dikirim.';
            }
        }

        const pwaQueueList = document.getElementById('queueList');
        if (pwaQueueList && 'MutationObserver' in window) {
            new MutationObserver(pwaUpdateQueueSummary).observe(pwaQueueList, { childList: true, subtree: true });
        }
        pwaUpdateQueueSummary();

        // Reset form presentasional: antrean tersimpan di HP
        // tidak diubah sama sekali.
        function pwaClearForm() {
            const hasFile = [...document.querySelectorAll('#captureForm [data-file-type]')]
                .some((input) => input.files && input.files.length > 0);
            const hasText = ['projectSelect', 'weather', 'workSummary', 'obstacles', 'instructions']
                .some((id) => document.getElementById(id).value.trim() !== '');
            const hasRowValue = [...document.querySelectorAll('#progressRows [data-role="rab_item_id"], #progressRows [data-role="period_volume"], #manpowerRows [data-role="manpower_person"], #manpowerRows [data-role="trade"], #equipmentRows [data-role="equipment_id"], #equipmentRows [data-role="operating_hours"], #equipmentRows [data-role="notes"]')]
                .some((input) => input.value.trim() !== '');
            if ((hasFile || hasText || hasRowValue)
                && !window.confirm('Kosongkan form laporan ini? Teks dan foto yang belum disimpan akan hilang dari form. Laporan yang sudah tersimpan di antrean HP tidak berubah.')) {
                return;
            }
            document.getElementById('captureForm').reset();
            document.getElementById('progressRows').innerHTML = '';
            document.getElementById('manpowerRows').innerHTML = '';
            document.getElementById('equipmentRows').innerHTML = '';
            document.getElementById('reportDate').value = new Date().toISOString().slice(0, 10);
            addProgressRow();
            setStatus('Draft form dikosongkan. Laporan yang sudah tersimpan di antrean HP tetap ada.');
        }

        const pwaClearButton = document.getElementById('pwaClearForm');
        if (pwaClearButton) {
            pwaClearButton.addEventListener('click', pwaClearForm);
        }
    </script>
</body>
</html>
