<x-filament-widgets::widget>
    <x-filament::section>
        <p class="text-sm font-medium mb-3">Proyek perlu perhatian</p>

        @if ($attentionError)
            <p class="text-sm text-red-600 dark:text-red-400">
                {{ $attentionError }}
            </p>
        @elseif ($attentionProjects)
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left border-b border-gray-200 dark:border-white/10">
                            <th class="py-2 pr-3">Kode</th>
                            <th class="py-2 pr-3">Proyek</th>
                            <th class="py-2 pr-3">Mata uang</th>
                            <th class="py-2 pr-3 text-right">Deviasi jadwal (%)</th>
                            <th class="py-2 pr-3 text-right">Deviasi biaya</th>
                            <th class="py-2 pr-3 text-right">Aktual kumulatif (%)</th>
                            <th class="py-2 pr-3">Termin terakhir</th>
                            <th class="py-2 text-right">Approval pending</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($attentionProjects as $row)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pr-3">{{ $row['project_code'] }}</td>
                                <td class="py-2 pr-3">{{ $row['project_name'] }}</td>
                                <td class="py-2 pr-3">{{ $row['currency_code'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['schedule_variance_percent'] ?? '—' }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['cost_variance_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['actual_cumulative_percent'] }}</td>
                                <td class="py-2 pr-3">
                                    @if ($row['last_invoice_number'])
                                        {{ $row['last_invoice_number'] }}
                                        @if ($row['last_invoice_date'])
                                            ({{ $row['last_invoice_date'] }})
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="py-2 text-right">{{ $row['pending_approval_count'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Belum ada proyek aktif yang terbaca.
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
