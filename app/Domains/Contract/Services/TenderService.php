<?php

namespace App\Domains\Contract\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat tender/peserta/bid/klarifikasi dan satu-satunya
 * jalur award/cancel tender.
 *
 * Semua method memeriksa tender (dan peserta/bid/klarifikasi lewat
 * tender induknya) withinScope strict terhadap aktor; pelanggaran
 * adalah AuthorizationException. Permission adalah gerbang
 * policy/resource (pola ProjectService/ContractService).
 * submitBid/addClarification/answerClarification hanya pada tender
 * Open (DomainException TENDER_NOT_OPEN).
 *
 * Award mengikuti urutan Interfaces secara persis (C-09): (1) seluruh
 * validasi tanpa tulis apa pun — status tender, bid se-tender/
 * se-company, PM se-company dan kompatibel cabang terhadap target
 * proyek, client tender se-company, company/branch target, kode
 * proyek unik se-company, nilai kontrak efektif > 0, retention_percent
 * wajib efektif, currency efektif proyek == currency bid dan dikenal,
 * tanggal proyek valid, jadwal retensi/syarat termin bila diberikan;
 * (2) alokasi nomor kontrak lewat DocumentNumberService::next
 * sesudah validasi, sebelum transaksi award dibuka, sehingga
 * kegagalan validasi tidak membakar nomor (P-12); (3) satu
 * DB::transaction yang membuat Project + Contract (nomor langkah 2,
 * status Active), menandai bid pemenang, dan menandai tender
 * Awarded. ContractService::create sengaja tidak dipakai pada jalur
 * award karena alokasi nomornya sendiri akan bersarang di dalam
 * transaksi award; aturan nilai/retensi/currency award mengikuti
 * aturan ContractService::create yang sama. Pembuatan proyek award
 * mengikuti validasi ProjectService yang sama (client/PM/currency/
 * tanggal): diperiksa eksplisit pada langkah (1) oleh service ini,
 * lalu proyek dibuat lewat ProjectService::create sebagai pembuat
 * proyek tunggal di dalam transaksi langkah (3) yang sama.
 *
 * Penugasan client/PM baru mengikuti ruling arsip yang sama dengan
 * ProjectService: client soft-deleted ditolak pada create tender
 * maupun pra-validasi award (sebelum nomor), dan PM wajib
 * is_active=true pada award. TenderService tidak memiliki method
 * update, jadi tidak ada jalur penugasan ulang client tender.
 */
class TenderService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly CurrencyService $currencyService,
    ) {}

    /**
     * Buat tender Open, termasuk peserta awal pada kunci
     * `participants` (list<array>) bila diberikan; setiap peserta
     * awal divalidasi sebelum tulis apa pun di dalam transaksinya.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict data tender
     * @throws DomainException TENDER_CLIENT_OUT_OF_SCOPE
     * @throws ValidationException Bila field wajib kosong, kode duplikat se-company, currency tak dikenal, atau peserta awal tidak valid
     */
    public function create(array $data, User $actor): Tender
    {
        $companyId = $this->resolveCreateCompanyId($data, $actor);
        $branchId = $this->resolveCreateBranchId($data, $actor);

        $this->assertWithinStrictScope($actor, new Tender([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]));

        $errors = [];

        if ($companyId === null) {
            $errors['company_id'] = ['Company tender wajib diisi.'];
        }

        $code = $this->requiredText($data['code'] ?? null);

        if ($code === null) {
            $errors['code'] = ['Kode tender wajib diisi.'];
        }

        $title = $this->requiredText($data['title'] ?? null);

        if ($title === null) {
            $errors['title'] = ['Judul tender wajib diisi.'];
        }

        if (! array_key_exists('client_id', $data) || $data['client_id'] === null || $data['client_id'] === '') {
            $errors['client_id'] = ['Klien tender wajib diisi.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $this->assertBranchBelongsToCompany($branchId, (int) $companyId);
        $this->assertTenderCodeAvailable((string) $code, (int) $companyId);
        $this->assertClientInScope((int) $data['client_id'], (int) $companyId, 'TENDER_CLIENT_OUT_OF_SCOPE');

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'code' => $code,
            'title' => $title,
            'client_id' => (int) $data['client_id'],
            'estimated_value' => $this->normalizeNullableMoney($data['estimated_value'] ?? null, 'estimated_value'),
            'currency_code' => $this->resolveKnownCurrency($data['currency_code'] ?? null, null),
            'submission_deadline' => $this->normalizeStrictDate($data['submission_deadline'] ?? null, 'submission_deadline', false),
            'status' => Tender::STATUS_OPEN,
            'awarded_bid_id' => null,
        ];
        $participants = $this->normalizeParticipantsInput($data['participants'] ?? []);
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $participants, $companyId, $branchId): Tender {
                return DB::transaction(static function () use ($attributes, $participants, $companyId, $branchId): Tender {
                    $tender = Tender::create($attributes);

                    foreach ($participants as $participant) {
                        $tender->participants()->create([
                            ...$participant,
                            'company_id' => $companyId,
                            'branch_id' => $branchId,
                        ]);
                    }

                    return $tender;
                });
            },
        );
    }

    /**
     * Tambah peserta teks bebas pada tender; company/branch turunan
     * tender induk.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender
     * @throws ValidationException Bila participant_name kosong atau contact_email tidak valid
     */
    public function addParticipant(int $tenderId, array $data, User $actor): TenderParticipant
    {
        $tender = $this->findTender($tenderId);
        $this->assertWithinStrictScope($actor, $tender);

        $attributes = [
            ...$this->normalizeParticipant($data, ''),
            'company_id' => (int) $tender->company_id,
            'branch_id' => $tender->branch_id !== null ? (int) $tender->branch_id : null,
            'tender_id' => (int) $tender->id,
        ];

        return $this->companyContext->runWith(
            (int) $tender->company_id,
            $tender->branch_id !== null ? (int) $tender->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static fn (): TenderParticipant => TenderParticipant::create($attributes),
        );
    }

    /**
     * Submit bid dari satu peserta; hanya pada tender Open.
     * company/branch/tender_id diturunkan dari tender induk peserta
     * dan is_winner selalu false pada submission.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender induk
     * @throws DomainException TENDER_NOT_OPEN Bila tender bukan Open
     * @throws ValidationException Bila amount/currency/submitted_at tidak valid
     */
    public function submitBid(int $participantId, array $data, User $actor): TenderBid
    {
        $participant = $this->findParticipant($participantId);
        $tender = $this->findTender((int) $participant->tender_id);

        $this->assertWithinStrictScope($actor, $tender);
        $this->assertTenderOpenForChildAction($tender);

        $attributes = [
            'company_id' => (int) $tender->company_id,
            'branch_id' => $tender->branch_id !== null ? (int) $tender->branch_id : null,
            'tender_id' => (int) $tender->id,
            'participant_id' => (int) $participant->id,
            'amount' => $this->requirePositiveMoney($data['amount'] ?? null, 'amount', 'Nilai bid wajib lebih besar dari 0.'),
            'currency_code' => $this->resolveKnownCurrency($data['currency_code'] ?? null, (string) $tender->currency_code),
            'submitted_at' => $this->normalizeStrictDate($data['submitted_at'] ?? null, 'submitted_at', true),
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
            'is_winner' => false,
        ];

        return $this->companyContext->runWith(
            (int) $tender->company_id,
            $tender->branch_id !== null ? (int) $tender->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static fn (): TenderBid => TenderBid::create($attributes),
        );
    }

    /**
     * Tambah klarifikasi pada tender; hanya pada tender Open. Status
     * Answered hanya bila jawaban terisi lewat service ini.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender
     * @throws DomainException TENDER_NOT_OPEN Bila tender bukan Open
     * @throws ValidationException Bila question kosong atau clarified_at tidak valid
     */
    public function addClarification(int $tenderId, array $data, User $actor): TenderClarification
    {
        $tender = $this->findTender($tenderId);

        $this->assertWithinStrictScope($actor, $tender);
        $this->assertTenderOpenForChildAction($tender);

        $question = $this->requiredText($data['question'] ?? null);

        if ($question === null) {
            throw ValidationException::withMessages([
                'question' => ['Pertanyaan klarifikasi wajib diisi.'],
            ]);
        }

        $answer = $this->normalizeNullableText($data['answer'] ?? null);

        $attributes = [
            'company_id' => (int) $tender->company_id,
            'branch_id' => $tender->branch_id !== null ? (int) $tender->branch_id : null,
            'tender_id' => (int) $tender->id,
            'question' => $question,
            'answer' => $answer,
            'clarified_at' => $this->normalizeStrictDate($data['clarified_at'] ?? null, 'clarified_at', false),
            'status' => $answer !== null ? TenderClarification::STATUS_ANSWERED : TenderClarification::STATUS_OPEN,
        ];

        return $this->companyContext->runWith(
            (int) $tender->company_id,
            $tender->branch_id !== null ? (int) $tender->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static fn (): TenderClarification => TenderClarification::create($attributes),
        );
    }

    /**
     * Jawab satu klarifikasi; hanya pada tender Open. Status menjadi
     * Answered dan clarified_at diisi tanggal jawaban bila belum ada.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender induk
     * @throws DomainException TENDER_NOT_OPEN Bila tender bukan Open
     * @throws ValidationException Bila jawaban kosong
     */
    public function answerClarification(int $clarificationId, string $answer, User $actor): TenderClarification
    {
        $clarification = $this->findClarification($clarificationId);
        $tender = $this->findTender((int) $clarification->tender_id);

        $this->assertWithinStrictScope($actor, $tender);
        $this->assertTenderOpenForChildAction($tender);

        $normalizedAnswer = $this->requiredText($answer);

        if ($normalizedAnswer === null) {
            throw ValidationException::withMessages([
                'answer' => ['Jawaban klarifikasi wajib diisi.'],
            ]);
        }

        $clarifiedAt = $clarification->clarified_at !== null
            ? $clarification->clarified_at->format('Y-m-d')
            : now()->toDateString();

        return $this->companyContext->runWith(
            (int) $tender->company_id,
            $tender->branch_id !== null ? (int) $tender->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($clarification, $normalizedAnswer, $clarifiedAt): TenderClarification {
                $clarification->update([
                    'answer' => $normalizedAnswer,
                    'clarified_at' => $clarifiedAt,
                    'status' => TenderClarification::STATUS_ANSWERED,
                ]);

                return $clarification;
            },
        );
    }

    /**
     * Award tender ke bid pemenang: validasi penuh SEBELUM alokasi
     * nomor, alokasi nomor, lalu satu transaksi Project + Contract
     * Active + penandaan pemenang/tender.
     *
     * @param  array<string, mixed>  $projectData
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender
     * @throws DomainException TENDER_ALREADY_AWARDED | TENDER_NOT_OPEN | TENDER_CROSS_COMPANY_BID | PROJECT_CLIENT_OUT_OF_SCOPE | PROJECT_MANAGER_OUT_OF_SCOPE | CONTRACT_CURRENCY_MISMATCH | RETENTION_SCHEDULE_EXCEEDS_RETENTION
     * @throws ValidationException Bila field award wajib (PM, tanggal, retention_percent) hilang/tidak valid, kode proyek bentrok se-company, nilai kontrak efektif tidak positif, atau currency tidak dikenal
     */
    public function award(int $tenderId, int $winningBidId, array $projectData, User $actor): Contract
    {
        $tender = $this->findTender($tenderId);

        $this->assertWithinStrictScope($actor, $tender);

        if ($tender->status === Tender::STATUS_AWARDED) {
            throw new DomainException('TENDER_ALREADY_AWARDED');
        }

        if ($tender->status !== Tender::STATUS_OPEN) {
            throw new DomainException('TENDER_NOT_OPEN');
        }

        $bid = $this->findBid($winningBidId);
        $participant = TenderParticipant::query()
            ->withoutGlobalScopes()
            ->find((int) $bid->participant_id);

        $this->assertWinningBidBelongsToTender($tender, $bid, $participant);

        // Langkah (1) validasi award selesai penuh SEBELUM numbering.
        $plan = $this->resolveAwardPlan($tender, $bid, $projectData);

        $companyId = (int) $tender->company_id;
        $branchId = $tender->branch_id !== null ? (int) $tender->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Langkah (2) alokasi nomor sesudah validasi, sebelum transaksi.
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                $plan['project_code'],
                'contract',
            ),
        );

        // Langkah (3) satu transaksi atomik penulisan award.
        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($tender, $bid, $plan, $number, $companyId, $branchId, $actor): Contract {
                return DB::transaction(function () use ($tender, $bid, $plan, $number, $companyId, $branchId, $actor): Contract {
                    $lockedTender = Tender::query()
                        ->whereKey((int) $tender->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedTender->status === Tender::STATUS_AWARDED) {
                        throw new DomainException('TENDER_ALREADY_AWARDED');
                    }

                    if ($lockedTender->status !== Tender::STATUS_OPEN) {
                        throw new DomainException('TENDER_NOT_OPEN');
                    }

                    $project = app(ProjectService::class)->create([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'code' => $plan['project_code'],
                        'name' => $plan['project_name'],
                        'client_id' => (int) $lockedTender->client_id,
                        'project_manager_id' => $plan['project_manager_id'],
                        'estimated_value' => $plan['estimated_value'],
                        'currency_code' => $plan['currency_code'],
                        'start_date' => $plan['start_date'],
                        'end_date' => $plan['end_date'],
                        'status' => Project::STATUS_DRAFT,
                    ], $actor);

                    $contract = Contract::create([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'project_id' => (int) $project->id,
                        'tender_id' => (int) $lockedTender->id,
                        'number' => $number,
                        'value' => $plan['contract_value'],
                        'currency_code' => $plan['currency_code'],
                        'start_date' => $plan['start_date'],
                        'end_date' => $plan['end_date'],
                        'retention_percent' => $plan['retention_percent'],
                        'retention_release_schedule' => $plan['retention_release_schedule'],
                        'payment_term_days' => $plan['payment_term_days'],
                        'payment_term_description' => $plan['payment_term_description'],
                        'status' => Contract::STATUS_ACTIVE,
                    ]);

                    TenderBid::query()
                        ->where('tender_id', (int) $lockedTender->id)
                        ->whereKeyNot((int) $bid->id)
                        ->get()
                        ->each(static function (TenderBid $otherBid): void {
                            if ($otherBid->is_winner) {
                                $otherBid->update(['is_winner' => false]);
                            }
                        });

                    if (! $bid->fresh()->is_winner) {
                        $bid->update(['is_winner' => true]);
                    }

                    $lockedTender->update([
                        'status' => Tender::STATUS_AWARDED,
                        'awarded_bid_id' => (int) $bid->id,
                    ]);

                    $contract->setRelation('project', $project);

                    return $contract;
                });
            },
        );
    }

    /**
     * Batalkan tender Open.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict tender
     * @throws DomainException TENDER_ALREADY_AWARDED Bila tender sudah Awarded | TENDER_NOT_OPEN Bila tender sudah Cancelled
     */
    public function cancel(int $tenderId, User $actor): Tender
    {
        $tender = $this->findTender($tenderId);

        $this->assertWithinStrictScope($actor, $tender);

        if ($tender->status === Tender::STATUS_AWARDED) {
            throw new DomainException('TENDER_ALREADY_AWARDED');
        }

        if ($tender->status !== Tender::STATUS_OPEN) {
            throw new DomainException('TENDER_NOT_OPEN');
        }

        return $this->companyContext->runWith(
            (int) $tender->company_id,
            $tender->branch_id !== null ? (int) $tender->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($tender): Tender {
                $tender->update(['status' => Tender::STATUS_CANCELLED]);

                return $tender;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $projectData
     * @return array<string, mixed>
     */
    private function resolveAwardPlan(Tender $tender, TenderBid $bid, array $projectData): array
    {
        $companyId = (int) $tender->company_id;
        $branchId = $tender->branch_id !== null ? (int) $tender->branch_id : null;
        $errors = [];

        $projectManagerId = $this->nullableId($projectData['project_manager_id'] ?? null);

        if ($projectManagerId === null) {
            $errors['project_manager_id'] = ['Project manager proyek hasil award wajib diisi.'];
        }

        $startDate = $this->awardDate($projectData['start_date'] ?? null, 'start_date', $errors);
        $endDate = $this->awardDate($projectData['end_date'] ?? null, 'end_date', $errors);
        $retentionPercent = $this->awardRetentionPercent($projectData, $errors);
        $schedule = $this->awardSchedule($projectData['retention_release_schedule'] ?? null, $errors);
        $paymentTermDays = $this->awardPaymentTermDays($projectData['payment_term_days'] ?? null, $errors);

        $contractValueRaw = array_key_exists('contract_value', $projectData)
            && $projectData['contract_value'] !== null && $projectData['contract_value'] !== ''
            ? $projectData['contract_value']
            : (array_key_exists('value', $projectData)
                && $projectData['value'] !== null && $projectData['value'] !== ''
                ? $projectData['value']
                : $bid->amount);
        $contractValue = $this->awardPositiveMoney($contractValueRaw, 'contract_value', 'Nilai kontrak wajib lebih besar dari 0.', $errors);

        $estimatedValueRaw = array_key_exists('estimated_value', $projectData)
            && $projectData['estimated_value'] !== null && $projectData['estimated_value'] !== ''
            ? $projectData['estimated_value']
            : $bid->amount;
        $estimatedValue = $this->awardNonNegativeMoney($estimatedValueRaw, 'estimated_value', $errors);

        $bidCurrency = strtoupper(trim((string) $bid->currency_code));
        $requestedCurrencyRaw = $projectData['currency_code'] ?? null;
        $currencyCode = $this->awardCurrency($requestedCurrencyRaw, $bidCurrency, $errors);

        $requestedCode = $this->requiredText($projectData['code'] ?? null);
        $projectCode = $requestedCode ?? (string) $tender->code;

        if ($projectCode === '') {
            $errors['code'] = ['Kode proyek wajib diisi.'];
        } elseif ($this->projectCodeExists($projectCode, $companyId)) {
            $errors['code'] = ['Kode proyek sudah digunakan di company ini.'];
        }

        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            $errors['end_date'] = ['Tanggal selesai proyek harus setelah atau sama dengan tanggal mulai.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Pemeriksaan domain sesudah field dasar valid, tetap sebelum numbering.
        $this->assertBranchBelongsToCompany($branchId, $companyId);
        $this->assertClientInScope((int) $tender->client_id, $companyId, 'PROJECT_CLIENT_OUT_OF_SCOPE');
        $this->assertProjectManagerInScope((int) $projectManagerId, $companyId, $branchId);

        $requestedCurrency = $requestedCurrencyRaw !== null && trim((string) $requestedCurrencyRaw) !== ''
            ? strtoupper(trim((string) $requestedCurrencyRaw))
            : null;

        if ($requestedCurrency !== null && $requestedCurrency !== $bidCurrency) {
            throw new DomainException('CONTRACT_CURRENCY_MISMATCH');
        }

        if ($schedule !== null && $retentionPercent !== null) {
            $this->assertScheduleWithinRetention($schedule, $retentionPercent);
        }

        return [
            'project_code' => $projectCode,
            'project_name' => $this->requiredText($projectData['name'] ?? null) ?? (string) $tender->title,
            'project_manager_id' => (int) $projectManagerId,
            'estimated_value' => $estimatedValue,
            'currency_code' => $currencyCode,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'contract_value' => $contractValue,
            'retention_percent' => $retentionPercent,
            'retention_release_schedule' => $schedule,
            'payment_term_days' => $paymentTermDays,
            'payment_term_description' => $this->normalizeNullableText($projectData['payment_term_description'] ?? null),
        ];
    }

    private function assertWinningBidBelongsToTender(Tender $tender, TenderBid $bid, ?TenderParticipant $participant): void
    {
        $branchMismatch = static function (mixed $bidBranchId) use ($tender): bool {
            return $tender->branch_id !== null
                && $bidBranchId !== null
                && (int) $bidBranchId !== (int) $tender->branch_id;
        };

        if ((int) $bid->tender_id !== (int) $tender->id
            || (int) $bid->company_id !== (int) $tender->company_id
            || $participant === null
            || (int) $participant->tender_id !== (int) $tender->id
            || (int) $participant->company_id !== (int) $tender->company_id
            || $branchMismatch($bid->branch_id)
            || $branchMismatch($participant->branch_id)) {
            throw new DomainException('TENDER_CROSS_COMPANY_BID');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function normalizeParticipantsInput(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'participants' => ['Peserta awal tender tidak valid.'],
            ]);
        }

        $participants = [];

        foreach (array_values($value) as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "participants.{$index}" => ['Peserta awal tender tidak valid.'],
                ]);
            }

            $participants[] = $this->normalizeParticipant($item, "participants.{$index}.");
        }

        return $participants;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeParticipant(array $data, string $keyPrefix): array
    {
        $name = $this->requiredText($data['participant_name'] ?? null);

        if ($name === null) {
            throw ValidationException::withMessages([
                $keyPrefix.'participant_name' => ['Nama peserta tender wajib diisi.'],
            ]);
        }

        $email = $this->normalizeNullableText($data['contact_email'] ?? null);

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages([
                $keyPrefix.'contact_email' => ['Email kontak peserta tidak valid.'],
            ]);
        }

        return [
            'participant_name' => $name,
            'contact_name' => $this->normalizeNullableText($data['contact_name'] ?? null),
            'contact_phone' => $this->normalizeNullableText($data['contact_phone'] ?? null),
            'contact_email' => $email,
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
        ];
    }

    private function findTender(int $tenderId): Tender
    {
        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit di sini. Baris
        // terarsip (soft-deleted) tidak dapat diubah lewat service.
        return Tender::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($tenderId);
    }

    private function findParticipant(int $participantId): TenderParticipant
    {
        return TenderParticipant::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($participantId);
    }

    private function findBid(int $bidId): TenderBid
    {
        return TenderBid::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($bidId);
    }

    private function findClarification(int $clarificationId): TenderClarification
    {
        return TenderClarification::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($clarificationId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch tender.');
        }
    }

    private function assertTenderOpenForChildAction(Tender $tender): void
    {
        if ($tender->status !== Tender::STATUS_OPEN) {
            throw new DomainException('TENDER_NOT_OPEN');
        }
    }

    /**
     * Validasi penugasan client baru (create tender & award):
     * client soft-deleted dikecualikan dan diperlakukan sama seperti
     * tidak ada/di luar scope dengan exception yang sama.
     */
    private function assertClientInScope(int $clientId, int $companyId, string $exceptionCode): void
    {
        $client = Client::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($clientId);

        if ($client === null || (int) $client->company_id !== $companyId) {
            throw new DomainException($exceptionCode);
        }
    }

    /**
     * Validasi penugasan PM baru pada award (sebelum nomor): lookup
     * tanpa global scope untuk penentuan scope, dan PM wajib
     * is_active=true.
     */
    private function assertProjectManagerInScope(int $projectManagerId, int $companyId, ?int $branchId): void
    {
        $projectManager = User::query()->withoutGlobalScopes()->find($projectManagerId);

        if ($projectManager === null
            || (int) $projectManager->company_id !== $companyId
            || ! (bool) $projectManager->is_active) {
            throw new DomainException('PROJECT_MANAGER_OUT_OF_SCOPE');
        }

        if ($branchId !== null
            && $projectManager->branch_id !== null
            && (int) $projectManager->branch_id !== $branchId) {
            throw new DomainException('PROJECT_MANAGER_OUT_OF_SCOPE');
        }
    }

    private function assertBranchBelongsToCompany(?int $branchId, int $companyId): void
    {
        if ($branchId === null) {
            return;
        }

        $branch = Branch::query()->withoutGlobalScopes()->find($branchId);

        if ($branch === null || (int) $branch->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'branch_id' => ['Cabang tidak berada di company ini.'],
            ]);
        }
    }

    private function assertTenderCodeAvailable(string $code, int $companyId): void
    {
        $exists = Tender::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => ['Kode tender sudah digunakan di company ini.'],
            ]);
        }
    }

    private function projectCodeExists(string $code, int $companyId): bool
    {
        // withoutGlobalScopes ikut melihat baris terarsip: unique DB
        // (company_id, code) projects juga permanen, jadi arsip tetap
        // menghalangi kode yang sama se-company.
        return Project::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCreateCompanyId(array $data, User $actor): ?int
    {
        if (array_key_exists('company_id', $data) && $data['company_id'] !== null && $data['company_id'] !== '') {
            return (int) $data['company_id'];
        }

        return $actor->company_id !== null ? (int) $actor->company_id : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCreateBranchId(array $data, User $actor): ?int
    {
        if (array_key_exists('branch_id', $data)) {
            return $data['branch_id'] !== null && $data['branch_id'] !== ''
                ? (int) $data['branch_id']
                : null;
        }

        return $actor->branch_id !== null ? (int) $actor->branch_id : null;
    }

    private function resolveKnownCurrency(mixed $value, ?string $fallback): string
    {
        $currency = $value !== null && trim((string) $value) !== ''
            ? strtoupper(trim((string) $value))
            : ($fallback !== null && trim($fallback) !== ''
                ? strtoupper(trim($fallback))
                : $this->currencyService->defaultCurrency());

        $this->assertKnownCurrency($currency);

        return $currency;
    }

    private function assertKnownCurrency(string $currency): void
    {
        if ($currency !== $this->currencyService->defaultCurrency()
            && ! Currency::query()->where('code', $currency)->exists()) {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang tidak dikenal.'],
            ]);
        }
    }

    private function requirePositiveMoney(mixed $value, string $field, string $message): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        $normalized = $this->decimalString($value);

        if (bccomp($normalized, '0', 2) <= 0) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        return $normalized;
    }

    private function normalizeNullableMoney(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw ValidationException::withMessages([
                $field => ['Nilai harus berupa angka.'],
            ]);
        }

        $normalized = $this->decimalString($value);

        if (bccomp($normalized, '0', 2) < 0) {
            throw ValidationException::withMessages([
                $field => ['Nilai tidak boleh negatif.'],
            ]);
        }

        return $normalized;
    }

    private function normalizeStrictDate(mixed $value, string $field, bool $required): ?string
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw ValidationException::withMessages([
                    $field => ["{$field} wajib diisi."],
                ]);
            }

            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $date = trim((string) $value);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([
                $field => ["{$field} harus berupa tanggal Y-m-d yang valid."],
            ]);
        }

        return $date;
    }

    private function requiredText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        return $this->requiredText($value);
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function decimalString(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return bcadd(number_format((float) $value, 2, '.', ''), '0', 2);
        }

        return bcadd(trim((string) $value), '0', 2);
    }

    /**
     * @param  array<string, mixed>  $projectData
     * @param  array<string, list<string>>  $errors
     */
    private function awardRetentionPercent(array $projectData, array &$errors): ?string
    {
        $value = $projectData['retention_percent'] ?? null;

        if ($value === null || $value === '' || ! is_numeric($value)) {
            $errors['retention_percent'] = ['Persen retensi wajib diisi.'];

            return null;
        }

        $normalized = $this->decimalString($value);

        if (bccomp($normalized, '0', 2) < 0 || bccomp($normalized, '100', 2) > 0) {
            $errors['retention_percent'] = ['Persen retensi harus antara 0 dan 100.'];

            return null;
        }

        return $normalized;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function awardDate(mixed $value, string $field, array &$errors): ?string
    {
        try {
            return $this->normalizeStrictDate($value, $field, true);
        } catch (ValidationException $e) {
            $errors[$field] = $e->errors()[$field] ?? ["{$field} wajib diisi."];

            return null;
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function awardPositiveMoney(mixed $value, string $field, string $message, array &$errors): ?string
    {
        try {
            return $this->requirePositiveMoney($value, $field, $message);
        } catch (ValidationException $e) {
            $errors[$field] = $e->errors()[$field] ?? [$message];

            return null;
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function awardNonNegativeMoney(mixed $value, string $field, array &$errors): ?string
    {
        try {
            return $this->normalizeNullableMoney($value, $field);
        } catch (ValidationException $e) {
            $errors[$field] = $e->errors()[$field] ?? ['Nilai harus berupa angka tidak negatif.'];

            return null;
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function awardCurrency(mixed $requestedValue, string $bidCurrency, array &$errors): ?string
    {
        $currency = $requestedValue !== null && trim((string) $requestedValue) !== ''
            ? strtoupper(trim((string) $requestedValue))
            : $bidCurrency;

        if ($currency === '') {
            $errors['currency_code'] = ['Mata uang kontrak wajib diisi.'];

            return null;
        }

        try {
            $this->assertKnownCurrency($currency);
        } catch (ValidationException $e) {
            $errors['currency_code'] = $e->errors()['currency_code'] ?? ['Mata uang tidak dikenal.'];

            return null;
        }

        return $currency;
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return list<array{stage: string, percent: string, conditions: list<string>}>|null
     */
    private function awardSchedule(mixed $value, array &$errors): ?array
    {
        try {
            return $this->normalizeSchedule($value);
        } catch (ValidationException $e) {
            $errors['retention_release_schedule'] = $e->errors()['retention_release_schedule']
                ?? ['Jadwal pelepasan retensi tidak valid.'];

            return null;
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function awardPaymentTermDays(mixed $value, array &$errors): ?int
    {
        try {
            return $this->normalizePaymentTermDays($value);
        } catch (ValidationException $e) {
            $errors['payment_term_days'] = $e->errors()['payment_term_days']
                ?? ['Hari syarat termin tidak boleh negatif.'];

            return null;
        }
    }

    /**
     * @return list<array{stage: string, percent: string, conditions: list<string>}>|null
     */
    private function normalizeSchedule(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'retention_release_schedule' => ['Jadwal pelepasan retensi tidak valid.'],
            ]);
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Jadwal pelepasan retensi tidak valid.'],
                ]);
            }

            $stage = trim((string) ($item['stage'] ?? ''));

            if ($stage === '') {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Stage pelepasan retensi wajib diisi.'],
                ]);
            }

            $percent = $item['percent'] ?? null;

            if ($percent === null || $percent === '' || ! is_numeric($percent)) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Persen pelepasan retensi wajib diisi.'],
                ]);
            }

            $normalizedPercent = $this->decimalString($percent);

            if (bccomp($normalizedPercent, '0', 2) < 0) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Persen pelepasan retensi tidak boleh negatif.'],
                ]);
            }

            $items[] = [
                'stage' => $stage,
                'percent' => $normalizedPercent,
                'conditions' => $this->normalizeConditions($item['conditions'] ?? []),
            ];
        }

        return $items === [] ? null : $items;
    }

    /**
     * @return list<string>
     */
    private function normalizeConditions(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            return trim($value) === '' ? [] : [trim($value)];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'retention_release_schedule' => ['Kondisi pelepasan retensi tidak valid.'],
            ]);
        }

        $conditions = [];

        foreach ($value as $condition) {
            $text = trim((string) $condition);

            if ($text !== '') {
                $conditions[] = $text;
            }
        }

        return $conditions;
    }

    /**
     * @param  list<array{stage: string, percent: string, conditions: list<string>}>  $schedule
     */
    private function assertScheduleWithinRetention(array $schedule, string $retentionPercent): void
    {
        $total = '0.00';

        foreach ($schedule as $item) {
            $total = bcadd($total, (string) $item['percent'], 2);
        }

        if (bccomp($total, $retentionPercent, 2) > 0) {
            throw new DomainException('RETENTION_SCHEDULE_EXCEEDS_RETENTION');
        }
    }

    private function normalizePaymentTermDays(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([
                'payment_term_days' => ['Hari syarat termin tidak boleh negatif.'],
            ]);
        }

        return (int) $value;
    }
}
