<?php

namespace App\Http\Middleware;

use App\Services\DeviceCredentialService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRegisteredPublicIp
{
    private const PREFIXES = [
        'sales.',
        'purchases.',
        'services.',
        'rentals.',
        'cash-flows.',
        'incoming-goods.',
        'stock-mutations.',
        'damaged-goods.',
        'purchase-receiving.',
        'mutasi-dana.',
        'saldo-adjustment.',
        'unit-sku-transfers.',
        'unit-returns.',
        'generate-barcodes.',
    ];

    public function __construct(
        private DeviceCredentialService $devices
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->devices->enforced() || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) || ! $this->guardsTransaction($request)) {
            return $next($request);
        }

        $user = $request->user();
        $device = $user ? $this->devices->authenticate($user, $request) : null;
        if (! $user || $user->isStrictSuperAdmin() || $device?->isApproved()) {
            return $next($request);
        }

        $message = __('Perangkat ini belum terdaftar untuk mencatat transaksi.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return back()->with('error', $message);
    }

    private function guardsTransaction(Request $request): bool
    {
        $name = (string) $request->route()?->getName();
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
