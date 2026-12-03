<?php

namespace App\Http\Controllers;

use App\Support\DeviceIpCheck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeviceIpCheckController extends Controller
{
    public function edit(): View
    {
        $this->authorizeManager();

        return view('device-ip-check.edit', [
            'enabled' => DeviceIpCheck::enabled(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeManager();
        $validated = $request->validate([
            'enabled' => ['required', 'in:0,1'],
        ]);

        DeviceIpCheck::save($validated['enabled'] === '1');

        return redirect()
            ->route('device-ip-check.edit')
            ->with('success', $validated['enabled'] === '1'
                ? __('Pengecekan IP perangkat diaktifkan.')
                : __('Pengecekan IP perangkat dinonaktifkan.'));
    }

    private function authorizeManager(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && ($user->isStrictSuperAdmin() || $user->isAdminPusat()),
            403,
            __('Hanya Super Admin dan Admin Pusat yang dapat mengatur pengecekan IP perangkat.')
        );
    }
}
