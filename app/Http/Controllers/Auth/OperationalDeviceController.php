<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserActivityLogger;
use App\Services\UserPublicIpAccess;
use App\Support\ClientIp;
use App\Support\OperationalDeviceRegistration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OperationalDeviceController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! $user->mustRegisterOperationalDevice()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        return view('auth.operational-device', [
            'step' => $request->session()->get(OperationalDeviceRegistration::SESSION_KEY) ? 'phrase' : 'question',
            'publicIp' => ClientIp::publicAddress($request),
            'phrase' => OperationalDeviceRegistration::PHRASE,
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $request->session()->put(OperationalDeviceRegistration::SESSION_KEY, true);

        return redirect()->route('device-registration.create');
    }

    public function store(Request $request, UserPublicIpAccess $ipAccess): RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! $user->mustRegisterOperationalDevice()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        if (! $request->session()->get(OperationalDeviceRegistration::SESSION_KEY)) {
            return redirect()->route('device-registration.create');
        }

        $typed = trim((string) $request->input('confirmation'));
        if ($typed !== OperationalDeviceRegistration::PHRASE) {
            throw ValidationException::withMessages([
                'confirmation' => __('Teks tidak sesuai. Ketik persis kalimat yang diminta.'),
            ]);
        }

        $ip = ClientIp::publicAddress($request);
        if ($ip === null) {
            throw ValidationException::withMessages([
                'confirmation' => __('IP publik perangkat ini tidak dikenali. Registrasi belum disimpan.'),
            ]);
        }

        $ipAccess->register($user, $ip, 'Laptop operasional', $user->id);
        $request->session()->forget(OperationalDeviceRegistration::SESSION_KEY);

        return redirect()
            ->intended(route('dashboard', absolute: false))
            ->with('success', __('Laptop operasional berhasil didaftarkan. Akses semua perangkat dimatikan. IP publik: :ip', [
                'ip' => $ip,
            ]));
    }

    public function decline(Request $request, UserActivityLogger $activity): RedirectResponse
    {
        $activity->logout($request, $request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->withErrors(['email' => __(OperationalDeviceRegistration::DECLINE_MESSAGE)]);
    }
}
