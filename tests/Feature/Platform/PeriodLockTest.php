<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Filament\Resources\Pages\CreateProjectPeriod;
use App\Domains\Platform\Periods\Filament\Resources\Pages\EditProjectPeriod;
use App\Domains\Platform\Periods\Filament\Resources\Pages\ListProjectPeriods;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PeriodLockTest extends TestCase
{
    use RefreshDatabase;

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

        // Ruling T6: double-lock WAJIB mengassert exception PERIOD_ALREADY_CLOSED,
        // bukan sekadar status yang berubah setelah lock pertama.
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 5, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        $service->lock($period->id, $actor->id);

        $this->assertSame('Closed', $period->refresh()->status);
        $this->assertNotNull($period->locked_at);
        $this->assertSame($actor->id, (int) $period->locked_by);

        try {
            $service->lock($period->id, $actor->id);
            $this->fail('lock() kedua pada periode yang sudah Closed harus melempar DomainException.');
        } catch (\DomainException $e) {
            $this->assertSame('PERIOD_ALREADY_CLOSED', $e->getMessage());
        }
    }

    public function test_ensure_open_returns_open_period_and_is_open_mirrors_status(): void
    {
        $company = Company::factory()->create();
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 2, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(PeriodLockService::class);

        $this->assertSame($period->id, $service->ensureOpen($company->id, null, null, new \DateTimeImmutable('2026-02-10'))->id);
        $this->assertTrue($service->isOpen($company->id, null, null, new \DateTimeImmutable('2026-02-10')));
        $this->assertFalse($service->isOpen($company->id, null, null, new \DateTimeImmutable('2026-03-10')));

        $service->lock($period->id, $actor->id);

        $this->assertFalse($service->isOpen($company->id, null, null, new \DateTimeImmutable('2026-02-10')));
    }

    public function test_scope_keys_use_string_id_with_all_sentinel_and_match_exactly(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $service = app(PeriodLockService::class);

        $companyLevel = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);
        $branchLevel = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => null,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);

        // Task 6 (beda dari Task 5): branch_key/project_key memakai (string) id
        // dengan sentinel ALL untuk level company.
        $this->assertSame('ALL', $companyLevel->branch_key);
        $this->assertSame('ALL', $companyLevel->project_key);
        $this->assertSame((string) $branch->id, $branchLevel->branch_key);

        $at = new \DateTimeImmutable('2026-01-20');
        $this->assertSame($companyLevel->id, $service->ensureOpen($company->id, null, null, $at)->id);
        $this->assertSame($branchLevel->id, $service->ensureOpen($company->id, $branch->id, null, $at)->id);
    }

    public function test_duplicate_company_level_period_is_rejected_by_unique_scope_keys(): void
    {
        $company = Company::factory()->create();

        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);

        $this->expectException(QueryException::class);

        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);
    }

    public function test_lock_writes_exactly_one_period_locked_audit_row(): void
    {
        $company = Company::factory()->create();
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 6, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        app(PeriodLockService::class)->lock($period->id, $actor->id);

        $rows = AuditLog::query()
            ->where('auditable_type', ProjectPeriod::class)
            ->where('auditable_id', $period->id);

        $locked = (clone $rows)->where('event', 'period_locked')->firstOrFail();
        $this->assertSame(1, (clone $rows)->where('event', 'period_locked')->count());
        // Prinsip satu baris audit per perubahan bisnis: observer generik
        // tidak menulis baris updated kedua untuk transisi yang sama.
        $this->assertSame(0, (clone $rows)->where('event', 'updated')->count());
        $this->assertSame($actor->id, $locked->actor_id);
        $this->assertSame($company->id, (int) $locked->company_id);
        $this->assertSame('Open', $locked->before['status']);
        $this->assertSame('Closed', $locked->after['status']);
        $this->assertSame($actor->id, (int) $locked->after['locked_by']);
    }

    public function test_filament_edit_form_cannot_change_status_or_lock_fields(): void
    {
        // Ruling T6: status dan locked_* read-only di resource — tidak ada
        // jalur unlock lewat UI; penutupan hanya lewat service/aksi lock.
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 7, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->assignRole('Direksi');
        $this->actingAs($actor);

        Livewire::test(EditProjectPeriod::class, ['record' => $period->getRouteKey()])
            ->fillForm([
                'status' => 'Closed',
                'locked_at' => '2026-07-31 00:00:00',
                'locked_by' => $actor->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $period->refresh();
        $this->assertSame('Open', $period->status);
        $this->assertNull($period->locked_at);
        $this->assertNull($period->locked_by);
    }

    public function test_filament_lock_action_locks_period_for_actor_with_lock_permission(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 8, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->assignRole('Direksi');
        $this->actingAs($actor);

        Livewire::test(ListProjectPeriods::class)
            ->assertTableActionVisible('lock', $period)
            ->callTableAction('lock', $period);

        $period->refresh();
        $this->assertSame('Closed', $period->status);
        $this->assertSame($actor->id, (int) $period->locked_by);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ProjectPeriod::class,
            'auditable_id' => $period->id,
            'event' => 'period_locked',
            'actor_id' => $actor->id,
        ]);
    }

    public function test_bound_actor_create_forces_own_company_and_period_starts_open(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $actor = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => null]);
        $actor->assignRole('Direksi');
        $this->actingAs($actor);

        // Submit company lain ditolak validasi opsi relationship yang
        // ter-scope ke company aktor; tidak ada baris tercipta.
        Livewire::test(CreateProjectPeriod::class)
            ->fillForm([
                'company_id' => $companyB->id,
                'branch_id' => null,
                'project_id' => null,
                'year' => 2026,
                'month' => 10,
                'status' => 'Closed',
            ])
            ->call('create')
            ->assertHasFormErrors(['company_id']);

        $this->assertDatabaseMissing('project_periods', ['company_id' => $companyB->id]);

        // Create yang sah untuk company sendiri selalu mulai Open:
        // status read-only tidak terdehidrasi dari form.
        Livewire::test(CreateProjectPeriod::class)
            ->fillForm([
                'company_id' => $companyA->id,
                'branch_id' => null,
                'project_id' => null,
                'year' => 2026,
                'month' => 10,
                'status' => 'Closed',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('project_periods', [
            'company_id' => $companyA->id,
            'branch_key' => 'ALL',
            'project_key' => 'ALL',
            'year' => 2026,
            'month' => 10,
            'status' => 'Open',
        ]);
    }

    public function test_filament_lock_action_is_hidden_without_lock_permission(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 9, 'status' => 'Open',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('platform.periods.manage');
        $this->actingAs($actor);

        Livewire::test(ListProjectPeriods::class)
            ->assertTableActionHidden('lock', $period);

        $this->assertSame('Open', $period->refresh()->status);
    }
}
