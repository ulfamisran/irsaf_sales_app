<x-app-layout>
    <x-slot name="title">{{ __('Generate Barcode') }}</x-slot>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between items-center gap-3">
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Generate Barcode') }}</h2>
            <div class="flex flex-wrap gap-2">
                @if (auth()->user()?->canModule('generate-barcodes', 'select'))
                    <a href="{{ route('generate-barcodes.history') }}" class="inline-flex items-center px-3 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Riwayat Cetak') }}</a>
                    <a href="{{ route('generate-barcodes.templates') }}" class="inline-flex items-center px-3 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Template Label') }}</a>
                @endif
                @if (auth()->user()?->canModule('generate-barcodes', 'create'))
                    <x-icon-btn-add :href="route('generate-barcodes.create')" :label="__('Tambah SN')" />
                @endif
            </div>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto">
        @if (session('success'))
            <div class="mb-6 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">{{ session('error') }}</div>
        @endif

        <div class="card-modern overflow-hidden mb-6">
            <div class="p-4 border-b border-gray-100">
                <form method="GET" action="{{ route('generate-barcodes.index') }}" class="flex flex-wrap gap-3 items-end">
                    <div class="flex-1 min-w-[200px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Cari SN') }}</label>
                        <input type="text" name="search" value="{{ request('search') }}" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div class="min-w-[160px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Status') }}</label>
                        <select name="status" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ __('Semua') }}</option>
                            <option value="draft" @selected(request('status') === 'draft')>{{ __('Draft') }}</option>
                            <option value="printed" @selected(request('status') === 'printed')>{{ __('Sudah Cetak') }}</option>
                            <option value="registered" @selected(request('status') === 'registered')>{{ __('Terdaftar Unit') }}</option>
                        </select>
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Filter') }}</button>
                    <a href="{{ route('generate-barcodes.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Reset') }}</a>
                </form>
            </div>
        </div>

        <form method="GET" action="{{ route('generate-barcodes.print-form') }}" id="print-selection-form">
            <div class="card-modern overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap justify-between items-center gap-3">
                    <p class="text-sm text-slate-600">{{ __('Centang SN lalu cetak barcode. Label berisi barcode + teks SN.') }}</p>
                    @if (auth()->user()?->canModule('generate-barcodes', 'create'))
                        <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700">{{ __('Cetak Terpilih') }}</button>
                    @endif
                </div>
                <div class="p-6 overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead>
                            <tr>
                                <th class="px-3 py-2 text-left">
                                    <input type="checkbox" id="check-all" class="rounded border-slate-300 text-indigo-600">
                                </th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Serial') }}</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Status') }}</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Jumlah Cetak') }}</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Terakhir Cetak') }}</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                                <th class="px-3 py-2 text-right text-xs font-medium text-slate-500 uppercase">{{ __('Aksi') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @forelse ($temps as $row)
                                <tr class="hover:bg-slate-50/50">
                                    <td class="px-3 py-2">
                                        @if (in_array($row->status, ['draft', 'printed'], true))
                                            <input type="checkbox" name="temp_ids[]" value="{{ $row->id }}" class="row-check rounded border-slate-300 text-indigo-600">
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 font-mono font-medium">{{ $row->serial_number }}</td>
                                    <td class="px-3 py-2">{{ $row->statusLabel() }}</td>
                                    <td class="px-3 py-2">
                                        <span class="font-semibold">{{ number_format((int) $row->print_count, 0, ',', '.') }}×</span>
                                    </td>
                                    <td class="px-3 py-2">{{ $row->last_printed_at?->timezone('Asia/Makassar')->format('d/m/Y H:i') ?? '-' }}</td>
                                    <td class="px-3 py-2">{{ $row->creator?->name ?? '-' }}</td>
                                    <td class="px-3 py-2 text-right">
                                        @if ($row->isActiveQueue() && auth()->user()?->canModule('generate-barcodes', 'cancel'))
                                            <form method="POST" action="{{ route('generate-barcodes.cancel', $row) }}" class="inline"
                                                data-swal-confirm="{{ __('Hapus SN ini dari antrian barcode?') }}"
                                                data-swal-confirm-color="#dc2626">
                                                @csrf
                                                <button type="submit" class="text-rose-600 hover:text-rose-800 text-xs font-medium">{{ __('Hapus') }}</button>
                                            </form>
                                        @else
                                            <span class="text-slate-400 text-xs">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-3 py-12 text-center text-slate-500">{{ __('Belum ada SN di antrian barcode.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                    <div class="mt-4">{{ $temps->links() }}</div>
                </div>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('print-selection-form');
            const checkAll = document.getElementById('check-all');
            checkAll?.addEventListener('change', function () {
                document.querySelectorAll('.row-check').forEach(function (el) {
                    el.checked = checkAll.checked;
                });
            });
            form?.addEventListener('submit', function (e) {
                const ids = Array.from(document.querySelectorAll('.row-check:checked')).map(el => el.value);
                if (!ids.length) {
                    e.preventDefault();
                    alert(@json(__('Pilih minimal satu SN.')));
                    return;
                }
                // Convert checked boxes into ids query for GET print-form
                form.querySelectorAll('input[name="ids"]').forEach(el => el.remove());
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'ids';
                hidden.value = ids.join(',');
                form.appendChild(hidden);
                form.querySelectorAll('.row-check').forEach(el => { el.disabled = true; });
            });
        });
    </script>
</x-app-layout>
