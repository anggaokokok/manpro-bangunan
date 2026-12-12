<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentRegister;
use App\Domains\Documents\Filament\Resources\Pages\ViewDocumentRegister;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentRegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_list_hides_other_company_and_branch_documents(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $projectA = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);

        DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-A']);
        DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchB->id, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-B']);
        DocumentAttachment::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null, 'project_id' => $projectA->id, 'status' => 'Approved', 'register_number' => 'REG-X']);
        // Bukan dokumen proyek: tidak pernah masuk register.
        DocumentAttachment::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'project_id' => null, 'register_number' => 'REG-FREE']);

        $actorA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $actorA->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actorA);

        $numbers = DocumentRegisterResource::getEloquentQuery()->pluck('register_number')->all();
        $this->assertSame(['REG-A'], $numbers);
    }

    public function test_register_download_for_out_of_scope_attachment_is_forbidden(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create();
        $foreign = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $filePath = 'documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf';
        Storage::disk('s3')->put($filePath, 'isi');
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'file_path' => $filePath, 'status' => 'Approved',
        ]);
        $outsider = User::factory()->create(['company_id' => $foreign->id, 'branch_id' => null]);
        $outsider->givePermissionTo('documents.attachments.manage');
        $this->actingAs($outsider);

        $this->assertFalse($outsider->can('view', $attachment));

        // Record lintas-company tidak masuk query register sama
        // sekali, sehingga helper assertTableActionHidden tidak
        // dapat me-resolve record dari tabel
        // (ActionNotResolvableException) — barier yang operative
        // adalah record tak terlihat di list outsider, di atas
        // gerbang can('view') pada aksi download itu sendiri.
        Livewire::test(ListDocumentRegister::class)
            ->assertCanNotSeeTableRecords([$attachment]);
    }

    public function test_register_download_succeeds_for_in_scope_actor(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $filePath = 'documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174001.pdf';
        Storage::disk('s3')->put($filePath, 'isi register');
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'project_id' => $project->id,
            'file_path' => $filePath,
            'original_name' => 'bukti-register.pdf',
            'status' => 'Approved',
            'register_number' => 'REG-DOWNLOAD',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        $this->assertTrue($actor->can('view', $attachment));

        Livewire::test(ListDocumentRegister::class)
            ->assertTableActionVisible('download', $attachment)
            ->callTableAction('download', $attachment)
            ->assertFileDownloaded('bukti-register.pdf', 'isi register');
    }

    public function test_project_type_status_filters_find_specification_and_view_shows_approver(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $otherProject = Project::factory()->create(['company_id' => $company->id]);
        $approver = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'name' => 'Penyetuju Register',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');

        // Baris spesifikasi teknis (type yang diproduksi Task 4)
        // pada RabItem, sudah Approved dengan approver tercatat.
        $specification = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'project_id' => $project->id,
            'attachable_type' => RabItem::class,
            'attachable_id' => 123,
            'type' => 'technical_specification',
            'status' => 'Approved',
            'register_number' => 'REG-SPEC',
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);
        $otherProjectSpec = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $otherProject->id,
            'type' => 'technical_specification', 'status' => 'Approved', 'register_number' => 'REG-OTHER-PROJECT',
        ]);
        $otherType = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'type' => 'shop_drawing', 'status' => 'Approved', 'register_number' => 'REG-OTHER-TYPE',
        ]);
        $draftSpec = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'type' => 'technical_specification', 'status' => 'Draft', 'register_number' => 'REG-DRAFT',
        ]);

        $this->actingAs($actor);

        Livewire::test(ListDocumentRegister::class)
            ->filterTable('project', $project->id)
            ->filterTable('type', 'technical_specification')
            ->filterTable('status', 'Approved')
            ->assertCanSeeTableRecords([$specification])
            ->assertCanNotSeeTableRecords([$otherProjectSpec, $otherType, $draftSpec]);

        Livewire::test(ViewDocumentRegister::class, ['record' => $specification->id])
            ->assertSchemaStateSet(['approvedBy.name' => 'Penyetuju Register']);
    }

    public function test_created_at_date_range_filter_limits_register_records(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');

        $inRange = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'register_number' => 'REG-DATE-IN', 'created_at' => '2026-01-15 10:00:00',
        ]);
        $outOfRange = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'register_number' => 'REG-DATE-OUT', 'created_at' => '2026-02-15 10:00:00',
        ]);

        $this->actingAs($actor);

        Livewire::test(ListDocumentRegister::class)
            ->filterTable('created_at', ['from' => '2026-01-01', 'until' => '2026-01-31'])
            ->assertCanSeeTableRecords([$inRange])
            ->assertCanNotSeeTableRecords([$outOfRange]);
    }

    public function test_register_remains_readable_for_closed_project_documents(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_CLOSED,
        ]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $closedProject->id,
            'status' => 'Approved', 'register_number' => 'REG-CLOSED',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        // Penutupan Task 3 hanya menutup mutasi; baca riwayat
        // dokumen proyek Closed tetap lewat register.
        $this->assertTrue($actor->can('view', $attachment));
        $this->assertSame(
            ['REG-CLOSED'],
            DocumentRegisterResource::getEloquentQuery()->pluck('register_number')->all(),
        );

        Livewire::test(ListDocumentRegister::class)
            ->assertCanSeeTableRecords([$attachment]);
    }

    public function test_register_text_search_matches_title_and_original_name_fallback(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');

        $titled = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'title' => 'Gambar Struktur', 'original_name' => 'struktur.pdf', 'register_number' => 'REG-SEARCH-TITLE',
        ]);
        $untitled = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $project->id,
            'title' => null, 'original_name' => 'foto-lapangan-unik.pdf', 'register_number' => 'REG-SEARCH-FILE',
        ]);

        $this->actingAs($actor);

        // Kolom judul menampilkan original_name sebagai fallback
        // bila title kosong, dan pencarian teks mencakup kedua
        // kolom existing itu saja.
        Livewire::test(ListDocumentRegister::class)
            ->assertTableColumnStateSet('title', 'foto-lapangan-unik.pdf', $untitled)
            ->searchTable('Gambar Struktur')
            ->assertCanSeeTableRecords([$titled])
            ->assertCanNotSeeTableRecords([$untitled]);

        Livewire::test(ListDocumentRegister::class)
            ->searchTable('foto-lapangan-unik')
            ->assertCanSeeTableRecords([$untitled])
            ->assertCanNotSeeTableRecords([$titled]);
    }
}
