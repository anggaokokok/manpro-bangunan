<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Owner {{ $report['project_code'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111827; }
        h1 { font-size: 18px; margin: 0 0 4px 0; }
        h2 { font-size: 14px; margin: 20px 0 8px 0; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        th, td { border: 1px solid #d1d5db; padding: 6px 8px; }
        th { background: #f3f4f6; text-align: left; }
        .num { text-align: right; }
        .meta td:first-child { width: 200px; font-weight: bold; }
    </style>
</head>
<body>
    <h1>Laporan Owner</h1>

    <table class="meta">
        <tr><td>Kode proyek</td><td>{{ $report['project_code'] }}</td></tr>
        <tr><td>Nama proyek</td><td>{{ $report['project_name'] }}</td></tr>
        <tr><td>Klien</td><td>{{ $report['client_name'] ?? '-' }}</td></tr>
        <tr><td>Mata uang proyek</td><td>{{ $report['currency_code'] }}</td></tr>
        <tr><td>Tanggal acuan</td><td>{{ $report['as_of'] }}</td></tr>
        <tr><td>Revisi RAB berjalan</td><td>{{ $report['rab_revision_id'] ?? '-' }}</td></tr>
    </table>

    <h2>Progres dan deviasi</h2>
    <table>
        <tr><th>Aktual kumulatif (%)</th><td class="num">{{ $report['actual_cumulative_percent'] }}</td></tr>
        <tr><th>Rencana kumulatif (%)</th><td class="num">{{ $report['planned_cumulative_percent'] }}</td></tr>
        <tr><th>Deviasi jadwal (%)</th><td class="num">{{ $report['schedule_variance_percent'] ?? '-' }}</td></tr>
        <tr><th>Deviasi biaya ({{ $report['currency_code'] }})</th><td class="num">{{ $report['cost_variance_amount'] }}</td></tr>
    </table>

    @php
        $totalLabels = [
            'budget_amount' => 'Budget',
            'material_actual_amount' => 'Aktual material',
            'subcontractor_actual_amount' => 'Aktual subkon',
            'payroll_actual_amount' => 'Aktual upah',
            'direct_cash_amount' => 'Kas langsung',
            'actual_amount' => 'Aktual total',
            'variance_amount' => 'Variansi (budget - aktual)',
        ];
    @endphp
    <h2>Budget vs actual ({{ $report['currency_code'] }})</h2>
    <table>
        <thead>
            <tr><th>Komponen</th><th class="num">Jumlah ({{ $report['currency_code'] }})</th></tr>
        </thead>
        <tbody>
            @foreach ($report['budget_actual_totals'] as $key => $value)
                <tr>
                    <td>{{ $totalLabels[$key] ?? $key }}</td>
                    <td class="num">{{ $value }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Termin ({{ $report['currency_code'] }})</h2>
    @if ($report['invoices'])
        <table>
            <thead>
                <tr>
                    <th>Nomor invoice</th>
                    <th>Tanggal</th>
                    <th>Status</th>
                    <th class="num">Bruto</th>
                    <th class="num">Retensi</th>
                    <th class="num">Neto</th>
                    <th class="num">Diterima</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['invoices'] as $invoice)
                    <tr>
                        <td>{{ $invoice['invoice_number'] ?? '-' }}</td>
                        <td>{{ $invoice['invoice_date'] }}</td>
                        <td>{{ $invoice['status'] }}</td>
                        <td class="num">{{ $invoice['gross_amount'] }}</td>
                        <td class="num">{{ $invoice['retention_amount'] }}</td>
                        <td class="num">{{ $invoice['net_amount'] }}</td>
                        <td class="num">{{ $invoice['received_amount'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p>Belum ada termin Approved maupun Paid pada tanggal acuan untuk proyek ini.</p>
    @endif
    <p>Termin diterima total: <strong>{{ $report['termin_received_total'] }} {{ $report['currency_code'] }}</strong></p>

    <h2>Retensi ({{ $report['currency_code'] }})</h2>
    <table>
        <tr><th>Retensi tertahan</th><td class="num">{{ $report['retention_held_amount'] }}</td></tr>
        <tr><th>Retensi dilepas s.d. tanggal acuan</th><td class="num">{{ $report['retention_released_amount'] }}</td></tr>
        <tr><th>Retensi sisa</th><td class="num">{{ $report['retention_outstanding_amount'] }}</td></tr>
    </table>
</body>
</html>
