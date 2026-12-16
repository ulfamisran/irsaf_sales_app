<?php

namespace App\Http\Controllers;

use App\Models\DeletedProductUnit;
use App\Services\ProductUnitDeletionService;
use App\Support\CatatRange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UnitDeletionLogController extends Controller
{
    public function __construct(
        private ProductUnitDeletionService $deletions
    ) {}

    public function index(Request $request): View
    {
        $query = DeletedProductUnit::query()
            ->with(['user', 'product'])
            ->orderByDesc('deleted_at')
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('serial_number', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%')
                    ->orWhere('location_name', 'like', '%'.$search.'%')
                    ->orWhere('status', 'like', '%'.$search.'%')
                    ->orWhere('deleted_by_name', 'like', '%'.$search.'%')
                    ->orWhereHas('user', fn ($userQuery) => $userQuery->where('name', 'like', '%'.$search.'%'));
            });
        }

        CatatRange::apply($query, $request, 'deleted_at');

        $logs = $query->paginate(25)->withQueryString();

        $lookupSerial = trim((string) $request->input('lookup_sn', old('serial_number', '')));
        $lookupUnit = $lookupSerial !== '' ? $this->deletions->findBySerial($lookupSerial) : null;
        $lookupMissing = $lookupSerial !== '' && ! $lookupUnit;
        $lookupLocation = $lookupUnit
            ? $this->deletions->locationLabel($lookupUnit->location_type, (int) $lookupUnit->location_id, $lookupUnit)
            : null;
        $canDeleteLookup = false;
        $lookupBlockReason = null;
        if ($lookupUnit) {
            try {
                $actor = $request->user();
                if ($actor) {
                    $this->deletions->assertCanDelete($actor, $lookupUnit);
                }
                $canDeleteLookup = (bool) $actor?->canModule('unit-deletion-logs', 'delete');
                if (! $canDeleteLookup) {
                    $lookupBlockReason = __('Anda tidak punya akses untuk menghapus unit.');
                }
            } catch (ValidationException $e) {
                $lookupBlockReason = collect($e->errors())->flatten()->first();
            }
        }

        return view('unit-deletion-logs.index', compact(
            'logs',
            'lookupSerial',
            'lookupUnit',
            'lookupMissing',
            'lookupLocation',
            'canDeleteLookup',
            'lookupBlockReason'
        ));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:191'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'serial_number.required' => __('Nomor serial wajib diisi.'),
            'reason.required' => __('Alasan hapus wajib diisi.'),
        ]);

        try {
            $log = $this->deletions->deleteBySerial(
                $validated['serial_number'],
                $request->user(),
                $validated['reason']
            );
        } catch (ValidationException $e) {
            return redirect()
                ->route('unit-deletion-logs.index', ['lookup_sn' => $validated['serial_number']])
                ->withInput()
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('unit-deletion-logs.index')
            ->with('success', __('Unit :serial berhasil dihapus dan dicatat di riwayat.', [
                'serial' => $log->serial_number,
            ]));
    }
}
