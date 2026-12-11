<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class UserDeviceController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isStrictSuperAdmin(), 403);

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $registration = (string) $request->query('registration', '');
        $statuses = [
            UserDevice::APPROVED,
            UserDevice::PENDING,
            UserDevice::REJECTED,
            UserDevice::REVOKED,
        ];
        if (! in_array($status, $statuses, true)) {
            $status = '';
        }
        if (! in_array($registration, ['has', 'none'], true)) {
            $registration = '';
        }
        if ($registration === 'none') {
            $status = '';
        }

        if (! Schema::hasTable('user_devices')) {
            return view('user-devices.index', [
                'users' => new LengthAwarePaginator([], 0, 15),
                'search' => $search,
                'status' => '',
                'registration' => '',
                'tableMissing' => true,
            ]);
        }

        $users = User::query()
            ->with([
                'roles',
                'devices' => function ($query) use ($status) {
                    if ($status !== '') {
                        $query->where('status', $status);
                    }
                    $query->with('approver')
                        ->orderByDesc('last_login_at')
                        ->orderByDesc('created_at');
                },
            ])
            ->withCount([
                'devices as approved_devices_count' => fn ($query) => $query->where('status', UserDevice::APPROVED),
                'devices as pending_devices_count' => fn ($query) => $query->where('status', UserDevice::PENDING),
            ])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($status !== '', function ($query) use ($status) {
                $query->whereHas('devices', fn ($devices) => $devices->where('status', $status));
            })
            ->when($registration === 'has', fn ($query) => $query->whereHas('devices'))
            ->when($registration === 'none', fn ($query) => $query->whereDoesntHave('devices'))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view('user-devices.index', [
            'users' => $users,
            'search' => $search,
            'status' => $status,
            'registration' => $registration,
            'tableMissing' => false,
        ]);
    }
}
