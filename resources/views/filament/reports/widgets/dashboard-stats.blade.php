<x-filament-widgets::widget>
    <x-filament::section>
        @if ($summary)
            <style>
                .md-stats-header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: .75rem 1rem; margin-bottom: 1rem; }
                .md-stats-title { margin: 0; font-size: 1.125rem; font-weight: 600; line-height: 1.35; color: #111827; }
                .dark .md-stats-title { color: #f3f4f6; }
                .md-stats-sub { margin: .25rem 0 0; font-size: .875rem; color: #6b7280; }
                .dark .md-stats-sub { color: #9ca3af; }
                .md-stats-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
                .md-stats-action { display: inline-block; padding: .375rem .75rem; border: 1px solid #d1d5db; border-radius: 9999px; font-size: .8125rem; font-weight: 600; color: #92400e; background: #fffbeb; text-decoration: none; }
                .md-stats-action:hover { background: #fef3c7; }
                .dark .md-stats-action { border-color: #4b5563; color: #fcd34d; background: #374151; }
                .dark .md-stats-action:hover { background: #4b5563; }
                .md-stats-grid { display: grid; grid-template-columns: 1fr; gap: 1rem; }
                @media (min-width: 640px) { .md-stats-grid { grid-template-columns: repeat(2, 1fr); } }
                @media (min-width: 1024px) { .md-stats-grid { grid-template-columns: repeat(3, 1fr); } }
                .md-stats-card { min-width: 0; }
                .md-stats-card-head { display: flex; align-items: center; gap: .5rem; }
                .md-stats-icon { width: 1.25rem; height: 1.25rem; flex: none; color: #d97706; }
                .dark .md-stats-icon { color: #f59e0b; }
                .md-stats-label { font-size: .875rem; font-weight: 500; color: #6b7280; }
                .dark .md-stats-label { color: #9ca3af; }
                .md-stats-value { margin: .375rem 0 0; font-size: 1.375rem; font-weight: 700; line-height: 1.25; color: #111827; overflow-wrap: anywhere; }
                .dark .md-stats-value { color: #f3f4f6; }
                .md-stats-note { margin: .25rem 0 0; font-size: .8125rem; color: #6b7280; }
                .dark .md-stats-note { color: #9ca3af; }
                .md-stats-chip { display: inline-block; margin: .375rem .375rem 0 0; padding: .125rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; background: #f3f4f6; color: #374151; }
                .dark .md-stats-chip { background: #374151; color: #e5e7eb; }
            </style>

            @php
                $moneyCard = static function (array $amounts): array {
                    if ($amounts === []) {
                        return ['primary' => '—', 'secondary' => []];
                    }
                    $primaryCurrency = array_key_exists('IDR', $amounts) ? 'IDR' : array_key_first($amounts);
                    $secondary = [];
                    foreach ($amounts as $currency => $amount) {
                        if ((string) $currency !== (string) $primaryCurrency) {
                            $secondary[] = \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $amount, (string) $currency);
                        }
                    }

                    return [
                        'primary' => \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::money((string) $amounts[$primaryCurrency], (string) $primaryCurrency),
                        'secondary' => $secondary,
                    ];
                };
                $contractCard = $moneyCard($summary['contract_value_by_currency']);
                $cashCard = $moneyCard($summary['cash_in_current_month_by_currency']);
                $receivableCard = $moneyCard($summary['receivable_by_currency']);
                $payableCard = $moneyCard($summary['payable_by_currency']);
            @endphp

            <div class="md-stats-header">
                <div>
                    <h3 class="md-stats-title">Ringkasan Direksi</h3>
                    <p class="md-stats-sub">{{ $userName }} · {{ $companyLabel }}@if ($asOfLabel) · {{ $asOfLabel }}@endif</p>
                </div>
                @if (! empty($quickActions))
                    <div class="md-stats-actions">
                        @foreach ($quickActions as $action)
                            <a href="{{ $action['url'] }}" class="md-stats-action">{{ $action['label'] }}</a>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="md-stats-grid">
                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-briefcase" class="md-stats-icon" />
                        <span class="md-stats-label">Proyek Aktif</span>
                    </div>
                    <p class="md-stats-value">{{ $summary['active_project_count'] }}</p>
                </div>

                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-banknotes" class="md-stats-icon" />
                        <span class="md-stats-label">Nilai Kontrak</span>
                    </div>
                    <p class="md-stats-value">{{ $contractCard['primary'] }}</p>
                    @foreach ($contractCard['secondary'] as $secondary)
                        <span class="md-stats-chip">{{ $secondary }}</span>
                    @endforeach
                </div>

                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-wallet" class="md-stats-icon" />
                        <span class="md-stats-label">Kas Masuk</span>
                    </div>
                    <p class="md-stats-value">{{ $cashCard['primary'] }}</p>
                    @foreach ($cashCard['secondary'] as $secondary)
                        <span class="md-stats-chip">{{ $secondary }}</span>
                    @endforeach
                    @if ($cashMonthLabel)
                        <p class="md-stats-note">Bulan {{ $cashMonthLabel }}</p>
                    @endif
                </div>

                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-clock" class="md-stats-icon" />
                        <span class="md-stats-label">Piutang Termin</span>
                    </div>
                    <p class="md-stats-value">{{ $receivableCard['primary'] }}</p>
                    @foreach ($receivableCard['secondary'] as $secondary)
                        <span class="md-stats-chip">{{ $secondary }}</span>
                    @endforeach
                    <p class="md-stats-note">termin Approved belum diterima</p>
                </div>

                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-arrow-trending-down" class="md-stats-icon" />
                        <span class="md-stats-label">Hutang</span>
                    </div>
                    <p class="md-stats-value">{{ $payableCard['primary'] }}</p>
                    @foreach ($payableCard['secondary'] as $secondary)
                        <span class="md-stats-chip">{{ $secondary }}</span>
                    @endforeach
                    <p class="md-stats-note">belum dibayar</p>
                </div>

                <div class="md-stats-card">
                    <div class="md-stats-card-head">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="md-stats-icon" />
                        <span class="md-stats-label">Approval Pending</span>
                    </div>
                    <p class="md-stats-value">{{ $summary['pending_approval_count'] }}</p>
                </div>
            </div>
        @elseif ($summaryError)
            <style>
                .md-stats-error { margin: 0; font-size: .875rem; color: #dc2626; }
                .dark .md-stats-error { color: #f87171; }
            </style>
            <p class="md-stats-error">{{ $summaryError }}</p>
        @else
            <style>
                .md-stats-empty { margin: 0; font-size: .875rem; color: #6b7280; }
                .dark .md-stats-empty { color: #9ca3af; }
            </style>
            <p class="md-stats-empty">Kartu ringkasan tidak tersedia.</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
