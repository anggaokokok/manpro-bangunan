<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransmittalAttachmentLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_rejects_line_whose_attachment_was_rejected(): void
    {
        // Transmittal Draft berisi attachment Submitted; attachment
        // dipaksa Rejected (forceFill) sebelum send ->
        // TRANSMITTAL_ATTACHMENT_NOT_USABLE dan status tetap Draft.
        // (Perilaku gerbang existing yang kini ditegakkan pada
        // instance TERKUNCI di dalam transaksi; pin struktur kunci
        // terpisah di bawah adalah pembeda RED sebelum implementasi.)
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => DocumentAttachment::STATUS_SUBMITTED, 'register_number' => 'REG-LOCK-1',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create([
            'project_id' => $project->id,
            'sender_name' => 'Kontraktor',
            'recipient_name' => 'Owner',
        ], $actor);
        $service->addLine($transmittal->id, $attachment->id, $actor);

        $attachment->forceFill(['status' => DocumentAttachment::STATUS_REJECTED])->saveQuietly();

        try {
            $service->send($transmittal->id, $actor);
            $this->fail('Send dengan attachment Rejected harus TRANSMITTAL_ATTACHMENT_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_NOT_USABLE', $e->getMessage());
        }

        $this->assertSame('Draft', $transmittal->fresh()->status);
        $this->assertNull($transmittal->fresh()->sent_at);
    }

    public function test_send_succeeds_with_submitted_attachment_on_locked_instance(): void
    {
        // Jalur otoritatif terkunci berhasil: attachment Submitted
        // lolos gerbang pada instance terkunci di dalam transaksi
        // dan transmittal menjadi Sent.
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => DocumentAttachment::STATUS_SUBMITTED, 'register_number' => 'REG-LOCK-OK',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create([
            'project_id' => $project->id,
            'sender_name' => 'Kontraktor',
            'recipient_name' => 'Owner',
            'attachment_ids' => [$attachment->id],
        ], $actor);

        $sent = $service->send($transmittal->id, $actor);

        $this->assertSame('Sent', $sent->status);
        $this->assertNotNull($transmittal->fresh()->sent_at);
    }

    public function test_transmittal_send_locks_attachments_after_header_in_id_order(): void
    {
        // Pin struktural urutan kunci (pola yang diizinkan untuk
        // sqlite): di send, kunci attachment muncul sesudah
        // lockTransmittal dan sebelum penulisan status Sent,
        // gerbang otoritatif menerima peta terkunci itu, dan helper
        // kuncinya mengurutkan id naik lalu lockForUpdate per id.
        $source = file_get_contents(base_path('app/Domains/Documents/Services/DocumentTransmittalService.php'));
        $this->assertIsString($source);

        $sendSegment = $this->sourceSegment($source, 'public function send(', 'public function confirmReceipt(');

        $lockHeaderPos = strpos($sendSegment, '$this->lockTransmittal(');
        $lockAttachmentsPos = strpos($sendSegment, '$this->lockLineAttachments(');
        $statusWritePos = strpos($sendSegment, '$locked->status = DocumentTransmittal::STATUS_SENT');

        $this->assertNotFalse($lockHeaderPos, 'send wajib mengunci header via lockTransmittal.');
        $this->assertNotFalse($lockAttachmentsPos, 'send wajib mengunci attachment baris via lockLineAttachments.');
        $this->assertNotFalse($statusWritePos, 'send wajib menulis status Sent.');
        $this->assertLessThan($lockAttachmentsPos, $lockHeaderPos, 'Kunci attachment wajib sesudah kunci header.');
        $this->assertLessThan($statusWritePos, $lockAttachmentsPos, 'Kunci attachment wajib sebelum penulisan status.');
        $this->assertMatchesRegularExpression(
            '/assertAllLinesGateUsable\(\$locked,\s*\$/',
            $sendSegment,
            'Gerbang otoritatif send wajib menerima peta attachment terkunci.',
        );

        $helperSegment = $this->sourceSegment(
            $source,
            'function lockLineAttachments(',
            'private function findTransmittal(',
        );
        $this->assertStringContainsString('sort($attachmentIds, SORT_NUMERIC)', $helperSegment);
        // Pola lockAttachment existing persis: tabel attachments
        // tidak memakai soft-delete, jadi tanpaGlobalScopes +
        // lockForUpdate + findOrFail (bukan whereNull deleted_at).
        $this->assertStringContainsString('withoutGlobalScopes()', $helperSegment);
        $this->assertStringContainsString('lockForUpdate()', $helperSegment);
        $this->assertStringContainsString('findOrFail($attachmentId)', $helperSegment);
    }

    private function sourceSegment(string $source, string $fromMarker, string $toMarker): string
    {
        $from = strpos($source, $fromMarker);
        $this->assertNotFalse($from, "Marker awal {$fromMarker} tidak ditemukan.");
        $to = strpos($source, $toMarker, $from);
        $this->assertNotFalse($to, "Marker akhir {$toMarker} tidak ditemukan.");

        return substr($source, $from, $to - $from);
    }
}
