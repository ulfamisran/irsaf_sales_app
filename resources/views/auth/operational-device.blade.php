<x-guest-layout>
    <h1 class="text-lg font-semibold text-gray-900">{{ __('Laptop operasional') }}</h1>

    <p class="mt-2 text-sm text-gray-600">
        {{ __('IP publik perangkat ini: :ip', ['ip' => $publicIp ?: __('tidak dikenali')]) }}
    </p>

    @if ($step === 'phrase')
        <p class="mt-4 text-sm text-gray-600">
            {{ __('Ketik persis kalimat berikut untuk mendaftarkan laptop ini sebagai perangkat operasional.') }}
        </p>
        <p class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm font-semibold tracking-wide text-slate-900">
            {{ $phrase }}
        </p>

        <form method="POST" action="{{ route('device-registration.store') }}" class="mt-4">
            @csrf
            <label for="confirmation" class="text-sm font-medium text-gray-700">{{ __('Kalimat validasi') }}</label>
            <textarea id="confirmation" name="confirmation" rows="3" required autocomplete="off" autocapitalize="characters" spellcheck="false" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">{{ old('confirmation') }}</textarea>
            <x-input-error :messages="$errors->get('confirmation')" class="mt-2" />

            <div class="mt-4 flex items-center justify-end gap-3">
                <x-primary-button>{{ __('Daftarkan') }}</x-primary-button>
            </div>
        </form>

        <form method="POST" action="{{ route('device-registration.decline') }}" class="mt-3">
            @csrf
            <button type="submit" class="text-sm text-gray-600 underline hover:text-gray-900">
                {{ __('Ini bukan laptop operasional') }}
            </button>
        </form>
    @else
        <p class="mt-4 text-sm text-gray-600">
            {{ __('Apakah perangkat ini adalah laptop operasional Anda untuk mengakses sistem Irsaf Computer?') }}
        </p>

        <div class="mt-4 flex items-center justify-end gap-3">
            <form method="POST" action="{{ route('device-registration.decline') }}">
                @csrf
                <x-secondary-button type="submit">{{ __('Tidak') }}</x-secondary-button>
            </form>
            <form method="POST" action="{{ route('device-registration.confirm') }}">
                @csrf
                <x-primary-button>{{ __('Iya') }}</x-primary-button>
            </form>
        </div>
    @endif
</x-guest-layout>
