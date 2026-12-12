<?php

namespace App\Domains\Platform\Numbering\Services;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Models\DocumentNumberSequence;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Generator nomor dokumen bertemplate tanpa pakai ulang.
 *
 * Invariant: penomoran dipisah per company x cabang x proyek x jenis x
 * tahun. branch_key memakai kode branch dengan sentinel HQ
 * (pusat/company-level) dan project_key memakai kode proyek dengan
 * sentinel PRJ bila tidak ada proyek (mengikuti owning-task Task 5).
 * Jenis dokumen selalu dinormalisasi huruf besar pada bucket, registry,
 * dan format, sehingga 'attachment' dan 'ATTACHMENT' adalah bucket yang
 * sama. Format default adalah pilihan konfigurasi: template dapat diganti
 * lewat baris document_number_templates tanpa rombak skema.
 *
 * Protokol transaksi (ruling P-12, tanggung jawab pemanggil): panggil
 * next() SEBELUM transaksi pembuatan dokumen pemanggil dibuka, atau
 * pastikan alokasi berjalan dalam transaksi alokasi mandiri yang
 * ter-commit sendiri (misalnya koneksi berbeda). DB::transaction di dalam
 * next() hanya menjamin atomisitas kenaikan sequence + registry + audit
 * alokasi itu sendiri. Bila next() dipanggil di dalam transaksi pemanggil
 * pada koneksi yang sama, transaksi alokasi bergabung ke transaksi
 * pemanggil (savepoint) dan rollback pemanggil ikut mengembalikan
 * kenaikan sequence — jaminan nomor hangus tidak berlaku pada pola pakai
 * yang salah itu. Nomor yang sudah teralokasi dengan protokol yang benar
 * tidak pernah dipakai ulang walau dokumen pemanggil rollback: celah
 * nomor boleh terjadi, pakai ulang tidak boleh.
 */
class DocumentNumberService
{
    public const DEFAULT_TEMPLATE = '{COMPANY}-{BRANCH}-{PROJECT}-{TYPE}-{YEAR}-{SEQ}';

    public const MAX_SEQUENCE = 999999;

    private const BRANCH_SENTINEL = 'HQ';

    private const PROJECT_SENTINEL = 'PRJ';

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Format nomor dari sequence tertentu tanpa menulis apa pun ke database.
     * Pembacaan Company/Branch dan (bila $template null) resolusi template
     * dari tabel tetap dilakukan.
     *
     * @throws DomainException Bila sequence melebihi 999999
     * @throws InvalidArgumentException Bila company/branch tidak valid, jenis dokumen kosong, atau sequence kurang dari 1
     */
    public function format(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, int $sequence, ?string $template = null, ?DateTimeImmutable $at = null): string
    {
        $this->assertSequenceWithinLimit($sequence);

        $context = $this->resolveRequest($companyId, $branchId, $projectCode, $documentType, $at);
        $templateString = $template ?? $this->resolveTemplateString($context);

        return $this->buildNumber($context, $sequence, $templateString);
    }

    /**
     * Alokasikan nomor berikutnya: naikkan sequence bucket dan tulis
     * registry dalam transaksi alokasi sendiri yang langsung commit
     * (baris sequence dikunci lockForUpdate), lalu tulis audit
     * number_allocated di dalam transaksi yang sama.
     *
     * Pemanggil WAJIB mengikuti protokol transaksi pada docblock class:
     * alokasi sebelum transaksi dokumen pemanggil dibuka, atau dalam
     * transaksi alokasi mandiri yang ter-commit sendiri. Nomor yang
     * teralokasi terbakar dan tidak pernah terpakai ulang walau dokumen
     * pemanggil kemudian rollback.
     *
     * @throws DomainException Bila sequence bucket sudah mencapai 999999
     * @throws InvalidArgumentException Bila company/branch tidak valid atau jenis dokumen kosong
     */
    public function next(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?string $template = null, ?DateTimeImmutable $at = null): string
    {
        $context = $this->resolveRequest($companyId, $branchId, $projectCode, $documentType, $at);
        $templateString = $template ?? $this->resolveTemplateString($context);

        return DB::transaction(fn (): string => $this->allocateNumber($context, $templateString));
    }

    /**
     * Isi transaksi alokasi: buat bucket bila belum ada, kunci barisnya,
     * naikkan sequence, tulis registry, dan tulis audit number_allocated.
     * insertOrIgnore (bukan firstOrCreate) dipakai agar race pembuatan
     * bucket pertama yang konkuren tidak meng-abort transaksi PostgreSQL
     * saat konflik unik; penguncian tetap lewat lockForUpdate.
     *
     * AuditLogger Task 4 mengisi kolom company_id/branch_id audit dari
     * CompanyContext, sedangkan payload context log ini selalu membawa
     * company/cabang alokasi. Agar kolom scope audit dan payload tidak
     * tertukar saat konteks pemanggil kosong atau milik company lain,
     * panggilan log dibungkus runWith(company/cabang alokasi, aktor
     * dipertahankan) sesaat — konteks lama dipulihkan oleh runWith.
     * Audit tetap ditulis di dalam DB::transaction alokasi pada koneksi
     * default yang sama (model AuditLog tidak menetapkan koneksi lain),
     * sehingga registry dan audit ter-commit/rollback atomik bersama.
     *
     * @param  array{company: Company, branchId: int|null, branchKey: string, projectKey: string, documentType: string, year: int, at: DateTimeImmutable}  $context
     */
    private function allocateNumber(array $context, string $templateString): string
    {
        DocumentNumberSequence::query()->insertOrIgnore([[
            'company_id' => $context['company']->id,
            'branch_id' => $context['branchId'],
            'branch_key' => $context['branchKey'],
            'project_key' => $context['projectKey'],
            'document_type' => $context['documentType'],
            'year' => $context['year'],
            'current_value' => 0,
            'created_at' => now()->format('Y-m-d H:i:s'),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ]]);

        $locked = DocumentNumberSequence::query()
            ->where('company_id', $context['company']->id)
            ->where('branch_key', $context['branchKey'])
            ->where('project_key', $context['projectKey'])
            ->where('document_type', $context['documentType'])
            ->where('year', $context['year'])
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $locked->current_value >= self::MAX_SEQUENCE) {
            throw new DomainException('DOCUMENT_SEQUENCE_EXHAUSTED');
        }

        $locked->increment('current_value');
        $value = (int) $locked->current_value;
        $number = $this->buildNumber($context, $value, $templateString);

        $registry = IssuedDocumentNumber::query()->create([
            'number' => $number,
            'sequence_id' => $locked->id,
            'company_id' => $context['company']->id,
            'branch_key' => $context['branchKey'],
            'project_key' => $context['projectKey'],
            'document_type' => $context['documentType'],
            'year' => $context['year'],
            'sequence' => $value,
            'issued_at' => $context['at']->format('Y-m-d H:i:s'),
        ]);

        $contextUser = $this->companyContext->user();
        $contextUserId = $contextUser !== null ? (int) $contextUser->getAuthIdentifier() : null;

        $this->companyContext->runWith(
            (int) $context['company']->id,
            $context['branchId'],
            $contextUserId,
            function () use ($context, $registry, $number, $value): void {
                $this->auditLogger->log(
                    'number_allocated',
                    IssuedDocumentNumber::class,
                    (int) $registry->id,
                    null,
                    ['number' => $number],
                    null,
                    [
                        'company_id' => (int) $context['company']->id,
                        'branch_id' => $context['branchId'],
                        'branch_key' => $context['branchKey'],
                        'project_key' => $context['projectKey'],
                        'document_type' => $context['documentType'],
                        'year' => $context['year'],
                        'sequence' => $value,
                    ],
                );
            },
        );

        return $number;
    }

    /**
     * Normalisasi dan validasi konteks permintaan. Company yang tidak
     * ditemukan dan branch yang tidak ada atau bukan milik company sama
     * sama-sama ditolak agar kunci bucket tidak pernah terbentuk dari
     * referensi yang salah.
     *
     * @return array{company: Company, branchId: int|null, branchCode: string, branchKey: string, projectCode: string|null, projectKey: string, documentType: string, year: int, at: DateTimeImmutable}
     */
    private function resolveRequest(int $companyId, ?int $branchId, ?string $projectCode, string $documentType, ?DateTimeImmutable $at): array
    {
        $company = Company::query()->find($companyId);

        if ($company === null) {
            throw new InvalidArgumentException("Company dengan id {$companyId} tidak ditemukan.");
        }

        $branchCode = self::BRANCH_SENTINEL;

        if ($branchId !== null) {
            $branch = Branch::query()->find($branchId);

            if ($branch === null || (int) $branch->company_id !== (int) $company->id) {
                throw new InvalidArgumentException("Branch dengan id {$branchId} tidak ditemukan pada company {$companyId}.");
            }

            $branchCode = (string) $branch->code;
        }

        $normalizedType = strtoupper(trim($documentType));

        if ($normalizedType === '') {
            throw new InvalidArgumentException('Jenis dokumen tidak boleh kosong.');
        }

        $normalizedProjectCode = $projectCode !== null && trim($projectCode) !== ''
            ? trim($projectCode)
            : null;

        $instant = $at ?? new DateTimeImmutable;

        return [
            'company' => $company,
            'branchId' => $branchId,
            'branchCode' => $branchCode,
            'branchKey' => $branchCode,
            'projectCode' => $normalizedProjectCode,
            'projectKey' => $normalizedProjectCode ?? self::PROJECT_SENTINEL,
            'documentType' => $normalizedType,
            'year' => (int) $instant->format('Y'),
            'at' => $instant,
        ];
    }

    /**
     * Resolusi template "paling spesifik" (ruling Task 5): eligible adalah
     * template default yang semua kunci scope non-null-nya cocok dengan
     * konteks permintaan (company_id, branch_id, project_code; null pada
     * template berarti wildcard untuk kunci itu). Urutan menang: jumlah
     * scope key cocok terbanyak, lalu yang lebih spesifik
     * (project > branch > company > global), lalu id terkecil. Tabel
     * template Task 5 tidak memiliki kolom priority, sehingga langkah
     * priority pada ruling tidak diterapkan. Tanpa kandidat eligible,
     * dipakai DEFAULT_TEMPLATE.
     *
     * @param  array{company: Company, branchId: int|null, projectCode: string|null, documentType: string}  $context
     */
    private function resolveTemplateString(array $context): string
    {
        $companyId = (int) $context['company']->id;
        $branchId = $context['branchId'];
        $projectCode = $context['projectCode'];

        $candidates = DocumentNumberTemplate::query()
            ->where('is_default', true)
            ->where('document_type', $context['documentType'])
            ->where(static function (Builder $query) use ($companyId): void {
                $query->whereNull('company_id')->orWhere('company_id', $companyId);
            })
            ->where(static function (Builder $query) use ($branchId): void {
                $query->whereNull('branch_id');

                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->where(static function (Builder $query) use ($projectCode): void {
                $query->whereNull('project_code');

                if ($projectCode !== null) {
                    $query->orWhere('project_code', $projectCode);
                }
            })
            ->get();

        if ($candidates->isEmpty()) {
            return self::DEFAULT_TEMPLATE;
        }

        $sorted = $candidates->sort(static function (DocumentNumberTemplate $a, DocumentNumberTemplate $b): int {
            $bySpecificity = self::specificityRank($b) <=> self::specificityRank($a);

            return $bySpecificity !== 0 ? $bySpecificity : ((int) $a->id <=> (int) $b->id);
        });

        return (string) $sorted->firstOrFail()->template;
    }

    /**
     * @return array{int, int, int, int} Jumlah key cocok, lalu project, branch, company (global = 0)
     */
    private static function specificityRank(DocumentNumberTemplate $template): array
    {
        $hasProject = $template->project_code !== null && $template->project_code !== '';
        $hasBranch = $template->branch_id !== null;
        $hasCompany = $template->company_id !== null;

        return [
            (int) $hasProject + (int) $hasBranch + (int) $hasCompany,
            (int) $hasProject,
            (int) $hasBranch,
            (int) $hasCompany,
        ];
    }

    /**
     * @param  array{company: Company, branchCode: string, projectKey: string, documentType: string, year: int}  $context
     */
    private function buildNumber(array $context, int $sequence, string $template): string
    {
        return strtr($template, [
            '{COMPANY}' => (string) $context['company']->code,
            '{BRANCH}' => $context['branchCode'],
            '{PROJECT}' => $context['projectKey'],
            '{TYPE}' => $context['documentType'],
            '{YEAR}' => (string) $context['year'],
            '{SEQ}' => str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
        ]);
    }

    private function assertSequenceWithinLimit(int $sequence): void
    {
        if ($sequence > self::MAX_SEQUENCE) {
            throw new DomainException('DOCUMENT_SEQUENCE_EXHAUSTED');
        }

        if ($sequence < 1) {
            throw new InvalidArgumentException("Sequence harus minimal 1, got {$sequence}.");
        }
    }
}
