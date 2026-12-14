<?php

namespace Tests\Feature\Platform;

use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Filament\Resources\ShopDrawingResource;
use App\Domains\Engineering\Filament\Resources\TechnicalSpecificationResource;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Navigasi panel admin: grup domain berurutan persis dan label
 * keempat resource attachment berbeda satu sama lain.
 */
class PanelNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_admin_loads_and_navigation_groups_match_domain_order(): void
    {
        $actor = $this->platformDireksi();

        $this->actingAs($actor)->get('/admin')->assertOk();

        $labels = collect(Filament::getPanel('admin')->getNavigation())
            ->map(static fn (NavigationGroup $group): ?string => $group->getLabel() instanceof Htmlable
                ? $group->getLabel()->toHtml()
                : $group->getLabel())
            ->filter(static fn (?string $label): bool => $label !== null)
            ->values()
            ->all();

        $this->assertSame([
            'Platform & Sistem',
            'Master Data',
            'Proyek & Kontrak',
            'Engineering — RAB, Jadwal & Gambar',
            'Dokumen & Korespondensi',
            'Pengadaan & Gudang',
            'Lapangan & Progres',
            'Mutu, K3 & SDM',
            'Keuangan',
            'Laporan & Analisis',
        ], $labels);
    }

    public function test_attachment_resource_navigation_labels_are_distinct(): void
    {
        $labels = [
            DocumentAttachmentResource::getNavigationLabel(),
            DocumentRegisterResource::getNavigationLabel(),
            ShopDrawingResource::getNavigationLabel(),
            TechnicalSpecificationResource::getNavigationLabel(),
        ];
        $labels = array_map(static fn (string|Htmlable $label): string => $label instanceof Htmlable ? $label->toHtml() : $label, $labels);

        $this->assertSame(['Bukti Lampiran', 'Register Dokumen', 'Shop Drawing', 'Spesifikasi Teknis'], $labels);
        $this->assertCount(4, array_unique($labels));
        $this->assertSame('Bukti Lampiran', DocumentAttachmentResource::getModelLabel());
        $this->assertSame('Bukti Lampiran', DocumentAttachmentResource::getPluralModelLabel());
        $this->assertSame('Shop Drawing', ShopDrawingResource::getPluralModelLabel());
    }

    public function test_global_search_finds_project_in_actor_company_and_hides_other_company(): void
    {
        $companyA = Company::factory()->create(['code' => 'CRIA']);
        $companyB = Company::factory()->create(['code' => 'CRIB']);
        $actor = User::factory()->create(['company_id' => $companyA->id, 'branch_id' => null, 'is_active' => true]);
        $actor->assignRole('Direksi');
        $this->makeProject($companyA, $actor, 'CARI-A1', 'Proyek Cari A');
        $this->makeProject($companyB, $actor, 'CARI-B1', 'Proyek Cari B');

        $this->actingAs($actor);
        Filament::setCurrentPanel('admin');

        $found = ProjectResource::getGlobalSearchResults('CARI-A1')->map(static fn ($result): string => (string) $result->title)->all();
        $this->assertContains('Proyek Cari A', $found);

        $otherCompany = ProjectResource::getGlobalSearchResults('CARI-B1');
        $this->assertNotContains('Proyek Cari B', $otherCompany->map(static fn ($result): string => (string) $result->title)->all());
    }

    public function test_global_search_requires_view_permission_and_panel_search_is_enabled(): void
    {
        $permitted = $this->platformDireksi();
        $this->actingAs($permitted);
        Filament::setCurrentPanel('admin');
        $this->assertTrue(Filament::isGlobalSearchEnabled());
        $this->assertTrue(ProjectResource::canGloballySearch());

        $outsider = User::factory()->create(['company_id' => null, 'branch_id' => null, 'is_active' => true]);
        $outsider->assignRole('Pelaksanaan/Site');
        $this->actingAs($outsider);

        $this->assertFalse(ProjectResource::canGloballySearch());
    }

    public function test_shop_drawing_search_only_returns_shop_drawings_and_title_falls_back_to_register_number(): void
    {
        $company = Company::factory()->create(['code' => 'SHOP']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'is_active' => true]);
        $actor->assignRole('Direksi');
        $base = [
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'attachable_type' => Company::class, 'attachable_id' => $company->id,
            'uploaded_by' => $actor->id, 'status' => DocumentAttachment::STATUS_DRAFT,
        ];
        $shopDrawing = DocumentAttachment::factory()->create([
            ...$base, 'type' => 'shop_drawing', 'title' => null,
            'register_number' => 'REG-SHOP-001', 'original_name' => 'shop.pdf', 'revision_number' => 1,
        ]);
        DocumentAttachment::factory()->create([
            ...$base, 'type' => 'photo_before', 'title' => 'Foto Lain Cari',
            'register_number' => 'REG-OTHER-001', 'original_name' => 'foto.pdf', 'revision_number' => 1,
        ]);

        $this->actingAs($actor);
        Filament::setCurrentPanel('admin');

        $this->assertSame('REG-SHOP-001', ShopDrawingResource::getGlobalSearchResultTitle($shopDrawing));
        $found = ShopDrawingResource::getGlobalSearchResults('REG-SHOP-001')->map(static fn ($result): string => (string) $result->title)->all();
        $this->assertContains('REG-SHOP-001', $found);
        $this->assertEmpty(ShopDrawingResource::getGlobalSearchResults('Foto Lain Cari'));
    }

    private function makeProject(Company $company, User $actor, string $code, string $name): Project
    {
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => null]);

        return Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'code' => $code, 'name' => $name,
            'client_id' => $client->id, 'project_manager_id' => $actor->id,
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
    }

    private function platformDireksi(): User
    {
        $actor = User::factory()->create(['company_id' => null, 'branch_id' => null, 'is_active' => true]);
        $actor->assignRole('Direksi');

        return $actor;
    }
}
