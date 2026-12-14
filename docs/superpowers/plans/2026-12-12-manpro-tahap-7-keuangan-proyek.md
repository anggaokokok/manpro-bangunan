# ManPro Tahap 7 — Keuangan Proyek Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun Tahap 7 aplikasi ManPro — domain baru `Finance` (spec §6i): invoice/termin dari opname `Approved` dengan hitungan gross kumulatif dikurangi gross termin mengikat sebelumnya, potongan retensi mengikuti persen kontrak, approval termin sebagai gate sebelum `Paid`, checklist berkas §7.3 (BA tertanda + dokumen invoice) sebagai syarat status `Paid`, faktur pajak sebagai info manual, ledger kas satu jalur `FinancialTransaction` (manual, penerimaan termin, pembayaran hutang `Payable`, pembayaran upah `PayrollEntry`, pelepasan retensi) dengan snapshot kurs ke mata uang proyek, piutang dari termin `Approved` yang belum lunas, dan budget vs actual per `RabItem` (material terpakai + sertifikasi subkon + upah terikat item + kas langsung terikat item; biaya tak langsung/overhead hanya di level proyek) — sehingga termin yang terbayar selalu tertelusur ke opname approved dan total budget–actual per `RabItem` cocok dengan catatan kas/biaya yang tercatat padanya (kriteria selesai Tahap 7, spec §12).

**Architecture:** Satu Laravel modular monolith yang sudah ada (Tahap 1–6 terintegrasi di master): domain baru `app/Domains/Finance/` dibangun di atas fondasi existing tanpa jalur baru di luar yang dikunci Global Constraints — `ApprovalService` + handler registry (subject_key baru `invoice`, pola `OpnamePeriodApprovalHandler`), `DocumentAttachmentService` existing dengan tipe yang **sudah ada** (`signed_minutes` untuk BA termin, `invoice_document` untuk berkas invoice; tidak ada penambahan `TYPES`), `DocumentNumberService` existing dengan protokol P-12 untuk nomor invoice (dialokasi saat submit approval bila nomor masih null), `PeriodLockService::ensureOpen` existing pada setiap posting bertanggal, dan `CurrencyService::snapshotRate`/`convert` existing untuk snapshot kurs. Semua angka uang adalah string decimal bcmath tanpa float; hutang `Payable` Tahap 4 dan kewajiban `PayrollEntry` Tahap 6 adalah sisi kewajiban yang dilunasi lewat `FinancialTransactionService` (satu-satunya penulis kas), status target berubah hanya lewat service keuangan pemilik pembayaran itu.

**Tech Stack:** PHP ^8.2, Laravel ^12.0, Filament ^5.12, PostgreSQL, Redis, disk S3-compatible `s3` (MinIO lokal), `spatie/laravel-permission` ^6.25, PHPUnit ^11.5 lewat `php artisan test` (versi aktual `composer.json` master 5de31fe). Tidak ada dependensi baru.

**Spec:** `/Users/yusufbagus/Documents/Project/manpro/docs/superpowers/specs/2026-12-12-manajemen-proyek-kontraktor-design.md`

## Global Constraints

- Jangkar data tetap (spec §8, §8.8): semua uang Tahap 7 menempel pada `Project` dan, bila transaksinya untuk pekerjaan tertentu, pada `RabItem` berversi di dalamnya — `FinancialTransaction.rab_item_id` nullable hanya sebagai jejak alokasi (wajib null untuk overhead, lihat butir budget), `InvoiceLine.rab_item_id` NOT NULL per baris termin; tidak ada field beku `RabItem` (volume, harga, bobot, spesifikasi) yang pernah ditulis domain `Finance`. Termin lahir dari `OpnamePeriod` + `ProgressEntry` `Approved` Tahap 5 yang sudah tergate mutu Tahap 6 di finalisasi approval opname-nya — domain `Finance` tidak memeriksa ulang foto/lab/NCR dan tidak membaca tabel mutu.
- Setiap entitas baru Tahap 7 membawa `company_id` dan `branch_id` (nullable = level company, diturunkan dari proyek induknya) sejak migrasi pertama; ini fondasi data multi-company/multi-branch, **bukan** SaaS — tidak ada billing tenant, kuota, atau registrasi publik (spec §3.4, §5.2).
- Semantik scope `branch_id` null (ruling final §5.2): **baca lenient, putus strict**. Isolasi company selalu penuh pada kedua dimensi; permission tetap wajib selain scope; aktor platform (`company_id` null) tanpa filter daftar. Tabel keputusan untuk entitas Tahap 7:

  | Entitas | Baca (policy `view` + daftar resource) | Putus / tulis / transisi |
  |---|---|---|
  | `FinancialTransaction` (baru, Task 1) | Lenient `withinReadScope` terhadap record (scope diturunkan dari proyek) | Strict `withinScope`: createManual (Task 1); receiveInvoicePayment/payPayable/payPayroll/releaseRetention lewat service yang sama (Task 4–7) |
  | `Invoice`, `InvoiceLine` (baru, Task 2) | Lenient `withinReadScope` | Strict: createDraft/updateDraft/cancelDraft/attachBerkas/updateTaxInfo (Task 2), submitForApproval (Task 3); keputusan final strict lewat `ApprovalService::authorizeActor` |
  | `Payable` existing (Task 5) | Lenient existing | Status `PartiallyPaid`/`Paid` hanya lewat `FinancialTransactionService::payPayable` (strict terhadap proyek pemilik payable) |
  | `PayrollEntry` existing (Task 6) | Lenient existing | Kolom status baru `Open|PartiallyPaid|Paid` hanya berubah lewat `FinancialTransactionService::payPayroll` |
  | `OpnamePeriod`, `ProgressEntry` existing (Task 2) | Lenient existing | Dibaca `InvoiceService` read-only untuk eligibilitas termin; tidak pernah ditulis domain `Finance` |
  | Halaman Budget Actual (baru, Task 8) | Permission `finance.budget-actual.view` + service memeriksa `withinReadScope` proyek per permintaan | Read-only (tidak ada tulis) |

  Mekanisme mengikuti pola existing tanpa formula baru per entitas: model baru memakai `HasCompanyBranch` hanya untuk pengisian `company_id`/`branch_id` saat `creating` (`$branchScoped` tidak diset — pola entitas Tahap 2–6), resource menerapkan `getEloquentQuery()` lenient eksplisit (tanpa filter daftar untuk aktor platform), policy memakai `ChecksCompanyBranch::withinReadScope` untuk baca dan `withinScope` untuk tulis, dan setiap method publik service domain memuat record tanpa mengandalkan global scope lalu memeriksa scope aktor sebelum mutasi.
- RBAC memakai katalog `PermissionCatalog::all()` (`app/Domains/Master/Support/PermissionCatalog.php`, **157 permission terverifikasi pada master 5de31fe**) dengan pola `<domain>.<resource>.<action>`; permission baru Tahap 7 ditambahkan ke katalog oleh task pemiliknya dan `RolesPermissionsSeeder` menyinkronkannya (memberi seluruh katalog kepada `Direksi`). Permission hanya di-seed bila permukaannya ada (pola komentar katalog existing). Total akhir Tahap 7: **163** (157 + 6: Task 1 `finance.financial-transactions.view/create`, Task 2 `finance.invoices.view/create/update`, Task 8 `finance.budget-actual.view`). Aksi lifecycle memakai permission `update` resource-nya + scope strict service/policy (pola Tahap 1–6), kecuali aksi bayar dari resource `Payable`/`PayrollEntry` yang digerbang `finance.financial-transactions.create` (kedua resource itu memang tidak punya permission `update`); pengajuan `invoice` memakai `approvals.requests.submit` existing lewat `ApprovalRequestPolicy::submit(User, string $subjectKey): bool`.
- **Approval termin ADA — dikunci spec §5.3:** “Termin (`Invoice`) harus melalui approval sebelum dapat berstatus terbayar/`Paid`”, diperkuat §7.3 (gate `Paid`) dan §9.5 alur 5. Karena itu rantai termin adalah satu-satunya subject_key baru Tahap 7: `'invoice'` dengan subjek entitas `Invoice` sendiri (pola `rab_revision`/`material_approval`/`opname_period`: handler registry memfinalkan status entitas, service diselesaikan lazy `app(...)` di dalam handler), maker ≠ checker ditegakkan `ApprovalService` (guard `SELF_APPROVAL_FORBIDDEN` sesudah `submitted_by`, scope strict, peran/delegasi ruling P-26 — tidak diduplikasi service `Finance`). Rantai tetap dapat dikonfigurasi per company/cabang lewat `ApprovalConfigService::resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array` existing (fail-closed `APPROVAL_CHAIN_NOT_CONFIGURED` bila tidak ada konfigurasi aktif); **tidak** ada rantai hard-code dan tidak ada subject_key lain pada tahap ini — kas manual, pembayaran hutang/upah, dan pelepasan retensi adalah posting oleh aktor terotorisasi (permission + scope strict), bukan gate approval §5.3.
- **Hitungan termin dikunci (keputusan builder eksplisit dari spec §6i/§7.3/§14.1 butir 8, karena spec tidak menulis rumus):** termin dibuat atas satu `OpnamePeriod` pemicu berstatus `Approved` (`opname_period_id` pada header). Untuk setiap `RabItem` yang punya progres `Approved` dengan `period_end` opnamenya ≤ `period_end` opname pemicu:
  - `cumulative_volume(item, pemicu)` = Σ `period_volume` seluruh `ProgressEntry` berstatus `Approved` milik item itu yang opname periodenya ber-`period_end` ≤ pemicu (bcadd skala 4; nilai ini identik dengan snapshot `cumulative_volume` entry terakhir item itu pada pemicu karena finalisasi opname mengisi snapshot dari penjumlahan yang sama — pola `OpnamePeriodApprovalService::approvedVolumesBefore`/`cumulativeSnapshots`). Item yang progresnya hanya ada pada opname yang dilewati (tidak dibuatkan termin) ikut terhitung — inilah makna “sejak termin terakhir” pada rumus kumulatif.
  - `cumulative_amount(item)` = `bcmul(cumulative_volume, RabItem.unit_price, 2)`.
  - `prior_gross(item)` = Σ `gross_amount` baris invoice lain berstatus **mengikat** (`Invoice::BINDING_STATUSES = [Draft, Submitted, Approved, Paid]`; `Rejected`/`Cancelled` tidak mengikat — pola reservasi volume Tahap 5) yang opname pemicunya ber-`period_end` **<** pemicu ini.
  - `gross_amount` baris = `bcsub(cumulative_amount, prior_gross, 2)`. Baris dengan gross == 0 tidak ditulis; gross < 0 untuk item mana pun → `DomainException('INVOICE_GROSS_EXCEEDS_ELIGIBLE')` sebelum tulis apa pun; seluruh item gross == 0 → `DomainException('INVOICE_NO_ELIGIBLE_PROGRESS')`.
  - Penjaga anti-dobel lintas urutan (dihitung di dalam transaksi dengan baris `Project` terkunci `lockForUpdate` — pola `StockService::issue`/`PayableService::recordSubcontractorCertification`): untuk tiap item, Σ gross mengikat **semua** pemicu (termasuk yang `period_end`-nya sesudah pemicu ini, mengikat invoice lain) + gross kandidat ≤ nilai kumulatif `Approved` terbaru item itu (Σ `period_volume` Approved seluruhnya × `unit_price`); pelanggaran → `INVOICE_GROSS_EXCEEDS_ELIGIBLE`. Penjaga inilah yang menolak termin kedua atas kumulatif yang sama dan termin atas opname lebih awal yang volumenya sudah tertagih lewat termin tangkap-sisa (catch-up) opname sesudahnya.
  - Penjaga nilai kontrak: Σ gross header mengikat seluruh proyek + gross kandidat ≤ `Contract::currentValue(): string` (nilai asal + amendment `Approved`, bcmath 2dp — sisa nilai kontrak tidak pernah negatif); pelanggaran → `DomainException('INVOICE_EXCEEDS_CONTRACT_VALUE')`. `currentValue` dihitung hidup saat pembuatan dan disimpan sebagai snapshot `contract_current_value_snapshot`.
  - Retensi per baris: `retention_amount = bcmul(gross_amount, bcdiv(retention_percent_snapshot, '100', 6), 2)` dengan `retention_percent_snapshot` = `Contract.retention_percent` kontrak proyek saat invoice dibuat (decimal:2, 0–100); `net_amount` baris = `bcsub(gross_amount, retention_amount, 2)`. Header `gross_amount`/`retention_amount`/`net_amount` adalah jumlah bcadd 2dp seluruh baris. Nilai termin yang dibayar owner dan menjadi dasar status `Paid` adalah **`net_amount`** (gross sesudah potongan retensi termin ini, §7.3 butir 4).
- `Contract.payment_term_days`/`payment_term_description` adalah syarat termin sebagai **data kontrak** (Tahap 2): plan ini tidak menurunkan tanggal jatuh tempo dari `payment_term_days` dan tidak ada kolom `due_date` pada invoice — spec §6i/§7.3 tidak menguncinya; field itu tetap terbaca pada kontrak dan tidak mengubah hitungan/syarat status mana pun pada tahap ini.
  - Pemeriksaan penjaga yang sama diulang pada `submitForApproval` (terhadap baris tersimpan, mengecualikan invoice sendiri) dan pada finalisasi approval (handler) — invoice tidak dapat lolos approval dengan gross yang kini melampaui eligibilitas/sisa kontrak. Snapshot baris yang sudah terbit tidak pernah dihitung ulang sesudahnya (pembatalan draft termin lebih awal tidak menulis ulang termin sesudahnya; selisih yang belum tertagih ditagih lewat invoice atas opname yang volumenya belum tertagih).
- **Status termin, bukan status pembayaran parsial terpisah:** `Invoice` berstatus `Draft → Submitted → Approved|Rejected` (lewat approval), `Approved → Paid`, `Draft → Cancelled` (hanya draft). Pembayaran parsial **tidak** mengubah status invoice (tetap `Approved`); kumulatif diterima dibaca sebagai Σ `allocation_amount` transaksi `termin_receipt` tertaut invoice itu (`InvoiceService::receivedAmount`). Status `Rejected` dapat diajukan ulang lewat `submitForApproval` (nomor yang sudah teralokasi dipertahankan). Tidak ada status di luar daftar ini.
- **Gate `Paid` dikunci dari spec §7.3, urutan persis diterapkan pada titik transisi `Approved → Paid`:** invoice wajib sudah `Approved` (approval §5.3 lolos) **dan** ada BA termin tertanda gate-usable (`DocumentAttachmentService::usableForGate(Invoice::class, $id, 'signed_minutes')`) **dan** ada berkas invoice gate-usable (`usableForGate(..., 'invoice_document')`) **dan** kumulatif diterima ≥ `net_amount`. Penerimaan parsial — termasuk penerimaan yang menggenapkan kumulatif — tetap dicatat walau BA/berkas belum lengkap (§14.1 butir 8: pembayaran parsial boleh dicatat; status `Paid` tercapai saat kumulatif ≥ nilai invoice), tetapi invoice **tetap berstatus `Approved`** sampai gate berkas terpenuhi; penyelesaian gate sesudahnya terjadi pada `InvoiceService::attachBerkas` yang memanggil `transitionToPaidIfSettled` sesudah lampiran baru berstatus `Submitted`. Opname asal wajib tetap `Approved` pada pemeriksaan gate (status kelompok/entry tidak pernah kembali dari `Approved` pada jalur existing). Info faktur pajak (`tax_invoice_number`/`tax_invoice_date`) adalah data manual dan **bukan** syarat gate (spec §6i “informasi faktur pajak yang melekat pada invoice” — tanpa hitung pajak, tanpa e-Faktur, non-goal §2.2).
- Titik gerbang periode dikunci (spec §5.6, pola posting Tahap 4–6): `PeriodLockService::ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod` existing (`app/Domains/Platform/Periods/Services/PeriodLockService.php:45`; hierarki `(branch, project) → (branch, ALL) → (ALL, project) → (ALL, ALL)`; tanpa kandidat → `PERIOD_NOT_DEFINED`, kandidat mana pun bukan `Open` → `PERIOD_CLOSED`) dipanggil pada **posting bertanggal**, dengan pola dua kali yang sama di semua mutator uang: sekali sebagai fail-fast sebelum transaksi penulis dan sekali lagi di dalam transaksi sesudah baris proyek terkunci, sebelum tulis apa pun. Titiknya: (a) `InvoiceService::submitForApproval` dan finalisasi `markApprovedByApproval` untuk `invoice_date`; (b) `FinancialTransactionService::createManual`/`receiveInvoicePayment`/`payPayable`/`payPayroll`/`releaseRetention` untuk `transaction_date`. Pembuatan/edit `Invoice` `Draft` (termasuk lampiran berkas dan info faktur pajak) **tidak** memanggil `ensureOpen` — draft adalah persiapan, perbuatan postingnya adalah submit/approval/kas.
- **Kas adalah satu jalur (spec §6i prinsip domain):** `FinancialTransaction` adalah satu-satunya penulis uang pada tahap ini — tidak ada jalur tulis `paid_amount`/status lunas di resource mana pun selain lewat `FinancialTransactionService`. Transaksi bersifat ledger append-only: model tanpa `SoftDeletes`, service tanpa method update/delete; koreksi bukan fitur tahap ini (lihat “di luar cakupan”). Setiap transaksi alokasi menyimpan `allocation_amount` + `allocation_currency_code` (nilai terkonversi ke mata uang kewajiban target pada tanggal transaksi — snapshot yang dibekukan, tidak pernah dihitung ulang dari kurs terkini) di samping `amount`/`currency_code` transaksi dan `amount_project_currency` (hasil konversi ke mata uang proyek). Transaksi manual `allocation_*` selalu null. Penjaga kumulatif semua alokasi bekerja pada `allocation_amount` per mata uang target dengan baris proyek terkunci; kelebihan sisa kewajiban ditolak `DomainException('FINANCE_ALLOCATION_EXCEEDS_REMAINING')` sebelum tulis.
- Model data multi-mata-uang (spec §5.7, §14.1 butir 11): setiap nilai uang adalah string decimal bcmath tanpa float di semua boundary (helper privat pola Tahap 4–6: regex desimal `^\d+(\.\d+)?$` sesudah trim **sebelum** bcmath apa pun — notasi eksponen `1e3`, tanda, dan pemisah ribuan ditolak `ValidationException` per field, dengan paling banyak 2 digit desimal untuk uang). Mata uang proyek adalah jangkar laporan: `exchange_rate_to_project` = `CurrencyService::snapshotRate(string $fromCurrency, string $toCurrency, DateTimeImmutable $at, ?int $companyId = null): ?string` existing (`app/Domains/Platform/Currency/Services/CurrencyService.php:42`, final termasuk parameter company ruling P-15; mata uang sama selalu `'1.000000'` tanpa menyentuh tabel) dari mata uang transaksi ke `Project.currency_code` pada `transaction_date`, dan `amount_project_currency = bcmul(amount, exchange_rate_to_project, 2)` (formula yang sama dengan `CurrencyService::convert` `:65`); rate null → `DomainException('EXCHANGE_RATE_NOT_FOUND')` sebelum tulis. `Contract.currency_code` wajib sama dengan mata uang proyek (sudah ditegakkan `ContractService` Tahap 2), sehingga invoice selalu bermata uang proyek; `Payable.currency_code`/`PayrollEntry.currency_code` adalah mata uang kewajibannya masing-masing (target konversi alokasi).
- `DocumentAttachment` adalah satu-satunya mekanisme berkas (spec §5.5): tipe berkas termin yang **sudah ada** di `DocumentAttachment::TYPES` master (13 nilai, terverifikasi `app/Domains/Documents/Models/DocumentAttachment.php:34`, termasuk `'invoice_document'` dan `'signed_minutes'`) — **tidak ada penambahan `TYPES` dan tidak ada migrasi attachment**. Pemetaan Tahap 7 dikunci: BA opname/termin tertanda = `signed_minutes` menempel pada `Invoice`; berkas invoice termin = `invoice_document` menempel pada `Invoice` (taksonomi §7.1 mengikat keduanya ke `Invoice`). Kwitansi/faktur pendukung lain boleh menempel sebagai `other` tetapi **tidak** menggerbang apa pun (tidak ada tipe kwitansi kanonis; mengarang tipe baru dilarang keputusan ini). Pembuatan lampiran hanya lewat `DocumentAttachmentService` (`storeFile` → `attach` → `submit`, pola `MaterialApprovalService::attachCertificate`/`ProgressEvidenceService::attachEvidence`, termasuk cleanup kunci kanonis bila `attach` gagal dan seluruh pemeriksaan bisnis sebelum `storeFile`); BA yang memenuhi gate adalah yang berstatus `Submitted`/`Approved` (`GATE_STATUSES` existing dibaca lewat `usableForGate`). Attach tidak menjalankan approval attachment kedua (keputusan attachment atas BA adalah keputusan approval invoice-nya).
- Nomor dokumen termin per company × cabang × proyek × jenis × tahun, unik dan tidak pernah dipakai ulang, lewat `DocumentNumberService::next(...)` existing (format default `'{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}'`, `{SEQ}` 6 digit; signature `next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string` `app/Domains/Platform/Numbering/Services/DocumentNumberService.php:91`) dengan protokol P-12 dan tipe dokumen **`'invoice'`**: seluruh validasi (scope, Closed, opname Approved, penjaga kumulatif/kontrak, `ensureOpen(invoice_date)`, dan resolusi rantai approval read-only) selesai **sebelum** alokasi; alokasi berjalan **sebelum** `DB::transaction` penulis submit dibuka dan hanya bila `number` masih null (draft tidak bernomor — pola PO Tahap 4; nomor teralokasi yang gagal di penulis menjadi gap registry yang sah dan tidak pernah dipakai ulang, spec §5.6). `FinancialTransaction`, `InvoiceLine`, dan pelepasan retensi **tidak** bernomor dokumen (ledger/kolom turunan teridentifikasi oleh proyek + tanggal + kategori + target alokasinya); nomor `PayrollEntry`/`Payable` tidak berubah.
- Tanggal input **baru** pada tahap ini wajib parse ketat `Y-m-d` pola `ScheduleService::parseDate` (`app/Domains/Engineering/Services/ScheduleService.php:605`, `DateTimeImmutable::createFromFormat('!Y-m-d', ...)` + round-trip sama persis, penolakan `ValidationException` per field); helper lax `ContractService::normalizeDate` **dilarang** untuk input baru tahap ini (Minor deferred final Tahap 2, dinyatakan eksplisit di sini); setiap service baru menulis helper privat ketatnya sendiri mengikuti pola duplikasi existing per service.
- Proyek `Closed` read-only (spec §5.7): semua mutasi keuangan baru menolak `DomainException('PROJECT_CLOSED')` lewat trait existing `App\Domains\Platform\Support\AssertsProjectNotClosed::assertProjectNotClosed(Project $project)` (`app/Domains/Platform/Support/AssertsProjectNotClosed.php:24`) di service pemiliknya — sebelum `storeFile`/alokasi nomor/tulis pada jalur terkait. Ini termasuk finalisasi approval invoice (`markApprovedByApproval` memeriksa ulang Closed di dalam transaksi handler — keputusan sadar berbeda dari finalisasi opname Tahap 5 yang tidak memeriksanya, karena approval invoice adalah perbuatan terbit dokumen keuangan baru). Baca/view dan semua query read-only (budget actual, outstanding) tetap boleh pada proyek `Closed`. Policy `update` menolak record milik proyek `Closed` dan aksi generik Filament digerbang visibilitasnya (pola final Tahap 3); select proyek pada form resource baru mengecualikan `Closed` sejak awal. Tidak ada jalur buka-kembali proyek `Closed`.
- Penugasan baru anti-arsip (ruling lintas tahap): entitas yang ditugaskan ke catatan keuangan **baru** wajib ada, tidak terarsip (`deleted_at` null), dan untuk master berflag `is_active` berstatus aktif bila pemeriksaan itu memang syarat penugasan barunya; lookup service berjalan tanpa global scope konteks ambient tetapi mengecualikan trashed, lalu memeriksa relasi scope terhadap proyek (se-company; cabang mengikuti strict proyek). Berlaku untuk `OpnamePeriod`/`Contract`/`RabItem`/`PurchaseOrder` pada pembuatan termin dan kas manual, serta `Payable`/`PayrollEntry`/`Invoice` target alokasi. Status revisi induk `RabItem` (`Approved`/`Superseded`/…) **tidak** digerbang termin: termin membaca status `Approved` dari `OpnamePeriod` + entry-nya saja — progres lama pada revisi yang sesudah itu tersupersede VO tetap dapat ditagih (spec §7.4: progres lama tetap pada revisi di mana ia dicatat), dan finalisasi opname sudah menegakkan revisi `Approved` pada momen approval-nya.
- **Pelepasan retensi adalah pencatatan terjadwal/terjadi, bukan workflow serah terima (keputusan titik spec):** spec §9.7 menempatkan PHO/FHO, masa pemeliharaan, dan pengumpulan as-built sebagai alur penutup proyek, dan §12 Tahap 7 hanya mendaftar “retensi potong/lepas” dalam domain keuangan — plan ini karena itu membangun hanya perbuatan keuangannya: `FinancialTransactionService::releaseRetention` mencatat kas keluar berkategori `retention_release` bertanggal dengan `contract_id` dan `retention_stage` (nama tahap dari jadwal kontrak), tanpa entitas PHO/FHO, tanpa transisi status proyek, tanpa checklist syarat pelepasan kontraktual selain penjaga jumlah. Penjaga jumlah: kumulatif pelepasan (dalam mata uang proyek, dari `amount_project_currency`) tidak pernah melebihi retensi tertahan = Σ `retention_amount` invoice berstatus `Approved|Paid` proyek itu dikurangi pelepasan sebelumnya; pelanggaran → `DomainException('RETENTION_RELEASE_EXCEEDS_HELD')`. Bila `retention_stage` terisi dan kontrak punya `retention_release_schedule` tidak kosong, stage wajib ada persis pada salah satu `stage` jadwal (list `{stage, percent, conditions}` Tahap 2) else `DomainException('RETENTION_RELEASE_STAGE_UNKNOWN')` — jadwal kosong berarti stage bebas sebagai data. Persen jadwal tidak dipakai menghitung jumlah lepas pada tahap ini (jumlah adalah nilai kas yang dicatat aktor, dijaga hanya oleh plafon tertahan); workflow PHO/FHO dan syarat checklist-nya adalah pekerjaan alur 7 di luar Tahap 7.
- **Komposisi budget vs actual dikunci (keputusan builder eksplisit dari spec §6i yang hanya mendaftar “budget vs actual per `RabItem`; biaya tidak langsung proyek”, dibaca bersama §12 kriteria “cocok dengan kas yang tercatat padanya”):** budget per item = `RabItem::computedAmount()` (`bcmul(volume, unit_price, 2)`) revisi `Approved` berjalan proyek itu (maksimal satu — approval revisi baru men-supersede yang lama, `RabRevisionService::markApprovedByApproval`), dikonversi ke mata uang proyek pada `approved_at` revisi bila mata uang item berbeda. Actual per item adalah jumlah empat komponen berikut, masing-masing dikonversi ke mata uang proyek pada tanggal komponennya via `snapshotRate` (mata uang sama = persis; rate null → `EXCHANGE_RATE_NOT_FOUND`, fail-closed):
  1. **Material terpakai:** Σ `StockMovement::computedTotal()` (`quantity × unit_cost` 2dp) untuk movement `type = out` ber-`rab_item_id` = item — `unit_cost` movement keluar sudah valuasi rata-rata tertimbang penerimaan pada saat posting (`StockService::issue`, §14.1 butir 9); movement `in` dan `adjustment` tidak dihitung (penerimaan supplier bukan pemakaian, adjustment adalah koreksi pool).
  2. **Sertifikasi subkon:** Σ `Payable::computedAmount()` (`quantity × unit_price`) untuk payable ber-`subcontractor_id` terisi dan `rab_item_id` = item — setiap payable subkon lahir dari qty tersertifikasi (`PayableService::recordSubcontractorCertification`), jadi ini nilai jasa tersertifikasi, terlepas sudah/belum dibayar. Payable supplier **tidak** dihitung di sini (materialnya dihitung saat terpakai pada komponen 1 — menghitung keduanya adalah dobel).
  3. **Upah terikat item:** Σ `PayrollEntry.amount` ber-`rab_item_id` = item (nilai manual Tahap 6 apa adanya; payroll tanpa `rab_item_id` adalah biaya proyek yang tidak dialokasikan ke item).
  4. **Kas langsung terikat item:** Σ `amount_project_currency` transaksi manual berkategori `direct_cost` ber-`rab_item_id` = item (sudah tersimpan terkonversi, tidak dikonversi ulang).
  Transaksi penyelesaian (kategori `payable_payment`/`payroll_payment`/`termin_receipt`/`retention_release`) **tidak pernah** menjadi komponen actual — kas itu melunasi kewajiban yang biayanya sudah diakui komponen 1–3, dan menghitungnya lagi adalah dobel (service memfilter kategori secara eksplisit). Selisih per item: `variance_amount = bcsub(budget_amount, actual_amount, 2)` (positif = di bawah budget). **Biaya tak langsung/overhead** hanya di level proyek: Σ `amount_project_currency` transaksi keluar berkategori `overhead` proyek itu (`BudgetActualService::overheadForProject`), dan kategori `overhead` menolak `rab_item_id` terisi pada `createManual` — overhead tidak pernah dialokasikan paksa per item.
- `AuditLog` append-only before/after (spec §5.4): model baru memakai `HasAuditLog`; transisi domain (invoice `submitted`/`approved`/`rejected`/`paid`/`cancelled`, status `Payable`/`PayrollEntry` menjadi `PartiallyPaid`/`Paid`) menekan baris generik observer lewat `suppressNextAuditLog()` lalu menulis tepat satu baris manual ber-event domain — satu baris per perubahan bisnis per entitas, tidak dobel observer (pola Tahap 1–6). Baris `InvoiceLine` dibuat dengan audit generik ditekan (pembuatan invoice adalah satu audit header). Pembuatan `FinancialTransaction` dibiarkan audit generik observer `created` existing (tanpa audit manual kedua). Transisi status target yang tidak berubah (mis. payable tetap `PartiallyPaid` sesudah pembayaran parsial kedua) tidak menulis audit target.
- Komunikasi antar-domain hanya melalui service publik domain pemilik (spec §11.2): domain `Finance` membaca `OpnamePeriod`/`ProgressEntry` untuk eligibilitas termin dan me-referensikan `Payable`/`PayrollEntry`/`PurchaseOrder`/`StockMovement` sebagai target alokasi/komponen baca — domain `Finance` adalah pemilik pembayaran, sehingga transisi status lunas `Payable` olehnya mengikuti antisipasi eksplisit docblock `Payable` Tahap 4 (“pembayaran Tahap 7 akan menambah transisi status lewat service keuangan”) dan keputusan simetris yang sama dinyatakan untuk `PayrollEntry` pada Task 6; tidak ada penulisan ke tabel domain lain selain kolom status target itu. Service pemilik existing yang diconsumsi read-only: `CurrencyService`, `PeriodLockService`, `DocumentNumberService`, `DocumentAttachmentService`, `ApprovalService`/`ApprovalConfigService`.
- Kunci baris untuk semua penjaga kumulatif mengikuti pola existing: setiap mutator `Finance` mengunci baris `Project` pemiliknya `lockForUpdate` **paling pertama** di dalam transaksi penulis (serialisasi per proyek untuk hitungan kumulatif termin, alokasi, dan pelepasan), lalu baris target (invoice/payable/payroll/contract) bila perlu; seluruh bacaan penjaga dihitung ulang dari angka terkunci sesudah kunci diperoleh (pola `PayableService::recordSubcontractorCertification`, `StockService::issue`). Urutan kunci yang sama di semua jalur mencegah deadlock antar-mutator keuangan.
- Di luar cakupan Tahap 7 (jangan dibangun di plan ini): jurnal umum/GL akuntansi dan ekspor/impor CSV akuntansi (Tahap 8 — spec §6l/§2.2 butir 2; `FinancialTransaction` adalah ledger kas proyek, bukan jurnal), pajak terhitung apa pun dan e-Faktur (faktur pajak di sini hanya info), pembayaran lewat gateway bank/kanal pembayaran, dashboard direksi/deviasi/kurva-S actual dan ekspor Excel/PDF (Tahap 8 — service budget-actual dan outstanding plan ini adalah fondasi bacanya, bukan dashboard), workflow PHO/FHO/serah terima dan as-built (§9.7 di luar titik keuangan di atas), reversal/edit/hapus transaksi kas (ledger append-only; method koreksi adalah pekerjaan lain), termin atas opname yang belum `Approved` dan fitur termin baru lain (mekanisme termin untuk opname berikutnya memakai jalur yang sama — bukan fitur baru).
- Soft-delete/arsip untuk dokumen operasional `Invoice` (bukan hapus fisik, spec §5.7); `FinancialTransaction` dan `InvoiceLine` sengaja **tanpa** `SoftDeletes` (ledger kas append-only dan snapshot baris termin yang immutable). Tidak ada aksi hapus generik pada resource Tahap 7.
- Urutan garap 8 tahap (spec §12) adalah pengurutan internal pengerjaan dan pengujian, bukan rencana rilis bertahap ke pengguna (spec §3.5, §4.1).

## Review Focus

Lima kondisi/input berikut paling mungkin menggigit; tiap baris dipin oleh test penahan di task pemiliknya.

1. **Dobel termin atas volume yang sama** — dua invoice draft konkuren, invoice kedua atas opname yang sama, atau termin opname awal dibuat sesudah volumenya tertagih lewat termin tangkap-sisa opname sesudahnya, sehingga Σ gross termin melampaui nilai kumulatif `Approved` (implikasi §6i, §7.3 butir 1, §12 kriteria Tahap 7); test: `test_second_draft_for_same_opname_is_rejected_by_cumulative_guard` di Task 2 dan `test_submit_rechecks_cumulative_guard_before_number_allocation` di Task 3.
2. **Termin mencapai lunas kas tetapi belum boleh `Paid`** — penerimaan menggenapkan `net_amount` selagi BA tertanda belum ada/baru berstatus `Draft`, sehingga status `Paid` terbit tanpa gate §7.3; test: `test_full_receipt_without_signed_ba_stays_approved_until_berkas_complete` di Task 4.
3. **Alokasi pembayaran melampaui sisa kewajiban atau balapan dobel** — dua pembayaran parsial konkuren (atau satu pembayaran melebihi sisa) sama-sama lolos terhadap bacaan awal sehingga payable/payroll/invoice terlunasi melebihi nilainya atau statusnya berputar dua kali (implikasi §14.1 butir 8); test: `test_payable_allocation_exceeding_remaining_is_rejected_without_writing_cash` di Task 5 (pola sama dipin Task 4 untuk invoice dan Task 6 untuk payroll).
4. **Posting uang masuk periode Closed/undefined atau proyek Closed lewat celah urutan** — `ensureOpen` hanya pada fail-fast sebelum kunci sehingga periode yang tertutup di antaranya, atau rate snapshot hilang sesudah sebagian tulisan lahir, menyisakan transaksi kas/setengah status (implikasi §5.6, protokol P-12); test: `test_manual_transaction_in_closed_period_or_without_rate_is_rejected_before_write` di Task 1 (pola pemeriksaan ulang di dalam kunci dipin Task 5 untuk pembayaran hutang).
5. **Actual dobel menghitung penyelesaian kas** — pembayaran hutang supplier (ditambah komponen material terpakai) atau pembayaran upah ikut masuk actual per item sehingga budget–actual tidak cocok dengan catatan biayanya (implikasi §6i, kriteria §12); test: `test_budget_actual_excludes_settlement_cash_and_supplier_payable` di Task 8.

---

## File Structure

Struktur mengikuti spec §11: domain baru di `app/Domains/Finance/` dengan tanggung jawab satu file (model, service, policy, Filament resource + pages, test per domain). Resource didaftarkan **eksplisit** di `app/Providers/Filament/AdminPanelProvider.php` oleh task pemiliknya (pola Tahap 1 Task 1), policy model didaftarkan lewat `Gate::policy(...)` di `app/Providers/PlatformServiceProvider.php` oleh task pemiliknya, dan registrasi handler approval `Invoice` juga di provider yang sama oleh Task 3. Migrasi mengikuti konvensi Laravel (`database/migrations/<timestamp>_create_<tabel>_table.php` via `php artisan make:model -m`); yang dikunci plan ini adalah **nama tabel** dan isinya, bukan timestamp. Factory model domain memakai pola guessing Task 1 (`Database\Factories\<Model>Factory`).

Keputusan kunci yang dikunci di File Structure ini (dibaca semua task; detailnya di Interfaces task pemilik):

- **Lifecycle Tahap 7 yang tidak dikunci spec adalah keputusan builder eksplisit plan ini** (§15; spec §8 bukan DDL dan hanya mengunci gate `Approved`/`Paid`): `Invoice` `Draft → Submitted → Approved|Rejected`, `Approved → Paid`, `Draft → Cancelled` (status pembayaran parsial tidak pernah menjadi status invoice); `Payable` existing `Open → PartiallyPaid → Paid`; `PayrollEntry` mendapat kolom status senilai `Open → PartiallyPaid → Paid` (Task 6); `FinancialTransaction` record terposting tunggal tanpa lifecycle. Tidak ada status di luar daftar ini.
- **Kategori kas adalah vocabulary tertutup** (konstanta model `FinancialTransaction`): sistem — `termin_receipt` (masuk, hanya `receiveInvoicePayment`), `payable_payment` (keluar, hanya `payPayable`), `payroll_payment` (keluar, hanya `payPayroll`), `retention_release` (keluar, hanya `releaseRetention`); manual — `direct_cost` (keluar, `rab_item_id` opsional), `overhead` (keluar, `rab_item_id` wajib null), `other_income` (masuk, `rab_item_id` wajib null), `other_expense` (keluar, `rab_item_id` wajib null). Arah transaksi diturunkan dari kategori pada jalur sistem/manual, bukan input bebas aktor. `createManual` menolak kategori sistem (`ValidationException` field `category`).
- **Invoice tidak dibuat per `ProgressEntry` dan tidak per termin bebas:** satu invoice menunjuk tepat satu `OpnamePeriod` pemicu dan memuat satu `InvoiceLine` per `RabItem` yang berselisih positif pada hitungan kumulatif Global Constraints; tidak ada unique constraint pada `opname_period_id` (invoice `Rejected`/`Cancelled` tidak mengikat sehingga invoice pengganti atas opname yang sama sah dibuat — penjaga kumulatif, bukan unique, yang mencegah dobel).
- Model baru Tahap 7 memakai `HasCompanyBranch` untuk pengisian scope saat create dan `HasAuditLog` untuk audit; `Invoice` memakai `SoftDeletes` (dokumen operasional), sedangkan `FinancialTransaction` dan `InvoiceLine` sengaja tanpa `SoftDeletes` dan tanpa jalur update/delete service.
- Halaman budget-actual adalah **Filament Page baca** (`Filament/Pages/BudgetActualPage.php`), bukan Resource model — budget-actual adalah read model lintas entitas (spec §6k turunan baca), tidak ada tabel/modelnya sendiri; datanya seluruhnya dari `BudgetActualService`.

### Domain Finance — `app/Domains/Finance/` (spec §6i, §11)

- `Models/FinancialTransaction.php` (`financial_transactions`), `Services/FinancialTransactionService.php`, `Policies/FinancialTransactionPolicy.php`, `Filament/Resources/FinancialTransactionResource.php` (+ pages; halaman create hanya memanggil `createManual`) — Task 1. Method alokasi `receiveInvoicePayment` (Task 4), `payPayable` (Task 5), `payPayroll` (Task 6), dan `releaseRetention` (Task 7) ditambahkan ke service yang sama oleh task pemiliknya.
- `Models/Invoice.php` (`invoices`), `Models/InvoiceLine.php` (`invoice_lines`), `Services/InvoiceService.php`, `Policies/InvoicePolicy.php`, `Policies/InvoiceLinePolicy.php`, `Filament/Resources/InvoiceResource.php` (+ pages; aksi lampirkan berkas, info faktur pajak, cancel) — Task 2. Aksi submit approval dan registrasi handler `Approvals/InvoiceApprovalHandler.php` — Task 3. Aksi terima pembayaran — Task 4 (Modify resource).
- `Services/BudgetActualService.php`, `Filament/Pages/BudgetActualPage.php` (+ Blade `resources/views/filament/finance/budget-actual.blade.php`) — Task 8.

### Perubahan domain existing

- `app/Domains/Procurement/Models/Payable.php` — Modify Task 5: tambah konstanta `STATUS_PARTIALLY_PAID`/`STATUS_PAID` (tanpa migrasi — kolom `status` string existing). `app/Domains/Procurement/Services/PayableService.php` — Modify Task 5: `outstandingByCurrency` menghitung sisa (nominal dikurangi alokasi `payable_payment`) untuk status `Open|PartiallyPaid`, bukan lagi nominal penuh status `Open` saja. `app/Domains/Procurement/Filament/Resources/PayableResource.php` — Modify Task 5: aksi bayar.
- `app/Domains/FieldHR/Models/PayrollEntry.php` — Modify Task 6: tambah konstanta status + default model `Open` + kolom `status` pada fillable; migrasi alter `payroll_entries` menambah kolom `status` (string, default `Open`). `app/Domains/FieldHR/Filament/Resources/PayrollEntryResource.php` — Modify Task 6: kolom status + aksi bayar. `PayrollEntryService` **tidak diubah** (pembuatan payroll existing mengisi kolom baru dari default model/DB).
- `app/Domains/Contract/Models/Project.php` — Modify Task 1 (`financialTransactions()`) dan Task 2 (`invoices()`); `app/Domains/Field/Models/OpnamePeriod.php` — Modify Task 2 (`invoices()` HasMany). `app/Domains/Contract/Filament/Resources/ContractResource.php` — Modify Task 7: aksi lepas retensi.
- `app/Domains/Documents/Models/DocumentAttachment.php` — **tidak diubah** (kedua tipe berkas termin sudah ada di `TYPES`); `app/Domains/Platform/Currency|Periods|Numbering|Approvals` — **tidak diubah** (diconsumsi read-only existing).

### Permission, factory, dan test

- `app/Domains/Master/Support/PermissionCatalog.php` — Modify per task pemilik (pola `<domain>.<resource>.<action>`): Task 1 `finance.financial-transactions.view/create`, Task 2 `finance.invoices.view/create/update` (total katalog 157 → **163**). Task 3 pengajuan approval memakai `approvals.requests.submit` existing; aksi terima pembayaran (Task 4) digerbang `finance.invoices.update`; aksi bayar hutang/upah dan lepas retensi (Task 5–7) digerbang `finance.financial-transactions.create` + scope strict service;  keenam permission baru itu adalah Task 1 (`view`/`create`) + Task 2 (`view`/`create`/`update`) + Task 8 (`finance.budget-actual.view` saja, di-seed pada Task 8), total akhir 163.
- `database/factories/{FinancialTransaction,Invoice,InvoiceLine}Factory.php` — dibuat task pemilik model; factory tidak menyelaraskan company antar-relasi secara otomatis (pola Tahap 1–6) — test selalu mengisi `company_id` dan relasi se-company secara eksplisit.
- `tests/Feature/Finance/{FinancialTransactionTest,InvoiceTest,InvoiceApprovalTest,InvoicePaymentTest,PayablePaymentTest,PayrollPaymentTest,RetentionReleaseTest,BudgetActualTest,TahapTujuhEndToEndTest}.php`.

### Roadmap plan berikutnya (plan terpisah per tahap — aplikasi tetap satu aplikasi penuh)

Plan berikut **belum** ditulis dan bukan bagian dokumen ini; fondasi Task 1–9 di bawah adalah kontrak yang dikonsumsi tahap berikutnya.

- `docs/superpowers/plans/YYYY-MM-DD-manpro-tahap-8-laporan-notifikasi-hardening.md` — Laporan, notifikasi, dan hardening (spec §6k–§6l, §5.8): dashboard direksi/proyek, laporan owner, kurva-S rencana vs actual, deviasi jadwal/biaya dari service budget-actual dan outstanding Tahap 7, ekspor Excel/PDF dan jurnal/CSV akuntansi, email + WA modular, hardening dan restore teruji; selesai bila ketujuh alur §9 lulus sebagai uji end-to-end.

---

## Tasks

Konvensi yang berlaku untuk semua task: test ditulis dulu dan dijalankan untuk memastikan gagal sebelum implementasi (TDD); setiap task diakhiri satu commit sendiri dengan pesan konvensional (`feat: ...`); test dijalankan dengan `php artisan test --filter=<NamaTest>` dari root repo. Nama class, method, permission, status, exception code, dan field yang ditulis di blok **Interfaces** sebuah task adalah nama kanonis — task berikutnya tidak boleh memakai nama lain untuk hal yang sama. Baseline awal sebelum Task 1: `php artisan test` hijau seluruhnya (suite Tahap 1–6 terintegrasi, **592 test** pada HEAD 5de31fe, terverifikasi pada brief tahap ini) — task yang mematahkan test lama wajib memperbaikinya dalam task yang sama.

Prasyarat signature aktual yang dikonsumsi plan ini (diverifikasi dari kode master, jangan ditebak ulang): `Contract` fillable memuat `retention_percent` (cast `decimal:2`, default model `'0.00'` `:74`), `retention_release_schedule` (cast `array`; item `{stage, percent, conditions}` — satu-satunya “jadwal termin” kontrak, **tidak ada** entitas/line jadwal termin terpisah), `payment_term_days` (int nullable), `payment_term_description` (nullable); `Contract::currentValue(): string` (`app/Domains/Contract/Models/Contract.php:102`, `value` + Σ `change_amount` amendment `Approved`, bcmath 2dp); `Project::contract(): HasOne` (`Project.php:139`, sisi terbalik `contracts.project_id` UNIQUE), `Project.currency_code`, konstanta `STATUS_DRAFT|ACTIVE|CLOSED`; `RabItem::computedAmount(): string` (`app/Domains/Engineering/Models/RabItem.php:100`, `bcmul(volume, unit_price, 2)`), kolom `volume` decimal:4, `unit_price` decimal:2, `weight_percent` decimal:4, `currency_code`; `RabRevision` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|SUPERSEDED` dan `totalAmount(): string` — revisi `Approved` berjalan maksimal satu per proyek karena `RabRevisionService::markApprovedByApproval` men-supersede revisi `Approved` sebelumnya; `OpnamePeriod` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED`, `period_start`/`period_end` cast date, relasi `progressEntries()` terurut id (`app/Domains/Field/Models/OpnamePeriod.php:54`); `ProgressEntry` konstanta `STATUS_DRAFT|SUBMITTED|APPROVED`, cast `period_volume`/`cumulative_volume` decimal:4, `rab_item_id`, `opname_period_id`, `progress_date` (`ProgressEntry.php:68`); pola penjumlahan yang dikonsumsi termin: `OpnamePeriodApprovalService::approvedVolumesBefore` (`:313`, Σ `period_volume` entry `Approved` per item) dan `cumulativeSnapshots` (`:291`); `Payable` hanya konstanta `STATUS_OPEN = 'Open'` (`app/Domains/Procurement/Models/Payable.php:51`), fillable `project_id, purchase_order_id, purchase_order_line_id, goods_receipt_line_id, supplier_id, subcontractor_id` (tepat satu pihak terisi), `rab_item_id` nullable, `quantity` decimal:4, `unit_price` decimal:2, `currency_code`, `payable_date` date, `status`, `notes`; `computedAmount(): string` (`:101`); `PayableService::outstandingByCurrency(int $projectId, ?int $supplierId = null, ?int $subcontractorId = null): array` (`PayableService.php:246`, saat ini hanya status `Open` nominal penuh — diubah Task 5); `PurchaseOrderLine.certified_quantity` decimal:4 (progres sertifikasi subkon Tahap 4); `StockMovement` konstanta `TYPE_IN|OUT|ADJUSTMENT` nilai `'in'|'out'|'adjustment'` (`StockMovement.php:45`), `computedTotal(): string` (`:94`), `rab_item_id` nullable, `unit_cost` decimal:4, `currency_code`, `movement_date`; `StockService::issue(array, User): StockMovement` (`StockService.php:178`) menilai movement keluar dari `averageCost` pool sebelum movement itu (`:224`) dan `averageCost` (`:122`) hanya dari penerimaan — komponen material task 8 membaca nilainya yang sudah terposting; `PayrollEntry` tanpa kolom status (model `app/Domains/FieldHR/Models/PayrollEntry.php:44`): fillable `number, worker_id, subcontractor_id` (tepat satu sumber), `rab_item_id` nullable, `period_start`/`period_end` date, `amount` decimal:2 manual, `currency_code` snapshot mata uang proyek, `recorded_by` — `PayrollEntryService::create` (Tahap 6) tidak mengisi status apa pun sehingga kolom baru Task 6 terisi default model/DB; `DocumentAttachment::TYPES` 13 nilai memuat `'signed_minutes'` dan `'invoice_document'` (`DocumentAttachment.php:34`), konstanta `STATUS_*` dan `GATE_STATUSES = [Submitted, Approved]`; `DocumentAttachmentService::storeFile(UploadedFile, int): string` (`:72`), `::attach(string,string…): DocumentAttachment` (`:106`), `::submit(int,int)` (`:215`), `::usableForGate(string,int,string): bool` (`:377`); `ApprovalService::submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest` (`ApprovalService.php:64`; guard `APPROVAL_ALREADY_PENDING`, scope subjek non-attachment dari record), `::approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep` (`:156`), `::reject(int,int,string)` (`:216`); interface `ApprovalSubjectHandler::onApproved(ApprovalRequest,int): void`/`onRejected(ApprovalRequest,int,string): void` (`ApprovalSubjectHandler.php:16`) dan `ApprovalSubjectHandlerRegistry::{register,handlerFor}` dengan tiga registrasi existing di `PlatformServiceProvider` (`RabRevision`, `MaterialApproval`, `OpnamePeriod`); `ApprovalConfigService::resolveSteps(string,int,?int): array` dan `::seedDefault(string,int,array)`; `ApprovalRequestPolicy::submit(User,string): bool` (`:42`); `PeriodLockService::ensureOpen(…)` (`PeriodLockService.php:45`, kedua mode fail-closed di Global Constraints); `CurrencyService::snapshotRate(…)` (`CurrencyService.php:42`) dan `::convert(string,string,string,DateTimeImmutable,?int): string` (`:65`, lempar `EXCHANGE_RATE_NOT_FOUND`); `DocumentNumberService::next(…)` (`:91`) dan `::format(…)` (`:66`), `DEFAULT_TEMPLATE` (`:45`); trait `AssertsProjectNotClosed::assertProjectNotClosed(Project): void` (`AssertsProjectNotClosed.php:24`, protected); `ChecksCompanyBranch::withinScope` (strict) / `::withinReadScope` (lenient); helper privat existing yang menjadi pola: `ScheduleService::parseDate(mixed,string): string` (ketat Y-m-d, `:605`, disalin privat per service baru), `PayableService::parseStrictDate`/`normalizeStrictDecimal` sebagai varian siap-salin pola (tetapi untuk **uang** plan ini mengunci regex tanpa tanda `^\d+(\.\d+)?$` Global Constraints); helper `TestCase::useCompanyContext(User): void`. **Tidak ada** domain `Finance`, model `FinancialTransaction`/`Invoice`, subject_key termin, atau permission `finance.*` sama sekali di master saat ini (terverifikasi grep `app/`) — semuanya lahir di plan ini.

### Task 1: Ledger kas `FinancialTransaction` fondasi — manual direct/overhead, snapshot kurs, gerbang periode

**Files:**
- Create: `app/Domains/Finance/Models/FinancialTransaction.php`, `app/Domains/Finance/Services/FinancialTransactionService.php`, `app/Domains/Finance/Policies/FinancialTransactionPolicy.php`, `app/Domains/Finance/Filament/Resources/FinancialTransactionResource.php` (+ pages; halaman create manual saja)
- Create: migrasi tabel `financial_transactions`; `database/factories/FinancialTransactionFactory.php`
- Modify: `app/Domains/Contract/Models/Project.php` (relasi `financialTransactions()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `finance.financial-transactions.view/create`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (policy)
- Test: `tests/Feature/Finance/FinancialTransactionTest.php` (baru)

**Interfaces:**
- Consumes: signature aktual di paragraf prasyarat Tasks; `CurrencyService::snapshotRate`/`convert`; `PeriodLockService::ensureOpen` pada `transaction_date`; trait `AssertsProjectNotClosed`; `ChecksCompanyBranch` (baca lenient/putus strict per tabel Global Constraints); pola kunci baris proyek `lockForUpdate` (`StockService::lockProject`) dan pola helper privat ketat (`parseDate` pola `ScheduleService`, uang regex Global Constraints). Task ini **belum** menyediakan method alokasi (Task 4–7 menambahkannya ke service yang sama) dan **tidak ada** `ApprovalService`/nomor dokumen pada task ini.
- Produces:
  - `App\Domains\Finance\Models\FinancialTransaction` (`financial_transactions`, **tanpa** `SoftDeletes`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `direction` (`in`|`out` — konstanta `DIRECTION_IN`/`DIRECTION_OUT`), `category` (konstanta `CATEGORY_TERMIN_RECEIPT='termin_receipt'`, `CATEGORY_PAYABLE_PAYMENT='payable_payment'`, `CATEGORY_PAYROLL_PAYMENT='payroll_payment'`, `CATEGORY_RETENTION_RELEASE='retention_release'`, `CATEGORY_DIRECT_COST='direct_cost'`, `CATEGORY_OVERHEAD='overhead'`, `CATEGORY_OTHER_INCOME='other_income'`, `CATEGORY_OTHER_EXPENSE='other_expense'`; konstanta `MANUAL_CATEGORIES = [direct_cost, overhead, other_income, other_expense]`), `transaction_date` date, `amount` decimal(18,2) `> 0` absolut (arah dipisah `direction`), `currency_code`, `exchange_rate_to_project` decimal(18,6), `amount_project_currency` decimal(18,2), `allocation_amount` decimal(18,2) nullable, `allocation_currency_code` nullable, `rab_item_id` nullable FK `rab_items`, `purchase_order_id` nullable FK `purchase_orders`, `payable_id` nullable FK `payables`, `invoice_id` nullable FK `invoices` (tabel lahir Task 2; FK penutup ditambahkan Task 2 pada kolom ini — migrasi Task 1 menciptakan kolom tanpa FK constraint ke `invoices` mengikuti pola FK penutup lintas-task existing), `payroll_entry_id` nullable FK `payroll_entries`, `contract_id` nullable FK `contracts`, `retention_stage` nullable string, `counterparty_name` nullable, `reference` nullable (nomor bukti kas eksternal bebas), `notes` nullable, `recorded_by` FK `users` (aktor pencatat). Relasi: `project()`, `rabItem()` nullable, `purchaseOrder()` nullable, `payable()` nullable, `invoice()` nullable, `payrollEntry()` nullable, `contract()` nullable, `recorder(): BelongsTo<User>` (FK `recorded_by`). Trait `HasCompanyBranch` + `HasAuditLog`; `$branchScoped` tidak diset; tidak ada kolom status.
  - `App\Domains\Finance\Services\FinancialTransactionService`:
    ```php
    public function createManual(array $data, User $actor): FinancialTransaction; // $data: project_id, transaction_date, category, amount, currency_code?, rab_item_id?, purchase_order_id?, counterparty_name?, reference?, notes?
    ```
    Method alokasi Task 4–7 (`receiveInvoicePayment`/`payPayable`/`payPayroll`/`releaseRetention`) ditambahkan task pemiliknya dengan signature di Interfaces task itu; helper privat yang lahir di task ini dan dipakai ulang task-task itu (tetap privat pada service yang sama): parse tanggal ketat, normalisasi uang ketat, snapshot kurs proyek, konversi ke mata uang target, dan `lockProject`.
    Semantik dikunci:
    - Method memuat proyek tanpa global scope lalu memeriksa aktor `withinScope` strict terhadap proyek (pelanggaran → `AuthorizationException`); proyek wajib tidak `Closed` (`PROJECT_CLOSED` sebelum tulis) dan tidak terarsip (lookup `whereNull('deleted_at')` else `ModelNotFoundException`).
    - Validasi bentuk (tanpa tulis apa pun): `category` wajib salah satu `MANUAL_CATEGORIES` else `ValidationException` field `category` (kategori sistem termasuk yang sah secara vocabulary ditolak di jalur manual); arah diturunkan kategori (`other_income` → `in`, lainnya `out`); `transaction_date` parse ketat Y-m-d else `ValidationException` field `transaction_date`; `amount` lolos regex uang Global Constraints, maksimal 2 digit desimal (tidak dibulatkan diam-diam), `> 0` else `ValidationException` field `amount`; `currency_code` kosong = `Project.currency_code`, selain itu uppercase trim non-kosong else `ValidationException` field `currency_code` (keberadaan di tabel `currencies` tidak digerbang — pola `StockService::requireCurrencyCode`); `overhead`/`other_income`/`other_expense` dengan `rab_item_id` terisi → `ValidationException` field `rab_item_id`; `direct_cost` dengan `rab_item_id` terisi wajib RabItem tanpa trashed se-proyek dan se-company else `DomainException('FINANCE_RAB_ITEM_NOT_USABLE')` (status revisi induk tidak diperiksa, pola `StockService::resolveUsableRabItem`); `purchase_order_id` bila terisi wajib PO tanpa trashed milik proyek yang sama else `DomainException('FINANCE_PURCHASE_ORDER_NOT_USABLE')`; field sistem (`payable_id`/`invoice_id`/`payroll_entry_id`/`contract_id`/`allocation_*`/`retention_stage`) bila muncul pada `$data` manual diabaikan — tidak pernah ditulis jalur manual.
    - Kurs: `exchange_rate_to_project` dari `snapshotRate(currency_code, project.currency_code, transaction_date, companyId)`; null → `DomainException('EXCHANGE_RATE_NOT_FOUND')` sebelum tulis; `amount_project_currency = bcmul(amount, rate, 2)`.
    - Urutan tulis (pola semua mutator keuangan plan ini): validasi bentuk + snapshot kurs → `ensureOpen(company, branch proyek, project, transaction_date)` fail-fast → satu `DB::transaction` dalam `runWith(scope proyek, aktor)`: kunci proyek `lockForUpdate`, periksa ulang scope strict + tidak `Closed` + `ensureOpen` pada angka terkunci, tulis satu `FinancialTransaction` (`recorded_by` = aktor; audit generik observer `created`, tanpa audit manual). Kegagalan mana pun sebelum/dalam transaksi tidak menyisakan baris (nomor tidak terlibat pada task ini).
  - Policy: `viewAny`/`view` oleh `finance.financial-transactions.view` (+ `withinReadScope` untuk `view`); `create` oleh `.create`; `update` selalu `false` (ledger append-only tidak punya permukaan edit); tidak ada method `delete`.
  - Resource (list/view + create): create page memanggil `createManual` (form: proyek — opsi mengecualikan `Closed` — `transaction_date`, select `category` hanya `MANUAL_CATEGORIES`, `amount` teks desimal, `currency_code` nullable dengan placeholder mata uang proyek, select `rab_item_id` terfilter proyek terpilih (visible hanya kategori `direct_cost`), select `purchase_order_id` terfilter proyek, `counterparty_name`/`reference`/`notes`); tidak ada halaman edit dan tidak ada aksi hapus. Kolom tabel: proyek, tanggal, arah, kategori, amount + mata uang, `amount_project_currency`, pihak lawan, referensi.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_manual_direct_cost_snapshots_project_currency_amount(): void
{
    $company = Company::factory()->create(['code' => 'KNS']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
    $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR']);
    $rabItem = RabItem::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $this->useCompanyContext($actor);
    $this->openPeriod($project, 2026, 3);

    $txn = app(FinancialTransactionService::class)->createManual([
        'project_id' => $project->id,
        'transaction_date' => '2026-03-10',
        'category' => 'direct_cost',
        'amount' => '1500000.00',
        'rab_item_id' => $rabItem->id,
    ], $actor);

    $this->assertSame('out', $txn->direction);
    $this->assertSame('IDR', $txn->currency_code);
    $this->assertSame('1.000000', $txn->exchange_rate_to_project);
    $this->assertSame('1500000.00', $txn->amount_project_currency);
    $this->assertNull($txn->allocation_amount);
}

public function test_manual_transaction_in_closed_period_or_without_rate_is_rejected_before_write(): void
{
    // Periode Maret Closed (ProjectPeriod status Closed) -> PERIOD_CLOSED, count tetap 0.
    // Transaksi USD tanpa baris ExchangeRate menuju IDR -> EXCHANGE_RATE_NOT_FOUND, count tetap 0.
    // Proyek Closed -> PROJECT_CLOSED sebelum tulis.
}
```

Tambahan wajib di file yang sama: `test_overhead_and_other_categories_reject_rab_item` (`overhead` dengan `rab_item_id` → `ValidationException` field `rab_item_id`; `other_income` pada proyek yang sama tercatat berarah `in`), `test_exponent_amount_and_system_category_are_rejected_on_manual_path` (`'1e6'` → field `amount`; kategori `'termin_receipt'` lewat `createManual` → field `category`), `test_cross_currency_manual_transaction_snapshots_rate` (baris `ExchangeRate` USD→IDR `16000` effective sebelum tanggal: amount `'100.00'` USD → `amount_project_currency` `'1600000.00'`), `test_out_of_scope_actor_cannot_create_manual_transaction` (aktor branch lain/company lain → `AuthorizationException`), dan test Livewire submit `CreateFinancialTransaction` (baris manual terpersist dengan snapshot kurs).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=FinancialTransactionTest`
Expected: FAIL — domain `Finance`, model/service kas belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi + factory + model (konstanta kategori/arah), service `createManual` dengan urutan validasi bentuk → snapshot kurs → fail-fast `ensureOpen` → transaksi terkunci dengan pemeriksaan ulang dan seluruh kode exception Interfaces (helper privat ketat per service), policy, resource lewat service (form kategori manual), permission katalog, registrasi panel + policy di provider, relasi `Project::financialTransactions()`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=FinancialTransactionTest`
Run: `php artisan test --filter=DocumentNumberingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance app/Domains/Contract/Models/Project.php app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/FinancialTransactionFactory.php \
  tests/Feature/Finance/FinancialTransactionTest.php
git commit -m "feat: ledger kas financial transaction dengan transaksi manual dan snapshot kurs"
```

### Task 2: Invoice/termin fondasi — Draft dari opname Approved, baris kumulatif, retensi, dan berkas

**Files:**
- Create: `app/Domains/Finance/Models/Invoice.php`, `app/Domains/Finance/Models/InvoiceLine.php`, `app/Domains/Finance/Services/InvoiceService.php`, `app/Domains/Finance/Policies/InvoicePolicy.php`, `app/Domains/Finance/Policies/InvoiceLinePolicy.php`, `app/Domains/Finance/Filament/Resources/InvoiceResource.php` (+ pages; aksi lampirkan berkas, info faktur pajak, cancel draft)
- Create: migrasi tabel `invoices`, `invoice_lines`, FK penutup `financial_transactions.invoice_id → invoices.id`; `database/factories/{Invoice,InvoiceLine}Factory.php`
- Modify: `app/Domains/Contract/Models/Project.php` (relasi `invoices()`), `app/Domains/Field/Models/OpnamePeriod.php` (relasi `invoices()`), `app/Domains/Master/Support/PermissionCatalog.php` (tambah `finance.invoices.view/create/update`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/PlatformServiceProvider.php` (kedua policy), `app/Domains/Finance/Models/FinancialTransaction.php` (relasi `invoice()` sudah dideklarasikan Task 1 — task ini hanya menutup FK)
- Test: `tests/Feature/Finance/InvoiceTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (`financial_transactions` untuk `receivedAmount`); pola berkas kanonis `storeFile` → `attach` → `submit` (`MaterialApprovalService::attachCertificate`); `OpnamePeriod`/`ProgressEntry` read-only (status + Σ `period_volume` Approved per item dengan join `period_end`); `Contract::currentValue()`; trait `AssertsProjectNotClosed`; `ChecksCompanyBranch`. **Tidak ada** `ApprovalService`, nomor dokumen, `ensureOpen`, atau pembayaran pada task ini (Task 3–4); pembuatan draft sengaja tanpa gerbang periode (Global Constraints).
- Produces:
  - `App\Domains\Finance\Models\Invoice` (`invoices`, `SoftDeletes`): `company_id`, `branch_id` nullable (diturunkan dari proyek), `project_id` FK NOT NULL, `contract_id` FK NOT NULL (snapshot kontrak proyek saat dibuat), `opname_period_id` FK NOT NULL (opname pemicu), `number` nullable string unik (null selama `Draft`; dialokasi Task 3), `status` (`Draft`|`Submitted`|`Approved`|`Rejected`|`Paid`|`Cancelled` — konstanta `STATUS_DRAFT` dst., default `Draft`; konstanta `BINDING_STATUSES = [Draft, Submitted, Approved, Paid]`), `invoice_date` date, `currency_code` (snapshot `Project.currency_code`), `retention_percent_snapshot` decimal(5,2), `contract_current_value_snapshot` decimal(18,2), `gross_amount`/`retention_amount`/`net_amount` decimal(18,2) (jumlah baris, tersimpan — snapshot termin tidak dihitung ulang), `tax_invoice_number` nullable string, `tax_invoice_date` nullable date, `submitted_by` nullable FK `users`, `submitted_at` nullable datetime, `approved_by` nullable FK `users`, `approved_at` nullable datetime, `rejection_reason` nullable, `notes` nullable. Relasi: `project()`, `contract()`, `opnamePeriod()`, `submitter(): BelongsTo<User>` (FK `submitted_by`), `approver(): BelongsTo<User>` (FK `approved_by`), `lines(): HasMany<InvoiceLine>` (terurut id), `gateDocuments(): MorphMany<DocumentAttachment>` terfilter `type in ('signed_minutes','invoice_document')` terbaru dulu. Trait `HasCompanyBranch` + `HasAuditLog` + `SoftDeletes`; `$branchScoped` tidak diset.
  - `App\Domains\Finance\Models\InvoiceLine` (`invoice_lines`, tanpa `SoftDeletes`): `company_id`, `branch_id` nullable (turunan header), `invoice_id` FK cascade, `rab_item_id` FK NOT NULL, `cumulative_volume` decimal(18,4), `unit_price` decimal(18,2) (snapshot harga item), `cumulative_amount` decimal(18,2), `prior_gross_amount` decimal(18,2), `gross_amount` decimal(18,2), `retention_amount` decimal(18,2), `net_amount` decimal(18,2). Relasi: `invoice()`, `rabItem()`. Trait `HasCompanyBranch` + `HasAuditLog`.
  - `App\Domains\Finance\Services\InvoiceService` (fondasi task ini; method submit/handler/paid-gate ditambahkan Task 3 dengan signature di sana):
    ```php
    public function createDraft(array $data, User $actor): Invoice; // $data: opname_period_id, invoice_date, tax_invoice_number?, tax_invoice_date?, notes?
    public function updateDraft(int $invoiceId, array $data, User $actor): Invoice; // hanya Draft; invoice_date?, tax_invoice_number?, tax_invoice_date?, notes? — opname/snapshot keuangan beku
    public function cancelDraft(int $invoiceId, User $actor): Invoice; // hanya Draft
    public function attachBerkas(int $invoiceId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment; // $type: signed_minutes|invoice_document
    public function updateTaxInfo(int $invoiceId, array $data, User $actor): Invoice; // $data: tax_invoice_number?, tax_invoice_date?
    public function receivedAmount(int $invoiceId): string; // Σ allocation_amount kategori termin_receipt tertaut, bcadd 2dp (0.00 bila belum ada)
    public function outstandingByCurrency(int $projectId): array; // per mata uang invoice: Σ (net_amount − receivedAmount) invoice Approved saja, key terurut currency
    ```
    Semantik dikunci:
    - Semua method mutasi memuat invoice/proyek/opname/kontrak tanpa global scope (anti-trashed) lalu memeriksa aktor `withinScope` strict terhadap proyek dan proyek tidak `Closed` sebelum tulis/`storeFile` apa pun (pelanggaran scope → `AuthorizationException`).
    - `createDraft`: `opname_period_id` wajib ada tanpa trashed else `ModelNotFoundException`; opname wajib berstatus `Approved` else `DomainException('INVOICE_OPNAME_NOT_APPROVED')`; proyek = `opname.project_id`; kontrak proyek (`Project::contract`) wajib ada else `DomainException('INVOICE_CONTRACT_REQUIRED')`; `invoice_date` parse ketat Y-m-d else `ValidationException` field `invoice_date`; info faktur pajak opsional divalidasi dengan helper yang sama (`updateTaxInfo`: kosong → null, tanggal tidak ketat → `ValidationException` field `tax_invoice_date`). Perhitungan baris persis rumus Global Constraints dihitung **di dalam** satu `DB::transaction` dengan baris proyek terkunci `lockForUpdate` (bacaan eligibilitas dibuat ulang dari angka terkunci; kegagalan penjaga `INVOICE_NO_ELIGIBLE_PROGRESS`/`INVOICE_GROSS_EXCEEDS_ELIGIBLE`/`INVOICE_EXCEEDS_CONTRACT_VALUE` membatalkan transaksi tanpa baris). Snapshot header: kontrak + proyek dari hasil resolusi, `retention_percent_snapshot` dan `contract_current_value_snapshot` dari kontrak hidup, mata uang proyek; status `Draft`, `number` null. Audit: satu baris generik `created` pada header; audit generik tiap baris ditekan (`suppressNextAuditLog()` per `InvoiceLine`).
    - `updateDraft`: invoice wajib `Draft` else `DomainException('INVOICE_NOT_DRAFT')`; hanya field draft yang berubah (tanggal/invoice info/notes) — `opname_period_id`, kontrak, snapshot persen/nilai, dan seluruh baris tidak dapat diubah lewat method ini (input yang hadir untuknya diabaikan).
    - `cancelDraft`: hanya `Draft` else `INVOICE_NOT_DRAFT`; efek `Cancelled` dengan tepat satu audit manual event `cancelled` (suppress observer). Invoice `Cancelled` tidak mengikat kumulatif (Global Constraints).
    - `attachBerkas`: invoice wajib berstatus `Draft|Rejected|Submitted|Approved` else `DomainException('INVOICE_NOT_ATTACHABLE')`; `$type` wajib `signed_minutes|invoice_document` else `ValidationException` field `type`. Urutan pola kanonis dalam `runWith(scope invoice, aktor)`: `storeFile($file, companyId)` → `attach(Invoice::class, $id, $type, $key, $actorId, $issuer, $project->code, $branchId, $projectId)` dengan cleanup kunci kanonis bila `attach` gagal → `submit(attachmentId, actorId)`; mengembalikan lampiran `Submitted` (gate-usable). Task 4 menambah pemanggilan `transitionToPaidIfSettled` sesudah langkah ini.
    - `updateTaxInfo`: invoice wajib berstatus `Draft|Rejected|Submitted|Approved` else `DomainException('INVOICE_NOT_EDITABLE')`; tanpa `ensureOpen` (data info, bukan posting); audit generik observer `updated` (bukan transisi domain).
  - Policies: header — `viewAny`/`view` oleh `finance.invoices.view` (+ `withinReadScope`); `create` oleh `.create`; `update` oleh `.update` + `withinScope` strict + proyek bukan `Closed`; method `submit(User, Invoice): bool` oleh `approvals.requests.submit` existing + strict + bukan `Closed` (gerbang aksi UI Task 3; penegakan di service + `ApprovalService`). Line policy mengikuti header (view saja). **Tidak ada** permission `delete` dan tidak ada aksi hapus generik (arsip dokumen memakai `cancelDraft` untuk draft).
  - Resource: create page memanggil `createDraft` (form: select opname terfilter — hanya opname `Approved` se-scope strict aktor via closure query — `invoice_date`, `tax_invoice_number`, `tax_invoice_date`, `notes`; nominal tidak diisi form, diturunkan service); halaman edit hanya untuk `Draft` memanggil `updateDraft`; view dengan aksi `attachBerkas` (dua aksi berkas sesuai tipe), `updateTaxInfo` (form kecil), dan `cancel` (visible bila `Draft` + `can update`). Kolom tabel: nomor (placeholder `—` selama draft), proyek, tanggal invoice, opname pemicu, gross/retensi/net, status badge.

- [ ] **Step 1: Tulis failing test**

```php
public function test_create_draft_from_approved_opname_snapshots_cumulative_lines_and_retention(): void
{
    // Proyek IDR; kontrak value 100000000.00 retention_percent 5.00.
    // RabItem volume 100.0000 unit_price 200000.00 pada revisi Approved.
    // OpnamePeriod Approved (period_end 2026-03-31) berisi satu ProgressEntry
    // Approved period_volume 40.0000 untuk item itu.
    $invoice = app(InvoiceService::class)->createDraft([
        'opname_period_id' => $opname1->id,
        'invoice_date' => '2026-04-05',
        'tax_invoice_number' => '010.000-26.00000001',
        'tax_invoice_date' => '2026-04-05',
    ], $actor);

    $this->assertSame('Draft', $invoice->status);
    $this->assertNull($invoice->number);
    $this->assertSame('8000000.00', $invoice->gross_amount);
    $this->assertSame('400000.00', $invoice->retention_amount);
    $this->assertSame('7600000.00', $invoice->net_amount);
    $line = $invoice->lines->first();
    $this->assertSame('40.0000', $line->cumulative_volume);
    $this->assertSame('8000000.00', $line->cumulative_amount);
    $this->assertSame('0.00', $line->prior_gross_amount);
    $this->assertSame('010.000-26.00000001', $invoice->tax_invoice_number); // nomor persis fixture data di atas
}

public function test_second_invoice_bills_only_delta_since_previous_binding_invoice(): void
{
    // Opname2 Approved sesudahnya: entry Approved period_volume 10.0000
    // (kumulatif 50.0000). Invoice kedua atas opname2:
    // cumulative_amount 10000000.00 - prior_gross 8000000.00 = gross 2000000.00,
    // retensi 100000.00, net 1900000.00.
}
```

Tambahan wajib di file yang sama: `test_invoice_from_unapproved_opname_is_rejected` (opname `Submitted` → `INVOICE_OPNAME_NOT_APPROVED`, count invoice 0), `test_second_draft_for_same_opname_is_rejected_by_cumulative_guard` (Review Focus 1: draft kedua atas opname yang sama sesudah draft pertama mengikat → `INVOICE_GROSS_EXCEEDS_ELIGIBLE`, tanpa baris baru), `test_invoice_exceeding_current_contract_value_is_rejected` (kontrak bernilai di bawah kumulatif → `INVOICE_EXCEEDS_CONTRACT_VALUE`), `test_attach_berkas_requires_gate_usable_signed_minutes_or_invoice_document` (tipe di luar dua nilai → `ValidationException` field `type`; lampiran hasil attach berstatus `Submitted` dan `usableForGate` benar untuk pasangan tipenya), `test_cancel_and_update_draft_freeze_amounts` (`cancelDraft` dari `Draft` → `Cancelled` + tepat satu audit `cancelled`; `updateDraft` sesudah `Cancelled` → `INVOICE_NOT_DRAFT`; nominal/baris tidak berubah oleh `updateDraft`), `test_closed_project_and_out_of_scope_actor_cannot_create_draft`, dan test Livewire submit `CreateInvoice` (header `Draft` + baris terpersist, `number` null).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=InvoiceTest`
Expected: FAIL — model/service invoice belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat ketiga migrasi (termasuk FK penutup `financial_transactions.invoice_id`) + factory + kedua model (konstanta status/binding), `InvoiceService` fondasi dengan perhitungan kumulatif, penjaga, dan seluruh kode exception Interfaces (helper privat ketat pola `ScheduleService`; bacaan Σ Approved per item dengan join `period_end` ≤ pemicu), kedua policy, resource lewat service (aksi berkas/tax-info/cancel), permission katalog, registrasi panel + policy di provider, relasi `Project::invoices()`/`OpnamePeriod::invoices()`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=InvoiceTest`
Run: `php artisan test --filter=FinancialTransactionTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance app/Domains/Contract/Models/Project.php app/Domains/Field/Models/OpnamePeriod.php \
  app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php app/Providers/PlatformServiceProvider.php \
  database/migrations database/factories/InvoiceFactory.php database/factories/InvoiceLineFactory.php \
  tests/Feature/Finance/InvoiceTest.php
git commit -m "feat: invoice termin draft dari opname approved dengan retensi dan berkas"
```

### Task 3: Approval termin — submit bernomor P-12, handler `invoice`, dan gerbang Paid

**Files:**
- Create: `app/Domains/Finance/Approvals/InvoiceApprovalHandler.php`
- Modify: `app/Domains/Finance/Services/InvoiceService.php` (tambah `submitForApproval`, `markApprovedByApproval`, `markRejectedByApproval`, `transitionToPaidIfSettled`, `assertPaidGateSatisfied`), `app/Domains/Finance/Filament/Resources/InvoiceResource.php` (aksi submit approval), `app/Providers/PlatformServiceProvider.php` (registrasi handler `Invoice::class`)
- Test: `tests/Feature/Finance/InvoiceApprovalTest.php` (baru)

**Interfaces:**
- Consumes: Task 2 (`InvoiceService` fondasi + baris snapshot); `ApprovalService::submit(Invoice::class, $id, 'invoice', $actorId)` dan keputusan `approve`/`reject` existing (maker ≠ checker, scope strict, peran snapshot — pola `OpnamePeriodApprovalHandler`); `ApprovalConfigService::resolveSteps('invoice', …)` read-only sebagai pemeriksaan pra-alokasi; `DocumentNumberService::next(…, 'invoice', at: invoice_date)`; `PeriodLockService::ensureOpen(invoice_date)`; `DocumentAttachmentService::usableForGate` untuk gate berkas. Tidak ada permission baru (pengajuan memakai `approvals.requests.submit` existing).
- Produces (penambahan pada `InvoiceService` Task 2):
  ```php
  public function submitForApproval(int $invoiceId, User $actor): ApprovalRequest;
  public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void;   // hanya handler
  public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void; // hanya handler
  public function transitionToPaidIfSettled(int $invoiceId, User $actor): bool;
  public function assertPaidGateSatisfied(Invoice $invoice): void;
  ```
  Semantik dikunci:
  - `submitForApproval`: invoice wajib berstatus `Draft` atau `Rejected` else `DomainException('INVOICE_NOT_SUBMITTABLE')`; aktor strict + proyek tidak `Closed`; opname pemicu wajib tetap `Approved` else `INVOICE_OPNAME_NOT_APPROVED`. Urutan P-12 persis: (1) hitungan penjaga kumulatif/kontrak read-only terhadap baris tersimpan mengecualikan invoice ini; (2) `ensureOpen(invoice_date)`; (3) `resolveSteps('invoice', company, branch)` (rantai tidak terkonfigurasi menolak **sebelum** nomor terbakar); (4) bila `number` null, alokasi `next(company, branch, project.code, 'invoice', at: invoice_date)` dalam `runWith(scope proyek, aktor)`; (5) satu `DB::transaction` dalam `runWith`: kunci proyek lalu invoice, periksa ulang status/scope/Closed/penjaga/`ensureOpen`, tulis `Submitted` + `number` + `submitted_by`/`submitted_at` + `rejection_reason` null dengan tepat satu audit manual `submitted` (suppress observer), lalu panggil `ApprovalService::submit(...)` di dalam transaksi yang sama (transaksi approval bergabung; kegagalannya me-rollback efek submit tetapi nomor teralokasi tetap hangus sebagai gap registry yang sah). Pengajuan kedua saat request masih `Pending` ditolak guard existing `APPROVAL_ALREADY_PENDING`.
  - `markApprovedByApproval`: muat invoice terkunci (proyek dikunci lebih dulu dalam transaksi handler), wajib `Submitted` else `DomainException('INVOICE_NOT_SUBMITTED')`; periksa ulang final sebelum efek apa pun: proyek tidak `Closed` (`PROJECT_CLOSED`), opname tetap `Approved`, penjaga kumulatif/kontrak terhadap baris tersimpan mengecualikan diri, `ensureOpen(invoice_date)` — kegagalan mana pun membatalkan keputusan approval utuh (rollback transaksi `ApprovalService`). Efek: `Approved` + `approved_by`/`approved_at` + `rejection_reason` null, tepat satu audit manual `approved` (suppress observer). Hanya dipanggil handler dari dalam transaksi keputusan approval (otorisasi aktor tetap milik `ApprovalService`).
  - `markRejectedByApproval`: wajib `Submitted` else `INVOICE_NOT_SUBMITTED`; efek `Rejected` + `rejection_reason` (alasan kosong sudah ditolak `ValidationException` oleh `ApprovalService::reject`; service ini backstop dengan field `rejection_reason`), tepat satu audit manual `rejected`. Nomor dipertahankan; `submitForApproval` ulang dari `Rejected` tidak mengalokasi nomor baru.
  - `assertPaidGateSatisfied(Invoice)`: urutan pemeriksaan `INVOICE_OPNAME_NOT_APPROVED` (opname tidak lagi `Approved`) → `INVOICE_BA_REQUIRED` (`usableForGate(Invoice::class, id, 'signed_minutes')` false) → `INVOICE_DOCUMENT_REQUIRED` (`usableForGate(..., 'invoice_document')` false). Tidak memeriksa status invoice/kumulatif (milik `transitionToPaidIfSettled`).
  - `transitionToPaidIfSettled(int, User): bool`: dalam satu transaksi terkunci (proyek lalu invoice): invoice wajib berstatus `Approved` (selain itu `false` tanpa tulis — termasuk `Paid` yang sudah terminal), kumulatif `receivedAmount` wajib ≥ `net_amount` dengan `bccomp(..., 2)` (selain itu `false`), gerbang `assertPaidGateSatisfied` wajib lolos (gagal → `false`, tanpa exception — pemanggil kas/berkas tidak boleh gagal hanya karena gate belum lengkap); efek `Paid`, tepat satu audit manual `paid` (suppress observer), return `true`. Method ini tidak menulis kas dan tidak memeriksa `ensureOpen` (tanggal posting kasnya sudah diperiksa pemanggil kas; transisi status bukan posting baru).
  - Handler: `App\Domains\Finance\Approvals\InvoiceApprovalHandler implements ApprovalSubjectHandler`: `onApproved` → `app(InvoiceService::class)->markApprovedByApproval($request, $actorId)`; `onRejected` → `…->markRejectedByApproval($request, $actorId, $reason)` (lazy `app(...)`, pola handler existing). Didaftarkan di `PlatformServiceProvider::boot`: `app(ApprovalSubjectHandlerRegistry::class)->register(Invoice::class, app(InvoiceApprovalHandler::class))`.
  - Resource: aksi tabel/view `submit` (visible bila status `Draft|Rejected` + `ApprovalRequestPolicy::submit($user, 'invoice')` + `can update`) yang memanggil `submitForApproval`.

- [ ] **Step 1: Tulis failing test**

```php
public function test_submit_allocates_invoice_number_and_approval_marks_invoice_approved(): void
{
    // Chain dikonfigurasi: ApprovalConfigService::seedDefault('invoice', company, [['role' => 'Direksi', 'label' => 'Direksi']]).
    // Maker ≠ checker (dua user berbeda, keduanya Direksi).
    $request = app(InvoiceService::class)->submitForApproval($invoice->id, $maker);
    $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice->fresh()->number);
    $this->assertSame('Submitted', $invoice->fresh()->status);

    app(ApprovalService::class)->approve($request->id, $checker->id);
    $this->assertSame('Approved', $invoice->fresh()->status);
    $this->assertSame($checker->id, (int) $invoice->fresh()->approved_by);
}

public function test_submit_rechecks_cumulative_guard_before_number_allocation(): void
{
    // Draft dibuat saat currentValue kontrak masih cukup; amendment negatif
    // Approved sesudahnya menurunkan currentValue di bawah gross tersimpan:
    // submit menolak INVOICE_EXCEEDS_CONTRACT_VALUE dan registry numbering
    // INVOICE tetap kosong (penolakan sebelum alokasi).
}
```

Tambahan wajib di file yang sama: `test_self_approval_is_rejected_by_approval_service` (approve oleh maker → `SELF_APPROVAL_FORBIDDEN`, invoice tetap `Submitted`), `test_final_approval_rechecks_period_and_closed_project` (`PeriodLockService::lock` periode `invoice_date` sesudah submit → approve final ditolak `PERIOD_CLOSED`, invoice + request tetap `Submitted`/`Pending`; skenario terpisah proyek menjadi `Closed` sesudah submit → `PROJECT_CLOSED`), `test_rejected_invoice_can_be_resubmitted_keeping_number` (reject dengan alasan → `Rejected` + `rejection_reason`; submit ulang oleh maker lain → `Submitted` dengan nomor yang sama persis), `test_submit_without_configured_chain_burns_no_number` (`APPROVAL_CHAIN_NOT_CONFIGURED` sebelum alokasi; nomor berikutnya tetap urut pertama), `test_transition_to_paid_requires_approved_status_and_complete_berkas_gate` (tanpa transaksi termin apa pun kumulatif 0 → `false`; sesudah berkas lengkap pun tetap `false` sampai ada penerimaan — gerbang penuh dibuktikan Task 4), dan assertion tepat satu audit manual `submitted`/`approved` pada `Invoice` (observer generik ditekan).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=InvoiceApprovalTest`
Expected: FAIL — submit/handler invoice belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah lima method pada `InvoiceService` dengan urutan P-12 dan kunci proyek→invoice yang dikunci Interfaces, buat handler + registrasi provider, tambah aksi submit pada resource. Tidak ada migrasi/permissions baru.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=InvoiceApprovalTest`
Run: `php artisan test --filter=InvoiceTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance app/Providers/PlatformServiceProvider.php \
  tests/Feature/Finance/InvoiceApprovalTest.php
git commit -m "feat: approval termin invoice dengan nomor P-12 dan gerbang paid"
```

### Task 4: Penerimaan termin — alokasi kas masuk ke invoice sampai Paid tergate berkas

**Files:**
- Modify: `app/Domains/Finance/Services/FinancialTransactionService.php` (tambah `receiveInvoicePayment`), `app/Domains/Finance/Services/InvoiceService.php` (`attachBerkas` memanggil `transitionToPaidIfSettled` sesudah attach), `app/Domains/Finance/Filament/Resources/InvoiceResource.php` (aksi terima pembayaran)
- Test: `tests/Feature/Finance/InvoicePaymentTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (`FinancialTransactionService` fondasi + helper snapshot/konversi target privat), Task 2 (`Invoice` snapshot + `receivedAmount`), Task 3 (`transitionToPaidIfSettled`, `assertPaidGateSatisfied`); `CurrencyService::snapshotRate` untuk konversi ke mata uang invoice bila mata uang penerimaan berbeda. Tidak ada permission baru — aksi digerbang `finance.invoices.update` (Task 2) + scope strict service.
- Produces (penambahan pada `FinancialTransactionService`):
  ```php
  public function receiveInvoicePayment(array $data, User $actor): FinancialTransaction; // $data: invoice_id, transaction_date, amount, currency_code?, reference?, notes?
  ```
  Semantik dikunci:
  - Invoice ditemukan tanpa trashed (else `ModelNotFoundException`); aktor strict terhadap proyek invoice; proyek tidak `Closed`; invoice wajib berstatus `Approved` else `DomainException('INVOICE_NOT_PAYABLE')` (`Draft`/`Submitted`/`Rejected`/`Paid`/`Cancelled` semuanya menolak — penerimaan sesudah `Paid` tidak pernah dicatat sebagai termin_receipt kedua).
  - Validasi bentuk sama pola Task 1: `transaction_date` ketat, `amount` regex uang `> 0` maksimal 2dp, `currency_code` kosong = mata uang invoice; field transfer (`category`/`direction`/`allocation_*`/`rab_item_id`/`payable_id`/`payroll_entry_id`/`contract_id`) dari `$data` diabaikan — service menurunkan `category='termin_receipt'`, `direction='in'`, `invoice_id`, dan `project_id` invoice. Kurs proyek (`exchange_rate_to_project`/`amount_project_currency`) dihitung seperti Task 1 (mata uang invoice selalu mata uang proyek, sehingga penerimaan lintas mata uang menghasilkan rate ≠ 1 untuk laporan kas proyek).
  - Konversi target: `allocation_currency_code = invoice.currency_code`; `allocation_amount` = amount bila mata uang sama, selain itu `bcmul(amount, snapshotRate(currency, invoice.currency, transaction_date, companyId), 2)`; rate null → `EXCHANGE_RATE_NOT_FOUND` sebelum tulis. Setelah transaksi terkunci (proyek → invoice), Σ `allocation_amount` lama + baru wajib ≤ `net_amount` dengan `bccomp(..., 2)` — lebih → `FINANCE_ALLOCATION_EXCEEDS_REMAINING` sebelum tulis apa pun (status `Paid` pada kumulatif pas dicapai lewat `>=` pada `transitionToPaidIfSettled`; di bawah plafon ini `>=` dan `==` ekuivalen).
  - Urutan tulis pola Task 1 persis (`ensureOpen(transaction_date)` fail-fast dan di dalam kunci). Satu transaksi: tulis `FinancialTransaction` (audit generik `created`), lalu di dalam transaksi yang sama panggil `InvoiceService::transitionToPaidIfSettled(invoiceId, actor)` — invoice menjadi `Paid` **hanya bila** kumulatif sesudah tulisan ini ≥ `net_amount` **dan** gerbang berkas lolos; bila berkas belum lengkap tulisan kas tetap ter-commit dan invoice tetap `Approved` (tanpa exception). Return transaksi yang tertulis.
  - `InvoiceService::attachBerkas` (Modify): sesudah lampiran baru berhasil `Submitted`, panggil `transitionToPaidIfSettled($invoiceId, $actor)` — melengkapi BA/berkas terakhir pada invoice yang kumulatifnya sudah lunas memicu transisi `Paid` yang tertunda. Pemanggilan ini tidak mengubah perilaku attach pada status bukan `Approved` (`false` tanpa efek).
  - Resource: aksi `receivePayment` pada `InvoiceResource` (visible bila status `Approved` + `can update`) dengan form `transaction_date`, `amount`, `currency_code` nullable, `reference`, `notes` yang memanggil service; error domain dipetakan ke field form pola resource existing.

- [ ] **Step 1: Tulis failing test**

```php
public function test_partial_receipt_keeps_approved_and_full_receipt_with_berkas_marks_paid(): void
{
    // Invoice Approved net_amount 7600000.00, BA signed_minutes + invoice_document terpasang Submitted.
    $first = app(FinancialTransactionService::class)->receiveInvoicePayment([
        'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '3000000.00',
    ], $actor);
    $this->assertSame('in', $first->direction);
    $this->assertSame('termin_receipt', $first->category);
    $this->assertSame('3000000.00', $first->allocation_amount);
    $this->assertSame('Approved', $invoice->fresh()->status);
    $this->assertSame('3000000.00', app(InvoiceService::class)->receivedAmount($invoice->id));
    $this->assertSame(['IDR' => '4600000.00'], app(InvoiceService::class)->outstandingByCurrency($project->id));

    app(FinancialTransactionService::class)->receiveInvoicePayment([
        'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20', 'amount' => '4600000.00',
    ], $actor);
    $this->assertSame('Paid', $invoice->fresh()->status);
}

public function test_full_receipt_without_signed_ba_stays_approved_until_berkas_complete(): void
{
    // Review Focus 2: terima penuh 7600000.00 tanpa BA -> tetap Approved (transaksi tercatat).
    // Attach invoice_document -> tetap Approved. Attach signed_minutes (terakhir) -> Paid.
}
```

Tambahan wajib di file yang sama: `test_receive_exceeding_net_is_rejected_without_writing_cash` (amount melebihi sisa sesudah parsial → `FINANCE_ALLOCATION_EXCEEDS_REMAINING`, hitungan transaksi termin_receipt tidak berubah), `test_receive_on_unapproved_or_paid_invoice_is_rejected` (`Draft` → `INVOICE_NOT_PAYABLE`; sesudah `Paid`, penerimaan berikutnya → kode yang sama), `test_receive_in_closed_period_or_closed_project_is_rejected` (periode tanggal transaksi `Closed` → `PERIOD_CLOSED` sebelum tulis; proyek `Closed` → `PROJECT_CLOSED`), `test_cross_currency_receipt_allocates_in_invoice_currency` (penerimaan USD dengan rate ter-seed: `allocation_amount` IDR terkonversi dan `amount_project_currency` mengikuti snapshot proyek), dan assertion tepat satu audit manual `paid` pada invoice saat transisi terjadi (tidak ada audit target saat hanya parsial).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=InvoicePaymentTest`
Expected: FAIL — `receiveInvoicePayment` belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah `receiveInvoicePayment` pada service kas dengan pola validasi/kunci Task 1 dan konversi target, panggil `transitionToPaidIfSettled` pada akhir transaksinya, tambahkan pemanggilan yang sama pada akhir `attachBerkas`, dan aksi terima pembayaran pada resource.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=InvoicePaymentTest`
Run: `php artisan test --filter=InvoiceApprovalTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance tests/Feature/Finance/InvoicePaymentTest.php
git commit -m "feat: penerimaan termin teralokasi ke invoice dengan transisi paid tergate berkas"
```

### Task 5: Pembayaran hutang — alokasi kas keluar ke `Payable` sampai Paid

**Files:**
- Modify: `app/Domains/Finance/Services/FinancialTransactionService.php` (tambah `payPayable`), `app/Domains/Procurement/Models/Payable.php` (konstanta `STATUS_PARTIALLY_PAID`/`STATUS_PAID`), `app/Domains/Procurement/Services/PayableService.php` (`outstandingByCurrency` menghitung sisa), `app/Domains/Procurement/Filament/Resources/PayableResource.php` (kolom status badge + aksi bayar)
- Test: `tests/Feature/Finance/PayablePaymentTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (pola kas + konversi target); `Payable::computedAmount(): string`, `Payable.currency_code`/`rab_item_id`/`purchase_order_id` snapshot Tahap 4; pola transisi status target Task 4. Tidak menyentuh jalur timbul hutang (`recordForGoodsReceiptLine`/`recordSubcontractorCertification` tidak diubah perilakunya).
- Produces:
  - `App\Domains\Procurement\Models\Payable`: tambah `public const STATUS_PARTIALLY_PAID = 'PartiallyPaid'` dan `public const STATUS_PAID = 'Paid'` di samping `STATUS_OPEN` existing (tanpa migrasi). Docblock model diperbarui: status tidak lagi “hanya lahir `Open` pada tahap ini” melainkan transisi lunas milik domain keuangan Tahap 7.
  - Penambahan pada `FinancialTransactionService`:
    ```php
    public function payPayable(array $data, User $actor): FinancialTransaction; // $data: payable_id, transaction_date, amount, currency_code?, reference?, notes?
    ```
    Semantik dikunci:
    - Payable ditemukan tanpa trashed; aktor strict terhadap proyek payable; proyek tidak `Closed`; payable wajib berstatus `Open|PartiallyPaid` else `DomainException('PAYABLE_ALREADY_PAID')` bila `Paid`.
    - Validasi bentuk pola Task 1 (`transaction_date` ketat, `amount` regex uang > 0 maks 2dp, `currency_code` kosong = `payable.currency_code`); service menurunkan `category='payable_payment'`, `direction='out'`, `payable_id`, `purchase_order_id = payable.purchase_order_id`, `rab_item_id = payable.rab_item_id` (jejak penelusuran — tidak menjadi komponen budget-actual, Global Constraints), `project_id` payable. `allocation_currency_code = payable.currency_code`; `allocation_amount` dikonversi dari mata uang transaksi ke mata uang payable pada `transaction_date` (sama = amount; rate null → `EXCHANGE_RATE_NOT_FOUND`).
    - Plafon di dalam transaksi terkunci (proyek → payable): Σ `allocation_amount` pembayaran payable lama + baru ≤ `Payable::computedAmount()`; lebih → `FINANCE_ALLOCATION_EXCEEDS_REMAINING` sebelum tulis. Urutan periode pola Task 1 (fail-fast + di dalam kunci).
    - Transisi status dalam transaksi yang sama sesudah tulisan kas: kumulatif == nominal → `Paid`; kumulatif > 0 dan < nominal → `PartiallyPaid`. Bila status berubah, tepat satu audit manual ber-event `paid`/`partially_paid` pada `Payable` (suppress observer); bila status tetap `PartiallyPaid` tidak ada audit target (audit generik `created` transaksi adalah satu-satunya baris perubahan itu). Return transaksi.
  - `PayableService::outstandingByCurrency(int, ?int, ?int): array` (Modify, signature tidak berubah): kini menjumlahkan **sisa** per mata uang payable untuk status `Open|PartiallyPaid`: sisa = `computedAmount()` − Σ `allocation_amount` transaksi `payable_payment` tertaut (bcsub 2dp, tidak pernah negatif karena plafon pembayaran); payable `Paid` menyumbang nol dan dikeluarkan. Baca murni: tanpa pemeriksaan Closed/scope aktor (pola existing — histori tetap terbaca); test lama Tahap 4 untuk payable `Open` tanpa pembayaran tetap hijau dengan nilai yang sama.
  - Resource `PayableResource` (Modify): badge status mengenal `PartiallyPaid` (warning) dan `Paid` (success); aksi tabel/view `pay` (visible bila status `Open|PartiallyPaid` + user `can('finance.financial-transactions.create')`) dengan form `transaction_date`, `amount`, `currency_code` nullable, `reference`, `notes` yang memanggil `payPayable`; halaman create/edit tetap tidak ada.

- [ ] **Step 1: Tulis failing test**

```php
public function test_payable_partial_then_full_payment_transitions_and_outstanding_shrinks(): void
{
    // Payable Open: quantity 40.0000 x unit_price 150000.00 IDR = 6000000.00 (computedAmount).
    app(FinancialTransactionService::class)->payPayable([
        'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '2500000.00',
    ], $actor);
    $this->assertSame('PartiallyPaid', $payable->fresh()->status);
    $this->assertSame(['IDR' => '3500000.00'], app(PayableService::class)->outstandingByCurrency($project->id));

    app(FinancialTransactionService::class)->payPayable([
        'payable_id' => $payable->id, 'transaction_date' => '2026-04-25', 'amount' => '3500000.00',
    ], $actor);
    $this->assertSame('Paid', $payable->fresh()->status);
    $this->assertSame([], app(PayableService::class)->outstandingByCurrency($project->id));
}

public function test_payable_allocation_exceeding_remaining_is_rejected_without_writing_cash(): void
{
    // Review Focus 3: bayar melebihi computedAmount sesudah parsial ->
    // FINANCE_ALLOCATION_EXCEEDS_REMAINING; tidak ada FinancialTransaction baru,
    // status dan outstanding tidak berubah.
}
```

Tambahan wajib di file yang sama: `test_paying_paid_payable_is_rejected` (pembayaran kedua atas payable `Paid` → `PAYABLE_ALREADY_PAID`), `test_payable_payment_snapshots_links_and_project_currency` (transaksi hasil: `category='payable_payment'`, `purchase_order_id`/`rab_item_id` dari snapshot payable, `allocation_currency_code` = mata uang payable), `test_payable_payment_in_closed_period_is_rechecked_inside_lock` (periode ditutup oleh transaksi lain di antara fail-fast dan kunci tidak dapat disimulasikan sekuensial — pin setara: tanggal pada periode `Closed` → `PERIOD_CLOSED`, nol tulisan, status utuh), `test_out_of_scope_actor_cannot_pay_payable`, dan test Livewire aksi bayar dari `ListPayables` (status menjadi `PartiallyPaid`).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PayablePaymentTest`
Expected: FAIL — `payPayable` dan status lunas belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah dua konstanta status pada model `Payable` + perbarui docblock-nya, tambah `payPayable` pada service kas dengan pola Task 1/4, ubah `outstandingByCurrency` menghitung sisa, dan aksi bayar + badge pada resource.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PayablePaymentTest`
Run: `php artisan test --filter=PayableTest`
Expected: PASS (test Tahap 4 lama tetap hijau).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance/Services/FinancialTransactionService.php app/Domains/Procurement \
  tests/Feature/Finance/PayablePaymentTest.php
git commit -m "feat: pembayaran hutang teralokasi ke payable sampai paid"
```

### Task 6: Pembayaran upah — status `PayrollEntry` dan alokasi kas keluar

**Files:**
- Create: migrasi alter `payroll_entries` tambah kolom `status`
- Modify: `app/Domains/FieldHR/Models/PayrollEntry.php` (konstanta status + default + fillable), `app/Domains/Finance/Services/FinancialTransactionService.php` (tambah `payPayroll`), `app/Domains/FieldHR/Filament/Resources/PayrollEntryResource.php` (kolom status + aksi bayar)
- Test: `tests/Feature/Finance/PayrollPaymentTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (pola kas + konversi target); `PayrollEntry.amount` decimal:2 manual + `currency_code` snapshot proyek + `rab_item_id` nullable Tahap 6 (tanpa status — task ini yang menambahkannya). `PayrollEntryService::create` existing **tidak diubah**: baris baru mendapat status dari default model/DB.
- Produces:
  - `App\Domains\FieldHR\Models\PayrollEntry`: tambah konstanta `STATUS_OPEN='Open'`, `STATUS_PARTIALLY_PAID='PartiallyPaid'`, `STATUS_PAID='Paid'`; tambah `'status'` pada fillable dan `'status' => self::STATUS_OPEN` pada `$attributes` default model; docblock diperbarui (kolom status adalah status pelunasan Tahap 7 yang ditulis domain keuangan — pola antisipasi `Payable`). Migrasi alter: kolom `status` string NOT NULL default `'Open'` pada `payroll_entries` (baris existing terisi `Open`).
  - Penambahan pada `FinancialTransactionService`:
    ```php
    public function payPayroll(array $data, User $actor): FinancialTransaction; // $data: payroll_entry_id, transaction_date, amount, currency_code?, reference?, notes?
    ```
    Semantik dikunci (simetris penuh dengan `payPayable` Task 5):
    - Payroll ditemukan tanpa trashed; aktor strict terhadap proyek payroll; proyek tidak `Closed`; status wajib `Open|PartiallyPaid` else `DomainException('PAYROLL_ALREADY_PAID')` bila `Paid`.
    - Service menurunkan `category='payroll_payment'`, `direction='out'`, `payroll_entry_id`, `rab_item_id = payroll.rab_item_id` (jejak), `project_id` payroll; `allocation_currency_code = payroll.currency_code`, `allocation_amount` terkonversi pada `transaction_date`. Plafon di dalam kunci (proyek → payroll): Σ alokasi lama + baru ≤ `amount` payroll; lebih → `FINANCE_ALLOCATION_EXCEEDS_REMAINING`.
    - Transisi status dalam transaksi yang sama: kumulatif == amount → `Paid`, parsial → `PartiallyPaid`; audit manual `paid`/`partially_paid` tepat satu hanya bila status berubah (suppress observer pada `PayrollEntry`). Urutan periode pola Task 1.
  - Resource `PayrollEntryResource` (Modify): kolom `status` pada tabel/infolist; aksi `pay` (visible bila status `Open|PartiallyPaid` + user `can('finance.financial-transactions.create')`) dengan form yang sama pola Task 5 memanggil `payPayroll`. Halaman create/edit tidak berubah (status tidak dapat diisi form — default model).

- [ ] **Step 1: Tulis failing test**

```php
public function test_payroll_partial_then_full_payment_transitions_status(): void
{
    // PayrollEntry worker amount 1500000.00 IDR (Tahap 6, terbit via PayrollEntryService::create).
    $this->assertSame('Open', $payroll->fresh()->status);

    app(FinancialTransactionService::class)->payPayroll([
        'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
    ], $actor);
    $this->assertSame('PartiallyPaid', $payroll->fresh()->status);

    app(FinancialTransactionService::class)->payPayroll([
        'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-20', 'amount' => '1000000.00',
    ], $actor);
    $this->assertSame('Paid', $payroll->fresh()->status);
}

public function test_payroll_allocation_exceeding_amount_is_rejected_without_writing_cash(): void
{
    // Sekali bayar 1500000.01 atas amount 1500000.00 -> FINANCE_ALLOCATION_EXCEEDS_REMAINING;
    // nol transaksi payroll_payment; status tetap Open.
}
```

Tambahan wajib di file yang sama: `test_paying_paid_payroll_is_rejected` (`PAYROLL_ALREADY_PAID`), `test_new_payroll_entry_defaults_to_open_status` (baris dari `PayrollEntryService::create` sesudah migrasi berstatus `Open` tanpa diisi service), `test_payroll_payment_links_rab_item_snapshot` (transaksi hasil memuat `rab_item_id` payroll dan `allocation_amount` dalam mata uang payroll), `test_payroll_payment_in_closed_period_and_closed_project_is_rejected`, dan test Livewire aksi bayar dari `ListPayrollEntries` (status menjadi `PartiallyPaid`; kolom status tampil pada view record lama).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=PayrollPaymentTest`
Expected: FAIL — kolom status dan `payPayroll` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat migrasi alter + perubahan model `PayrollEntry`, tambah `payPayroll` pada service kas dengan pola Task 5, dan kolom status + aksi bayar pada resource. Tidak mengubah `PayrollEntryService`.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=PayrollPaymentTest`
Run: `php artisan test --filter=PayrollEntryTest`
Expected: PASS (test Tahap 6 lama tetap hijau).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance/Services/FinancialTransactionService.php app/Domains/FieldHR \
  database/migrations tests/Feature/Finance/PayrollPaymentTest.php
git commit -m "feat: pembayaran upah teralokasi ke payroll entry sampai paid"
```

### Task 7: Pelepasan retensi — kas keluar terjaga plafon tertahan dan tahap kontrak

**Files:**
- Modify: `app/Domains/Finance/Services/FinancialTransactionService.php` (tambah `releaseRetention`), `app/Domains/Contract/Filament/Resources/ContractResource.php` (aksi lepas retensi)
- Test: `tests/Feature/Finance/RetentionReleaseTest.php` (baru)

**Interfaces:**
- Consumes: Task 1 (pola kas + snapshot proyek); `Invoice.retention_amount` + status mengikat `Approved|Paid` (Task 2–3); `Contract.retention_release_schedule` bentuk list `{stage, percent, conditions}` Tahap 2; keputusan cakupan Global Constraints (**bukan** workflow PHO/FHO — tidak ada transisi proyek, tidak ada checklist syarat pelepasan selain stage dan plafon).
- Produces (penambahan pada `FinancialTransactionService`):
  ```php
  public function releaseRetention(array $data, User $actor): FinancialTransaction; // $data: project_id, contract_id, transaction_date, amount, currency_code?, retention_stage?, reference?, notes?
  ```
  Semantik dikunci:
  - Proyek + kontrak ditemukan tanpa trashed; aktor strict terhadap proyek; proyek tidak `Closed`; `contract.project_id` wajib sama dengan proyek else `DomainException('RETENTION_CONTRACT_MISMATCH')`.
  - Validasi bentuk pola Task 1 (`transaction_date` ketat, `amount` regex uang > 0 maks 2dp, `currency_code` kosong = mata uang proyek, kurs proyek dihitung dan disimpan seperti Task 1). Service menurunkan `category='retention_release'`, `direction='out'`, `contract_id`, dan **memaksa null** pada `rab_item_id`/`purchase_order_id`/`payable_id`/`invoice_id`/`payroll_entry_id` (pelepasan adalah kas level kontrak/proyek, bukan alokasi item — nilai yang hadir untuk field itu pada `$data` diabaikan).
  - `retention_stage` bila terisi (trim): bila `contract.retention_release_schedule` tidak null dan tidak kosong, stage wajib sama persis dengan salah satu `stage` jadwal kontrak itu else `DomainException('RETENTION_RELEASE_STAGE_UNKNOWN')`; bila jadwal kosong/null stage bebas disimpan sebagai data.
  - Plafon di dalam transaksi terkunci (proyek): `held = Σ Invoice.retention_amount invoice proyek berstatus Approved|Paid` (bcadd 2dp; invoice `Draft`/`Submitted`/`Rejected`/`Cancelled` tidak menahan apa pun karena belum terbit/ditolak); `released_before = Σ amount_project_currency transaksi retention_release proyek itu`; `amount_project_currency` baru wajib ≤ `bcsub(held, released_before, 2)` — lebih → `DomainException('RETENTION_RELEASE_EXCEEDS_HELD')` sebelum tulis. Urutan periode pola Task 1 (`ensureOpen(transaction_date)` fail-fast + di dalam kunci). Tidak ada transisi status invoice/kontrak/proyek oleh pelepasan (audit generik `created` pada transaksi adalah satu-satunya baris).
  - Resource `ContractResource` (Modify): aksi tabel/view `releaseRetention` (visible bila user `can('finance.financial-transactions.create')`) dengan form `transaction_date`, `amount`, `currency_code` nullable, `retention_stage` (select dari `retention_release_schedule` kontrak bila ada, selain itu teks bebas opsional), `reference`, `notes`, yang memanggil `releaseRetention` dengan `project_id`/`contract_id` diturunkan dari record kontrak.

- [ ] **Step 1: Tulis failing test**

```php
public function test_release_retention_records_cash_out_against_held_total(): void
{
    // Dua invoice Approved|Paid: retention_amount 400000.00 + 100000.00 = tertahan 500000.00.
    // Kontrak dengan jadwal [{stage: 'PHO', percent: '2.00'}, {stage: 'FHO', percent: '3.00'}].
    $txn = app(FinancialTransactionService::class)->releaseRetention([
        'project_id' => $project->id,
        'contract_id' => $contract->id,
        'transaction_date' => '2026-05-10',
        'amount' => '200000.00',
        'retention_stage' => 'PHO',
    ], $actor);

    $this->assertSame('out', $txn->direction);
    $this->assertSame('retention_release', $txn->category);
    $this->assertSame('PHO', $txn->retention_stage);
    $this->assertSame('200000.00', $txn->amount_project_currency);
    $this->assertNull($txn->invoice_id);
    $this->assertNull($txn->rab_item_id);
}

public function test_release_exceeding_held_retention_is_rejected(): void
{
    // Sesudah lepas 200000.00 di atas, lepas 300000.01 -> RETENTION_RELEASE_EXCEEDS_HELD
    // (sisa tertahan tepat 300000.00); lepas tepat 300000.00 berhasil; lepas 0.01 berikutnya ditolak.
}
```

Tambahan wajib di file yang sama: `test_release_stage_must_exist_in_contract_schedule_when_schedule_present` (stage `'Bebas'` pada kontrak berjadwal → `RETENTION_RELEASE_STAGE_UNKNOWN`; kontrak tanpa jadwal menerima stage bebas), `test_release_with_wrong_contract_is_rejected` (kontrak proyek lain → `RETENTION_CONTRACT_MISMATCH`), `test_release_ignores_draft_and_rejected_invoice_retention` (invoice `Draft` ber-retensi tidak menambah plafon — pelepasan sebesar retensinya ditolak `RETENTION_RELEASE_EXCEEDS_HELD`), `test_release_in_closed_period_and_closed_project_is_rejected` (nol tulisan), `test_cross_currency_release_caps_on_project_amount` (pelepasan USD: plafon dibandingkan pada `amount_project_currency` terkonversi, bukan amount nominal), dan test Livewire aksi lepas retensi dari `ContractResource` (transaksi `retention_release` terpersist).

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=RetentionReleaseTest`
Expected: FAIL — `releaseRetention` belum ada.

- [ ] **Step 3: Implementasi minimal**

Tambah `releaseRetention` pada service kas dengan pola Task 1 + plafon tertahan terhitung di dalam kunci proyek, dan aksi lepas retensi pada `ContractResource`. Tidak ada migrasi/model baru.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=RetentionReleaseTest`
Run: `php artisan test --filter=InvoicePaymentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance/Services/FinancialTransactionService.php \
  app/Domains/Contract/Filament/Resources/ContractResource.php \
  tests/Feature/Finance/RetentionReleaseTest.php
git commit -m "feat: pelepasan retensi tercatat sebagai kas keluar terjaga plafon tertahan"
```

### Task 8: Budget vs actual per RabItem dan overhead proyek — service baca dan halaman

**Files:**
- Create: `app/Domains/Finance/Services/BudgetActualService.php`, `app/Domains/Finance/Filament/Pages/BudgetActualPage.php`, `resources/views/filament/finance/budget-actual.blade.php`
- Modify: `app/Domains/Master/Support/PermissionCatalog.php` (tambah `finance.budget-actual.view`), `app/Providers/Filament/AdminPanelProvider.php` (registrasi page)
- Test: `tests/Feature/Finance/BudgetActualTest.php` (baru)

**Interfaces:**
- Consumes: komposisi yang dikunci Global Constraints dari pemiliknya read-only — `RabItem::computedAmount()` + revisi `Approved` berjalan (`RabRevision::STATUS_APPROVED`, `approved_at`), `StockMovement::computedTotal()` type `out` ber-`rab_item_id`, payable subkon Tahap 4 (`computedAmount`, `payable_date`, `currency_code`), `PayrollEntry.amount` ber-`rab_item_id` (`period_end`), transaksi manual `direct_cost`/`overhead` Task 1 (`amount_project_currency` tersimpan); `CurrencyService::snapshotRate` untuk konversi komponen ke mata uang proyek (tanggal komponen; null → `EXCHANGE_RATE_NOT_FOUND` fail-closed).
- Produces:
  - `App\Domains\Finance\Services\BudgetActualService` (**read-only murni** — tidak pernah menulis model apa pun):
    ```php
    public function forProject(int $projectId, User $actor): array;
    public function forRabItem(RabItem $item, User $actor): array;
    public function overheadForProject(int $projectId, User $actor): string;
    ```
    Bentuk hasil dikunci:
    - `forRabItem` mengembalikan satu baris item: `['rab_item_id' => int, 'rab_code' => string, 'rab_name' => string, 'budget_amount' => string(2dp), 'material_actual_amount' => string, 'subcontractor_actual_amount' => string, 'payroll_actual_amount' => string, 'direct_cash_amount' => string, 'actual_amount' => string, 'variance_amount' => string]` — semua dalam mata uang proyek. `actual_amount` = bcadd empat komponen (skala 2); `variance_amount = bcsub(budget_amount, actual_amount, 2)`.
    - `forProject` mengembalikan `['project_id' => int, 'currency_code' => string, 'rab_revision_id' => ?int, 'items' => list<baris forRabItem>, 'totals' => ['budget_amount','material_actual_amount','subcontractor_actual_amount','payroll_actual_amount','direct_cash_amount','actual_amount','variance_amount'], 'overhead_amount' => string]`. `rab_revision_id` adalah revisi `Approved` berjalan proyek (null bila belum ada — `items` kosong dan seluruh total `'0.00'`); `items` hanya item revisi itu terurut `RabItem.id` naik. `totals` adalah bcadd per kolom seluruh item. Proyek tidak ditemukan/terarsip → `ModelNotFoundException`; aktor di luar `withinReadScope` proyek → `AuthorizationException`. **Tidak ada** pemeriksaan `Closed`/periode (pembacaan histori proyek tertutup tetap sah).
    - Komponen per item persis Global Constraints: material hanya `StockMovement.type = 'out'` (movement `in`/`adjustment` tidak dihitung); subkon hanya payable `subcontractor_id` terisi (supplier tidak dihitung); payroll hanya `rab_item_id` terisi sama dengan item; kas langsung hanya transaksi `direction='out'` berkategori `direct_cost` ber-`rab_item_id` sama (kategori penyelesaian `payable_payment`/`payroll_payment`/`termin_receipt`/`retention_release` tidak pernah masuk komponen mana pun, termasuk yang `rab_item_id`-nya terisi sebagai jejak alokasi). Konversi per baris sumber: `bcmul(nominal sumber, snapshotRate(sumber.currency_code, project.currency_code, tanggal sumber, companyId), 2)` dijumlahkan bcadd 2dp — tanggal sumber: `movement_date` material, `payable_date` subkon, `period_end` payroll; budget item memakai tanggal `rabRevision.approved_at`; kas langsung memakai `amount_project_currency` tersimpan tanpa konversi ulang.
    - `overheadForProject` = Σ `amount_project_currency` transaksi proyek berkategori `overhead` (arah keluar oleh konstruksi kategori), bcadd 2dp; scope baca sama dengan `forProject`.
  - Halaman `App\Domains\Finance\Filament\Pages\BudgetActualPage` (`extends Page`, view di atas, `protected static string $slug = 'budget-actual'`): `canAccess()` mensyaratkan permission `finance.budget-actual.view`; form/aksi pilih proyek (opsi = proyek dalam `withinReadScope` aktor, termasuk yang `Closed`) memanggil `forProject` dan menampilkan tabel item (budget, komponen actual, actual, variance), total, dan overhead proyek; tanpa proyek terpilih menampilkan petunjuk pemilihan. Didaftarkan pada `AdminPanelProvider` sebagai page (bukan resource). Tidak ada tulis dari halaman mana pun.

- [ ] **Step 1: Tulis failing test**

```php
public function test_budget_actual_per_item_sums_material_subcon_payroll_and_direct_cash(): void
{
    // Revisi Approved berjalan: RabItem A volume 100.0000 x unit_price 200000.00 -> budget 20000000.00 IDR.
    // Komponen item A (semua IDR):
    // - StockMovement out qty 10.0000 unit_cost 150000.0000 rab A -> material 1500000.00
    // - Payable subkon rab A qty 5.0000 x 300000.00 -> subcontractor 1500000.00
    // - PayrollEntry rab A amount 800000.00 -> payroll 800000.00
    // - FinancialTransaction manual direct_cost rab A (via createManual) 200000.00 -> direct 200000.00
    $row = app(BudgetActualService::class)->forRabItem($itemA, $actor);

    $this->assertSame('20000000.00', $row['budget_amount']);
    $this->assertSame('1500000.00', $row['material_actual_amount']);
    $this->assertSame('1500000.00', $row['subcontractor_actual_amount']);
    $this->assertSame('800000.00', $row['payroll_actual_amount']);
    $this->assertSame('200000.00', $row['direct_cash_amount']);
    $this->assertSame('4000000.00', $row['actual_amount']);
    $this->assertSame('16000000.00', $row['variance_amount']);
}

public function test_budget_actual_excludes_settlement_cash_and_supplier_payable(): void
{
    // Review Focus 5: bayar penuh payable subkon di atas lewat payPayable (cash keluar nyata
    // tercatat) -> baris actual TIDAK berubah (tetap 4000000.00 pada fixture yang sama).
    // Payable supplier rab A computedAmount 2000000.00 (factory/roll receipt) -> tidak menambah actual.
}
```

Tambahan wajib di file yang sama: `test_for_project_lists_only_current_approved_revision_items_and_overhead` (item revisi lama `Superseded` beserta komponennya tidak muncul; `overheadForProject` = Σ overhead proyek dan overhead tidak mengubah baris item mana pun), `test_cross_currency_component_converts_at_component_date` (satu `StockMovement` out USD pada item dengan rate USD→IDR ter-seed pada `movement_date`-nya: komponen material = hasil konversi per baris), `test_budget_actual_readable_on_closed_project_and_rejects_out_of_scope_actor` (proyek `Closed` tetap terbaca; aktor company lain → `AuthorizationException`), `test_for_project_without_approved_revision_returns_empty_items` (`rab_revision_id` null, totals `'0.00'`), dan test halaman: aktor berpermission `finance.budget-actual.view` dapat membuka halaman (HTTP 200 pada route halaman) dan aktor tanpa permission ditolak akses halaman.

- [ ] **Step 2: Jalankan test dan pastikan gagal**

Run: `php artisan test --filter=BudgetActualTest`
Expected: FAIL — `BudgetActualService` belum ada.

- [ ] **Step 3: Implementasi minimal**

Buat service baca dengan empat komponen + konversi per baris persis Interfaces (filter kategori eksplisit pada komponen kas), halaman Filament baca + Blade-nya, permission katalog, dan registrasi page di panel provider. Tidak ada migrasi/model baru dan tidak ada tulisan domain lain.

- [ ] **Step 4: Jalankan test dan pastikan lulus**

Run: `php artisan test --filter=BudgetActualTest`
Run: `php artisan test --filter=FinancialTransactionTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Finance app/Domains/Master/Support/PermissionCatalog.php \
  app/Providers/Filament/AdminPanelProvider.php \
  resources/views/filament/finance/budget-actual.blade.php \
  tests/Feature/Finance/BudgetActualTest.php
git commit -m "feat: budget vs actual per rab item dengan overhead level proyek"
```

### Task 9: Bukti kriteria Tahap 7 — termin approved sampai paid, kas teralokasi, dan budget-actual cocok end-to-end

**Files:**
- Test: `tests/Feature/Finance/TahapTujuhEndToEndTest.php` (baru)
- Modify: hanya file pemilik gap wiring bila E2E menemukannya (policy/registrasi resource kurang, aksi resource belum memanggil service, relasi model kurang) — tanpa fitur domain baru

**Interfaces:**
- Consumes: seluruh Task 1–8 (kas manual Task 1, invoice draft Task 2, approval Task 3, penerimaan Task 4, bayar hutang Task 5, bayar upah Task 6, lepas retensi Task 7, budget-actual Task 8) dan rantai existing Tahap 4–6 sebagai sumber kewajiban/biaya (`Payable` supplier/subkon, `StockMovement` keluar, `PayrollEntry`). Tidak ada kode aplikasi baru pada task ini selain perbaikan wiring pemilik gap.
- Produces: bukti kriteria selesai Tahap 7 (spec §12): “termin yang terbayar selalu tertelusur ke opname approved, dan total budget–actual per `RabItem` cocok dengan kas yang tercatat padanya”.

- [ ] **Step 1: Tulis failing test**

```php
public function test_tahap7_criteria_termin_paid_traces_to_approved_opname_and_allocations_reconcile(): void
{
    // Proyek contoh IDR, kontrak value 100000000.00 retensi 5.00 jadwal FHO 5.00,
    // item A volume 100.0000 x 200000.00 pada revisi Approved; periode Open disiapkan.
    // Opname Approved disusun via factory Field (Approved + cumulative terisi; rantai gate-nya
    // sudah dibuktikan Tahap 5/6 E2E) — domain Finance tidak mengulanginya.
    //
    // 1) Termin atas opname Submitted -> INVOICE_OPNAME_NOT_APPROVED.
    // 2) Opname1 Approved (period 40.0000): invoice gross 8000000.00 retensi 400000.00
    //    net 7600000.00; info faktur pajak terisi sebagai data; BA signed_minutes +
    //    invoice_document terpasang; approval: self-approve ditolak, checker approve -> Approved
    //    dengan nomor ...-INVOICE-...-000001.
    // 3) Terima parsial 3000000.00 -> tetap Approved; terima 4600000.00 -> Paid;
    //    outstandingByCurrency proyek kembali kosong untuk invoice ini.
    // 4) Opname2 Approved (period 10, kumulatif 50): invoice kedua gross 2000000.00
    //    (delta kumulatif), retensi 100000.00, net 1900000.00 -> approve -> terima penuh -> Paid.
    //    Invoice ketiga atas opname2 -> INVOICE_GROSS_EXCEEDS_ELIGIBLE (tidak dobel).
    // 5) Assert telusur: invoice.opnamePeriod berstatus Approved; setiap baris termin
    //    terhubung invoice_id + allocation_amount dan jumlahnya == net_amount invoice-nya.
}

public function test_tahap7_payables_payroll_retention_and_budget_actual_reconcile(): void
{
    // 1) Payable subkon Open 1500000.00 (item A) dibayar penuh -> Paid;
    //    PayrollEntry item A 800000.00 dibayar penuh -> Paid;
    //    dok assertion outstandingByCurrency payable kosong sesudahnya.
    // 2) Retensi tertahan dari dua invoice Paid pada test saudara (400000.00 + 100000.00):
    //    lepas 500000.00 tahap FHO berhasil; lepas 0.01 berikutnya RETENTION_RELEASE_EXCEEDS_HELD.
    // 3) Overhead manual 500000.00 tercatat di level proyek.
    // 4) Komponen item A: material out 1500000.00 + subkon tersertifikasi 1500000.00 +
    //    payroll 800000.00 + kas langsung 200000.00 = actual 4000000.00;
    //    forProject: budget item A 20000000.00, variance 16000000.00 (sesudah diterapkan
    //    pembayaran-pembayaran butir 1 — kas penyelesaian tidak menggandakan actual),
    //    overhead_amount 500000.00 terpisah dari baris item.
}
```

Tambahan wajib di file yang sama: `test_tahap7_closed_period_and_closed_project_block_new_money_but_history_reads` (sampel lintas task: submit invoice pada `invoice_date` periode `Closed` → `PERIOD_CLOSED` tanpa nomor terbakar; kas manual pada proyek `Closed` → `PROJECT_CLOSED`; `BudgetActualService::forProject` dan `InvoiceService::outstandingByCurrency` atas data lama tetap terbaca), `test_tahap7_audit_trail_has_one_row_per_posting_transition` (invoice `submitted`/`approved`/`paid` masing-masing tepat satu baris audit manual pada `Invoice`; `Payable`/`PayrollEntry` tepat satu `paid`; tidak ada baris generik dobel dari observer pada transisi-transisi itu), dan assertion nomor: dua invoice proyek contoh bernomor urut `...-INVOICE-...-000001` / `...-000002` (bucket yang sama, tanpa pakai ulang sesudah penolakan di tengah jalan).

- [ ] **Step 2: Jalankan test dan pastikan gagal/lulus sesuai wiring**

Run: `php artisan test --filter=TahapTujuhEndToEndTest`
Expected: PASS bila seluruh wiring Task 1–8 benar; FAIL selektif menunjuk gap pemiliknya (perbaiki file pemilik gap di task ini dengan assertion yang sama — jangan menambah fitur).

- [ ] **Step 3: Implementasi minimal**

Tidak ada kode aplikasi baru. Bila E2E menemukan gap wiring (policy belum terdaftar, resource/action belum memanggil service, registrasi resource/policy/handler kurang, relasi model kurang), perbaiki file pemilik gap di task ini dengan assertion yang sama dan catat gap itu di laporan task.

- [ ] **Step 4: Jalankan test dan pastikan lulus, lalu seluruh suite**

Run: `php artisan test --filter=TahapTujuhEndToEndTest`
Run: `php artisan test`
Expected: PASS semuanya — seluruh suite Tahap 1–6 (592 test pada baseline 5de31fe) + Tahap 7 hijau. Ini adalah bukti kriteria selesai Tahap 7: termin hanya lahir dari opname `Approved` dengan hitungan gross−retensi−net yang cocok fixture, approval maker≠checker mendahului `Paid`, penerimaan parsial sampai lunas tercatat sebagai kas teralokasi, hutang dan upah terlunasi lewat kas yang sama, pelepasan retensi tidak melampaui yang tertahan, dan budget–actual per item cocok dengan komponen kas/biaya tercatatnya dengan overhead di level proyek.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Finance/TahapTujuhEndToEndTest.php # + file pemilik gap wiring bila Step 3 menemukannya
git commit -m "test: bukti kriteria tahap 7 keuangan proyek"
```

---

## Penutup plan

- Plan ini selesai bila Task 9 Step 4 hijau untuk `php artisan test` penuh. Tidak ada rilis ke pengguna pada titik ini — ini penyelesaian tahap internal ketujuh dari satu aplikasi penuh (spec §4.1).
- Eksekutor membaca plan ini bersama spec; bila menemukan kontradiksi internal pada spec, berhenti dan laporkan — jangan memutuskan blueprint sendiri (spec §16).
- Perubahan terhadap fondasi yang dikunci di sini dan tahap sebelumnya (rumus gross kumulatif dan status mengikat, daftar status invoice/payable/payroll, gerbang berkas `Paid`, kategori kas dan komposisi actual, titik `ensureOpen`/alokasi nomor, pola permission, semantik scope) adalah perubahan plan/spec tertulis, bukan improvisasi implementasi.
