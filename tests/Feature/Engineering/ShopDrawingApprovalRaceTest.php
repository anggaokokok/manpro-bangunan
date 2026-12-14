<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Race pengajuan shop drawing antar-lampiran untuk RabItem yang sama
 * (Task 8 Tahap 8): dua submit lampiran berbeda tidak boleh sama-sama
 * lahir selagi satu approval Pending berjalan.
 *
 * Batas bukti: harness sqlite satu koneksi tidak dapat membuktikan
 * race dua koneksi sejati. Bukti mekanismenya adalah pin struktural
 * pada test terakhir (transaksi submitForApproval mengunci baris
 * RabItem paling pertama lalu memeriksa ulang pending di dalam
 * transaksi yang sama — pada PostgreSQL kunci baris itu
 * menserialisasi submit konkuren kedua sampai submit pertama
 * commit), ditambah perilaku sekuensial yang di-pin di sini.
 */
class ShopDrawingApprovalRaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_second_shop_drawing_submission_while_pending_is_rejected(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);

        $first = $service->submitForApproval(
            (int) $item->id,
            UploadedFile::fake()->create('satu.pdf', 100, 'application/pdf'),
            $actor,
        );
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $first->status);
        $this->assertSame(1, $this->shopDrawingCountFor((int) $item->id));

        $this->assertDomainCode(
            fn () => $service->submitForApproval(
                (int) $item->id,
                UploadedFile::fake()->create('dua.pdf', 100, 'application/pdf'),
                $actor,
            ),
            'SHOP_DRAWING_ALREADY_PENDING',
        );

        // Tidak ada attachment/file kedua lahir dari percobaan kedua,
        // dan pengajuan pertama yang terbit tetap Submitted apa adanya.
        $this->assertSame(1, $this->shopDrawingCountFor((int) $item->id));
        $this->assertSame(1, count(Storage::disk('s3')->allFiles()));
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $first->fresh()->status);
    }

    public function test_submit_for_approval_locks_rab_item_before_pending_recheck_inside_transaction(): void
    {
        // Pin struktural urutan kunci: di dalam satu DB::transaction,
        // baris RabItem dikunci lebih dulu, pending diperiksa ulang
        // sesudah kunci itu, dan attach berjalan sesudah keduanya.
        $source = file_get_contents(base_path('app/Domains/Engineering/Services/ShopDrawingService.php'));
        $this->assertNotFalse($source);

        $methodStart = strpos($source, 'function submitForApproval');
        $methodEnd = strpos($source, 'function gateAllowsWork');
        $this->assertNotFalse($methodStart);
        $this->assertNotFalse($methodEnd);
        $method = substr($source, $methodStart, $methodEnd - $methodStart);

        $transaction = strpos($method, 'DB::transaction');
        $lockCall = strpos($method, '$this->lockRabItemForSubmission');
        $attachCall = strpos($method, '$this->attachmentService->attach(');
        $fastFailCheck = strpos($method, 'hasPendingShopDrawingApproval');
        $recheck = strrpos($method, 'hasPendingShopDrawingApproval');

        $this->assertNotFalse($transaction, 'submitForApproval wajib membungkus langkah sesudah storeFile dalam satu transaksi.');
        $this->assertNotFalse($lockCall, 'Transaksi wajib mengunci baris RabItem lewat lockRabItemForSubmission.');
        $this->assertNotFalse($attachCall);
        $this->assertNotFalse($fastFailCheck);
        $this->assertNotFalse($recheck);
        $this->assertGreaterThan($transaction, $lockCall, 'Kunci RabItem wajib berada di dalam transaksi.');
        $this->assertGreaterThan($lockCall, $recheck, 'Recheck pending wajib berjalan sesudah kunci RabItem.');
        $this->assertGreaterThan($recheck, $attachCall, 'Attach wajib berjalan sesudah recheck pending di dalam transaksi.');

        $helperPosition = strpos($source, 'function lockRabItemForSubmission');
        $this->assertNotFalse($helperPosition);
        $helperBody = substr($source, $helperPosition, 500);
        $this->assertStringContainsString('lockForUpdate()', $helperBody);
        $this->assertStringContainsString('RabItem::query()', $helperBody);
        $this->assertStringContainsString('withoutGlobalScopes()', $helperBody);
    }

    /**
     * Item berflag pada revisi Approved lewat RabRevisionService
     * nyata (pola ShopDrawingTest::flaggedItemOnApprovedRevision).
     *
     * @return array{RabItem, User}
     */
    private function flaggedItemOnApprovedRevision(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = $this->userWithRole('Engineering', $company->id, $branch->id);
        $pm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $direksi = $this->userWithRole('Direksi', $company->id, null);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft((int) $project->id, 'RAB shop drawing race', $actor);
        $item = $rab->addItem((int) $revision->id, [
            'code' => 'SD-1', 'name' => 'Item berflag shop drawing', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'requires_shop_drawing' => true,
        ], $actor);

        $request = $rab->submitForApproval((int) $revision->id, $actor);
        app(ApprovalService::class)->approve((int) $request->id, (int) $pm->id);
        app(ApprovalService::class)->approve((int) $request->id, (int) $direksi->id, 'disetujui');
        $this->assertSame(RabRevision::STATUS_APPROVED, $revision->fresh()->status);

        return [$item->fresh(), $actor];
    }

    private function shopDrawingCountFor(int $rabItemId): int
    {
        return DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $rabItemId)
            ->where('type', 'shop_drawing')
            ->count();
    }

    private function userWithRole(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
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
}
