<x-app-layout>
    <x-slot name="title">{{ __('Tambah SN Barcode') }}</x-slot>
    <x-slot name="header">
        <div class="flex items-center gap-4">
            <a href="{{ route('generate-barcodes.index') }}" class="text-slate-500 hover:text-slate-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Tambah SN ke Antrian Barcode') }}</h2>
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

        <form method="POST" action="{{ route('generate-barcodes.store') }}" class="card-modern p-6 space-y-5">
            @csrf
            <div>
                <x-input-label for="serial_numbers" :value="__('Nomor Serial')" />
                <textarea id="serial_numbers" name="serial_numbers" rows="12" required
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 font-mono text-sm"
                    placeholder="{{ __('Satu SN per baris (atau pisah koma)') }}">{{ old('serial_numbers') }}</textarea>
                <p class="mt-1 text-xs text-slate-500">{{ __('SN disimpan di antrian sementara (belum jadi unit stok). Unit dibuat saat SN diinput di pembelian.') }}</p>
            </div>
            <div>
                <x-input-label for="notes" :value="__('Catatan (Opsional)')" />
                <textarea id="notes" name="notes" rows="2" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('notes') }}</textarea>
            </div>
            <div class="flex justify-end gap-2">
                <a href="{{ route('generate-barcodes.index') }}" class="inline-flex items-center px-4 py-2 rounded-lg bg-slate-100 text-slate-700 text-sm font-medium hover:bg-slate-200">{{ __('Batal') }}</a>
                <button type="submit" class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Simpan ke Antrian') }}</button>
            </div>
        </form>
    </div>
</x-app-layout>
