<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\CreateDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\EditDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Models\DocumentNumberSequence;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    use RefreshDatabase;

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
            throw new RuntimeException('simulasi gagal simpan dokumen');
        } catch (RuntimeException) {
        }

        $this->assertSame('KNS-HQ-PRJ-ATT-2026-000002', $service->next($company->id, null, null, 'ATT', null, $at));
        $this->assertDatabaseHas('document_numbers', ['number' => $burned]);        // nomor hangus tetap tercatat
        $this->assertSame(1, IssuedDocumentNumber::query()->where('number', $burned)->count());
    }

    public function test_burned_number_survives_real_document_transaction_rollback(): void
    {
        Schema::create('document_stubs', function (Blueprint $table): void {
            $table->id();
            $table->string('number');
            $table->timestamps();
        });

        $company = Company::factory()->create(['code' => 'KNS']);
        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        // Protokol P-12: nomor dialokasikan SEBELUM transaksi dokumen dibuka.
        $burned = $service->next($company->id, null, null, 'ATT', null, $at);
        $this->assertSame('KNS-HQ-PRJ-ATT-2026-000001', $burned);

        try {
            DB::transaction(function () use ($burned): void {
                DB::table('document_stubs')->insert([
                    'number' => $burned,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                throw new RuntimeException('simulasi rollback dokumen');
            });
            $this->fail('Transaksi dokumen harus ter-rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('simulasi rollback dokumen', $e->getMessage());
        }

        // Baris dokumen hilang karena rollback, nomor terbakar tetap tercatat
        // dan nomor berikutnya tidak memakai ulang nomor tersebut.
        $this->assertDatabaseMissing('document_stubs', ['number' => $burned]);
        $this->assertDatabaseHas('document_numbers', ['number' => $burned]);
        $this->assertSame('KNS-HQ-PRJ-ATT-2026-000002', $service->next($company->id, null, null, 'ATT', null, $at));
    }

    public function test_most_specific_eligible_template_wins_partial_matches(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $otherCompany = Company::factory()->create(['code' => 'KNB']);
        $branchJkt = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchSby = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $at = new \DateTimeImmutable('2026-01-15');
        $service = app(DocumentNumberService::class);

        $template = static function (?int $companyId, ?int $branchId, ?string $projectCode, string $type, string $value, bool $isDefault = true): void {
            DocumentNumberTemplate::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'project_code' => $projectCode,
                'document_type' => $type,
                'template' => $value,
                'is_default' => $isDefault,
            ]);
        };

        // Baris non-default paling spesifik diabaikan; sisanya cocok-sebagian.
        $template($company->id, $branchJkt->id, 'PRJ001', 'INV', 'ND-{SEQ}', false);
        $template($company->id, null, null, 'INV', 'CO-{SEQ}');
        $template($company->id, $branchJkt->id, null, 'INV', 'BR-{SEQ}');
        $template($company->id, null, 'PRJ001', 'INV', 'PJ-{SEQ}');
        $template($company->id, $branchJkt->id, 'PRJ001', 'INV', 'BP-{SEQ}');
        $template($company->id, $branchSby->id, 'PRJ001', 'INV', 'SB-{SEQ}');

        // Jumlah scope key cocok terbanyak menang; yang tidak cocok tidak eligible.
        $this->assertSame('BP-000001', $service->format($company->id, $branchJkt->id, 'PRJ001', 'INV', 1, null, $at));
        $this->assertSame('BR-000001', $service->format($company->id, $branchJkt->id, null, 'INV', 1, null, $at));
        $this->assertSame('SB-000001', $service->format($company->id, $branchSby->id, 'PRJ001', 'INV', 1, null, $at));
        $this->assertSame('CO-000001', $service->format($company->id, $branchSby->id, null, 'INV', 1, null, $at));
        $this->assertSame('PJ-000001', $service->format($company->id, null, 'PRJ001', 'INV', 1, null, $at));
        $this->assertSame('CO-000001', $service->format($company->id, null, null, 'INV', 1, null, $at));

        // Resolusi yang sama berlaku di next(), bukan hanya di format().
        $this->assertSame('BP-000001', $service->next($company->id, $branchJkt->id, 'PRJ001', 'INV', null, $at));

        // Seri jumlah key: project lebih spesifik daripada branch (baris branch
        // dibuat lebih dulu, jadi kemenangan project membuktikan tie-break ini).
        $template($company->id, $branchJkt->id, null, 'BA', 'BABR-{SEQ}');
        $template($company->id, null, 'PRJ001', 'BA', 'BAPJ-{SEQ}');
        $this->assertSame('BAPJ-000001', $service->format($company->id, $branchJkt->id, 'PRJ001', 'BA', 1, null, $at));

        // Seri penuh: id terkecil menang.
        $template($company->id, null, null, 'PO', 'FIRST-{SEQ}');
        $template($company->id, null, null, 'PO', 'SECOND-{SEQ}');
        $this->assertSame('FIRST-000001', $service->format($company->id, null, null, 'PO', 1, null, $at));

        // company mengalahkan global; global eligible untuk company mana pun.
        $template(null, null, null, 'GL', 'GLOBAL-{SEQ}');
        $template($company->id, null, null, 'GL', 'COMPANY-{SEQ}');
        $template(null, null, null, 'GO', 'GLOBALONLY-{SEQ}');
        $this->assertSame('COMPANY-000001', $service->format($company->id, null, null, 'GL', 1, null, $at));
        $this->assertSame('GLOBAL-000001', $service->format($otherCompany->id, null, null, 'GL', 1, null, $at));
        $this->assertSame('GLOBALONLY-000001', $service->format($company->id, null, null, 'GO', 1, null, $at));
    }

    public function test_buckets_are_independent_per_company_branch_and_project(): void
    {
        $companyA = Company::factory()->create(['code' => 'KNS']);
        $companyB = Company::factory()->create(['code' => 'KNB']);
        $branchJkt = Branch::factory()->create(['company_id' => $companyA->id, 'code' => 'JKT']);
        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        $this->assertSame('KNS-HQ-PRJ-INV-2026-000001', $service->next($companyA->id, null, null, 'INV', null, $at));
        $this->assertSame('KNS-JKT-PRJ-INV-2026-000001', $service->next($companyA->id, $branchJkt->id, null, 'INV', null, $at));
        $this->assertSame('KNS-HQ-PRJ001-INV-2026-000001', $service->next($companyA->id, null, 'PRJ001', 'INV', null, $at));
        $this->assertSame('KNB-HQ-PRJ-INV-2026-000001', $service->next($companyB->id, null, null, 'INV', null, $at));
        $this->assertSame('KNS-JKT-PRJ-INV-2026-000002', $service->next($companyA->id, $branchJkt->id, null, 'INV', null, $at));
    }

    public function test_document_type_is_normalized_to_uppercase_bucket(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        $this->assertSame('KNS-HQ-PRJ-INV-2026-000001', $service->next($company->id, null, null, 'inv', null, $at));
        $this->assertSame('KNS-HQ-PRJ-INV-2026-000002', $service->next($company->id, null, null, 'INV', null, $at));
        $this->assertSame('INV-2026-000003', $service->format($company->id, null, null, 'inv', 3, '{TYPE}-{YEAR}-{SEQ}', $at));
        $this->assertSame(1, DocumentNumberSequence::query()->count());
        $this->assertSame('INV', DocumentNumberSequence::query()->firstOrFail()->document_type);
    }

    public function test_invalid_company_and_branch_are_rejected(): void
    {
        $companyA = Company::factory()->create(['code' => 'KNS']);
        $companyB = Company::factory()->create(['code' => 'KNB']);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'code' => 'SBY']);
        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        try {
            $service->format($companyA->id, $branchB->id, null, 'INV', 1, null, $at);
            $this->fail('Branch milik company lain harus ditolak oleh format().');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->next($companyA->id, $branchB->id, null, 'INV', null, $at);
            $this->fail('Branch milik company lain harus ditolak oleh next().');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->format($companyA->id, 999999, null, 'INV', 1, null, $at);
            $this->fail('Branch yang tidak ada harus ditolak oleh format().');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->format(999999, null, null, 'INV', 1, null, $at);
            $this->fail('Company yang tidak ada harus ditolak oleh format().');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_sequence_exhaustion_throws_and_never_exceeds_max(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        $sequence = DocumentNumberSequence::query()->create([
            'company_id' => $company->id,
            'branch_key' => 'HQ',
            'project_key' => 'PRJ',
            'branch_id' => null,
            'document_type' => 'INV',
            'year' => 2026,
            'current_value' => 999999,
        ]);

        try {
            $service->next($company->id, null, null, 'INV', null, $at);
            $this->fail('Sequence yang habis harus melempar DOCUMENT_SEQUENCE_EXHAUSTED.');
        } catch (DomainException $e) {
            $this->assertSame('DOCUMENT_SEQUENCE_EXHAUSTED', $e->getMessage());
        }

        try {
            $service->format($company->id, null, null, 'INV', 1000000, null, $at);
            $this->fail('Sequence di luar 6 digit harus melempar DOCUMENT_SEQUENCE_EXHAUSTED.');
        } catch (DomainException $e) {
            $this->assertSame('DOCUMENT_SEQUENCE_EXHAUSTED', $e->getMessage());
        }

        $this->assertSame(999999, (int) $sequence->refresh()->current_value);
        $this->assertSame(0, IssuedDocumentNumber::query()->count());
    }

    public function test_number_allocation_writes_number_allocated_audit(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $otherCompany = Company::factory()->create(['code' => 'KNB']);
        $otherActor = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);
        $this->useCompanyContext($otherActor);

        $at = new \DateTimeImmutable('2026-03-01');
        $service = app(DocumentNumberService::class);

        $number = $service->next($company->id, $branch->id, null, 'INV', null, $at);
        $registry = IssuedDocumentNumber::query()->where('number', $number)->firstOrFail();

        $audit = AuditLog::query()
            ->where('event', 'number_allocated')
            ->where('auditable_type', IssuedDocumentNumber::class)
            ->where('auditable_id', $registry->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($number, $audit->after['number']);
        $this->assertSame($company->id, $audit->context['company_id']);
        $this->assertSame('INV', $audit->context['document_type']);

        // Kolom scope audit mengikuti company/cabang alokasi, bukan konteks
        // aktor company lain yang sedang aktif.
        $this->assertSame($company->id, (int) $audit->company_id);
        $this->assertSame($branch->id, (int) $audit->branch_id);
    }

    public function test_template_policy_gated_by_permission_and_company_branch_scope(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create(['code' => 'KNS']);
        $companyB = Company::factory()->create(['code' => 'KNB']);
        $branchA1 = Branch::factory()->create(['company_id' => $companyA->id, 'code' => 'JKT']);
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id, 'code' => 'SBY']);

        $templateA = DocumentNumberTemplate::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => null,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);
        $templateA1 = DocumentNumberTemplate::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA1->id,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);
        $templateA2 = DocumentNumberTemplate::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA2->id,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);
        $templateB = DocumentNumberTemplate::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => null,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);
        $templateGlobal = DocumentNumberTemplate::query()->create([
            'company_id' => null,
            'branch_id' => null,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);

        // Direksi terikat company A: permission ada, scope tetap berlaku
        // (Gate::before hanya untuk aktor platform company_id null).
        $direksiA = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => $branchA1->id]);
        $direksiA->assignRole('Direksi');

        $this->assertTrue($direksiA->can('viewAny', DocumentNumberTemplate::class));
        $this->assertTrue($direksiA->can('view', $templateA));
        $this->assertTrue($direksiA->can('update', $templateA));
        $this->assertTrue($direksiA->can('view', $templateA1));
        $this->assertFalse($direksiA->can('view', $templateA2));
        $this->assertFalse($direksiA->can('update', $templateA2));
        $this->assertFalse($direksiA->can('view', $templateB));
        $this->assertFalse($direksiA->can('view', $templateGlobal));

        // Tanpa permission numbering.manage, scope yang cocok pun tidak cukup.
        $outsider = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => null]);
        $outsider->assignRole('Keuangan');

        $this->assertFalse($outsider->can('viewAny', DocumentNumberTemplate::class));
        $this->assertFalse($outsider->can('view', $templateA));

        // Aktor platform melihat semua baris termasuk global.
        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platform->givePermissionTo('platform.numbering.manage');

        $this->assertTrue($platform->can('view', $templateB));
        $this->assertTrue($platform->can('view', $templateGlobal));
    }

    public function test_template_resource_pages_are_reachable_by_platform_numbering_manager(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platform->assignRole('Direksi');

        $this->actingAs($platform)->get('/admin/document-number-templates')->assertOk();
        $this->actingAs($platform)->get('/admin/document-number-templates/create')->assertOk();

        $outsider = User::factory()->create(['company_id' => Company::factory()->create(['code' => 'KNS'])->id, 'branch_id' => null]);
        $outsider->assignRole('Keuangan');

        $this->actingAs($outsider)->get('/admin/document-number-templates')->assertForbidden();
    }

    public function test_bound_actor_create_cannot_produce_global_template(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create(['code' => 'KNS']);
        $companyB = Company::factory()->create(['code' => 'KNB']);
        $direksiA = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => null]);
        $direksiA->assignRole('Direksi');
        $this->actingAs($direksiA);

        Livewire::test(CreateDocumentNumberTemplate::class)
            ->fillForm([
                'company_id' => null,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'INV',
                'template' => 'BOUND-{SEQ}',
                'is_default' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('document_number_templates', [
            'company_id' => $companyA->id,
            'document_type' => 'INV',
            'template' => 'BOUND-{SEQ}',
        ]);
        $this->assertSame(0, DocumentNumberTemplate::query()->whereNull('company_id')->count());

        // Submit company lain ditolak validasi opsi relationship yang
        // ter-scope ke company aktor; tidak ada baris tercipta sama sekali.
        Livewire::test(CreateDocumentNumberTemplate::class)
            ->fillForm([
                'company_id' => $companyB->id,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'BA',
                'template' => 'BOUND2-{SEQ}',
                'is_default' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['company_id']);

        $this->assertDatabaseMissing('document_number_templates', [
            'document_type' => 'BA',
            'template' => 'BOUND2-{SEQ}',
        ]);
    }

    public function test_bound_actor_edit_cannot_make_template_global(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create(['code' => 'KNS']);
        $companyB = Company::factory()->create(['code' => 'KNB']);
        $templateA = DocumentNumberTemplate::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => null,
            'project_code' => null,
            'document_type' => 'INV',
            'template' => '{COMPANY}-{SEQ}',
            'is_default' => true,
        ]);

        $direksiA = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => null]);
        $direksiA->assignRole('Direksi');
        $this->actingAs($direksiA);

        Livewire::test(EditDocumentNumberTemplate::class, ['record' => $templateA->getRouteKey()])
            ->fillForm([
                'company_id' => null,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'INV',
                'template' => 'EDITED-{SEQ}',
                'is_default' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($companyA->id, (int) $templateA->refresh()->company_id);
        $this->assertSame(0, DocumentNumberTemplate::query()->whereNull('company_id')->count());

        Livewire::test(EditDocumentNumberTemplate::class, ['record' => $templateA->getRouteKey()])
            ->fillForm([
                'company_id' => $companyB->id,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'INV',
                'template' => 'EDITED2-{SEQ}',
                'is_default' => true,
            ])
            ->call('save')
            ->assertHasFormErrors(['company_id']);

        $this->assertSame($companyA->id, (int) $templateA->refresh()->company_id);
        $this->assertSame('EDITED-{SEQ}', $templateA->template);
    }

    public function test_platform_actor_can_create_global_template(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platform->assignRole('Direksi');
        $this->actingAs($platform);

        Livewire::test(CreateDocumentNumberTemplate::class)
            ->fillForm([
                'company_id' => null,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'GO',
                'template' => 'GLOBAL-{SEQ}',
                'is_default' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $global = DocumentNumberTemplate::query()->whereNull('company_id')->firstOrFail();
        $this->assertSame('GLOBAL-{SEQ}', $global->template);

        Livewire::test(EditDocumentNumberTemplate::class, ['record' => $global->getRouteKey()])
            ->fillForm([
                'company_id' => null,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'GO',
                'template' => 'GLOBAL2-{SEQ}',
                'is_default' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($global->refresh()->company_id);
        $this->assertSame('GLOBAL2-{SEQ}', $global->template);
    }

    public function test_filament_template_without_seq_placeholder_is_validation_error(): void
    {
        // Paket D3: template wajib memuat {SEQ} pada form; penolakan
        // berupa validation error dan tidak ada baris tercipta.
        $this->seed(RolesPermissionsSeeder::class);

        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platform->assignRole('Direksi');
        $this->actingAs($platform);

        Livewire::test(CreateDocumentNumberTemplate::class)
            ->fillForm([
                'company_id' => null,
                'branch_id' => null,
                'project_code' => null,
                'document_type' => 'INV',
                'template' => '{COMPANY}-{YEAR}',
                'is_default' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['template']);

        $this->assertDatabaseCount('document_number_templates', 0);
    }
}
