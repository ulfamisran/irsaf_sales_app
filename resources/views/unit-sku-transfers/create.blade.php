<x-app-layout>
    <x-slot name="title">{{ __('Pindah SKU Unit') }}</x-slot>
    <x-slot name="header">
        <div class="flex items-center gap-4">
            <a href="{{ route('unit-sku-transfers.index') }}" class="text-slate-500 hover:text-slate-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Pindah SKU Unit') }}</h2>
        </div>
    </x-slot>

    <div class="max-w-3xl mx-auto">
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

        <form method="POST" action="{{ route('unit-sku-transfers.store') }}" class="card-modern p-6 space-y-6" id="sku-transfer-form">
            @csrf
            <input type="hidden" name="product_unit_id" id="product_unit_id" value="{{ old('product_unit_id', $unit?->id) }}" required>
            <input type="hidden" name="to_product_id" id="to_product_id" value="{{ old('to_product_id') }}" required>

            <div>
                <x-input-label for="serial_lookup" :value="__('Nomor Serial Unit')" />
                <div class="mt-1 flex gap-2">
                    <input type="text" id="serial_lookup" value="{{ old('serial_lookup', $unit?->serial_number) }}"
                        class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        placeholder="{{ __('Ketik serial lalu cari') }}" @disabled($unit) >
                    @unless ($unit)
                        <button type="button" id="btn-find-unit" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-800 text-white text-sm font-medium hover:bg-slate-900">{{ __('Cari') }}</button>
                    @endunless
                </div>
                <p id="unit-find-message" class="mt-1 text-sm text-rose-600"></p>
            </div>

            <div id="unit-card" class="rounded-xl border border-slate-200 bg-slate-50 p-4 {{ $unit ? '' : 'hidden' }}">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">{{ __('Unit Saat Ini') }}</h3>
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
                        <p class="text-xs text-slate-500">{{ __('SKU Saat Ini') }}</p>
                        <p class="font-medium text-slate-800" id="unit-sku">{{ $unit?->product?->sku }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">{{ __('Produk') }}</p>
                        <p class="font-medium text-slate-800" id="unit-product">{{ trim(($unit?->product?->brand ?? '').' '.($unit?->product?->series ?? '')) }}</p>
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
                <x-input-label for="product_search" :value="__('SKU Tujuan')" />
                <input type="text" id="product_search" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="{{ __('Cari SKU / merek / seri...') }}" autocomplete="off">
                <div id="product-results" class="mt-2 hidden rounded-lg border border-slate-200 bg-white shadow-sm max-h-56 overflow-y-auto"></div>
                <div id="selected-product" class="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm hidden">
                    <p class="text-xs text-emerald-700">{{ __('SKU dipilih') }}</p>
                    <p class="font-medium text-emerald-900" id="selected-product-label"></p>
                </div>
                <x-input-error :messages="$errors->get('to_product_id')" class="mt-1" />
            </div>

            <div>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="sync_selling_price" value="1" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @checked(old('sync_selling_price', true))>
                    {{ __('Samakan harga jual unit dengan harga jual SKU tujuan') }}
                </label>
            </div>

            <div>
                <x-input-label for="reason" :value="__('Alasan')" />
                <textarea id="reason" name="reason" rows="3" required
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="{{ __('Contoh: Unit salah masuk ke SKU lama, dipindahkan ke SKU yang benar.') }}">{{ old('reason') }}</textarea>
                <x-input-error :messages="$errors->get('reason')" class="mt-1" />
            </div>

            <div class="flex justify-end gap-2">
                <a href="{{ route('unit-sku-transfers.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Batal') }}</a>
                <button type="submit" id="btn-submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700" @disabled(! $unit)>
                    {{ __('Simpan Pindah SKU') }}
                </button>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const findUrl = @json(route('unit-sku-transfers.find-unit'));
            const searchUrl = @json(route('unit-sku-transfers.search-products'));
            const unitIdInput = document.getElementById('product_unit_id');
            const toProductInput = document.getElementById('to_product_id');
            const serialInput = document.getElementById('serial_lookup');
            const findBtn = document.getElementById('btn-find-unit');
            const findMsg = document.getElementById('unit-find-message');
            const unitCard = document.getElementById('unit-card');
            const productSearch = document.getElementById('product_search');
            const productResults = document.getElementById('product-results');
            const selectedBox = document.getElementById('selected-product');
            const selectedLabel = document.getElementById('selected-product-label');
            const submitBtn = document.getElementById('btn-submit');
            let searchTimer = null;
            let currentProductId = {{ (int) ($unit?->product_id ?? 0) }};

            function fillUnit(unit) {
                unitIdInput.value = unit.id;
                currentProductId = unit.product_id;
                document.getElementById('unit-serial').textContent = unit.serial_number || '';
                document.getElementById('unit-status').textContent = unit.status || '';
                document.getElementById('unit-sku').textContent = unit.sku || '';
                document.getElementById('unit-product').textContent = ((unit.brand || '') + ' ' + (unit.series || '')).trim();
                document.getElementById('unit-location').textContent = unit.location_label || '';
                unitCard.classList.remove('hidden');
                submitBtn.disabled = !(unit.allowed && toProductInput.value);
                findMsg.textContent = unit.allowed ? '' : @json(__('Status unit ini tidak diizinkan untuk pindah SKU.'));
            }

            async function findUnit() {
                findMsg.textContent = '';
                const serial = (serialInput.value || '').trim();
                if (!serial) {
                    findMsg.textContent = @json(__('Isi nomor serial.'));
                    return;
                }
                const res = await fetch(findUrl + '?serial=' + encodeURIComponent(serial), {
                    headers: { 'Accept': 'application/json' }
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.unit) {
                    unitCard.classList.add('hidden');
                    unitIdInput.value = '';
                    submitBtn.disabled = true;
                    findMsg.textContent = data.message || @json(__('Unit tidak ditemukan.'));
                    return;
                }
                fillUnit(data.unit);
            }

            async function searchProducts(q) {
                productResults.innerHTML = '';
                if (!q || q.length < 2) {
                    productResults.classList.add('hidden');
                    return;
                }
                const url = searchUrl + '?q=' + encodeURIComponent(q) + '&exclude_id=' + encodeURIComponent(currentProductId || 0);
                const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                const products = data.products || [];
                if (!products.length) {
                    productResults.innerHTML = '<p class="px-3 py-2 text-sm text-slate-500">' + @json(__('Tidak ada SKU ditemukan.')) + '</p>';
                    productResults.classList.remove('hidden');
                    return;
                }
                products.forEach(function (p) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'block w-full text-left px-3 py-2 text-sm hover:bg-indigo-50 border-b border-slate-100';
                    btn.textContent = p.label;
                    btn.addEventListener('click', function () {
                        toProductInput.value = p.id;
                        selectedLabel.textContent = p.label;
                        selectedBox.classList.remove('hidden');
                        productResults.classList.add('hidden');
                        productSearch.value = p.sku;
                        submitBtn.disabled = !(unitIdInput.value && toProductInput.value);
                    });
                    productResults.appendChild(btn);
                });
                productResults.classList.remove('hidden');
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

            productSearch.addEventListener('input', function () {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(function () {
                    searchProducts(productSearch.value.trim());
                }, 250);
            });

            @if ($unit)
                submitBtn.disabled = !toProductInput.value;
            @endif
        });
    </script>
</x-app-layout>
