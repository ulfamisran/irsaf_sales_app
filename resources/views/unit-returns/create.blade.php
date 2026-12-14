<x-app-layout>
    <x-slot name="title">{{ __('Retur Unit') }}</x-slot>
    <x-slot name="header">
        <div class="flex items-center gap-4">
            <a href="{{ route('unit-returns.index') }}" class="text-slate-500 hover:text-slate-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Retur Unit') }}</h2>
        </div>
    </x-slot>

    <div class="max-w-3xl mx-auto">
        @if ($errors->any())
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 space-y-2">
            <p>{{ __('Retur unit untuk barang yang sudah lolos pengecekan lalu dikembalikan ke distributor. Status unit menjadi Reture (keluar dari stok jual) dan qty stok dihitung ulang.') }}</p>
            <p class="font-medium">{{ __('Qty baik / qty reture / utang pembelian tidak diubah — retur terpisah dari utang pembelian.') }}</p>
            <p>{{ __('Jika menunggu penggantian, unit pengganti harus spesifikasi yang sama. Penyesuaian harga (tambah bayar atau terima dana) opsional melalui kas.') }}</p>
        </div>

        <form method="POST" action="{{ route('unit-returns.store') }}" class="card-modern p-6 space-y-6" id="unit-return-form">
            @csrf
            <input type="hidden" name="product_unit_id" id="product_unit_id" value="{{ old('product_unit_id', $unit?->id) }}" required>

            <div>
                <x-input-label for="serial_lookup" :value="__('Nomor Serial Unit')" />
                <div class="mt-1 flex gap-2">
                    <input type="text" id="serial_lookup" value="{{ old('serial_lookup', $unit?->serial_number) }}"
                        class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        placeholder="{{ __('Ketik serial lalu cari') }}" @disabled($unit)>
                    @unless ($unit)
                        <button type="button" id="btn-find-unit" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-800 text-white text-sm font-medium hover:bg-slate-900">{{ __('Cari') }}</button>
                    @endunless
                </div>
                <p id="unit-find-message" class="mt-1 text-sm text-rose-600"></p>
            </div>

            <div id="unit-card" class="rounded-xl border border-slate-200 bg-slate-50 p-4 {{ $unit ? '' : 'hidden' }}">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">{{ __('Detail Unit') }}</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-sm">
                    <div>
                        <p class="text-xs text-slate-500">{{ __('Serial') }}</p>
                        <p class="font-mono font-medium text-slate-800" id="unit-serial">{{ $unit?->serial_number }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('Status') }}</p>
                        <p class="font-medium text-slate-800" id="unit-status">{{ $unit?->status }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('SKU') }}</p>
                        <p class="font-medium text-slate-800" id="unit-sku">{{ $unit?->product?->sku }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('Produk') }}</p>
                        <p class="font-medium text-slate-800" id="unit-product">{{ trim(($unit?->product?->brand ?? '').' '.($unit?->product?->series ?? '')) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('HPP') }}</p>
                        <p class="font-medium text-slate-800" id="unit-hpp">{{ $unit ? number_format((float) $unit->harga_hpp, 0, ',', '.') : '' }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('Pembelian') }}</p>
                        <p class="font-medium text-slate-800" id="unit-purchase">{{ $unit?->purchase?->invoice_number ?? '-' }}</p>
                    </div>
                    <div class="md:col-span-2">
                        <p class="text-xs text-slate-500">{{ __('Lokasi') }}</p>
                        <p class="font-medium text-slate-800" id="unit-location">
                            @if ($unit)
                                {{ $unit->location_type === \App\Models\Stock::LOCATION_WAREHOUSE ? __('Gudang') : __('Cabang') }}:
                                {{ $unit->location_type === \App\Models\Stock::LOCATION_WAREHOUSE ? ($unit->warehouse?->name ?? '#'.$unit->location_id) : ($unit->branch?->name ?? '#'.$unit->location_id) }}
                            @endif
                        </p>
                    </div>
                </div>
            </div>

            <div>
                <x-input-label for="return_date" :value="__('Tanggal Retur')" />
                <input type="date" name="return_date" id="return_date" value="{{ old('return_date', now()->toDateString()) }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>
            </div>

            <div>
                <x-input-label for="reason" :value="__('Alasan Retur')" />
                <textarea id="reason" name="reason" rows="3" required
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="{{ __('Contoh: Unit cacat setelah dicek, dikembalikan ke distributor.') }}">{{ old('reason') }}</textarea>
            </div>

            <div class="rounded-xl border border-slate-200 p-4 space-y-3">
                <label class="inline-flex items-start gap-2 text-sm font-medium text-slate-800">
                    <input type="checkbox" name="awaits_replacement" id="awaits_replacement" value="1" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        @checked(old('awaits_replacement'))>
                    <span>
                        {{ __('Menunggu penggantian unit baru') }}
                        <span class="block text-xs font-normal text-slate-500 mt-1">{{ __('Centang jika barang diretur dan akan diganti. Unit pengganti harus spesifikasi yang sama (SKU / tipe sama).') }}</span>
                    </span>
                </label>
            </div>

            <div class="rounded-xl border border-slate-200 p-4 space-y-4">
                <div>
                    <x-input-label for="fund_adjustment" :value="__('Penyesuaian harga / dana ke distributor')" />
                    <select name="fund_adjustment" id="fund_adjustment" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>
                        @foreach ($fundAdjustmentOptions as $value => $label)
                            <option value="{{ $value }}" @selected((string) old('fund_adjustment', \App\Models\ProductUnitReturn::FUND_NONE) === (string) $value)>{{ __($label) }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">{{ __('Gunakan saat retur dengan penukaran unit yang beda harga: tambah bayar (kas keluar) atau terima pengurangan dana (kas masuk). Tidak mengubah utang pembelian.') }}</p>
                </div>

                <div id="fund-section" class="grid grid-cols-1 md:grid-cols-2 gap-4 {{ old('fund_adjustment', 'none') === 'none' ? 'hidden' : '' }}">
                    <div>
                        <x-input-label for="payment_method_id" :value="__('Jenis Pembayaran / Rekening')" />
                        <select name="payment_method_id" id="payment_method_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ __('Pilih metode') }}</option>
                            @foreach ($paymentMethods as $pm)
                                <option value="{{ $pm->id }}" data-saldo="{{ round($saldoMap[$pm->id] ?? 0, 2) }}" @selected((string) old('payment_method_id') === (string) $pm->id)>
                                    {{ $pm->display_label }} (saldo {{ number_format($saldoMap[$pm->id] ?? 0, 0, ',', '.') }})
                                </option>
                            @endforeach
                        </select>
                        <p id="pm-saldo" class="mt-1 text-xs text-slate-500"></p>
                    </div>
                    <div>
                        <x-input-label for="fund_amount" :value="__('Nominal Penyesuaian')" />
                        <input type="number" step="0.01" min="0" name="fund_amount" id="fund_amount" value="{{ old('fund_amount', $unit?->harga_hpp) }}"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                </div>
            </div>

            <div>
                <x-input-label for="notes" :value="__('Catatan (opsional)')" />
                <textarea id="notes" name="notes" rows="2"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="{{ __('Catatan tambahan...') }}">{{ old('notes') }}</textarea>
            </div>

            <div class="flex justify-end gap-2">
                <a href="{{ route('unit-returns.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Batal') }}</a>
                <button type="submit" id="btn-submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-rose-600 text-white text-sm font-medium hover:bg-rose-700" @disabled(! $unit)>
                    {{ __('Simpan Retur Unit') }}
                </button>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const findUrl = @json(route('unit-returns.find-unit'));
            const unitIdInput = document.getElementById('product_unit_id');
            const serialInput = document.getElementById('serial_lookup');
            const findBtn = document.getElementById('btn-find-unit');
            const findMsg = document.getElementById('unit-find-message');
            const unitCard = document.getElementById('unit-card');
            const submitBtn = document.getElementById('btn-submit');
            const fundAdj = document.getElementById('fund_adjustment');
            const fundSection = document.getElementById('fund-section');
            const pmSelect = document.getElementById('payment_method_id');
            const fundAmount = document.getElementById('fund_amount');
            const pmSaldo = document.getElementById('pm-saldo');

            function toggleFund() {
                fundSection.classList.toggle('hidden', fundAdj.value === 'none');
            }
            fundAdj.addEventListener('change', toggleFund);
            toggleFund();

            function updateSaldoHint() {
                const opt = pmSelect.options[pmSelect.selectedIndex];
                if (!opt || !opt.value) {
                    pmSaldo.textContent = '';
                    return;
                }
                const saldo = Number(opt.dataset.saldo || 0);
                pmSaldo.textContent = @json(__('Saldo tersedia')) + ': ' + saldo.toLocaleString('id-ID');
            }
            pmSelect.addEventListener('change', updateSaldoHint);

            function fillPaymentMethods(methods) {
                const current = pmSelect.value;
                pmSelect.innerHTML = '<option value="">' + @json(__('Pilih metode')) + '</option>';
                (methods || []).forEach(function (pm) {
                    const opt = document.createElement('option');
                    opt.value = pm.id;
                    opt.dataset.saldo = pm.saldo;
                    opt.textContent = pm.label + ' (saldo ' + Number(pm.saldo || 0).toLocaleString('id-ID') + ')';
                    if (String(current) === String(pm.id)) opt.selected = true;
                    pmSelect.appendChild(opt);
                });
                updateSaldoHint();
            }

            function fillUnit(unit, methods) {
                unitIdInput.value = unit.id;
                document.getElementById('unit-serial').textContent = unit.serial_number || '';
                document.getElementById('unit-status').textContent = unit.status || '';
                document.getElementById('unit-sku').textContent = unit.sku || '';
                document.getElementById('unit-product').textContent = ((unit.brand || '') + ' ' + (unit.series || '')).trim();
                document.getElementById('unit-hpp').textContent = Number(unit.harga_hpp || 0).toLocaleString('id-ID');
                document.getElementById('unit-purchase').textContent = unit.purchase_invoice || '-';
                document.getElementById('unit-location').textContent = unit.location_label || '';
                if (!fundAmount.value) {
                    fundAmount.value = unit.suggested_amount || '';
                }
                unitCard.classList.remove('hidden');
                submitBtn.disabled = !unit.allowed;
                findMsg.textContent = unit.allowed ? '' : @json(__('Status unit ini tidak diizinkan untuk retur. Hanya In Stock / Keep.'));
                fillPaymentMethods(methods || []);
            }

            async function findUnit() {
                findMsg.textContent = '';
                const serial = (serialInput.value || '').trim();
                if (!serial) {
                    findMsg.textContent = @json(__('Isi nomor serial.'));
                    return;
                }
                const res = await fetch(findUrl + '?serial=' + encodeURIComponent(serial), { headers: { 'Accept': 'application/json' } });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.unit) {
                    unitCard.classList.add('hidden');
                    unitIdInput.value = '';
                    submitBtn.disabled = true;
                    findMsg.textContent = data.message || @json(__('Unit tidak ditemukan.'));
                    return;
                }
                fillUnit(data.unit, data.payment_methods);
            }

            if (findBtn) {
                findBtn.addEventListener('click', findUnit);
                serialInput.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        findUnit();
                    }
                });
            }
        });
    </script>
</x-app-layout>
