# ManPro Tahap 3 — Dokumen & Engineering/DMS Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 3 aplikasi ManPro — hardening `DocumentAttachmentService::attach()` dan jalur create UI-nya, spesifikasi teknis per `RabItem` lewat attachment berversi, register dokumen proyek sebagai proyeksi baca atas attachment terotorisasi, transmittal pengiriman dokumen dengan konfirmasi penerimaan, register korespondensi surat masuk/keluar, dan penutupan surface generik Filament untuk proyek `Closed` — sehingga pada satu proyek contoh spesifikasi terpasang dan ter-approve, transmittal terkirim dan terkonfirmasi, surat masuk/keluar teregister dengan lampiran, register proyek menemukan semuanya dengan status/approver benar, outsider lintas-scope ditolak baca/download, dan proyek `Closed` menolak mutasi baru (kriteria selesai Tahap 3, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1 fondasi + Tahap 2 kontrak/RAB/jadwal terintegrasi di master): domain `Documents` (spec §6j, §5.5, §5.6) diperluas di atas `DocumentAttachment` polymorphic existing tanpa tabel dokumen duplikat dan tanpa jalur approval/penomoran baru — register adalah proyeksi baca, transmittal dan korespondensi adalah entitas baru tipis yang menempel pada proyek dan, untuk berkasnya, pada attachment kanonis, dan spesifikasi teknis per item hidup di domain `Engineering` (spec §6c) sebagai attachment bertipe baru yang menempel pada `RabItem` lewat `DocumentAttachmentService` existing (`storeFile` → `attach` → `submit`, keputusan via `ApprovalService` subject_key `document_attachment` existing, supersede via `supersede()` existing). Semua transisi berstatus subjek approval melewati service domain pemilik/`ApprovalService`; penomoran transmittal/surat-keluar lewat `DocumentNumberService` existing dengan protokol P-12 (validasi wajib fields → alokasi nomor → transaksi penulis); proyek `Closed` read-only ditegakkan berlapis pada mutation service existing (`AssertsProjectNotClosed`), policy, dan visibilitas aksi Filament.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master f361003).

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua progres/biaya/bukti masa depan menempel pada `RabItem` dalam satu `RabRevision` di dalam satu `Project`; Tahap 3 tidak mengubah jangkar itu — spesifikasi teknis adalah **dokumen bukti** yang menempel pada `RabItem` berversi, bukan kolom nilai baru dan tidak pernah menulis ulang field beku item (`specification` teks, volume, harga, bobot).
- Setiap entitas operasional Tahap 3 membawa `company_id` dan `branch_id` (nullable = level company, diturunkan dari proyek induknya) sejak migrasi pertama; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2, fix wave Tahap 2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope. Tabel keputusan per jenis obyek yang disentuh Tahap 3 (baris existing dikonfirmasi dari kode master, baris baru adalah keputusan plan ini yang wajib diikuti task pemilik):

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `Project`, `Contract`, `ContractGuarantee`, `ContractAmendment` | Lenient: `withinReadScope` (existing) | Strict `withinScope` (existing) |
  | `Tender`, `TenderParticipant`, `TenderBid`, `TenderClarification` | Lenient (existing) | Strict (existing; bukan anak proyek — lihat batas Task 3) |
  | `RabRevision`, `RabItem` | Lenient mengikuti proyek/revisi (existing) | Strict; mutasi item hanya revisi `Draft` (existing) |
  | `ScheduleTask`, `ScheduleMilestone`, `ScheduleTaskDependency`, `ScheduleTaskRabAllocation`, `ScheduleCurvePoint` | Lenient mengikuti proyek (existing) | Strict (existing) |
  | `DocumentAttachment` (termasuk shop drawing Task 11 Tahap 2 dan spesifikasi teknis Task 4 plan ini) | Lenient: formula policy existing `DocumentAttachmentPolicy` (platform lolos; company wajib sama; actor branch-null **atau** record branch-null **atau** cabang sama) | Keputusan approval final strict lewat `ApprovalService::authorizeActor` (`withinScope` terhadap request); transisi service langsung (`submit`/`supersede`) memakai formula lenient existing `assertActorWithinScope` pada `DocumentAttachmentService` — keduanya existing dan **tidak diubah** plan ini |
  | Register dokumen proyek (proyeksi baca `DocumentAttachment` per `project_id`, Task 5) | Lenient mewarisi baris di atas (query daftar = filter company aktor + `branch_id IS NULL OR = aktor` bila terikat cabang, pola `DocumentAttachmentResource::getEloquentQuery()` existing) | Tidak ada tulis; download = baca (`view` policy), bukan putus |
  | `DocumentTransmittal`, `DocumentTransmittalLine` (baru, Task 6) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: create/addLine/removeLine/send/confirmReceipt |
  | `ProjectCorrespondence` (baru, Task 7) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: create/attachLetter/archive |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2), resource menerapkan `getEloquentQuery()` lenient eksplisit, policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`) dengan pola `<domain>.<resource>.<action>`; permission baru Tahap 3 ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Approval tetap dapat dikonfigurasi per `subject_key` per company/cabang lewat `ApprovalConfigService` existing; tidak ada rantai approval hard-code (spec §5.3).
- Gate terkunci blueprint tidak dilonggarkan dan **tidak ditambah**: gate yang ada adalah RAB (`RabRevision`), shop drawing, opname, termin, dan `MaterialApproval` untuk material master berflag `is_critical` (spec §5.3 — diverifikasi: tidak satu pun menyebut spesifikasi teknis, transmittal, atau korespondensi). Karena itu spesifikasi teknis **tidak** mendapat approval chain/subject_key baru: lifecycle-nya adalah lifecycle attachment existing (`Draft` → `submit` → opsional pengajuan `document_attachment` existing → keputusan hanya lewat `ApprovalService`, P-17), dan transmittal/korespondensi **tanpa** approval sama sekali pada tahap ini.
- `DocumentAttachment` adalah satu-satunya mekanisme berkas (spec §5.5): pembuatan dan transisi status hanya lewat `DocumentAttachmentService`; keputusan akhir hanya lewat `ApprovalService`; register (Task 5) adalah proyeksi baca atas tabel `document_attachments` — **tidak ada tabel dokumen/register duplikat**. Taksonomi `DocumentAttachment::TYPES` diperluas dua nilai oleh Task 1 (`technical_specification`, `correspondence_letter`): kolom `type` adalah string polos tanpa DB check/enum (terverifikasi pada migrasi `2026_12_12_000012_create_document_attachments_table.php`), daftar contoh spec §5.5 bersifat "misalnya", dan penambahan nilai konstanta tidak memerlukan migrasi maupun mengubah signature existing. `RabItem::documentAttachments(): MorphMany` existing dipakai ulang (Task 4 menambah relasi terfilter `technicalSpecifications()`).
- Nomor dokumen per company × cabang × proyek × jenis × tahun, unik dan tidak pernah dipakai ulang, lewat `DocumentNumberService::next(...)` existing (format default `'{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, `{SEQ}` 6 digit) dengan protokol P-12: **validasi field wajib dan guard Closed selesai sebelum alokasi**, alokasi **sebelum** `DB::transaction` penulis dibuka; nomor yang terbakar karena kegagalan sesudah alokasi tidak pernah dipakai ulang (spec §5.6). Kunci proyek untuk numbering tetap **kode** proyek (`$project->code`, sentinel `PRJ` bila null di sisi service) — pola Tahap 2 tidak diubah. Nomor register attachment tetap tipe `'attachment'` existing (di dalam `attach()`), bukan diganti per pemakaian.
- Proyek `Closed` read-only (spec §5.7): mutation service menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project)` (`app/Domains/Platform/Support/AssertsProjectNotClosed.php`, fix wave Tahap 2) — sebelum `storeFile`/alokasi nomor pada jalur bernomor/berberkas. Baca/view tidak berubah. Surface UI generik (aksi `EditAction`/`DeleteAction` Filament dan header action halaman edit) yang bypass service digerbang pada policy + visibilitas aksi oleh Task 3 dengan helper yang sama; halaman edit yang sudah memanggil service domain (`EditRabItem`, `EditScheduleTask`, `EditContract`, `EditProject`) tidak diubah perilakunya selain visibilitas.
- `AuditLog` append-only before/after (spec §5.4): model Tahap 3 memakai `HasAuditLog`; transisi domain service menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain (pola Tahap 1/2 existing).
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): `Documents` tidak mengutak-atik tabel `Engineering`/`Contract` selain lewat model relasi induk yang memang denormalisasi scope (proyek/item) dan service pemiliknya; kebutuhan lintas domain pada Tahap 3 dipenuhi `DocumentAttachmentService`, `DocumentNumberService`, dan `ApprovalService` existing.
- Di luar cakupan Tahap 3 (jangan dibangun di plan ini): DMS generik di luar penutup spec §6j — folder tree bebas, pencarian global/full-text search engine, berkas di luar proyek, co-editing/redline/markup PDF, OCR, tanda tangan digital/resmi (non-goal spec §2.2 butir 6 dan §14); PO/gudang & progres lapangan (Tahap 4/5); mutu/lab/K3/SDM (Tahap 6); keuangan/termin/faktur pajak (Tahap 7); notifikasi WA/email untuk transmittal — integrasi Tahap 8 (§6l), pada tahap ini transmittal hanya berstatus dan tercatat siapa-kapan lewat audit (spec §12 Tahap 3 tidak memuat notifikasi).
- Transmittal dan korespondensi adalah entri register (tanggal surat/kirim adalah fakta administratif), bukan posting ke periode proyek (bulan opname/keuangan, spec §5.6) — karena itu service Task 6–7 **tidak** memanggil `PeriodLockService::ensureOpen` (konsisten dengan record bertanggal Tahap 2 seperti kontrak/tender yang juga tidak memposting ke periode); penguncian tanggalnya adalah guard proyek `Closed`. Service tahap berikutnya yang mencatat transaksi periode tetap wajib `ensureOpen` seperti Global Constraints Tahap 2.
- Soft-delete/arsip untuk data operasional, bukan hapus fisik (spec §5.7); tidak ada jalur buka-kembali proyek `Closed` pada tahap ini.
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **Path berkas arbitrer menembus `attach()`** — pemanggil (atau state form yang dimanipulasi) menyerahkan string path sembarang dan terpersist sebagai `file_path`, sehingga bukti menunjuk objek yang tidak pernah ditulis `storeFile` (atau milik company lain), padahal nomor register sudah terbakar untuknya (implikasi §5.5 + §5.6); test: `test_attach_with_non_canonical_file_path_is_rejected_without_burning_number` di Task 1.
2. **Objek yatim dari create UI yang gagal** — file temp Filament dihapus sebelum `attach()` selesai dan/atau kunci kanonis hasil `storeFile` tertinggal saat langkah sesudahnya gagal, sehingga disk menumpuk objek tanpa baris (atau sebaliknya bukti hilang sebelum terpasang) (implikasi §3.3, §5.5); test: `test_failed_filament_create_after_store_leaves_no_objects_on_disk` dan `test_failed_shop_drawing_submission_after_store_leaves_no_objects_on_disk` di Task 2.
3. **Mutasi proyek Closed lewat aksi generik Filament** — `DeleteAction`/`EditAction` bawaan resource menghapus/mengubah baris anak proyek `Closed` (terbukti pada `ScheduleMilestoneResource` yang hanya memiliki `DeleteAction` generik) tanpa pernah memanggil service pemilik yang sudah digerbang `PROJECT_CLOSED` (implikasi §5.7, §17 butir 9); test: `test_closed_project_milestone_delete_action_is_hidden_and_policy_denies` dan `test_closed_project_blocks_generic_delete_and_edit_surfaces` di Task 3.
4. **Register membocorkan berkas lintas scope** — daftar/download register menampilkan attachment proyek/cabang/company lain (atau mengunduh tanpa pemeriksaan policy), padahal register adalah permukaan baca dokumen yang paling luas pada tahap ini (implikasi §5.2, §17 butir 6); test: `test_register_download_for_out_of_scope_attachment_is_forbidden` dan `test_register_list_hides_other_company_and_branch_documents` di Task 5.
5. **Transmittal/surat lahir tanpa nomor sah atau baris lintas proyek** — nomor dialokasikan sebelum validasi field wajib (nomor terbakar oleh penolakan yang seharusnya bersih), baris transmittal menunjuk attachment proyek lain, atau surat keluar dibuat tanpa nomor agenda karena diserahkan ke input bebas (implikasi §5.6, protokol P-12); test: `test_transmittal_create_validation_failure_does_not_burn_number` dan `test_outgoing_correspondence_number_is_allocated_by_service_incoming_requires_manual_number` di Task 6–7.

---

## File Structure

Struktur mengikuti spec §11: domain di `app/Domains/<Domain>/` dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), dan policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Spec §8 tidak menamai entitas transmittal/korespondensi.** Verifikasi spec: §8.7 hanya mendaftar `DocumentAttachment★`-setara (`DocumentAttachment`, `NotificationLog`, `AuditLog`); "transmittal" dan "surat masuk/keluar" hanya muncul konseptual di §6j dan §12. Karena §8 menyatakan dirinya bukan DDL dan §15 menyerahkan skema fisik/naming internal kepada builder, nama kanonis plan ini adalah: `DocumentTransmittal` (`document_transmittals`) + `DocumentTransmittalLine` (`document_transmittal_lines`) dan `ProjectCorrespondence` (`project_correspondences`), semuanya di domain `Documents` (§11). Tidak ada entitas/tabel `DocumentRegister` — register adalah resource Filament proyeksi baca atas `document_attachments` (Task 5).
- **Lifecycle Tahap 3 yang tidak dikunci spec adalah keputusan builder eksplisit plan ini** (§15): transmittal `Draft → Sent → Received` (Task 6); korespondensi `Registered → Archived` dengan pembuatan langsung berstatus `Registered` (Task 7). Spec §6j tidak menetapkan enum status untuk keduanya; enum di atas adalah minimum yang membuat "terkirim & terkonfirmasi" (§12 kriteria perluasan brief) dapat dibuktikan tanpa approval chain.
- **Pihak pada transmittal/korespondensi adalah nama teks bebas** (`sender_name`, `recipient_name`), pola `TenderParticipant.participant_name` Tahap 2 (pihak lawan belum tentu master `Client`/`Supplier` dan spec §6j tidak menautkan transmittal/surat ke master pihak). Korespondensi menempel ke **proyek** (`project_id` NOT NULL), dan berkas suratnya menempel ke record korespondensi lewat attachment (`attachable = ProjectCorrespondence`), bukan sebaliknya.
- Model baru Tahap 3 **tidak** memakai global scope cabang: `HasCompanyBranch` untuk pengisian scope saat create, `HasAuditLog` untuk audit, `SoftDeletes` untuk arsip.

### Domain Documents — `app/Domains/Documents/` (spec §6j, §5.5)

- `Models/DocumentAttachment.php` — Modify Task 1: konstanta `TYPES` ditambah `'technical_specification'` dan `'correspondence_letter'`; tidak ada perubahan kolom migrasi.
- `Services/DocumentAttachmentService.php` — Modify Task 1: validasi pola path kanonis di dalam `attach()` (sesudah validasi type dan resolusi konteks company, sebelum alokasi nomor); signature publik `attach`/`storeFile`/`submit`/`markApproved`/`reject`/`supersede`/`usableForGate` **tidak berubah**.
- `Filament/Resources/Pages/CreateDocumentAttachment.php`, `Filament/Resources/DocumentAttachmentResource.php` (field `file`) — Modify Task 2: cleanup berbasis sukses attach, nama client asli, streaming temp.
- `Filament/Resources/DocumentRegisterResource.php` (+ pages List/View) — Task 5; model `DocumentAttachment`, query `project_id` NOT NULL + scope lenient existing; tanpa halaman create/edit.
- `Models/DocumentTransmittal.php` (`document_transmittals`), `Models/DocumentTransmittalLine.php` (`document_transmittal_lines`), `Services/DocumentTransmittalService.php`, `Policies/DocumentTransmittalPolicy.php`, `Policies/DocumentTransmittalLinePolicy.php`, `Filament/Resources/DocumentTransmittalResource.php` (+ pages) — Task 6.
- `Models/ProjectCorrespondence.php` (`project_correspondences`), `Services/ProjectCorrespondenceService.php`, `Policies/ProjectCorrespondencePolicy.php`, `Filament/Resources/ProjectCorrespondenceResource.php` (+ pages) — Task 7.
- `Models/DocumentAttachment.php` juga dikonsumsi Task 4 (spesifikasi, domain Engineering) dan Task 3 (gerbang edit proyek Closed pada policy existing).

### Domain Engineering — perubahan pada fondasi yang sudah ada

- `Services/ShopDrawingService.php` — Modify Task 2: cleanup kunci kanonis bila `attach()` gagal sesudah `storeFile()` (pola yang sama dengan halaman create UI); urutan pemeriksaan bisnis sebelum `storeFile` (flag/revisi/pending/Closed) tidak diubah.
- `Filament/Resources/Pages/CreateShopDrawing.php`, `Filament/Resources/ShopDrawingResource.php` (field `file`) — Modify Task 2: streaming + nama client asli + temp s3 dibersihkan sesudah sukses/lengkap pada gagal (paritas dengan `CreateDocumentAttachment`).
- `Models/RabItem.php` — Modify Task 4: relasi `technicalSpecifications(): MorphMany` terfilter `type = 'technical_specification'`; `documentAttachments()` existing tidak diubah.
- `Services/TechnicalSpecificationService.php`, `Filament/Resources/TechnicalSpecificationResource.php` (+ pages; model `DocumentAttachment` terfilter `type = 'technical_specification'`, pola `ShopDrawingResource`) — Task 4.

### Domain Contract/Engineering/Platform — perubahan policy untuk proyek Closed (Task 3)

- `Policies/ProjectPolicy.php`, `Policies/ContractPolicy.php`, `Policies/ContractGuaranteePolicy.php` (Contract) dan `Policies/RabRevisionPolicy.php`, `Policies/RabItemPolicy.php`, `Policies/ScheduleTaskPolicy.php`, `Policies/ScheduleMilestonePolicy.php`, `Policies/ScheduleTaskDependencyPolicy.php`, `Policies/ScheduleTaskRabAllocationPolicy.php` (Engineering) — Modify Task 3: method `update`/`delete` menolak record milik proyek `Closed`.
- `Policies/DocumentAttachmentPolicy.php` (Documents) — Modify Task 3: `update` menolak attachment yang `project_id`-nya milik proyek `Closed` (gerbang yang sama menutup edit generik `DocumentAttachmentResource` dan `ShopDrawingResource`).
- Visibilitas aksi generik (`EditAction`/`DeleteAction` tabel dan header halaman edit) pada resource proyek/anaknya — Modify Task 3 per tabel audit di Interfaces task tersebut. Resource tender (`TenderResource`, `TenderBidResource`, `TenderClarificationResource`) dan `ContractAmendmentResource` **tidak** diubah (bukan anak proyek / tidak punya surface hapus — alasan di Interfaces Task 3).

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik: Task 6 menambah `documents.transmittals.view/create/update/delete`, Task 7 menambah `documents.correspondences.view/create/update/delete`. Register (Task 5) dan spesifikasi teknis (Task 4) **memakai ulang** `documents.attachments.manage` existing (pola shop drawing Tahap 2 memakai permission attachment untuk resource terfilternya) — tidak ada permission katalog baru untuk keduanya.
- `database/factories/{DocumentTransmittal,DocumentTransmittalLine,ProjectCorrespondence}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1/2) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit. Factory `DocumentAttachmentFactory` existing **tidak diubah** (path `documents/factory/{uuid}.pdf` milk factory hanya ditulis lewat model langsung, bukan lewat `attach()`, sehingga validasi Task 1 tidak menyentuhnya).
- `tests/Feature/Documents/{DocumentAttachmentHardeningTest,DocumentRegisterTest,DocumentTransmittalTest,ProjectCorrespondenceTest,TahapTigaEndToEndTest}.php`, `tests/Feature/Engineering/TechnicalSpecificationTest.php`, `tests/Feature/Contract/ClosedProjectSurfaceTest.php` (surface Closed juga menyentuh resource Engineering; file mengikuti domain pemilik resource terbanyak — implementor boleh menempatkannya di `tests/Feature/Platform/` bila pola registrasi test lebih dekat, nama class dikunci).

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–8 di bawah adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-4-pengadaan-gudang.md` — Pengadaan & gudang (spec §6d): PR/MRQ, `MaterialApproval` sebagai gate PO untuk material berflag `is_critical`, PO, `GoodsReceipt` + surat jalan, `StockMovement` + opname gudang; selesai bila rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas melewati gate submittal untuk material kritis, dan material non-kritis terbukti tidak digate.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-5-pwa-lapangan-opname.md` — PWA lapangan sampai opname approved (spec §6e, §7.2): offline queue + kamera, laporan harian, `ProgressEntry` (di sinilah `ShopDrawingService::assertWorkAllowed` ditegakkan penuh), foto during/after + before pada entry pertama, manpower/equipment, sinkronisasi, opname periode sampai `Approved`.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-6-mutu-lab-k3-sdm.md` — Mutu/lab, K3, SDM lapangan (spec §6f–§6h): QualityPlan, inspeksi/RFI, `LabTest` kondisional per flag `requires_lab_test`, NCR, sertifikat, K3, `Attendance` + `PayrollEntry`; selesai bila item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i): invoice/termin dari opname approved, retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat, AP/AR, budget vs actual per `RabItem`, tutup periode; selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8): dashboard, laporan owner, kurva-S rencana vs actual, deviasi jadwal/biaya, ekspor Excel/PDF, email + WA modular (termasuk notifikasi transmittal), hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan route yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1+2 terintegrasi, **285 test** pada HEAD f361003) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `DocumentAttachmentService::storeFile(UploadedFile $file, int $companyId): string` (kunci `documents/{companyId}/{YYYY}/{MM}/{uuid}.{ext}`, ext = `strtolower(getClientOriginalExtension())`, uuid `Str::uuid()`), `attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment` — urutan existing di dalam method: (1) validasi `type` terhadap `DocumentAttachment::TYPES` → `ValidationException`, (2) resolusi company dari `CompanyContext` → `MissingCompanyContextException` bila null, (3) alokasi nomor register `next(companyId, branchId, projectCode, 'attachment')`, (4) create baris Draft; `submit(int $attachmentId, int $actorId)`, `markApproved(int $attachmentId, int $actorId)`, `reject(int $attachmentId, int $actorId, string $reason)`, `supersede(int $oldAttachmentId, int $newAttachmentId, int $actorId): DocumentAttachment` (mengembalikan attachment baru), `usableForGate(string $attachableType, int $attachableId, string $type): bool`, konstanta `DocumentAttachment::TYPES`/`STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED`/`GATE_STATUSES` dan kolom `project_id`; `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest` (untuk `DocumentAttachment::class` mensyaratkan status `Submitted`, guard `APPROVAL_ALREADY_PENDING` per pasangan subjek apa pun key-nya, scope request diambil dari record attachment), `approve(int $requestId, int $actorId, ?string $note = null)`, `reject(int $requestId, int $actorId, string $reason)`; `ApprovalConfigService::resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array` dan `seedDefault(string $subjectKey, int $companyId, array $steps): ApprovalChainConfig`; `ApprovalRequestPolicy::submit(User $user, string $subjectKey): bool`; `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` dan `format(...)` dengan signature sama plus `int $sequence` sebelum `$template`, `DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, placeholder `{SEQ}` zero-pad 6 digit; trait `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project): void` (lempar `DomainException('PROJECT_CLOSED')`, path `app/Domains/Platform/Support/AssertsProjectNotClosed.php`); `ChecksCompanyBranch::withinScope(User $user, Model $model): bool` (strict) dan `withinReadScope(User $user, Model $model): bool` (lenient) di `app/Domains/Platform/Policies/Concerns/ChecksCompanyBranch.php`; `CompanyScopedUniqueRule::usingCompanyScope(): Closure` di `app/Domains/Platform/Support/CompanyScopedUniqueRule.php`; `Project::STATUS_DRAFT|STATUS_ACTIVE|STATUS_CLOSED`, `RabRevision::STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED`, guard revisi `RabRevisionService::assertDraft` → `DomainException('RAB_REVISION_NOT_DRAFT')` untuk semua mutasi item (`addItem`/`updateItem`/`removeItem`); `ShopDrawingService::submitForApproval(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment` (storeFile → attach `shop_drawing` → submit → `ApprovalService::submit(..., 'shop_drawing', ...)`), `gateAllowsWork(int $rabItemId): bool`, `assertWorkAllowed(int $rabItemId): void`; `DocumentAttachmentPolicy` (view/update oleh `documents.attachments.manage` + formula scope lenient privat existing, approve oleh `documents.attachments.approve`); pola query lenient `DocumentAttachmentResource::getEloquentQuery()` dan helper `TestCase::useCompanyContext(User $user): void`.

### Task 1: Validasi pola path kanonis pada `DocumentAttachmentService::attach()`

**Files:**
- Modify: `app/Domains/Documents/Services/DocumentAttachmentService.php` (method `attach()`; tambah validasi path + konstanta pola), `app/Domains/Documents/Models/DocumentAttachment.php` (konstanta `TYPES` ditambah dua nilai)
- Test: `tests/Feature/Documents/DocumentAttachmentHardeningTest.php` (baru; test existing `DocumentAttachmentTest` tidak diubah assertion-nya)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; `storeFile()` sebagai satu-satunya produsen kunci kanonis.
- Produces:
  - `DocumentAttachment::TYPES` versi baru (urutan existing dipertahankan, dua nilai ditambah di sebelum `'other'`):
    ```php
    public const TYPES = ['photo_before', 'photo_during', 'photo_after', 'backup_quantity', 'signed_minutes', 'shop_drawing', 'material_certificate', 'delivery_note', 'lab_result', 'invoice_document', 'technical_specification', 'correspondence_letter', 'other'];
    ```
    Alasan penambahan di Interfaces (bukan migrasi): kolom `type` string polos tanpa check constraint DB (terverifikasi migrasi Task 7 Tahap 1); `technical_specification` diperlukan Task 4 agar register/filter dan revisi per-pasangan `(attachable, type)` bermakna, `correspondence_letter` diperlukan Task 7 untuk berkas surat. Pemakai lama (`shop_drawing` T11, `document_attachment` T8 — keduanya sudah hijau) tidak berubah.
  - `DocumentAttachmentService::attach(...)` — signature **tidak berubah** sama sekali. Urutan validasi dikunci persis: (1) type di luar `TYPES` → `ValidationException` field `type` (existing, tetap pertama); (2) company konteks null → `MissingCompanyContextException` (existing, tetap kedua — inilah yang membuat test manifest `test_attach_without_company_context_throws_missing_company_context_exception` dan `test_invalid_attachment_type_is_rejected` tetap hijau tanpa perubahan: keduanya memakai path `documents/x.jpg` dan harus tetap ditolak oleh pemeriksaan lamanya, bukan oleh pemeriksaan baru); (3) **baru**: `$filePath` wajib memenuhi pola kunci keluaran `storeFile()` untuk company hasil resolusi langkah (2):
    ```
    #^documents/{companyId}/\d{4}/\d{2}/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(\.[a-z0-9_-]+)?$#
    ```
    (uuid `Str::uuid()` huruf kecil; ekstensi sudah dinormalisasi huruf kecil oleh `storeFile()`; segmen company wajib sama dengan company konteks — path milik company lain ditolak); pelanggaran → `DomainException('ATTACHMENT_FILE_PATH_INVALID')`; (4) alokasi nomor register (existing) — validasi path berjalan **sebelum** alokasi sehingga penolakan path tidak membakar nomor (protokol P-12); (5) create baris (existing). Tidak ada transaksi luar baru di method ini (existing: `next()` commit mandiri).
  - Perilaku pemanggil existing tidak berubah: `ShopDrawingService` dan `CreateDocumentAttachment` selalu meneruskan kunci hasil `storeFile()` untuk company yang sama dengan konteks/`runWith` pemanggilnya, sehingga lulus pola baru. Baris factory (`DocumentAttachmentFactory`, path `documents/factory/{uuid}.pdf`) dibuat lewat model langsung dan tidak melewati `attach()`, karenanya tidak terpengaruh — factory **tidak** diubah.

- [ ] **Step 1: Tulis failing test**

```php
public function test_attach_with_non_canonical_file_path_is_rejected_without_burning_number(): void
{
    Storage::fake('s3');
    $company = Company::factory()->create(['code' => 'KNS']);
    $otherCompany = Company::factory()->create(['code' => 'LAIN']);
    $uploader = User::factory()->create(['company_id' => $company->id]);
    $this->useCompanyContext($uploader);
    $service = app(DocumentAttachmentService::class);

    // Path arbitrer, path tanpa segmen company/uuid, dan path kanonis
    // milik company lain sama-sama ditolak sebagai exception domain.
    foreach ([
        'documents/x.jpg',
        '../../etc/passwd',
        'documents/'.$otherCompany->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf',
        'documents/'.$company->id.'/2026/01/bukan-uuid.pdf',
        '/documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf',
    ] as $badPath) {
        try {
            $service->attach(Company::class, $company->id, 'other', $badPath, $uploader->id, 'PT Contoh');
            $this->fail('Path tidak kanonis harus ditolak: '.$badPath);
        } catch (DomainException $e) {
            $this->assertSame('ATTACHMENT_FILE_PATH_INVALID', $e->getMessage());
        }
    }

    // Tidak ada nomor attachment terbakar oleh penolakan di atas:
    // alokasi berikutnya tetap sequence pertama pada bucket ini.
    $key = $service->storeFile(UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'), $company->id);
    $attachment = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');
    $this->assertStringEndsWith('-ATTACHMENT-'.now()->year.'-000001', $attachment->register_number);
}

public function test_attach_accepts_store_file_output_including_without_extension(): void
{
    Storage::fake('s3');
    $company = Company::factory()->create();
    $uploader = User::factory()->create(['company_id' => $company->id]);
    $this->useCompanyContext($uploader);
    $service = app(DocumentAttachmentService::class);

    $withExt = $service->attach(Company::class, $company->id, 'technical_specification',
        $service->storeFile(UploadedFile::fake()->create('spec.PDF', 10, 'application/pdf'), $company->id), $uploader->id);
    $this->assertSame('technical_specification', $withExt->type);

    $noExtFile = UploadedFile::fake()->create('berkas', 10, 'application/octet-stream');
    $noExt = $service->attach(Company::class, $company->id, 'correspondence_letter',
        $service->storeFile($noExtFile, $company->id), $uploader->id);
    $this->assertSame('correspondence_letter', $noExt->type);
}
```

Tambahan di file yang sama: assertion urutan — `type` ngawur + path ngawur tetap `ValidationException` (validasi type lebih dulu, pola existing), dan tanpa konteks company + path ngawur tetap `MissingCompanyContextException` (test manifest existing di `DocumentAttachmentTest` adalah penahan sesungguhnya untuk keduanya; kedua test lama itu wajib tetap hijau tanpa diubah).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentAttachmentHardeningTest`
Expected: FAIL — path arbitrer saat ini diterima `attach()` (test pertama gagal pada `fail(...)` pertama / nomor terbakar), dan type baru belum ada di `TYPES`.

- [ ] **Step 3: Implementasi minimal**

Pada `DocumentAttachment::TYPES` tambahkan dua nilai persis Interfaces. Pada `DocumentAttachmentService::attach()`: sesudah resolusi `$companyId` (dan sesudah pemeriksaan null existing), sebelum baris `next(...)`, tambahkan pemeriksaan pola kanonis persis regex Interfaces dengan `{companyId}` terikat nilai hasil resolusi; pelanggaran melempar `DomainException('ATTACHMENT_FILE_PATH_INVALID')`. Perbarui docblock method: tambahkan `@throws DomainException ATTACHMENT_FILE_PATH_INVALID` dan catatan urutan validasi (type → konteks → path → nomor). Tidak mengubah signature, tidak membuka transaksi baru, tidak menyentuh method transisi lain.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentAttachmentHardeningTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Run: `php artisan test --filter=ShopDrawingTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS semuanya — khususnya dua test manifest urutan (`test_invalid_attachment_type_is_rejected`, `test_attach_without_company_context_throws_missing_company_context_exception`) tetap hijau tanpa perubahan di file test lama.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents/Services/DocumentAttachmentService.php \
  app/Domains/Documents/Models/DocumentAttachment.php \
  tests/Feature/Documents/DocumentAttachmentHardeningTest.php
git commit -m "feat: validasi pola path kanonis store file pada attach"
```

### Task 2: Cleanup create UI berbasis sukses attach, nama client asli, dan streaming temp

**Files:**
- Modify: `app/Domains/Documents/Filament/Resources/Pages/CreateDocumentAttachment.php` (`resolveFilePath`/`moveStoredUploadThroughStoreFile`/`handleRecordCreation`), `app/Domains/Documents/Filament/Resources/DocumentAttachmentResource.php` (field `file`: tambah `->storeFileNamesIn('file_names')`), `app/Domains/Engineering/Filament/Resources/Pages/CreateShopDrawing.php` (`resolveUploadedFile`/`handleRecordCreation`), `app/Domains/Engineering/Filament/Resources/ShopDrawingResource.php` (field `file`: tambah `->storeFileNamesIn('file_names')`), `app/Domains/Engineering/Services/ShopDrawingService.php` (`submitForApproval`: cleanup kunci kanonis bila `attach()` gagal)
- Test: `tests/Feature/Documents/DocumentAttachmentHardeningTest.php` (tambah test UI di file yang sama dengan Task 1)

**Interfaces:**
- Consumes: pola kanonis Task 1; signature publik service yang tidak berubah (`storeFile` tetap menerima `UploadedFile`); API Filament terverifikasi di vendor saat plan ditulis — `BaseFileUpload::storeFileNamesIn(string $statePath)` + `getStoredFileNames()` (nama client asli disimpan Filament pada dehydrate hanya bila state path file-names dikonfigurasi; di halaman create, nilainya terbaca dari `$data['file_names']`).
- Produces:
  - **Kontrak cleanup create (berlaku simetris pada kedua halaman create dan pada `ShopDrawingService::submitForApproval`)**: temp s3 hasil simpanan `FileUpload` **tidak dihapus sebelum** `attach()` (atau `submitForApproval` utuh) sukses; bila langkah sesudah `storeFile()` gagal (exception apa pun dari `attach()`/nomor), kunci kanonis hasil `storeFile()` dihapus dari disk `s3` lalu exception diteruskan — tidak ada objek yatim dan tidak ada baris lampiran dari kegagalan itu; pada sukses, temp s3 dihapus dan tepat satu objek (kunci kanonis) tertinggal untuk create UI baru itu. Pada `CreateShopDrawing` yang temp-nya saat ini dibersihkan di `finally` (sesudah service selesai — pola itu sudah benar untuk temp), yang ditambah adalah cleanup kunci kanonis milik service: `ShopDrawingService::submitForApproval` membungkus `attach()` dalam try/catch yang menghapus `$filePath` hasil `storeFile()` bila `attach()` melempar, lalu rethrow (kegagalan sesudah `attach()` sukses — mis. rantai approval belum terkonfigurasi — tetap meninggalkan lampiran `Submitted` yang dapat diajukan ulang seperti perilaku existing terdokumentasi; file itu bukan yatim karena barisnya ada).
  - **Nama client asli**: field `file` pada `DocumentAttachmentResource` dan `ShopDrawingResource` diberi `->storeFileNamesIn('file_names')`; halaman create membaca nama client asli dari `$data['file_names']` (single-file → string; jalur `UploadedFile` mentah tetap `getClientOriginalName()`), dan nilai itulah yang terpersist sebagai `original_name` (menggantikan `basename($rawPath)` temp saat ini). Bila `file_names` kosong, fallback berurutan: `getClientOriginalName()` bila state berupa `UploadedFile`, terakhir basename path temp (hanya jalur non-Filament/legacy).
  - **Streaming**: penyalinan isi temp s3 pada kedua halaman memakai `$disk->readStream($rawPath)` + `stream_copy_to_stream(...)` ke file temp lokal (bukan `$disk->get()` yang memuat seluruh isi ke memori). Signature publik service dan resource tidak berubah; `UploadedFile` sementara tetap dibuat dari path temp lokal untuk diteruskan ke `storeFile()`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_filament_create_records_client_original_name_not_temp_basename(): void
{
    // Pola create sukses existing (test_filament_create_page_* di
    // DocumentAttachmentTest) ditambah satu assertion nama client asli:
    // upload 'gambar bukti final.PDF' harus terpersist apa adanya,
    // bukan basename path temp Filament.
    $this->seed(RolesPermissionsSeeder::class);
    Storage::fake('s3');
    $company = Company::factory()->create(['code' => 'KNS']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $actor->givePermissionTo('documents.attachments.manage');
    $this->actingAs($actor);

    Livewire::test(CreateDocumentAttachment::class)
        ->fillForm([
            'attachable_type' => Company::class, 'attachable_id' => $company->id,
            'type' => 'other', 'file' => UploadedFile::fake()->create('gambar bukti final.PDF', 10, 'application/pdf'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertSame('gambar bukti final.PDF', DocumentAttachment::query()->sole()->original_name);
}

public function test_failed_filament_create_after_store_leaves_no_objects_on_disk(): void
{
    // Tuas kegagalan sesudah storeFile: aktor platform (Direksi)
    // memilih company_id yang tidak ada pada form — storeFile()
    // menulis kunci kanonis, attach() gagal pada alokasi nomor
    // (company tidak ditemukan). Sesudah kegagalan: disk kosong
    // (kanonis dibersihkan, temp dibersihkan) dan tidak ada baris.
    $this->seed(RolesPermissionsSeeder::class);
    Storage::fake('s3');
    $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
    $direksi->assignRole('Direksi');
    $this->actingAs($direksi);

    try {
        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'company_id' => 999999, 'attachable_type' => Company::class,
                'attachable_id' => 1, 'type' => 'other',
                'file' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
            ])
            ->call('create');
    } catch (\Throwable) {
        // Kegagalan di lapisan UI boleh tampil sebagai exception;
        // yang dikunci test ini adalah keadaan disk dan tabel sesudahnya.
    }

    $this->assertSame([], Storage::disk('s3')->allFiles());
    $this->assertDatabaseCount('document_attachments', 0);
}
```

Tambahan di file yang sama (paritas shop drawing): `test_failed_shop_drawing_submission_after_store_leaves_no_objects_on_disk` — halaman `CreateShopDrawing` pada item berflag revisi `Approved` dengan aktor se-company, tetapi company item dihapus sebelum submit sehingga `attach()` gagal pada alokasi nomor; assert disk `s3` kosong dan tidak ada baris `document_attachments` bertipe `shop_drawing` baru. Dan regression: test create sukses existing (`test_filament_create_page_attaches_uploaded_file_as_draft_for_bound_actor`, `ShopDrawingTest` Livewire) tetap hijau — tepat satu objek kanonis di disk sesudah sukses.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentAttachmentHardeningTest`
Expected: FAIL — `original_name` saat ini basename temp; kegagalan sesudah store menyisakan kunci kanonis (dan temp sudah terhapus sebelum attach pada jalur `CreateDocumentAttachment`).

- [ ] **Step 3: Implementasi minimal**

`CreateDocumentAttachment`: restruktur `handleRecordCreation` — `resolveFilePath` hanya menormalisasi **tanpa menghapus** temp (kembalikan juga `$rawPath` temp bila ada); tulis temp lokal via `readStream` + `stream_copy_to_stream`; setelah `storeFile` menghasilkan `$filePath`, bungkus pemanggilan `attach()` (termasuk pengisian metadata `saveQuietly`) dalam try/catch: exception → `Storage::disk('s3')->delete($filePath)` + (temp s3 ikut dibersihkan agar tidak ada sisa; pengguna mengunggah ulang) → rethrow; sukses → hapus temp s3. `original_name` dari `file_names`/jalur mentah per Interfaces. `CreateShopDrawing`: terapkan streaming yang sama di `resolveUploadedFile`; `finally` existing (temp lokal + temp s3 sesudah service) dipertahankan. `ShopDrawingService::submitForApproval`: bungkus `attach()` dengan try/catch penghapus `$filePath` lalu rethrow; langkah lain tidak berubah. Tambahkan `->storeFileNamesIn('file_names')` ke field `file` di kedua resource; kedua halaman membaca `$data['file_names']` bila string non-kosong.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentAttachmentHardeningTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Run: `php artisan test --filter=ShopDrawingTest`
Expected: PASS semuanya (termasuk assertion existing "satu-satunya objek di disk adalah kunci kanonis" pada create sukses).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents/Filament app/Domains/Engineering/Filament \
  app/Domains/Engineering/Services/ShopDrawingService.php \
  tests/Feature/Documents/DocumentAttachmentHardeningTest.php
git commit -m "feat: cleanup create berbasis sukses attach dengan nama client asli dan streaming"
```

### Task 3: Penutupan surface generik proyek Closed pada policy dan aksi Filament

**Files:**
- Modify (policy): `app/Domains/Contract/Policies/ProjectPolicy.php` (`delete`), `app/Domains/Contract/Policies/ContractPolicy.php` (`update`/`delete`), `app/Domains/Contract/Policies/ContractGuaranteePolicy.php` (`update`/`delete` mengikuti kontrak), `app/Domains/Engineering/Policies/RabRevisionPolicy.php`, `app/Domains/Engineering/Policies/RabItemPolicy.php`, `app/Domains/Engineering/Policies/ScheduleTaskPolicy.php`, `app/Domains/Engineering/Policies/ScheduleMilestonePolicy.php`, `app/Domains/Engineering/Policies/ScheduleTaskDependencyPolicy.php`, `app/Domains/Engineering/Policies/ScheduleTaskRabAllocationPolicy.php` (masing-masing `update`/`delete`), `app/Domains/Documents/Policies/DocumentAttachmentPolicy.php` (`update`)
- Modify (resource aksi): `ProjectResource`, `ContractResource`, `ScheduleTaskResource`, `ScheduleMilestoneResource`, `RabItemResource`, `ScheduleTaskRabAllocationResource`, `ShopDrawingResource`, `DocumentAttachmentResource` (tambah `->visible(...)` berbasis policy pada `EditAction`/`DeleteAction` generik tabel; header `DeleteAction` pada `EditProject`/`EditContract` digerbang sama), `ScheduleMilestoneResource` (select proyek pada form mengecualikan proyek `Closed`)
- Test: `tests/Feature/Contract/ClosedProjectSurfaceTest.php` (baru)

**Interfaces:**
- Consumes: guard service existing (`AssertsProjectNotClosed` di semua service turunan Tahap 2 — sudah menolak mutasi lewat service termasuk `PROJECT_CLOSED` sebelum tulis/nomor); pola `ProjectPolicy::update` existing yang sudah menolak `Closed`; pola visibilitas header-delete `EditProjectPeriod` existing (periode `Closed` immutable lewat UI).
- Produces:
  - **Helper policy per record**: setiap policy di daftar Files menambah pemeriksaan proyek-Closed pada method mutasi (`update`, `delete` bila ada): record milik proyek berstatus `Closed` → `false`. Resolusi proyek per record mengikuti relasi existing masing-masing: `Project` = dirinya; `Contract`/`ContractGuarantee` (lewat kontrak) = `project`; `RabRevision`/`RabItem`/`ScheduleTask`/`ScheduleMilestone`/`ScheduleTaskDependency`/`ScheduleTaskRabAllocation` = `project` (denormalisasi `project_id` + relasi existing); `DocumentAttachment` = `project` bila `project_id` terisi (null = bukan objek proyek, gerbang tidak berlaku). Pemeriksaan ini **ditambahkan** pada formula existing (permission + scope yang sudah ada tidak diubah urutan/rumusnya selain tambahan AND ini).
  - **Visibilitas aksi UI**: setiap `EditAction`/`DeleteAction` generik pada resource di daftar Files diberi `->visible(fn ($record) => auth()->user()?->can('update'|'delete', $record) ?? false)` dengan ability yang sesuai aksinya (pola umum existing resource Tahap 1/2); header `DeleteAction` halaman `EditProject`/`EditContract` digerbang ability `delete` yang sama. Resource yang tidak disebut di sini **tidak diubah**: `Tender*` (tender hidup sebelum `Project` ada — bukan anak proyek, status `Closed` tidak terdefinisi padanya; award yang melahirkan `Project` mengikuti guard proyeknya sendiri), `ContractAmendmentResource` (tidak punya surface hapus sejak fix wave Tahap 2), `ScheduleCurvePointResource` (read-only), `ScheduleTaskDependencyResource` aksi `remove` custom (sudah lewat `ScheduleService::removeDependency` yang digerbang Closed di service — policy-nya tetap ditambah gerbang Closed untuk konsistensi, tanpa mengubah aksi), `RabRevisionResource` aksi custom `submit_approval`/`generate_curve` (keduanya lewat service yang sudah digerbang).
  - **Kasus terbukti minimal**: `ScheduleMilestoneResource` adalah satu-satunya aksi tabelnya `DeleteAction::make()` generik (tanpa method service penghapus/edit milestone sama sekali) — gerbang policy + visibilitas di atas menutupnya untuk proyek `Closed` tanpa menciptakan service delete baru (di luar scope; milestone tetap dapat dihapus pada proyek terbuka lewat aksi yang sama).
  - **Opsi form (terbatas, jangan melebar)**: hanya select proyek pada form `CreateScheduleMilestone` (closure `$scopeLookup` di `form()` resource itu) yang ditambah pengecualian proyek `Closed` (query departemen proyek: `where('status', '!=', Project::STATUS_CLOSED)` pada lookup select proyek saja, bukan lookup task). Select proyek pada resource baru Tahap 3 (Task 6–7) mengecualikan `Closed` sejak awal. Form resource lain tidak disentuh task ini.

- [ ] **Step 1: Tulis failing test**

```php
public function test_closed_project_milestone_delete_action_is_hidden_and_policy_denies(): void
{
    $this->seed(RolesPermissionsSeeder::class);
    $company = Company::factory()->create();
    $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
    $milestone = ScheduleMilestone::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
    $actor->givePermissionTo(['engineering.schedule-milestones.view', 'engineering.schedule-milestones.delete']);
    $this->actingAs($actor);

    $this->assertFalse($actor->can('delete', $milestone));

    Livewire::test(ListScheduleMilestones::class)
        ->assertTableActionHidden('delete', $milestone);

    // Proyek terbuka tidak berubah: policy lolos dan aksi terlihat.
    $openMilestone = ScheduleMilestone::factory()->create(['company_id' => $company->id]);
    $this->assertTrue($actor->can('delete', $openMilestone));
    Livewire::test(ListScheduleMilestones::class)
        ->assertTableActionVisible('delete', $openMilestone);
}

public function test_closed_project_blocks_generic_delete_and_edit_surfaces(): void
{
    // Satu test lintas-resource: untuk proyek Closed, policy update/
    // delete MENOLAK pada Project (delete), Contract, RabItem (edit
    // generik), dan DocumentAttachment proyek Closed (edit generik
    // ShopDrawing/Attachment), sementara proyek terbuka tetap lolos.
    // Service path tidak diubah (sudah digerbang PROJECT_CLOSED) —
    // test ini adalah penahan permukaan UI/policy-nya.
    $this->seed(RolesPermissionsSeeder::class);
    $company = Company::factory()->create();
    $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
    $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
    $actor->givePermissionTo([
        'contract.projects.delete', 'contract.contracts.delete', 'contract.contracts.update',
        'engineering.rab-items.update', 'documents.attachments.manage',
    ]);

    $contract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
    $item = RabItem::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
    $attachment = DocumentAttachment::factory()->create([
        'company_id' => $company->id, 'project_id' => $closed->id, 'status' => 'Submitted',
    ]);

    $this->assertFalse($actor->can('delete', $closed));
    $this->assertTrue($actor->can('delete', $open));
    $this->assertFalse($actor->can('delete', $contract));
    $this->assertFalse($actor->can('update', $contract));
    $this->assertFalse($actor->can('update', $item));
    $this->assertFalse($actor->can('update', $attachment));

    // Attachment tanpa proyek (project_id null) tidak terpengaruh gerbang ini.
    $freeAttachment = DocumentAttachment::factory()->create(['company_id' => $company->id, 'project_id' => null]);
    $this->assertTrue($actor->can('update', $freeAttachment));
}
```

Tambahan di file yang sama: aksi tabel tersembunyi untuk `delete` pada `ListProjects`/`ListContracts`/`ListScheduleTasks` bagi record proyek `Closed` (pola `assertTableActionHidden` di atas), dan `test_closed_project_is_not_offered_in_milestone_create_project_options` (GET halaman create milestone sebagai aktor berpermission → opsi relasi select proyek tidak memuat proyek `Closed`, memuat proyek terbuka).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ClosedProjectSurfaceTest`
Expected: FAIL — policy `delete`/`update` saat ini tidak memeriksa status `Closed` pada record anak (dan aksi generik selalu terlihat).

- [ ] **Step 3: Implementasi minimal**

Tambahkan pemeriksaan proyek-Closed pada setiap policy di daftar Files persis Interfaces (relasi proyek existing per model; tanpa query lintas-domain baru selain relasi milik record itu sendiri). Tambahkan `->visible(...)` berbasis `can('update'|'delete', $record)` pada aksi generik resource di daftar Files dan gerbang yang sama pada header `DeleteAction` `EditProject`/`EditContract`. Tambahkan pengecualian `Closed` pada lookup select proyek form `ScheduleMilestoneResource` saja. Tidak mengubah service, tidak mengubah halaman edit yang memanggil service, tidak menyentuh resource tender/amendment.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ClosedProjectSurfaceTest`
Run: `php artisan test`
Expected: PASS seluruh suite (285 test lama + test baru) — khususnya test Tahap 2 yang memakai aksi generik pada proyek terbuka (mis. delete milestone/task pada `ScheduleTest`) tidak berubah perilakunya.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Engineering app/Domains/Documents \
  tests/Feature/Contract/ClosedProjectSurfaceTest.php
git commit -m "feat: gerbang proyek closed pada policy dan aksi generik filament"
```

### Task 4: Spesifikasi teknis per RabItem lewat attachment berversi

**Files:**
- Create: `app/Domains/Engineering/Services/TechnicalSpecificationService.php`, `app/Domains/Engineering/Filament/Resources/TechnicalSpecificationResource.php` (+ pages Create/Edit/List) — resource memakai model `DocumentAttachment` existing (factory existing dipakai test), tidak ada factory/migrasi baru
- Modify: `app/Domains/Engineering/Models/RabItem.php` (relasi `technicalSpecifications()`), `app/Domains/Engineering/Filament/Resources/TechnicalSpecificationResource.php` (field `file` dengan `->storeFileNamesIn('file_names')` sejak awal — pola Task 2), `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Engineering/TechnicalSpecificationTest.php`

**Interfaces:**
- Consumes: `RabItem::documentAttachments(): MorphMany` existing; `DocumentAttachmentService::storeFile/attach/submit/supersede` (Task 1: type `technical_specification` valid, path kanonis wajib); `ApprovalService::submit(DocumentAttachment::class, $id, 'document_attachment', $actorId)` existing untuk pengajuan opsional (tanpa subject_key/gate baru — §5.3 tidak mengunci spesifikasi); guard `RabRevisionService::assertDraft` existing sebagai preseden pembekuan isi revisi; `AssertsProjectNotClosed`; `ChecksCompanyBranch::withinScope`.
- Produces:
  - `App\Domains\Engineering\Models\RabItem::technicalSpecifications(): MorphMany<DocumentAttachment>` — `morphMany(DocumentAttachment::class, 'attachable')->where('type', 'technical_specification')->orderByDesc('revision_number')` (terbaru dulu; histori penuh tetap dapat diquery dari relasi ini).
  - `App\Domains\Engineering\Services\TechnicalSpecificationService`:
    ```php
    public function attachSpecification(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment;
    public function replaceSpecification(int $oldAttachmentId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment;
    public function specificationsForItem(int $rabItemId, User $actor): \Illuminate\Support\Collection; // Collection<int, DocumentAttachment>
    ```
    Semantik dikunci:
    - `attachSpecification`: lookup item tanpa global scope tetapi mengecualikan trashed (pola `ShopDrawingService::findItemForNewSubmission`); aktor wajib `withinScope` strict terhadap item (platform lolos sesuai formula existing); proyek item wajib tidak `Closed` (`AssertsProjectNotClosed`, sebelum `storeFile`); status revisi induk wajib `Draft` **atau** `Approved` — selain itu `DomainException('RAB_REVISION_NOT_DRAFT_OR_APPROVED')`. Keputusan status revisi dinyatakan eksplisit: isi `RabItem` dari revisi `Approved` memang beku (guard `RAB_REVISION_NOT_DRAFT` pada mutasi item Tahap 2 tetap berlaku penuh untuk field item), tetapi **menambah attachment tidak mengubah isi item** — attachment adalah baris bukti baru pada pasangan `(RabItem, technical_specification)` dengan `revision_number` berikutnya otomatis, persis preseden shop drawing yang **wajib** dapat diajukan justru saat revisi `Approved`. `Submitted` (sedang dinilai) dan `Rejected`/`Superseded` ditolak agar bukti tidak menempel pada revisi yang hash isinya belum final / sudah digantikan.
    - Urutan eksekusi: semua pemeriksaan di atas **sebelum** `storeFile($file, $item->company_id)`; lalu `attach(RabItem::class, $rabItemId, 'technical_specification', $key, $actor->id, $issuer, $project->code, $item->branch_id, $item->project_id)` dalam `CompanyContext::runWith(scope item, aktor)` (pola `ShopDrawingService`); bila `attach()` gagal sesudah `storeFile`, kunci kanonis dihapus lalu rethrow (pola Task 2) — tidak ada objek yatim. Hasil: attachment `Draft` revisi berikutnya. Service ini **tidak** memanggil `submit()` maupun `ApprovalService` — pengajuan adalah aksi resource/policy existing (`DocumentAttachmentResource` aksi `submit`/`submit_approval` subject_key `document_attachment`), dan keputusan akhir hanya lewat `ApprovalService` (P-17). Field teks `RabItem.specification` tidak pernah ditulis service ini.
    - `replaceSpecification`: attachment lama wajib bertipe `technical_specification` menempel pada `RabItem` dan berstatus `Submitted`/`Approved` (syarat `supersede()` existing); buat attachment baru lewat jalur `attachSpecification` yang sama (revisi berikutnya otomatis, status revisi induk tetap harus `Draft`/`Approved`), lalu `DocumentAttachmentService::supersede($oldId, $newId, $actorId)` — lama → `Superseded`, baru terhubung via `supersedes_id`. Mengembalikan attachment baru.
    - `specificationsForItem`: baca lenient — aktor wajib `withinReadScope` terhadap item (selain itu `AuthorizationException`); mengembalikan seluruh attachment `technical_specification` item itu terurut `revision_number` menurun (termasuk `Superseded`, agar histori revisi utuh terlihat).
  - `TechnicalSpecificationResource` (model `DocumentAttachment`, query terfilter `type = 'technical_specification'`, slug mengikuti pola `ShopDrawingResource` terverifikasi — tanpa `$slug`, Filament menurunkan `/admin/technical-specifications` dari nama class): create page dengan select `rab_item_id` (item dari revisi `Draft`/`Approved` se-scope perusahaan aktor; proyek `Closed` tidak ditawarkan) + `FileUpload` disk `s3` + `storeFileNamesIn('file_names')` + `issuer` opsional; `handleRecordCreation` memanggil `TechnicalSpecificationService::attachSpecification` dengan streaming/cleanup pola Task 2 (temp tidak dihapus sebelum attach sukses; nama client asli dari `file_names`); aksi tabel `replace` (form upload file baru → `replaceSpecification`) dan `submit` untuk attachment `Draft` miliknya (memanggil `DocumentAttachmentService::submit` — transisi milik attachment sendiri, bukan keputusan approval); **tidak ada aksi approve/reject** di resource ini. Gerbang resource memakai permission `documents.attachments.manage` existing via policy `DocumentAttachmentPolicy` (tanpa permission katalog baru).
  - Tidak ada subject_key, chain config, atau handler approval baru pada task ini (verifikasi §5.3 di Global Constraints).

- [ ] **Step 1: Tulis failing test**

```php
public function test_attach_specification_on_approved_revision_creates_next_draft_without_touching_item(): void
{
    Storage::fake('s3');
    [$item, $actor] = $this->itemOnApprovedRevision(specification: 'Teks spesifikasi awal.');
    $this->useCompanyContext($actor);
    $service = app(TechnicalSpecificationService::class);

    $first = $service->attachSpecification(
        $item->id, UploadedFile::fake()->create('spec-v1.pdf', 100, 'application/pdf'), $actor, 'Engineering',
    );
    $this->assertSame('technical_specification', $first->type);
    $this->assertSame('Draft', $first->status);
    $this->assertSame(1, $first->revision_number);
    $this->assertSame($item->project_id, $first->project_id);

    $second = $service->attachSpecification(
        $item->id, UploadedFile::fake()->create('spec-v2.pdf', 100, 'application/pdf'), $actor, 'Engineering',
    );
    $this->assertSame(2, $second->revision_number);

    // Isi item beku tidak berubah oleh penambahan attachment.
    $this->assertSame('Teks spesifikasi awal.', $item->fresh()->specification);
    $this->assertSame('Approved', $item->rabRevision->fresh()->status);
}

public function test_specification_on_submitted_revision_and_closed_project_is_rejected(): void
{
    Storage::fake('s3');
    [$submittedItem, $actor] = $this->itemOnRevisionWithStatus('Submitted');
    $this->useCompanyContext($actor);

    try {
        app(TechnicalSpecificationService::class)->attachSpecification(
            $submittedItem->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $actor);
        $this->fail('Spesifikasi pada revisi Submitted harus ditolak.');
    } catch (DomainException $e) {
        $this->assertSame('RAB_REVISION_NOT_DRAFT_OR_APPROVED', $e->getMessage());
    }

    [$closedItem, $closedActor] = $this->itemOnClosedProject();
    $this->useCompanyContext($closedActor);
    $this->expectException(DomainException::class);
    $this->expectExceptionMessage('PROJECT_CLOSED');
    app(TechnicalSpecificationService::class)->attachSpecification(
        $closedItem->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $closedActor);
}

public function test_replace_specification_supersedes_old_and_approval_tracks_approver(): void
{
    Storage::fake('s3');
    [$item, $actor] = $this->itemOnApprovedRevision();
    $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
    $this->useCompanyContext($actor);
    app(ApprovalConfigService::class)->seedDefault('document_attachment', $item->company_id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
    ]);
    $service = app(TechnicalSpecificationService::class);
    $attachments = app(DocumentAttachmentService::class);

    $old = $service->attachSpecification($item->id, UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), $actor);
    $attachments->submit($old->id, $actor->id);

    $new = $service->replaceSpecification($old->id, UploadedFile::fake()->create('v2.pdf', 10, 'application/pdf'), $actor);
    $this->assertSame('Superseded', $old->fresh()->status);
    $this->assertSame($old->id, $new->supersedes_id);
    $this->assertSame(2, $new->revision_number);

    // Approval mengikuti jalur attachment existing (subject_key
    // document_attachment); approver tercatat pada attachment baru.
    $attachments->submit($new->id, $actor->id);
    $request = app(ApprovalService::class)->submit(DocumentAttachment::class, $new->id, 'document_attachment', $actor->id);
    app(ApprovalService::class)->approve($request->id, $pm->id);
    $this->assertSame('Approved', $new->fresh()->status);
    $this->assertSame($pm->id, $new->fresh()->approved_by);

    $this->assertSame(
        [$new->id, $old->id],
        $service->specificationsForItem($item->id, $actor)->pluck('id')->all(),
    );
}
```

Helper di kelas test (pola `ShopDrawingTest`): `itemOnApprovedRevision`/`itemOnRevisionWithStatus`/`itemOnClosedProject` membangun proyek+revisi+item lewat service Tahap 2 (`RabRevisionService::createDraft`/`addItem`) dan meng-approve penuh lewat chain RAB bila status akhir `Approved` (helper menulis urutan approve-nya, tidak memalsukan status); `userWithRole(...)` factory + `assignRole`. Tambahan di file yang sama: test Livewire submit `CreateTechnicalSpecification` (warm-up GET `/admin/technical-specifications/create`, `fillForm` item + `UploadedFile::fake()`, `call('create')`, assert attachment `technical_specification` `Draft` terpersist dengan `original_name` = nama client dan tepat satu objek di disk).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TechnicalSpecificationTest`
Expected: FAIL — `TechnicalSpecificationService` dan typena belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah relasi `technicalSpecifications()` pada `RabItem`; buat `TechnicalSpecificationService` persis urutan Interfaces (pemeriksaan flag-status tidak ada — tidak ada flag spesifikasi di `RabItem`; pemeriksaan scope/Closed/status-revisi sebelum `storeFile`; cleanup kunci kanonis bila `attach()` gagal; `replace` lewat `attach` + `supersede` existing); buat resource + pages (create lewat service dengan pola streaming/cleanup Task 2; aksi `replace`/`submit`; tanpa aksi keputusan), daftarkan di panel. Tidak ada migrasi, permission, atau subject_key baru.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=TechnicalSpecificationTest`
Run: `php artisan test --filter=ShopDrawingTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Engineering/TechnicalSpecificationTest.php
git commit -m "feat: spesifikasi teknis per rab item lewat attachment berversi"
```

### Task 5: Register dokumen proyek sebagai proyeksi baca attachment

**Files:**
- Create: `app/Domains/Documents/Filament/Resources/DocumentRegisterResource.php` (+ pages List/View) — **tidak ada service baru**: query register adalah `getEloquentQuery()` resource + gerbang policy existing (keputusan eksplisit: register adalah permukaan baca murni, tidak ada aturan bisnis baru yang butuh service)
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (daftarkan resource)
- Test: `tests/Feature/Documents/DocumentRegisterTest.php`

**Interfaces:**
- Consumes: `DocumentAttachmentPolicy::view`/`viewAny` existing (`documents.attachments.manage` + formula scope lenient privat — dipakai ulang apa adanya, tidak diubah rumusnya); pola `DocumentAttachmentResource::getEloquentQuery()` (filter company aktor + branch-null-or-same); tabel `document_attachments` existing (`project_id` FK Tahap 2 Task 2); relasi `uploadedBy()`/`approvedBy()`/`project()` existing pada model.
- Produces:
  - `App\Domains\Documents\Filament\Resources\DocumentRegisterResource` (model `DocumentAttachment`, slug turunan nama class `/admin/document-registers`, pola `ShopDrawingResource`):
    - `getEloquentQuery()`: query induk **plus** `whereNotNull('project_id')` (register adalah daftar per proyek; attachment tanpa proyek tetap hanya di resource attachment generik) **plus** filter lenient existing (company aktor wajib; aktor terikat cabang: `branch_id IS NULL OR branch_id = aktor`) — identik pola `DocumentAttachmentResource`, tanpa formula baru.
    - Kolom: `register_number`, `type` (badge), `title`/`original_name` (judul tampil; fallback `original_name`), subjek pemilik sebagai teks `attachable_type` terpendek + `attachable_id` (label kolom "Subjek"; tidak ada query lintas domain untuk nama subjek — register tidak mengintip tabel domain lain, spec §11.2), `revision_number`, `status` (badge dengan warna status existing), `issuer`, `uploadedBy.name`, `approvedBy.name` (approver terlihat — kriteria brief), `submitted_at`, `approved_at`, `project.code`.
    - Filter (batas pencarian dikunci — jangan bangun search engine): `SelectFilter` proyek (relasi `project`, opsi dibatasi scope lenient aktor via closure query resource existing pattern), `SelectFilter` `type` (opsi dari `DocumentAttachment::TYPES`), `SelectFilter` `status` (lima status kanonis), filter tanggal `created_at` rentang (`Filter` dengan `whereDate` pada dua `DatePicker` — dari/sampai, keduanya opsional). Kolom pencarian teks hanya yang sudah searchable pada pola existing: `register_number`, `title`, `original_name`, `issuer` (`->searchable()` pada kolomnya). Tidak ada pencarian global lintas resource, tidak ada full-text, tidak ada filter subjek agregat lintas domain.
    - Aksi tabel: `view` (halaman view read-only menampilkan seluruh metadata attachment termasuk `supersedes`/`rejection_reason`/`approvedBy`) dan `download`: visible hanya bila `auth user ->can('view', $record)`; di dalam action periksa ulang `can('view', $record)` selain itu `abort(403)` (pola aksi `submit` existing pada `DocumentAttachmentResource`); mengembalikan `Storage::disk('s3')->download($record->file_path, $record->original_name ?? basename($record->file_path))` (streaming oleh Flyctl `download`, bukan dimuat ke memori aplikasi). Tidak ada aksi create/edit/delete pada resource ini (`canCreate` false implisit — resource hanya mendaftarkan pages index/view).
  - Tidak ada tabel, model, migrasi, factory, permission katalog, atau policy baru pada task ini.

- [ ] **Step 1: Tulis failing test**

```php
public function test_register_list_hides_other_company_and_branch_documents(): void
{
    $this->seed(RolesPermissionsSeeder::class);
    $company = Company::factory()->create();
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $otherCompany = Company::factory()->create();
    $projectA = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);

    DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-A']);
    DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchB->id, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-B']);
    DocumentAttachment::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-X']);
    // Bukan dokumen proyek: tidak pernah masuk register.
    DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'project_id' => null, 'register_number' => 'REG-FREE']);

    $actorA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
    $actorA->givePermissionTo('documents.attachments.manage');
    $this->actingAs($actorA);

    $numbers = DocumentRegisterResource::getEloquentQuery()->pluck('register_number')->all();
    $this->assertSame(['REG-A'], $numbers);
}

public function test_register_download_for_out_of_scope_attachment_is_forbidden(): void
{
    $this->seed(RolesPermissionsSeeder::class);
    Storage::fake('s3');
    $company = Company::factory()->create();
    $foreign = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $filePath = 'documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf';
    Storage::disk('s3')->put($filePath, 'isi');
    $attachment = DocumentAttachment::factory()->create([
        'company_id' => $company->id, 'project_id' => $project->id, 'file_path' => $filePath, 'status' => 'Approved',
    ]);
    $outsider = User::factory()->create(['company_id' => $foreign->id, 'branch_id' => null]);
    $outsider->givePermissionTo('documents.attachments.manage');
    $this->actingAs($outsider);

    $this->assertFalse($outsider->can('view', $attachment));
    Livewire::test(ListDocumentRegister::class)
        ->assertTableActionHidden('download', $attachment);
}
```

Tambahan di file yang sama: test download sukses oleh aktor dalam-scope (pola `callTableAction('download', ...)`/`assertDownloaded` Filament — assert nama file unduhan = `original_name` dan isi sama dengan objek sumber; aktor dengan permission lolos `view` melihat aksi), dan test filter proyek+type+status menemukan attachment spesifikasi Task 4 dengan `approvedBy.name` tampil pada record view (assert kolom record view memuat nama approver dari relasi existing).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentRegisterTest`
Expected: FAIL — `DocumentRegisterResource` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat resource + pages List/View persis Interfaces (query lenient + `whereNotNull(project_id)`, kolom/filter/aksi di atas, download dengan pemeriksaan policy ganda visible+abort), daftarkan di panel. Tidak ada perubahan pada `DocumentAttachmentPolicy`, model, atau migrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentRegisterTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents/Filament app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Documents/DocumentRegisterTest.php
git commit -m "feat: register dokumen proyek sebagai proyeksi baca attachment"
```

### Task 6: Transmittal pengiriman dokumen dengan konfirmasi penerimaan

**Files:**
- Create: `app/Domains/Documents/Models/DocumentTransmittal.php`, `app/Domains/Documents/Models/DocumentTransmittalLine.php`, `app/Domains/Documents/Services/DocumentTransmittalService.php`, `app/Domains/Documents/Policies/DocumentTransmittalPolicy.php`, `app/Domains/Documents/Policies/DocumentTransmittalLinePolicy.php`, `app/Domains/Documents/Filament/Resources/DocumentTransmittalResource.php` (+ pages)
- Create: migrasi tabel `document_transmittals`, `document_transmittal_lines`; `database/factories/DocumentTransmittalFactory.php`, `database/factories/DocumentTransmittalLineFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `documents.transmittals.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy kedua model)
- Test: `tests/Feature/Documents/DocumentTransmittalTest.php`

**Interfaces:**
- Consumes: `Project` Tahap 2 (scope proyek, `STATUS_CLOSED` via trait existing); `DocumentNumberService::next(companyId, branchId, projectCode, 'transmittal')` — dialokasikan **sesudah** validasi field wajib + guard Closed, **sebelum** transaksi penulis (protokol P-12, pola `ContractService::create`); `DocumentAttachment` existing sebagai isi baris (hanya referensi FK — berkas tidak disalin/diunggah ulang); `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints); `AssertsProjectNotClosed`. **Tidak ada** `ApprovalService`/subject_key pada task ini (verifikasi §5.3: transmittal bukan gate terkunci).
- Produces:
  - `App\Domains\Documents\Models\DocumentTransmittal` (`document_transmittals`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `number` string (dari numbering tipe `transmittal`, unik), `sender_name` string NOT NULL, `recipient_name` string NOT NULL, `notes` nullable, `status` (`Draft`|`Sent`|`Received` — konstanta `STATUS_DRAFT`/`STATUS_SENT`/`STATUS_RECEIVED`), `sent_at` nullable datetime, `received_at` nullable datetime, `received_by` nullable FK `users`. Relasi: `project()`, `lines(): HasMany<DocumentTransmittalLine>` (terurut `id`), `receiver(): BelongsTo<User>` (FK `received_by`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Documents\Models\DocumentTransmittalLine` (`document_transmittal_lines`): `company_id`, `branch_id` nullable (turunan header), `document_transmittal_id` FK cascade, `document_attachment_id` FK `document_attachments` (attachment yang dikirim — baris adalah referensi, bukan salinan berkas), `notes` nullable. Unique(`document_transmittal_id`, `document_attachment_id`) — attachment yang sama tidak dapat dikirim dua kali dalam satu transmittal. Relasi: `transmittal()`, `attachment()`. Trait sama dengan header.
  - `App\Domains\Documents\Services\DocumentTransmittalService`:
    ```php
    public function create(array $data, User $actor): DocumentTransmittal; // $data['attachment_ids']? = list<int> baris awal
    public function addLine(int $transmittalId, int $attachmentId, User $actor, ?string $notes = null): DocumentTransmittalLine;
    public function removeLine(int $lineId, User $actor): void;
    public function send(int $transmittalId, User $actor): DocumentTransmittal;
    public function confirmReceipt(int $transmittalId, User $actor): DocumentTransmittal;
    ```
    Semantik dikunci:
    - Semua method memuat proyek/header tanpa global scope lalu memeriksa aktor `withinScope` strict terhadap proyek/header (pelanggaran → `AuthorizationException`); proyek wajib tidak `Closed` (`PROJECT_CLOSED` sebelum alokasi nomor maupun sebelum `storeFile` apa pun — task ini tidak menyimpan berkas).
    - `create`: validasi (tanpa tulis apa pun) — proyek ditemukan & tidak trashed, `sender_name`/`recipient_name` non-kosong setelah trim (kosong → `ValidationException` field terkait), setiap `attachment_ids` (bila ada) lolos pemeriksaan baris di bawah; baru kemudian `next(..., 'transmittal')` dengan kode proyek, lalu satu `DB::transaction`: buat header `Draft` + baris awal. Kegagalan validasi tidak membakar nomor (test penahan Review Focus #5).
    - Pemeriksaan baris (dipakai `create` dan `addLine`): attachment ditemukan; `attachment.company_id === transmittal.company_id` (selain itu `DomainException('TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE')`); bila `attachment.project_id` tidak null wajib sama dengan proyek transmittal (`DomainException('TRANSMITTAL_ATTACHMENT_CROSS_PROJECT')`); belum ada baris untuk pasangan itu (`DomainException('TRANSMITTAL_ATTACHMENT_DUPLICATE')`).
    - `addLine`/`removeLine`: header wajib `Draft` (`DomainException('TRANSMITTAL_NOT_DRAFT')`); `removeLine` memuat header dari baris untuk pemeriksaan yang sama.
    - `send`: hanya `Draft` (`DomainException('TRANSMITTAL_INVALID_TRANSITION')` selain itu) dan wajib ≥ 1 baris (`DomainException('TRANSMITTAL_NO_LINES')`); efek: `Sent` + `sent_at = now()`, satu baris audit manual event `submitted`? — tidak: event domain task ini adalah `sent` (ditulis manual dengan suppress observer generik, pola transisi Tahap 1/2). Baris tidak dapat diubah sesudah `Sent`.
    - `confirmReceipt`: hanya `Sent` (selain itu `TRANSMITTAL_INVALID_TRANSITION`); efek: `Received` + `received_at = now()` + `received_by = actor.id`, audit manual event domain `received`. Penerima dalam sistem adalah aktor terautentikasi yang menekan aksi (konfirmasi dicatat siapa-kapan; penandatanganan resmi oleh pihak luar bukan scope Tahap 3).
  - Policies: header — `viewAny`/`view` oleh `documents.transmittals.view` (+ `withinReadScope` terhadap header untuk `view`); `create` oleh `.create`; `update`/`delete` oleh permission terkait + `withinScope` strict + proyek bukan `Closed` (Task 3). Line policy mengikuti header (view/update/delete digerbang permission header terhadap header induknya, pola `TenderBidPolicy` terhadap tender).
  - Resource: create page memanggil `DocumentTransmittalService::create` (form: proyek — opsi mengecualikan `Closed` sejak awal per Task 3 — `sender_name`, `recipient_name`, `notes`, dan repeater opsional `attachment_ids` yang diteruskan apa adanya ke `$data['attachment_ids']`); halaman view menampilkan baris (attachment `register_number`/`type`/`revision_number` lewat relasi) dengan aksi tambah/hapus baris khusus `Draft` yang memanggil service; aksi tabel `send` (visible bila `Draft` + `can update`) dan `confirm_receipt` (visible bila `Sent` + `can update`) yang memanggil service. Select proyek pada form mengecualikan `Closed`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_transmittal_create_validation_failure_does_not_burn_number(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);
    $service = app(DocumentTransmittalService::class);

    try {
        $service->create(['project_id' => $project->id, 'sender_name' => '  ', 'recipient_name' => 'Owner'], $actor);
        $this->fail('Pengirim kosong harus ValidationException sebelum nomor dialokasikan.');
    } catch (ValidationException $e) {
        $this->assertArrayHasKey('sender_name', $e->errors());
    }
    $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'TRANSMITTAL')->count());

    $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'PT Kontraktor', 'recipient_name' => 'Owner'], $actor);
    $this->assertSame('KNS-JKT-PRJ001-TRANSMITTAL-2026-000001', $transmittal->number);
    $this->assertSame('Draft', $transmittal->status);
}

public function test_transmittal_send_and_confirm_receipt_lifecycle(): void
{
    Storage::fake('s3');
    $company = Company::factory()->create(['code' => 'KNS']);
    $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $attachment = DocumentAttachment::factory()->create([
        'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved', 'register_number' => 'REG-1',
    ]);
    $this->useCompanyContext($actor);
    $service = app(DocumentTransmittalService::class);

    $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);

    // Belum ada baris: send ditolak.
    try {
        $service->send($transmittal->id, $actor);
        $this->fail('Send tanpa baris harus TRANSMITTAL_NO_LINES.');
    } catch (DomainException $e) {
        $this->assertSame('TRANSMITTAL_NO_LINES', $e->getMessage());
    }

    $line = $service->addLine($transmittal->id, $attachment->id, $actor);
    $this->assertSame($attachment->id, $line->attachment->id);
    $service->send($transmittal->id, $actor);
    $this->assertSame('Sent', $transmittal->fresh()->status);
    $this->assertNotNull($transmittal->fresh()->sent_at);

    // Baris beku sesudah terkirim.
    try {
        $service->addLine($transmittal->id, $attachment->id, $actor);
        $this->fail('Tambah baris sesudah Sent harus TRANSMITTAL_NOT_DRAFT.');
    } catch (DomainException $e) {
        $this->assertSame('TRANSMITTAL_NOT_DRAFT', $e->getMessage());
    }
}
``` Tambahan wajib di file yang sama (dinyatakan sebagai test terpisah): `test_confirm_receipt_records_receiver_and_rejects_second_confirmation` (Sent→Received dengan `received_by`/`received_at`, audit event `received` tepat satu baris; konfirmasi kedua → `TRANSMITTAL_INVALID_TRANSITION`), `test_transmittal_line_cross_project_attachment_is_rejected` (attachment proyek lain → `TRANSMITTAL_ATTACHMENT_CROSS_PROJECT`, attachment company lain → `TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE`, duplikat → `TRANSMITTAL_ATTACHMENT_DUPLICATE`), `test_closed_project_rejects_transmittal_create_and_send` (`PROJECT_CLOSED`), dan test Livewire submit `CreateDocumentTransmittal` (assert header `Draft` + nomor `-TRANSMITTAL-...-000001` terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentTransmittalTest`
Expected: FAIL — model/service transmittal belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model (konstanta status header), service dengan urutan validasi → numbering → satu transaksi dan seluruh kode exception Interfaces, kedua policy, resource lewat service (aksi send/confirm/baris), permission katalog, registrasi panel + policy di provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentTransmittalTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/DocumentTransmittalFactory.php \
  database/factories/DocumentTransmittalLineFactory.php \
  tests/Feature/Documents/DocumentTransmittalTest.php
git commit -m "feat: transmittal pengiriman dokumen dengan konfirmasi penerimaan"
```

### Task 7: Register korespondensi surat masuk/keluar berkait proyek

**Files:**
- Create: `app/Domains/Documents/Models/ProjectCorrespondence.php`, `app/Domains/Documents/Services/ProjectCorrespondenceService.php`, `app/Domains/Documents/Policies/ProjectCorrespondencePolicy.php`, `app/Domains/Documents/Filament/Resources/ProjectCorrespondenceResource.php` (+ pages), migrasi tabel `project_correspondences`, `database/factories/ProjectCorrespondenceFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `documents.correspondences.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Documents/ProjectCorrespondenceTest.php`

**Interfaces:**
- Consumes: `Project` Tahap 2; `DocumentNumberService::next(companyId, branchId, projectCode, 'correspondence')` **hanya untuk surat keluar** (keputusan penomoran di bawah); `DocumentAttachmentService::storeFile/attach` dengan type `correspondence_letter` (Task 1); `AssertsProjectNotClosed`; `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints); pola cleanup storeFile→attach Task 2.
- Produces:
  - `App\Domains\Documents\Models\ProjectCorrespondence` (`project_correspondences`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `direction` (`Incoming`|`Outgoing` — konstanta `DIRECTION_INCOMING`/`DIRECTION_OUTGOING`), `number` string NOT NULL (lihat keputusan penomoran), `letter_date` date NOT NULL, `sender_name` nullable, `recipient_name` nullable, `subject` string NOT NULL (perihal), `status` (`Registered`|`Archived` — konstanta `STATUS_REGISTERED`/`STATUS_ARCHIVED`, default `Registered`). Unique(`company_id`, `project_id`, `direction`, `number`). Relasi: `project()`, `attachments(): MorphMany<DocumentAttachment>` (terfilter `type = 'correspondence_letter'`, pola relasi Task 4). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - **Keputusan penomoran (dinyatakan eksplisit, dari spec §5.6):** penomoran otomatis §5.6 berlaku untuk dokumen yang **diterbitkan builder sendiri** — karena itu surat **keluar** (`Outgoing`) mendapat nomor dari `DocumentNumberService` tipe `'correspondence'` (dialokasikan sesudah validasi, sebelum transaksi, pola P-12; input `number` dari form diabaikan untuk arah ini). Surat **masuk** (`Incoming`) membawa nomor agenda pengirim eksternal yang merupakan fakta di luar kendali sistem — nomor itu **manual** (wajib diisi di `create`, disimpan apa adanya, dijaga unik per company+proyek+arah oleh unique di atas). Memaksakan numbering service pada surat masuk akan mengarang nomor yang tidak ada pada surat fisiknya; memaksakan manual pada surat keluar akan membuka celah nomor agenda internal yang kosong/duplikat. Keduanya dicatat di docblock service.
  - `App\Domains\Documents\Services\ProjectCorrespondenceService`:
    ```php
    public function create(array $data, User $actor): ProjectCorrespondence;
    public function attachLetter(int $correspondenceId, UploadedFile $file, User $actor): DocumentAttachment;
    public function archive(int $correspondenceId, User $actor): ProjectCorrespondence;
    ```
    Semantik dikunci:
    - Semua method: muat proyek/record tanpa global scope, aktor `withinScope` strict (pelanggaran → `AuthorizationException`), proyek wajib tidak `Closed` (`PROJECT_CLOSED` sebelum alokasi nomor/storeFile).
    - `create`: validasi tanpa tulis — `direction` salah → `ValidationException` field `direction`; `subject` kosong → `ValidationException` field `subject`; `letter_date` wajib valid date; arah `Incoming` wajib `sender_name` non-kosong **dan** `number` non-kosong (masing-masing `ValidationException` field terkait); arah `Outgoing` wajib `recipient_name` non-kosong. Baru kemudian, khusus `Outgoing`, alokasi nomor `'correspondence'` sebelum satu transaksi pembuatan record `Registered`. Kegagalan validasi tidak membakar nomor (termasuk arah masuk yang tidak pernah menyentuh numbering).
    - `attachLetter`: record wajib `Registered` (selain itu `DomainException('CORRESPONDENCE_NOT_REGISTERED')`); `storeFile($file, $record->company_id)` → `attach(ProjectCorrespondence::class, $id, 'correspondence_letter', $key, $actor->id, $record->sender_name ?? $record->recipient_name /* issuer = pihak surat */, $project->code, $record->branch_id, $record->project_id)` dalam `runWith(scope record, aktor)`; bila `attach()` gagal sesudah store, kunci kanonis dihapus lalu rethrow (pola Task 2). Hasil attachment `Draft` (lifecycle submit/approval mengikuti attachment existing bila diperlukan).
    - `archive`: hanya dari `Registered` berstatus → `Archived` (selain itu `DomainException('CORRESPONDENCE_INVALID_TRANSITION')`); transisi ini mengikuti pola transisi status service lain: suppress observer generik + tepat satu baris audit manual ber-event domain `archived` (event domain baru task ini — dinyatakan di Interfaces agar tidak improvisasi).
  - Policy: `viewAny`/`view` oleh `documents.correspondences.view` (+ `withinReadScope` untuk `view`); `create` oleh `.create`; `update`/`delete` oleh permission terkait + strict + proyek bukan `Closed` (Task 3). Resource: create page memanggil service (form: proyek — opsi mengecualikan `Closed` — direction, `letter_date`, `subject`, `sender_name` visibleOn Incoming, `recipient_name` visibleOn Outgoing, `number` visibleOn Incoming & required di sisi itu; halaman view menampilkan lampiran surat dengan aksi `attach_letter` (FileUpload → service) khusus status `Registered`; aksi tabel `archive` memanggil service. Tidak ada approval apa pun pada task ini.

- [ ] **Step 1: Tulis failing test**

```php
public function test_outgoing_correspondence_number_is_allocated_by_service_incoming_requires_manual_number(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);
    $service = app(ProjectCorrespondenceService::class);

    $out = $service->create([
        'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-01',
        'subject' => 'Penyerahan shop drawing', 'recipient_name' => 'Owner',
        'number' => 'diabaikan-form',
    ], $actor);
    $this->assertSame('KNS-JKT-PRJ001-CORRESPONDENCE-2026-000001', $out->number);
    $this->assertSame('Registered', $out->status);

    // Surat masuk tanpa nomor agenda eksternal: ValidationException
    // field number, dan tidak ada record/numbering yang lahir.
    try {
        $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Undangan rapat koordinasi', 'sender_name' => 'Owner',
        ], $actor);
        $this->fail('Surat masuk tanpa nomor harus ditolak.');
    } catch (ValidationException $e) {
        $this->assertArrayHasKey('number', $e->errors());
    }

    $in = $service->create([
        'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
        'subject' => 'Undangan rapat koordinasi', 'sender_name' => 'Owner', 'number' => 'EXT-045/III/2026',
    ], $actor);
    $this->assertSame('EXT-045/III/2026', $in->number);
    $this->assertSame(1, IssuedDocumentNumber::query()->where('document_type', 'CORRESPONDENCE')->count());
}

public function test_attach_letter_and_archive_lifecycle_with_closed_guard(): void
{
    Storage::fake('s3');
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $this->useCompanyContext($actor);
    $service = app(ProjectCorrespondenceService::class);

    $letter = $service->create([
        'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
        'subject' => 'Instruksi perubahan', 'sender_name' => 'Owner', 'number' => 'EXT-046/III/2026',
    ], $actor);

    $attachment = $service->attachLetter($letter->id, UploadedFile::fake()->create('surat.pdf', 100, 'application/pdf'), $actor);
    $this->assertSame('correspondence_letter', $attachment->type);
    $this->assertSame(ProjectCorrespondence::class, $attachment->attachable_type);
    $this->assertSame($project->id, $attachment->project_id);
    $this->assertSame('Owner', $attachment->issuer);

    $service->archive($letter->id, $actor);
    $this->assertSame('Archived', $letter->fresh()->status);

    $this->expectException(DomainException::class);
    $this->expectExceptionMessage('CORRESPONDENCE_NOT_REGISTERED');
    $service->attachLetter($letter->id, UploadedFile::fake()->create('lagi.pdf', 10, 'application/pdf'), $actor);
}
```

Tambahan di file yang sama: `test_correspondence_validation_for_party_and_subject_and_closed_project` (`Incoming` tanpa `sender_name` → error field `sender_name`; `Outgoing` tanpa `recipient_name` → error field `recipient_name`; proyek `Closed` → `PROJECT_CLOSED` sebelum numbering untuk arah keluar — assert tidak ada baris `CORRESPONDENCE` baru di registry numbering), duplikat nomor masuk per proyek+arah ditolak oleh unique DB (`QueryException`), dan test Livewire submit `CreateProjectCorrespondence` arah keluar (assert nomor `-CORRESPONDENCE-...-000001` terpersist) serta arah masuk (assert `number` manual terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ProjectCorrespondenceTest`
Expected: FAIL — model/service korespondensi belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi (termasuk unique komposit) + factory + model (konstanta direction/status, relasi `attachments()` terfilter), service dengan urutan validasi → numbering (khusus keluar) → transaksi dan seluruh aturan Interfaces, policy, resource lewat service (aksi `attach_letter`/`archive`), permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ProjectCorrespondenceTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ProjectCorrespondenceFactory.php \
  tests/Feature/Documents/ProjectCorrespondenceTest.php
git commit -m "feat: register korespondensi surat masuk dan keluar berkait proyek"
```

### Task 8: Bukti kriteria Tahap 3 — proyek contoh dokumen dan engineering lengkap

**Files:**
- Test: `tests/Feature/Documents/TahapTigaEndToEndTest.php`
- Modify (hanya bila E2E menemukan gap wiring): file pemilik gap yang ditemukan (policy registration, resource action, urutan numbering/cleanup) — perbaikan dilakukan di file pemiliknya dengan assertion yang sama, bukan fitur baru

**Interfaces:**
- Consumes: seluruh task sebelumnya — tidak ada signature baru dari task ini.
- Produces: bukti kriteria selesai Tahap 3 (spec §12): dokumen diterbitkan, disubmit, di-approve/ditolak, dan disupersede dengan histori revisi utuh — pada satu proyek contoh yang juga membuktikan spesifikasi terpasang & ter-approve per item, transmittal terkirim & terkonfirmasi, surat masuk/keluar teregister dengan lampiran, register menemukan semuanya dengan status/approver benar, outsider lintas-scope ditolak baca/download, dan proyek `Closed` menolak mutasi dokumen/surat/transmittal baru. Kriteria §12 Tahap 3 juga menyebut shop drawing berversi sebagai gate — gate itu dibangun Tahap 2 (`ShopDrawingService::gateAllowsWork`); E2E ini menegaskan shop drawing contoh tetap mengalir lewat jalur yang sama (attach kanonis Task 1 tidak mematahkannya) tanpa membangun penegakan progres (Tahap 5).

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap3_criteria_end_to_end_on_example_project(): void
{
    $this->seed(RolesPermissionsSeeder::class);
    Storage::fake('s3');
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
    $project = Project::factory()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        'status' => Project::STATUS_ACTIVE, 'currency_code' => 'IDR',
    ]);
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
    $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
    $pm = $this->user('Project Manager', $company->id, $branch->id);
    $direksi = $this->user('Direksi', $company->id, null);
    $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
    $this->useCompanyContext($site);
    foreach (['rab_revision', 'shop_drawing', 'document_attachment'] as $key) {
        app(ApprovalConfigService::class)->seedDefault($key, $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
    }

    // (1) RAB disetujui berisi item berflag shop drawing (preseden
    //     Tahap 2; tidak dibangun ulang di sini).
    $rab = app(RabRevisionService::class);
    $revision = $rab->createDraft($project->id, 'RAB awal', $site);
    $item = $rab->addItem($revision->id, [
        'code' => 'B', 'name' => 'Pekerjaan gambar wajib', 'unit_id' => $unit->id,
        'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        'requires_shop_drawing' => true, 'specification' => 'Beton fc 25 MPa.',
    ], $site);
    $rabRequest = $rab->submitForApproval($revision->id, $site);
    app(ApprovalService::class)->approve($rabRequest->id, $pm->id);
    app(ApprovalService::class)->approve($rabRequest->id, $direksi->id);
    $this->assertSame('Approved', $revision->fresh()->status);

    // (2) Spesifikasi teknis terpasang pada item Approved, disubmit,
    //     di-approve lewat jalur attachment existing, approver tercatat.
    $specs = app(TechnicalSpecificationService::class);
    $spec = $specs->attachSpecification($item->id, UploadedFile::fake()->create('spec.pdf', 120, 'application/pdf'), $site, 'Engineering');
    app(DocumentAttachmentService::class)->submit($spec->id, $site->id);
    $specRequest = app(ApprovalService::class)->submit(DocumentAttachment::class, $spec->id, 'document_attachment', $site->id);
    app(ApprovalService::class)->approve($specRequest->id, $pm->id);
    app(ApprovalService::class)->approve($specRequest->id, $direksi->id);
    $this->assertSame('Approved', $spec->fresh()->status);
    $this->assertSame($direksi->id, $spec->fresh()->approved_by);
    $this->assertSame('Beton fc 25 MPa.', $item->fresh()->specification);

    // (3) Shop drawing contoh tetap lolos gate perencanaan (jalur
    //     kanonis Task 1 tidak mematahkannya).
    $drawing = app(ShopDrawingService::class)->submitForApproval(
        $item->id, UploadedFile::fake()->create('shop.pdf', 200, 'application/pdf'), $site, 'Engineering',
    );
    $drawingRequest = ApprovalRequest::query()->where('subject_id', $drawing->id)
        ->where('subject_key', 'shop_drawing')->first();
    app(ApprovalService::class)->approve($drawingRequest->id, $pm->id);
    app(ApprovalService::class)->approve($drawingRequest->id, $direksi->id);
    $this->assertTrue(app(ShopDrawingService::class)->gateAllowsWork($item->id));

    // (4) Transmittal: terbit bernomor, baris menunjuk spesifikasi
    //     approved, terkirim, lalu penerima mengonfirmasi.
    $transmittals = app(DocumentTransmittalService::class);
    $transmittal = $transmittals->create([
        'project_id' => $project->id, 'sender_name' => 'PT Kontraktor',
        'recipient_name' => 'Owner', 'attachment_ids' => [$drawing->id],
    ], $site);
    $this->assertSame('KNS-JKT-PRJ001-TRANSMITTAL-2026-000001', $transmittal->number);
    $transmittals->send($transmittal->id, $site);
    $transmittals->confirmReceipt($transmittal->id, $pm);
    $this->assertSame('Received', $transmittal->fresh()->status);
    $this->assertSame($pm->id, $transmittal->fresh()->received_by);

    // (5) Surat keluar bernomor service + surat masuk bernomor manual,
    //     keduanya dengan lampiran surat.
    $letters = app(ProjectCorrespondenceService::class);
    $out = $letters->create([
        'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-01',
        'subject' => 'Pengiriman shop drawing', 'recipient_name' => 'Owner',
    ], $site);
    $this->assertSame('KNS-JKT-PRJ001-CORRESPONDENCE-2026-000001', $out->number);
    $letters->attachLetter($out->id, UploadedFile::fake()->create('surat-keluar.pdf', 100, 'application/pdf'), $site);

    $in = $letters->create([
        'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
        'subject' => 'Persetujuan shop drawing', 'sender_name' => 'Owner', 'number' => 'EXT-900/III/2026',
    ], $site);
    $letterScan = $letters->attachLetter($in->id, UploadedFile::fake()->create('surat-masuk.pdf', 100, 'application/pdf'), $site);
    $this->assertSame('correspondence_letter', $letterScan->type);

    // (6) Register proyek menemukan spesifikasi, shop drawing, dan
    //     kedua lampiran surat dengan status/approver yang benar;
    //     outsider cabang lain tidak melihat satu pun barisnya.
    $insiderNumbers = DocumentRegisterResource::getEloquentQuery()
        ->where('project_id', $project->id)->pluck('register_number')->all();
    $this->assertContains($spec->fresh()->register_number, $insiderNumbers);
    $this->assertContains($drawing->fresh()->register_number, $insiderNumbers);
    $this->assertContains($letterScan->fresh()->register_number, $insiderNumbers);

    $outsider->givePermissionTo('documents.attachments.manage');
    $this->actingAs($outsider);
    $this->assertSame([], DocumentRegisterResource::getEloquentQuery()
        ->where('project_id', $project->id)->pluck('id')->all());
    $this->assertFalse($outsider->can('view', $spec));

    // (7) Proyek Closed menolak mutasi dokumen/surat/transmittal baru.
    $this->useCompanyContext($site);
    app(ProjectService::class)->close($project->id, $site);
    $this->expectException(DomainException::class);
    $this->expectExceptionMessage('PROJECT_CLOSED');
    $specs->attachSpecification($item->id, UploadedFile::fake()->create('terlambat.pdf', 10, 'application/pdf'), $site);
}
```

Helper `user(string $role, ?int $companyId, ?int $branchId): User` ditulis di dalam test (factory + `assignRole`, pola `ApprovalEngineTest`/`TahapDuaEndToEndTest`). Catatan penulisan: urutan approval dua langkah per subjek menulis ulang `approve` PM lalu Direksi secara eksplisit (tidak memalsukan status); nomor transmittal/surat-keluar mengasumsikan bucket pertama pada database test yang di-refresh per test — deterministik dengan `RefreshDatabase`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TahapTigaEndToEndTest`
Expected: FAIL pada titik mana pun alur contoh yang belum terhubung penuh antar-task (atau lolos bila seluruh task sebelumnya benar — dalam hal itu Step 3 hanya registrasi test ini).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru pada task ini. Bila E2E menemukan gap wiring (policy belum terdaftar, aksi resource belum memanggil service, registrasi resource/policy kurang), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task — jangan menambah fitur domain baru di sini.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite Tahap 3**

Run: `php artisan test --filter=TahapTigaEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1+2 (285 test) + Tahap 3 hijau. Ini adalah bukti kriteria selesai Tahap 3: dokumen diterbitkan, disubmit, di-approve/ditolak, dan disupersede dengan histori revisi yang utuh (spec §12), ditambah penutup brief tahap ini (spesifikasi, transmittal, surat, register, penolakan lintas-scope, dan read-only proyek `Closed`).

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Documents/TahapTigaEndToEndTest.php
git commit -m "test: bukti kriteria tahap 3 dokumen engineering dan DMS"
```

---

## Penutup plan

- Plan ini selesai bila Task 8 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal ketiga dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang sudah dikunci di sini dan tahap sebelumnya (nama status, exception code, signature service, subject_key, pola permission, semantik scope) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
- Keputusan builder yang diambil plan ini karena spec menyerahkannya ke builder (§15) dan dinyatakan eksplisit di Interfaces task pemilik: penambahan dua nilai `TYPES`; lifecycle transmittal `Draft→Sent→Received` dan korespondensi `Registered→Archived`; nama entitas `DocumentTransmittal`/`ProjectCorrespondence` (spec §8 tidak menamainya); pihak teks bebas; penomoran surat keluar otomatis vs surat masuk manual (§5.6); spesifikasi tanpa gate approval baru dengan penempelan yang diizinkan pada revisi `Draft`/`Approved` (isi item beku); batas pencarian register (filter proyek/type/status/tanggal + searchable kolom existing, tanpa search engine); gerbang Closed pada policy+visibilitas (service path tidak diubah).
