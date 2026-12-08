<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserDevice;
use App\Support\DeviceIpCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;

class DeviceCredentialService
{
    public const COOKIE = 'device_credential';

    public const MAX_DEVICES = 3;

    public function enforced(): bool
    {
        return DeviceIpCheck::enabled() && Schema::hasTable('user_devices');
    }

    public function approvedCount(User $user): int
    {
        if (! Schema::hasTable('user_devices')) {
            return 0;
        }

        return $user->devices()->where('status', UserDevice::APPROVED)->count();
    }

    public function authenticate(User $user, Request $request): ?UserDevice
    {
        $parsed = $this->readCookie($request);
        if ($parsed === null) {
            return null;
        }

        $device = UserDevice::query()
            ->where('device_uuid', $parsed['uuid'])
            ->where('user_id', $user->id)
            ->first();

        if (! $device || ! hash_equals($device->credential_hash, $this->hash($parsed['secret']))) {
            return null;
        }

        return $device;
    }

    public function touch(UserDevice $device, Request $request): void
    {
        $profile = $this->profile($request);
        $device->forceFill([
            'device_type' => $profile['device_type'],
            'operating_system' => $profile['operating_system'],
            'browser' => $profile['browser'],
            'user_agent' => $profile['user_agent'],
            'last_login_at' => now(),
        ])->save();
    }

    public function registerApproved(User $user, Request $request, string $name): SymfonyCookie
    {
        if ($this->approvedCount($user) > 0) {
            throw ValidationException::withMessages([
                'device_name' => __('Perangkat kedua dan ketiga harus menunggu verifikasi Super Admin.'),
            ]);
        }

        return $this->create($user, $request, $name, UserDevice::APPROVED, $user)->cookie;
    }

    /**
     * @return array{cookie: ?SymfonyCookie, message: string}
     */
    public function requestAdditional(User $user, Request $request, string $name): array
    {
        $existing = $this->authenticate($user, $request);
        if ($existing?->isPending()) {
            return [
                'cookie' => null,
                'message' => __('Perangkat ini sudah menunggu persetujuan Super Admin.'),
            ];
        }

        if ($existing?->isApproved()) {
            return [
                'cookie' => null,
                'message' => __('Perangkat ini sudah terdaftar. Silakan masuk kembali.'),
            ];
        }

        $approved = $this->approvedCount($user);
        if ($approved < 1) {
            throw ValidationException::withMessages([
                'device_name' => __('Daftarkan laptop pertama dari halaman login terlebih dahulu.'),
            ]);
        }

        if ($approved >= self::MAX_DEVICES) {
            throw ValidationException::withMessages([
                'device_name' => __('User ini sudah memiliki :count perangkat terdaftar.', [
                    'count' => self::MAX_DEVICES,
                ]),
            ]);
        }

        $pending = $user->devices()->where('status', UserDevice::PENDING)->count();
        if ($pending >= self::MAX_DEVICES - $approved) {
            throw ValidationException::withMessages([
                'device_name' => __('Permintaan perangkat yang menunggu verifikasi sudah memenuhi kuota.'),
            ]);
        }

        $issued = $this->create($user, $request, $name, UserDevice::PENDING, null);

        return [
            'cookie' => $issued->cookie,
            'message' => __('Permintaan perangkat sudah dikirim. Menunggu persetujuan Super Admin. Gunakan browser ini saat masuk kembali.'),
        ];
    }

    /**
     * @return array{url?: string, note?: string, label?: string}
     */
    public function offer(User $user, Request $request): array
    {
        if (! $this->enforced()) {
            return [];
        }

        $known = $this->authenticate($user, $request);
        if ($known?->isPending()) {
            return [
                'note' => __('Perangkat ini sudah menunggu persetujuan Super Admin.'),
            ];
        }

        $count = $this->approvedCount($user);
        if ($count < 1 || $count >= self::MAX_DEVICES) {
            return [];
        }

        return [
            'url' => URL::temporarySignedRoute(
                'device-requests.submit',
                now()->addMinutes(30),
                ['user' => $user->id]
            ),
            'label' => $count === 1
                ? __('Ajukan registrasi perangkat kedua')
                : __('Ajukan registrasi perangkat ketiga'),
        ];
    }

    public function approve(UserDevice $device, User $reviewer): void
    {
        if (! $device->isPending()) {
            throw ValidationException::withMessages([
                'request' => __('Permintaan ini sudah diproses.'),
            ]);
        }

        $owner = $device->user;
        if (! $owner) {
            throw ValidationException::withMessages([
                'request' => __('User permintaan ini tidak ditemukan.'),
            ]);
        }

        if ($this->approvedCount($owner) >= self::MAX_DEVICES) {
            throw ValidationException::withMessages([
                'request' => __('User ini sudah memiliki :count perangkat terdaftar.', [
                    'count' => self::MAX_DEVICES,
                ]),
            ]);
        }

        $device->forceFill([
            'status' => UserDevice::APPROVED,
            'approved_by' => $reviewer->id,
            'approved_at' => now(),
        ])->save();
    }

    public function reject(UserDevice $device, User $reviewer): void
    {
        if (! $device->isPending()) {
            throw ValidationException::withMessages([
                'request' => __('Permintaan ini sudah diproses.'),
            ]);
        }

        $device->forceFill([
            'status' => UserDevice::REJECTED,
            'approved_by' => $reviewer->id,
            'approved_at' => now(),
        ])->save();
    }

    private function create(User $user, Request $request, string $name, string $status, ?User $approver): object
    {
        $secret = bin2hex(random_bytes(32));
        $profile = $this->profile($request);
        $device = UserDevice::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'device_uuid' => (string) Str::uuid(),
            'credential_hash' => $this->hash($secret),
            'device_name' => mb_substr($name, 0, 100),
            'device_type' => $profile['device_type'],
            'operating_system' => $profile['operating_system'],
            'browser' => $profile['browser'],
            'user_agent' => $profile['user_agent'],
            'status' => $status,
            'approved_by' => $approver?->id,
            'approved_at' => $approver ? now() : null,
        ]);

        return (object) [
            'device' => $device,
            'cookie' => $this->cookie($device->device_uuid, $secret),
        ];
    }

    private function cookie(string $uuid, string $secret): SymfonyCookie
    {
        return Cookie::make(
            self::COOKIE,
            $uuid.'|'.$secret,
            60 * 24 * 365 * 5,
            '/',
            null,
            (bool) config('session.secure'),
            true,
            false,
            'lax'
        );
    }

    /**
     * @return array{uuid: string, secret: string}|null
     */
    private function readCookie(Request $request): ?array
    {
        $value = (string) $request->cookie(self::COOKIE, '');
        if (! str_contains($value, '|')) {
            return null;
        }

        [$uuid, $secret] = explode('|', $value, 2);
        if (! Str::isUuid($uuid) || $secret === '') {
            return null;
        }

        return ['uuid' => $uuid, 'secret' => $secret];
    }

    private function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @return array{device_type: string, operating_system: string, browser: string, user_agent: ?string}
     */
    private function profile(Request $request): array
    {
        $agent = trim((string) $request->userAgent());
        $type = 'desktop';
        if (preg_match('/iPad|Tablet/i', $agent) === 1) {
            $type = 'tablet';
        } elseif (preg_match('/Mobile|Android|iPhone/i', $agent) === 1) {
            $type = 'mobile';
        }

        $system = 'Unknown';
        foreach ([
            'Windows' => 'Windows',
            'Android' => 'Android',
            'iPhone' => 'iOS',
            'iPad' => 'iOS',
            'Mac OS' => 'macOS',
            'Linux' => 'Linux',
        ] as $needle => $name) {
            if (str_contains($agent, $needle)) {
                $system = $name;
                break;
            }
        }

        $browser = 'Unknown';
        foreach ([
            'Edg/' => 'Edge',
            'OPR/' => 'Opera',
            'Chrome/' => 'Chrome',
            'Firefox/' => 'Firefox',
            'Safari/' => 'Safari',
        ] as $needle => $name) {
            if (str_contains($agent, $needle)) {
                $browser = $name;
                break;
            }
        }

        return [
            'device_type' => $type,
            'operating_system' => mb_substr($system, 0, 50),
            'browser' => mb_substr($browser, 0, 50),
            'user_agent' => $agent !== '' ? mb_substr($agent, 0, 2000) : null,
        ];
    }
}
