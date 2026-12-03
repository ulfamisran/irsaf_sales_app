<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\LoginLog;
use App\Services\DeviceRegistrationRequestService;
use App\Services\UserActivityLogger;
use App\Services\UserPublicIpAccess;
use App\Support\ClientIp;
use App\Support\DeviceIpCheck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, UserActivityLogger $activity, UserPublicIpAccess $ipAccess, DeviceRegistrationRequestService $deviceRequests): RedirectResponse
    {
        try {
            $request->authenticate();
        } catch (ValidationException $e) {
            $activity->loginFailed($request);
            throw $e;
        }

        $user = $request->user();
        $ip = ClientIp::resolve($request);
        if (DeviceIpCheck::enabled() && $user && ! $ipAccess->allows($user, $ip)) {
            $offer = $deviceRequests->offerForLogin($user, ClientIp::publicAddress($request));
            $activity->loginFailed($request);
            Auth::guard('web')->logout();

            $message = __('Login ditolak. Perangkat/IP ini tidak terdaftar. IP publik saat ini: :ip', [
                'ip' => $ip ?: __('tidak dikenali'),
            ]);

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $redirect = redirect()
                ->route('login')
                ->withInput($request->only('email'))
                ->withErrors(['email' => $message]);

            if (! empty($offer['url'])) {
                $redirect->with('second_device_url', $offer['url']);
                $redirect->with('second_device_label', $offer['label'] ?? __('Ajukan registrasi perangkat kedua'));
            }
            if (! empty($offer['note'])) {
                $redirect->with('second_device_note', $offer['note']);
            }

            return $redirect;
        }

        $request->session()->regenerate();

        $agent = trim((string) $request->userAgent());
        LoginLog::create([
            'user_id' => $user?->id,
            'ip_publik' => $ip,
            'user_agent' => $agent !== '' ? mb_substr($agent, 0, 500) : null,
            'logged_in_at' => now(),
        ]);
        if ($user) {
            $activity->login($request, $user);
        }

        if ($user?->mustRegisterOperationalDevice()) {
            return redirect()->route('device-registration.create');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request, UserActivityLogger $activity): RedirectResponse
    {
        $activity->logout($request, $request->user());

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
