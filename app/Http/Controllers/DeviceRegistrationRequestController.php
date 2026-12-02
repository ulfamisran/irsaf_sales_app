<?php

namespace App\Http\Controllers;

use App\Models\DeviceRegistrationRequest;
use App\Models\User;
use App\Services\DeviceRegistrationRequestService;
use App\Support\ClientIp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DeviceRegistrationRequestController extends Controller
{
    public function submit(Request $request, User $user, DeviceRegistrationRequestService $requests): RedirectResponse
    {
        try {
            $message = $requests->submit($user, (string) $request->query('ip'), ClientIp::publicAddress($request));
        } catch (ValidationException $e) {
            return redirect()
                ->route('login')
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('login')
            ->with('status', $message);
    }

    public function index(Request $request): View
    {
        $this->ensureSuperAdmin($request);

        $pending = DeviceRegistrationRequest::query()
            ->with('user')
            ->where('status', DeviceRegistrationRequest::PENDING)
            ->latest()
            ->get();

        $history = DeviceRegistrationRequest::query()
            ->with(['user', 'reviewer'])
            ->where('status', '!=', DeviceRegistrationRequest::PENDING)
            ->latest()
            ->limit(30)
            ->get();

        return view('device-requests.index', [
            'pending' => $pending,
            'history' => $history,
        ]);
    }

    public function approve(Request $request, DeviceRegistrationRequest $deviceRegistrationRequest, DeviceRegistrationRequestService $requests): RedirectResponse
    {
        $this->ensureSuperAdmin($request);
        $requests->approve($deviceRegistrationRequest, $request->user());

        return back()->with('success', __('Perangkat disetujui. User tersebut sekarang bisa masuk dari IP :ip.', [
            'ip' => $deviceRegistrationRequest->ip_address,
        ]));
    }

    public function reject(Request $request, DeviceRegistrationRequest $deviceRegistrationRequest, DeviceRegistrationRequestService $requests): RedirectResponse
    {
        $this->ensureSuperAdmin($request);
        $requests->reject($deviceRegistrationRequest, $request->user());

        return back()->with('success', __('Permintaan perangkat ditolak.'));
    }

    private function ensureSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->isStrictSuperAdmin(), 403);
    }
}
