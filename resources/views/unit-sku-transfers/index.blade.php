<x-app-layout>
    <x-slot name="title">{{ __('Pindah SKU Unit') }}</x-slot>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Pindah SKU Unit') }}</h2>
            @if (auth()->user()?->canModule('unit-sku-transfers', 'create'))
                <x-icon-btn-add :href="route('unit-sku-transfers.create')" :label="__('Pindah SKU Baru')" />
            @endif
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto">
        @if (session('success'))
            <div class="mb-6 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif

        <div class="card-modern overflow-hidden mb-6">
            <div class="p-4 border-b border-gray-100">
                <form method="GET" action="{{ route('unit-sku-transfers.index') }}" class="flex flex-wrap gap-3 items-end">
                    <div class="flex-1 min-w-[220px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Cari') }}</label>
                        <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('Serial / SKU...') }}"
                            class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Filter') }}</button>
                    <a href="{{ route('unit-sku-transfers.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Reset') }}</a>
                </form>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Waktu') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Serial') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Dari SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Ke SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-slate-500 uppercase">{{ __('Aksi') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($transfers as $transfer)
                            <tr class="hover:bg-slate-50/50">
                                <td class="px-3 py-2 whitespace-nowrap">{{ $transfer->transferred_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2 font-mono">{{ $transfer->serial_number }}</td>
                                <td class="px-3 py-2 text-rose-700">{{ $transfer->from_sku }}</td>
                                <td class="px-3 py-2 text-emerald-700">{{ $transfer->to_sku }}</td>
                                <td class="px-3 py-2 text-slate-600">{{ $transfer->reason }}</td>
                                <td class="px-3 py-2">{{ $transfer->user?->name ?? '-' }}</td>
                                <td class="px-3 py-2 text-right">
                                    @if ($transfer->product_unit_id)
                                        <a href="{{ route('stock-units.show', $transfer->product_unit_id) }}" class="text-indigo-600 hover:text-indigo-800 text-xs font-medium">{{ __('Detail Unit') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-3 py-12 text-center text-slate-500">{{ __('Belum ada riwayat pindah SKU.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $transfers->links() }}</div>
            </div>
        </div>
    </div>
</x-app-layout>
