<x-app-layout>
    <x-slot name="title">{{ __('Permintaan Perangkat') }}</x-slot>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Permintaan Perangkat') }}</h2>
            <a href="{{ route('user-devices.index') }}" class="inline-flex items-center rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                {{ __('Perangkat User') }}
            </a>
        </div>
    </x-slot>

    <div class="max-w-6xl mx-auto">
        @if (session('success'))
            <div class="mb-4 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="mb-4 rounded-xl bg-red-50 border border-red-200 p-4 text-red-800">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <div class="bg-white shadow-sm rounded-xl overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-lg font-semibold text-slate-800">{{ __('Menunggu konfirmasi') }}</h3>
                <p class="mt-1 text-sm text-slate-500">{{ __('Persetujuan mengaktifkan kredensial di browser yang mengajukan permintaan. Alamat IP tidak menentukan perangkat.') }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead>
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('User') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Perangkat') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Sistem') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Waktu') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase text-slate-500">{{ __('Aksi') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($pending as $device)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium text-slate-800">{{ $device->user?->name ?: __('User dihapus') }}</p>
                                    <p class="text-sm text-slate-500">{{ $device->user?->email }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p class="font-medium text-slate-800">{{ $device->device_name }}</p>
                                    <p class="text-sm text-slate-500">{{ $device->device_type }} · {{ $device->browser }}</p>
                                </td>
                                <td class="px-4 py-3 text-slate-700">{{ $device->operating_system }}</td>
                                <td class="px-4 py-3 text-sm text-slate-600">{{ $device->created_at?->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-2">
                                        <form method="POST" action="{{ route('device-requests.approve', $device) }}">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">{{ __('Setujui') }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('device-requests.reject', $device) }}">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Tolak') }}</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500">{{ __('Tidak ada permintaan perangkat.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="bg-white shadow-sm rounded-xl overflow-hidden mt-6">
            <div class="px-6 py-4 border-b border-slate-100">
                <h3 class="text-lg font-semibold text-slate-800">{{ __('Riwayat') }}</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead>
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('User') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Perangkat') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Login terakhir') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Diproses') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($history as $device)
                            <tr>
                                <td class="px-4 py-3 text-slate-800">{{ $device->user?->name ?: __('User dihapus') }}</td>
                                <td class="px-4 py-3 text-slate-800">{{ $device->device_name }} · {{ $device->browser }}</td>
                                <td class="px-4 py-3 text-sm {{ $device->status === 'approved' ? 'text-emerald-700' : 'text-red-700' }}">
                                    {{ $device->status === 'approved' ? __('Disetujui') : ($device->status === 'rejected' ? __('Ditolak') : __('Dicabut')) }}
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-600">{{ $device->last_login_at?->format('d/m/Y H:i') ?: '-' }}</td>
                                <td class="px-4 py-3 text-sm text-slate-600">
                                    {{ $device->approver?->name ?: '-' }}
                                    <span class="text-slate-400">{{ $device->approved_at?->format('d/m/Y H:i') }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500">{{ __('Belum ada riwayat.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
