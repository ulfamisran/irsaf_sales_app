<x-app-layout>
    <x-slot name="title">{{ __('Detail Unit') }}</x-slot>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <div>
                <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Detail Unit') }}</h2>
                <p class="text-sm text-slate-600 mt-1">{{ $unit->product?->sku }} - {{ $unit->product?->brand }} {{ $unit->product?->series }}</p>
            </div>
            <div class="flex gap-2">
                @if (auth()->user()?->isSuperAdminOrAdminPusat() && $unit->product)
                    <x-icon-btn-edit :href="route('products.units.edit', [$unit->product, $unit])" :label="__('Update Unit')" />
                @endif
                @if (auth()->user()?->canModule('unit-sku-transfers', 'create') && \Illuminate\Support\Facades\Route::has('unit-sku-transfers.create'))
                    <a href="{{ route('unit-sku-transfers.create', ['unit_id' => $unit->id]) }}" class="inline-flex items-center px-3 py-2 rounded-lg bg-amber-600 text-white text-sm font-medium hover:bg-amber-700">{{ __('Pindah SKU') }}</a>
                @endif
                @if (
                    auth()->user()?->canModule('unit-returns', 'create')
                    && \Illuminate\Support\Facades\Route::has('unit-returns.create')
                    && in_array((string) $unit->status, \App\Services\UnitReturnService::ALLOWED_STATUSES, true)
                    && ! $unit->unitReturns->contains(fn ($r) => $r->cancelled_at === null)
                )
                    <a href="{{ route('unit-returns.create', ['unit_id' => $unit->id]) }}" class="inline-flex items-center px-3 py-2 rounded-lg bg-rose-600 text-white text-sm font-medium hover:bg-rose-700">{{ __('Retur Unit') }}</a>
                @endif
                <a href="{{ route('stock-units.movement', ['mode' => 'serial', 'q' => $unit->serial_number]) }}" class="inline-flex items-center px-3 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium">{{ __('Riwayat Pergerakan') }}</a>
                <x-icon-btn-back :href="route('stock-units.index')" :label="__('Kembali')" />
            </div>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto">
        <div class="card-modern overflow-hidden mb-6">
            <div class="p-6">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">{{ __('Data Produk') }}</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('SKU') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->sku }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Merek') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->brand }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Seri') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->series ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Kategori') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->category?->name ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Distributor') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->distributor?->name ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Jenis Laptop') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->product?->laptop_type ? ucfirst($unit->product?->laptop_type) : '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Harga HPP') }}</p>
                        <p class="font-medium text-slate-800">{{ number_format($unit->harga_hpp ?? 0, 0, ',', '.') }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Harga Jual') }}</p>
                        <p class="font-medium text-slate-800">{{ number_format($unit->harga_jual ?? 0, 0, ',', '.') }}</p>
                    </div>
                </div>
                @if ($unit->product?->specs)
                    <div class="mt-4">
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Spesifikasi') }}</p>
                        <p class="text-slate-700 whitespace-pre-line">{{ $unit->product?->specs }}</p>
                    </div>
                @endif
            </div>
        </div>

        <div class="card-modern overflow-hidden mb-6">
            <div class="p-6">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">{{ __('Data Unit') }}</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Serial') }}</p>
                        <p class="font-medium text-slate-800 font-mono">{{ $unit->serial_number }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Status') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->statusLabel() }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Lokasi') }}</p>
                        @php
                            $locationLabel = $unit->location_type === \App\Models\Stock::LOCATION_WAREHOUSE
                                ? __('Gudang')
                                : __('Cabang');
                            $locationName = $unit->location_type === \App\Models\Stock::LOCATION_WAREHOUSE
                                ? ($unit->warehouse?->name ?? ('#'.$unit->location_id))
                                : ($unit->branch?->name ?? ('#'.$unit->location_id));
                        @endphp
                        <p class="font-medium text-slate-800">{{ $locationLabel }}: {{ $locationName }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Tanggal Masuk') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->received_date?->format('d/m/Y') ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Tanggal Sold Out') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->sold_at?->format('d/m/Y H:i') ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Input Oleh') }}</p>
                        <p class="font-medium text-slate-800">{{ $unit->user?->name ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Tanggal Catat') }}</p>
                        <p class="font-medium text-slate-800"><x-wita-datetime :value="$unit->created_at" /></p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Tanggal Ubah') }}</p>
                        <p class="font-medium text-slate-800"><x-wita-datetime :value="$unit->updated_at" /></p>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-modern overflow-hidden">
            <div class="p-6">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">{{ __('Informasi Penjualan') }}</h3>
                @if ($saleInfo)
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('No. Invoice') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->invoice_number }}</p>
                        </div>
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Tanggal Penjualan') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->sale_date?->format('d/m/Y') ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Cabang') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->branch?->name ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Kasir') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->user?->name ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('Pelanggan') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->customer?->name ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="text-xs uppercase tracking-wider text-slate-500">{{ __('No. HP Pelanggan') }}</p>
                            <p class="font-medium text-slate-800">{{ $saleInfo->customer?->phone ?? '-' }}</p>
                        </div>
                    </div>
                @else
                    <p class="text-slate-500">{{ __('Belum ada informasi penjualan untuk unit ini.') }}</p>
                @endif
            </div>
        </div>

        <div class="card-modern overflow-hidden mt-6">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-slate-700">{{ __('Riwayat Retur Unit') }}</h3>
            </div>
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Tanggal') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Status') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Jenis') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Penyesuaian Dana') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-slate-500 uppercase">{{ __('Aksi') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($unit->unitReturns as $ret)
                            <tr class="{{ $ret->cancelled_at ? 'opacity-70' : '' }}">
                                <td class="px-3 py-2 whitespace-nowrap">{{ $ret->returned_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2">
                                    {{ $ret->from_status }} → {{ $ret->to_status }}
                                    <div class="text-xs mt-0.5 {{ $ret->isWaitingReplacement() ? 'text-amber-700 font-medium' : 'text-slate-500' }}">
                                        {{ $ret->statusLabel() }}
                                    </div>
                                    @if ($ret->cancelled_at)
                                        <div class="text-xs text-slate-500 mt-0.5">{{ $ret->cancelled_at->format('d/m/Y H:i') }}</div>
                                        @if ($ret->cancel_reason)
                                            <div class="text-xs text-slate-500">{{ $ret->cancel_reason }}</div>
                                        @endif
                                    @endif
                                    @if ($ret->replacement_serial_number)
                                        <div class="text-xs text-emerald-700 mt-0.5">{{ __('Pengganti') }}: {{ $ret->replacement_serial_number }}</div>
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    @if ($ret->awaits_replacement)
                                        <span class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-800">{{ __('Retur & Ganti Unit') }}</span>
                                        @if ($ret->isWaitingReplacement())
                                            <div class="text-xs text-amber-700 mt-0.5">{{ __('Menunggu SN Pengganti') }}</div>
                                        @elseif ($ret->replacement_serial_number)
                                            <div class="text-xs text-emerald-700 mt-0.5">{{ __('Sudah Diganti') }}</div>
                                        @endif
                                    @else
                                        <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ __('Retur') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    @if ($ret->has_fund_return)
                                        @if ($ret->fund_adjustment === \App\Models\ProductUnitReturn::FUND_RECEIVE_REFUND)
                                            <span class="text-emerald-700">+ Rp {{ number_format((float) $ret->fund_amount, 0, ',', '.') }}</span>
                                        @else
                                            <span class="text-rose-700">− Rp {{ number_format((float) $ret->fund_amount, 0, ',', '.') }}</span>
                                        @endif
                                        <div class="text-xs text-slate-500">{{ $ret->fundAdjustmentLabel() }}</div>
                                        <div class="text-xs text-slate-500">{{ $ret->paymentMethod?->display_label }}</div>
                                        @if ($ret->cancelled_at)
                                            <div class="text-xs text-slate-500">{{ __('Kas penyesuaian dibatalkan') }}</div>
                                        @endif
                                    @else
                                        <span class="text-slate-500">{{ __('Tidak Ada') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $ret->reason }}</td>
                                <td class="px-3 py-2">{{ $ret->user?->name ?? '-' }}</td>
                                <td class="px-3 py-2 text-right space-y-2">
                                    @if ($ret->isWaitingReplacement() && auth()->user()?->canModule('unit-returns', 'create'))
                                        <form method="POST" action="{{ route('unit-returns.receive-replacement', $ret) }}" class="inline-block text-left"
                                            data-swal-confirm="{{ __('Simpan unit pengganti dengan SKU yang sama? Retur akan menjadi Retur Selesai.') }}">
                                            @csrf
                                            <input type="text" name="replacement_serial_number" required
                                                class="w-40 rounded-md border-gray-300 text-xs font-mono"
                                                placeholder="{{ __('SN unit pengganti') }}">
                                            <button type="submit" class="mt-1 inline-flex items-center px-2 py-1 rounded bg-emerald-600 text-white text-xs font-medium hover:bg-emerald-700">
                                                {{ __('Input SN Pengganti') }}
                                            </button>
                                        </form>
                                    @endif
                                    @if (! $ret->cancelled_at && ! $ret->replacement_unit_id && auth()->user()?->canModule('unit-returns', 'cancel'))
                                        <form method="POST" action="{{ route('unit-returns.cancel', $ret) }}" class="inline-block text-left"
                                            data-swal-confirm="{{ __('Batalkan retur unit ini? Status unit, stok, dan kas penyesuaian akan dikembalikan.') }}"
                                            data-swal-confirm-color="#dc2626">
                                            @csrf
                                            <textarea name="cancel_reason" rows="2" required
                                                class="w-40 rounded-md border-gray-300 text-xs"
                                                placeholder="{{ __('Alasan pembatalan') }}"></textarea>
                                            <button type="submit" class="mt-1 inline-flex items-center px-2 py-1 rounded bg-rose-600 text-white text-xs font-medium hover:bg-rose-700">
                                                {{ __('Batalkan') }}
                                            </button>
                                        </form>
                                    @elseif (! $ret->isWaitingReplacement())
                                        <span class="text-slate-400 text-xs">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-3 py-8 text-center text-slate-500">{{ __('Belum ada riwayat retur unit.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card-modern overflow-hidden mt-6">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-slate-700">{{ __('Riwayat Perubahan SKU') }}</h3>
            </div>
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Tanggal') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Dari SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Ke SKU') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($unit->skuTransfers as $transfer)
                            <tr>
                                <td class="px-3 py-2 whitespace-nowrap">{{ $transfer->transferred_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2 text-rose-700">{{ $transfer->from_sku }}</td>
                                <td class="px-3 py-2 text-emerald-700">{{ $transfer->to_sku }}</td>
                                <td class="px-3 py-2">{{ $transfer->reason }}</td>
                                <td class="px-3 py-2">{{ $transfer->user?->name ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-3 py-8 text-center text-slate-500">{{ __('Belum ada riwayat perubahan SKU.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if (auth()->user()?->isSuperAdminOrAdminPusat())
        <div class="card-modern overflow-hidden mt-6">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-slate-700">{{ __('Log Perubahan Unit') }}</h3>
            </div>
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Tanggal') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Unit') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Perubahan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Alasan') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('User') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($unit->changeLogs as $log)
                            <tr>
                                <td class="px-3 py-2 whitespace-nowrap">{{ $log->changed_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2 font-mono text-xs">{{ $log->serial_snapshot ?? $unit->serial_number }}</td>
                                <td class="px-3 py-2">
                                    <ul class="space-y-0.5 text-xs text-slate-700">
                                        @foreach (($log->changes ?? []) as $field => $diff)
                                            <li>
                                                <span class="font-medium">{{ $field }}</span>:
                                                <span class="text-rose-600">{{ is_numeric($diff['old'] ?? null) ? number_format((float) $diff['old'], 0, ',', '.') : ($diff['old'] ?? '-') }}</span>
                                                →
                                                <span class="text-emerald-700">{{ is_numeric($diff['new'] ?? null) ? number_format((float) $diff['new'], 0, ',', '.') : ($diff['new'] ?? '-') }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </td>
                                <td class="px-3 py-2">{{ $log->reason }}</td>
                                <td class="px-3 py-2">{{ $log->user?->name ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-3 py-8 text-center text-slate-500">{{ __('Belum ada log perubahan unit.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @endif
    </div>
</x-app-layout>
