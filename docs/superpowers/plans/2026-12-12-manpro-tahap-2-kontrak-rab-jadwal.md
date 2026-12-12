# ManPro Tahap 2 — Kontrak, RAB, dan Jadwal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 2 aplikasi ManPro — Project penuh, tender sampai kontrak dan jaminan, `RabRevision`/`RabItem` berversi dengan approval, jadwal task/milestone/dependensi dengan CPM, alokasi bobot dan kurva-S rencana per revisi, gate shop drawing level perencanaan, serta VO sebagai adendum + revisi RAB baru — sehingga proyek contoh memiliki kontrak, RAB approved terversi, dan jadwal yang menghasilkan kurva-S rencana dengan lintasan kritis terhitung benar dari data contoh RAB/jadwal multi-item (kriteria selesai Tahap 2, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1 terintegrasi di master): domain baru `Contract` (spec §6b: Project, Tender, Contract, Amendment) dan `Engineering` (spec §6c: RAB, jadwal/CPM/kurva-S, shop drawing) dibangun di atas fondasi Tahap 1 apa adanya — `ApprovalService`/`ApprovalConfigService`, `DocumentAttachmentService`, `DocumentNumberService`, `PeriodLockService`, `CompanyContext`, audit append-only, RBAC `spatie/laravel-permission`, dan panel Filament — tanpa jalur approval atau penomoran baru. Semua angka uang adalah string decimal bcmath (tanpa float), semua transisi status subjek approval melewati service domain pemilik yang dipanggil `ApprovalService`, dan `RabRevision` approved bersifat beku: perubahan selalu revisi baru (alur VO spec §9.6), tidak pernah edit di tempat.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master Tahap 1).

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data: semua progres, biaya, bukti, dan pembayaran masa depan menempel pada `RabItem` dalam satu `RabRevision` tertentu di dalam satu `Project` (spec §8, §8.8); `RabItem` selalu berversi lewat revisi induknya, tidak ada item lepas per proyek.
- Setiap entitas operasional Tahap 2 membawa `company_id` dan `branch_id` (nullable = level company) sejak migrasi pertama entitas itu; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope. Tabel keputusan per entitas baru Tahap 2:

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `Project` | Lenient: branch-null terlihat se-company | Strict (`ChecksCompanyBranch::withinScope`) |
  | `Contract`, `ContractGuarantee`, `ContractAmendment` | Lenient (mengikuti scope induk proyek/kontrak) | Strict |
  | `Tender`, `TenderParticipant`, `TenderBid`, `TenderClarification` | Lenient | Strict (termasuk award) |
  | `RabRevision`, `RabItem` | Lenient (mengikuti proyek) | Strict; edit hanya saat revisi `Draft` |
  | `ScheduleTask`, `ScheduleMilestone`, `ScheduleTaskDependency`, `ScheduleTaskRabAllocation`, `ScheduleCurvePoint` | Lenient (mengikuti proyek/revisi) | Strict |

  Mekanisme yang dikunci plan ini (karena `BranchScope` Tahap 1 menyaring `branch_id = branch` secara strict pada level model, sehingga tidak dapat dipakai untuk baca lenient): model Tahap 2 memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset / false, pola `DocumentAttachment`); trait `ChecksCompanyBranch` ditambah method baca lenient `withinReadScope(User $user, Model $model): bool` (platform lolos; company wajib sama; lalu actor `branch_id` null **atau** record `branch_id` null **atau** keduanya sama; selain itu false) sementara `withinScope` existing tetap strict untuk putus. Setiap resource Tahap 2 menerapkan `getEloquentQuery()` = query induk **plus** filter lenient eksplisit (`company_id` aktor; dan bila aktor terikat cabang: `branch_id IS NULL OR branch_id = aktor`) — pola `DocumentAttachmentResource::getEloquentQuery()` yang sudah ada. Setiap method publik service domain Tahap 2 memuat record tanpa mengandalkan global scope lalu memeriksa `withinScope` (tulis/putus) atau `withinReadScope` (baca) terhadap aktor sebelum mutasi; tidak ada query bisnis tanpa filter company eksplisit.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`) dengan pola `<domain>.<resource>.<action>` (action ∈ `view`, `create`, `update`, `delete`, plus aksi khusus yang sudah berpreseden seperti `platform.periods.lock`); permission baru Tahap 2 ditambahkan ke katalog oleh task pemiliknya dan seeder peran yang ada menyinkronkannya (`RolesPermissionsSeeder` memberi seluruh katalog kepada `Direksi`). Approval tetap dapat dikonfigurasi per `subject_key` per company/cabang lewat `ApprovalConfigService` existing; tidak ada rantai approval hard-code di kode domain (spec §5.3).
- Gate yang terkunci blueprint tidak boleh dilonggarkan: `RabRevision` harus `Approved` sebelum dipakai sebagai dasar kerja; item berflag `requires_shop_drawing` tidak bisa tercatat resmi sebelum shop drawing terkait `Approved` (diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval — penegakan penuh pada progres adalah Tahap 5, lihat batas di Task 11); opname harus `Approved` sebelum menjadi dasar termin; termin harus melalui approval sebelum `Paid` (gate opname/termin itu sendiri dibangun pada tahapnya masing-masing, Tahap 5 dan 7 — Tahap 2 tidak membangun entitasnya) (spec §5.3, §7.2–§7.3, §14.1).
- VO tidak pernah menimpa RAB lama: VO menghasilkan `RabRevision` baru (copy-forward penuh dari revisi sumber yang `Approved`); revisi lama tidak pernah ditimpa atau dihapus nilainya, progres lama tetap pada revisi di mana ia dicatat (spec §7.4, §9.6). Kurva-S rencana disimpan sebagai snapshot per revisi agar VO tidak menulis ulang baseline lama (spec §6c, §14.1).
- `AuditLog` append-only before/after (spec §5.4): satu baris audit per perubahan bisnis (pola Tahap 1 — transisi domain service menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain); model Tahap 2 memakai `HasAuditLog`.
- Penomoran dokumen per company × cabang × proyek × jenis × tahun, unik dan tidak pernah dipakai ulang; nomor dialokasikan lewat `DocumentNumberService::next(...)` existing **sebelum** transaksi pembuatan dokumen pemanggil dibuka (protokol Task 5/P-12) — nomor yang terbakar karena kegagalan sesudah alokasi tidak pernah dipakai ulang (spec §5.6). Dua konvensi kunci proyek yang sudah ada hidup dari entitas `Project` yang sama dan tidak diubah: numbering memakai **kode** proyek (`$project->code`, sentinel `PRJ` bila null di sisi service), sedangkan periode memakai **id** proyek (`(int) $project->id`) lewat `project_key = (string) id` dengan sentinel `ALL` (Task 2 membuktikan keduanya pada satu proyek).
- Periode tertutup terkunci fail-closed lewat `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` existing dengan hierarki `(branch, project) → (branch, ALL) → (ALL, project) → (ALL, ALL)`; tidak ada entri baru ke periode `Closed`, koreksi hanya di periode berikutnya (spec §5.6). Tahap 2 tidak menambah jalur posting ke periode — service Tahap 2 yang kelak mencatat transaksi bertanggal wajib memanggil `ensureOpen` dengan id proyek.
- Model data multi-mata-uang: setiap nilai uang menyimpan `currency_code`-nya, IDR default, string decimal di semua boundary tanpa float (spec §5.7, §14.1); tidak ada konversi kurs pada tahap RAB/kontrak — item RAB wajib memakai mata uang proyeknya.
- Data operasional memakai soft-delete/arsip, bukan hapus fisik; `Project` berstatus `Closed` menjadi read-only dan tidak ada jalur buka-kembali informal pada Tahap 2 (spec §5.7).
- Semua file bukti lewat `DocumentAttachment` polymorphic existing (tipe kanonis `shop_drawing` untuk shop drawing); pembuatan dan transisi status lampiran hanya lewat `DocumentAttachmentService`, dan keputusan akhir lampiran hanya lewat `ApprovalService` (tidak ada aksi approve langsung di resource) (spec §5.5).
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): domain `Contract` dan `Engineering` tidak mengutak-atik tabel domain lain secara bebas; kebutuhan lintas domain dipenuhi service pemilik (mis. VO meminta salinan revisi dari `RabRevisionService`, bukan menyalin tabel RAB sendiri).
- Di luar cakupan Tahap 2 (jangan dibangun di plan ini): DMS/transmittal/surat/register penuh (Tahap 3), PO/gudang/pengadaan (Tahap 4), progres/opname aktual dan kurva-S actual (Tahap 3/5 — kurva-S Tahap 2 hanya **rencana**), faktur/termin/kas/retensi-lepas aktual (Tahap 7 — retensi dan syarat termin pada Tahap 2 hanya **data kontrak**), mutu/lab/K3/SDM (Tahap 6), notifikasi WA/email (integrasi Tahap 8 — kadaluarsa jaminan cukup status terhitung, tanpa pengiriman apa pun).
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **VO menimpa revisi lama** — adendum/VO yang mengubah volume/harga pada salinan revisi ternyata ikut mengubah item, bobot, atau snapshot kurva-S revisi sumber yang sudah `Approved`, padahal histori revisi lama tidak boleh berubah makna (spec §7.4); test: `test_vo_approval_does_not_change_source_revision_or_its_curve_points` di Task 12.
2. **Bobot alokasi jadwal tidak sama dengan total RAB** — alokasi `ScheduleTask`↔`RabItem` melebihi bobot item atau kurva-S dibuat dari alokasi belum lengkap sehingga kumulatif akhir ≠ 100% padahal terlihat seperti baseline sah (spec §6c); test: `test_allocation_exceeding_item_weight_is_rejected` di Task 9 dan `test_curve_generation_with_incomplete_allocation_is_rejected` di Task 10.
3. **CPM siklus atau dependensi mustahil** — jaringan task berbentuk siklus (atau self-dependency) lolos diam-diam dan menghasilkan tanggal awal/akhir karangan, atau tipe dependensi `FF`/`SF` salah hitung sehingga lintasan kritis fiktif (spec §6c, §15: representasi CPM pilihan builder selama kritis dan kurva-S dapat diaudit); test: `test_cycle_in_task_network_throws` dan `test_sf_dependency_drives_early_finish` di Task 8.
4. **Shop drawing melewati gate lewat status lampiran langsung** — shop drawing berstatus `Submitted` (atau dibuat `Approved` langsung di luar `ApprovalService`) dianggap memenuhi gate padahal spec mensyaratkan `Approved` lewat approval (spec §5.3, §14.1); test: `test_submitted_shop_drawing_does_not_satisfy_gate` di Task 11.
5. **Tender pemenang / kontrak lintas-company** — award menetapkan bid milik tender/company lain (atau PM lintas-company) dan melahirkan `Project`/`Contract` lintas-company yang seharusnya terisolasi penuh (spec §5.2, §9.1); test: `test_award_with_cross_company_bid_is_rejected_and_creates_nothing` di Task 4.

---

## File Structure

Struktur mengikuti spec §11: domain di `app/Domains/<Domain>/` dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), dan policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya (pola yang sama dengan semua policy Tahap 1). Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **FK proyek tunggal**: `contracts.project_id` adalah satu-satunya penaut kontraktual kanonis dan UNIQUE (satu proyek = satu kontrak utama, spec §8.1/§8.8); tidak ada kolom `projects.contract_id` agar tidak ada dua sumber kebenaran. Relasi dibaca dua arah: `Project::contract(): HasOne` (lewat `contracts.project_id`) dan `Contract::project(): BelongsTo`.
- **Nilai kontrak**: `contracts.value` adalah nilai kontrak asal (tidak pernah diubah oleh VO); nilai kontrak terkini diturunkan sebagai `Contract::currentValue(): string` = `value` + jumlah `change_amount` seluruh `ContractAmendment` berstatus `Approved` milik kontrak itu (bcmath, 2dp).
- Model Tahap 2 **tidak** memakai global scope cabang (lihat Global Constraints): `HasCompanyBranch` untuk pengisian scope saat create, `HasAuditLog` untuk audit, `SoftDeletes` untuk arsip.

### Domain Contract — `app/Domains/Contract/` (spec §6b)

- `Models/Project.php` (`projects`), `Services/ProjectService.php`, `Policies/ProjectPolicy.php`, `Filament/Resources/ProjectResource.php` (+ pages Create/Edit/List) — Task 2 (migrasi FK `project_id` pada `project_periods` dan `document_attachments` juga di task ini)
- `Models/Contract.php` (`contracts`), `Models/ContractGuarantee.php` (`contract_guarantees`), `Services/ContractService.php`, `Policies/ContractPolicy.php`, `Policies/ContractGuaranteePolicy.php`, `Filament/Resources/ContractResource.php` (+ pages) — Task 3
- `Models/Tender.php` (`tenders`), `Models/TenderParticipant.php` (`tender_participants`), `Models/TenderBid.php` (`tender_bids`), `Models/TenderClarification.php` (`tender_clarifications`), `Services/TenderService.php`, policies keempat model, `Filament/Resources/TenderResource.php`, `Filament/Resources/TenderBidResource.php`, `Filament/Resources/TenderClarificationResource.php` (+ pages) — Task 4 (migrasi penambah `contracts.tender_id` juga di task ini)
- `Models/ContractAmendment.php` (`contract_amendments`), `Services/ContractAmendmentService.php`, `Policies/ContractAmendmentPolicy.php`, `Filament/Resources/ContractAmendmentResource.php` (+ pages) — Task 12

### Domain Engineering — `app/Domains/Engineering/` (spec §6c)

- `Models/RabRevision.php` (`rab_revisions`), `Models/RabItem.php` (`rab_items`), `Services/RabRevisionService.php`, `Approvals/RabRevisionApprovalHandler.php`, `Policies/RabRevisionPolicy.php`, `Policies/RabItemPolicy.php`, `Filament/Resources/RabRevisionResource.php`, `Filament/Resources/RabItemResource.php` (+ pages) — Task 5 (model+service) dan Task 6 (approval)
- `Models/ScheduleTask.php` (`schedule_tasks`), `Models/ScheduleMilestone.php` (`schedule_milestones`), `Models/ScheduleTaskDependency.php` (`schedule_task_dependencies`), `Services/ScheduleService.php`, policies ketiga model, `Filament/Resources/ScheduleTaskResource.php`, `Filament/Resources/ScheduleMilestoneResource.php`, `Filament/Resources/ScheduleTaskDependencyResource.php` (+ pages) — Task 7
- `Services/CpmService.php`, `Data/CpmResult.php`, `Data/CpmTaskResult.php` — Task 8 (tanpa tabel dan tanpa resource; hasil dihitung on-demand)
- `Models/ScheduleTaskRabAllocation.php` (`schedule_task_rab_allocations`), pembuatan method alokasi pada `Services/ScheduleCurveService.php`, `Policies/ScheduleTaskRabAllocationPolicy.php`, `Filament/Resources/ScheduleTaskRabAllocationResource.php` (+ pages) — Task 9
- `Models/ScheduleCurvePoint.php` (`schedule_curve_points`), method kurva pada `Services/ScheduleCurveService.php`, `Policies/ScheduleCurvePointPolicy.php` (read-only), `Filament/Resources/ScheduleCurvePointResource.php` (list/view saja) — Task 10; **sengaja tanpa factory** — baris kurva hanya boleh lahir dari `generateForRevision`, bukan karangan test
- `Services/ShopDrawingService.php`, `Filament/Resources/ShopDrawingResource.php` (model `DocumentAttachment` terfilter `type = 'shop_drawing'`, + pages) — Task 11; relasi `RabItem::documentAttachments(): MorphMany` ditambah pada Task 11

### Domain Platform — perubahan pada fondasi yang sudah ada

- `Approvals/Services/ApprovalService.php` — Modify Task 1: guard `APPROVAL_ALREADY_PENDING` pada `submit()`, resolusi scope subjek dari record subjek, dan konsultasi handler registry pada finalisasi; sisanya (urutan approve/reject, scope strict, self-approval, delegasi, satu baris audit) **tidak diubah**
- `Approvals/Services/ApprovalSubjectHandler.php` (interface baru) dan `Approvals/Services/ApprovalSubjectHandlerRegistry.php` (singleton baru, didaftarkan di `PlatformServiceProvider::register`) — Task 1
- `Policies/Concerns/ChecksCompanyBranch.php` — Modify Task 2: tambah `withinReadScope()` lenient; `withinScope()` existing tidak diubah
- `Periods/Models/ProjectPeriod.php` — Modify Task 2: tambah relasi `project(): BelongsTo`; `Documents/Models/DocumentAttachment.php` — Modify Task 2: tambah relasi `project(): BelongsTo`
- `app/Providers/PlatformServiceProvider.php` — Modify per task pemilik: registrasi `Gate::policy` model-model baru dan (Task 6) registrasi handler `RabRevision::class`

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik dengan permission `<domain>.<resource>.<action>` domain tersebut: Task 2 `contract.projects.*`, Task 3 `contract.contracts.*`, Task 4 `contract.tenders.*`, Task 5 `engineering.rab-revisions.*` + `engineering.rab-items.*`, Task 7 `engineering.schedule-tasks.*` + `engineering.schedule-milestones.*` + `engineering.schedule-dependencies.*`, Task 9 `engineering.schedule-allocations.*`, Task 10 `engineering.schedule-curves.view`, Task 12 `contract.amendments.*` (masing-masing `view/create/update/delete` kecuali yang dinyatakan khusus). Sub-entitas di bawah induk yang sama memakai permission induknya (guarantee memakai `contract.contracts.update`; participant/bid/clarification memakai `contract.tenders.*`; shop drawing memakai `documents.attachments.manage` existing + gerbang `ApprovalRequestPolicy::submit` untuk `subject_key`nya)
- `database/factories/{Project,Contract,ContractGuarantee,Tender,TenderParticipant,TenderBid,TenderClarification,RabRevision,RabItem,ScheduleTask,ScheduleMilestone,ScheduleTaskDependency,ScheduleTaskRabAllocation,ContractAmendment}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola factory Tahap 1) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit
- `tests/Feature/Platform/ApprovalEngineTest.php` — Modify Task 1 (test guard baru ditambah di file yang sama)
- `tests/Feature/Contract/{ProjectTest,ContractTest,TenderTest,ContractAmendmentVoTest,TahapDuaEndToEndTest}.php`
- `tests/Feature/Engineering/{RabRevisionTest,RabApprovalTest,ScheduleTest,CpmServiceTest,ScheduleAllocationTest,ScheduleCurveTest,ShopDrawingTest}.php`

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–13 di bawah adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-3-dokumen-engineering.md` — Dokumen & engineering/DMS (spec §6j, §6c): DMS terstruktur, register/transmittal/surat, shop drawing berversi sebagai gate penuh; selesai bila dokumen dapat diterbitkan, disubmit, di-approve/ditolak, dan disupersede dengan histori revisi yang utuh.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-4-pengadaan-gudang.md` — Pengadaan & gudang (spec §6d): PR/MRQ, `MaterialApproval` sebagai gate PO untuk material berflag `is_critical`, PO, `GoodsReceipt` + surat jalan, `StockMovement` + opname gudang; selesai bila rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas melewati gate submittal untuk material kritis, dan material non-kritis terbukti tidak digate.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-5-pwa-lapangan-opname.md` — PWA lapangan sampai opname approved (spec §6e, §7.2): offline queue + kamera, laporan harian, `ProgressEntry` (di sinilah `ShopDrawingService::assertWorkAllowed` ditegakkan penuh), foto during/after + before pada entry pertama, manpower/equipment, sinkronisasi, opname periode sampai `Approved`.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-6-mutu-lab-k3-sdm.md` — Mutu/lab, K3, SDM lapangan (spec §6f–§6h): QualityPlan, inspeksi/RFI, `LabTest` kondisional per flag `requires_lab_test`, NCR, sertifikat, K3, `Attendance` + `PayrollEntry`; selesai bila item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i): invoice/termin dari opname approved memakai data retensi/syarat termin kontrak Tahap 2, retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat `RabItem`, AP/AR, budget vs actual per `RabItem`, tutup periode; selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8): dashboard, laporan owner, kurva-S rencana vs actual (snapshot rencana Tahap 2 adalah baseline-nya), deviasi jadwal/biaya, ekspor Excel/PDF, email + WA modular termasuk peringatan kadaluarsa jaminan Tahap 2, hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan route yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1 terintegrasi, 154 test) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual Tahap 1 yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest`, `approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep`, `reject(int $requestId, int $actorId, string $reason): ApprovalStep`; `ApprovalConfigService::resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array` dan `seedDefault(string $subjectKey, int $companyId, array $steps): ApprovalChainConfig`; `DocumentAttachmentService::attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment`, `storeFile(UploadedFile $file, int $companyId): string`, `submit(int $attachmentId, int $actorId): DocumentAttachment`, `markApproved(int $attachmentId, int $actorId): DocumentAttachment`, `usableForGate(string $attachableType, int $attachableId, string $type): bool`, konstanta `DocumentAttachment::TYPES` memuat `'shop_drawing'`; `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` dan `format(...)` dengan signature yang sama plus `int $sequence` sebelum `$template`, `DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`; `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod`; `CompanyContext::user(): ?User`, `runWith(?int $companyId, ?int $branchId, ?int $userId, callable $fn): mixed`; `CompanyScopedUniqueRule::usingCompanyScope(): Closure` di `app/Domains/Platform/Support/CompanyScopedUniqueRule.php`; `WorkItem::ahspUnitPrice(): string` (final-normalized 2dp) dan atribut `WorkItem::$currency_code` (default `'IDR'`); `CurrencyService::defaultCurrency(): string`.

### Task 1: Guard pengajuan ganda dan fondasi multi-subjek pada ApprovalService

**Files:**
- Create: `app/Domains/Platform/Approvals/Services/ApprovalSubjectHandler.php`, `app/Domains/Platform/Approvals/Services/ApprovalSubjectHandlerRegistry.php`
- Modify: `app/Domains/Platform/Approvals/Services/ApprovalService.php` (method `submit`, `applySubjectApproval`, `applySubjectRejection`; constructor menambah `ApprovalSubjectHandlerRegistry`), `app/Providers/PlatformServiceProvider.php` (binding singleton registry)
- Test: `tests/Feature/Platform/ApprovalEngineTest.php` (tambah test baru; test existing tidak diubah perilakunya)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks di atas; perilaku existing Task 8 Tahap 1 (`submit` attachment wajib `Submitted`; urutan approve/reject; finalisasi attachment lewat `markApproved`/`reject` dalam `runWith` scope request).
- Produces:
  - `App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler` (interface):
    ```php
    public function onApproved(ApprovalRequest $request, int $actorId): void;
    public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void;
    ```
  - `App\Domains\Platform\Approvals\Services\ApprovalSubjectHandlerRegistry` (singleton container):
    ```php
    public function register(string $subjectType, ApprovalSubjectHandler $handler): void;
    public function handlerFor(string $subjectType): ?ApprovalSubjectHandler;
    ```
    `handlerFor` mengembalikan null bila tidak ada handler terdaftar untuk `subject_type` itu.
  - `ApprovalService::submit(...)` — perilaku bertambah dua hal, sisanya identik:
    1. **Guard ganda**: di dalam transaksi `submit`, sebelum baris request dibuat, bila sudah ada `ApprovalRequest` berstatus `Pending` untuk pasangan (`subject_type`, `subject_id`) yang sama persis — **apa pun `subject_key`-nya** — lempar `DomainException('APPROVAL_ALREADY_PENDING')`. Pernyataan "apa pun subject_key-nya" dikunci agar satu attachment yang sama tidak dapat diajukan sekaligus sebagai `document_attachment` dan sebagai `shop_drawing`.
    2. **Scope subjek non-attachment**: bila `subjectType` bukan `DocumentAttachment::class` dan merupakan class-string model Eloquent yang record-nya ditemukan (lookup `withoutGlobalScopes()->findOrFail($subjectId)`), `company_id`/`branch_id` request diambil dari record subjek itu; hanya bila subjek bukan model / tidak ditemukan sebagai model, fallback ke company/branch aktor seperti perilaku existing. Resolusi chain tetap `ApprovalConfigService::resolveSteps(subjectKey, companyId, branchId)` dengan nilai hasil resolusi itu.
  - `applySubjectApproval`/`applySubjectRejection` — urutan baru: (1) bila registry memiliki handler untuk `subject_type` request, panggil `onApproved`/`onRejected` di dalam `runWith((int) company request, branch request, actorId, ...)` dan selesai; (2) bila tidak, perilaku existing apa adanya (arm `DocumentAttachment`); (3) selain itu no-op (status request saja yang tercatat). Handler adalah satu-satunya jalur finalisasi subjek non-attachment; service domain pemilik subjek tidak dipanggil `ApprovalService` secara langsung selain lewat handler yang didaftarkannya.

- [ ] **Step 1: Tulis failing test**

Tambahkan ke `ApprovalEngineTest` (helper existing `submittedAttachmentWithActor`/`userWithRole` dipakai ulang):

```php
public function test_double_submit_for_same_subject_is_rejected(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');

    $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('APPROVAL_ALREADY_PENDING');
    $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
}

public function test_second_pending_with_different_subject_key_for_same_attachment_is_also_rejected(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');
    app(\App\Domains\Platform\Approvals\Services\ApprovalConfigService::class)->seedDefault(
        'shop_drawing',
        $attachment->company_id,
        [['role' => 'Project Manager', 'label' => 'Project Manager']],
    );

    $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('APPROVAL_ALREADY_PENDING');
    $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'shop_drawing', $site->id);
}

public function test_registered_subject_handler_receives_final_approval(): void
{
    $company = \App\Domains\Master\Models\Company::factory()->create();
    $subject = \App\Domains\Master\Models\Company::factory()->create();
    $site = $this->userWithRole('Pelaksanaan/Site', $company->id, null);
    $pm = $this->userWithRole('Project Manager', $company->id, null);
    $this->useCompanyContext($site);
    app(\App\Domains\Platform\Approvals\Services\ApprovalConfigService::class)->seedDefault(
        'company_subject_test', $company->id,
        [['role' => 'Project Manager', 'label' => 'Project Manager']],
    );
    $handler = new class implements \App\Domains\Platform\Approvals\Services\ApprovalSubjectHandler {
        public bool $approved = false;
        public function onApproved(ApprovalRequest $request, int $actorId): void { $this->approved = true; }
        public function onRejected(ApprovalRequest $request, int $actorId, string $reason): void {}
    };
    app(\App\Domains\Platform\Approvals\Services\ApprovalSubjectHandlerRegistry::class)
        ->register(\App\Domains\Master\Models\Company::class, $handler);

    $request = $this->approvalService->submit(\App\Domains\Master\Models\Company::class, $subject->id, 'company_subject_test', $site->id);
    $this->assertFalse($handler->approved);

    $this->approvalService->approve($request->id, $pm->id);
    $this->assertTrue($handler->approved);
}
```

Catatan Step 1: resolusi scope dari subjek non-attachment (butir 2 pada Interfaces) diuji utuh pada Task 6 sebagai `test_rab_submit_derives_request_scope_from_revision_not_actor` memakai subjek `RabRevision` sungguhan (aktor branch-null mengajukan revisi ber-branch `JKT`; assert `ApprovalRequest.branch_id` = `JKT` dan chain cabang terkonfigurasi yang dipakai) — pada Tahap 1 belum ada model subjek berkolom company/branch selain attachment yang perilakunya sudah ada.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ApprovalEngineTest`
Expected: FAIL — dua test guard baru gagal karena `submit()` kedua masih berhasil membuat request kedua (belum ada guard).

- [ ] **Step 3: Implementasi minimal**

Buat interface + registry persis Interfaces; daftarkan registry sebagai singleton di `PlatformServiceProvider::register()`; pada `ApprovalService`: inject registry lewat constructor, tambah guard `APPROVAL_ALREADY_PENDING` di dalam transaksi `submit` sesudah resolusi steps dan sebelum pembuatan request pertama (pemeriksaan memakai query `ApprovalRequest` dengan `lockForUpdate` pada baris Pending yang ditemukan), tambah resolusi scope subjek non-attachment sesuai algoritma Interfaces (lookup model existing `withoutGlobalScopes`), dan ubah `applySubjectApproval`/`applySubjectRejection` menjadi urutan handler-registry → arm attachment existing → no-op, tetap dalam `runWith` scope request. Reviewer Task 1 wajib memverifikasi: test existing `ApprovalEngineTest` (self-approval, delegasi, scope strict, chain cabang) tetap hijau tanpa perubahan assertion.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS — seluruh file hijau termasuk dua test guard baru.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Approvals app/Providers/PlatformServiceProvider.php tests/Feature/Platform/ApprovalEngineTest.php
git commit -m "feat: guard pengajuan ganda dan registry handler subjek approval"
```

### Task 2: Project entitas penuh, FK fondasi, dan rekonsiliasi kunci proyek

**Files:**
- Create: `app/Domains/Contract/Models/Project.php`, `app/Domains/Contract/Services/ProjectService.php`, `app/Domains/Contract/Policies/ProjectPolicy.php`, `app/Domains/Contract/Filament/Resources/ProjectResource.php` (+ pages `CreateProject`, `EditProject`, `ListProjects`)
- Create: migrasi tabel `projects`; migrasi penambah FK `project_id` → `projects.id` (`nullOnDelete`) pada `project_periods` dan `document_attachments`; `database/factories/ProjectFactory.php`
- Modify: `app/Domains/Platform/Policies/Concerns/ChecksCompanyBranch.php` (tambah `withinReadScope`), `app/Domains/Platform/Periods/Models/ProjectPeriod.php` (relasi `project()`), `app/Domains/Documents/Models/DocumentAttachment.php` (relasi `project()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `contract.projects.view/create/update/delete/close`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (`Gate::policy(Project::class, ProjectPolicy::class)`)
- Test: `tests/Feature/Contract/ProjectTest.php`

**Interfaces:**
- Consumes: pola master Tahap 1 (`HasCompanyBranch` pengisian scope, `HasAuditLog`, `SoftDeletes`, `CompanyScopedUniqueRule::usingCompanyScope()`, resource dengan `forceScopeForBoundActor`); `DocumentNumberService::next` dan `PeriodLockService::ensureOpen` (paragraf prasyarat Tasks); `CurrencyService::defaultCurrency()` existing; model `Client` (Tahap 1 Task 9).
- Produces:
  - `App\Domains\Contract\Models\Project` — atribut: `company_id`, `branch_id` nullable, `code`, `name`, `client_id` FK `clients`, `project_manager_id` FK `users`, `estimated_value` decimal(18,2) nullable (nilai estimasi awal; nilai kontraktual otoritatif tetap di kontrak), `currency_code` (default dari `CurrencyService::defaultCurrency()`, divalidasi ada di tabel `currencies` berkode sama), `start_date` nullable date, `end_date` nullable date (`end_date >= start_date` bila keduanya terisi), `status` (`Draft`|`Active`|`Closed`). Konstanta: `STATUS_DRAFT`, `STATUS_ACTIVE`, `STATUS_CLOSED`. Unique(`company_id`, `code`) termasuk baris terarsip. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset (Global Constraints). Relasi: `company()`, `branch()`, `client()`, `projectManager(): BelongsTo<User>` (FK `project_manager_id`), `contract(): HasOne<\App\Domains\Contract\Models\Contract>` (Task 3; pada task ini relasi belum ada tabel kontraknya — ditambah Task 3, jangan definisikan dulu).
  - `ChecksCompanyBranch::withinReadScope(User $user, Model $model): bool` — formula lenient persis Global Constraints; `withinScope()` existing tidak berubah perilakunya.
  - `App\Domains\Contract\Services\ProjectService`:
    ```php
    public function create(array $data, User $actor): Project;
    public function update(int $projectId, array $data, User $actor): Project;
    public function activate(int $projectId, User $actor): Project;
    public function close(int $projectId, User $actor): Project;
    ```
    Semantik dikunci: `create`/`update` memvalidasi client se-company dengan proyek (`client.company_id === company proyek`, else `DomainException('PROJECT_CLIENT_OUT_OF_SCOPE')`), PM se-company dan kompatibel cabang strict terhadap `branch_id` proyek (PM `company_id` wajib sama dengan company proyek; bila keduanya tidak null, `branch_id` wajib sama; else `DomainException('PROJECT_MANAGER_OUT_OF_SCOPE')`), `currency_code` ada di `currencies` **atau** sama dengan `CurrencyService::defaultCurrency()` (fallback fondasi `'IDR'` yang juga di-seed `CurrencySeeder` pada instalasi nyata — rule ini yang membuat test tanpa seed tetap deterministik), dan rentang tanggal valid. `update` pada proyek `Closed` → `DomainException('PROJECT_CLOSED')`; `activate` hanya dari `Draft`; `close` dari `Draft`/`Active`; transisi lain → `DomainException('PROJECT_STATUS_INVALID_TRANSITION')`. Semua method memeriksa scope strict aktor terhadap record (`withinScope`, pelanggaran → `AuthorizationException`, pola `ApprovalService`/`MaterialService`) sebelum mutasi.
  - `ProjectPolicy`: `viewAny`/`view` digerbang `contract.projects.view` (+ `withinReadScope` untuk `view`); `create` oleh `contract.projects.create`; `update` oleh `contract.projects.update` + `withinScope` strict + status ≠ `Closed`; `delete` oleh `contract.projects.delete` + strict; `close(User, Project)` oleh `contract.projects.close` + strict.
  - `ProjectResource`: query daftar lenient (Global Constraints); form `code` memakai `->unique(table: 'projects', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope())`; create/edit page memanggil `ProjectService::create`/`update` lewat `handleRecordCreation`/`handleRecordUpdate` (pola `CreateDocumentAttachment`), field scope dipaksa mengikuti aktor terikat (`forceScopeForBoundActor` pola resource master); aksi tabel `activate` dan `close` memanggil service.

- [ ] **Step 1: Tulis failing test**

```php
<?php
namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\CreateProject;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_create_project_submit_persists_row_with_actor_scope(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.projects.view', 'contract.projects.create']);
        $this->actingAs($actor);
        $this->get('/admin/projects/create')->assertOk();

        Livewire::test(CreateProject::class)
            ->fillForm([
                'code' => 'PRJ001', 'name' => 'Gedung Contoh',
                'client_id' => $client->id, 'project_manager_id' => $pm->id,
                'currency_code' => 'IDR', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
                'estimated_value' => '1250000000.00', 'status' => 'Draft',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('projects', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ001', 'currency_code' => 'IDR', 'status' => 'Draft',
        ]);
    }

    public function test_project_code_duplicate_same_company_via_form_is_validation_error_not_500(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo(['contract.projects.view', 'contract.projects.create']);
        $this->actingAs($actor);
        $this->get('/admin/projects/create')->assertOk();

        Livewire::test(CreateProject::class)
            ->fillForm(['code' => 'PRJ001', 'name' => 'Duplikat', 'status' => 'Draft'])
            ->call('create')
            ->assertHasFormErrors(['code']);

        $this->assertSame(1, Project::query()->where('code', 'PRJ001')->count());
    }

    public function test_numbering_and_period_keys_come_from_same_project_entity(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);

        // numbering: kunci proyek = KODE proyek dari entitas yang sama
        $number = app(DocumentNumberService::class)->next(
            $company->id, $branch->id, $project->code, 'contract', null, new \DateTimeImmutable('2026-01-15'),
        );
        $this->assertSame('KNS-JKT-PRJ001-CONTRACT-2026-000001', $number);
        $this->assertSame('PRJ001', IssuedDocumentNumber::query()->where('number', $number)->first()->project_key);

        // periode: kunci proyek = (string) id proyek dari entitas yang sama
        $this->assertSame((string) $project->id, ProjectPeriod::projectKeyFor((int) $project->id));
        $found = app(PeriodLockService::class)->ensureOpen(
            $company->id, $branch->id, (int) $project->id, new \DateTimeImmutable('2026-01-20'),
        );
        $this->assertSame($period->id, $found->id);
    }

    public function test_closed_project_rejects_update_and_branch_bound_actor_reads_but_cannot_decide_company_level_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $companyLevel = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'status' => 'Active',
        ]);
        $actorA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $actorA->givePermissionTo(['contract.projects.view', 'contract.projects.update', 'contract.projects.close']);

        // Baca lenient: terlihat; putus strict: tidak.
        $this->assertTrue($actorA->can('view', $companyLevel));
        $this->assertFalse($actorA->can('update', $companyLevel));
        $this->assertFalse($actorA->can('close', $companyLevel));

        $this->useCompanyContext($actorA);
        $service = app(\App\Domains\Contract\Services\ProjectService::class);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->close($companyLevel->id, $actorA);

        $closed = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branchA->id, 'status' => 'Closed',
        ]);
        try {
            $service->update($closed->id, ['name' => 'Baru'], $actorA);
            $this->fail('Update proyek Closed harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
    }

    public function test_create_with_cross_company_project_manager_is_rejected(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $foreignPm = User::factory()->create(['company_id' => $otherCompany->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('PROJECT_MANAGER_OUT_OF_SCOPE');
        app(\App\Domains\Contract\Services\ProjectService::class)->create([
            'company_id' => $company->id, 'code' => 'PRJ009', 'name' => 'X',
            'client_id' => $client->id, 'project_manager_id' => $foreignPm->id,
            'currency_code' => 'IDR', 'status' => 'Draft',
        ], $actor);
    }
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ProjectTest`
Expected: FAIL — model `Project` dan permission `contract.projects.*` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi `projects` (termasuk unique `company_id + code`), migrasi FK terpisah untuk `project_periods.project_id` dan `document_attachments.project_id` (kedua tabel sudah ada sejak Tahap 1 dengan kolom polos; `down()` melepas FK yang ditambah, bukan tabelnya), model + factory + service + policy + resource persis Interfaces, tambah `withinReadScope` pada trait existing tanpa mengubah `withinScope`, tambah relasi `project()` pada kedua model fondasi, permission baru ke `PermissionCatalog`, registrasi policy + resource.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ProjectTest`
Run: `php artisan test --filter=PeriodLockTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: PASS semuanya (test fondasi lama tidak berubah perilakunya).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Platform/Policies app/Domains/Platform/Periods/Models/ProjectPeriod.php \
  app/Domains/Documents/Models/DocumentAttachment.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ProjectFactory.php tests/Feature/Contract/ProjectTest.php
git commit -m "feat: entitas project penuh dengan FK fondasi dan kunci proyek terpadu"
```

### Task 3: Contract dengan jaminan, retensi, dan syarat termin sebagai data

**Files:**
- Create: `app/Domains/Contract/Models/Contract.php`, `app/Domains/Contract/Models/ContractGuarantee.php`, `app/Domains/Contract/Services/ContractService.php`, `app/Domains/Contract/Policies/ContractPolicy.php`, `app/Domains/Contract/Policies/ContractGuaranteePolicy.php`, `app/Domains/Contract/Filament/Resources/ContractResource.php` (+ pages)
- Create: migrasi tabel `contracts`, `contract_guarantees`; `database/factories/ContractFactory.php`, `database/factories/ContractGuaranteeFactory.php`
- Modify: `app/Domains/Contract/Models/Project.php` (tambah relasi `contract(): HasOne`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `contract.contracts.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy Contract + ContractGuarantee)
- Test: `tests/Feature/Contract/ContractTest.php`

**Interfaces:**
- Consumes: `Project` Task 2; `DocumentNumberService::next(companyId, branchId, projectCode, 'contract')` — wajib dialokasikan **sebelum** transaksi pembuatan kontrak dibuka (nomor hangus bila pembuatan gagal sesudah alokasi, pola Task 5/P-12); `CompanyContext::runWith(mixed $fn)` untuk lookup aktor tanpa konteks ambient yang salah.
- Produces:
  - `App\Domains\Contract\Models\Contract` — atribut: `company_id`, `branch_id` nullable (diturunkan dari proyek saat create), `project_id` FK `projects` NOT NULL + UNIQUE (satu proyek satu kontrak utama), `number` string (dari numbering, unik), `value` decimal(18,2) > 0 (nilai kontrak **asal**), `currency_code` (wajib sama dengan `project.currency_code`; default diambil dari proyek), `start_date`, `end_date` (end ≥ start), `retention_percent` decimal(5,2) (0–100), `retention_release_schedule` json nullable — list item `{"stage": string, "percent": string, "conditions": list<string>}` (jadwal pelepasan per kontrak; lepas sekali di FHO atau bertahap mis. sebagian di PHO, spec §6b/§14.1), `payment_term_days` unsigned int nullable, `payment_term_description` text nullable (syarat termin sebagai **data kontrak**; tidak ada entitas invoice/termin pada task ini), `status` (`Draft`|`Active`|`Completed`|`Terminated`). Relasi: `project()`, `guarantees(): HasMany`, `amendments(): HasMany` (Task 12). Method `currentValue(): string` — pada task ini (tabel amendment belum ada) = `bcadd(value, '0', 2)`; Task 12 memperluasnya menjadi `value` + jumlah `change_amount` amendment `Approved` (method yang sama, signature tidak berubah).
  - `App\Domains\Contract\Models\ContractGuarantee` — atribut: `company_id`, `branch_id` nullable (diturunkan dari kontrak), `contract_id` FK cascade, `type` (konstanta `TYPE_PERFORMANCE = 'Performance'`, `TYPE_ADVANCE_PAYMENT = 'AdvancePayment'`, `TYPE_MAINTENANCE = 'Maintenance'`, `TYPE_BID = 'Bid'`, `TYPE_OTHER = 'Other'`), `amount` decimal(18,2) > 0, `currency_code` (default = mata uang kontrak), `issuer` string NOT NULL, `issued_date` nullable date, `expires_on` date NOT NULL. Method `guaranteeStatus(DateTimeImmutable $on): string` — `'Expired'` bila `$on` (tanggalnya) > `expires_on`; `'ExpiringSoon'` bila selisih `expires_on − $on` ≤ 30 hari dan ≥ 0; selain itu `'Active'`. Ambang 30 hari adalah keputusan builder eksplisit plan ini; status kadaluarsa ini murni terhitung dari data (notifikasi peringatan adalah Tahap 8).
  - `App\Domains\Contract\Services\ContractService`:
    ```php
    public function create(array $data, User $actor): Contract;        // $data['guarantees']? = list<array> jaminan awal
    public function update(int $contractId, array $data, User $actor): Contract;
    public function activate(int $contractId, User $actor): Contract;  // Draft -> Active
    public function complete(int $contractId, User $actor): Contract;  // Active -> Completed
    public function terminate(int $contractId, User $actor): Contract; // Active -> Terminated
    public function addGuarantee(int $contractId, array $data, User $actor): ContractGuarantee;
    ```
    Semantik dikunci: `create` memvalidasi proyek se-scope (company sama dengan aktor/company data; `branch_id` kontrak selalu diturunkan dari proyek, bukan dari form), proyek belum memiliki kontrak lain (`DomainException('PROJECT_ALREADY_HAS_CONTRACT')`), `value > 0`, `retention_percent` 0–100, total `percent` pada `retention_release_schedule` ≤ `retention_percent` (`DomainException('RETENTION_SCHEDULE_EXCEEDS_RETENTION')`), `currency_code` sama dengan proyek (`DomainException('CONTRACT_CURRENCY_MISMATCH')`); nomor dialokasikan lewat numbering (dengan kode proyek) **sebelum** `DB::transaction` pembuatan kontrak+jaminan. `update` ditolak pada status `Completed`/`Terminated` (`DomainException('CONTRACT_CLOSED')`) dan tidak dapat mengubah `number`/`project_id`. Transisi status selain yang tercantum → `DomainException('CONTRACT_STATUS_INVALID_TRANSITION')`. Semua method putus memeriksa `withinScope` strict aktor terhadap kontrak/proyek.
  - Policy Contract: `viewAny`/`view` oleh `contract.contracts.view` (+ `withinReadScope` untuk `view`); `create` oleh `contract.contracts.create`; `update`/`delete` oleh permission terkait + strict; policy guarantee mengikuti kontraknya (view lenient terhadap kontrak, update strict) dan tidak ada permission katalog baru untuk guarantee.
  - `ContractResource`: create page memanggil `ContractService::create` (termasuk repeater jaminan awal yang diteruskan sebagai `guarantees` pada `$data` yang sama — repeater tidak menulis model guarantee langsung); `number` dan `status` tidak dapat diisi dari form; aksi tabel `activate`/`complete`/`terminate`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_contract_allocates_number_before_creation_and_derives_scope_from_project(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR',
    ]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);

    $contract = app(ContractService::class)->create([
        'project_id' => $project->id,
        'value' => '1250000000.00',
        'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
        'retention_percent' => '5.00',
        'retention_release_schedule' => [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => ['BA PHO tertanda']],
            ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => ['Masa pemeliharaan selesai', 'BA FHO tertanda']],
        ],
        'payment_term_days' => 30,
        'payment_term_description' => 'Termin bulanan berdasar opname approved.',
        'guarantees' => [[
            'type' => 'Performance', 'amount' => '62500000.00', 'issuer' => 'Bank Contoh',
            'issued_date' => '2026-01-20', 'expires_on' => '2027-03-01',
        ]],
    ], $actor);

    $this->assertSame('KNS-JKT-PRJ001-CONTRACT-2026-000001', $contract->number);
    $this->assertSame($branch->id, $contract->branch_id);
    $this->assertSame('IDR', $contract->currency_code);
    $this->assertSame('1250000000.00', $contract->currentValue());
    $this->assertSame('Draft', $contract->status);
    $this->assertSame(1, $contract->guarantees()->count());
    $this->assertSame($project->id, $contract->project->id);
    $this->assertSame($contract->id, $project->fresh()->contract->id);
}

public function test_second_primary_contract_for_same_project_is_rejected(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(ContractService::class);
    $service->create(['project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '0.00'], $actor);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('PROJECT_ALREADY_HAS_CONTRACT');
    $service->create(['project_id' => $project->id, 'value' => '200.00', 'retention_percent' => '0.00'], $actor);
}

public function test_retention_schedule_exceeding_retention_percent_is_rejected(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);

    try {
        app(ContractService::class)->create([
            'project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '2.00',
            'retention_release_schedule' => [['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []]],
        ], $actor);
        $this->fail('Jadwal retensi melebihi persen retensi harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('RETENTION_SCHEDULE_EXCEEDS_RETENTION', $e->getMessage());
    }
}

public function test_guarantee_expiry_status_boundaries_without_any_notification(): void
{
    $guarantee = ContractGuarantee::factory()->create(['expires_on' => '2026-12-31']);

    $this->assertSame('Active', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-11-30')));
    $this->assertSame('ExpiringSoon', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-12-01')));
    $this->assertSame('ExpiringSoon', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-12-31')));
    $this->assertSame('Expired', $guarantee->guaranteeStatus(new \DateTimeImmutable('2027-01-01')));
}
```

Tambahan di file yang sama: test Livewire submit `CreateContract` (pola Task 2: warm-up GET `/admin/contracts/create`, `fillForm` proyek/nilai/retensi + satu baris repeater jaminan, `call('create')`, assert database `contracts` dan `contract_guarantees` terisi) dan test transisi `activate` dari status salah melempar `CONTRACT_STATUS_INVALID_TRANSITION`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ContractTest`
Expected: FAIL — model `Contract`/`ContractGuarantee` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi kedua tabel + factory, model (relasi `Project::contract()` ditambah di sini), service dengan urutan alokasi nomor sebelum transaksi dan seluruh validasi Interfaces, kedua policy, resource dengan create-page lewat service, permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ContractTest`
Run: `php artisan test --filter=ProjectTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ContractFactory.php database/factories/ContractGuaranteeFactory.php \
  tests/Feature/Contract/ContractTest.php
git commit -m "feat: kontrak dengan jaminan retensi dan syarat termin sebagai data"
```

### Task 4: Tender minimal sampai pemenang melahirkan Project dan Contract

**Files:**
- Create: `app/Domains/Contract/Models/Tender.php`, `app/Domains/Contract/Models/TenderParticipant.php`, `app/Domains/Contract/Models/TenderBid.php`, `app/Domains/Contract/Models/TenderClarification.php`, `app/Domains/Contract/Services/TenderService.php`, policies keempat model, `app/Domains/Contract/Filament/Resources/TenderResource.php`, `TenderBidResource.php`, `TenderClarificationResource.php` (+ pages)
- Create: migrasi tabel `tenders`, `tender_participants`, `tender_bids`, `tender_clarifications`; migrasi penambah `contracts.tender_id` nullable FK `tenders` (`nullOnDelete`); factory keempat model
- Modify: `app/Domains/Contract/Models/Contract.php` (fillable + relasi `tender()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `contract.tenders.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy keempat model)
- Test: `tests/Feature/Contract/TenderTest.php`

**Interfaces:**
- Consumes: `Project` Task 2 (pembuatan proyek award mengikuti validasi `ProjectService` yang sama), `Contract` Task 3 (record kontrak award dibuat langsung di dalam transaksi award memakai nomor yang sudah dialokasikan TenderService — `ContractService::create` **tidak** dipakai pada jalur award karena alokasi nomornya sendiri akan bersarang di dalam transaksi award dan merusak protokol nomor-hangus P-12; validasi nilai/retensi/currency award mengikuti aturan `ContractService::create` yang sama), `Client` Tahap 1.
- Produces:
  - `Tender` (`tenders`): `company_id`, `branch_id` nullable, `code` (unik per company), `title`, `client_id` FK, `estimated_value` decimal(18,2) nullable, `currency_code` default IDR, `submission_deadline` nullable date, `status` (`Open`|`Awarded`|`Cancelled`), `awarded_bid_id` nullable FK `tender_bids`. Relasi: `client()`, `participants(): HasMany`, `bids(): HasMany` (lewat peserta — didefinisikan sebagai `hasManyThrough` atau query service; bentuk relasi pada model adalah `hasManyThrough(TenderBid::class, TenderParticipant::class)`), `clarifications(): HasMany`, `awardedBid(): BelongsTo<TenderBid>`, `contract(): HasOne<Contract>` (lewat `contracts.tender_id`).
  - `TenderParticipant` (`tender_participants`): `company_id`, `branch_id` nullable (turunan tender), `tender_id` FK cascade, `participant_name` NOT NULL (teks bebas — peserta tender belum tentu master supplier), `contact_name`/`contact_phone`/`contact_email` nullable, `notes` nullable.
  - `TenderBid` (`tender_bids`): `company_id`, `branch_id` nullable (turunan tender), `tender_id` FK (denormalisasi dari peserta, dipakai pemeriksaan lintas-company award), `participant_id` FK cascade, `amount` decimal(18,2) > 0, `currency_code`, `submitted_at` date, `notes` nullable, `is_winner` boolean default false.
  - `TenderClarification` (`tender_clarifications`): `company_id`, `branch_id` nullable, `tender_id` FK cascade, `question` text NOT NULL, `answer` text nullable, `clarified_at` nullable date, `status` (`Open`|`Answered`) — `Answered` bila `answer` terisi lewat service, bukan dihitung dari form bebas.
  - `App\Domains\Contract\Services\TenderService`:
    ```php
    public function create(array $data, User $actor): Tender;                    // $data['participants']? = list peserta awal
    public function addParticipant(int $tenderId, array $data, User $actor): TenderParticipant;
    public function submitBid(int $participantId, array $data, User $actor): TenderBid;
    public function addClarification(int $tenderId, array $data, User $actor): TenderClarification;
    public function answerClarification(int $clarificationId, string $answer, User $actor): TenderClarification;
    public function award(int $tenderId, int $winningBidId, array $projectData, User $actor): Contract;
    public function cancel(int $tenderId, User $actor): Tender;
    ```
    Semantik dikunci: semua method memeriksa tender (dan peserta/bid/klarifikasi lewat tender induknya) `withinScope` strict terhadap aktor; `submitBid`/`addClarification`/`answerClarification` hanya pada tender `Open` (`DomainException('TENDER_NOT_OPEN')`). `award` urutannya: (1) validasi tanpa tulis apa pun — tender ditemukan & `Open` (selain itu `DomainException('TENDER_ALREADY_AWARDED')` bila sudah `Awarded`, `DomainException('TENDER_NOT_OPEN')` bila `Cancelled`), bid ditemukan, `bid.tender_id === tender.id`, `bid.company_id === tender.company_id`, `participant.tender_id === tender.id` (pelanggaran ketiganya → `DomainException('TENDER_CROSS_COMPANY_BID')`); `projectData` wajib memuat `project_manager_id` yang lolos validasi `ProjectService` (se-company/kompatibel cabang), `start_date`/`end_date`, dan `retention_percent` (ketiganya diperiksa di langkah validasi ini — `retention_percent` hilang → `ValidationException` field `retention_percent` — sebelum numbering, sehingga award gagal-validasi tidak membakar nomor); (2) alokasi nomor kontrak lewat `DocumentNumberService::next(company, branch, projectCode, 'contract')` dengan `projectCode = $projectData['code'] ?? $tender->code` — **sesudah** validasi (1) sehingga kegagalan validasi tidak membakar nomor, sebelum transaksi; (3) satu `DB::transaction`: buat `Project` (`code` = projectCode, nama = `$projectData['name'] ?? $tender->title`, client = tender client, PM/currency/tanggal/estimasi dari `projectData` dengan default currency & estimasi = bid), buat `Contract` (nomor dari langkah 2, `project_id` proyek baru, `tender_id` tender, `value = $projectData['contract_value'] ?? bid.amount`, currency = bid currency, retensi & syarat termin wajib dari `projectData['retention_percent']` dsb. — award tanpa `retention_percent` gagal validasi di langkah 1, status `Active`), tandai bid pemenang (`is_winner = true`, bid lain pada tender sama `false`), tender → `Awarded` + `awarded_bid_id`. Award kedua → `TENDER_ALREADY_AWARDED`.
  - Resource: `TenderResource` (form tender + repeater `participants` relasi untuk peserta awal; aksi tabel `award` dengan form bid/PM/tanggal/retensi yang memanggil `TenderService::award`, dan aksi `cancel`); `TenderBidResource` dan `TenderClarificationResource` create/edit sederhana yang create/edit page-nya memanggil service (`submitBid`/`addClarification`/`answerClarification`) — bukan tulis model langsung. Scope baca/putus mengikuti tabel Global Constraints untuk keempat entitas.

- [ ] **Step 1: Tulis failing test**

```php
public function test_award_creates_project_and_active_contract_from_winning_bid(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);
    $service = app(TenderService::class);

    $tender = $service->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TND001',
        'title' => 'Gedung Contoh', 'client_id' => $client->id, 'estimated_value' => '1000000000.00',
        'currency_code' => 'IDR',
    ], $actor);
    $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Menang Jaya'], $actor);
    $loser = $service->submitBid($participant->id, [
        'amount' => '950000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
    ], $actor);
    $winner = $service->submitBid($participant->id, [
        'amount' => '900000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-12',
    ], $actor);
    $clarification = $service->addClarification($tender->id, ['question' => 'Apakah termasuk fondasi?'], $actor);
    $service->answerClarification($clarification->id, 'Termasuk, sesuai spesifikasi tender.', $actor);
    $this->assertSame('Answered', $clarification->fresh()->status);

    $contract = $service->award($tender->id, $winner->id, [
        'project_manager_id' => $pm->id,
        'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
        'retention_percent' => '5.00',
    ], $actor);

    $this->assertSame('Awarded', $tender->fresh()->status);
    $this->assertTrue($winner->fresh()->is_winner);
    $this->assertFalse($loser->fresh()->is_winner);
    $this->assertSame('TND001', $contract->project->code);
    $this->assertSame('900000000.00', $contract->value);
    $this->assertSame('Active', $contract->status);
    $this->assertSame($tender->id, $contract->tender_id);
    $this->assertSame('KNS-JKT-TND001-CONTRACT-2026-000001', $contract->number);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('TENDER_ALREADY_AWARDED');
    $service->award($tender->id, $winner->id, [
        'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
        'retention_percent' => '5.00',
    ], $actor);
}

public function test_award_with_cross_company_bid_is_rejected_and_creates_nothing(): void
{
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $tender = Tender::factory()->create(['company_id' => $company->id, 'status' => 'Open']);
    $foreignParticipant = TenderParticipant::factory()->create([
        'tender_id' => $tender->id, 'company_id' => $otherCompany->id,
    ]);
    $foreignBid = TenderBid::factory()->create([
        'participant_id' => $foreignParticipant->id, 'tender_id' => $tender->id,
        'company_id' => $otherCompany->id, 'amount' => '100.00',
    ]);
    $pm = User::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $projectsBefore = Project::query()->count();
    $numbersBefore = IssuedDocumentNumber::query()->where('document_type', 'CONTRACT')->count();

    try {
        app(TenderService::class)->award($tender->id, $foreignBid->id, [
            'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
            'retention_percent' => '5.00',
        ], $actor);
        $this->fail('Award dengan bid lintas-company harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('TENDER_CROSS_COMPANY_BID', $e->getMessage());
    }

    $this->assertSame($projectsBefore, Project::query()->count());
    // Validasi berjalan sebelum alokasi nomor: tidak ada nomor kontrak terbakar.
    $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->where('document_type', 'CONTRACT')->count());
    $this->assertSame('Open', $tender->fresh()->status);
}
```

Tambahan di file yang sama: test Livewire submit `CreateTender` dengan repeater satu peserta (assert tender + participant terpersist), `CreateTenderBid`, dan `CreateTenderClarification` (masing-masing pola Task 2: warm-up GET halaman create, `fillForm`, `call('create')`, assert baris DB — bid lewat service `submitBid`, clarification lewat `addClarification`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TenderTest`
Expected: FAIL — model tender/bid/klarifikasi belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi kelima tabel/kolom + factory, model dengan denormalisasi company/branch/tender_id pada participant/bid/clarification, service dengan urutan award persis Interfaces (validasi → numbering → satu transaksi), policies, tiga resource (create/edit page bid & clarification lewat service; repeater peserta pada TenderResource mengikuti pola repeater relasi WorkItemResource Tahap 1), permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=TenderTest`
Run: `php artisan test --filter=ContractTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories \
  tests/Feature/Contract/TenderTest.php
git commit -m "feat: tender minimal sampai pemenang melahirkan project dan kontrak"
```

### Task 5: RabRevision berversi dan RabItem dari AHSP atau manual dengan bobot terhitung

**Files:**
- Create: `app/Domains/Engineering/Models/RabRevision.php`, `app/Domains/Engineering/Models/RabItem.php`, `app/Domains/Engineering/Services/RabRevisionService.php`, `app/Domains/Engineering/Policies/RabRevisionPolicy.php`, `app/Domains/Engineering/Policies/RabItemPolicy.php`, `app/Domains/Engineering/Filament/Resources/RabRevisionResource.php`, `app/Domains/Engineering/Filament/Resources/RabItemResource.php` (+ pages)
- Create: migrasi tabel `rab_revisions`, `rab_items`; `database/factories/RabRevisionFactory.php`, `database/factories/RabItemFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `engineering.rab-revisions.*` dan `engineering.rab-items.*`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy RabRevision + RabItem)
- Test: `tests/Feature/Engineering/RabRevisionTest.php`

**Interfaces:**
- Consumes: `Project` Task 2; `WorkItem::ahspUnitPrice(): string` dan `WorkItem::$currency_code` / `$unit_id` / `$specification` Tahap 1 (`app/Domains/Master/Models/WorkItem.php`); `Unit` master Tahap 1.
- Produces:
  - `App\Domains\Engineering\Models\RabRevision` (`rab_revisions`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `contract_id` nullable FK `contracts` (snapshot tautan saat revisi dibuat; bila terisi wajib kontrak milik proyek yang sama), `revision_number` int (urut per proyek, unique `project_id + revision_number`), `title`, `status` (`Draft`|`Submitted`|`Approved`|`Rejected`|`Superseded`), `approved_by` nullable FK, `approved_at` nullable, `rejection_reason` nullable. Relasi: `project()`, `contract()`, `items(): HasMany<RabItem>` (terurut `code`), `approvalRequests` tidak didefinisikan (akses lewat `ApprovalRequest` polimorfik existing bila perlu). Method `totalAmount(): string` — jumlah `RabItem::computedAmount()` seluruh item (bcmath, dinormalisasi 2dp dengan `bcadd($sum,'0',2)`).
  - `App\Domains\Engineering\Models\RabItem` (`rab_items`): `company_id`, `branch_id` nullable, `project_id` FK (denormalisasi dari revisi), `rab_revision_id` FK, `work_item_id` nullable FK `work_items` (referensi template; nilai yang berlaku adalah salinannya di item ini), `code` (unique per revisi: unique `rab_revision_id + code`), `name`, `specification` nullable, `unit_id` FK `units` NOT NULL, `volume` decimal(18,4) ≥ 0, `unit_price` decimal(18,2) ≥ 0, `currency_code` (wajib sama dengan `project.currency_code` revisi induknya), `weight_percent` decimal(8,4) default `0.0000` (disimpan; hanya ditulis `RabRevisionService`), `requires_shop_drawing` / `requires_lab_test` / `requires_qc_inspection` boolean default false. **Tidak ada kolom nominal/amount tersimpan**: method `computedAmount(): string` = `bcmul(volume, unit_price, 2)` (2dp, pola `CurrencyService::convert`), nominal selalu diturunkan dari volume×harga yang beku bersama revisinya. Relasi: `rabRevision()`, `project()`, `unit()`, `workItem()`, `scheduleAllocations(): HasMany` (Task 9).
  - `App\Domains\Engineering\Services\RabRevisionService`:
    ```php
    public function createDraft(int $projectId, string $title, User $actor, ?int $contractId = null): RabRevision;
    public function addItem(int $revisionId, array $data, User $actor): RabItem;
    public function addItemFromWorkItem(int $revisionId, int $workItemId, array $overrides, User $actor): RabItem;
    public function updateItem(int $rabItemId, array $data, User $actor): RabItem;
    public function removeItem(int $rabItemId, User $actor): void;
    public function recalculateWeights(int $revisionId): RabRevision;
    public function copyDraftFrom(int $sourceRevisionId, User $actor, ?string $title = null): RabRevision;
    ```
    Semantik dikunci: semua mutasi item mensyaratkan revisi `Draft` (selain itu `DomainException('RAB_REVISION_NOT_DRAFT')`) dan scope strict aktor terhadap revisi. `revision_number` baru = maks per proyek + 1 (di dalam transaksi dengan proyek terkunci `lockForUpdate`). `addItemFromWorkItem`: `unit_price` default = `$workItem->ahspUnitPrice()` (final-normalized), `unit_id`/`name`/`specification` default dari template, `code`/`volume` wajib dari `$overrides`; template wajib se-company dengan revisi dan kompatibel cabang (`DomainException('RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE')`), currency template wajib sama dengan currency proyek (`DomainException('RAB_ITEM_CURRENCY_MISMATCH')` — tidak ada konversi kurs di tahap RAB). `addItem` manual: `unit_id` wajib ada dan se-scope (`DomainException('RAB_ITEM_UNIT_OUT_OF_SCOPE')`), `volume`/`unit_price` ≥ 0 (`ValidationException` field terkait). Setiap add/update/remove item memanggil `recalculateWeights` dalam transaksi yang sama. `recalculateWeights`: `weight_i = bcmul(bcdiv(amount_i, totalAmount, 6), '100', 4)` — rasio dipotong pada skala 6 lalu produk dipotong pada skala 4 (bcmath, tanpa float); sisa `100.0000 − Σweight` dibulatkan ke item dengan `computedAmount` terbesar (seri: id terkecil) **hanya bila total > 0**; total 0 → semua weight `0.0000`. `copyDraftFrom`: sumber wajib `Approved` (`DomainException('RAB_REVISION_NOT_APPROVED')`), membuat revisi `Draft` bernomor berikutnya dengan salinan seluruh item (code/name/spec/unit/volume/price/flags/work_item_id/currency), lalu recalculate — dipakai Task 12 (VO); alokasi jadwal **tidak** ikut disalin (keputusan eksplisit: jadwal revisi baru disusun ulang).
  - Policies: RabRevision view lenient / create-update strict oleh `engineering.rab-revisions.*`; `update` juga mensyaratkan status `Draft` pada policy (selain guard service). RabItem mengikuti revisi induknya untuk scope, permission `engineering.rab-items.*`.
  - Resources: `RabRevisionResource` (create: proyek + title + kontrak opsional dari proyek terpilih; status/weight total ditampilkan read-only; aksi hapus **tidak** disediakan); `RabItemResource` (create page: bila `work_item_id` terisi dan `unit_price` kosong → `addItemFromWorkItem`, selain itu `addItem`; edit page → `updateItem`; tidak ada `DeleteAction` — penghapusan lewat aksi tabel `remove` yang memanggil `removeItem`).

- [ ] **Step 1: Tulis failing test**

```php
public function test_add_item_from_work_item_template_uses_final_normalized_ahsp_price(): void
{
    $company = Company::factory()->create();
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
    $unit2 = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
    $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
    $workItem = WorkItem::factory()->create([
        'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id,
        'name' => 'Pekerjaan beton', 'currency_code' => 'IDR',
    ]);
    AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Semen', 'coefficient' => '0.5000', 'unit_id' => $unit2->id, 'unit_price' => '100000.00']);
    AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Pasir', 'coefficient' => '2.0000', 'unit_id' => $unit->id, 'unit_price' => '25000.00']);

    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $this->useCompanyContext($actor);
    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'RAB awal', $actor);

    $item = $service->addItemFromWorkItem($revision->id, $workItem->id, [
        'code' => 'A.1', 'volume' => '10.0000',
    ], $actor);

    // 0.5 × 100000 + 2 × 25000 = 100000 (final-normalized Tahap 1)
    $this->assertSame('100000.00', $item->unit_price);
    $this->assertSame('1000000.00', $item->computedAmount());
    $this->assertSame($unit->id, $item->unit_id);
    $this->assertSame($workItem->id, $item->work_item_id);
}

public function test_weights_sum_to_exactly_100_with_residual_on_largest_item(): void
{
    $company = Company::factory()->create();
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'RAB bobot', $actor);

    $a = $service->addItem($revision->id, [
        'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
        'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
    ], $actor);
    $b = $service->addItem($revision->id, [
        'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
        'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        'requires_shop_drawing' => true,
    ], $actor);

    // Total 1.400.000: A=71.428571..%, B=28.571428..%; terpotong 4dp lalu
    // residual 0.0001 ke item terbesar (A) -> jumlah persis 100.0000.
    $this->assertSame('71.4286', bcadd($a->fresh()->weight_percent, '0', 4));
    $this->assertSame('28.5714', bcadd($b->fresh()->weight_percent, '0', 4));
    $this->assertSame('100.0000', bcadd(bcadd($a->fresh()->weight_percent, $b->fresh()->weight_percent, 4), '0', 4));
    $this->assertTrue($b->fresh()->requires_shop_drawing);
    $this->assertFalse($a->fresh()->requires_lab_test);
}

public function test_item_from_other_company_unit_is_rejected_and_frozen_revision_rejects_edits(): void
{
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $foreignUnit = Unit::factory()->create(['company_id' => $other->id]);
    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'RAB scope', $actor);

    try {
        $service->addItem($revision->id, [
            'code' => 'X', 'name' => 'X', 'unit_id' => $foreignUnit->id,
            'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
        ], $actor);
        $this->fail('Unit lintas-company harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('RAB_ITEM_UNIT_OUT_OF_SCOPE', $e->getMessage());
    }

    $approved = RabRevision::factory()->create([
        'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
    ]);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('RAB_REVISION_NOT_DRAFT');
    $service->addItem($approved->id, [
        'code' => 'Y', 'name' => 'Y', 'unit_id' => $foreignUnit->id, 'company_id' => $company->id,
        'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
    ], $actor);
}
```

Tambahan di file yang sama: test Livewire submit `CreateRabRevision` (proyek + title, assert revisi `Draft` bernomor 1 terpersist), `CreateRabItem` dengan `work_item_id` terisi dan `unit_price` kosong (assert `unit_price` di DB = hasil AHSP), dan test `removeItem` membuat weight item tersisa menjadi `100.0000`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=RabRevisionTest`
Expected: FAIL — model RAB belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi kedua tabel + factory, model (method `computedAmount`/`totalAmount` bcmath persis Interfaces), service dengan seluruh guard + recalculateWeights (algoritma residual dikunci di Interfaces karena test angka di atas bergantung padanya), policies, kedua resource (create RabItem bercabang template/manual di page handler), permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=RabRevisionTest`
Run: `php artisan test --filter=WorkItemAhspTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/RabRevisionFactory.php database/factories/RabItemFactory.php \
  tests/Feature/Engineering/RabRevisionTest.php
git commit -m "feat: RAB revision terversi dan item dengan bobot terhitung"
```

### Task 6: Approval RAB — pengajuan, pembekuan revisi approved, dan transisi revisi lama

**Files:**
- Create: `app/Domains/Engineering/Approvals/RabRevisionApprovalHandler.php`
- Modify: `app/Domains/Engineering/Services/RabRevisionService.php` (tambah `submitForApproval`, `markApprovedByApproval`, `markRejectedByApproval`), `app/Domains/Engineering/Filament/Resources/RabRevisionResource.php` (aksi tabel submit approval), `app/Providers/PlatformServiceProvider.php` (registrasi handler + policy sudah di Task 5)
- Test: `tests/Feature/Engineering/RabApprovalTest.php`

**Interfaces:**
- Consumes: `ApprovalService::submit(...)` Task 1 (termasuk guard `APPROVAL_ALREADY_PENDING` dan resolusi scope dari subjek `RabRevision`), `ApprovalSubjectHandlerRegistry` Task 1, `ApprovalConfigService::seedDefault(subjectKey, companyId, steps)` untuk chain test, `RabRevisionService` Task 5.
- Produces:
  - `App\Domains\Engineering\Services\RabRevisionService` (method tambahan):
    ```php
    public function submitForApproval(int $revisionId, User $actor): \App\Domains\Platform\Approvals\Models\ApprovalRequest;
    public function markApprovedByApproval(\App\Domains\Platform\Approvals\Models\ApprovalRequest $request, int $actorId): void;
    public function markRejectedByApproval(\App\Domains\Platform\Approvals\Models\ApprovalRequest $request, int $actorId, string $reason): void;
    ```
    Semantik dikunci: `submitForApproval` — revisi `Draft`/`Rejected`: dalam satu `DB::transaction` — validasi (minimal 1 item → `DomainException('RAB_REVISION_EMPTY')`; setiap item `volume > 0` dan total revisi > 0 → `DomainException('RAB_REVISION_INVALID_ITEMS')`), set status `Submitted` (satu baris audit manual event `submitted` pada revisi, observer generik ditekan), lalu `ApprovalService::submit(RabRevision::class, $id, 'rab_revision', $actor->id)`; bila resolusi chain gagal (`APPROVAL_CHAIN_NOT_CONFIGURED`) seluruh transaksi rollback sehingga revisi tetap `Draft`/`Rejected` dan tidak ada baris audit `submitted` yatim. Revisi `Submitted`: delegasikan langsung ke `ApprovalService::submit` yang sama tanpa mengubah status (normalnya melempar `APPROVAL_ALREADY_PENDING` dari Task 1). Revisi `Approved`/`Superseded` → `DomainException('RAB_REVISION_NOT_SUBMITTABLE')`. `markApprovedByApproval`: revisi → `Approved` (+`approved_by`, `approved_at`, `rejection_reason` dikosongkan), dan dalam transaksi yang sama setiap revisi **lain** berstatus `Approved` pada proyek yang sama → `Superseded` (hanya status yang berubah; item, bobot, `approved_by/at` revisi lama tidak disentuh) — tepat satu revisi `Approved` per proyek pada satu waktu; audit satu baris manual event `approved` pada revisi yang diapprove. `markRejectedByApproval`: revisi → `Rejected` + `rejection_reason`; audit satu baris event `rejected`. Kedua method final dipanggil **hanya** oleh handler (di bawah), tidak oleh resource.
  - `App\Domains\Engineering\Approvals\RabRevisionApprovalHandler implements ApprovalSubjectHandler` — `onApproved`/`onRejected` meneruskan ke dua method final di atas. Handler **tidak** meng-inject service domain lewat constructor: setiap method menyelesaikan service lewat `app(RabRevisionService::class)` (dan pada Task 12 `app(ContractAmendmentService::class)`) saat finalisasi dipanggil, agar registrasi instance handler di provider boot tidak menciptakan siklus konstruksi provider → handler → service domain → `ApprovalService` → registry. Didaftarkan di `PlatformServiceProvider::boot` Task 6: `$registry->register(RabRevision::class, app(RabRevisionApprovalHandler::class))` di dalam `boot()` setelah binding singleton Task 1 (bila pola registrasi provider berubah saat eksekusi, titik registrasinya tetap satu tempat di provider ini — jangan sebar ke resource).
  - Subject key kanonis RAB: `'rab_revision'`; chain produksi dikonfigurasi admin lewat `ApprovalChainConfigResource` existing (tidak ada seeder chain baru); test men-seed `[Project Manager, Direksi]` via `seedDefault`.
  - Aksi resource: `RabRevisionResource` table action `submit_approval` (visible bila status `Draft`/`Rejected` dan `ApprovalRequestPolicy::submit($user, 'rab_revision')` lolos dan policy update revisi lolos) yang memanggil `RabRevisionService::submitForApproval`. Tidak ada aksi approve/reject di resource ini.

- [ ] **Step 1: Tulis failing test**

```php
public function test_two_step_rab_approval_freezes_revision_and_supersedes_previous_approved(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $site = User::factory()->create(['company_id' => $company->id]); $site->assignRole('Pelaksanaan/Site');
    $pm = User::factory()->create(['company_id' => $company->id]); $pm->assignRole('Project Manager');
    $direksi = User::factory()->create(['company_id' => $company->id]); $direksi->assignRole('Direksi');
    $this->useCompanyContext($site);
    app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ['role' => 'Direksi', 'label' => 'Direksi'],
    ]);

    $old = RabRevision::factory()->create([
        'company_id' => $company->id, 'project_id' => $project->id,
        'status' => 'Approved', 'approved_by' => $pm->id, 'approved_at' => now(),
    ]);
    $oldItem = RabItem::factory()->create([
        'company_id' => $company->id, 'project_id' => $project->id, 'rab_revision_id' => $old->id,
        'unit_id' => $unit->id, 'volume' => '5.0000', 'unit_price' => '100000.00', 'weight_percent' => '100.0000',
    ]);

    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'RAB disetujui', $site);
    $service->addItem($revision->id, [
        'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
        'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
    ], $site);

    $request = $service->submitForApproval($revision->id, $site);
    $this->assertSame('Submitted', $revision->fresh()->status);
    $this->assertSame('rab_revision', $request->subject_key);

    // Pengajuan kedua selagi Pending ditolak guard Task 1.
    try {
        $service->submitForApproval($revision->id, $site);
        $this->fail('Submit ganda harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('APPROVAL_ALREADY_PENDING', $e->getMessage());
    }

    app(ApprovalService::class)->approve($request->id, $pm->id);
    $this->assertSame('Submitted', $revision->fresh()->status);
    $step = app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');

    $this->assertSame('Approved', $revision->fresh()->status);
    $this->assertSame($direksi->id, $revision->fresh()->approved_by);
    $this->assertSame('Superseded', $old->fresh()->status);
    // Revisi lama beku: angka dan penanda persetujuannya tidak berubah.
    $this->assertSame('5.0000', bcadd($oldItem->fresh()->volume, '0', 4));
    $this->assertSame('100.0000', bcadd($oldItem->fresh()->weight_percent, '0', 4));
    $this->assertSame($pm->id, $old->fresh()->approved_by);

    // Revisi Approved tidak dapat diedit lagi lewat service.
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('RAB_REVISION_NOT_DRAFT');
    $service->addItem($revision->id, [
        'code' => 'B', 'name' => 'B', 'unit_id' => $unit->id,
        'volume' => '1.0000', 'unit_price' => '1.00', 'currency_code' => 'IDR',
    ], $site);
}

public function test_rab_rejection_stores_reason_and_revision_can_be_resubmitted(): void
{
    // Helper rabFixture() (ditulis di kelas test ini): seed peran, company,
    // project IDR, unit, site/pm/direksi terperan, chain rab_revision
    // [Project Manager, Direksi], konteks = site; mengembalikan ketujuhnya
    // sebagai list [company, project, unit, site, pm, direksi].
    [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'RAB ditolak', $site);
    $service->addItem($revision->id, [
        'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
        'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
    ], $site);

    $request = $service->submitForApproval($revision->id, $site);
    app(ApprovalService::class)->reject($request->id, $pm->id, 'Volume belum sesuai gambar.');

    $this->assertSame('Rejected', $revision->fresh()->status);
    $this->assertSame('Volume belum sesuai gambar.', $revision->fresh()->rejection_reason);

    $request2 = $service->submitForApproval($revision->id, $site);
    $this->assertNotSame($request->id, $request2->id);
    $this->assertSame('Pending', $request2->status);
}

public function test_empty_revision_cannot_be_submitted_for_approval(): void
{
    [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
    $service = app(RabRevisionService::class);
    $revision = $service->createDraft($project->id, 'Kosong', $site);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('RAB_REVISION_EMPTY');
    $service->submitForApproval($revision->id, $site);
}
```

Tambahan catatan Step 1: test `test_rab_submit_derives_request_scope_from_revision_not_actor` (dari catatan Task 1) ditulis di file ini — aktor branch-null mengajukan revisi ber-branch `JKT`, assert `ApprovalRequest.branch_id === JKT` dan chain cabang yang terkonfigurasi dipakai.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=RabApprovalTest`
Expected: FAIL — `submitForApproval`/handler belum ada; approve tidak mengubah status revisi.

- [ ] **Step 3: Implementasi minimal**

Tambah tiga method service persis Interfaces (validasi submit, transisi Submitted dengan satu baris audit manual, final approve/reject termasuk supersede revisi Approved lain dalam satu transaksi), handler tipis, registrasi handler di provider, aksi `submit_approval` pada resource, dan test scope Task 1 yang tertunda.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=RabApprovalTest`
Run: `php artisan test --filter=RabRevisionTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Providers/PlatformServiceProvider.php \
  tests/Feature/Engineering/RabApprovalTest.php
git commit -m "feat: approval RAB membekukan revisi dan mensupersede revisi sebelumnya"
```

### Task 7: Jadwal task, milestone, dan dependensi antar-task

**Files:**
- Create: `app/Domains/Engineering/Models/ScheduleTask.php`, `app/Domains/Engineering/Models/ScheduleMilestone.php`, `app/Domains/Engineering/Models/ScheduleTaskDependency.php`, `app/Domains/Engineering/Services/ScheduleService.php`, policies ketiga model, `app/Domains/Engineering/Filament/Resources/ScheduleTaskResource.php`, `ScheduleMilestoneResource.php`, `ScheduleTaskDependencyResource.php` (+ pages)
- Create: migrasi tabel `schedule_tasks`, `schedule_milestones`, `schedule_task_dependencies`; factory ketiga model
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `engineering.schedule-tasks.*`, `engineering.schedule-milestones.*`, `engineering.schedule-dependencies.*`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy ketiga model)
- Test: `tests/Feature/Engineering/ScheduleTest.php`

**Interfaces:**
- Consumes: `Project`, `RabRevision` (opsional pada task) Task 2/5.
- Produces:
  - `App\Domains\Engineering\Models\ScheduleTask` (`schedule_tasks`): `company_id`, `branch_id` nullable, `project_id` FK NOT NULL, `rab_revision_id` nullable FK `rab_revisions`, `code` (unique per proyek: unique `project_id + code`), `name`, `description` nullable, `planned_start_date` date NOT NULL, `planned_end_date` date NOT NULL (≥ start), `duration_days` int (diturunkan service: selisih hari inklusif `end − start + 1` hari kalender — granularitas jadwal Tahap 2 adalah **tanggal** `Y-m-d`, bukan datetime; tidak ada kalender kerja/libur), `status` (`Planned`|`Cancelled`) default `Planned`. Pasangan tanggal rencana inilah **data bar chart** Tahap 2 (spec §6c) — tidak ada widget grafik pada tahap ini; tampilan kurva/bar adalah turunan baca tahap laporan. Relasi: `project()`, `rabRevision()`, `milestones(): HasMany`, `predecessorDependencies(): HasMany` (sebagai successor), `successorDependencies(): HasMany` (sebagai predecessor), `rabAllocations(): HasMany` (Task 9).
  - `App\Domains\Engineering\Models\ScheduleMilestone` (`schedule_milestones`): `company_id`, `branch_id` nullable, `project_id` FK, `schedule_task_id` nullable FK, `code` (unique per proyek), `name`, `planned_date` date, `description` nullable. Milestone adalah penanda tanggal pada jadwal, **bukan** node CPM pada Tahap 2 (tidak memiliki durasi dan tidak masuk perhitungan Task 8).
  - `App\Domains\Engineering\Models\ScheduleTaskDependency` (`schedule_task_dependencies`): `company_id`, `branch_id` nullable, `project_id` FK (denormalisasi), `predecessor_task_id` FK, `successor_task_id` FK, `type` (`FS`|`SS`|`FF`|`SF` — konstanta class `TYPE_FS` dst.; keempat tipe didukung sejak Tahap 2, lihat Task 8), `lag_days` int default 0 (boleh negatif, rentang tervalidasi −999…999). Unique(`predecessor_task_id`, `successor_task_id`, `type`) — pasangan task yang sama boleh memiliki lebih dari satu tipe.
  - `App\Domains\Engineering\Services\ScheduleService`:
    ```php
    public function createTask(int $projectId, array $data, User $actor): ScheduleTask;
    public function updateTask(int $taskId, array $data, User $actor): ScheduleTask;
    public function createMilestone(int $projectId, array $data, User $actor): ScheduleMilestone;
    public function addDependency(int $successorTaskId, int $predecessorTaskId, string $type, int $lagDays, User $actor): ScheduleTaskDependency;
    public function removeDependency(int $dependencyId, User $actor): void;
    ```
    Semantik dikunci: `createTask`/`updateTask` menghitung ulang `duration_days` dari tanggal setiap kali tanggal berubah dan menolak `end < start` (`ValidationException` pada `planned_end_date`); `rab_revision_id` bila terisi wajib revisi milik proyek yang sama (`DomainException('SCHEDULE_TASK_REVISION_CROSS_PROJECT')`). `addDependency`: successor ≠ predecessor (`DomainException('SCHEDULE_DEPENDENCY_SELF')`); kedua task wajib satu proyek (`DomainException('SCHEDULE_DEPENDENCY_CROSS_PROJECT')`); bila keduanya memiliki `rab_revision_id` terisi, wajib sama (`DomainException('SCHEDULE_DEPENDENCY_CROSS_REVISION')`); `type` di luar keempat konstanta → `ValidationException`. Siklus **tidak** diperiksa di sini — penolakan siklus adalah tanggung jawab `CpmService` Task 8 (dependensi tidak valid secara jaringan baru terbukti saat hitung). Semua method strict-scope terhadap proyek aktor.
  - Resources: CRUD sederhana ketiga entitas; create/edit task memanggil `ScheduleService`; create dependency memanggil `addDependency` (select predecessor/successor dibatasi query closure ke task se-company aktor; validasi lintas-proyek tetap di service); milestone tanpa aksi CPM apa pun.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_task_derives_inclusive_calendar_duration_and_validates_dates(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(ScheduleService::class);

    $task = $service->createTask($project->id, [
        'code' => 'A', 'name' => 'Pekerjaan A',
        'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
    ], $actor);
    $this->assertSame(10, $task->duration_days);

    $this->expectException(\Illuminate\Validation\ValidationException::class);
    $service->createTask($project->id, [
        'code' => 'B', 'name' => 'Pekerjaan B',
        'planned_start_date' => '2026-01-10', 'planned_end_date' => '2026-01-01',
    ], $actor);
}

public function test_dependency_across_projects_or_to_self_is_rejected(): void
{
    $company = Company::factory()->create();
    $projectA = Project::factory()->create(['company_id' => $company->id]);
    $projectB = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(ScheduleService::class);
    $taskA = $service->createTask($projectA->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
    $taskB = $service->createTask($projectB->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);

    try {
        $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);
        $this->fail('Dependensi lintas proyek harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('SCHEDULE_DEPENDENCY_CROSS_PROJECT', $e->getMessage());
    }

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SCHEDULE_DEPENDENCY_SELF');
    $service->addDependency($taskA->id, $taskA->id, 'FS', 0, $actor);
}

public function test_milestone_is_a_plain_date_marker_on_project_or_task(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(ScheduleService::class);
    $task = $service->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);

    $milestone = $service->createMilestone($project->id, [
        'code' => 'PHO', 'name' => 'Serah terima sementara', 'planned_date' => '2026-01-10',
        'schedule_task_id' => $task->id,
    ], $actor);

    $this->assertSame('2026-01-10', $milestone->planned_date->format('Y-m-d'));
    $this->assertSame($task->id, $milestone->schedule_task_id);
}
```

Tambahan di file yang sama: test Livewire submit `CreateScheduleTask`, `CreateScheduleMilestone`, dan `CreateScheduleTaskDependency` (pola Task 2; dependency FS antar dua task seproyek).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ScheduleTest`
Expected: FAIL — model jadwal belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi ketiga tabel + factory, model, service persis Interfaces, policies, ketiga resource (page handler create/edit lewat service), permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ScheduleTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ScheduleTaskFactory.php \
  database/factories/ScheduleMilestoneFactory.php database/factories/ScheduleTaskDependencyFactory.php \
  tests/Feature/Engineering/ScheduleTest.php
git commit -m "feat: jadwal task milestone dan dependensi antar task"
```

### Task 8: CPM — forward/backward pass, float, lintasan kritis, dan deteksi siklus

**Files:**
- Create: `app/Domains/Engineering/Data/CpmResult.php`, `app/Domains/Engineering/Data/CpmTaskResult.php`, `app/Domains/Engineering/Services/CpmService.php`
- Test: `tests/Feature/Engineering/CpmServiceTest.php`

**Interfaces:**
- Consumes: `ScheduleTask`/`ScheduleTaskDependency` Task 7 (tanggal rencana `Y-m-d`, durasi inklusif, tipe `FS`/`SS`/`FF`/`SF` + `lag_days`).
- Produces:
  - `App\Domains\Engineering\Data\CpmTaskResult` — DTO read-only dengan properti publik: `int $taskId`, `string $code`, `string $earlyStart` (`Y-m-d`), `string $earlyFinish`, `string $lateStart`, `string $lateFinish`, `int $totalFloatDays`, `bool $isCritical`.
  - `App\Domains\Engineering\Data\CpmResult` — DTO read-only: `/** @var list<CpmTaskResult> */ public array $tasks` (terurut ES lalu `code` lalu id), `/** @var list<int> */ public array $criticalPathTaskIds` (task `totalFloatDays === 0`, terurut sama — pada jaringan dengan dua jalur kritis sejajar yang sama panjang, daftar ini berisi keduanya; itu perilaku yang dikunci, bukan satu rantai arbitrer), `?string $projectFinishDate` (`Y-m-d`, maks EF), `int $totalDurationDays` = `(maks earlyFinish − min earlyStart) + 1` hari kalender.
  - `App\Domains\Engineering\Services\CpmService`:
    ```php
    public function calculate(int $projectId, ?int $rabRevisionId = null): CpmResult;
    ```
    **Tidak ada tabel hasil** — CPM dihitung ulang on-demand dari tanggal rencana dan dependensi yang tersimpan (keputusan eksplisit: hasil CPM adalah turunan murni, bukan snapshot; yang disnapshot per revisi adalah kurva-S pada Task 10). Bila `$rabRevisionId` terisi, yang dihitung hanya task dengan `rab_revision_id` itu beserta dependensi di antara mereka. Tanpa task → `DomainException('SCHEDULE_NO_TASKS')`.
  - Algoritma yang dikunci (granularitas tanggal; semua perhitungan dalam offset hari integer dari tanggal acuan, dikonversi kembali ke `Y-m-d` di hasil — badan kode CPM adalah satu-satunya badan algoritma yang boleh ditulis penuh pada Step 3 karena tidak ditentukan test):
    - Durasi `D = planned_end − planned_start + 1` hari kalender (dihitung ulang dari tanggal; `duration_days` tersimpan harus sama, bila berbeda tanggal yang dipakai).
    - `EF = ES + D − 1` untuk setiap task.
    - Forward: `ES(task) = max(planned_start(task), max over dependencies pred→task { batas bawahan menurut tipe })` dengan, dalam offset hari:
      - `FS` lag `L`: `ES_succ ≥ EF_pred + 1 + L`
      - `SS` lag `L`: `ES_succ ≥ ES_pred + L`
      - `FF` lag `L`: `ES_succ ≥ EF_pred + L − D_succ + 1`
      - `SF` lag `L`: `ES_succ ≥ ES_pred + L − D_succ + 1`
      (tanggal rencana awal task berfungsi sebagai tanggal rilis — jaringan tidak dapat menarik task lebih awal dari `planned_start_date`-nya).
    - Urutan proses adalah urutan topologis (Kahn); bila tidak semua task terproses → `DomainException('SCHEDULE_CYCLE_DETECTED')` (termasuk siklus yang dibuat lewat factory, bukan hanya lewat service).
    - Backward: untuk task terminal (tanpa successor dalam himpunan yang dihitung) `LF = max EF seluruh task`; `LS = LF − D + 1`. Merambat mundur per dependensi `pred→succ` (lag `L`):
      - `FS`: `LF_pred ≤ LS_succ − 1 − L`
      - `SS`: `LF_pred ≤ LS_succ − L + D_pred − 1`
      - `FF`: `LF_pred ≤ LF_succ − L`
      - `SF`: `LF_pred ≤ LF_succ − L + D_pred − 1`
    - `totalFloat = LS − ES` (boleh negatif bila tanggal rilis rencana bertabrakan dengan batas jaringan — hasil dilaporkan apa adanya, task kritis tetap didefinisikan `totalFloat === 0`).
    - Tidak ada kalender kerja: Sabtu/Minggu/libur diperlakukan sebagai hari biasa (keputusan builder eksplisit; kalender kerja bukan scope Tahap 2).

- [ ] **Step 1: Tulis failing test**

```php
public function test_forward_backward_pass_float_and_critical_path(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $schedule = app(ScheduleService::class);

    $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);
    $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-11', 'planned_end_date' => '2026-01-20'], $actor);
    $c = $schedule->createTask($project->id, ['code' => 'C', 'name' => 'C', 'planned_start_date' => '2026-01-05', 'planned_end_date' => '2026-01-09'], $actor);
    $d = $schedule->createTask($project->id, ['code' => 'D', 'name' => 'D', 'planned_start_date' => '2026-01-21', 'planned_end_date' => '2026-01-25'], $actor);
    $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);
    $schedule->addDependency($c->id, $a->id, 'SS', 2, $actor);
    $schedule->addDependency($d->id, $b->id, 'FS', 0, $actor);
    $schedule->addDependency($d->id, $c->id, 'FF', 12, $actor);

    $result = app(CpmService::class)->calculate($project->id);
    $byCode = [];
    foreach ($result->tasks as $taskResult) {
        $byCode[$taskResult->code] = $taskResult;
    }

    // Forward: A 1-10 Jan; B mengikuti FS dari A; C tertahan tanggal rilis
    // 5 Jan (SS+2 dari A hanya menuntut 3 Jan); D dari FS B (=21 Jan) dan
    // FF dari C (EF_C 9 Jan + 12 = 21 Jan) -> 21-25 Jan.
    $this->assertSame('2026-01-01', $byCode['A']->earlyStart);
    $this->assertSame('2026-01-10', $byCode['A']->earlyFinish);
    $this->assertSame('2026-01-11', $byCode['B']->earlyStart);
    $this->assertSame('2026-01-20', $byCode['B']->earlyFinish);
    $this->assertSame('2026-01-05', $byCode['C']->earlyStart);
    $this->assertSame('2026-01-09', $byCode['C']->earlyFinish);
    $this->assertSame('2026-01-21', $byCode['D']->earlyStart);
    $this->assertSame('2026-01-25', $byCode['D']->earlyFinish);
    $this->assertSame('2026-01-25', $result->projectFinishDate);
    $this->assertSame(25, $result->totalDurationDays);

    // Backward: C mengambang 4 hari; A, B, D kritis.
    $this->assertSame(4, $byCode['C']->totalFloatDays);
    $this->assertFalse($byCode['C']->isCritical);
    $this->assertSame(0, $byCode['A']->totalFloatDays);
    $this->assertSame(0, $byCode['B']->totalFloatDays);
    $this->assertSame(0, $byCode['D']->totalFloatDays);
    $this->assertSame('2026-01-13', $byCode['C']->lateFinish);
    $this->assertSame([$a->id, $b->id, $d->id], $result->criticalPathTaskIds);
}

public function test_sf_dependency_drives_early_finish(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $schedule = app(ScheduleService::class);

    $x = $schedule->createTask($project->id, ['code' => 'X', 'name' => 'X', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
    $y = $schedule->createTask($project->id, ['code' => 'Y', 'name' => 'Y', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-03'], $actor);
    $schedule->addDependency($y->id, $x->id, 'SF', 8, $actor);

    $result = app(CpmService::class)->calculate($project->id);
    $byCode = [];
    foreach ($result->tasks as $taskResult) {
        $byCode[$taskResult->code] = $taskResult;
    }

    // SF lag 8: EF_Y >= ES_X + 8 = 9 Jan -> ES_Y = 7 Jan (D_Y=3), EF_Y = 9 Jan.
    $this->assertSame('2026-01-07', $byCode['Y']->earlyStart);
    $this->assertSame('2026-01-09', $byCode['Y']->earlyFinish);
    $this->assertSame([$x->id, $y->id], $result->criticalPathTaskIds);
}

public function test_cycle_in_task_network_throws(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $a = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05']);
    $b = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10']);
    ScheduleTaskDependency::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'predecessor_task_id' => $a->id, 'successor_task_id' => $b->id, 'type' => 'FS', 'lag_days' => 0]);
    ScheduleTaskDependency::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'predecessor_task_id' => $b->id, 'successor_task_id' => $a->id, 'type' => 'FS', 'lag_days' => 0]);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SCHEDULE_CYCLE_DETECTED');
    app(CpmService::class)->calculate($project->id);
}

public function test_single_task_without_dependencies_is_critical_at_planned_dates(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id]);
    $task = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-02-01', 'planned_end_date' => '2026-02-03']);

    $result = app(CpmService::class)->calculate($project->id);

    $this->assertSame('2026-02-01', $result->tasks[0]->earlyStart);
    $this->assertSame('2026-02-03', $result->tasks[0]->lateFinish);
    $this->assertSame(0, $result->tasks[0]->totalFloatDays);
    $this->assertSame([$task->id], $result->criticalPathTaskIds);
    $this->assertSame(3, $result->totalDurationDays);
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=CpmServiceTest`
Expected: FAIL — `CpmService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua DTO dan `CpmService` dengan algoritma persis Interfaces (badan kode CPM ditulis penuh di sini: konversi tanggal→offset hari, Kahn, forward dengan keempat batas tipe, backward, float, susunan hasil). Tidak ada migrasi, factory baru, resource, atau permission pada task ini.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=CpmServiceTest`
Run: `php artisan test --filter=ScheduleTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering/Data app/Domains/Engineering/Services/CpmService.php \
  tests/Feature/Engineering/CpmServiceTest.php
git commit -m "feat: CPM forward backward float lintasan kritis dan deteksi siklus"
```

### Task 9: Alokasi bobot ScheduleTask ke RabItem

**Files:**
- Create: `app/Domains/Engineering/Models/ScheduleTaskRabAllocation.php`, `app/Domains/Engineering/Policies/ScheduleTaskRabAllocationPolicy.php`, `app/Domains/Engineering/Filament/Resources/ScheduleTaskRabAllocationResource.php` (+ pages); method alokasi pada `app/Domains/Engineering/Services/ScheduleCurveService.php` (file baru diciptakan task ini, dilengkapi Task 10)
- Create: migrasi tabel `schedule_task_rab_allocations`; `database/factories/ScheduleTaskRabAllocationFactory.php`
- Modify: `app/Domains/Engineering/Models/ScheduleTask.php` (relasi `rabAllocations()` sudah dideklarasikan Task 7 — verifikasi nama), `app/Domains/Engineering/Models/RabItem.php` (relasi `scheduleAllocations()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `engineering.schedule-allocations.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy alokasi)
- Test: `tests/Feature/Engineering/ScheduleAllocationTest.php`

**Interfaces:**
- Consumes: `ScheduleTask` Task 7, `RabItem::weight_percent` Task 5 (bobot tersimpan hasil recalculate), `RabRevision` Task 5.
- Produces:
  - `App\Domains\Engineering\Models\ScheduleTaskRabAllocation` (`schedule_task_rab_allocations`): `company_id`, `branch_id` nullable (turunan task), `project_id` FK, `schedule_task_id` FK cascade, `rab_item_id` FK cascade, `allocated_weight_percent` decimal(8,4) > 0 — bobot **item** (persen dari total revisi) yang dialokasikan ke task ini. Unique(`schedule_task_id`, `rab_item_id`).
  - `App\Domains\Engineering\Services\ScheduleCurveService` (bagian alokasi pada task ini):
    ```php
    public function addAllocation(int $taskId, int $rabItemId, string $allocatedWeightPercent, User $actor): ScheduleTaskRabAllocation;
    public function updateAllocation(int $allocationId, string $allocatedWeightPercent, User $actor): ScheduleTaskRabAllocation;
    public function removeAllocation(int $allocationId, User $actor): void;
    public function allocatedWeightForItem(int $rabItemId): string;   // jumlah semua alokasi item itu (2dp? 4dp terpotong bcmath), '0.0000' bila kosong
    ```
    Semantik dikunci: task dan item wajib berada pada `RabRevision` yang sama — `task.rab_revision_id === item.rab_revision_id` dan keduanya tidak null (`DomainException('SCHEDULE_ALLOCATION_CROSS_REVISION')`); proyek task dan proyek item wajib sama (tersirat oleh revisi yang sama, tetap diperiksa); aktor strict-scope terhadap proyek; `allocated_weight_percent` > 0 (`ValidationException`) dan jumlah seluruh alokasi item **setelah** penambahan/ubahan ini tidak boleh melebihi `item.weight_percent` (`DomainException('SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT')`, dibandingkan bcmath skala 4). Alokasi boleh dibuat pada revisi `Draft` maupun `Approved` (penjadwalan mendahului persetujuan adalah alur yang sah, spec §9.2 langkah 2 sebelum langkah 4) — tetapi pembuatan kurva (Task 10) mensyaratkan revisi `Approved`.
  - `ScheduleTaskRabAllocationResource`: create/edit lewat service; select task dan item dibatasi query closure ke scope perusahaan aktor (validasi kesamaan revisi, plafon bobot, dan scope proyek tetap wewenang service, bukan form).

- [ ] **Step 1: Tulis failing test**

```php
public function test_allocation_exceeding_item_weight_is_rejected(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $rab = app(RabRevisionService::class);
    $revision = $rab->createDraft($project->id, 'RAB alokasi', $actor);
    $itemA = $rab->addItem($revision->id, [
        'code' => 'A', 'name' => 'A', 'unit_id' => $unit->id,
        'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
    ], $actor);
    $itemB = $rab->addItem($revision->id, [
        'code' => 'B', 'name' => 'B', 'unit_id' => $unit->id,
        'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
    ], $actor);
    $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));
    $this->assertSame('40.0000', bcadd($itemB->fresh()->weight_percent, '0', 4));

    $schedule = app(ScheduleService::class);
    $task1 = $schedule->createTask($project->id, [
        'code' => 'T1', 'name' => 'T1', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
        'rab_revision_id' => $revision->id,
    ], $actor);
    $task2 = $schedule->createTask($project->id, [
        'code' => 'T2', 'name' => 'T2', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-15',
        'rab_revision_id' => $revision->id,
    ], $actor);

    $curve = app(ScheduleCurveService::class);
    $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
    $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
    $this->assertSame('60.0000', $curve->allocatedWeightForItem($itemA->id));

    // Item B berbobot persis 40.0000: alokasi tambahan 0.0001 apa pun harus ditolak.
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT');
    $curve->addAllocation($task1->id, $itemB->id, '0.0001', $actor);
}

public function test_allocation_across_revisions_is_rejected(): void
{
    $company = Company::factory()->create();
    $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $rab = app(RabRevisionService::class);
    $revision1 = $rab->createDraft($project->id, 'Rev 1', $actor);
    $item = $rab->addItem($revision1->id, [
        'code' => 'A', 'name' => 'A', 'unit_id' => $unit->id,
        'volume' => '1.0000', 'unit_price' => '100.00', 'currency_code' => 'IDR',
    ], $actor);
    $revision2 = $rab->createDraft($project->id, 'Rev 2', $actor);
    $task = app(ScheduleService::class)->createTask($project->id, [
        'code' => 'T', 'name' => 'T', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
        'rab_revision_id' => $revision2->id,
    ], $actor);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SCHEDULE_ALLOCATION_CROSS_REVISION');
    app(ScheduleCurveService::class)->addAllocation($task->id, $item->id, '10.0000', $actor);
}
```

Tambahan di file yang sama: test Livewire submit `CreateScheduleTaskRabAllocation` (pola Task 2).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ScheduleAllocationTest`
Expected: FAIL — model alokasi dan `ScheduleCurveService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model, bagian alokasi `ScheduleCurveService` persis Interfaces (validasi revisi sama, plafon bobot bcmath skala 4, strict scope), policy, resource lewat service, permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ScheduleAllocationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ScheduleTaskRabAllocationFactory.php \
  tests/Feature/Engineering/ScheduleAllocationTest.php
git commit -m "feat: alokasi bobot schedule task ke rab item"
```

### Task 10: Kurva-S rencana sebagai snapshot per RabRevision

**Files:**
- Create: `app/Domains/Engineering/Models/ScheduleCurvePoint.php`, `app/Domains/Engineering/Policies/ScheduleCurvePointPolicy.php`, `app/Domains/Engineering/Filament/Resources/ScheduleCurvePointResource.php` (list/view)
- Modify: `app/Domains/Engineering/Services/ScheduleCurveService.php` (tambah `generateForRevision`, `curveForRevision`), `app/Domains/Engineering/Filament/Resources/RabRevisionResource.php` (aksi tabel `generate_curve`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `engineering.schedule-curves.view`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy curve point)
- Test: `tests/Feature/Engineering/ScheduleCurveTest.php`

**Interfaces:**
- Consumes: alokasi Task 9 (`ScheduleCurveService::addAllocation` dkk.), `RabRevision`/`RabItem` Task 5–6, tanggal rencana task Task 7.
- Produces:
  - `App\Domains\Engineering\Models\ScheduleCurvePoint` (`schedule_curve_points`): `company_id`, `branch_id` nullable, `project_id` FK, `rab_revision_id` FK, `curve_date` date, `daily_weight_percent` decimal(12,6), `cumulative_weight_percent` decimal(12,6). Unique(`rab_revision_id`, `curve_date`). Model menolak perubahan dari luar service kurva: listener `updating`/`deleting` melempar `LogicException('Kurva-S rencana adalah snapshot dan tidak dapat diubah atau dihapus secara langsung.')` (pola `AuditLog` Tahap 1) — satu-satunya penghapus sah adalah regenerasi oleh `generateForRevision` yang menghapus baris revisi itu sendiri di dalam transaksinya lewat query set (bukan per-record model event; implementor memastikan jalur regenerasi tidak memicu penolakan ini, mis. delete via query builder pada tabel).
  - `ScheduleCurveService` (method tambahan):
    ```php
    public function generateForRevision(int $rabRevisionId, User $actor): \Illuminate\Support\Collection; // Collection<int, ScheduleCurvePoint>
    public function curveForRevision(int $rabRevisionId): \Illuminate\Support\Collection;
    ```
    Semantik dikunci: revisi wajib `Approved` (`DomainException('RAB_REVISION_NOT_APPROVED')`); kelengkapan alokasi wajib penuh — setiap item revisi harus teralokasi tepat seberat `weight_percent`-nya (selisih bcmath skala 4 = 0), selain itu `DomainException('SCHEDULE_ALLOCATION_INCOMPLETE')` dan tidak ada baris dibuat. Distribusi: bobot teralokasi sebuah task disebar **linear per hari kalender** atas tanggal rencana task (`planned_start_date`…`planned_end_date`, inklusif): kontribusi harian task = `bcdiv(allocated_weight_percent, duration_days, 6)`. Baris dibuat untuk **setiap tanggal** dari tanggal rencana terawal sampai terakhır di antara task teralokasi revisi itu (tanggal tanpa kontribusi: `daily = 0.000000`, kumulatif tetap). `cumulative` adalah jumlah berjalan `daily` untuk revisi itu; residual pemotongan 6dp ditambahkan pada baris tanggal terakhir sehingga kumulatif terakhir persis `100.000000` bila alokasi lengkap (jumlah bobot revisi = 100). Tanggal dan durasi yang dipakai adalah **tanggal rencana task**, bukan tanggal awal CPM (keputusan builder eksplisit: kurva-S *rencana* adalah baseline bar chart; CPM adalah analisis jaringan terpisah). Regenerasi untuk revisi yang sama menghapus baris kurva revisi itu saja lalu menulis ulang dalam satu transaksi; baris revisi lain tidak disentuh (inilah jaminan snapshot lama tidak tertulis ulang oleh VO — Task 12).
  - Resource: `ScheduleCurvePointResource` view-only (list + view, tanpa create/edit/delete action) digerbang `engineering.schedule-curves.view` (+ `withinReadScope` terhadap baris untuk `view`); aksi `generate_curve` pada tabel `RabRevisionResource` (visible bila revisi `Approved` dan actor strict-scope) memanggil `generateForRevision` dengan aktor terautentikasi.

- [ ] **Step 1: Tulis failing test**

```php
public function test_curve_generation_produces_daily_linear_cumulative_reaching_100(): void
{
    [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
    $curve = app(ScheduleCurveService::class);
    $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor); // 1-10 Jan, 10 hari -> 6/hari
    $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor); // 6-15 Jan, 10 hari -> 4/hari

    $points = $curve->generateForRevision($revision->id, $actor)->keyBy(fn ($p) => $p->curve_date->format('Y-m-d'));

    $this->assertCount(15, $points); // 2026-01-01 .. 2026-01-15 inklusif
    $this->assertSame('6.000000', bcadd($points['2026-01-01']->daily_weight_percent, '0', 6));
    $this->assertSame('6.000000', bcadd($points['2026-01-01']->cumulative_weight_percent, '0', 6));
    $this->assertSame('10.000000', bcadd($points['2026-01-06']->daily_weight_percent, '0', 6));
    $this->assertSame('30.000000', bcadd($points['2026-01-05']->cumulative_weight_percent, '0', 6));
    $this->assertSame('80.000000', bcadd($points['2026-01-10']->cumulative_weight_percent, '0', 6));
    $this->assertSame('4.000000', bcadd($points['2026-01-11']->daily_weight_percent, '0', 6));
    $this->assertSame('100.000000', bcadd($points['2026-01-15']->cumulative_weight_percent, '0', 6));
}

public function test_curve_generation_with_incomplete_allocation_is_rejected(): void
{
    [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
    $curve = app(ScheduleCurveService::class);
    $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
    $curve->addAllocation($task2->id, $itemB->id, '30.0000', $actor); // kurang 10.0000 dari bobot item B

    try {
        $curve->generateForRevision($revision->id, $actor);
        $this->fail('Kurva-S dari alokasi belum lengkap harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('SCHEDULE_ALLOCATION_INCOMPLETE', $e->getMessage());
    }
    $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
}

public function test_curve_snapshot_rows_are_immutable_outside_regeneration(): void
{
    [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
    $curve = app(ScheduleCurveService::class);
    $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
    $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
    $curve->generateForRevision($revision->id, $actor);
    $point = ScheduleCurvePoint::query()->orderBy('curve_date')->first();

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Kurva-S rencana adalah snapshot');
    $point->update(['daily_weight_percent' => '99.000000']);
}
```

Tambahan di file yang sama: test Livewire `ListScheduleCurvePoints` menampilkan tanggal dan kumulatif hasil generate (resource kurva read-only menurut desain — tidak ada form submit padanya; penahan submit-nya adalah aksi `generate_curve` yang menembus `generateForRevision` pada test pertama).

Helper `approvedRabWithTwoTasks()` di dalam `ScheduleCurveTest`: company+project (IDR), unit, aktor, revisi berisi item A (6×100000) dan B (4×100000) yang dibuat lewat `RabRevisionService` lalu **di-approve penuh** lewat chain dua langkah seperti Task 6 (PM+Direksi atau satu langkah Direksi — helper menulis urutan approve-nya eksplisit, tidak memalsukan status), task1 `2026-01-01`–`2026-01-10` dan task2 `2026-01-06`–`2026-01-15` keduanya ber-`rab_revision_id` revisi itu. Tanggal di atas memakai tahun 2026 di semua task jadwal plan ini agar konsisten.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ScheduleCurveTest`
Expected: FAIL — `ScheduleCurvePoint`/`generateForRevision` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + model immutable (tanpa factory — sengaja), lengkapi `ScheduleCurveService` dengan `generateForRevision`/`curveForRevision` persis algoritma Interfaces (cek Approved, cek kelengkapan per item, distribusi linear, residual tanggal terakhir, regenerasi terisolasi per revisi dalam satu transaksi), policy read-only, resource list/view, aksi `generate_curve` pada RabRevisionResource, permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ScheduleCurveTest`
Run: `php artisan test --filter=ScheduleAllocationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations tests/Feature/Engineering/ScheduleCurveTest.php
git commit -m "feat: kurva S rencana sebagai snapshot per revisi rab"
```

### Task 11: Shop drawing lewat DocumentAttachment dan gate pekerjaan level Tahap 2

**Files:**
- Create: `app/Domains/Engineering/Services/ShopDrawingService.php`, `app/Domains/Engineering/Filament/Resources/ShopDrawingResource.php` (+ pages Create/Edit/List)
- Modify: `app/Domains/Engineering/Models/RabItem.php` (relasi `documentAttachments(): MorphMany`), `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Engineering/ShopDrawingTest.php`

**Interfaces:**
- Consumes: `DocumentAttachmentService::storeFile(UploadedFile $file, int $companyId): string`, `attach(attachableType, attachableId, 'shop_drawing', filePath, uploadedBy, issuer, projectCode, branchId, projectId)` dan `submit(int $attachmentId, int $actorId)` existing; `ApprovalService::submit(DocumentAttachment::class, $id, 'shop_drawing', $actorId)` (guard `APPROVAL_ALREADY_PENDING` Task 1 berlaku per attachment); `DocumentAttachment::TYPES` memuat `'shop_drawing'` dan `STATUS_*` existing; `Gate` approval final tetap hanya lewat `ApprovalService` (P-17 Tahap 1: tidak ada aksi approve langsung pada resource lampiran).
- Produces:
  - `App\Domains\Engineering\Services\ShopDrawingService`:
    ```php
    public function submitForApproval(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment;
    public function gateAllowsWork(int $rabItemId): bool;
    public function assertWorkAllowed(int $rabItemId): void;
    ```
    Semantik dikunci:
    - `submitForApproval`: item wajib berflag `requires_shop_drawing` (selain itu `DomainException('SHOP_DRAWING_NOT_REQUIRED')`); revisi induk item wajib `Approved` (selain itu `DomainException('RAB_REVISION_NOT_APPROVED')`); aktor wajib se-company dengan item (`actor.company_id === item.company_id`, else `AuthorizationException`); dan tidak boleh ada shop drawing lain untuk item yang sama dengan approval `Pending` berjalan — diperiksa **sebelum** file disimpan dengan query persis: ada `ApprovalRequest` berstatus `Pending` yang `subject_type = DocumentAttachment::class` dan `subject_id` ∈ id seluruh attachment bertipe `shop_drawing` pada (`RabItem::class`, item) (selain itu `DomainException('SHOP_DRAWING_ALREADY_PENDING')`). Urutan eksekusi: `storeFile($file, $item->company_id)` → `attach(RabItem::class, $rabItemId, 'shop_drawing', $key, $actor->id, $issuer, $item->project->code, $item->branch_id, $item->project_id)` (nomor register memakai kode proyek entitas Project; `attach` membaca company dari `CompanyContext` — pemanggil wajib membawa konteks company item, mis. resource HTTP lewat middleware panel atau test lewat `useCompanyContext($actor)`) → `DocumentAttachmentService::submit($attachment->id, $actor->id)` → `ApprovalService::submit(DocumentAttachment::class, $attachment->id, 'shop_drawing', $actor->id)`. Mengembalikan attachment berstatus `Submitted`.
    - `gateAllowsWork(int $rabItemId): bool`: item tidak berflag → `true`. Item berflag → `true` **hanya** bila ada `DocumentAttachment` bertipe `shop_drawing` menempel pada (`RabItem::class`, item) berstatus `Approved` (status `Submitted` **tidak** cukup — gate shop drawing lebih ketat daripada gate foto §5.5 yang menerima `Submitted`/`Approved`, karena spec §14.1 mensyaratkan shop drawing `Approved` sebelum pekerjaan tercatat resmi; karenanya helper ini sengaja **tidak** memakai `usableForGate` yang menerima `Submitted`).
    - `assertWorkAllowed`: bila `gateAllowsWork` false → `DomainException('SHOP_DRAWING_NOT_APPROVED')`.
    - **Batas penegakan Tahap 2 (eksplisit)**: pada Tahap 2 belum ada `ProgressEntry`, sehingga helper ini adalah titik penegakan yang tersedia — service/resource Tahap 2 yang "memulai" pekerjaan item berflag wajib memanggilnya, dan penegakan penuh (periksa saat `ProgressEntry` diajukan **dan** diperiksa ulang saat approval opname, spec §14.1) dibangun Tahap 5 dengan memanggil `assertWorkAllowed` yang sama tanpa perubahan signature. Mengubah status attachment secara langsung di luar `ApprovalService` tidak pernah dilakukan resource Tahap 2.
  - `ShopDrawingResource` (model `DocumentAttachment`, query dibatasi `type = 'shop_drawing'`): create page dengan select `rab_item_id` (item berflag dari revisi `Approved`, ter-scope perusahaan aktor) + `FileUpload` disk `s3` + `issuer` opsional; `handleRecordCreation` memanggil `ShopDrawingService::submitForApproval` (pola penanganan file `CreateDocumentAttachment` Tahap 1 untuk state upload); tidak ada aksi approve/reject di resource ini. Subject key chain: `'shop_drawing'`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_submitted_shop_drawing_does_not_satisfy_gate(): void
{
    Storage::fake('s3');
    [$item, $actor] = $this->flaggedItemOnApprovedRevision();
    $this->useCompanyContext($actor);
    app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
    ]);
    $service = app(ShopDrawingService::class);

    $attachment = $service->submitForApproval(
        $item->id,
        UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
        $actor,
        'Engineering',
    );

    $this->assertSame('shop_drawing', $attachment->type);
    $this->assertSame('Submitted', $attachment->status);
    $this->assertSame(1, $attachment->revision_number);
    $this->assertSame($item->project_id, $attachment->project_id);
    $this->assertMatchesRegularExpression('/-ATTACHMENT-\d{4}-000001$/', $attachment->register_number);

    // Submitted belum menembus gate: shop drawing wajib Approved.
    $this->assertFalse($service->gateAllowsWork($item->id));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SHOP_DRAWING_NOT_APPROVED');
    $service->assertWorkAllowed($item->id);
}

public function test_approved_shop_drawing_satisfies_gate_and_unflagged_item_always_passes(): void
{
    Storage::fake('s3');
    [$item, $actor] = $this->flaggedItemOnApprovedRevision();
    $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
    $this->useCompanyContext($actor);
    app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
    ]);
    $service = app(ShopDrawingService::class);
    $attachment = $service->submitForApproval(
        $item->id,
        UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
        $actor,
    );
    $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
        ->where('subject_id', $attachment->id)->where('subject_key', 'shop_drawing')->first();
    $this->assertNotNull($request);

    app(ApprovalService::class)->approve($request->id, $pm->id);

    $this->assertSame('Approved', $attachment->fresh()->status);
    $this->assertTrue($service->gateAllowsWork($item->id));
    $service->assertWorkAllowed($item->id); // tidak melempar

    // Item tanpa flag: submit shop drawing ditolak, gate selalu lolos.
    $unflagged = $this->unflaggedItemOnSameRevision($item, $actor);
    $this->assertTrue($service->gateAllowsWork($unflagged->id));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SHOP_DRAWING_NOT_REQUIRED');
    $service->submitForApproval($unflagged->id, UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'), $actor);
}

public function test_second_pending_shop_drawing_for_same_item_is_rejected_before_storing(): void
{
    Storage::fake('s3');
    [$item, $actor] = $this->flaggedItemOnApprovedRevision();
    $this->useCompanyContext($actor);
    app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
    ]);
    $service = app(ShopDrawingService::class);
    $service->submitForApproval($item->id, UploadedFile::fake()->create('satu.pdf', 100, 'application/pdf'), $actor);
    $attachmentsBefore = DocumentAttachment::query()->where('attachable_type', RabItem::class)
        ->where('attachable_id', $item->id)->count();

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SHOP_DRAWING_ALREADY_PENDING');
    $service->submitForApproval($item->id, UploadedFile::fake()->create('dua.pdf', 100, 'application/pdf'), $actor);
}
```

Helper `flaggedItemOnApprovedRevision()` di dalam test: seed peran, company+branch+project+unit, aktor Engineering se-company, revisi berisi item berflag `requires_shop_drawing = true` yang di-approve penuh lewat chain RAB seperti Task 6 (helper menulis urutan approvenya, tidak memalsukan status); helper `userWithRole(string $role, ?int $companyId, ?int $branchId): User` (factory + `assignRole`, pola `ApprovalEngineTest`) juga ditulis di kelas test ini dan dipakai test kedua. Tambahan di file yang sama: test Livewire submit `CreateShopDrawing` (warm-up GET `/admin/shop-drawings/create`, `fillForm(['rab_item_id' => …, 'file' => UploadedFile::fake()->create('gambar.pdf', …)])`, `call('create')`, assert attachment `shop_drawing` berstatus `Submitted` dan `ApprovalRequest` pending `shop_drawing` ada).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ShopDrawingTest`
Expected: FAIL — `ShopDrawingService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah relasi morphMany pada `RabItem`, buat `ShopDrawingService` persis urutan Interfaces (cek flag/revisi/pending sebelum `storeFile`; `attach` dengan kode proyek, branch, project_id item), buat `ShopDrawingResource` dengan page handler lewat service dan tanpa aksi keputusan, daftarkan di panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ShopDrawingTest`
Run: `php artisan test --filter=DocumentAttachmentTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Engineering app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Engineering/ShopDrawingTest.php
git commit -m "feat: shop drawing lewat attachment dengan gate approved level perencanaan"
```

### Task 12: VO sebagai adendum yang menghasilkan RabRevision baru

**Files:**
- Create: `app/Domains/Contract/Models/ContractAmendment.php`, `app/Domains/Contract/Services/ContractAmendmentService.php`, `app/Domains/Contract/Policies/ContractAmendmentPolicy.php`, `app/Domains/Contract/Filament/Resources/ContractAmendmentResource.php` (+ pages)
- Create: migrasi tabel `contract_amendments`; `database/factories/ContractAmendmentFactory.php`
- Modify: `app/Domains/Contract/Models/Contract.php` (relasi `amendments()` sudah dideklarasikan Task 3 — verifikasi nama, tambah bila belum), `app/Domains/Engineering/Approvals/RabRevisionApprovalHandler.php` (mirror hasil ke amendment bila ada), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `contract.amendments.view/create/update/delete`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy amendment)
- Test: `tests/Feature/Contract/ContractAmendmentVoTest.php`

**Interfaces:**
- Consumes: `Contract` Task 3 (`currentValue()`), `RabRevisionService::copyDraftFrom` dan `submitForApproval` Task 5–6, `RabRevisionApprovalHandler` Task 6, `DocumentNumberService::next(..., 'amendment')` (tipe dinormalisasi huruf besar oleh service existing), `ScheduleCurveService` Task 10 untuk bukti snapshot lama tak tersentuh.
- Produces:
  - `App\Domains\Contract\Models\ContractAmendment` (`contract_amendments`): `company_id`, `branch_id` nullable (turunan kontrak), `contract_id` FK, `source_rab_revision_id` FK `rab_revisions` (revisi sumber yang `Approved`), `rab_revision_id` nullable FK `rab_revisions` (revisi hasil VO — salinan yang disetujui), `number` string (dari numbering tipe `amendment`), `title`, `reason` text, `effective_date` nullable date, `change_amount` decimal(18,2) (delta nilai; dihitung ulang saat VO disetujui — lihat bawah), `status` (`Draft`|`Approved`|`Rejected`). Relasi: `contract()`, `sourceRabRevision()`, `rabRevision()`.
  - `App\Domains\Contract\Services\ContractAmendmentService`:
    ```php
    public function createFromVariation(int $contractId, int $sourceRevisionId, array $data, User $actor): ContractAmendment;
    public function submitForApproval(int $amendmentId, User $actor): \App\Domains\Platform\Approvals\Models\ApprovalRequest;
    public function mirrorRevisionOutcome(int $rabRevisionId, bool $approved, int $actorId): void;
    ```
    Semantik dikunci: `createFromVariation` memvalidasi sumber milik proyek kontrak (`source.project_id === contract.project_id` dan kontrak terhubung ke proyek itu), sumber `Approved`, aktor strict-scope kontrak — semua **sebelum** alokasi nomor (kegagalan validasi tidak membakar nomor amendment, pola award Task 4); nomor amendment dialokasikan lewat numbering (kode proyek kontrak) **sebelum** transaksi; dalam satu transaksi: buat amendment `Draft` (`change_amount = '0.00'` sementara) dan panggil `RabRevisionService::copyDraftFrom($sourceRevisionId, $actor, $data['title'] ?? null)` lalu tautkan hasilnya ke `rab_revision_id`. `submitForApproval` hanya meneruskan ke `RabRevisionService::submitForApproval($amendment->rab_revision_id, $actor)` — **satu** pengajuan approval per VO (chain `rab_revision`), tidak ada chain terpisah untuk amendment agar satu VO tidak memiliki dua persetujuan yang dapat berbeda hasil. `mirrorRevisionOutcome` dipanggil handler Task 6: bila ada amendment dengan `rab_revision_id` = revisi itu: approved → amendment `Approved` dan `change_amount = bcsub(total revisi hasil, total revisi sumber, 2)` dihitung **saat itu** (sehingga edit item salinan sebelum approve tercermin persis); rejected → amendment `Rejected`. Mirror pada amendment yang sudah final tidak mengubah apa pun.
  - Handler Task 6 dimodifikasi tepat sekali di sini: sesudah `markApprovedByApproval`/`markRejectedByApproval` sukses, panggil `ContractAmendmentService::mirrorRevisionOutcome($request->subject_id, true/false, $actorId)`. Revisi RAB biasa tanpa amendment terkait: mirror no-op.
  - `Contract::currentValue()` diperluas di task ini (signature sama): `bcadd(value, Σ change_amount seluruh amendment Approved kontrak ini, 2)` — `contracts.value` asal tidak pernah ditulis ulang oleh VO.
  - Resource: create lewat service (form: kontrak, revisi sumber `Approved` milik proyek kontrak, title, reason, effective_date); edit hanya `Draft` (title/reason/effective_date) lewat service `update`? — tidak ada method update pada Task 12: form edit resource **tidak** disediakan; perubahan isi VO dilakukan dengan mengedit item revisi salinan lewat `RabItemResource`, bukan lewat amendment. Aksi tabel `submit_approval` memanggil `submitForApproval`. Policy amendment mengikuti pola Contract (view lenient terhadap kontrak; create/update strict).

- [ ] **Step 1: Tulis failing test**

```php
public function test_vo_approval_does_not_change_source_revision_or_its_curve_points(): void
{
    [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
    $numberBefore = $source->revision_number;
    $weightsBefore = [
        $itemA->id => bcadd($itemA->fresh()->weight_percent, '0', 4),
        $itemB->id => bcadd($itemB->fresh()->weight_percent, '0', 4),
    ];
    $curveBefore = ScheduleCurvePoint::query()->where('rab_revision_id', $source->id)
        ->orderBy('curve_date')->pluck('cumulative_weight_percent')->map(fn ($v) => bcadd($v, '0', 6))->all();

    $amendments = app(ContractAmendmentService::class);
    $amendment = $amendments->createFromVariation($contract->id, $source->id, [
        'title' => 'VO penambahan volume A',
        'reason' => 'Perubahan desain owner.',
        'effective_date' => '2026-03-01',
    ], $actor);

    $this->assertSame('Draft', $amendment->status);
    $this->assertMatchesRegularExpression('/-AMENDMENT-\d{4}-000001$/', $amendment->number);
    $copy = $amendment->rabRevision;
    $this->assertSame($numberBefore + 1, $copy->revision_number);
    $this->assertSame('Draft', $copy->status);
    $this->assertSame(2, $copy->items()->count());

    // Ubah HANYA salinan: volume item A 6 -> 8 (amount 600.000 -> 800.000).
    $copyItemA = $copy->items()->where('code', 'A')->first();
    app(RabRevisionService::class)->updateItem($copyItemA->id, ['volume' => '8.0000'], $actor);

    $request = $amendments->submitForApproval($amendment->id, $actor);
    app(ApprovalService::class)->approve($request->id, $pm->id);
    app(ApprovalService::class)->approve($request->id, $direksi->id);

    $this->assertSame('Approved', $copy->fresh()->status);
    $this->assertSame('Approved', $amendment->fresh()->status);
    // Delta dihitung saat approve: (800.000 + 400.000) - (600.000 + 400.000).
    $this->assertSame('200000.00', bcadd($amendment->fresh()->change_amount, '0', 2));
    // Nilai kontrak asal tidak berubah; nilai terkini diturunkan.
    $this->assertSame('1000000.00', bcadd($contract->fresh()->value, '0', 2));
    $this->assertSame('1200000.00', $contract->fresh()->currentValue());

    // Sumber dan snapshot kurvanya persis seperti sebelum VO.
    $this->assertSame('Superseded', $source->fresh()->status);
    $this->assertSame($weightsBefore[$itemA->id], bcadd($itemA->fresh()->weight_percent, '0', 4));
    $this->assertSame($weightsBefore[$itemB->id], bcadd($itemB->fresh()->weight_percent, '0', 4));
    $this->assertSame('6.0000', bcadd($itemA->fresh()->volume, '0', 4));
    $curveAfter = ScheduleCurvePoint::query()->where('rab_revision_id', $source->id)
        ->orderBy('curve_date')->pluck('cumulative_weight_percent')->map(fn ($v) => bcadd($v, '0', 6))->all();
    $this->assertSame($curveBefore, $curveAfter);
    $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $copy->id)->count());
}

public function test_vo_rejection_mirrors_to_amendment_without_touching_source(): void
{
    [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
    $amendments = app(ContractAmendmentService::class);
    $amendment = $amendments->createFromVariation($contract->id, $source->id, [
        'title' => 'VO ditolak', 'reason' => 'Uji penolakan.',
    ], $actor);

    $request = $amendments->submitForApproval($amendment->id, $actor);
    app(ApprovalService::class)->reject($request->id, $pm->id, 'Bukti perubahan belum ada.');

    $this->assertSame('Rejected', $amendment->fresh()->status);
    $this->assertSame('Rejected', $amendment->rabRevision->fresh()->status);
    $this->assertSame('Approved', $source->fresh()->status);
    $this->assertSame('1000000.00', $contract->fresh()->currentValue());
}
```

Helper `approvedSourceWithCurve()` di dalam test: proyek IDR + kontrak bernilai `1000000.00`, revisi Approved berisi item A (6×100000, bobot `60.0000`) dan B (4×100000, `40.0000`) lewat service + approval penuh, dua task teralokasi penuh dan kurva sumber sudah di-generate seperti Task 10. Tambahan di file yang sama: test Livewire submit `CreateContractAmendment` (assert amendment `Draft` + revisi salinan `Draft` terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ContractAmendmentVoTest`
Expected: FAIL — model amendment dan mirror belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model, service persis Interfaces (validasi sumber/kontrak, numbering sebelum transaksi, satu transaksi amendment+copy lewat `RabRevisionService`, submit tunggal lewat revisi, mirror dengan recompute delta saat approve), modifikasi handler Task 6 untuk memanggil mirror sesudah finalisasi revisi, policy, resource (create lewat service, aksi submit, tanpa edit form amendment), permission katalog, registrasi.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ContractAmendmentVoTest`
Run: `php artisan test --filter=RabApprovalTest`
Run: `php artisan test --filter=ScheduleCurveTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Contract app/Domains/Engineering/Approvals app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/ContractAmendmentFactory.php \
  tests/Feature/Contract/ContractAmendmentVoTest.php
git commit -m "feat: VO sebagai adendum yang menghasilkan revisi rab baru"
```

### Task 13: Bukti kriteria Tahap 2 — proyek contoh berkontrak dengan RAB approved, CPM, dan kurva-S

**Files:**
- Test: `tests/Feature/Contract/TahapDuaEndToEndTest.php`
- Modify (hanya bila E2E menemukan gap wiring): file pemilik gap yang ditemukan (policy registration, resource action, atau registrasi handler) — perbaikan dilakukan di pengganti task pemiliknya dengan assertion yang sama, bukan fitur baru

**Interfaces:**
- Consumes: seluruh task sebelumnya — tidak ada signature baru dari task ini.
- Produces: bukti kriteria selesai Tahap 2 (spec §12): tender→kontrak, RAB approved terversi dari AHSP+manual, jadwal dengan CPM dan kurva-S rencana, shop drawing sampai gate lolos, VO tanpa menyentuh baseline lama, dan penolakan lintas-scope — seluruhnya pada satu proyek contoh.

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap2_criteria_end_to_end_on_example_project(): void
{
    $this->seed(RolesPermissionsSeeder::class);
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
    $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'CLI-01']);
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
    $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
    $pm = $this->user('Project Manager', $company->id, $branch->id);
    $direksi = $this->user('Direksi', $company->id, null);
    $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
    $this->useCompanyContext($site);
    foreach (['rab_revision', 'shop_drawing'] as $key) {
        app(ApprovalConfigService::class)->seedDefault($key, $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
    }

    // (1) Tender -> pemenang -> Project + Contract lahir (alur 1, spec §9.1).
    $tenders = app(TenderService::class);
    $tender = $tenders->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TND001',
        'title' => 'Gedung Contoh', 'client_id' => $client->id, 'currency_code' => 'IDR',
    ], $site);
    $participant = $tenders->addParticipant($tender->id, ['participant_name' => 'PT Menang Jaya'], $site);
    $bid = $tenders->submitBid($participant->id, [
        'amount' => '1000000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-12',
    ], $site);
    $contract = $tenders->award($tender->id, $bid->id, [
        'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
        'retention_percent' => '5.00',
    ], $site);
    $project = $contract->project;
    $this->assertSame('KNS-JKT-TND001-CONTRACT-2026-000001', $contract->number);

    // (2) RAB awal dari template AHSP + item manual berflag shop drawing,
    //     disetujui dua langkah dan membeku (alur 2, spec §9.2).
    $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
    $workItem = WorkItem::factory()->create([
        'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id,
        'name' => 'Pekerjaan beton', 'currency_code' => 'IDR',
    ]);
    AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Semen', 'coefficient' => '1.0000', 'unit_id' => $unit->id, 'unit_price' => '60000.00']);
    $rab = app(RabRevisionService::class);
    $revision = $rab->createDraft($project->id, 'RAB awal', $site, $contract->id);
    $itemA = $rab->addItemFromWorkItem($revision->id, $workItem->id, ['code' => 'A', 'volume' => '10.0000'], $site);
    $this->assertSame('60000.00', $itemA->unit_price); // AHSP final-normalized: 1 × 60000; amount = 10 × 60000 = 600.000 (bobot 60%)
    $itemB = $rab->addItem($revision->id, [
        'code' => 'B', 'name' => 'Pekerjaan gambar wajib', 'unit_id' => $unit->id,
        'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        'requires_shop_drawing' => true,
    ], $site);
    $request = $rab->submitForApproval($revision->id, $site);
    app(ApprovalService::class)->approve($request->id, $pm->id);
    app(ApprovalService::class)->approve($request->id, $direksi->id);
    $this->assertSame('Approved', $revision->fresh()->status);
    $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));

    // (3) Jadwal + CPM jalur kritis persis sebelum VO menyentuh apa pun.
    $schedule = app(ScheduleService::class);
    $t1 = $schedule->createTask($project->id, [
        'code' => 'T1', 'name' => 'Struktur', 'planned_start_date' => '2026-02-01', 'planned_end_date' => '2026-02-28',
        'rab_revision_id' => $revision->id,
    ], $site);
    $t2 = $schedule->createTask($project->id, [
        'code' => 'T2', 'name' => 'Arsitektur', 'planned_start_date' => '2026-03-01', 'planned_end_date' => '2026-03-14',
        'rab_revision_id' => $revision->id,
    ], $site);
    $schedule->addDependency($t2->id, $t1->id, 'FS', 0, $site);
    $cpm = app(CpmService::class)->calculate($project->id, $revision->id);
    $this->assertSame([$t1->id, $t2->id], $cpm->criticalPathTaskIds);
    $this->assertSame('2026-03-14', $cpm->projectFinishDate);

    // (4) Kurva-S rencana snapshot revisi ini mencapai persis 100%.
    $curve = app(ScheduleCurveService::class);
    $curve->addAllocation($t1->id, $itemA->id, $itemA->fresh()->weight_percent, $site);
    $curve->addAllocation($t2->id, $itemB->id, $itemB->fresh()->weight_percent, $site);
    $points = $curve->generateForRevision($revision->id, $site);
    $this->assertSame('100.000000', bcadd($points->last()->cumulative_weight_percent, '0', 6));

    // (5) Shop drawing item B diajukan dan disetujui lewat ApprovalService;
    //     sebelum approve gate menolak (penegakan penuh progres = Tahap 5).
    $drawings = app(ShopDrawingService::class);
    $this->assertFalse($drawings->gateAllowsWork($itemB->id));
    $drawing = $drawings->submitForApproval(
        $itemB->id, UploadedFile::fake()->create('shop.pdf', 200, 'application/pdf'), $site, 'Engineering',
    );
    $drawingRequest = ApprovalRequest::query()->where('subject_id', $drawing->id)
        ->where('subject_key', 'shop_drawing')->first();
    app(ApprovalService::class)->approve($drawingRequest->id, $pm->id);
    app(ApprovalService::class)->approve($drawingRequest->id, $direksi->id);
    $this->assertTrue($drawings->gateAllowsWork($itemB->id));

    // (6) VO: salinan revisi diubah dan disetujui; baseline lama utuh.
    $curveBefore = ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count();
    $amendment = app(ContractAmendmentService::class)->createFromVariation($contract->id, $revision->id, [
        'title' => 'VO tambah volume B', 'reason' => 'Perubahan desain owner.',
    ], $site);
    $voRequest = app(ContractAmendmentService::class)->submitForApproval($amendment->id, $site);
    app(ApprovalService::class)->approve($voRequest->id, $pm->id);
    app(ApprovalService::class)->approve($voRequest->id, $direksi->id);
    $this->assertSame('Superseded', $revision->fresh()->status);
    $this->assertSame('Approved', $amendment->fresh()->status);
    $this->assertSame('0.00', bcadd($amendment->fresh()->change_amount, '0', 2));
    $this->assertSame($curveBefore, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());

    // (7) Tanpa hak lintas cabang: outsider cabang B tidak dapat membaca
    //     proyek cabang JKT (baca lenient tidak menembus cabang lain).
    $outsider->givePermissionTo('contract.projects.view');
    $this->assertFalse($outsider->can('view', $project));
    $this->actingAs($outsider);
    $this->assertSame([], \App\Domains\Contract\Filament\Resources\ProjectResource::getEloquentQuery()
        ->whereKey($project->id)->pluck('code')->all());
}
```

Helper `user(string $role, ?int $companyId, ?int $branchId): User` ditulis di dalam test (factory + `assignRole`, pola `ApprovalEngineTest`).

Catatan penulisan: tanggal task pada E2E memakai Februari–Maret 2026 (28 hari di Feb 2026) — assertion CPM di atas (`2026-03-14` finish) bergantung pada urutan FS T1→T2 dan `planned_start` masing-masing, bukan pada jumlah hari absolut; implementor memverifikasi angka ini saat Step 2 dan memperbaiki tanggal contoh (bukan algoritma) bila penjumlahan inklusif berbeda.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TahapDuaEndToEndTest`
Expected: FAIL pada titik mana pun alur contoh yang belum terhubung penuh antar-task (atau lolos bila seluruh task sebelumnya benar — dalam hal itu Step 3 hanya registrasi test ini).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru pada task ini. Bila E2E menemukan gap wiring (policy belum terdaftar, aksi resource belum memanggil service, handler belum terdaftar), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task — jangan menambah fitur domain baru di sini.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite Tahap 2**

Run: `php artisan test --filter=TahapDuaEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1 (154 test) + Tahap 2 hijau. Ini adalah bukti kriteria selesai Tahap 2: kurva-S rencana dan lintasan kritis terhitung benar dari data contoh RAB/jadwal multi-item pada proyek contoh berkontrak dengan RAB approved terversi (spec §12).

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Contract/TahapDuaEndToEndTest.php
git commit -m "test: bukti kriteria tahap 2 kontrak rab jadwal dan kurva S"
```

---

## Penutup plan

- Plan ini selesai bila Task 13 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal kedua dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang sudah dikunci di sini (nama status, exception code, signature service, subject_key, pola permission, semantik scope) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
- Keputusan builder yang diambil plan ini karena spec menyerahkannya ke builder (§15) dan dinyatakan eksplisit di Interfaces task pemilik: tender minimal tanpa e-procurement; FK kontrak tunggal `contracts.project_id`; nilai kontrak terkini sebagai turunan; ambang `ExpiringSoon` 30 hari; CPM empat tipe dependensi (`FS`/`SS`/`FF`/`SF`), granularitas tanggal inklusif tanpa kalender kerja, tanggal rencana sebagai tanggal rilis; kurva-S linear per hari kalender dari tanggal rencana; revisi VO sebagai copy-forward penuh tanpa menyalin alokasi; satu chain approval per VO lewat revisi (`rab_revision`); batas penegakan gate shop drawing pada level perencanaan Tahap 2 (helper service), penegakan penuh pada progres di Tahap 5.
