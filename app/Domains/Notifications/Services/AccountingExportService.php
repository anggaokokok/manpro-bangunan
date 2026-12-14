<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Ekspor jurnal CSV akuntansi dari kas proyek (Task 6
 * Tahap 8): PROYEKSI BACA murni atas FinancialTransaction —
 * tidak pernah menulis model, tidak menandai posted, dan
 * ekspor ulang atas data yang sama menghasilkan jurnal yang
 * sama. Impor jurnal balik TIDAK dibangun; CSV ini adalah
 * jembatan keluar satu arah ke akuntansi eksternal.
 *
 * Satu baris per FinancialTransaction pada rentang
 * (transaction_date antara, urut tanggal+id) dengan
 * debit_amount = credit_amount = amount_project_currency —
 * nominal snapshot transaksi apa adanya (string bcmath dari
 * kolom tersimpan, tanpa float dan tanpa konversi ulang
 * dengan kurs hari ekspor). Akun debit/credit dibaca dari
 * config/accounting.php per category; kategori yang benar-
 * benar ada dalam hasil tanpa entri peta (atau entri tanpa
 * debit/credit terisi) -> ACCOUNTING_ACCOUNT_MAPPING_MISSING
 * fail-closed SEBELUM baris pertama/CSV dibangun: tidak ada
 * CSV parsial dan tidak ada mapping diam-diam ke akun
 * default karangan.
 *
 * Scope ekspor = scope baca aktor (lenient, pola register
 * ReportExportService Task 4): proyek eksplisit di luar
 * withinReadScope -> AuthorizationException; proyek null ->
 * seluruh proyek terbaca aktor (platform tanpa filter).
 * Gerbang permission permukaan ekspornya adalah
 * notifications.accounting-exports.create di lapisan
 * Filament, bukan permission update resource kas.
 */
class AccountingExportService
{
    use ChecksCompanyBranch;

    /**
     * Kunci baris jurnal terkunci (sekaligus header CSV).
     *
     * @var list<string>
     */
    private const COLUMNS = [
        'tanggal',
        'kode_proyek',
        'kategori',
        'akun_debit',
        'akun_kredit',
        'debit_amount',
        'credit_amount',
        'mata_uang_proyek',
        'referensi',
        'lawan_transaksi',
        'kode_rab_item',
        'keterangan',
    ];

    /**
     * Baris jurnal atas kas dalam rentang terurut
     * transaction_date,id.
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     * @throws ValidationException Bila tanggal tidak ketat Y-m-d atau from > to (field date_from/date_to)
     * @throws DomainException ACCOUNTING_ACCOUNT_MAPPING_MISSING bila kategori hasil tanpa mapping lengkap
     */
    public function journalRows(?int $projectId, string $dateFrom, string $dateTo, User $actor): array
    {
        $this->validateDateRange($dateFrom, $dateTo);
        $projects = $this->readableProjects($actor, $projectId);

        $transactions = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->whereIn('project_id', $this->projectIds($projects))
            ->whereDate('transaction_date', '>=', $dateFrom)
            ->whereDate('transaction_date', '<=', $dateTo)
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        // Mapping diperiksa atas kategori yang benar-benar ada
        // dalam hasil sebelum baris pertama dibangun.
        $accountsByCategory = $this->accountsForCategories(
            $transactions->pluck('category')->unique()->all(),
        );
        $rabCodes = $this->rabCodes($transactions->pluck('rab_item_id')->filter()->unique()->all());
        $projectById = $this->projectById($projects);

        $rows = [];
        foreach ($transactions as $transaction) {
            $project = $projectById[(int) $transaction->project_id] ?? null;
            $accounts = $accountsByCategory[(string) $transaction->category];
            $amount = $this->money($transaction->amount_project_currency);

            $rows[] = [
                'tanggal' => $this->toDateString($transaction->transaction_date),
                'kode_proyek' => $project !== null ? (string) $project->code : '',
                'kategori' => (string) $transaction->category,
                'akun_debit' => $accounts['debit'],
                'akun_kredit' => $accounts['credit'],
                'debit_amount' => $amount,
                'credit_amount' => $amount,
                'mata_uang_proyek' => $project !== null ? $this->text($project->currency_code) : '',
                'referensi' => $this->text($transaction->reference),
                'lawan_transaksi' => $this->text($transaction->counterparty_name),
                'kode_rab_item' => $transaction->rab_item_id !== null
                    ? ($rabCodes[(int) $transaction->rab_item_id] ?? '')
                    : '',
                'keterangan' => $this->text($transaction->notes),
            ];
        }

        return $rows;
    }

    /**
     * String CSV jurnal: journalRows yang sama dirender lewat
     * fputcsv ke stream php://temp (header sama dengan kunci
     * baris). Tidak menulis berkas/database; kegagalan tulis
     * stream melempar sebelum string dikembalikan.
     *
     * @throws AuthorizationException|ModelNotFoundException|ValidationException|DomainException Dari journalRows
     */
    public function journalCsv(?int $projectId, string $dateFrom, string $dateTo, User $actor): string
    {
        $rows = $this->journalRows($projectId, $dateFrom, $dateTo, $actor);

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new DomainException('ACCOUNTING_CSV_WRITE_FAILED');
        }

        try {
            if (fputcsv($stream, self::COLUMNS) === false) {
                throw new DomainException('ACCOUNTING_CSV_WRITE_FAILED');
            }

            foreach ($rows as $row) {
                if (fputcsv($stream, array_values($row)) === false) {
                    throw new DomainException('ACCOUNTING_CSV_WRITE_FAILED');
                }
            }

            if (rewind($stream) === false) {
                throw new DomainException('ACCOUNTING_CSV_WRITE_FAILED');
            }

            $csv = stream_get_contents($stream);

            if ($csv === false) {
                throw new DomainException('ACCOUNTING_CSV_WRITE_FAILED');
            }

            return $csv;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Akun debit/credit per kategori hasil dari
     * config/accounting.php (dibaca per panggilan agar remap
     * operator/config runtime berlaku); kategori tanpa entri
     * atau entri tanpa debit/credit terisi fail-closed.
     *
     * @param  list<mixed>  $categories
     * @return array<string, array{debit: string, credit: string}>
     *
     * @throws DomainException ACCOUNTING_ACCOUNT_MAPPING_MISSING
     */
    private function accountsForCategories(array $categories): array
    {
        $map = config('accounting.journal_account_map');
        $map = is_array($map) ? $map : [];

        $byCategory = [];
        foreach ($categories as $category) {
            $category = (string) $category;
            $entry = $map[$category] ?? null;

            if (! is_array($entry)) {
                throw new DomainException('ACCOUNTING_ACCOUNT_MAPPING_MISSING');
            }

            $byCategory[$category] = [
                'debit' => $this->accountCode($entry['debit'] ?? null),
                'credit' => $this->accountCode($entry['credit'] ?? null),
            ];
        }

        return $byCategory;
    }

    /**
     * Kode akun teks dari config: hanya string/int terisi
     * (trim) yang sah; nilai lain/kosong fail-closed.
     *
     * @throws DomainException ACCOUNTING_ACCOUNT_MAPPING_MISSING
     */
    private function accountCode(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            throw new DomainException('ACCOUNTING_ACCOUNT_MAPPING_MISSING');
        }

        return trim($value);
    }

    /**
     * Proyek terbaca aktor: eksplisit harus ada dan dalam
     * withinReadScope; null adalah populasi lenient penuh
     * (pola readableProjects ReportExportService).
     *
     * @return Collection<int, Project>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     */
    private function readableProjects(User $actor, ?int $projectId): Collection
    {
        if ($projectId !== null) {
            $project = $this->findProject($projectId);

            if (! $this->withinReadScope($actor, $project)) {
                throw new AuthorizationException('Aktor berada di luar scope baca proyek.');
            }

            return new Collection([$project]);
        }

        $query = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->orderBy('id');

        $this->applyReadScope($query, $actor);

        return $query->get();
    }

    /**
     * Filter scope baca lenient pada query proyek (pola
     * populasi ReportExportService): platform tanpa filter;
     * terikat company hanya se-company; terikat cabang hanya
     * cabangnya atau baris level company (branch null).
     *
     * @param  Builder<Project>  $query
     */
    private function applyReadScope(Builder $query, User $actor): void
    {
        if ($actor->company_id === null) {
            return;
        }

        $query->where('company_id', (int) $actor->company_id);

        if ($actor->branch_id !== null) {
            $branchId = (int) $actor->branch_id;

            $query->where(static function (Builder $query) use ($branchId): void {
                $query->whereNull('branch_id')
                    ->orWhere('branch_id', $branchId);
            });
        }
    }

    /**
     * @throws ModelNotFoundException
     */
    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return list<int>
     */
    private function projectIds(Collection $projects): array
    {
        return $projects->map(static fn (Project $project): int => (int) $project->id)->all();
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<int, Project>
     */
    private function projectById(Collection $projects): array
    {
        $byId = [];

        foreach ($projects as $project) {
            $byId[(int) $project->id] = $project;
        }

        return $byId;
    }

    /**
     * Kode RabItem tidak terarsip per id dalam satu query.
     *
     * @param  list<mixed>  $rabItemIds
     * @return array<int, string>
     */
    private function rabCodes(array $rabItemIds): array
    {
        if ($rabItemIds === []) {
            return [];
        }

        $codes = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $rabItemIds)
            ->pluck('code', 'id');

        $byId = [];
        foreach ($codes as $id => $code) {
            $byId[(int) $id] = $this->text($code);
        }

        return $byId;
    }

    /**
     * Validasi rentang tanggal wajib ketat Y-m-d: format
     * salah -> error field masing-masing; terbalik -> error
     * field date_to (pola ReportExportService).
     *
     * @throws ValidationException
     */
    private function validateDateRange(string $dateFrom, string $dateTo): void
    {
        $errors = [];

        if (! $this->isStrictDate($dateFrom)) {
            $errors['date_from'] = ['Tanggal awal wajib format Y-m-d yang valid.'];
        }

        if (! $this->isStrictDate($dateTo)) {
            $errors['date_to'] = ['Tanggal akhir wajib format Y-m-d yang valid.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (strcmp($dateFrom, $dateTo) > 0) {
            throw ValidationException::withMessages([
                'date_to' => ['Tanggal akhir tidak boleh mendahului tanggal awal.'],
            ]);
        }
    }

    private function isStrictDate(string $value): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function money(mixed $value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '0.00';
        }

        return bcadd(trim((string) $value), '0', 2);
    }

    private function text(mixed $value): string
    {
        return $value === null ? '' : (string) $value;
    }

    private function toDateString(mixed $value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr(trim((string) $value), 0, 10);
    }
}
