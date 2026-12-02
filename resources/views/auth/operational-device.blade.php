<x-guest-layout wide>
    <h1 class="text-3xl font-semibold text-gray-900">{{ __('Laptop operasional') }}</h1>

    <p class="mt-4 text-lg text-gray-600">
        {{ __('IP publik perangkat ini: :ip', ['ip' => $publicIp ?: __('tidak dikenali')]) }}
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
            <label for="confirmation" class="text-lg font-medium text-gray-700">{{ __('Kalimat validasi') }}</label>
            <textarea id="confirmation" name="confirmation" rows="4" required autocomplete="off" autocapitalize="characters" spellcheck="false" class="mt-2 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-lg">{{ old('confirmation') }}</textarea>
            <x-input-error :messages="$errors->get('confirmation')" class="mt-2" />

            <div class="mt-6 flex items-center justify-end">
                <button type="submit" class="inline-flex items-center justify-center rounded-md bg-gray-800 px-10 py-3 text-base font-semibold uppercase tracking-widest text-white hover:bg-gray-700">
                    {{ __('Daftarkan') }}
                </button>
            </div>
        </form>

        <form method="POST" action="{{ route('device-registration.decline') }}" class="mt-4">
            @csrf
            <button type="submit" class="text-base text-gray-600 underline hover:text-gray-900">
                {{ __('Ini bukan laptop operasional') }}
            </button>
        </form>
    @else
        <p class="mt-6 text-xl leading-relaxed text-gray-700">
            {{ __('Apakah perangkat ini adalah laptop operasional Anda untuk mengakses sistem Irsaf Computer?') }}
        </p>

        <div class="mt-8 flex items-center justify-end gap-4">
            <form method="POST" action="{{ route('device-registration.decline') }}">
                @csrf
                <button type="submit" class="inline-flex items-center justify-center rounded-md border border-gray-300 bg-white px-10 py-3 text-base font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50">
                    {{ __('Tidak') }}
                </button>
            </form>
            <form method="POST" action="{{ route('device-registration.confirm') }}">
                @csrf
                <button type="submit" class="inline-flex items-center justify-center rounded-md bg-gray-800 px-10 py-3 text-base font-semibold uppercase tracking-widest text-white hover:bg-gray-700">
                    {{ __('Iya') }}
                </button>
            </form>
        </div>
    @endif
</x-guest-layout>
