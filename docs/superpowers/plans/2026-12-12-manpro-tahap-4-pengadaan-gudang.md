# ManPro Tahap 4 — Pengadaan & Gudang Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 4 aplikasi ManPro — domain baru `Procurement` (spec §6d): MRQ/`PurchaseRequest` per baris material master, `MaterialApproval`/submittal sebagai gate PO untuk material master berflag `is_critical`, PO material & subkontraktor, penerimaan barang (`GoodsReceipt` + surat jalan) yang menggerakkan stok masuk, stok & opname gudang berbasis ledger `StockMovement`, dan hutang supplier/subkontraktor yang timbul dari penerimaan/sertifikasi — sehingga pada satu proyek contoh rantai MRQ → submittal → PO → terima (sebagian) → stok → keluar ke pekerjaan → opname adjustment → hutang terbukti konsisten dengan RAB, PO material kritis tanpa approval ditolak sebelum nomor/terbit, material non-kritis tidak digate, outsider lintas-scope ditolak, dan proyek `Closed` menolak mutasi baru (kriteria selesai Tahap 4, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1 fondasi + Tahap 2 kontrak/RAB/jadwal + Tahap 3 dokumen terintegrasi di master): domain baru `app/Domains/Procurement/` dibangun di atas fondasi existing tanpa jalur approval/penomoran baru — `ApprovalService` + handler registry (subject_key baru `material_approval`, pola `RabRevisionApprovalHandler` Tahap 2 Task 6), `DocumentAttachmentService` existing (sertifikat `material_certificate`, surat jalan `delivery_note`), `DocumentNumberService` existing dengan protokol P-12 (validasi lengkap → alokasi nomor → transaksi penulis), `PeriodLockService::ensureOpen` existing pada setiap posting bertanggal, dan `CurrencyService::snapshotRate` existing untuk snapshot kurs PO. Semua angka uang adalah string decimal bcmath (tanpa float), semua mutasi lewat service domain pemilik yang memeriksa scope strict + guard proyek `Closed` sebelum tulis/nomor, dan stok tidak pernah disimpan sebagai saldo — selalu diturunkan dari ledger `StockMovement`.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master 411f981).

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua progres/biaya/bukti masa depan menempel pada `RabItem` dalam satu `RabRevision` di dalam satu `Project`; Tahap 4 tidak mengubah jangkar itu — tautan ke `RabItem` pada baris MRQ/PO/movement keluar/hutang adalah **referensi alokasi** (nullable bila transaksi tidak untuk item tertentu, wajib pada titik yang Interfaces kunci), tidak pernah menulis ulang field beku item (volume, harga, bobot, spesifikasi).
- Setiap entitas operasional Tahap 4 membawa `company_id` dan `branch_id` (nullable = level company, diturunkan dari proyek induknya) sejak migrasi pertama; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope; aktor platform (`company_id` null) tanpa filter daftar. Tabel keputusan per jenis obyek yang disentuh Tahap 4 (baris existing dikonfirmasi dari kode master, baris baru adalah keputusan plan ini yang wajib diikuti task pemilik):

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `Project`, `Contract` | Lenient: `withinReadScope` (existing) | Strict `withinScope` (existing) |
  | `RabRevision`, `RabItem` | Lenient mengikuti proyek/revisi (existing) | Strict; mutasi item hanya revisi `Draft` (existing) |
  | `Material` (master) | Existing `$branchScoped = true` (tidak diubah plan ini) | Penugasan baru anti-arsip + se-scope proyek diperiksa service Procurement (Task 1, 3) |
  | `PurchaseRequest`, `PurchaseRequestLine` (baru, Task 1) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: create/updateDraft/submit/cancel |
  | `MaterialApproval` (baru, Task 2) | Lenient `withinReadScope` | Strict: create/attachCertificate/submitForApproval; keputusan final strict lewat `ApprovalService::authorizeActor` |
  | `PurchaseOrder`, `PurchaseOrderLine` (baru, Task 3–5) | Lenient `withinReadScope` | Strict: createDraft/updateDraftLines/issue/cancel |
  | `GoodsReceipt`, `GoodsReceiptLine` (baru, Task 7) | Lenient `withinReadScope` | Strict: createDraft/replaceLines/attachDeliveryNote/confirm |
  | `StockMovement` (baru, Task 6) | Lenient `withinReadScope` | Strict: issue (movement keluar manual); movement in/adjustment hanya dari service domain yang sama (penerimaan/opname) |
  | `StockOpname`, `StockOpnameLine` (baru, Task 8) | Lenient `withinReadScope` | Strict: createDraft/replaceLines/finalize |
  | `Payable` (baru, Task 9) | Lenient `withinReadScope` | Tidak ada tulis dari UI pada tahap ini; baris lahir hanya dari `GoodsReceiptService::confirm` dan `PayableService::recordSubcontractorCertification` (keduanya strict) |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2/3), resource menerapkan `getEloquentQuery()` lenient eksplisit (tanpa filter daftar untuk aktor platform), policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`, **103 permission terverifikasi pada master 411f981**) dengan pola `<domain>.<resource>.<action>`; permission baru Tahap 4 ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Approval tetap dapat dikonfigurasi per `subject_key` per company/cabang lewat `ApprovalConfigService` existing; tidak ada rantai approval hard-code (spec §5.3).
- Gate terkunci blueprint diverifikasi dari spec §5.3 dan **tidak ditambah**: gate yang ada adalah RAB (`RabRevision`), shop drawing, opname, foto progres, `MaterialApproval` untuk material master berflag `is_critical`, dan termin. Karena itu pada Tahap 4: MRQ **tanpa** approval chain (transisi `Submit` adalah aksi service biasa, bukan pengajuan `ApprovalService`), PO **tanpa** subject_key/approval chain sendiri (gate material-kritis adalah approval `MaterialApproval`-nya, bukan approval PO-nya — spec §5.3 tidak mendaftar PO), dan satu-satunya subject_key baru adalah `material_approval` (Task 2). Subjeknya adalah entitas `MaterialApproval` sendiri (pola `rab_revision`: handler registry memfinalkan status entitas), **bukan** lampiran sertifikat — sertifikat adalah bukti yang melekat padanya (pola penanganan berkas mengikuti `shop_drawing`).
- Titik gate material-kritis dikunci dari bunyi spec: “wajib `MaterialApproval` berstatus `Approved` **sebelum PO terbit**” (spec §5.3, §6d, §9.3 langkah 2). Karena itu: PO `Draft` boleh dibuat memuat material kritis tanpa approval; pemeriksaan gate berjalan pada **`PurchaseOrderService::issue()`** dan ditolak **sebelum** alokasi nomor — nomor PO dialokasikan pada saat terbit (Task 4), sehingga PO kritis tanpa approval tidak membakar nomor dan tidak pernah berstatus `Issued`.
- `DocumentAttachment` adalah satu-satunya mekanisme berkas (spec §5.5): sertifikat material bertipe aktual existing `'material_certificate'` terikat `MaterialApproval`, surat jalan bertipe aktual existing `'delivery_note'` terikat `GoodsReceipt` — keduanya sudah ada di `DocumentAttachment::TYPES` master (terverifikasi: 13 nilai), sehingga **tidak ada penambahan `TYPES` dan tidak ada migrasi** pada task ini. Pembuatan/transisi lampiran hanya lewat `DocumentAttachmentService` (`storeFile` → `attach` → `submit`, pola `ShopDrawingService::submitForApproval`); tidak ada approval chain kedua untuk lampiran sertifikat/surat jalan pada tahap ini.
- Nomor dokumen per company × cabang × proyek × jenis × tahun, unik dan tidak pernah dipakai ulang, lewat `DocumentNumberService::next(...)` existing (format default `'{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, `{SEQ}` 6 digit) dengan protokol P-12: **seluruh validasi field wajib, guard `Closed`, gate, dan pemeriksaan periode/kurs selesai sebelum alokasi**, alokasi **sebelum** `DB::transaction` penulis dibuka; nomor yang terbakar karena kegagalan sesudah alokasi tidak pernah dipakai ulang (spec §5.6). Kunci proyek untuk numbering tetap **kode** proyek (`$project->code`) — pola Tahap 2/3 tidak diubah. Titik alokasi per dokumen dikunci di File Structure (MRQ saat create, PO saat terbit, penerimaan saat confirm; ledger `StockMovement`/`Payable`/`MaterialApproval` tidak bernomor dokumen).
- Periode proyek terkunci fail-closed (spec §5.6): `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` existing (hierarki `(branch, project) → (branch, ALL) → (ALL, project) → (ALL, ALL)`; tanpa kandidat → `DomainException('PERIOD_NOT_DEFINED')`, kandidat mana pun bukan `Open` → `DomainException('PERIOD_CLOSED')` — kedua mode terverifikasi pada kode master). Setiap **posting bertanggal** Tahap 4 wajib memanggilnya untuk tanggal proyeknya **sebelum tulis dan sebelum alokasi nomor bila dokumen bernomor dibuat dari posting itu**: konfirmasi penerimaan (Task 7 — sekaligus menaungi movement masuk dan hutang supplier bertanggal sama), movement keluar manual (Task 6), finalisasi opname gudang (Task 8 — sekaligus menaungi movement adjustment), dan timbul hutang subkontraktor dari sertifikasi (Task 9). Record bertanggal yang **bukan** posting periode — tanggal kebutuhan MRQ, tanggal order PO, tanggal buat dokumen — tidak memanggil `ensureOpen` (konsisten dengan kontrak/tender Tahap 2 dan transmittal/korespondensi Tahap 3).
- Tanggal input **baru** pada tahap ini wajib parse ketat `Y-m-d` pola `ScheduleService::parseDate` (`app/Domains/Engineering/Services/ScheduleService.php:605`, `DateTimeImmutable::createFromFormat('!Y-m-d', ...)` + round-trip sama persis, penolakan `ValidationException` per field) — pola yang sama sudah dipakai `TenderService::normalizeStrictDate`. Helper lax `ContractService::normalizeDate` (hanya trim, menerima string apa adanya) **dilarang** untuk input baru tahap ini (Minor deferred final Tahap 2, dinyatakan eksplisit di sini); setiap service baru menulis helper privat ketatnya sendiri mengikuti pola duplikasi existing per service.
- Model data multi-mata-uang (spec §5.7, §14.1 butir 11): setiap nilai uang adalah string decimal bcmath tanpa float di semua boundary (helper privat pola `TenderService::decimalString`/`requirePositiveMoney`: normalisasi `bcadd(..., 2)` untuk uang, skala 4 untuk kuantitas seperti `RabItem.volume`); PO menyimpan `currency_code`-nya (default mata uang proyek) dan snapshot kurs ke mata uang proyek pada saat terbit lewat `CurrencyService::snapshotRate(string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId = null): ?string` existing (signature final terverifikasi, termasuk parameter company opsional ruling P-15); nilai downstream (penerimaan, stok, hutang) mewarisi mata uang + harga PO per baris tanpa snapshot baru.
- Proyek `Closed` read-only (spec §5.7): semua mutasi pengadaan/stok/hutang baru menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project)` (`app/Domains/Platform/Support/AssertsProjectNotClosed.php`) di service pemiliknya — sebelum `storeFile`/alokasi nomor pada jalur bernomor/berberkas. Baca/view dan query saldo historis tetap boleh. Policy `update`/`delete` menolak record milik proyek `Closed` dan aksi generik Filament digerbang visibilitasnya (pola final Tahap 3 Task 3); select proyek pada form resource baru mengecualikan `Closed` sejak awal. Tidak ada jalur buka-kembali proyek `Closed`.
- Penugasan baru anti-arsip (ruling lintas tahap): entitas master yang ditugaskan ke dokumen **baru** wajib ada, tidak terarsip (`deleted_at` null), dan untuk master berflag `is_active` (aktual pada `Supplier`, `Subcontractor`, `Material`, `User` — semua default `true` terverifikasi di migrasi) berstatus aktif; lookup service berjalan tanpa global scope konteks ambient tetapi mengecualikan trashed, lalu memeriksa relasi scope terhadap proyek (se-company; cabang mengikuti strict proyek). Berlaku untuk `Supplier`/`Subcontractor`/`Material`/`RabItem`/`Contract`/baris MRQ pada pembuatan **dan** pemeriksaan ulang saat PO terbit (Task 4). `RabItem` hanya diperiksa se-proyek dan tidak terarsip — status revisi induknya (`Draft`/`Approved`/…) **tidak** digerbang untuk pengadaan, karena gate §5.3 tidak mendaftarnya (gate RABApproved menggerbang pencatatan progres, spec §9.2 langkah 4, bukan pengadaan). Aktor nonaktif mengikuti pola existing (gerbang panel Filament lewat `User::canAccessPanel`); service tidak menambah pemeriksaan `is_active` aktor baru (pola `ApprovalService`/`MaterialService`).
- `AuditLog` append-only before/after (spec §5.4): model Tahap 4 memakai `HasAuditLog`; transisi domain service menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain (pola Tahap 1–3 existing). Ledger `StockMovement` dan `Payable` append-only implisit: tidak ada method update/delete di service maupun resource untuk keduanya, koreksi selalu lewat movement/baris baru.
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): domain `Procurement` membaca master/kontrak/RAB lewat model relasi untuk pemeriksaan penugasan se-scope proyek dan memanggil service pemilik (`DocumentAttachmentService`, `DocumentNumberService`, `ApprovalService`, `PeriodLockService`, `CurrencyService`) — tidak ada query silang bebas ke tabel domain lain untuk menulis data miliknya.
- Di luar cakupan Tahap 4 (jangan dibangun di plan ini): pembayaran kas dan pelunasan hutang (Tahap 7 — `Payable` tahap ini hanya timbul `Open`, tanpa kolom pembayaran), termin/faktur pajak owner (Tahap 7), progres fisik/checkpoint/opname pekerjaan dan foto (Tahap 5 — opname pada plan ini murni opname **gudang/stok**), mutu/lab/K3/SDM (Tahap 6 — sertifikat material di sini adalah submittal pengadaan, bukan sertifikat hasil lab), notifikasi WA/email (Tahap 8).
- Soft-delete/arsip untuk data operasional dokumen (MRQ, PO, penerimaan, submittal, opname), bukan hapus fisik (spec §5.7); tidak ada jalur buka-kembali proyek `Closed` pada tahap ini.
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **PO material kritis lolos terbit tanpa submittal Approved** — approval `Submitted`/`Rejected`, approval untuk material/proyek/`RabItem`/baris MRQ yang salah, atau material yang baru ditandai kritis sesudah Draft dibuat (“Criticality flip”) ternyata tidak diperiksa ulang pada saat terbit, sehingga jalan pintas melewati gate §5.3 tanpa jejak (implikasi spec §5.3, §9.3, §12 kriteria Tahap 4); test: `test_issue_critical_line_without_approved_material_approval_is_rejected_before_number` dan `test_material_flipped_to_critical_after_draft_blocks_issue_without_approval` di Task 4.
2. **Over-receipt menggelembungkan stok dan hutang** — dua penerimaan sebagian (atau dua penerimaan konkuren) mengonfirmasi kumulatif melebihi kuantitas PO, sehingga stok masuk dan hutang supplier lahir dari barang yang tidak dipesan (implikasi §9.3 langkah 4–5: penerimaan adalah dasar stok **dan** hutang); test: `test_confirm_exceeding_po_quantity_is_rejected_before_number_and_stock` di Task 7.
3. **Saldo stok ditulis langsung atau valuasi rata-rata tertimbang menyimpang** — movement diedit/dihapus, opname menulis saldo, atau rata-rata diterima dari currency pool yang tertukar, sehingga angka stok tidak dapat diturunkan ulang dari ledger (implikasi §6d, §14.1 butir 9); test: `test_average_cost_is_receipt_weighted_and_issue_is_valued_at_pre_issue_average` dan `test_currency_pools_are_valued_separately` di Task 6.
4. **Posting masuk periode Closed/undefined lewat celah urutan** — `ensureOpen` dipanggil sesudah nomor dialokasikan atau sesudah movement/hutang ditulis, sehingga penolakan periode menyisakan nomor terbakar atau baris sebagian (implikasi §5.6, protokol P-12); test: `test_confirm_in_closed_or_undefined_period_is_rejected_before_number_and_stock` di Task 7 (pola sama dipin Task 6 movement keluar, Task 8 finalisasi, dan untuk hutang Task 9).
5. **Master terarsip/nonaktif dipakai untuk PO baru** — supplier/material diarsipkan atau dinonaktifkan antara Draft dan terbit (atau sejak awal) tetap dapat ditugaskan, sehingga PO/hutang menempel pada pihak yang sudah tidak sah (implikasi ruling anti-arsip lintas tahap, §5.7); test: `test_issue_rechecks_party_and_material_usability_at_issue_time` di Task 4.

---

## File Structure

Struktur mengikuti spec §11: domain baru di `app/Domains/Procurement/` dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), dan policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Tidak ada entitas Warehouse.** Verifikasi spec: §8.3 mendaftar `PurchaseRequest`, `PurchaseOrder`, `MaterialApproval`, `GoodsReceipt`, `StockMovement` “termasuk opname gudang” — tidak ada entitas/kolom gudang di §6d, §8, atau §9.3. Sesuai §15 (skema fisik adalah wewenang builder dalam batas relasi kunci), dimensi stok plan ini adalah **proyek × material × mata uang** (pool valuasi per currency Task 3), dengan `branch_id` turunan proyek dan `rab_item_id` nullable sebagai jejak alokasi pemakaian ke pekerjaan — bukan master gudang baru dan bukan saldo tersimpan. “Gudang” pada tahap ini adalah fungsi pencatatan stok per proyek.
- **Lifecycle Tahap 4 yang tidak dikunci spec adalah keputusan builder eksplisit plan ini** (§15; spec §8 bukan DDL dan hanya mengunci status gate `Approved`): PR `Draft → Submitted → Cancelled` (Task 1); `MaterialApproval` `Draft → Submitted → Approved|Rejected` (Task 2, satu-satunya yang melewati `ApprovalService`); PO `Draft → Issued → Completed|Cancelled` dengan `Completed` otomatis saat terpenuhi (Task 4–5, 7, 9); penerimaan `Draft → Confirmed` (Task 7); opname gudang `Draft → Finalized` (Task 8); `Payable` lahir berstatus `Open` saja pada tahap ini (Task 9; `Paid` adalah Tahap 7). Tidak ada status di luar daftar ini.
- **Titik timbul hutang:** hutang supplier timbul pada **konfirmasi penerimaan** (per baris: qty diterima × harga PO), bersamaan dalam satu transaksi dengan movement stok masuknya (Task 7 + 9). Hutang subkontraktor timbul pada **sertifikasi kuantitas pekerjaan subkon** — titik yang dinyatakan plan ini karena spec §6d/§8 hanya menetapkan hutang “timbul dari PO/penerimaan” tanpa menamai peristiwa sertifikasi (peristiwa tercertifikasi penuhnya adalah progres/opname Tahap 5): Tahap 4 menyediakan titik timbulnya sebagai service eksplisit `PayableService::recordSubcontractorCertification` yang menaikkan `certified_quantity` baris PO subkon dan menolak kumulatif melampaui qty PO, tanpa membangun entitas sertifikasi/progres baru dan tanpa pembayaran (Task 9).
- **Tanpa over-receipt dan tanpa over-order:** spec tidak mengizinkan penerimaan melebihi PO dan tidak mengatur kelebihan pesan terhadap MRQ; plan ini menguncinya fail-closed mengikuti preseden anti-lebih existing (alokasi bobot tidak boleh melebihi bobot item): kumulatif terima terkonfirmasi per baris PO ≤ qty PO (Task 7), kumulatif pesan per baris MRQ ≤ qty permintaan (Task 3), kumulatif pesan subkon per `RabItem` ≤ `volume` RAB (Task 5). Pelonggaran apa pun adalah perubahan blueprint tertulis, bukan improvisasi service.
- Model baru Tahap 4 **tidak** memakai global scope cabang: `HasCompanyBranch` untuk pengisian scope saat create, `HasAuditLog` untuk audit, `SoftDeletes` untuk arsip dokumen — kecuali ledger `StockMovement` dan `Payable` yang sengaja **tanpa** `SoftDeletes` dan tanpa jalur update/delete (append-only, koreksi lewat baris baru).

### Domain Procurement — `app/Domains/Procurement/` (spec §6d)

- `Models/PurchaseRequest.php` (`purchase_requests`), `Models/PurchaseRequestLine.php` (`purchase_request_lines`), `Services/PurchaseRequestService.php`, `Policies/PurchaseRequestPolicy.php`, `Policies/PurchaseRequestLinePolicy.php`, `Filament/Resources/PurchaseRequestResource.php` (+ pages) — Task 1.
- `Models/MaterialApproval.php` (`material_approvals`), `Services/MaterialApprovalService.php`, `Approvals/MaterialApprovalApprovalHandler.php`, `Policies/MaterialApprovalPolicy.php`, `Filament/Resources/MaterialApprovalResource.php` (+ pages; aksi attach sertifikat + submit approval) — Task 2. Registrasi handler: Modify `app/Providers/PlatformServiceProvider.php` (pola registrasi `RabRevisionApprovalHandler` existing).
- `Models/PurchaseOrder.php` (`purchase_orders`), `Models/PurchaseOrderLine.php` (`purchase_order_lines`), `Services/PurchaseOrderService.php`, `Policies/PurchaseOrderPolicy.php`, `Policies/PurchaseOrderLinePolicy.php`, `Filament/Resources/PurchaseOrderResource.php` (+ pages; aksi issue/cancel) — Task 3 (Draft material), Task 4 (issue + nomor + snapshot kurs), Task 5 (varian subkontraktor pada service yang sama).
- `Models/StockMovement.php` (`stock_movements`), `Services/StockService.php`, `Policies/StockMovementPolicy.php`, `Filament/Resources/StockMovementResource.php` (+ pages list/view/create keluar) — Task 6.
- `Models/GoodsReceipt.php` (`goods_receipts`), `Models/GoodsReceiptLine.php` (`goods_receipt_lines`), `Services/GoodsReceiptService.php`, `Policies/GoodsReceiptPolicy.php`, `Policies/GoodsReceiptLinePolicy.php`, `Filament/Resources/GoodsReceiptResource.php` (+ pages; aksi attach surat jalan + confirm) — Task 7. Modify `Services/GoodsReceiptService.php` pada Task 9 (hook hutang supplier di dalam `confirm()`).
- `Models/StockOpname.php` (`stock_opnames`), `Models/StockOpnameLine.php` (`stock_opname_lines`), `Services/StockOpnameService.php`, `Policies/StockOpnamePolicy.php`, `Policies/StockOpnameLinePolicy.php`, `Filament/Resources/StockOpnameResource.php` (+ pages; aksi finalize) — Task 8.
- `Models/Payable.php` (`payables`), `Services/PayableService.php`, `Policies/PayablePolicy.php`, `Filament/Resources/PayableResource.php` (list/view saja) — Task 9.

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik (pola `<domain>.<resource>.<action>`, permission hanya untuk permukaan yang ada — preseden komentar amendment pada katalog existing): Task 1 `procurement.purchase-requests.view/create/update`, Task 2 `procurement.material-approvals.view/create/update`, Task 3 `procurement.purchase-orders.view/create/update`, Task 6 `procurement.stock-movements.view/create`, Task 7 `procurement.goods-receipts.view/create/update`, Task 8 `procurement.stock-opnames.view/create/update`, Task 9 `procurement.payables.view` (total katalog 103 → **121**). Aksi lifecycle (submit/issue/confirm/finalize/cancel) digerbang permission `update` resource-nya + scope strict pada policy/service (pola aksi transmittal Tahap 3); pengajuan `material_approval` memakai `approvals.requests.submit` existing lewat `ApprovalRequestPolicy::submit(User, string $subjectKey): bool` (pola shop drawing). Task 4–5 tidak menambah permission.
- `database/factories/{PurchaseRequest,PurchaseRequestLine,MaterialApproval,PurchaseOrder,PurchaseOrderLine,GoodsReceipt,GoodsReceiptLine,StockMovement,StockOpname,StockOpnameLine,Payable}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1–3) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit.
- `tests/Feature/Procurement/{PurchaseRequestTest,MaterialApprovalTest,PurchaseOrderTest,SubcontractorPurchaseOrderTest,StockServiceTest,GoodsReceiptTest,StockOpnameTest,PayableTest,TahapEmpatEndToEndTest}.php`.

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan-plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–10 di bawah adalah kontrak yang dikonsumsi semua tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-5-pwa-lapangan-opname.md` — PWA lapangan sampai opname approved (spec §6e, §7.2): offline queue + kamera, laporan harian, `ProgressEntry` (di sinilah `ShopDrawingService::assertWorkAllowed` ditegakkan penuh dan `StockService::issue` dipanggil dari pemakaian pekerjaan), foto during/after + before pada entry pertama, manpower/equipment, sinkronisasi, opname periode sampai `Approved`.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-6-mutu-lab-k3-sdm.md` — Mutu/lab, K3, SDM lapangan (spec §6f–§6h): QualityPlan, inspeksi/RFI, `LabTest` kondisional per flag `requires_lab_test`, NCR, sertifikat, K3, `Attendance` + `PayrollEntry`; selesai bila item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-7-keuangan.md` — Keuangan proyek (spec §6i): invoice/termin dari opname approved, retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat, pelunasan `Payable` (supplier dari Task 9 tahap ini + subkon tersertifikasi), AP/AR, budget vs actual per `RabItem`, tutup periode; selesai bila termin yang terbayar selalu tertelusur ke opname approved dan budget–actual per `RabItem` cocok dengan kas tercatat padanya.
- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, hardening (spec §6k–§6l, §5.8): dashboard, laporan owner, kurva-S rencana vs actual, deviasi jadwal/biaya, ekspor Excel/PDF, email + WA modular, hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan route yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1+2+3 terintegrasi, **347 test** pada HEAD 411f981) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `MaterialService::createMaterial(array $data, User $actor): Material` (menolak `is_critical` tak eksplisit) dan `::updateCriticality(int $materialId, bool $isCritical, User $actor): Material` (hanya jalur perubahan flag; `Material` memiliki `is_active`/`is_critical` boolean + `unit_id` NOT NULL); `Supplier`/`Subcontractor` memiliki `is_active` boolean default `true` + `SoftDeletes` (arsip), `Subcontractor` memiliki `specialization`; `RabItem::computedAmount(): string` (bcmul volume×harga 2dp), kolom `volume` decimal:4, `weight_percent` decimal:4, `unit_id`, `currency_code`; `RabRevision` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED` dan `totalAmount(): string`; `Project` konstanta `STATUS_DRAFT|ACTIVE|CLOSED`, `currency_code`, relasi `contract(): HasOne`; `Contract::currentValue(): string` (value + amendment Approved, bcmath 2dp), `currency_code`; `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest` (guard `APPROVAL_ALREADY_PENDING` per pasangan subjek, scope request dari record subjek non-attachment, finalisasi lewat handler registry bila terdaftar), `approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep`, `reject(int $requestId, int $actorId, string $reason): ApprovalStep`; interface `ApprovalSubjectHandler::onApproved(ApprovalRequest,int): void`/`onRejected(ApprovalRequest,int,string): void` dan `ApprovalSubjectHandlerRegistry::register(string, ApprovalSubjectHandler): void`/`handlerFor(string): ?ApprovalSubjectHandler`; `ApprovalConfigService::resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array` dan `seedDefault(string, int, array): ApprovalChainConfig`; `ApprovalRequestPolicy::submit(User $user, string $subjectKey): bool`; `RabRevisionApprovalHandler` sebagai pola handler (service diselesaikan lazy `app(...)` di dalam method, registrasi di `PlatformServiceProvider::boot`); `ShopDrawingService::submitForApproval(int $rabItemId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment` sebagai pola berkas (storeFile → attach → submit lampiran → ApprovalService, cleanup kunci kanonis bila `attach` gagal); `DocumentNumberService::next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` dan `format(...)` dengan signature sama plus `int $sequence` sebelum `$template`, `DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, placeholder `{SEQ}` zero-pad 6 digit; `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` (fail-closed kedua mode di atas); `CurrencyService::snapshotRate(string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId = null): ?string` dan `defaultCurrency(): string`; `DocumentAttachment::TYPES` memuat `'material_certificate'` dan `'delivery_note'`, konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED`, `GATE_STATUSES`; `DocumentAttachmentService::storeFile(UploadedFile $file, int $companyId): string`, `attach(string $attachableType, int $attachableId, string $type, string $filePath, int $uploadedBy, ?string $issuer = null, ?string $projectCode = null, ?int $branchId = null, ?int $projectId = null): DocumentAttachment` (urutan validasi type → konteks company → pola path kanonis → proyek target → alokasi nomor), `submit(int $attachmentId, int $actorId)`, `usableForGate(string $attachableType, int $attachableId, string $type): bool`, `assertProjectTargetUsable(?int $projectId, int $companyId): void`; trait `AssertsProjectNotClosed::assertProjectNotClosed(Project $project): void` (lempar `DomainException('PROJECT_CLOSED')`); `ChecksCompanyBranch::withinScope(User, Model): bool` (strict) dan `withinReadScope(User, Model): bool` (lenient); `CompanyScopedUniqueRule::usingCompanyScope(): Closure`; helper privat existing yang menjadi pola: `ScheduleService::parseDate(mixed, string): string` (ketat Y-m-d), `TenderService::normalizeStrictDate(mixed, string, bool): ?string` + `requirePositiveMoney`/`decimalString` (bcmath 2dp, `ValidationException` per field), `ContractService::normalizeDate` (lax — **dilarang** untuk input baru plan ini, lihat Global Constraints); helper `TestCase::useCompanyContext(User $user): void`.

### Task 1: MRQ/`PurchaseRequest` dengan baris material master dan nomor dokumen

**Files:**
- Create: `app/Domains/Procurement/Models/PurchaseRequest.php`, `app/Domains/Procurement/Models/PurchaseRequestLine.php`, `app/Domains/Procurement/Services/PurchaseRequestService.php`, `app/Domains/Procurement/Policies/PurchaseRequestPolicy.php`, `app/Domains/Procurement/Policies/PurchaseRequestLinePolicy.php`, `app/Domains/Procurement/Filament/Resources/PurchaseRequestResource.php` (+ pages)
- Create: migrasi tabel `purchase_requests`, `purchase_request_lines`; `database/factories/PurchaseRequestFactory.php`, `database/factories/PurchaseRequestLineFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.purchase-requests.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (kedua policy)
- Test: `tests/Feature/Procurement/PurchaseRequestTest.php` (baru)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; `DocumentNumberService::next(companyId, branchId, projectCode, 'purchase_request', at: tanggal kebutuhan pertama)` — dialokasikan **sesudah** seluruh validasi baris + guard Closed, **sebelum** transaksi penulis (protokol P-12, pola `DocumentTransmittalService::create`); trait `AssertsProjectNotClosed`; `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints). **Tidak ada** `ApprovalService`/subject_key pada task ini (verifikasi §5.3: MRQ bukan gate terkunci — gate material-kritis menempel pada approval materialnya di Task 2, bukan pada MRQ).
- Produces:
  - `App\Domains\Procurement\Models\PurchaseRequest` (`purchase_requests`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `number` string NOT NULL unik, `status` (`Draft`|`Submitted`|`Cancelled` — konstanta `STATUS_DRAFT`/`STATUS_SUBMITTED`/`STATUS_CANCELLED`, default `Draft`), `requested_by` FK `users` (pemohon = aktor create), `submitted_at` nullable datetime, `notes` nullable. Relasi: `project()`, `requester(): BelongsTo<User>` (FK `requested_by`), `lines(): HasMany<PurchaseRequestLine>` (terurut `id`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Procurement\Models\PurchaseRequestLine` (`purchase_request_lines`): `company_id`, `branch_id` nullable (turunan header), `purchase_request_id` FK cascade, `material_id` FK `materials`, `rab_item_id` nullable FK `rab_items`, `unit_id` FK `units` (snapshot dari `Material.unit_id` saat baris dibuat — bukan input bebas), `quantity` decimal(18,4) (`> 0`, dinormalisasi skala 4 pola `RabItem.volume`), `required_date` nullable date (tanggal kebutuhan; bila terisi wajib ketat Y-m-d), `notes` nullable. Relasi: `purchaseRequest()`, `material()`, `rabItem()`, `unit()`. Trait sama dengan header.
  - `App\Domains\Procurement\Services\PurchaseRequestService`:
    ```php
    public function create(array $data, User $actor): PurchaseRequest; // $data: project_id, notes?, lines[] = list<array{material_id, rab_item_id?, quantity, required_date?, notes?}>
    public function updateDraft(int $purchaseRequestId, array $data, User $actor): PurchaseRequest; // ganti seluruh lines; hanya Draft
    public function submit(int $purchaseRequestId, User $actor): PurchaseRequest;
    public function cancel(int $purchaseRequestId, User $actor): PurchaseRequest;
    ```
    Semantik dikunci:
    - Semua method memuat proyek/header tanpa global scope lalu memeriksa aktor `withinScope` strict terhadap proyek/header (pelanggaran → `AuthorizationException`); proyek wajib tidak `Closed` (`PROJECT_CLOSED` sebelum alokasi nomor) dan tidak terarsip.
    - Validasi baris (dipakai `create` dan `updateDraft`, tanpa tulis apa pun): `lines` tidak kosong (`PURCHASE_REQUEST_NO_LINES`); per baris — material ditemukan tanpa trashed dan `is_active` dan se-scope proyek (company sama; cabang kompatibel strict terhadap `branch_id` proyek) else `DomainException('MATERIAL_NOT_USABLE')`; `rab_item_id` bila terisi ditemukan tanpa trashed, `project_id`-nya sama dengan proyek header, dan se-company else `DomainException('RAB_ITEM_NOT_USABLE')` (status revisi induk **tidak** diperiksa — lihat Global Constraints); `quantity` dinormalisasi bcmath skala 4 dan wajib `> 0` else `ValidationException` field `lines.{i}.quantity`; `required_date` bila terisi wajib parse ketat Y-m-d pola `ScheduleService::parseDate` else `ValidationException` field `lines.{i}.required_date` (helper lax `ContractService::normalizeDate` dilarang).
    - `create`: validasi penuh → `next(..., 'purchase_request', at:)` dengan `$at` = `required_date` baris pertama yang terisi (fallback `now`) → satu `DB::transaction` membuat header `Draft` + seluruh baris. Kegagalan validasi/guard tidak membakar nomor.
    - `updateDraft`: header wajib `Draft` (`DomainException('PURCHASE_REQUEST_NOT_DRAFT')`); validasi penuh yang sama; transaksi mengganti seluruh baris (hapus baris lama, tulis baru; nomor tidak berubah).
    - `submit`: hanya `Draft` (selain itu `DomainException('PURCHASE_REQUEST_INVALID_TRANSITION')`); efek `Submitted` + `submitted_at`, satu baris audit manual event `submitted` (suppress observer generik, pola transisi Tahap 1–3). Baris beku sesudah `Submitted`.
    - `cancel`: dari `Draft` atau `Submitted` (selain itu `PURCHASE_REQUEST_INVALID_TRANSITION`); efek `Cancelled`, audit manual event `cancelled`. Baris MRQ berstatus `Cancelled` tidak dapat dirujuk submittal/PO baru (Task 2–3).
  - Policies: header — `viewAny`/`view` oleh `procurement.purchase-requests.view` (+ `withinReadScope` untuk `view`); `create` oleh `.create`; `update` oleh `.update` + `withinScope` strict + proyek bukan `Closed` (dipakai juga gerbang visibilitas aksi submit/cancel/update baris). Line policy mengikuti header. **Tidak ada** permission `delete` dan tidak ada aksi hapus generik pada resource ini (arsip dokumen memakai `cancel`, pola amendment Tahap 2).
  - Resource: create page memanggil `PurchaseRequestService::create` (form: proyek — opsi mengecualikan `Closed` — `notes`, repeater `lines` dengan select material terfilter aktif untuk scope proyek via closure query, select RabItem terfilter proyek terpilih, `quantity`, `required_date`); halaman edit hanya untuk `Draft` memanggil `updateDraft`; aksi tabel `submit` (visible bila `Draft` + `can update`) dan `cancel` yang memanggil service.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_persists_numbered_request_with_snapshot_unit_and_strict_dates(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
    $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);

    $pr = app(PurchaseRequestService::class)->create([
        'project_id' => $project->id,
        'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
    ], $actor);

    $this->assertSame('KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001', $pr->number);
    $this->assertSame('Draft', $pr->status);
    $this->assertSame($unit->id, $pr->lines->first()->unit_id);
    $this->assertSame('2026-03-05', $pr->lines->first()->required_date->format('Y-m-d'));
}

public function test_invalid_line_date_quantity_and_archived_material_rejected_without_burning_number(): void
{
    // Proyek/material contoh yang sama. Tiga penolakan berturut-turut:
    // required_date '05/03/2026' dan '2026-02-30' -> ValidationException
    // field lines.0.required_date; quantity '0' -> field lines.0.quantity;
    // material terarsip (deleted_at terisi) -> DomainException MATERIAL_NOT_USABLE.
    // Sesudah ketiganya: registry numbering PURCHASE_REQUEST masih kosong,
    // dan create valid berikutnya tetap bernomor urut 000001.
}
```

Tambahan wajib di file yang sama: `test_submit_freezes_lines_and_cancel_transitions` (`Draft→Submitted` dengan `submitted_at` + tepat satu audit `submitted`; `updateDraft` pada `Submitted` → `PURCHASE_REQUEST_NOT_DRAFT`; submit kedua → `PURCHASE_REQUEST_INVALID_TRANSITION`; `cancel` dari `Submitted` → `Cancelled`), `test_cross_project_rab_item_is_rejected` (RabItem proyek lain → `RAB_ITEM_NOT_USABLE`), `test_closed_project_rejects_create_before_numbering` (`PROJECT_CLOSED` + registry kosong), `test_out_of_scope_actor_cannot_create` (aktor branch lain/company lain → `AuthorizationException`), dan test Livewire submit `CreatePurchaseRequest` (header `Draft` + nomor terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PurchaseRequestTest`
Expected: FAIL — domain `Procurement`, model/service MRQ belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model (konstanta status header), service dengan urutan validasi baris → guard Closed → numbering → satu transaksi dan seluruh kode exception Interfaces (helper privat ketat `parseDate` pola `ScheduleService`, normalisasi kuantitas skala 4 pola `RabItemService`), kedua policy, resource lewat service (aksi submit/cancel), permission katalog, registrasi panel + policy di provider.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PurchaseRequestTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/PurchaseRequestFactory.php \
  database/factories/PurchaseRequestLineFactory.php \
  tests/Feature/Procurement/PurchaseRequestTest.php
git commit -m "feat: MRQ purchase request dengan baris material master dan nomor dokumen"
```

### Task 2: `MaterialApproval` submittal dengan sertifikat dan approval handler `material_approval`

**Files:**
- Create: `app/Domains/Procurement/Models/MaterialApproval.php`, `app/Domains/Procurement/Services/MaterialApprovalService.php`, `app/Domains/Procurement/Approvals/MaterialApprovalApprovalHandler.php`, `app/Domains/Procurement/Policies/MaterialApprovalPolicy.php`, `app/Domains/Procurement/Filament/Resources/MaterialApprovalResource.php` (+ pages; aksi attach sertifikat + submit approval)
- Create: migrasi tabel `material_approvals`; `database/factories/MaterialApprovalFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.material-approvals.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy + registrasi handler `MaterialApproval::class`)
- Test: `tests/Feature/Procurement/MaterialApprovalTest.php` (baru)

**Interfaces:**
- Consumes: pola handler `RabRevisionApprovalHandler` (implementasi `ApprovalSubjectHandler`, service diselesaikan lazy `app(...)` di dalam method) dan registrasi existing-nya di `PlatformServiceProvider::boot`; pola berkas `ShopDrawingService::submitForApproval` (`storeFile` → `attach` → `submit` lampiran, cleanup kunci kanonis bila `attach` gagal, seluruh pemeriksaan bisnis sebelum `storeFile`); `DocumentAttachmentService::usableForGate(MaterialApproval::class, $id, 'material_certificate')`; `ApprovalService::submit(MaterialApproval::class, $id, 'material_approval', $actorId)` (maker ≠ checker, scope strict, dan satu baris audit approval ditegakkan di sana — service ini tidak menduplikasinya); `ApprovalRequestPolicy::submit` untuk gerbang UI pengajuan.
- Produces:
  - `App\Domains\Procurement\Models\MaterialApproval` (`material_approvals`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `material_id` FK `materials`, `rab_item_id` nullable FK `rab_items`, `purchase_request_line_id` nullable FK `purchase_request_lines`, `status` (`Draft`|`Submitted`|`Approved`|`Rejected` — konstanta `STATUS_DRAFT`/`STATUS_SUBMITTED`/`STATUS_APPROVED`/`STATUS_REJECTED`, default `Draft`), `approved_by` nullable FK `users`, `approved_at` nullable datetime, `rejection_reason` nullable, `notes` nullable. Relasi: `project()`, `material()`, `rabItem()`, `purchaseRequestLine()`, `approver(): BelongsTo<User>` (FK `approved_by`), `certificates(): MorphMany<DocumentAttachment>` (terfilter `type = 'material_certificate'`, terbaru dulu, pola `RabItem::technicalSpecifications()`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Procurement\Services\MaterialApprovalService`:
    ```php
    public function create(array $data, User $actor): MaterialApproval; // $data: project_id, material_id, rab_item_id?, purchase_request_line_id?, notes?
    public function attachCertificate(int $materialApprovalId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment;
    public function submitForApproval(int $materialApprovalId, User $actor): ApprovalRequest;
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void;   // hanya handler
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void; // hanya handler
    public function existsApprovedFor(int $materialId, int $projectId, ?int $rabItemId, ?int $purchaseRequestLineId): bool;
    public function assertApprovedFor(int $materialId, int $projectId, ?int $rabItemId, ?int $purchaseRequestLineId): void;
    ```
    Semantik dikunci:
    - Scope + Closed: semua method mutasi memeriksa aktor `withinScope` strict terhadap proyek/submittal dan proyek tidak `Closed` sebelum tulis/`storeFile`/pengajuan (pelanggaran scope → `AuthorizationException`).
    - `create`: material wajib dapat dipakai untuk penugasan baru (ada, tidak terarsip, aktif, se-scope proyek — else `MATERIAL_NOT_USABLE`); `rab_item_id` bila terisi se-proyek dan tidak terarsip else `RAB_ITEM_NOT_USABLE`; `purchase_request_line_id` bila terisi wajib menunjuk baris dari MRQ berstatus `Submitted` (bukan `Draft`/`Cancelled`), material barisnya sama dengan `material_id` submittal (else `DomainException('MATERIAL_APPROVAL_MATERIAL_MISMATCH')`), se-proyek (else `MATERIAL_APPROVAL_MATERIAL_MISMATCH`). Submittal disimpan `Draft`. Tidak ada pemeriksaan `is_critical` pada pembuatan submittal (submittal untuk material non-kritis boleh dibuat; gate PO-lah yang hanya menuntutnya untuk material kritis — Task 4).
    - `attachCertificate`: submittal wajib `Draft` atau `Rejected` (selain itu `DomainException('MATERIAL_APPROVAL_NOT_ATTACHABLE')`); urutan pola shop drawing dalam `runWith(scope submittal, aktor)`: `storeFile($file, companyId)` → `attach(MaterialApproval::class, $id, 'material_certificate', $key, $actorId, $issuer, $project->code, $branchId, $projectId)` (nomor register memakai kode proyek) dengan cleanup kunci kanonis bila `attach` gagal → `submit(attachmentId, actorId)`; mengembalikan lampiran berstatus `Submitted`.
    - `submitForApproval`: hanya dari `Draft` atau `Rejected` (selain itu `DomainException('MATERIAL_APPROVAL_NOT_SUBMITTABLE')`); wajib ada sertifikat memenuhi gate — `usableForGate(MaterialApproval::class, $id, 'material_certificate')` — else `DomainException('MATERIAL_CERTIFICATE_REQUIRED')` (sertifikat `Draft`/`Rejected`/`Superseded` tidak memenuhi, pola `GATE_STATUSES` existing). Mengikuti pola `RabRevisionService::submitForApproval`: dalam satu transaksi tulis status `Submitted` (audit manual `submitted`, suppress observer) lalu `ApprovalService::submit(..., 'material_approval', ...)`. Pengajuan kedua saat request masih `Pending` ditolak guard existing `APPROVAL_ALREADY_PENDING`.
    - `markApprovedByApproval`/`markRejectedByApproval`: pola `RabRevisionService::markApprovedByApproval` — muat terkunci `lockForUpdate`, wajib berstatus `Submitted` else `DomainException('MATERIAL_APPROVAL_NOT_SUBMITTED')`; efek berurutan `Approved` + `approved_by`/`approved_at` + `rejection_reason` null, atau `Rejected` + `rejection_reason`; tepat satu baris audit manual (`approved`/`rejected`) via `runWith(scope submittal, aktor)`. Hanya dipanggil handler approval, tidak oleh resource/service lain.
    - `existsApprovedFor`: benar hanya bila ada submittal `Approved` dengan `material_id` dan `project_id` sama persis, **dan** kondisi opsional berikut: parameter rab null → submittal wajib `rab_item_id` null; parameter rab terisi → submittal `rab_item_id` null **atau** sama dengan parameter. Kondisi yang sama untuk parameter baris MRQ terhadap `purchase_request_line_id`. (Submittal umum per material+proyek karenanya menaungi baris spesifik; submittal spesifik tidak menaungi baris lain.) `assertApprovedFor` melempar `DomainException('MATERIAL_APPROVAL_REQUIRED')` bila `existsApprovedFor` false — inilah satu-satunya pemeriksaan gate Task 4.
  - `App\Domains\Procurement\Approvals\MaterialApprovalApprovalHandler implements ApprovalSubjectHandler`: `onApproved` → `app(MaterialApprovalService::class)->markApprovedByApproval($request, $actorId)`; `onRejected` → `…->markRejectedByApproval($request, $actorId, $reason)` (lazy `app(...)`, pola `RabRevisionApprovalHandler`, menghindari siklus konstruksi provider). Didaftarkan di `PlatformServiceProvider::boot`: `app(ApprovalSubjectHandlerRegistry::class)->register(MaterialApproval::class, app(MaterialApprovalApprovalHandler::class))`.
  - Policy: `viewAny`/`view` oleh `procurement.material-approvals.view` (+ `withinReadScope`); `create` oleh `.create`; `update` oleh `.update` + strict + proyek bukan `Closed`; method `submit(User $user, MaterialApproval $approval): bool` oleh `approvals.requests.submit` existing + strict + bukan `Closed` (gerbang aksi UI; penegakan sesungguhnya di service + `ApprovalService`).
  - Resource: create page memanggil service (proyek mengecualikan `Closed`, select material aktif se-scope, RabItem terfilter proyek, baris MRQ hanya dari MRQ `Submitted`); halaman view menampilkan sertifikat (nomor register/revisi/status) dengan aksi `attach_certificate` (FileUpload + issuer → service, visible bila status `Draft`/`Rejected` + `can update`) dan aksi `submit_approval` (visible bila `Draft`/`Rejected` + `can submit`); **tidak ada** aksi approve/reject langsung di resource (keputusan hanya lewat inbox `ApprovalService`, pola existing).

- [ ] **Step 1: Tulis failing test**

```php
public function test_certificate_attach_and_approval_lifecycle_marks_submittal_approved(): void
{
    Storage::fake('s3');
    // Company/proyek/material kritis/aktor site + PM (pola user() lokal).
    // seedDefault('material_approval', company, [['role' => 'Project Manager', ...]]).
    $ma = app(MaterialApprovalService::class)->create([
        'project_id' => $project->id, 'material_id' => $material->id,
    ], $site);
    $this->assertSame('Draft', $ma->status);

    // Submit tanpa sertifikat: ditolak sebelum approval dibuat.
    try {
        app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
        $this->fail('Submit tanpa sertifikat harus MATERIAL_CERTIFICATE_REQUIRED.');
    } catch (DomainException $e) {
        $this->assertSame('MATERIAL_CERTIFICATE_REQUIRED', $e->getMessage());
    }

    $cert = app(MaterialApprovalService::class)->attachCertificate(
        $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh');
    $this->assertSame('material_certificate', $cert->type);
    $this->assertSame(MaterialApproval::class, $cert->attachable_type);
    $this->assertSame('Submitted', $cert->status);

    $request = app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
    $this->assertSame('material_approval', $request->subject_key);
    app(ApprovalService::class)->approve($request->id, $pm->id);
    $this->assertSame('Approved', $ma->fresh()->status);
    $this->assertSame($pm->id, $ma->fresh()->approved_by);
    $this->assertTrue(app(MaterialApprovalService::class)->existsApprovedFor(
        $material->id, $project->id, null, null));
}

public function test_maker_cannot_approve_own_material_approval_and_rejection_is_recorded(): void
{
    // Site mengajukan (sebagai maker sekaligus berperan PM pada setup kedua),
    // approve atas nama maker -> DomainException SELF_APPROVAL_FORBIDDEN
    // dari ApprovalService existing. Jalur kedua: PM reject dengan alasan ->
    // status Rejected + rejection_reason terisi; submit ulang dari Rejected
    // membuat ApprovalRequest baru dan dapat di-approve checker lain.
}
```

Tambahan wajib di file yang sama: `test_gate_matching_specificity` (`existsApprovedFor` — approval umum (rab null) menaungi panggilan ber-rab; approval spesifik RabItem A **tidak** menaungi panggilan RabItem B maupun panggilan tanpa rab; approval `Submitted`/`Rejected` tidak pernah memenuhi), `test_attach_certificate_failure_leaves_no_orphan_objects` (kegagalan sesudah `storeFile` — pola `ShopDrawingService` — disk kosong, pola Task 2 Tahap 3), `test_closed_project_rejects_create_attach_and_submit` (`PROJECT_CLOSED` sebelum `storeFile`), dan test scope strict keputusan: aktor terikat cabang B tidak dapat approve submittal cabang A/level-company cabang lain (`AuthorizationException` dari `ApprovalService`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=MaterialApprovalTest`
Expected: FAIL — model/service/handler `MaterialApproval` belum ada; ApprovalService belum mengenal subjeknya.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (konstanta status + relasi `certificates()` terfilter), service sesuai urutan Interfaces (attach pola shop drawing termasuk cleanup, submit pola rab_revision termasuk satu transaksi status+pengajuan), handler lazy, registrasi handler + policy di provider, policy, resource lewat service, permission katalog, registrasi panel.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=MaterialApprovalTest`
Run: `php artisan test --filter=ApprovalEngineTest`
Run: `php artisan test --filter=ShopDrawingTest`
Expected: PASS semuanya (ApprovalEngine existing tetap hijau — handler baru tidak mengubah perilaku subjek attachment/rab).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/PlatformServiceProvider.php app/Providers/Filament/AdminPanelProvider.php \
  database/migrations database/factories/MaterialApprovalFactory.php \
  tests/Feature/Procurement/MaterialApprovalTest.php
git commit -m "feat: material approval submittal dengan sertifikat dan handler material_approval"
```

### Task 3: PO material `Draft` dengan baris, total bcmath, dan guard penugasan

**Files:**
- Create: `app/Domains/Procurement/Models/PurchaseOrder.php`, `app/Domains/Procurement/Models/PurchaseOrderLine.php`
- Create: `app/Domains/Procurement/Services/PurchaseOrderService.php` (hanya `createDraft` material + `updateDraftLines` pada task ini), `app/Domains/Procurement/Policies/PurchaseOrderPolicy.php`, `app/Domains/Procurement/Policies/PurchaseOrderLinePolicy.php`, `app/Domains/Procurement/Filament/Resources/PurchaseOrderResource.php` (+ pages create/edit Draft; aksi issue/cancel ditambah Task 4)
- Create: migrasi tabel `purchase_orders`, `purchase_order_lines`; `database/factories/PurchaseOrderFactory.php`, `database/factories/PurchaseOrderLineFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.purchase-orders.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (kedua policy)
- Test: `tests/Feature/Procurement/PurchaseOrderTest.php` (baru; bagian issue di file yang sama ditambah Task 4)

**Interfaces:**
- Consumes: Task 1 (`PurchaseRequestService` — baris MRQ `Submitted` sebagai rujukan), Task 2 tidak dikonsumsi task ini selain model fakturnya tidak dibutuhkan (Draft PO sengaja boleh memuat material kritis tanpa approval — gate di Task 4 `issue()`); pola validasi uang `TenderService::requirePositiveMoney`/`decimalString`; pola total turunan `RabRevision::totalAmount()` (bcadd per baris 2dp).
- Produces:
  - `App\Domains\Procurement\Models\PurchaseOrder` (`purchase_orders`): `company_id`, `branch_id` nullable (turunan proyek), `project_id` FK NOT NULL, `contract_id` nullable FK `contracts`, `type` (`material`|`subcontractor` — konstanta `TYPE_MATERIAL`/`TYPE_SUBCONTRACTOR`), `supplier_id` nullable FK `suppliers`, `subcontractor_id` nullable FK `subcontractors`, `number` **nullable** unik (terisi hanya saat `Issued`, Task 4), `status` (`Draft`|`Issued`|`Completed`|`Cancelled` — konstanta `STATUS_DRAFT`/`STATUS_ISSUED`/`STATUS_COMPLETED`/`STATUS_CANCELLED`, default `Draft`), `currency_code` (default mata uang proyek), `exchange_rate_to_project` nullable decimal(18,6) (snapshot Task 4; null selama Draft), `order_date` date, `issued_by` nullable FK `users`, `issued_at` nullable datetime, `notes` nullable. Relasi: `project()`, `contract()`, `supplier()`, `subcontractor()`, `issuer(): BelongsTo<User>` (FK `issued_by`), `lines(): HasMany<PurchaseOrderLine>` (terurut `id`). Method `totalAmount(): string` = jumlah `bcadd` seluruh `computedAmount()` baris, ternormalisasi 2dp (diturunkan per query relasi, pola `RabRevision::totalAmount()` — tidak ada kolom total tersimpan). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Procurement\Models\PurchaseOrderLine` (`purchase_order_lines`): `company_id`, `branch_id` nullable (turunan header), `purchase_order_id` FK cascade, `material_id` nullable FK (wajib untuk PO material, wajib null untuk PO subkon — Task 5), `rab_item_id` nullable FK, `purchase_request_line_id` nullable FK (hanya PO material), `unit_id` nullable FK (snapshot `material.unit_id` untuk material; snapshot `rab_item.unit_id` untuk subkon), `quantity` decimal(18,4) (`> 0`), `unit_price` decimal(18,2) (`>= 0` setelah normalisasi, lihat semantik), `received_quantity` decimal(18,4) default `0.0000` (progres penerimaan material, Task 7), `certified_quantity` decimal(18,4) default `0.0000` (progres sertifikasi subkon, Task 9). Method `computedAmount(): string` = `bcmul(quantity, unit_price, 2)` (pola `RabItem::computedAmount()`). Relasi: `purchaseOrder()`, `material()`, `rabItem()`, `purchaseRequestLine()`, `unit()`. Trait sama dengan header.
  - `App\Domains\Procurement\Services\PurchaseOrderService` (subset task ini):
    ```php
    public function createDraft(array $data, User $actor): PurchaseOrder; // PO material; $data: project_id, contract_id?, supplier_id, currency_code?, order_date, notes?, lines[] = list<array{material_id, rab_item_id?, purchase_request_line_id?, quantity, unit_price}>
    public function updateDraftLines(int $purchaseOrderId, array $data, User $actor): PurchaseOrder; // header (supplier/contract/currency/order_date/notes) + ganti seluruh lines; hanya Draft
    ```
    Semantik dikunci:
    - Scope + Closed seperti Task 1 (strict `withinScope`, `PROJECT_CLOSED` sebelum tulis apa pun); pemeriksaan ini **tidak** dialokasikan nomor apa pun pada tahap Draft (`number` tetap null — penomoran adalah milik terbit Task 4).
    - Validasi header: proyek ada/tidak trashed/tidak Closed; `supplier_id` wajib (PO material) dan dapat dipakai (ada, tidak terarsip, aktif, se-scope proyek) else `DomainException('SUPPLIER_NOT_USABLE')`; `contract_id` bila terisi wajib kontrak milik proyek yang sama (`contracts.project_id === project_id`) dan tidak terarsip else `DomainException('CONTRACT_OUT_OF_SCOPE')`; `currency_code` kosong memakai `projects.currency_code`, bila terisi wajib sama dengan default currency service **atau** ada di tabel `currencies` (pola `ProjectService`/`TenderService`) else `ValidationException` field `currency_code`; `order_date` wajib parse ketat Y-m-d pola Task 1 else `ValidationException` field `order_date`.
    - Validasi baris per baris (tanpa tulis): material dapat dipakai (`MATERIAL_NOT_USABLE`, pola Task 1); `rab_item_id` bila terisi se-proyek tidak terarsip (`RAB_ITEM_NOT_USABLE`); `purchase_request_line_id` bila terisi wajib: baris MRQ ada, MRQ induknya `Submitted` dan proyeknya sama, material baris sama dengan material baris PO (else `DomainException('PURCHASE_ORDER_LINE_MATERIAL_MISMATCH')`), dan bila keduanya terisi `rab_item_id` baris PO sama dengan baris MRQ (else `DomainException('PURCHASE_ORDER_LINE_RAB_MISMATCH')`); `quantity` skala 4 `> 0` else `ValidationException` field `lines.{i}.quantity`; `unit_price` dinormalisasi bcmath 2dp pola `decimalString` `TenderService` dan menerima nol (bukan `requirePositiveMoney` apa adanya yang menolak `<= 0`): non-numerik/negatif → `ValidationException` field `lines.{i}.unit_price` (harga nol dibolehkan untuk baris material — penerimaan bernilai nol tidak menimbulkan hutang, Task 9 menghitungnya apa adanya).
    - Guard anti-over-order per baris MRQ: jumlah qty seluruh baris PO (status selain `Cancelled`, termasuk baris-baris baru dalam payload ini sendiri) yang merujuk `purchase_request_line_id` yang sama tidak boleh melampaui `quantity` baris MRQ (bccomp skala 4) else `DomainException('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY')`. `updateDraftLines` mengecualikan baris PO ini sendiri dari hitungan lama lalu memvalidasi payload baru secara utuh.
    - `createDraft` menulis header `Draft` type `material` + seluruh baris dalam satu transaksi; `updateDraftLines` hanya dari `Draft` (`DomainException('PURCHASE_ORDER_NOT_DRAFT')` selain itu) mengganti header terpilih + seluruh baris dalam satu transaksi. Audit mengikuti observer generik untuk create, dan satu baris manual tidak diperlukan pada updateDraftLines tahap ini (perubahan Draft adalah perubahan data biasa yang terekam before/after observer — dinyatakan eksplisit agar implementor tidak mengarang event domain untuk edit Draft).
  - Policies: `viewAny`/`view` oleh `procurement.purchase-orders.view` (+ lenient); `create` oleh `.create`; `update` oleh `.update` + strict + bukan `Closed` (gerbang edit Draft dan — mulai Task 4 — aksi issue/cancel). Line policy mengikuti header.
  - Resource: create page memanggil `createDraft` (proyek mengecualikan `Closed`; supplier hanya opsi aktif se-scope proyek via closure; repeater lines material/RabItem terfilter proyek/baris MRQ `Submitted` proyek terpilih); halaman edit hanya untuk `Draft` memanggil `updateDraftLines` menampilkan `total` turunan dari `totalAmount()`; **tidak ada** aksi issue/cancel pada task ini (Task 4) dan tidak ada `DeleteAction` generik.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_draft_material_po_without_number_and_with_derived_total(): void
{
    // Company/proyek IDR/supplier aktif/material dua buah (satu kritis,
    // satu tidak — kritis sengaja tanpa MaterialApproval: Draft memang boleh).
    $po = app(PurchaseOrderService::class)->createDraft([
        'project_id' => $project->id, 'supplier_id' => $supplier->id,
        'order_date' => '2026-03-06',
        'lines' => [
            ['material_id' => $kritikal->id, 'quantity' => '60.0000', 'unit_price' => '150000.00'],
            ['material_id' => $biasa->id, 'quantity' => '5.0000', 'unit_price' => '25000.00'],
        ],
    ], $actor);

    $this->assertNull($po->number);
    $this->assertSame('Draft', $po->status);
    $this->assertSame('material', $po->type);
    $this->assertSame('IDR', $po->currency_code);
    $this->assertNull($po->exchange_rate_to_project);
    // 60 x 150000.00 + 5 x 25000.00, bcmath 2dp pola RabRevision::totalAmount().
    $this->assertSame('9125000.00', $po->totalAmount());
}

public function test_over_order_against_request_line_and_mismatches_are_rejected(): void
{
    // MRQ Submitted satu baris qty 100. PO baris rujuk baris MRQ qty 60 pada
    // create pertama lolos; PO kedua (atau baris kedua dalam payload yang sama)
    // qty 50 -> DomainException PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY.
    // Material lain pada baris rujukan MRQ -> PURCHASE_ORDER_LINE_MATERIAL_MISMATCH.
    // order_date '2026-02-30' -> ValidationException field order_date, dan
    // tidak ada baris purchase_orders baru terpersist untuk semua penolakan ini.
}
```

Tambahan wajib di file yang sama: `test_supplier_archived_inactive_or_cross_scope_is_rejected` (`SUPPLIER_NOT_USABLE` untuk supplier terarsip, `is_active=false`, dan company lain), `test_contract_of_other_project_is_rejected` (`CONTRACT_OUT_OF_SCOPE`), `test_update_draft_lines_only_in_draft_and_closed_project_rejects` (`PURCHASE_ORDER_NOT_DRAFT` sesudah status diubah pabrikan ke `Issued` lewat factory; proyek `Closed` → `PROJECT_CLOSED`), `test_cross_scope_actor_cannot_create_draft` (`AuthorizationException`), dan test Livewire `CreatePurchaseOrder` (Draft terpersist dengan `number` null).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PurchaseOrderTest`
Expected: FAIL — model/service PO belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model (konstanta type/status, `totalAmount()`/`computedAmount()` bcmath), subset service (validasi header/baris + guard over-order + satu transaksi create/update), kedua policy, resource create/edit Draft lewat service, permission katalog, registrasi panel + policy di provider. Jangan buat `issue()`/`cancel()` pada task ini.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PurchaseOrderTest`
Run: `php artisan test --filter=PurchaseRequestTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/PurchaseOrderFactory.php \
  database/factories/PurchaseOrderLineFactory.php \
  tests/Feature/Procurement/PurchaseOrderTest.php
git commit -m "feat: PO material draft dengan baris dan total turunan bcmath"
```

### Task 4: Penerbitan PO material — gate submittal, nomor P-12, snapshot kurs, dan cancel

**Files:**
- Modify: `app/Domains/Procurement/Services/PurchaseOrderService.php` (tambah `issue()` + `cancel()` + pemeriksaan ulang usability), `app/Domains/Procurement/Filament/Resources/PurchaseOrderResource.php` (aksi tabel/halaman `issue` + `cancel`)
- Test: `tests/Feature/Procurement/PurchaseOrderTest.php` (tambah test issue di file yang sama)

**Interfaces:**
- Consumes: Task 2 `MaterialApprovalService::assertApprovedFor(int $materialId, int $projectId, ?int $rabItemId, ?int $purchaseRequestLineId): void`; `CurrencyService::snapshotRate(poCurrency, projectCurrency, orderDate, companyId)` existing (hasil 6dp atau null); `DocumentNumberService::next(..., 'purchase_order', at: order_date)`; pola urutan validasi → nomor → transaksi dari Task 1. `issue()` **tidak** memanggil `PeriodLockService::ensureOpen` — `order_date` adalah tanggal komitmen, bukan posting periode (Global Constraints: titik posting adalah penerimaan/movement/hutang; pola sama dengan kontrak bertanggal Tahap 2).
- Produces:
  - `PurchaseOrderService::issue(int $purchaseOrderId, User $actor): PurchaseOrder` dan `::cancel(int $purchaseOrderId, User $actor): PurchaseOrder`. (Task 5 memperluas `issue()` untuk PO subkon tanpa mengubah signature.)
  - Urutan `issue()` dikunci persis (semua pemeriksaan sebelum alokasi nomor):
    1. Muat PO tanpa global scope; aktor `withinScope` strict terhadap PO (else `AuthorizationException`); proyek tidak `Closed` (`PROJECT_CLOSED`).
    2. Status wajib `Draft` else `DomainException('PURCHASE_ORDER_NOT_DRAFT')`; PO wajib ≥ 1 baris (baris hanya bisa kosong bila factory/database dimanipulasi) else `DomainException('PURCHASE_ORDER_NO_LINES')`.
    3. Pemeriksaan ulang usability saat terbit: supplier masih dapat dipakai (`SUPPLIER_NOT_USABLE`), `contract_id` bila terisi masih kontrak proyek yang sama dan tidak terarsip (`CONTRACT_OUT_OF_SCOPE`), dan per baris material masih dapat dipakai (`MATERIAL_NOT_USABLE`).
    4. **Gate material-kritis:** untuk setiap baris material dengan `material.is_critical === true` *saat ini* (dibaca segar dari master, bukan snapshot Draft), panggil `MaterialApprovalService::assertApprovedFor(materialId, projectId, line.rab_item_id, line.purchase_request_line_id)` — kegagalan pertama melempar `DomainException('MATERIAL_APPROVAL_REQUIRED')` sebelum nomor.
    5. Snapshot kurs: `$rate = snapshotRate(po.currency_code, project.currency_code, orderDate, companyId)`; null → `DomainException('EXCHANGE_RATE_NOT_FOUND')` sebelum nomor (mata uang sama selalu `'1.000000'` dari service existing).
    6. `next(companyId, branchId, project.code, 'purchase_order', at: orderDate)` — nomor tahun mengikuti `order_date`.
    7. Satu `DB::transaction`: kunci PO `lockForUpdate`, periksa ulang status masih `Draft` di dalam kunci (else `PURCHASE_ORDER_NOT_DRAFT`), tulis `Issued` + `number` + `exchange_rate_to_project = bcadd($rate, '0', 6)` + `issued_by`/`issued_at`; satu baris audit manual event `issued` (suppress observer generik). Baris PO beku sesudah langkah ini (`updateDraftLines` Task 3 menolak non-Draft).
  - `cancel()` — **aturan final** (implementasi bertahap per lahirnya tabel, dinyatakan eksplisit agar setiap commit tetap hijau): dari `Draft` selalu boleh. Dari `Issued` hanya bila belum ada `GoodsReceipt` apa pun (Draft maupun Confirmed) yang merujuk PO ini **dan** belum ada `Payable` apa pun untuk PO ini, else `DomainException('PURCHASE_ORDER_NOT_CANCELLABLE')`; dari `Completed`/`Cancelled` selalu ditolak kode yang sama. Karena tabel penerimaan/hutang lahir pada Task 7/9, primary `cancel()` pada task ini semula hanya mengizinkan `Draft` (dari `Issued` → `PURCHASE_ORDER_NOT_CANCELLABLE`); **Task 7 wajib memperluasnya** dengan pemeriksaan `GoodsReceipt` dan **Task 9** dengan pemeriksaan `Payable` pada method yang sama (keduanya tercantum di Files task masing-masing dengan test penahannya) — implementor Task 4 tidak menulis query ke tabel yang belum ada. Efek `Cancelled` + audit manual `cancelled`; nomor yang sudah terbit tidak pernah dipakai ulang (spec §5.6) dan PO `Cancelled` dikecualikan dari seluruh hitungan kumulatif task lain.
  - Resource: aksi `issue` (visible bila `Draft` + `can update`) dan `cancel` (visible bila `Draft`/`Issued` + `can update`) pada tabel dan halaman view; halaman edit Draft tetap gated seperti Task 3.

- [ ] **Step 1: Tulis failing test**

```php
public function test_issue_critical_line_without_approved_material_approval_is_rejected_before_number(): void
{
    // Draft PO material kritis (tanpa submittal) + baris material non-kritis.
    $draft = /* createDraft seperti Task 3 */;
    try {
        app(PurchaseOrderService::class)->issue($draft->id, $actor);
        $this->fail('PO kritis tanpa MaterialApproval Approved harus ditolak saat terbit.');
    } catch (DomainException $e) {
        $this->assertSame('MATERIAL_APPROVAL_REQUIRED', $e->getMessage());
    }
    $this->assertNull($draft->fresh()->number);
    $this->assertSame('Draft', $draft->fresh()->status);
    $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_ORDER')->count());

    // Submittal Submitted (bukan Approved) untuk material+proyek yang sama
    // tetap tidak membuka gate. Sesudah di-approve checker, issue yang sama
    // berhasil dan nomor pertama bucket ini adalah 000001 (tidak terbakar).
    $ma = /* buat submittal kritis, attach sertifikat */ ;
    app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
    $this->expectException(DomainException::class);
    $this->expectExceptionMessage('MATERIAL_APPROVAL_REQUIRED');
    app(PurchaseOrderService::class)->issue($draft->id, $actor);
}
```
Lanjutan dalam test yang sama (setelah approve checker `Project Manager` via `ApprovalService`): `$issued = issue(...)` → `assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number)`, `exchange_rate_to_project === '1.000000'` (IDR→IDR), `issued_by` tercatat.

```php
public function test_material_flipped_to_critical_after_draft_blocks_issue_without_approval(): void
{
    // Draft berisi material non-kritis; Engineering menandai kritis lewat
    // MaterialService::updateCriticality sesudah Draft dibuat.
    // issue() -> MATERIAL_APPROVAL_REQUIRED, number tetap null.
}

public function test_non_critical_only_po_issues_without_any_material_approval(): void
{
    // PO hanya material is_critical=false: issue langsung berhasil —
    // material master non-kritis terbukti tidak digate (kriteria §12 Tahap 4).
}
```

Tambahan wajib di file yang sama: `test_issue_rechecks_party_and_material_usability_at_issue_time` (Review Focus #5: supplier diarsipkan/nonaktif antara Draft dan issue → `SUPPLIER_NOT_USABLE` sebelum nomor; material diarsipkan → `MATERIAL_NOT_USABLE`), `test_issue_snapshots_exchange_rate_and_rejects_missing_rate_before_number` (PO USD pada proyek IDR dengan baris `exchange_rates` efektif → snapshot 6dp tersimpan; tanpa rate → `EXCHANGE_RATE_NOT_FOUND` dan registry PURCHASE_ORDER kosong), `test_issued_po_lines_are_frozen_and_cancel_rules` (`updateDraftLines` pada `Issued` → `PURCHASE_ORDER_NOT_DRAFT`; cancel dari `Draft` berhasil menjadi `Cancelled`; cancel dari `Issued` pada tahap ini → `PURCHASE_ORDER_NOT_CANCELLABLE` — aturan `Issued` lengkap dipin Task 7/9 sesuai staging Interfaces; issue kedua pada PO yang sama → `PURCHASE_ORDER_NOT_DRAFT`), dan `test_closed_project_rejects_issue_before_numbering`.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PurchaseOrderTest`
Expected: FAIL — `issue()`/`cancel()` belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambahkan `issue()` persis urutan Interfaces (pemeriksaan ulang usability → gate per baris kritis → snapshot kurs → nomor → transaksi terkunci) dan `cancel()` dengan pemeriksaan penerimaan/hutang penuh, beserta aksi resource. Jangan sentuh `createDraft`/`updateDraftLines` Task 3 selain bila test lama patah.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PurchaseOrderTest`
Run: `php artisan test --filter=MaterialApprovalTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement/Services/PurchaseOrderService.php \
  app/Domains/Procurement/Filament/Resources/PurchaseOrderResource.php \
  tests/Feature/Procurement/PurchaseOrderTest.php
git commit -m "feat: penerbitan PO material dengan gate submittal nomor dan snapshot kurs"
```

### Task 5: PO subkontraktor per `RabItem` pekerjaan

**Files:**
- Modify: `app/Domains/Procurement/Services/PurchaseOrderService.php` (tambah `createSubcontractorDraft()`; perluas `issue()` untuk type `subcontractor` — gate Task 4 dilewati karena tidak ada baris material), `app/Domains/Procurement/Filament/Resources/PurchaseOrderResource.php` (form/aksi subkon: field subkontraktor, baris RabItem wajib)
- Test: `tests/Feature/Procurement/SubcontractorPurchaseOrderTest.php` (baru)

**Interfaces:**
- Consumes: Task 3–4 (model, validasi header/baris, `issue()`/`cancel()`); master `Subcontractor` (`is_active`, `specialization` — spesialisasi **tidak** digerbang sebagai syarat, hanya data master); `RabItem.volume` sebagai batas kumulatif.
- Produces:
  - `PurchaseOrderService::createSubcontractorDraft(array $data, User $actor): PurchaseOrder` — `$data`: `project_id, contract_id?, subcontractor_id, currency_code?, order_date, notes?, lines[] = list<array{rab_item_id, quantity, unit_price}>`. Menghasilkan header `type = subcontractor`, `supplier_id` null, `subcontractor_id` terisi, `number` null, status `Draft`.
  - Semantik baris subkon dikunci: `rab_item_id` **wajib** per baris (kosong → `ValidationException` field `lines.{i}.rab_item_id`), se-proyek dan tidak terarsip (`RAB_ITEM_NOT_USABLE`); `material_id`/`purchase_request_line_id` pada payload baris diabaikan/ditolak — baris subkon tidak pernah bermaterial (payload berisi kunci itu dengan nilai terisi → `ValidationException` field terkait, dinyatakan eksplisit agar tidak ada baris hibrida); `unit_id` disnapshot dari `RabItem.unit_id`; `quantity` skala 4 `> 0` dan `unit_price` 2dp `>= 0` (pola validasi Task 3). Subkontraktor dapat dipakai (`SUBCONTRACTOR_NOT_USABLE` bila terarsip/nonaktif/lintas-scope). Header lain (contract/currency/order_date/Closed/scope) persis pola Task 3.
  - Guard volume RAB: jumlah qty seluruh baris subkon (PO type subkon status selain `Cancelled`, termasuk payload ini) per `rab_item_id` tidak boleh melampaui `RabItem.volume` (bccomp skala 4) else `DomainException('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME')`. `updateDraftLines` untuk PO subkon memakai validasi baris subkon yang sama dan mengecualikan PO-nya sendiri dari hitungan lama (route update membedakan type header yang sudah tersimpan — payload tidak dapat mengubah type).
  - `issue()` diperluas: untuk type `subcontractor`, langkah gate Task 4 dilewati (tidak ada material), pemeriksaan ulang usability memeriksa subkontraktor (`SUBCONTRACTOR_NOT_USABLE`), dan langkah nomor/snapshot/transaksi identik. PO subkon tidak pernah menjadi sumber `GoodsReceipt` (Task 7 hanya menerima PO `Issued` bertype material — penolakan eksplisit di sana); penyelesaiannya lewat sertifikasi Task 9 (`certified_quantity`), bukan penerimaan barang.
  - Resource: blok subkontraktor pada form create/edit PO (visibleOn type subcontractor bila pola form dua-jenis dipakai) atau halaman create khusus yang memanggil `createSubcontractorDraft` — implementor memilih satu pola dan menyatakan di test Livewire-nya; yang dikunci: create page subkon menghasilkan PO `type = subcontractor` teregister dan aksi `issue` yang sama berfungsi.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_and_issue_subcontractor_po_against_rab_item(): void
{
    // Proyek dengan RabItem approved volume '100.0000' (factory/store apa adanya
    // untuk volume; status revisi tidak digerbang Task 5 — Global Constraints).
    $po = app(PurchaseOrderService::class)->createSubcontractorDraft([
        'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
        'order_date' => '2026-03-07',
        'lines' => [['rab_item_id' => $item->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
    ], $actor);
    $this->assertSame('subcontractor', $po->type);
    $this->assertNull($po->number);

    $issued = app(PurchaseOrderService::class)->issue($po->id, $actor);
    $this->assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number);
    // Tidak ada MaterialApproval yang dibuat/dibutuhkan pada jalur subkon:
    $this->assertSame(0, MaterialApproval::query()->count());
    $this->assertSame('10000000.00', $issued->totalAmount());
}

public function test_subcontractor_quantity_cumulative_above_rab_volume_is_rejected(): void
{
    // PO subkon pertama 80 dari volume 100 lolos (Draft termasuk hitungan).
    // Baris/PO berikutnya 30 -> SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME.
    // Baris tanpa rab_item_id -> ValidationException lines.0.rab_item_id.
    // Subkontraktor terarsip -> SUBCONTRACTOR_NOT_USABLE.
}
```

Tambahan wajib di file yang sama: `test_subcontractor_usability_rechecked_at_issue` (subkon diarsipkan sesudah Draft → issue `SUBCONTRACTOR_NOT_USABLE` sebelum nomor), `test_material_line_keys_on_subcontractor_line_are_rejected`, dan test Livewire create subkon (header `type = subcontractor` terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=SubcontractorPurchaseOrderTest`
Expected: FAIL — `createSubcontractorDraft()` belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambahkan `createSubcontractorDraft()` + validasi baris subkon + guard volume RAB pada service, perluas `issue()` dengan cabang type (gate hanya untuk baris material), cabang validasi `updateDraftLines` berdasar type tersimpan, dan permukaan form subkon pada resource.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=SubcontractorPurchaseOrderTest`
Run: `php artisan test --filter=PurchaseOrderTest`
Expected: PASS (test PO material Task 3–4 tetap hijau tanpa diubah).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement/Services/PurchaseOrderService.php \
  app/Domains/Procurement/Filament/Resources/PurchaseOrderResource.php \
  tests/Feature/Procurement/SubcontractorPurchaseOrderTest.php
git commit -m "feat: PO subkontraktor per rab item dengan guard volume RAB"
```

### Task 6: Ledger `StockMovement` dan `StockService` — saldo turunan dan valuasi rata-rata tertimbang

**Files:**
- Create: `app/Domains/Procurement/Models/StockMovement.php`, `app/Domains/Procurement/Services/StockService.php`, `app/Domains/Procurement/Policies/StockMovementPolicy.php`, `app/Domains/Procurement/Filament/Resources/StockMovementResource.php` (+ pages list/view/create keluar)
- Create: migrasi tabel `stock_movements` (index komposit `project_id + material_id + currency_code`); `database/factories/StockMovementFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.stock-movements.view/create`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Procurement/StockServiceTest.php` (baru)

**Interfaces:**
- Consumes: `PeriodLockService::ensureOpen` untuk movement keluar manual; pola audit satu baris Tahap 1–3. **Tidak ada** tabel saldo/baris stok tersimpan dan tidak ada entitas gudang (keputusan File Structure).
- Produces:
  - `App\Domains\Procurement\Models\StockMovement` (`stock_movements`): `company_id`, `branch_id` nullable, `project_id` FK, `material_id` FK, `rab_item_id` nullable FK (alokasi pemakaian ke pekerjaan; terisi pada movement masuk dari baris PO ber-RabItem dan wajib pada movement keluar manual), `type` (`in`|`out`|`adjustment` — konstanta `TYPE_IN`/`TYPE_OUT`/`TYPE_ADJUSTMENT`), `quantity` decimal(18,4) **bertanda hanya untuk `adjustment`** (in/out selalu `> 0`), `unit_cost` decimal(18,4), `currency_code`, `movement_date` date, `source_type` nullable string (FQCN entitas sumber, mis. `GoodsReceipt::class`/`StockOpname::class`), `source_id` nullable int, `purchase_order_line_id` nullable FK, `goods_receipt_line_id` nullable FK, `notes` nullable, `created_by` FK `users`. Method `computedTotal(): string` = `bcmul(quantity, unit_cost, 2)` (bertanda mengikuti quantity). Trait `HasCompanyBranch` + `HasAuditLog` + `HasFactory` — sengaja **tanpa** `SoftDeletes` dan tanpa jalur update/delete (ledger append-only).
  - `App\Domains\Procurement\Services\StockService`:
    ```php
    public function onHandQuantity(int $projectId, int $materialId, string $currencyCode): string;
    public function averageCost(int $projectId, int $materialId, string $currencyCode): string;
    public function stockValue(int $projectId, int $materialId, string $currencyCode): string;
    public function issue(array $data, User $actor): StockMovement; // keluar manual ke pekerjaan; $data: project_id, material_id, rab_item_id, quantity, currency_code, movement_date, notes?
    public function recordReceiptIn(int $projectId, int $materialId, ?int $rabItemId, string $quantity, string $unitPrice, string $currencyCode, string $movementDate, int $purchaseOrderLineId, int $goodsReceiptLineId, int $goodsReceiptId, User $actor): StockMovement; // hanya GoodsReceiptService (domain sama)
    public function recordAdjustment(int $projectId, int $materialId, ?int $rabItemId, string $signedQuantity, string $unitCost, string $currencyCode, string $movementDate, string $sourceType, int $sourceId, User $actor, ?string $notes = null): StockMovement; // hanya StockOpnameService (domain sama)
    ```
    Semantik dan formula dikunci:
    - **Pool valuasi** adalah tripel (`project_id`, `material_id`, `currency_code`). `onHandQuantity` = jumlah bertanda seluruh movement pool (`in` +, `out` −, `adjustment` apa adanya), bcadd skala 4, selalu dihitung dari ledger (tidak ada kolom saldo). Fungsi baca ini murni tanpa pemeriksaan Closed (histori proyek `Closed` tetap dapat dibaca).
    - **Rata-rata tertimbang dari penerimaan** (spec §14.1 butir 9, harfiah “dari penerimaan” — bukan rata-rata bergerak neto sesudah keluar): `averageCost` = `totalInQty > 0 ? bcdiv(totalInValue, totalInQty, 4) : '0.0000'`, dengan `totalInQty`/`totalInValue` hanya dari movement `in` pool itu, `totalInValue = Σ bcmul(qty_in, unit_cost_in, 2)` per movement. `stockValue` = `bcmul(onHandQuantity, averageCost, 2)`.
    - `issue()` (satu-satunya pintu keluar manual): validasi tanpa tulis — scope strict aktor terhadap proyek; proyek tidak `Closed`; material dapat dipakai se-scope proyek (`MATERIAL_NOT_USABLE`); `rab_item_id` **wajib**, se-proyek, tidak terarsip (`RAB_ITEM_NOT_USABLE`); `quantity` skala 4 `> 0` (`ValidationException` field `quantity`); `movement_date` parse ketat Y-m-d (`ValidationException` field `movement_date`); lalu `ensureOpen(companyId proyek, branchId proyek, projectId, movementDate)` (**sebelum** tulis); lalu kecukupan: `quantity <= onHandQuantity(pool)` dengan bccomp skala 4 else `DomainException('STOCK_INSUFFICIENT')`. Tulis satu movement `out` dengan `unit_cost = averageCost(pool)` **sebelum** movement ini dibuat, `source_type = null`, `created_by = actor`; satu baris audit manual event `issued`? — nama event domain task ini adalah `stock_issued`, dinyatakan di Interfaces agar tidak improvisasi (observer generik ditekan, pola existing). Kecukupan dinilai terhadap total ledger pool saat posting (bukan as-of tanggal movement — dinyatakan sebagai keputusan builder; urutan kronologis antar-movement tidak digerbang melebihi pemeriksaan periode).
    - `recordReceiptIn(...)`: dipanggil `GoodsReceiptService::confirm` **di dalam transaksinya** (Task 7) setelah seluruh pemeriksaan penerimaan lolos; menulis satu movement `in` dengan `unit_cost = bcadd(unitPrice, '0', 4)`, `source_type = GoodsReceipt::class`, `source_id = $goodsReceiptId`. Tanpa pemeriksaan periode sendiri (tanggalnya sudah diperiksa pemanggil pada `received_date` yang sama).
    - `recordAdjustment(...)`: dipanggil `StockOpnameService::finalize` (Task 8) di dalam transaksinya; menulis satu movement `adjustment` dengan `quantity` bertanda persis argumen (pemanggil menolak nol sebelum memanggil), `unit_cost` argumen (pemanggil menghitung dari `averageCost`), `source_type`/`source_id` dari opname.
  - Policy: `viewAny`/`view` oleh `procurement.stock-movements.view` (+ lenient); `create` oleh `.create` (gerbang halaman create keluar; tidak ada `update`/`delete` sama sekali di policy/resource — ledger).
  - Resource: list/view menampilkan movement dengan total turunan `computedTotal()` dan kolom pool; halaman create hanya untuk movement **keluar** manual memanggil `StockService::issue` (proyek mengecualikan `Closed`, material aktif se-scope, RabItem terfilter proyek, currency select dari currency pool yang punya saldo untuk material terpilih bila mudah — bila tidak, currency input bebas divalidasi service terhadap kecukupan pool); tidak ada aksi edit/delete generik (`EditAction`/`DeleteAction` tidak dipasang).

- [ ] **Step 1: Tulis failing test**

```php
public function test_average_cost_is_receipt_weighted_and_issue_is_valued_at_pre_issue_average(): void
{
    // Dua penerimaan se-pool lewat recordReceiptIn (pintu yang sama yang
    // dipakai Task 7): 10.0000 @ '100.00' lalu 10.0000 @ '200.00', IDR.
    // averageCost = (10x100 + 10x200) / 20 = '150.0000'.
    // issue keluar 15.0000 ke RabItem proyek pada periode Open:
    //   movement.out.unit_cost === '150.0000', computedTotal === '2250.00',
    //   onHandQuantity === '5.0000', stockValue === '750.00'.
    // Sesudah issue, averageCost tetap '150.0000' (dari penerimaan, §14.1).
}

public function test_currency_pools_are_valued_separately(): void
{
    // Pool IDR terisi 10 @ 100; pool USD terisi 10 @ 10 — averageCost dan
    // onHandQuantity per currency tidak saling menular, dan issue USD
    // menolak bila saldo pool USD tidak cukup walau pool IDR besar.
}

public function test_issue_guard_insufficient_closed_strict_date_and_period(): void
{
    // issue > onHand -> STOCK_INSUFFICIENT tanpa baris baru;
    // movement_date '12/03/2026' -> ValidationException movement_date;
    // periode bulan movement Closed -> PERIOD_CLOSED; bulan tanpa baris
    // periode -> PERIOD_NOT_DEFINED; proyek Closed -> PROJECT_CLOSED;
    // rab_item_id kosong -> ValidationException rab_item_id;
    // aktor cabang lain -> AuthorizationException.
}
```

Catatan Step 1: pada task ini tabel `goods_receipt_lines` belum lahir (Task 7), jadi test mengisi `purchase_order_line_id` dari factory `PurchaseOrderLine` Task 3 dan `goods_receipt_line_id`/`goodsReceiptId` dengan integer arbitrer sebagai nilai kolom — kolom itu sengaja dibuat **tanpa** constraint FK pada migrasi Task 6 (FK-nya ditambah migrasi Task 7, lihat Step 3), agar ledger dapat diuji berdiri sendiri sekarang tanpa mengarang tabel penerimaan lebih awal.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=StockServiceTest`
Expected: FAIL — model/service stok belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi (tanpa `SoftDeletes`; FK proyek/material/rab_item sesuai Interfaces; `purchase_order_line_id` sebagai FK nullable ke `purchase_order_lines` yang sudah ada, sedangkan `goods_receipt_line_id` sebagai bigint nullable **tanpa** constraint FK pada task ini karena tabel `goods_receipt_lines` lahir Task 7 — FK-nya ditambah migrasi Task 7) + factory + model, `StockService` dengan formula dan signature Interfaces persis, policy, resource list/view/create-keluar, permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=StockServiceTest`
Run: `php artisan test --filter=PeriodLockTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/StockMovementFactory.php \
  tests/Feature/Procurement/StockServiceTest.php
git commit -m "feat: ledger stock movement dengan saldo turunan dan rata-rata tertimbang"
```

### Task 7: Penerimaan barang (`GoodsReceipt`) + surat jalan — stock-in saat confirm, partial, tanpa over-receipt

**Files:**
- Create: `app/Domains/Procurement/Models/GoodsReceipt.php`, `app/Domains/Procurement/Models/GoodsReceiptLine.php`, `app/Domains/Procurement/Services/GoodsReceiptService.php`, `app/Domains/Procurement/Policies/GoodsReceiptPolicy.php`, `app/Domains/Procurement/Policies/GoodsReceiptLinePolicy.php`, `app/Domains/Procurement/Filament/Resources/GoodsReceiptResource.php` (+ pages; aksi attach surat jalan + confirm)
- Create: migrasi tabel `goods_receipts`, `goods_receipt_lines` + migrasi penambah FK `stock_movements.goods_receipt_line_id → goods_receipt_lines.id` (menutup keputusan FK Task 6); `database/factories/GoodsReceiptFactory.php`, `database/factories/GoodsReceiptLineFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.goods-receipts.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (kedua policy), `app/Domains/Procurement/Services/PurchaseOrderService.php` (perluasan staging `cancel()` dari `Issued` dengan pemeriksaan keberadaan `GoodsReceipt`, per Interfaces Task 4)
- Test: `tests/Feature/Procurement/GoodsReceiptTest.php` (baru)

**Interfaces:**
- Consumes: `PurchaseOrder` Task 3–4 (`Issued`, type material, `number`, baris dengan `unit_price`/`currency_code` header); `StockService::recordReceiptIn` final Task 6 (termasuk parameter `goodsReceiptId`); pola berkas Task 2 (`attachDeliveryNote` meniru `attachCertificate`); `DocumentAttachmentService::usableForGate(GoodsReceipt::class, $id, 'delivery_note')`; `PeriodLockService::ensureOpen`. Hutang supplier **belum** dibuat pada task ini — titik integrasinya dinyatakan di Interfaces Task 9 yang memodifikasi `confirm()` yang sama (transaksi penerimaan menua bersama hasil akhir Task 9; test Task 7 mengunci stok/nomor/over-receipt, test Task 9 mengunci hutang).
- Produces:
  - `App\Domains\Procurement\Models\GoodsReceipt` (`goods_receipts`): `company_id`, `branch_id` nullable, `project_id` FK (denormalisasi dari PO), `purchase_order_id` FK, `number` nullable unik (terisi saat `Confirmed`), `status` (`Draft`|`Confirmed` — konstanta `STATUS_DRAFT`/`STATUS_CONFIRMED`, default `Draft`), `received_date` date, `delivery_note_no` nullable string (nomor surat jalan eksternal supplier, teks bebas), `confirmed_by` nullable FK `users`, `confirmed_at` nullable datetime, `notes` nullable. Relasi: `project()`, `purchaseOrder()`, `confirmer(): BelongsTo<User>` (FK `confirmed_by`), `lines(): HasMany<GoodsReceiptLine>`, `deliveryNotes(): MorphMany<DocumentAttachment>` (terfilter `delivery_note`). Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Procurement\Models\GoodsReceiptLine` (`goods_receipt_lines`): `company_id`, `branch_id` nullable, `goods_receipt_id` FK cascade, `purchase_order_line_id` FK, `quantity` decimal(18,4) (`> 0` — qty diterima pada penerimaan ini). Relasi: `goodsReceipt()`, `purchaseOrderLine()`. Trait sama dengan header. **Tidak ada** snapshot harga/material di baris ini: harga, material, RabItem, dan currency selalu dibaca dari baris PO (satu sumber kebenaran untuk stok-in dan hutang Task 9).
  - `App\Domains\Procurement\Services\GoodsReceiptService`:
    ```php
    public function createDraft(array $data, User $actor): GoodsReceipt; // $data: purchase_order_id, received_date, delivery_note_no?, notes?, lines[] = list<array{purchase_order_line_id, quantity}>
    public function replaceLines(int $goodsReceiptId, array $lines, User $actor): GoodsReceipt; // hanya Draft
    public function attachDeliveryNote(int $goodsReceiptId, UploadedFile $file, User $actor): DocumentAttachment;
    public function confirm(int $goodsReceiptId, User $actor): GoodsReceipt;
    ```
    Semantik dikunci:
    - Scope + Closed seperti task sebelumnya (strict terhadap penerimaan/PO/proyek; `PROJECT_CLOSED` sebelum `storeFile`/nomor/tulis).
    - `createDraft`/`replaceLines`: PO wajib ada dan bertype `material` (PO subkon → `DomainException('GOODS_RECEIPT_REQUIRES_MATERIAL_PO')`); `received_date` parse ketat Y-m-d (`ValidationException` field `received_date`); ≥ 1 baris (`DomainException('GOODS_RECEIPT_NO_LINES')`); setiap `purchase_order_line_id` milik PO itu (else `DomainException('GOODS_RECEIPT_LINE_OUT_OF_SCOPE')`) dan tidak duplikat dalam payload (baris yang sama digabung pemanggil — duplikat ditolak kode yang sama); `quantity` skala 4 `> 0` (`ValidationException` field `lines.{i}.quantity`). PO boleh masih `Draft` pada pembuatan penerimaan Draft (penerimaan disiapkan mendahului terbit dibolehkan sebagai Draft, tetapi `confirm` menolak PO yang belum `Issued` — di bawah). Draft penerimaan **tidak** menggerakkan stok, `received_quantity`, maupun nomor.
    - `attachDeliveryNote`: penerimaan wajib `Draft` (selain itu `DomainException('GOODS_RECEIPT_NOT_DRAFT')`); pola berkas Task 2 persis (`storeFile` → `attach(..., 'delivery_note', ..., $project->code, $branchId, $projectId)` dengan cleanup kunci kanonis bila gagal → `submit` lampiran); mengembalikan lampiran `Submitted`. Boleh dipanggil berulang (beberapa surat jalan per penerimaan diperbolehkan; `usableForGate` cukup satu yang memenuhi).
    - `confirm()` urutan dikunci (semua sebelum nomor):
      1. Muat penerimaan + PO + proyek; scope strict; proyek tidak `Closed`; status wajib `Draft` else `DomainException('GOODS_RECEIPT_NOT_DRAFT')`.
      2. PO wajib berstatus `Issued` else `DomainException('PURCHASE_ORDER_NOT_ISSUED')` (PO `Draft`/`Completed`/`Cancelled` tidak dapat menerima).
      3. Periode: `ensureOpen(company, branch, project, received_date)` — penolakan `PERIOD_CLOSED`/`PERIOD_NOT_DEFINED` terjadi sebelum nomor dan sebelum movement apa pun (Review Focus #4).
      4. Surat jalan: `usableForGate(GoodsReceipt::class, id, 'delivery_note')` else `DomainException('DELIVERY_NOTE_REQUIRED')` (spec §9.3: penerimaan berdasar surat jalan).
      5. Baris: ≥ 1; per baris qty `> 0`; **anti over-receipt**: kumulatif qty penerimaan `Confirmed` per baris PO + qty baris ini ≤ `quantity` PO (bccomp skala 4) else `DomainException('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY')` (keputusan tanpa over-receipt — Global Constraints).
      6. Alokasi: `next(..., 'goods_receipt', at: received_date)`.
      7. Satu `DB::transaction`: kunci penerimaan dan seluruh baris PO terkait (`lockForUpdate`), ulangi pemeriksaan status Draft + anti over-receipt dari angka terkunci (dua konfirmasi konkuren tidak dapat sama-sama lolos — Review Focus #2), tulis status `Confirmed` + `number` + `confirmed_by/at` (satu baris audit manual event `confirmed`, suppress observer); per baris: naikkan `purchase_order_lines.received_quantity` dengan bcadd skala 4, lalu `StockService::recordReceiptIn(project, material baris PO, rabItem baris PO, qty, unit_price baris PO, currency PO, received_date, purchaseOrderLineId, goodsReceiptLineId, goodsReceiptId, actor)`; terakhir evaluasi penyelesaian PO: bila **semua** baris PO `received_quantity == quantity` → status PO `Completed` (audit manual event `completed` pada PO dalam transaksi yang sama; transisi PO parsial sesudahnya tetap `Issued` dan penerimaan sebagian berikutnya tetap sah).
  - Policies: header oleh `procurement.goods-receipts.view/create/update` (baca lenient; tulis strict + bukan `Closed`); line policy mengikuti header.
  - Resource: create page memanggil `createDraft` (select PO material proyek terbuka via closure; repeater baris per baris PO terpilih); halaman view menampilkan baris + surat jalan dengan aksi `attach_delivery_note` (visible bila `Draft` + `can update`) dan `confirm` (visible bila `Draft` + `can update`); edit lines Draft lewat `replaceLines`; tidak ada aksi approve (penerimaan bukan subjek `ApprovalService` — verifikasi §5.3).

- [ ] **Step 1: Tulis failing test**

```php
public function test_confirm_partial_receipt_moves_stock_numbers_and_advances_po(): void
{
    // PO Issued satu baris 60.0000 @ '150000.00' IDR; periode Open 2026-03.
    $gr = app(GoodsReceiptService::class)->createDraft([
        'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
        'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '40.0000']],
    ], $actor);
    $this->assertNull($gr->number);
    $this->assertSame('0.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));

    // Confirm tanpa surat jalan: DELIVERY_NOTE_REQUIRED, nomor belum lahir.
    try { app(GoodsReceiptService::class)->confirm($gr->id, $actor); $this->fail('...'); }
    catch (DomainException $e) { $this->assertSame('DELIVERY_NOTE_REQUIRED', $e->getMessage()); }

    app(GoodsReceiptService::class)->attachDeliveryNote(
        $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);
    $confirmed = app(GoodsReceiptService::class)->confirm($gr->id, $actor);

    $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
    $this->assertSame('Confirmed', $confirmed->status);
    $this->assertSame('40.0000', $line->fresh()->received_quantity);
    $this->assertSame('40.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
    $this->assertSame('Issued', $po->fresh()->status); // parsial: belum Completed
}

public function test_confirm_exceeding_po_quantity_is_rejected_before_number_and_stock(): void
{
    // Lanjutan skenario di atas: penerimaan kedua 30.0000 (kumulatif 70 > 60)
    // dengan surat jalan terpasang -> GOODS_RECEIPT_EXCEEDS_PO_QUANTITY;
    // registry GOODS_RECEIPT tetap 1 nomor, onHand tetap 40.0000,
    // received_quantity baris PO tetap 40.0000. Penerimaan ketiga tepat
    // 20.0000 berhasil dan PO menjadi Completed.
}
```

Tambahan wajib di file yang sama: `test_confirm_in_closed_or_undefined_period_is_rejected_before_number_and_stock` (Review Focus #4: periode bulan `received_date` berstatus `Closed` → `PERIOD_CLOSED`; tanpa baris periode sama sekali → `PERIOD_NOT_DEFINED`; keduanya: tidak ada nomor GOODS_RECEIPT baru, tidak ada `StockMovement` baru), `test_receipt_against_draft_or_subcontractor_po_cannot_confirm` (`PURCHASE_ORDER_NOT_ISSUED` untuk PO Draft; `GOODS_RECEIPT_REQUIRES_MATERIAL_PO` pada create untuk PO subkon), `test_closed_project_rejects_create_attach_and_confirm` (`PROJECT_CLOSED` sebelum `storeFile`), `test_issued_po_cancel_rule_completed_with_receipts` (staging Task 4: PO `Issued` tanpa penerimaan kini dapat di-`cancel`; sesudah ada `GoodsReceipt` Draft yang merujuknya → `PURCHASE_ORDER_NOT_CANCELLABLE`), dan test Livewire `CreateGoodsReceipt` + aksi confirm dari halaman view.

Catatan Step 1: tanggal confirm pada skenario memakai bulan yang test siapkan baris `ProjectPeriod` `Open`-nya secara eksplisit (factory existing, pola `PeriodLockTest`) — receipt tanpa periode terdefinisi memang harus ditolak fail-closed, bukan dilonggarkan di test.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=GoodsReceiptTest`
Expected: FAIL — model/service penerimaan belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi (+ FK penutup `stock_movements.goods_receipt_line_id`) + factory + model, service dengan urutan `confirm()` Interfaces persis (termasuk penguncian ulang di dalam transaksi dan evaluasi `Completed`), kedua policy, resource lewat service, permission katalog, registrasi panel + policy. Jangan buat hutang pada task ini.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=GoodsReceiptTest`
Run: `php artisan test --filter=StockServiceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/GoodsReceiptFactory.php \
  database/factories/GoodsReceiptLineFactory.php \
  tests/Feature/Procurement/GoodsReceiptTest.php tests/Feature/Procurement/StockServiceTest.php
git commit -m "feat: penerimaan barang dengan surat jalan dan stock-in saat confirm"
```

### Task 8: Opname gudang berkala — adjustment movement dari selisih hitung fisik

**Files:**
- Create: `app/Domains/Procurement/Models/StockOpname.php`, `app/Domains/Procurement/Models/StockOpnameLine.php`, `app/Domains/Procurement/Services/StockOpnameService.php`, `app/Domains/Procurement/Policies/StockOpnamePolicy.php`, `app/Domains/Procurement/Policies/StockOpnameLinePolicy.php`, `app/Domains/Procurement/Filament/Resources/StockOpnameResource.php` (+ pages; aksi finalize)
- Create: migrasi tabel `stock_opnames`, `stock_opname_lines`; `database/factories/StockOpnameFactory.php`, `database/factories/StockOpnameLineFactory.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.stock-opnames.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (kedua policy)
- Test: `tests/Feature/Procurement/StockOpnameTest.php` (baru)

**Interfaces:**
- Consumes: Task 6 (`StockService::onHandQuantity`/`averageCost`/`recordAdjustment`); `PeriodLockService::ensureOpen` pada finalisasi. Opname pada task ini murni **stok gudang** (spec §6d) — bukan opname pekerjaan/progress (Tahap 5) dan bukan subjek `ApprovalService` (verifikasi §5.3: gate opname terkunci di §5.3 adalah opname progres Tahap 5, bukan opname stok).
- Produces:
  - `App\Domains\Procurement\Models\StockOpname` (`stock_opnames`): `company_id`, `branch_id` nullable, `project_id` FK, `opname_date` date, `status` (`Draft`|`Finalized` — konstanta `STATUS_DRAFT`/`STATUS_FINALIZED`, default `Draft`), `finalized_by` nullable FK `users`, `finalized_at` nullable datetime, `notes` nullable. Relasi: `project()`, `finalizer(): BelongsTo<User>` (FK `finalized_by`), `lines(): HasMany<StockOpnameLine>`. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Procurement\Models\StockOpnameLine` (`stock_opname_lines`): `company_id`, `branch_id` nullable, `stock_opname_id` FK cascade, `material_id` FK, `rab_item_id` nullable FK, `currency_code` (pool yang dihitung opname), `counted_quantity` decimal(18,4) (`>= 0` — hasil hitung fisik), `system_quantity` decimal(18,4) (snapshot saldo sistem: diisi saat baris dibuat dari `onHandQuantity` pool, dan **diperbarui saat finalize** dari saldo terkini sebelum delta dihitung — lihat semantik). Method `deltaQuantity(): string` = `bcsub(counted_quantity, system_quantity, 4)`. Relasi: `stockOpname()`, `material()`, `rabItem()`. Unique(`stock_opname_id`, `material_id`, `rab_item_id`, `currency_code`) — satu baris hitung per pool per opname (baris `rab_item_id` null memakai sentinel berbeda di level aplikasi: pemeriksaan duplikat manual di service karena unique DB memperlakukan null berbeda di PostgreSQL — dinyatakan di Interfaces agar implementor tidak mengandalkan constraint DB saja).
  - `App\Domains\Procurement\Services\StockOpnameService`:
    ```php
    public function createDraft(array $data, User $actor): StockOpname; // $data: project_id, opname_date, notes?, lines[] = list<array{material_id, rab_item_id?, currency_code, counted_quantity}>
    public function replaceLines(int $stockOpnameId, array $lines, User $actor): StockOpname; // hanya Draft
    public function finalize(int $stockOpnameId, User $actor): StockOpname;
    ```
    Semantik dikunci:
    - Scope + Closed seperti task sebelumnya; `opname_date` parse ketat Y-m-d (`ValidationException` field `opname_date`); per baris material dapat dipakai se-scope proyek (`MATERIAL_NOT_USABLE` — material terarsip tidak dapat diopname baru, pola anti-arsip), `rab_item_id` bila terisi se-proyek tidak terarsip (`RAB_ITEM_NOT_USABLE`), `counted_quantity` skala 4 `>= 0` (`ValidationException` field `lines.{i}.counted_quantity`), duplikat pool dalam payload ditolak `DomainException('STOCK_OPNAME_LINE_DUPLICATE')`. `system_quantity` awal = `onHandQuantity(project, material, currency)` saat baris ditulis.
    - `replaceLines` hanya `Draft` (`DomainException('STOCK_OPNAME_NOT_DRAFT')`) dengan validasi yang sama; `createDraft` menulis header + baris dalam satu transaksi.
    - `finalize()` urutan: muat opname; scope strict; proyek tidak `Closed`; status wajib `Draft` else `STOCK_OPNAME_NOT_DRAFT`; wajib ≥ 1 baris else `DomainException('STOCK_OPNAME_NO_LINES')`; `ensureOpen(..., opname_date)` **sebelum tulis apa pun** (Review Focus #4); lalu satu `DB::transaction`: kunci opname, periksa ulang `Draft`; per baris — hitung ulang `system_quantity` dari ledger **saat ini** (bukan snapshot buat — movement antar-Draft dan finalize tidak membuat delta basi), tulis kembali `system_quantity` baris, hitung `delta = counted − system`; bila delta ≠ 0 panggil `StockService::recordAdjustment(project, material, rab_item_id baris, delta, averageCost(pool) saat ini, currency, opname_date, StockOpname::class, opnameId, actor, notes: 'Opname gudang …')`; delta nol tidak menulis movement. Terakhir tulis status `Finalized` + `finalized_by/at`, satu baris audit manual event `finalized` (suppress observer). Finalisasi kedua ditolak `STOCK_OPNAME_NOT_DRAFT` (idempotent-safe: adjustment tidak pernah terbit dua kali dari satu opname). Saldo tidak pernah ditulis langsung di seluruh task ini.
  - Policies mengikuti pola existing (`view/create/update` + bukan `Closed` pada update/finalize-visibility); resource create/edit Draft lewat service, aksi `finalize` (visible bila `Draft` + `can update`).

- [ ] **Step 1: Tulis failing test**

```php
public function test_finalize_creates_signed_adjustment_movements_from_counted_difference(): void
{
    // Proyek + pool IDR material dengan saldo sistem 25.0000
    // (dibangun lewat StockService::recordReceiptIn + issue dari pola Task 6).
    $opname = app(StockOpnameService::class)->createDraft([
        'project_id' => $project->id, 'opname_date' => '2026-03-15',
        'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '24.0000']],
    ], $actor);
    $this->assertSame('25.0000', $opname->lines->first()->system_quantity);

    app(StockOpnameService::class)->finalize($opname->id, $actor);

    $this->assertSame('Finalized', $opname->fresh()->status);
    $movement = StockMovement::query()->where('type', 'adjustment')->sole();
    $this->assertSame('-1.0000', $movement->quantity); // bcsub bertanda skala 4
    $this->assertSame(StockOpname::class, $movement->source_type);
    $this->assertSame($opname->id, $movement->source_id);
    $this->assertSame('24.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
}

public function test_finalize_is_one_shot_and_period_checked_before_any_movement(): void
{
    // Finalize kedua -> STOCK_OPNAME_NOT_DRAFT dan jumlah adjustment tidak bertambah.
    // Opname lain pada bulan Closed -> PERIOD_CLOSED, tetap Draft, tidak ada movement.
    // Baris dengan counted == system tidak menulis movement adjustment.
}
```

Tambahan wajib di file yang sama: `test_positive_difference_and_zero_receipt_pool_value_zero` (hitung lebih besar dari sistem → adjustment positif senilai rata-rata pool; pool tanpa penerimaan sama sekali → `unit_cost` adjustment `0.0000` dan tetap tercatat), `test_duplicate_pool_line_and_negative_counted_are_rejected` (`STOCK_OPNAME_LINE_DUPLICATE`; `counted_quantity` negatif → `ValidationException`), `test_closed_project_rejects_create_and_finalize`, dan test Livewire create + finalize.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=StockOpnameTest`
Expected: FAIL — model/service opname gudang belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat kedua migrasi + factory + model (`deltaQuantity()` bcsub), service sesuai Interfaces (validasi + snapshot awal, finalisasi dengan hitung ulang sistem dan adjustment per delta non-nol), kedua policy, resource lewat service, permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=StockOpnameTest`
Run: `php artisan test --filter=StockServiceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/StockOpnameFactory.php \
  database/factories/StockOpnameLineFactory.php \
  tests/Feature/Procurement/StockOpnameTest.php
git commit -m "feat: opname gudang dengan adjustment movement dari selisih hitung fisik"
```

### Task 9: Hutang (`Payable`) — timbul dari penerimaan supplier dan sertifikasi subkon

**Files:**
- Create: `app/Domains/Procurement/Models/Payable.php`, `app/Domains/Procurement/Services/PayableService.php`, `app/Domains/Procurement/Policies/PayablePolicy.php`, `app/Domains/Procurement/Filament/Resources/PayableResource.php` (list/view saja)
- Create: migrasi tabel `payables`; `database/factories/PayableFactory.php`
- Modify: `app/Domains/Procurement/Services/GoodsReceiptService.php` (integrasi di dalam `confirm()`: setelah stock-in per baris, panggil pembuatan hutang supplier dalam transaksi yang sama), `app/Domains/Procurement/Services/PurchaseOrderService.php` (perluasan staging `cancel()` dengan pemeriksaan keberadaan `Payable`, per Interfaces Task 4), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `procurement.payables.view`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Procurement/PayableTest.php` (baru)

**Interfaces:**
- Consumes: Task 4 (PO `Issued` + snapshot), Task 5 (PO subkon + baris `certified_quantity`), Task 7 (`confirm()` — modify titik integrasinya; fungsi penerimaan tidak berubah perilakunya selain menulis hutang dalam transaksi yang sama, sehingga seluruh test Task 7/StockService harus tetap hijau), `PeriodLockService::ensureOpen` (jalur supplier sudah diperiksa pada `received_date` yang sama di Task 7 langkah 3 — `PayableService` tidak memeriksanya dua kali pada jalur itu; jalur subkon memeriksanya sendiri).
- Produces:
  - `App\Domains\Procurement\Models\Payable` (`payables`): `company_id`, `branch_id` nullable, `project_id` FK, `purchase_order_id` FK, `purchase_order_line_id` FK, `goods_receipt_line_id` nullable FK (wajib terisi untuk hutang supplier, null untuk hutang subkon), `supplier_id` nullable FK, `subcontractor_id` nullable FK (snapshot pihak PO — tepat satu terisi mengikuti type PO), `rab_item_id` nullable FK (snapshot baris PO), `quantity` decimal(18,4), `unit_price` decimal(18,2), `currency_code`, `payable_date` date, `status` — hanya `Open` pada tahap ini (konstanta `STATUS_OPEN = 'Open'`; transisi `Paid`/pembayaran parsial adalah Tahap 7 dan **tidak** dimodelkan kolomnya sekarang), `notes` nullable. Method `computedAmount(): string` = `bcmul(quantity, unit_price, 2)` (diturunkan, pola `RabItem` — tidak ada kolom nominal tersimpan). Trait `HasCompanyBranch` + `HasAuditLog` + `HasFactory` — sengaja **tanpa** `SoftDeletes`, tanpa jalur update/delete dari UI/service (pembayaran Tahap 7 akan menambah transisi status lewat service keuangan, bukan menghapus baris).
  - `App\Domains\Procurement\Services\PayableService`:
    ```php
    public function recordForGoodsReceiptLine(GoodsReceiptLine $line, User $actor): Payable; // dipanggil GoodsReceiptService::confirm di dalam transaksinya
    public function recordSubcontractorCertification(int $purchaseOrderLineId, string $certifiedQuantity, string $certificationDate, User $actor, ?string $notes = null): Payable;
    public function outstandingByCurrency(int $projectId, ?int $supplierId = null, ?int $subcontractorId = null): array; // ['IDR' => '6000000.00', ...] hanya status Open
    ```
    Semantik dikunci:
    - `recordForGoodsReceiptLine`: membaca seluruh konteks dari baris PO terhubung (material tidak relevan di sini; qty = `line.quantity`, harga = `purchase_order_line.unit_price`, currency = header PO, `payable_date` = `goods_receipts.received_date`, supplier dari header PO, rab dari baris PO). Menulis satu `Payable` `Open`. Dipanggil di dalam transaksi `confirm()` Task 7 sesudah `recordReceiptIn` per baris — kegagalan apa pun sesudahnya me-rollback penerimaan, stok, **dan** hutang bersama-sama (transaksi tunggal dinyatakan eksplisit).
    - `recordSubcontractorCertification(...)` (titik timbul hutang subkon Task ini — File Structure): muat baris PO terkunci; baris wajib milik PO type `subcontractor` berstatus `Issued` (PO `Completed` sesudah sertifikasi penuh menolak karena sisa nol di bawah; baris material → `DomainException('PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE')`; PO `Draft`/`Cancelled` → `DomainException('PURCHASE_ORDER_NOT_ISSUED')`); scope strict aktor terhadap PO; proyek tidak `Closed` (`PROJECT_CLOSED`); `certifiedQuantity` skala 4 `> 0` (`ValidationException` field `quantity`); `certificationDate` parse ketat Y-m-d (`ValidationException` field `certification_date`); `ensureOpen(..., certificationDate)` **sebelum tulis**; guard kumulatif: `certified_quantity` baris PO + quantity ini ≤ `quantity` PO (bccomp skala 4, di dalam `lockForUpdate`) else `DomainException('SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY')`. Efek dalam satu transaksi: naikkan `certified_quantity` baris PO, tulis `Payable` `Open` (`goods_receipt_line_id` null, `subcontractor_id` dari header, `payable_date = certificationDate`), dan bila `certified_quantity == quantity` untuk **semua** baris PO → PO `Completed` (audit manual `completed` pada PO). Satu baris audit manual `created`? — mengikuti observer generik adalah cukup untuk kelahiran baris hutang (perubahan data baru, pola create biasa); transisi penyelesaian PO memakai audit manual `completed` seperti Task 7. Tidak ada pembayaran/pelunasan apa pun.
    - `outstandingByCurrency`: jumlah `computedAmount()` seluruh `Payable` berstatus `Open` pada proyek (dan filter pihak bila diberikan — tepat satu filter pihak boleh terisi; keduanya terisi → `InvalidArgumentException`), dikelompokkan per `currency_code`, bcadd 2dp per grup, key terurut currency. Method baca murni (histori proyek `Closed` tetap dapat dibaca).
  - Policy: `viewAny`/`view` oleh `procurement.payables.view` (+ lenient); tidak ada method tulis untuk UI (resource list/view saja, tanpa aksi edit/delete/approve).
  - Resource: daftar dengan kolom pihak proyek/baris PO/tanggal/qty/harga/nominal turunan/currency/status dan halaman view — proyeksi baca atas hutang yang lahir dari transaksi Task 7/9.

- [ ] **Step 1: Tulis failing test**

```php
public function test_supplier_payable_arises_from_confirmed_receipt_in_same_transaction(): void
{
    // Skenario penerimaan parsial Task 7 (40.0000 @ '150000.00' dari PO 60).
    app(GoodsReceiptService::class)->confirm($gr->id, $actor);
    $payables = Payable::query()->where('goods_receipt_line_id', $grLineId)->get();
    $this->assertCount(1, $payables);
    $this->assertSame('Open', $payables->first()->status);
    // 40 x 150000.00 menurut computedAmount() turunan, tanpa kolom nominal.
    $this->assertSame('6000000.00', $payables->first()->computedAmount());
    $this->assertSame('2026-03-10', $payables->first()->payable_date->format('Y-m-d'));
    $this->assertSame(['IDR' => '6000000.00'],
        app(PayableService::class)->outstandingByCurrency($project->id, supplierId: $supplier->id));
}

public function test_subcontractor_payable_arises_on_certification_and_completes_po(): void
{
    // PO subkon Issued satu baris 20.0000 @ '500000.00', periode Open 2026-03.
    $payable = app(PayableService::class)->recordSubcontractorCertification(
        $line->id, '20.0000', '2026-03-20', $actor);
    $this->assertSame('Open', $payable->status);
    $this->assertNull($payable->goods_receipt_line_id);
    $this->assertSame('10000000.00', $payable->computedAmount());
    $this->assertSame('Completed', $po->fresh()->status);

    // Sertifikasi kedua untuk baris yang sama: sisa nol ->
    // SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY, tidak ada Payable baru.
}
```

Tambahan wajib di file yang sama: `test_certification_guards_period_closed_and_over_certification` (tanggal sertifikasi pada periode `Closed` → `PERIOD_CLOSED` sebelum tulis dan `certified_quantity` tidak berubah; sertifikasi parsial 12 lalu 9 dari 20 → penolakan pada 9, lalu tepat 8 berhasil dan PO `Completed`), `test_certification_on_material_line_is_rejected` (`PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE`), `test_closed_project_rejects_certification` (`PROJECT_CLOSED`), `test_failed_receipt_rolls_back_payable_with_stock` (tuas kegagalan sesudah stock-in di dalam `confirm()` — mis. baris kedua surat jalan tidak memenuhi gate tidak dapat dipakai untuk memaksa rollback parsial; cara konfirmed yang dikunci: penerimaan dengan dua baris di mana baris kedua over-receipt → seluruh confirm gagal dan tidak ada `Payable`/`StockMovement` dari baris pertama yang tertinggal), assertion bahwa test Task 7 existing tetap hijau tanpa diubah setelah integrasi ini (perilaku `confirm()` hanya bertambah hutang, nomor/stok/status identik), dan `test_issued_subcontractor_po_with_payable_cannot_be_cancelled` (staging Task 4 tahap akhir: PO subkon `Issued` yang sudah mempunyai `Payable` dari sertifikasi parsial → `PURCHASE_ORDER_NOT_CANCELLABLE`; PO subkon `Issued` tanpa payable sama sekali → cancel berhasil).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PayableTest`
Expected: FAIL — model/service hutang belum ada; `confirm()` belum menulis `Payable`.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (`computedAmount()`), `PayableService` sesuai Interfaces, integrasikan `recordForGoodsReceiptLine` ke dalam `confirm()` Task 7 pada titik sesudah stock-in per baris (di dalam transaksi yang sama), policy + resource list/view, permission katalog, registrasi panel + policy.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PayableTest`
Run: `php artisan test --filter=GoodsReceiptTest`
Run: `php artisan test --filter=StockServiceTest`
Expected: PASS semuanya.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Procurement app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/PayableFactory.php \
  tests/Feature/Procurement/PayableTest.php
git commit -m "feat: hutang timbul dari penerimaan supplier dan sertifikasi subkon"
```

### Task 10: Bukti kriteria Tahap 4 — rantai pengadaan sampai stok dan hutang pada proyek contoh

**Files:**
- Test: `tests/Feature/Procurement/TahapEmpatEndToEndTest.php`
- Modify (hanya bila E2E menemukan gap wiring): file pemilik gap yang ditemukan (policy registration, resource action, urutan numbering/gate/period) — perbaikan dilakukan di file pemiliknya dengan assertion yang sama, bukan fitur baru

**Interfaces:**
- Consumes: seluruh task sebelumnya — tidak ada signature baru dari task ini.
- Produces: bukti kriteria selesai Tahap 4 (spec §12): satu rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas yang melewati gate submittal untuk material master berflag kritis, dan material master non-kritis terbukti tidak digate — diperluas bukti brief tahap ini: penerimaan sebagian dengan surat jalan, stok bertambah dan keluar ke pekerjaan, opname adjustment, hutang timbul dari penerimaan dan dari sertifikasi subkon, PO kritis tanpa approval ditolak sebelum nomor/terbit, outsider lintas-scope ditolak, dan proyek `Closed` menolak mutasi baru.

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap4_criteria_end_to_end_on_example_project(): void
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
    // Periode Open 2026-03 pada hierarki paling spesifik (branch, project)
    // pola PeriodLockTest; tanpa baris ini posting Maret memang harus tertolak.
    ProjectPeriod::factory()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        'year' => 2026, 'month' => 3, 'status' => 'Open',
    ]);
    $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
    $critical = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
    $regular = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
    $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $subkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
    $pm = $this->user('Project Manager', $company->id, $branch->id);
    $this->useCompanyContext($site);
    app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
        ['role' => 'Project Manager', 'label' => 'Project Manager'],
    ]);

    // (1) RAB contoh berisi item volume '100.0000' (prasyarat data Tahap 2;
    //     alur pengadaan menaut ke item ini, status revisi tidak digerbang).
    $revision = RabRevision::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id, 'status' => 'Approved']);
    $item = RabItem::factory()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        'rab_revision_id' => $revision->id, 'unit_id' => $unit->id, 'volume' => '100.0000',
        'unit_price' => '750000.00', 'currency_code' => 'IDR',
    ]);

    // (2) MRQ dari kebutuhan RAB: 100 kg material kritis untuk item tsb,
    //     Submitted (tanpa approval chain — submitalah yang di-approve).
    $pr = app(PurchaseRequestService::class)->create([
        'project_id' => $project->id,
        'lines' => [['material_id' => $critical->id, 'rab_item_id' => $item->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
    ], $site);
    $this->assertSame('KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001', $pr->number);
    app(PurchaseRequestService::class)->submit($pr->id, $site);
    $prLine = $pr->lines->first();

    // (3) PO kritis DIBUAT sebagai Draft lebih dulu; terbit tanpa submittal
    //     Approved ditolak SEBELUM nomor (gate §5.3/§9.3) — termasuk baris
    //     non-kritis pendamping yang tidak pernah digate.
    $po = app(PurchaseOrderService::class)->createDraft([
        'project_id' => $project->id, 'supplier_id' => $supplier->id, 'order_date' => '2026-03-06',
        'lines' => [
            ['material_id' => $critical->id, 'rab_item_id' => $item->id, 'purchase_request_line_id' => $prLine->id, 'quantity' => '60.0000', 'unit_price' => '150000.00'],
            ['material_id' => $regular->id, 'quantity' => '5.0000', 'unit_price' => '25000.00'],
        ],
    ], $site);
    try {
        app(PurchaseOrderService::class)->issue($po->id, $site);
        $this->fail('Terbit tanpa submittal Approved harus ditolak.');
    } catch (DomainException $e) {
        $this->assertSame('MATERIAL_APPROVAL_REQUIRED', $e->getMessage());
    }
    $this->assertNull($po->fresh()->number);
    $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_ORDER')->count());

    // (4) Submittal material kritis dengan sertifikat, diajukan, di-approve
    //     checker (maker != checker lewat ApprovalService existing).
    $ma = app(MaterialApprovalService::class)->create([
        'project_id' => $project->id, 'material_id' => $critical->id,
        'rab_item_id' => $item->id, 'purchase_request_line_id' => $prLine->id,
    ], $site);
    app(MaterialApprovalService::class)->attachCertificate($ma->id,
        UploadedFile::fake()->create('sertifikat-besi.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh');
    $maRequest = app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
    app(ApprovalService::class)->approve($maRequest->id, $pm->id);
    $this->assertSame('Approved', $ma->fresh()->status);

    // (5) Terbit kini berhasil: nomor pertama bucket, snapshot IDR 1.000000,
    //     total bcmath 60x150000 + 5x25000.
    $issued = app(PurchaseOrderService::class)->issue($po->id, $site);
    $this->assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number);
    $this->assertSame('1.000000', $issued->exchange_rate_to_project);
    $this->assertSame('9125000.00', $issued->totalAmount());

    // (6) Terima SEBAGIAN (40 dari 60) dengan surat jalan: stok masuk,
    //     hutang supplier timbul 40 x 150000, PO tetap Issued.
    $gr = app(GoodsReceiptService::class)->createDraft([
        'purchase_order_id' => $po->id, 'received_date' => '2026-03-10', 'delivery_note_no' => 'SJ-045',
        'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '40.0000']],
    ], $site);
    app(GoodsReceiptService::class)->attachDeliveryNote($gr->id,
        UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $site);
    $confirmed = app(GoodsReceiptService::class)->confirm($gr->id, $site);
    $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
    $stock = app(StockService::class);
    $this->assertSame('40.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));
    $this->assertSame('150000.0000', $stock->averageCost($project->id, $critical->id, 'IDR'));
    $this->assertSame(['IDR' => '6000000.00'],
        app(PayableService::class)->outstandingByCurrency($project->id, supplierId: $supplier->id));

    // (7) Over-receipt 30 lagi (kumulatif 70 > 60) ditolak sebelum nomor/stok.
    $over = app(GoodsReceiptService::class)->createDraft([
        'purchase_order_id' => $po->id, 'received_date' => '2026-03-11',
        'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '30.0000']],
    ], $site);
    app(GoodsReceiptService::class)->attachDeliveryNote($over->id,
        UploadedFile::fake()->create('surat-jalan-2.pdf', 80, 'application/pdf'), $site);
    try {
        app(GoodsReceiptService::class)->confirm($over->id, $site);
        $this->fail('Over-receipt harus ditolak.');
    } catch (DomainException $e) {
        $this->assertSame('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY', $e->getMessage());
    }
    $this->assertSame(1, GoodsReceipt::query()->where('status', 'Confirmed')->count());
    $this->assertSame('40.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

    // (8) Keluar ke pekerjaan (RabItem) 15 kg, dinilai rata-rata penerimaan;
    //     lalu opname gudang hitung fisik 24 menghasilkan adjustment -1.
    $out = $stock->issue([
        'project_id' => $project->id, 'material_id' => $critical->id, 'rab_item_id' => $item->id,
        'quantity' => '15.0000', 'currency_code' => 'IDR', 'movement_date' => '2026-03-12',
    ], $site);
    $this->assertSame('150000.0000', $out->unit_cost);
    $this->assertSame('25.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

    $opname = app(StockOpnameService::class)->createDraft([
        'project_id' => $project->id, 'opname_date' => '2026-03-15',
        'lines' => [['material_id' => $critical->id, 'currency_code' => 'IDR', 'counted_quantity' => '24.0000']],
    ], $site);
    app(StockOpnameService::class)->finalize($opname->id, $site);
    $this->assertSame('24.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

    // (9) PO subkon untuk item yang sama (20 dari volume 100 @ 500000)
    //     terbit tanpa submittal material; sertifikasi penuh menimbulkan
    //     hutang subkon dan menyelesaikan PO.
    $subPo = app(PurchaseOrderService::class)->createSubcontractorDraft([
        'project_id' => $project->id, 'subcontractor_id' => $subkon->id, 'order_date' => '2026-03-07',
        'lines' => [['rab_item_id' => $item->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
    ], $site);
    app(PurchaseOrderService::class)->issue($subPo->id, $site);
    $subPayable = app(PayableService::class)->recordSubcontractorCertification(
        $subPo->lines->first()->id, '20.0000', '2026-03-20', $site);
    $this->assertSame('10000000.00', $subPayable->computedAmount());
    $this->assertSame('Completed', $subPo->fresh()->status);
    $this->assertSame(['IDR' => '10000000.00'],
        app(PayableService::class)->outstandingByCurrency($project->id, subcontractorId: $subkon->id));

    // (10) Outsider cabang lain: tidak melihat data proyek ini dan ditolak
    //      menulis (service strict + policy lenient tidak menembus company/
    //      cabang lain pada baca dokumen proyek).
    $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
    $this->assertFalse($outsider->can('view', $pr));
    $this->assertFalse($outsider->can('view', $issued));
    $this->useCompanyContext($outsider);
    $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
    app(GoodsReceiptService::class)->createDraft([
        'purchase_order_id' => $po->id, 'received_date' => '2026-03-21',
        'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '1.0000']],
    ], $outsider);
}
```

Helper `user(string $role, ?int $companyId, ?int $branchId): User` ditulis di dalam test (factory + `assignRole`, pola `TahapTigaEndToEndTest`). Catatan penulisan: seluruh angka adalah nilai persis dari skenario (40×150000 = 6000000 hutang parsial; rata-rata penerimaan tunggal 150000.0000; keluar 15 → 25; opname 24 → adjustment −1; subkon 20×500000 = 10000000) — diasumsikan `RefreshDatabase` sehingga bucket nomor deterministik per test; periode Maret disiapkan eksplisit karena posting di luar periode terdefinisi memang harus fail-closed.

Tambahan penutup di test yang sama (test terpisah setelah skenario utama, memakai proyek kedua se-company agar skenario utama tidak ternoda): `test_closed_project_rejects_new_procurement_mutations_but_allows_reads` — proyek contoh kedua ditutup lewat `ProjectService::close`, lalu create MRQ / attach sertifikat / issue PO / confirm penerimaan / issue stok / finalize opname / sertifikasi subkon masing-masing ditolak `PROJECT_CLOSED` pada service pemiliknya, sedangkan `onHandQuantity` dan `outstandingByCurrency` tetap mengembalikan angka historis dan policy `view` tetap lolos.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=TahapEmpatEndToEndTest`
Expected: FAIL pada titik mana pun alur contoh yang belum terhubung penuh antar-task (atau lolos bila seluruh task sebelumnya benar — dalam hal itu Step 3 hanya registrasi test ini).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru pada task ini. Bila E2E menemukan gap wiring (policy belum terdaftar, aksi resource belum memanggil service, registrasi resource/policy/handler kurang, FK penutup Task 6/7 belum terpasang), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task — jangan menambah fitur domain baru di sini.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite Tahap 4**

Run: `php artisan test --filter=TahapEmpatEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1+2+3 (347 test) + Tahap 4 hijau. Ini adalah bukti kriteria selesai Tahap 4: rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas yang melewati gate submittal untuk material master berflag `is_critical`, dan material master non-kritis terbukti tidak digate (spec §12), ditambah penutup brief tahap ini (penerimaan sebagian + surat jalan, stok keluar, opname adjustment, hutang dari penerimaan dan sertifikasi subkon, penolakan sebelum nomor, outsider lintas-scope, dan read-only proyek `Closed`).

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Procurement/TahapEmpatEndToEndTest.php
git commit -m "test: bukti kriteria tahap 4 pengadaan dan gudang"
```

---

## Penutup plan

- Plan ini selesai bila Task 10 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal keempat dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang dikunci di sini dan tahap sebelumnya (nama status, exception code, signature service, subject_key `material_approval`, pola permission, semantik scope, titik ensureOpen, formula rata-rata tertimbang) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
