# ManPro Tahap 5 — Pelaksanaan Lapangan (PWA) sampai Opname Approved Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 5 aplikasi ManPro — domain baru `Field` (spec §6e): laporan harian per proyek per tanggal dengan manpower & equipment harian, `ProgressEntry` per `RabItem` berversi (volume periode, kumulatif dari `Approved`, % fisik bcmath, `measured_by`), bukti progres wajib (backup kuantitas + foto during/after setiap entry, foto before hanya entry pertama per `RabItem` per `RabRevision`), pengelompokan opname per periode sebagai subjek approval sampai entry `Approved` menjadi dasar termin Tahap 7, dan PWA lapangan offline-first (manifest + service worker + antrean IndexedDB + endpoint sinkron idempotent per `client_uuid` dengan antrean konflik koreksi manual) — sehingga laporan lapangan dapat dibuat offline, tersinkron tanpa dobel, dan opname tanpa foto during/after — atau entry pertama tanpa foto before — tidak dapat di-approve (kriteria selesai Tahap 5, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1 fondasi + Tahap 2 kontrak/RAB/jadwal + Tahap 3 dokumen/engineering + Tahap 4 pengadaan/gudang terintegrasi di master): domain baru `app/Domains/Field/` dibangun di atas fondasi existing tanpa jalur approval/penomoran/berkas baru — `ApprovalService` + handler registry (subject_key baru `opname_period`, pola `RabRevisionApprovalHandler`/`MaterialApprovalApprovalHandler`), `DocumentAttachmentService` existing dengan tipe yang **sudah ada** (`photo_before`, `photo_during`, `photo_after`, `backup_quantity` — tidak ada penambahan `TYPES`), `ShopDrawingService::assertWorkAllowed` existing ditegakkan saat pengajuan opname dan diperiksa ulang saat approval final, `DocumentNumberService` existing dengan protokol P-12 untuk nomor opname, dan `PeriodLockService::ensureOpen` existing pada titik posting yang dikunci Global Constraints. Semua kuantitas adalah string decimal bcmath skala 4 tanpa float; semua mutasi lewat service domain pemilik yang memeriksa scope strict + guard proyek `Closed` sebelum tulis; sinkronisasi PWA selalu menghasilkan entry `Draft` — approval hanya pernah terjadi di server (spec §14.1 butir 7).

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master 5ef668d). PWA lapangan memakai aset statis vanilla (`public/manifest.webmanifest`, `public/sw.js`, satu Blade + JavaScript inline) tanpa build step dan tanpa dependensi npm baru — verifikasi master: **belum ada PWA sama sekali** (tidak ada `manifest.webmanifest`/`sw.js`/`vite-plugin-pwa`/service worker, tidak ada `routes/api.php`; satu-satunya route web adalah `/`).

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua progres Tahap 5 menempel pada `RabItem` dalam satu `RabRevision` di dalam satu `Project` — `ProgressEntry.rab_item_id` NOT NULL dan revisi induknya adalah pemilik makna angka; tidak ada field beku `RabItem` (volume, harga, bobot, spesifikasi) yang pernah ditulis domain `Field`.
- Setiap entitas operasional Tahap 5 membawa `company_id` dan `branch_id` (nullable = level company, diturunkan dari proyek induknya) sejak migrasi pertama; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope; aktor platform (`company_id` null) tanpa filter daftar. Tabel keputusan untuk entitas Tahap 5 (baris existing dikonfirmasi dari kode master):

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `Project`, `Contract`, `RabRevision`, `RabItem` | Lenient `withinReadScope` (existing) | Strict `withinScope` (existing); progres hanya pada revisi `Approved` |
  | `DailyReport` (baru, Task 1) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: create/updateDraft/submit |
  | `ManpowerEntry`, `EquipmentEntry` (baru, Task 1) | Mengikuti header `DailyReport` | Hanya lewat `DailyReportService` pada header `Draft` (tidak ada service/resource mandiri) |
  | `ProgressEntry` (baru, Task 2) | Lenient `withinReadScope` | Strict: create/updateDraft (Task 2), attach bukti (Task 3), grouping/submit/approve/reject lewat `OpnamePeriodService`/handler (Task 4–5) |
  | `OpnamePeriod` (baru, Task 4–5) | Lenient `withinReadScope` | Strict: create/addEntries/removeEntries/submitForApproval; keputusan final strict lewat `ApprovalService::authorizeActor` |
  | `FieldSyncConflict` (baru, Task 6) | Lenient `withinReadScope` | Strict: lahir hanya dari `FieldSyncService`; `resolve` oleh permission + strict scope |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2–4), resource menerapkan `getEloquentQuery()` lenient eksplisit (tanpa filter daftar untuk aktor platform), policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`, **121 permission terverifikasi pada master 5ef668d**) dengan pola `<domain>.<resource>.<action>`; permission baru Tahap 5 ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Approval tetap dapat dikonfigurasi per `subject_key` per company/cabang lewat `ApprovalConfigService` existing; tidak ada rantai approval hard-code (spec §5.3). Satu-satunya subject_key baru adalah `opname_period` (Task 4–5), subjeknya entitas `OpnamePeriod` sendiri (pola `rab_revision`/`material_approval`: handler registry memfinalkan status entitas **dan** entry-entry di dalamnya).
- Gate progres dikunci dari spec §7.2 dan **tidak ditambah/dikurangi** pada Tahap 5: (1) backup kuantitas wajib terikat entry; (2) foto during + after wajib pada **setiap** `ProgressEntry`; (3) foto before wajib **hanya** pada entry pertama per `RabItem` per `RabRevision`; (4) shop drawing `Approved` untuk item berflag `requires_shop_drawing`, diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval (§14.1 butir 4); (5) lab/QC kondisional per flag `requires_lab_test`/`requires_qc_inspection` adalah **Tahap 6** — Tahap 5 menegakkan gate 1–4 yang sudah ada dan menyiapkan titik ekstensinya secara eksplisit (lihat butir lab/QC di bawah), **tidak** membuat entitas lab/QC palsu dan **tidak** mengklaim gate flag sudah ditegakkan. Status foto/backup yang memenuhi gate adalah `Submitted`/`Approved` (`DocumentAttachment::GATE_STATUSES` existing, dibaca lewat `DocumentAttachmentService::usableForGate`); approval opname menandai **foto-foto yang disyaratkan** (during/after setiap entry, before pada entry pertama) menjadi `Approved` lewat `DocumentAttachmentService::markApproved` (spec §5.5, §7.2) — `backup_quantity` sengaja dibiarkan `Submitted` (approval kuantitas adalah approval entry-nya, bukan status dokumen backup-nya).
- **Definisi "entry pertama" (spec §7.2, dikunci di sini):** pasangan dihitung per `RabItem` (satu `RabItem` hidup dalam tepat satu `RabRevision`, sehingga `rab_item_id` menentukan pasangannya). Entry **bukan** entry pertama bila ada entry predecessor untuk `RabItem` yang sama — predecessor = entry lain yang lebih dulu menurut `(created_at, id)` **dan** berstatus `Submitted`/`Approved`, **atau** entry `Draft` yang sudah masuk kelompok opname yang sama yang sedang diajukan (`opname_period_id` sama, bukan null). Entry `Draft` yang belum dikelompokkan tidak pernah menghitung sebagai predecessor (kewajiban before berpindah mengikuti entry non-`Draft` pertama; entry yang kelompoknya ditolak kembali `Draft` dan lepas dari kelompok sehingga kewajiban berpindah ke entry `Submitted` berikutnya — pola §7.2 persis). `RabRevision` baru (VO, §7.4) mempunyai `RabItem` baru sehingga entry pertamanya kembali wajib foto before.
- **Kumulatif progres fail-closed:** kumulatif terhitung = jumlah `period_volume` entry `Approved` untuk `RabItem` yang sama. Nilai cadangan yang dijaga pada create/update `Draft` dan pada submit kelompok adalah `Approved + Submitted` (entry `Submitted` kelompok lain sudah menahan volume) ditambah volume kandidat — bila melebihi `RabItem.volume` → `DomainException('PROGRESS_VOLUME_EXCEEDED')`, diperiksa di dalam transaksi dengan baris `RabItem` terkunci `lockForUpdate` (pola kunci existing `StockService::issue`/`RabRevisionService`). `% fisik = kumulatif_approved / volume RabItem × 100` dihitung bcmath pola bobot Tahap 2 (`bcmul(bcdiv($cum, $volume, 6), '100', 4)` — `RabRevisionService` baris 798); tidak ada float di boundary mana pun.
- **Titik gerbang periode dikunci (spec §5.6, §5/§7):** `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` existing (hierarki `(branch, project) → (branch, ALL) → (ALL, project) → (ALL, ALL)`; tanpa kandidat → `PERIOD_NOT_DEFINED`, kandidat mana pun bukan `Open` → `PERIOD_CLOSED` — kedua mode terverifikasi pada kode master) dipanggil pada **posting**, bukan pada `Draft` kasar: (a) `DailyReportService::submit` untuk `report_date`; (b) `OpnamePeriodService::submitForApproval` untuk `progress_date` **setiap** entry; (c) finalisasi approval opname memeriksa ulang setiap `progress_date` yang sama. Pembuatan/edit `DailyReport`/`ProgressEntry` `Draft` (online maupun hasil sinkron yang lolos validasi sinkron — lihat pengecualian sinkron berikut) **tidak** memanggil `ensureOpen`. **Pengecualian sinkron (keputusan builder dari §14.1 butir 7):** endpoint sinkron memeriksa `ensureOpen` untuk `report_date` dan setiap `progress_date` sebagai detektor konflik **sebelum** create apa pun per item — payload offline yang tiba saat periodenya sudah terkunci masuk antrean konflik untuk koreksi manual, bukan menjadi `Draft` server yang mustahil diposting. Manual `Draft` online asimetris secara sadar: ia masih diedit di kantor dan gerbang postingnya tetap mengigit pada (a)–(c).
- Tanggal input **baru** pada tahap ini wajib parse ketat `Y-m-d` pola `ScheduleService::parseDate` (`app/Domains/Engineering/Services/ScheduleService.php:605`, `DateTimeImmutable::createFromFormat('!Y-m-d', ...)` + round-trip sama persis, penolakan `ValidationException` per field); helper lax `ContractService::normalizeDate` **dilarang** untuk input baru tahap ini; setiap service baru menulis helper privat ketatnya sendiri mengikuti pola duplikasi existing per service. Demikian pula setiap kuantitas/angka baru wajib lolos regex string desimal `^\d+(\.\d+)?$` (sesudah trim) **sebelum** masuk bcmath apa pun — notasi eksponen (`1e3`), tanda, dan pemisah ribuan ditolak sebagai `ValidationException` per field, tidak pernah dinormalisasi diam-diam oleh parser bcmath.
- Proyek `Closed` read-only (spec §5.7): semua mutasi lapangan baru menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project)` (`app/Domains/Platform/Support/AssertsProjectNotClosed.php`) di service pemiliknya — sebelum `storeFile`/alokasi nomor pada jalur bernomor/berberkas. Baca/view tetap boleh. Policy `update` menolak record milik proyek `Closed` dan aksi generik Filament digerbang visibilitasnya (pola final Tahap 3 Task 3); select proyek pada form resource baru mengecualikan `Closed` sejak awal. Tidak ada jalur buka-kembali proyek `Closed`.
- Penugasan baru anti-arsip (ruling lintas tahap): entitas master yang ditugaskan ke catatan lapangan **baru** wajib ada, tidak terarsip (`deleted_at` null), dan untuk master berflag `is_active` (`Worker`, `Subcontractor`, `Equipment` — semua default `true` terverifikasi di model master) berstatus aktif; lookup service berjalan tanpa global scope konteks ambient tetapi mengecualikan trashed, lalu memeriksa relasi scope terhadap proyek (se-company; `branch_id` master null atau sama dengan `branch_id` proyek). Berlaku untuk `Worker`/`Subcontractor`/`Equipment`/`RabItem` pada pembuatan dan pemeriksaan ulang titik posting yang relevan.
- `DocumentAttachment` adalah satu-satunya mekanisme berkas (spec §5.5): tipe bukti progres yang **sudah ada** di `DocumentAttachment::TYPES` master (13 nilai, terverifikasi di `app/Domains/Documents/Models/DocumentAttachment.php:34`): `'photo_before'`, `'photo_during'`, `'photo_after'`, `'backup_quantity'` — **tidak ada penambahan `TYPES` dan tidak ada migrasi** pada task bukti mana pun. Pembuatan/transisi lampiran hanya lewat `DocumentAttachmentService` (`storeFile` → `attach` → `submit`, pola `ShopDrawingService::submitForApproval` termasuk cleanup kunci kanonis bila `attach` gagal); path klien tidak pernah dipercaya (pola validasi path kanonis Task 1 Tahap 3 di dalam `attach()` existing).
- Nomor dokumen opname per company × cabang × proyek × jenis × tahun, unik dan tidak pernah dipakai ulang, lewat `DocumentNumberService::next(...)` existing (format default `'{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, `{SEQ}` 6 digit) dengan protokol P-12: **seluruh validasi selesai sebelum alokasi**, alokasi **sebelum** `DB::transaction` penulis dibuka. Titik alokasi dikunci: nomor `opname_period` saat `OpnamePeriod` dibuat (Task 4). `DailyReport`/`ProgressEntry`/`ManpowerEntry`/`EquipmentEntry`/`FieldSyncConflict` **tidak** bernomor dokumen — laporan harian teridentifikasi unik oleh `(project_id, report_date)` dan entry oleh `RabItem` + tanggalnya; opname adalah satu-satunya dokumen formal periode yang menjadi dasar termin Tahap 7 sehingga wajib bernomor.
- `AuditLog` append-only before/after (spec §5.4): model Tahap 5 memakai `HasAuditLog`; transisi domain **kelompok** (`OpnamePeriod`) menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain (pola Tahap 1–4), sedangkan transisi **entry** akibat submit/approve/reject kelompok dibiarkan ditulis observer generik `updated` existing (tanpa event domain kedua, tanpa penekanan) — satu baris per perubahan bisnis per entitas, tidak dobel. Transisi `DailyReport` (`submitted`, `locked`) adalah transisi domain service sendiri sehingga memakai pola manual yang sama.
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): domain `Field` membaca master/RAB/proyek lewat model relasi untuk pemeriksaan penugasan se-scope proyek dan memanggil service pemilik (`DocumentAttachmentService`, `DocumentNumberService`, `ApprovalService`, `PeriodLockService`, `ShopDrawingService`) — tidak ada query silang bebas ke tabel domain lain untuk menulis data miliknya. `ShopDrawingService` dikonsumsi **read-only** lewat dua method publik existingnya; implementor Task 4–5 dilarang mengubah semantik keduanya.
- **Keputusan stok (eksplisit, menutup kalimat roadmap Tahap 4):** tidak ada konsumsi material otomatis dari progres pada Tahap 5. Verifikasi spec §6e: `ProgressEntry` hanya memuat volume periode/kumulatif, `measured_by`/`verified_by`, foto, dan catatan hari — tidak ada baris pemakaian material. `StockService::issue(array $data, User $actor): StockMovement` existing (Tahap 4) tetap dipakai manual lewat resource stok existing; membangun stock-out dari progres tanpa kunci spec akan menciptakan hutang stok fiktif. Frasa roadmap Tahap 4 "di sinilah `StockService::issue` dipanggil dari pemakaian pekerjaan" **tidak** diikuti plan ini dan dinyatakan di sini sebagai keputusan sadar, bukan kelupaan.
- **Keputusan transmittal (deferred dari Tahap 3, diputus di sini — Task 8):** gerbang status attachment ditegakkan **hanya pada `send()`**, bukan pada `addLine()`/`create`. Hanya attachment berstatus `Submitted`/`Approved` (`DocumentAttachment::GATE_STATUSES`, diperiksa lewat `DocumentAttachmentService::satisfiesGate(DocumentAttachment): bool` existing) boleh terkirim; selain itu `DocumentTransmittalService::send` menolak `DomainException('TRANSMITTAL_ATTACHMENT_NOT_USABLE')` sebelum transisi. Justifikasi produk: transmittal `Draft` adalah persiapan internal (§6j: transmittal adalah tanda terima/**pengiriman** — perbuatan hukumnya adalah SEND, dan pada SEND itulah penerima luar melihat berkas); menggerbang `addLine` akan memaksa submit-sebelum-rakit dan mematahkan alur persiapan yang sah serta fixture terintegrasi Tahap 3. Risiko sadar yang diterima: daftar baris `Draft` dapat memuat attachment `Draft` yang terlihat internal sampai SEND — tidak ada efek eksternal apa pun sebelum `Sent`, dan pemeriksaan ulang di dalam transaksi `send` menutup jendela attachment yang berubah status (`Rejected`/`Superseded`) antara rakit dan kirim.
- **Batas lab/QC Tahap 5 (titik ekstensi bernama, bukan gate palsu):** kolom flag `RabItem.requires_lab_test`/`requires_qc_inspection` existing **tidak** diperiksa oleh kode Tahap 5 mana pun. Satu-satunya titik yang disiapkan adalah method publik `ProgressEvidenceService::assertGateSatisfied(ProgressEntry $entry): void` (Task 3) — Tahap 6 menambahkan pemeriksaan flag di dalam method yang sama (atau method pendamping yang dipanggilnya) tanpa mengubah pemanggilnya di Task 4–5. Jangan membuat model/tabel/service lab/QC/NCR pada tahap ini.
- **Batas bukti PWA:** pengujian Tahap 5 mensimulasikan payload sinkron lewat HTTP feature test (`actingAs` + `UploadedFile::fake()`); tidak ada browser automation, tidak ada uji service-worker runtime. Yang dipin test fitur adalah kontrak server (route, bentuk respons per item, idempotensi, konflik) dan keberadaan/isi aset PWA statis.
- Di luar cakupan Tahap 5 (jangan dibangun di plan ini): inspeksi/QC & uji lab & NCR & sertifikat hasil lab (Tahap 6 — Task 3 hanya menamai titik ekstensinya), K3 (Tahap 6), absensi/upah lapangan (Tahap 6), termin/invoice/kas & pelunasan hutang pembayaran (Tahap 7 — entry `Approved` tahap ini **hanya** menjadi dasar yang dapat dibaca Tahap 7), dashboard owner/deviasi/kurva-S actual & ekspor (Tahap 8), notifikasi (Tahap 8), konsumsi stok otomatis dari progres (keputusan stok di atas), kompresi/thumbnail foto (spec §3.3 — jalur `storeFile` existing tanpa kompresi dipertahankan pada tahap ini; hardening tahap akhir).
- Soft-delete/arsip untuk data operasional lapangan (laporan, entry progres, kelompok opname), bukan hapus fisik (spec §5.7); tidak ada aksi hapus generik pada resource Tahap 5 — koreksi `Draft` lewat `updateDraft`, koreksi pasca-`Submitted` lewat reject kelompok lalu kelompokkan ulang.
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **Kumulatif progres menembus volume `RabItem`** — dua `Draft`/`Submitted` konkuren (atau dua entry item yang sama dalam satu kelompok) masing-masing lolos terhadap `Approved` saja sehingga total `Approved` akhir > volume RAB dan termin Tahap 7 lahir dari volume fiktif (implikasi spec §6e, §7.2 butir 1); test: `test_cumulative_reserved_volume_cannot_exceed_rab_item_volume` di Task 2 dan pemeriksaan ulang reservasi dalam kelompok di `test_submit_rechecks_reserved_volume_for_group` Task 4.
2. **Kewajiban foto before salah pasang** — entry pertama per `RabItem` per `RabRevision` lolos approve tanpa before, atau entry kedua justru digate before dan pekerjaan terhenti tanpa dasar spec (implikasi §7.2, §14.1); test: `test_first_entry_without_before_photo_is_rejected_but_second_entry_is_not_gated` dan `test_before_obligation_moves_after_group_rejection_releases_first_entry` di Task 3.
3. **Sinkron menggandakan atau menimpa data server** — payload offline yang sama terkirim dua kali (atau respons hilang sehingga klien mengirim ulang) melahirkan `DailyReport`/`ProgressEntry`/attachment ganda, atau payload yang tiba sesudah periode terkunci/revisi tersupersede menimpa persetujuan server (implikasi §3.2, §9.4, §14.1 butir 7); test: `test_sync_replay_of_same_client_uuid_does_not_duplicate_anything` dan `test_sync_into_locked_period_or_superseded_revision_goes_to_conflict_queue` di Task 6.
4. **Shop drawing gate hanya diperiksa sekali** — drawing `Approved` saat entry dibuat tetapi berubah status (disupersede/ditolak pada jalur attachment) sebelum approval final, atau sebaliknya flag terpasang pada item sesudah `Draft` dibuat, sehingga approval final meloloskan pekerjaan berflag tanpa drawing `Approved` (implikasi §5.3, §6c, §14.1 butir 4); test: `test_submit_and_final_approval_both_enforce_shop_drawing_gate` di Task 5 (gambar disupersede antara submit dan approve → approve ditolak, entry tetap `Submitted`).
5. **Transmittal terkirim membawa attachment `Draft`/`Rejected`** — gerbang SEND baru Tahap 5 terlewat pada jalur `create` dengan baris awal atau pada attachment yang berubah status sesudah `addLine`, sehingga berkas yang belum sah dikirim ke pihak luar sebagai bukti resmi (implikasi §6j, keputusan transmittal Global Constraints); test: `test_send_rejects_transmittal_with_non_gate_attachment` di Task 8.

---

## File Structure

Struktur mengikuti spec §11: domain baru di `app/Domains/Field/` dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), dan policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Lifecycle Tahap 5 yang tidak dikunci spec adalah keputusan builder eksplisit plan ini** (§15; spec §8 bukan DDL dan hanya mengunci status gate `Approved`): `DailyReport` `Draft → Submitted → Locked` (`Locked` otomatis saat entry di dalamnya `Approved`); `ProgressEntry` `Draft → Submitted → Approved` dengan reject kelompok mengembalikan entry ke `Draft` (bukan status `Rejected` — berbeda dari `RabRevision` yang reject-nya `Rejected`, karena entry adalah anggota kelompok yang dapat dikelompokkan ulang persis seperti baris yang lepas dari kelompoknya; satu-satunya status entry adalah tiga nilai itu); `OpnamePeriod` `Draft → Submitted → Approved|Rejected` (pola `RabRevision`: `Rejected` dapat diajukan ulang sesudah entry dikelompokkan ulang); `FieldSyncConflict` `Open → Resolved`. Tidak ada status di luar daftar ini.
- **`ProgressEntry` menempel pada `DailyReport`** (`daily_report_id` NOT NULL): laporan harian adalah wadah satu hari kerja per proyek (spec §6e, §9.4 langkah 1–3), sehingga entry progres, manpower, dan equipment berbagi tanggal dan kunci yang sama. Entry hanya dapat dibuat/diubah saat laporan induk `Draft`; entry hanya dapat dikelompokkan ke opname saat laporan induk `Submitted`; laporan terkunci (`Locked`) oleh handler approval begitu entry di dalamnya `Approved`.
- **Manpower orang-per-orang untuk pekerja, kru untuk subkon:** `ManpowerEntry` memuat tepat satu sumber — `worker_id` (orang per orang dari master `Worker`, `headcount` dipaksa 1) **atau** `subcontractor_id` + `headcount ≥ 1` (kru subkon yang orangnya tidak dicatat per nama). Keduanya sekaligus atau keduanya kosong ditolak. Ini menutup spec §6e "tenaga kerja harian" tanpa membangun absensi (Tahap 6).
- **Sinkron per item laporan:** satu item sinkron = satu `DailyReport` beserta seluruh manpower, equipment, progress entry, dan berkasnya, diproses dalam satu transaksi per item; kegagalan satu item tidak membatalkan item lain dalam batch yang sama. Identitas idempotensi adalah `client_uuid` di level laporan (dan di level entry sebagai kunci replay kedua) — bukan hash payload: payload replay dengan `client_uuid` sama selalu dijawab replay, tidak pernah dibandingkan isinya dan tidak pernah menimpa.
- Model baru Tahap 5 memakai `HasCompanyBranch` untuk pengisian scope saat create, `HasAuditLog` untuk audit, dan `SoftDeletes` — kecuali `ManpowerEntry`/`EquipmentEntry` yang barisnya diganti utuh oleh `updateDraft` laporan induknya (tetap `SoftDeletes` mengikuti pola baris anak Tahap 2–4; penggantian memakai hapus baris lama dalam transaksi yang sama seperti repeater relasi existing).

### Domain Field — `app/Domains/Field/` (spec §6e, §11)

- `Models/DailyReport.php` (`daily_reports`), `Models/ManpowerEntry.php` (`manpower_entries`), `Models/EquipmentEntry.php` (`equipment_entries`), `Services/DailyReportService.php`, `Policies/DailyReportPolicy.php`, `Filament/Resources/DailyReportResource.php` (+ pages; repeater manpower & equipment, aksi submit) — Task 1.
- `Models/ProgressEntry.php` (`progress_entries`), `Services/ProgressEntryService.php`, `Policies/ProgressEntryPolicy.php`, `Filament/Resources/ProgressEntryResource.php` (+ pages create/edit `Draft`) — Task 2.
- `Services/ProgressEvidenceService.php` — Task 3 (attach bukti + seluruh pemeriksaan gate §7.2; modify halaman create/edit `ProgressEntryResource` di task yang sama).
- `Models/OpnamePeriod.php` (`opname_periods`), `Services/OpnamePeriodService.php`, `Policies/OpnamePeriodPolicy.php`, `Filament/Resources/OpnamePeriodResource.php` (+ pages; aksi tambah/kurangi entry + submit) — Task 4.
- `Approvals/OpnamePeriodApprovalHandler.php` — Task 5 (registrasi di `PlatformServiceProvider`).
- `Models/FieldSyncConflict.php` (`field_sync_conflicts`), `Services/FieldSyncService.php`, `Http/Controllers/FieldSyncController.php`, `Policies/FieldSyncConflictPolicy.php`, `Filament/Resources/FieldSyncConflictResource.php` (list/view + aksi resolve) — Task 6.
- `Http/Controllers/FieldCaptureController.php`, `resources/views/field/capture.blade.php`, `public/manifest.webmanifest`, `public/sw.js`, `public/field/icon-192.png`, `public/field/icon-512.png` — Task 7. Modify `routes/web.php` pada Task 6 (route sinkron) dan Task 7 (route halaman tangkap).

### Perubahan domain existing

- `app/Domains/Documents/Services/DocumentTransmittalService.php` — Modify Task 8: gerbang `send()` (injeksi `DocumentAttachmentService`, pemeriksaan `satisfiesGate` fast-fail sebelum transaksi dan otoritatif di dalam transaksi terkunci).
- `app/Domains/Documents/Models/DocumentAttachment.php` — **tidak diubah** (tipe foto/backup sudah ada); `Services/ShopDrawingService.php` — **tidak diubah** (diconsumsi read-only).

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik (pola `<domain>.<resource>.<action>`): Task 1 `field.daily-reports.view/create/update`, Task 2 `field.progress-entries.view/create/update`, Task 4 `field.opname-periods.view/create/update`, Task 6 `field.sync-conflicts.view/update` (total katalog 121 → **132**). Anak laporan (manpower/equipment) memakai permission laporan induknya; attach bukti memakai `field.progress-entries.update`; aksi lifecycle digerbang permission `update` resource-nya + scope strict pada policy/service (pola aksi transmittal Tahap 3); pengajuan `opname_period` memakai `approvals.requests.submit` existing lewat `ApprovalRequestPolicy::submit(User, string $subjectKey): bool`. Task 3, 5, 7, 8 tidak menambah permission (endpoint sinkron digerbang `field.progress-entries.create` + `field.daily-reports.create` oleh controller Task 6).
- `database/factories/{DailyReport,ManpowerEntry,EquipmentEntry,ProgressEntry,OpnamePeriod,FieldSyncConflict}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1–4) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit.
- `tests/Feature/Field/{DailyReportTest,ProgressEntryTest,ProgressEvidenceTest,OpnamePeriodTest,OpnameApprovalTest,FieldSyncTest,FieldPwaCaptureTest,TahapLimaEndToEndTest}.php`.

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–9 di bawah adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-6-mutu-lab-k3-sdm.md` — Mutu/lab, K3, SDM lapangan (spec §6f–§6h): `QualityPlan`, inspeksi/RFI, `LabTest` kondisional per flag `requires_lab_test`, NCR, sertifikat, K3, `Attendance` + `PayrollEntry`; selesai bila item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin (titik ekstensinya: `ProgressEvidenceService::assertGateSatisfied` Task 3 plan ini).
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i): invoice/termin dari opname `Approved` (dasar bacanya: `OpnamePeriod` + `ProgressEntry.cumulative_volume` Task 5 plan ini), retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat, pelunasan `Payable`, AP/AR, budget vs actual per `RabItem`, biaya tidak langsung, tutup periode; selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8): dashboard, laporan owner, kurva-S rencana vs actual dari `% fisik` dan bobot `RabItem`, deviasi, ekspor Excel/PDF, email + WA modular, hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan route yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1+2+3+4 terintegrasi, **433 test** pada HEAD 5ef668d, terverifikasi 2026-12-12) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `ShopDrawingService::assertWorkAllowed(int $rabItemId): void` (lempar `DomainException('SHOP_DRAWING_NOT_APPROVED')`) dan `::gateAllowsWork(int $rabItemId): bool` (`app/Domains/Engineering/Services/ShopDrawingService.php:201,224` — sengaja **lebih ketat** dari gate foto: hanya attachment `shop_drawing` berstatus `Approved` pada `RabItem` yang lolos, `Submitted` tidak cukup; read-only tanpa aktor); `DocumentAttachment::TYPES` = `['photo_before','photo_during','photo_after','backup_quantity','signed_minutes','shop_drawing','material_certificate','delivery_note','lab_result','invoice_document','technical_specification','correspondence_letter','other']` (13 nilai) dengan konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED` dan `GATE_STATUSES = [Submitted, Approved]`; `DocumentAttachmentService::storeFile(UploadedFile $file, int $companyId): string`, `::attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment` (urutan validasi type → konteks company → pola path kanonis → proyek target → alokasi nomor; wajib dipanggil di dalam `CompanyContext::runWith` scope subjek), `::submit(int $attachmentId, int $actorId): DocumentAttachment`, `::markApproved(int $attachmentId, int $actorId): DocumentAttachment` (hanya dari `Submitted`), `::usableForGate(string $attachableType, int $attachableId, string $type): bool`, `::satisfiesGate(DocumentAttachment $attachment): bool`, `::assertProjectTargetUsable(?int $projectId, int $companyId): void`; `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest` (guard `APPROVAL_ALREADY_PENDING` per pasangan subjek — pengajuan kedua saat `Pending` ditolak di sana, bukan di service pemanggil), `::approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep`, `::reject(int $requestId, int $actorId, string $reason): ApprovalStep`; interface `ApprovalSubjectHandler::onApproved(ApprovalRequest,int): void`/`onRejected(ApprovalRequest,int,string): void` dan `ApprovalSubjectHandlerRegistry::register(string, ApprovalSubjectHandler): void`/`handlerFor(string): ?ApprovalSubjectHandler` (registrasi existing di `PlatformServiceProvider::boot` baris 151–159 untuk `RabRevision` dan `MaterialApproval` — pola persis yang ditiru Task 5); `ApprovalConfigService::resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array` dan `::seedDefault(string, int, array): ApprovalChainConfig`; `ApprovalRequestPolicy::submit(User $user, string $subjectKey): bool`; `RabRevisionService::submitForApproval/markApprovedByApproval/markRejectedByApproval` dan `MaterialApprovalService::markApprovedByApproval/markRejectedByApproval` sebagai pola handler (muat terkunci `lockForUpdate`, wajib `Submitted`, tepat satu audit manual, service diselesaikan lazy `app(...)` di handler); `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` (kedua mode fail-closed di Global Constraints); `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` dan `::format(...)` dengan signature sama plus `int $sequence` sebelum `$template`, `DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, `{SEQ}` zero-pad 6 digit; `RabItem::computedAmount(): string` (bcmul volume×harga 2dp), kolom `volume` decimal:4, `weight_percent` decimal:4, flag boolean `requires_shop_drawing`/`requires_lab_test`/`requires_qc_inspection`, relasi `rabRevision()`/`project()`; `RabRevision` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED`; `Project` konstanta `STATUS_DRAFT|ACTIVE|CLOSED` dan `currency_code`; `Contract::currentValue(): string` (konteks nilai kontrak, tidak dikonsumsi langsung plan ini); `StockService::issue(array $data, User $actor): StockMovement`, `::onHandQuantity(int $projectId, int $materialId, string $currencyCode): string`, `::recordAdjustment(...)` — **tidak dikonsumsi** plan ini (keputusan stok Global Constraints); trait `AssertsProjectNotClosed::assertProjectNotClosed(Project $project): void` (protected di trait, lempar `DomainException('PROJECT_CLOSED')`); `ChecksCompanyBranch::withinScope(User, Model): bool` (strict) dan `::withinReadScope(User, Model): bool` (lenient); `CompanyScopedUniqueRule::usingCompanyScope(): Closure` (pola unik se-company untuk validasi form bila diperlukan); master `Worker`/`Subcontractor`/`Equipment` masing-masing `SoftDeletes` + `is_active` boolean + `company_id`/`branch_id` nullable (`Worker.trade`, `Subcontractor.specialization`, `Equipment.category`); `DocumentTransmittalService::create(array, User): DocumentTransmittal`, `::addLine(int, int, User, ?string): DocumentTransmittalLine`, `::send(int, User): DocumentTransmittal`, `::confirmReceipt(int, User): DocumentTransmittal` (Task 8 hanya mengubah `send()`); helper privat existing yang menjadi pola: `ScheduleService::parseDate(mixed, string): string` (ketat Y-m-d, disalin privat per service), rumus bobot bcmath `RabRevisionService` baris 798; helper `TestCase::useCompanyContext(User $user): void`.

### Task 1: Laporan harian `DailyReport` dengan manpower & equipment harian

**Files:**
- Create: `app/Domains/Field/Models/DailyReport.php`, `app/Domains/Field/Models/ManpowerEntry.php`, `app/Domains/Field/Models/EquipmentEntry.php`, `app/Domains/Field/Services/DailyReportService.php`, `app/Domains/Field/Policies/DailyReportPolicy.php`, `app/Domains/Field/Filament/Resources/DailyReportResource.php` (+ pages; repeater manpower & equipment, aksi submit)
- Create: migrasi tabel `daily_reports`, `manpower_entries`, `equipment_entries`; `database/factories/{DailyReport,ManpowerEntry,EquipmentEntry}Factory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `field.daily-reports.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Field/DailyReportTest.php` (baru)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; `PeriodLockService::ensureOpen` **hanya** pada `submit()` (Global Constraints); trait `AssertsProjectNotClosed`; `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints). **Tidak ada** `ApprovalService`/subject_key, nomor dokumen, `ensureOpen`, atau berkas pada task ini selain `ensureOpen` di `submit`.
- Produces:
  - `App\Domains\Field\Models\DailyReport` (`daily_reports`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `report_date` date, **unique `(project_id, report_date)`** di tingkat DB, `status` (`Draft`|`Submitted`|`Locked` — konstanta `STATUS_DRAFT`/`STATUS_SUBMITTED`/`STATUS_LOCKED`, default `Draft`), `reported_by` FK `users` (pelapor = aktor create), `weather` nullable, `work_summary` nullable, `obstacles` nullable (kendala lapangan), `instructions` nullable (instruksi lapangan), `submitted_at` nullable datetime, `locked_at` nullable datetime, `client_uuid` nullable char(36) **unique** (diisi Task 6; kolom lahir di task ini). Relasi: `project()`, `reporter(): BelongsTo<User>` (FK `reported_by`), `manpowerEntries(): HasMany<ManpowerEntry>` (terurut `id`), `equipmentEntries(): HasMany<EquipmentEntry>` (terurut `id`), `progressEntries(): HasMany<ProgressEntry>` (relasi dideklarasikan Task 2 pada model ini? — **tidak**: relasi `progressEntries()` ditambahkan Task 2 dengan satu baris Modify pada file model ini). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Field\Models\ManpowerEntry` (`manpower_entries`): `company_id`, `branch_id` nullable (turunan header), `daily_report_id` FK cascade, `worker_id` nullable FK `workers`, `subcontractor_id` nullable FK `subcontractors`, `headcount` unsigned int default 1, `trade` nullable (snapshot peran/kru bebas), `notes` nullable. Relasi: `dailyReport()`, `worker()`, `subcontractor()`. Trait sama dengan header.
  - `App\Domains\Field\Models\EquipmentEntry` (`equipment_entries`): `company_id`, `branch_id` nullable, `daily_report_id` FK cascade, `equipment_id` FK `equipment`, `operating_hours` decimal(8,2) bcmath skala 2, `notes` nullable. Relasi: `dailyReport()`, `equipment()`. Trait sama dengan header.
  - `App\Domains\Field\Services\DailyReportService`:
    ```php
    public function create(array $data, User $actor): DailyReport; // $data: project_id, report_date, weather?, work_summary?, obstacles?, instructions?, manpower_entries?[], equipment_entries?[], client_uuid? (hanya sinkron Task 6; form UI tidak mengirimnya)
    public function updateDraft(int $dailyReportId, array $data, User $actor): DailyReport; // ganti field hari + seluruh manpower/equipment; hanya Draft
    public function submit(int $dailyReportId, User $actor): DailyReport; // Draft -> Submitted; ensureOpen(report_date)
    public function lockByApprovedProgress(int $dailyReportId, int $actorId): void; // hanya handler approval Task 5
    ```
    Semantik dikunci:
    - Semua method memuat proyek/header tanpa global scope lalu memeriksa aktor `withinScope` strict terhadap proyek/header (pelanggaran → `AuthorizationException`); proyek wajib tidak `Closed` (`PROJECT_CLOSED` sebelum tulis apa pun) dan tidak terarsip.
    - Validasi hari (dipakai `create` dan `updateDraft`, tanpa tulis apa pun): `report_date` wajib parse ketat Y-m-d pola `ScheduleService::parseDate` else `ValidationException` field `report_date` (helper lax dilarang); unique `(project_id, report_date)` di antara record tidak terarsip — pelanggaran → `DomainException('DAILY_REPORT_DUPLICATE_DATE')` (dicek service **dan** ditegakkan unique DB sebagai backstop); `client_uuid` bila terisi (jalur sinkron) wajib format UUID dan belum dipakai laporan lain (`ValidationException` field `client_uuid`; unique DB sebagai backstop).
    - Validasi manpower per baris (dipakai keduanya, tanpa tulis): tepat satu sumber terisi — `worker_id` XOR `subcontractor_id` — else `ValidationException` field `manpower_entries.{i}`; worker wajib ada tanpa trashed, `is_active`, se-company dengan proyek dan `branch_id` null atau sama dengan branch proyek else `DomainException('MANPOWER_WORKER_NOT_USABLE')`; subkon sama else `DomainException('MANPOWER_SUBCONTRACTOR_NOT_USABLE')`; untuk worker `headcount` dipaksa 1 (nilai lain → `ValidationException` field `manpower_entries.{i}.headcount`); untuk subkon `headcount` wajib integer ≥ 1; worker yang sama dua kali dalam satu laporan → `DomainException('MANPOWER_DUPLICATE_WORKER')`.
    - Validasi equipment per baris: equipment wajib dapat dipakai dengan pemeriksaan yang sama else `DomainException('EQUIPMENT_NOT_USABLE')`; `operating_hours` wajib lolos regex desimal Global Constraints dengan paling banyak 2 digit desimal (tidak dibulatkan diam-diam), dinormalisasi bcmath skala 2, `> 0` dan `≤ 24` else `ValidationException` field `equipment_entries.{i}.operating_hours`.
    - `create`: validasi penuh → satu `DB::transaction` membuat header `Draft` (`reported_by` = aktor) + seluruh baris anak.
    - `updateDraft`: header wajib `Draft` (`DomainException('DAILY_REPORT_NOT_DRAFT')`); validasi penuh yang sama termasuk unique tanggal terhadap record lain; transaksi mengganti seluruh baris manpower/equipment (hapus lama, tulis baru) dan field hari.
    - `submit`: hanya `Draft` (selain itu `DAILY_REPORT_NOT_DRAFT`); `ensureOpen(companyId, branchId proyek, projectId, report_date)` **sebelum** tulis; efek `Submitted` + `submitted_at`, satu baris audit manual event `submitted` (suppress observer generik, pola transisi Tahap 1–4). Isi laporan beku sesudah `Submitted` (Task 2–4 bergantung pada ini).
    - `lockByApprovedProgress`: muat terkunci `lockForUpdate`; dari `Draft` atau `Submitted` → `Locked` + `locked_at` (jalur handler Task 5 selalu dari `Submitted`, tetapi method tidak meledak pada `Draft`); satu audit manual `locked`.
  - Policy: `viewAny`/`view` oleh `field.daily-reports.view` (+ `withinReadScope` untuk `view`); `create` oleh `.create`; `update` oleh `.update` + `withinScope` strict + proyek bukan `Closed` (dipakai juga gerbang visibilitas aksi submit). **Tidak ada** permission `delete` dan tidak ada aksi hapus generik (laporan salah tanggal dikoreksi lewat `updateDraft` selagi `Draft`).
  - Resource: create page memanggil `DailyReportService::create` (form: proyek — opsi mengecualikan `Closed` — `report_date`, `weather`, `work_summary`, `obstacles`, `instructions`, repeater `manpower_entries` dengan select worker/subkon terfilter aktif via closure query + `headcount`/`trade`, repeater `equipment_entries` dengan select equipment terfilter aktif + `operating_hours`); halaman edit hanya untuk `Draft` memanggil `updateDraft`; aksi tabel `submit` (visible bila `Draft` + `can update`) yang memanggil service.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_persists_daily_report_with_manpower_and_equipment(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
    $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
    $subcon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
    $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);

    $report = app(DailyReportService::class)->create([
        'project_id' => $project->id,
        'report_date' => '2026-03-05',
        'weather' => 'Hujan ringan',
        'manpower_entries' => [
            ['worker_id' => $worker->id],
            ['subcontractor_id' => $subcon->id, 'headcount' => 6, 'trade' => 'Bekisting'],
        ],
        'equipment_entries' => [['equipment_id' => $equipment->id, 'operating_hours' => '7.50']],
    ], $actor);

    $this->assertSame('Draft', $report->status);
    $this->assertSame(2, $report->manpowerEntries()->count());
    $this->assertSame(1, $report->manpowerEntries()->whereNotNull('worker_id')->first()->headcount);
    $this->assertSame('7.50', $report->equipmentEntries()->first()->operating_hours);
}

public function test_second_report_on_same_project_date_is_rejected(): void
{
    // Laporan kedua (project_id, report_date) sama -> DomainException
    // DAILY_REPORT_DUPLICATE_DATE, pada create maupun updateDraft yang
    // memindahkan tanggal menabrak laporan lain.
}
```

Tambahan wajib di file yang sama: `test_submit_requires_open_period_and_freezes_report` (periode `Closed`/tidak terdefinisi untuk `report_date` → `PERIOD_CLOSED`/`PERIOD_NOT_DEFINED` sebelum status berubah; submit sukses menulis tepat satu audit `submitted`; `updateDraft` sesudah `Submitted` → `DAILY_REPORT_NOT_DRAFT`), `test_manpower_requires_exactly_one_usable_source` (worker+subkon sekaligus, keduanya kosong, worker terarsip/nonaktif, `headcount` subkon 0, worker ganda → kode exception Interfaces), `test_equipment_hours_are_strict_decimal_within_a_day` (`'1e1'`, `'25'`, `'0'` → `ValidationException` field `equipment_entries.0.operating_hours`), `test_invalid_report_date_formats_are_rejected` (`'05/03/2026'`, `'2026-02-30'` → field `report_date`), `test_closed_project_rejects_create`, `test_out_of_scope_actor_cannot_create` (aktor branch lain/company lain → `AuthorizationException`), dan test Livewire submit `CreateDailyReport` (header `Draft` + baris anak terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DailyReportTest`
Expected: FAIL — domain `Field`, model/service laporan harian belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat ketiga migrasi + factory + model (konstanta status), service dengan urutan validasi hari → validasi anak → guard Closed → satu transaksi dan seluruh kode exception Interfaces (helper privat ketat `parseDate` pola `ScheduleService`, validasi desimal regex pola Global Constraints), policy, resource lewat service (repeater anak, aksi submit), permission katalog, registrasi panel + policy di provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DailyReportTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/DailyReportFactory.php \
  database/factories/ManpowerEntryFactory.php database/factories/EquipmentEntryFactory.php \
  tests/Feature/Field/DailyReportTest.php
git commit -m "feat: laporan harian dengan manpower dan equipment"
```

### Task 2: `ProgressEntry` fondasi — volume per RabItem, kumulatif, dan % fisik

**Files:**
- Create: `app/Domains/Field/Models/ProgressEntry.php`, `app/Domains/Field/Services/ProgressEntryService.php`, `app/Domains/Field/Policies/ProgressEntryPolicy.php`, `app/Domains/Field/Filament/Resources/ProgressEntryResource.php` (+ pages create/edit `Draft`)
- Create: migrasi tabel `progress_entries`; `database/factories/ProgressEntryFactory.php`
- Modify: `app/Domains/Field/Models/DailyReport.php` (tambah relasi `progressEntries()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `field.progress-entries.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Field/ProgressEntryTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (`DailyReport` + `DailyReportService` — entry dibuat di bawah laporan `Draft`); `RabRevision::STATUS_APPROVED`, `RabItem.volume` decimal:4; rumus bobot bcmath `RabRevisionService` baris 798; pola kunci baris `lockForUpdate` existing (`StockService::issue`). **Tidak ada** `ensureOpen` pada task ini (Draft kasar, Global Constraints), **tidak ada** approval/berkas (Task 3–5), **tidak ada** konsumsi stok.
- Produces:
  - `App\Domains\Field\Models\ProgressEntry` (`progress_entries`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `daily_report_id` FK NOT NULL, `rab_item_id` FK NOT NULL, `opname_period_id` nullable FK (diisi Task 4), `measured_by` FK `users` NOT NULL (aktor pembuat, atau user terpilih yang tervalidasi), `verified_by` nullable FK `users` (diisi Task 5 saat `Approved`), `progress_date` date, `period_volume` decimal(18,4) (`> 0`, skala 4 pola `RabItem.volume`), `cumulative_volume` decimal(18,4) nullable (snapshot kumulatif `Approved` sesudah entry ini — diisi Task 5), `notes` nullable, `status` (`Draft`|`Submitted`|`Approved` — konstanta `STATUS_DRAFT`/`STATUS_SUBMITTED`/`STATUS_APPROVED`, default `Draft`), `client_uuid` nullable char(36) **unique**, `submitted_at` nullable datetime (diisi/di kosongkan Task 4–5), `approved_at` nullable datetime (diisi Task 5). Relasi: `project()`, `dailyReport()`, `rabItem()`, `opnamePeriod()` (Task 4), `measurer(): BelongsTo<User>` (FK `measured_by`), `verifier(): BelongsTo<User>` (FK `verified_by`), relasi bukti `attachments(): MorphMany<DocumentAttachment>` terfilter keempat tipe bukti dideklarasikan Task 3 pada model ini; task ini hanya mendeklarasikan relasi di atas. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\Field\Services\ProgressEntryService`:
    ```php
    public function create(array $data, User $actor): ProgressEntry; // $data: daily_report_id, rab_item_id, progress_date, period_volume, measured_by?, notes?, client_uuid?
    public function updateDraft(int $progressEntryId, array $data, User $actor): ProgressEntry; // hanya Draft pada laporan Draft
    public function cumulativeApprovedVolume(int $rabItemId): string; // jumlah Approved, bcmath skala 4
    public function physicalPercent(int $rabItemId): string; // kumulatif Approved / volume RabItem × 100, skala 4
    ```
    Semantik dikunci:
    - Semua method memuat laporan/item tanpa global scope lalu memeriksa aktor `withinScope` strict terhadap proyek (pelanggaran → `AuthorizationException`); proyek wajib tidak `Closed` dan tidak terarsip.
    - `create`/`updateDraft` validasi bersama (tanpa tulis apa pun kecuali kunci di bawah): laporan induk ada dan berstatus `Draft` (selain itu `DomainException('PROGRESS_REPORT_NOT_DRAFT')`); `rab_item_id` ditemukan tanpa trashed dan `project_id`-nya sama dengan proyek laporan (selain itu `DomainException('PROGRESS_RAB_ITEM_MISMATCH')`); revisi induk item wajib `Approved` — revisi `Draft`/`Submitted`/`Rejected`/`Superseded`/hilang-terarsip → `DomainException('RAB_REVISION_NOT_APPROVED')` (kode yang sama dengan `ShopDrawingService`, spec §9.2 langkah 4); `progress_date` wajib parse ketat Y-m-d; `period_volume` wajib lolos regex desimal dengan **paling banyak 4 digit desimal** (masukan lebih presisi ditolak, tidak dibulatkan diam-diam oleh bcmath), dinormalisasi skala 4, `> 0` else `ValidationException` field `period_volume`; `measured_by` bila terisi wajib menunjuk user tidak terarsip se-company dengan proyek else `ValidationException` field `measured_by` (bila kosong = aktor); `client_uuid` bila terisi wajib format UUID dan belum dipakai entry lain (unique DB sebagai backstop).
    - **Pemeriksaan volume fail-closed (di dalam satu `DB::transaction`, baris `RabItem` dikunci `lockForUpdate` lebih dulu):** cadangan = jumlah `period_volume` entry berstatus `Approved` atau `Submitted` untuk `rab_item_id` yang sama (tanpa trashed; pada `updateDraft` entry sendiri dikecualikan); bila `cadangan + period_volume kandidat > RabItem.volume` (bccomp skala 4) → `DomainException('PROGRESS_VOLUME_EXCEEDED')`. Pemeriksaan ulang kunci yang sama berjalan pada submit kelompok (Task 4) dan approval final (Task 5).
    - `updateDraft`: entry wajib `Draft` (`DomainException('PROGRESS_ENTRY_NOT_DRAFT')`) dan laporan induk tetap `Draft`; `daily_report_id`/`rab_item_id` boleh berpindah selama seluruh validasi di atas lolos terhadap pasangan baru.
    - `cumulativeApprovedVolume`: `0.0000` bila belum ada; hanya status `Approved`. `physicalPercent`: pola baris 798 `RabRevisionService` (`bcmul(bcdiv(cum, volume, 6), '100', 4)`); volume item `≤ 0` → `'0.0000'` (revisi `Approved` existing selalu bervolume > 0 per validasi Tahap 2, cabang ini hanya backstop anti-bagi-nol).
  - Policy: `viewAny`/`view` oleh `field.progress-entries.view` (+ `withinReadScope`); `create` oleh `.create`; `update` oleh `.update` + strict + proyek bukan `Closed` (gerbang edit `Draft` dan — Task 3 — attach bukti).
  - Resource: create page memanggil `ProgressEntryService::create` (form: laporan — opsi hanya laporan `Draft` milik aktor se-scope — select `RabItem` terfilter revisi `Approved` dari proyek laporan terpilih, `progress_date` default tanggal laporan, `period_volume`, `measured_by` select user se-company, `notes`); halaman edit hanya untuk `Draft` memanggil `updateDraft`. Belum ada field berkas pada task ini (Task 3 menambahkannya pada halaman yang sama).

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_entry_on_approved_revision_and_physical_percent(): void
{
    // Proyek + RabRevision Approved dengan satu RabItem volume '100.0000',
    // DailyReport Draft proyek yang sama, aktor se-scope.
    $entry = app(ProgressEntryService::class)->create([
        'daily_report_id' => $report->id,
        'rab_item_id' => $item->id,
        'progress_date' => '2026-03-05',
        'period_volume' => '37.5000',
    ], $actor);

    $this->assertSame('Draft', $entry->status);
    $this->assertSame($actor->id, $entry->measured_by);
    // % fisik hanya dari Approved: entry Draft belum dihitung.
    $this->assertSame('0.0000', app(ProgressEntryService::class)->physicalPercent($item->id));
    $this->assertSame('0.0000', app(ProgressEntryService::class)->cumulativeApprovedVolume($item->id));
}

public function test_cumulative_reserved_volume_cannot_exceed_rab_item_volume(): void
{
    // Item volume 100. Entry Approved 60 (factory langsung berstatus
    // Approved) + Draft kandidat 50 -> PROGRESS_VOLUME_EXCEEDED.
    // Kandidat tepat 40 berhasil. Sesudahnya kandidat 0.0001 lagi ->
    // PROGRESS_VOLUME_EXCEEDED (Draft lain tidak menahan volume,
    // sesuai definisi reservasi Interfaces).
}
```

Tambahan wajib di file yang sama: `test_entry_requires_approved_revision` (revisi `Draft`/`Rejected`/`Superseded` → `RAB_REVISION_NOT_APPROVED` pada create dan updateDraft), `test_entry_rejects_cross_project_item_and_non_draft_report` (`PROGRESS_RAB_ITEM_MISMATCH`; laporan `Submitted` → `PROGRESS_REPORT_NOT_DRAFT`), `test_period_volume_must_be_strict_decimal` (`'1e3'`, `'-5'`, `'0'`, dan `'1.23456'` — lebih dari 4 digit desimal ditolak, bukan dibulatkan diam-diam — masing-masing `ValidationException` field `period_volume`), `test_update_draft_only_for_draft_entry_on_draft_report`, `test_closed_project_and_out_of_scope_actor_are_rejected`, test Livewire submit `CreateProgressEntry`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ProgressEntryTest`
Expected: FAIL — model/service `ProgressEntry` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (konstanta status), service dengan urutan validasi → kunci `RabItem` → pemeriksaan reservasi → tulis (helper privat `parseDate` ketat dan validasi desimal regex+skala, pola duplikasi per service), policy, resource create/edit lewat service, permission katalog, registrasi panel + policy di provider, relasi `progressEntries()` pada `DailyReport`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ProgressEntryTest`
Run: `php artisan test --filter=DailyReportTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ProgressEntryFactory.php \
  tests/Feature/Field/ProgressEntryTest.php
git commit -m "feat: progress entry per RabItem dengan kumulatif tervolume"
```

### Task 3: Bukti progres — attach backup & foto serta pemeriksaan gate §7.2

**Files:**
- Create: `app/Domains/Field/Services/ProgressEvidenceService.php`
- Modify: `app/Domains/Field/Models/ProgressEntry.php` (relasi `attachments()` terfilter tipe bukti), `app/Domains/Field/Filament/Resources/ProgressEntryResource.php` (+ pages create/edit: field berkas bukti), `app/Domains/Field/Filament/Resources/Pages/CreateProgressEntry.php`, `.../EditProgressEntry.php` (pola nama mengikuti file existing task pemiliknya)
- Test: `tests/Feature/Field/ProgressEvidenceTest.php` (baru)

**Interfaces:**
- Consumes: Task 2 (`ProgressEntry` + policy `update`); pola berkas `ShopDrawingService::submitForApproval` (`storeFile` → `attach` → `submit` lampiran, cleanup kunci kanonis bila `attach` gagal, seluruh pemeriksaan bisnis sebelum `storeFile`); `DocumentAttachmentService::usableForGate(ProgressEntry::class, $id, $type)` dan `::markApproved(int, int)`; tipe existing `'photo_before'|'photo_during'|'photo_after'|'backup_quantity'` (**tanpa** menambah `TYPES`).
- Produces:
  - `App\Domains\Field\Services\ProgressEvidenceService`:
    ```php
    public function attachEvidence(int $progressEntryId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment;
    public function requiresBeforePhoto(ProgressEntry $entry): bool;
    public function assertGateSatisfied(ProgressEntry $entry): void;
    public function markRequiredPhotosApproved(ProgressEntry $entry, int $actorId): void; // hanya handler Task 5
    ```
    Semantik dikunci:
    - `attachEvidence`: entry dimuat tanpa global scope; aktor `withinScope` strict terhadap proyek entry; proyek tidak `Closed`; entry wajib `Draft` (selain itu `DomainException('PROGRESS_EVIDENCE_NOT_ATTACHABLE')`); `$type` wajib salah satu dari keempat tipe bukti (selain itu `ValidationException` field `type` dengan daftar pilihan). Urutan pola shop drawing dalam `runWith(scope entry, aktor)`: `storeFile($file, companyId)` → `attach(ProgressEntry::class, $id, $type, $key, $actorId, $issuer, $project->code, $branchId, $projectId)` dengan cleanup `Storage::disk('s3')->delete($key)` bila `attach` gagal → `submit(attachmentId, actorId)`; mengembalikan lampiran berstatus `Submitted`.
    - `requiresBeforePhoto`: persis definisi "entry pertama" Global Constraints — `true` bila tidak ada predecessor (entry lain `RabItem` sama, `(created_at, id)` lebih awal, tanpa trashed, berstatus `Submitted`/`Approved` **atau** `Draft` dengan `opname_period_id` sama dan tidak null dengan entry ini). Query memakai `withoutGlobalScopes()->whereNull('deleted_at')`.
    - `assertGateSatisfied`: urutan pemeriksaan tetap dan exception codes persis — backup: `usableForGate(..., 'backup_quantity')` else `DomainException('PROGRESS_BACKUP_REQUIRED')`; during else `'PROGRESS_PHOTO_DURING_REQUIRED'`; after else `'PROGRESS_PHOTO_AFTER_REQUIRED'`; before hanya bila `requiresBeforePhoto($entry)` else `'PROGRESS_PHOTO_BEFORE_REQUIRED'`. **Inilah titik ekstensi lab/QC Tahap 6** (Global Constraints): method ini hari ini hanya memeriksa bukti foto/backup; flag `requires_lab_test`/`requires_qc_inspection` sengaja tidak dibaca.
    - `markRequiredPhotosApproved`: untuk tipe `photo_during`/`photo_after` selalu, `photo_before` hanya bila `requiresBeforePhoto($entry)` — setiap attachment `Submitted` dari tipe itu pada entry ditandai lewat `DocumentAttachmentService::markApproved` (di dalam `runWith(scope entry, actorId)`); attachment yang sudah `Approved` dilewati diam-diam (idempoten saat approval diulang oleh retry transaksi? — approval hanya terjadi sekali per kelompok, cabang ini murni backstop); `backup_quantity` tidak disentuh.
  - Relasi model: `ProgressEntry::attachments(): MorphMany<DocumentAttachment>` terfilter `type in ('photo_before','photo_during','photo_after','backup_quantity')`, terbaru dulu (pola `RabItem::technicalSpecifications()`).
  - Resource: halaman create/edit `ProgressEntry` menerima field file `backup_quantity`, `photo_before`, `photo_during`, `photo_after` (masing-masing opsional pada `Draft` — kelengkapan ditegakkan gate, bukan form); sesudah entry tersimpan lewat `ProgressEntryService`, halaman memanggil `attachEvidence` per file terisi dalam urutan backup, before, during, after. Halaman view menampilkan daftar `attachments()` per tipe dengan statusnya.

- [ ] **Step 1: Tulis failing test**

```php
public function test_attach_evidence_stores_submitted_attachment_on_entry(): void
{
    Storage::fake('s3');
    $entry = /* Draft entry Task 2 pada laporan Draft */;
    $attachment = app(ProgressEvidenceService::class)->attachEvidence(
        $entry->id, 'photo_during', UploadedFile::fake()->image('during.jpg'), $actor,
    );

    $this->assertSame('Submitted', $attachment->status);
    $this->assertSame(ProgressEntry::class, $attachment->attachable_type);
    $this->assertSame($entry->id, $attachment->attachable_id);
    Storage::disk('s3')->assertExists($attachment->file_path);
}

public function test_first_entry_without_before_photo_is_rejected_but_second_entry_is_not_gated(): void
{
    // Entry pertama RabItem: backup+during+after Submitted, tanpa before
    //   -> assertGateSatisfied melempar PROGRESS_PHOTO_BEFORE_REQUIRED.
    // Entry kedua (sesudah yang pertama Submitted via factory) tanpa
    //   before, dengan backup+during+after -> lolos.
    // Entry pertama tanpa backup -> PROGRESS_BACKUP_REQUIRED (urutan
    //   kode pertama yang dilempar sesuai Interfaces).
}
```

Tambahan wajib di file yang sama: `test_before_obligation_moves_after_group_rejection_releases_first_entry` (entry pertama `Submitted` dalam kelompok membuat entry kedua bebas before; sesudah kelompoknya ditolak — disimulasikan dengan mengembalikan entry pertama ke `Draft` + `opname_period_id` null lewat factory forceFill persis efek Task 5 — entry kedua yang kemudian `Submitted` kembali wajib before), `test_draft_or_rejected_photos_do_not_satisfy_gate` (foto `Draft`/`Rejected`/`Superseded` → kode `*_REQUIRED` yang sesuai; `usableForGate` existing), `test_attach_rejects_non_draft_entry_unknown_type_and_closed_project` (`PROGRESS_EVIDENCE_NOT_ATTACHABLE`, `ValidationException` field `type`, `PROJECT_CLOSED` — ketiganya tanpa file tersisa di disk `Storage::fake` sesudah penolakan), `test_attach_failure_after_store_cleans_canonical_key` (tuas kegagalan `attach` — mis. tipe path tak valid lewat irisan service ditolak di pemeriksaan bisnis lebih dulu; cara konfirmed yang dikunci: aktor di luar scope ditolak **sebelum** `storeFile` sehingga `Storage::disk('s3')->assertDirectoryMissing('documents')`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ProgressEvidenceTest`
Expected: FAIL — `ProgressEvidenceService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat service dengan urutan pemeriksaan bisnis → `runWith` → `storeFile`/`attach`+cleanup/`submit`, query predecessor `requiresBeforePhoto`, `assertGateSatisfied`, `markRequiredPhotosApproved`; relasi `attachments()`; field berkas pada halaman create/edit resource yang memanggil service sesudah entry tersimpan.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ProgressEvidenceTest`
Run: `php artisan test --filter=ProgressEntryTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field tests/Feature/Field/ProgressEvidenceTest.php
git commit -m "feat: bukti progres backup dan foto dengan gate before entry pertama"
```

### Task 4: Pengelompokan opname per periode `OpnamePeriod` dan pengajuan approval

**Files:**
- Create: `app/Domains/Field/Models/OpnamePeriod.php`, `app/Domains/Field/Services/OpnamePeriodService.php`, `app/Domains/Field/Policies/OpnamePeriodPolicy.php`, `app/Domains/Field/Filament/Resources/OpnamePeriodResource.php` (+ pages; aksi tambah/kurangi entry + submit approval)
- Create: migrasi tabel `opname_periods`; `database/factories/OpnamePeriodFactory.php`
- Modify: `app/Domains/Field/Models/ProgressEntry.php` (relasi `opnamePeriod()` — FK lahir di Task 2), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `field.opname-periods.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Field/OpnamePeriodTest.php` (baru)

**Interfaces:**
- Consumes: Task 1–3 (`ProgressEntryService` reservasi volume, `ProgressEvidenceService::assertGateSatisfied`, laporan `Submitted` sebagai syarat grouping); `ShopDrawingService::assertWorkAllowed(int $rabItemId): void` existing (**read-only, tanpa perubahan service**); `ApprovalService::submit(OpnamePeriod::class, $id, 'opname_period', $actorId)` (guard `APPROVAL_ALREADY_PENDING` existing); `ApprovalRequestPolicy::submit` untuk gerbang UI; `DocumentNumberService::next(..., 'opname_period', at: period_start)` protokol P-12; `PeriodLockService::ensureOpen` per `progress_date`.
- Produces:
  - `App\Domains\Field\Models\OpnamePeriod` (`opname_periods`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `number` string NOT NULL unik, `period_type` (`Weekly`|`Monthly` — konstanta `PERIOD_TYPE_WEEKLY`/`PERIOD_TYPE_MONTHLY`), `period_start` date, `period_end` date, `status` (`Draft`|`Submitted`|`Approved`|`Rejected` — konstanta `STATUS_DRAFT`/`STATUS_SUBMITTED`/`STATUS_APPROVED`/`STATUS_REJECTED`, default `Draft`), `submitted_by` nullable FK `users`, `submitted_at` nullable datetime, `approved_by` nullable FK `users`, `approved_at` nullable datetime, `rejection_reason` nullable. Relasi: `project()`, `submitter(): BelongsTo<User>` (FK `submitted_by`), `approver(): BelongsTo<User>` (FK `approved_by`), `progressEntries(): HasMany<ProgressEntry>` (terurut `id`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\Field\Services\OpnamePeriodService`:
    ```php
    public function create(array $data, User $actor): OpnamePeriod; // $data: project_id, period_type, period_start, period_end
    public function addEntries(int $opnamePeriodId, array $progressEntryIds, User $actor): OpnamePeriod;
    public function removeEntries(int $opnamePeriodId, array $progressEntryIds, User $actor): OpnamePeriod;
    public function submitForApproval(int $opnamePeriodId, User $actor): ApprovalRequest;
    ```
    Semantik dikunci:
    - Scope + Closed: semua method memeriksa aktor `withinScope` strict terhadap proyek/kelompok dan proyek tidak `Closed` sebelum tulis/nomor (pelanggaran → `AuthorizationException`).
    - `create`: `period_type` wajib `Weekly`/`Monthly`; `period_start`/`period_end` wajib parse ketat Y-m-d dan `start ≤ end` else `ValidationException` field yang bersangkutan; **overlap ditolak** — kelompok lain proyek yang sama berstatus `Draft`/`Submitted`/`Approved` dengan rentang tumpang tindih → `DomainException('OPNAME_PERIOD_OVERLAP')` (kelompok `Rejected` tidak menghalangi; kelompok `Approved` menghalangi selamanya). Validasi penuh → `next(..., 'opname_period', at: period_start)` → satu transaksi membuat header `Draft`. Kegagalan validasi tidak membakar nomor. `ensureOpen` **tidak** dipanggil pada create (periode adalah rentang, bukan posting — postingnya adalah tanggal tiap entry saat submit).
    - `addEntries`: kelompok wajib `Draft` atau `Rejected` (selain itu `DomainException('OPNAME_PERIOD_NOT_EDITABLE')`); `progressEntryIds` tidak kosong; per entry — ditemukan tanpa trashed, `project_id` sama dengan proyek kelompok (selain itu `DomainException('PROGRESS_ENTRY_PROJECT_MISMATCH')`), berstatus `Draft` dan `opname_period_id` null (selain itu `DomainException('PROGRESS_ENTRY_ALREADY_GROUPED')`), laporan induknya `Submitted` (selain itu `DomainException('PROGRESS_REPORT_NOT_SUBMITTED')`), `progress_date` di dalam `[period_start, period_end]` (selain itu `DomainException('PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD')`), revisi induk `RabItem` tetap `Approved` (`RAB_REVISION_NOT_APPROVED`), dan reservasi volume per `RabItem` termasuk entry kelompok ini tidak melebihi volume (transaksi terkunci baris `RabItem` per item yang disentuh, pola Task 2). Efek: `opname_period_id` terisi; status entry tetap `Draft`.
    - `removeEntries`: kelompok wajib `Draft`/`Rejected` (`OPNAME_PERIOD_NOT_EDITABLE`); hanya entry `Draft` milik kelompok ini yang dilepas (`opname_period_id` → null); entry asing/diabaikan tanpa error parsial — seluruh operasi satu transaksi.
    - `submitForApproval`: dari `Draft` atau `Rejected` sesi pengajuan baru berjalan; dari `Submitted` method langsung mendelegasikan ke `ApprovalService::submit(...)` agar guard existing `APPROVAL_ALREADY_PENDING` yang menolak pengajuan kedua (pola persis cabang `STATUS_SUBMITTED` pada `RabRevisionService::submitForApproval`); dari `Approved` → `DomainException('OPNAME_PERIOD_NOT_SUBMITTABLE')`; kelompok wajib berisi ≥ 1 entry (`DomainException('OPNAME_PERIOD_EMPTY')`). Di dalam **satu transaksi terkunci** (kelompok `lockForUpdate`, lalu per item baris `RabItem` terkunci) urutan pemeriksaan per entry: revisi tetap `Approved` (`RAB_REVISION_NOT_APPROVED`) → `ProgressEvidenceService::assertGateSatisfied($entry)` (backup, during/after, before-bila-pertama) → `ShopDrawingService::assertWorkAllowed($entry->rab_item_id)` (`SHOP_DRAWING_NOT_APPROVED`) → `PeriodLockService::ensureOpen(..., $entry->progress_date)` → reservasi volume kelompok (`Approved` + `Submitted` kelompok lain + jumlah kelompok ini per item ≤ volume, else `PROGRESS_VOLUME_EXCEEDED`). Sukses: seluruh entry → `Submitted` + `submitted_at` (disimpan **tanpa** menekan audit observer — baris `updated` generik per entry, Global Constraints), kelompok → `Submitted` + `submitted_by`/`submitted_at` dengan tepat satu audit manual `submitted`, lalu `ApprovalService::submit(OpnamePeriod::class, $id, 'opname_period', $actorId)` dalam `runWith` scope kelompok. Pengajuan kedua saat request `Pending` ditolak guard existing `APPROVAL_ALREADY_PENDING` (pola `RabRevisionService::submitForApproval` — bila kelompok sudah `Submitted`, method tetap memanggil `ApprovalService::submit` agar guard itu yang bicara, dan test mempinnya).
  - Policy: `viewAny`/`view` oleh `field.opname-periods.view` (+ `withinReadScope`); `create` oleh `.create`; `update` oleh `.update` + strict + bukan `Closed`; method `submit(User $user, OpnamePeriod $period): bool` oleh `approvals.requests.submit` existing + strict + bukan `Closed` (gerbang aksi UI).
  - Resource: create page memanggil `OpnamePeriodService::create` (proyek mengecualikan `Closed`, `period_type` select, tanggal mulai/akhir); halaman view/edit menampilkan entry anggota + select entry layak kelompok (filter: `Draft`, belum berkelompok, proyek sama, laporan `Submitted`, tanggal dalam rentang — filter presentasi; penegakan tetap di service) dengan aksi `addEntries`/`removeEntries` dan aksi `submit` (visible bila `Draft`/`Rejected` + `can submit`) yang memanggil service.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_overlap_and_numbering(): void
{
    $period = app(OpnamePeriodService::class)->create([
        'project_id' => $project->id, 'period_type' => 'Monthly',
        'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
    ], $actor);

    $this->assertSame('KNS-JKT-PRJ001-OPNAME_PERIOD-2026-000001', $period->number);
    // Periode tumpang tindih (Draft lain) -> OPNAME_PERIOD_OVERLAP,
    // dan kegagalan itu tidak membakar nomor: create valid berikutnya
    // tetap 000002 untuk rentang tidak tumpang tindih.
}

public function test_submit_rechecks_reserved_volume_for_group(): void
{
    // Dua entry Draft item sama (30 + 30, item volume 100) dikelompokkan;
    // entry Submitted kelompok lain 50. Submit -> PROGRESS_VOLUME_EXCEEDED
    // dan tidak ada entry yang berubah status.
}
```

Tambahan wajib di file yang sama: `test_add_entries_requires_draft_submitted_report_entry_in_range` (laporan `Draft` → `PROGRESS_REPORT_NOT_SUBMITTED`; entry sudah berkelompok → `PROGRESS_ENTRY_ALREADY_GROUPED`; tanggal di luar rentang → `PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD`; lintas proyek → `PROGRESS_ENTRY_PROJECT_MISMATCH`), `test_submit_enforces_evidence_and_shop_drawing_and_period_gates` (tanpa foto after → `PROGRESS_PHOTO_AFTER_REQUIRED`; item berflag shop drawing tanpa drawing `Approved` → `SHOP_DRAWING_NOT_APPROVED`; tanggal entry pada periode `Closed` → `PERIOD_CLOSED` — ketiganya sebelum status entry berubah), `test_submit_marks_entries_submitted_and_second_submit_hits_pending_guard` (entry `Submitted` + `submitted_at`; audit: tepat satu `submitted` manual pada kelompok, baris `updated` generik pada entry; submit kedua selagi `Pending` → `APPROVAL_ALREADY_PENDING`), `test_closed_project_and_out_of_scope_actor_are_rejected`, test Livewire submit `CreateOpnamePeriod` dan aksi submit dari halaman view.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=OpnamePeriodTest`
Expected: FAIL — domain kelompok opname belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model, service (helper privat `parseDate` ketat; transaksi submit terkunci kelompok + item dengan urutan gate persis Interfaces), policy, resource lewat service, permission katalog, registrasi panel + policy di provider, relasi `opnamePeriod()` pada `ProgressEntry`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=OpnamePeriodTest`
Run: `php artisan test --filter=ProgressEvidenceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/OpnamePeriodFactory.php \
  tests/Feature/Field/OpnamePeriodTest.php
git commit -m "feat: kelompok opname periode dengan pengajuan approval"
```

### Task 5: Finalisasi approval opname — handler, entry Approved, foto Approved, laporan Locked

**Files:**
- Create: `app/Domains/Field/Approvals/OpnamePeriodApprovalHandler.php`, `app/Domains/Field/Services/OpnamePeriodApprovalService.php` (service finalisasi yang dipanggil handler — pola `RabRevisionService::markApprovedByApproval` dipisah agar file `OpnamePeriodService` Task 4 tetap satu tanggung jawab pengajuan)
- Modify: `app/Providers/PlatformServiceProvider.php` (registrasi handler `OpnamePeriod::class`)
- Test: `tests/Feature/Field/OpnameApprovalTest.php` (baru)

**Interfaces:**
- Consumes: Task 3–4 (`ProgressEvidenceService::assertGateSatisfied`/`markRequiredPhotosApproved`, `DailyReportService::lockByApprovedProgress`, kelompok `Submitted` + entry `Submitted`); `ApprovalService::approve/reject` existing (maker ≠ checker, scope strict, finalisasi handler di dalam transaksi approval); pola handler `RabRevisionApprovalHandler`/`MaterialApprovalApprovalHandler` (service diselesaikan lazy `app(...)` di dalam method); `ShopDrawingService::assertWorkAllowed` existing untuk pemeriksaan ulang final.
- Produces:
  - `App\Domains\Field\Services\OpnamePeriodApprovalService`:
    ```php
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void;   // hanya handler
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void; // hanya handler
    ```
    Semantik dikunci:
    - `markApprovedByApproval`: muat kelompok terkunci `lockForUpdate`, wajib `Submitted` else `DomainException('OPNAME_PERIOD_NOT_SUBMITTED')`. **Pemeriksaan ulang final persis submit** (satu transaksi, sebelum efek apa pun): per entry revisi tetap `Approved` → `assertGateSatisfied` → `assertWorkAllowed` → `ensureOpen(progress_date)` → reservasi `Approved + kelompok ini ≤ volume` per item dengan baris `RabItem` terkunci. Efek berurutan dalam transaksi yang sama (+ `runWith` scope kelompok/aktor untuk audit dan `markApproved` attachment): kelompok → `Approved` + `approved_by`/`approved_at` + `rejection_reason` null, tepat satu audit manual `approved`; per entry — `Approved` + `verified_by` = aktor + `approved_at` + `cumulative_volume` snapshot (kumulatif `Approved` sebelumnya + jumlah entry kelompok ini untuk item yang sama sampai entry ini menurut urutan `(created_at, id)`, bcmath skala 4); foto yang disyaratkan → `Approved` lewat `ProgressEvidenceService::markRequiredPhotosApproved`; setiap `DailyReport` unik yang menaungi entry → `DailyReportService::lockByApprovedProgress`. Entry disimpan tanpa menekan audit observer (baris `updated` generik per entry).
    - `markRejectedByApproval`: kelompok wajib `Submitted` (`OPNAME_PERIOD_NOT_SUBMITTED`); alasan wajib tidak kosong else `ValidationException` field `rejection_reason` (pola existing `ApprovalService::reject` sudah menolak alasan kosong lebih dulu — pemeriksaan ini backstop). Efek: kelompok → `Rejected` + `rejection_reason`, tepat satu audit manual `rejected`; per entry → kembali `Draft` + `opname_period_id` null + `submitted_at` null (lepas kelompok, dapat dikelompokkan ulang — termasuk ke kelompok `Rejected` yang sama lewat `addEntries` Task 4); foto tidak disentuh (tetap `Submitted`).
  - `App\Domains\Field\Approvals\OpnamePeriodApprovalHandler implements ApprovalSubjectHandler`: `onApproved` → `app(OpnamePeriodApprovalService::class)->markApprovedByApproval($request, $actorId)`; `onRejected` → `…->markRejectedByApproval($request, $actorId, $reason)` (lazy `app(...)`, pola existing). Didaftarkan di `PlatformServiceProvider::boot`: `app(ApprovalSubjectHandlerRegistry::class)->register(OpnamePeriod::class, app(OpnamePeriodApprovalHandler::class))`.
  - **Tidak ada** perubahan pada `OpnamePeriodService`, resource, permission, atau subject_key pada task ini (subject_key `opname_period` lahir di Task 4). Chain config untuk subject_key baru memakai `ApprovalConfigService` existing; bila chain belum dikonfigurasi, penolakan `APPROVAL_CHAIN_NOT_CONFIGURED` existing yang bicara (test mengkonfigurasikannya lewat seeder factory pola test Tahap 2/4).

- [ ] **Step 1: Tulis failing test**

```php
public function test_final_approval_approves_entries_photos_and_locks_report(): void
{
    // Kelompok Submitted berisi entry pertama lengkap (backup+before+
    // during+after Submitted) dan entry kedua lengkap (tanpa before).
    // Checker berbeda dari submitter meng-approve via ApprovalService.
    app(ApprovalService::class)->approve($request->id, $checker->id);

    $this->assertSame('Approved', $period->fresh()->status);
    $this->assertSame('Approved', $first->fresh()->status);
    $this->assertSame($checker->id, $first->fresh()->verified_by);
    $this->assertSame('40.0000', $first->fresh()->cumulative_volume);
    $this->assertSame('Approved', $first->attachments()->where('type', 'photo_before')->first()->status);
    $this->assertSame('Submitted', $first->attachments()->where('type', 'backup_quantity')->first()->status);
    $this->assertSame('Locked', $report->fresh()->status);
}

public function test_submit_and_final_approval_both_enforce_shop_drawing_gate(): void
{
    // Item berflag: submit ditolak selagi drawing belum Approved.
    // Drawing di-approve -> submit lolos. Drawing kemudian disupersede
    // (attachment Approved -> Superseded lewat factory forceFill persis
    // efek DocumentAttachmentService::supersede) -> approve final
    // ditolak SHOP_DRAWING_NOT_APPROVED; kelompok tetap Submitted,
    // entry tetap Submitted, tidak ada foto yang Approved.
}
```

Tambahan wajib di file yang sama: `test_rejection_returns_entries_to_draft_and_releases_group` (kelompok `Rejected` + alasan tersimpan; entry `Draft`, `opname_period_id` null, `submitted_at` null; laporan tetap `Submitted`; entry dapat dikelompokkan dan diajukan ulang — submit kelompok kedua sampai `Approved` berhasil), `test_maker_cannot_approve_own_opname` (executor sama dengan submitter → penolakan existing `ApprovalService`, status tidak berubah), `test_final_approval_rechecks_period_and_evidence` (periode ditutup antara submit dan approve → `PERIOD_CLOSED` dan approval gagal tanpa entry `Approved`; foto after berubah `Rejected` sesudah submit → `PROGRESS_PHOTO_AFTER_REQUIRED` pada approve), `test_cumulative_snapshot_accumulates_across_groups` (grup 1 approve 40 dari 100 → grup 2 approve 25 → snapshot grup 2 = `65.0000` dan `physicalPercent` = `65.0000`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=OpnameApprovalTest`
Expected: FAIL — handler/service finalisasi belum ada; approve tidak memfinalkan kelompok.

- [ ] **Step 3: Implementasi minimal**

Buat `OpnamePeriodApprovalService` (transaksi terkunci kelompok + item, pemeriksaan ulang final persis Interfaces, efek entry/foto/laporan, audit manual kelompok saja), handler lazy, registrasi provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=OpnameApprovalTest`
Run: `php artisan test --filter=OpnamePeriodTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field app/Providers/PlatformServiceProvider.php \
  tests/Feature/Field/OpnameApprovalTest.php
git commit -m "feat: finalisasi approval opname sampai entry approved"
```

### Task 6: Sinkronisasi offline server — endpoint idempotent dan antrean konflik

**Files:**
- Create: `app/Domains/Field/Models/FieldSyncConflict.php`, `app/Domains/Field/Services/FieldSyncService.php`, `app/Domains/Field/Http/Controllers/FieldSyncController.php`, `app/Domains/Field/Policies/FieldSyncConflictPolicy.php`, `app/Domains/Field/Filament/Resources/FieldSyncConflictResource.php` (list/view + aksi resolve)
- Create: migrasi tabel `field_sync_conflicts`; `database/factories/FieldSyncConflictFactory.php`
- Modify: `routes/web.php` (route `POST /field-sync/batch`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `field.sync-conflicts.view/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Field/FieldSyncTest.php` (baru)

**Interfaces:**
- Consumes: Task 1–3 service publik (`DailyReportService::create`, `ProgressEntryService::create`, `ProgressEvidenceService::attachEvidence` — sinkron **tidak** menulis model langsung dan **tidak** memanggil `submit`/approval mana pun); `PeriodLockService::ensureOpen` sebagai detektor konflik sinkron (Global Constraints); `ShopDrawingService::assertWorkAllowed` sebagai detektor konflik; migrasi kolom `client_uuid` dari Task 1–2. Kontrak payload dikunci di sini dan dikonsumsi Task 7 persis apa adanya:
  ```text
  POST /field-sync/batch (multipart, sesi web ter-auth, header X-CSRF-TOKEN)
  items: list<{
    client_uuid: uuid, project_id: int, report_date: 'Y-m-d',
    weather?, work_summary?, obstacles?, instructions?,
    manpower_entries: list<{worker_id?, subcontractor_id?, headcount?, trade?, notes?}>,
    equipment_entries: list<{equipment_id, operating_hours, notes?}>,
    progress_entries: list<{
      client_uuid: uuid, rab_item_id: int, progress_date: 'Y-m-d',
      period_volume: string desimal, measured_by?, notes?,
      files: { backup_quantity?: file, photo_before?: file, photo_during?: file, photo_after?: file }
    }>
  }>
  ```
  File multipart dikirim pada kunci `items.{i}.progress_entries.{j}.files.{type}`. Respons selalu HTTP 200 JSON `{ "results": [ { "client_uuid": ..., "status": "created|replayed|conflict", "daily_report_id": int|null, "progress_entry_ids": {uuid: id}, "reason": string|null } ] }` — kegagalan per item bukan kegagalan HTTP.
- Produces:
  - `App\Domains\Field\Models\FieldSyncConflict` (`field_sync_conflicts`): `company_id`, `branch_id` nullable, `project_id` nullable FK, `actor_id` FK `users`, `client_uuid` char(36) NOT NULL **unique**, `reason_code` string (kode exception penyebab: `PROJECT_CLOSED`, `PERIOD_CLOSED`, `PERIOD_NOT_DEFINED`, `RAB_REVISION_NOT_APPROVED`, `SHOP_DRAWING_NOT_APPROVED`, `PROGRESS_VOLUME_EXCEEDED`, `AUTHORIZATION_FAILED`, atau nama field `ValidationException` pertama), `payload` json (ringkasan payload **tanpa isi berkas** — nama file, tipe, dan ukuran saja), `status` (`Open`|`Resolved` — konstanta `STATUS_OPEN`/`STATUS_RESOLVED`, default `Open`), `resolved_by` nullable FK, `resolved_at` nullable datetime. Relasi: `project()`, `actor(): BelongsTo<User>` (FK `actor_id`), `resolver(): BelongsTo<User>` (FK `resolved_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\Field\Services\FieldSyncService`:
    ```php
    public function syncBatch(array $items, User $actor): array; // list hasil per item sesuai kontrak respons di atas
    public function resolveConflict(int $conflictId, User $actor): FieldSyncConflict; // Open -> Resolved; hanya menandai, tidak membuat data
    ```
    Semantik dikunci per item laporan, dalam **satu `DB::transaction` per item** (item batch lain tidak terpengaruh kegagalan item ini):
    1. `client_uuid` item wajib format UUID — tanpa UUID yang valid hasil = `conflict` dengan `reason` `SYNC_CLIENT_UUID_INVALID` dan **tidak** ada baris konflik (tidak ada kunci identitas untuk disimpan).
    2. **Replay:** `DailyReport` dengan `client_uuid` sama sudah ada → bila `company_id`-nya sama dengan company aktor (atau aktor platform) hasil `replayed` + `daily_report_id` + peta `progress_entry_ids` dari UUID entry yang ada; tidak ada create/update/attach apa pun. Bila company berbeda → konflik `SYNC_CLIENT_UUID_FOREIGN` (baris konflik tercatat atas company aktor, bukan pemilik data).
    3. **Validasi penuh sebelum create apa pun untuk item ini:** proyek ditemukan tanpa trashed, tidak `Closed`, aktor `withinScope` strict (kegagalan scope → `AUTHORIZATION_FAILED`); `ensureOpen(report_date)` dan `ensureOpen(progress_date)` setiap entry; per entry — revisi `Approved`, `assertWorkAllowed(rab_item_id)`, reservasi volume akan diperiksa service Task 2 di dalam transaksinya sendiri; tanggal/volume/manpower/equipment divalidasi service Task 1–2 (dipanggil, bukan diduplikasi).
    4. **Create lewat service kanonis:** `DailyReportService::create` (status `Draft`, `client_uuid` item), `ProgressEntryService::create` per entry (status `Draft`, `client_uuid` entry), `ProgressEvidenceService::attachEvidence` per berkas terisi (urutan backup, before, during, after) — foto dari sinkron masuk sebagai `Submitted` lewat `storeFile`→`attach` server-side; path/nama klien tidak pernah disimpan sebagai kunci. Bila langkah mana pun melempar, transaksi item rollback dan seluruh kunci S3 yang sempat dibuat item ini dihapus (service melacak kunci dari hasil `attachEvidence`+`storeFile` internal — implementor menampung `file_path` setiap attachment yang lahir sebelum kegagalan; nomor register attachment yang terbakar karena rollback diterima mengikuti protokol P-12 existing).
    5. **Konflik:** exception `DomainException`/`ValidationException`/`AuthorizationException` pada langkah 3–4 → buat (atau kembalikan yang sudah ada untuk UUID itu) `FieldSyncConflict` `Open` dengan `reason_code` dari exception dan ringkasan payload; hasil item `conflict`. Sinkron **tidak pernah** memanggil `submitForApproval`, `approve`, atau mengubah status apa pun selain lahirnya `Draft`.
    - `resolveConflict`: konflik wajib `Open` (selain itu `DomainException('SYNC_CONFLICT_NOT_OPEN')`); aktor strict terhadap record; efek `Resolved` + `resolved_by`/`resolved_at`, satu audit manual `resolved`. Koreksi data dilakukan manusia lewat resource `DailyReport`/`ProgressEntry` biasa atau antrean PWA baru (UUID baru) — resolve tidak membuat/mengubah data lapangan apa pun.
  - `FieldSyncController@store`: route `POST /field-sync/batch` bernama `field-sync.batch` dalam grup `web` existing (sesi + `SetCompanyContext` middleware existing); controller mengotorisasi `field.progress-entries.create` **dan** `field.daily-reports.create` (salah satu kurang → 403 sebelum pemrosesan batch), membaca `$request->all()` (termasuk file bersarang), memanggil `syncBatch($items, $request->user())`, mengembalikan JSON kontrak di atas. Tidak ada `routes/api.php` baru (bootstrap routing existing hanya `web` — keputusan: sinkron memakai guard sesi yang sama dengan panel Filament, bukan token API baru).
  - Policy konflik: `viewAny`/`view` oleh `field.sync-conflicts.view` (+ `withinReadScope`); `update` oleh `.update` + strict + proyek (bila terisi) bukan `Closed` (gerbang aksi resolve). Resource: list/view saja + aksi `resolve`; tanpa create/edit/hapus generik.

- [ ] **Step 1: Tulis failing test**

```php
public function test_sync_creates_draft_report_entries_and_submitted_photos(): void
{
    $this->actingAs($actor);
    $response = $this->post('/field-sync/batch', [
        'items' => [[
            'client_uuid' => $reportUuid, 'project_id' => $project->id, 'report_date' => '2026-03-05',
            'progress_entries' => [[
                'client_uuid' => $entryUuid, 'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05', 'period_volume' => '10.0000',
                'files' => [
                    'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf'),
                    'photo_during' => UploadedFile::fake()->image('during.jpg'),
                    'photo_after' => UploadedFile::fake()->image('after.jpg'),
                ],
            ]],
        ]],
    ]);

    $response->assertOk()->assertJsonPath('results.0.status', 'created');
    $this->assertSame('Draft', DailyReport::sole()->status);
    $this->assertSame('Draft', ProgressEntry::sole()->status);
    $this->assertSame(3, ProgressEntry::sole()->attachments()->where('status', 'Submitted')->count());
}

public function test_sync_replay_of_same_client_uuid_does_not_duplicate_anything(): void
{
    // POST payload yang sama persis dua kali. Kali kedua:
    // results.0.status = replayed, jumlah DailyReport/ProgressEntry/
    // DocumentAttachment tetap, dan tidak ada objek S3 baru
    // (Storage::fake('s3') -> daftar file sebelum/sesudah sama).
}
```

Tambahan wajib di file yang sama: `test_sync_into_locked_period_or_superseded_revision_goes_to_conflict_queue` (periode `report_date` `Closed` → hasil `conflict` reason `PERIOD_CLOSED`, nol `DailyReport` lahir, satu `FieldSyncConflict` `Open` dengan payload ringkas tanpa isi berkas; revisi `Superseded` → `RAB_REVISION_NOT_APPROVED`; sync ulang UUID yang sama yang masih konflik mengembalikan konflik yang sama tanpa baris kedua), `test_sync_item_failure_does_not_cancel_other_batch_items` (item pertama konflik volume, item kedua valid → hasil `[conflict, created]`, data item kedua utuh), `test_sync_never_approves_anything` (entry hasil sinkron `Draft`, tidak ada `ApprovalRequest` untuk subjek apa pun, foto `Submitted` bukan `Approved`), `test_sync_rejects_unauthenticated_and_underprivileged_actors` (tanpa login → redirect login; user tanpa satu permission → 403; aktor luar scope → konflik `AUTHORIZATION_FAILED` tanpa data), `test_resolve_conflict_only_marks_resolved` (setelah resolve, tidak ada `DailyReport` baru; resolve kedua → `SYNC_CONFLICT_NOT_OPEN`), test Livewire halaman view konflik + aksi resolve.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=FieldSyncTest`
Expected: FAIL — route/service sinkron belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model konflik, `FieldSyncService` (loop per item: replay → validasi detektor konflik → create lewat service kanonis dalam satu transaksi per item dengan pelacakan kunci S3 untuk cleanup → tangkap exception menjadi konflik), controller + route web, policy/resource konflik, permission katalog, registrasi panel + policy di provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=FieldSyncTest`
Run: `php artisan test --filter=ProgressEvidenceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field routes/web.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/FieldSyncConflictFactory.php \
  tests/Feature/Field/FieldSyncTest.php
git commit -m "feat: sinkron offline idempotent dengan antrean konflik"
```

### Task 7: PWA lapangan — manifest, service worker, halaman tangkap, dan antrean IndexedDB

**Files:**
- Create: `app/Domains/Field/Http/Controllers/FieldCaptureController.php`, `resources/views/field/capture.blade.php`, `public/manifest.webmanifest`, `public/sw.js`, `public/field/icon-192.png`, `public/field/icon-512.png`
- Modify: `routes/web.php` (route `GET /field/capture`)
- Test: `tests/Feature/Field/FieldPwaCaptureTest.php` (baru)

**Interfaces:**
- Consumes: kontrak payload & respons endpoint Task 6 persis apa adanya (`POST /field-sync/batch`, kunci file `items.{i}.progress_entries.{j}.files.{type}`, hasil per item `created|replayed|conflict`); master `Project`/`RabItem`/`Worker`/`Subcontractor`/`Equipment` untuk opsi server-rendered; keputusan Global Constraints: PWA hanya menaungi halaman tangkap lapangan, **bukan** shell admin Filament.
- Produces:
  - `FieldCaptureController@index`: route `GET /field/capture` bernama `field.capture` dalam grup `web` (auth sesi existing; tamu diarahkan ke login panel existing). Memuat untuk Blade: proyek yang dapat dibaca aktor (`withinReadScope`, mengecualikan `Closed` — filter PHP atas query `withoutGlobalScopes()->whereNull('deleted_at')` memakai trait `ChecksCompanyBranch`, pola controller existing), per proyek: `RabItem` dari revisi `Approved` saja, `Worker`/`Subcontractor`/`Equipment` aktif se-company yang kompatibel scope proyek, dan nama user login sebagai `measured_by` default. Mengembalikan view `field.capture` dengan token CSRF meta.
  - `public/manifest.webmanifest`: JSON dengan `name`/`short_name` ("ManPro Lapangan"), `start_url: "/field/capture"`, `scope: "/field/"`, `display: "standalone"`, `icons` merujuk `/field/icon-192.png` (192×192, `any`) dan `/field/icon-512.png` (512×512, `any`). Ikon adalah PNG biner ter-commit yang dibuat task ini (script GD sekali jalan oleh implementor; diperiksa test hanya keberadaan + dimensi terbaca via `getimagesize`).
  - `public/sw.js`: service worker bernama cache versi `manpro-field-v1`; `install` men-cache app shell halaman tangkap (`/field/capture`, manifest, kedua ikon); `fetch` — semua `POST` dan semua path `/field-sync/*` serta `/admin/*` **selalu network-only** (tidak pernah di-cache, tidak pernah dijawab dari cache); navigasi `GET` network-first dengan fallback ke cache `/field/capture` saat offline; aset statis same-origin (`script`/`style`/`image`) cache-first. Komentar berkas menyatakan batas ini persis (shell Filament Livewire yang terautentikasi sengaja di luar cache agar tidak pernah menyajikan halaman admin basi atau bocor antar sesi).
  - `resources/views/field/capture.blade.php`: satu halaman Blade mandiri (tanpa layout Filament) berisi: `<link rel="manifest">`, meta theme, registrasi `navigator.serviceWorker.register('/sw.js')` **hanya** pada halaman ini; formulir laporan (proyek select, `report_date`, cuaca, ringkasan, kendala, instruksi); baris progres dinamis (select `RabItem` terfilter proyek dari data server-rendered, `progress_date` default tanggal laporan, `period_volume`, empat input berkas — foto `accept="image/*" capture="environment"`, backup `accept="image/*,.pdf"`); baris manpower (worker **atau** subkon+`headcount`) dan equipment (`operating_hours`); tombol **Simpan offline** dan **Sinkronkan**. JavaScript inline vanilla:
    - `IndexedDB` basis `manpro-field`, object store `queue` (key `client_uuid` laporan): setiap simpan menulis satu item `{ client_uuid, fields, entries: [{ client_uuid, rab_item_id, progress_date, period_volume, files: [{ type, blob, name }] }], manpower, equipment, status: 'pending'|'synced'|'conflict', reason, created_at }` — `client_uuid` dihasilkan sekali per item/entry dan **tidak pernah** dibuat ulang selama item antrean hidup (koreksi konflik oleh pengguna = item antrean baru dengan UUID baru, sesuai Task 6).
    - **Sinkronkan** membangun `FormData` persis kontrak Task 6 untuk seluruh item `pending`, `fetch POST` dengan header `X-CSRF-TOKEN` dari meta; hasil per item: `created`/`replayed` → item dihapus dari antrean dan daftar antrean dirender ulang; `conflict` → item tetap dengan `status: 'conflict'` + `reason` terlihat pengguna (status sinkron yang terlihat adalah syarat §13 risiko sinyal buruk). Kegagalan jaringan membiarkan seluruh antrean `pending` apa adanya.
    - Daftar antrean ter-render dari IndexedDB setiap perubahan (UUID pendek, tanggal laporan, jumlah entry, status, alasan konflik).
  - **Batas pengujian dinyatakan di Interfaces dan di file test:** tidak ada browser automation; test fitur memverifikasi route ter-auth, isi Blade (penanda IndexedDB, kunci file kontrak, registrasi SW), manifest JSON valid, dan isi `sw.js` (pengecualian `/field-sync` pada fetch handler).

- [ ] **Step 1: Tulis failing test**

```php
public function test_capture_page_requires_auth_and_renders_offline_queue(): void
{
    $this->get('/field/capture')->assertRedirect();

    $this->actingAs($actor)->get('/field/capture')
        ->assertOk()
        ->assertSee('manpro-field')          // nama basis IndexedDB
        ->assertSee('/sw.js')                // registrasi service worker
        ->assertSee('capture="environment"') // input kamera foto
        ->assertSee($project->code)          // opsi proyek server-rendered
        ->assertDontSee($closedProject->code);
}

public function test_pwa_manifest_and_service_worker_exist_with_safe_scope(): void
{
    $manifest = json_decode(File::get(public_path('manifest.webmanifest')), true);
    $this->assertSame('/field/capture', $manifest['start_url']);
    $this->assertFileExists(public_path('field/icon-192.png'));
    $this->assertSame([192, 192], array_slice(getimagesize(public_path('field/icon-192.png')), 0, 2));

    $sw = File::get(public_path('sw.js'));
    $this->assertStringContainsString('/field-sync', $sw); // selalu network-only
    $this->assertStringContainsString('manpro-field-v1', $sw);
}
```

Tambahan wajib di file yang sama: `test_capture_page_only_offers_approved_revision_items_and_active_masters` (item revisi `Draft`/`Superseded` dan worker nonaktif tidak muncul sebagai opsi), `test_capture_page_hides_other_company_projects` (proyek company lain tidak ter-render).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=FieldPwaCaptureTest`
Expected: FAIL — route halaman tangkap dan aset PWA belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat controller + route, Blade halaman tangkap dengan formulir dan seluruh JavaScript antrean IndexedDB/sinkron sesuai kontrak Task 6, manifest, service worker dengan batas cache persis Interfaces, kedua ikon PNG (script GD sekali jalan, file biner ter-commit).

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=FieldPwaCaptureTest`
Run: `php artisan test --filter=FieldSyncTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field/Http routes/web.php resources/views/field/capture.blade.php \
  public/manifest.webmanifest public/sw.js public/field \
  tests/Feature/Field/FieldPwaCaptureTest.php
git commit -m "feat: PWA lapangan dengan antrean offline IndexedDB"
```

### Task 8: Gerbang SEND transmittal — hanya attachment Submitted/Approved boleh terkirim

**Files:**
- Modify: `app/Domains/Documents/Services/DocumentTransmittalService.php` (konstruktor menambah `DocumentAttachmentService`; `send()` memeriksa setiap attachment baris)
- Test: `tests/Feature/Documents/DocumentTransmittalTest.php` (tambah test di file existing; sesuaikan fixture `send` yang memakai attachment `Draft` menjadi `Submitted` **hanya** bila test itu memang bermaksud mengirim — catat perubahan fixture di laporan task)

**Interfaces:**
- Consumes: keputusan transmittal Global Constraints (gerbang **hanya** pada `send()`, bukan pada `create`/`addLine`); `DocumentAttachmentService::satisfiesGate(DocumentAttachment): bool` existing (signature terverifikasi paragraf prasyarat); pola pemeriksaan ganda existing di `send()` (fast-fail di luar transaksi + otoritatif pada instance terkunci di dalam transaksi — pola yang sama diikuti agar dua `send` konkuren dan perubahan status di antara cek-kirim tidak lolos).
- Produces:
  - `DocumentTransmittalService::__construct(..., DocumentAttachmentService $attachmentService)` — dependensi baru diselesaikan container (pola injeksi service existing pada class yang sama).
  - Perilaku baru `send(int $transmittalId, User $actor): DocumentTransmittal`: sesudah pemeriksaan `Draft` + `TRANSMITTAL_NO_LINES` existing dan **sebelum** transisi/status apa pun, setiap `document_attachment_id` pada baris transmittal wajib `satisfiesGate` — attachment `Draft`/`Rejected`/`Superseded` mana pun → `DomainException('TRANSMITTAL_ATTACHMENT_NOT_USABLE')`, status tetap `Draft`, `sent_at` tetap null, tidak ada audit `sent`. Pemeriksaan yang sama diulang pada instance terkunci di dalam transaksi penulis (attachment dimuat ulang tanpa global scope di dalam transaksi).
  - `create()`/`addLine()`/`removeLine()`/`confirmReceipt()` **tidak berubah perilakunya** (baris `Draft` tetap boleh dirakit;Task 8 adalah task satu titik gerbang).

- [ ] **Step 1: Tulis failing test**

```php
public function test_send_rejects_transmittal_with_non_gate_attachment(): void
{
    // Transmittal Draft dengan satu baris attachment Draft.
    try {
        $service->send($transmittal->id, $actor);
        $this->fail('send dengan attachment Draft harus ditolak');
    } catch (DomainException $e) {
        $this->assertSame('TRANSMITTAL_ATTACHMENT_NOT_USABLE', $e->getMessage());
    }

    $this->assertSame('Draft', $transmittal->fresh()->status);
    $this->assertNull($transmittal->fresh()->sent_at);

    // Sesudah attachment di-submit (Submitted) -> send berhasil.
    // Attachment yang berubah Rejected sesudah addLine -> send ditolak lagi.
}
```

Tambahan wajib di file yang sama: `test_create_and_add_line_still_allow_draft_attachments_for_assembly` (merakit tetap boleh — gerbang hanya di SEND, keputusan Global Constraints), dan assertion audit: penolakan send tidak menulis audit `sent` (jumlah baris audit transmittal ber-event `sent` tetap nol).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentTransmittalTest`
Expected: FAIL — test baru gagal (send dengan attachment Draft saat ini berhasil); test existing tetap hijau pada titik ini.

- [ ] **Step 3: Implementasi minimal**

Tambah dependensi konstruktor, helper privat `assertAllLinesGateUsable(DocumentTransmittal $transmittal): void` yang memuat attachment per baris dan memeriksa `satisfiesGate`, panggil fast-fail di awal `send()` dan otoritatif di dalam transaksi terkunci sesudah pemeriksaan `Draft`/`NO_LINES`. Sesuaikan fixture test existing yang mengirim attachment `Draft` (bila ada) menjadi `Submitted` dalam task yang sama.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentTransmittalTest`
Run: `php artisan test --filter=DocumentRegisterTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents/Services/DocumentTransmittalService.php \
  tests/Feature/Documents/DocumentTransmittalTest.php
git commit -m "feat: gerbang send transmittal untuk attachment submitted/approved"
```

### Task 9: Bukti kriteria Tahap 5 — offline, sinkron tanpa dobel, opname tergate end-to-end

**Files:**
- Test: `tests/Feature/Field/TahapLimaEndToEndTest.php` (baru)
- Modify: hanya file pemilik gap wiring bila E2E menemukannya (policy/registrasi resource kurang, aksi resource belum memanggil service, route belum terdaftar) — tanpa fitur domain baru

**Interfaces:**
- Consumes: seluruh Task 1–8 (sinkron Task 6 sebagai simulasi offline per batas bukti Global Constraints, approval Task 5 lewat `ApprovalService`, gerbang transmittal Task 8 untuk satu skenario penutup). Tidak ada kode aplikasi baru pada task ini selain perbaikan wiring pemilik gap.
- Produces: bukti kriteria selesai Tahap 5 (spec §12): "laporan lapangan dibuat offline, tersinkron tanpa dobel, dan opname tanpa foto during/after — atau entry pertama tanpa foto before — tidak dapat di-approve."

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap5_criteria_offline_sync_to_approved_opname_without_duplicate(): void
{
    // Proyek contoh: RabRevision Approved dua item (satu berflag shop
    // drawing dengan drawing Approved, satu biasa), periode terbuka.
    // 1) Payload offline (POST /field-sync/batch, berkas fake):
    //    laporan + entry item biasa lengkap (backup+before+during+after)
    //    dan entry item berflag lengkap — status created, semua Draft,
    //    foto Submitted.
    // 2) Replay payload sama -> replayed, hitungan tidak berubah.
    // 3) Submit laporan, kelompokkan mingguan, submitForApproval,
    //    checker approve via ApprovalService.
    // 4) Assert: entry Approved + verified_by checker + cumulative
    //    snapshot benar per item, foto during/after/before Approved,
    //    backup tetap Submitted, laporan Locked, % fisik item =
    //    cumulative/volume bcmath.
}

public function test_opname_without_during_after_or_first_before_cannot_be_approved(): void
{
    // Entry tanpa foto after -> submitForApproval melempar
    // PROGRESS_PHOTO_AFTER_REQUIRED (approve tidak pernah tercapai).
    // Entry pertama tanpa before -> PROGRESS_PHOTO_BEFORE_REQUIRED.
    // Entry kedua item sama tanpa before -> submit+approve berhasil.
}
```

Tambahan wajib di file yang sama: `test_tahap5_closed_project_and_period_and_scope_gates` (proyek `Closed` menolak sinkron (konflik `PROJECT_CLOSED`) dan menolak create online; periode ditutup antara sinkron dan submit opname → `PERIOD_CLOSED` pada submit; aktor luar scope → konflik `AUTHORIZATION_FAILED` dan nol data), `test_tahap5_transmittal_send_gate_end_to_end` (foto hasil sinkron yang `Submitted` dapat dimasukkan baris transmittal dan SEND berhasil; attachment `Draft` pada transmittal lain ditolak SEND dengan `TRANSMITTAL_ATTACHMENT_NOT_USABLE`), dan assertion bahwa rantai bukti satu entry `Approved` dapat ditelusuri utuh: entry → `RabItem` → `RabRevision` → attachments per tipe (implikasi §17 kriteria sistem butir 2 untuk cakupan tahap ini).

- [ ] **Step 2: Jalankan test dan pastikan gagal/lulus sesuai wiring**

Run: `php artisan test --filter=TahapLimaEndToEndTest`
Expected: PASS bila seluruh wiring Task 1–8 benar; FAIL selektif menunjuk gap pemiliknya (perbaiki file pemilik gap di task ini dengan assertion yang sama — jangan menambah fitur).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru. Bila E2E menemukan gap wiring (policy belum terdaftar, aksi resource belum memanggil service, registrasi resource/policy/handler kurang, route sinkron/capture belum terdaftar), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite Tahap 5**

Run: `php artisan test --filter=TahapLimaEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1+2+3+4 (433 test) + Tahap 5 hijau. Ini adalah bukti kriteria selesai Tahap 5: laporan lapangan dibuat offline (payload Task 6), tersinkron tanpa dobel (replay Task 6/9), dan opname tanpa foto during/after — atau entry pertama tanpa foto before — tidak dapat di-approve (gate Task 3–5), ditambah penutup brief tahap ini (manpower/equipment harian, shop drawing diperiksa dua kali, gerbang periode pada posting, proyek `Closed` menolak, transmittal SEND tergate).

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Field/TahapLimaEndToEndTest.php # + file pemilik gap wiring bila Step 3 menemukannya
git commit -m "test: bukti kriteria tahap 5 pelaksanaan lapangan"
```

---

## Penutup plan

- Plan ini selesai bila Task 9 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal kelima dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang dikunci di sini dan tahap sebelumnya (nama status, exception code, signature service, subject_key `opname_period`, pola permission, semantik scope, titik `ensureOpen`, definisi entry pertama, keputusan stok dan transmittal) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
