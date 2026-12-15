<x-filament-panels::page>
    {{ $this->form }}

    @if ($budgetActual)
        <style>
            .md-ba-title { margin: 0; font-size: 1.125rem; font-weight: 600; line-height: 1.35; color: #111827; overflow-wrap: anywhere; }
            .dark .md-ba-title { color: #f3f4f6; }
            .md-ba-chip { display: inline-block; margin-left: .5rem; padding: .125rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; vertical-align: middle; background: #f3f4f6; color: #374151; }
            .dark .md-ba-chip { background: #374151; color: #e5e7eb; }
            .md-ba-meta { margin: .25rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-ba-meta { color: #9ca3af; }
            .md-ba-cards { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; margin-top: 1rem; }
            @media (min-width: 1024px) { .md-ba-cards { grid-template-columns: repeat(4, 1fr); } }
            .md-ba-card { min-width: 0; }
            .md-ba-card-label { font-size: .875rem; font-weight: 500; color: #6b7280; }
            .dark .md-ba-card-label { color: #9ca3af; }
            .md-ba-card-value { margin: .375rem 0 0; font-size: 1.25rem; font-weight: 700; line-height: 1.25; color: #111827; overflow-wrap: anywhere; }
            .dark .md-ba-card-value { color: #f3f4f6; }
            .md-ba-card-note { margin: .25rem 0 0; font-size: .8125rem; color: #6b7280; }
            .dark .md-ba-card-note { color: #9ca3af; }
            .md-ba-card-badge { margin-top: .5rem; }
            .md-ba-table-wrap { margin-top: 1.25rem; overflow-x: auto; }
            .md-ba-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
            .md-ba-table th { padding: .5rem .75rem .5rem 0; text-align: left; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
            .dark .md-ba-table th { color: #f3f4f6; border-bottom-color: #374151; }
            .md-ba-table td { padding: .5rem .75rem .5rem 0; color: #111827; border-bottom: 1px solid #f3f4f4; vertical-align: top; }
            .dark .md-ba-table td { color: #e5e7eb; border-bottom-color: #1f2937; }
            .md-ba-num { text-align: right; white-space: nowrap; }
            .md-ba-table th.md-ba-num { text-align: right; }
            .md-ba-total td { font-weight: 700; }
            .md-ba-bar { display: block; height: .5rem; margin-top: .375rem; border-radius: 9999px; background: #e5e7eb; overflow: hidden; }
            .dark .md-ba-bar { background: #374151; }
            .md-ba-bar-fill { display: block; height: 100%; border-radius: 9999px; }
            .md-ba-fill-success { background: #16a34a; }
            .dark .md-ba-fill-success { background: #22c55e; }
            .md-ba-fill-danger { background: #dc2626; }
            .dark .md-ba-fill-danger { background: #f87171; }
            .md-ba-fill-warning { background: #d97706; }
            .dark .md-ba-fill-warning { background: #f59e0b; }
            .md-ba-share { display: block; margin-top: .25rem; font-size: .75rem; color: #6b7280; }
            .dark .md-ba-share { color: #9ca3af; }
            .md-ba-empty { margin: 1rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-ba-empty { color: #9ca3af; }
            @media (max-width: 639.98px) {
                .md-ba-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
                .md-ba-table tr { display: block; margin-bottom: 1rem; padding: .75rem; border: 1px solid #e5e7eb; border-radius: .75rem; }
                .dark .md-ba-table tr { border-color: #374151; }
                .md-ba-table td { display: block; padding: .375rem 0; border-bottom: 0; text-align: right; white-space: normal; }
                .md-ba-table td::before { content: attr(data-label); float: left; font-weight: 600; color: #6b7280; }
                .dark .md-ba-table td::before { color: #9ca3af; }
                .md-ba-table td.md-ba-total-label { text-align: left; }
                .md-ba-table td.md-ba-total-label::before { content: none; }
            }
        </style>

        @php
            $currency = (string) $budgetActual['currency_code'];
            $totals = $budgetActual['totals'];
            $varianceCmp = bccomp((string) $totals['variance_amount'], '0', 2);
            $varianceBadge = match (true) {
                $varianceCmp > 0 => ['color' => 'success', 'label' => 'Hemat '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $totals['variance_amount']), $currency)],
                $varianceCmp < 0 => ['color' => 'danger', 'label' => 'Melebihi anggaran '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $totals['variance_amount']), $currency)],
                default => ['color' => 'warning', 'label' => 'Sesuai anggaran'],
            };
        @endphp

        <x-filament::section>
            <h3 class="md-ba-title">{{ $projectLabel ?? 'Budget vs Aktual' }}<span class="md-ba-chip">{{ $currency }}</span></h3>
            @if ($budgetActual['rab_revision_id'] !== null)
                <p class="md-ba-meta">Revisi RAB #{{ $budgetActual['rab_revision_id'] }}</p>
            @endif

            <div class="md-ba-cards">
                <div class="md-ba-card">
                    <span class="md-ba-card-label">Anggaran</span>
                    <p class="md-ba-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['budget_amount'], $currency) }}</p>
                </div>
                <div class="md-ba-card">
                    <span class="md-ba-card-label">Aktual</span>
                    <p class="md-ba-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['actual_amount'], $currency) }}</p>
                </div>
                <div class="md-ba-card">
                    <span class="md-ba-card-label">Varian</span>
                    <p class="md-ba-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['variance_amount'], $currency) }}</p>
                    <div class="md-ba-card-badge">
                        <x-filament::badge :color="$varianceBadge['color']">{{ $varianceBadge['label'] }}</x-filament::badge>
                    </div>
                </div>
                <div class="md-ba-card">
                    <span class="md-ba-card-label">Overhead proyek</span>
                    <p class="md-ba-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $budgetActual['overhead_amount'], $currency) }}</p>
                    <p class="md-ba-card-note">level proyek, di luar item RAB</p>
                </div>
            </div>

            @if ($budgetActual['items'])
                <div class="md-ba-table-wrap">
                    <table class="md-ba-table">
                        <thead>
                            <tr>
                                <th>Kode/Nama</th>
                                <th class="md-ba-num">Anggaran</th>
                                <th class="md-ba-num">Material</th>
                                <th class="md-ba-num">Subkontraktor</th>
                                <th class="md-ba-num">Upah</th>
                                <th class="md-ba-num">Kas langsung</th>
                                <th class="md-ba-num">Aktual</th>
                                <th class="md-ba-num">Selisih</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($budgetActual['items'] as $item)
                                @php
                                    $itemShare = \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::sharePercent((string) $item['actual_amount'], (string) $item['budget_amount']);
                                    $itemWidth = \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::clampPercent($itemShare) ?? '0';
                                    $itemCmp = bccomp((string) $item['variance_amount'], '0', 2);
                                    $itemFill = $itemCmp > 0 ? 'md-ba-fill-success' : ($itemCmp < 0 ? 'md-ba-fill-danger' : 'md-ba-fill-warning');
                                @endphp
                                <tr>
                                    <td data-label="Kode/Nama"><strong>{{ $item['rab_code'] }}</strong> {{ $item['rab_name'] }}</td>
                                    <td data-label="Anggaran" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['budget_amount'], $currency) }}</td>
                                    <td data-label="Material" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['material_actual_amount'], $currency) }}</td>
                                    <td data-label="Subkontraktor" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['subcontractor_actual_amount'], $currency) }}</td>
                                    <td data-label="Upah" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['payroll_actual_amount'], $currency) }}</td>
                                    <td data-label="Kas langsung" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['direct_cash_amount'], $currency) }}</td>
                                    <td data-label="Aktual" class="md-ba-num">
                                        {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['actual_amount'], $currency) }}
                                        <span class="md-ba-bar" aria-hidden="true"><span class="md-ba-bar-fill {{ $itemFill }}" style="width: {{ $itemWidth }}%"></span></span>
                                        <span class="md-ba-share">{{ $itemShare !== null ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent($itemShare) : '—' }}</span>
                                    </td>
                                    <td data-label="Selisih" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $item['variance_amount'], $currency) }}</td>
                                </tr>
                            @endforeach
                            @php
                                $totalShare = \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::sharePercent((string) $totals['actual_amount'], (string) $totals['budget_amount']);
                                $totalWidth = \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::clampPercent($totalShare) ?? '0';
                                $totalFill = $varianceCmp > 0 ? 'md-ba-fill-success' : ($varianceCmp < 0 ? 'md-ba-fill-danger' : 'md-ba-fill-warning');
                            @endphp
                            <tr class="md-ba-total">
                                <td data-label="" class="md-ba-total-label">Total</td>
                                <td data-label="Anggaran" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['budget_amount'], $currency) }}</td>
                                <td data-label="Material" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['material_actual_amount'], $currency) }}</td>
                                <td data-label="Subkontraktor" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['subcontractor_actual_amount'], $currency) }}</td>
                                <td data-label="Upah" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['payroll_actual_amount'], $currency) }}</td>
                                <td data-label="Kas langsung" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['direct_cash_amount'], $currency) }}</td>
                                <td data-label="Aktual" class="md-ba-num">
                                    {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['actual_amount'], $currency) }}
                                    <span class="md-ba-bar" aria-hidden="true"><span class="md-ba-bar-fill {{ $totalFill }}" style="width: {{ $totalWidth }}%"></span></span>
                                    <span class="md-ba-share">{{ $totalShare !== null ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent($totalShare) : '—' }}</span>
                                </td>
                                <td data-label="Selisih" class="md-ba-num">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $totals['variance_amount'], $currency) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            @else
                <p class="md-ba-empty">Proyek ini belum memiliki revisi RAB Approved berjalan.</p>
            @endif
        </x-filament::section>
    @elseif ($budgetActualError)
        <style>
            .md-ba-error { padding: .75rem 1rem; border-radius: .75rem; font-size: .875rem; color: #991b1b; background: #fef2f2; }
            .dark .md-ba-error { color: #fca5a5; background: #450a0a; }
        </style>
        <p class="md-ba-error">{{ $budgetActualError }}</p>
    @else
        <style>
            .md-ba-empty { font-size: .875rem; color: #6b7280; }
            .dark .md-ba-empty { color: #9ca3af; }
        </style>
        <p class="md-ba-empty">Pilih proyek terlebih dahulu untuk melihat budget vs actual per item RAB dan overhead proyek.</p>
    @endif
</x-filament-panels::page>
