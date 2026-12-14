<x-filament-panels::page>
    {{ $this->form }}

    @if ($budgetActual)
        <div class="fi-section rounded-xl border border-gray-200 dark:border-white/10 p-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Mata uang proyek: {{ $budgetActual['currency_code'] }}
                &middot; Overhead proyek: <strong>{{ $budgetActual['overhead_amount'] }}</strong>
                {{ $budgetActual['currency_code'] }}
            </p>

            @if ($budgetActual['items'])
                <div class="overflow-x-auto mt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left border-b border-gray-200 dark:border-white/10">
                                <th class="py-2 pr-3">Kode RAB</th>
                                <th class="py-2 pr-3">Item</th>
                                <th class="py-2 pr-3 text-right">Budget</th>
                                <th class="py-2 pr-3 text-right">Material</th>
                                <th class="py-2 pr-3 text-right">Subkon</th>
                                <th class="py-2 pr-3 text-right">Upah</th>
                                <th class="py-2 pr-3 text-right">Kas langsung</th>
                                <th class="py-2 pr-3 text-right">Actual</th>
                                <th class="py-2 text-right">Variance</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($budgetActual['items'] as $item)
                                <tr class="border-b border-gray-100 dark:border-white/5">
                                    <td class="py-2 pr-3">{{ $item['rab_code'] }}</td>
                                    <td class="py-2 pr-3">{{ $item['rab_name'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['budget_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['material_actual_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['subcontractor_actual_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['payroll_actual_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['direct_cash_amount'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $item['actual_amount'] }}</td>
                                    <td class="py-2 text-right">{{ $item['variance_amount'] }}</td>
                                </tr>
                            @endforeach
                            <tr class="font-semibold">
                                <td class="py-2 pr-3" colspan="2">Total</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['budget_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['material_actual_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['subcontractor_actual_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['payroll_actual_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['direct_cash_amount'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $budgetActual['totals']['actual_amount'] }}</td>
                                <td class="py-2 text-right">{{ $budgetActual['totals']['variance_amount'] }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400 mt-4">
                    Proyek ini belum memiliki revisi RAB Approved berjalan.
                </p>
            @endif
        </div>
    @elseif ($budgetActualError)
        <p class="text-sm text-red-600 dark:text-red-400">
            {{ $budgetActualError }}
        </p>
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Pilih proyek terlebih dahulu untuk melihat budget vs actual per item RAB dan overhead proyek.
        </p>
    @endif
</x-filament-panels::page>
