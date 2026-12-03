<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOperationalDeviceRegistered
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->mustRegisterOperationalDevice()) {
            return $next($request);
        }

        if ($request->routeIs('device-registration.*', 'device-ip-check.*', 'logout')) {
            return $next($request);
        }

        $message = __('Selesaikan pendaftaran laptop operasional sebelum memakai sistem.');
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->route('device-registration.create');
    }
}
