<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Filament\Resources\Pages\CreateInvoice;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_draft_from_approved_opname_snapshots_cumulative_lines_and_retention(): void
    {
        // Proyek IDR; kontrak value 100000000.00 retention_percent 5.00.
        // RabItem volume 100.0000 unit_price 200000.00 pada revisi Approved.
        // OpnamePeriod Approved (period_end 2026-03-31) berisi satu ProgressEntry
        // Approved period_volume 40.0000 untuk item itu.
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);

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
        $this->assertNotNull($line);
        $this->assertSame('40.0000', $line->cumulative_volume);
        $this->assertSame('8000000.00', $line->cumulative_amount);
        $this->assertSame('0.00', $line->prior_gross_amount);
        $this->assertSame('010.000-26.00000001', $invoice->tax_invoice_number); // nomor persis fixture data di atas

        // Snapshot header dari kontrak/proyek hidup saat draft dibuat.
        $this->assertSame((int) $company->id, (int) $invoice->company_id);
        $this->assertSame((int) $branch->id, (int) $invoice->branch_id);
        $this->assertSame((int) $project->id, (int) $invoice->project_id);
        $this->assertSame((int) $contract->id, (int) $invoice->contract_id);
        $this->assertSame((int) $opname1->id, (int) $invoice->opname_period_id);
        $this->assertSame('2026-04-05', $invoice->invoice_date->toDateString());
        $this->assertSame('2026-04-05', $invoice->tax_invoice_date->toDateString());
        $this->assertSame('IDR', $invoice->currency_code);
        $this->assertSame('5.00', $invoice->retention_percent_snapshot);
        $this->assertSame('100000000.00', $invoice->contract_current_value_snapshot);
        $this->assertSame(1, $invoice->lines->count());

        // Snapshot baris: harga item + retensi per baris bcmath brief.
        $this->assertSame((int) $item->id, (int) $line->rab_item_id);
        $this->assertSame('200000.00', $line->unit_price);
        $this->assertSame('8000000.00', $line->gross_amount);
        $this->assertSame('400000.00', $line->retention_amount);
        $this->assertSame('7600000.00', $line->net_amount);

        // Satu audit generik `created` pada header; audit baris ditekan.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'created'));
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', Invoice::class)
            ->where('auditable_id', (int) $invoice->id)
            ->count());
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', InvoiceLine::class)
            ->where('auditable_id', (int) $line->id)
            ->count());

        // Fillable persis kolom brief kedua model; Invoice SoftDeletes,
        // InvoiceLine sengaja tanpa SoftDeletes.
        $this->assertSame([
            'company_id', 'branch_id', 'project_id', 'contract_id', 'opname_period_id',
            'number', 'status', 'invoice_date', 'currency_code', 'retention_percent_snapshot',
            'contract_current_value_snapshot', 'gross_amount', 'retention_amount', 'net_amount',
            'tax_invoice_number', 'tax_invoice_date', 'submitted_by', 'submitted_at',
            'approved_by', 'approved_at', 'rejection_reason', 'notes',
        ], Invoice::factory()->make()->getFillable());
        $this->assertContains('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive(Invoice::class));
        $this->assertSame([
            'company_id', 'branch_id', 'invoice_id', 'rab_item_id', 'cumulative_volume',
            'unit_price', 'cumulative_amount', 'prior_gross_amount', 'gross_amount',
            'retention_amount', 'net_amount',
        ], InvoiceLine::factory()->make()->getFillable());
        $this->assertFalse(in_array('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive(InvoiceLine::class), true));
    }

    public function test_archived_rab_item_with_approved_progress_remains_billable_on_draft_invoice(): void
    {
        // Ruling Task 3: RabItem yang diarsipkan SESUDAH entry Approved-nya
        // ada tetap tertagih pada invoice historis (snapshot mengikuti
        // RabItem); anti-arsip hanya untuk penugasan baru. Pola arsip
        // existing: forceFill deleted_at + saveQuietly.
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $item->forceFill(['deleted_at' => now()])->saveQuietly();
        $this->assertNotNull(RabItem::withTrashed()->findOrFail($item->id)->deleted_at);

        $invoice = app(InvoiceService::class)->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
        ], $actor);

        $this->assertSame('Draft', $invoice->status);
        $this->assertSame(1, $invoice->lines->count());
        $line = $invoice->lines->first();
        $this->assertNotNull($line);
        $this->assertSame((int) $item->id, (int) $line->rab_item_id);
        $this->assertSame('40.0000', $line->cumulative_volume);
        $this->assertSame('200000.00', $line->unit_price);
        $this->assertSame('8000000.00', $line->gross_amount);
        $this->assertSame('400000.00', $line->retention_amount);
        $this->assertSame('7600000.00', $line->net_amount);
        $this->assertSame('8000000.00', $invoice->gross_amount);
        $this->assertSame('7600000.00', $invoice->net_amount);
    }

    public function test_second_invoice_bills_only_delta_since_previous_binding_invoice(): void
    {
        // Opname2 Approved sesudahnya: entry Approved period_volume 10.0000
        // (kumulatif 50.0000). Invoice kedua atas opname2:
        // cumulative_amount 10000000.00 - prior_gross 8000000.00 = gross 2000000.00,
        // retensi 100000.00, net 1900000.00.
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);
        $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $actor);

        $opname2 = $this->makeApprovedOpname($company, $branch, $project, $item, $actor, '2026-04-01', '2026-04-30', '10.0000');
        $invoice2 = $service->createDraft(['opname_period_id' => $opname2->id, 'invoice_date' => '2026-05-05'], $actor);

        $this->assertSame('2000000.00', $invoice2->gross_amount);
        $this->assertSame('100000.00', $invoice2->retention_amount);
        $this->assertSame('1900000.00', $invoice2->net_amount);
        $line = $invoice2->lines->first();
        $this->assertNotNull($line);
        $this->assertSame('50.0000', $line->cumulative_volume);
        $this->assertSame('10000000.00', $line->cumulative_amount);
        $this->assertSame('8000000.00', $line->prior_gross_amount);
        $this->assertSame('2000000.00', $line->gross_amount);
        $this->assertSame('100000.00', $line->retention_amount);
        $this->assertSame('1900000.00', $line->net_amount);
    }

    public function test_invoice_from_unapproved_opname_is_rejected(): void
    {
        [$company, $branch, $project, $contract, $item, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $opname = $this->makeOpnameEntry($company, $branch, $project, $item, $actor, '2026-03-01', '2026-03-31', '40.0000', OpnamePeriod::STATUS_SUBMITTED, ProgressEntry::STATUS_APPROVED);

        $this->assertDomainCode(fn () => app(InvoiceService::class)->createDraft([
            'opname_period_id' => $opname->id,
            'invoice_date' => '2026-04-05',
        ], $actor), 'INVOICE_OPNAME_NOT_APPROVED');
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
    }

    public function test_second_draft_for_same_opname_is_rejected_by_cumulative_guard(): void
    {
        // Draft kedua atas opname yang sama sesudah draft pertama mengikat
        // -> INVOICE_GROSS_EXCEEDS_ELIGIBLE, tanpa baris baru.
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);
        $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $actor);

        $this->assertDomainCode(fn () => $service->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-06',
        ], $actor), 'INVOICE_GROSS_EXCEEDS_ELIGIBLE');
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(1, InvoiceLine::query()->count());
    }

    public function test_invoice_exceeding_current_contract_value_is_rejected(): void
    {
        // Kontrak bernilai di bawah kumulatif (5.000.000 < 8.000.000)
        // -> INVOICE_EXCEEDS_CONTRACT_VALUE, tanpa baris.
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000', '5000000.00');
        $this->useCompanyContext($actor);

        $this->assertDomainCode(fn () => app(InvoiceService::class)->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
        ], $actor), 'INVOICE_EXCEEDS_CONTRACT_VALUE');
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
    }

    public function test_attach_berkas_requires_gate_usable_signed_minutes_or_invoice_document(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);
        $invoice = $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $actor);

        // Tipe di luar signed_minutes|invoice_document -> ValidationException
        // field `type`, tanpa lampiran baru.
        $this->assertValidationField(fn () => $service->attachBerkas(
            (int) $invoice->id, 'other', UploadedFile::fake()->create('lainnya.pdf', 120, 'application/pdf'), $actor,
        ), 'type');
        $this->assertSame(0, $invoice->gateDocuments()->count());

        $ba = $service->attachBerkas(
            (int) $invoice->id, 'signed_minutes', UploadedFile::fake()->create('ba-termin.pdf', 120, 'application/pdf'), $actor, 'Owner Representative',
        );
        $this->assertSame('signed_minutes', $ba->type);
        $this->assertSame(Invoice::class, $ba->attachable_type);
        $this->assertSame((int) $invoice->id, (int) $ba->attachable_id);
        $this->assertSame('Submitted', $ba->status);
        $this->assertSame('Owner Representative', $ba->issuer);

        $doc = $service->attachBerkas(
            (int) $invoice->id, 'invoice_document', UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf'), $actor,
        );
        $this->assertSame('invoice_document', $doc->type);
        $this->assertSame('Submitted', $doc->status);

        // Lampiran hasil attach berstatus Submitted dan usableForGate benar
        // untuk pasangan tipenya.
        $attachmentService = app(DocumentAttachmentService::class);
        $this->assertTrue($attachmentService->usableForGate(Invoice::class, (int) $invoice->id, 'signed_minutes'));
        $this->assertTrue($attachmentService->usableForGate(Invoice::class, (int) $invoice->id, 'invoice_document'));
        $this->assertTrue($attachmentService->satisfiesGate($ba->fresh()));
        $this->assertSame(2, $invoice->fresh()->gateDocuments()->count());
    }

    public function test_cancel_and_update_draft_freeze_amounts(): void
    {
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);
        $invoice = $service->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
            'tax_invoice_number' => '010.000-26.00000001',
            'tax_invoice_date' => '2026-04-05',
        ], $actor);
        $opname2 = $this->makeApprovedOpname($company, $branch, $project, $item, $actor, '2026-04-01', '2026-04-30', '10.0000');

        // updateDraft hanya mengubah field draft; opname/snapshot keuangan
        // pada payload diabaikan dan nominal/baris tidak berubah.
        $updated = $service->updateDraft((int) $invoice->id, [
            'invoice_date' => '2026-04-06',
            'tax_invoice_number' => '010.000-26.00000002',
            'tax_invoice_date' => '2026-04-06',
            'notes' => 'Revisi draft termin 1.',
            'opname_period_id' => $opname2->id,
            'gross_amount' => '1.00',
            'retention_percent_snapshot' => '99.00',
        ], $actor);
        $this->assertSame('2026-04-06', $updated->invoice_date->toDateString());
        $this->assertSame('010.000-26.00000002', $updated->tax_invoice_number);
        $this->assertSame('Revisi draft termin 1.', $updated->notes);
        $this->assertSame((int) $opname1->id, (int) $updated->opname_period_id);
        $this->assertSame('8000000.00', $updated->gross_amount);
        $this->assertSame('400000.00', $updated->retention_amount);
        $this->assertSame('7600000.00', $updated->net_amount);
        $this->assertSame('5.00', $updated->retention_percent_snapshot);
        $this->assertSame('8000000.00', $updated->lines->first()->gross_amount);

        // cancelDraft dari Draft -> Cancelled + tepat satu audit `cancelled`
        // manual (observer generik ditekan pada perubahan yang sama).
        $cancelled = $service->cancelDraft((int) $invoice->id, $actor);
        $this->assertSame('Cancelled', $cancelled->status);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'cancelled'));
        // `updated` hanya dari updateDraft di atas; cancel tidak menambahnya.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));

        // Sesudah Cancelled: updateDraft dan cancelDraft ulang ditolak sama.
        $this->assertDomainCode(fn () => $service->updateDraft((int) $invoice->id, [
            'invoice_date' => '2026-04-07',
        ], $actor), 'INVOICE_NOT_DRAFT');
        $this->assertDomainCode(fn () => $service->cancelDraft((int) $invoice->id, $actor), 'INVOICE_NOT_DRAFT');
        $this->assertSame('8000000.00', $invoice->fresh()->gross_amount);
    }

    public function test_closed_project_and_out_of_scope_actor_cannot_create_draft(): void
    {
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);

        // Aktor se-company tetapi cabang lain: strict menolak.
        $branch2 = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch2->id]);
        try {
            $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $otherBranchActor);
            $this->fail('Aktor cabang lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Aktor company lain: strict menolak juga.
        $otherCompany = Company::factory()->create(['code' => 'LNN']);
        $otherCompanyActor = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);
        try {
            $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $otherCompanyActor);
            $this->fail('Aktor company lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Proyek Closed menolak pembuatan Draft baru.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $service->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
        ], $actor), 'PROJECT_CLOSED');
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
    }

    public function test_create_draft_requires_contract_and_eligible_progress_with_strict_dates(): void
    {
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);

        // invoice_date tidak ketat -> ValidationException field invoice_date.
        $this->assertValidationField(fn () => $service->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-02-30',
        ], $actor), 'invoice_date');

        // tax_invoice_date tidak ketat -> field tax_invoice_date.
        $this->assertValidationField(fn () => $service->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
            'tax_invoice_date' => '05/04/2026',
        ], $actor), 'tax_invoice_date');

        // Opname Approved ber-period_end sebelum progres apa pun
        // (tanpa entry Approved <= pemicu) -> INVOICE_NO_ELIGIBLE_PROGRESS.
        $emptyOpname = $this->makeOpname($company, $branch, $project, '2026-02-01', '2026-02-28', OpnamePeriod::STATUS_APPROVED);
        $this->assertDomainCode(fn () => $service->createDraft([
            'opname_period_id' => $emptyOpname->id,
            'invoice_date' => '2026-03-05',
        ], $actor), 'INVOICE_NO_ELIGIBLE_PROGRESS');

        // Opname tidak ada -> ModelNotFoundException.
        try {
            $service->createDraft(['opname_period_id' => 999999, 'invoice_date' => '2026-04-05'], $actor);
            $this->fail('Opname tidak ada harus ModelNotFoundException.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, Invoice::query()->count());

        // Proyek tanpa kontrak -> INVOICE_CONTRACT_REQUIRED.
        $bareProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002', 'currency_code' => 'IDR',
        ]);
        $bareRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $bareProject->id,
            'status' => RabRevision::STATUS_APPROVED,
        ]);
        $bareItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $bareProject->id,
            'rab_revision_id' => $bareRevision->id, 'volume' => '100.0000', 'unit_price' => '200000.00',
        ]);
        $bareOpname = $this->makeApprovedOpname($company, $branch, $bareProject, $bareItem, $actor, '2026-03-01', '2026-03-31', '40.0000');
        $this->assertDomainCode(fn () => $service->createDraft([
            'opname_period_id' => $bareOpname->id,
            'invoice_date' => '2026-04-05',
        ], $actor), 'INVOICE_CONTRACT_REQUIRED');
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_received_amount_and_outstanding_reads_and_tax_info_updates(): void
    {
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $service = app(InvoiceService::class);
        $invoice = $service->createDraft(['opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05'], $actor);

        // Belum ada penerimaan kas: 0.00; outstanding kosong selama Draft.
        $this->assertSame('0.00', $service->receivedAmount((int) $invoice->id));
        $this->assertSame([], $service->outstandingByCurrency((int) $project->id));

        $invoice->forceFill(['status' => Invoice::STATUS_APPROVED])->saveQuietly();
        $this->assertSame(['IDR' => '7600000.00'], $service->outstandingByCurrency((int) $project->id));

        // Satu penerimaan termin parsial lewat ledger Task 1.
        FinancialTransaction::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_IN,
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'transaction_date' => '2026-04-10',
            'amount' => '3000000.00',
            'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000',
            'amount_project_currency' => '3000000.00',
            'allocation_amount' => '3000000.00',
            'allocation_currency_code' => 'IDR',
            'invoice_id' => $invoice->id,
            'recorded_by' => $actor->id,
        ]);
        $this->assertSame('3000000.00', $service->receivedAmount((int) $invoice->id));
        $this->assertSame(['IDR' => '4600000.00'], $service->outstandingByCurrency((int) $project->id));

        // updateTaxInfo pada Approved sah; tanggal tidak ketat ditolak per field.
        $this->assertValidationField(fn () => $service->updateTaxInfo((int) $invoice->id, [
            'tax_invoice_number' => '010.000-26.00000009',
            'tax_invoice_date' => '2026-13-01',
        ], $actor), 'tax_invoice_date');
        $this->assertNull($invoice->fresh()->tax_invoice_number);

        $taxed = $service->updateTaxInfo((int) $invoice->id, [
            'tax_invoice_number' => '010.000-26.00000009',
            'tax_invoice_date' => '2026-04-09',
        ], $actor);
        $this->assertSame('010.000-26.00000009', $taxed->tax_invoice_number);
        $this->assertSame('2026-04-09', $taxed->tax_invoice_date->toDateString());
        $this->assertSame('7600000.00', $taxed->net_amount);

        // Invoice Cancelled tidak dapat diubah info pajaknya.
        $draft2Opname = $this->makeApprovedOpname($company, $branch, $project, $item, $actor, '2026-04-01', '2026-04-30', '10.0000');
        $draft2 = $service->createDraft(['opname_period_id' => $draft2Opname->id, 'invoice_date' => '2026-05-05'], $actor);
        $service->cancelDraft((int) $draft2->id, $actor);
        $this->assertDomainCode(fn () => $service->updateTaxInfo((int) $draft2->id, [
            'tax_invoice_number' => 'X-1',
        ], $actor), 'INVOICE_NOT_EDITABLE');
    }

    public function test_livewire_create_invoice_persists_draft_header_and_lines_with_null_number(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $contract, $item, $actor, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($actor);
        $actor->givePermissionTo(['finance.invoices.view', 'finance.invoices.create']);
        $this->actingAs($actor);

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'opname_period_id' => $opname1->id,
                'invoice_date' => '2026-04-05',
                'tax_invoice_number' => '010.000-26.00000001',
                'tax_invoice_date' => '2026-04-05',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = Invoice::query()->sole();
        $this->assertSame('Draft', $record->status);
        $this->assertNull($record->number);
        $this->assertSame('8000000.00', $record->gross_amount);
        $this->assertSame('400000.00', $record->retention_amount);
        $this->assertSame('7600000.00', $record->net_amount);
        $this->assertSame(1, $record->lines()->count());
        $this->assertSame('8000000.00', $record->lines()->first()->gross_amount);
    }

    private function assertDomainCode(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Harus melempar DomainException {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function assertValidationField(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Harus melempar ValidationException field {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function auditCount(string $modelClass, int $recordId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $modelClass)
            ->where('auditable_id', $recordId)
            ->where('event', $event)
            ->count();
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User}
     */
    private function scenario(string $contractValue = '100000000.00'): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => $contractValue, 'currency_code' => 'IDR', 'retention_percent' => '5.00',
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'volume' => '100.0000', 'unit_price' => '200000.00',
            'currency_code' => 'IDR',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $contract, $item, $actor];
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User, OpnamePeriod}
     */
    private function scenarioWithApprovedOpname(string $volume, string $contractValue = '100000000.00'): array
    {
        [$company, $branch, $project, $contract, $item, $actor] = $this->scenario($contractValue);
        $opname1 = $this->makeApprovedOpname($company, $branch, $project, $item, $actor, '2026-03-01', '2026-03-31', $volume);

        return [$company, $branch, $project, $contract, $item, $actor, $opname1];
    }

    private function makeOpname(Company $company, Branch $branch, Project $project, string $start, string $end, string $status): OpnamePeriod
    {
        return OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'period_start' => $start, 'period_end' => $end, 'status' => $status,
        ]);
    }

    private function makeApprovedOpname(Company $company, Branch $branch, Project $project, RabItem $item, User $actor, string $start, string $end, string $volume): OpnamePeriod
    {
        return $this->makeOpnameEntry($company, $branch, $project, $item, $actor, $start, $end, $volume, OpnamePeriod::STATUS_APPROVED, ProgressEntry::STATUS_APPROVED);
    }

    private function makeOpnameEntry(Company $company, Branch $branch, Project $project, RabItem $item, User $actor, string $start, string $end, string $volume, string $opnameStatus, string $entryStatus): OpnamePeriod
    {
        $opname = $this->makeOpname($company, $branch, $project, $start, $end, $opnameStatus);
        $dailyReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'report_date' => $start, 'reported_by' => $actor->id,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'daily_report_id' => $dailyReport->id, 'rab_item_id' => $item->id, 'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => $start, 'period_volume' => $volume,
            'cumulative_volume' => null, 'status' => $entryStatus,
        ]);

        return $opname;
    }
}
