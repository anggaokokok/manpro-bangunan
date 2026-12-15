<x-filament-widgets::widget>
    <x-filament::section>
        <style>
            .md-attn-heading { margin: 0 0 .75rem; font-size: .9375rem; font-weight: 600; color: #111827; }
            .dark .md-attn-heading { color: #f3f4f6; }
            .md-attn-list { display: grid; grid-template-columns: 1fr; gap: 1rem; }
            @media (min-width: 1024px) { .md-attn-list { grid-template-columns: repeat(2, 1fr); } }
            .md-attn-card { min-width: 0; padding: 1rem; border: 1px solid #e5e7eb; border-radius: .75rem; }
            .dark .md-attn-card { border-color: #374151; }
            .md-attn-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: .5rem .75rem; }
            .md-attn-title { margin: 0; font-size: .9375rem; font-weight: 600; line-height: 1.4; color: #111827; overflow-wrap: anywhere; }
            .dark .md-attn-title { color: #f3f4f6; }
            .md-attn-chip { display: inline-block; margin-left: .375rem; padding: .0625rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; vertical-align: middle; background: #f3f4f6; color: #374151; }
            .dark .md-attn-chip { background: #374151; color: #e5e7eb; }
            .md-attn-badges { display: flex; flex-wrap: wrap; gap: .375rem; }
            .md-attn-track { position: relative; height: .625rem; margin-top: .75rem; border-radius: 9999px; background: #e5e7eb; overflow: hidden; }
            .dark .md-attn-track { background: #374151; }
            .md-attn-planned { position: absolute; top: 0; bottom: 0; left: 0; background: #9ca3af; }
            .dark .md-attn-planned { background: #6b7280; }
            .md-attn-fill { position: absolute; top: 0; bottom: 0; left: 0; border-radius: 9999px; }
            .md-attn-fill-success { background: #16a34a; }
            .dark .md-attn-fill-success { background: #22c55e; }
            .md-attn-fill-danger { background: #dc2626; }
            .dark .md-attn-fill-danger { background: #f87171; }
            .md-attn-bar-text { margin: .375rem 0 0; font-size: .8125rem; color: #6b7280; }
            .dark .md-attn-bar-text { color: #9ca3af; }
            .md-attn-meta { margin: .625rem 0 0; font-size: .8125rem; line-height: 1.5; color: #6b7280; }
            .dark .md-attn-meta { color: #9ca3af; }
            .md-attn-meta-danger { color: #dc2626; font-weight: 600; }
            .dark .md-attn-meta-danger { color: #f87171; }
            .md-attn-error { margin: 0; font-size: .875rem; color: #dc2626; }
            .dark .md-attn-error { color: #f87171; }
            .md-attn-empty { margin: 0; font-size: .875rem; color: #6b7280; }
            .dark .md-attn-empty { color: #9ca3af; }
        </style>

        <p class="md-attn-heading">Proyek perlu perhatian</p>

        @if ($attentionError)
            <p class="md-attn-error">{{ $attentionError }}</p>
        @elseif ($attentionProjects)
            <div class="md-attn-list">
                @foreach ($attentionProjects as $row)
                    @php
                        $isBehind = $row['schedule_variance_percent'] !== null
                            && bccomp((string) $row['schedule_variance_percent'], '0', 4) < 0;
                        $metaParts = [];
                        if (filled($row['last_invoice_number'])) {
                            $metaParts[] = 'Termin terakhir '.$row['last_invoice_number'].' ('.$row['last_invoice_date_label'].')';
                        }
                        $overdueLabel = null;
                        if ($row['days_remaining'] !== null && $row['end_date_label'] !== null) {
                            if ($row['days_remaining'] > 0) {
                                $metaParts[] = 'Berakhir '.$row['end_date_label'].' · sisa '.$row['days_remaining'].' hari';
                            } elseif ($row['days_remaining'] === 0) {
                                $metaParts[] = 'Berakhir hari ini '.$row['end_date_label'];
                            } else {
                                $overdueLabel = 'Lewat '.abs($row['days_remaining']).' hari';
                            }
                        }
                    @endphp
                    <article class="md-attn-card">
                        <div class="md-attn-head">
                            <p class="md-attn-title">{{ $row['project_code'] }} — {{ $row['project_name'] }}<span class="md-attn-chip">{{ $row['currency_code'] }}</span></p>
                            <div class="md-attn-badges">
                                <x-filament::badge :color="$row['schedule_badge']['color']">{{ $row['schedule_badge']['label'] }}</x-filament::badge>
                                <x-filament::badge :color="$row['cost_badge']['color']">{{ $row['cost_badge']['label'] }}</x-filament::badge>
                                @if ($row['pending_approval_count'] > 0)
                                    <x-filament::badge color="warning">{{ $row['pending_approval_count'] }} approval pending</x-filament::badge>
                                @endif
                            </div>
                        </div>

                        @if ($row['schedule_variance_percent'] !== null)
                            <div class="md-attn-track" aria-hidden="true">
                                <div class="md-attn-planned" style="width: {{ $row['planned_width'] }}%"></div>
                                <div class="md-attn-fill {{ $isBehind ? 'md-attn-fill-danger' : 'md-attn-fill-success' }}" style="width: {{ $row['actual_width'] }}%"></div>
                            </div>
                            <p class="md-attn-bar-text">Aktual {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $row['actual_cumulative_percent']) }} · Rencana {{ \App\Domains\Reports\Filament\Widgets\Support\DashboardFormat::percent((string) $row['planned_percent']) }}</p>
                        @endif

                        @if ($metaParts !== [] || $overdueLabel !== null)
                            <p class="md-attn-meta">
                                {{ implode(' · ', $metaParts) }}@if ($metaParts !== [] && $overdueLabel !== null) · @endif@if ($overdueLabel !== null)<span class="md-attn-meta-danger">{{ $overdueLabel }}</span>@endif
                            </p>
                        @endif
                    </article>
                @endforeach
            </div>
        @else
            <p class="md-attn-empty">Belum ada proyek aktif yang terbaca.</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
