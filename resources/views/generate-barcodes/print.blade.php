<x-app-layout>
    <x-slot name="title">{{ __('Cetak Barcode') }}</x-slot>
    <x-slot name="header">
        <div class="flex items-center gap-4">
            <a href="{{ route('generate-barcodes.index') }}" class="text-slate-500 hover:text-slate-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Cetak Barcode') }}</h2>
        </div>
    </x-slot>

    <div class="max-w-4xl mx-auto">
        @if ($errors->any())
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('generate-barcodes.print') }}" target="_blank" class="card-modern p-6 space-y-5">
            @csrf
            @foreach ($temps as $temp)
                <input type="hidden" name="temp_ids[]" value="{{ $temp->id }}">
            @endforeach

            <div>
                <p class="text-sm font-medium text-slate-700 mb-2">{{ __('SN yang akan dicetak') }} ({{ $temps->count() }})</p>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 max-h-48 overflow-y-auto font-mono text-sm space-y-1">
                    @foreach ($temps as $temp)
                        <div>{{ $temp->serial_number }}</div>
                    @endforeach
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <x-input-label for="template_id" :value="__('Template Label')" />
                    <select name="template_id" id="template_id" required class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($templates as $tpl)
                            <option value="{{ $tpl->id }}" @selected(old('template_id', $tpl->is_default ? $tpl->id : null) == $tpl->id)>
                                {{ $tpl->name }} ({{ $tpl->sizeLabel() }})
                            </option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">
                        <a href="{{ route('generate-barcodes.templates') }}" class="text-indigo-600 hover:underline">{{ __('Kelola template ukuran') }}</a>
                    </p>
                </div>
                <div>
                    <x-input-label for="duplicates" :value="__('Jumlah Duplikat per SN')" />
                    <input type="number" name="duplicates" id="duplicates" min="1" max="50" value="{{ old('duplicates', 1) }}" required
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    <p class="mt-1 text-xs text-slate-500">{{ __('Contoh: 3 → tiap SN tercetak 3 kali berurutan (A,A,A,B,B,B,…).') }}</p>
                </div>
            </div>

            <div class="rounded-lg bg-indigo-50 border border-indigo-100 px-4 py-3 text-sm text-indigo-900">
                {{ __('Total label') }}:
                <strong id="total-labels">{{ $temps->count() }}</strong>
                = {{ $temps->count() }} SN × <span id="dup-text">1</span> duplikat
            </div>

            <div>
                <x-input-label for="notes" :value="__('Catatan Cetak (Opsional)')" />
                <input type="text" name="notes" id="notes" value="{{ old('notes') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
            </div>

            <div class="flex justify-end gap-2">
                <a href="{{ route('generate-barcodes.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Kembali') }}</a>
                <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700">{{ __('Cetak PDF') }}</button>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const snCount = {{ $temps->count() }};
            const dup = document.getElementById('duplicates');
            const total = document.getElementById('total-labels');
            const dupText = document.getElementById('dup-text');
            function refresh() {
                const d = Math.max(1, parseInt(dup.value || '1', 10));
                total.textContent = String(snCount * d);
                dupText.textContent = String(d);
            }
            dup.addEventListener('input', refresh);
            refresh();
        });
    </script>
</x-app-layout>
