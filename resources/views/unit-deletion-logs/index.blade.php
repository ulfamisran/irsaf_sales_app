<x-app-layout>
    <x-slot name="title">{{ __('Riwayat Hapus Unit') }}</x-slot>
    <x-slot name="header">
        <div>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Riwayat Hapus Unit') }}</h2>
            <p class="text-sm text-slate-500 mt-1">{{ __('Catatan unit yang dihapus, lengkap dengan SKU, SN, lokasi terakhir, user, tanggal, dan alasan.') }}</p>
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

        @if (auth()->user()?->canModule('unit-deletion-logs', 'delete'))
            <div class="card-modern overflow-hidden mb-6">
                <div class="p-6">
                    <h3 class="text-base font-semibold text-slate-800 mb-1">{{ __('Hapus Unit by SN') }}</h3>
                    <p class="text-sm text-slate-500 mb-4">{{ __('Cari nomor serial, pastikan data unit, lalu isi alasan penghapusan.') }}</p>
                    <form method="GET" action="{{ route('unit-deletion-logs.index') }}" class="flex flex-wrap gap-3 items-end mb-4">
                        <div class="flex-1 min-w-[240px]">
                            <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Nomor Serial') }}</label>
                            <input type="text" name="lookup_sn" value="{{ $lookupSerial }}" placeholder="{{ __('Ketik atau scan SN') }}"
                                class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" autocomplete="off">
                        </div>
                        <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Cari SN') }}</button>
                    </form>

                    @if ($lookupMissing)
                        <div class="rounded-lg bg-amber-50 border border-amber-200 p-4 text-amber-900 text-sm">
                            {{ __('Nomor serial :serial tidak ditemukan.', ['serial' => $lookupSerial]) }}
                        </div>
                    @elseif ($lookupUnit)
                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 mb-4">
                            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
                                <div>
                                    <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('SKU') }}</p>
                                    <p class="font-medium text-slate-800">{{ $lookupUnit->product?->sku ?? '-' }}</p>
                                </div>
                                <div>
                                    <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('SN') }}</p>
                                    <p class="font-mono font-medium text-slate-800">{{ $lookupUnit->serial_number }}</p>
                                </div>
                                <div>
                                    <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Lokasi terakhir') }}</p>
                                    <p class="font-medium text-slate-800">{{ $lookupLocation ?: '-' }}</p>
                                </div>
                                <div>
                                    <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Status') }}</p>
                                    <p class="font-medium text-slate-800">{{ $lookupUnit->statusLabel() }}</p>
                                </div>
                            </div>
                        </div>

                        @if ($canDeleteLookup)
                            <form method="POST" action="{{ route('unit-deletion-logs.destroy') }}" class="space-y-3" onsubmit="return confirm(@json(__('Hapus unit ini? Tindakan ini tidak dapat dibatalkan.')));">
                                @csrf
                                <input type="hidden" name="serial_number" value="{{ $lookupUnit->serial_number }}">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Alasan penghapusan') }}</label>
                                    <textarea name="reason" rows="3" maxlength="500" required
                                        class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        placeholder="{{ __('Tuliskan alasan penghapusan') }}">{{ old('reason') }}</textarea>
                                </div>
                                <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-rose-600 text-white text-sm font-medium hover:bg-rose-700">{{ __('Hapus Unit') }}</button>
                            </form>
                        @elseif ($lookupBlockReason)
                            <div class="rounded-lg bg-amber-50 border border-amber-200 p-4 text-amber-900 text-sm">{{ $lookupBlockReason }}</div>
                        @endif
                    @endif
                </div>
            </div>
        @endif

        <div class="card-modern overflow-hidden mb-6">
            <div class="p-4 border-b border-gray-100">
                <form method="GET" action="{{ route('unit-deletion-logs.index') }}" class="flex flex-wrap gap-3 items-end">
                    <div class="flex-1 min-w-[220px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Cari') }}</label>
                        <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('SKU / SN / lokasi / user / alasan') }}"
                            class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Dari') }}</label>
                        <input type="date" name="catat_from" value="{{ request('catat_from') }}"
                            class="rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Sampai') }}</label>
                        <input type="date" name="catat_to" value="{{ request('catat_to') }}"
                            class="rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Filter') }}</button>
                    <a href="{{ route('unit-deletion-logs.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Reset') }}</a>
                </form>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Tanggal hapus') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('SN') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Status terakhir') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Lokasi terakhir') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($logs as $log)
                            <tr class="hover:bg-slate-50/50">
                                <td class="px-3 py-2 whitespace-nowrap"><x-wita-datetime :value="$log->deleted_at" /></td>
                                <td class="px-3 py-2">
                                    <div class="font-medium text-slate-800">{{ $log->sku ?: '-' }}</div>
                                    @if ($log->product_label)
                                        <div class="text-xs text-slate-500">{{ $log->product_label }}</div>
                                    @endif
                                </td>
                                <td class="px-3 py-2 font-mono">{{ $log->serial_number }}</td>
                                <td class="px-3 py-2">{{ $log->previousStatusLabel() }}</td>
                                <td class="px-3 py-2">{{ $log->locationLabel() }}</td>
                                <td class="px-3 py-2">{{ $log->deleted_by_name ?: ($log->user?->name ?? '-') }}</td>
                                <td class="px-3 py-2 text-slate-700">{{ $log->reason }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-12 text-center text-slate-500">{{ __('Belum ada riwayat hapus unit.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $logs->links() }}</div>
            </div>
        </div>
    </div>
</x-app-layout>
