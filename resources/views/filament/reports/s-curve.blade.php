<x-filament-panels::page>
    {{ $this->form }}

    @if ($sCurve)
        <div class="fi-section rounded-xl border border-gray-200 dark:border-white/10 p-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Mata uang proyek: {{ $sCurve['currency_code'] }}
                &middot; Tanggal acuan: <strong>{{ $sCurve['deviation']['as_of'] }}</strong>
                &middot; Rencana kumulatif: <strong>{{ $sCurve['deviation']['planned_cumulative_percent'] }}</strong>
                &middot; Aktual kumulatif: <strong>{{ $sCurve['deviation']['actual_cumulative_percent'] }}</strong>
                &middot; Deviasi jadwal: <strong>{{ $sCurve['deviation']['schedule_variance_percent'] }}</strong>
                &middot; Deviasi biaya (budget - aktual): <strong>{{ $sCurve['deviation']['cost_variance_amount'] }}</strong>
                {{ $sCurve['currency_code'] }}
            </p>

            @if ($curveRows)
                <div class="overflow-x-auto mt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left border-b border-gray-200 dark:border-white/10">
                                <th class="py-2 pr-3">Tanggal</th>
                                <th class="py-2 pr-3 text-right">Rencana kumulatif (%)</th>
                                <th class="py-2 pr-3 text-right">Aktual kumulatif (%)</th>
                                <th class="py-2 text-right">Selisih pada tanggal sama (%)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($curveRows as $row)
                                <tr class="border-b border-gray-100 dark:border-white/5">
                                    <td class="py-2 pr-3">{{ $row['curve_date'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $row['planned_cumulative_percent'] ?? '-' }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $row['actual_cumulative_percent'] ?? '-' }}</td>
                                    <td class="py-2 text-right">{{ $row['difference_percent'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400 mt-4">
                    Proyek ini belum memiliki kurva-S rencana maupun progres Approved pada revisi berjalan.
                </p>
            @endif
        </div>
    @elseif ($sCurveError)
        <p class="text-sm text-red-600 dark:text-red-400">
            {{ $sCurveError }}
        </p>
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Pilih proyek terlebih dahulu untuk melihat kurva-S aktual, kurva rencana, dan deviasi jadwal serta biaya proyek.
        </p>
    @endif
</x-filament-panels::page>
