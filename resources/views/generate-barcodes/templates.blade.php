<x-app-layout>
    <x-slot name="title">{{ __('Template Label Barcode') }}</x-slot>
    <x-slot name="header">
        <div class="flex items-center gap-4">
            <a href="{{ route('generate-barcodes.index') }}" class="text-slate-500 hover:text-slate-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Template Label Barcode') }}</h2>
        </div>
    </x-slot>

    <div class="max-w-5xl mx-auto space-y-6">
        @if (session('success'))
            <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        @if (auth()->user()?->canModule('generate-barcodes', 'create'))
            <form method="POST" action="{{ route('generate-barcodes.templates.store') }}" class="card-modern p-6 grid grid-cols-1 md:grid-cols-5 gap-4 items-end">
                @csrf
                <div class="md:col-span-2">
                    <x-input-label for="name" :value="__('Nama Template')" />
                    <input type="text" name="name" id="name" required value="{{ old('name') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <x-input-label for="width_mm" :value="__('Lebar (mm)')" />
                    <input type="number" step="0.01" min="10" name="width_mm" id="width_mm" required value="{{ old('width_mm', 50) }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <x-input-label for="height_mm" :value="__('Tinggi (mm)')" />
                    <input type="number" step="0.01" min="10" name="height_mm" id="height_mm" required value="{{ old('height_mm', 25) }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div class="space-y-2">
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_default" value="1" class="rounded border-slate-300 text-indigo-600"> {{ __('Default') }}
                    </label>
                    <button type="submit" class="w-full inline-flex justify-center items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">{{ __('Tambah') }}</button>
                </div>
            </form>
        @endif

        <div class="card-modern overflow-hidden">
            <div class="p-6 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Nama') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Ukuran') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-medium text-slate-500 uppercase">{{ __('Status') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-slate-500 uppercase">{{ __('Aksi') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @foreach ($templates as $tpl)
                            <tr>
                                <td class="px-3 py-2">
                                    {{ $tpl->name }}
                                    @if ($tpl->is_default)
                                        <span class="ml-1 text-xs text-indigo-700 font-medium">({{ __('Default') }})</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $tpl->sizeLabel() }}</td>
                                <td class="px-3 py-2">{{ $tpl->is_active ? __('Aktif') : __('Nonaktif') }}</td>
                                <td class="px-3 py-2 text-right">
                                    @if (auth()->user()?->canModule('generate-barcodes', 'update'))
                                        <details class="inline-block text-left">
                                            <summary class="cursor-pointer text-indigo-600 text-xs font-medium">{{ __('Ubah') }}</summary>
                                            <form method="POST" action="{{ route('generate-barcodes.templates.update', $tpl) }}" class="mt-2 p-3 border rounded-lg bg-slate-50 space-y-2 w-64">
                                                @csrf
                                                @method('PUT')
                                                <input type="text" name="name" value="{{ $tpl->name }}" required class="block w-full rounded-md border-gray-300 text-sm">
                                                <div class="grid grid-cols-2 gap-2">
                                                    <input type="number" step="0.01" min="10" name="width_mm" value="{{ $tpl->width_mm }}" required class="block w-full rounded-md border-gray-300 text-sm" placeholder="Lebar">
                                                    <input type="number" step="0.01" min="10" name="height_mm" value="{{ $tpl->height_mm }}" required class="block w-full rounded-md border-gray-300 text-sm" placeholder="Tinggi">
                                                </div>
                                                <label class="inline-flex items-center gap-2 text-xs">
                                                    <input type="checkbox" name="is_active" value="1" class="rounded border-slate-300" @checked($tpl->is_active)> {{ __('Aktif') }}
                                                </label>
                                                <label class="inline-flex items-center gap-2 text-xs">
                                                    <input type="checkbox" name="is_default" value="1" class="rounded border-slate-300" @checked($tpl->is_default)> {{ __('Default') }}
                                                </label>
                                                <button type="submit" class="w-full px-2 py-1 rounded bg-indigo-600 text-white text-xs">{{ __('Simpan') }}</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
