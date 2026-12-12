<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Filament\Resources\AuditLogResource;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Audit\Policies\AuditLogPolicy;
use App\Domains\Platform\Audit\Services\AuditLogger;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\AuditableSecretStub;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('auditable_secret_stubs', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('secret');
            $table->timestamps();
        });
    }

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

    public function test_updated_row_only_contains_changed_attributes(): void
    {
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $company = Company::factory()->create();
        $branch = Branch::factory()->create([
            'company_id' => $company->id,
            'name' => 'Jakarta',
            'code' => 'JKT',
        ]);
        $branch->update(['name' => 'Jakarta Timur']);

        $updated = AuditLog::query()
            ->where('auditable_type', Branch::class)
            ->where('auditable_id', $branch->id)
            ->where('event', 'updated')
            ->firstOrFail();

        $this->assertSame('Jakarta', $updated->before['name']);
        $this->assertArrayNotHasKey('code', $updated->before);
        $this->assertArrayNotHasKey('code', $updated->after);
        $this->assertSame($actor->id, $updated->actor_id);
    }

    public function test_soft_delete_writes_deleted_trail_with_before_only(): void
    {
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Jakarta']);
        $branch->delete();

        $deleted = AuditLog::query()
            ->where('auditable_type', Branch::class)
            ->where('auditable_id', $branch->id)
            ->where('event', 'deleted')
            ->firstOrFail();

        $this->assertSame('Jakarta', $deleted->before['name']);
        $this->assertNull($deleted->after);
        $this->assertSame($actor->id, $deleted->actor_id);

        $updatedCount = AuditLog::query()
            ->where('auditable_type', Branch::class)
            ->where('auditable_id', $branch->id)
            ->where('event', 'updated')
            ->count();
        $this->assertSame(0, $updatedCount);
    }

    public function test_suppress_next_audit_log_skips_one_generic_row_then_resumes(): void
    {
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Jakarta']);

        // Transisi yang sudah diaudit eksplisit oleh service domain (prinsip
        // satu baris audit per perubahan bisnis) tidak boleh menghasilkan
        // baris generik kedua dari observer.
        $branch->suppressNextAuditLog();
        $branch->update(['name' => 'Jakarta Timur']);

        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', Branch::class)
            ->where('auditable_id', $branch->id)
            ->where('event', 'updated')
            ->count());

        $branch->update(['name' => 'Jakarta Selatan']);

        $updated = AuditLog::query()
            ->where('auditable_type', Branch::class)
            ->where('auditable_id', $branch->id)
            ->where('event', 'updated')
            ->firstOrFail();

        $this->assertSame('Jakarta Timur', $updated->before['name']);
        $this->assertSame('Jakarta Selatan', $updated->after['name']);
    }

    public function test_log_fills_company_and_branch_from_context_and_for_model_returns_trail(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);
        $this->useCompanyContext($actor);

        $log = app(AuditLogger::class)->log(
            'number_allocated',
            Company::class,
            999999,
            null,
            ['number' => '001/2026'],
            $actor->id,
            ['source' => 'test'],
        );

        $this->assertSame($company->id, (int) $log->company_id);
        $this->assertSame($branch->id, (int) $log->branch_id);
        $this->assertSame($actor->id, $log->actor_id);
        $this->assertSame(['source' => 'test'], $log->context);

        $trail = app(AuditLogger::class)->forModel(Company::class, 999999);

        $this->assertCount(1, $trail);
        $this->assertSame($log->id, $trail->first()->id);
    }

    public function test_audit_log_policy_requires_view_permission_and_resource_is_view_only(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        app(AuditLogger::class)->log('created', Company::class, 1, null, ['name' => 'X'], null, null);
        $log = AuditLog::query()->firstOrFail();

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('platform.audit.view');

        $other = User::factory()->create();

        $this->assertTrue($viewer->can('viewAny', AuditLog::class));
        $this->assertTrue($viewer->can('view', $log));
        $this->assertFalse($other->can('viewAny', AuditLog::class));
        $this->assertFalse($other->can('view', $log));

        $this->assertFalse(method_exists(AuditLogPolicy::class, 'create'));
        $this->assertFalse(method_exists(AuditLogPolicy::class, 'update'));
        $this->assertFalse(method_exists(AuditLogPolicy::class, 'delete'));

        $this->assertFalse(AuditLogResource::canCreate());
        $this->assertFalse(AuditLogResource::canEdit($log));
        $this->assertFalse(AuditLogResource::canDelete($log));
        $this->assertFalse(AuditLogResource::canDeleteAny());
        $this->assertFalse(AuditLogResource::canForceDelete($log));
    }

    public function test_audit_log_resource_list_requires_view_permission(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('platform.audit.view');

        $log = app(AuditLogger::class)->log('created', Company::class, 1, null, ['name' => 'X'], null, null);

        $this->actingAs($viewer)->get('/admin/audit-logs')->assertOk();
        $this->actingAs($viewer)->get('/admin/audit-logs/'.$log->id)->assertOk();
        $this->actingAs($viewer)->get('/admin/audit-logs/create')->assertNotFound();

        $other = User::factory()->create();

        $this->actingAs($other)->get('/admin/audit-logs')->assertForbidden();
    }

    public function test_manual_log_strips_hidden_and_credential_keys(): void
    {
        $logger = app(AuditLogger::class);

        $withHiddenSubject = $logger->log(
            'updated',
            AuditableSecretStub::class,
            424242,
            ['name' => 'Lama', 'secret' => 'kredensial-lama', 'password' => 'p1', 'remember_token' => 't1'],
            ['name' => 'Baru', 'secret' => 'kredensial-baru', 'password' => 'p2', 'remember_token' => 't2'],
            null,
            null,
        );

        $this->assertSame(['name' => 'Lama'], $withHiddenSubject->before);
        $this->assertSame(['name' => 'Baru'], $withHiddenSubject->after);

        $withPlainSubject = $logger->log(
            'updated',
            Company::class,
            424243,
            ['name' => 'Lama', 'password' => 'p1', 'remember_token' => 't1'],
            ['name' => 'Baru', 'password' => 'p2', 'remember_token' => 't2'],
            null,
            null,
        );

        $this->assertSame(['name' => 'Lama'], $withPlainSubject->before);
        $this->assertSame(['name' => 'Baru'], $withPlainSubject->after);
    }

    public function test_audit_payload_excludes_hidden_attributes(): void
    {
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $stub = AuditableSecretStub::create([
            'name' => 'Lama',
            'secret' => 'kredensial-lama',
        ]);
        $stub->update([
            'name' => 'Baru',
            'secret' => 'kredensial-baru',
        ]);

        $created = AuditLog::query()
            ->where('auditable_type', AuditableSecretStub::class)
            ->where('auditable_id', $stub->id)
            ->where('event', 'created')
            ->firstOrFail();

        $this->assertSame('Lama', $created->after['name']);
        $this->assertArrayNotHasKey('secret', $created->after);

        $updated = AuditLog::query()
            ->where('auditable_type', AuditableSecretStub::class)
            ->where('auditable_id', $stub->id)
            ->where('event', 'updated')
            ->firstOrFail();

        $this->assertSame('Lama', $updated->before['name']);
        $this->assertSame('Baru', $updated->after['name']);
        $this->assertArrayNotHasKey('secret', $updated->before);
        $this->assertArrayNotHasKey('secret', $updated->after);

        $stub->delete();

        $deleted = AuditLog::query()
            ->where('auditable_type', AuditableSecretStub::class)
            ->where('auditable_id', $stub->id)
            ->where('event', 'deleted')
            ->firstOrFail();

        $this->assertSame('Baru', $deleted->before['name']);
        $this->assertArrayNotHasKey('secret', $deleted->before);
    }

    public function test_bound_company_user_cannot_view_other_company_audit_records(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $branchA1 = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $makeLog = static function (?int $companyId, ?int $branchId): AuditLog {
            return AuditLog::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'auditable_type' => Company::class,
                'auditable_id' => 1,
                'event' => 'created',
                'before' => null,
                'after' => ['name' => 'X'],
                'actor_id' => null,
                'context' => null,
            ]);
        };

        $ownBranch = $makeLog($companyA->id, $branchA1->id);
        $ownCompanyOtherBranch = $makeLog($companyA->id, $branchA2->id);
        $ownCompanyNoBranch = $makeLog($companyA->id, null);
        $otherCompany = $makeLog($companyB->id, $branchB->id);
        $noCompany = $makeLog(null, null);

        $direksiA = User::factory()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA1->id,
        ]);
        $direksiA->assignRole('Direksi');
        $this->assertTrue($direksiA->hasPermissionTo('platform.audit.view'));

        $this->assertTrue($direksiA->can('view', $ownBranch));
        $this->assertTrue($direksiA->can('view', $ownCompanyNoBranch));
        $this->assertFalse($direksiA->can('view', $ownCompanyOtherBranch));
        $this->assertFalse($direksiA->can('view', $otherCompany));
        $this->assertFalse($direksiA->can('view', $noCompany));

        $direksiACompanyWide = User::factory()->create([
            'company_id' => $companyA->id,
            'branch_id' => null,
        ]);
        $direksiACompanyWide->assignRole('Direksi');

        $this->assertTrue($direksiACompanyWide->can('view', $ownCompanyOtherBranch));
        $this->assertFalse($direksiACompanyWide->can('view', $otherCompany));
        $this->assertFalse($direksiACompanyWide->can('view', $noCompany));

        // Aktor platform tanpa peran Direksi: isolasi membuktikan predikat
        // policy itu sendiri (Gate::before hanya meloloskan Direksi platform).
        $platformViewer = User::factory()->create([
            'company_id' => null,
            'branch_id' => null,
        ]);
        $platformViewer->givePermissionTo('platform.audit.view');

        $this->assertTrue($platformViewer->can('view', $ownBranch));
        $this->assertTrue($platformViewer->can('view', $otherCompany));
        $this->assertTrue($platformViewer->can('view', $noCompany));
    }

    public function test_audit_log_resource_list_is_scoped_to_actor_company_and_branch(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $branchA1 = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $makeLog = static function (?int $companyId, ?int $branchId): AuditLog {
            return AuditLog::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'auditable_type' => Company::class,
                'auditable_id' => 1,
                'event' => 'created',
                'before' => null,
                'after' => ['name' => 'X'],
                'actor_id' => null,
                'context' => null,
            ]);
        };

        $ownBranch = $makeLog($companyA->id, $branchA1->id);
        $ownCompanyNoBranch = $makeLog($companyA->id, null);
        $makeLog($companyA->id, $branchA2->id);
        $otherCompany = $makeLog($companyB->id, $branchB->id);
        $makeLog(null, null);

        $direksiA = User::factory()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA1->id,
        ]);
        $direksiA->assignRole('Direksi');

        // Dibuat sebelum actingAs mana pun: CompanyContext dari request
        // HTTP sebelumnya akan mengisi company_id viewer platform lewat
        // hook HasCompanyBranch bila dibuat setelah actingAs direksiA.
        $platformViewer = User::factory()->create([
            'company_id' => null,
            'branch_id' => null,
        ]);
        $platformViewer->givePermissionTo('platform.audit.view');

        $this->actingAs($direksiA);

        $scopedIds = AuditLogResource::getEloquentQuery()->pluck('id')->all();

        $this->assertEqualsCanonicalizing(
            [$ownBranch->id, $ownCompanyNoBranch->id],
            $scopedIds,
        );

        $this->actingAs($direksiA)->get('/admin/audit-logs')->assertOk();
        $this->actingAs($direksiA)->get('/admin/audit-logs/'.$ownBranch->id)->assertOk();

        // Halaman View menyelesaikan record lewat getEloquentQuery yang
        // ter-scope, sehingga record lintas-company tidak ditemukan (404);
        // penolakan pada level policy dibuktikan terpisah oleh
        // test_bound_company_user_cannot_view_other_company_audit_records.
        $this->actingAs($direksiA)->get('/admin/audit-logs/'.$otherCompany->id)->assertNotFound();

        $this->actingAs($platformViewer);

        $platformIds = AuditLogResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($ownBranch->id, $platformIds);
        $this->assertContains($otherCompany->id, $platformIds);
    }
}
