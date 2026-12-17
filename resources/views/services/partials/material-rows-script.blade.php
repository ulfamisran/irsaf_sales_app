        const materialSerialsUrl = @json(route('services.available-serials', [], false));
        const materialSerialCache = {};

        function materialLocationParams() {
            if (typeof window.getServiceMaterialLocation === 'function') {
                return window.getServiceMaterialLocation();
            }
            return { location_type: 'branch', location_id: '', service_id: '' };
        }

        function findMaterialProduct(productId) {
            return (materialProducts || []).find(p => String(p.id) === String(productId)) || null;
        }

        function materialCategoryOptionsHtml(selectedCategoryId = '') {
            const categoryMap = {};
            (materialProducts || []).forEach(p => {
                const cid = String(p.category_id || 0);
                if (cid === '0') return;
                if (!categoryMap[cid]) categoryMap[cid] = p.category_name || '-';
            });
            const keys = Object.keys(categoryMap).sort((a, b) => categoryMap[a].localeCompare(categoryMap[b], 'id'));
            return '<option value="">Pilih kategori</option>' + keys.map(cid => {
                const selected = String(selectedCategoryId) === String(cid) ? 'selected' : '';
                return `<option value="${cid}" ${selected}>${categoryMap[cid]}</option>`;
            }).join('');
        }

        function filteredMaterialProducts(categoryId = '', query = '') {
            const q = String(query || '').trim().toLowerCase();
            return (materialProducts || []).filter(p => {
                if (categoryId && String(p.category_id || 0) !== String(categoryId)) return false;
                if (!q) return true;
                const serials = Array.isArray(p.serials) ? p.serials.join(' ') : '';
                const hay = [p.sku, p.label, p.brand, p.series, p.category_name, serials].map(v => String(v || '').toLowerCase()).join(' ');
                return hay.includes(q);
            });
        }

        function renderMaterialProductList(row, query = '') {
            const list = row.querySelector('.material-product-list');
            const empty = row.querySelector('.material-product-empty');
            const catSel = row.querySelector('.material-category-select');
            const hidden = row.querySelector('.material-product-id');
            if (!list) return;
            const items = filteredMaterialProducts(catSel?.value || '', query);
            list.innerHTML = items.map(p => {
                const active = String(hidden?.value || '') === String(p.id) ? 'bg-indigo-50 text-indigo-800' : 'hover:bg-slate-50';
                return `<button type="button" class="material-product-option w-full text-left px-3 py-2 text-sm ${active}" data-id="${p.id}">
                    <span class="font-medium">${p.sku || '-'}</span>
                    <span class="text-slate-500"> — ${p.label || ''}</span>
                    <span class="block text-xs text-slate-400">Stok: ${Number(p.stock_qty || 0).toLocaleString('id-ID')}${p.uses_serial ? ' · SN' : ''}</span>
                </button>`;
            }).join('');
            if (empty) empty.classList.toggle('hidden', items.length > 0);
        }

        function formatMaterialPrice(value) {
            const numeric = String(Math.round(Number(value) || 0));
            if (!numeric || numeric === '0') return '';
            return numeric.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }

        function fillMaterialPrice(row, amount) {
            const priceInput = row.querySelector('.material-price-input');
            if (!priceInput) return;
            const formatted = formatMaterialPrice(amount);
            if (!formatted) return;
            priceInput.value = formatted;
            priceInput.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function productDefaultPrice(product) {
            if (!product) return 0;
            const selling = Number(product.selling_price || 0);
            if (selling > 0) return selling;
            const unitPrice = (Array.isArray(product.units) ? product.units : [])
                .map(u => Number(u.harga_jual || 0))
                .find(v => v > 0);
            return unitPrice || 0;
        }

        function serialUnitPrice(product, serial) {
            const unit = (Array.isArray(product?.units) ? product.units : [])
                .find(u => String(u.serial_number) === String(serial));
            const harga = Number(unit?.harga_jual || 0);
            return harga > 0 ? harga : productDefaultPrice(product);
        }

        function fillPriceFromSelectedSerials(row) {
            const product = findMaterialProduct(row.querySelector('.material-product-id')?.value || '');
            const serials = selectedMaterialSerials(row);
            if (!product || !serials.length) return;
            fillMaterialPrice(row, serialUnitPrice(product, serials[serials.length - 1]));
        }

        function setMaterialProduct(row, productId, options = {}) {
            if (!options.restoring) {
                delete row.dataset.keepSavedPrice;
                clearSerialFallbacks(row);
            }
            const product = findMaterialProduct(productId);
            const hidden = row.querySelector('.material-product-id');
            const label = row.querySelector('.material-product-label');
            const search = row.querySelector('.material-product-search');
            if (hidden) hidden.value = product ? String(product.id) : '';
            if (label) {
                label.textContent = product ? `${product.sku || ''} — ${product.label || ''}` : 'Cari / pilih SKU produk';
                label.classList.toggle('text-slate-500', !product);
                label.classList.toggle('text-slate-800', !!product);
            }
            if (search && product) search.value = product.sku || '';
            const catSel = row.querySelector('.material-category-select');
            if (catSel && product && product.category_id) {
                catSel.value = String(product.category_id);
            }
            if (product && options.fillPrice !== false) {
                fillMaterialPrice(row, productDefaultPrice(product));
            }
            syncMaterialQtyOrSerial(row, options.preferredSerials || []);
        }

        function selectedMaterialSerials(row) {
            const checked = Array.from(row.querySelectorAll('.material-serial-check:checked')).map(el => el.value);
            if (checked.length) return checked;
            return Array.from(row.querySelectorAll('.material-serial-fallback')).map(el => el.value).filter(Boolean);
        }

        function setSerialFallbacks(row, serials) {
            row.querySelectorAll('.material-serial-fallback').forEach(el => el.remove());
            (serials || []).forEach(sn => {
                const value = String(sn || '').trim();
                if (!value) return;
                const input = document.createElement('input');
                input.type = 'hidden';
                input.className = 'material-serial-fallback';
                input.name = row.dataset.serialName;
                input.value = value;
                row.appendChild(input);
            });
        }

        function clearSerialFallbacks(row) {
            row.querySelectorAll('.material-serial-fallback').forEach(el => el.remove());
        }

        function syncMaterialQtyFromSerials(row) {
            const qtyInput = row.querySelector('.material-qty-input');
            const serials = selectedMaterialSerials(row);
            if (qtyInput) qtyInput.value = serials.length ? String(serials.length) : '';
            const countEl = row.querySelector('.material-serial-count');
            if (countEl) countEl.textContent = String(serials.length);
            if (typeof window.refreshServiceMaterialTotals === 'function') window.refreshServiceMaterialTotals();
        }

        function maybeFillSerialPrice(row) {
            if (row.dataset.keepSavedPrice === '1') return;
            fillPriceFromSelectedSerials(row);
        }

        async function loadMaterialSerials(row, preferred = []) {
            const productId = row.querySelector('.material-product-id')?.value || '';
            const box = row.querySelector('.material-serial-list');
            const loc = materialLocationParams();
            if (!box || !productId || !loc.location_id) {
                if (box) box.innerHTML = '<p class="text-xs text-slate-500">Pilih produk berserial dulu.</p>';
                return;
            }
            const cacheKey = [productId, loc.location_type, loc.location_id, loc.service_id || ''].join('|');
            let serials = materialSerialCache[cacheKey];
            if (!serials) {
                box.innerHTML = '<p class="text-xs text-slate-500">Memuat SN...</p>';
                try {
                    const url = new URL(appBase + materialSerialsUrl, window.location.origin);
                    url.searchParams.set('product_id', productId);
                    url.searchParams.set('location_type', loc.location_type || 'branch');
                    url.searchParams.set('location_id', loc.location_id);
                    if (loc.service_id) url.searchParams.set('service_id', loc.service_id);
                    const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
                    const data = await res.json();
                    serials = Array.isArray(data.serial_numbers) ? data.serial_numbers : [];
                    materialSerialCache[cacheKey] = serials;
                    const product = findMaterialProduct(productId);
                    if (product) {
                        product.uses_serial = !!data.uses_serial || (preferred || []).length > 0;
                        if (Array.isArray(data.units)) product.units = data.units;
                        if (Number(data.selling_price || 0) > 0) product.selling_price = Number(data.selling_price);
                    }
                } catch (e) {
                    box.innerHTML = '<p class="text-xs text-rose-600">Gagal memuat SN.</p>';
                    return;
                }
            }
            const pending = String(row.dataset.pendingSerial || '').trim();
            if (pending) {
                preferred = Array.from(new Set([...(preferred || []), pending]));
                delete row.dataset.pendingSerial;
            }
            const hadPendingSerial = pending !== '';
            const preferredSet = new Set((preferred || []).map(String));
            (preferred || []).forEach(sn => {
                const value = String(sn || '').trim();
                if (value && !serials.map(String).includes(value)) {
                    serials = serials.concat([value]);
                }
            });
            const taken = new Set();
            document.querySelectorAll('#material-rows .material-row').forEach(other => {
                if (other === row) return;
                selectedMaterialSerials(other).forEach(sn => taken.add(String(sn)));
            });
            const filter = String(row.querySelector('.material-serial-search')?.value || '').trim().toLowerCase();
            const visible = serials.filter(sn => preferredSet.has(String(sn)) || !filter || String(sn).toLowerCase().includes(filter));
            if (!visible.length) {
                box.innerHTML = '<p class="text-xs text-slate-500">Tidak ada SN tersedia.</p>';
                if ((preferred || []).length) {
                    setSerialFallbacks(row, preferred);
                    const qtyInput = row.querySelector('.material-qty-input');
                    if (qtyInput) qtyInput.value = String(preferred.length);
                } else {
                    syncMaterialQtyFromSerials(row);
                }
                delete row.dataset.autoFillSerialPrice;
                return;
            }
            clearSerialFallbacks(row);
            box.innerHTML = visible.map(sn => {
                const disabled = taken.has(String(sn)) && !preferredSet.has(String(sn)) ? 'disabled' : '';
                const checked = preferredSet.has(String(sn)) ? 'checked' : '';
                return `<label class="flex items-center gap-2 text-sm py-0.5">
                    <input type="checkbox" class="material-serial-check rounded border-slate-300 text-indigo-600" name="${row.dataset.serialName}" value="${sn}" ${checked} ${disabled}>
                    <span class="font-mono">${sn}</span>
                </label>`;
            }).join('');
            box.querySelectorAll('.material-serial-check').forEach(el => {
                el.addEventListener('change', () => {
                    delete row.dataset.keepSavedPrice;
                    syncMaterialQtyFromSerials(row);
                    maybeFillSerialPrice(row);
                });
            });
            syncMaterialQtyFromSerials(row);
            if (hadPendingSerial || row.dataset.autoFillSerialPrice === '1') {
                delete row.dataset.keepSavedPrice;
                maybeFillSerialPrice(row);
            }
            delete row.dataset.autoFillSerialPrice;
        }

        function syncMaterialQtyOrSerial(row, preferredSerials = []) {
            const product = findMaterialProduct(row.querySelector('.material-product-id')?.value || '');
            const qtyWrap = row.querySelector('.material-qty-wrap');
            const serialWrap = row.querySelector('.material-serial-wrap');
            const qtyInput = row.querySelector('.material-qty-input');
            const usesSerial = !!(product && product.uses_serial) || (preferredSerials || []).length > 0;
            if (product && usesSerial) product.uses_serial = true;
            if (qtyWrap) qtyWrap.classList.toggle('hidden', usesSerial);
            if (serialWrap) serialWrap.classList.toggle('hidden', !usesSerial);
            if (qtyInput) {
                qtyInput.toggleAttribute('required', !usesSerial && !!product);
                qtyInput.readOnly = usesSerial;
            }
            if (usesSerial) {
                loadMaterialSerials(row, preferredSerials);
            } else if (qtyInput && !qtyInput.value) {
                qtyInput.value = '';
            }
        }

        function closeAllMaterialDropdowns(except = null) {
            document.querySelectorAll('#material-rows .material-product-dropdown').forEach(dd => {
                if (dd !== except) dd.classList.add('hidden');
            });
        }

        function addMaterialRow(pref = {}) {
            if (!materialRows) return;
            const idx = materialIndex++;
            const div = document.createElement('div');
            div.className = 'material-row rounded-lg border border-slate-200 bg-white p-3 space-y-2';
            div.dataset.serialName = `materials[${idx}][serial_numbers][]`;
            div.innerHTML = `
                <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-end">
                    <div class="md:col-span-3">
                        <label class="block text-xs font-medium text-slate-600 mb-1">Kategori</label>
                        <select class="material-category-select block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            ${materialCategoryOptionsHtml(pref.category_id || '')}
                        </select>
                    </div>
                    <div class="md:col-span-5">
                        <label class="block text-xs font-medium text-slate-600 mb-1">Produk / SKU</label>
                        <input type="hidden" name="materials[${idx}][product_id]" class="material-product-id" value="">
                        <div class="relative">
                            <button type="button" class="material-product-trigger w-full flex items-center justify-between rounded-md border border-gray-300 bg-white px-3 py-2 text-left shadow-sm text-sm">
                                <span class="material-product-label text-slate-500 truncate">Cari / pilih SKU produk</span>
                                <svg class="h-4 w-4 text-slate-400 flex-shrink-0" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" /></svg>
                            </button>
                            <div class="material-product-dropdown hidden absolute z-30 mt-1 w-full rounded-md border border-gray-200 bg-white shadow-lg">
                                <div class="p-2 border-b border-gray-100">
                                    <input type="text" class="material-product-search w-full rounded-md border border-gray-300 py-2 px-3 text-sm" placeholder="Ketik SKU, SN, merk, atau series..." autocomplete="off">
                                </div>
                                <div class="material-product-list max-h-52 overflow-auto py-1"></div>
                                <div class="material-product-empty hidden px-3 py-3 text-sm text-slate-500 text-center">Tidak ada produk yang cocok.</div>
                            </div>
                        </div>
                    </div>
                    <div class="md:col-span-2 material-qty-wrap">
                        <label class="block text-xs font-medium text-slate-600 mb-1">Qty</label>
                        <input type="number" name="materials[${idx}][quantity]" step="1" min="1" class="material-qty-input block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Qty">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs font-medium text-slate-600 mb-1">Harga</label>
                        <input type="text" name="materials[${idx}][price]" data-rupiah="true" class="material-price-input block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Harga" required>
                    </div>
                </div>
                <div class="material-serial-wrap hidden">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                        <label class="block text-xs font-medium text-slate-600">Pilih SN <span class="text-slate-400">(terpilih: <span class="material-serial-count">0</span>)</span></label>
                        <input type="text" class="material-serial-search w-full md:w-56 rounded-md border-gray-300 shadow-sm text-sm" placeholder="Cari / scan SN...">
                    </div>
                    <div class="material-serial-list max-h-36 overflow-auto rounded-md border border-slate-200 bg-slate-50 px-3 py-2"></div>
                </div>
                <div class="flex gap-2">
                    <input type="text" name="materials[${idx}][notes]" class="material-notes-input block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Catatan">
                    <button type="button" class="remove-material px-3 py-2 bg-red-100 text-red-700 rounded hover:bg-red-200">-</button>
                </div>
            `;
            materialRows.appendChild(div);

            const catSel = div.querySelector('.material-category-select');
            const trigger = div.querySelector('.material-product-trigger');
            const dropdown = div.querySelector('.material-product-dropdown');
            const search = div.querySelector('.material-product-search');
            const serialSearch = div.querySelector('.material-serial-search');

            catSel?.addEventListener('change', () => {
                const current = div.querySelector('.material-product-id')?.value || '';
                const product = findMaterialProduct(current);
                if (product && catSel.value && String(product.category_id) !== String(catSel.value)) {
                    setMaterialProduct(div, '');
                }
                renderMaterialProductList(div, search?.value || '');
            });
            trigger?.addEventListener('click', (e) => {
                e.preventDefault();
                const willOpen = dropdown.classList.contains('hidden');
                closeAllMaterialDropdowns(dropdown);
                dropdown.classList.toggle('hidden', !willOpen);
                if (willOpen) {
                    renderMaterialProductList(div, search?.value || '');
                    search?.focus();
                }
            });
            search?.addEventListener('input', () => {
                renderMaterialProductList(div, search.value || '');
                const typed = String(search.value || '').trim().toLowerCase();
                const exact = filteredMaterialProducts(catSel?.value || '', search.value || '')
                    .find(p => String(p.sku || '').toLowerCase() === typed
                        || (Array.isArray(p.serials) && p.serials.some(sn => String(sn).toLowerCase() === typed)));
                if (exact && typed !== '') {
                    const matchedSerial = (Array.isArray(exact.serials) ? exact.serials : [])
                        .find(sn => String(sn).toLowerCase() === typed);
                    if (matchedSerial) div.dataset.pendingSerial = matchedSerial;
                    setMaterialProduct(div, exact.id);
                }
            });
            search?.addEventListener('keydown', (e) => {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                const items = filteredMaterialProducts(catSel?.value || '', search.value || '');
                if (items.length === 1) {
                    setMaterialProduct(div, items[0].id);
                    dropdown.classList.add('hidden');
                }
            });
            div.querySelector('.material-product-list')?.addEventListener('click', (e) => {
                const btn = e.target.closest('.material-product-option');
                if (!btn) return;
                setMaterialProduct(div, btn.dataset.id);
                dropdown.classList.add('hidden');
            });
            serialSearch?.addEventListener('input', () => {
                loadMaterialSerials(div, selectedMaterialSerials(div));
            });
            serialSearch?.addEventListener('keydown', (e) => {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                const sn = String(serialSearch.value || '').trim();
                if (!sn) return;
                const check = Array.from(div.querySelectorAll('.material-serial-check')).find(el => String(el.value).toLowerCase() === sn.toLowerCase());
                if (check && !check.disabled) {
                    check.checked = true;
                    serialSearch.value = '';
                    div.dataset.autoFillSerialPrice = '1';
                    loadMaterialSerials(div, selectedMaterialSerials(div));
                }
            });

            if (pref.price) {
                div.dataset.keepSavedPrice = '1';
            }
            const preferredSerials = Array.isArray(pref.serial_numbers) ? pref.serial_numbers.filter(Boolean) : [];
            if (preferredSerials.length) {
                setSerialFallbacks(div, preferredSerials);
            }
            if (pref.product_id) {
                const product = findMaterialProduct(pref.product_id);
                if (product && catSel && product.category_id) catSel.value = String(product.category_id);
                setMaterialProduct(div, pref.product_id, { fillPrice: !pref.price, restoring: true, preferredSerials });
            }
            if (pref.quantity) div.querySelector('.material-qty-input').value = String(pref.quantity);
            if (pref.price) div.querySelector('.material-price-input').value = String(pref.price);
            if (pref.notes) div.querySelector('.material-notes-input').value = String(pref.notes || '');
            if (window.attachRupiahFormatter) window.attachRupiahFormatter();
            div.querySelectorAll('input,select').forEach(el => el.addEventListener('input', () => {
                if (typeof window.refreshServiceMaterialTotals === 'function') window.refreshServiceMaterialTotals();
            }));
            div.querySelector('.remove-material')?.addEventListener('click', () => {
                div.remove();
                if (typeof window.refreshServiceMaterialTotals === 'function') window.refreshServiceMaterialTotals();
            });
        }

        function refreshMaterialProductOptions() {
            document.querySelectorAll('#material-rows .material-row').forEach(row => {
                const catSel = row.querySelector('.material-category-select');
                const currentCat = catSel?.value || '';
                const currentProd = row.querySelector('.material-product-id')?.value || '';
                if (catSel) catSel.innerHTML = materialCategoryOptionsHtml(currentCat);
                if (currentProd && !findMaterialProduct(currentProd)) {
                    setMaterialProduct(row, '');
                } else if (currentProd) {
                    setMaterialProduct(row, currentProd, { fillPrice: false, preferredSerials: selectedMaterialSerials(row) });
                }
            });
        }

        document.addEventListener('click', (e) => {
            if (!e.target.closest('.material-product-trigger') && !e.target.closest('.material-product-dropdown')) {
                closeAllMaterialDropdowns();
            }
        });
