<x-app-layout>
    <x-slot name="title">{{ __('Perangkat User') }}</x-slot>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-slate-800 leading-tight">{{ __('Perangkat User') }}</h2>
            <a href="{{ route('device-requests.index') }}" class="inline-flex items-center rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                {{ __('Permintaan Perangkat') }}
            </a>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto">
        @if ($tableMissing)
            <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-800">
                {{ __('Tabel perangkat belum tersedia.') }}
            </div>
        @endif

        <div class="mb-6 overflow-hidden rounded-xl bg-white shadow-sm">
            <div class="border-b border-slate-100 p-4">
                <form method="GET" action="{{ route('user-devices.index') }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[220px] flex-1">
                        <label class="mb-1 block text-sm font-medium text-slate-700">{{ __('Cari user') }}</label>
                        <input type="text" name="search" value="{{ $search }}" placeholder="{{ __('Nama / email...') }}"
                            class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div class="min-w-[180px]">
                        <label class="mb-1 block text-sm font-medium text-slate-700">{{ __('Status perangkat') }}</label>
                        <select name="status" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ __('Semua status') }}</option>
                            <option value="approved" @selected($status === 'approved')>{{ __('Disetujui') }}</option>
                            <option value="pending" @selected($status === 'pending')>{{ __('Menunggu') }}</option>
                            <option value="rejected" @selected($status === 'rejected')>{{ __('Ditolak') }}</option>
                            <option value="revoked" @selected($status === 'revoked')>{{ __('Dicabut') }}</option>
                        </select>
                    </div>
                    <div class="min-w-[200px]">
                        <label class="mb-1 block text-sm font-medium text-slate-700">{{ __('Registrasi') }}</label>
                        <select name="registration" class="w-full rounded-lg border border-slate-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ __('Semua user') }}</option>
                            <option value="has" @selected($registration === 'has')>{{ __('Sudah punya perangkat') }}</option>
                            <option value="none" @selected($registration === 'none')>{{ __('Belum punya perangkat') }}</option>
                        </select>
                    </div>
                    <div class="flex gap-2">
                        <button type="submit" class="inline-flex items-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">
                            {{ __('Filter') }}
                        </button>
                        <a href="{{ route('user-devices.index') }}" class="inline-flex items-center rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200">
                            {{ __('Reset') }}
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <div class="space-y-4">
            @forelse ($users as $user)
                <section class="overflow-hidden rounded-xl bg-white shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
                        <div>
                            <h3 class="text-base font-semibold text-slate-800">{{ $user->name }}</h3>
                            <p class="text-sm text-slate-500">{{ $user->email }}</p>
                            <p class="mt-1 text-sm text-slate-600">{{ $user->roles->pluck('display_name')->filter()->implode(', ') ?: '-' }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2 text-xs font-medium">
                            <span class="rounded-lg bg-emerald-100 px-2 py-1 text-emerald-800">
                                {{ __('Disetujui') }}: {{ $user->approved_devices_count }}
                            </span>
                            <span class="rounded-lg bg-amber-100 px-2 py-1 text-amber-800">
                                {{ __('Menunggu') }}: {{ $user->pending_devices_count }}
                            </span>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200">
                            <thead>
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Nama perangkat') }}</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Jenis') }}</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Sistem') }}</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Status') }}</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Terdaftar') }}</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase text-slate-500">{{ __('Login terakhir') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse ($user->devices as $device)
                                    @php
                                        $statusLabel = match ($device->status) {
                                            'approved' => __('Disetujui'),
                                            'pending' => __('Menunggu'),
                                            'rejected' => __('Ditolak'),
                                            'revoked' => __('Dicabut'),
                                            default => $device->status,
                                        };
                                        $statusClass = match ($device->status) {
                                            'approved' => 'bg-emerald-100 text-emerald-800',
                                            'pending' => 'bg-amber-100 text-amber-800',
                                            'rejected' => 'bg-rose-100 text-rose-800',
                                            default => 'bg-slate-100 text-slate-700',
                                        };
                                    @endphp
                                    <tr>
                                        <td class="px-4 py-3">
                                            <p class="font-medium text-slate-800">{{ $device->device_name }}</p>
                                            @if ($device->approver)
                                                <p class="text-xs text-slate-500">{{ __('Diproses oleh') }} {{ $device->approver->name }}</p>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $device->device_type ?: '-' }} · {{ $device->browser ?: '-' }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $device->operating_system ?: '-' }}</td>
                                        <td class="px-4 py-3">
                                            <span class="rounded-lg px-2 py-1 text-xs font-medium {{ $statusClass }}">{{ $statusLabel }}</span>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-slate-600">{{ $device->created_at?->format('d/m/Y H:i') ?: '-' }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-600">{{ $device->last_login_at?->format('d/m/Y H:i') ?: '-' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-4 py-6 text-center text-sm text-slate-500">{{ __('Belum ada perangkat terdaftar.') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @empty
                <div class="rounded-xl bg-white px-4 py-12 text-center text-sm text-slate-500 shadow-sm">
                    {{ __('Tidak ada user yang sesuai filter.') }}
                </div>
            @endforelse
        </div>

        @if ($users->hasPages())
            <div class="mt-4">{{ $users->links() }}</div>
        @endif
    </div>
</x-app-layout>
