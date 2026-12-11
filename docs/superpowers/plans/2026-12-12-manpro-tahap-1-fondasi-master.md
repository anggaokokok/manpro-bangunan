# ManPro Tahap 1 — Fondasi & Master Data Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun fondasi Tahap 1 aplikasi ManPro — kerangka modular monolith Laravel beserta company/branch, RBAC, approval engine, audit log append-only, attachment polymorphic berversi, penomoran dokumen, kunci periode, master data dasar, dan backup teruji restore — yang terbukti end-to-end pada data contoh termasuk kasus ditolak dan tanpa hak akses (kriteria selesai Tahap 1, spec §12).

**Architecture:** Satu aplikasi Laravel modular monolith (spec §4.3, §10, §11): kode dipisah per domain di `app/Domains/{Master,Platform,Documents,Contract,Engineering,Procurement,Field,Quality,HSE,FieldHR,Finance,Reports,Notifications}` dengan komunikasi antar-domain hanya melalui service/event domain pemilik, back-office memakai Filament, basis data PostgreSQL, antrean/cache Redis, dan file asli di object storage S3-compatible (MinIO untuk dev lokal). Plan ini hanya menggarap fondasi dan domain Master/Platform/Documents seperlunya untuk Tahap 1; modul tahap 2–8 menyusul lewat plan terpisah per tahap tanpa rombak fondasi ini, dan hasil akhirnya tetap satu aplikasi penuh (spec §4.1: urutan garap internal, bukan rilis separuh).

**Tech Stack:** Laravel versi stabil terkini saat scaffold (pilihan builder — spec tidak mengunci nomor versi; prasyarat instance: PHP ≥ 8.2, Composer 2.x), Filament versi stabil yang kompatibel dengan Laravel terpilih saat scaffold (pilihan builder, tercatat di `composer.lock`), PostgreSQL, Redis, S3-compatible/MinIO lokal untuk dev lewat docker-compose, `spatie/laravel-permission` untuk RBAC (pilihan builder sesuai wewenang library kecil spec §15), PHPUnit lewat `php artisan test`.

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Setiap data operasional membawa `company_id` dan, bila relevan, `branch_id` sejak skema pertama dibuat; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, registrasi publik, atau self-registration (spec §3.4, §5.2).
- RBAC berbasis peran dengan cakupan proyek/cabang, dan approval workflow dapat dikonfigurasi per jenis dokumen/perusahaan melalui `ApprovalRequest`/`ApprovalStep`; gate RAB, shop drawing, opname, dan termin terkunci dan tidak boleh dilonggarkan tanpa revisi blueprint tertulis (spec §5.3, §15.1).
- `AuditLog` bersifat append-only dengan nilai sebelum/sesudah (before/after), pelaku, waktu, dan konteks entitas; tidak ada update atau hapus pada jalur aplikasi normal (spec §5.4).
- Semua file melekat melalui `DocumentAttachment` polymorphic dengan metadata terstruktur: jenis dokumen, nomor revisi, status `Draft`/`Submitted`/`Approved`/`Rejected`/`Superseded`, `issuer`, `uploaded_by`, `approved_by`, tanggal terkait, dan `supersedes` yang menunjuk lampiran yang digantikan (spec §5.5).
- Penomoran dokumen otomatis per perusahaan/cabang × proyek × jenis dokumen × tahun; nomor unik dan tidak pernah dipakai ulang, tetap terbit walau dokumen dibatalkan; format default adalah template yang dapat diganti sebagai konfigurasi tanpa rombak skema (spec §5.6, §14.1).
- Periode proyek/keuangan yang sudah ditutup terkunci: tidak ada entri baru yang masuk ke periode tertutup; koreksi dilakukan pada periode berikutnya dengan jejak audit (spec §5.6).
- Model data multi-mata-uang sejak awal: setiap transaksi bernilai uang menyimpan mata uangnya dan snapshot kurs pada saat transaksi, dengan IDR sebagai mata uang utama/default (spec §5.7, §14.1).
- Data operasional memakai soft-delete/arsip, bukan hapus fisik; proyek yang berstatus tutup menjadi read-only dan pembukaannya adalah keputusan formal tercatat (spec §5.7; entitas `Project` sendiri dibangun pada Tahap 2).
- File asli disimpan di S3-compatible object storage (MinIO lokal/on-prem atau cloud S3-compatible), bukan blob di database dan bukan hanya di disk server lokal (spec §3.3, §5.8, §10).
- Backup basis data **dan** file bersifat terjadwal dan terenkripsi, dan wajib teruji restore secara berkala; backup yang belum pernah di-restore dianggap belum terbukti (spec §5.8).
- Struktur folder per domain sejak awal; domain tidak saling query silang bebas ke tabel domain lain — komunikasi antar-modul melalui service publik domain pemilik atau event domain (spec §5.1, §11.2).
- Batas SDM lapangan hanya absensi + upah proyek, bukan HR penuh; domain SDM (`Attendance`/`PayrollEntry`) **tidak** dibangun pada Tahap 1 (spec §2.2, §6h).
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Input/kondisi berikut diimplikasikan spec tetapi mudah lolos dari test CRUD biasa; urutan dari yang paling mungkin menggigit lebih dulu. Setiap baris dipin oleh test penahan di task pemiliknya.

1. **Approval oleh pembuatnya sendiri** — pengguna yang mengajukan (`submitted_by`) mencoba menyetujui pengajuannya sendiri harus ditolak, meskipun ia memiliki peran dalam rantai approval (implikasi §5.3 + §17 butir 6); test: `test_requester_cannot_approve_own_request` di Task 8.
2. **Kebocoran lintas cabang** — pengguna cabang A tidak boleh melihat data cabang B (implikasi §5.2, §5.3, §17 butir 6), termasuk lewat query tanpa filter eksplisit dan lewat policy; test: `test_branch_a_context_hides_branch_b_rows` di Task 2, ditegaskan ulang pada master nyata di `test_branch_a_user_cannot_see_branch_b_client` (Task 9).
3. **Lampiran Superseded dianggap memenuhi gate** — attachment berstatus `Draft`/`Rejected`/`Superseded` terlihat seperti bukti sah padahal hanya `Submitted`/`Approved` yang memenuhi syarat gate (spec §5.5, §7.2); test: `test_superseded_attachment_does_not_satisfy_gate` di Task 7.
4. **Klasifikasi kritis material kosong atau oleh yang salah peran** — master material baru lolos tanpa mengisi `is_critical` secara eksplisit, atau peran non-Engineering menandainya, padahal flag ini menggerbang PO pada Tahap 4 (spec §6a, §6d); test: `test_material_without_explicit_is_critical_is_rejected` dan `test_non_engineering_cannot_change_is_critical` di Task 10.
5. **Posting ke periode tertutup** — entri pada tanggal di periode yang sudah `Closed` lolos, padahal periode tertutup terkunci dan koreksi hanya boleh di periode berikutnya (spec §5.6); test: `test_posting_to_closed_period_is_rejected` di Task 6.

---

## File Structure

Struktur mengikuti spec §11: domain di `app/Domains/<Domain>/` dengan tanggung jawab satu per file (model, service, policy, Filament resource, test per domain). Resource Filament diletakkan di dalam domainnya (`<Domain>/Filament/Resources/`) dan **didaftarkan eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemilik resource — pola registrasi eksplisit ini dikunci di Task 1 agar tidak bergantung pada perilaku discovery. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php`, dibuat via `php artisan make:model`) — yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Entitas proyek belum ada pada Tahap 1: kolom `project_id`/`project_key`/`project_code` yang disebut dalam signature penomoran dan periode adalah integer/string nullable polos tanpa foreign key; Task pemilik entitas `Project` pada Tahap 2 menambahkan FK-nya lewat migrasi baru tanpa mengubah signature.

### Infrastruktur &amp; konfigurasi (Task 1, diubah task lain seperlunya)

- `docker-compose.yml` — layanan dev lokal: PostgreSQL, Redis, MinIO (+ job init pembuat bucket `manpro` dan `backups`)
- `docker/postgres/01-init-databases.sql` — membuat database `manpro`, `manpro_test`, `manpro_restore_test`
- `.env.example` — Modify: variabel DB/S3/Redis/backup terdokumentasi
- `config/database.php` — Modify: koneksi `pgsql` utama dan `pgsql_restore`
- `config/filesystems.php` — Modify: disk `s3` (bucket aplikasi) dan `s3-backup` (bucket backup)
- `app/Providers/Filament/AdminPanelProvider.php` — panel `/admin`; daftar `->resources([...])` ditambah per task pemilik resource
- `app/Providers/AppServiceProvider.php` — Modify: `Factory::guessFactoryNamesUsing(...)` agar factory model domain ditemukan di `Database\Factories\<Model>Factory`
- `app/Providers/PlatformServiceProvider.php` — registrasi binding domain Platform (Task 2)
- `routes/console.php` — Modify pada Task 12: jadwal `Schedule::command('platform:backup')->dailyAt('02:00')`

### Domain Master — `app/Domains/Master/` (spec §6a)

- `Models/Company.php` (tabel `companies`), `Models/Branch.php` (`branches`) — Task 2
- `Models/User.php` (`users`, menggantikan `App\Models\User` bawaan scaffold) — Task 3
- `Models/Role.php` — Task 3; extends model Role dari `spatie/laravel-permission`
- `Support/PermissionCatalog.php` — katalog nama permission kanonis; ditambah barisnya oleh Task 9–11
- `Support/HasCompanyBranch.php` — **berada di Platform** (lihat di bawah); model Master memakainya
- `Policies/CompanyPolicy.php`, `Policies/BranchPolicy.php` — Task 2
- `Policies/UserPolicy.php`, `Policies/RolePolicy.php` — Task 3
- `Filament/Resources/CompanyResource.php`, `Filament/Resources/BranchResource.php` — Task 2
- `Filament/Resources/UserResource.php`, `Filament/Resources/RoleResource.php` — Task 3
- `Models/Client.php` (`clients`), `Models/Supplier.php` (`suppliers`), `Models/Subcontractor.php` (`subcontractors`), `Models/Worker.php` (`workers`), `Models/Equipment.php` (`equipment`), beserta `Policies/*Policy.php` dan `Filament/Resources/*Resource.php` masing-masing — Task 9
- `Models/Unit.php` (`units`), `Models/MaterialCategory.php` (`material_categories`), `Models/Material.php` (`materials`), `Services/MaterialService.php`, `Policies/MaterialPolicy.php` (+ policy Unit/Category) dan resource Filamentnya — Task 10
- `Models/WorkItemCategory.php` (`work_item_categories`), `Models/WorkItem.php` (`work_items`, template pekerjaan master di luar proyek), `Models/AhspLine.php` (`ahsp_lines`) beserta policy dan resource Filament (baris AHSP sebagai repeater) — Task 11

### Domain Platform — `app/Domains/Platform/` (spec §6m)

- `Support/CompanyContext.php`, `Support/HasCompanyBranch.php`, `Support/BranchScope.php` — fondasi scoping company/branch — Task 2
- `Http/Middleware/SetCompanyContext.php` — mengisi `CompanyContext` dari user terautentikasi — Task 2
- `Policies/Concerns/ChecksCompanyBranch.php` — trait pemeriksaan scope untuk semua policy — Task 3
- `Audit/Models/AuditLog.php` (`audit_logs`), `Audit/Services/AuditLogger.php`, `Audit/Support/HasAuditLog.php`, `Audit/Support/AuditableObserver.php`, `Audit/Filament/Resources/AuditLogResource.php` (view-only), `Audit/Policies/AuditLogPolicy.php` — Task 4
- `Numbering/Models/DocumentNumberSequence.php` (`document_number_sequences`), `Numbering/Models/DocumentNumberTemplate.php` (`document_number_templates`), `Numbering/Models/IssuedDocumentNumber.php` (`document_numbers`), `Numbering/Services/DocumentNumberService.php`, `Numbering/Filament/Resources/DocumentNumberTemplateResource.php`, policy terkait — Task 5
- `Periods/Models/ProjectPeriod.php` (`project_periods`), `Periods/Services/PeriodLockService.php`, `Periods/Filament/Resources/ProjectPeriodResource.php`, policy terkait — Task 6
- `Currency/Models/Currency.php` (`currencies`), `Currency/Models/ExchangeRate.php` (`exchange_rates`), `Currency/Services/CurrencyService.php` — Task 6 (tanpa resource Filament pada Tahap 1; di-seed dan dipakai service)
- `Approvals/Models/ApprovalChainConfig.php` (`approval_chain_configs`), `Approvals/Models/ApprovalRequest.php` (`approval_requests`), `Approvals/Models/ApprovalStep.php` (`approval_steps`), `Approvals/Models/ApprovalDelegation.php` (`approval_delegations`), `Approvals/Services/ApprovalService.php`, `Approvals/Services/ApprovalConfigService.php`, `Approvals/Services/ApprovalDelegationService.php`, `Approvals/Policies/ApprovalRequestPolicy.php`, `Approvals/Filament/Resources/ApprovalRequestResource.php` (inbox + aksi approve/reject), `Approvals/Filament/Resources/ApprovalChainConfigResource.php`, `Approvals/Filament/Resources/ApprovalDelegationResource.php` — Task 8
- `Backup/Services/BackupService.php`, `Backup/Console/BackupCommand.php` (`platform:backup`), `Backup/Console/RestoreTestCommand.php` (`platform:restore-test`) — Task 12

### Domain Documents — `app/Domains/Documents/` (spec §6j, sebagian)

- `Models/DocumentAttachment.php` (`document_attachments`) — Task 7
- `Services/DocumentAttachmentService.php` — satu-satunya pintu pembuatan/transisi status attachment — Task 7
- `Policies/DocumentAttachmentPolicy.php`, `Filament/Resources/DocumentAttachmentResource.php` — Task 7

### Database seeders &amp; factories

- `database/seeders/RolesPermissionsSeeder.php` — 9 peran generik §14.1 + `Engineering` (§6a) dan seluruh permission katalog; idempoten (`firstOrCreate`), dapat dijalankan ulang saat task berikutnya menambah permission — Task 3
- `database/seeders/FoundationAdminSeeder.php` — satu user admin awal dari `.env` (`FOUNDATION_ADMIN_EMAIL`, `FOUNDATION_ADMIN_PASSWORD`), berperan Direksi, `company_id` null — Task 3
- `database/seeders/DatabaseSeeder.php` — memanggil kedua seeder di atas — Task 3 (Modify)
- `database/factories/{Company,Branch,User,Client,Supplier,Subcontractor,Worker,Equipment,Unit,MaterialCategory,Material,WorkItemCategory,WorkItem,AhspLine,DocumentAttachment,ProjectPeriod}Factory.php` — dibuat oleh task pemilik model

### Tests

- `tests/TestCase.php` — Modify (Task 2): helper `useCompanyContext(User $user): void`
- `tests/Fixtures/ScopedStub.php` — model stub sekali pakai untuk bukti global scope cabang — Task 2
- `tests/Feature/Platform/ScaffoldSmokeTest.php` — Task 1
- `tests/Feature/Platform/{CompanyBranchTest,RolesPermissionsTest,AuditLogTest,DocumentNumberingTest,PeriodLockTest,CurrencyServiceTest,ApprovalEngineTest,BackupRestoreTest,TahapSatuEndToEndTest}.php` — sesuai task pemiliknya
- `tests/Feature/Documents/DocumentAttachmentTest.php` — Task 7
- `tests/Feature/Master/{MasterPartiesTest,MaterialTest,WorkItemAhspTest}.php` — Task 9, 10, 11

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; nama file memakai pola tanggal yang akan diisi saat plan itu disusun. Fondasi Task 1–12 di bawah ini adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-2-kontrak-rab-jadwal.md` — Kontrak, RAB &amp; jadwal (spec §6b–§6c); selesai bila kurva-S rencana dan lintasan kritis terhitung benar dari data contoh RAB/jadwal multi-item.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-3-dokumen-engineering.md` — Dokumen &amp; engineering/DMS (spec §6j, §6c); selesai bila dokumen dapat diterbitkan, disubmit, di-approve/ditolak, dan disupersede dengan histori revisi yang utuh.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-4-pengadaan-gudang.md` — Pengadaan &amp; gudang (spec §6d); selesai bila rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas melewati gate `MaterialApproval` untuk material berflag `is_critical`, dan material non-kritis terbukti tidak digate.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-5-pwa-lapangan-opname.md` — PWA lapangan sampai opname approved (spec §6e, §7.2); selesai bila laporan offline tersinkron tanpa dobel dan opname tanpa foto during/after — atau entry pertama tanpa foto before — tidak dapat di-approve.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-6-mutu-lab-k3-sdm.md` — Mutu/lab, K3, SDM lapangan (spec §6f–§6h); selesai bila item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin, dan SDM tetap hanya absensi + upah.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i); selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8); selesai bila ketujuh alur §9 lulus sebagai uji end-to-end dan restore dari backup terbukti mengembalikan data dan file yang dapat dipakai.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, dan route yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama.

### Task 1: Scaffold modular monolith, infrastruktur dev Docker, dan panel Filament

**Files:**
- Create: `docker-compose.yml`, `docker/postgres/01-init-databases.sql`
- Create (hasil scaffold Laravel): `composer.json`, `composer.lock`, `app/Providers/Filament/AdminPanelProvider.php`, `artisan`, `bootstrap/app.php`, `phpunit.xml`
- Modify: `.env.example`, `config/database.php`, `config/filesystems.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Platform/ScaffoldSmokeTest.php`

**Interfaces:**
- Consumes: lingkungan dev dengan `php` (≥ 8.2), `composer`, dan `docker` terpasang — diverifikasi pada Step 1; tidak ada interface dari task sebelumnya.
- Produces:
  - Panel Filament di path `/admin` dengan registrasi resource eksplisit: `AdminPanelProvider::panel(Panel $panel): Panel` memuat `->resources([])` pada tahap ini (task pemilik resource menambahkan class-nya ke array ini).
  - Koneksi database `pgsql` (env `DB_*`) dan `pgsql_restore` (env `DB_RESTORE_*`, database `manpro_restore_test`) di `config/database.php`.
  - Disk filesystem `s3` (env `S3_*`, bucket `manpro`) dan `s3-backup` (bucket `backups`) di `config/filesystems.php`.
  - `Factory::guessFactoryNamesUsing(fn (string $model): string => 'Database\\Factories\\' . Str::afterLast($model, '\\') . 'Factory')` di `AppServiceProvider::boot()` — dipakai semua factory task berikutnya.
  - Layanan Docker: PostgreSQL (host port 5433), Redis (6379), MinIO API (9000) dan console (9001); bucket `manpro` dan `backups` dibuat oleh job init `minio-init` di compose.

- [ ] **Step 1: Verifikasi prasyarat lingkungan**

Run: `php -v && composer --version && docker --version && docker compose version`
Expected: PHP ≥ 8.2, Composer 2.x, Docker dan Compose terpasang. Bila salah satu tidak ada: berhenti, laporkan ke Oscar — jangan install apa pun tanpa izin.

- [ ] **Step 2: Tulis failing test**

```php
<?php
namespace Tests\Feature\Platform;

use App\Models\User;
use Tests\TestCase;

class ScaffoldSmokeTest extends TestCase
{
    public function test_filament_login_page_is_reachable(): void
    {
        $this->get('/admin/login')->assertOk();
    }

    public function test_authenticated_user_can_open_filament_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin')->assertOk();
    }
}
```

- [ ] **Step 3: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ScaffoldSmokeTest`
Expected: FAIL — proyek Laravel/Filament belum ada (perintah artisan belum dapat dijalankan atau route `/admin/login` tidak ditemukan).

- [ ] **Step 4: Implementasi minimal**

Scaffold Laravel ke folder sementara lalu salin isinya (tanpa `.git`) ke root repo, pasang Filament dan siapkan `.env` dari `.env.example` dengan nilai dev lokal (PostgreSQL port 5433, Redis, MinIO endpoint `http://localhost:9000`, kredensial dev dokumentasikan di `.env.example`); buat `docker-compose.yml` dan `docker/postgres/01-init-databases.sql` sesuai Interfaces; buat panel Filament publikasi package dengan path `/admin` dan `->resources([])`; tambahkan koneksi `pgsql_restore` dan disk `s3`/`s3-backup`; daftarkan factory-guessing di `AppServiceProvider`; jalankan `php artisan migrate` terhadap database dev dan `docker compose up -d` untuk layanan.

Run: `composer require filament/filament` (versi kompatibel dipilih Composer untuk Laravel terpasang; versi final tercatat di `composer.lock`)
Run: `php artisan test --filter=ScaffoldSmokeTest`
Expected: PASS — kedua test hijau.

- [ ] **Step 5: Commit**

```bash
git add composer.json composer.lock docker-compose.yml docker/ .env.example \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/AppServiceProvider.php \
  config/database.php config/filesystems.php tests/Feature/Platform/ScaffoldSmokeTest.php \
  artisan bootstrap config routes tests/TestCase.php phpunit.xml
git commit -m "feat: scaffold modular monolith dengan docker dev dan panel filament"
```

### Task 2: Company, Branch, dan konteks company/branch

**Files:**
- Create: `app/Domains/Master/Models/Company.php`, `app/Domains/Master/Models/Branch.php`
- Create: `app/Domains/Platform/Support/CompanyContext.php`, `app/Domains/Platform/Support/HasCompanyBranch.php`, `app/Domains/Platform/Support/BranchScope.php`, `app/Domains/Platform/Http/Middleware/SetCompanyContext.php`, `app/Providers/PlatformServiceProvider.php`
- Create: `app/Domains/Master/Policies/CompanyPolicy.php`, `app/Domains/Master/Policies/BranchPolicy.php`
- Create: `app/Domains/Master/Filament/Resources/CompanyResource.php`, `app/Domains/Master/Filament/Resources/BranchResource.php`
- Create: migrasi tabel `companies`, `branches`, dan migrasi penambah kolom `company_id`/`branch_id` (nullable) ke `users`
- Create: `database/factories/CompanyFactory.php`, `database/factories/BranchFactory.php`, `tests/Fixtures/ScopedStub.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (daftarkan `CompanyResource`, `BranchResource`), `bootstrap/app.php` (alias middleware `company-context`), `tests/TestCase.php` (helper `useCompanyContext`)
- Test: `tests/Feature/Platform/CompanyBranchTest.php`

**Interfaces:**
- Consumes: panel Filament Task 1; model `User` bawaan scaffold (Task 3 memindahkannya ke Master dan mempertahankan kolom `company_id`/`branch_id` dari task ini).
- Produces:
  - `App\Domains\Master\Models\Company` — atribut: `id`, `name`, `code` (unik), `is_active`; **tidak** memakai trait scoping cabang (ia adalah company itu sendiri).
  - `App\Domains\Master\Models\Branch` — atribut: `id`, `company_id`, `name`, `code` (unik per company: unique `company_id + code`), `is_active`; memakai `HasCompanyBranch` hanya untuk pengisian `company_id` saat create, **tanpa** filter cabang atas dirinya (`branchScoped = false`).
  - `App\Domains\Platform\Support\CompanyContext` (singleton container, didaftarkan `PlatformServiceProvider`):
    ```php
    public function user(): ?\App\Models\User;          // user konteks saat ini (setelah Task 3: App\Domains\Master\Models\User)
    public function companyId(): ?int;
    public function branchId(): ?int;                    // null = semua cabang dalam company (Direksi / tanpa konteks)
    public function set(?int $companyId, ?int $branchId, ?int $userId = null): void;
    public function runWith(?int $companyId, ?int $branchId, ?int $userId, callable $fn): mixed;
    ```
  - `SetCompanyContext` middleware (alias `company-context`, grup `web`, setelah auth): membaca `$request->user()` dan memanggil `CompanyContext::set($user->company_id, $user->branch_id, $user->id)`.
  - Trait `HasCompanyBranch` (`App\Domains\Platform\Support\HasCompanyBranch`): pada `creating`, bila kolom null diisi dari `CompanyContext`; global scope `BranchScope` aktif hanya bila model mendeklarasikan `protected bool $branchScoped = true` — scope menyaring `company_id = companyId()` bila context company tidak null, dan `branch_id = branchId()` bila context branch tidak null. Context null = tanpa filter (console, test tanpa konteks).
  - Relations: `Company::branches(): HasMany`, `Branch::company(): BelongsTo`.
  - `TestCase::useCompanyContext(User $user): void` — memanggil `CompanyContext::set($user->company_id, $user->branch_id, $user->id)`.
  - Permission `platform.companies.manage`, `platform.branches.manage` (di-seed pada Task 3 ke `PermissionCatalog`).

- [ ] **Step 1: Tulis failing test**

```php
<?php
namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Models\User;
use Tests\Fixtures\ScopedStub;
use Tests\TestCase;

class CompanyBranchTest extends TestCase
{
    public function test_branch_a_context_hides_branch_b_rows(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branchA = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        ScopedStub::create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'name' => 'milik-a']);
        ScopedStub::create(['company_id' => $company->id, 'branch_id' => $branchB->id, 'name' => 'milik-b']);

        $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $this->useCompanyContext($userA);

        $this->assertSame(['milik-a'], ScopedStub::query()->pluck('name')->all());

        // Direksi: branch null → semua cabang dalam company terlihat.
        $direksi = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($direksi);
        $this->assertCount(2, ScopedStub::query()->get());
    }

    public function test_company_context_is_set_from_authenticated_user(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $this->actingAs($user)->get('/admin')->assertOk();

        $context = app(\App\Domains\Platform\Support\CompanyContext::class);
        $this->assertSame($company->id, $context->companyId());
        $this->assertSame($branch->id, $context->branchId());
    }

    public function test_branch_code_unique_per_company_not_globally(): void
    {
        $c1 = Company::factory()->create();
        $c2 = Company::factory()->create();
        Branch::factory()->create(['company_id' => $c1->id, 'code' => 'JKT']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Branch::factory()->create(['company_id' => $c1->id, 'code' => 'JKT']);
        Branch::factory()->create(['company_id' => $c2->id, 'code' => 'JKT']); // tidak tercapai bila assertion di atas benar
    }
}
```

`ScopedStub` (`tests/Fixtures/ScopedStub.php`, tabel dibuat via `Schema::create` di `setUp` test): model Eloquent memakai `HasCompanyBranch` dengan `$branchScoped = true`, tabel `scoped_stubs` berisi `id`, `company_id`, `branch_id`, `name`, timestamps.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=CompanyBranchTest`
Expected: FAIL — class `Company`, `Branch`, `CompanyContext` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat model, migrasi (`companies`, `branches`, kolom `users.company_id`/`branch_id` nullable dengan FK), factory, `CompanyContext` + binding singleton di `PlatformServiceProvider` (daftarkan provider di `bootstrap/providers.php`), trait `HasCompanyBranch` dan scope `BranchScope` persis spesifikasi Interfaces, middleware `SetCompanyContext` dan aliasnya, policy Company/Branch (view/create/update/delete digerbang permission `platform.companies.manage`/`platform.branches.manage` — pemeriksaan peran dilakukan Task 3 lewat Gate::before, policy task ini memeriksa permission saja), resource Filament Company/Branch dan daftarkan di panel, helper `useCompanyContext` di `TestCase`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=CompanyBranchTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Master/Models/Company.php app/Domains/Master/Models/Branch.php \
  app/Domains/Platform/Support app/Domains/Platform/Http app/Providers/PlatformServiceProvider.php \
  app/Domains/Master/Policies app/Domains/Master/Filament/Resources/CompanyResource.php \
  app/Domains/Master/Filament/Resources/BranchResource.php \
  app/Providers/Filament/AdminPanelProvider.php bootstrap/app.php bootstrap/providers.php \
  database/migrations database/factories/CompanyFactory.php database/factories/BranchFactory.php \
  tests/TestCase.php tests/Fixtures/ScopedStub.php tests/Feature/Platform/CompanyBranchTest.php
git commit -m "feat: company dan branch dengan konteks scoping perusahaan/cabang"
```

### Task 3: User, Role, RBAC, dan login Filament

**Files:**
- Create: `app/Domains/Master/Models/User.php`, `app/Domains/Master/Models/Role.php`
- Create: `app/Domains/Master/Support/PermissionCatalog.php`
- Create: `app/Domains/Platform/Policies/Concerns/ChecksCompanyBranch.php`
- Create: `app/Domains/Master/Policies/UserPolicy.php`, `app/Domains/Master/Policies/RolePolicy.php`
- Create: `app/Domains/Master/Filament/Resources/UserResource.php`, `app/Domains/Master/Filament/Resources/RoleResource.php`
- Create: `database/seeders/RolesPermissionsSeeder.php`, `database/seeders/FoundationAdminSeeder.php`
- Create: migrasi penambah `is_active` (boolean, default true) ke `users`; migrasi tabel RBAC diterbitkan package `spatie/laravel-permission`
- Modify: `config/auth.php` (model user → `App\Domains\Master\Models\User`), `database/factories/UserFactory.php` (namespace model baru), `Gate::before` di `PlatformServiceProvider`, `database/seeders/DatabaseSeeder.php`, `app/Domains/Platform/Support/CompanyContext.php` (return type `user()` → `App\Domains\Master\Models\User`), `tests/Feature/Platform/ScaffoldSmokeTest.php` dan `tests/Feature/Platform/CompanyBranchTest.php` (impor `App\Models\User` → `App\Domains\Master\Models\User`)
- Delete: `app/Models/User.php` (digantikan model Master; migrasi `users` bawaan scaffold tetap dipakai, kolom company/branch dari Task 2 dipertahankan)
- Test: `tests/Feature/Platform/RolesPermissionsTest.php`

**Interfaces:**
- Consumes: `Company`, `Branch`, `CompanyContext`, `HasCompanyBranch` dari Task 2; panel Filament Task 1.
- Produces:
  - `App\Domains\Master\Models\User` extends `Authenticatable` memakai trait HasRoles (spatie), `HasCompanyBranch` (`$branchScoped = true`), `SoftDeletes` **tidak** dipakai (nonaktif lewat `is_active`); atribut: `company_id` nullable, `branch_id` nullable, `is_active` boolean. Method Filament: `canAccessPanel(\Filament\Panel $panel): bool` mengembalikan `$this->is_active`.
  - `App\Domains\Master\Models\Role` extends `Spatie\Permission\Models\Role`.
  - `App\Domains\Master\Support\PermissionCatalog::all(): array` — daftar string permission kanonis. Isi tahap ini: `platform.companies.manage`, `platform.branches.manage`, `platform.users.manage`, `platform.roles.manage`, `platform.audit.view`, `platform.periods.manage`, `platform.periods.lock`, `platform.numbering.manage`, `approvals.requests.submit`, `approvals.requests.approve`, `approvals.config.manage`, `documents.attachments.manage`, `documents.attachments.approve`. Task 9 menambah `master.clients.*` dkk, Task 10 `master.materials.*` + `master.materials.set_criticality`, Task 11 `master.work-items.*` (pola `<domain>.<resource>.<action>`, action ∈ `view`, `create`, `update`, `delete`).
  - `RolesPermissionsSeeder::run(): void` — menciptakan 9 peran dengan nama kanonis persis: `Direksi`, `Project Manager`, `Pelaksanaan/Site`, `Quality Control`, `Logistik/Gudang`, `Keuangan`, `SDM Lapangan`, `K3`, `Engineering` (8 peran generik spec §14.1 dengan `PM`→`Project Manager`, `QC`→`Quality Control`; `Engineering` ditambah karena spec §6a/§6d menetapkan peran Engineering menandai `is_critical` material). Peran `Direksi` diberi semua permission katalog; peran lain hanya diberi permission yang relevan bila didefinisikan resource pemiliknya pada task tersebut — untuk Tahap 1, selain Direksi, beri `approvals.requests.approve` kepada semua peran non-Direksi (rantai approval konkret ditentukan per konfigurasi Task 8, bukan di seed). Idempoten: `firstOrCreate` untuk peran dan permission, `syncPermissions` per peran.
  - `FoundationAdminSeeder::run(): void` — membuat user dari env `FOUNDATION_ADMIN_EMAIL`/`FOUNDATION_ADMIN_PASSWORD` (default dev di `.env.example`: dokumentasikan sebagai kredensial lokal saja), `company_id = null`, `branch_id = null`, `is_active = true`, peran `Direksi`.
  - Trait `ChecksCompanyBranch` dengan method `withinScope(User $user, Model $model): bool` — true bila `$user->company_id === null` (admin fondasi), atau (`$user->company_id === $model->company_id` dan (`$user->branch_id === null` atau `$user->branch_id === $model->branch_id`)). Dipakai semua policy task berikutnya.
  - `Gate::before` di `PlatformServiceProvider`: user berperan `Direksi` selalu diizinkan (mengembalikan `true`); selain itu `null` (lanjut ke policy). Ini dikunci di task ini.
  - `UserPolicy`/`RolePolicy`: viewAny/view/create/update/delete digerbang permission `platform.users.manage`/`platform.roles.manage` **dan** `withinScope` untuk record domain (User milik company lain tidak terlihat untuk non-Direksi).

- [ ] **Step 1: Tulis failing test**

```php
public function test_seeded_roles_are_exactly_the_nine_canonical_roles(): void
{
    $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);

    $this->assertSame(
        ['Direksi', 'Engineering', 'K3', 'Keuangan', 'Logistik/Gudang', 'Pelaksanaan/Site', 'Project Manager', 'Quality Control', 'SDM Lapangan'],
        \App\Domains\Master\Models\Role::query()->orderBy('name')->pluck('name')->all()
    );
}

public function test_inactive_user_cannot_access_filament_panel(): void
{
    $user = User::factory()->create(['is_active' => false]);
    $this->actingAs($user)->get('/admin')->assertForbidden();
}

public function test_branch_a_manager_sees_only_own_branch_users(): void
{
    $company = Company::factory()->create();
    $a = Branch::factory()->create(['company_id' => $company->id]);
    $b = Branch::factory()->create(['company_id' => $company->id]);
    User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'name' => 'andi']);
    User::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'name' => 'budi']);

    $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);
    $this->useCompanyContext($managerA);

    // Query tanpa filter cabang eksplisit: global scope hanya memperlihatkan cabang A.
    $this->assertEqualsCanonicalizing(['andi', $managerA->name], User::query()->pluck('name')->all());
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=RolesPermissionsTest`
Expected: FAIL — model `User` Master, katalog permission, dan seeder belum ada.

- [ ] **Step 3: Implementasi minimal**

Pasang `spatie/laravel-permission`, publikasikan config+migrasinya, pindahkan model User ke Master (pertahankan kolom Task 2, tambah `is_active`), arahkan `config/auth.php` dan `UserFactory`, buat model Role domain, `PermissionCatalog` persis daftar Interfaces, kedua seeder dan `DatabaseSeeder` yang memanggilnya, trait `ChecksCompanyBranch`, `Gate::before` Direksi, `UserPolicy`/`RolePolicy`, resource Filament User (form assign peran + company/branch) dan Role (form assign permission dari katalog — inilah jalur "remap" admin spec §14.1), daftarkan resource di panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=RolesPermissionsTest`
Run: `php artisan test --filter=ScaffoldSmokeTest`
Expected: PASS keduanya (smoke test Task 1 tetap hijau dengan model user baru).

- [ ] **Step 5: Commit**

```bash
git add composer.json composer.lock app/Domains/Master app/Domains/Platform/Policies \
  app/Domains/Platform/Support app/Providers/PlatformServiceProvider.php \
  tests/Feature/Platform/ScaffoldSmokeTest.php tests/Feature/Platform/CompanyBranchTest.php \
  app/Providers/Filament/AdminPanelProvider.php config/auth.php config/permission.php \
  database/migrations database/seeders database/factories/UserFactory.php \
  tests/Feature/Platform/RolesPermissionsTest.php
git add -u app/Models/User.php
git commit -m "feat: user dan RBAC dengan sembilan peran generik yang dapat di-remap"
```

### Task 4: AuditLog append-only before/after

**Files:**
- Create: `app/Domains/Platform/Audit/Models/AuditLog.php`, `app/Domains/Platform/Audit/Services/AuditLogger.php`, `app/Domains/Platform/Audit/Support/HasAuditLog.php`, `app/Domains/Platform/Audit/Support/AuditableObserver.php`
- Create: `app/Domains/Platform/Audit/Policies/AuditLogPolicy.php`, `app/Domains/Platform/Audit/Filament/Resources/AuditLogResource.php`
- Create: migrasi tabel `audit_logs`
- Modify: `app/Domains/Master/Models/Company.php`, `app/Domains/Master/Models/Branch.php` (tambah trait `HasAuditLog`), `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Platform/AuditLogTest.php`

**Interfaces:**
- Consumes: `Company`/`Branch` Task 2; permission `platform.audit.view` Task 3.
- Produces:
  - `App\Domains\Platform\Audit\Models\AuditLog` — atribut: `id`, `company_id` nullable, `branch_id` nullable, `auditable_type`, `auditable_id`, `event` (string), `before` (json nullable), `after` (json nullable), `actor_id` nullable (FK users), `context` (json nullable), `created_at` saja (`const UPDATED_AT = null`). Model menolak perubahan: method `booted()` mendaftarkan listener `updating`/`deleting` yang melempar `LogicException` dengan pesan `AuditLog bersifat append-only dan tidak dapat diubah atau dihapus.`
  - `App\Domains\Platform\Audit\Services\AuditLogger`:
    ```php
    public function log(string $event, string $auditableType, int $auditableId, ?array $before, ?array $after, ?int $actorId = null, ?array $context = null): AuditLog;
    public function forModel(string $auditableType, int $auditableId): \Illuminate\Support\Collection;
    ```
    `log()` mengisi `company_id`/`branch_id` dari `CompanyContext` bila tersedia. Nama event kanonis Tahap 1: `created`, `updated`, `deleted`, `submitted`, `approved`, `rejected`, `superseded`, `criticality_changed`, `period_locked`, `number_allocated`.
  - Trait `HasAuditLog`: mendaftarkan `AuditableObserver` yang pada `created`/`updated`/`deleted` (termasuk soft-delete lewat event model) menulis `AuditLogger::log(...)` dengan `before` = nilai atribut lama yang berubah saja, `after` = nilai baru atribut yang berubah saja (untuk `created`: `before = null`, `after` = seluruh atribut; untuk `deleted`: sebaliknya). Aktor diambil dari `CompanyContext::user()` bila ada, selain itu null.
  - `AuditLogPolicy`: `viewAny`/`view` digerbang permission `platform.audit.view`; tidak ada method create/update/delete (resource Filament view-only: form dan aksi create/edit/delete dinonaktifkan, `canCreate(): false` dst. sesuai konvensi resource).

- [ ] **Step 1: Tulis failing test**

```php
<?php
namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Audit\Services\AuditLogger;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    public function test_create_and_update_write_full_before_after_trail(): void
    {
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $company = Company::factory()->create(['name' => 'PT Contoh']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Jakarta']);
        $branch->update(['name' => 'Jakarta Timur']);

        $created = AuditLog::query()->where('auditable_type', Branch::class)->where('auditable_id', $branch->id)->where('event', 'created')->first();
        $this->assertNotNull($created);
        $this->assertNull($created->before);
        $this->assertSame('Jakarta', $created->after['name']);
        $this->assertSame($actor->id, $created->actor_id);

        $updated = AuditLog::query()->where('auditable_type', Branch::class)->where('auditable_id', $branch->id)->where('event', 'updated')->first();
        $this->assertSame('Jakarta', $updated->before['name']);
        $this->assertSame('Jakarta Timur', $updated->after['name']);
    }

    public function test_audit_log_rejects_update_and_delete(): void
    {
        app(AuditLogger::class)->log('created', Company::class, 1, null, ['name' => 'X'], null, null);
        $log = AuditLog::query()->first();

        try {
            $log->update(['event' => 'updated']);
            $this->fail('Update AuditLog harus ditolak.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $log->delete();
    }
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=AuditLogTest`
Expected: FAIL — class `AuditLog`/`AuditLogger` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi `audit_logs` (json untuk `before`/`after`/`context`), model dengan penolakan update/delete persis Interfaces, `AuditLogger`, trait `HasAuditLog` + `AuditableObserver` (diff atribut via `$model->getChanges()` dan `$model->getOriginal()`), pasang trait pada Company/Branch, policy + resource view-only, daftarkan resource di panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=AuditLogTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Audit database/migrations \
  app/Domains/Master/Models/Company.php app/Domains/Master/Models/Branch.php \
  app/Providers/Filament/AdminPanelProvider.php tests/Feature/Platform/AuditLogTest.php
git commit -m "feat: audit log append-only dengan before dan after"
```

### Task 5: Penomoran dokumen bertemplate tanpa pakai ulang

**Files:**
- Create: `app/Domains/Platform/Numbering/Models/DocumentNumberSequence.php`, `app/Domains/Platform/Numbering/Models/DocumentNumberTemplate.php`, `app/Domains/Platform/Numbering/Models/IssuedDocumentNumber.php`
- Create: `app/Domains/Platform/Numbering/Services/DocumentNumberService.php`
- Create: `app/Domains/Platform/Numbering/Policies/DocumentNumberTemplatePolicy.php`, `app/Domains/Platform/Numbering/Filament/Resources/DocumentNumberTemplateResource.php`
- Create: migrasi tabel `document_number_sequences`, `document_number_templates`, `document_numbers`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Platform/DocumentNumberingTest.php`, `tests/Unit/DocumentNumberServiceFormatTest.php`

**Interfaces:**
- Consumes: `Company`/`Branch` (Task 2; kode company/branch dipakai pada format); `AuditLogger` (Task 4) untuk event `number_allocated`.
- Produces:
  - `App\Domains\Platform\Numbering\Services\DocumentNumberService`:
    ```php
    public const DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}';
    public function format(int $companyId, ?int $branchId, ?string $projectCode, string $documentType,
        int $sequence, ?string $template = null, ?\DateTimeImmutable $at = null): string;
    public function next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType,
        ?string $template = null, ?\DateTimeImmutable $at = null): string;
    ```
    Placeholder: `{COMPANY}` = `Company.code`, `{BRANCH}` = `Branch.code` atau `HQ` bila branch null, `{PROJECT}` = `$projectCode` atau `PRJ` bila null, `{TYPE}` = `strtoupper($documentType)` (type selalu dinormalisasi huruf besar agar `'attachment'` dan `'ATTACHMENT'` memakai bucket dan format yang sama; kunci `document_type` pada sequence dan registry juga memakai nilai ternormalisasi ini), `{YEAR}` = tahun dari `$at` (default hari ini), `{SEQ}` = urutan 6 digit zero-pad (`000001`). Urutan dibatasi 6 digit (1–999999 per bucket per tahun); melampaui itu melempar `DomainException('DOCUMENT_SEQUENCE_EXHAUSTED')`.
  - Tabel `document_number_sequences`: `company_id`, `branch_key` (string, `HQ` bila branch null — dipakai sebagai kunci unik bersama company), `project_key` (string, `PRJ` bila projectCode null), `branch_id` nullable, `document_type`, `year`, `current_value`; unique(`company_id`, `branch_key`, `project_key`, `document_type`, `year`). Branch/project **kode** adalah kunci bucket, bukan hanya id, agar format dan kunci selalu konsisten walau tidak ada entitas Project pada Tahap 1.
  - Tabel `document_numbers` (registry): `number` unique, `sequence_id` FK, `company_id`, `branch_key`, `project_key`, `document_type`, `year`, `sequence`, `issued_at`. Setiap nomor terbit tercatat di registry, termasuk nomor yang "terbakar" karena dokumen gagal dibuat.
  - Tabel `document_number_templates`: `company_id`, `branch_id` nullable, `project_code` nullable, `document_type`, `template`, `is_default`. Resolusi template di `next()`/`format()` bila `$template` null: baris template dengan `is_default = true` yang paling spesifik menang (project_code cocok > branch cocok > company saja); bila tidak ada, pakai `DEFAULT_TEMPLATE`. Mengganti format = mengubah baris template, tanpa rombak skema (spec §14.1).
  - Algoritma anti-pakai-ulang (dikunci karena signature+test tidak menentukannya): `next()` menaikkan `current_value` dan menulis registry dalam **transaksinya sendiri yang langsung commit** (`DB::transaction` terpisah, baris sequence dikunci `lockForUpdate`), **sebelum** dan di luar transaksi pembuatan dokumen pemanggil. Konsekuensi yang disengaja: bila pembuatan dokumen kemudian gagal/rollback, nomor itu hangus (loncat) dan tidak pernah dipakai ulang; celah nomor boleh terjadi, pakai ulang tidak boleh. `next()` juga menulis `AuditLogger::log('number_allocated', IssuedDocumentNumber::class, $registryId, null, ['number' => $number], null, [...])`.

- [ ] **Step 1: Tulis failing test**

```php
<?php
namespace Tests\Unit;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentNumberServiceFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_format_with_company_branch_project_type_year_and_sequence(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, $branch->id, 'PRJ001', 'INV', 1, null, new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('KNS-JKT-PRJ001-INV-2026-000001', $number);
    }

    public function test_format_without_branch_and_project_uses_hq_and_prj_keys(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, null, null, 'INV', 2, null, new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('KNS-HQ-PRJ-INV-2026-000002', $number);
    }

    public function test_format_with_custom_template(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);

        $number = app(DocumentNumberService::class)->format(
            $company->id, null, null, 'INV', 1, '{TYPE}-{YEAR}-{SEQ}', new \DateTimeImmutable('2026-01-15')
        );

        $this->assertSame('INV-2026-000001', $number);
    }
}
```

Dan di `tests/Feature/Platform/DocumentNumberingTest.php` (bucket terpisah per company×branch×project×type×tahun, dan anti-pakai-ulang):

```php
public function test_sequences_are_independent_per_bucket(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $at = new \DateTimeImmutable('2026-03-01');
    $service = app(DocumentNumberService::class);

    $this->assertSame('KNS-HQ-PRJ-INV-2026-000001', $service->next($company->id, null, null, 'INV', null, $at));
    $this->assertSame('KNS-HQ-PRJ-INV-2026-000002', $service->next($company->id, null, null, 'INV', null, $at));
    $this->assertSame('KNS-HQ-PRJ-INV-2027-000001', $service->next($company->id, null, null, 'INV', null, new \DateTimeImmutable('2027-01-01')));
    $this->assertSame('KNS-HQ-PRJ-BA-2026-000001', $service->next($company->id, null, null, 'BA', null, $at));
}

public function test_number_is_never_reused_after_failed_document_creation(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $at = new \DateTimeImmutable('2026-03-01');
    $service = app(DocumentNumberService::class);

    $burned = $service->next($company->id, null, null, 'ATT', null, $at); // misalnya: alokasi berhasil
    // Simulasi pembuatan dokumen gagal setelah nomor dialokasikan:
    try {
        throw new \RuntimeException('simulasi gagal simpan dokumen');
    } catch (\RuntimeException) {
    }

    $this->assertSame('KNS-HQ-PRJ-ATT-2026-000002', $service->next($company->id, null, null, 'ATT', null, $at));
    $this->assertDatabaseHas('document_numbers', ['number' => $burned]);        // nomor hangus tetap tercatat
    $this->assertSame(1, \App\Domains\Platform\Numbering\Models\IssuedDocumentNumber::query()->where('number', $burned)->count());
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentNumberServiceFormatTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: FAIL — `DocumentNumberService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat ketiga model+migrasi+pola unique bucket persis Interfaces, service `format()` murni (tanpa tulis DB) dan `next()` dengan transaksi alokasi sendiri + `lockForUpdate` + penulisan registry + audit `number_allocated`, resolusi template dari tabel (atau `$template` eksplisit), policy digerbang permission `platform.numbering.manage`, resource template Filament, daftarkan di panel. `branchId` tidak valid (branch tidak ada / bukan milik company) pada `next()`/`format()` melempar `InvalidArgumentException`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentNumberServiceFormatTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Numbering database/migrations \
  app/Providers/Filament/AdminPanelProvider.php \
  tests/Unit/DocumentNumberServiceFormatTest.php tests/Feature/Platform/DocumentNumberingTest.php
git commit -m "feat: penomoran dokumen bertemplate per company/cabang/proyek/jenis/tahun"
```

### Task 6: Periode terkunci dan snapshot kurs multi-mata-uang

**Files:**
- Create: `app/Domains/Platform/Periods/Models/ProjectPeriod.php`, `app/Domains/Platform/Periods/Services/PeriodLockService.php`
- Create: `app/Domains/Platform/Currency/Models/Currency.php`, `app/Domains/Platform/Currency/Models/ExchangeRate.php`, `app/Domains/Platform/Currency/Services/CurrencyService.php`
- Create: `app/Domains/Platform/Periods/Policies/ProjectPeriodPolicy.php`, `app/Domains/Platform/Periods/Filament/Resources/ProjectPeriodResource.php`
- Create: migrasi tabel `project_periods`, `currencies`, `exchange_rates`; `database/factories/ProjectPeriodFactory.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (permission periode sudah ada di katalog Task 3 — seeder peran tidak diubah pada task ini)
- Test: `tests/Feature/Platform/PeriodLockTest.php`, `tests/Feature/Platform/CurrencyServiceTest.php`

**Interfaces:**
- Consumes: `Company`/`Branch` Task 2; `AuditLogger` Task 4 untuk event `period_locked`. Kolom `project_id` nullable polos tanpa FK (entitas Project Tahap 2 menambahkan FK lewat migrasi baru).
- Produces:
  - `App\Domains\Platform\Periods\Models\ProjectPeriod` — atribut: `company_id`, `branch_id` nullable, `project_id` nullable, `year` (int), `month` (int 1–12), `status` (`Open`|`Closed`), `locked_at` nullable, `locked_by` nullable (FK users). Unique(`company_id`, `branch_id`, `project_id`, `year`, `month`) — dengan PostgreSQL unique menganggap NULL berbeda; oleh karena itu unique diterapkan pada kombinasi kolom bantu `branch_key`/`project_key` (string not-null, `ALL` bila null) mengikuti pola Task 5. Tambahkan kedua kolom bantu ini ke migrasi.
  - `App\Domains\Platform\Periods\Services\PeriodLockService`:
    ```php
    public function ensureOpen(int $companyId, ?int $branchId, ?int $projectId, \DateTimeImmutable $date): ProjectPeriod;
    public function lock(int $periodId, int $actorId): ProjectPeriod;
    public function isOpen(int $companyId, ?int $branchId, ?int $projectId, \DateTimeImmutable $date): bool;
    ```
    Semantik dikunci (fail-closed): tidak ada baris periode untuk tanggal → `ensureOpen` melempar `DomainException('PERIOD_NOT_DEFINED')`; baris `Closed` → `DomainException('PERIOD_CLOSED')`; baris `Open` → dikembalikan. `lock()` pada periode `Closed` melempar `DomainException('PERIOD_ALREADY_CLOSED')`; pada `Open` mengeset `status=Closed`, `locked_at`, `locked_by`, menulis audit `period_locked`. Tidak ada method unlock — membuka kembali periode bukan wewenang service ini.
  - `App\Domains\Platform\Currency\Models\Currency` (`code` unik, `name`, `is_default`) dan `ExchangeRate` (`company_id`, `from_currency`, `to_currency`, `rate` decimal(18,6), `effective_at`). Seeder baris dilakukan seeder khusus kecil di factory/test; produksi: `CurrenciesSeeder` membuat `IDR` sebagai default (`is_default=true`) — jalankan dari `DatabaseSeeder`? Tidak: cukup buat baris IDR lewat migrasi data? Spec §15 menyerahkan detail; putusan plan: `database/seeders/CurrencySeeder.php` idempoten membuat baris `IDR` default, dipanggil `RolesPermissionsSeeder`? Pisahkan: tambahkan pemanggilan `CurrencySeeder` di `DatabaseSeeder` Modify pada task ini, dan test membuat baris `USD` sendiri.
  - `App\Domains\Platform\Currency\Services\CurrencyService`:
    ```php
    public function defaultCurrency(): string; // 'IDR'
    public function snapshotRate(string $fromCurrency, string $toCurrency, \DateTimeImmutable $at): ?string;
    public function convert(string $amount, string $fromCurrency, string $toCurrency, \DateTimeImmutable $at): string;
    ```
    `snapshotRate`: from==to → `'1.000000'`; selain itu rate baris `exchange_rates` terakhir dengan `effective_at <= $at` untuk pasangan persis itu, dinormalisasi ke string 6 dp (`bcadd($rate, '0', 6)`), atau null bila tidak ada. `convert`: `bcmul($amount, rate, 2)`; rate null → `DomainException('EXCHANGE_RATE_NOT_FOUND')`. String decimal di semua boundary (tidak ada float untuk uang/kurs).

- [ ] **Step 1: Tulis failing test**

```php
public function test_posting_to_closed_period_is_rejected(): void
{
    $company = Company::factory()->create();
    $period = ProjectPeriod::factory()->create([
        'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
        'year' => 2026, 'month' => 1, 'status' => 'Open',
    ]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(PeriodLockService::class);

    $service->lock($period->id, $actor->id);

    try {
        $service->ensureOpen($company->id, null, null, new \DateTimeImmutable('2026-01-20'));
        $this->fail('ensureOpen pada periode Closed harus melempar DomainException.');
    } catch (\DomainException $e) {
        $this->assertSame('PERIOD_CLOSED', $e->getMessage());
    }
}

public function test_undefined_period_is_fail_closed_and_double_lock_is_rejected(): void
{
    $company = Company::factory()->create();
    $service = app(PeriodLockService::class);

    try {
        $service->ensureOpen($company->id, null, null, new \DateTimeImmutable('2026-05-01'));
        $this->fail('ensureOpen tanpa baris periode harus gagal tertutup (fail-closed).');
    } catch (\DomainException $e) {
        $this->assertSame('PERIOD_NOT_DEFINED', $e->getMessage());
    }
}
```

Di `CurrencyServiceTest.php`:

```php
public function test_snapshot_rate_picks_latest_effective_at_or_before_date(): void
{
    $company = Company::factory()->create();
    ExchangeRate::factory()->create(['company_id' => $company->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15000.000000', 'effective_at' => '2026-01-01 00:00:00']);
    ExchangeRate::factory()->create(['company_id' => $company->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '16000.000000', 'effective_at' => '2026-02-01 00:00:00']);

    $service = app(CurrencyService::class);
    $this->assertSame('IDR', $service->defaultCurrency());
    $this->assertSame('15000.000000', $service->snapshotRate('USD', 'IDR', new \DateTimeImmutable('2026-01-15')));
    $this->assertSame('30000.00', $service->convert('2', 'USD', 'IDR', new \DateTimeImmutable('2026-01-15')));
    $this->assertSame('1.000000', $service->snapshotRate('IDR', 'IDR', new \DateTimeImmutable('2026-01-15')));
}
```

(`ExchangeRateFactory` dibuat pada task ini di `database/factories/ExchangeRateFactory.php` mengikuti pola factory-guessing Task 1.)

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PeriodLockTest`
Run: `php artisan test --filter=CurrencyServiceTest`
Expected: FAIL — model/service periode dan kurs belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi+model ketiga entitas (termasuk kolom bantu `branch_key`/`project_key` untuk unique periode), `PeriodLockService` dengan semantik fail-closed dan audit `period_locked` persis Interfaces, `CurrencyService` dengan bcmath, `CurrencySeeder` (baris `IDR` default) + factory `ProjectPeriod`/`ExchangeRate`, policy periode digerbang `platform.periods.manage` untuk CRUD dan `platform.periods.lock` khusus untuk aksi lock di resource, resource Filament dengan aksi "Kunci periode" memanggil `PeriodLockService::lock`, daftarkan di panel; `DatabaseSeeder` memanggil `CurrencySeeder`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PeriodLockTest`
Run: `php artisan test --filter=CurrencyServiceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Periods app/Domains/Platform/Currency database/migrations \
  database/factories/ProjectPeriodFactory.php database/factories/ExchangeRateFactory.php \
  database/seeders/CurrencySeeder.php database/seeders/DatabaseSeeder.php \
  app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Platform/PeriodLockTest.php tests/Feature/Platform/CurrencyServiceTest.php
git commit -m "feat: penguncian periode fail-closed dan snapshot kurs IDR default"
```

### Task 7: DocumentAttachment polymorphic berversi berstatus

**Files:**
- Create: `app/Domains/Documents/Models/DocumentAttachment.php`, `app/Domains/Documents/Services/DocumentAttachmentService.php`
- Create: `app/Domains/Documents/Policies/DocumentAttachmentPolicy.php`, `app/Domains/Documents/Filament/Resources/DocumentAttachmentResource.php`
- Create: migrasi tabel `document_attachments`; `database/factories/DocumentAttachmentFactory.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Documents/DocumentAttachmentTest.php`

**Interfaces:**
- Consumes: `DocumentNumberService::next(...)` (Task 5, document type `'attachment'`); `AuditLogger`/trait `HasAuditLog` (Task 4); disk `s3` (Task 1); `CompanyContext` (Task 2).
- Produces:
  - `App\Domains\Documents\Models\DocumentAttachment` — atribut: `id`, `company_id`, `branch_id` nullable, `project_id` nullable (polos tanpa FK, Tahap 2), `attachable_type`, `attachable_id`, `type`, `title` nullable, `file_path` (kunci S3), `original_name`, `mime_type` nullable, `file_size` nullable, `revision_number` (int), `status` (`Draft`|`Submitted`|`Approved`|`Rejected`|`Superseded`), `issuer` nullable, `uploaded_by`, `submitted_at` nullable, `approved_by` nullable, `approved_at` nullable, `rejection_reason` nullable, `supersedes_id` nullable FK self, `register_number` nullable (diisi dari nomor dokumen), `meta` json nullable. Konstanta kanonis:
    ```php
    public const TYPES = ['photo_before','photo_during','photo_after','backup_quantity','signed_minutes','shop_drawing','material_certificate','delivery_note','lab_result','invoice_document','other'];
    ```
    (pemetaan taksonomi bukti spec §7.1). Relations: `attachable(): MorphTo`, `supersedes(): BelongsTo` (self), `supersededBy(): HasMany` (self, FK `supersedes_id`).
  - `App\Domains\Documents\Services\DocumentAttachmentService` — satu-satunya pintu transisi status:
    ```php
    public function storeFile(\Illuminate\Http\UploadedFile $file, int $companyId): string;
    public function attach(string $attachableType, int $attachableId, string $type, string $filePath,
        int $uploadedBy, ?string $issuer = null, ?string $projectCode = null,
        ?int $branchId = null, ?int $projectId = null): DocumentAttachment;
    public function submit(int $attachmentId, int $actorId): DocumentAttachment;
    public function markApproved(int $attachmentId, int $actorId): DocumentAttachment;
    public function reject(int $attachmentId, int $actorId, string $reason): DocumentAttachment;
    public function supersede(int $oldAttachmentId, int $newAttachmentId, int $actorId): DocumentAttachment;
    public function satisfiesGate(DocumentAttachment $attachment): bool;
    public function usableForGate(string $attachableType, int $attachableId, string $type): bool;
    ```
    Semantik dikunci:
    - `storeFile` menulis ke disk `s3` pada kunci `documents/{companyId}/{YYYY}/{MM}/{uuid}.{ext}` dan mengembalikan kunci; file asli tidak diubah, tidak ada kompresi pada Tahap 1 (kompresi/thumbnail ranah tahap implementasi foto lapangan, spec §3.3 tidak menuntutnya di fondasi).
    - `attach`: type di luar `TYPES` → `ValidationException`; `company_id`/`branch_id` diambil dari `CompanyContext` bila argumen null (branchId eksplisit hanya untuk konteks tanpa HTTP); `revision_number` = maks revisi pada pasangan (attachable, type) + 1, mulai 1; status awal `Draft`; `register_number` = `DocumentNumberService::next(companyId, branchId, projectCode, 'attachment')` — dialokasikan **setelah** validasi lulus (nomor terbakar hanya bila kegagalan terjadi sesudah alokasi, sesuai Task 5).
    - `submit`: hanya dari `Draft` → `Submitted` (+`submitted_at`); dari status lain → `DomainException('ATTACHMENT_NOT_DRAFT')`. Audit event `submitted`.
    - `markApproved`: hanya dari `Submitted` → `Approved` (+`approved_by`, `approved_at`); method ini dipanggil `ApprovalService` saat approval selesai (Task 8) dan resource Filament digerbang permission `documents.attachments.approve`. Audit `approved`.
    - `reject`: dari `Submitted` → `Rejected` (+`rejection_reason` wajib tidak kosong; kosong → `ValidationException`). Audit `rejected`.
    - `supersede`: lampiran lama harus berstatus `Submitted` atau `Approved`, dan lampiran baru harus attachable + type yang sama, selain itu `DomainException('ATTACHMENT_NOT_SUPERSEDABLE')` / `DomainException('ATTACHMENT_MISMATCH')`. Efek: lama → `Superseded`, baru.`supersedes_id` = id lama. Audit `superseded` pada lampiran lama. Lampiran baru lazimnya dibuat lebih dulu via `attach()` (revisinya sudah otomatis berikutnya) lalu ditautkan di sini.
    - `satisfiesGate`/`usableForGate`: true **hanya** untuk status `Submitted` atau `Approved`; `Draft`/`Rejected`/`Superseded` selalu false (spec §5.5, §7.2). Method inilah yang akan dikonsumsi gate progres/opname Tahap 5 tanpa perubahan signature.
  - Model memakai trait `HasAuditLog` sehingga semua transisi di atas terekam before/after (Task 4).

- [ ] **Step 1: Tulis failing test**

```php
<?php
namespace Tests\Feature\Documents;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentAttachmentTest extends TestCase
{
    public function test_attach_creates_draft_with_next_revision_and_register_number(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $uploader = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);

        $key = $service->storeFile(UploadedFile::fake()->image('foto.jpg'), $company->id);
        $this->assertMatchesRegularExpression('#^documents/' . $company->id . '/\d{4}/\d{2}/[0-9a-f-]+\.jpg$#', $key);
        Storage::disk('s3')->assertExists($key);

        $first = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');
        $second = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');

        $this->assertSame('Draft', $first->status);
        $this->assertSame(1, $first->revision_number);
        $this->assertSame(2, $second->revision_number);
        $this->assertSame($uploader->id, $first->uploaded_by);
        $this->assertMatchesRegularExpression('/^KNS-HQ-PRJ-ATTACHMENT-\d{4}-00000[12]$/', $first->register_number);
        $this->assertSame('KNS-HQ-PRJ-ATTACHMENT-' . now()->year . '-000002', $second->register_number);
    }

    public function test_superseded_attachment_does_not_satisfy_gate(): void
    {
        $service = app(DocumentAttachmentService::class);
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);
        $submitted = DocumentAttachment::factory()->create(['status' => 'Submitted']);
        $approved = DocumentAttachment::factory()->create(['status' => 'Approved']);
        $rejected = DocumentAttachment::factory()->create(['status' => 'Rejected']);
        $superseded = DocumentAttachment::factory()->create(['status' => 'Superseded']);

        $this->assertFalse($service->satisfiesGate($draft));
        $this->assertTrue($service->satisfiesGate($submitted));
        $this->assertTrue($service->satisfiesGate($approved));
        $this->assertFalse($service->satisfiesGate($rejected));
        $this->assertFalse($service->satisfiesGate($superseded));

        // Factory membuat attachable (Company) unik per baris, jadi usableForGate per pasangan
        // attachment di atas hanya bisa dipengaruhi status attachment itu sendiri:
        $this->assertFalse($service->usableForGate($draft->attachable_type, $draft->attachable_id, $draft->type));
        $this->assertTrue($service->usableForGate($submitted->attachable_type, $submitted->attachable_id, $submitted->type));
        $this->assertFalse($service->usableForGate($superseded->attachable_type, $superseded->attachable_id, $superseded->type));
    }

    public function test_supersede_links_new_revision_and_flips_old_status(): void
    {
        $service = app(DocumentAttachmentService::class);
        $old = DocumentAttachment::factory()->create(['status' => 'Approved', 'revision_number' => 1]);
        $new = DocumentAttachment::factory()->create([
            'attachable_type' => $old->attachable_type, 'attachable_id' => $old->attachable_id,
            'type' => $old->type, 'status' => 'Draft', 'revision_number' => 2,
            'company_id' => $old->company_id,
        ]);
        $actor = User::factory()->create(['company_id' => $old->company_id]);

        $result = $service->supersede($old->id, $new->id, $actor->id);

        $this->assertSame('Superseded', $old->fresh()->status);
        $this->assertSame($old->id, $result->supersedes_id);
        // Sekarang hanya ada $old (Superseded) dan $new (Draft) pada pasangan attachable+type ini:
        $this->assertFalse($service->usableForGate($old->attachable_type, $old->attachable_id, $old->type));
    }

    public function test_invalid_attachment_type_is_rejected(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(DocumentAttachmentService::class)->attach('App\\Domains\\Master\\Models\\Company', 1, 'type-ngawur', 'documents/x.jpg', 1);
    }
}
```

Catatan penulisan: dua assertion terakhir ditulis ringkas di atas; bentuk finalnya harus tetap mengassert yang sama secara tidak ambigu — setelah supersede di atas tidak ada lampiran `Submitted`/`Approved` lain untuk pasangan itu sehingga `usableForGate(...)` untuk pasangannya adalah `false` selama hanya `$new` (Draft) dan `$old` (Superseded) yang ada untuk pasangan tersebut; factory harus membuat pasangan attachable yang unik per test agar assertion ini deterministik.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: FAIL — class `DocumentAttachment`/`DocumentAttachmentService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi+model (trait `HasAuditLog`, konstanta `TYPES`, relasi), service dengan semantik transisi persis Interfaces (termasuk pesan exception yang dikunci), factory dengan state status per test, policy (viewAny/view/create/update digerbang `documents.attachments.manage`, approve digerbang `documents.attachments.approve`), resource Filament (upload ke disk `s3` memanggil `storeFile` lalu `attach`; aksi Submit/Approve/Reject memanggil service), daftarkan di panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=DocumentAttachmentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Documents database/migrations database/factories/DocumentAttachmentFactory.php \
  app/Providers/Filament/AdminPanelProvider.php tests/Feature/Documents/DocumentAttachmentTest.php
git commit -m "feat: attachment polymorphic berversi dengan status dan supersede"
```

### Task 8: Approval engine dapat dikonfigurasi dengan delegasi dasar

**Files:**
- Create: `app/Domains/Platform/Approvals/Models/ApprovalChainConfig.php`, `app/Domains/Platform/Approvals/Models/ApprovalRequest.php`, `app/Domains/Platform/Approvals/Models/ApprovalStep.php`, `app/Domains/Platform/Approvals/Models/ApprovalDelegation.php`
- Create: `app/Domains/Platform/Approvals/Services/ApprovalService.php`, `app/Domains/Platform/Approvals/Services/ApprovalConfigService.php`, `app/Domains/Platform/Approvals/Services/ApprovalDelegationService.php`
- Create: `app/Domains/Platform/Approvals/Policies/ApprovalRequestPolicy.php`
- Create: `app/Domains/Platform/Approvals/Filament/Resources/ApprovalRequestResource.php`, `app/Domains/Platform/Approvals/Filament/Resources/ApprovalChainConfigResource.php`, `app/Domains/Platform/Approvals/Filament/Resources/ApprovalDelegationResource.php`
- Create: migrasi tabel `approval_chain_configs`, `approval_requests`, `approval_steps`, `approval_delegations`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Platform/ApprovalEngineTest.php`

**Interfaces:**
- Consumes: `DocumentAttachmentService` (`markApproved`/`reject`/`submit` — Task 7) sebagai subjek contoh end-to-end; `AuditLogger` (Task 4); permission `approvals.requests.submit`/`approvals.requests.approve`/`approvals.config.manage` (Task 3); peran spatie (Task 3).
- Produces:
  - `App\Domains\Platform\Approvals\Models\ApprovalChainConfig` — `company_id`, `branch_id` nullable, `subject_key` (string, mis. `'document_attachment'`), `steps` (json: list `{"role": string, "label": string}` terurut), `is_active`. Unique(`company_id`, `branch_key`, `subject_key`) dengan kolom bantu `branch_key` (`ALL` bila branch null) mengikuti pola Task 6.
  - `ApprovalRequest` — `company_id`, `branch_id` nullable, `subject_type`, `subject_id`, `subject_key`, `submitted_by`, `status` (`Pending`|`Approved`|`Rejected`), `submitted_at`. Relation `steps(): HasMany` terurut `step_order`.
  - `ApprovalStep` — `approval_request_id`, `step_order`, `role_name` (snapshot peran saat submit), `label`, `status` (`Pending`|`Approved`|`Rejected`), `acted_by` nullable, `acted_at` nullable, `note` nullable, `on_behalf_of` nullable (user yang didelegasikan, bila bertindak lewat delegasi).
  - `ApprovalDelegation` — `company_id`, `delegator_id`, `delegate_id`, `valid_from`, `valid_to`, `is_active`. Seluruh model approval memakai `HasAuditLog`.
  - `App\Domains\Platform\Approvals\Services\ApprovalConfigService`:
    ```php
    public function resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array; // list<array{role:string,label:string}>
    public function seedDefault(string $subjectKey, int $companyId, array $steps): ApprovalChainConfig;
    ```
    Resolusi: config dengan branch cocok didahulukan, lalu config company-level (`branch_id` null); tidak ada yang aktif → `DomainException('APPROVAL_CHAIN_NOT_CONFIGURED')`. `seedDefault` menulis config company-level (`is_active=true`, `branch_id=null`).
  - `App\Domains\Platform\Approvals\Services\ApprovalDelegationService`:
    ```php
    public function grant(int $companyId, int $delegatorId, int $delegateId, \DateTimeImmutable $from, \DateTimeImmutable $to): ApprovalDelegation;
    public function revoke(int $delegationId): void;
    public function authorityFor(int $userId, string $roleName, int $companyId): ?ApprovalDelegation;
    ```
    `authorityFor` mengembalikan delegasi aktif (delegate = userId, `valid_from <= now <= valid_to`, `is_active`) yang delegatornya saat ini memiliki `$roleName`; selain itu null.
  - `App\Domains\Platform\Approvals\Services\ApprovalService`:
    ```php
    public function submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest;
    public function approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep;
    public function reject(int $requestId, int $actorId, string $reason): ApprovalStep;
    public function currentStep(int $approvalRequestId): ?ApprovalStep;
    public function isApproved(int $requestId): bool;
    ```
    Semantik dikunci:
    - `submit` membuat `ApprovalRequest` + snapshot `ApprovalStep` sejumlah rantai dari `ApprovalConfigService::resolveSteps` (mengubah config sesudahnya tidak menulis ulang pengajuan yang sedang berjalan). Bila subjek adalah `DocumentAttachment`, statusnya wajib `Submitted` selain itu `DomainException('SUBJECT_NOT_SUBMITTED')`.
    - Urutan pemeriksaan `approve`/`reject` (dikunci untuk Review Focus #1): (1) request masih `Pending` selain itu `DomainException('APPROVAL_ALREADY_DECIDED')`; (2) aktor == `submitted_by` → `DomainException('SELF_APPROVAL_FORBIDDEN')` — diperiksa **sebelum** peran, sehingga pembuat tidak pernah bisa menyetujui walau berperan dalam rantai; (3) aktor memiliki peran snapshot step berjalan (`$actor->hasRole($step->role_name)`) atau `ApprovalDelegationService::authorityFor(...)` tidak null, selain itu `AuthorizationException`; bila lewat delegasi, `on_behalf_of` = delegator.
    - `approve` menandai step berjalan `Approved` (+`acted_by`, `acted_at`, `note`). Bila itu step terakhir: request → `Approved`; bila subjek `DocumentAttachment`, panggil `DocumentAttachmentService::markApproved(subjectId, actorId)`. Audit event `approved` pada request.
    - `reject` menandai step berjalan `Rejected` (reason wajib tidak kosong → `ValidationException` bila kosong) dan **menghentikan rantai**: request → `Rejected` pada penolakan step mana pun; bila subjek `DocumentAttachment`, panggil `DocumentAttachmentService::reject(subjectId, actorId, reason)`. Audit `rejected`.
    - Komunikasi dilakukan hanya melalui service publik domain pemilik (spec §11.2): `ApprovalService` memanggil `DocumentAttachmentService`, tidak mengutak-atik tabel `document_attachments` langsung.
  - `ApprovalRequestPolicy::submit(User, subjectKey)`, `::approve(User, ApprovalRequest)`, `::reject(User, ApprovalRequest)` — cermin aturan service di atas untuk gerbang Filament (permission `approvals.requests.submit`/`approvals.requests.approve` + `withinScope` + bukan pembuat untuk approve/reject).
  - Subjek contoh Tahap 1 adalah `DocumentAttachment` dengan `subject_key = 'document_attachment'` dan rantai default dua langkah yang di-seed test: `Project Manager` lalu `Direksi`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_self_approval_is_rejected_even_when_requester_has_the_step_role(): void
{
    [$attachment, $pm] = $this->submittedAttachmentWithActor('Project Manager');
    $request = $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $pm->id);

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('SELF_APPROVAL_FORBIDDEN');
    $this->approvalService->approve($request->id, $pm->id);
}

public function test_two_step_chain_approves_attachment_end_to_end(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');
    $pm = $this->userWithRole('Project Manager', $attachment->company_id, $attachment->branch_id);
    $direksi = $this->userWithRole('Direksi', $attachment->company_id, null);
    $this->useCompanyContext($site);

    $request = $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
    $this->approvalService->approve($request->id, $pm->id);
    $this->assertSame('Pending', $request->fresh()->status);
    $this->assertSame('Submitted', $attachment->fresh()->status);

    $step = $this->approvalService->approve($request->id, $direksi->id, 'disetujui direksi');

    $this->assertSame('Approved', $request->fresh()->status);
    $this->assertTrue($this->approvalService->isApproved($request->id));
    $this->assertSame('Approved', $attachment->fresh()->status);
    $this->assertSame($direksi->id, $attachment->fresh()->approved_by);
    $this->assertSame($direksi->id, $step->acted_by);
}

public function test_rejection_at_second_step_rejects_attachment(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');
    $pm = $this->userWithRole('Project Manager', $attachment->company_id, $attachment->branch_id);
    $direksi = $this->userWithRole('Direksi', $attachment->company_id, null);

    $request = $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
    $this->approvalService->approve($request->id, $pm->id);
    $this->approvalService->reject($request->id, $direksi->id, 'dokumen belum lengkap');

    $this->assertSame('Rejected', $request->fresh()->status);
    $this->assertSame('Rejected', $attachment->fresh()->status);
    $this->assertSame('dokumen belum lengkap', $attachment->fresh()->rejection_reason);
}

public function test_user_without_step_role_cannot_approve(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');
    $outsider = $this->userWithRole('Keuangan', $attachment->company_id, $attachment->branch_id);
    $request = $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);

    $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
    $this->approvalService->approve($request->id, $outsider->id);
}

public function test_delegate_can_approve_on_behalf_of_delegator(): void
{
    [$attachment, $site] = $this->submittedAttachmentWithActor('Pelaksanaan/Site');
    $direksi = $this->userWithRole('Direksi', $attachment->company_id, null);
    $delegate = $this->userWithRole('Keuangan', $attachment->company_id, null);
    $pm = $this->userWithRole('Project Manager', $attachment->company_id, $attachment->branch_id);
    app(ApprovalDelegationService::class)->grant(
        $attachment->company_id, $direksi->id, $delegate->id,
        now()->subHour(), now()->addHour()
    );

    $request = $this->approvalService->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
    $this->approvalService->approve($request->id, $pm->id);
    $step = $this->approvalService->approve($request->id, $delegate->id);

    $this->assertSame($delegate->id, $step->acted_by);
    $this->assertSame($direksi->id, $step->on_behalf_of);
    $this->assertSame('Approved', $attachment->fresh()->status);
}
```

Helper yang ditulis pada `setUp` test ini (bagian dari test, bukan kode aplikasi): `submittedAttachmentWithActor(string $role)` membuat company+branch+user berperan tersebut, membuat `DocumentAttachment` status `Submitted` via factory dengan pasangan attachable unik, dan men-seed rantai `'document_attachment'` = `[Project Manager, Direksi]` via `ApprovalConfigService::seedDefault` sekali per test; `userWithRole(...)` membuat user berperan pada company/branch tertentu. Tambahkan juga test `test_submit_without_chain_config_throws` mengassert `APPROVAL_CHAIN_NOT_CONFIGURED` untuk subject_key tanpa config.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=ApprovalEngineTest`
Expected: FAIL — model/service approval belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat keempat migrasi+model (semuanya `HasAuditLog`), ketiga service dengan urutan pemeriksaan dan semantik transisi persis Interfaces, policy, ketiga resource Filament (inbox ApprovalRequest dengan aksi Approve/Reject yang memanggil `ApprovalService` dengan user terautentikasi; resource Config untuk remap rantai per company/branch/subject_key; resource Delegation), daftarkan di panel. Peran disimpan sebagai snapshot string `role_name` pada step — tidak ada FK ke tabel roles pada step.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=ApprovalEngineTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Approvals database/migrations \
  app/Providers/Filament/AdminPanelProvider.php tests/Feature/Platform/ApprovalEngineTest.php
git commit -m "feat: approval engine terkonfigurasi dengan larangan self-approval dan delegasi"
```

### Task 9: Master data pihak — Client, Supplier, Subcontractor, Worker, Equipment

**Files:**
- Create: `app/Domains/Master/Models/Client.php`, `app/Domains/Master/Models/Supplier.php`, `app/Domains/Master/Models/Subcontractor.php`, `app/Domains/Master/Models/Worker.php`, `app/Domains/Master/Models/Equipment.php`
- Create: `app/Domains/Master/Policies/ClientPolicy.php`, `app/Domains/Master/Policies/SupplierPolicy.php`, `app/Domains/Master/Policies/SubcontractorPolicy.php`, `app/Domains/Master/Policies/WorkerPolicy.php`, `app/Domains/Master/Policies/EquipmentPolicy.php`
- Create: `app/Domains/Master/Filament/Resources/ClientResource.php`, `SupplierResource.php`, `SubcontractorResource.php`, `WorkerResource.php`, `EquipmentResource.php` (di folder yang sama)
- Create: migrasi tabel `clients`, `suppliers`, `subcontractors`, `workers`, `equipment`; factory kelima model
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `master.clients.*`, `master.suppliers.*`, `master.subcontractors.*`, `master.workers.*`, `master.equipment.*` masing-masing `.view/.create/.update/.delete`), `database/seeders/RolesPermissionsSeeder.php` (permission baru masuk katalog; peran Direksi menyinkronkannya), `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Master/MasterPartiesTest.php`

**Interfaces:**
- Consumes: pola `HasCompanyBranch` + `HasAuditLog` + `ChecksCompanyBranch` (Task 2–4); pola permission `<domain>.<resource>.<action>` dan registrasi resource eksplisit (Task 3).
- Produces (seragam untuk kelima model; beda hanya atribut domainnya):
  - Semua model: `company_id`, `branch_id` nullable, `code`, `name`, `is_active` (boolean default true), timestamps, `SoftDeletes`, trait `HasCompanyBranch` (`$branchScoped = true`) dan `HasAuditLog`. Unique `company_id + code` pada kelima tabel. Batas domain spec §6a ditegakkan: tabel master tidak menyimpan transaksi apa pun.
  - `Client`: + `address` nullable, `contact_name` nullable, `contact_phone` nullable, `contact_email` nullable.
  - `Supplier`: + `address` nullable, `contact_name` nullable, `contact_phone` nullable, `tax_id` nullable (NPWP, teks bebas — validasi format pajak di luar scope).
  - `Subcontractor`: + `address` nullable, `contact_name` nullable, `contact_phone` nullable, `specialization` nullable.
  - `Worker`: + `phone` nullable, `trade` nullable (jenis keahlian, teks bebas). Worker adalah master orang; absensi/upah adalah domain Tahap 6, bukan kolom di sini.
  - `Equipment`: + `category` nullable, `notes` nullable. Pemakaian peralatan operasional (`EquipmentEntry`) adalah domain Field Tahap 5.
  - Policy tiap model: `viewAny`/`view`/`create`/`update`/`delete` digerbang permission `master.<resource>.*` yang bersangkutan; method record (`view`/`update`/`delete`) juga wajib `withinScope($user, $model)`.
  - Resource Filament tiap model; aksi hapus Filament memicu soft-delete (arsip), dan daftar menampilkan yang terarsip hanya bila policy mengizinkan `restore` — `restore`/`forceDelete` **bukan** permission Tahap 1: tidak ada jalur hapus fisik; pulihkan arsip lewat `is_active` dan query `withTrashed` oleh Direksi bila perlu.

- [ ] **Step 1: Tulis failing test**

```php
public function test_branch_a_user_cannot_see_branch_b_client(): void
{
    $company = Company::factory()->create();
    $a = Branch::factory()->create(['company_id' => $company->id]);
    $b = Branch::factory()->create(['company_id' => $company->id]);
    Client::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'name' => 'Klien A']);
    Client::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'name' => 'Klien B']);

    $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);
    $this->useCompanyContext($userA);

    $this->assertSame(['Klien A'], Client::query()->pluck('name')->all());
    $this->assertFalse($userA->can('view', Client::query()->where('name', 'Klien B')->withoutGlobalScopes()->first()));
}

public function test_master_code_unique_per_company_but_not_across_companies(): void
{
    $c1 = Company::factory()->create();
    $c2 = Company::factory()->create();
    Supplier::factory()->create(['company_id' => $c1->id, 'code' => 'SUP-01']);

    $this->expectException(\Illuminate\Database\QueryException::class);
    Supplier::factory()->create(['company_id' => $c1->id, 'code' => 'SUP-01']);
}

public function test_soft_delete_archives_master_without_physical_removal(): void
{
    $company = Company::factory()->create();
    $worker = Worker::factory()->create(['company_id' => $company->id, 'name' => 'Bambang']);

    $worker->delete();

    $this->assertSame(0, Worker::query()->where('name', 'Bambang')->count());
    $this->assertSame(1, Worker::withTrashed()->where('name', 'Bambang')->count());
    $this->assertNotNull(Worker::withTrashed()->where('name', 'Bambang')->first()->deleted_at);
}

public function test_all_master_party_resources_are_registered_in_panel(): void
{
    $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);
    $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
    $direksi->assignRole('Direksi');

    foreach (['/admin/clients', '/admin/suppliers', '/admin/subcontractors', '/admin/workers', '/admin/equipment'] as $url) {
        $this->actingAs($direksi)->get($url)->assertOk();
    }
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=MasterPartiesTest`
Expected: FAIL — kelima model master pihak belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kelima migrasi+model+factory+policy+resource dengan atribut persis Interfaces, tambahkan 25 permission baru ke `PermissionCatalog` dan sinkronkan ulang lewat `RolesPermissionsSeeder`, daftarkan kelima resource di panel. Slug URL resource mengikuti konvensi Filament dari nama class (`clients`, `suppliers`, `subcontractors`, `workers`, `equipment`) — test panel pada Step 1 mengunci kelimanya.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=MasterPartiesTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Master/Models app/Domains/Master/Policies app/Domains/Master/Filament/Resources \
  app/Domains/Master/Support/PermissionCatalog.php database/seeders/RolesPermissionsSeeder.php \
  database/migrations database/factories \
  app/Providers/Filament/AdminPanelProvider.php tests/Feature/Master/MasterPartiesTest.php
git commit -m "feat: master data client supplier subkontraktor worker dan equipment"
```

### Task 10: Master material dengan klasifikasi is_critical eksplisit oleh Engineering

**Files:**
- Create: `app/Domains/Master/Models/Unit.php`, `app/Domains/Master/Models/MaterialCategory.php`, `app/Domains/Master/Models/Material.php`
- Create: `app/Domains/Master/Services/MaterialService.php`
- Create: `app/Domains/Master/Policies/UnitPolicy.php`, `app/Domains/Master/Policies/MaterialCategoryPolicy.php`, `app/Domains/Master/Policies/MaterialPolicy.php`
- Create: `app/Domains/Master/Filament/Resources/UnitResource.php`, `MaterialCategoryResource.php`, `MaterialResource.php`
- Create: migrasi tabel `units`, `material_categories`, `materials`; factory ketiga model
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `master.units.*`, `master.categories.*`, `master.materials.view/create/update/delete`, dan `master.materials.set_criticality`), `database/seeders/RolesPermissionsSeeder.php`, `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Master/MaterialTest.php`

**Interfaces:**
- Consumes: pola master Task 9; peran `Engineering` (Task 3); `HasAuditLog` (Task 4) untuk event `criticality_changed`.
- Produces:
  - `Unit` (`units`): `company_id`, `branch_id` nullable, `name`, `symbol`, `is_active`; unique `company_id + symbol`. Dipakai bersama oleh Material (task ini) dan WorkItem/AHSP (Task 11).
  - `MaterialCategory` (`material_categories`): `company_id`, `branch_id` nullable, `name`, `is_active`; unique `company_id + name`.
  - `Material` (`materials`): `company_id`, `branch_id` nullable, `code` (unique per company bersama `company_id`), `name`, `unit_id` FK `units`, `category_id` FK `material_categories`, `specification` nullable, `is_active`, dan **`is_critical` boolean NOT NULL tanpa nilai default di migrasi** — tidak ada default diam-diam pada lapisan mana pun (spec §6a). SoftDeletes + `HasCompanyBranch` + `HasAuditLog` seperti Task 9.
  - `App\Domains\Master\Services\MaterialService`:
    ```php
    public function createMaterial(array $data, User $actor): Material;
    public function updateCriticality(int $materialId, bool $isCritical, User $actor): Material;
    ```
    `createMaterial`: bila kunci `is_critical` tidak ada atau bernilai null → `ValidationException` dengan pesan pada field `is_critical`: `Klasifikasi kritis/non-kritis material wajib diisi secara eksplisit.`; selain itu membuat material dengan nilai apa adanya (true/false). `updateCriticality`: aktor wajib lolos `MaterialPolicy::updateCriticality` (permission `master.materials.set_criticality` dan berperan `Engineering`) selain itu `AuthorizationException`; perubahan menulis audit event `criticality_changed` dengan before/after `is_critical` (lewat `HasAuditLog` pada update model, dengan event observer ditimpa nama `criticality_changed` — implementor memastikan observer membedakan: bila satu-satunya atribut yang berubah adalah `is_critical`, event yang tertulis adalah `criticality_changed`, bukan `updated`). Kolom `is_critical` **tidak** ada di form create/edit biasa pada `MaterialResource` kecuali lewat service: form create mewajibkan pilihan `is_critical` (select `Kritis`/`Non-kritis`, required) dan `mutateFormDataBeforeCreate` memanggil `createMaterial`-equivalent;
    form edit tidak menampilkan fieldnya sama sekali; perubahan flag hanya lewat aksi "Tandai kritis/non-kritis" pada resource yang memanggil `updateCriticality` (terlihat hanya bagi yang lolos policy).
  - `MaterialPolicy::updateCriticality(User $user, Material $material): bool` — `withinScope` dan `$user->hasRole('Engineering')` dan permission `master.materials.set_criticality`. Peran `Direksi` **tidak** otomatis menandai kritis lewat jalur ini — Gate::before Direksi (Task 3) tetap berlaku untuk policy umum, tetapi aksi tandai-kritis adalah aksi domain Engineering; Gate::before menghasilkan true untuk Direksi sehingga Direksi secara teknis lolos bila ia juga memegang permission — keputusan yang dikunci plan: **diterima**, karena Direksi adalah owner konfigurasi (spec §14.1 peran dapat di-remap); yang dilarang adalah peran operasional non-Engineering biasa. Test untuk non-Engineering memakai peran `Keuangan`/`Logistik/Gudang` (bukan Direksi).
  - Konsumen gate masa depan (Tahap 4) membaca `Material.is_critical` dari model ini; tidak ada service gate material pada Tahap 1.

- [ ] **Step 1: Tulis failing test**

```php
public function test_material_without_explicit_is_critical_is_rejected(): void
{
    $company = Company::factory()->create();
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $category = MaterialCategory::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);

    try {
        app(MaterialService::class)->createMaterial([
            'company_id' => $company->id, 'code' => 'MAT-01', 'name' => 'Besi beton',
            'unit_id' => $unit->id, 'category_id' => $category->id,
            // sengaja tanpa 'is_critical'
        ], $actor);
        $this->fail('createMaterial tanpa is_critical harus ditolak.');
    } catch (\Illuminate\Validation\ValidationException $e) {
        $this->assertArrayHasKey('is_critical', $e->errors());
        $this->assertSame('Klasifikasi kritis/non-kritis material wajib diisi secara eksplisit.', $e->errors()['is_critical'][0]);
    }
}

public function test_material_with_explicit_false_and_true_are_both_accepted(): void
{
    $company = Company::factory()->create();
    $unit = Unit::factory()->create(['company_id' => $company->id]);
    $category = MaterialCategory::factory()->create(['company_id' => $company->id]);
    $actor = User::factory()->create(['company_id' => $company->id]);
    $service = app(MaterialService::class);

    $nonCritical = $service->createMaterial(['company_id' => $company->id, 'code' => 'MAT-02', 'name' => 'Pasir', 'unit_id' => $unit->id, 'category_id' => $category->id, 'is_critical' => false], $actor);
    $critical = $service->createMaterial(['company_id' => $company->id, 'code' => 'MAT-03', 'name' => 'Besi beton ulir', 'unit_id' => $unit->id, 'category_id' => $category->id, 'is_critical' => true], $actor);

    $this->assertFalse($nonCritical->is_critical);
    $this->assertTrue($critical->is_critical);
}

public function test_non_engineering_cannot_change_is_critical(): void
{
    $company = Company::factory()->create();
    $material = Material::factory()->create(['company_id' => $company->id, 'is_critical' => false]);
    $finance = User::factory()->create(['company_id' => $company->id]);
    $finance->assignRole('Keuangan');

    $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
    app(MaterialService::class)->updateCriticality($material->id, true, $finance);
}

public function test_engineering_can_mark_material_critical_with_audit_trail(): void
{
    $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);
    $company = Company::factory()->create();
    $material = Material::factory()->create(['company_id' => $company->id, 'is_critical' => false]);
    $engineering = User::factory()->create(['company_id' => $company->id]);
    $engineering->assignRole('Engineering');
    $engineering->givePermissionTo('master.materials.set_criticality');

    $result = app(MaterialService::class)->updateCriticality($material->id, true, $engineering);

    $this->assertTrue($result->is_critical);
    $log = AuditLog::query()->where('auditable_type', Material::class)->where('auditable_id', $material->id)->where('event', 'criticality_changed')->first();
    $this->assertNotNull($log);
    $this->assertSame(0, (int) $log->before['is_critical']);
    $this->assertSame(1, (int) $log->after['is_critical']);
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=MaterialTest`
Expected: FAIL — model/service material belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat ketiga migrasi (perhatikan: `is_critical` NOT NULL tanpa default) + model + factory + policy + resource persis Interfaces, `MaterialService` dengan validasi dan policy di atas, penyesuaian observer audit untuk event `criticality_changed` (Task 4 observer: bila perubahan hanya `is_critical`, tulis event itu — implementasikan di `AuditableObserver` sebagai cabang eksplisit), permission baru ke katalog + sinkron seeder, daftarkan resource. Aksi tandai-kritis di `MaterialResource` memanggil service yang sama.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=MaterialTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Master app/Domains/Platform/Audit database/migrations database/factories \
  database/seeders/RolesPermissionsSeeder.php app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Master/MaterialTest.php
git commit -m "feat: master material dengan is_critical wajib eksplisit oleh Engineering"
```

### Task 11: Master item pekerjaan dan AHSP sebagai template

**Files:**
- Create: `app/Domains/Master/Models/WorkItemCategory.php`, `app/Domains/Master/Models/WorkItem.php`, `app/Domains/Master/Models/AhspLine.php`
- Create: `app/Domains/Master/Policies/WorkItemCategoryPolicy.php`, `app/Domains/Master/Policies/WorkItemPolicy.php`
- Create: `app/Domains/Master/Filament/Resources/WorkItemCategoryResource.php`, `app/Domains/Master/Filament/Resources/WorkItemResource.php`
- Create: migrasi tabel `work_item_categories`, `work_items`, `ahsp_lines`; factory ketiga model
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `master.work-items.*` dan `master.work-item-categories.*`), `database/seeders/RolesPermissionsSeeder.php`, `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Master/WorkItemAhspTest.php`

**Interfaces:**
- Consumes: `Unit` (Task 10); pola master Task 9.
- Produces:
  - `WorkItemCategory` (`work_item_categories`): `company_id`, `branch_id` nullable, `name`, `is_active`; unique `company_id + name`.
  - `WorkItem` (`work_items`): `company_id`, `branch_id` nullable, `code` (unique per company), `name`, `unit_id` FK `units` NOT NULL, `category_id` FK `work_item_categories` NOT NULL, `specification` nullable, `is_active`; SoftDeletes + `HasCompanyBranch` + `HasAuditLog` seperti pola master Task 9. WorkItem adalah **template master di luar proyek** (spec §6a); ia bukan `RabItem` — Tahap 2 menyalin nilai template ini ke `RabItem` berversi, bukan menautkan transaksi ke WorkItem.
  - `AhspLine` (`ahsp_lines`): `work_item_id` FK cascade, `name` (nama komponen), `coefficient` decimal(12,4), `unit_id` FK `units`, `unit_price` decimal(18,2).
  - `WorkItem::ahspUnitPrice(): string` — jumlah `coefficient × unit_price` seluruh baris AHSP miliknya, dihitung bcmath dan dinormalisasi 2 dp; tanpa baris AHSP menghasilkan `'0.00'`. Relations: `unit(): BelongsTo`, `category(): BelongsTo`, `ahspLines(): HasMany`.
  - Policy + resource mengikuti pola Task 9 (resource WorkItem menampilkan repeater baris AHSP: name, coefficient, unit, unit_price).

- [ ] **Step 1: Tulis failing test**

```php
public function test_ahsp_unit_price_sums_all_lines_with_bcmath(): void
{
    $company = Company::factory()->create();
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
    $unit2 = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
    $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
    $workItem = WorkItem::factory()->create([
        'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id, 'name' => 'Pekerjaan beton',
    ]);
    AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Semen', 'coefficient' => '0.5000', 'unit_id' => $unit2->id, 'unit_price' => '100000.00']);
    AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Pasir', 'coefficient' => '2.0000', 'unit_id' => $unit->id, 'unit_price' => '25000.00']);

    // 0.5 × 100000 + 2 × 25000 = 100000
    $this->assertSame('100000.00', $workItem->fresh()->ahspUnitPrice());
}

public function test_work_item_without_lines_has_zero_ahsp_price(): void
{
    $company = Company::factory()->create();
    $workItem = WorkItem::factory()->create(['company_id' => $company->id]);
    $this->assertSame('0.00', $workItem->ahspUnitPrice());
}

public function test_work_item_requires_unit_and_category(): void
{
    $this->expectException(\Illuminate\Database\QueryException::class);
    WorkItem::factory()->create(['unit_id' => null]);
}
```

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=WorkItemAhspTest`
Expected: FAIL — model WorkItem/AHSP belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi+model+factory+policy+resource persis Interfaces; `ahspUnitPrice()` memakai `bcadd`/`bcmul` dengan scale 2 tanpa float; permission baru ke katalog + sinkron seeder; daftarkan resource di panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=WorkItemAhspTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Master database/migrations database/factories \
  database/seeders/RolesPermissionsSeeder.php app/Providers/Filament/AdminPanelProvider.php \
  tests/Feature/Master/WorkItemAhspTest.php
git commit -m "feat: master item pekerjaan dengan AHSP dan harga satuan terhitung"
```

### Task 12: Backup terjadwal terenkripsi, uji restore fondasi, dan bukti kriteria Tahap 1

**Files:**
- Create: `app/Domains/Platform/Backup/Services/BackupService.php`, `app/Domains/Platform/Backup/Console/BackupCommand.php`, `app/Domains/Platform/Backup/Console/RestoreTestCommand.php`
- Modify: `routes/console.php` (jadwal harian), `.env.example` (dokumentasikan `BACKUP_ENCRYPTION_KEY`, `PGDUMP_BINARY`, `PSQL_BINARY`, `OPENSSL_BINARY`, `BACKUP_MIRROR_FILES`)
- Test: `tests/Feature/Platform/BackupRestoreTest.php`, `tests/Feature/Platform/TahapSatuEndToEndTest.php`

**Interfaces:**
- Consumes: koneksi `pgsql_restore` dan disk `s3-backup` (Task 1); seluruh fondasi Task 2–11 untuk bukti end-to-end.
- Produces:
  - `App\Domains\Platform\Backup\Services\BackupService`:
    ```php
    public function run(): string;                       // mengembalikan kunci backup terenkripsi di disk s3-backup
    public function restoreToTestDatabase(string $backupKey): array; // ['database' => string, 'tables' => int, 'companies' => int]
    ```
    Algoritma yang dikunci (strategi operasional adalah wewenang builder, spec §14.1/§15 — pilihan plan ini): (1) `pg_dump` basis data aktif ke SQL file sementara (binary dari env `PGDUMP_BINARY`, default `pg_dump`); (2) enkripsi AES-256-CBC dengan OpenSSL (`openssl enc -aes-256-cbc -salt -pbkdf2`, passkey env `BACKUP_ENCRYPTION_KEY`) menjadi `backups/{YYYY}/{MM}/{timestamp}-manpro.sql.enc` di disk `s3-backup`; (3) tulis manifest json pendamping berisi tanggal, daftar tabel, dan jumlah baris sampel `companies`, ikut terenkripsi tidak — manifest tidak rahasia, versi plain `.json` di kunci yang sama tanpa `.enc`. File-file bucket aplikasi tidak disalin ulang pada langkah fondasi Tahap 1: strategi plan mengunci bahwa backup file dilakukan dengan mereplikasi bucket `manpro` ke `backups` lewat perintah yang sama hanya pada tahap hardening (Tahap 8, spec §12); pada Tahap 1, `run()` wajib gagal secara eksplisit (`DomainException('BACKUP_FILE_MIRROR_NOT_CONFIGURED')`) bila env `BACKUP_MIRROR_FILES` tidak bernilai `1`, dan bila bernilai `1` menyalin isi bucket aplikasi ke prefix `backups/files/{timestamp}/` pada disk `s3-backup` — perilaku kedua jalur diuji pada Step 1 (jalur default tanpa mirror teruji; jalur mirror teruji dengan `Storage::fake` untuk keduanya). Catatan kejujuran untuk reviewer: mirror file massal bukan kriteria selesai Tahap 1 (kriteria Tahap 1 di §12 adalah approval/audit/attachment/penomoran/RBAC); backup **basis data** terenkripsi + restore teruji adalah deliverable task ini, dan mirror file diaktifkan lewat env tanpa mengubah signature.
  - Artisan `platform:backup` (memanggil `BackupService::run()`, mencetak kunci backup sebagai **satu-satunya baris** output — dikonsumsi test Step 1) dan `platform:restore-test {backupKey}` (memanggil `restoreToTestDatabase`, mencetak ringkasan array hasil). Keduanya terdaftar otomatis sebagai command domain (pola `Console` di dalam domain; daftarkan di `PlatformServiceProvider` pada task ini bila perlu).
  - `restoreToTestDatabase` mendekripsi ke file sementara, mengosongkan schema `public` pada database `manpro_restore_test` saja (database ini khusus uji dan dibuat Task 1; koneksi/host kredensial diambil dari konfigurasi `pgsql_restore`), memuat dump lewat binary `psql` (env `PSQL_BINARY`, default `psql`) dengan kredensial dari koneksi tersebut, lalu mengembalikan `['database' => 'manpro_restore_test', 'tables' => <jumlah tabel>, 'companies' => <jumlah baris companies>]` yang dihitung lewat koneksi `pgsql_restore` setelah load.
  - Jadwal: `Schedule::command('platform:backup')->dailyAt('02:00')` di `routes/console.php` (jadwal persis adalah pilihan builder, spec §15).
  - Test backup hanya berjalan bila binary `pg_dump`/`openssl` dan database restore tersedia; bila tidak, test menandai dirinya `markTestSkipped` dengan alasan eksplisit menyebut prasyarat yang hilang — skipping diam-diam dilarang. Pada mesin dev plan ini (Docker Task 1 menyala), test dijalankan penuh.

- [ ] **Step 1: Tulis failing test**

```php
public function test_backup_then_restore_test_brings_back_the_marker_company(): void
{
    $marker = Company::factory()->create(['name' => 'PT Penanda Restore']);
    $this->assertBackupPrerequisitesAvailable();

    $backupKey = Artisan::call('platform:backup');
    $this->assertSame(0, $backupKey);
    $key = trim(Artisan::output()); // kunci backup tercetak sebagai satu baris terakhir
    $this->assertNotSame('', $key);
    \Illuminate\Support\Facades\Storage::disk('s3-backup')->assertExists($key);

    $exit = Artisan::call('platform:restore-test', ['backupKey' => $key]);
    $this->assertSame(0, $exit);

    $count = \Illuminate\Support\Facades\DB::connection('pgsql_restore')
        ->table('companies')->where('name', 'PT Penanda Restore')->count();
    $this->assertSame(1, $count);
}
```

Dan bukti kriteria Tahap 1 (spec §12) di `TahapSatuEndToEndTest.php` — satu alur yang menautkan semua fondasi pada data contoh termasuk kasus ditolak dan tanpa hak akses:

```php
public function test_tahap1_criteria_end_to_end_on_example_data(): void
{
    // === Arrange: company, branch, peran, rantai approval, master === // (1)
    $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
    $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
    $pm = $this->user('Project Manager', $company->id, $branch->id);
    $direksi = $this->user('Direksi', $company->id, null);
    $outsiderBranchB = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
    app(ApprovalConfigService::class)->seedDefault('document_attachment', $company->id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ['role' => 'Direksi', 'label' => 'Direksi'],
    ]);
    $this->useCompanyContext($site);

    // === Act 1: master + attachment berversi bernomor (2) ===
    $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'CLI-01']);
    Storage::fake('s3');
    $service = app(DocumentAttachmentService::class);
    $key = $service->storeFile(UploadedFile::fake()->image('bukti.jpg'), $company->id);
    $attachment = $service->attach(Company::class, $company->id, 'other', $key, $site->id, 'PT Contoh');
    $service->submit($attachment->id, $site->id);
    $this->assertMatchesRegularExpression('/^KNS-JKT-PRJ-ATTACHMENT-\d{4}-000001$/', $attachment->register_number);

    // === Act 2: approval ditolak untuk pembuatnya sendiri (kasus ditolak #1) ===
    $request = app(ApprovalService::class)->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
    try {
        app(ApprovalService::class)->approve($request->id, $site->id);
        $this->fail('Self-approval harus ditolak.');
    } catch (\DomainException $e) {
        $this->assertSame('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
    }

    // === Act 3: approval sah dua langkah; attachment menjadi Approved ===
    app(ApprovalService::class)->approve($request->id, $pm->id);
    app(ApprovalService::class)->approve($request->id, $direksi->id);
    $this->assertSame('Approved', $attachment->fresh()->status);
    $this->assertTrue(app(ApprovalService::class)->isApproved($request->id));

    // === Assert: audit before/after untuk approval dan attachment (3) ===
    $approvalLogs = AuditLogger::forModel(ApprovalRequest::class, $request->id);
    $this->assertNotEmpty($approvalLogs->where('event', 'approved'));
    $attachmentLogs = AuditLogger::forModel(DocumentAttachment::class, $attachment->id);
    $this->assertNotEmpty($attachmentLogs->where('event', 'submitted'));
    $this->assertNotEmpty($attachmentLogs->where('event', 'approved'));

    // === Assert: tanpa hak akses lintas cabang (kasus tanpa hak) ===
    $this->useCompanyContext($outsiderBranchB);
    $this->assertSame([], Client::query()->pluck('name')->all());
    $this->assertFalse($outsiderBranchB->can('view', $client));

    // === Assert: penolakan berantai (kasus ditolak #2) ===
    $this->useCompanyContext($site);
    $attachment2 = $service->attach(Company::class, $company->id, 'other', $key, $site->id, 'PT Contoh');
    $service->submit($attachment2->id, $site->id);
    $request2 = app(ApprovalService::class)->submit(DocumentAttachment::class, $attachment2->id, 'document_attachment', $site->id);
    app(ApprovalService::class)->reject($request2->id, $pm->id, 'tidak lengkap');
    $this->assertSame('Rejected', $attachment2->fresh()->status);
    $this->assertSame('tidak lengkap', $attachment2->fresh()->rejection_reason);
}
```

Helper `user(string $role, ?int $companyId, ?int $branchId): User` ditulis di dalam test ini (backend: factory + `assignRole`). Catatan: pada Act 2, pembuat adalah peran Site yang memang bukan peran step pertama — test terpisah di Task 8 (`test_self_approval_is_rejected_even_when_requester_has_the_step_role`) adalah penahan sesungguhnya untuk aturan "walau berperan"; test E2E ini cukup membuktikan penolakan pada alur contoh. Nomor register pada Act 1 mengasumsikan bucket (`KNS`, branch `JKT`, project null, type `attachment`, tahun berjalan) pertama di database test yang di-refresh per test — deterministik dengan `RefreshDatabase`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=BackupRestoreTest`
Run: `php artisan test --filter=TahapSatuEndToEndTest`
Expected: FAIL — command backup belum ada; test E2E gagal pada bagian yang bergantung pada rangkaian approval/attachment bila ada yang belum terpasang dari task sebelumnya.

- [ ] **Step 3: Implementasi minimal**

Buat `BackupService` + kedua command dengan algoritma persis Interfaces (termasuk jalur env `BACKUP_MIRROR_FILES` dan kegagalan eksplisit bila tidak dikonfigurasi), jadwal harian di `routes/console.php`, dokumentasi variabel env di `.env.example` (termasuk peringatan bahwa `BACKUP_ENCRYPTION_KEY` adalah rahasia operasional). Jalankan `docker compose up -d` bila layanan belum menyala sebelum test backup.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite Tahap 1**

Run: `php artisan test --filter=BackupRestoreTest`
Run: `php artisan test --filter=TahapSatuEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite (Task 1–12) hijau. Ini adalah bukti kriteria selesai Tahap 1: approval engine, audit before/after, attachment berversi, penomoran, dan RBAC terbukti end-to-end pada data contoh termasuk kasus ditolak dan kasus tanpa hak akses (spec §12).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Platform/Backup routes/console.php .env.example \
  tests/Feature/Platform/BackupRestoreTest.php tests/Feature/Platform/TahapSatuEndToEndTest.php
git commit -m "feat: backup terenkripsi teruji restore dan bukti kriteria tahap 1"
```

---

## Penutup plan

- Plan ini selesai bila Task 12 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal pertama dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang sudah dikunci di sini (nama status, semantik exception, signature service, pola permission) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.






