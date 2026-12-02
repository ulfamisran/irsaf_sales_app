<?php

namespace App\Services;

use App\Models\DeviceRegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class DeviceRegistrationRequestService
{
    public function __construct(
        private UserPublicIpAccess $access
    ) {}

    /**
     * @return array{url?: string, note?: string}
     */
    public function offerForLogin(User $user, ?string $ip): array
    {
        if (! Schema::hasTable('device_registration_requests') || ! $this->canRequest($user, $ip)) {
            return [];
        }

        $pending = $this->pendingFor($user, (string) $ip);
        if ($pending) {
            return [
                'note' => __('Permintaan registrasi perangkat ini sudah menunggu konfirmasi Super Admin.'),
            ];
        }

        return [
            'url' => URL::temporarySignedRoute(
                'device-requests.submit',
                now()->addMinutes(30),
                ['user' => $user->id, 'ip' => $ip]
            ),
            'label' => match ($this->access->deviceCount($user)) {
                1 => __('Ajukan registrasi perangkat kedua'),
                2 => __('Ajukan registrasi perangkat ketiga'),
                default => __('Ajukan registrasi perangkat ini'),
            },
        ];
    }

    public function submit(User $user, string $signedIp, ?string $currentIp): string
    {
        if (! $this->access->sameAddress($signedIp, $currentIp)) {
            throw ValidationException::withMessages([
                'email' => __('Permintaan hanya bisa dikirim dari perangkat yang sama.'),
            ]);
        }

        if ($this->access->allows($user, $currentIp)) {
            return __('IP perangkat ini sudah terdaftar. Silakan masuk kembali.');
        }

        if ($this->access->deviceCount($user) >= UserPublicIpAccess::MAX_DEVICES) {
            throw ValidationException::withMessages([
                'email' => __('User ini sudah memiliki :count perangkat terdaftar.', [
                    'count' => UserPublicIpAccess::MAX_DEVICES,
                ]),
            ]);
        }

        if ($this->pendingFor($user, (string) $currentIp)) {
            return __('Permintaan registrasi perangkat ini sudah menunggu konfirmasi Super Admin.');
        }

        DeviceRegistrationRequest::query()->create([
            'user_id' => $user->id,
            'ip_address' => $currentIp,
            'status' => DeviceRegistrationRequest::PENDING,
        ]);

        return __('Permintaan registrasi perangkat sudah dikirim. Menunggu konfirmasi Super Admin.');
    }

    public function approve(DeviceRegistrationRequest $request, User $reviewer): void
    {
        DB::transaction(function () use ($request, $reviewer) {
            $locked = DeviceRegistrationRequest::query()->whereKey($request->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $this->approveLocked($locked, $reviewer);
            $request->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private function approveLocked(DeviceRegistrationRequest $request, User $reviewer): void
    {
        if ($request->status !== DeviceRegistrationRequest::PENDING) {
            throw ValidationException::withMessages([
                'request' => __('Permintaan ini sudah diproses.'),
            ]);
        }

        $user = $request->user;
        if (! $user) {
            throw ValidationException::withMessages([
                'request' => __('User permintaan ini tidak ditemukan.'),
            ]);
        }

        if ($user->publicIps()->where('ip_address', '*')->exists()) {
            throw ValidationException::withMessages([
                'request' => __('User ini masih diizinkan di semua perangkat. Batasi IP-nya sebelum menyetujui permintaan ini.'),
            ]);
        }

        $alreadyAllowed = $this->access->allows($user, $request->ip_address);
        if (! $alreadyAllowed && $this->access->deviceCount($user) >= UserPublicIpAccess::MAX_DEVICES) {
            throw ValidationException::withMessages([
                'request' => __('User ini sudah memiliki :count perangkat terdaftar.', [
                    'count' => UserPublicIpAccess::MAX_DEVICES,
                ]),
            ]);
        }

        if (! $alreadyAllowed) {
            $this->access->register($user, $request->ip_address, 'Perangkat kedua', $reviewer->id);
        }

        $this->mark($request, $reviewer, DeviceRegistrationRequest::APPROVED);
    }

    public function reject(DeviceRegistrationRequest $request, User $reviewer): void
    {
        if ($request->status !== DeviceRegistrationRequest::PENDING) {
            throw ValidationException::withMessages([
                'request' => __('Permintaan ini sudah diproses.'),
            ]);
        }

        $this->mark($request, $reviewer, DeviceRegistrationRequest::REJECTED);
    }

    private function canRequest(User $user, ?string $ip): bool
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if ($this->access->allows($user, $ip) || $this->access->deviceCount($user) >= UserPublicIpAccess::MAX_DEVICES) {
            return false;
        }

        return true;
    }

    private function pendingFor(User $user, string $ip): ?DeviceRegistrationRequest
    {
        return DeviceRegistrationRequest::query()
            ->where('user_id', $user->id)
            ->where('status', DeviceRegistrationRequest::PENDING)
            ->get()
            ->first(fn (DeviceRegistrationRequest $request) => $this->access->sameAddress($request->ip_address, $ip));
    }

    private function mark(DeviceRegistrationRequest $request, User $reviewer, string $status): void
    {
        $request->forceFill([
            'status' => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
        ])->save();
    }
}
