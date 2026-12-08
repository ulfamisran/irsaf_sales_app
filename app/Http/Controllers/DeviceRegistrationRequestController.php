<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserDevice;
use App\Services\DeviceCredentialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DeviceRegistrationRequestController extends Controller
{
    public function create(Request $request, User $user, DeviceCredentialService $devices): View|RedirectResponse
    {
        $approved = $devices->approvedCount($user);
        $pending = $user->devices()->where('status', UserDevice::PENDING)->count();
        if ($approved < 1 || $approved >= DeviceCredentialService::MAX_DEVICES || $pending >= DeviceCredentialService::MAX_DEVICES - $approved) {
            return redirect()
                ->route('login')
                ->withErrors(['email' => $approved >= DeviceCredentialService::MAX_DEVICES
                    ? __('User ini sudah memiliki :count perangkat terdaftar.', [
                        'count' => DeviceCredentialService::MAX_DEVICES,
                    ])
                    : ($approved < 1
                        ? __('Daftarkan laptop pertama dari halaman login terlebih dahulu.')
                        : __('Permintaan perangkat yang menunggu verifikasi sudah memenuhi kuota.')),
                ]);
        }

        return view('auth.additional-device', [
            'user' => $user,
            'slot' => $approved + 1,
        ]);
    }

    public function store(Request $request, User $user, DeviceCredentialService $devices): RedirectResponse
    {
        $deviceName = trim((string) $request->input('device_name'));
        if ($deviceName === '' || mb_strlen($deviceName) > 100) {
            throw ValidationException::withMessages([
                'device_name' => __('Isi nama laptop, misalnya LAPTOP KASIR LENOVO ULFA.'),
            ]);
        }

        try {
            $result = $devices->requestAdditional($user, $request, $deviceName);
        } catch (ValidationException $e) {
            return redirect()
                ->to($request->fullUrl())
                ->withErrors($e->errors())
                ->withInput();
        }

        $redirect = redirect()
            ->route('login')
            ->with('status', $result['message']);

        return $result['cookie'] ? $redirect->withCookie($result['cookie']) : $redirect;
    }

    public function index(Request $request): View
    {
        $this->ensureSuperAdmin($request);

        $pending = UserDevice::query()
            ->with('user')
            ->where('status', UserDevice::PENDING)
            ->latest()
            ->get();

        $history = UserDevice::query()
            ->with(['user', 'approver'])
            ->where('status', '!=', UserDevice::PENDING)
            ->latest()
            ->limit(30)
            ->get();

        return view('device-requests.index', [
            'pending' => $pending,
            'history' => $history,
        ]);
    }

    public function approve(Request $request, UserDevice $userDevice, DeviceCredentialService $devices): RedirectResponse
    {
        $this->ensureSuperAdmin($request);
        $devices->approve($userDevice, $request->user());

        return back()->with('success', __('Perangkat :name disetujui. User dapat masuk dari browser yang mengajukan permintaan.', [
            'name' => $userDevice->device_name,
        ]));
    }

    public function reject(Request $request, UserDevice $userDevice, DeviceCredentialService $devices): RedirectResponse
    {
        $this->ensureSuperAdmin($request);
        $devices->reject($userDevice, $request->user());

        return back()->with('success', __('Permintaan perangkat ditolak.'));
    }

    private function ensureSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->isStrictSuperAdmin(), 403);
    }
}
