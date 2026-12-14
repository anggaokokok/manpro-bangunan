# ManPro Tahap 6 — Mutu/Lab, K3, dan SDM Lapangan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 6 aplikasi ManPro — domain baru `Quality` (spec §6f: `QualityPlan`, inspeksi/RFI + berita acara, `LabTest` kondisional per flag `requires_lab_test` untuk beton/tanah/aspal/agregat, NCR, dan pemisahan tegas dari sertifikat material Tahap 4), `HSE` (spec §6g: inspeksi keselamatan, insiden + tindak lanjut, toolbox meeting + cek APD), dan `FieldHR` (spec §6h: `Attendance` per orang per hari dan `PayrollEntry` upah manual per periode) — serta mengintegrasikan gate mutu ke titik ekstensi bernama Tahap 5, `ProgressEvidenceService::assertGateSatisfied`, sehingga item berflag lab/QC dengan hasil atau NCR yang memblokir terbukti tidak dapat melewati gate opname pada submit **dan** finalisasi approval (kriteria selesai Tahap 6, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1–5 terintegrasi di master): tiga domain baru `app/Domains/Quality/`, `app/Domains/HSE/`, dan `app/Domains/FieldHR/` dibangun di atas fondasi existing tanpa jalur approval, penomoran, atau berkas baru di luar yang dikunci Global Constraints — bukti inspeksi/lab memakai `DocumentAttachmentService` existing dengan tipe yang **sudah ada** (`signed_minutes` untuk berita acara pemeriksaan, `other` untuk checklist/bukti inspeksi, `lab_result` untuk hasil lab; tidak ada penambahan `TYPES`), gate lab/QC/NCR disisipkan di dalam `ProgressEvidenceService::assertGateSatisfied` existing sesudah pemeriksaan foto/backup sehingga kedua pemanggilnya (`OpnamePeriodService::submitForApproval` dan finalisasi `OpnamePeriodApprovalService::markApprovedByApproval`) otomatis kena ekstensi tanpa perubahan perilaku pada pemanggil, dan penomoran hanya untuk `NonConformance` (`ncr`) dan `PayrollEntry` (`payroll`) lewat `DocumentNumberService` existing dengan protokol P-12. Semua angka baru adalah string decimal yang divalidasi regex sebelum bcmath; semua mutasi lewat service domain pemilik yang memeriksa scope strict + guard proyek `Closed` sebelum tulis, simpan berkas, atau alokasi nomor.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master). Tidak ada dependensi baru, tidak ada `ApprovalService` subject_key/handler baru, dan tidak ada perluasan endpoint sinkron PWA pada tahap ini (lihat Global Constraints).

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua record mutu Tahap 6 menempel pada `RabItem` dalam satu `RabRevision` di dalam satu `Project` bila record itu menyangkut pekerjaan — `QualityInspection.rab_item_id`, `LabTest.rab_item_id`, dan `NonConformance.rab_item_id` NOT NULL dan `project_id` selalu **diturunkan dari RabItem** (bukan dari form); tidak ada field beku `RabItem` (volume, harga, bobot, spesifikasi, flag) yang pernah ditulis domain `Quality`. `QualityPlan` adalah satu-satunya record mutu level proyek (`project_id` NOT NULL, `rab_item_id` nullable).
- Setiap entitas operasional Tahap 6 membawa `company_id` dan `branch_id` (nullable = level company, diturunkan dari proyek induknya) sejak migrasi pertama; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope; aktor platform (`company_id` null) tanpa filter daftar. Tabel keputusan untuk entitas Tahap 6:

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `QualityPlan` (baru, Task 1) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: create/update |
  | `QualityInspection` (baru, Task 1) | Lenient `withinReadScope` | Strict: create/updateDraft/attachEvidence/recordResult |
  | `LabTest` (baru, Task 2) | Lenient `withinReadScope` | Strict: create/updateDraft/attachResult/recordResult |
  | `NonConformance` (baru, Task 3) | Lenient `withinReadScope` | Strict: create/close |
  | `SafetyInspection`, `Incident` (baru, Task 5) | Lenient `withinReadScope` | Strict: create/completeFollowUp |
  | `ToolboxMeeting` (baru, Task 6) | Lenient `withinReadScope` | Strict: create |
  | `Attendance` (baru, Task 7) | Lenient `withinReadScope` | Strict: create/update |
  | `PayrollEntry` (baru, Task 8) | Lenient `withinReadScope` | Strict: create (tidak ada update — record kewajiban terposting) |
  | `ProgressEntry` opname existing (Task 4) | Lenient existing | Gate mutu baru ditegakkan di dalam `assertGateSatisfied` pada submit dan final existing; aktor submit/approve tetap diperiksa pemanggil existing |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2–5), resource menerapkan `getEloquentQuery()` lenient eksplisit (tanpa filter daftar untuk aktor platform), policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`, **132 permission terverifikasi pada master a4b67f2**) dengan pola `<domain>.<resource>.<action>`; permission baru ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Permission hanya di-seed bila permukaannya ada di resource (pola komentar katalog existing): aksi lifecycle memakai permission `update` resource-nya + scope strict service/policy, bukan permission aksi baru. Total akhir Tahap 6: **157** (132 + 25).
- **Tidak ada approval chain baru (verifikasi spec §5.3):** gate wajib yang dikunci blueprint hanya RAB, shop drawing, opname, material kritis, dan termin. Inspeksi, lab, NCR, K3, absensi, dan payroll **bukan** subjek `ApprovalRequest` — tidak ada subject_key baru, tidak ada handler baru, tidak ada registrasi `ApprovalSubjectHandlerRegistry` baru. Hasil inspeksi/lab/NCR adalah **field record** yang dibaca gate opname existing; pemisahan maker≠checker adalah milik approval opname (existing), bukan milik pencatatan hasil. Service mutu/K3/SDM tidak memeriksa nama peran (mis. "QC") — otorisasi adalah permission + scope strict di policy/service, pola semua service existing.
- **Gate mutu dikunci dari spec §7.2 butir 5 dan §9.5, urutan persis:** sesudah foto/backup existing (`backup_quantity` → `photo_during` → `photo_after` → `photo_before` bila entry pertama), di dalam `assertGateSatisfied` yang sama: (QC) bila `RabItem.requires_qc_inspection` — ada covering `Rejected` → `DomainException('QUALITY_INSPECTION_REJECTED')`, selain itu tidak ada covering `Accepted` ber-bukti → `DomainException('QUALITY_INSPECTION_REQUIRED')`; (Lab) bila `requires_lab_test` — ada covering `Fail` → `DomainException('LAB_TEST_FAILED')`, selain itu tidak ada covering `Pass` ber-bukti → `DomainException('LAB_TEST_REQUIRED')`; (NCR) ada covering `NonConformance` berstatus `Open` → `DomainException('NONCONFORMANCE_OPEN')`, **tanpa syarat flag** (keputusan di bawah). Gate shop drawing **tetap** langkah pemanggil terpisah sesudah `assertGateSatisfied` (`ShopDrawingService::assertWorkAllowed(int $rabItemId): void`, `app/Domains/Engineering/Services/ShopDrawingService.php:224` memakai `gateAllowsWork` `:201`) — urutan submit/final existing tidak berubah: revisi `Approved` → `assertGateSatisfied` (kini termasuk mutu) → shop drawing → `ensureOpen(progress_date)` → reservasi volume.
- **Definisi "menjangkau" (covering) — keputusan builder eksplisit dari spec §7.1/§7.2:** record mutu **menjangkau** `ProgressEntry` E bila dan hanya bila `record.rab_item_id = E.rab_item_id` **dan** (`record.progress_entry_id IS NULL` — berlaku level item — **atau** `record.progress_entry_id = E.id` — berlaku hanya untuk entry itu). Tidak ada perbandingan tanggal: `inspection_date`/`test_date`/`reported_date` tidak dibandingkan dengan `progress_date` maupun rentang opname; tanggal hanya dipakai untuk gerbang periode posting (butir periode di bawah). Justifikasi: taksonomi bukti §7.1 mengikat hasil inspeksi ke "`RabItem`/`ProgressEntry` terkait" dan hasil lab ke "`RabItem` berflag" — tautan eksplisit, bukan jendela tanggal — dan §7.2 butir 5 menuntut hasil "sudah ada", bukan hasil pada tanggal tertentu. Konsekuensi sadar yang diterima: satu hasil level-item `Accepted`/`Pass` dapat memenuhi beberapa entry item yang sama (kualifikasi item), sedangkan hasil tertaut-entry tidak pernah bocor ke entry saudara. Precedence fail-closed: **satu covering `Rejected`/`Fail` memblokir walau ada `Accepted`/`Pass` sebelumnya** — tidak ada konsep "hasil terakhir menang" yang dikarang.
- **Bukti lampiran adalah syarat hasil baik (fail-closed):** covering `Accepted` hanya memenuhi QC bila inspeksinya memiliki attachment gate-usable (`DocumentAttachmentService::usableForGate(QualityInspection::class, $id, 'signed_minutes'|'other')` — status `Submitted`/`Approved`) — berita acara/checklist adalah bukti menurut §7.1 ("Secara teknis semua bukti di atas disimpan melalui mekanisme `DocumentAttachment`"), bukan hiasan. Covering `Pass` hanya memenuhi lab bila ada `lab_result` gate-usable pada `LabTest`-nya. Sebaliknya covering `Rejected`/`Fail` memblokir **dengan atau tanpa** attachment (asimetri fail-closed disengaja). `Conditional` (Task 1) tidak memenuhi QC dan tidak memblokir spesifik — ia diperlakukan sebagai "belum ada hasil yang disyaratkan" (`QUALITY_INSPECTION_REQUIRED`); plan ini sengaja tidak mengarang semantik "Conditional ≈ Accepted" karena spec tidak menguncinya.
- **NCR manual, bukan otomatis (keputusan dari spec §6f/§9.5):** spec berkata kesesuaian yang gagal "**dicatat** sebagai `NonConformance`/NCR dengan tindak lanjut" — perbuatan mencatat oleh aktor, bukan pembuatan otomatis oleh sistem. Task 3 karena itu membuat `create` manual oleh aktor QC: tautan sumber `quality_inspection_id`/`lab_test_id` opsional (keduanya boleh kosong untuk observasi manual QC; bila terisi wajib menunjuk record item yang sama). Sistem **tidak** membuat NCR dari hasil `Rejected`/`Fail` — tetapi hasil gagal itu sendiri sudah memblokir gate secara langsung (butir gate di atas), sehingga lupa membuat NCR tidak pernah membuka gate. Efek blokir NCR: `Open` yang menjangkau entry memblokir (termasuk item **tanpa** flag lab/QC) berdasarkan §9.5 langkah 2 yang tidak bersyarat flag ("NCR yang memblokir mencegah opname item terkait menjadi `Approved`") — dibaca bersama §7.2 butir 5. Tutup hanya lewat `close` Task 3 (tindakan koreksi wajib + `closed_date` + penutup QC), status akhir `Closed`; tidak ada workflow berjenjang multi-level.
- **Titik gerbang periode dikunci (spec §5.6, pola posting Tahap 4/5):** `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` existing (`app/Domains/Platform/Periods/Services/PeriodLockService.php:45`; tanpa kandidat → `PERIOD_NOT_DEFINED`, kandidat mana pun bukan `Open` → `PERIOD_CLOSED`) dipanggil pada **posting bertanggal**, bukan pada Draft persiapan: (a) `QualityInspectionService::recordResult` untuk `inspection_date`; (b) `LabTestService::recordResult` untuk `test_date`; (c) `NonConformanceService::create` untuk `reported_date` dan `::close` untuk `closed_date`; (d) `SafetyInspectionService::create` untuk `inspection_date`, `IncidentService::create` untuk `incident_date`, `ToolboxMeetingService::create` untuk `meeting_date`; (e) `AttendanceService::create`/`update` untuk `work_date`; (f) `PayrollEntryService::create` untuk `period_start` **dan** `period_end` (keduanya — fail-closed pada kedua ujung rentang). Pembuatan/edit `Draft` inspeksi/lab **tidak** memanggil `ensureOpen`. `completeFollowUp` K3 **tidak** memanggil `ensureOpen` (penyelesaian tindak lanjut adalah timestamp operasional, bukan posting periode baru — tanggal faktanya sudah diposting saat create). Pemeriksaan ulang `ensureOpen(progress_date)` pada submit/final opname adalah milik Tahap 5 existing dan tidak berubah.
- Tanggal input **baru** pada tahap ini wajib parse ketat `Y-m-d` pola `ScheduleService::parseDate` (`app/Domains/Engineering/Services/ScheduleService.php:605`, `DateTimeImmutable::createFromFormat('!Y-m-d', ...)` + round-trip sama persis, penolakan `ValidationException` per field); helper lax `ContractService::normalizeDate` **dilarang** untuk input baru tahap ini; setiap service baru menulis helper privat ketatnya sendiri mengikuti pola duplikasi existing per service. Demikian pula setiap angka baru wajib lolos regex string desimal `^\d+(\.\d+)?$` (sesudah trim) **sebelum** masuk bcmath apa pun — notasi eksponen (`1e3`), tanda, dan pemisah ribuan ditolak sebagai `ValidationException` per field, tidak pernah dinormalisasi diam-diam.
- Proyek `Closed` read-only (spec §5.7): semua mutasi Tahap 6 menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project)` (`app/Domains/Platform/Support/AssertsProjectNotClosed.php:24`) di service pemiliknya — sebelum `storeFile`, alokasi nomor, atau tulis record apa pun. Baca/view tetap boleh. Policy `update` menolak record milik proyek `Closed` dan aksi generik Filament digerbang visibilitasnya (pola final Tahap 3); select proyek pada form resource baru mengecualikan `Closed` sejak awal. Tidak ada jalur buka-kembali proyek `Closed`.
- Penugasan baru anti-arsip (ruling lintas tahap): entitas yang ditugaskan ke record baru wajib ada, tidak terarsip (`deleted_at` null), dan untuk master berflag `is_active` (`Worker`, `Subcontractor` — keduanya default `true` terverifikasi di model master) berstatus aktif; lookup service berjalan tanpa global scope konteks ambient tetapi mengecualikan trashed, lalu memeriksa relasi scope terhadap proyek (se-company; `branch_id` master null atau sama dengan `branch_id` proyek). Berlaku untuk `RabItem`/`ProgressEntry`/`DailyReport` pada tautan mutu, `Worker`/`Subcontractor` pada absensi/upah, dan user rujukan (`requested_by`, `inspected_by`, `tested_by`, `opened_by` implisit aktor, `reported_by`, `led_by`, `recorded_by` pola `measured_by` existing: kosong = aktor, bila diisi wajib user se-company dengan proyek — `ValidationException` field yang bersangkutan).
- `DocumentAttachment` adalah satu-satunya mekanisme berkas (spec §5.5): **tidak ada penambahan `DocumentAttachment::TYPES` dan tidak ada migrasi attachment pada tahap ini.** Taksonomi aktual master (13 nilai, terverifikasi di `app/Domains/Documents/Models/DocumentAttachment.php:34`): `'photo_before'`, `'photo_during'`, `'photo_after'`, `'backup_quantity'`, `'signed_minutes'`, `'shop_drawing'`, `'material_certificate'`, `'delivery_note'`, `'lab_result'`, `'invoice_document'`, `'technical_specification'`, `'correspondence_letter'`, `'other'`. Pemetaan Tahap 6 dikunci: berita acara pemeriksaan = `signed_minutes` menempel pada `QualityInspection` (tidak ada entitas BA terpisah di §8 — BA adalah dokumen attachment berstatus pada inspeksi, dan `register_number`-nya dari jalur `attach` existing); checklist/bukti inspeksi lain = `other` pada `QualityInspection`; hasil lab = `lab_result` pada `LabTest`. Pembuatan/transisi lampiran hanya lewat `DocumentAttachmentService` (`storeFile` → `attach` → `submit`, pola `MaterialApprovalService::attachCertificate`/`ProgressEvidenceService::attachEvidence` termasuk cleanup kunci kanonis bila `attach` gagal dan seluruh pemeriksaan bisnis sebelum `storeFile`); path klien tidak pernah dipercaya (pola path kanonis di dalam `attach()` existing). Kolom `type` memang string bebas di DB, tetapi `attach()` menolak nilai di luar `TYPES` — karena itu pemetaan di atas adalah satu-satunya bacaan tanpa mengubah taksonomi kanonis.
- **Beda sertifikat material Tahap 4 vs LabTest Tahap 6 (dinyatakan eksplisit):** `material_certificate` pada `MaterialApproval` (Tahap 4) adalah submittal pabrikan/supplier yang menggerbang PO untuk material master berflag `is_critical` — tidak diubah, tidak digabung, dan tidak digantikan plan ini. `LabTest` Tahap 6 adalah uji pekerjaan per `RabItem` berflag `requires_lab_test` (beton/tanah/aspal/agregat) yang menggerbang opname — dua gate berbeda untuk dua objek berbeda; `LabTest` tidak membawa `material_id` dan tidak pernah memenuhi gate PO, `MaterialApproval` tidak pernah memenuhi gate lab opname.
- Penomoran Tahap 6 dikunci sempit: hanya `NonConformance` (tipe dokumen `'ncr'`, dialokasi saat `create`, `at: reported_date`) dan `PayrollEntry` (tipe `'payroll'`, dialokasi saat `create`, `at: period_start`) yang bernomor — keduanya adalah register formal: NCR adalah register koreksi yang dirujuk tindak lanjut, payroll adalah rekap kewajiban per orang per periode yang akan dibaca pembayaran Tahap 7. `QualityPlan`/`QualityInspection`/`LabTest`/`SafetyInspection`/`Incident`/`ToolboxMeeting`/`Attendance` **tidak** bernomor dokumen (teridentifikasi oleh proyek + item/tanggal + aktor pembuatnya; berkas buktinya sudah membawa `register_number` bucket `attachment` dari `attach()` existing). Protokol P-12 untuk keduanya: **seluruh validasi selesai sebelum alokasi** (termasuk kedua `ensureOpen` payroll dan `ensureOpen` create NCR), alokasi `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` existing (`app/Domains/Platform/Numbering/Services/DocumentNumberService.php:91`, format default `'{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'` `:45`, `{SEQ}` 6 digit) **sebelum** `DB::transaction` penulis dibuka; nomor teralokasi tidak pernah dipakai ulang walau transaksi penulis rollback (pola `OpnamePeriodService::create` baris 184–199). Nomor dari pihak eksternal (sertifikat lab eksternal) adalah teks bebas terpisah `external_certificate_number` pada `LabTest` — tidak pernah mengisi kolom nomor sistem mana pun (pola surat masuk Tahap 3 pada `ProjectCorrespondence`).
- **Payroll manual adalah satu-satunya bacaan jujur (verifikasi master aktual):** `Worker` hanya membawa `code`, `name`, `phone`, `trade`, `is_active` dan `Subcontractor` hanya `code`, `name`, `address`, `contact_name`, `contact_phone`, `specialization`, `is_active` (fillable terverifikasi di model master) — **tidak ada field wage/rate/tarif di master mana pun**, dan spec §14.1 butir 10 mengunci "`PayrollEntry` memakai nilai manual per entri, tanpa hitung BPJS/pajak". Karena itu `amount` adalah nilai manual per entri: tidak ada tarif×hari, tidak ada hitung dari `Attendance`, tidak ada BPJS/pajak/potongan apa pun. `amount` dinyatakan dalam mata uang proyek (`currency_code` disalin dari `Project.currency_code` saat create sebagai snapshot; tidak ada konversi kurs pada tahap ini karena nilai dimasukkan langsung dalam mata uang proyek). Payroll adalah **rekap kewajiban** kepada pekerja/subkon — **bukan** transaksi kas dan **bukan** `Payable` Tahap 4: tidak ada FK ke `payables`, tidak ada panggilan `PayableService`, dan pembayaran upah tetap domain keuangan Tahap 7 yang akan membaca `PayrollEntry` sebagai sumber kewajiban. Duplikat (orang, periode) identik **diperbolehkan** sebagai baris kewajiban terpisah (mis. upah bertahap) — yang dicegah sistem adalah angka dari rumus karangan, bukan jumlah baris manual.
- **Attendance adalah entri terpisah dari manpower, bukan turunan (keputusan dari pola Task 1 Tahap 5 aktual):** `ManpowerEntry` (`app/Domains/Field/Models/ManpowerEntry.php`) mencatat tenaga **terpakai** pada laporan harian (worker per orang `headcount` 1, subkon kru `headcount ≥ 1`) — ia tidak bisa menyatakan `Absent` karena yang absen justru tidak punya baris manpower. `Attendance` karena itu adalah record kehadiran per orang per hari per proyek yang berdiri sendiri, dengan tautan `daily_report_id` **nullable opsional** (bila terisi wajib laporan proyek yang sama dengan `report_date = work_date`) hanya sebagai penelusuran, bukan syarat dan bukan sumber data: payroll dan attendance tidak pernah diturunkan otomatis dari manpower maupun sebaliknya. Bentuk sumber mengikuti pola manpower persis: tepat satu di antara `worker_id` (orang per orang) dan `subcontractor_id` + `headcount` (kru borongan yang orangnya tidak dicatat per nama di master). Anti-duplikat ditegakkan **di service** (create dan update): satu worker maksimal satu baris per (proyek, tanggal); satu subkon maksimal satu baris kru per (proyek, tanggal) — unique DB komposit sebagai backstop.
- **K3 minimal sesuai daftar spec §6g/§8 (tanpa modul raksasa):** tepat tiga entitas — `SafetyInspection` (inspeksi keselamatan), `Incident` (insiden), `ToolboxMeeting` (toolbox meeting) — dan dua item daftar §6g dipetakan sebagai **field**, bukan entitas: cek APD = `ppe_check_notes` pada `ToolboxMeeting`, status penyelesaian tindak lanjut = `follow_up_notes` + `follow_up_completed_at`/`follow_up_completed_by` pada `SafetyInspection` dan `Incident` (diselesaikan lewat `completeFollowUp`). Tidak ada entitas `Safety` generik terpisah (§8.5 menulis "`Safety` (inspeksi/insiden K3)" sebagai kelompok, dibaca plan ini sebagai dua record di atas), tidak ada framework checklist generik, dan tidak ada enum keparahan insiden yang dikarang (`incident_type` dan `severity` adalah teks bebas wajib — spec tidak mengunci vocabulary-nya). K3 tidak menggerbang opname: tidak ada pembacaan record K3 oleh `assertGateSatisfied`.
- **Lab tanpa ambang otomatis (verifikasi spec §6f):** spec hanya mendaftar jenis uji (beton: kuat tekan; tanah: compaction/CBR; aspal; agregat) dan tidak mengunci satu pun angka ambang, satuan wajib, atau rumus lulus. Karena itu `LabTest` mencatat `result_value` + `result_unit` + status `Pass`/`Fail` **apa adanya dari aktor lab/QC** pada `recordResult`; sistem tidak membandingkan nilai terhadap ambang apa pun. `test_type` memakai vocabulary builder `Concrete`/`Soil`/`Asphalt`/`Aggregate` (konstanta Task 2); gate lab menghitung `Pass` dari **jenis uji apa pun** pada item yang sama karena flag `RabItem` bersifat biner dan spesifikasi item adalah teks bebas yang tidak dapat diparse mesin — keterbatasan sadar ini dinyatakan di Task 2 dan Task 4 mempinnya.
- `AuditLog` append-only before/after (spec §5.4): model Tahap 6 memakai `HasAuditLog`; transisi domain (hasil inspeksi/lab tercatat, NCR ditutup, tindak lanjut K3 selesai) menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain; create/update biasa dibiarkan ditulis observer generik `created`/`updated` existing — satu baris per perubahan bisnis per entitas, tidak dobel (pola Tahap 1–5).
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): pembacaan gate pada Task 4 dilakukan lewat method publik read-only pemilik record (`QualityInspectionService::gateResultForEntry`, `LabTestService::gateResultForEntry`, `NonConformanceService::hasOpenForEntry` — pola `ShopDrawingService::gateAllowsWork` read-only tanpa aktor); `ProgressEvidenceService` tidak menggali tabel domain `Quality` secara bebas untuk menulis apa pun. `ShopDrawingService` dan `OpnamePeriodService`/`OpnamePeriodApprovalService` **tidak diubah perilakunya** pada tahap ini (Task 4 hanya menyisipkan pemeriksaan di dalam `assertGateSatisfied` dan memperbarui daftar `@throws` pada docblock kedua service opname — lihat keputusan ekstraksi di bawah).
- **Keputusan ekstraksi loop gate submit/final (dinilai dari kode aktual, diputus eksplisit): TIDAK diekstrak pada Tahap 6.** Kode aktual memang menduplikasi loop yang sama di `OpnamePeriodService::assertEntryGatesForSubmit` (`app/Domains/Field/Services/OpnamePeriodService.php:489`, pemanggilan `assertGateSatisfied` `:494`) dan `OpnamePeriodApprovalService::assertEntryGatesForFinal` (`app/Domains/Field/Services/OpnamePeriodApprovalService.php:242`, pemanggilan `:247`). Karena ekstensi lab/QC/NCR hidup **di dalam** `assertGateSatisfied` — satu definisi gate yang sudah dikunci Tahap 5 untuk persis tujuan ini — kedua loop otomatis menegakkan mutu tanpa disentuh, dan mengekstraksi loop bersama hanya akan menambah perubahan konstruktor/service Tahap 5 tanpa keuntungan perilaku. Rekomendasi final review Tahap 5 karena itu dipenuhi substansinya (satu titik definisi gate) tanpa refactor loop; Task 4 mempin penegakan di **kedua** titik sehingga divergensi masa depan tertangkap test, bukan harapan.
- **Batas offline Tahap 6:** tidak ada endpoint sinkron, payload PWA, atau perluasan antrean IndexedDB untuk entitas mutu/K3/SDM pada tahap ini — kontrak sinkron Tahap 5 adalah berbentuk `DailyReport` dan tetap apa adanya; record Tahap 6 dibuat lewat Filament/service server. Ini adalah keputusan cakupan plan ini (kriteria Tahap 6 spec §12 adalah gate mutu, bukan sinkronisasi); memperluas payload sinkron ke inspeksi/absensi adalah pekerjaan lain yang tidak diselundupkan ke task mana pun.
- Di luar cakupan Tahap 6 (jangan dibangun di plan ini): termin/invoice/kas dan **pembayaran** upah/hutang termasuk pelunasan `Payable` dari payroll (Tahap 7 — `PayrollEntry` tahap ini hanya rekap kewajiban), HR penuh (rekrutmen, kontrak kerja, BPJS, pajak penghasilan, penilaian kinerja, portal karyawan — non-goal eksplisit spec §2.2/§6h), LIMS eksternal dan tanda tangan digital tersertifikasi, ambang lulus lab otomatis, pembuatan NCR otomatis, perhitungan upah dari kehadiran/tarif, dashboard deviasi mutu dan kurva-S actual (Tahap 8), workflow NCR berjenjang di luar `Open`/`Closed`, dan perluasan sinkron offline (butir di atas).
- Soft-delete/arsip untuk semua record operasional Tahap 6, bukan hapus fisik (spec §5.7); tidak ada aksi hapus generik pada resource Tahap 6 — koreksi `Draft` inspeksi/lab lewat `updateDraft`, koreksi record terposting (K3/absensi) lewat method update yang dikunci task pemiliknya, koreksi payroll lewat entri baru (tidak ada update payroll).
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **Hasil berubah sesudah submit lolos final** — inspeksi `Rejected`, lab `Fail`, atau NCR `Open` lahir di antara submit opname dan approval final        , tetapi finalisasi hanya memeriksa submit sehingga entry berflag ter-`Approved` tanpa mutu (implikasi §7.2 butir 5, §9.5); test: `test_final_approval_rechecks_quality_lab_and_ncr_gates` di Task 4.
2. **Hasil baik lama menutupi kegagalan covering, atau hasil tertaut-entry bocor ke entry saudara** — `Accepted`/`Pass` terdahulu dipakai meloloskan entry yang untuk item/entry sama kemudian punya `Rejected`/`Fail`, atau `Accepted` yang tertaut ke entry X dipakai untuk entry Y item sama (implikasi §7.1 tautan bukti, precedence fail-closed Global Constraints); test: `test_covering_rejected_or_failed_result_blocks_despite_earlier_pass` dan `test_entry_linked_accepted_does_not_cover_sibling_entry` di Task 4.
3. **Field hasil `Accepted`/`Pass` tanpa bukti lampiran dianggap cukup** — inspeksi dinyatakan diterima tanpa BA/checklist, atau lab dinyatakan lulus tanpa `lab_result`, lalu gate opname menerima field saja padahal §7.1 mengunci bukti sebagai `DocumentAttachment` (implikasi §5.5, §7.1); test: `test_accepted_without_gate_evidence_and_pass_without_lab_result_do_not_satisfy_gate` di Task 4.
4. **Angka manual payroll dinormalisasi diam-diam atau membakar nomor** — `amount` eksponen (`'1e6'`), lebih dari 2 digit desimal, atau periode tertutup lolos lewat bcmath/posting parsial sambil tetap menghabiskan sequence nomor sehingga rekap kewajiban Tahap 7 miring tanpa jejak (implikasi §5.6, §14.1 butir 10); test: `test_payroll_invalid_amount_is_rejected_before_number_allocation_and_both_period_ends_require_open_period` di Task 8.
5. **Absensi dobel untuk orang yang sama pada hari yang sama** — baris kedua untuk worker/proyek/tanggal yang sama (lewat create ulang atau update yang memindahkan tanggal) menggandakan hari hadir yang kelak menjadi dasar rekap upah manual (implikasi §6h); test: `test_attendance_duplicate_worker_day_is_rejected_on_create_and_update` di Task 7.

---

## File Structure

Struktur mengikuti spec §11: domain baru di `app/Domains/Quality/` (§6f), `app/Domains/HSE/` (§6g), dan `app/Domains/FieldHR/` (§6h — HANYA `Attendance` + `PayrollEntry`) dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), dan policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Lifecycle Tahap 6 yang tidak dikunci spec adalah keputusan builder eksplisit plan ini** (§15; spec §8 bukan DDL dan hanya mengunci status gate): `QualityPlan` tanpa lifecycle (create/update sebagai rencana rujukan; **tidak menggerbang apa pun** — yang menggerbang adalah flag `RabItem` menurut §7.2); `QualityInspection` `Draft → Recorded` (hasil diisi `recordResult`, tiga nilai hasil `Accepted|Rejected|Conditional`); `LabTest` `Draft → Recorded` (hasil `Pass|Fail` + nilai/satuan diisi `recordResult`); `NonConformance` `Open → Closed`; `Attendance` record terposting tunggal (create/update, tanpa status lifecycle); `PayrollEntry` record terposting tunggal (create saja); `SafetyInspection`/`Incident`/`ToolboxMeeting` record fakta terposting (create; tindak lanjut K3 diselesaikan lewat `completeFollowUp` pada dua entitas pertama). Tidak ada status di luar daftar ini.
- **Berita acara pemeriksaan bukan entitas:** BA adalah `DocumentAttachment` bertipe `signed_minutes` yang menempel pada `QualityInspection` dan bertransisi mengikuti status attachment existing (`Submitted` pada jalur attach kanonis; penandaan `Approved` attachment **tidak** dilakukan plan ini karena tidak ada approval chain inspeksi — gate membaca field hasil + status gate attachment, bukan status `Approved` attachment). Tidak ada tabel/model BA, register BA, atau nomor BA sistem selain `register_number` attachment existing.
- **Gate membaca bukti:** method pemilik `gateResultForEntry` (Task 1–3) adalah satu-satunya tempat definisi "covering" per jenis record diimplementasikan; Task 4 hanya mengonsumsinya. Attachment `signed_minutes`/`other`/`lab_result` yang berstatus `Draft`/`Rejected`/`Superseded` tidak pernah memenuhi syarat bukti (pola `usableForGate` existing).
- Model baru Tahap 6 memakai `HasCompanyBranch` untuk pengisian scope saat create, `HasAuditLog` untuk audit, dan `SoftDeletes` — tanpa perkecualian pada tahap ini (tidak ada baris anak yang diganti utuh seperti repeater Tahap 2–5; checklist inspeksi adalah field `notes` + attachment, bukan tabel anak).

### Domain Quality — `app/Domains/Quality/` (spec §6f, §11)

- `Models/QualityPlan.php` (`quality_plans`), `Models/QualityInspection.php` (`quality_inspections`), `Services/QualityPlanService.php`, `Services/QualityInspectionService.php`, `Policies/QualityPlanPolicy.php`, `Policies/QualityInspectionPolicy.php`, `Filament/Resources/QualityPlanResource.php` (+ pages), `Filament/Resources/QualityInspectionResource.php` (+ pages; field berkas BA/bukti, aksi record result) — Task 1.
- `Models/LabTest.php` (`lab_tests`), `Services/LabTestService.php`, `Policies/LabTestPolicy.php`, `Filament/Resources/LabTestResource.php` (+ pages; field berkas hasil lab, aksi record result) — Task 2.
- `Models/NonConformance.php` (`non_conformances`), `Services/NonConformanceService.php`, `Policies/NonConformancePolicy.php`, `Filament/Resources/NonConformanceResource.php` (+ pages; aksi close) — Task 3.

### Domain HSE — `app/Domains/HSE/` (spec §6g, §11)

- `Models/SafetyInspection.php` (`safety_inspections`), `Models/Incident.php` (`incidents`), `Services/SafetyInspectionService.php`, `Services/IncidentService.php`, `Policies/SafetyInspectionPolicy.php`, `Policies/IncidentPolicy.php`, `Filament/Resources/SafetyInspectionResource.php` (+ pages; aksi complete follow-up), `Filament/Resources/IncidentResource.php` (+ pages; aksi complete follow-up) — Task 5.
- `Models/ToolboxMeeting.php` (`toolbox_meetings`), `Services/ToolboxMeetingService.php`, `Policies/ToolboxMeetingPolicy.php`, `Filament/Resources/ToolboxMeetingResource.php` (+ pages) — Task 6.

### Domain FieldHR — `app/Domains/FieldHR/` (spec §6h, §11)

- `Models/Attendance.php` (`attendances`), `Services/AttendanceService.php`, `Policies/AttendancePolicy.php`, `Filament/Resources/AttendanceResource.php` (+ pages) — Task 7.
- `Models/PayrollEntry.php` (`payroll_entries`), `Services/PayrollEntryService.php`, `Policies/PayrollEntryPolicy.php`, `Filament/Resources/PayrollEntryResource.php` (+ pages) — Task 8.

### Perubahan domain existing

- `app/Domains/Field/Services/ProgressEvidenceService.php` — Modify Task 4: konstruktor menambah tiga service pemilik mutu (injeksi container), `assertGateSatisfied` menyisipkan pemeriksaan QC → Lab → NCR sesudah `photo_before`, docblock class/method diperbarui (klaim "hari ini tidak dibaca" Tahap 5 diganti deskripsi penegakan Tahap 6). Pemanggil di `OpnamePeriodService`/`OpnamePeriodApprovalService` tidak berubah perilakunya.
- `app/Domains/Field/Services/OpnamePeriodService.php`, `app/Domains/Field/Services/OpnamePeriodApprovalService.php` — Modify Task 4 **docblock `@throws` saja** (menambah kode gate mutu baru); tidak ada perubahan loop, konstruktor, atau semantik (keputusan ekstraksi Global Constraints).
- `app/Domains/Engineering/Models/RabItem.php` — Modify Task 1–3 oleh task pemilik relasi (satu method relasi per task: `qualityPlans()` Task 1, `qualityInspections()` Task 1, `labTests()` Task 2, `nonConformances()` Task 3) dan `app/Domains/Field/Models/ProgressEntry.php` — Modify Task 1–3 (`qualityInspections()`/`labTests()`/`nonConformances()` HasMany tertaut-entry). Tidak ada field `RabItem` yang ditulis.
- `app/Domains/Documents/Models/DocumentAttachment.php` — **tidak diubah** (pemetaan tipe memakai nilai existing); `app/Domains/Engineering/Services/ShopDrawingService.php` — **tidak diubah** (diconsumsi read-only existing); `app/Domains/Procurement/` (termasuk `Payable`) — **tidak diubah** sama sekali.

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik (pola `<domain>.<resource>.<action>`): Task 1 `quality.quality-plans.view/create/update` + `quality.inspections.view/create/update`, Task 2 `quality.lab-tests.view/create/update`, Task 3 `quality.non-conformances.view/create/update`, Task 5 `hse.safety-inspections.view/create/update` + `hse.incidents.view/create/update`, Task 6 `hse.toolbox-meetings.view/create`, Task 7 `fieldhr.attendance.view/create/update`, Task 8 `fieldhr.payroll-entries.view/create` (total katalog 132 → **157**). Task 4 dan Task 9 tidak menambah permission (gate ditegakkan pada aksi opname yang sudah ada). `update` hanya di-seed bila ada permukaan edit/aksi lifecycle di resource task itu.
- `database/factories/{QualityPlan,QualityInspection,LabTest,NonConformance,SafetyInspection,Incident,ToolboxMeeting,Attendance,PayrollEntry}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1–5) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit.
- `tests/Feature/Quality/{QualityPlanInspectionTest,LabTestTest,NonConformanceTest,QualityGateTest,TahapEnamEndToEndTest}.php`, `tests/Feature/HSE/{SafetyInspectionIncidentTest,ToolboxMeetingTest}.php`, `tests/Feature/FieldHR/{AttendanceTest,PayrollEntryTest}.php`.

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–9 di bawah adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i): invoice/termin dari opname `Approved` (dasarnya `OpnamePeriod` + `ProgressEntry` Tahap 5, kini tergate mutu Tahap 6), retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat, pelunasan hutang termasuk pembayaran kewajiban `PayrollEntry` Tahap 6, AP/AR, budget vs actual per `RabItem`, biaya tidak langsung, tutup periode; selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas yang tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8): dashboard, laporan owner, kurva-S rencana vs actual, deviasi jadwal/biaya, ekspor Excel/PDF, email + WA modular, hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan field yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1+2+3+4+5 terintegrasi, **523 test** pada HEAD a4b67f2, terverifikasi pada brief tahap ini) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `ProgressEvidenceService::assertGateSatisfied(ProgressEntry $entry): void` (`app/Domains/Field/Services/ProgressEvidenceService.php:254` — urutan exception tetap `PROGRESS_BACKUP_REQUIRED` → `PROGRESS_PHOTO_DURING_REQUIRED` → `PROGRESS_PHOTO_AFTER_REQUIRED` → `PROGRESS_PHOTO_BEFORE_REQUIRED` (hanya bila `requiresBeforePhoto`), docblock class `:80-87` dan komentar penutup `:273-276` menamai titik ekstensi Tahap 6 di method ini sesudah foto/backup; konstruktor existing hanya `DocumentAttachmentService` + `CompanyContext`); pemanggil gate persis dua: `OpnamePeriodService::submitForApproval(int $opnamePeriodId, User $actor): ApprovalRequest` (`app/Domains/Field/Services/OpnamePeriodService.php:361`, loop gate di `assertEntryGatesForSubmit` `:489` dengan pemanggilan `:494`) dan finalisasi `OpnamePeriodApprovalService::markApprovedByApproval(ApprovalRequest $request, int $actorId): void` (`app/Domains/Field/Services/OpnamePeriodApprovalService.php:107`, loop di `assertEntryGatesForFinal` `:242`, pemanggilan `:247`) — keduanya memanggil `assertGateSatisfied` lalu `ShopDrawingService::assertWorkAllowed` sebagai langkah pemanggil terpisah; `ShopDrawingService::gateAllowsWork(int $rabItemId): bool` (`ShopDrawingService.php:201`, hanya `Approved` yang cukup) dan `::assertWorkAllowed(int $rabItemId): void` (`:224`, lempar `DomainException('SHOP_DRAWING_NOT_APPROVED')`) — read-only, **tidak diubah**; `DocumentAttachment::TYPES` = 13 nilai pada Global Constraints dengan konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED` dan `GATE_STATUSES = [Submitted, Approved]` (`DocumentAttachment.php:34,51`); `DocumentAttachmentService::storeFile(UploadedFile $file, int $companyId): string` (`:72`), `::attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment` (`:106` — urutan validasi type → konteks company → pola path kanonis → proyek target → alokasi nomor; wajib dipanggil di dalam `CompanyContext::runWith` scope subjek), `::submit(int $attachmentId, int $actorId): DocumentAttachment` (`:215`), `::markApproved(int $attachmentId, int $actorId): DocumentAttachment` (`:248`, hanya dari `Submitted` — **tidak dipakai** plan ini untuk bukti mutu), `::usableForGate(string $attachableType, int $attachableId, string $type): bool` (`:377`), `::satisfiesGate(DocumentAttachment $attachment): bool` (`:367`), `::assertProjectTargetUsable(?int $projectId, int $companyId): void` (`:188`); pola attach kanonis pemilik: `MaterialApprovalService::attachCertificate(int $materialApprovalId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment` (`app/Domains/Procurement/Services/MaterialApprovalService.php:146` — tipe `material_certificate`, hanya pada submittal `Draft|Rejected`) dan `ProgressEvidenceService::attachEvidence(...)` (`ProgressEvidenceService.php:140`); `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` (`PeriodLockService.php:45`); `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` (`DocumentNumberService.php:91`) dan `::format(...)` (`:66`, signature sama plus `int $sequence` sebelum `$template`), `DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'` (`:45`); `RabItem` flag boolean `requires_shop_drawing`/`requires_lab_test`/`requires_qc_inspection` (`app/Domains/Engineering/Models/RabItem.php:60-62,86-88`), relasi `rabRevision()`/`project()`/`documentAttachments()` (`:128,120,165`), `computedAmount(): string`; `ProgressEntry` relasi `rabItem()`/`project()`/`dailyReport()` dan `attachments()` terfilter empat tipe bukti existing (`app/Domains/Field/Models/ProgressEntry.php:133,152,200`); `DailyReport` unique `(project_id, report_date)` + `manpowerEntries()` (`app/Domains/Field/Models/DailyReport.php`); `ManpowerEntry` tepat satu sumber `worker_id` XOR `subcontractor_id` (`app/Domains/Field/Models/ManpowerEntry.php:44-53`); master `Worker` fillable `code,name,phone,trade,is_active` dan `Subcontractor` fillable `code,name,address,contact_name,contact_phone,specialization,is_active` — **tanpa field wage/rate apa pun** (Global Constraints payroll); trait `AssertsProjectNotClosed::assertProjectNotClosed(Project $project): void` (`AssertsProjectNotClosed.php:24`, lempar `DomainException('PROJECT_CLOSED')`); `ChecksCompanyBranch::withinScope(User, Model): bool` (strict, `app/Domains/Platform/Policies/Concerns/ChecksCompanyBranch.php:10`) dan `::withinReadScope(User, Model): bool` (lenient, `:36`); helper privat existing yang menjadi pola: `ScheduleService::parseDate(mixed, string): string` (ketat Y-m-d, `:605`, disalin privat per service baru); helper `TestCase::useCompanyContext(User $user): void`. **Tidak ada** model/service `Quality*`/`LabTest`/`NonConformance`/`Safety*`/`Incident`/`Attendance`/`PayrollEntry` sama sekali di master saat ini (terverifikasi grep `app/`) — semua lahir di plan ini.

### Task 1: `QualityPlan` dan `QualityInspection` fondasi — Draft, hasil, dan berita acara

**Files:**
- Create: `app/Domains/Quality/Models/QualityPlan.php`, `app/Domains/Quality/Models/QualityInspection.php`, `app/Domains/Quality/Services/QualityPlanService.php`, `app/Domains/Quality/Services/QualityInspectionService.php`, `app/Domains/Quality/Policies/QualityPlanPolicy.php`, `app/Domains/Quality/Policies/QualityInspectionPolicy.php`, `app/Domains/Quality/Filament/Resources/QualityPlanResource.php` (+ pages), `app/Domains/Quality/Filament/Resources/QualityInspectionResource.php` (+ pages; field berkas BA/bukti, aksi record result)
- Create: migrasi tabel `quality_plans`, `quality_inspections`; `database/factories/{QualityPlan,QualityInspection}Factory.php`
- Modify: `app/Domains/Engineering/Models/RabItem.php` (relasi `qualityPlans()`, `qualityInspections()`), `app/Domains/Field/Models/ProgressEntry.php` (relasi `qualityInspections()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah 6 permission Task 1), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Quality/QualityPlanInspectionTest.php` (baru)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; pola berkas kanonis `storeFile` → `attach` → `submit` lampiran (`MaterialApprovalService::attachCertificate`/`ProgressEvidenceService::attachEvidence`); trait `AssertsProjectNotClosed`; `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints); `PeriodLockService::ensureOpen` **hanya** pada `recordResult` (Global Constraints). **Tidak ada** `ApprovalService`, nomor dokumen, atau pembacaan flag `RabItem` pada task ini (inspeksi sukarela untuk item tak berflag sah dibuat; gate Task 4 yang membaca flag).
- Produces:
  - `App\Domains\Quality\Models\QualityPlan` (`quality_plans`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `rab_item_id` nullable FK `rab_items`, `title` string wajib, `notes` nullable text. Relasi: `project()`, `rabItem()` nullable. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset. **Tanpa kolom status dan tanpa efek gate** (keputusan File Structure).
  - `App\Domains\Quality\Models\QualityInspection` (`quality_inspections`): `company_id`, `branch_id` nullable (turunan proyek via RabItem), `project_id` FK NOT NULL, `rab_item_id` FK NOT NULL, `progress_entry_id` nullable FK `progress_entries`, `inspection_type` (`RFI`|`Checklist` — konstanta `TYPE_RFI`/`TYPE_CHECKLIST`), `inspection_date` date, `status` (`Draft`|`Recorded` — konstanta `STATUS_DRAFT`/`STATUS_RECORDED`, default `Draft`), `result` nullable (`Accepted`|`Rejected`|`Conditional` — konstanta `RESULT_ACCEPTED`/`RESULT_REJECTED`/`RESULT_CONDITIONAL`; null selama `Draft`), `requested_by` FK `users`, `inspected_by` nullable FK `users`, `inspected_at` nullable datetime, `notes` nullable text (temuan/checklist naratif). Relasi: `project()`, `rabItem()`, `progressEntry()` nullable, `requester(): BelongsTo<User>` (FK `requested_by`), `inspector(): BelongsTo<User>` (FK `inspected_by`), `attachments(): MorphMany<DocumentAttachment>` terfilter `type in ('signed_minutes','other')` terbaru dulu (pola `RabItem::technicalSpecifications()`). Trait sama dengan `QualityPlan`.
  - `App\Domains\Quality\Services\QualityPlanService`:
    ```php
    public function create(array $data, User $actor): QualityPlan; // $data: project_id, title, rab_item_id?, notes?
    public function update(int $qualityPlanId, array $data, User $actor): QualityPlan;
    ```
    Semantik dikunci: aktor `withinScope` strict terhadap proyek; proyek tidak `Closed` (`PROJECT_CLOSED` sebelum tulis); `title` wajib non-kosong sesudah trim else `ValidationException` field `title`; `rab_item_id` bila terisi wajib `RabItem` tanpa trashed milik proyek yang sama else `DomainException('QUALITY_PLAN_RAB_ITEM_NOT_USABLE')`. Tidak ada pemeriksaan status revisi RabItem (rencana boleh disusun sebelum revisi approved) dan tidak ada `ensureOpen` (bukan posting).
  - `App\Domains\Quality\Services\QualityInspectionService`:
    ```php
    public function create(array $data, User $actor): QualityInspection; // $data: rab_item_id, inspection_type, inspection_date, progress_entry_id?, requested_by?, notes?
    public function updateDraft(int $qualityInspectionId, array $data, User $actor): QualityInspection; // hanya Draft; field sama dengan create
    public function attachEvidence(int $qualityInspectionId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment; // $type: signed_minutes|other
    public function recordResult(int $qualityInspectionId, array $data, User $actor): QualityInspection; // $data: result, inspected_by?, notes?
    public function gateResultForEntry(ProgressEntry $entry): ?string; // bacaan gate Task 4: 'Accepted'|'Rejected'|null
    ```
    Semantik dikunci:
    - Semua method mutasi memuat record proyek/item/entry tanpa global scope (anti-trashed) lalu memeriksa aktor `withinScope` strict terhadap proyek dan proyek tidak `Closed` sebelum tulis/`storeFile` apa pun. Proyek record selalu diturunkan dari `RabItem.project_id`.
    - Validasi item (create/updateDraft): `rab_item_id` wajib ada tanpa trashed else `DomainException('QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE')`; `progress_entry_id` bila terisi wajib entry tanpa trashed dengan `rab_item_id` dan `project_id` yang sama dengan item else `DomainException('QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH')`; `inspection_type` wajib `RFI|Checklist` else `ValidationException` field `inspection_type`; `inspection_date` parse ketat Y-m-d else `ValidationException` field `inspection_date`; `requested_by` kosong = aktor, bila diisi wajib user se-company proyek (pola `measured_by`) else `ValidationException` field `requested_by`. Status revisi RabItem **tidak** diperiksa (inspeksi/RFI sah dicatat sebelum revisi approved; gate hanya membaca hasil untuk entry revisi approved existing).
    - `updateDraft`: inspeksi wajib `Draft` else `DomainException('QUALITY_INSPECTION_NOT_DRAFT')`; validasi sama dengan create.
    - `attachEvidence`: inspeksi wajib `Draft` else `DomainException('QUALITY_INSPECTION_NOT_ATTACHABLE')`; `$type` wajib `signed_minutes` (berita acara pemeriksaan) atau `other` (checklist/bukti) else `ValidationException` field `type` dengan daftar pilihan. Urutan pola kanonis dalam `runWith(scope inspeksi, aktor)`: `storeFile($file, companyId)` → `attach(QualityInspection::class, $id, $type, $key, $actorId, $issuer, $project->code, $branchId, $projectId)` dengan cleanup `Storage::disk('s3')->delete($key)` bila `attach` gagal → `submit(attachmentId, actorId)`; mengembalikan lampiran `Submitted`. Seluruh pemeriksaan bisnis selesai sebelum `storeFile`, sehingga penolakan tidak meninggalkan file maupun membakar nomor register.
    - `recordResult`: inspeksi wajib `Draft` (`QUALITY_INSPECTION_NOT_DRAFT`); `result` wajib salah satu dari tiga nilai else `ValidationException` field `result`; `inspected_by` kosong = aktor, bila diisi pola `requested_by` sama (field `inspected_by`); `notes` bila terisi mengganti `notes`. `PeriodLockService::ensureOpen(companyId, branchId proyek, projectId, inspection_date)` **sebelum** tulis. Efek: `status = Recorded`, `result`/`inspected_by`/`inspected_at = now()` terisi, tepat satu audit manual `result_recorded` (suppress observer generik). Sesudah `Recorded`, inspeksi beku: `updateDraft`/`attachEvidence`/`recordResult` ulang selalu ditolak kode di atas.
    - `gateResultForEntry`: bacaan murni tanpa aktor (pengecualian pola `gateAllowsWork`): kueri tanpa global scope, anti-trashed, `rab_item_id = $entry->rab_item_id` dan (`progress_entry_id IS NULL` atau `= $entry->id`). Bila ada covering ber-`result = Rejected` → `'Rejected'`; selain itu bila ada covering ber-`result = Accepted` yang memiliki attachment gate-usable bertipe `signed_minutes` atau `other` (`usableForGate`) → `'Accepted'`; selain itu `null` (termasuk hanya `Conditional`, hanya `Accepted` tanpa bukti, atau hasil `Draft` mana pun).
  - Policy: `viewAny`/`view` oleh `quality.quality-plans.view` / `quality.inspections.view` (+ `withinReadScope` untuk `view`); `create` oleh `.create`; `update` oleh `.update` + `withinScope` strict + proyek bukan `Closed` (gerbang edit Draft, field berkas, dan aksi record result). **Tidak ada** permission `delete` dan tidak ada aksi hapus generik (koreksi Draft lewat `updateDraft`).
  - Resource: create QualityPlan (proyek mengecualikan `Closed`, select RabItem proyek terpilih opsional, `title`, `notes`) lewat service; create QualityInspection (select RabItem, select ProgressEntry item terpilih opsional, `inspection_type`, `inspection_date`, `requested_by` opsional, `notes`, field berkas `signed_minutes` = "Berita acara pemeriksaan" dan `other` = "Checklist / bukti inspeksi" keduanya opsional pada Draft) lewat service `create` lalu `attachEvidence` per file terisi; halaman edit hanya untuk `Draft`; aksi tabel `recordResult` (visible bila `Draft` + `can update`) dengan form `result`/`inspected_by`; halaman view menampilkan `attachments()` per tipe dengan statusnya.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_and_record_result_posts_inspection_with_signed_minutes(): void
{
    Storage::fake('s3');
    // RabItem pada revisi Approved, aktor se-scope proyek, periode
    // inspection_date Open (baris ProjectPeriod factory-seeder test).
    $inspection = app(QualityInspectionService::class)->create([
        'rab_item_id' => $item->id,
        'inspection_type' => 'RFI',
        'inspection_date' => '2026-03-10',
    ], $actor);
    $this->assertSame('Draft', $inspection->status);
    $this->assertNull($inspection->result);

    $ba = app(QualityInspectionService::class)->attachEvidence(
        $inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor,
    );
    $this->assertSame('Submitted', $ba->status);
    $this->assertSame(QualityInspection::class, $ba->attachable_type);

    $recorded = app(QualityInspectionService::class)->recordResult($inspection->id, [
        'result' => 'Accepted',
    ], $actor);
    $this->assertSame('Recorded', $recorded->status);
    $this->assertSame('Accepted', $recorded->result);
    $this->assertSame($actor->id, $recorded->inspected_by);
    $this->assertSame('Accepted', app(QualityInspectionService::class)->gateResultForEntry($entry));
}
```

Tambahan wajib di file yang sama: `test_inspection_draft_is_frozen_after_result_recorded` (`updateDraft`/`attachEvidence`/`recordResult` kedua sesudah `Recorded` → kode Interfaces, BA tetap satu), `test_record_result_requires_open_period` (periode untuk `inspection_date` `Closed`/tidak terdefinisi → `PERIOD_CLOSED`/`PERIOD_NOT_DEFINED`, status tetap `Draft`, `result` tetap null; create Draft pada periode sama tetap boleh), `test_inspection_assignment_validation` (item terarsip/lintas proyek → `QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE`; entry item lain → `QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH`; `inspection_type`/`inspection_date`/`result` tidak valid → `ValidationException` field bersangkutan), `test_attach_evidence_rejects_unknown_type_and_closed_project_without_leaving_files` (penolakan sebelum `storeFile`: `Storage::disk('s3')->assertDirectoryMissing('documents')`), `test_quality_plan_crud_and_item_mismatch` (plan level proyek tanpa item sah; item proyek lain → `QUALITY_PLAN_RAB_ITEM_NOT_USABLE`; judul kosong → field `title`), `test_out_of_scope_actor_cannot_create_or_record` (aktor branch lain/company lain → `AuthorizationException`), dan test Livewire create `CreateQualityInspection` (file BA terunggah menjadi attachment `Submitted` pada inspeksi Draft).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=QualityPlanInspectionTest`
Expected: FAIL — domain `Quality`, model/service inspeksi belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model (konstanta Task 1), kedua service (urutan scope → Closed → validasi → tulis; helper privat ketat `parseDate` pola `ScheduleService`; `recordResult` memanggil `ensureOpen` sebelum transaksi; `attachEvidence` pola kanonis dengan cleanup), `gateResultForEntry` persis Interfaces, kedua policy, kedua resource lewat service, 6 permission katalog, registrasi panel + policy di provider, relasi pada `RabItem`/`ProgressEntry`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=QualityPlanInspectionTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Quality app/Domains/Engineering/Models/RabItem.php \
  app/Domains/Field/Models/ProgressEntry.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/QualityPlanFactory.php \
  database/factories/QualityInspectionFactory.php \
  tests/Feature/Quality/QualityPlanInspectionTest.php
git commit -m "feat: rencana mutu dan inspeksi RFI dengan berita acara"
```

### Task 2: `LabTest` kondisional per RabItem — sampel, hasil Pass/Fail tercatat, dan hasil lab

**Files:**
- Create: `app/Domains/Quality/Models/LabTest.php`, `app/Domains/Quality/Services/LabTestService.php`, `app/Domains/Quality/Policies/LabTestPolicy.php`, `app/Domains/Quality/Filament/Resources/LabTestResource.php` (+ pages; field berkas hasil lab, aksi record result)
- Create: migrasi tabel `lab_tests`; `database/factories/LabTestFactory.php`
- Modify: `app/Domains/Engineering/Models/RabItem.php` (relasi `labTests()`), `app/Domains/Field/Models/ProgressEntry.php` (relasi `labTests()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `quality.lab-tests.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Quality/LabTestTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (helper tanggal ketat dan pola service boleh disalin privat — setiap service menulis helpernya sendiri, pola existing; pola berkas kanonis Task 1); `PeriodLockService::ensureOpen` **hanya** pada `recordResult`; **tidak** menyentuh `MaterialApproval`/sertifikat Tahap 4 (Global Constraints beda sertifikat). Tidak ada ambang otomatis dan tidak ada pembacaan flag pada create (sampel boleh dicatat untuk item tak berflag; gate Task 4 yang membaca flag).
- Produces:
  - `App\Domains\Quality\Models\LabTest` (`lab_tests`): `company_id`, `branch_id` nullable (turunan proyek via RabItem), `project_id` FK NOT NULL, `rab_item_id` FK NOT NULL, `progress_entry_id` nullable FK `progress_entries`, `test_type` (`Concrete`|`Soil`|`Asphalt`|`Aggregate` — konstanta `TYPE_CONCRETE`/`TYPE_SOIL`/`TYPE_ASPHALT`/`TYPE_AGGREGATE`; label UI: beton kuat tekan / tanah compaction-CBR / aspal / agregat), `sample_date` date, `test_date` nullable date (diisi `recordResult`), `status` (`Draft`|`Recorded` — konstanta `STATUS_DRAFT`/`STATUS_RECORDED`, default `Draft`), `result_status` nullable (`Pass`|`Fail` — konstanta `RESULT_PASS`/`RESULT_FAIL`; null selama `Draft`), `result_value` nullable decimal(18,4) sebagai string bcmath, `result_unit` nullable string, `tested_by` nullable FK `users`, `tested_at` nullable datetime, `external_certificate_number` nullable string (nomor lab eksternal teks bebas), `notes` nullable text. Relasi: `project()`, `rabItem()`, `progressEntry()` nullable, `tester(): BelongsTo<User>` (FK `tested_by`), `attachments(): MorphMany<DocumentAttachment>` terfilter `type = 'lab_result'` terbaru dulu. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\Quality\Services\LabTestService`:
    ```php
    public function create(array $data, User $actor): LabTest; // $data: rab_item_id, test_type, sample_date, progress_entry_id?, notes?
    public function updateDraft(int $labTestId, array $data, User $actor): LabTest; // hanya Draft; field sama dengan create
    public function attachResult(int $labTestId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment; // tipe lab_result saja
    public function recordResult(int $labTestId, array $data, User $actor): LabTest; // $data: test_date, result_value, result_unit, result_status, tested_by?, external_certificate_number?, notes?
    public function gateResultForEntry(ProgressEntry $entry): ?string; // bacaan gate Task 4: 'Pass'|'Fail'|null
    ```
    Semantik dikunci:
    - Validasi create/updateDraft persis pola Task 1 dengan kode `LAB_TEST_RAB_ITEM_NOT_USABLE` / `LAB_TEST_PROGRESS_ENTRY_MISMATCH`; `test_type` wajib empat nilai di atas else `ValidationException` field `test_type`; `sample_date` parse ketat Y-m-d. Status revisi RabItem tidak diperiksa.
    - `attachResult`: hanya `Draft` else `DomainException('LAB_TEST_NOT_ATTACHABLE')`; pola kanonis Task 1 dengan tipe tunggal `lab_result` dan `attachable = LabTest::class`.
    - `recordResult`: hanya `Draft` else `DomainException('LAB_TEST_NOT_DRAFT')`; `test_date` parse ketat dan wajib `≥ sample_date` else `ValidationException` field `test_date`; `result_value` wajib lolos regex desimal Global Constraints (tanpa tanda/eksponen), maksimal 4 digit desimal (tidak dibulatkan diam-diam), dinormalisasi bcmath skala 4, field `result_value`; `result_unit` wajib non-kosong sesudah trim else field `result_unit`; `result_status` wajib `Pass|Fail` else field `result_status` — status **dicatat actor**, tidak ada perbandingan ambang di mana pun; `tested_by` kosong = aktor, bila diisi pola se-company proyek (field `tested_by`); `external_certificate_number` teks bebas nullable terpisah dari nomor sistem (tidak ada kolom nomor sistem pada `LabTest`). `ensureOpen(..., test_date)` sebelum tulis. Efek: `status = Recorded` + seluruh field hasil + `tested_at`, tepat satu audit manual `result_recorded`.
    - `gateResultForEntry`: covering persis Task 1. Ada covering `Recorded` ber-`result_status = Fail` → `'Fail'`; selain itu ada covering `Recorded` ber-`Pass` **dengan** attachment `lab_result` gate-usable → `'Pass'`; selain itu `null`. Jenis uji tidak dibedakan gate (keterbatasan sadar Global Constraints).
  - Policy dan resource pola Task 1 (`quality.lab-tests.*`); resource create menerima field berkas `lab_result` opsional pada Draft lewat `attachResult`; aksi `recordResult` visible bila `Draft` + `can update`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_record_result_posts_pass_with_lab_result_attachment(): void
{
    Storage::fake('s3');
    $lab = app(LabTestService::class)->create([
        'rab_item_id' => $item->id, 'test_type' => 'Concrete',
        'sample_date' => '2026-03-08',
    ], $actor);
    app(LabTestService::class)->attachResult(
        $lab->id, UploadedFile::fake()->create('lab.pdf'), $actor, 'Lab Penguji',
    );

    $recorded = app(LabTestService::class)->recordResult($lab->id, [
        'test_date' => '2026-03-15', 'result_value' => '28.5',
        'result_unit' => 'MPa', 'result_status' => 'Pass',
        'external_certificate_number' => 'LAB-EXT-0042',
    ], $actor);

    $this->assertSame('Recorded', $recorded->status);
    $this->assertSame('28.5000', $recorded->result_value);
    $this->assertSame('Pass', app(LabTestService::class)->gateResultForEntry($entry));
    // Nomor eksternal tidak pernah menjadi nomor sistem: kolom number
    // tidak ada pada lab_tests dan register attachment tetap bucket-nya.
}
```

Tambahan wajib di file yang sama: `test_labtest_is_frozen_after_recorded` (ketiga mutasi Draft sesudah `Recorded` → kode Interfaces), `test_record_result_validates_dates_value_and_status_without_threshold` (`test_date < sample_date`, `result_value` `'2.85e1'`/`'28,5'`/`'-1'`, unit kosong, `result_status` `'Ok'` → `ValidationException` field bersangkutan; nilai `'14.0000'` berstatus `Pass` **diterima** — membuktikan tidak ada ambang otomatis), `test_record_result_requires_open_period` (`PERIOD_CLOSED`/`PERIOD_NOT_DEFINED` untuk `test_date`, status tetap `Draft`), `test_lab_assignment_validation` (item/entry mismatch → kode Interfaces; `test_type` di luar empat nilai → field `test_type`), `test_attach_result_only_lab_result_type_on_draft` (penolakan tidak meninggalkan file di disk), `test_gate_result_precedence_fail_blocks_despite_earlier_pass` di level service (`Fail` covering mengalahkan `Pass` covering untuk entry yang sama — pin awal Review Focus butir 2, ditegakkan penuh di Task 4).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=LabTestTest`
Expected: FAIL — model/service lab belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (konstanta Task 2), service (helper privat `parseDate` ketat sendiri; validasi angka regex + skala 4 sebelum bcmath; `ensureOpen` hanya di `recordResult`; pola berkas kanonis), policy, resource lewat service, permission katalog, registrasi panel + policy, relasi pada `RabItem`/`ProgressEntry`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=LabTestTest`
Run: `php artisan test --filter=MaterialApprovalTest`
Expected: PASS (test terakhir membuktikan sertifikat material Tahap 4 tidak berubah).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Quality app/Domains/Engineering/Models/RabItem.php \
  app/Domains/Field/Models/ProgressEntry.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/LabTestFactory.php \
  tests/Feature/Quality/LabTestTest.php
git commit -m "feat: uji lab kondisional per RabItem dengan hasil tercatat"
```

### Task 3: `NonConformance` (NCR) manual — terbit, tindak lanjut koreksi, dan tutup terverifikasi

**Files:**
- Create: `app/Domains/Quality/Models/NonConformance.php`, `app/Domains/Quality/Services/NonConformanceService.php`, `app/Domains/Quality/Policies/NonConformancePolicy.php`, `app/Domains/Quality/Filament/Resources/NonConformanceResource.php` (+ pages; aksi close)
- Create: migrasi tabel `non_conformances`; `database/factories/NonConformanceFactory.php`
- Modify: `app/Domains/Engineering/Models/RabItem.php` (relasi `nonConformances()`), `app/Domains/Field/Models/ProgressEntry.php` (relasi `nonConformances()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `quality.non-conformances.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Quality/NonConformanceTest.php` (baru)

**Interfaces:**
- Consumes: Task 1–2 (pola item/entry mismatch dan helper tanggal ketat disalin privat per service); `PeriodLockService::ensureOpen` pada `create` (`reported_date`) dan `close` (`closed_date`) — Global Constraints butir periode; `DocumentNumberService::next` protokol P-12. **Tidak ada** pembuatan otomatis dari hasil gagal (keputusan Global Constraints) dan **tidak ada** efek gate pada task ini (Task 4 yang menyisipkan `hasOpenForEntry` ke `assertGateSatisfied` — pada titik ini NCR `Open` belum memblokir apa pun selain terbaca di test service-nya sendiri).
- Produces:
  - `App\Domains\Quality\Models\NonConformance` (`non_conformances`): `company_id`, `branch_id` nullable (turunan proyek via RabItem), `project_id` FK NOT NULL, `number` string NOT NULL unik, `rab_item_id` FK NOT NULL, `progress_entry_id` nullable FK, `quality_inspection_id` nullable FK `quality_inspections`, `lab_test_id` nullable FK `lab_tests`, `reported_date` date, `description` text wajib, `corrective_action` nullable text (wajib terisi saat close), `status` (`Open`|`Closed` — konstanta `STATUS_OPEN`/`STATUS_CLOSED`, default `Open`), `opened_by` FK `users` (aktor create), `closed_by` nullable FK `users`, `closed_at` nullable datetime, `closed_date` nullable date, `closure_notes` nullable text. Relasi: `project()`, `rabItem()`, `progressEntry()` nullable, `qualityInspection()` nullable, `labTest()` nullable, `opener(): BelongsTo<User>` (FK `opened_by`), `closer(): BelongsTo<User>` (FK `closed_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\Quality\Services\NonConformanceService`:
    ```php
    public function create(array $data, User $actor): NonConformance; // $data: rab_item_id, reported_date, description, progress_entry_id?, quality_inspection_id?, lab_test_id?
    public function close(int $nonConformanceId, array $data, User $actor): NonConformance; // $data: corrective_action, closed_date, closure_notes?
    public function hasOpenForEntry(ProgressEntry $entry): bool; // bacaan gate Task 4
    ```
    Semantik dikunci:
    - `create`: aktor strict + proyek tidak `Closed`; item wajib tanpa trashed else `DomainException('NONCONFORMANCE_RAB_ITEM_NOT_USABLE')`; `progress_entry_id` bila terisi pola mismatch Task 1 (`NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH`); `quality_inspection_id` bila terisi wajib inspeksi tanpa trashed dengan `rab_item_id` sama else `DomainException('NONCONFORMANCE_SOURCE_MISMATCH')`, demikian `lab_test_id`; kedua sumber boleh kosong bersamaan (observasi manual QC); `reported_date` parse ketat; `description` wajib non-kosong sesudah trim else `ValidationException` field `description`. `ensureOpen(..., reported_date)` sebagai bagian validasi, **lalu** alokasi `next(companyId, branchId, project.code, 'ncr', at: reported_date)` dalam `runWith(scope proyek, aktor)` **sebelum** `DB::transaction` penulis (P-12: kegagalan validasi tidak membakar nomor). Efek: status `Open`, `opened_by` = aktor.
    - `close`: NCR wajib `Open` else `DomainException('NONCONFORMANCE_NOT_OPEN')`; `corrective_action` wajib non-kosong sesudah trim else `ValidationException` field `corrective_action`; `closed_date` parse ketat dan `ensureOpen(..., closed_date)` sebelum tulis; aktor strict + proyek tidak `Closed` (penutup pada proyek `Closed` ditolak — record NCR tetap terbaca sebagai histori). Efek: `status = Closed`, `corrective_action`, `closed_date`, `closed_by` = aktor, `closed_at = now()`, `closure_notes` opsional, tepat satu audit manual `closed`.
    - `hasOpenForEntry`: bacaan murni tanpa aktor; covering persis Global Constraints (`rab_item_id` sama dan `progress_entry_id IS NULL` atau `= $entry->id`), tanpa trashed, `status = Open`.
  - Policy: `view` oleh `quality.non-conformances.view` (+ lenient); `create` oleh `.create`; `update` oleh `.update` + strict + bukan `Closed` (gerbang aksi `close` di resource; tidak ada halaman edit). Resource: create (select RabItem, select entry/inspeksi/lab item terpilih opsional, `reported_date`, `description`) lewat service; list/view menampilkan `number`; aksi `close` (visible bila `Open` + `can update`) dengan form `corrective_action`/`closed_date`/`closure_notes`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_allocates_ncr_number_after_validation_and_close_requires_corrective_action(): void
{
    // reported_date pada periode Closed -> PERIOD_CLOSED dan nomor
    // TIDAK terbakar: create valid berikutnya tetap sequence 000001.
    $ncr = app(NonConformanceService::class)->create([
        'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
        'description' => 'Mutu pemadatan di bawah spesifikasi.',
        'lab_test_id' => $failedLab->id,
    ], $actor);
    $this->assertSame('KNS-JKT-PRJ001-NCR-2026-000001', $ncr->number);
    $this->assertSame('Open', $ncr->status);
    $this->assertTrue(app(NonConformanceService::class)->hasOpenForEntry($entry));

    $this->expectException(ValidationException::class); // corrective_action kosong
    app(NonConformanceService::class)->close($ncr->id, [
        'corrective_action' => '  ', 'closed_date' => '2026-03-12',
    ], $actor);
}
```

Tambahan wajib di file yang sama: `test_close_posts_closed_date_and_is_terminal` (sukses: `Closed` + `closed_by`/`closed_at`/`closed_date` + satu audit `closed`; close kedua → `NONCONFORMANCE_NOT_OPEN`; `closed_date` pada periode `Closed` → `PERIOD_CLOSED` dan status tetap `Open`), `test_ncr_sources_must_match_item_but_both_may_be_empty` (sumber item lain → `NONCONFORMANCE_SOURCE_MISMATCH`; tanpa sumber sama sekali sah; entry item lain → `NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH`), `test_create_rejects_closed_project_and_out_of_scope_actor` (sebelum alokasi nomor: sequence berikutnya tidak meloncat), `test_has_open_for_entry_covering_rules` (NCR level-item menjangkau semua entry item; NCR tertaut entry hanya entry itu — pin unit untuk Task 4).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=NonConformanceTest`
Expected: FAIL — model/service NCR belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (konstanta Task 3), service (validasi penuh → `ensureOpen` → `next` P-12 → satu transaksi; jalur close dengan audit manual), policy, resource lewat service (aksi close), permission katalog, registrasi panel + policy, relasi pada `RabItem`/`ProgressEntry`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=NonConformanceTest`
Run: `php artisan test --filter=LabTestTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Quality app/Domains/Engineering/Models/RabItem.php \
  app/Domains/Field/Models/ProgressEntry.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/NonConformanceFactory.php \
  tests/Feature/Quality/NonConformanceTest.php
git commit -m "feat: NCR manual dengan tindak lanjut koreksi dan penutupan"
```

### Task 4: Integrasi gate mutu ke `assertGateSatisfied` — QC, lab, dan NCR pada submit dan final opname

**Files:**
- Modify: `app/Domains/Field/Services/ProgressEvidenceService.php` (konstruktor + pemeriksaan QC/Lab/NCR di `assertGateSatisfied` + docblock class/method), `app/Domains/Field/Services/OpnamePeriodService.php` (docblock `@throws` pada `submitForApproval` saja), `app/Domains/Field/Services/OpnamePeriodApprovalService.php` (docblock `@throws` pada `markApprovedByApproval` saja)
- Test: `tests/Feature/Quality/QualityGateTest.php` (baru)

**Interfaces:**
- Consumes: Task 1–3 (`QualityInspectionService::gateResultForEntry(ProgressEntry): ?string`, `LabTestService::gateResultForEntry(ProgressEntry): ?string`, `NonConformanceService::hasOpenForEntry(ProgressEntry): bool`); titik ekstensi bernama `ProgressEvidenceService::assertGateSatisfied` (`ProgressEvidenceService.php:254,273-276`); kedua pemanggil existing (`OpnamePeriodService::submitForApproval:361` dan `OpnamePeriodApprovalService::markApprovedByApproval:107` lewat `ApprovalService::approve`) — **perilaku pemanggil tidak diubah** (keputusan ekstraksi Global Constraints); fixture pola `TahapLimaEndToEndTest` (entry lengkap dengan foto `Submitted` pada laporan `Submitted`, kelompok opname, chain approval `opname_period` terkonfigurasi).
- Produces:
  - `ProgressEvidenceService::__construct(..., QualityInspectionService $qualityInspectionService, LabTestService $labTestService, NonConformanceService $nonConformanceService)` — dependensi baru diselesaikan container (pola injeksi service existing pada class yang sama); tidak ada siklus karena ketiga service pemilik tidak bergantung balik ke `ProgressEvidenceService`.
  - Perilaku baru `assertGateSatisfied(ProgressEntry $entry): void` — signature publik **tidak berubah**; sesudah pemeriksaan `photo_before` existing, urutan baru persis: muat `RabItem` entry tanpa global scope/anti-trashed (precondition pemanggil submit/final sudah mengunci item dan memeriksa revisi `Approved` lebih dulu sehingga item selalu ada pada jalur kanonis; bila item tidak ditemukan pemeriksaan flag dilewati tetapi pemeriksaan NCR tetap berjalan); bila `requires_qc_inspection`: `gateResultForEntry` = `'Rejected'` → `DomainException('QUALITY_INSPECTION_REJECTED')`, `null` → `DomainException('QUALITY_INSPECTION_REQUIRED')`; bila `requires_lab_test`: `'Fail'` → `DomainException('LAB_TEST_FAILED')`, `null` → `DomainException('LAB_TEST_REQUIRED')`; lalu `hasOpenForEntry` → `DomainException('NONCONFORMANCE_OPEN')` **tanpa syarat flag**. Docblock class (khususnya paragraf titik ekstensi `:80-87`) dan method (`:238-253`) ditulis ulang: klaim "hari ini tidak dibaca/tidak ditegakkan" diganti deskripsi penegakan Tahap 6, sambil mempertahankan kalimat bahwa gate shop drawing tetap langkah pemanggil terpisah sesudah method ini.
  - Kedua docblock pemanggil (`submitForApproval` dan `markApprovedByApproval`) menambah lima kode baru ke daftar `@throws` — satu-satunya perubahan pada kedua file itu.
  - **Tidak ada** perubahan pada loop `assertEntryGatesForSubmit`/`assertEntryGatesForFinal`, konstruktor kedua service opname, resource opname, permission, atau subject_key `opname_period` (keputusan ekstraksi Global Constraints).

- [ ] **Step 1: Tulis failing test**

```php
public function test_flagged_entry_without_inspection_and_lab_is_rejected_at_submit(): void
{
    // Entry lengkap foto/backup pada item berflag QC+lab, kelompok
    // Draft berisi entry itu, periode Open, chain terkonfigurasi.
    try {
        app(OpnamePeriodService::class)->submitForApproval($period->id, $submitter);
        $this->fail('submit tanpa inspeksi/lab harus ditolak');
    } catch (DomainException $e) {
        // QC diperiksa sebelum lab (urutan Interfaces).
        $this->assertSame('QUALITY_INSPECTION_REQUIRED', $e->getMessage());
    }
    $this->assertSame('Draft', $this->entry($entry)->status);
    $this->assertSame('Draft', $period->fresh()->status);
}

public function test_accepted_with_signed_minutes_and_pass_with_lab_result_submit_and_finalize(): void
{
    // Accepted level-item + BA signed_minutes Submitted; Pass
    // level-item + lab_result Submitted. Submit lolos, checker
    // approve via ApprovalService -> entry Approved.
    $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $submitter);
    app(ApprovalService::class)->approve($request->id, $checker->id);
    $this->assertSame('Approved', $period->fresh()->status);
    $this->assertSame('Approved', $this->entry($entry)->status);
}
```

Tambahan wajib di file yang sama (masing-masing skenario submit, kecuali yang ditandai final): `test_covering_rejected_or_failed_result_blocks_despite_earlier_pass` (`Accepted`+bukti lalu `Rejected` covering → `QUALITY_INSPECTION_REJECTED`; `Pass`+bukti lalu `Fail` covering → `LAB_TEST_FAILED`), `test_entry_linked_accepted_does_not_cover_sibling_entry` (Accepted tertaut entry X meloloskan X, entry Y item sama pada kelompok sama tetap `QUALITY_INSPECTION_REQUIRED`), `test_accepted_without_gate_evidence_and_pass_without_lab_result_do_not_satisfy_gate` (`Accepted` tanpa attachment / attachment `Draft` → `QUALITY_INSPECTION_REQUIRED`; `Pass` tanpa `lab_result` → `LAB_TEST_REQUIRED`; `Conditional` saja → `QUALITY_INSPECTION_REQUIRED`), `test_open_ncr_blocks_until_closed` (QC+lab lolos tetapi NCR `Open` → `NONCONFORMANCE_OPEN`; sesudah `close` → submit lolos; NCR pada item **tanpa flag** juga memblokir), `test_unflagged_item_needs_no_inspection_or_lab`, `test_final_approval_rechecks_quality_lab_and_ncr_gates` (submit lolos dengan Accepted/Pass; lalu dibuat NCR `Open` — approve final via `ApprovalService` melempar `NONCONFORMANCE_OPEN`, kelompok dan entry tetap `Submitted`, foto tidak ada yang menjadi `Approved`; cabang kedua: skenario baru di mana sesudah submit dibuat inspeksi `Rejected` covering → final melempar `QUALITY_INSPECTION_REJECTED`), `test_gate_order_photos_before_quality` (entry tanpa `photo_after` **dan** tanpa inspeksi → `PROGRESS_PHOTO_AFTER_REQUIRED` lebih dulu — urutan lama dipertahankan di depan mutu), dan assertion audit bahwa penolakan gate tidak menulis transisi status kelompok/entry mana pun.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=QualityGateTest`
Expected: FAIL — `assertGateSatisfied` hari ini hanya memeriksa foto/backup; submit pada item berflag saat ini lolos (test memastikan kegagalan itu terlihat sebelum implementasi).

- [ ] **Step 3: Implementasi minimal**

Ubah konstruktor `ProgressEvidenceService` (tiga dependensi baru), sisipkan blok QC → Lab → NCR sesudah pemeriksaan `photo_before` dengan kode persis Interfaces, tulis ulang docblock class/method titik ekstensi, tambah lima kode ke `@throws` kedua service opname. Tanpa perubahan loop pemanggil.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=QualityGateTest`
Run: `php artisan test --filter=ProgressEvidenceTest`
Run: `php artisan test --filter=OpnameApprovalTest`
Expected: PASS (test Tahap 5 hijau tanpa diubah — item fixture Tahap 5 tidak berflag lab/QC dan tanpa NCR; `test_gate_satisfied_does_not_enforce_shop_drawing_gate` existing tetap benar karena pemisahan shop drawing tidak berubah).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Field/Services/ProgressEvidenceService.php \
  app/Domains/Field/Services/OpnamePeriodService.php \
  app/Domains/Field/Services/OpnamePeriodApprovalService.php \
  tests/Feature/Quality/QualityGateTest.php
git commit -m "feat: gerbang mutu lab QC dan NCR pada opname"
```

### Task 5: K3 — `SafetyInspection` dan `Incident` dengan tindak lanjut

**Files:**
- Create: `app/Domains/HSE/Models/SafetyInspection.php`, `app/Domains/HSE/Models/Incident.php`, `app/Domains/HSE/Services/SafetyInspectionService.php`, `app/Domains/HSE/Services/IncidentService.php`, `app/Domains/HSE/Policies/SafetyInspectionPolicy.php`, `app/Domains/HSE/Policies/IncidentPolicy.php`, `app/Domains/HSE/Filament/Resources/SafetyInspectionResource.php` (+ pages; aksi complete follow-up), `app/Domains/HSE/Filament/Resources/IncidentResource.php` (+ pages; aksi complete follow-up)
- Create: migrasi tabel `safety_inspections`, `incidents`; `database/factories/{SafetyInspection,Incident}Factory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `hse.safety-inspections.view/create/update` + `hse.incidents.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/HSE/SafetyInspectionIncidentTest.php` (baru)

**Interfaces:**
- Consumes: pola service/policy/resource existing (Task 1–4 plan ini boleh disalin strukturnya); `PeriodLockService::ensureOpen` hanya pada `create` masing-masing (Global Constraints butir e); trait Closed/scope existing. **Tidak** memanggil `ensureOpen` pada `completeFollowUp`, **tidak** membaca record lain, dan **tidak** menggerbang opname.
- Produces:
  - `App\Domains\HSE\Models\SafetyInspection` (`safety_inspections`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `inspection_date` date, `inspected_by` FK `users`, `location` nullable string, `findings` nullable text, `follow_up_notes` nullable text, `follow_up_completed_at` nullable datetime, `follow_up_completed_by` nullable FK `users`. Relasi: `project()`, `inspector(): BelongsTo<User>` (FK `inspected_by`), `followUpCompleter(): BelongsTo<User>` (FK `follow_up_completed_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; **tanpa kolom status** (penyelesaian tindak lanjut diturunkan dari `follow_up_completed_at` non-null).
  - `App\Domains\HSE\Models\Incident` (`incidents`): field yang sama untuk scope/tanggal/pelapor (`reported_by` FK `users` = aktor create atau rujukan se-company), `incident_date` date, `incident_type` string wajib teks bebas, `severity` string wajib teks bebas, `description` text wajib, `follow_up_notes` nullable, `follow_up_completed_at`/`follow_up_completed_by` nullable sama. Relasi: `project()`, `reporter(): BelongsTo<User>` (FK `reported_by`), `followUpCompleter()`. Trait sama.
  - `App\Domains\HSE\Services\SafetyInspectionService` dan `IncidentService` (method dan semantik sejajar):
    ```php
    public function create(array $data, User $actor): SafetyInspection; // $data: project_id, inspection_date, inspected_by?, location?, findings?, follow_up_notes?
    public function completeFollowUp(int $safetyInspectionId, array $data, User $actor): SafetyInspection; // $data: follow_up_notes?
    // IncidentService::create $data: project_id, incident_date, incident_type, severity, description, reported_by?, follow_up_notes?
    // IncidentService::completeFollowUp(int $incidentId, array $data, User $actor): Incident;
    ```
    Semantik dikunci: semua method aktor strict terhadap proyek + proyek tidak `Closed` sebelum tulis; tanggal parse ketat; `inspected_by`/`reported_by` kosong = aktor, bila diisi pola se-company proyek (field bersangkutan); `ensureOpen(..., inspection_date|incident_date)` pada `create` sebelum tulis (record fakta terposting — tidak ada Draft K3); `incident_type`/`severity`/`description` wajib non-kosong sesudah trim else `ValidationException` field bersangkutan (tanpa enum). `completeFollowUp`: record wajib belum selesai else `DomainException('SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED')` / `DomainException('INCIDENT_FOLLOW_UP_ALREADY_COMPLETED')`; `follow_up_notes` bila terisi mengganti notes existing; efek `follow_up_completed_at = now()` + `follow_up_completed_by` = aktor, tepat satu audit manual `follow_up_completed`; **tidak** ada `ensureOpen` di method ini.
  - Policy per entitas (`hse.safety-inspections.*` / `hse.incidents.*`): baca lenient, `create` oleh `.create`, gerbang aksi `completeFollowUp` oleh `.update` + strict + bukan `Closed`. Resource: create lewat service (proyek mengecualikan `Closed`); list/view menampilkan status tindak lanjut (belum/sudah + penutupnya); aksi `completeFollowUp` visible bila belum selesai + `can update`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_safety_inspection_create_and_follow_up_completion(): void
{
    $inspection = app(SafetyInspectionService::class)->create([
        'project_id' => $project->id, 'inspection_date' => '2026-03-10',
        'location' => 'Zona A', 'findings' => 'APD sebagian pekerja tidak lengkap.',
        'follow_up_notes' => 'Ganti APD dan brief ulang.',
    ], $actor);
    $this->assertNull($inspection->follow_up_completed_at);

    $done = app(SafetyInspectionService::class)->completeFollowUp($inspection->id, [], $actor);
    $this->assertNotNull($done->follow_up_completed_at);
    $this->assertSame($actor->id, $done->follow_up_completed_by);
    // Penyelesaian kedua -> SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED.
}

public function test_incident_records_type_severity_follow_up_and_period_gate(): void
{
    // incident_type/severity teks bebas wajib; create pada tanggal
    // periode Closed -> PERIOD_CLOSED sebelum record lahir.
}
```

Tambahan wajib di file yang sama: `test_incident_create_validation_and_follow_up` (field kosong → `ValidationException` field bersangkutan; complete kedua → `INCIDENT_FOLLOW_UP_ALREADY_COMPLETED`; complete dengan `follow_up_notes` baru mengganti notes), `test_k3_create_rejects_closed_project_and_out_of_scope_actor`, `test_k3_reads_remain_lenient_on_closed_project` (view/list record proyek `Closed` tetap boleh; create tetap `PROJECT_CLOSED`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=SafetyInspectionIncidentTest`
Expected: FAIL — domain `HSE` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model, kedua service (validasi → `ensureOpen` create → satu transaksi; `completeFollowUp` audit manual), kedua policy, kedua resource lewat service (aksi complete), 6 permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=SafetyInspectionIncidentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/HSE app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/SafetyInspectionFactory.php \
  database/factories/IncidentFactory.php \
  tests/Feature/HSE/SafetyInspectionIncidentTest.php
git commit -m "feat: inspeksi keselamatan dan insiden dengan tindak lanjut"
```

### Task 6: `ToolboxMeeting` dengan cek APD

**Files:**
- Create: `app/Domains/HSE/Models/ToolboxMeeting.php`, `app/Domains/HSE/Services/ToolboxMeetingService.php`, `app/Domains/HSE/Policies/ToolboxMeetingPolicy.php`, `app/Domains/HSE/Filament/Resources/ToolboxMeetingResource.php` (+ pages)
- Create: migrasi tabel `toolbox_meetings`; `database/factories/ToolboxMeetingFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `hse.toolbox-meetings.view/create` — tanpa `update`: tidak ada permukaan edit/aksi lifecycle), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/HSE/ToolboxMeetingTest.php` (baru)

**Interfaces:**
- Consumes: Task 5 (pola domain HSE, helper tanggal ketat sendiri, `ensureOpen` pada create); **tidak** membuat entitas APD, entitas daftar hadir, atau relasi ke `Attendance`/`Worker` (daftar hadir adalah teks naratif — pemetaan §6g pada Global Constraints).
- Produces:
  - `App\Domains\HSE\Models\ToolboxMeeting` (`toolbox_meetings`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `meeting_date` date, `led_by` FK `users`, `topic` string wajib, `notes` nullable text, `ppe_check_notes` nullable text (cek APD pada pertemuan ini), `attendees_notes` nullable text (daftar hadir naratif). Relasi: `project()`, `leader(): BelongsTo<User>` (FK `led_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\HSE\Services\ToolboxMeetingService`:
    ```php
    public function create(array $data, User $actor): ToolboxMeeting; // $data: project_id, meeting_date, topic, led_by?, notes?, ppe_check_notes?, attendees_notes?
    ```
    Semantik: aktor strict + proyek tidak `Closed`; `meeting_date` parse ketat; `topic` wajib non-kosong sesudah trim else field `topic`; `led_by` kosong = aktor, bila diisi pola se-company proyek; `ensureOpen(..., meeting_date)` sebelum tulis; satu transaksi create (record fakta selesai saat dibuat — tidak ada update/follow-up pada entitas ini).
  - Policy: baca lenient oleh `hse.toolbox-meetings.view`; `create` oleh `.create` + strict + proyek bukan `Closed`. Resource: create lewat service; list/view saja selainnya.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_toolbox_meeting_records_topic_and_ppe_check(): void
{
    $meeting = app(ToolboxMeetingService::class)->create([
        'project_id' => $project->id, 'meeting_date' => '2026-03-10',
        'topic' => 'Keselamatan galian dan APD',
        'ppe_check_notes' => 'Semua kru helm dan sepatu lengkap; 1 rompi diganti.',
        'attendees_notes' => 'Kru bekisting 8 orang + subkon galian.',
    ], $actor);
    $this->assertSame('Keselamatan galian dan APD', $meeting->topic);
    $this->assertStringContainsString('rompi', $meeting->ppe_check_notes);
    $this->assertSame($actor->id, $meeting->led_by);
}
```

Tambahan wajib di file yang sama: `test_toolbox_meeting_validation_period_and_closed_gates` (`topic` kosong → field `topic`; tanggal tidak valid → field `meeting_date`; periode `Closed` untuk `meeting_date` → `PERIOD_CLOSED`; proyek `Closed` → `PROJECT_CLOSED`; aktor luar scope ditolak) dan assertion bahwa tidak ada relasi/field `attendance_id`/`worker_id` pada model (cukup assert fillable persis Interfaces lewat `assertSame` terhadap prototipe factory).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ToolboxMeetingTest`
Expected: FAIL — model/service toolbox belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model, service (satu method create persis Interfaces), policy, resource create/list/view lewat service, 2 permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ToolboxMeetingTest`
Run: `php artisan test --filter=SafetyInspectionIncidentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/HSE app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ToolboxMeetingFactory.php \
  tests/Feature/HSE/ToolboxMeetingTest.php
git commit -m "feat: toolbox meeting dengan pengecekan APD"
```

### Task 7: `Attendance` per orang per hari — status kehadiran terpisah dari manpower

**Files:**
- Create: `app/Domains/FieldHR/Models/Attendance.php`, `app/Domains/FieldHR/Services/AttendanceService.php`, `app/Domains/FieldHR/Policies/AttendancePolicy.php`, `app/Domains/FieldHR/Filament/Resources/AttendanceResource.php` (+ pages)
- Create: migrasi tabel `attendances` (unique DB `(project_id, worker_id, work_date)` dan `(project_id, subcontractor_id, work_date)` sebagai backstop); `database/factories/AttendanceFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `fieldhr.attendance.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/FieldHR/AttendanceTest.php` (baru)

**Interfaces:**
- Consumes: pola sumber tunggal `ManpowerEntry` (`worker_id` XOR `subcontractor_id`, worker `headcount` 1, subkon `headcount ≥ 1` — `ManpowerEntry.php:44-53` dan validasi `DailyReportService` existing); `DailyReport` untuk tautan opsional (`report_date`); master `Worker`/`Subcontractor` anti-arsip aktif se-scope proyek (Global Constraints); `ensureOpen(work_date)` pada create **dan** update. **Tidak** membaca/menulis `ManpowerEntry` dan tidak menurunkan apa pun dari laporan harian (keputusan Global Constraints) — manpower create/update Tahap 5 tidak berubah.
- Produces:
  - `App\Domains\FieldHR\Models\Attendance` (`attendances`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `daily_report_id` nullable FK `daily_reports`, `worker_id` nullable FK `workers`, `subcontractor_id` nullable FK `subcontractors`, `headcount` unsigned int, `trade` nullable string, `work_date` date, `status` (`Present`|`Absent`|`Sick`|`Leave` — konstanta `STATUS_PRESENT`/`STATUS_ABSENT`/`STATUS_SICK`/`STATUS_LEAVE`; vocabulary builder plan ini, spec §6h tidak mengunci nilai), `notes` nullable, `recorded_by` FK `users` (aktor create). Relasi: `project()`, `dailyReport()` nullable, `worker()` nullable, `subcontractor()` nullable, `recorder(): BelongsTo<User>` (FK `recorded_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`.
  - `App\Domains\FieldHR\Services\AttendanceService`:
    ```php
    public function create(array $data, User $actor): Attendance; // $data: project_id, work_date, status, worker_id?|subcontractor_id?, headcount?, trade?, daily_report_id?, notes?
    public function update(int $attendanceId, array $data, User $actor): Attendance; // field sama; recorded_by tidak berubah
    ```
    Semantik dikunci (create dan update memakai validasi yang sama, update mengecualikan diri sendiri dari anti-duplikat):
    - Aktor strict terhadap proyek; proyek tidak `Closed` sebelum tulis. `work_date` parse ketat Y-m-d; `status` wajib empat nilai else `ValidationException` field `status`.
    - Sumber tepat satu — `worker_id` XOR `subcontractor_id` — else `ValidationException` field `source`. Worker wajib ada tanpa trashed, `is_active`, se-company proyek dan `branch_id` null atau sama dengan branch proyek else `DomainException('ATTENDANCE_WORKER_NOT_USABLE')`, dan `headcount` dipaksa 1 (nilai `headcount` terisi selain 1 untuk worker → `ValidationException` field `headcount`); subkon sama else `DomainException('ATTENDANCE_SUBCONTRACTOR_NOT_USABLE')` dengan `headcount` wajib integer ≥ 1 (kru — berlaku untuk status apa pun termasuk `Absent` sebagai ukuran kru yang dijadwalkan).
    - `daily_report_id` bila terisi wajib laporan tanpa trashed dengan `project_id` sama **dan** `report_date = work_date` else `DomainException('ATTENDANCE_DAILY_REPORT_MISMATCH')`. Status laporan (`Draft`/`Submitted`/`Locked`) tidak diperiksa — tautan adalah penelusuran, bukan syarat posting.
    - **Anti-duplikat di service** (bukan hanya DB): record lain tanpa trashed pada (proyek, tanggal) yang sama dengan `worker_id` sama, atau dengan `subcontractor_id` sama → `DomainException('ATTENDANCE_DUPLICATE')`. Unique DB komposit pada migrasi adalah backstop; penegakan yang dapat diuji dan bermakna ada di service.
    - `ensureOpen(..., work_date)` (tanggal hasil validasi pada update) sebelum tulis, sesudah validasi bentuk/penugasan. Status apa pun (termasuk `Absent`) adalah record terposting yang sah — tidak ada lifecycle Draft untuk absensi.
  - Policy (`fieldhr.attendance.*`): baca lenient; `create` oleh `.create`; `update` oleh `.update` + strict + bukan `Closed`. Resource: create/update lewat service (select proyek mengecualikan `Closed`; select worker/subkon terfilter aktif via closure query; select DailyReport proyek+tanggal terpilih opsional); list/view.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_worker_attendance_present_and_absent(): void
{
    $today = app(AttendanceService::class)->create([
        'project_id' => $project->id, 'work_date' => '2026-03-10',
        'status' => 'Present', 'worker_id' => $worker->id,
    ], $actor);
    $this->assertSame(1, $today->headcount);
    $this->assertSame($actor->id, $today->recorded_by);

    $absent = app(AttendanceService::class)->create([
        'project_id' => $project->id, 'work_date' => '2026-03-10',
        'status' => 'Absent', 'worker_id' => $otherWorker->id,
    ], $actor);
    $this->assertSame('Absent', $absent->status); // absen sah tanpa manpower
}
```

Tambahan wajib di file yang sama: `test_attendance_duplicate_worker_day_is_rejected_on_create_and_update` (Review Focus butir 5: create kedua worker sama → `ATTENDANCE_DUPLICATE`; update baris lain memindahkan `work_date` menabrak baris existing → kode sama; update baris itu sendiri tanpa perubahan tanggal **lolos** anti-duplikat), `test_attendance_requires_exactly_one_usable_source` (keduanya terisi / keduanya kosong → field `source`; worker nonaktif/terarsip/lintas scope → `ATTENDANCE_WORKER_NOT_USABLE` dan padanan subkon; `headcount` worker ≠ 1 dan subkon 0 → field `headcount`), `test_attendance_daily_report_link_must_match_project_and_date` (laporan tanggal lain / proyek lain → `ATTENDANCE_DAILY_REPORT_MISMATCH`; tanpa tautan sah), `test_attendance_posting_requires_open_period_and_open_project` (periode `Closed` pada create dan pada tanggal baru hasil update → `PERIOD_CLOSED`/`PERIOD_NOT_DEFINED`; proyek `Closed` → `PROJECT_CLOSED`), `test_subcontractor_crew_attendance` (satu baris kru per subkon/tanggal; baris kru kedua pada tanggal sama → `ATTENDANCE_DUPLICATE`), dan assertion tidak ada tulis ke `manpower_entries` (hitungan baris manpower tidak berubah oleh create attendance).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=AttendanceTest`
Expected: FAIL — domain `FieldHR` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi (+ dua unique komposit backstop) + factory + model (konstanta Task 7), service (validasi sumber → usability → tautan laporan → anti-duplikat service → `ensureOpen` → tulis; helper tanggal ketat sendiri), policy, resource lewat service, permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=AttendanceTest`
Run: `php artisan test --filter=DailyReportTest`
Expected: PASS (manpower Tahap 5 tidak berubah).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/FieldHR app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/AttendanceFactory.php \
  tests/Feature/FieldHR/AttendanceTest.php
git commit -m "feat: absensi pekerja lapangan per orang per hari"
```

### Task 8: `PayrollEntry` upah manual per periode — rekap kewajiban, bukan kas

**Files:**
- Create: `app/Domains/FieldHR/Models/PayrollEntry.php`, `app/Domains/FieldHR/Services/PayrollEntryService.php`, `app/Domains/FieldHR/Policies/PayrollEntryPolicy.php`, `app/Domains/FieldHR/Filament/Resources/PayrollEntryResource.php` (+ pages)
- Create: migrasi tabel `payroll_entries`; `database/factories/PayrollEntryFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `fieldhr.payroll-entries.view/create` — tanpa `update`: tidak ada permukaan edit), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/FieldHR/PayrollEntryTest.php` (baru)

**Interfaces:**
- Consumes: Task 7 (pola sumber tunggal/subkon kru dan anti-arsip master yang sama; **tidak** membaca `Attendance` untuk menghitung apa pun); `DocumentNumberService::next` P-12; `ensureOpen` pada **kedua** ujung periode; `Project.currency_code` untuk snapshot mata uang. **Tidak** memanggil `PayableService`, tidak menulis `payables`, dan tidak ada transaksi kas (Global Constraints payroll).
- Produces:
  - `App\Domains\FieldHR\Models\PayrollEntry` (`payroll_entries`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `number` string NOT NULL unik, `worker_id` nullable FK, `subcontractor_id` nullable FK, `rab_item_id` nullable FK, `period_start` date, `period_end` date, `amount` decimal(18,2) sebagai string bcmath skala 2, `currency_code` string snapshot dari proyek saat create, `notes` nullable, `recorded_by` FK `users`. Relasi: `project()`, `worker()` nullable, `subcontractor()` nullable, `rabItem()` nullable, `recorder(): BelongsTo<User>` (FK `recorded_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`. **Tanpa kolom status, tanpa FK payable, tanpa field pembayaran.**
  - `App\Domains\FieldHR\Services\PayrollEntryService`:
    ```php
    public function create(array $data, User $actor): PayrollEntry; // $data: project_id, period_start, period_end, amount, worker_id?|subcontractor_id?, rab_item_id?, notes?
    ```
    Semantik dikunci:
    - Aktor strict terhadap proyek; proyek tidak `Closed` sebelum validasi lain/alokasi. `period_start`/`period_end` parse ketat Y-m-d dan `start ≤ end` else `ValidationException` field `period_end`.
    - Sumber tepat satu `worker_id` XOR `subcontractor_id` else `ValidationException` field `source`; usability anti-arsip aktif se-scope proyek persis Task 7 dengan kode `PAYROLL_WORKER_NOT_USABLE` / `PAYROLL_SUBCONTRACTOR_NOT_USABLE`; `rab_item_id` bila terisi wajib item tanpa trashed milik proyek sama else `DomainException('PAYROLL_RAB_ITEM_NOT_USABLE')`.
    - `amount` wajib string yang sesudah trim lolos regex `^\d+(\.\d+)?$`, maksimal 2 digit desimal (lebih → `ValidationException` field `amount`, tidak dibulatkan), dinormalisasi `bcadd($amount, '0', 2)`, dan `> 0` (`bccomp` skala 2) else field yang sama. Tidak ada bacaan `Attendance`, tarif master, atau hari kerja dalam perhitungan apa pun (nilai manual apa adanya).
    - `ensureOpen(..., period_start)` **dan** `ensureOpen(..., period_end)` sebagai bagian validasi terakhir; **lalu** alokasi `next(companyId, branchId, project.code, 'payroll', at: period_start)` dalam `runWith(scope proyek, aktor)`; **lalu** satu `DB::transaction` create dengan `currency_code` = `Project.currency_code` saat itu dan `recorded_by` = aktor (P-12: kegagalan validasi tidak membakar nomor). Duplikat orang+periode diperbolehkan (keputusan Global Constraints) — tidak ada pemeriksaan duplikat pada task ini.
  - Policy (`fieldhr.payroll-entries.*`): baca lenient oleh `.view`; `create` oleh `.create` + strict + bukan `Closed`. Tidak ada method `update` policy untuk permukaan edit (tidak ada halaman edit). Resource: create lewat service (proyek mengecualikan `Closed`; select worker/subkon aktif; select RabItem proyek opsional; `amount` input teks desimal); list/view menampilkan `number` dan `amount`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_payroll_entry_manual_amount_with_number(): void
{
    $entry = app(PayrollEntryService::class)->create([
        'project_id' => $project->id,
        'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        'amount' => '1500000', 'worker_id' => $worker->id,
    ], $actor);
    $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $entry->number);
    $this->assertSame('1500000.00', $entry->amount);
    $this->assertSame($project->currency_code, $entry->currency_code);
    // Bukan kas dan bukan hutang dagang: tidak ada baris payable lahir.
    $this->assertSame(0, Payable::query()->count());
}
```

Tambahan wajib di file yang sama: `test_payroll_invalid_amount_is_rejected_before_number_allocation_and_both_period_ends_require_open_period` (Review Focus butir 4: `amount` `'1e6'`, `'1.234'`, `'0'`, `'-5'` → `ValidationException` field `amount` dan create valid berikutnya tetap `000001`; periode dengan ujung awal terbuka-ujung akhir `Closed` (dan sebaliknya) → `PERIOD_CLOSED` tanpa nomor terbakar; `start > end` → field `period_end`), `test_payroll_requires_exactly_one_usable_source` (XOR + usability + item mismatch → kode Interfaces), `test_payroll_amount_is_never_derived_from_attendance` (worker dengan 0 baris `Attendance` pada periode tetap dapat dibuatkan entri manual; worker dengan baris `Present` tidak mengubah `amount` — satu-satunya sumber angka adalah input), `test_payroll_closed_project_and_scope` (`PROJECT_CLOSED` sebelum alokasi; aktor luar scope → `AuthorizationException`), dan assertion rekap sederhana: jumlah dua entri worker yang sama pada dua periode terpisah dengan `bcadd` di test sama dengan literal yang diharapkan (jumlah manual, bukan turunan).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PayrollEntryTest`
Expected: FAIL — model/service payroll belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model, service (validasi bentuk/penugasan/angka → kedua `ensureOpen` → alokasi P-12 → satu transaksi; helper tanggal ketat dan validasi desimal privat sendiri), policy, resource create/list/view lewat service, 2 permission katalog, registrasi panel + policy. Tanpa panggilan ke domain Procurement/Finance mana pun.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PayrollEntryTest`
Run: `php artisan test --filter=AttendanceTest`
Run: `php artisan test --filter=PayableTest`
Expected: PASS (payable Tahap 4 tidak berubah — bukti tidak ada kait diam-diam payroll→payable).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/FieldHR app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/PayrollEntryFactory.php \
  tests/Feature/FieldHR/PayrollEntryTest.php
git commit -m "feat: entri upah proyek manual bernomor sebagai rekap kewajiban"
```

### Task 9: Bukti kriteria Tahap 6 — gate mutu memblokir opname, K3 dan SDM tercatat end-to-end

**Files:**
- Test: `tests/Feature/Quality/TahapEnamEndToEndTest.php` (baru)
- Modify: hanya file pemilik gap wiring bila E2E menemukannya (policy/registrasi resource kurang, aksi resource belum memanggil service, relasi model kurang) — tanpa fitur domain baru

**Interfaces:**
- Consumes: seluruh Task 1–8 (inspeksi/lab/NCR Task 1–3, gate Task 4 lewat `OpnamePeriodService::submitForApproval` dan `ApprovalService::approve` existing, K3 Task 5–6, absensi→payroll Task 7–8). Tidak ada kode aplikasi baru pada task ini selain perbaikan wiring pemilik gap.
- Produces: bukti kriteria selesai Tahap 6 (spec §12): "item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin" — termin sendiri adalah Tahap 7, jadi bukti tahap ini adalah penegakan pada **satu-satunya** gerbang yang ada (opname submit + final); rantai bukti entry `Approved` dapat ditelusuri ke inspeksi `Accepted` + BA `signed_minutes`, lab `Pass` + `lab_result`, dan NCR yang sudah `Closed` bila ada.

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap6_criteria_flagged_item_blocked_until_quality_lab_and_ncr_clear(): void
{
    // Proyek contoh: RabItem berflag QC+lab pada revisi Approved,
    // entry lengkap foto/backup, periode Open, chain opname siap.
    // 1) Tanpa inspeksi/lab -> submit: QUALITY_INSPECTION_REQUIRED.
    // 2) Accepted TANPA BA -> tetap REQUIRED; BA signed_minutes
    //    Submitted ditambahkan -> lanjut ke lab: LAB_TEST_REQUIRED.
    // 3) Lab Fail tercatat -> LAB_TEST_FAILED. Lab Pass + lab_result
    //    Submitted -> submit lolos.
    // 4) NCR Open terbit sesudah submit -> approve final ditolak
    //    NONCONFORMANCE_OPEN (kelompok/entry tetap Submitted).
    // 5) NCR ditutup (corrective_action + closed_date) -> approve
    //    final berhasil; entry Approved.
    // Assert telusur: entry->rabItem, inspeksi Accepted + attachment
    // signed_minutes Submitted, LabTest Pass + lab_result Submitted,
    // NCR Closed dengan corrective_action terisi.
}

public function test_tahap6_k3_and_field_hr_recorded_end_to_end(): void
{
    // K3: safety inspection + incident (+ completeFollowUp keduanya)
    // dan toolbox meeting dengan ppe_check_notes tercatat pada
    // proyek contoh; assert hitungan dan field kuncinya.
    // SDM: worker Present 3 hari + Absent 1 hari (Task 7), subkon
    // kru 2 hari; payroll manual worker Rp1.500.000,00 dan subkon
    // Rp2.750.000,25 -> jumlah rekap per orang dengan bcadd di test
    // sama dengan literal fixture (tidak dihitung dari absensi).
}
```

Tambahan wajib di file yang sama: `test_tahap6_unflagged_item_opname_flows_without_quality_records` (item tanpa flag lolos submit+final tanpa inspeksi/lab/NCR apa pun — negasi kriteria), `test_tahap6_rejected_inspection_and_failed_lab_block_final_approval` (cabang final dari Review Focus butir 1–2: hasil gagal yang lahir sesudah submit memblokir final dengan kode spesifiknya), `test_tahap6_closed_project_and_closed_period_reject_new_records` (sampel lintas domain: create inspeksi pada proyek `Closed` → `PROJECT_CLOSED`; `recordResult` lab pada `test_date` periode `Closed` → `PERIOD_CLOSED`; create payroll pada proyek `Closed` → `PROJECT_CLOSED` — dan bacaan record lama tetap boleh), dan assertion nomor: NCR dan payroll pertama pada proyek contoh berurutan `...-NCR-...-000001` / `...-PAYROLL-...-000001` (bucket terpisah per jenis).

- [ ] **Step 2: Jalankan test dan pastikan gagal/lulus sesuai wiring**

Run: `php artisan test --filter=TahapEnamEndToEndTest`
Expected: PASS bila seluruh wiring Task 1–8 benar; FAIL selektif menunjuk gap pemiliknya (perbaiki file pemilik gap di task ini dengan assertion yang sama — jangan menambah fitur).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru. Bila E2E menemukan gap wiring (policy belum terdaftar, resource/action belum memanggil service, registrasi resource/policy kurang, relasi `RabItem`/`ProgressEntry` kurang), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite**

Run: `php artisan test --filter=TahapEnamEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1–5 (523 test pada baseline a4b67f2) + Tahap 6 hijau. Ini adalah bukti kriteria selesai Tahap 6: item berflag lab/QC tanpa hasil lolos-gate ditolak di submit, hasil gagal/NCR `Open` memblokir di submit **dan** final, inspeksi `Accepted` ber-BA + lab `Pass` ber-`lab_result` (+ NCR ditutup) meloloskan opname sampai `Approved`, K3 (inspeksi keselamatan, insiden + tindak lanjut selesai, toolbox + cek APD) tercatat, dan absensi→payroll manual cocok dengan fixture.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Quality/TahapEnamEndToEndTest.php # + file pemilik gap wiring bila Step 3 menemukannya
git commit -m "test: bukti kriteria tahap 6 mutu lab k3 dan sdm"
```

---

## Penutup plan

- Plan ini selesai bila Task 9 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal keenam dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang dikunci di sini dan tahap sebelumnya (nama status/vocabulary hasil, kode exception gate mutu, definisi "menjangkau", pemetaan tipe attachment, titik `ensureOpen`, keputusan NCR manual/payroll manual/attendance terpisah, penomoran `ncr`/`payroll`, pola permission, semantik scope) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
