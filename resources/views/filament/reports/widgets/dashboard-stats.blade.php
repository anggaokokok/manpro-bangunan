<x-filament-widgets::widget>
    <x-filament::section>
        @if ($summary)
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Proyek aktif</p>
                    <p class="text-xl font-semibold">{{ $summary['active_project_count'] }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Tanggal acuan: {{ $summary['as_of'] }}
                    </p>
                </div>

                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Nilai kontrak</p>
                    @forelse ($summary['contract_value_by_currency'] as $currency => $amount)
                        <p class="text-base font-semibold">{{ $currency }} {{ $amount }}</p>
                    @empty
                        <p class="text-base font-semibold">—</p>
                    @endforelse
                </div>

                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Kas masuk bulan acuan</p>
                    @forelse ($summary['cash_in_current_month_by_currency'] as $currency => $amount)
                        <p class="text-base font-semibold">{{ $currency }} {{ $amount }}</p>
                    @empty
                        <p class="text-base font-semibold">—</p>
                    @endforelse
                </div>

                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Piutang (termin Approved belum diterima)</p>
                    @forelse ($summary['receivable_by_currency'] as $currency => $amount)
                        <p class="text-base font-semibold">{{ $currency }} {{ $amount }}</p>
                    @empty
                        <p class="text-base font-semibold">—</p>
                    @endforelse
                </div>

                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Hutang (belum dibayar)</p>
                    @forelse ($summary['payable_by_currency'] as $currency => $amount)
                        <p class="text-base font-semibold">{{ $currency }} {{ $amount }}</p>
                    @empty
                        <p class="text-base font-semibold">—</p>
                    @endforelse
                </div>

                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Approval pending</p>
                    <p class="text-xl font-semibold">{{ $summary['pending_approval_count'] }}</p>
                </div>
            </div>
        @elseif ($summaryError)
            <p class="text-sm text-red-600 dark:text-red-400">
                {{ $summaryError }}
            </p>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Kartu ringkasan tidak tersedia.
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
