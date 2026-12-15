<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Batas pengujian Task 7 (Interfaces brief): tidak ada browser
 * automation — test fitur memverifikasi route ter-auth, isi
 * Blade (penanda IndexedDB, kunci file kontrak, registrasi SW),
 * manifest JSON valid, isi sw.js, dan kontrak payload yang
 * dibangun JavaScript halaman tangkap terhadap endpoint Task 6.
 * Perilaku IndexedDB/SW murni dibuktikan sebatas inspeksi aset
 * ter-serve + kontrak payload, bukan E2E browser.
 */
class FieldPwaCaptureTest extends TestCase
{
    use RefreshDatabase;

    public function test_capture_page_requires_auth_and_renders_offline_queue(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $guest = $this->get('/field/capture');
        $guest->assertRedirect();
        $this->assertStringContainsString('/admin/login', (string) $guest->headers->get('Location'));

        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee('manpro-field')          // nama basis IndexedDB
            ->assertSee('/sw.js')                // registrasi service worker
            // escape=false: needle berisi kutip HTML mentah;
            // assertSee default meng-escape needle menjadi
            // &quot; sehingga pin brief verbatim tak akan cocok.
            ->assertSee('capture="environment"', false) // input kamera foto
            ->assertSee($project->code)          // opsi proyek server-rendered
            ->assertDontSee($closedProject->code);
    }

    public function test_capture_page_has_field_friendly_labels_and_presentational_contracts(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            // ID lama tetap utuh
            ->assertSee('captureForm')
            ->assertSee('projectSelect')
            ->assertSee('reportDate')
            ->assertSee('weather')
            ->assertSee('workSummary')
            ->assertSee('obstacles')
            ->assertSee('instructions')
            ->assertSee('progressRows')
            ->assertSee('addProgress')
            ->assertSee('manpowerRows')
            ->assertSee('addManpower')
            ->assertSee('equipmentRows')
            ->assertSee('addEquipment')
            ->assertSee('saveOffline')
            ->assertSee('syncNow')
            ->assertSee('syncStatus')
            ->assertSee('queueList')
            ->assertSee('field-data')
            // Kelas/id presentasional baru
            ->assertSee('pwa-actions')
            ->assertSee('pwa-header')
            ->assertSee('pwaConnection')
            ->assertSee('pwaQueueSummary')
            ->assertSee('pwaClearForm')
            ->assertSee('pwa-status')
            // Teks manusiawi baru
            ->assertSee('Dicatat oleh:')
            ->assertSee('* Wajib diisi')
            ->assertSee('Simpan di HP')
            ->assertSee('Kirim ke kantor')
            ->assertSee('Hapus baris')
            ->assertSee('Laporan baru')
            ->assertSee('Belum ada laporan yang menunggu dikirim.')
            ->assertSee('Tidak ada sinyal. Laporan tetap tersimpan di HP.')
            ->assertSee('Pilih proyek dan isi tanggal laporan terlebih dahulu.')
            ->assertSee('Tersimpan di HP untuk')
            ->assertSee('Bukti volume (foto/PDF)')
            ->assertSee('Nama pekerja / subkontraktor')
            ->assertSee('window.confirm')
            // Atribut kontrak kamera/berkas
            ->assertSee('capture="environment"', false)
            ->assertSee('accept="image/*,.pdf"', false)
            ->assertSee('viewport-fit=cover')
            // Fungsi kritis lama tetap ada
            ->assertSee('syncPending')
            ->assertSee('buildFormData')
            ->assertSee('renderQueueFromDb')
            ->assertSee('collectItem')
            ->assertSee('isOwnItem')
            // Marker CSS/JS presentasional
            ->assertSee('min-height: 48px')
            ->assertSee(':focus-visible')
            ->assertSee('pwaUpdateConnection')
            ->assertSee('pwaClearForm');
    }

    public function test_pwa_manifest_and_service_worker_exist_with_safe_scope(): void
    {
        $manifest = json_decode(File::get(public_path('manifest.webmanifest')), true);
        $this->assertSame('/field/capture', $manifest['start_url']);
        $this->assertFileExists(public_path('field/icon-192.png'));
        $this->assertSame([192, 192], array_slice(getimagesize(public_path('field/icon-192.png')), 0, 2));

        $sw = File::get(public_path('sw.js'));
        $this->assertStringContainsString('/field-sync', $sw); // selalu network-only
        $this->assertStringContainsString('manpro-field-v1', $sw);
    }

    public function test_capture_page_only_offers_approved_revision_items_and_active_masters(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $approvedRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $approvedRevision->id,
            'code' => 'RABOK777',
        ]);
        $draftRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_DRAFT,
        ]);
        RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $draftRevision->id,
            'code' => 'RABDRAF7',
        ]);
        $supersededRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_SUPERSEDED,
        ]);
        RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $supersededRevision->id,
            'code' => 'RABSUPER',
        ]);

        Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'AktifBekerja', 'is_active' => true,
        ]);
        Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'NonaktifMati', 'is_active' => false,
        ]);
        // Proyek ber-branch tetap menawarkan master branch-null
        // (rumus existing: branch_id null atau sama dengan proyek).
        Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'NetralBekerja', 'is_active' => true,
        ])->forceFill(['branch_id' => null])->save();
        Equipment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'ExcavatorAktif', 'is_active' => true,
        ]);
        Equipment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'CraneMati', 'is_active' => false,
        ]);

        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee('RABOK777')
            ->assertDontSee('RABDRAF7')
            ->assertDontSee('RABSUPER')
            ->assertSee('AktifBekerja')
            ->assertSee('NetralBekerja')
            ->assertDontSee('NonaktifMati')
            ->assertSee('ExcavatorAktif')
            ->assertDontSee('CraneMati');
    }

    public function test_capture_page_hides_other_company_projects(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $foreignCompany = Company::factory()->create(['code' => 'FRN']);
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id, 'code' => 'SBY']);
        Project::factory()->create([
            'company_id' => $foreignCompany->id, 'branch_id' => $foreignBranch->id,
            'code' => 'PRJASING', 'status' => Project::STATUS_ACTIVE,
        ]);

        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee($project->code)
            ->assertDontSee('PRJASING');
    }

    public function test_capture_page_branch_null_project_only_offers_branch_null_masters(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'BKS']);
        Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null,
            'code' => 'PRJNB777', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo([
            'field.daily-reports.view', 'field.daily-reports.create',
            'field.progress-entries.view', 'field.progress-entries.create',
        ]);
        $this->useCompanyContext($actor);

        // Aturan usable kanonis: entitas branch_id null boleh;
        // selain itu wajib sama dengan branch proyek. Untuk
        // proyek branch-null, hanya master branch-null.
        // Hook creating HasCompanyBranch mengisi branch_id dari
        // konteks bila null; paksa null sesudah create agar
        // fixture benar-benar branch-null.
        Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'NetralCabangNull', 'is_active' => true,
        ])->forceFill(['branch_id' => null])->save();
        Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'JakartaCabangSaja', 'is_active' => true,
        ]);
        Equipment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'AlatNetralNull', 'is_active' => true,
        ])->forceFill(['branch_id' => null])->save();
        Equipment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $otherBranch->id,
            'name' => 'AlatBekasiSaja', 'is_active' => true,
        ]);
        Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'SubkonJakartaSaja', 'is_active' => true,
        ]);

        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee('PRJNB777')
            ->assertSee('NetralCabangNull')
            ->assertSee('AlatNetralNull')
            ->assertDontSee('JakartaCabangSaja')
            ->assertDontSee('AlatBekasiSaja')
            ->assertDontSee('SubkonJakartaSaja');
    }

    public function test_capture_page_hides_foreign_queue_items_but_retains_them_for_owner(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        // Ruling owner-guard fix round 1/5: TAHAN-TERSEMBUNYI,
        // bukan purge — item dicap pemilik sesi saat tangkap;
        // render/sync hanya menyaring isOwnItem (pemilik sesi
        // sekarang), item asing tetap di IndexedDB untuk
        // pemiliknya saat login kembali, dan hanya item
        // pending pemilik sendiri yang dikirim (konflik tidak
        // dikirim ulang otomatis). Harness HTTP hanya dapat
        // membuktikan penanda Blade/JS ini, bukan runtime
        // browser-nya.
        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee('owner_user_id')
            ->assertSee('owner_company_id')
            ->assertSee('isOwnItem')
            ->assertDontSee('purgeForeignItems')
            ->assertSee("'pending'", false);
    }

    public function test_capture_page_preserves_row_selection_and_blocks_partial_rows(): void
    {
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        // fillOptions mempertahankan nilai terpilih yang masih
        // ada di opsi; baris parsial (punya berkas/sebagian
        // field) divalidasi dengan pesan terlihat dan item
        // tidak disimpan — tidak ada filter senyap baris isi.
        $this->actingAs($actor)->get('/field/capture')
            ->assertOk()
            ->assertSee('previousValue')
            ->assertSee('Baris progres belum lengkap')
            ->assertSee('tidak disimpan');
    }

    public function test_service_worker_never_caches_admin_or_sync_and_purges_on_logout(): void
    {
        $sw = File::get(public_path('sw.js'));

        // Ruling K6: cache-first hanya shell /field/*; POST,
        // /field-sync/*, /admin/* selalu network-only; logout
        // Filament (POST /admin/logout) memicu purge cache.
        $this->assertStringContainsString('/admin/logout', $sw);
        $this->assertStringContainsString('caches.delete', $sw);
        $this->assertStringContainsString('/field/capture', $sw);
    }

    public function test_capture_payload_contract_matches_sync_endpoint(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $closedProject, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000',
        ]);
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $equipment = Equipment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        // Kunci persis yang dibangun FormData halaman tangkap
        // (items.{i}.progress_entries.{j}.files.{type}).
        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [[
                'client_uuid' => $reportUuid,
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
                'weather' => 'Cerah',
                'work_summary' => 'Galian selesai',
                'obstacles' => 'Hujan sore',
                'instructions' => 'Lanjut besok',
                'manpower_entries' => [[
                    'subcontractor_id' => $subcontractor->id,
                    'headcount' => 4,
                    'trade' => 'Tukang galian',
                    'notes' => null,
                ]],
                'equipment_entries' => [[
                    'equipment_id' => $equipment->id,
                    'operating_hours' => '6.50',
                    'notes' => null,
                ]],
                'progress_entries' => [[
                    'client_uuid' => $entryUuid,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => '10.0000',
                    // Kontrak aktual Task 6: measured_by FK int user
                    // (kosong = aktor); nama login hanya default tampilan.
                    'measured_by' => $actor->id,
                    'files' => [
                        'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf'),
                        'photo_before' => UploadedFile::fake()->image('before.jpg'),
                        'photo_during' => UploadedFile::fake()->image('during.jpg'),
                        'photo_after' => UploadedFile::fake()->image('after.jpg'),
                    ],
                ]],
            ]],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        $this->assertSame(1, DailyReport::query()->count());
    }

    /**
     * @return array{Company, Branch, Project, Project, User}
     */
    private function scenario(): array
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ001', 'status' => Project::STATUS_ACTIVE,
        ]);
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJCLO99', 'status' => Project::STATUS_CLOSED,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo([
            'field.daily-reports.view', 'field.daily-reports.create',
            'field.progress-entries.view', 'field.progress-entries.create',
        ]);

        return [$company, $branch, $project, $closedProject, $actor];
    }
}
