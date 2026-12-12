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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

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
}
