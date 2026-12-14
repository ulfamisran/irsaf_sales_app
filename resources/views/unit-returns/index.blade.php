<x-app-layout>
    <x-slot name="title">{{ __('Retur Unit') }}</x-slot>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Retur Unit') }}</h2>
            @if (auth()->user()?->canModule('unit-returns', 'create'))
                <x-icon-btn-add :href="route('unit-returns.create')" :label="__('Retur Unit Baru')" />
            @endif
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto">
        @if (session('success'))
            <div class="mb-6 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <div class="card-modern overflow-hidden mb-6">
            <div class="p-4 border-b border-gray-100">
                <form method="GET" action="{{ route('unit-returns.index') }}" class="flex flex-wrap gap-3 items-end">
                    <div class="flex-1 min-w-[220px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Cari') }}</label>
                        <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('Serial / SKU / alasan...') }}"
                            class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div class="min-w-[180px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Jenis') }}</label>
                        <select name="type" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ __('Semua') }}</option>
                            <option value="retur" @selected(request('type') === 'retur')>{{ __('Retur') }}</option>
                            <option value="retur_ganti" @selected(request('type') === 'retur_ganti')>{{ __('Retur & Ganti Unit') }}</option>
                        </select>
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Filter') }}</button>
                    <a href="{{ route('unit-returns.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Reset') }}</a>
                </form>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Tanggal') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Jenis') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Serial') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Penyesuaian Dana') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Status') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-slate-500 uppercase">{{ __('Aksi') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($returns as $row)
                            <tr class="hover:bg-slate-50/50 {{ $row->cancelled_at ? 'opacity-70' : '' }}">
                                <td class="px-3 py-2 whitespace-nowrap">{{ $row->returned_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2">
                                    @if ($row->awaits_replacement)
                                        <span class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-800">{{ __('Retur & Ganti Unit') }}</span>
                                    @else
                                        <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ __('Retur') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 font-mono">
                                    {{ $row->serial_number }}
                                    @if ($row->replacement_serial_number)
                                        <div class="text-xs text-emerald-700 mt-0.5">→ {{ $row->replacement_serial_number }}</div>
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $row->sku ?? '-' }}</td>
                                <td class="px-3 py-2">
                                    @if ($row->has_fund_return)
                                        @if ($row->fund_adjustment === \App\Models\ProductUnitReturn::FUND_RECEIVE_REFUND)
                                            <span class="text-emerald-700 font-medium">+ Rp {{ number_format((float) $row->fund_amount, 0, ',', '.') }}</span>
                                        @else
                                            <span class="text-rose-700 font-medium">− Rp {{ number_format((float) $row->fund_amount, 0, ',', '.') }}</span>
                                        @endif
                                        <div class="text-xs text-slate-500">{{ $row->fundAdjustmentLabel() }}</div>
                                        <div class="text-xs text-slate-500">{{ $row->paymentMethod?->display_label }}</div>
                                    @else
                                        <span class="text-slate-500">{{ __('Tidak Ada') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $row->reason }}</td>
                                <td class="px-3 py-2">
                                    @if ($row->cancelled_at)
                                        <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ __('Dibatalkan') }}</span>
                                        <div class="text-xs text-slate-500 mt-0.5">{{ $row->cancelled_at->format('d/m/Y H:i') }}</div>
                                    @elseif ($row->isWaitingReplacement())
                                        <span class="inline-flex items-center rounded-md bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800">{{ __('Retur yang Menunggu') }}</span>
                                    @else
                                        <span class="inline-flex items-center rounded-md bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800">{{ __('Retur Selesai') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $row->user?->name ?? '-' }}</td>
                                <td class="px-3 py-2 text-right space-y-2">
                                    <div>
                                        <a href="{{ route('stock-units.show', $row->product_unit_id) }}" class="text-indigo-600 hover:text-indigo-800 text-xs font-medium">{{ __('Detail Unit') }}</a>
                                    </div>
                                    @if ($row->isWaitingReplacement() && auth()->user()?->canModule('unit-returns', 'create'))
                                        <form method="POST" action="{{ route('unit-returns.receive-replacement', $row) }}" class="inline-block text-left"
                                            data-swal-confirm="{{ __('Simpan unit pengganti dengan SKU yang sama? Retur akan menjadi Retur Selesai.') }}">
                                            @csrf
                                            <input type="text" name="replacement_serial_number" required
                                                class="mt-1 w-44 rounded-md border-gray-300 text-xs font-mono"
                                                placeholder="{{ __('SN unit pengganti') }}"
                                                value="{{ old('replacement_serial_number') }}">
                                            <button type="submit" class="mt-1 inline-flex items-center px-2 py-1 rounded bg-emerald-600 text-white text-xs font-medium hover:bg-emerald-700">
                                                {{ __('Input SN Pengganti') }}
                                            </button>
                                        </form>
                                    @endif
                                    @if (! $row->cancelled_at && ! $row->replacement_unit_id && auth()->user()?->canModule('unit-returns', 'cancel'))
                                        <form method="POST" action="{{ route('unit-returns.cancel', $row) }}" class="inline-block text-left"
                                            data-swal-confirm="{{ __('Batalkan retur unit ini? Status unit, stok, dan kas penyesuaian akan dikembalikan.') }}"
                                            data-swal-confirm-color="#dc2626">
                                            @csrf
                                            <textarea name="cancel_reason" rows="2" required
                                                class="mt-1 w-44 rounded-md border-gray-300 text-xs"
                                                placeholder="{{ __('Alasan pembatalan') }}"></textarea>
                                            <button type="submit" class="mt-1 inline-flex items-center px-2 py-1 rounded bg-rose-600 text-white text-xs font-medium hover:bg-rose-700">
                                                {{ __('Batalkan') }}
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-3 py-12 text-center text-slate-500">{{ __('Belum ada riwayat retur unit.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $returns->links() }}</div>
            </div>
        </div>
    </div>
</x-app-layout>
