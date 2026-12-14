# ManPro Tahap 8 — Laporan, Notifikasi, Penutupan Proyek PHO/FHO, dan Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 8 (terakhir) aplikasi ManPro — domain baru `Reports` (spec §6k) dan `Notifications` (spec §6l) plus penutupan proyek (spec §9.7): kurva-S aktual dari `ProgressEntry` `Approved` tertimbang `weight_percent` revisi berjalan dibandingkan kurva rencana tersnapshot Tahap 2 dengan deviasi jadwal (selisih %) dan deviasi biaya dari `BudgetActualService` Tahap 7; dashboard direksi Filament read-only yang seluruh angkanya turunan data operasional existing (proyek aktif, nilai kontrak, kas masuk bulan ini, piutang, hutang, approval pending, proyek perlu perhatian); laporan owner sebagai halaman + PDF; ekspor Excel/PDF register kunci (kas, termin, hutang, budget-actual, data kurva); fondasi `NotificationLog` dengan dispatcher email (Mail terantre) dan gateway WhatsApp modular swappable (driver HTTP berbasis env + fake untuk test) yang kegagalannya tercatat tanpa menggagalkan bisnis, dipicu pelanggaran SLA approval dan kadaluarsa jaminan; ekspor jurnal CSV akuntansi dari `FinancialTransaction` dengan mapping akun dari konfigurasi eksplisit; workflow penutup proyek PHO → masa pemeliharaan → FHO → pelepasan retensi per-tahap terjadwal → as-built → proyek `Closed` read-only; dan hardening konkurensi/keamanan yang terdaftar eksplisit dari deferred final review Tahap 5/6/7 — sehingga ketujuh alur §9 lulus sebagai uji end-to-end dan restore dari backup terbukti mengembalikan data dan file yang dapat dipakai (kriteria selesai Tahap 8, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1–7 terintegrasi di master): domain baru `app/Domains/Reports/` (kurva-S aktual/deviasi, dashboard, owner report, ekspor) dan `app/Domains/Notifications/` (`NotificationLog`, dispatcher, gateway WA, scan SLA/jaminan, ekspor jurnal) dibangun sebagai **read model turunan** di atas service publik pemilik existing tanpa jalur tulis baru ke tabel operasional — `ScheduleCurveService::curveForRevision`, `ProgressEntryService::physicalPercent` pola rumus, `BudgetActualService::forProject` (ber-`User $actor`), `InvoiceService::receivedAmount`/`outstandingByCurrency`, `PayableService::outstandingByCurrency`, `ApprovalRequest` pending, dan `ContractGuarantee::guaranteeStatus`. Satu-satunya penulisan baru tahap ini adalah baris rekaman `NotificationLog`, catatan serah terima `ProjectHandover` (+ attachment BA/as-built lewat `DocumentAttachmentService` kanonis), dan penegakan cap persen tahap retensi **berlaku baru** di dalam `FinancialTransactionService::releaseRetention` yang sudah ada (grandfather: pelepasan yang sudah tercatat tidak pernah dihitung ulang/ditolak retroaktif). Transisi akhir proyek tetap hanya lewat `ProjectService::close` existing yang didelegasikan service penutupan.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis (koneksi queue `redis` sudah siap di `config/queue.php`; koneksi aktif mengikuti env `QUEUE_CONNECTION`, `.env.example` saat ini `database` — plan ini tidak meng-hardcode koneksi mana pun), disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master 9c8c998). **Dependensi baru hanya dua, keduanya dipasang task pemiliknya dengan composer.lock ter-commit:** `barryvdh/laravel-dompdf:^3.1` (Task 3, PDF owner report — `v3.1.2` terverifikasi Packagist: php `^8.1`, illuminate `^12`) dan `maatwebsite/excel:^3.1` (Task 4, ekspor Excel — **4.x ditolak eksplisit**: `4.0.7` mewajibkan php `^8.3` sedangkan proyek php `^8.2`; lini `^3.1` mendukung php `^8.0` + illuminate `^12`). Tidak ada paket excel/pdf/barcode lain terpasang di master (terverifikasi `composer.json`/`composer.lock`: tidak ada Maatwebsite, DomPDF, PhpSpreadsheet, atau barcode — `php -v` lokal 8.2.32). Mail dan queue adalah bawaan framework Laravel existing (`config/mail.php` default `log`, `config/queue.php` koneksi `redis` siap) — tidak ada paket mail/queue baru.

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua laporan tahap ini adalah **turunan baca** dari data operasional existing yang menempel pada `Project` dan `RabItem` berversi — tidak ada input manual kedua, tidak ada tabel angka laporan, dan tidak ada penulisan ke tabel domain pemilik mana pun oleh domain `Reports`. Satu-satunya entitas bervolume baru adalah `NotificationLog` (spec §8.7) dan `ProjectHandover` (rekaman serah terima §9.7, lihat keputusan penutupan di bawah); keduanya membawa `company_id` dan `branch_id` sejak migrasi pertama (spec §5.2; `branch_id` nullable = level company, diturunkan dari proyek/subjek induknya).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope. Tabel keputusan untuk entitas/per surface tahap ini:

  | Surface | Baca (policy `view` + daftar) | Putus / tulis / transisi |
  |---|---|---|
  | Kurva-S aktual & deviasi, dashboard, owner report, ekspor (baru, Task 1–4) | Permission `reports.*.view`/`reports.exports.create` + service memeriksa `withinReadScope` proyek per permintaan (pola `BudgetActualService`) | Read-only — tidak ada tulis apa pun dari surface ini |
  | `NotificationLog` (baru, Task 5) | Lenient `withinReadScope` terhadap record (scope dari kolomnya sendiri) | Hanya `NotificationDispatcher` menulisnya; kegagalan channel tidak pernah melempar ke pemicu |
  | Jurnal CSV akuntansi (baru, Task 6) | Permission `notifications.accounting-exports.create` + `withinReadScope` per proyek | Read-only (stream CSV, tanpa persistensi) |
  | `ProjectHandover` + attachment BA/as-built (baru, Task 7) | Lenient `withinReadScope` terhadap proyek induk | Strict `withinScope`: `recordPho`/`recordFho`/`attachAsBuilt`/`finalClose` lewat `ProjectHandoverService` |
  | Pelepasan retensi existing (diubah Task 7) | Lenient existing | Strict existing + gate cap tahap & syarat serah terima baru untuk pelepasan **yang dibuat sesudah tahap ini** |
  | Hardening existing (Task 8–10) | Tidak berubah | Scope/permission jalur existing tidak berubah; hanya urutan kunci & pemeriksaan ulang di dalam kunci yang ditambah |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2–7), resource menerapkan `getEloquentQuery()` lenient eksplisit (tanpa filter daftar untuk aktor platform), policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi/baca sensitif.
- RBAC memakai katalog `PermissionCatalog::all()` (**163 permission terverifikasi pada master 9c8c998**, dihitung dari `PermissionCatalog::all()`) dengan pola `<domain>.<resource>.<action>`; permission baru ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Permission hanya di-seed bila permukaannya ada (pola komentar katalog existing). Total akhir Tahap 8: **169** (163 + 6: Task 1 `reports.curve.view`, Task 2 `reports.dashboard.view`, Task 3 `reports.owner-report.view`, Task 4 `reports.exports.create`, Task 5 `notifications.notification-logs.view`, Task 6 `notifications.accounting-exports.create`). Aksi serah terima pada `ProjectResource` (Task 7) memakai `contract.projects.update` existing + scope strict service (pola lifecycle Tahap 1–7) — permission `contract.projects.close` existing tetap gerbang aksi tutup generik resource existing.
- **Laporan adalah turunan, bukan input (spec §6k):** “Turunan baca (read model) dari data operasional, bukan input baru” dan “Bobot kurva-S dan deviasi diturunkan dari bobot % dan progres `RabItem` terversion, bukan angka ketik manual yang terpisah.” Konsekuensinya: halaman/widget/ekspor tahap ini tidak pernah menerima angka dari form; satu-satunya input pengguna adalah parameter pilihan (proyek, rentang tanggal, tanggal acuan) dan berkas serah terima/as-built pada jalur penutupan.
- **Definisi kurva-S dikunci (keputusan builder eksplisit dari spec §6k/§9.4/§14.1 butir 6, karena spec tidak menulis rumus titik aktual):**
  - Kurva **rencana** = snapshot tersimpan Tahap 2 per revisi, dibaca apa adanya lewat `ScheduleCurveService::curveForRevision(int $rabRevisionId): Collection` existing (`app/Domains/Engineering/Services/ScheduleCurveService.php:323`; titik `ScheduleCurvePoint` berkholom `curve_date`, `daily_weight_percent` decimal:6, `cumulative_weight_percent` decimal:6; baca murni tanpa aktor = pengecualian C-06 yang sah, otorisasi ditegakkan service laporan ini). Snapshot tidak pernah dihitung ulang/ditulis domain `Reports`.
  - Kurva **aktual** dibangun dari `ProgressEntry` berstatus `Approved` milik item-item **revisi `Approved` berjalan proyek itu** (maksimal satu — approval revisi baru men-supersede lama, pola `BudgetActualService::forProject`; revisi belum/tidak ada `Approved` → `rab_revision_id` null, kurva kosong, deviasi nol terdefinisi). Progres pada revisi superseded tidak masuk kurva berjalan (tetap terbaca lewat halaman revisinya sendiri) — mengikuti brief tahap ini (“tertimbang bobot `RabItem` revisi berjalan”) dan pola budget-actual yang sudah terintegrasi.
  - Tanggal satu titik aktual = `period_end` opname yang meng-`Approved`-kan entrynya (spec §9.4: “Opname `Approved` menjadi dasar termin dan kurva-S actual”). Kumulatif per item pada tanggal `D` = Σ `period_volume` entry `Approved` item itu yang opname periodenya ber-`period_end ≤ D` (bcmath skala 4; nilai ini identik dengan snapshot `cumulative_volume` entry terakhir item itu pada `D` karena finalisasi opname mengisi snapshot dari penjumlahan yang sama — pola `OpnamePeriodApprovalService::cumulativeSnapshots` Tahap 5 dan rumus kumulatif termin Tahap 7). Entry `Approved` tanpa `opname_period_id` tidak pernah ada pada jalur existing (approval hanya lewat kelompok opname) dan bila ditemukan ikut terhitung pada `progress_date`-nya sebagai backstop terdokumentasi — executor memverifikasi dari kode finalisasi, bukan mengarang jalur baru.
  - Persen fisik per item pada `D` = pola `ProgressEntryService::physicalPercent` existing (`bcmul(bcdiv(cumulative, volume, 6), '100', 4)`; volume ≤ 0 → `'0.0000'` backstop). Kontribusi terbobot item = `bcdiv(bcmul(physicalPercent, weight_percent, 6), '100', 6)`; aktual proyek pada `D` = Σ kontribusi seluruh item revisi berjalan, diskalakan `bcadd(..., '0', 4)`. Seluruh aritmetika string bcmath — tidak ada float di boundary mana pun.
  - **Deviasi jadwal** pada tanggal acuan = `schedule_variance_percent = bcsub(actual_cumulative_percent, planned_cumulative_percent, 4)`, dengan planned pada acuan = `cumulative_weight_percent` titik rencana terakhir ber-`curve_date ≤` acuan (sebelum titik pertama → `'0.0000'`; sesudah titik terakhir → nilai titik terakhir), diskalakan `bcadd(..., '0', 4)`. Positif = di depan rencana, negatif = tertinggal. Tanggal acuan default = hari ini dari jam aplikasi (`now()`), selalu dapat diinjeksi pemanggil (`?DateTimeImmutable $asOf`) untuk pengujian deterministik.
  - **Varian waktu (hari) tidak dibangun:** spec §6k hanya mengunci “deviasi jadwal dan deviasi biaya (schedule/cost variance)” tanpa rumus varian waktu, dan §12 tidak menyebutnya — mengarang konversi %→hari ditolak eksplisit pada tahap ini. Bila kelak dibutuhkan, itu pekerjaan plan/spec tertulis tersendiri.
  - **Deviasi biaya** = `cost_variance_amount` = `variance_amount` total `BudgetActualService::forProject` existing (`bcsub(budget_amount, actual_amount, 2)`; positif = di bawah budget — semantik Tahap 7 dipertahankan apa adanya dan dinyatakan di UI/PDF, bukan dibalik diam-diam). Ledger actual tidak pernah dihitung ulang di domain `Reports`.
- **Performa kurva/dashboard anti N+1 (spec §12):** service kurva memuat seluruh entry `Approved` item revisi berjalan dalam **satu query** lalu mengelompokkan di memori (dilarang pola per-item `physicalPercent` per baris seperti loop existing `BudgetActualService::rowForItem` untuk jalur kurva baru). Agregat dashboard (kas masuk, piutang, hutang) dihitung dengan query agregat berkelompok per mata uang — **bukan** memanggil `receivedAmount`/`outstandingByCurrency` per invoice/payable dalam loop; Task 2 mem-pin kesepadanan semantiknya dengan service pemilik pada fixture (angka dashboard harus sama persis dengan gabungan hasil service pemilik). Indeks komposit aditif hanya ditambah Task 10 untuk query yang disebut namanya di Interfaces task itu — tanpa indeks spekulatif massal.
- Semua angka uang dan persen pada surface baru adalah **string decimal bcmath**, skala uang 2 dan persen 4 (kecuali titik rencana yang dibaca apa adanya skala 6 dari snapshot). Ekspor Excel/CSV menulis nilai sebagai string numerik apa adanya databasenya — tidak ada konversi float, tidak ada pemformatan ribuan yang mengubah nilai. Tanggal input **baru** pada tahap ini wajib parse ketat `Y-m-d` pola `ScheduleService::parseDate` (disalin privat per service, pola Tahap 4–7).
- **Ekspor adalah stream, bukan persistensi:** unduhan Excel/PDF/CSV tidak menulis baris database, tidak membuat `DocumentAttachment`, dan tidak mengalokasi nomor dokumen. Kegagalan baca (proyek terarsip/aktor di luar scope read) adalah penolakan service existing (`ModelNotFoundException`/`AuthorizationException`) — halaman menampilkan petunjuk pemilihan lagi (pola `BudgetActualPage`), bukan halaman error.
- **Notifikasi tidak pernah menggagalkan bisnis (spec §6l):** `NotificationLog` mencatat “setiap notifikasi yang dikirim, kepada siapa, lewat kanal apa, dan hasilnya” (§6l, entitas §8.7). Dispatcher menangkap `Throwable` per kanal per penerima, menulis log `sent`/`failed` (+ pesan error terpotong), dan **tidak pernah melempar** ke pemanggil. Pemicu tahap ini adalah scan eksplisit (`manpro:scan-notifications`, Task 5), bukan hook di dalam transaksi bisnis — tidak ada coupling ApprovalService/Finance ke channel. Pengulangan scan untuk subjek+penerima+kanal+tipe yang sudah berlog `sent` dilewati (anti-spam); log `failed` boleh dicoba lagi pada scan berikutnya.
- **SLA approval dari konfigurasi eksplisit plan (tidak ada field SLA existing — terverifikasi):** tidak ada kolom/hitung SLA pada `ApprovalRequest`/`ApprovalStep`/`ApprovalChainConfig` di master (hanya `submitted_at` pada request dan `acted_at` pada step). Karena itu ambang SLA adalah keputusan builder eksplisit plan ini: `config/manpro.php` baru dengan kunci `approval_sla_hours` (`(int) env('APPROVAL_SLA_HOURS', 48)`) — nilai default adalah konfigurasi operator yang dapat diganti tanpa kode (§15 wewenang builder), bukan angka blueprint. Approval yang masih `Pending` dengan `submitted_at ≤ asOf − SLA` adalah yang breached. Pemicu tanggal yang dikunci spec §6l hanyalah “pengingat/pengejaran SLA approval” dan “peringatan kadaluarsa jaminan (bond)” — **pemicu invoice jatuh tempo tidak dibangun**: `Invoice` sengaja tanpa kolom `due_date` (keputusan Tahap 7 dari ketiadaan kunci spec), sehingga “jatuh tempo belum terbayar” tidak mempunyai data untuk dipicu; piutang tampil di dashboard (Task 2) dan register ekspor (Task 4), bukan sebagai notifikasi.
- **Gateway WhatsApp modular swappable (spec §6l):** semua pengiriman WA lewat interface `WhatsAppGateway` domain `Notifications` dengan dua driver — `HttpWhatsAppGateway` (POST `{base_url}/messages` berkirim token, base-url/token/timeout murni dari `config/services.php` ← env) dan `FakeWhatsAppGateway` (merekam di memori untuk test). **Tidak ada kredensial asli, URL vendor, atau nomor telepon di kode maupun `.env.example`** — `.env.example` hanya placeholder (`WHATSAPP_DRIVER=http`, `WHATSAPP_BASE_URL=https://placeholder.invalid`, `WHATSAPP_TOKEN=placeholder-token`). Driver default `http`; test mengikat fake secara eksplisit. Kontrak payload HTTP dikunci di Interfaces Task 5 (bentuk milik aplikasi ini sendiri — vendor apa pun dipetakan di satu tempat driver itu, workflow approval tidak berubah, §6l).
- Email lewat Mailable Laravel existing (`Mail::to(...)->send(...)`); mailable mengimplementasikan `ShouldQueue` sehingga antrean mengikuti koneksi default env (`QUEUE_CONNECTION`) — plan ini **tidak** mengunci `redis` di kode (spec §10 menetapkan Redis sebagai infrastruktur operasi; operator produksi menyetelnya lewat env, sama seperti queue existing lain). Tidak ada paket mail baru.
- **Akuntansi dibatasi ekspor jurnal (keputusan titik spec eksplisit):** spec §6l mengunci “Impor/ekspor jurnal dan CSV untuk akuntansi” dan §2.2 menegaskan aplikasi “menyediakan jurnal/transaksi proyek dan ekspor/impor CSV ke akuntansi, tetapi bukan general ledger korporat penuh” — tetapi baris §12 Tahap 8 **tidak** mendaftar impor akuntansi, dan **impor jurnal balik tidak dikunci di mana pun**. Karena itu tahap ini membangun **hanya ekspor jurnal CSV** dari `FinancialTransaction` (Task 6) dengan mapping akun = teks kode dari `config/accounting.php` eksplisit plan ini (default pilihan builder yang dapat di-remap operator lewat config/env tanpa perubahan kode; kategori tanpa mapping → fail-closed `ACCOUNTING_ACCOUNT_MAPPING_MISSING`, bukan akun karangan diam-diam). Impor jurnal balik dan impor template master akuntansi dinyatakan **di luar cakupan tahap ini** di File Structure — jalur impor master existing (bila ada) tidak diubah.
- **Penutupan proyek PHO/FHO masuk Tahap 8 (putusan titik spec eksplisit):** baris “Isi” Tahap 8 di §12 memang tidak menyebut PHO/FHO secara harfiah — tetapi **kriteria selesai §12 Tahap 8** mengunci “ketujuh alur §9 lulus sebagai uji end-to-end”, dan alur 7 adalah §9.7 (PHO → masa pemeliharaan → FHO → retensi lepas → as-built → proyek tutup read-only); §17 butir 1 dan 9 menegaskan hal yang sama pada tingkat sistem. Aplikasi penuh yang tidak dapat menutup proyeknya mengkhianati §9.7/§17. Karena itu workflow penutup dibangun pada Task 7 dengan justifikasi ini, di atas fondasi existing: `Project::close` via `ProjectService::close` (`STATUS_DRAFT|ACTIVE → Closed`, `app/Domains/Contract/Services/ProjectService.php:215`).
- **Status proyek tidak ditambah (keputusan builder dari kode aktual):** `Project` master hanya memiliki `STATUS_DRAFT|ACTIVE|CLOSED` (terverifikasi `app/Domains/Contract/Models/Project.php:44-48`); yang punya `Completed` adalah `Contract` (`Contract::STATUS_COMPLETED`, transisi `ContractService::complete`), bukan proyek. Plan ini **tidak** menambah status proyek baru dan **tidak** mengubah `ProjectService::close` existing — PHO/FHO dicatat sebagai entitas `ProjectHandover` bertipe `PHO|FHO` selama proyek tetap `Active` (masa pemeliharaan), dan penutupan final mendelegasikan `close()` existing sesudah semua gerbang Task 7 lolos. Alasan: menambah status `Completed` pada proyek akan merambat ke trait `AssertsProjectNotClosed` dan ratusan fixture bertahun-tahun tanpa kunci spec yang menuntut nama status itu (§8 bukan DDL; §14.1 butir 12 hanya “status proyek diturunkan dari alur §9” secara makna, yang dipenuhi makna PHO/FHO/Closed di sini). Aksi tutup generik existing pada `ProjectResource` untuk proyek `Active` digerbang visibilitasnya ke proyek yang sudah ber-FHO (Task 7) — jalur service langsung `close()` tetap perilaku existing (internal API terotorisasi, bukan permukaan pengguna baru).
- **Penegakan retensi per-tahap berlaku baru, grandfather eksplisit (keputusan titik spec untuk Task 7):** spec §9.7 langkah 4 dan §14.1 butir 1 mengunci pelepasan “sesuai persen dan checklist per kontrak” (jadwal `Contract.retention_release_schedule` = list `{stage, percent, conditions}` Tahap 2, dibaca apa adanya). Tahap 7 dengan sadar hanya menegakkan nama tahap + plafon total tertahan (Task 7 plan Tahap 7: persen tidak dipakai menghitung jumlah). Tahap 8 menambahkan penegakan untuk pelepasan **baru** di `FinancialTransactionService::releaseRetention`: (a) cap per-tahap `percent × Contract::currentValue()` (bcmath, `currentValue()` existing `Contract.php:102`) terhadap kumulatif pelepasan tahap yang sama; (b) tahap persis `PHO`/`FHO` mensyaratkan catatan serah terima bertipe sama sudah ada bertanggal ≤ tanggal pelepasan, dan bila `conditions` tahap itu tidak kosong juga mensyaratkan BA serah terima gate-usable. Pelepasan yang **sudah tercatat sebelum tahap ini tidak berubah**: baris historis tidak pernah dihitung ulang, ditolak, atau ditulis ulang — kumulatif tahap yang dihitung cap **memasukkan** pelepasan historis itu sebagai konsumsi cap (tidak retroaktif membatalkan, hanya mencegah pelepasan baru melebihi total tahap). Urutan pemeriksaan baru ditempatkan **sesudah** pemeriksaan plafon tertahan existing sehingga kode error existing (`RETENTION_RELEASE_EXCEEDS_HELD`, `PERIOD_*`, `PROJECT_CLOSED`, `RETENTION_RELEASE_STAGE_UNKNOWN`) mempertahankan presedensinya pada fixture Tahap 7; fixture Tahap 7 yang melepas tahap `PHO`/`FHO` menerima seed catatan serah terima oleh Task 7 (diperinci di Interfaces Task 7).
- **Punch-list/NCR sebagai prasyarat FHO dan tutup:** mengikuti §9.5/§7 gate mutu yang sudah hidup — `finalClose` dan `recordFho` menolak bila masih ada `NonConformance` berstatus `Open` pada proyek itu (dibaca lewat method baca publik baru pada `NonConformanceService` pemiliknya, §11.2). Tidak ada vocabulary “punch-list” baru di master (terverifikasi grep: tidak ada entitas punch-list) — NCR `Open` adalah satu-satunya daftar terbuka yang dikunci data existing, dan plan ini menyatakan kesetaraan itu eksplisit, bukan mengarang entitas punch-list.
- **BA serah terima dan as-built lewat jalur kanonis existing (spec §5.5):** BA PHO/FHO = `DocumentAttachment` tipe `signed_minutes` yang sudah ada di `DocumentAttachment::TYPES` (13 nilai, tidak ditambah) menempel pada `ProjectHandover`, dibuat hanya lewat `DocumentAttachmentService::storeFile → attach → submit` (pola `InvoiceService::attachBerkas` Tahap 7, termasuk pemeriksaan bisnis sebelum `storeFile` dan cleanup kunci kanonis bila `attach` gagal); yang memenuhi syarat adalah berstatus `Submitted`/`Approved` (`GATE_STATUSES`/`usableForGate` existing). **As-built tidak mendapat entitas/tipe baru:** ia adalah `DocumentAttachment` tipe `other` yang menempel pada `Project` dengan `meta.kind = 'as_built'` (kolom `meta` array existing diisi sesudah `attach()` mengikuti pola metadata trait halaman existing) — menyaringnya di register generik tetap mungkin dan tidak ada migrasi attachment.
- Proyek `Closed` read-only (spec §5.7): surface baca tahap ini (kurva, dashboard, owner report, ekspor, jurnal) **tetap boleh membaca** proyek `Closed` sebagai histori (pola `BudgetActualService`). Mutasi penutupan tahap ini menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `AssertsProjectNotClosed` sebelum `storeFile`/tulis; tidak ada jalur buka-kembali.
- **Tidak ada penulisan lintas domain di luar yang dinyatakan:** domain `Reports`/`Notifications` membaca model/service pemilik (`Project`, `Contract`, `RabItem`, `ProgressEntry`, `OpnamePeriod`, `Invoice`, `Payable`, `FinancialTransaction`, `ApprovalRequest`, `ContractGuarantee`, `BudgetActualService`, `ScheduleCurveService`) tanpa pernah menulisnya. Domain `Contract` (penutupan) menulis hanya `ProjectHandover` miliknya + attachment canonical + kolom status proyek lewat `ProjectService::close` miliknya sendiri. Domain `Finance` melepaskan retensi tetap satu-satunya penulis kas. Domain `Quality` hanya mendapat satu method baca publik (`hasOpenForProject`).
- Kunci baris pada jalur hardening mengikuti pola existing dan **tidak mengubah perilaku jalur yang sudah terkunci** (receipt/sertifikasi/sync): tambahan kunci hanya pada titik yang didaftar Task 8–10, dengan urutan kunci kanonis dinyatakan per task (subjek approval → pending check; header transmittal → attachment terurut id; entry opname → `RabItem` terurut id → laporan; baris proyek → resolusi ulang guard PO). Tidak ada test deadlock nyata yang dijanjikan di sqlite — pembuktian konkurensi pada tahap ini adalah perilaku sekuensial (penolakan ganda) + inspeksi urutan kunci pada kode, persis batas yang dinyatakan brief tahap ini.
- Komunikasi antar-domain hanya melalui service publik pemilik (spec §11.2); pengecualian baca nyaring yang sudah sah di master dipertahankan apa adanya: `ScheduleCurveService::curveForRevision` (C-06), `Contract::currentValue(): string`, `ContractGuarantee::guaranteeStatus(DateTimeImmutable): string`, `InvoiceService::receivedAmount(int): string`, `PayableService::outstandingByCurrency(int, ?int, ?int): array`, `InvoiceService::outstandingByCurrency(int): array`.
- Di luar cakupan Tahap 8 (jangan dibangun di plan ini): GL penuh dan rekonsiliasi bank, e-Faktur dan pajak terhitung apa pun, gateway WhatsApp vendor spesifik berbayar (interface + driver HTTP generik + fake), impor jurnal akuntansi balik dan impor template master akuntansi, HR penuh di luar batas §6h, browser-automation PWA (verifikasi PWA lapangan adalah kriteria Tahap 5 yang sudah terintegrasi; tidak ada task PWA baru), varian waktu kurva-S (lihat Global Constraints kurva), dan **tidak ada tahap implementasi lanjutan dalam blueprint ini** — Tahap 8 adalah tahap terakhir §12 (lihat Penutup).
- Blueprint 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **Angka laporan yang tidak cocok dengan service pemiliknya** — dashboard/kurva/owner mengarang agregasi sendiri yang menyimpang dari `BudgetActualService`/outstanding existing (implikasi §6k “bukan angka ketik manual”, kriteria §17 butir 5); test: `test_dashboard_totals_match_owner_service_outstanding` di Task 2 dan `test_cost_variance_matches_budget_actual_totals` di Task 1.
2. **Kurva aktual tercemar progres yang belum/tidak seharusnya terhitung** — entry `Draft`/`Submitted`, entry revisi `Superseded`, atau entry pada opname yang `period_end`-nya sesudah tanggal acuan ikut masuk sehingga deviasi jadwal bohong (implikasi §9.4, §7.4); test: `test_actual_curve_counts_only_approved_entries_of_current_revision_at_as_of` di Task 1.
3. **Notifikasi menggagalkan transaksi pemicu atau spam dobel** — kegagalan gateway/mail meledak keluar dispatcher, scan kedua mengirim ulang notifikasi yang sama, atau kredensial asli (token/URL vendor/nomor) tertinggal di `.env.example`/config (implikasi §6l, §13 keamanan); test: `test_gateway_failure_is_logged_and_never_thrown` dan `test_second_scan_does_not_resend_sent_notification` di Task 5.
4. **Pelepasan retensi tahap menembus persen jadwalnya, dilepas sebelum tahapnya terjadi, atau historis Tahap 7 ikut tertolak** — cap tidak menegakkan §9.7 langkah 4/`§14.1` butir 1, dan/atau penegakan retroaktif mematahkan pelepasan tercatat (implikasi §7.3 butir 4); test: `test_stage_cap_rejects_release_above_schedule_percent` dan `test_historical_release_over_cap_is_preserved_but_counts_toward_cap` di Task 7.
5. **Pengajuan/operasi ganda konkuren lolos di PostgreSQL walau sqlite hijau** — dua `Pending` untuk subjek sama (phantom `lockForUpdate` pada baris yang belum ada), dua shop drawing pending untuk item sama, transmittal `Sent` dengan attachment yang statusnya berubah di tengah jalan, atau dua Draft PO yang bersama-sama over-order (implikasi §5.3, §5.6); test sekuensial + inspeksi urutan kunci di Task 8, Task 9, dan Task 10 (`test_second_submit_for_same_subject_is_rejected_with_single_pending`, `test_second_shop_drawing_submission_while_pending_is_rejected`, `test_issue_rechecks_critical_gate_on_locked_lines`).

---

## File Structure

Struktur mengikuti spec §11: dua domain baru `app/Domains/Reports/` (§6k) dan `app/Domains/Notifications/` (§6l — foldernya juga menaungi impor/ekspor akuntansi §11), entitas penutupan pada domain pemiliknya `app/Domains/Contract/` (§6b/§9.7), dengan tanggung jawab satu file (model, service, policy, Filament resource/widget/page, test per domain). Resource/widget/page didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1–7: panel saat ini mendaftarkan `Dashboard::class` default + `AccountWidget`/`FilamentInfoWidget` secara eksplisit dan `discoverWidgets` hanya untuk `App\Filament\Widgets` — widget domain tidak ter-discover, jadi wajib daftar eksplisit), policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya, command scan didaftarkan pada `$this->commands([...])` provider yang sama (pola `BackupCommand`/`RestoreTestCommand` existing). Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_*.php`); yang dikunci plan ini adalah **nama tabel/kolom/indeks** dan isinya, bukan timestamp. Factory model baru memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Tidak ada tabel/metrik laporan yang disimpan:** kurva aktual, deviasi, dashboard, owner report, ekspor, dan jurnal adalah display/stream dari query saat dibaca. Tabel baru hanya `notification_logs` (Task 5) dan `project_handovers` (Task 7), plus migrasi aditif indeks & trigger audit (Task 10).
- **Tidak ada status baru di mana pun pada tahap ini:** `Project` tetap `Draft|Active|Closed`; `ProjectHandover` adalah rekaman bertipe `PHO|FHO` tanpa kolom status (keberadaan baris = tahap sudah dicatat; koreksi bukan fitur tahap ini); `NotificationLog` berstatus kirim `sent|failed|skipped` sebagai data hasil, bukan lifecycle mesin-status.
- **Ekspor Excel/PDF dipisahkan per format pada library masing-masing:** Excel hanya lewat Maatwebsite (Task 4), PDF owner report hanya lewat DomPDF (Task 3); tidak ada ekspor kedua lewat jalur lain yang menduplikasi baris.
- Widget dashboard adalah **Blade widget read-only** (`Filament\Widgets\Widget` + view) yang memanggil `DashboardService` — bukan `StatsOverviewWidget`/`TableWidget` yang query Eloquentnya akan menduplikasi agregat multi-service; satu sumber angka per kartu dinyatakan di Interfaces Task 2.

### Domain Reports — `app/Domains/Reports/` (spec §6k, §11)

- `Services/SCurveService.php`, `Filament/Pages/SCurvePage.php` (+ Blade `resources/views/filament/reports/s-curve.blade.php`) — Task 1.
- `Services/DashboardService.php`, `Filament/Widgets/DashboardStatsWidget.php` (+ Blade), `Filament/Widgets/AttentionProjectsWidget.php` (+ Blade) — Task 2.
- `Services/OwnerReportService.php`, `Filament/Pages/OwnerReportPage.php` (+ Blade halaman `owner-report.blade.php` dan Blade PDF `owner-report-pdf.blade.php`) — Task 3.
- `Services/ReportExportService.php`, `Exports/{FinancialTransaction,Invoice,Payable,BudgetActual,Curve}Export.php` — Task 4. Aksi unduh ditambahkan ke: `Finance` `FinancialTransactionResource` + `InvoiceResource`, `Procurement` `PayableResource`, halaman `BudgetActualPage` (existing) dan `SCurvePage` (Task 1).

### Domain Notifications — `app/Domains/Notifications/` (spec §6l, §11)

- `Models/NotificationLog.php`, `Contracts/WhatsAppGateway.php`, `Drivers/{HttpWhatsAppGateway,FakeWhatsAppGateway}.php`, `Mail/{ApprovalSlaBreachedMail,GuaranteeExpiringMail}.php`, `Services/{NotificationDispatcher,NotificationScanService}.php`, `Filament/Resources/NotificationLogResource.php` (+ pages; read-only), `Console/ScanNotificationsCommand.php` — Task 5.
- `Services/AccountingExportService.php` — Task 6 (aksi pada `FinancialTransactionResource` Finance).
- Config: `config/manpro.php` (Task 5: SLA hours + peta telepon WA per peran, default kosong), `config/services.php` Modify (Task 5: seksi `whatsapp`), `config/accounting.php` (Task 6: mapping akun jurnal), `.env.example` Modify (Task 5: placeholder WA saja).

### Penutupan proyek — domain Contract (spec §6b, §9.7)

- `Models/ProjectHandover.php` (`project_handovers`), `Services/ProjectHandoverService.php`, `Policies/ProjectHandoverPolicy.php`, `database/factories/ProjectHandoverFactory.php` — Task 7. Aksi PHO/FHO/as-built/tutup-final pada `app/Domains/Contract/Filament/Resources/ProjectResource.php` — Task 7.
- Modify `app/Domains/Quality/Services/NonConformanceService.php` (tambah `hasOpenForProject`) — Task 7.
- Modify `app/Domains/Finance/Services/FinancialTransactionService.php` (`releaseRetention` + gate tahap) — Task 7.

### Hardening domain existing (Task 8–10)

- Modify `app/Domains/Platform/Approvals/Services/ApprovalService.php` (kunci baris subjek di `submit`) dan `app/Domains/Engineering/Services/ShopDrawingService.php` (kunci `RabItem` + recheck pending di dalam transaksi) — Task 8.
- Modify `app/Domains/Documents/Services/DocumentTransmittalService.php` (`send`: kunci dan recheck attachment terkunci), `app/Domains/Field/Services/ProgressEntryService.php` (`updateDraft`: urutan kunci kanonis entry → item → laporan), `app/Domains/Procurement/Services/PayableService.php` (`recordSubcontractorCertification`: `ensureOpen` ulang di dalam kunci; `recordForGoodsReceiptLine`: guard internal scope/Closed/type/status) — Task 9.
- Modify `app/Domains/Procurement/Services/PurchaseOrderService.php` (`createDraft`/`createSubcontractorDraft`: kunci proyek + resolusi ulang guard over-order di dalam transaksi; `issue`: recheck gate pada instance terkunci), seluruh situs `FileUpload::make(...)` yang didaftar Task 10 (+ guard prefix temp pada halaman/trait yang path-based), migrasi trigger append-only `audit_logs` (kondisional pgsql) dan migrasi indeks aditif — Task 10.

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik (pola `<domain>.<resource>.<action>`): Task 1 `reports.curve.view`, Task 2 `reports.dashboard.view`, Task 3 `reports.owner-report.view`, Task 4 `reports.exports.create`, Task 5 `notifications.notification-logs.view`, Task 6 `notifications.accounting-exports.create`; total katalog 163 → **169**. Task 7–11 tidak menambah permission.
- `database/factories/{NotificationLog,ProjectHandover}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1–7) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit.
- `tests/Feature/Reports/{SCurveTest,DashboardTest,OwnerReportTest,ReportExportTest,TahapDelapanEndToEndTest}.php`, `tests/Feature/Notifications/{NotificationDispatcherTest,NotificationScanTest,AccountingExportTest}.php`, `tests/Feature/Contract/ProjectHandoverTest.php`, `tests/Feature/Finance/RetentionStageGateTest.php`, `tests/Feature/Platform/ApprovalSubmitGuardTest.php`, `tests/Feature/Engineering/ShopDrawingApprovalRaceTest.php`, `tests/Feature/Documents/{TransmittalAttachmentLockTest,AttachmentUploadGuardTest}.php`, `tests/Feature/Field/ProgressEntryLockOrderTest.php`, `tests/Feature/Procurement/{PayableInternalGuardTest,PurchaseOrderLockGuardTest}.php`, `tests/Feature/Platform/AuditLogDbTriggerTest.php`.

### Roadmap pasca-Tahap 8

**Tidak ada tahap implementasi lanjutan dalam blueprint ini.** Plan ini adalah rencana terakhir dari urutan 8 tahap spec §12; setelah Task 11 hijau, blueprint terkunci selesai dan pekerjaan berikutnya hanya perubahan tertulis baru terhadap spec (spec §16/penutup spec), bukan “Tahap 9”. Tidak ada dokumen plan lanjutan yang dirujuk dokumen ini.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan field yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1–7 terintegrasi, **677 test** pada HEAD 9c8c998, terverifikasi pada brief tahap ini: suite hijau via phpunit memory-limit dengan Docker hidup) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama (daftar penyesuaian fixture yang diizinkan dinyatakan eksplisit di Interfaces Task 7 dan Task 10).

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master 9c8c998, jangan ditebak ulang): `ScheduleCurveService::curveForRevision(int $rabRevisionId): Collection<int, ScheduleCurvePoint>` (`app/Domains/Engineering/Services/ScheduleCurveService.php:323`, tanpa aktor, urut `curve_date`; model titik fillable `curve_date`, `daily_weight_percent` decimal:6, `cumulative_weight_percent` decimal:6) dan `::generateForRevision(int $rabRevisionId, User $actor): Collection` (`:251`, Task 10 Tahap 2 — hanya dipakai fixture); `BudgetActualService::forProject(int $projectId, User $actor): array` dengan hasil `['project_id','currency_code','rab_revision_id','items','totals','overhead_amount']` dan `::forRabItem(RabItem, User): array`, `::overheadForProject(int, User): string` (`app/Domains/Finance/Services/BudgetActualService.php:79,138,158`; read-only, `withinReadScope`, `EXCHANGE_RATE_NOT_FOUND` fail-closed); `InvoiceService::receivedAmount(int $invoiceId): string` (`InvoiceService.php:457`) dan `::outstandingByCurrency(int $projectId): array` (`:480`, hanya berstatus `Approved`, Σ `net_amount` − received per mata uang invoice, key terurut); `PayableService::outstandingByCurrency(int $projectId, ?int $supplierId = null, ?int $subcontractorId = null): array` (`PayableService.php:253`, status `Open|PartiallyPaid`, sisa = `computedAmount()` − alokasi `payable_payment`); `ProgressEntryService::physicalPercent(int $rabItemId): string` (`ProgressEntryService.php:253`, `bcmul(bcdiv(cum, volume, 6), '100', 4)`) dan `::cumulativeApprovedVolume(int): string` (`:227`); kolom `ProgressEntry` fillable memuat `rab_item_id`, `opname_period_id` nullable, `progress_date`, `period_volume`/`cumulative_volume` decimal:4, `status` (`Draft|Submitted|Approved`), `approved_at`; `OpnamePeriod` fillable memuat `period_start`/`period_end` date, `status` (`Draft|Submitted|Approved|Rejected`), `approved_at`; `RabItem.weight_percent` decimal:4 (recalculate Tahap 2: `bcmul(bcdiv(computedAmount, total, 6), '100', 4)` + residual item terbesar, `RabRevisionService:798`); revisi `Approved` berjalan maksimal satu per proyek (pola `BudgetActualService`: `where status Approved orderByDesc approved_at, id first`); `Contract::currentValue(): string` (`Contract.php:102`, `value` + Σ amendment `Approved`, bcmath 2dp) dan `retention_release_schedule` cast array berisi list `{stage, percent, conditions}` (percent string desimal seperti `'2.00'` pada fixture Tahap 7, conditions list); `ContractGuarantee::guaranteeStatus(DateTimeImmutable $on): string` (`ContractGuarantee.php:97`: `Expired` bila `$on > expires_on`, `ExpiringSoon` bila selisih 0–30 hari, selain itu `Active`; tipe `Performance|AdvancePayment|Maintenance|Bid|Other`) dan relasi `Contract::guarantees(): HasMany`, `Contract.project_id`; `ApprovalRequest` fillable memuat `company_id`, `branch_id`, `subject_type`, `subject_id`, `subject_key`, `submitted_by`, `status` (`Pending|Approved|Rejected`), `submitted_at` datetime (**tidak ada kolom SLA/`due_at`/`requested_at` sama sekali** — terverifikasi grep Approvals: tidak ada field SLA); `ApprovalStep` fillable memuat `step_order`, `role_name`, `status`, `acted_at` (tidak ada due date per step); `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest` (`ApprovalService.php:64`; guard `APPROVAL_ALREADY_PENDING` memeriksa request `Pending` pasangan subjek di dalam transaksi di `:90-98` — titik hardening Task 8), `::approve`/`::reject`/`::currentStep`/`::isApproved`; `ApprovalConfigService::resolveSteps(string, int, ?int): array`; subjek approval existing yang terverifikasi: `RabRevision` (`rab_revision`), `MaterialApproval` (`material_approval`, fillable memuat `project_id`), `OpnamePeriod` (`opname_period`), `Invoice` (`invoice`), `DocumentAttachment` (shop drawing & lampiran generik — pola `ShopDrawingService::submitForApproval` memanggil `approvalService->submit(DocumentAttachment::class, $attachmentId, 'shop_drawing', $actorId)` di `ShopDrawingService.php:179`); `Project` konstanta `STATUS_DRAFT|ACTIVE|CLOSED` saja (**tidak ada** `STATUS_COMPLETED` pada proyek), `ProjectService::close(int $projectId, User $actor): Project` (`ProjectService.php:215`, dari `Draft|Active`; `::activate` di `:198`), `ProjectPolicy::close` ada, aksi close `ProjectResource:313` memanggil service yang sama; `Contract` konstanta `STATUS_DRAFT|ACTIVE|COMPLETED|TERMINATED` (berbeda entitas — jangan tertukar); `FinancialTransactionService::releaseRetention(array $data, User $actor): FinancialTransaction` (`FinancialTransactionService.php:724`; plafon = Σ `Invoice.retention_amount` berstatus `Approved|Paid` − Σ `amount_project_currency` pelepasan sebelumnya dalam mata uang proyek; kategori `retention_release`; tahap sudah divalidasi terhadap jadwal bila jadwal tidak kosong — persen jadwal **tidak** dipakai hari ini) dan kategori kas lengkap (`termin_receipt`, `payable_payment`, `payroll_payment`, `retention_release`, `direct_cost`, `overhead`, `other_income`, `other_expense`); `Invoice` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|PAID|CANCELLED` dan `BINDING_STATUSES` (**tidak ada `due_date`**); `Payable` konstanta `STATUS_OPEN|PARTIALLY_PAID|PAID`; `PayrollEntry` konstanta `STATUS_OPEN|PARTIALLY_PAID|PAID`; `NonConformance` konstanta `STATUS_OPEN|CLOSED`, fillable memuat `project_id`, `status`, dan service publik existing `hasOpenForEntry(ProgressEntry $entry): bool` (`NonConformanceService.php:241` — pola untuk method proyek baru Task 7); `DocumentAttachment::TYPES` 13 nilai (model `DocumentAttachment.php:34-46` memuat `'signed_minutes'`, `'other'`, dst.), `GATE_STATUSES = [Submitted, Approved]`, fillable memuat `project_id`, `meta` array, `title`; `DocumentAttachmentService::storeFile(UploadedFile, int): string` (`:72`, kunci `documents/{companyId}/{YYYY}/{MM}/{uuid}.{ext}`), `::attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment` (`:106`), `::submit(int $attachmentId, int $actorId)` (`:215`), `::usableForGate(string $attachableType, int $attachableId, string $type): bool` (`:377`), `::satisfiesGate(DocumentAttachment): bool` (`:367`); `PeriodLockService::ensureOpen(...)` (`PeriodLockService.php:45`); `AssertsProjectNotClosed::assertProjectNotClosed(Project): void` (`AssertsProjectNotClosed.php:24`); `ChecksCompanyBranch::withinScope`/`::withinReadScope`; `User` memakai `HasRoles` + `Notifiable` spatie, fillable memuat `name, email, password, company_id, branch_id, is_active` (**tidak ada kolom telepon** — terverifikasi); panel Filament existing mendaftarkan `Dashboard::class` + `BudgetActualPage` sebagai pages dan `AccountWidget`/`FilamentInfoWidget` sebagai widgets di `AdminPanelProvider` (registrasi eksplisit, `discoverWidgets` hanya `App\Filament\Widgets`); command existing terdaftar di `PlatformServiceProvider.php:221` `$this->commands([BackupCommand::class, RestoreTestCommand::class])`; pola backup/restore yang dikonsumsi kriteria §12 sudah ada dan **tidak diubah** task ini: `BackupService::run(): string` / `::restoreToTestDatabase(string): array` (`BackupService.php:41,80`), command `platform:backup`/`platform:restore-test`, dan bukti existing `tests/Feature/Platform/BackupRestoreTest.php` (skip eksplisit bila prasyarat pg_dump/psql/openssl/DB hilang — pola skip yang ditiru Task 10). **Tidak ada** domain `Reports`/`Notifications`, model `NotificationLog`/`ProjectHandover`, konfigurasi SLA/jurnal, atau permission `reports.*`/`notifications.*` sama sekali di master (terverifikasi grep `app/`, `config/`, `PermissionCatalog` 163) — semuanya lahir di plan ini. Indeks existing yang relevan diverifikasi: `financial_transactions (project_id, transaction_date)`, `invoices (project_id, status)` + `(project_id, invoice_date)`, `approval_requests (subject_type, subject_id)` + `(company_id, branch_id, status)`, `progress_entries (opname_period_id)` — indeks kurva/SLA/jaminan Task 10 adalah tambahan di atas ini.

### Task 1: Kurva-S aktual dan deviasi — service baca dan halaman proyek

**Files:**
- Create: `app/Domains/Reports/Services/SCurveService.php`, `app/Domains/Reports/Filament/Pages/SCurvePage.php`, `resources/views/filament/reports/s-curve.blade.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `reports.curve.view`), `app/Providers/Filament/AdminPanelProvider.php` (registrasi page)
- Test: `tests/Feature/Reports/SCurveTest.php` (baru)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; kurva rencana hanya dari `ScheduleCurveService::curveForRevision(int): Collection` existing (tanpa aktor — pengecualian C-06 dipertahankan, otorisasi di service ini); revisi `Approved` berjalan pola `BudgetActualService::forProject` (`orderByDesc approved_at, id`); biaya hanya dari `BudgetActualService::forProject(int, User): array` yang di-inject (tidak ada hitungan ulang ledger di domain ini); tanggal acuan selalu lewat parameter `?DateTimeImmutable $asOf = null` (null → hari ini `now()->toDateString()`).
- Produces:
  - `App\Domains\Reports\Services\SCurveService` (**read-only murni** — tidak pernah menulis model apa pun):
    ```php
    public function forProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array;
    ```
    Bentuk hasil dikunci: `['project_id' => int, 'currency_code' => string, 'rab_revision_id' => ?int, 'as_of' => string (Y-m-d), 'planned' => list<['curve_date' => string, 'daily_weight_percent' => string, 'cumulative_weight_percent' => string]>, 'actual' => list<['curve_date' => string, 'cumulative_weight_percent' => string]>, 'deviation' => ['as_of' => string, 'planned_cumulative_percent' => string, 'actual_cumulative_percent' => string, 'schedule_variance_percent' => string, 'cost_variance_amount' => string]]`.
    - `planned` = titik `curveForRevision(rab_revision_id)` apa adanya (urut `curve_date` existing; kosong bila revisi null atau kurva belum pernah di-generate). `planned_cumulative_percent` pada deviasi = kumulatif titik terakhir ber-`curve_date ≤ as_of` (atau `'0.0000'`), diskalakan `bcadd(..., '0', 4)`.
    - `actual` = satu titik per `period_end` berbeda dari entry `Approved` item revisi berjalan dengan `period_end ≤ as_of`, terurut naik; nilai titiknya = aktual proyek kumulatif pada tanggal itu persis Global Constraints (bcmath skala 4). `actual_cumulative_percent` pada deviasi = nilai titik tanggal terbesar `≤ as_of` (atau `'0.0000'` bila belum ada).
    - Implementasi wajib satu query entry untuk seluruh item revisi (join `opname_periods` untuk `period_end`, filter `progress_entries.status = Approved` dan `rab_item_id IN (item revisi)`, `withoutGlobalScopes` + `whereNull deleted_at` pola existing), pengelompokan per item/per tanggal di memori; dilarang query per item.
    - Proyek tidak ditemukan/terarsip → `ModelNotFoundException`; aktor di luar `withinReadScope` → `AuthorizationException` (pola `BudgetActualService`). Proyek `Closed` tetap terbaca sebagai histori (tidak ada pemeriksaan Closed/periode). Rate hilang pada komponen budget-actual biaya → `EXCHANGE_RATE_NOT_FOUND` dari service pemilik diteruskan apa adanya (fail-closed).
  - Halaman `App\Domains\Finance\Filament\Pages\BudgetActualPage` tidak diubah; halaman baru `App\Domains\Reports\Filament\Pages\SCurvePage` (`extends Page`, `protected static ?string $slug = 'kurva-s'`, view di atas): `canAccess()` mensyaratkan `reports.curve.view`; form pilih proyek (opsi = proyek dalam `withinReadScope` aktor termasuk `Closed`, pola `BudgetActualPage::projectOptions`) menampilkan tabel titik (tanggal, rencana kumulatif, aktual kumulatif, selisih pada tanggal yang sama bila ada) dan ringkasan deviasi; tanpa proyek terpilih menampilkan petunjuk pemilihan; kegagalan baca menampilkan petunjuk lagi (pola BudgetActualPage). Tidak ada tulis, tidak ada grafik library baru (tabel Blade cukup — garis kurva bukan kriteria §12).

- [ ] **Step 1: Tulis failing test**

```php
public function test_actual_curve_counts_only_approved_entries_of_current_revision_at_as_of(): void
{
    // Review Focus 2. Revisi Approved berjalan: Item A volume 100.0000, bobot 40.0000;
    // Item B volume 100.0000, bobot 60.0000 (amount fixture menghasilkan bobot itu via recalculate).
    // Opname 1 (period_end 2026-03-31) Approved: A 50.0000 -> fisik A 50.0000% -> kontribusi 20.0000.
    // Opname 2 (period_end 2026-04-30) Approved: B 20.0000 -> kontribusi 12.0000; kumulatif April = 32.0000.
    // Entry Draft A 50.0000 dan entry Approved revisi Superseded A 100.0000 TIDAK terhitung.
    $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));

    $this->assertSame('32.0000', $result['deviation']['actual_cumulative_percent']);
    $this->assertSame(['2026-03-31', '2026-04-30'], array_column($result['actual'], 'curve_date'));
}

public function test_cost_variance_matches_budget_actual_totals(): void
{
    // Review Focus 1: cost_variance_amount deviasi HARUS sama persis dengan
    // BudgetActualService::forProject()['totals']['variance_amount'] pada fixture yang sama.
    $deviation = app(SCurveService::class)->forProject($project->id, $actor);
    $budgetActual = app(BudgetActualService::class)->forProject($project->id, $actor);

    $this->assertSame($budgetActual['totals']['variance_amount'], $deviation['deviation']['cost_variance_amount']);
}
```

Tambahan wajib di file yang sama: `test_schedule_variance_is_actual_minus_planned_at_as_of` (kurva rencana snapshot pada 2026-04-30 kumulatif `50.000000` → planned `'50.0000'`, actual `'32.0000'`, variance `'-18.0000'`), `test_for_project_without_approved_revision_returns_empty_curves_and_zero_deviation` (`rab_revision_id` null, planned/actual `[]`, seluruh deviasi `'0.0000'`/`'0.00'`), `test_as_of_before_first_actual_point_has_zero_actual` (acuan 2026-03-01 → actual `'0.0000'` walau planned sudah berjalan), `test_closed_project_readable_and_out_of_scope_actor_rejected`, dan test halaman (berpermission membuka slug `kurva-s` HTTP 200; tanpa permission ditolak).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=SCurveTest`
Expected: FAIL — `SCurveService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat service baca persis Interfaces (satu query entry + pengelompokan memori, planned dari `curveForRevision`, biaya dari `BudgetActualService` yang di-inject), halaman Filament baca + Blade-nya, permission katalog, dan registrasi page di panel provider. Tidak ada migrasi/model baru dan tidak ada tulisan domain lain.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=SCurveTest`
Run: `php artisan test --filter=BudgetActualTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Reports app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php \
  resources/views/filament/reports/s-curve.blade.php \
  tests/Feature/Reports/SCurveTest.php
git commit -m "feat: kurva-s aktual dan deviasi jadwal biaya per proyek"
```

### Task 2: Dashboard direksi — kartu ringkasan dan tabel proyek perlu perhatian

**Files:**
- Create: `app/Domains/Reports/Services/DashboardService.php`, `app/Domains/Reports/Filament/Widgets/DashboardStatsWidget.php`, `app/Domains/Reports/Filament/Widgets/AttentionProjectsWidget.php`, Blade kedua widget di `resources/views/filament/reports/widgets/{dashboard-stats,attention-projects}.blade.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `reports.dashboard.view`), `app/Providers/Filament/AdminPanelProvider.php` (registrasi kedua widget pada daftar `widgets([...])` eksplisit existing)
- Test: `tests/Feature/Reports/DashboardTest.php` (baru)

**Interfaces:**
- Consumes: hasil Task 1 (`SCurveService::forProject` per proyek untuk deviasi perhatian — boleh dipanggil per proyek aktif terbaca; agregat uang utama **tidak** me-loop service per-invoice existing, lihat Produces); definisi outstanding pemilik yang harus dipertahankan persis: piutang = `InvoiceService::outstandingByCurrency` semantik (hanya `Approved`, `net_amount − Σ allocation_amount termin_receipt`), hutang = `PayableService::outstandingByCurrency` semantik (status `Open|PartiallyPaid`, `computedAmount() − Σ allocation_amount payable_payment`); `Contract::currentValue()` per kontrak proyek aktif; `FinancialTransaction` agregat `amount_project_currency`.
- Produces:
  - `App\Domains\Reports\Services\DashboardService` (**read-only murni**):
    ```php
    public function summary(User $actor, ?DateTimeImmutable $asOf = null): array;
    public function attentionProjects(User $actor, ?DateTimeImmutable $asOf = null): array;
    ```
    Bentuk hasil dikunci:
    - `summary` mengembalikan `['as_of' => string (Y-m-d), 'active_project_count' => int, 'contract_value_by_currency' => array<string,string>, 'cash_in_current_month_by_currency' => array<string,string>, 'receivable_by_currency' => array<string,string>, 'payable_by_currency' => array<string,string>, 'pending_approval_count' => int]`. Populasi proyek = proyek **terbaca aktor** (platform `company_id` null → semua; selain itu se-company dengan semantik lenient: `branch_id` null atau sama dengan cabang aktor; aktor tanpa cabang → semua cabang se-company) berstatus `Active`. `contract_value_by_currency` = Σ `currentValue()` kontrak proyek-proyek itu dikelompokkan `contract.currency_code` teratas (bcadd 2dp, key terurut). `cash_in_current_month_by_currency` = Σ `amount_project_currency` transaksi `direction='in'` pada bulan `asOf` dikelompokkan **mata uang proyek** pemilik transaksi. `receivable_by_currency`/`payable_by_currency` = gabungan bcadd hasil semantik pemilik di atas dikelompokkan mata uang kewajiban (`currency_code` barisnya; piutang selalu mata uang proyek per konstruksi Tahap 7). `pending_approval_count` = count `ApprovalRequest` status `Pending` dalam scope baca aktor (company sama; platform → semua; cabang lenient seperti populasi proyek) — dihitung sekali pada tabelnya sendiri, bukan per proyek.
    - Agregat piutang/hutang/kas wajib dihitung dengan query berkelompok (select mata uang + jumlah dengan subquery alokasi `FinancialTransaction` per target, `withoutGlobalScopes`, `whereNull deleted_at` pada entitas yang ber-soft-delete) — **bukan** loop `receivedAmount`/`paidAmount` per baris. Task 2 mem-pin kesepadanan: hasil agregat dashboard pada fixture harus sama persis dengan penggabungan manual `InvoiceService::outstandingByCurrency($projectId)` / `PayableService::outstandingByCurrency($projectId)` seluruh proyek populasi (service pemilik tetap sumber kebenaran semantik; dashboard hanya mengagregatkannya tanpa N+1 query). Sisa per baris yang ≤ 0 (seharusnya mustahil oleh plafon Tahap 7) tidak pernah menyumbang negatif: perlakukan sebagai 0 seperti guard existing payable (`bccomp <= 0` skip).
    - `attentionProjects` mengembalikan satu baris per proyek populasi terurut `schedule_variance_percent` naik (paling tertinggal dulu; `null` paling akhir), lalu `project_code` naik: `['project_id' => int, 'project_code' => string, 'project_name' => string, 'currency_code' => string, 'schedule_variance_percent' => ?string, 'cost_variance_amount' => string, 'actual_cumulative_percent' => string, 'last_invoice_number' => ?string, 'last_invoice_date' => ?string, 'pending_approval_count' => int]`. `schedule_variance_percent`/`actual_*`/`cost_variance_amount` dari `SCurveService::forProject($projectId, $actor, $asOf)` (**`null` khusus variance bila `rab_revision_id` null** — proyek tanpa revisi berjalan bukan “deviasi nol”, ia tidak punya baseline; di UI tampilkan “—”); termin terakhir = invoice `Approved|Paid` proyek itu urut `invoice_date` desc, `id` desc pertama (`number` boleh null pada `Approved` hanya bila belum submit — tidak mungkin; tetap nullable di tipe). `pending_approval_count` per proyek dihitung dari request `Pending` dalam scope aktor dengan resolusi proyek subjek per tipe yang terverifikasi di prasyarat Tasks — `RabRevision→project_id`, `Invoice→project_id`, `OpnamePeriod→project_id`, `MaterialApproval→project_id`, `DocumentAttachment→project_id` (null → tidak terhitung ke proyek mana pun, tetap terhitung di kartu global) — dimuat berkelompok per tipe (`whereIn` id subjek per tipe, bukan query per request); tipe subjek tak dikenal diabaikan untuk tabel per proyek.
  - Kedua widget (`extends Filament\Widgets\Widget`, view Blade masing-masing): `canView()` mensyaratkan `reports.dashboard.view` pada user terautentikasi; stats menampilkan keenam kartu dari `summary(auth user)` (per mata uang ditampilkan sebagai baris `IDR …` dst. — tidak pernah menjumlah lintas mata uang); attention menampilkan tabel `attentionProjects(auth user)`. Widget tidak menulis apa pun dan tidak menerima angka dari form.
  - `asOf` null → hari ini; widget memakai default tanpa parameter.

- [ ] **Step 1: Tulis failing test**

```php
public function test_dashboard_totals_match_owner_service_outstanding(): void
{
    // Review Focus 1. Dua proyek Active terbaca + satu proyek Closed + satu proyek company lain.
    // Invoice Approved A net 10000000.00 received 4000000.00 -> piutang proyek A 6000000.00.
    // Payable Open B 7500000.00 - alokasi 2500000.00 -> hutang 5000000.00.
    // Assert: summary()['receivable_by_currency']['IDR'] === gabungan manual
    // InvoiceService::outstandingByCurrency(A)+...(B); payable serupa vs PayableService.
    // Proyek Closed/company lain tidak masuk populasi (count & totals membuktikannya).
}

public function test_summary_cards_are_derived_from_operational_rows(): void
{
    // Kas masuk bulan asOf (amount_project_currency) hanya dari transaksi real bulan itu;
    // nilai kontrak = currentValue termasuk amendment Approved; pending count dari ApprovalRequest Pending terbaca.
}
```

Tambahan wajib di file yang sama: `test_attention_projects_sorted_worst_schedule_variance_first_with_last_invoice_and_pending_counts` (proyek varian −18.0000 sebelum −2.0000 sebelum tanpa-revisi `null`; termin terakhir dan hitungan pending per proyek cocok fixture), `test_multi_currency_totals_are_grouped_never_summed_across_currencies` (proyek USD + IDR terpisah per kunci), `test_dashboard_scoped_to_actor_company_and_branch_lenient` (aktor cabang B melihat proyek branch B + level-company se-company, tidak melihat branch A/company lain; aktor platform melihat semua), dan test widget (user berpermission melihat kedua widget pada dashboard `canView` true; tanpa permission false).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DashboardTest`
Expected: FAIL — `DashboardService`/widget belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat service agregat berkelompok + resolusi pending per tipe berkelompok (pola Interfaces), kedua Blade widget, permission katalog, dan registrasi eksplisit widget di panel provider. Tidak ada migrasi/model baru; tidak ada pemanggilan service outstanding per baris di jalur agregat (hanya di test sebagai pembanding).

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DashboardTest`
Run: `php artisan test --filter=SCurveTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Reports app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php \
  resources/views/filament/reports \
  tests/Feature/Reports/DashboardTest.php
git commit -m "feat: dashboard direksi turunan data operasional read-only"
```

### Task 3: Laporan owner — service, halaman, dan PDF resmi

**Files:**
- Create: `app/Domains/Reports/Services/OwnerReportService.php`, `app/Domains/Reports/Filament/Pages/OwnerReportPage.php`, `resources/views/filament/reports/owner-report.blade.php`, `resources/views/filament/reports/owner-report-pdf.blade.php`
- Modify: `composer.json` + `composer.lock` (`composer require barryvdh/laravel-dompdf:^3.1` — dependensi baru tahap ini, dikunci di lock), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `reports.owner-report.view`), `app/Providers/Filament/AdminPanelProvider.php` (registrasi page)
- Test: `tests/Feature/Reports/OwnerReportTest.php` (baru)

**Interfaces:**
- Consumes: `SCurveService::forProject` (Task 1: `physical/actual/planned/variance` + `cost_variance_amount`), `BudgetActualService::forProject` (Task 1 Tahap 7: `totals`), `InvoiceService::receivedAmount(int): string` existing, `Invoice` berstatus `Approved|Paid`, `FinancialTransaction` kategori `retention_release`; DomPDF facade `Barryvdh\DomPDF\Facade\Pdf` (transitif `dompdf/dompdf:^3.0` dari lock).
- Produces:
  - `App\Domains\Reports\Services\OwnerReportService` (**read-only murni**):
    ```php
    public function forProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array;
    public function pdfForProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): string;
    ```
    Bentuk `forProject` dikunci: `['project_id','project_code','project_name','client_name' => ?string,'currency_code','as_of','rab_revision_id' => ?int,'actual_cumulative_percent','planned_cumulative_percent','schedule_variance_percent' => ?string,'cost_variance_amount','budget_actual_totals' => array (totals BudgetActual apa adanya),'invoices' => list<['invoice_number' => ?string,'invoice_date' => string,'status' => string,'gross_amount','retention_amount','net_amount','received_amount']>,'termin_received_total' => string,'retention_held_amount' => string,'retention_released_amount' => string,'retention_outstanding_amount' => string]`. Semua uang string 2dp mata uang proyek (invoice selalu mata uang proyek per konstruksi Tahap 7). `invoices` hanya `Approved|Paid` dengan `invoice_date ≤ asOf`, urut `invoice_date,id`; `received_amount` per invoice dari `InvoiceService::receivedAmount`; `termin_received_total` = Σ received seluruh baris itu. Retensi: `held` = Σ `retention_amount` baris `invoices` itu (definisi tertahan Tahap 7 persis: hanya `Approved|Paid`); `released` = Σ `amount_project_currency` transaksi `retention_release` proyek dengan `transaction_date ≤ asOf`; `outstanding = held − released` (bcsub 2dp; tidak pernah negatif pada data sah oleh plafon Tahap 7 — bila data cacat menghasilkan negatif, tampilkan apa adanya, jangan di-clamp diam-diam). `schedule_variance_percent` `null` bila `rab_revision_id` null (mengikuti Task 2). Scope/Closed/order error mengikuti `SCurveService` (service ini memanggilnya lebih dulu sehingga satu gerbang baca).
    - `pdfForProject` mengembalikan **string biner PDF** dari `Pdf::loadView('filament.reports.owner-report-pdf', ['report' => $this->forProject(...)])->output()` — tidak menulis file, tidak mengalokasi nomor; kegagalan rate pada budget-actual diteruskan dari `forProject` sebelum render (PDF tidak pernah lahir dari angka parsial).
  - Halaman `OwnerReportPage` (slug `'laporan-owner'`): form pilih proyek + aksi `unduh_pdf` yang mengembalikan `response()->streamDownload` atas `pdfForProject` dengan nama `laporan-owner-{code}-{as_of}.pdf`; badan halaman menampilkan array `forProject` yang sama (satu sumber — PDF dan halaman tidak pernah berbeda rumus). `canAccess()` mensyaratkan `reports.owner-report.view`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_owner_report_sums_termin_received_and_retention_outstanding(): void
{
    // Fixture: invoice Paid gross 20000000.00 retensi 1000000.00 net 19000000.00 diterima penuh;
    // invoice Approved gross 10000000.00 retensi 500000.00 net 9500000.00 diterima 4000000.00.
    // Pelepasan retensi tercat 600000.00 s.d. asOf (+ 9000000.00 sesudah asOf tidak terhitung).
    $report = app(OwnerReportService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-05-31'));

    $this->assertSame('23000000.00', $report['termin_received_total']); // 19000000.00 + 4000000.00
    $this->assertSame('1500000.00', $report['retention_held_amount']);
    $this->assertSame('600000.00', $report['retention_released_amount']);
    $this->assertSame('900000.00', $report['retention_outstanding_amount']);
}

public function test_owner_report_pdf_is_binary_pdf_with_project_header(): void
{
    $pdf = app(OwnerReportService::class)->pdfForProject($project->id, $actor);
    $this->assertStringStartsWith('%PDF', $pdf);
}
```

Tambahan wajib di file yang sama: `test_owner_report_excludes_draft_submitted_rejected_cancelled_invoices` (hanya `Approved|Paid` masuk daftar/retensi), `test_cross_scope_actor_rejected_and_closed_project_readable`, test halaman (permission membuka slug + aktor tanpa permission ditolak).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=OwnerReportTest`
Expected: FAIL — service/page/PDF belum ada (dan DomPDF belum terpasang).

- [ ] **Step 3: Implementasi minimal**

Pasang `barryvdh/laravel-dompdf:^3.1` (commit `composer.json`+lock pada task ini), buat service + halaman + kedua Blade, permission katalog, registrasi page. Verifikasi hasil resolusi: `composer.lock` memuat `barryvdh/laravel-dompdf` versi 3.1.x dan `dompdf/dompdf` 3.x, dan `php artisan test --filter=OwnerReportTest` lulus di php ^8.2 (bila resolusi gagal, berhenti dan laporkan — jangan naik ke 4.x/platform override).

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=OwnerReportTest`
Run: `php artisan test --filter=DashboardTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Reports app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php composer.json composer.lock \
  resources/views/filament/reports \
  tests/Feature/Reports/OwnerReportTest.php
git commit -m "feat: laporan owner sebagai halaman dan pdf turunan termin retensi"
```

### Task 4: Ekspor Excel dan PDF register kunci — kas, termin, hutang, budget-actual, data kurva

**Files:**
- Create: `app/Domains/Reports/Services/ReportExportService.php`, `app/Domains/Reports/Exports/{FinancialTransaction,Invoice,Payable,BudgetActual,Curve}Export.php`, `resources/views/filament/reports/export-pdf.blade.php` (tabel generik semua register PDF)
- Modify: `composer.json` + `composer.lock` (`composer require maatwebsite/excel:^3.1` — 4.x ditolak, lihat Tech Stack), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `reports.exports.create`), aksi unduh pada `app/Domains/Finance/Filament/Resources/FinancialTransactionResource.php`, `app/Domains/Finance/Filament/Resources/InvoiceResource.php`, `app/Domains/Procurement/Filament/Resources/PayableResource.php`, `app/Domains/Finance/Filament/Pages/BudgetActualPage.php` (existing), `app/Domains/Reports/Filament/Pages/SCurvePage.php` (Task 1)
- Test: `tests/Feature/Reports/ReportExportTest.php` (baru)

**Interfaces:**
- Consumes: baris sumber existing — `FinancialTransaction` (proyek, `transaction_date`, `direction`, `category`, `amount`, `currency_code`, `amount_project_currency`, `reference`, `counterparty_name`, `notes`), `Invoice`/`InvoiceLine` tidak diekspor per baris item pada task ini (register header termin), `Payable` (`computedAmount()`, status, pihak supplier/subkon), `BudgetActualService::forProject` (Task 8 Tahap 7, ber-`User $actor`), `SCurveService::forProject` (Task 1); Maatwebsite Excel 3.1 (`Maatwebsite\Excel\Facades\Excel`, concerns `FromCollection`/`WithHeadings`).
- Produces:
  - `App\Domains\Reports\Services\ReportExportService` (**read-only murni**, semua method mengembalikan `list<array<string,string>>` baris asosiatif berkunci persis heading ekspornya — export class adalah pembungkus tipis yang memetakan baris itu ke koleksi):
    ```php
    public function transactionRows(User $actor, ?int $projectId = null, ?string $dateFrom = null, ?string $dateTo = null): array;
    public function invoiceRows(User $actor, ?int $projectId = null): array;
    public function payableRows(User $actor, ?int $projectId = null): array;
    public function budgetActualRows(int $projectId, User $actor): array;
    public function curveRows(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array;
    ```
    Kunci baris dikunci:
    - Transaksi: `tanggal, kode_proyek, arah, kategori, nominal, mata_uang, nominal_mata_uang_proyek, mata_uang_proyek, referensi, lawan_transaksi, rab_item_code, keterangan` — urut `transaction_date, id`; filter proyek=null → seluruh proyek terbaca aktor; rentang tanggal wajib ketat `Y-m-d` dan `from ≤ to` bila keduanya terisi, selain itu `ValidationException` per field (`date_from`/`date_to`). `rab_item_code` = `code` item tertaut atau `''`; teks nullable → `''`.
    - Termin: `nomor, tanggal, kode_proyek, status, gross, retensi, neto, diterima, sisa, mata_uang` untuk invoice **semua status** (register menampilkan histori apa adanya; `diterima` dari `InvoiceService::receivedAmount`, `sisa = net − diterima` untuk `Approved|Paid` selain itu `sisa` = neto penuh belum tertagih hanya untuk `Approved`, status lain `''` — executor mengikuti definisi ini persis dan mem-pin di test); urut `invoice_date, id`.
    - Hutang: `nomor_po, tanggal, kode_proyek, pihak, jenis_pihak, nominal, mata_uang, status, sisa` — `sisa` hanya untuk `Open|PartiallyPaid` (Σ computed − alokasi `payable_payment` per payable, bcmath), selain itu `'0.00'`; `jenis_pihak` = `supplier|subcontractor|''`.
    - Budget-actual: baris `BudgetActualService::forProject` apa adanya per item (`rab_code, rab_name, budget_amount, material_actual_amount, subcontractor_actual_amount, payroll_actual_amount, direct_cash_amount, actual_amount, variance_amount`) + baris penutup `TOTAL` kode `''` dari `totals` + baris `OVERHEAD` dari `overhead_amount` — semuanya string 2dp mata uang proyek.
    - Kurva: baris gabungan `curve_date, cumulative_weight_percent_rencana, cumulative_weight_percent_aktual` atas **union tanggal** planned+actual terurut (tanggal hanya di satu sisi → sisi lain `''`); deviasi tidak ikut sebagai kolom (sumbernya Task 1).
    - Scope: proyek eksplisit di luar `withinReadScope` → `AuthorizationException`; proyek null → hanya proyek terbaca aktor (pola populasi Task 2). `budgetActualRows`/`curveRows` melempar dari service pemilik apa adanya (termasuk `EXCHANGE_RATE_NOT_FOUND`).
  - Lima export class `implements FromCollection, WithHeadings` (Maatwebsite 3.1) dengan constructor menerima `Collection` baris dari service dan `headings()` persis urutan kunci di atas (judul kapital manusiawi bebas — yang dikunci adalah **urutan kolom dan isi barisnya**, heading dibaca test sebagai baris pertama hasil baca-balik).
  - Varian PDF setiap register dari baris yang **sama**: `ReportExportService::pdfForRows(string $title, array $rows): string` merender `export-pdf.blade.php` (judul + tabel heading dari kunci baris pertama, sel kosong untuk nilai `''`) lewat DomPDF Task 3 dan mengembalikan string biner — tidak ada hitungan/PDF kedua yang berbeda sumber dari baris Excel-nya.
  - Aksi Filament `ekspor_excel` dan `ekspor_pdf` (label “Ekspor Excel”/“Ekspor PDF”) pada ketiga resource + kedua tombol pada kedua halaman: visible bila user dapat `reports.exports.create`; aksi memanggil service lalu `Excel::download($export, '<nama>-{Ymd}.xlsx')` atau `streamDownload` atas `pdfForRows` sebagai `<nama>-{Ymd}.pdf` — nama file: `kas`, `termin`, `hutang`, `budget-actual-{kode}`, `kurva-{kode}`. Aksi tidak pernah menulis model.
  - Permission baru hanya `reports.exports.create`; aksi tidak memakai permission `update` resource (ekspor adalah baca turunan — dinyatakan eksplisit agar tidak menyamar sebagai mutasi).

- [ ] **Step 1: Tulis failing test**

```php
public function test_transaction_export_contains_fixture_cash_row(): void
{
    // Kas manual direct_cost 200000.00 IDR proyek fixture tertanggal 2026-05-10 terdaftar.
    $rows = app(ReportExportService::class)->transactionRows($actor, $project->id, '2026-05-01', '2026-05-31');

    $this->assertSame('200000.00', $rows[0]['nominal']);
    $this->assertSame('direct_cost', $rows[0]['kategori']);

    // Baca-balik Excel: simpan export ke disk test lalu baca berkas yang sama.
    Excel::store(new FinancialTransactionExport(collect($rows)), 'exports/test-kas.xlsx', 'local');
    $sheet = Excel::toArray('exports/test-kas.xlsx', 'local');
    $this->assertSame('200000.00', (string) $sheet[0][1][4]); // baris data pertama, kolom nominal (indeks mengikuti urutan heading Interfaces)
}
```

Bentuk baca-balik yang benar di Step 1 mengikuti API 3.1 (`Excel::toArray($file, $disk)` atas berkas yang baru disimpan) — bukan mock facade; test wajib membuktikan berkas hasil benar-benar memuat baris fixture. Tambahan wajib di file yang sama: `test_invoice_and_payable_exports_carry_received_and_remaining_semantics` (sisa termin/hutang cocok `receivedAmount`/alokasi pemilik), `test_budget_actual_export_rows_match_service_totals`, `test_curve_export_unions_planned_and_actual_dates`, `test_export_rows_respect_actor_read_scope` (proyek company lain tidak muncul pada filter null; proyek eksplisit lintas scope → `AuthorizationException`), `test_transaction_export_rejects_inverted_date_range` (`ValidationException` field `date_to`), `test_register_pdf_is_binary_pdf_from_same_rows` (`pdfForRows` atas baris kas fixture berawalan `%PDF` dan — lewat isi baris yang sama — tidak ada jalur hitung kedua).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ReportExportTest`
Expected: FAIL — service/export/dependensi belum ada.

- [ ] **Step 3: Implementasi minimal**

Pasang `maatwebsite/excel:^3.1` (verifikasi lock: 3.1.x, php ^8.2 lolos tanpa platform override; **jangan** pasang 4.x), buat service + lima export class + Blade PDF generik + aksi-aksi Excel/PDF, permission katalog. Bila resolusi memaksa php ^8.3, berhenti dan laporkan sebagai blocker plan (jangan diam-diam ganti library).

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ReportExportTest`
Run: `php artisan test --filter=InvoicePaymentTest`
Run: `php artisan test --filter=PayablePaymentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Reports app/Domains/Finance/Filament app/Domains/Procurement/Filament/Resources/PayableResource.php \
  app/Domains/Master/Support/PermissionCatalog.php composer.json composer.lock \
  resources/views/filament/reports/export-pdf.blade.php \
  tests/Feature/Reports/ReportExportTest.php
git commit -m "feat: ekspor excel dan pdf register kas termin hutang budget dan kurva"
```

### Task 5: Fondasi notifikasi — `NotificationLog`, dispatcher email/WA swappable, dan scan SLA/jaminan

**Files:**
- Create: `app/Domains/Notifications/Models/NotificationLog.php`, `app/Domains/Notifications/Contracts/WhatsAppGateway.php`, `app/Domains/Notifications/Drivers/{HttpWhatsAppGateway,FakeWhatsAppGateway}.php`, `app/Domains/Notifications/Mail/{ApprovalSlaBreachedMail,GuaranteeExpiringMail}.php`, `app/Domains/Notifications/Services/{NotificationDispatcher,NotificationScanService}.php`, `app/Domains/Notifications/Filament/Resources/NotificationLogResource.php` (+ pages; hanya list/view), `app/Domains/Notifications/Console/ScanNotificationsCommand.php`, `config/manpro.php`, `database/factories/NotificationLogFactory.php`, migrasi tabel `notification_logs`, `resources/views/emails/notifications/{approval-sla-breached,guarantee-expiring}.blade.php` (template teks HTML sederhana kedua mailable)
- Modify: `config/services.php` (seksi `whatsapp`), `.env.example` (placeholder WA), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `notifications.notification-logs.view`), `app/Providers/Filament/AdminPanelProvider.php` (registrasi resource log), `app/Providers/PlatformServiceProvider.php` (binding `WhatsAppGateway` di `register` + satukan `ScanNotificationsCommand` ke `$this->commands([...])` existing di `:221`)
- Test: `tests/Feature/Notifications/{NotificationDispatcherTest,NotificationScanTest}.php` (baru)

**Interfaces:**
- Consumes: `ApprovalRequest` (`submitted_at`, `status Pending`, `company_id/branch_id`) + langkah berjalan dari `ApprovalService::currentStep(int): ?ApprovalStep` existing (`ApprovalService.php:274`) atau query steps `Pending` terurut `step_order` — executor memakai yang ada (method publik currentStep); `ContractGuarantee::guaranteeStatus(DateTimeImmutable): string` existing; `User` spatie `HasRoles` (penerima email SLA = user se-company ber-role `role_name` langkah berjalan, plus `submitted_by`); `Project.project_manager_id` penerima jaminan; Laravel `Mail`/`Http` facade existing. Tidak ada hook ke workflow approval/keuangan mana pun.
- Produces:
  - `App\Domains\Notifications\Models\NotificationLog` (`notification_logs`, **tanpa** `SoftDeletes`): `company_id` FK NOT NULL, `branch_id` nullable, `channel` (konstanta `CHANNEL_EMAIL='email'`, `CHANNEL_WHATSAPP='whatsapp'`), `type` string (kunci peristiwa: `'approval_sla_breached'`, `'guarantee_expiring_soon'`, `'guarantee_expired'` — konstanta pada model), `subject_type` nullable string / `subject_id` nullable int (morph), `recipient` string (email atau nomor telepon apa adanya sesuai kanal), `payload` json (konteks peristiwa bebas termasuk `expires_on` untuk jaminan), `status` (`'sent'|'failed'|'skipped'` — konstanta `STATUS_SENT|STATUS_FAILED|STATUS_SKIPPED`), `error_message` nullable (maks 255), `actor_id` nullable FK users (null = sistem/scan), `sent_at` nullable datetime. Relasi morph `subject()`, `company()`, `branch()`, `actor(): BelongsTo<User>` FK `actor_id`. Trait `HasCompanyBranch` + `HasAuditLog`. Indeks migrasi: `(status, type)`, `(subject_type, subject_id)` (untuk dedup scan), `(company_id, channel)`.
  - `App\Domains\Notifications\Contracts\WhatsAppGateway`:
    ```php
    public function send(string $to, string $message): void;
    ```
    - `HttpWhatsAppGateway`: membaca `config('services.whatsapp.base_url')`, `...token`, `...timeout` (default timeout 10) — base kosong → `DomainException('WHATSAPP_NOT_CONFIGURED')`; request `Http::withToken($token)->timeout($timeout)->acceptJson()->post(rtrim($base,'/').'/messages', ['to' => $to, 'message' => $message])`; respons non-2xx → `DomainException('WHATSAPP_SEND_FAILED')`; kegagalan transport (`ConnectionException`) diteruskan apa adanya sebagai `Throwable` untuk dicatat dispatcher.
    - `FakeWhatsAppGateway`: properti publik `array $sent` (list `['to','message']`), method `failNextWith(string $message)` menyiapkan kegagalan sekali berikutnya (`RuntimeException` pesan itu), `send` mencatatkannya hanya bila tidak gagal.
    - Binding di `PlatformServiceProvider::register`: `bind(WhatsAppGateway::class, fn () => config('services.whatsapp.driver') === 'fake' ? app(FakeWhatsAppGateway::class) : app(HttpWhatsAppGateway::class))` — test mengikat fake secara eksplisit lewat `app()->instance(WhatsAppGateway::class, $fake)` walau config default `http`.
  - `config/services.php` seksi baru: `'whatsapp' => ['driver' => env('WHATSAPP_DRIVER','http'), 'base_url' => env('WHATSAPP_BASE_URL',''), 'token' => env('WHATSAPP_TOKEN',''), 'timeout' => (int) env('WHATSAPP_TIMEOUT', 10)]`. `.env.example` tambahan persis placeholder: `WHATSAPP_DRIVER=http`, `WHATSAPP_BASE_URL=https://placeholder.invalid`, `WHATSAPP_TOKEN=placeholder-token`, `WHATSAPP_TIMEOUT=10`, `APPROVAL_SLA_HOURS=48`.
  - `config/manpro.php` baru: `return ['approval_sla_hours' => (int) env('APPROVAL_SLA_HOURS', 48), 'whatsapp_sla_phones' => []];` — `whatsapp_sla_phones` adalah peta opsional `role_name => nomor` (default kosong = scan tidak mengirim WA untuk SLA; jaminan tidak mempunyai peta telepon karena penerima WA-nya tidak terdefinisi dari data existing — kejujuran batas ini dinyatakan, bukan dikarang). Peta ini diisi operator lewat config publish/env-deployment, di test diisi runtime lewat `config([...])`.
  - Kedua mailable (`ShouldQueue`, view Blade teks di atas): `ApprovalSlaBreachedMail(ApprovalRequest $request, string $role)` subject `'Pengingat SLA approval'`; `GuaranteeExpiringMail(ContractGuarantee $guarantee, string $status)` subject `'Peringatan jaminan kontrak'`. Isi memuat nomor/kode konteks dari payload subjek (subject type/id + tanggal relevan) — tidak ada data keuangan.
  - `App\Domains\Notifications\Services\NotificationDispatcher`:
    ```php
    public function notifyEmail(string $type, string $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog;
    public function notifyWhatsApp(string $type, string $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog;
    public function notifyEmailToUser(string $type, User $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog; // = notifyEmail dengan recipient = $recipient->email; email kosong -> log skipped
    ```
    Semantik dikunci: tidak pernah melempar `Throwable` dari channel; sukses → log `sent` + `sent_at=now()`; gagal → log `failed` + `error_message` (potong 255 char); recipient kosong → log `skipped` tanpa memanggil channel. `company_id/branch_id` log diturunkan dari subjek bila subjek adalah `Model` berkolom itu (approval/jaminan), selain itu dari `actor` bila terisi se-company, selain itu `company_id` wajib diisi pemanggil lewat payload khusus `payload['company_id']` — pemanggil scan selalu punya company dari subjeknya. Pembuatan log **tidak** dibungkus transaksi pemanggil secara paksa (jalur normal scan-command, bukan hook transaksi bisnis).
  - `App\Domains\Notifications\Services\NotificationScanService`:
    ```php
    public function scanApprovalSla(DateTimeImmutable $asOf): array; // ['scanned','sent','skipped','failed']
    public function scanGuarantees(DateTimeImmutable $asOf): array;
    ```
    - SLA: request `Pending` dengan `submitted_at ≤ $asOf − approval_sla_hours jam` (CompanyContext global dilepas `withoutGlobalScopes` pola service existing; scan adalah pekerjaan sistem lintas-company dan log-nya per company subjek). Penerima email per request (unik): `submitted_by` + seluruh user aktif se-company ber-role `role_name` langkah `Pending` pertama. Untuk tiap penerima: bila sudah ada log `sent` `(type=approval_sla_breached, subject=request, channel=email, recipient)` → `skipped` (tidak menulis log baru); selain itu `notifyEmail` (gagal dicatat `failed`, scan lanjut). WA hanya untuk role yang ada di `config('manpro.whatsapp_sla_phones')`: penerima = nomor peta untuk role langkah berjalan, dedup sama per kanal.
    - Jaminan: `ContractGuarantee` dengan `expires_on ≤ asOf + 30 hari` (termasuk yang sudah lewat) dan `guaranteeStatus($asOf) !== 'Active'`; tipe = `guarantee_expired` bila `Expired` selain itu `guarantee_expiring_soon`. Penerima: `project_manager_id` proyek kontraknya (user aktif, email terisi) — PM kosong/nonaktif/email kosong → hitung `skipped` tanpa log channel (tetap tanpa log: tidak ada penerima sah untuk dicatat; dinyatakan di test). Dedup: log `sent` sama `(type, subject=guarantee, channel=email, recipient, payload.expires_on = expires_on guarantee saat ini)` — dibandingkan di PHP atas kandidat log subjek itu (payload bervariasi `expires_on` bila tanggal jaminan diperbarui, episode baru sah terkirim lagi).
    - Kedua scan mengembalikan hitungan dan tidak pernah melempar karena kegagalan per-penerima (dispatcher menelan channel; kegagalan query fatal tetap meledak sebagai bug, bukan ditelan).
  - `Console/ScanNotificationsCommand` signature `manpro:scan-notifications`, opsi `--as-of=` (format `Y-m-d H:i:s` ketat; kosong → `now()`), memanggil kedua scan, mencetak ketiga hitungan per scan, `return self::SUCCESS` selalu (kegagalan channel adalah data log, bukan kegagalan command).
  - `NotificationLogResource` read-only (list + view; tidak ada halaman create/edit, tidak ada aksi tulis) dengan policy lenient `withinReadScope` terhadap record; permission view baru saja.

- [ ] **Step 1: Tulis failing test**

```php
public function test_gateway_failure_is_logged_and_never_thrown(): void
{
    // Review Focus 3a. FakeWhatsAppGateway->failNextWith('gateway down');
    // notifyWhatsApp(...) mengembalikan NotificationLog berstatus failed, TIDAK melempar,
    // dan pesan tercatat. Pemanggil bisnis contoh (transaksi dummy) tetap commit.
}

public function test_second_scan_does_not_resend_sent_notification(): void
{
    // Review Focus 3b. Request Pending submitted_at 72 jam lalu (SLA test 48 jam),
    // role langkah 'Direksi' punya 1 user. Scan 1: sent=1. Scan 2 (asOf sama): sent=0, skipped>=1,
    // jumlah baris log sent tetap 1.
}
```

Tambahan wajib di `NotificationDispatcherTest`: `test_http_gateway_posts_to_configured_base_with_token` (`Http::fake` atas `https://placeholder.invalid/*`, config runtime base/token placeholder, assert URL `/messages`, header bearer token, payload `to/message`; respons 500 → dispatcher mencatat `failed`), `test_email_channel_uses_queued_mailable_and_fakes` (`Mail::fake`, `GuaranteeExpiringMail` terkirim ke PM, log `sent`), `test_empty_recipient_is_logged_skipped_without_channel_call`. Di `NotificationScanTest`: `test_sla_scan_ignores_recent_and_decided_requests`, `test_guarantee_scan_types_expiring_soon_and_expired_by_status` (expires asOf+30 → soon, asOf−1 → expired, asOf+31 tidak terscan), `test_guarantee_scan_skips_when_project_manager_missing`, `test_whatsapp_sla_sent_only_for_configured_role_phones`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=NotificationDispatcherTest`
Run: `php artisan test --filter=NotificationScanTest`
Expected: FAIL — domain/model/dispatcher/command belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat model+migrasi+factory, gateway interface + kedua driver + binding, kedua mailable + Blade, dispatcher (tidak pernah melempar), scan service (dedup persis Interfaces), command + registrasi, config `manpro.php`/`services.php`/`.env.example` placeholder saja, resource log read-only, policy, permission, registrasi panel + provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=NotificationDispatcherTest`
Run: `php artisan test --filter=NotificationScanTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS (ApprovalEngineTest membuktikan workflow approval existing tidak berubah oleh fondasi ini).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Notifications app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers config/manpro.php config/services.php .env.example \
  database/factories/NotificationLogFactory.php database/migrations \
  resources/views/emails \
  tests/Feature/Notifications
git commit -m "feat: fondasi notification log dispatcher email whatsapp modular dan scan sla jaminan"
```

### Task 6: Ekspor jurnal CSV akuntansi dari kas proyek

**Files:**
- Create: `app/Domains/Notifications/Services/AccountingExportService.php`, `config/accounting.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `notifications.accounting-exports.create`), aksi `ekspor_jurnal_csv` pada `app/Domains/Finance/Filament/Resources/FinancialTransactionResource.php` (resource yang dimodifikasi Task 4, aksi kedua pada resource yang sama)
- Test: `tests/Feature/Notifications/AccountingExportTest.php` (baru)

**Interfaces:**
- Consumes: `FinancialTransaction` existing (kolom `transaction_date, direction, category, amount_project_currency, currency_code (mata uang proyek turunannya via proyek), reference, counterparty_name, rab_item_id, notes, project_id`) dan kategori kanonis Tahap 7 delapan nilai; tidak ada model jurnal baru.
- Produces:
  - `config/accounting.php` baru dengan bentuk dikunci:
    ```php
    return ['journal_account_map' => [
        'termin_receipt'     => ['debit' => '1101', 'credit' => '4101'],
        'payable_payment'    => ['debit' => '2101', 'credit' => '1101'],
        'payroll_payment'    => ['debit' => '6101', 'credit' => '1101'],
        'retention_release'  => ['debit' => '2102', 'credit' => '1101'],
        'direct_cost'        => ['debit' => '5101', 'credit' => '1101'],
        'overhead'           => ['debit' => '5201', 'credit' => '1101'],
        'other_income'       => ['debit' => '1101', 'credit' => '4901'],
        'other_expense'      => ['debit' => '5901', 'credit' => '1101'],
    ]];
    ```
    Kode di atas adalah **default teks konfigurasi pilihan builder** (dapat di-remap operator lewat config deployment tanpa rombak kode) — bukan kunci blueprint dan bukan nomor akun perusahaan mana pun. Kategori di luar peta (config diedit operator) gagal sebelum baris pertama apa pun ditulis.
  - `App\Domains\Notifications\Services\AccountingExportService` (**read-only murni**):
    ```php
    public function journalRows(?int $projectId, string $dateFrom, string $dateTo, User $actor): array;
    public function journalCsv(?int $projectId, string $dateFrom, string $dateTo, User $actor): string;
    ```
    Baris jurnal dikunci: `['tanggal','kode_proyek','kategori','akun_debit','akun_kredit','debit_amount','credit_amount','mata_uang_proyek','referensi','lawan_transaksi','kode_rab_item','keterangan']` — satu baris per `FinancialTransaction` pada rentang (`transaction_date` antara, urut tanggal+id), `debit_amount = credit_amount = amount_project_currency` (baris jurnal seimbang sisi ganda dalam satu baris impor umum), akun dari peta per `category`. `dateFrom`/`dateTo` wajib dan ketat `Y-m-d`, `from ≤ to` (`ValidationException` per field). Proyek eksplisit di luar read scope → `AuthorizationException`; proyek null → seluruh proyek terbaca aktor. Kategori tanpa entri peta atau entri tanpa `debit`/`credit` terisi → `DomainException('ACCOUNTING_ACCOUNT_MAPPING_MISSING')` (diperiksa atas kategori yang benar-benar ada dalam rentang hasil, sebelum CSV dibangun).
    - `journalCsv` merender `journalRows` yang sama lewat `fputcsv` ke stream `php://temp` (header sama dengan kunci baris) dan mengembalikan string CSV; tidak menulis berkas/database.
  - Aksi resource `ekspor_jurnal_csv` pada `FinancialTransactionResource`: form rentang tanggal wajib + proyek opsional (opsi read-scope), visible hanya berpermission `notifications.accounting-exports.create`, mengembalikan `response()->streamDownload` isi `journalCsv` sebagai `text/csv` bernama `jurnal-{Ymd}.csv`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_journal_csv_matches_cash_rows_and_account_mapping(): void
{
    // Kas fixture: termin_receipt 19000000.00 (2026-05-10, proyek PRJ001) dan
    // payable_payment 5000000.00 (2026-05-11). Pecah journalCsv dengan str_getcsv per baris.
    $lines = array_map('str_getcsv', explode("\n", trim($csv)));

    $this->assertSame(['1101', '4101'], [$lines[1][3], $lines[1][4]]); // termin_receipt debit kas, kredit pendapatan
    $this->assertSame('19000000.00', $lines[1][5]);
    $this->assertSame('19000000.00', $lines[1][6]);
    $this->assertSame(['2101', '1101'], [$lines[2][3], $lines[2][4]]);
}
```

Tambahan wajib di file yang sama: `test_missing_account_mapping_fails_closed_without_partial_csv` (config runtime menghapus kategori `direct_cost` yang ada di rentang → `ACCOUNTING_ACCOUNT_MAPPING_MISSING`), `test_journal_respects_date_range_and_actor_scope` (di luar rentang/company lain tidak muncul; proyek eksplisit lintas scope → `AuthorizationException`), `test_journal_rejects_inverted_range`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=AccountingExportTest`
Expected: FAIL — service/config/aksi belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat config mapping persis Interfaces (delapan kategori), service rows+CSV, aksi resource, permission katalog. Tidak ada migrasi/model baru dan tidak ada impor apa pun.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=AccountingExportTest`
Run: `php artisan test --filter=ReportExportTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Notifications/Services/AccountingExportService.php config/accounting.php \
  app/Domains/Finance/Filament/Resources/FinancialTransactionResource.php \
  app/Domains/Master/Support/PermissionCatalog.php \
  tests/Feature/Notifications/AccountingExportTest.php
git commit -m "feat: ekspor jurnal csv akuntansi dari ledger kas dengan mapping konfigurasi"
```

### Task 7: Penutupan proyek PHO/FHO, as-built, tutup final, dan penegakan retensi per-tahap

**Files:**
- Create: `app/Domains/Contract/Models/ProjectHandover.php`, `app/Domains/Contract/Services/ProjectHandoverService.php`, `app/Domains/Contract/Policies/ProjectHandoverPolicy.php`, migrasi tabel `project_handovers`, `database/factories/ProjectHandoverFactory.php`
- Modify: `app/Domains/Contract/Models/Project.php` (relasi `handovers()`), `app/Domains/Contract/Filament/Resources/ProjectResource.php` (aksi `catat_pho`/`catat_fho`/`unggah_asbuilt`/`tutup_final`), `app/Domains/Quality/Services/NonConformanceService.php` (tambah `hasOpenForProject`), `app/Domains/Finance/Services/FinancialTransactionService.php` (`releaseRetention`: gate tahap baru), `app/Providers/Filament/AdminPanelProvider.php` (tidak ada resource baru — ProjectHandover tidak menjadi resource mandiri; policy di `PlatformServiceProvider`)
- Test: `tests/Feature/Contract/ProjectHandoverTest.php` (baru), `tests/Feature/Finance/RetentionStageGateTest.php` (baru), penyesuaian fixture `tests/Feature/Finance/RetentionReleaseTest.php` + `tests/Feature/Finance/TahapTujuhEndToEndTest.php` (seed serah terima — persis per Interfaces)

**Interfaces:**
- Consumes: `ProjectService::close(int, User): Project` existing (`ProjectService.php:215`); `DocumentAttachmentService::storeFile/attach/submit/usableForGate` existing (BA `signed_minutes` menempel `ProjectHandover`, as-built `other`+`meta.kind` menempel `Project`); `Contract.retention_release_schedule` list `{stage, percent, conditions}` + `Contract::currentValue(): string`; agregat tertahan existing di dalam `releaseRetention` (tidak diubah rumusnya); `NonConformance` status `Open`; pola audit manual satu baris domain (suppress observer) existing.
- Produces:
  - `App\Domains\Contract\Models\ProjectHandover` (`project_handovers`, `SoftDeletes`): `company_id`, `branch_id` nullable (dari proyek), `project_id` FK, `type` (konstanta `TYPE_PHO='PHO'`, `TYPE_FHO='FHO'`), `handover_date` date, `notes` nullable, `recorded_by` FK users. **Unique `(project_id, type)`** di migrasi. Relasi: `project()`, `recorder(): BelongsTo<User>` FK `recorded_by`, `attachments(): MorphMany<DocumentAttachment>` terfilter `type = 'signed_minutes'`. Trait `HasCompanyBranch` + `HasAuditLog`. Tidak ada kolom status.
  - `App\Domains\Quality\Services\NonConformanceService::hasOpenForProject(int $projectId): bool` — method baca publik tanpa aktor (pola `hasOpenForEntry` existing): ada `NonConformance` status `Open` ber-`project_id` itu dan tidak terarsip.
  - `App\Domains\Contract\Services\ProjectHandoverService` (aktor eksplisit, scope strict terhadap proyek pada mutasi):
    ```php
    public function recordPho(int $projectId, string $handoverDate, UploadedFile $signedMinutes, User $actor, ?string $notes = null): ProjectHandover;
    public function recordFho(int $projectId, string $handoverDate, UploadedFile $signedMinutes, User $actor, ?string $notes = null): ProjectHandover;
    public function attachAsBuilt(int $projectId, UploadedFile $file, string $title, User $actor): DocumentAttachment;
    public function hasRecorded(int $projectId, string $type, ?DateTimeImmutable $onOrBefore = null): bool;
    public function hasUsableMinutes(int $projectId, string $type): bool;
    public function finalClose(int $projectId, User $actor): Project;
    ```
    Urutan `recordPho`/`recordFho` dikunci (pola service bukti existing — semua validasi bisnis **sebelum** `storeFile`, tanpa objek yatim pada penolakan): (1) proyek ada/tidak terarsip (`ModelNotFoundException`); (2) `withinScope` strict aktor; (3) proyek tidak `Closed` (`PROJECT_CLOSED`); (4) proyek berstatus `Active` (selain itu `DomainException('HANDOVER_PROJECT_NOT_ACTIVE')`); (5) tanggal parse ketat `Y-m-d`; (6) belum ada catatan bertipe sama (`HANDOVER_ALREADY_RECORDED`); (7) khusus FHO: PHO sudah ada (`HANDOVER_PHO_REQUIRED`) dan `handover_date ≥ pho.handover_date` (`HANDOVER_DATE_BEFORE_PHO`), dan tidak ada NCR `Open` proyek (`HANDOVER_OPEN_NCR`). Lalu dalam `runWith` scope proyek: `storeFile` → buat baris handover tertekan audit generiknya → `attach(ProjectHandover::class, id, 'signed_minutes', path, actorId, null, projectCode, branchId, projectId)` → `submit` attachment; kegagalan `attach` sesudah kunci kanonis lahir menghapus kunci itu sebelum exception diteruskan (pola `ShopDrawingService`); diakhiri tepat satu audit manual event `pho_recorded`/`fho_recorded` pada `ProjectHandover`.
    - `attachAsBuilt`: validasi (1)–(4) sama (proyek `Active` **atau** sudah ber-FHO tetap `Active` per keputusan status — jadi gerbangnya tetap `Active`); `storeFile`; `attach(Project::class, projectId, 'other', ...)`; lalu isi `title = 'As-built — ' . trim($title)` dan `meta = ['kind' => 'as_built']` pada attachment yang baru dibuat (update metadata sesudah attach pola trait existing) — keberadaan as-built untuk `finalClose` adalah attachment `Project` tersebut ber-`meta.kind = 'as_built'` dan tidak terarsip (status attachment apa pun terhitung sebagai bukti terkumpul; as-built bukan gate approval).
    - `hasRecorded($projectId, $type, $onOrBefore)`: ada catatan bertipe itu (tidak terarsip) dan bila `$onOrBefore` terisi `handover_date ≤` tanggalnya. `hasUsableMinutes($projectId, $type)`: catatan ada **dan** `usableForGate(ProjectHandover::class, catatannya, 'signed_minutes')` existing true. Keduanya baca murni tanpa pemeriksaan scope aktor (konsumennya service keuangan yang sudah memeriksa scope aktornya sendiri sebelum memanggil — dinyatakan eksplisit seperti pengecualian baca C-06).
    - `finalClose`: dalam satu `DB::transaction` (kunci baris proyek `lockForUpdate` paling pertama): periksa ulang scope strict (aktor terhadap instance terkunci), tidak `Closed`, berstatus `Active` (`HANDOVER_PROJECT_NOT_ACTIVE`), FHO ada (`HANDOVER_FHO_REQUIRED`), BA FHO gate-usable (`HANDOVER_MINUTES_REQUIRED`), NCR `Open` = 0 (`HANDOVER_OPEN_NCR`), as-built ≥ 1 (`HANDOVER_AS_BUILT_REQUIRED`), dan sisa retensi tertahan = `'0.00'` (`HANDOVER_RETENTION_OUTSTANDING`; held = Σ `retention_amount` invoice `Approved|Paid` proyek, released = Σ `amount_project_currency` `retention_release` proyek, bcsub 2dp — definisi Tahap 7 persis). Baru setelah semua lolos: `ProjectService::close($projectId, $actor)` existing (bergabung ke transaksi yang sama). Kegagalan apa pun me-rollback dan proyek tetap `Active`.
  - **Gate tahap baru pada `FinancialTransactionService::releaseRetention`** (di dalam transaksi existing, sesudah kunci proyek+kontrak dan pemeriksaan ulang scope/Closed/`ensureOpen`/kepemilikan/stage-known existing, sebelum tulis baris kas; urutan persis: pemeriksaan plafon tertahan existing tetap **lebih dulu** — lihat Interfaces di bawah): bila `retention_stage` terisi **dan** jadwal kontrak terisi/tidak kosong dan entri tahap ditemukan:
    1. Cap: `cap = bcmul($contract->currentValue(), bcdiv((string) $entry['percent'], '100', 6), 2)`; `stage_released_before` = Σ `amount_project_currency` transaksi `retention_release` proyek+kontrak itu dengan `retention_stage` sama persis; bila `stage_released_before + amount_project_currency baru > cap` → `DomainException('RETENTION_RELEASE_STAGE_CAP_EXCEEDED')` sebelum tulis.
    2. Serah terima: bila tahap persis `'PHO'` atau `'FHO'`: `ProjectHandoverService::hasRecorded(projectId, stage, transactionDate)` wajib true (melalui service yang di-inject `FinancialTransactionService` — membaca model Contract dari Finance dibatasi pada kontrak/tabel keuangan yang sudah memang diserahkan; catatan serah terima dibaca lewat service pemiliknya) selain itu `DomainException('HANDOVER_NOT_RECORDED')`; bila `entry.conditions` tidak kosong (list tidak empty setelah normalisasi) juga wajib `hasUsableMinutes(projectId, stage)` selain itu `DomainException('HANDOVER_MINUTES_REQUIRED')`.
    Bila jadwal kosong/null: perilaku existing utuh (stage bebas, cap tidak ada — Tahap 7). Bila `retention_stage` null: perilaku existing utuh (plafon total saja). **Grandfather:** cap tidak pernah diterapkan pada baris yang sudah tercatat — tidak ada query/update pada pelepasan lama di method ini maupun migrasi; `stage_released_before` hanya *menghitung* baris lama sebagai konsumsi. Persen `entry` yang tidak valid numerik/negatif/>100 pada data kontrak lama: diperlakukan fail-closed sebagai cap `0` → penolakan tahap itu (`RETENTION_RELEASE_STAGE_CAP_EXCEEDED`) — executor tidak mengarang normalisasi baru.
  - `ProjectResource` aksi baru (header form Filament pola resource existing, visible bila `user->can('update', record)` + scope mengikuti policy existing): `catat_pho` (tanggal + FileUpload BA + notes; visible hanya proyek `Active` tanpa PHO), `catat_fho` (visible hanya ber-PHO tanpa FHO), `unggah_asbuilt` (visible proyek `Active`), `tutup_final` (visible hanya ber-FHO; memanggil `finalClose`). Aksi tutup generik existing `close` (baris :313): visible-nya ditambah syarat proyek `Draft` **atau** sudah ber-FHO (proyek `Active` tanpa FHO tidak menawarkan tutup generik dari UI) — perilaku service tidak berubah.
  - **Penyesuaian fixture Tahap 7 yang diizinkan (persis ini, bukan pelonggaran umum):** (a) `RetentionReleaseTest::scenario()` membuat dua catatan serah terima factory (PHO dan FHO, `handover_date 2026-05-01`, company/branch/proyek sama) karena seluruh fixture suksesnya melepas tahap `PHO`/`FHO` — tanggal transaksi fixture (2026-05-10/11) sesudahnya; (b) `TahapTujuhEndToEndTest`: sebelum pelepasan tahap `FHO` pada alurnya, seed catatan FHO factory proyek yang sama (dan PHO bila alur melepas PHO). **Tidak ada** pengurangan nominal, perubahan plafon, atau pelonggaran gate untuk membuat fixture lolos; cap persen pada fixture existing terverifikasi tidak mengikat (nilai kontrak factory `100000000.00` → cap PHO 2% = `2000000.00` jauh di atas nominal fixture ≤ `400000.00`) — executor membuktikan ini dengan menjalankan kedua file test sesudah penyesuaian seed, bukan dengan mengubah ekspektasi nominal.

- [ ] **Step 1: Tulis failing test**

```php
public function test_stage_cap_rejects_release_above_schedule_percent(): void
{
    // Review Focus 4a. Kontrak value 10000000.00, jadwal [{PHO, 2.00, []}, {FHO, 3.00, []}],
    // tertahan 500000.00 (invoice Approved retensi 500000.00), PHO factory tercatat 2026-05-01.
    // Lepas PHO 200000.00 -> lolos tepat cap (2% x 10000000.00). Lepas PHO 0.01 berikutnya ->
    // RETENTION_RELEASE_STAGE_CAP_EXCEEDED, nol tulisan kas baru.
}

public function test_historical_release_over_cap_is_preserved_but_counts_toward_cap(): void
{
    // Review Focus 4b (grandfather). Baris retention_release PHO historis 250000.00 dibuat langsung
    // (factory) melebihi cap 200000.00 pada kontrak yang sama. Membaca/melaporkan baris itu tidak
    // pernah melempar; release BARU 1.00 ditolak STAGE_CAP_EXCEEDED (historis terhitung sebagai konsumsi);
    // baris historis tetap utuh amount_project_currency-nya.
}

public function test_pho_record_requires_signed_minutes_and_blocks_duplicate(): void
{
    // recordPho tanpa BA gate-usable sesudahnya: catatan ada, BA Submitted terattach pada handover;
    // recordPho kedua -> HANDOVER_ALREADY_RECORDED; recordFho sebelum PHO -> HANDOVER_PHO_REQUIRED.
}
```

Tambahan wajib di `ProjectHandoverTest`: `test_fho_blocked_by_open_ncr_and_date_before_pho`, `test_final_close_requires_fho_asbuilt_zero_retention_and_zero_ncr_then_project_closed_read_only` (urutan gerbang satu per satu pada fixture yang sama; sesudah tutup: `createManual` kas → `PROJECT_CLOSED`, baca owner report tetap bisa), `test_attach_asbuilt_records_meta_kind_on_project_attachment`, `test_release_stage_pho_before_handover_date_is_rejected` (di `RetentionStageGateTest`: PHO tercatat 2026-05-01, pelepasan bertanggal 2026-04-30 → `HANDOVER_NOT_RECORDED`; tanpa catatan PHO sama sekali → kode sama), dan test halaman/resource minimal (aksi `tutup_final` tidak visible pada proyek `Active` tanpa FHO — pin via `can` record/policy yang dipakai resource, bukan klik Livewire penuh bila pola test existing resource tidak mendukungnya; executor mengikuti pola test resource existing).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ProjectHandoverTest`
Run: `php artisan test --filter=RetentionStageGateTest`
Expected: FAIL — model/service/gate belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat model+migrasi (unique `(project_id, type)`)+factory, service serah terima + `hasOpenForProject`, aksi resource + gerbang visible tutup, gate tahap di `releaseRetention` persis urutan Interfaces (plafon tertahan existing dulu, baru cap+serah terima), lalu seed fixture Tahap 7 yang diizinkan Interfaces (a)/(b) **tanpa** mengubah nominal/ekspektasi mana pun.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ProjectHandoverTest`
Run: `php artisan test --filter=RetentionStageGateTest`
Run: `php artisan test --filter=RetentionReleaseTest`
Run: `php artisan test --filter=TahapTujuhEndToEndTest`
Run: `php artisan test --filter=FinancialTransactionTest`
Expected: PASS seluruhnya (dua file terakhir membuktikan urutan error lama dan perilaku kas Tahap 7 tidak berubah).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Quality/Services/NonConformanceService.php \
  app/Domains/Finance/Services/FinancialTransactionService.php \
  app/Providers/Filament/AdminPanelProvider.php database/factories/ProjectHandoverFactory.php \
  database/migrations tests/Feature/Contract/ProjectHandoverTest.php \
  tests/Feature/Finance/RetentionStageGateTest.php \
  tests/Feature/Finance/RetentionReleaseTest.php tests/Feature/Finance/TahapTujuhEndToEndTest.php
git commit -m "feat: penutupan proyek pho fho as-built dan penegakan retensi per tahap berlaku baru"
```

### Task 8: Hardening pengajuan ganda — kunci baris subjek di `ApprovalService::submit` dan kunci `RabItem` shop drawing

**Files:**
- Modify: `app/Domains/Platform/Approvals/Services/ApprovalService.php` (`submit` saja), `app/Domains/Engineering/Services/ShopDrawingService.php` (`submitForApproval` saja)
- Test: `tests/Feature/Platform/ApprovalSubmitGuardTest.php` (baru), `tests/Feature/Engineering/ShopDrawingApprovalRaceTest.php` (baru)

**Interfaces:**
- Consumes: struktur `submit` existing (`ApprovalService.php:64` — resolusi scope di luar transaksi, lalu `DB::transaction` berisi pending-check `lockForUpdate` pada `approval_requests` di `:90-98`, pembuatan request+snapshot steps, satu audit manual `submitted`); guard turunan existing yang meneruskan ke `ApprovalService::submit` dari status `Submitted`: `InvoiceService::submitForApproval` jalur shortcut (`InvoiceService.php:543` di luar transaksi pemanggil, `:593`/`:626` di dalam transaksi pemanggil yang sudah mengunci proyek+invoice), `OpnamePeriodService` (`:376/:395/:435`), `RabRevisionService`, `MaterialApprovalService`, resource `DocumentAttachmentResource:355`; `ShopDrawingService::submitForApproval(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null)` existing (`:110`) dengan pemeriksaan pending per-item `hasPendingShopDrawingApproval` **sebelum** `storeFile` dan tiga langkah sesudahnya (`attach` → `submit` attachment → `approvalService->submit(DocumentAttachment::class, $attachmentId, 'shop_drawing', ...)`) di luar satu transaksi subjek.
- Produces:
  - Di `ApprovalService::submit`, baris pertama di dalam closure `DB::transaction` existing (sebelum pending-check): kunci baris subjeknya
    ```php
    $this->lockApprovalSubjectRow($subjectType, $subjectId);
    ```
    dengan helper privat baru: bila `$subjectType` adalah subclass `Model`, muat `withoutGlobalScopes()->lockForUpdate()->find($subjectId)` (hasilnya hanya untuk efek kunci; `null` → lanjut tanpa kunci agar perilaku existing untuk subjek hilang persis dipertahankan — scope/chain error existing yang menentukan, bukan `ModelNotFound` baru). Ini menutup celah phantom: dua submit konkuren untuk subjek **yang sama** terserialisasi pada baris subjek yang selalu ada sebelum pengajuan pertama boleh lahir (pola kunci baris `lockForUpdate` existing di seluruh codebase; bekerja di PostgreSQL sebagai kunci baris nyata dan di sqlite test sebagai serialisasi transaksi penulis ditambah pending-check sekuensial — tidak ada partial unique index yang tidak portabel). Urutan terhadap kunci pemanggil: pemanggil yang sudah mengunci subjeknya sendiri di transaksi yang sama (invoice/opname/rab/material) mengunci ulang baris yang sama pada koneksi yang sama (re-entrant, bukan urutan kunci baru); pemanggil tanpa transaksi subjek (shortcut `Submitted` invoice di luar transaksi, lampiran generik) mendapat serialisasi dari kunci ini. Tidak ada perubahan signature, exception code (`APPROVAL_ALREADY_PENDING` tetap), audit, atau handler mana pun.
  - Di `ShopDrawingService::submitForApproval`: pemeriksaan pending per-**item** adalah race antar-dua-lampiran-berstatus-submitted yang tidak tertutup kunci per-subjek di atas (dua attachment berbeda untuk `RabItem` sama). Restruktur terbatas: sesudah `storeFile` (validasi flag/revisi/Closed/pending-fast-fail existing dipertahankan sebelum store), bungkus `attach → submit attachment → approvalService->submit` dalam satu `DB::transaction` yang **paling pertama mengunci baris `RabItem`** (`RabItem::query()->withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->findOrFail($rabItemId)`, pola `lockRabItem` Tahap 5) lalu **memeriksa ulang** `hasPendingShopDrawingApproval($rabItemId)` di dalam transaksi itu (`SHOP_DRAWING_ALREADY_PENDING`); kegagalan `attach()` di dalam transaksi menghapus kunci kanonis hasil `storeFile` di catch existing sebelum exception diteruskan. Di luar itu tidak ada perubahan perilaku file/UI.
  - `InvoiceService` jalur shortcut dari status `Submitted` **tidak diubah** — ia tertutup gerbang yang sama di `ApprovalService` (kunci subjek invoice + pending check), persis opsi yang dipilih brief task ini.

- [ ] **Step 1: Tulis failing test**

```php
public function test_second_submit_for_same_subject_is_rejected_with_single_pending(): void
{
    // Review Focus 5. Subjek RabRevision Draft fixture dengan rantai terkonfigurasi.
    // submit #1 (atau submitForApproval pemiliknya) -> tepat satu ApprovalRequest Pending.
    // submitForApproval kedua pada subjek yang sama -> APPROVAL_ALREADY_PENDING;
    // tetap tepat satu Pending dan tidak ada step snapshot kedua.
}

public function test_second_shop_drawing_submission_while_pending_is_rejected(): void
{
    // Item berflag requires_shop_drawing, revisi Approved, satu shop drawing Submitted+Pending.
    // submitForApproval kedua (file baru) -> SHOP_DRAWING_ALREADY_PENDING dan jumlah attachment
    // shop_drawing item tetap 1 (tidak ada file/attachment kedua lahir dari percobaan kedua).
}
```

Tambahan wajib: di `ApprovalSubmitGuardTest` — `test_invoice_submitted_shortcut_is_guarded_by_same_pending_gate` (invoice berstatus `Submitted` dengan request `Pending` existing; `InvoiceService::submitForApproval` lagi → `APPROVAL_ALREADY_PENDING`, status invoice tetap `Submitted`, satu Pending), `test_pending_guard_is_per_subject_not_global` (dua subjek berbeda boleh masing-masing satu Pending — kunci subjek tidak menyerialisasi subjek lain secara keliru ke penolakan). Di `ShopDrawingApprovalRaceTest` file di atas adalah test intinya; executor juga memvalidasi bahwa shop drawing Accepted pertama sesudah penolakan tetap berstatus `Submitted` (jalur sehat tidak berubah).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ApprovalSubmitGuardTest`
Run: `php artisan test --filter=ShopDrawingApprovalRaceTest`
Expected: FAIL — minimal test shop drawing kedua lolos membuat attachment/pending kedua (race antar-lampiran belum tertutup); test subjek sama sekuensial mungkin sudah hijau oleh guard existing (dinyatakan di laporan task — nilai task adalah kunci subjek + shop drawing, bukan sekuensialnya).

- [ ] **Step 3: Implementasi minimal**

Tambah `lockApprovalSubjectRow` privat dan panggilannya sebagai baris pertama closure transaksi `submit`; restruktur `ShopDrawingService::submitForApproval` (kunci RabItem + recheck pending di dalam transaksi) persis Interfaces. Tidak ada migrasi/index baru pada task ini.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ApprovalSubmitGuardTest`
Run: `php artisan test --filter=ShopDrawingApprovalRaceTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Run: `php artisan test --filter=InvoiceApprovalTest`
Run: `php artisan test --filter=ShopDrawingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Approvals/Services/ApprovalService.php \
  app/Domains/Engineering/Services/ShopDrawingService.php \
  tests/Feature/Platform/ApprovalSubmitGuardTest.php \
  tests/Feature/Engineering/ShopDrawingApprovalRaceTest.php
git commit -m "fix: kunci baris subjek approval dan rabitem shop drawing anti pengajuan ganda"
```

### Task 9: Hardening kunci transmittal SEND, urutan kunci opname, `ensureOpen` sertifikasi subkon, dan guard internal penerimaan

**Files:**
- Modify: `app/Domains/Documents/Services/DocumentTransmittalService.php` (`send` + helper gerbangnya), `app/Domains/Field/Services/ProgressEntryService.php` (`updateDraft` saja), `app/Domains/Procurement/Services/PayableService.php` (`recordSubcontractorCertification`, `recordForGoodsReceiptLine`)
- Test: `tests/Feature/Documents/TransmittalAttachmentLockTest.php` (baru), `tests/Feature/Field/ProgressEntryLockOrderTest.php` (baru), `tests/Feature/Procurement/PayableInternalGuardTest.php` (baru)

**Interfaces:**
- Consumes: `DocumentTransmittalService::send(int $transmittalId, User $actor)` existing (`DocumentTransmittalService.php:317` — fast-fail gerbang sebelum transaksi + pemeriksaan otoritatif pada header terkunci di dalam transaksi, tetapi attachment baris **belum** dikunci: `assertAllLinesGateUsable` memuat ulang tanpa kunci di `:600`-an) dan pola kunci attachment existing `DocumentAttachmentService::lockAttachment(int): DocumentAttachment` privat (`DocumentAttachmentService.php:455`); `ProgressEntryService::updateDraft(int, array, User)` existing (`ProgressEntryService.php:179` — urutan kunci saat ini `RabItem → entry → laporan` dinyatakan di komentar kodenya sendiri) vs urutan final opname (`OpnamePeriodService::submitForApproval`/`OpnamePeriodApprovalService::markApprovedByApproval`: kelompok `OpnamePeriod` terkunci → entry kelompok → `RabItem` terurut id → laporan); `PayableService::recordSubcontractorCertification(...)` existing (`PayableService.php:145` — `ensureOpen` hanya fail-fast **sebelum** transaksi di `:165`, di dalam kunci hanya scope/Closed/status yang diperiksa ulang) dan `::recordForGoodsReceiptLine(GoodsReceiptLine $line, User $actor): Payable` existing (`:103` — tanpa satu pun guard: tidak memeriksa scope aktor, Closed, tipe PO, status penerimaan, atau status PO; hanya memuat ulang tiga record lalu `Payable::create`); pemanggil satu-satunya `GoodsReceiptService::confirm` (`GoodsReceiptService.php:312`, memanggil di `:436` **sesudah** header penerimaan berstatus `Confirmed` disimpan dan di dalam transaksinya yang mengunci PO→baris PO→penerimaan).
- Produces:
  - **Transmittal SEND (butir b):** di dalam transaksi `send` existing, sesudah `lockTransmittal` dan pemeriksaan ulang header, sebelum penulisan status: muat baris-baris transmittal, ambil `document_attachment_id` berbeda terurut naik, kunci tiap attachment (`withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->findOrFail($id)`, pola `lockAttachment` existing), lalu jalankan gerbang pada instance terkunci itu (helper gerbang menerima peta attachment terkunci opsional; jalur fast-fail sebelum transaksi mempertahankan pemuatan tanpa kunci existing). Urutan kunci kanonis: header transmittal → attachment terurut id — transisi attachment lewat service pemiliknya hanya mengunci attachment-nya sendiri (tidak pernah header transmittal), sehingga tidak ada urutan terbalik yang dapat deadlock dengan jalur itu. Attachment yang hilang/terarsip tetap `ModelNotFoundException` fail-closed (perilaku `findAttachmentForLine` existing).
  - **Urutan kunci opname (butir c):** `updateDraft` disamakan ke urutan kanonis final opname **entry → `RabItem` → laporan**: di dalam transaksi existing — (1) kunci entry (`lockProgressEntry` existing), (2) kunci seluruh `RabItem` berbeda yang disentuh entri tersimpan lama **dan** item hasil resolusi baru, terurut id item naik (mengunci item lama mencegah volume kandidat berubah makna saat item berganti), (3) kunci laporan hasil resolusi; `recheckLockedState`/pemeriksaan volume memakai instance terkunci itu (executor menyesuaikan parameter helper privatnya, tanpa mengubah semantik validasi). Jalur `create`, submit, final, dan sinkron **tidak diubah** (create mengunci item→laporan sebagai subset yang konsisten karena belum ada entry untuk dikunci; urutan final sudah kanonis).
  - **Sertifikasi subkon (butir d):** di `recordSubcontractorCertification`, di dalam transaksi existing sesudah kunci PO+baris dan pemeriksaan ulang scope/Closed/status, tambahkan pemeriksaan ulang `periodLockService->ensureOpen(companyId, branchId, projectId, certificationDate)` (instance terkunci) sebelum penjumlahan kumulatif apa pun — persis pola dua-kali Tahap 7. Fail-fast sebelum transaksi dipertahankan.
  - **Guard internal penerimaan (butir e):** di `recordForGoodsReceiptLine`, sesudah pemuatan ulang PO/GR existing dan sebelum `Payable::create`: (1) `assertWithinStrictScope($actor, $purchaseOrder)` (metode privat existing service ini), (2) proyek pemilik tidak `Closed` (`assertProjectNotClosed` pada proyek PO), (3) `purchaseOrder->type === PurchaseOrder::TYPE_MATERIAL` selain itu `DomainException('PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER')`, (4) `goodsReceipt->status === GoodsReceipt::STATUS_CONFIRMED` (`GoodsReceipt.php:54`) selain itu `DomainException('PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED')`, (5) status PO ∈ {`Issued`, `Completed`} selain itu `DomainException('PURCHASE_ORDER_NOT_ISSUED')` (kode existing pola service ini), (6) qty baris > 0 (backstop bccomp skala 4; selain itu `DomainException('PAYABLE_QUANTITY_INVALID')`). Pemanggil `confirm` tidak diubah (guardnya lolos oleh konstruksi transaksi confirm — status GR sudah `Confirmed` tersimpan sebelum panggilan per baris, PO `Issued`, aktor sudah strict, proyek sudah tidak Closed) dan executor membuktikannya dengan suite penerimaan existing tetap hijau.
  - Butir (i) ditegakkan: tidak ada perubahan perilaku pada receipt/sertifikasi/sync yang sudah terkunci selain penambahan di atas.

- [ ] **Step 1: Tulis failing test**

```php
public function test_send_rejects_line_whose_attachment_was_rejected(): void
{
    // Transmittal Draft berisi attachment Submitted; attachment dipaksa Rejected (forceFill)
    // sebelum send -> TRANSMITTAL_ATTACHMENT_NOT_USABLE dan status transmittal tetap Draft.
    // (Perilaku gerbang existing yang kini ditegakkan pada instance TERKUNCI di dalam transaksi.)
}

public function test_record_for_goods_receipt_line_rejects_unconfirmed_receipt_directly(): void
{
    // Review butir e: GoodsReceipt Draft + barisnya dipanggil langsung ke
    // recordForGoodsReceiptLine (bukan via confirm) -> PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED,
    // nol Payable tertulis. Aktor company lain -> AuthorizationException.
    // Pelanggan confirm normal tetap hijau lewat suite existing.
}

public function test_update_draft_still_changes_item_and_volume(): void
{
    // Entry Draft dipindah ke RabItem lain se-revisi + volume baru lewat updateDraft
    // dengan urutan kunci baru: sukses, snapshot tidak berubah (tetap Draft), kumulatif Approved tidak bergerak.
}
```

Tambahan wajib: inspeksi urutan kunci (test membaca sumber service dan menegaskan posisi relatif panggilan kunci — pola pin yang diizinkan brief untuk sqlite): `test_transmittal_send_locks_attachments_after_header_in_id_order` (di `send`, panggilan kunci attachment muncul sesudah `lockTransmittal` dan sebelum penulisan status, dengan pengurutan id), `test_update_draft_locks_entry_before_rab_items` (di `updateDraft`, `lockProgressEntry` sebelum `lockRabItem`), `test_subcontractor_certification_rechecks_period_inside_transaction` (di `recordSubcontractorCertification`, panggilan `ensureOpen` kedua muncul sesudah `lockPurchaseOrder`); perilaku: `test_subcontractor_certification_in_closed_period_writes_nothing` (periode Closed → `PERIOD_CLOSED`, `certified_quantity` dan Payable tidak berubah), `test_record_for_goods_receipt_line_rejects_closed_project_and_subcontractor_po` (dua penolakan butir e lain dengan nol tulisan).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TransmittalAttachmentLockTest`
Run: `php artisan test --filter=ProgressEntryLockOrderTest`
Run: `php artisan test --filter=PayableInternalGuardTest`
Expected: FAIL — minimal test guard internal penerimaan dan inspeksi urutan kunci (guard dan urutan baru belum ada).

- [ ] **Step 3: Implementasi minimal**

Terapkan empat perubahan persis Interfaces (tambah kunci attachment terurut di `send`, reorder kunci `updateDraft`, `ensureOpen` kedua sertifikasi, enam guard internal penerimaan). Tidak ada perubahan signature publik mana pun.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=TransmittalAttachmentLockTest`
Run: `php artisan test --filter=ProgressEntryLockOrderTest`
Run: `php artisan test --filter=PayableInternalGuardTest`
Run: `php artisan test --filter=DocumentTransmittalTest`
Run: `php artisan test --filter=GoodsReceiptTest`
Run: `php artisan test --filter=ProgressEntryTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents/Services/DocumentTransmittalService.php \
  app/Domains/Field/Services/ProgressEntryService.php \
  app/Domains/Procurement/Services/PayableService.php \
  tests/Feature/Documents/TransmittalAttachmentLockTest.php \
  tests/Feature/Field/ProgressEntryLockOrderTest.php \
  tests/Feature/Procurement/PayableInternalGuardTest.php
git commit -m "fix: kunci attachment send urutan kunci opname ensureopen sertifikasi dan guard internal penerimaan"
```

### Task 10: Hardening PO, upload guardrails, trigger audit DB, dan indeks performa

**Files:**
- Modify: `app/Domains/Procurement/Services/PurchaseOrderService.php` (`createDraft`, `createSubcontractorDraft`, `issue`), situs `FileUpload` yang didaftar Interfaces, halaman/trait path-based yang didaftar Interfaces (guard prefix temp), migrasi baru `add_audit_logs_append_only_trigger` (kondisional pgsql) dan migrasi baru `add_reporting_indexes` (indeks aditif bernama)
- Test: `tests/Feature/Procurement/PurchaseOrderLockGuardTest.php` (baru), `tests/Feature/Documents/AttachmentUploadGuardTest.php` (baru), `tests/Feature/Platform/AuditLogDbTriggerTest.php` (baru), `tests/Feature/Reports/ReportQueryCountTest.php` (baru)

**Interfaces:**
- Consumes: `PurchaseOrderService::createDraft(array, User)` (`:206`) dan `createSubcontractorDraft(array, User)` (`:274`) existing — keduanya memvalidasi/resolusi baris (`resolveLines(mixed, Project, ?int)` di `:993` / `resolveSubcontractorLines(mixed, Project, ?int)` di `:1047`, termasuk guard anti-over-order per baris MRQ dan — untuk subkon — kumulatif volume RAB) **sebelum** transaksi tulis dibuka, lalu menulis header+baris tanpa kunci apa pun; `::issue(int, User)` (`:449`) yang mengalokasi nomor P-12 sebelum transaksi lalu di dalam transaksi hanya mengunci header PO dan memeriksa ulang status Draft (gate kritis/MRQ hanya diperiksa pada fail-fast sebelum alokasi di `:466-476`-an: `resolveUsableSupplierId`/`resolveIssuableLines`/`assertCriticalMaterialsApproved(array, Project)` di `:696` / `assertSubcontractorLinesStillUsable(Collection, Project)` di `:639` / `PURCHASE_REQUEST_NOT_SUBMITTED`); situs `FileUpload::make` terverifikasi tanpa `acceptedFileTypes`/`maxSize` di seluruh `app/` (grep master: nol kemunculan keduanya); situs penghapusan temp s3 path-based terverifikasi: `Documents/Filament/Resources/Pages/CreateDocumentAttachment.php` (`:186,:189,:218,:284`), `ViewProjectCorrespondence.php:140`, `Engineering/Filament/Resources/TechnicalSpecificationResource.php:421`, `CreateTechnicalSpecification.php:103`, `CreateShopDrawing.php:101`, `Field/.../AttachesProgressEvidence.php:248`, `Finance/.../ViewInvoice.php:246`, `Procurement/.../ViewMaterialApproval.php:177`, `ViewGoodsReceipt.php:150`, `Quality/.../AttachesLabResult.php:229`, `AttachesQualityEvidence.php:245`; model `AuditLog` menolak update/delete di level aplikasi (`AuditLog.php` booted `LogicException`) tetapi tidak ada penegakan level DB.
- Produces:
  - **PO create (butir f bagian create):** dalam transaksi penulis `createDraft`/`createSubcontractorDraft` (closure tidak lagi `static`): (1) kunci baris proyek pemilik `lockForUpdate` paling pertama, (2) periksa ulang tidak `Closed` pada instance terkunci, (3) **resolusi ulang baris yang sama** (`resolveLines($data['lines'] ?? null, $lockedProject, null)` / `resolveSubcontractorLines(...)`) sehingga guard over-order (Σ kuantitas PO mengikat per baris MRQ ≤ qty MRQ; kumulatif subkon ≤ volume `RabItem`) dihitung dari angka terkunci sesudah serialisasi per proyek, (4) tulis header+baris dari hasil resolusi ulang itu. Fail-fast sebelum transaksi dipertahankan (penolakan bisnis sekuensial tetap tidak menyentuh kunci). Urutan kunci: proyek saja (create belum punya PO) — tidak bersinggungan terbalik dengan kunci PO di `issue`/`confirm`.
  - **PO issue (butir f bagian issue):** di dalam transaksi existing sesudah `lockPurchaseOrder` + periksa ulang scope/Closed/Draft: muat baris terkunci PO (`$locked->lines()->get()`) dan jalankan ulang gate yang sama dengan fail-fast — material: `resolveUsableSupplierId` + `resolveContractId` + `resolveIssuableLines($lockedLines, $lockedProject)` + `assertCriticalMaterialsApproved($resolved, $lockedProject)`; subkon: padanannya `resolveUsableSubcontractorId` + `resolveContractId` + `assertSubcontractorLinesStillUsable($lockedLines, $lockedProject)` — sebelum penulisan status/nomor apa pun. Kegagalan recheck di dalam transaksi me-rollback dan nomor yang sudah teralokasi P-12 hangus sebagai gap registry yang sah (dinyatakan eksplisit — seluruh pemeriksaan fail-fast tetap mendahului alokasi sehingga penolakan sekuensial biasa tidak membakar nomor).
  - **Residual yang diterima sadar (disebut di laporan task, bukan disembunyikan):** balapan `cancel` MRQ (`PurchaseRequestService::cancel` mengunci baris MRQ, bukan proyek) vs `createDraft` PO tidak tertutup oleh kunci proyek — jendela selebar pilihan kunci yang sama dengan jalur existing; `issue` yang diperkeras menutup akibat operasionalnya (PO tidak dapat terbit bila MRQ induk sudah tidak `Submitted` saat recheck terkunci).
  - **Upload guardrails (butir g):** setiap `FileUpload::make` pada situs berikut dipasangi `->acceptedFileTypes([...])->maxSize(...)` dengan tabel dikunci ini (nilai KB adalah keputusan builder eksplisit plan ini dalam wewenang §15 — spec §3.3 mengunci *jenis berkasnya* (PDF, gambar/PNG/JPEG, spreadsheet, pindaian), bukan ukuran; angka di bawah adalah batas tahap ini dan wajib dinyatakan di UI lewat `->helperText` existing komponennya bila sudah ada):
    - Foto `photo_before|photo_during|photo_after` (`ProgressEntryResource`): `['image/jpeg', 'image/png']`, `maxSize(10240)`.
    - Semua selain foto — generik `DocumentAttachmentResource.file`, `backup_quantity`, `signed_minutes` (`QualityInspectionResource`), `other` (QualityInspectionResource), `lab_result`, surat pada `ViewProjectCorrespondence.file`, sertifikat `ViewMaterialApproval.file`, surat jalan `ViewGoodsReceipt.file`, berkas `ViewInvoice.file` (kedua field), `ShopDrawingResource.file`, `TechnicalSpecificationResource.file` (kedua situs): `['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']`, `maxSize(20480)`.
    - Guard prefix temp: pada situs path-based yang didaftar di Consumes, sebelum setiap `Storage::disk('s3')->delete($pathTemp)` yang path-nya berasal dari state FileUpload, validasi `$path` diawali prefix direktori temp Livewire (`rtrim((string) config('livewire.temporary_file_upload.directory', 'livewire-tmp'), '/') . '/'`) — path yang tidak memenuhi prefix **tidak dihapus** dan menghasilkan `ValidationException` pada field berkas yang bersangkutan (executor menerapkan helper privat sekecil mungkin per file mengikuti pola trait existing; situs yang menerima `UploadedFile` object dari state — bukan path string — tidak disentuh selain batas komponen di atas, karena permukaan injeksinya bukan path).
  - **Trigger audit DB (butir h — diputuskan: trigger migrasi kondisional, bukan REVOKE deploy):** migrasi `add_audit_logs_append_only_trigger`: `up()` hanya berjalan bila driver koneksi `pgsql` (`DB::connection()->getDriverName() === 'pgsql'`, selain itu no-op): `CREATE OR REPLACE FUNCTION public.reject_audit_logs_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'audit_logs append-only'; END; $$` + `DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs` + `CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION public.reject_audit_logs_mutation()`; `down()` menjatuhkan trigger+function (pgsql saja). Alasan putusan: REVOKE-peran menuntut pemisahan role app/deploy yang tidak dapat dijamin migrasi dan mudah hilang saat provisioning — trigger ikut terbawa dump/restore dan hidup di skema yang sama dengan tabelnya di semua lingkungan pgsql. `AuditLog` model existing (LogicException aplikasi) tidak diubah.
  - **Indeks aditif (butir 8) — hanya untuk query bernama:** migrasi `add_reporting_indexes` menambah: `progress_entries (rab_item_id, status, opname_period_id)` untuk query kurva Task 1; `approval_requests (status, submitted_at)` untuk scan SLA Task 5 + hitungan pending Task 2; `contract_guarantees (expires_on)` untuk scan jaminan Task 5. Nama indeks eksplisit per tabel; `down()` menjatuhkannya.

- [ ] **Step 1: Tulis failing test**

```php
public function test_second_draft_cannot_over_order_same_mrq_line(): void
{
    // MRQ Submitted baris M qty 10.0000. Draft PO-1 qty 10.0000 untuk M -> sukses.
    // Draft PO-2 qty 1.0000 untuk M -> DomainException over-order existing
    // (PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY), nol PO kedua tertulis.
}

public function test_issue_rechecks_mrq_on_locked_lines_after_mrq_cancelled(): void
{
    // PO Draft atas baris MRQ dibuat; MRQ induk di-cancel (PurchaseRequestService::cancel)
    // sesudah Draft lahir; issue() -> PURCHASE_REQUEST_NOT_SUBMITTED dan status PO tetap Draft.
}

public function test_generic_attachment_upload_rejects_disallowed_mime_and_oversize(): void
{
    // Form generik DocumentAttachmentResource: komponen 'file' memiliki acceptedFileTypes terisi
    // (pdf/jpeg/png/xls/xlsx) dan maxSize terisi (assert terhadap konfigurasi komponen form);
    // percobaan komponen dengan berkas .txt gagal validasi form.
}
```

Tambahan wajib: `test_audit_log_update_and_delete_are_rejected_by_database_trigger` di `AuditLogDbTriggerTest` — bila driver bukan `pgsql` **skip eksplisit** `markTestSkipped('Trigger audit DB hanya untuk PostgreSQL (driver saat ini: ...)')` (pola `BackupRestoreTest`); di pgsql: dalam transaksi terpisah `DB::update('audit_logs ...')` melempar `QueryException` berisi `audit_logs append-only`, `DB::delete` sama, `INSERT` baris dummy berhasil lalu transaksi di-rollback (tidak ada cleanup delete yang melanggar trigger-nya sendiri). `test_subcontractor_draft_rechecks_rab_volume_under_project_lock` (dua Draft subkon, kumulatif kedua menembus volume item → penolakan Draft kedua). Di `ReportQueryCountTest`: fixture 3 proyek × 10 item kurva + termin/payable per proyek; `DB::enableQueryLog()` di sekitar `SCurveService::forProject` satu proyek assert jumlah query ≤ 12, dan di sekitar `DashboardService::summary` assert ≤ 30. Kedua batas adalah angka tetap Interfaces Task 1/2 (budget aktual service pemilik + kurva + agregat berkelompok) — bila implementasi melampauinya, perbaiki implementasinya di task ini atau laporkan sebagai blocker; batas tidak dikendurkan diam-diam.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PurchaseOrderLockGuardTest`
Run: `php artisan test --filter=AttachmentUploadGuardTest`
Run: `php artisan test --filter=AuditLogDbTriggerTest`
Run: `php artisan test --filter=ReportQueryCountTest`
Expected: FAIL/skip-tertanda — minimal inspeksi komponen upload (belum ada batas), test audit (di sqlite skip eksplisit sejak awal — dinyatakan bukan kegagalan), dan perilaku recheck issue (gate dalam kunci belum ada).

- [ ] **Step 3: Implementasi minimal**

Terapkan (1) kunci proyek + resolusi ulang di create, (2) recheck gate instance terkunci di issue, (3) tabel batas upload + guard prefix pada situs path-based yang didaftar, (4) migrasi trigger audit kondisional pgsql, (5) migrasi tiga indeks bernama. Tidak ada perubahan signature publik dan tidak ada indeks di luar tiga nama di Interfaces.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PurchaseOrderLockGuardTest`
Run: `php artisan test --filter=AttachmentUploadGuardTest`
Run: `php artisan test --filter=AuditLogDbTriggerTest`
Run: `php artisan test --filter=ReportQueryCountTest`
Run: `php artisan test --filter=PurchaseOrderTest`
Run: `php artisan test --filter=SubcontractorPurchaseOrderTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Run: `php artisan test --filter=AuditLogTest`
Expected: PASS (AuditLogDbTriggerTest PASS di pgsql / SKIP eksplisit dengan alasan di sqlite — keduanya bukan FAIL).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement/Services/PurchaseOrderService.php \
  app/Domains/Documents app/Domains/Field/Filament app/Domains/Quality/Filament \
  app/Domains/Finance/Filament/Resources/Pages/ViewInvoice.php \
  app/Domains/Procurement/Filament/Resources/Pages \
  app/Domains/Engineering/Filament \
  database/migrations \
  tests/Feature/Procurement/PurchaseOrderLockGuardTest.php \
  tests/Feature/Documents/AttachmentUploadGuardTest.php \
  tests/Feature/Platform/AuditLogDbTriggerTest.php \
  tests/Feature/Reports/ReportQueryCountTest.php
git commit -m "fix: kunci proyek po recheck issue upload guardrails trigger audit db dan indeks laporan"
```

### Task 11: Bukti kriteria Tahap 8 — ketujuh alur §9 end-to-end, PHO/FHO sampai Closed, dan restore terbukti

**Files:**
- Test: `tests/Feature/Reports/TahapDelapanEndToEndTest.php` (baru — satu-satunya file yang dibuat task ini; tidak ada kode aplikasi baru)
- Modify: tidak ada (bila ada cacat implementasi yang ditemukan bukti ini, perbaiki di task pemilik cacat itu dan catat di laporan — bukan di task ini dengan diam-diam)

**Interfaces:**
- Consumes: seluruh permukaan Task 1–10 lewat service publik pemiliknya (bukan factory shortcut untuk langkah yang punya gerbang service): rantai existing Tahap 2–7 untuk membangun satu proyek contoh (revisi RAB `Approved` + kurva rencana ter-generate, opname sampai `Approved`, termin sampai `Paid`, retensi tertahan, hutang/upah, jaminan mendekati kadaluarsa, request approval pending yang breached), `ProgressEntryService`/`OpnamePeriodApprovalService` pola fixture Tahap 5/7 E2E existing, `FinancialTransactionService::releaseRetention`, `ProjectHandoverService`, `SCurveService`, `DashboardService`, `OwnerReportService`, `ReportExportService`, `AccountingExportService`, `NotificationScanService` + `FakeWhatsAppGateway`, `Mail::fake`.
- Produces: bukti kriteria §12 Tahap 8 sebagai satu alur uji yang dapat dibaca berurutan:
  1. Kurva: pada tanggal acuan fixture, `deviation.actual_cumulative_percent` dan `schedule_variance_percent` sama dengan hitungan tangan dari entry `Approved` fixture (angka persis dinyatakan di test), dan dashboard `attentionProjects` menempatkan proyek itu dengan varian yang sama.
  2. Dashboard/owner: keenam kartu `summary` cocok penjumlahan fixture (termasuk `pending_approval_count ≥ 1`); owner report `termin_received_total` dan `retention_outstanding_amount` cocok fixture.
  3. Ekspor: `ReportExportService::transactionRows` memuat baris kas fixture; berkas Excel hasil `FinancialTransactionExport` dibaca-balik memuat baris yang sama dan PDF register kas dari baris itu berawalan `%PDF`; `AccountingExportService::journalCsv` baris kas fixture membawa akun mapping dan nominal `amount_project_currency` yang sama.
  4. Notifikasi: scan SLA pada fixture breached menghasilkan log `sent` email (Mail fake) dan — dengan peta telepon role terkonfigurasi runtime — satu pesan di `FakeWhatsAppGateway->sent`; jaminan `ExpiringSoon` menghasilkan log ke PM; seandainya gateway difailkan (`failNextWith`), scan tetap sukses (hitungan `failed ≥ 1` tercatat) dan tidak ada record bisnis fixture yang berubah.
  5. Penutupan: `recordPho` (BA fixture `UploadedFile` fake) → pelepasan retensi tahap `PHO` tepat cap jadwal sukses → `recordFho` → pelepasan tahap `FHO` sampai sisa tertahan `0.00` → `attachAsBuilt` → `finalClose` → proyek `Closed`; sesudahnya: kas manual baru dan pelepasan retensi baru ditolak `PROJECT_CLOSED`, attach BA baru ditolak, sedangkan owner report/dashboard historis proyek itu tetap terbaca.
  6. Hardening sekuensial: submit approval kedua untuk subjek yang sama pada alur fixture ditolak `APPROVAL_ALREADY_PENDING` dengan tepat satu `Pending`.
  7. Restore: test ini tidak mengimplementasikan restore baru — Step 4 menjalankan `BackupRestoreTest` existing sebagai bukti kriteria §12 baris “restore dari backup terbukti” (PASS di lingkungan pgsql+pg_dump/Docker, SKIP eksplisit beralasan di lingkungan tanpa prasyarat — pola existing dipertahankan, dan statusnya dilaporkan apa adanya).

- [ ] **Step 1: Tulis failing test (tulis seluruh alur bukti sebagai satu test panjang berlabel per fase)**

```php
public function test_tahap8_all_seven_flows_and_closeout_end_to_end(): void
{
    // Fase 1: proyek, revisi Approved + kurva rencana, opname Approved, termin Paid,
    // retensi tertahan, jaminan ExpiringSoon, approval pending breached — dibangun lewat
    // service pemilik (bukan forceFill status) mengikuti pola fixture TahapTujuhEndToEndTest.
    // Fase 2: assert kurva/deviasi/dashboard/owner persis hitungan tangan fixture.
    // Fase 3: assert baris Excel (baca-balik) + baris jurnal CSV fixture.
    // Fase 4: scan notifikasi (Mail::fake + FakeWhatsAppGateway terikat) -> log sent,
    //         gateway gagal sekali -> scan tetap SUCCESS dengan failed tercatat.
    // Fase 5: PHO -> lepas PHO (cap) -> FHO -> lepas FHO (sisa 0) -> as-built -> finalClose
    //         -> proyek Closed; mutasi baru PROJECT_CLOSED; baca historis tetap bisa.
    // Fase 6: submit approval ganda pada subjek alur -> APPROVAL_ALREADY_PENDING, satu Pending.
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal bila ada yang belum terintegrasi**

Run: `php artisan test --filter=TahapDelapanEndToEndTest`
Expected: PASS segera bila Task 1–10 benar (task bukti tidak menulis kode aplikasi — kegagalan di sini adalah temuan integrasi untuk diperbaiki pada task pemiliknya dalam commit terpisah yang dilaporkan, bukan ditambal di file test).

- [ ] **Step 3: Verifikasi restore sebagai bukti kriteria (tanpa kode baru)**

Run: `php artisan test --filter=BackupRestoreTest`
Expected: PASS di lingkungan ber-Docker/pgsql (pg_dump/psql/openssl dan database `manpro_restore_test` tersedia — bukti existing `BackupService::run` → `restoreToTestDatabase` mengembalikan marker company dan file mirror), atau SKIP eksplisit beralasan prasyarat pada lingkungan tanpa itu. Outputnya dicatat verbatim di laporan penyelesaian tahap — tidak ada klaim “restore terbukti” dari lingkungan yang melewatkannya.

- [ ] **Step 4: Jalankan seluruh suite**

Run: `php artisan test`
Expected: PASS seluruhnya (baseline 677 test HEAD 9c8c998 + seluruh test baru Task 1–11; satu-satunya skip yang diterima adalah skip beralasan existing (`BackupRestoreTest` tanpa prasyarat) dan skip driver sqlite pada `AuditLogDbTriggerTest` — keduanya harus muncul sebagai skipped dengan pesan, bukan hilang dari daftar).

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Reports/TahapDelapanEndToEndTest.php
git commit -m "test: bukti kriteria tahap 8 tujuh alur e2e penutupan dan restore"
```

---

## Penutup plan

- Plan ini selesai bila Task 11 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal kedelapan dan **terakhir** dari satu aplikasi penuh (spec §4.1, §12).
- **Tidak ada tahap implementasi lanjutan dalam blueprint ini:** sesudah plan ini tidak ada dokumen rencana Tahap 9 yang dirujuk; pekerjaan sesudahnya hanya perubahan tertulis baru terhadap spec (naik versi + alasan, penutup spec) atau pekerjaan operasional (deploy, jadwal backup, konfigurasi WA/SLA/mapping akun oleh operator) — bukan tahap blueprint berikutnya.
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang dikunci di sini dan tahap sebelumnya (definisi kurva aktual/deviasi, semantik agregat dashboard, pemicu dan ambang SLA konfigurasi, kontrak payload WA, mapping akun jurnal, status proyek yang tidak ditambah, gerbang tahap retensi berlaku-baru + grandfather, urutan kunci hardening, batas upload, trigger audit) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
