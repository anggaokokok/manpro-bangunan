<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentTransmittal;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentTransmittals;
use App\Domains\Documents\Filament\Resources\Pages\ViewDocumentTransmittal;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentTransmittalTest extends TestCase
{
    use RefreshDatabase;

    public function test_transmittal_create_validation_failure_does_not_burn_number(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        try {
            $service->create(['project_id' => $project->id, 'sender_name' => '  ', 'recipient_name' => 'Owner'], $actor);
            $this->fail('Pengirim kosong harus ValidationException sebelum nomor dialokasikan.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sender_name', $e->errors());
        }
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'TRANSMITTAL')->count());

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'PT Kontraktor', 'recipient_name' => 'Owner'], $actor);
        $this->assertSame('KNS-JKT-PRJ001-TRANSMITTAL-2026-000001', $transmittal->number);
        $this->assertSame('Draft', $transmittal->status);
    }

    public function test_transmittal_send_and_confirm_receipt_lifecycle(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved', 'register_number' => 'REG-1',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);

        // Belum ada baris: send ditolak.
        try {
            $service->send($transmittal->id, $actor);
            $this->fail('Send tanpa baris harus TRANSMITTAL_NO_LINES.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_NO_LINES', $e->getMessage());
        }

        $line = $service->addLine($transmittal->id, $attachment->id, $actor);
        $this->assertSame($attachment->id, $line->attachment->id);
        $service->send($transmittal->id, $actor);
        $this->assertSame('Sent', $transmittal->fresh()->status);
        $this->assertNotNull($transmittal->fresh()->sent_at);

        // Baris beku sesudah terkirim.
        try {
            $service->addLine($transmittal->id, $attachment->id, $actor);
            $this->fail('Tambah baris sesudah Sent harus TRANSMITTAL_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_NOT_DRAFT', $e->getMessage());
        }
    }

    public function test_confirm_receipt_records_receiver_and_rejects_second_confirmation(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $sender = User::factory()->create(['company_id' => $company->id]);
        $receiver = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved', 'register_number' => 'REG-1',
        ]);
        $this->useCompanyContext($sender);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $sender);
        $service->addLine($transmittal->id, $attachment->id, $sender);
        $service->send($transmittal->id, $sender);

        $service->confirmReceipt($transmittal->id, $receiver);

        $fresh = $transmittal->fresh();
        $this->assertSame('Received', $fresh->status);
        $this->assertSame($receiver->id, $fresh->received_by);
        $this->assertNotNull($fresh->received_at);
        $this->assertSame($receiver->id, $fresh->receiver->id);

        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'received')
            ->count());
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'sent')
            ->count());

        try {
            $service->confirmReceipt($transmittal->id, $receiver);
            $this->fail('Konfirmasi kedua harus TRANSMITTAL_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_INVALID_TRANSITION', $e->getMessage());
        }
    }

    public function test_transmittal_line_cross_project_attachment_is_rejected(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ002']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);

        $crossProject = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $otherProject->id, 'status' => 'Approved',
        ]);

        try {
            $service->addLine($transmittal->id, $crossProject->id, $actor);
            $this->fail('Attachment proyek lain harus TRANSMITTAL_ATTACHMENT_CROSS_PROJECT.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_CROSS_PROJECT', $e->getMessage());
        }

        $foreign = DocumentAttachment::factory()->create([
            'company_id' => $foreignCompany->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);

        try {
            $service->addLine($transmittal->id, $foreign->id, $actor);
            $this->fail('Attachment company lain harus TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE', $e->getMessage());
        }

        $own = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);
        $service->addLine($transmittal->id, $own->id, $actor);

        try {
            $service->addLine($transmittal->id, $own->id, $actor);
            $this->fail('Attachment yang sama dua kali harus TRANSMITTAL_ATTACHMENT_DUPLICATE.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_DUPLICATE', $e->getMessage());
        }
    }

    public function test_closed_project_rejects_transmittal_create_and_send(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'code' => 'PRJ001', 'status' => Project::STATUS_CLOSED,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        try {
            $service->create(['project_id' => $closedProject->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'TRANSMITTAL')->count());

        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ002']);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);
        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);
        $service->addLine($transmittal->id, $attachment->id, $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        try {
            $service->send($transmittal->id, $actor);
            $this->fail('Send pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame('Draft', $transmittal->fresh()->status);
        $this->assertNull($transmittal->fresh()->sent_at);
    }

    public function test_remove_line_then_readding_same_attachment_succeeds(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);
        $line = $service->addLine($transmittal->id, $attachment->id, $actor);
        $service->removeLine($line->id, $actor);

        $this->assertSame(0, $transmittal->fresh()->lines()->count());

        $readded = $service->addLine($transmittal->id, $attachment->id, $actor);
        $this->assertSame($attachment->id, $readded->attachment->id);
        $this->assertSame(1, $transmittal->fresh()->lines()->count());
    }

    public function test_add_line_with_missing_attachment_throws_model_not_found(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);

        $this->expectException(ModelNotFoundException::class);
        $service->addLine($transmittal->id, 999999, $actor);
    }

    public function test_filament_create_transmittal_persists_draft_with_number_and_line(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['documents.transmittals.view', 'documents.transmittals.create', 'documents.transmittals.update']);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => 'Approved', 'register_number' => 'REG-UI-1',
        ]);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/document-transmittals/create')->assertOk();

        Livewire::test(CreateDocumentTransmittal::class)
            ->fillForm([
                'project_id' => $project->id,
                'sender_name' => 'PT Kontraktor',
                'recipient_name' => 'Owner',
                'attachment_ids' => [[
                    'attachment_id' => $attachment->id,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('document_transmittals', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'number' => 'KNS-JKT-PRJ001-TRANSMITTAL-2026-000001',
            'sender_name' => 'PT Kontraktor',
            'recipient_name' => 'Owner',
            'status' => 'Draft',
        ]);
        $this->assertDatabaseHas('document_transmittal_lines', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'document_attachment_id' => $attachment->id,
        ]);
    }

    public function test_filament_table_actions_send_and_confirm_receipt_and_view_shows_lines(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['documents.transmittals.view', 'documents.transmittals.create', 'documents.transmittals.update']);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => 'Approved', 'register_number' => 'REG-TABLE-1',
        ]);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create([
            'project_id' => $project->id,
            'sender_name' => 'Kontraktor',
            'recipient_name' => 'Owner',
            'attachment_ids' => [$attachment->id],
        ], $actor);

        Livewire::test(ViewDocumentTransmittal::class, ['record' => $transmittal->id])
            ->assertOk()
            ->assertSee($transmittal->number)
            ->assertSee('REG-TABLE-1');

        Livewire::test(ListDocumentTransmittals::class)
            ->assertTableActionVisible('send', $transmittal)
            ->callTableAction('send', $transmittal);

        $this->assertSame('Sent', $transmittal->fresh()->status);

        Livewire::test(ListDocumentTransmittals::class)
            ->assertTableActionVisible('confirm_receipt', $transmittal)
            ->callTableAction('confirm_receipt', $transmittal);

        $fresh = $transmittal->fresh();
        $this->assertSame('Received', $fresh->status);
        $this->assertSame($actor->id, $fresh->received_by);
    }

    public function test_filament_view_header_actions_add_and_remove_line_on_draft(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['documents.transmittals.view', 'documents.transmittals.create', 'documents.transmittals.update']);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => 'Approved', 'register_number' => 'REG-VIEW-1',
        ]);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $transmittal = app(DocumentTransmittalService::class)->create([
            'project_id' => $project->id,
            'sender_name' => 'Kontraktor',
            'recipient_name' => 'Owner',
        ], $actor);

        Livewire::test(ViewDocumentTransmittal::class, ['record' => $transmittal->id])
            ->assertActionVisible('add_line')
            ->callAction('add_line', data: ['attachment_id' => $attachment->id]);

        $this->assertSame(1, $transmittal->fresh()->lines()->count());
        $line = $transmittal->fresh()->lines()->sole();

        Livewire::test(ViewDocumentTransmittal::class, ['record' => $transmittal->id])
            ->assertActionVisible('remove_line')
            ->callAction('remove_line', data: ['line_id' => $line->id]);

        $this->assertSame(0, $transmittal->fresh()->lines()->count());
    }

    public function test_second_send_confirm_and_late_line_mutations_are_rejected_preserving_first_writer(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $sender = User::factory()->create(['company_id' => $company->id]);
        $receiver = User::factory()->create(['company_id' => $company->id]);
        $secondReceiver = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);
        $this->useCompanyContext($sender);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $sender);
        $line = $service->addLine($transmittal->id, $attachment->id, $sender);
        $service->send($transmittal->id, $sender);
        $sentAt = $transmittal->fresh()->sent_at;

        // Send kedua ditolak; sent_at penulis pertama utuh.
        try {
            $service->send($transmittal->id, $sender);
            $this->fail('Send kedua harus TRANSMITTAL_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_INVALID_TRANSITION', $e->getMessage());
        }
        $this->assertSame($sentAt->toDateTimeString(), $transmittal->fresh()->sent_at->toDateTimeString());

        // Mutasi baris sesudah Sent ditolak (tambah dan hapus).
        try {
            $service->addLine($transmittal->id, $attachment->id, $sender);
            $this->fail('Tambah baris sesudah Sent harus TRANSMITTAL_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_NOT_DRAFT', $e->getMessage());
        }

        try {
            $service->removeLine($line->id, $sender);
            $this->fail('Hapus baris sesudah Sent harus TRANSMITTAL_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame(1, $transmittal->fresh()->lines()->count());

        // Konfirmasi kedua oleh penerima lain ditolak; received_by/at pertama utuh.
        $service->confirmReceipt($transmittal->id, $receiver);
        $receivedAt = $transmittal->fresh()->received_at;

        try {
            $service->confirmReceipt($transmittal->id, $secondReceiver);
            $this->fail('Konfirmasi kedua harus TRANSMITTAL_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_INVALID_TRANSITION', $e->getMessage());
        }

        $fresh = $transmittal->fresh();
        $this->assertSame($receiver->id, $fresh->received_by);
        $this->assertSame($receivedAt->toDateTimeString(), $fresh->received_at->toDateTimeString());
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'received')
            ->count());
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'sent')
            ->count());
    }

    public function test_send_rejects_transmittal_with_non_gate_attachment(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Draft', 'register_number' => 'REG-GATE-1',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);
        $service->addLine($transmittal->id, $attachment->id, $actor);

        // Transmittal Draft dengan satu baris attachment Draft.
        try {
            $service->send($transmittal->id, $actor);
            $this->fail('send dengan attachment Draft harus ditolak');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_NOT_USABLE', $e->getMessage());
        }

        $this->assertSame('Draft', $transmittal->fresh()->status);
        $this->assertNull($transmittal->fresh()->sent_at);
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'sent')
            ->count());

        // Sesudah attachment di-submit (Submitted) -> send berhasil.
        $attachment->forceFill(['status' => 'Submitted'])->saveQuietly();
        $service->send($transmittal->id, $actor);

        $this->assertSame('Sent', $transmittal->fresh()->status);
        $this->assertNotNull($transmittal->fresh()->sent_at);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $transmittal->id)
            ->where('event', 'sent')
            ->count());

        // Attachment yang berubah Rejected sesudah addLine -> send ditolak lagi.
        $rejectedAttachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Submitted', 'register_number' => 'REG-GATE-2',
        ]);
        $rejectedTransmittal = $service->create(['project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner'], $actor);
        $service->addLine($rejectedTransmittal->id, $rejectedAttachment->id, $actor);
        $rejectedAttachment->forceFill(['status' => 'Rejected'])->saveQuietly();

        try {
            $service->send($rejectedTransmittal->id, $actor);
            $this->fail('send dengan attachment Rejected harus ditolak');
        } catch (DomainException $e) {
            $this->assertSame('TRANSMITTAL_ATTACHMENT_NOT_USABLE', $e->getMessage());
        }

        $this->assertSame('Draft', $rejectedTransmittal->fresh()->status);
        $this->assertNull($rejectedTransmittal->fresh()->sent_at);
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $rejectedTransmittal->id)
            ->where('event', 'sent')
            ->count());
    }

    public function test_create_and_add_line_still_allow_draft_attachments_for_assembly(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $draftViaCreate = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Draft', 'register_number' => 'REG-ASSEMBLY-1',
        ]);
        $draftViaAddLine = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Draft', 'register_number' => 'REG-ASSEMBLY-2',
        ]);
        $this->useCompanyContext($actor);
        $service = app(DocumentTransmittalService::class);

        $transmittal = $service->create([
            'project_id' => $project->id,
            'sender_name' => 'Kontraktor',
            'recipient_name' => 'Owner',
            'attachment_ids' => [$draftViaCreate->id],
        ], $actor);

        $this->assertSame('Draft', $transmittal->fresh()->status);
        $this->assertSame(1, $transmittal->fresh()->lines()->count());

        $service->addLine($transmittal->id, $draftViaAddLine->id, $actor);

        $this->assertSame('Draft', $transmittal->fresh()->status);
        $this->assertNull($transmittal->fresh()->sent_at);
        $this->assertSame(2, $transmittal->fresh()->lines()->count());
    }
}
