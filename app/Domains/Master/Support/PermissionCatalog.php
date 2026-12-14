<?php

namespace App\Domains\Master\Support;

class PermissionCatalog
{
    /**
     * Daftar string permission kanonis tahap ini.
     *
     * Task berikutnya menambah permission domainnya sendiri dengan pola
     * `<domain>.<resource>.<action>`.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            'platform.companies.manage',
            'platform.branches.manage',
            'platform.users.manage',
            'platform.roles.manage',
            'platform.audit.view',
            'platform.periods.manage',
            'platform.periods.lock',
            'platform.numbering.manage',
            'approvals.requests.submit',
            'approvals.requests.approve',
            'approvals.config.manage',
            'documents.attachments.manage',
            'documents.attachments.approve',
            'documents.transmittals.view',
            'documents.transmittals.create',
            'documents.transmittals.update',
            'documents.transmittals.delete',
            'documents.correspondences.view',
            'documents.correspondences.create',
            'documents.correspondences.update',
            'documents.correspondences.delete',
            'master.clients.view',
            'master.clients.create',
            'master.clients.update',
            'master.clients.delete',
            'master.suppliers.view',
            'master.suppliers.create',
            'master.suppliers.update',
            'master.suppliers.delete',
            'master.subcontractors.view',
            'master.subcontractors.create',
            'master.subcontractors.update',
            'master.subcontractors.delete',
            'master.workers.view',
            'master.workers.create',
            'master.workers.update',
            'master.workers.delete',
            'master.equipment.view',
            'master.equipment.create',
            'master.equipment.update',
            'master.equipment.delete',
            'master.units.view',
            'master.units.create',
            'master.units.update',
            'master.units.delete',
            'master.categories.view',
            'master.categories.create',
            'master.categories.update',
            'master.categories.delete',
            'master.materials.view',
            'master.materials.create',
            'master.materials.update',
            'master.materials.delete',
            'master.materials.set_criticality',
            'master.work-item-categories.view',
            'master.work-item-categories.create',
            'master.work-item-categories.update',
            'master.work-item-categories.delete',
            'master.work-items.view',
            'master.work-items.create',
            'master.work-items.update',
            'master.work-items.delete',
            'contract.projects.view',
            'contract.projects.create',
            'contract.projects.update',
            'contract.projects.delete',
            'contract.projects.close',
            'contract.contracts.view',
            'contract.contracts.create',
            'contract.contracts.update',
            'contract.contracts.delete',
            // Amendment (Task 12): hanya permission yang permukaannya
            // ada di resource — view (list), create (halaman create
            // lewat service). `update` sengaja TIDAK di-seed: tidak
            // ada form edit amendment pada Task 12 (preflight C-12).
            // `delete` juga TIDAK di-seed (fix wave final): menghapus
            // amendment Draft/Rejected akan meninggalkan revisi
            // salinannya yatim, jadi amendment tidak punya permukaan
            // hapus sama sekali.
            'contract.amendments.view',
            'contract.amendments.create',
            'contract.tenders.view',
            'contract.tenders.create',
            'contract.tenders.update',
            'contract.tenders.delete',
            'engineering.rab-revisions.view',
            'engineering.rab-revisions.create',
            'engineering.rab-revisions.update',
            'engineering.rab-revisions.delete',
            'engineering.rab-items.view',
            'engineering.rab-items.create',
            'engineering.rab-items.update',
            'engineering.rab-items.delete',
            'engineering.schedule-tasks.view',
            'engineering.schedule-tasks.create',
            'engineering.schedule-tasks.update',
            'engineering.schedule-tasks.delete',
            'engineering.schedule-milestones.view',
            'engineering.schedule-milestones.create',
            'engineering.schedule-milestones.update',
            'engineering.schedule-milestones.delete',
            'engineering.schedule-dependencies.view',
            'engineering.schedule-dependencies.create',
            'engineering.schedule-dependencies.update',
            'engineering.schedule-dependencies.delete',
            'engineering.schedule-allocations.view',
            'engineering.schedule-allocations.create',
            'engineering.schedule-allocations.update',
            'engineering.schedule-allocations.delete',
            'engineering.schedule-curves.view',
            'engineering.schedule-curves.generate',
            // Procurement (Task 1): hanya permission yang permukaannya
            // ada di resource MRQ — view (list), create (halaman create
            // lewat service), update (edit Draft + aksi submit/cancel).
            // `delete` sengaja TIDAK di-seed: tidak ada permukaan hapus
            // MRQ (arsip dokumen memakai cancel, pola amendment).
            'procurement.purchase-requests.view',
            'procurement.purchase-requests.create',
            'procurement.purchase-requests.update',
            // Procurement (Task 2): hanya permission yang permukaannya
            // ada di resource submittal material — view (list/view),
            // create (halaman create lewat service), update (aksi
            // attach sertifikat). `delete` sengaja TIDAK di-seed:
            // tidak ada permukaan hapus submittal. Aksi submit
            // approval digerbang approvals.requests.submit existing
            // (policy submit resource), bukan permission baru.
            'procurement.material-approvals.view',
            'procurement.material-approvals.create',
            'procurement.material-approvals.update',
            // Procurement (Task 3): hanya permission yang permukaannya
            // ada di resource PO — view (list/edit Draft), create
            // (halaman create lewat service), update (edit Draft;
            // mulai Task 4 juga gerbang aksi issue/cancel).
            // `delete` sengaja TIDAK di-seed: tidak ada permukaan
            // hapus PO (arsip dokumen memakai cancel).
            'procurement.purchase-orders.view',
            'procurement.purchase-orders.create',
            'procurement.purchase-orders.update',
            // Procurement (Task 6): hanya permission yang permukaannya
            // ada di resource ledger stok — view (list/view),
            // create (halaman create keluar manual lewat service).
            // `update`/`delete` sengaja TIDAK di-seed: ledger
            // append-only tidak punya jalur ubah/hapus.
            'procurement.stock-movements.view',
            'procurement.stock-movements.create',
            // Procurement (Task 7): hanya permission yang permukaannya
            // ada di resource penerimaan — view (list/view), create
            // (halaman create lewat service), update (edit baris Draft
            // + aksi attach surat jalan/confirm). `delete` sengaja
            // TIDAK di-seed: tidak ada permukaan hapus penerimaan.
            // Aksi lifecycle digerbang permission update + scope strict
            // service/policy (pola transmittal), bukan permission baru.
            'procurement.goods-receipts.view',
            'procurement.goods-receipts.create',
            'procurement.goods-receipts.update',
            // Procurement (Task 8): hanya permission yang permukaannya
            // ada di resource opname gudang — view (list/view), create
            // (halaman create lewat service), update (edit baris Draft
            // + aksi finalize). `delete` sengaja TIDAK di-seed: tidak
            // ada permukaan hapus opname. Aksi finalize digerbang
            // permission update + scope strict service/policy (pola
            // transmittal), bukan permission baru.
            'procurement.stock-opnames.view',
            'procurement.stock-opnames.create',
            'procurement.stock-opnames.update',
            // Procurement (Task 9): hanya permission view hutang
            // (list/view). Hutang tidak dibuat/diubah dari UI:
            // ia lahir dari confirm penerimaan dan sertifikasi
            // subkon lewat PayableService; `create`/`update`/
            // `delete` sengaja TIDAK di-seed (pelunasan adalah
            // domain keuangan Tahap 7).
            'procurement.payables.view',
            // Field (Task 1 Tahap 5): hanya permission yang permukaannya
            // ada di resource laporan harian — view (list/view),
            // create (halaman create lewat service), update (edit
            // Draft + aksi submit). `delete` sengaja TIDAK di-seed:
            // tidak ada permukaan hapus laporan (koreksi tanggal
            // lewat updateDraft selagi Draft). Aksi submit
            // digerbang permission update + scope strict
            // service/policy, bukan permission baru.
            'field.daily-reports.view',
            'field.daily-reports.create',
            'field.daily-reports.update',
            // Field (Task 2 Tahap 5): hanya permission yang
            // permukaannya ada di resource pencatatan progres —
            // view (list/view), create (halaman create lewat
            // service), update (edit Draft; gate Task 3
            // menambahkan attach bukti di gerbang yang sama).
            // `delete` sengaja TIDAK di-seed: tidak ada
            // permukaan hapus entry (koreksi lewat updateDraft
            // selagi Draft).
            'field.progress-entries.view',
            'field.progress-entries.create',
            'field.progress-entries.update',
            // Field (Task 4 Tahap 5): hanya permission yang
            // permukaannya ada di resource kelompok opname —
            // view (list/view), create (halaman create lewat
            // service), update (aksi tambah/kurangi entry).
            // `delete` sengaja TIDAK di-seed: tidak ada
            // permukaan hapus kelompok. Aksi submit digerbang
            // approvals.requests.submit existing (policy submit
            // resource), bukan permission baru.
            'field.opname-periods.view',
            'field.opname-periods.create',
            'field.opname-periods.update',
            // Field (Task 6 Tahap 5): hanya permission yang
            // permukaannya ada di resource antrean konflik
            // sinkronisasi — view (list/view) dan update
            // (aksi resolve). `create` sengaja TIDAK di-seed:
            // baris konflik hanya lahir dari FieldSyncService
            // saat sinkron gagal, tidak pernah dari form.
            'field.sync-conflicts.view',
            'field.sync-conflicts.update',
            // Quality (Task 1 Tahap 6): hanya permission yang
            // permukaannya ada di resource mutu — view (list/view),
            // create (halaman create lewat service), update (edit
            // Draft + field berkas + aksi catat hasil). `delete`
            // sengaja TIDAK di-seed: tidak ada permukaan hapus
            // rencana/inspeksi (koreksi Draft lewat updateDraft).
            // Hasil inspeksi dicatat pemeriksa QC lewat service —
            // bukan permission approval baru.
            'quality.quality-plans.view',
            'quality.quality-plans.create',
            'quality.quality-plans.update',
            'quality.inspections.view',
            'quality.inspections.create',
            'quality.inspections.update',
            // Uji lab (Task 2 Tahap 6): view (list/view), create
            // (halaman create lewat service), update (edit Draft +
            // field berkas hasil lab + aksi catat hasil). `delete`
            // sengaja TIDAK di-seed: tidak ada permukaan hapus.
            // Hasil Pass/Fail dicatat aktor lab/QC lewat service —
            // bukan permission approval baru, tanpa ambang otomatis.
            'quality.lab-tests.view',
            'quality.lab-tests.create',
            'quality.lab-tests.update',
            // NCR (Task 3 Tahap 6): view (list/view), create (halaman
            // create lewat service), update (aksi `close`). `delete`
            // sengaja TIDAK di-seed: tidak ada permukaan hapus NCR.
            // NCR dicatat manual QC — bukan dibuat otomatis dari hasil
            // Rejected/Fail, tanpa permission approval baru.
            'quality.non-conformances.view',
            'quality.non-conformances.create',
            'quality.non-conformances.update',
            // K3 (Task 5 Tahap 6): view (list/view), create (halaman
            // create lewat service), update (aksi
            // `completeFollowUp`). `delete` sengaja TIDAK di-seed:
            // tidak ada permukaan hapus record K3.
            'hse.safety-inspections.view',
            'hse.safety-inspections.create',
            'hse.safety-inspections.update',
            'hse.incidents.view',
            'hse.incidents.create',
            'hse.incidents.update',
            // Toolbox meeting (Task 6 Tahap 6): view (list/view),
            // create (halaman create lewat service). `update`
            // sengaja TIDAK di-seed: tidak ada permukaan edit/aksi
            // lifecycle (record fakta selesai saat dibuat).
            // `delete` juga tidak di-seed: tidak ada permukaan
            // hapus record K3.
            'hse.toolbox-meetings.view',
            'hse.toolbox-meetings.create',
            // Attendance (Task 7 Tahap 6): view (list/view),
            // create (halaman create lewat service), update
            // (halaman edit lewat service). `delete` sengaja
            // TIDAK di-seed: tidak ada permukaan hapus
            // attendance; koreksi lewat update service.
            // Attendance berdiri sendiri dari manpower
            // laporan harian (tanpa permission manpower baru).
            'fieldhr.attendance.view',
            'fieldhr.attendance.create',
            'fieldhr.attendance.update',
            // Payroll entry (Task 8 Tahap 6): view (list/view),
            // create (halaman create lewat service). `update`
            // sengaja TIDAK di-seed: tidak ada permukaan edit
            // (record kewajiban terposting; koreksi lewat entri
            // baru). `delete` juga tidak di-seed.
            'fieldhr.payroll-entries.view',
            'fieldhr.payroll-entries.create',
            // Finance (Task 1 Tahap 7): hanya permission yang
            // permukaannya ada di resource ledger kas — view
            // (list/view), create (halaman create manual lewat
            // service). `update`/`delete` sengaja TIDAK di-seed:
            // ledger append-only tidak punya jalur ubah/hapus.
            'finance.financial-transactions.view',
            'finance.financial-transactions.create',
            // Finance invoices/termin (Task 2 Tahap 7): view
            // (list/view), create (halaman create Draft lewat
            // service), update (edit Draft + lampirkan berkas +
            // info pajak + cancel Draft). `delete` sengaja TIDAK
            // di-seed: tidak ada aksi hapus generik termin.
            'finance.invoices.view',
            'finance.invoices.create',
            'finance.invoices.update',
            // Finance budget vs actual (Task 8 Tahap 7): hanya
            // permission view halaman baca budget-actual. Halaman
            // tidak pernah menulis; angka actual diturunkan
            // BudgetActualService read-only dari ledger pemiliknya.
            'finance.budget-actual.view',
            // Reports kurva-S (Task 1 Tahap 8): hanya permission
            // view halaman baca kurva-S aktual dan deviasi.
            // Halaman tidak pernah menulis; kurva rencana dan
            // biaya dibaca dari service pemiliknya.
            'reports.curve.view',
            // Reports dashboard direksi (Task 2 Tahap 8): hanya
            // permission view widget dashboard baca (kartu
            // ringkasan dan tabel proyek perlu perhatian).
            // Widget tidak pernah menulis; seluruh angka
            // diturunkan dari service pemiliknya.
            'reports.dashboard.view',
            // Reports laporan owner (Task 3 Tahap 8): hanya
            // permission view halaman baca laporan owner dan
            // unduh PDF resminya. Halaman/PDF tidak pernah
            // menulis; seluruh angka diturunkan dari service
            // pemiliknya.
            'reports.owner-report.view',
            // Reports ekspor register (Task 4 Tahap 8): hanya
            // permission buat ekspor baca turunan (Excel/PDF dari
            // baris ReportExportService yang sama). Ekspor tidak
            // pernah menulis dan tidak memakai permission update
            // resource pemilik; scope baris tetap scope baca
            // lenient aktor pada service-nya.
            'reports.exports.create',
            // Notifications log (Task 5 Tahap 8): hanya permission
            // view resource baca log notifikasi. Baris log hanya
            // lahir lewat dispatcher/scan — tidak ada permission
            // create/update/delete untuk log.
            'notifications.notification-logs.view',
            // Notifications ekspor jurnal (Task 6 Tahap 8): hanya
            // permission buat ekspor jurnal CSV baca turunan dari
            // ledger kas dengan mapping config/accounting.php.
            // Ekspor tidak pernah menulis/menandai posted; scope
            // baris tetap scope baca lenient aktor di service-nya.
            'notifications.accounting-exports.create',
        ];
    }
}
