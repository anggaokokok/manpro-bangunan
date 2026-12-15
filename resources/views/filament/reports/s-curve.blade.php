<x-filament-panels::page>
    {{ $this->form }}

    @if ($sCurve)
        <style>
            .md-sc-title { margin: 0; font-size: 1.125rem; font-weight: 600; line-height: 1.35; color: #111827; overflow-wrap: anywhere; }
            .dark .md-sc-title { color: #f3f4f6; }
            .md-sc-chip { display: inline-block; margin-left: .5rem; padding: .125rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; vertical-align: middle; background: #f3f4f6; color: #374151; }
            .dark .md-sc-chip { background: #374151; color: #e5e7eb; }
            .md-sc-meta { margin: .25rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-sc-meta { color: #9ca3af; }
            .md-sc-cards { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; margin-top: 1rem; }
            @media (min-width: 1024px) { .md-sc-cards { grid-template-columns: repeat(4, 1fr); } }
            .md-sc-card { min-width: 0; }
            .md-sc-card-label { font-size: .875rem; font-weight: 500; color: #6b7280; }
            .dark .md-sc-card-label { color: #9ca3af; }
            .md-sc-card-value { margin: .375rem 0 0; font-size: 1.375rem; font-weight: 700; line-height: 1.25; color: #111827; overflow-wrap: anywhere; }
            .dark .md-sc-card-value { color: #f3f4f6; }
            .md-sc-card-badge { margin-top: .5rem; }
            .md-sc-table-wrap { margin-top: 1.25rem; overflow-x: auto; }
            .md-sc-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
            .md-sc-table th { padding: .5rem .75rem .5rem 0; text-align: left; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
            .dark .md-sc-table th { color: #f3f4f6; border-bottom-color: #374151; }
            .md-sc-table td { padding: .5rem .75rem .5rem 0; color: #111827; border-bottom: 1px solid #f3f4f4; vertical-align: top; }
            .dark .md-sc-table td { color: #e5e7eb; border-bottom-color: #1f2937; }
            .md-sc-num { text-align: right; white-space: nowrap; }
            .md-sc-table th.md-sc-num { text-align: right; }
            .md-sc-track { position: relative; height: .625rem; min-width: 8rem; border-radius: 9999px; background: #e5e7eb; overflow: hidden; }
            .dark .md-sc-track { background: #374151; }
            .md-sc-planned { position: absolute; top: 0; bottom: 0; left: 0; background: #9ca3af; }
            .dark .md-sc-planned { background: #6b7280; }
            .md-sc-fill { position: absolute; top: 0; bottom: 0; left: 0; border-radius: 9999px; }
            .md-sc-fill-neutral { background: #64748b; }
            .dark .md-sc-fill-neutral { background: #94a3b8; }
            .md-sc-fill-success { background: #16a34a; }
            .dark .md-sc-fill-success { background: #22c55e; }
            .md-sc-fill-danger { background: #dc2626; }
            .dark .md-sc-fill-danger { background: #f87171; }
            .md-sc-fill-warning { background: #d97706; }
            .dark .md-sc-fill-warning { background: #f59e0b; }
            .md-sc-empty { margin: 1rem 0 0; font-size: .875rem; color: #6b7280; }
            .dark .md-sc-empty { color: #9ca3af; }
            @media (max-width: 639.98px) {
                .md-sc-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
                .md-sc-table tr { display: block; margin-bottom: 1rem; padding: .75rem; border: 1px solid #e5e7eb; border-radius: .75rem; }
                .dark .md-sc-table tr { border-color: #374151; }
                .md-sc-table td { display: block; padding: .375rem 0; border-bottom: 0; text-align: right; white-space: normal; }
                .md-sc-table td::before { content: attr(data-label); float: left; font-weight: 600; color: #6b7280; }
                .dark .md-sc-table td::before { color: #9ca3af; }
                .md-sc-table td.md-sc-date { text-align: left; }
                .md-sc-table td.md-sc-date::before { content: none; }
            }
        </style>

        @php
            $currency = (string) $sCurve['currency_code'];
            $deviation = $sCurve['deviation'];
            $hasBaseline = $sCurve['rab_revision_id'] !== null;
            $scheduleCmp = $hasBaseline ? bccomp((string) $deviation['schedule_variance_percent'], '0', 4) : null;
            $scheduleBadge = ! $hasBaseline
                ? ['color' => 'gray', 'label' => 'Belum ada baseline RAB Approved']
                : match ($scheduleCmp) {
                    -1 => ['color' => 'danger', 'label' => 'Tertinggal '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $deviation['schedule_variance_percent']))],
                    1 => ['color' => 'success', 'label' => 'Lebih maju '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $deviation['schedule_variance_percent'])],
                    default => ['color' => 'warning', 'label' => 'Sesuai rencana'],
                };
            $costCmp = bccomp((string) $deviation['cost_variance_amount'], '0', 2);
            $costBadge = match (true) {
                $costCmp > 0 => ['color' => 'success', 'label' => 'Hemat '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $deviation['cost_variance_amount']), $currency)],
                $costCmp < 0 => ['color' => 'danger', 'label' => 'Melebihi anggaran '.\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money(\App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::absolute((string) $deviation['cost_variance_amount']), $currency)],
                default => ['color' => 'warning', 'label' => 'Sesuai anggaran'],
            };
        @endphp

        <x-filament::section>
            <h3 class="md-sc-title">{{ $projectLabel ?? 'Kurva-S' }}<span class="md-sc-chip">{{ $currency }}</span></h3>
            <p class="md-sc-meta">Tanggal acuan: {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::dateId((string) $deviation['as_of']) }}</p>

            <div class="md-sc-cards">
                <div class="md-sc-card">
                    <span class="md-sc-card-label">Rencana kumulatif</span>
                    <p class="md-sc-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $deviation['planned_cumulative_percent']) }}</p>
                </div>
                <div class="md-sc-card">
                    <span class="md-sc-card-label">Aktual kumulatif</span>
                    <p class="md-sc-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $deviation['actual_cumulative_percent']) }}</p>
                </div>
                <div class="md-sc-card">
                    <span class="md-sc-card-label">Deviasi Jadwal</span>
                    <p class="md-sc-card-value">{{ $hasBaseline ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::signedPercent((string) $deviation['schedule_variance_percent']) : '—' }}</p>
                    <div class="md-sc-card-badge">
                        <x-filament::badge :color="$scheduleBadge['color']">{{ $scheduleBadge['label'] }}</x-filament::badge>
                    </div>
                </div>
                <div class="md-sc-card">
                    <span class="md-sc-card-label">Deviasi Biaya</span>
                    <p class="md-sc-card-value">{{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $deviation['cost_variance_amount'], $currency) }}</p>
                    <div class="md-sc-card-badge">
                        <x-filament::badge :color="$costBadge['color']">{{ $costBadge['label'] }}</x-filament::badge>
                    </div>
                </div>
            </div>

            @if ($curveRows)
                <div class="md-sc-table-wrap">
                    <table class="md-sc-table">
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th class="md-sc-num">Rencana kumulatif</th>
                                <th class="md-sc-num">Aktual kumulatif</th>
                                <th>Selisih</th>
                                <th>Visual</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($curveRows as $row)
                                @php
                                    $fillClass = $row['difference_percent'] === null
                                        ? 'md-sc-fill-neutral'
                                        : match (bccomp((string) $row['difference_percent'], '0', 4)) {
                                            -1 => 'md-sc-fill-danger',
                                            1 => 'md-sc-fill-success',
                                            default => 'md-sc-fill-warning',
                                        };
                                @endphp
                                <tr>
                                    <td data-label="Tanggal" class="md-sc-date">{{ $row['date_label'] }}</td>
                                    <td data-label="Rencana kumulatif" class="md-sc-num">{{ $row['planned_cumulative_percent'] !== null ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $row['planned_cumulative_percent']) : '—' }}</td>
                                    <td data-label="Aktual kumulatif" class="md-sc-num">{{ $row['actual_cumulative_percent'] !== null ? \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $row['actual_cumulative_percent']) : '—' }}</td>
                                    <td data-label="Selisih">
                                        @if ($row['difference_badge_label'] !== null)
                                            <x-filament::badge :color="$row['difference_badge_color']">{{ $row['difference_badge_label'] }} ({{ $row['difference_label'] }})</x-filament::badge>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td data-label="Visual">
                                        <div class="md-sc-track" aria-hidden="true">
                                            <div class="md-sc-planned" style="width: {{ $row['planned_width'] ?? '0' }}%"></div>
                                            <div class="md-sc-fill {{ $fillClass }}" style="width: {{ $row['actual_width'] ?? '0' }}%"></div>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="md-sc-empty">Proyek ini belum memiliki kurva-S rencana maupun progres Approved pada revisi berjalan.</p>
            @endif
        </x-filament::section>
    @elseif ($sCurveError)
        <style>
            .md-sc-error { padding: .75rem 1rem; border-radius: .75rem; font-size: .875rem; color: #991b1b; background: #fef2f2; }
            .dark .md-sc-error { color: #fca5a5; background: #450a0a; }
        </style>
        <p class="md-sc-error">{{ $sCurveError }}</p>
    @else
        <style>
            .md-sc-empty { font-size: .875rem; color: #6b7280; }
            .dark .md-sc-empty { color: #9ca3af; }
        </style>
        <p class="md-sc-empty">Pilih proyek terlebih dahulu untuk melihat kurva-S aktual, kurva rencana, dan deviasi jadwal serta biaya proyek.</p>
    @endif
</x-filament-panels::page>
