<x-app-layout>
    <x-slot name="title">{{ __('Riwayat Cetak Barcode') }}</x-slot>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-4">
                <a href="{{ route('generate-barcodes.index') }}" class="text-slate-500 hover:text-slate-700">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </a>
                <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Riwayat Cetak Barcode') }}</h2>
            </div>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto space-y-6">
        <div class="card-modern overflow-hidden">
            <div class="p-4 border-b border-gray-100">
                <form method="GET" action="{{ route('generate-barcodes.history') }}" class="flex flex-wrap gap-3 items-end">
                    <div class="flex-1 min-w-[220px]">
                        <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Cari SN / Batch') }}</label>
                        <input type="text" name="search" value="{{ request('search') }}" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Filter') }}</button>
                    <a href="{{ route('generate-barcodes.history') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Reset') }}</a>
                </form>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-slate-700">{{ __('Ringkasan per SN') }}</h3>
            </div>
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Serial') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Total Cetak') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Jumlah Job') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Terakhir') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($summary as $row)
                            <tr>
                                <td class="px-3 py-2 font-mono">{{ $row->serial_number }}</td>
                                <td class="px-3 py-2 font-semibold">{{ number_format((int) $row->total_copies, 0, ',', '.') }}×</td>
                                <td class="px-3 py-2">{{ number_format((int) $row->print_jobs, 0, ',', '.') }}</td>
                                <td class="px-3 py-2">{{ $row->last_printed_at ? \Illuminate\Support\Carbon::parse($row->last_printed_at)->timezone('Asia/Makassar')->format('d/m/Y H:i') : '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-3 py-8 text-center text-slate-500">{{ __('Belum ada ringkasan cetak.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-slate-700">{{ __('Detail Riwayat') }}</h3>
            </div>
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Waktu') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Batch') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Serial') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Duplikat') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Template') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($logs as $log)
                            <tr>
                                <td class="px-3 py-2 whitespace-nowrap">{{ $log->printed_at?->timezone('Asia/Makassar')->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2 font-mono text-xs">{{ $log->batch?->batch_code }}</td>
                                <td class="px-3 py-2 font-mono">{{ $log->serial_number }}</td>
                                <td class="px-3 py-2">{{ (int) $log->copies }}×</td>
                                <td class="px-3 py-2">{{ $log->template?->name ?? '-' }} @if($log->template)<span class="text-xs text-slate-500">({{ $log->template->sizeLabel() }})</span>@endif</td>
                                <td class="px-3 py-2">{{ $log->printer?->name ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-3 py-12 text-center text-slate-500">{{ __('Belum ada riwayat cetak.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $logs->links() }}</div>
            </div>
        </div>
    </div>
</x-app-layout>
