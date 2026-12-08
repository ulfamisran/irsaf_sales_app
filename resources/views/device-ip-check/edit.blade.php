<x-app-layout>
    <x-slot name="title">{{ __('Pengecekan IP Perangkat') }}</x-slot>
    <x-slot name="header">
        <div>
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Pengecekan IP Perangkat') }}</h2>
            <p class="text-sm text-slate-500 mt-1">{{ __('Mengatur apakah login dan pencatatan transaksi memeriksa identitas perangkat di browser. Alamat IP tidak dipakai sebagai identitas.') }}</p>
        </div>
    </x-slot>

    <div class="max-w-xl mx-auto">
        @if (session('success'))
            <div class="mb-6 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif

        <form method="POST" action="{{ route('device-ip-check.update') }}" class="card-modern p-6 space-y-4">
            @csrf
            @method('PUT')
            <fieldset class="space-y-3">
                <legend class="text-sm font-medium text-slate-700">{{ __('Status pengecekan') }}</legend>
                <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                    <input type="radio" name="enabled" value="1" class="mt-1" @checked(old('enabled', $enabled ? '1' : '0') === '1')>
                    <span>
                        <span class="block font-medium text-slate-800">{{ __('Aktif') }}</span>
                        <span class="block text-sm text-slate-500">{{ __('User hanya bisa login dan mencatat transaksi dari perangkat yang kredensialnya terdaftar di browser.') }}</span>
                    </span>
                </label>
                <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                    <input type="radio" name="enabled" value="0" class="mt-1" @checked(old('enabled', $enabled ? '1' : '0') === '0')>
                    <span>
                        <span class="block font-medium text-slate-800">{{ __('Tidak aktif') }}</span>
                        <span class="block text-sm text-slate-500">{{ __('Identitas perangkat tidak diperiksa. User bisa masuk dari perangkat mana pun.') }}</span>
                    </span>
                </label>
            </fieldset>
            @error('enabled')
                <p class="text-sm text-red-600">{{ $message }}</p>
            @enderror
            <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium">{{ __('Simpan') }}</button>
        </form>
    </div>
</x-app-layout>
