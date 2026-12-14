<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductUnitSkuTransfer;
use App\Models\Role;
use App\Models\Stock;
use App\Services\UnitSkuTransferService;
use App\Support\UserLocationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UnitSkuTransferController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $query = ProductUnitSkuTransfer::query()
            ->with(['unit', 'fromProduct', 'toProduct', 'user'])
            ->orderByDesc('transferred_at')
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
                    ->orWhere('from_sku', 'like', '%'.$search.'%')
                    ->orWhere('to_sku', 'like', '%'.$search.'%');
            });
        }

        $transfers = $query->paginate(20)->withQueryString();

        return view('unit-sku-transfers.index', compact('transfers'));
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        $unit = null;
        if ($request->filled('unit_id')) {
            $unit = ProductUnit::query()
                ->with(['product.category', 'warehouse', 'branch'])
                ->findOrFail((int) $request->unit_id);
            $this->assertCanAccessUnit($user, $unit);
        }

        return view('unit-sku-transfers.create', [
            'unit' => $unit,
            'allowedStatuses' => UnitSkuTransferService::ALLOWED_STATUSES,
        ]);
    }

    public function findUnit(Request $request): JsonResponse
    {
        $serial = trim((string) $request->query('serial', ''));
        if ($serial === '') {
            return response()->json(['unit' => null]);
        }

        $unit = ProductUnit::query()
            ->with(['product.category', 'warehouse', 'branch'])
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

        return response()->json(['unit' => $this->unitPayload($unit)]);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $excludeId = (int) $request->query('exclude_id', 0);

        $products = Product::query()
            ->with('category:id,name')
            ->where('is_active', true)
            ->when($excludeId > 0, fn ($query) => $query->where('id', '!=', $excludeId))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('sku', 'like', '%'.$q.'%')
                        ->orWhere('brand', 'like', '%'.$q.'%')
                        ->orWhere('series', 'like', '%'.$q.'%');
                });
            })
            ->orderBy('sku')
            ->limit(30)
            ->get(['id', 'sku', 'brand', 'series', 'selling_price', 'category_id']);

        return response()->json([
            'products' => $products->map(fn (Product $product) => [
                'id' => $product->id,
                'sku' => $product->sku,
                'brand' => $product->brand,
                'series' => $product->series,
                'selling_price' => (float) $product->selling_price,
                'category' => $product->category?->name,
                'label' => trim($product->sku.' — '.$product->brand.' '.($product->series ?? '')),
            ]),
        ]);
    }

    public function store(Request $request, UnitSkuTransferService $service): RedirectResponse
    {
        $validated = $request->validate([
            'product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'to_product_id' => ['required', 'integer', 'exists:products,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'sync_selling_price' => ['nullable', 'boolean'],
        ]);

        $unit = ProductUnit::query()->with('product')->findOrFail((int) $validated['product_unit_id']);
        $this->assertCanAccessUnit($request->user(), $unit);
        $toProduct = Product::query()->findOrFail((int) $validated['to_product_id']);

        try {
            $transfer = $service->transfer(
                $unit,
                $toProduct,
                $request->user(),
                (string) $validated['reason'],
                $request->boolean('sync_selling_price', true)
            );
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()
            ->route('stock-units.show', $transfer->product_unit_id)
            ->with('success', __('SKU unit :serial dipindahkan dari :from ke :to.', [
                'serial' => $transfer->serial_number,
                'from' => $transfer->from_sku,
                'to' => $transfer->to_sku,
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
            'allowed' => in_array((string) $unit->status, UnitSkuTransferService::ALLOWED_STATUSES, true),
            'product_id' => $unit->product_id,
            'sku' => $unit->product?->sku,
            'brand' => $unit->product?->brand,
            'series' => $unit->product?->series,
            'category' => $unit->product?->category?->name,
            'harga_hpp' => (float) $unit->harga_hpp,
            'harga_jual' => (float) $unit->harga_jual,
            'location_label' => $locationLabel,
        ];
    }
}
