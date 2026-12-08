<x-guest-layout wide>
    <h1 class="text-3xl font-semibold text-gray-900">{{ __('Laptop operasional') }}</h1>

    <p class="mt-4 text-lg text-gray-600">
        {{ __('Identitas laptop ini disimpan di browser, bukan dari alamat IP. Browser lain dianggap perangkat berbeda.') }}
    </p>

    @if ($step === 'phrase')
        <p class="mt-6 text-lg text-gray-600">
            {{ __('Ketik persis kalimat berikut untuk mendaftarkan laptop ini sebagai perangkat operasional.') }}
        </p>
        <p class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-5 text-xl font-semibold tracking-wide text-slate-900">
            {{ $phrase }}
        </p>

        <form method="POST" action="{{ route('device-registration.store') }}" class="mt-6">
            @csrf
            <label for="device_name" class="text-lg font-medium text-gray-700">{{ __('Nama laptop') }}</label>
            <p class="mt-1 text-sm text-gray-500">{{ __('Isi nama laptop, misalnya LAPTOP KASIR LENOVO ULFA.') }}</p>
            <input id="device_name" name="device_name" type="text" value="{{ old('device_name') }}" required maxlength="100" autocomplete="off" placeholder="LAPTOP KASIR LENOVO ULFA" class="mt-2 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-lg">
            <x-input-error :messages="$errors->get('device_name')" class="mt-2" />

            <label for="confirmation" class="mt-6 block text-lg font-medium text-gray-700">{{ __('Kalimat validasi') }}</label>
            <textarea id="confirmation" name="confirmation" rows="4" required autocomplete="off" autocapitalize="characters" spellcheck="false" class="mt-2 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-lg">{{ old('confirmation') }}</textarea>
            <x-input-error :messages="$errors->get('confirmation')" class="mt-2" />

            <div class="mt-6">
                <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-emerald-600 px-6 py-4 text-lg font-semibold text-white hover:bg-emerald-700">
                    {{ __('Daftarkan') }}
                </button>
            </div>
        </form>

        <form method="POST" action="{{ route('device-registration.decline') }}" class="mt-4">
            @csrf
            <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-red-600 px-6 py-4 text-lg font-semibold text-white hover:bg-red-700">
                {{ __('Ini bukan laptop operasional') }}
            </button>
        </form>
    @else
        <p class="mt-6 text-xl leading-relaxed text-gray-700">
            {{ __('Apakah perangkat ini adalah laptop operasional Anda untuk mengakses sistem Irsaf Computer?') }}
        </p>

        <div class="mt-8 grid grid-cols-2 gap-4">
            <form method="POST" action="{{ route('device-registration.decline') }}">
                @csrf
                <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-red-600 px-6 py-4 text-lg font-semibold text-white hover:bg-red-700">
                    {{ __('Tidak') }}
                </button>
            </form>
            <form method="POST" action="{{ route('device-registration.confirm') }}">
                @csrf
                <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-emerald-600 px-6 py-4 text-lg font-semibold text-white hover:bg-emerald-700">
                    {{ __('Iya') }}
                </button>
            </form>
        </div>
    @endif
</x-guest-layout>
