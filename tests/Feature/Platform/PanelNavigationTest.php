<?php

namespace Tests\Feature\Platform;

use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use App\Domains\Engineering\Filament\Resources\ShopDrawingResource;
use App\Domains\Engineering\Filament\Resources\TechnicalSpecificationResource;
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

    private function platformDireksi(): User
    {
        $actor = User::factory()->create(['company_id' => null, 'branch_id' => null, 'is_active' => true]);
        $actor->assignRole('Direksi');

        return $actor;
    }
}
