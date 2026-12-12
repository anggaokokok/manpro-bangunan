<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Filament\Resources\Pages\CreateRabItem;
use App\Domains\Engineering\Filament\Resources\Pages\CreateRabRevision;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\AhspLine;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Master\Models\WorkItemCategory;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RabRevisionTest extends TestCase
{
    use RefreshDatabase;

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
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_UNIT_OUT_OF_SCOPE', $e->getMessage());
        }

        $approved = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('RAB_REVISION_NOT_DRAFT');
        $service->addItem($approved->id, [
            'code' => 'Y', 'name' => 'Y', 'unit_id' => $foreignUnit->id, 'company_id' => $company->id,
            'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
        ], $actor);
    }

    public function test_remove_item_makes_remaining_item_weight_100(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB hapus item', $actor);
        $a = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $b = $service->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        $service->removeItem($b->id, $actor);

        $this->assertSame('100.0000', bcadd($a->fresh()->weight_percent, '0', 4));
        $this->assertSame(1, RabItem::query()->where('rab_revision_id', $revision->id)->count());
        $this->assertSame('1000000.00', $revision->fresh()->totalAmount());
    }

    public function test_remove_item_writes_one_deleted_audit_row_with_actor(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB audit hapus', $actor);
        $item = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
        ], $actor);

        $service->removeItem($item->id, $actor);

        $deletedRows = AuditLog::query()
            ->where('auditable_type', RabItem::class)
            ->where('auditable_id', $item->id)
            ->where('event', 'deleted')
            ->get();
        $this->assertCount(1, $deletedRows);
        $this->assertSame((int) $actor->id, (int) $deletedRows->first()->actor_id);
        $this->assertSame((int) $company->id, (int) $deletedRows->first()->company_id);
    }

    public function test_update_item_partial_volume_recalculates_weights(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB ubah item', $actor);
        $a = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $b = $service->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        $service->updateItem($b->id, ['volume' => '6.0000'], $actor);

        $this->assertSame('50.0000', bcadd($a->fresh()->weight_percent, '0', 4));
        $this->assertSame('50.0000', bcadd($b->fresh()->weight_percent, '0', 4));
    }

    public function test_zero_total_keeps_all_weights_at_zero(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB nol', $actor);
        $item = $service->addItem($revision->id, [
            'code' => 'Z', 'name' => 'Nol', 'unit_id' => $unit->id,
            'volume' => '0.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        $this->assertSame('0.0000', bcadd($item->fresh()->weight_percent, '0', 4));
        $this->assertSame('0.00', $revision->fresh()->totalAmount());
    }

    public function test_currency_mismatch_is_rejected_on_manual_and_template_paths(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $workItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id,
            'currency_code' => 'USD',
        ]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB mata uang', $actor);

        try {
            $service->addItem($revision->id, [
                'code' => 'M', 'name' => 'Manual', 'unit_id' => $unit->id,
                'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'USD',
            ], $actor);
            $this->fail('Currency manual yang berbeda dari proyek harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_CURRENCY_MISMATCH', $e->getMessage());
        }

        try {
            $service->addItemFromWorkItem($revision->id, $workItem->id, [
                'code' => 'T', 'volume' => '1.0000',
            ], $actor);
            $this->fail('Currency template yang berbeda dari proyek harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_CURRENCY_MISMATCH', $e->getMessage());
        }

        $this->assertSame(0, RabItem::query()->count());
    }

    public function test_archived_or_inactive_unit_and_work_item_are_rejected_for_new_items(): void
    {
        $company = Company::factory()->create();
        $trashedUnit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'ltr']);
        $trashedUnit->delete();
        $inactiveUnit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'gal', 'is_active' => false]);
        $activeUnit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm2']);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $inactiveWorkItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $activeUnit->id, 'category_id' => $category->id, 'is_active' => false,
        ]);
        $trashedWorkItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $activeUnit->id, 'category_id' => $category->id,
        ]);
        $trashedWorkItem->delete();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB arsip', $actor);

        foreach ([$trashedUnit->id, $inactiveUnit->id] as $index => $unitId) {
            try {
                $service->addItem($revision->id, [
                    'code' => 'U'.$index, 'name' => 'Unit arsip', 'unit_id' => $unitId,
                    'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
                ], $actor);
                $this->fail('Unit terarsip/nonaktif harus ditolak untuk item baru.');
            } catch (DomainException $e) {
                $this->assertSame('RAB_ITEM_UNIT_OUT_OF_SCOPE', $e->getMessage());
            }
        }

        foreach ([$inactiveWorkItem->id, $trashedWorkItem->id] as $index => $workItemId) {
            try {
                $service->addItemFromWorkItem($revision->id, $workItemId, [
                    'code' => 'W'.$index, 'volume' => '1.0000',
                ], $actor);
                $this->fail('Template terarsip/nonaktif harus ditolak untuk item baru.');
            } catch (DomainException $e) {
                $this->assertSame('RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE', $e->getMessage());
            }
        }

        $this->assertSame(0, RabItem::query()->count());
    }

    public function test_create_draft_with_contract_of_other_project_is_rejected_without_persisting(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $foreignContract = Contract::factory()->create([
            'company_id' => $company->id, 'project_id' => $otherProject->id,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(RabRevisionService::class)->createDraft($project->id, 'RAB kontrak salah', $actor, $foreignContract->id);
            $this->fail('Kontrak milik proyek lain harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_CONTRACT_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame(0, RabRevision::query()->count());
    }

    public function test_copy_draft_from_approved_copies_items_and_non_approved_source_is_rejected(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $source = $service->createDraft($project->id, 'RAB sumber', $actor);
        $service->addItem($source->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'requires_lab_test' => true,
        ], $actor);
        $service->addItem($source->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        try {
            $service->copyDraftFrom($source->id, $actor);
            $this->fail('Salinan dari revisi Draft harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
        }

        $source->update(['status' => RabRevision::STATUS_APPROVED]);
        $copy = $service->copyDraftFrom($source->id, $actor, 'RAB salinan');

        $this->assertSame(RabRevision::STATUS_DRAFT, $copy->status);
        $this->assertSame(2, $copy->revision_number);
        $this->assertSame('RAB salinan', $copy->title);
        $this->assertSame(2, $copy->items()->count());
        $this->assertSame('1000000.00', $copy->fresh()->totalAmount());
        $copiedA = $copy->items()->where('code', 'A')->firstOrFail();
        $this->assertSame('60.0000', bcadd($copiedA->weight_percent, '0', 4));
        $this->assertTrue((bool) $copiedA->requires_lab_test);
    }

    public function test_actor_from_other_company_cannot_add_item(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $outsider = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB scope aktor', $actor);

        $this->expectException(AuthorizationException::class);
        $service->addItem($revision->id, [
            'code' => 'O', 'name' => 'Outsider', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
        ], $outsider);
    }

    public function test_recalculate_weights_by_outsider_company_actor_is_rejected_and_weights_unchanged(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $outsider = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB recalc scope', $actor);
        $a = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $b = $service->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        // Rusak bobot tersimpan lewat query builder (setup): bila
        // recalc outsider sempat menulis, nilai ini akan berubah.
        RabItem::query()->whereKey($a->id)->update(['weight_percent' => '11.0000']);

        try {
            $service->recalculateWeights($revision->id, $outsider);
            $this->fail('Recalculate oleh aktor lintas-company harus ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame('11.0000', bcadd($a->fresh()->weight_percent, '0', 4));
            $this->assertSame('40.0000', bcadd($b->fresh()->weight_percent, '0', 4));
        }
    }

    public function test_recalculate_weights_by_in_scope_actor_recomputes_stored_weights(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB recalc aktor', $actor);
        $a = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $b = $service->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        RabItem::query()->whereKey($a->id)->update(['weight_percent' => '11.0000']);
        RabItem::query()->whereKey($b->id)->update(['weight_percent' => '22.0000']);

        $recalculated = $service->recalculateWeights($revision->id, $actor);

        $this->assertSame($revision->id, $recalculated->id);
        $this->assertSame('60.0000', bcadd($a->fresh()->weight_percent, '0', 4));
        $this->assertSame('40.0000', bcadd($b->fresh()->weight_percent, '0', 4));
    }

    public function test_closed_project_rejects_rab_revision_mutations_and_nothing_changes(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $workItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id,
            'currency_code' => 'IDR',
        ]);
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB sebelum tutup', $actor);
        $item = $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $approvedSource = $service->createDraft($project->id, 'RAB sumber salinan', $actor);
        $approvedSource->update(['status' => RabRevision::STATUS_APPROVED]);

        $project->update(['status' => Project::STATUS_CLOSED]);

        $mutations = [
            'createDraft' => fn (): mixed => $service->createDraft($project->id, 'RAB baru di proyek tutup', $actor),
            'copyDraftFrom' => fn (): mixed => $service->copyDraftFrom($approvedSource->id, $actor),
            'addItem' => fn (): mixed => $service->addItem($revision->id, [
                'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
                'volume' => '1.0000', 'unit_price' => '10.00', 'currency_code' => 'IDR',
            ], $actor),
            'addItemFromWorkItem' => fn (): mixed => $service->addItemFromWorkItem($revision->id, $workItem->id, [
                'code' => 'T', 'volume' => '1.0000',
            ], $actor),
            'updateItem' => fn (): mixed => $service->updateItem($item->id, ['volume' => '9.0000'], $actor),
            'removeItem' => fn (): mixed => $service->removeItem($item->id, $actor),
            'recalculateWeights' => fn (): mixed => $service->recalculateWeights($revision->id, $actor),
            'submitForApproval' => fn (): mixed => $service->submitForApproval($revision->id, $actor),
        ];

        foreach ($mutations as $label => $mutation) {
            try {
                $mutation();
                $this->fail("Mutasi {$label} pada proyek Closed harus ditolak.");
            } catch (DomainException $e) {
                $this->assertSame('PROJECT_CLOSED', $e->getMessage(), $label);
            }
        }

        $this->assertSame(2, RabRevision::query()->count());
        $this->assertSame(1, RabItem::query()->where('rab_revision_id', $revision->id)->count());
        $this->assertSame('6.0000', bcadd($item->fresh()->volume, '0', 4));
        $this->assertSame('100.0000', bcadd($item->fresh()->weight_percent, '0', 4));
        $this->assertSame(RabRevision::STATUS_DRAFT, $revision->fresh()->status);
    }

    public function test_filament_create_rab_revision_submit_persists_draft_number_one(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['engineering.rab-revisions.view', 'engineering.rab-revisions.create']);
        $this->actingAs($actor);
        $this->get('/admin/rab-revisions/create')->assertOk();

        Livewire::test(CreateRabRevision::class)
            ->fillForm([
                'project_id' => $project->id,
                'title' => 'RAB awal',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('rab_revisions', [
            'company_id' => $company->id,
            'project_id' => $project->id,
            'revision_number' => 1,
            'title' => 'RAB awal',
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $this->assertSame(1, RabRevision::query()->count());
    }

    public function test_filament_create_rab_item_from_template_without_unit_price_uses_ahsp_price(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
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
        $revision = app(RabRevisionService::class)->createDraft($project->id, 'RAB form', $actor);
        $actor->givePermissionTo(['engineering.rab-items.view', 'engineering.rab-items.create']);
        $this->actingAs($actor);
        $this->get('/admin/rab-items/create')->assertOk();

        Livewire::test(CreateRabItem::class)
            ->fillForm([
                'rab_revision_id' => $revision->id,
                'work_item_id' => $workItem->id,
                'code' => 'A.1',
                'volume' => '10.0000',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('rab_items', [
            'rab_revision_id' => $revision->id,
            'work_item_id' => $workItem->id,
            'code' => 'A.1',
            'unit_price' => '100000.00',
            'currency_code' => 'IDR',
        ]);
        $this->assertSame('1000000.00', RabItem::query()->firstOrFail()->computedAmount());
    }
}
