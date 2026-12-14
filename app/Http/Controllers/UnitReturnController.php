<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\ProductUnit;
use App\Models\ProductUnitReturn;
use App\Models\Role;
use App\Models\Stock;
use App\Services\KasBalanceService;
use App\Services\UnitReturnService;
use App\Support\UserLocationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UnitReturnController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $query = ProductUnitReturn::query()
            ->with(['unit', 'product', 'paymentMethod', 'user'])
            ->orderByDesc('returned_at')
            ->orderByDesc('id');

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->hasAnyRole([Role::ADMIN_CABANG, Role::KASIR, Role::KEPALA_CABANG]) && $user->branch_id) {
                $query->where('location_type', Stock::LOCATION_BRANCH)
                    ->where('location_id', $user->branch_id);
            } elseif ($user->hasAnyRole([Role::ADMIN_GUDANG, Role::KEPALA_GUDANG]) && $user->warehouse_id) {
                $query->where('location_type', Stock::LOCATION_WAREHOUSE)
                    ->where('location_id', $user->warehouse_id);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('serial_number', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%')
                    ->orWhere('replacement_serial_number', 'like', '%'.$search.'%');
            });
        }

        $type = (string) $request->input('type', '');
        if ($type === 'retur') {
            $query->where('awaits_replacement', false);
        } elseif ($type === 'retur_ganti') {
            $query->where('awaits_replacement', true);
        }

        $returns = $query->paginate(20)->withQueryString();

        return view('unit-returns.index', compact('returns'));
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        $unit = null;
        $unitId = (int) ($request->input('unit_id') ?: $request->old('product_unit_id') ?: 0);
        if ($unitId > 0) {
            $unit = ProductUnit::query()
                ->with(['product.category', 'warehouse', 'branch', 'purchase'])
                ->findOrFail($unitId);
            $this->assertCanAccessUnit($user, $unit);
        }

        $paymentMethods = $unit ? $this->paymentMethodsForUnit($unit) : collect();
        $saldoMap = $unit ? $this->saldoMapForUnit($unit) : [];

        return view('unit-returns.create', [
            'unit' => $unit,
            'allowedStatuses' => UnitReturnService::ALLOWED_STATUSES,
            'fundAdjustmentOptions' => ProductUnitReturn::fundAdjustmentOptions(),
            'paymentMethods' => $paymentMethods,
            'saldoMap' => $saldoMap,
            'preloadedUnit' => $unit ? $this->unitPayload($unit) : null,
            'preloadedMethods' => $paymentMethods->map(fn (PaymentMethod $pm) => [
                'id' => $pm->id,
                'label' => $pm->display_label,
                'saldo' => (float) ($saldoMap[$pm->id] ?? 0),
            ])->values()->all(),
        ]);
    }

    public function findUnit(Request $request): JsonResponse
    {
        $serial = trim((string) $request->query('serial', ''));
        if ($serial === '') {
            return response()->json(['unit' => null]);
        }

        $unit = ProductUnit::query()
            ->with(['product.category', 'warehouse', 'branch', 'purchase'])
            ->where('serial_number', $serial)
            ->first();

        if (! $unit) {
            return response()->json(['unit' => null, 'message' => __('Unit tidak ditemukan.')], 404);
        }

        try {
            $this->assertCanAccessUnit($request->user(), $unit);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['unit' => null, 'message' => __('Anda tidak punya akses ke unit ini.')], 403);
        }

        return response()->json([
            'unit' => $this->unitPayload($unit),
            'payment_methods' => $this->paymentMethodsForUnit($unit)->map(fn (PaymentMethod $pm) => [
                'id' => $pm->id,
                'label' => $pm->display_label,
                'saldo' => (float) ($this->saldoMapForUnit($unit)[$pm->id] ?? 0),
            ])->values(),
        ]);
    }

    public function store(Request $request, UnitReturnService $service): RedirectResponse
    {
        $validated = $request->validate([
            'product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'awaits_replacement' => ['nullable', 'boolean'],
            'fund_adjustment' => ['required', 'string', Rule::in(array_keys(ProductUnitReturn::fundAdjustmentOptions()))],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'fund_amount' => ['nullable', 'numeric', 'min:0'],
            'return_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $unit = ProductUnit::query()->with('product')->findOrFail((int) $validated['product_unit_id']);
        $this->assertCanAccessUnit($request->user(), $unit);

        try {
            $return = $service->returnUnit($unit, $request->user(), [
                'reason' => (string) $validated['reason'],
                'awaits_replacement' => $request->boolean('awaits_replacement'),
                'fund_adjustment' => (string) $validated['fund_adjustment'],
                'payment_method_id' => $validated['payment_method_id'] ?? null,
                'fund_amount' => $validated['fund_amount'] ?? null,
                'return_date' => $validated['return_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $msg = __('Unit :serial berhasil diretur. Status menjadi Reture; stok dihitung ulang. Qty pembelian & utang tidak diubah.', [
            'serial' => $return->serial_number,
        ]);
        if ($return->awaits_replacement) {
            $msg .= ' '.__('Status: Retur yang Menunggu — input SN unit pengganti (SKU sama) untuk menyelesaikan retur.');
        } else {
            $msg .= ' '.__('Status: Retur Selesai.');
        }

        return redirect()
            ->route('stock-units.show', $return->product_unit_id)
            ->with('success', $msg);
    }

    public function cancel(Request $request, ProductUnitReturn $unitReturn, UnitReturnService $service): RedirectResponse
    {
        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', 'max:500'],
        ]);

        $unit = ProductUnit::query()->findOrFail($unitReturn->product_unit_id);
        $this->assertCanAccessUnit($request->user(), $unit);

        try {
            $service->cancelReturn($unitReturn, $request->user(), (string) $validated['cancel_reason']);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()
            ->route('stock-units.show', $unitReturn->product_unit_id)
            ->with('success', __('Retur unit :serial berhasil dibatalkan. Status unit, stok, dan kas penyesuaian dikembalikan.', [
                'serial' => $unitReturn->serial_number,
            ]));
    }

    public function receiveReplacement(Request $request, ProductUnitReturn $unitReturn, UnitReturnService $service): RedirectResponse
    {
        $validated = $request->validate([
            'replacement_serial_number' => ['required', 'string', 'max:191'],
        ]);

        $unit = ProductUnit::query()->findOrFail($unitReturn->product_unit_id);
        $this->assertCanAccessUnit($request->user(), $unit);

        try {
            $updated = $service->receiveReplacement(
                $unitReturn,
                $request->user(),
                (string) $validated['replacement_serial_number']
            );
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()
            ->route('stock-units.show', $updated->replacement_unit_id)
            ->with('success', __('Unit pengganti :serial diterima. Retur menjadi Retur Selesai.', [
                'serial' => $updated->replacement_serial_number,
            ]));
    }

    private function assertCanAccessUnit($user, ProductUnit $unit): void
    {
        if ($user->isSuperAdminOrAdminPusat()) {
            return;
        }

        $branchId = $unit->location_type === Stock::LOCATION_BRANCH ? (int) $unit->location_id : null;
        $warehouseId = $unit->location_type === Stock::LOCATION_WAREHOUSE ? (int) $unit->location_id : null;
        UserLocationScope::assertCanAccessLocation($user, $branchId, $warehouseId);
    }

    private function paymentMethodsForUnit(ProductUnit $unit)
    {
        $branchId = $unit->location_type === Stock::LOCATION_BRANCH ? (int) $unit->location_id : null;
        $warehouseId = $unit->location_type === Stock::LOCATION_WAREHOUSE ? (int) $unit->location_id : null;

        return PaymentMethod::query()
            ->where('is_active', true)
            ->forLocation($branchId, $warehouseId)
            ->orderBy('jenis_pembayaran')
            ->orderBy('nama_bank')
            ->orderBy('atas_nama_bank')
            ->get(['id', 'jenis_pembayaran', 'nama_bank', 'atas_nama_bank', 'no_rekening', 'branch_id', 'warehouse_id', 'is_active']);
    }

    /**
     * @return array<int, float>
     */
    private function saldoMapForUnit(ProductUnit $unit): array
    {
        $branchId = $unit->location_type === Stock::LOCATION_BRANCH ? (int) $unit->location_id : null;
        $warehouseId = $unit->location_type === Stock::LOCATION_WAREHOUSE ? (int) $unit->location_id : null;
        if (! $branchId && ! $warehouseId) {
            return [];
        }

        $kas = new KasBalanceService;
        $type = $warehouseId ? 'warehouse' : 'branch';
        $id = $warehouseId ?: $branchId;

        return $kas->getSaldoPerPaymentMethodForLocation($type, (int) $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function unitPayload(ProductUnit $unit): array
    {
        $locationLabel = $unit->location_type === Stock::LOCATION_WAREHOUSE
            ? __('Gudang').': '.($unit->warehouse?->name ?? '#'.$unit->location_id)
            : __('Cabang').': '.($unit->branch?->name ?? '#'.$unit->location_id);

        return [
            'id' => $unit->id,
            'serial_number' => $unit->serial_number,
            'status' => $unit->status,
            'allowed' => in_array((string) $unit->status, UnitReturnService::ALLOWED_STATUSES, true),
            'product_id' => $unit->product_id,
            'sku' => $unit->product?->sku,
            'brand' => $unit->product?->brand,
            'series' => $unit->product?->series,
            'category' => $unit->product?->category?->name,
            'harga_hpp' => (float) $unit->harga_hpp,
            'harga_jual' => (float) $unit->harga_jual,
            'location_label' => $locationLabel,
            'purchase_invoice' => $unit->purchase?->invoice_number,
            'suggested_amount' => (float) $unit->harga_hpp,
        ];
    }
}
