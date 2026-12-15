<x-filament-panels::page>
    {{ $this->form }}

    @if ($report)
        <style>
            .md-or-title { margin: 0; font-size: 1.25rem; font-weight: 600; line-height: 1.35; color: #111827; overflow-wrap: anywhere; }
            .dark .md-or-title { color: #f3f4f6; }
            .md-or-chip { display: inline-block; margin-left: .5rem; padding: .125rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; vertical-align: middle; background: #f3f4f6; color: #374151; }
            .dark .md-or-chip { background: #374151; color: #e5e7eb; }
            .md-or-meta { margin: .375rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-or-meta { color: #9ca3af; }
            .md-or-section-label { margin: 1.25rem 0 0; font-size: .9375rem; font-weight: 600; color: #111827; }
            .dark .md-or-section-label { color: #f3f4f6; }
            .md-or-cards { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; margin-top: .75rem; }
            @media (min-width: 1024px) { .md-or-cards { grid-template-columns: repeat(4, 1fr); } }
            .md-or-card { min-width: 0; }
            .md-or-card-label { font-size: .875rem; font-weight: 500; color: #6b7280; }
            .dark .md-or-card-label { color: #9ca3af; }
            .md-or-card-value { margin: .375rem 0 0; font-size: 1.375rem; font-weight: 700; line-height: 1.25; color: #111827; overflow-wrap: anywhere; }
            .dark .md-or-card-value { color: #f3f4f6; }
            .md-or-termin-value { font-size: 1.625rem; }
            .md-or-card-badge { margin-top: .5rem; }
            .md-or-card-note { margin: .375rem 0 0; font-size: .8125rem; color: #6b7280; }
            .dark .md-or-card-note { color: #9ca3af; }
            .md-or-table-wrap { margin-top: 1.25rem; overflow-x: auto; }
            .md-or-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
            .md-or-table th { padding: .5rem .75rem .5rem 0; text-align: left; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
            .dark .md-or-table th { color: #f3f4f6; border-bottom-color: #374151; }
            .md-or-table td { padding: .5rem .75rem .5rem 0; color: #111827; border-bottom: 1px solid #f3f4f4; vertical-align: top; }
            .dark .md-or-table td { color: #e5e7eb; border-bottom-color: #1f2937; }
            .md-or-num { text-align: right; white-space: nowrap; }
            .md-or-table th.md-or-num { text-align: right; }
            .md-or-status { display: inline-block; padding: .125rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; background: #f3f4f6; color: #374151; }
            .dark .md-or-status { background: #374151; color: #e5e7eb; }
            .md-or-status-approved { background: #fef3c7; color: #92400e; }
            .dark .md-or-status-approved { background: #451a03; color: #fcd34d; }
            .md-or-status-paid { background: #dcfce7; color: #166534; }
            .dark .md-or-status-paid { background: #052e16; color: #86efac; }
            .md-or-empty { margin: 1rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-or-empty { color: #9ca3af; }
            @media (max-width: 639.98px) {
                .md-or-invoices thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
                .md-or-invoices tr { display: block; margin-bottom: 1rem; padding: .75rem; border: 1px solid #e5e7eb; border-radius: .75rem; }
                .dark .md-or-invoices tr { border-color: #374151; }
                .md-or-invoices td { display: block; padding: .375rem 0; border-bottom: 0; text-align: right; white-space: normal; }
                .md-or-invoices td::before { content: attr(data-label); float: left; font-weight: 600; color: #6b7280; }
                .dark .md-or-invoices td::before { color: #9ca3af; }
            }
        </style>

        @php
            $currency = (string) $report['currency_code'];
            $costCmp = bccomp((string) $report['cost_variance_amount'], '0', 2);
            $costBadge = match (true) {
                $costCmp > 0 => ['color' => 'success', 'label' => 'Hemat '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $report['cost_variance_amount']), $currency)],
                $costCmp < 0 => ['color' => 'danger', 'label' => 'Melebihi anggaran '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $report['cost_variance_amount']), $currency)],
                default => ['color' => 'warning', 'label' => 'Sesuai anggaran'],
            };
            $scheduleVariance = $report['schedule_variance_percent'];
            $scheduleCmp = $scheduleVariance !== null ? bccomp((string) $scheduleVariance, '0', 4) : null;
            $scheduleBadge = $scheduleVariance === null
                ? ['color' => 'gray', 'label' => 'Belum ada baseline RAB Approved']
                : match ($scheduleCmp) {
                    -1 => ['color' => 'danger', 'label' => 'Tertinggal '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $scheduleVariance))],
                    1 => ['color' => 'success', 'label' => 'Lebih maju '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $scheduleVariance)],
                    default => ['color' => 'warning', 'label' => 'Sesuai rencana'],
                };
            $totalLabels = [
                'budget_amount' => 'Anggaran',
                'material_actual_amount' => 'Aktual material',
                'subcontractor_actual_amount' => 'Aktual subkon',
                'payroll_actual_amount' => 'Aktual upah',
                'direct_cash_amount' => 'Kas langsung',
                'actual_amount' => 'Aktual total',
                'variance_amount' => 'Selisih anggaran (anggaran − aktual)',
            ];
        @endphp

        <x-filament::section>
            <h3 class="md-or-title">{{ $report['project_code'] }} — {{ $report['project_name'] }}<span class="md-or-chip">{{ $currency }}</span></h3>
            <p class="md-or-meta">Klien: {{ $report['client_name'] ?? '—' }} · Tanggal acuan: {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::dateId((string) $report['as_of']) }}@if ($report['rab_revision_id'] !== null) · Revisi RAB #{{ $report['rab_revision_id'] }}@endif</p>

            <p class="md-or-section-label">Progres</p>
            <div class="md-or-cards">
                <div class="md-or-card">
                    <span class="md-or-card-label">Aktual</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $report['actual_cumulative_percent']) }}</p>
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Rencana</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $report['planned_cumulative_percent']) }}</p>
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Deviasi jadwal</span>
                    <p class="md-or-card-value">{{ $scheduleVariance !== null ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::signedPercent((string) $scheduleVariance) : '—' }}</p>
                    <div class="md-or-card-badge">
                        <x-filament::badge :color="$scheduleBadge['color']">{{ $scheduleBadge['label'] }}</x-filament::badge>
                    </div>
                    @if ($scheduleVariance === null)
                        <p class="md-or-card-note">Belum ada baseline RAB Approved</p>
                    @endif
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Deviasi biaya</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $report['cost_variance_amount'], $currency) }}</p>
                    <div class="md-or-card-badge">
                        <x-filament::badge :color="$costBadge['color']">{{ $costBadge['label'] }}</x-filament::badge>
                    </div>
                </div>
            </div>

            <p class="md-or-section-label">Keuangan</p>
            <div class="md-or-cards">
                <div class="md-or-card">
                    <span class="md-or-card-label">Termin diterima total</span>
                    <p class="md-or-card-value md-or-termin-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $report['termin_received_total'], $currency) }}</p>
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Retensi tertahan</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $report['retention_held_amount'], $currency) }}</p>
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Retensi dilepas</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $report['retention_released_amount'], $currency) }}</p>
                </div>
                <div class="md-or-card">
                    <span class="md-or-card-label">Retensi sisa</span>
                    <p class="md-or-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $report['retention_outstanding_amount'], $currency) }}</p>
                </div>
            </div>

            <div class="md-or-table-wrap">
                <table class="md-or-table">
                    <thead>
                        <tr>
                            <th colspan="2">Anggaran vs aktual</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['budget_actual_totals'] as $key => $value)
                            <tr>
                                <td>{{ $totalLabels[$key] ?? $key }}</td>
                                <td class="md-or-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $value, $currency) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($report['invoices'])
                <div class="md-or-table-wrap">
                    <table class="md-or-table md-or-invoices">
                        <thead>
                            <tr>
                                <th>Nomor invoice</th>
                                <th>Tanggal</th>
                                <th>Status</th>
                                <th class="md-or-num">Gross</th>
                                <th class="md-or-num">Retensi</th>
                                <th class="md-or-num">Net</th>
                                <th class="md-or-num">Diterima</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['invoices'] as $invoice)
                                <tr>
                                    <td data-label="Nomor invoice">{{ $invoice['invoice_number'] ?? '—' }}</td>
                                    <td data-label="Tanggal">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::dateId((string) $invoice['invoice_date']) }}</td>
                                    <td data-label="Status"><span class="md-or-status {{ $invoice['status'] === 'Approved' ? 'md-or-status-approved' : ($invoice['status'] === 'Paid' ? 'md-or-status-paid' : '') }}">{{ $invoice['status'] }}</span></td>
                                    <td data-label="Gross" class="md-or-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $invoice['gross_amount'], $currency) }}</td>
                                    <td data-label="Retensi" class="md-or-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $invoice['retention_amount'], $currency) }}</td>
                                    <td data-label="Net" class="md-or-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $invoice['net_amount'], $currency) }}</td>
                                    <td data-label="Diterima" class="md-or-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $invoice['received_amount'], $currency) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="md-or-empty">Belum ada termin Approved maupun Paid pada tanggal acuan untuk proyek ini.</p>
            @endif
        </x-filament::section>
    @elseif ($reportError)
        <style>
            .md-or-error { padding: .75rem 1rem; border-radius: .75rem; font-size: .875rem; color: #991b1b; background: #fef2f2; }
            .dark .md-or-error { color: #fca5a5; background: #450a0a; }
        </style>
        <p class="md-or-error">{{ $reportError }}</p>
    @else
        <style>
            .md-or-empty { font-size: .875rem; color: #6b7280; }
            .dark .md-or-empty { color: #9ca3af; }
        </style>
        <p class="md-or-empty">Pilih proyek terlebih dahulu untuk melihat laporan owner dan mengunduh PDF resminya.</p>
    @endif
</x-filament-panels::page>
