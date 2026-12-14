<x-filament-panels::page>
    {{ $this->form }}

    @if ($report)
        <div class="fi-section rounded-xl border border-gray-200 dark:border-white/10 p-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                <strong>{{ $report['project_code'] }}</strong> &middot; {{ $report['project_name'] }}
                &middot; Klien: <strong>{{ $report['client_name'] ?? '-' }}</strong>
                &middot; Mata uang proyek: {{ $report['currency_code'] }}
                &middot; Tanggal acuan: <strong>{{ $report['as_of'] }}</strong>
            </p>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-2">
                Aktual kumulatif: <strong>{{ $report['actual_cumulative_percent'] }}%</strong>
                &middot; Rencana kumulatif: <strong>{{ $report['planned_cumulative_percent'] }}%</strong>
                &middot; Deviasi jadwal: <strong>{{ $report['schedule_variance_percent'] ?? '-' }}</strong>
                &middot; Deviasi biaya (budget - aktual): <strong>{{ $report['cost_variance_amount'] }} {{ $report['currency_code'] }}</strong>
            </p>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-2">
                Termin diterima total: <strong>{{ $report['termin_received_total'] }} {{ $report['currency_code'] }}</strong>
                &middot; Retensi tertahan: <strong>{{ $report['retention_held_amount'] }} {{ $report['currency_code'] }}</strong>
                &middot; Retensi dilepas: <strong>{{ $report['retention_released_amount'] }} {{ $report['currency_code'] }}</strong>
                &middot; Retensi sisa: <strong>{{ $report['retention_outstanding_amount'] }} {{ $report['currency_code'] }}</strong>
            </p>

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
            <div class="overflow-x-auto mt-4">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left border-b border-gray-200 dark:border-white/10">
                            <th class="py-2 pr-3" colspan="2">Budget vs aktual ({{ $report['currency_code'] }})</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['budget_actual_totals'] as $key => $value)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pr-3">{{ $totalLabels[$key] ?? $key }}</td>
                                <td class="py-2 text-right">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($report['invoices'])
                <div class="overflow-x-auto mt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left border-b border-gray-200 dark:border-white/10">
                                <th class="py-2 pr-3">Nomor invoice</th>
                                <th class="py-2 pr-3">Tanggal</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 pr-3 text-right">Bruto ({{ $report['currency_code'] }})</th>
                                <th class="py-2 pr-3 text-right">Retensi ({{ $report['currency_code'] }})</th>
                                <th class="py-2 pr-3 text-right">Neto ({{ $report['currency_code'] }})</th>
                                <th class="py-2 text-right">Diterima ({{ $report['currency_code'] }})</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['invoices'] as $invoice)
                                <tr class="border-b border-gray-100 dark:border-white/5">
                                    <td class="py-2 pr-3">{{ $invoice['invoice_number'] ?? '-' }}</td>
                                    <td class="py-2 pr-3">{{ $invoice['invoice_date'] }}</td>
                                    <td class="py-2 pr-3">{{ $invoice['status'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $invoice['gross_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $invoice['retention_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $invoice['net_amount'] }}</td>
                                    <td class="py-2 text-right">{{ $invoice['received_amount'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400 mt-4">
                    Belum ada termin Approved maupun Paid pada tanggal acuan untuk proyek ini.
                </p>
            @endif
        </div>
    @elseif ($reportError)
        <p class="text-sm text-red-600 dark:text-red-400">
            {{ $reportError }}
        </p>
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Pilih proyek terlebih dahulu untuk melihat laporan owner dan mengunduh PDF resminya.
        </p>
    @endif
</x-filament-panels::page>
