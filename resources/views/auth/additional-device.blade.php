<x-guest-layout wide>
    <h1 class="text-3xl font-semibold text-gray-900">{{ __('Perangkat :slot', ['slot' => $slot]) }}</h1>

    <p class="mt-4 text-lg text-gray-600">
        {{ __('Perangkat kedua dan ketiga tidak langsung aktif. Super Admin harus memverifikasi permintaan ini sebelum browser ini bisa masuk.') }}
    </p>

    <form method="POST" action="{{ request()->fullUrl() }}" class="mt-6">
        @csrf
        <label for="device_name" class="text-lg font-medium text-gray-700">{{ __('Nama laptop') }}</label>
        <p class="mt-1 text-sm text-gray-500">{{ __('Isi nama laptop, misalnya LAPTOP KASIR LENOVO ULFA.') }}</p>
        <input id="device_name" name="device_name" type="text" value="{{ old('device_name') }}" required maxlength="100" autocomplete="off" placeholder="LAPTOP KASIR LENOVO ULFA" class="mt-2 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-lg">
        <x-input-error :messages="$errors->get('device_name')" class="mt-2" />

        <div class="mt-6">
            <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-emerald-600 px-6 py-4 text-lg font-semibold text-white hover:bg-emerald-700">
                {{ __('Ajukan verifikasi') }}
            </button>
        </div>
    </form>
</x-guest-layout>
