<?php

namespace App\Domains\Reports\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

/**
 * Pembungkus tipis Excel 3.1 untuk satu register: baris datang
 * dari ReportExportService apa adanya (string uang bcmath
 * ditulis sebagai nilai sel string, tanpa konversi float yang
 * mengubah presisi); heading baris pertama adalah kunci kolom
 * brief persis, berurutan.
 */
class FinancialTransactionExport implements FromCollection, WithCustomValueBinder, WithHeadings
{
    /**
     * @param  Collection<int, array<string, string>>  $rows
     */
    public function __construct(private readonly Collection $rows) {}

    /**
     * @return Collection<int, array<string, string>>
     */
    public function collection(): Collection
    {
        return $this->rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return ['tanggal', 'kode_proyek', 'arah', 'kategori', 'nominal', 'mata_uang', 'nominal_mata_uang_proyek', 'mata_uang_proyek', 'referensi', 'lawan_transaksi', 'rab_item_code', 'keterangan'];
    }

    /**
     * Paksa nilai sel menjadi string persis baris service:
     * binder default PhpSpreadsheet mengubah string numerik
     * uang menjadi angka (mis. '200000.00' -> 200000) yang
     * menghilangkan presisi tampilan bcmath pada baca-balik.
     */
    public function bindValue(Cell $cell, $value = null): bool
    {
        return (new StringValueBinder)->bindValue($cell, $value);
    }
}
