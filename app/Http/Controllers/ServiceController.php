<?php

namespace App\Http\Controllers;

use App\Http\Requests\ServiceRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Warehouse;
use App\Models\ExpenseCategory;
use App\Models\CashFlow;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Service;
use App\Models\ServiceMaterial;
use App\Models\Stock;
use App\Models\StockMutation;
use App\Models\AuditLog;
use App\Services\ServiceService;
use App\Services\TransactionProofService;
use App\Services\KasBalanceService;
use App\Services\StockMutationService;
use App\Support\CatatRange;
use App\Support\DefaultDateRange;
use App\Support\DocumentSearch;
use App\Support\LocationAvailableProducts;
use App\Support\ExcelExporter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ServiceController extends Controller
{
    use Concerns\RedirectsFailedRelease;

    public function __construct(
        protected ServiceService $serviceService,
        protected TransactionProofService $proofs
    ) {}

    public function index(Request $request): View
    {
        DefaultDateRange::applyMonthToDate($request);
        $user = $request->user();

        $query = Service::with(['branch', 'warehouse', 'user', 'customer'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        $canFilterLocation = false;
        $filterLocked = false;
        $locationLabel = null;

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $query->where('warehouse_id', $user->warehouse_id);
                $filterLocked = true;
                $warehouse = Warehouse::find($user->warehouse_id);
                $locationLabel = __('Gudang') . ': ' . ($warehouse?->name ?? '#' . $user->warehouse_id);
            } elseif ($user->branch_id) {
                $query->where('branch_id', $user->branch_id);
                $filterLocked = true;
                $branch = Branch::find($user->branch_id);
                $locationLabel = __('Cabang') . ': ' . ($branch?->name ?? '#' . $user->branch_id);
            } else {
                abort(403, __('User branch or warehouse not set.'));
            }
        } else {
            $canFilterLocation = true;
            if ($request->filled('location_type')) {
                if ($request->location_type === 'warehouse' && $request->filled('warehouse_id')) {
                    $query->where('warehouse_id', $request->warehouse_id);
                } elseif ($request->location_type === 'branch' && $request->filled('branch_id')) {
                    $query->where('branch_id', $request->branch_id);
                }
            }
        }
        if ($request->filled('date_from')) {
            $query->whereDate('entry_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('entry_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        DocumentSearch::applyService($query, $request->input('search'));
        CatatRange::apply($query, $request, 'services.created_at');
        CatatRange::applyBackdate($query, $request, 'services.entry_date', 'services.created_at');

        $serviceTotals = (clone $query)
            ->whereIn('status', [Service::STATUS_OPEN, Service::STATUS_COMPLETED])
            ->with('serviceMaterials')
            ->get();
        $totalService = (float) $serviceTotals->sum(fn (Service $service) => (float) $service->total_service_price);
        $totalMaterialExpense = (float) $serviceTotals->sum(fn (Service $service) => (float) $service->materials_total_price);
        $totalServiceNet = $totalService - $totalMaterialExpense;
        $pmBranchId = (! $user->isSuperAdminOrAdminPusat() && $user->branch_id && ! $user->warehouse_id)
            ? (int) $user->branch_id
            : ($user->isSuperAdminOrAdminPusat() && $request->filled('branch_id') ? (int) $request->branch_id : null);
        $pmWarehouseId = (! $user->isSuperAdminOrAdminPusat() && $user->warehouse_id)
            ? (int) $user->warehouse_id
            : null;
        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->forLocation($pmBranchId, $pmWarehouseId)
            ->orderBy('jenis_pembayaran')
            ->orderBy('nama_bank')
            ->orderBy('no_rekening')
            ->get(['id', 'jenis_pembayaran', 'nama_bank', 'atas_nama_bank', 'no_rekening']);
        $paymentMethodTotals = DB::table('service_payments')
            ->join('services', 'service_payments.service_id', '=', 'services.id')
            ->when(! $user->isSuperAdminOrAdminPusat() && $user->branch_id && ! $user->warehouse_id, fn ($q) => $q->where('services.branch_id', $user->branch_id))
            ->when(! $user->isSuperAdminOrAdminPusat() && $user->warehouse_id, fn ($q) => $q->where('services.warehouse_id', $user->warehouse_id))
            ->when($user->isSuperAdminOrAdminPusat() && $request->location_type === 'warehouse' && $request->filled('warehouse_id'), fn ($q) => $q->where('services.warehouse_id', $request->warehouse_id))
            ->when($user->isSuperAdminOrAdminPusat() && $request->location_type !== 'warehouse' && $request->filled('branch_id'), fn ($q) => $q->where('services.branch_id', $request->branch_id))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('services.entry_date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('services.entry_date', '<=', $request->date_to))
            ->when($request->filled('status'), fn ($q) => $q->where('services.status', $request->status))
            ->whereIn('services.status', [Service::STATUS_OPEN, Service::STATUS_COMPLETED])
            ->when($request->filled('search'), function ($q) use ($request) {
                $matched = Service::query()->select('id');
                DocumentSearch::applyService($matched, $request->input('search'));
                $q->whereIn('services.id', $matched);
            })
            ->when(true, function ($q) use ($request) {
                CatatRange::apply($q, $request, 'services.created_at');
                CatatRange::applyBackdate($q, $request, 'services.entry_date', 'services.created_at');
            })
            ->selectRaw('service_payments.payment_method_id, SUM(service_payments.amount) as total')
            ->groupBy('service_payments.payment_method_id')
            ->pluck('total', 'service_payments.payment_method_id');
        $services = $query->paginate(20)->withQueryString();
        $branches = Branch::orderBy('name')->get(['id', 'name']);
        $warehouses = Warehouse::orderBy('name')->get(['id', 'name']);

        return view('services.index', compact('services', 'branches', 'warehouses', 'canFilterLocation', 'filterLocked', 'locationLabel', 'totalService', 'totalMaterialExpense', 'totalServiceNet', 'paymentMethods', 'paymentMethodTotals'));
    }

    public function export(Request $request): StreamedResponse
    {
        DefaultDateRange::applyMonthToDate($request);
        $user = $request->user();
        $query = Service::with(['branch', 'warehouse', 'user', 'customer', 'payments', 'serviceMaterials'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');
        $branchLine = __('Semua');

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $query->where('warehouse_id', $user->warehouse_id);
            } elseif ($user->branch_id) {
                $query->where('branch_id', $user->branch_id);
            } else {
                abort(403, __('User branch or warehouse not set.'));
            }
        } else {
            if ($request->filled('location_type')) {
                if ($request->location_type === 'warehouse' && $request->filled('warehouse_id')) {
                    $query->where('warehouse_id', $request->warehouse_id);
                    $w = Warehouse::find($request->warehouse_id);
                    $branchLine = $w ? __('Gudang') . ' ' . $w->name : __('Gudang');
                } elseif ($request->location_type === 'branch' && $request->filled('branch_id')) {
                    $query->where('branch_id', $request->branch_id);
                    $b = Branch::find($request->branch_id);
                    $branchLine = $b ? __('Cabang') . ' ' . $b->name : __('Cabang');
                }
            }
        }
        if ($request->filled('date_from')) {
            $query->whereDate('entry_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('entry_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        DocumentSearch::applyService($query, $request->input('search'));
        CatatRange::apply($query, $request, 'services.created_at');
        CatatRange::applyBackdate($query, $request, 'services.entry_date', 'services.created_at');

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $w = Warehouse::find($user->warehouse_id);
                $branchLine = $w ? __('Gudang') . ' ' . $w->name : __('Gudang');
            } elseif ($user->branch_id) {
                $b = Branch::find($user->branch_id);
                $branchLine = $b ? __('Cabang') . ' ' . $b->name : __('Cabang');
            }
        }

        $services = $query->where('status', '!=', Service::STATUS_CANCEL)->get();
        $autoDateFrom = $services->isNotEmpty() ? optional($services->min('entry_date'))->format('Y-m-d') : null;
        $autoDateTo = $services->isNotEmpty() ? optional($services->max('entry_date'))->format('Y-m-d') : null;
        $filterMeta = [
            'dateFrom' => $request->filled('date_from') ? (string) $request->date_from : ($autoDateFrom ?: '-'),
            'dateTo' => $request->filled('date_to') ? (string) $request->date_to : ($autoDateTo ?: '-'),
            'branchLine' => $branchLine,
        ];
        $filename = 'riwayat-service-' . now()->format('Ymd-His') . '.xlsx';
        $html = view('services.export', compact('services', 'filterMeta'))->render();

        return ExcelExporter::downloadFromHtml($html, $filename, 'services');
    }

    public function exportPdf(Request $request)
    {
        DefaultDateRange::applyMonthToDate($request);
        $user = $request->user();
        $query = Service::with(['branch', 'warehouse', 'user', 'customer', 'payments', 'serviceMaterials'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');
        $branchLine = __('Semua');

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $query->where('warehouse_id', $user->warehouse_id);
            } elseif ($user->branch_id) {
                $query->where('branch_id', $user->branch_id);
            } else {
                abort(403, __('User branch or warehouse not set.'));
            }
        } else {
            if ($request->filled('location_type')) {
                if ($request->location_type === 'warehouse' && $request->filled('warehouse_id')) {
                    $query->where('warehouse_id', $request->warehouse_id);
                    $w = Warehouse::find($request->warehouse_id);
                    $branchLine = $w ? __('Gudang') . ' ' . $w->name : __('Gudang');
                } elseif ($request->location_type === 'branch' && $request->filled('branch_id')) {
                    $query->where('branch_id', $request->branch_id);
                    $b = Branch::find($request->branch_id);
                    $branchLine = $b ? __('Cabang') . ' ' . $b->name : __('Cabang');
                }
            }
        }
        if ($request->filled('date_from')) {
            $query->whereDate('entry_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('entry_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        DocumentSearch::applyService($query, $request->input('search'));
        CatatRange::apply($query, $request, 'services.created_at');
        CatatRange::applyBackdate($query, $request, 'services.entry_date', 'services.created_at');

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $w = Warehouse::find($user->warehouse_id);
                $branchLine = $w ? __('Gudang') . ' ' . $w->name : __('Gudang');
            } elseif ($user->branch_id) {
                $b = Branch::find($user->branch_id);
                $branchLine = $b ? __('Cabang') . ' ' . $b->name : __('Cabang');
            }
        }

        $services = $query->where('status', '!=', Service::STATUS_CANCEL)->get();
        $autoDateFrom = $services->isNotEmpty() ? optional($services->min('entry_date'))->format('Y-m-d') : null;
        $autoDateTo = $services->isNotEmpty() ? optional($services->max('entry_date'))->format('Y-m-d') : null;
        $filterMeta = [
            'dateFrom' => $request->filled('date_from') ? (string) $request->date_from : ($autoDateFrom ?: '-'),
            'dateTo' => $request->filled('date_to') ? (string) $request->date_to : ($autoDateTo ?: '-'),
            'branchLine' => $branchLine,
        ];
        $pdf = Pdf::loadView('services.export-pdf', compact('services', 'filterMeta'))->setPaper('a4', 'landscape');

        return $pdf->download('riwayat-service-' . now()->format('Ymd-His') . '.pdf');
    }

    public function create(): View
    {
        $user = auth()->user();
        if (! $user->isSuperAdmin() && ! $user->branch_id && ! $user->warehouse_id) {
            abort(403, __('User branch or warehouse not set.'));
        }

        $branches = $user->isSuperAdmin()
            ? Branch::orderBy('name')->get()
            : ($user->branch_id ? Branch::whereKey($user->branch_id)->get() : collect());
        $warehouses = $user->isSuperAdmin()
            ? Warehouse::orderBy('name')->get()
            : ($user->warehouse_id ? Warehouse::whereKey($user->warehouse_id)->get() : collect());

        $defaultLocationType = 'branch';
        $defaultLocationId = null;
        if ($user->warehouse_id) {
            $defaultLocationType = 'warehouse';
            $defaultLocationId = $user->warehouse_id;
        } elseif ($user->branch_id) {
            $defaultLocationType = 'branch';
            $defaultLocationId = $user->branch_id;
        }

        $branchIdForData = $defaultLocationType === 'branch' ? $defaultLocationId : null;
        $warehouseIdForData = $defaultLocationType === 'warehouse' ? $defaultLocationId : null;
        $customers = $branchIdForData
            ? Customer::query()->where('branch_id', $branchIdForData)->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'phone'])
            : ($warehouseIdForData
                ? Customer::query()->where('warehouse_id', $warehouseIdForData)->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'phone'])
                : collect());
        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->forLocation($branchIdForData, $warehouseIdForData)
            ->orderBy('jenis_pembayaran')->orderBy('nama_bank')->orderBy('id')
            ->get(['id', 'jenis_pembayaran', 'nama_bank', 'atas_nama_bank', 'no_rekening']);
        $materialProducts = $branchIdForData
            ? $this->getInStockProductsForLocation(Stock::LOCATION_BRANCH, (int) $branchIdForData)
            : ($warehouseIdForData
                ? $this->getInStockProductsForLocation(Stock::LOCATION_WAREHOUSE, (int) $warehouseIdForData)
                : collect());
        $materialProducts = $this->mapMaterialProducts($materialProducts, $defaultLocationType === 'warehouse' ? Stock::LOCATION_WAREHOUSE : Stock::LOCATION_BRANCH, (int) ($defaultLocationId ?? 0));

        $branchIds = $branches->pluck('id')->toArray();
        $saldoMapBranch = (new KasBalanceService)->getSaldoPerBranchAndPm($branchIds);

        return view('services.create', compact('branches', 'warehouses', 'customers', 'paymentMethods', 'saldoMapBranch', 'materialProducts', 'defaultLocationType', 'defaultLocationId'));
    }

    public function availableSerials(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'location_type' => ['nullable', 'in:branch,warehouse'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'exists:warehouses,id'],
            'service_id' => ['nullable', 'exists:services,id'],
        ]);

        $user = $request->user();
        $locationType = (string) ($validated['location_type'] ?? '');
        $locationId = (int) ($validated['location_id'] ?? 0);
        if ($locationId <= 0 && ! empty($validated['warehouse_id'])) {
            $locationType = Stock::LOCATION_WAREHOUSE;
            $locationId = (int) $validated['warehouse_id'];
        } elseif ($locationId <= 0 && ! empty($validated['branch_id'])) {
            $locationType = Stock::LOCATION_BRANCH;
            $locationId = (int) $validated['branch_id'];
        }

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->warehouse_id) {
                $locationType = Stock::LOCATION_WAREHOUSE;
                $locationId = (int) $user->warehouse_id;
            } elseif ($user->branch_id) {
                $locationType = Stock::LOCATION_BRANCH;
                $locationId = (int) $user->branch_id;
            }
        }

        $product = Product::with('category')->find((int) $validated['product_id']);
        $used = [];
        if ($product && ! empty($validated['service_id'])) {
            $service = Service::query()->find((int) $validated['service_id']);
            if ($service) {
                $this->authorizeServiceAccess($service);
                $used = ServiceMaterial::query()
                    ->where('service_id', $service->id)
                    ->where('product_id', $product->id)
                    ->get()
                    ->flatMap(fn (ServiceMaterial $mat) => $mat->serialList())
                    ->all();
            }
        }
        $usesSerial = $product
            ? ($this->productUsesSerial($product, $locationType, $locationId) || $used !== [])
            : false;

        if (! $product || $locationId <= 0 || ! $usesSerial) {
            return response()->json([
                'uses_serial' => false,
                'serial_numbers' => [],
                'units' => [],
                'selling_price' => (float) ($product->selling_price ?? 0),
            ]);
        }

        $serials = ProductUnit::query()
            ->where('product_id', $product->id)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('status', ProductUnit::STATUS_IN_STOCK)
            ->orderBy('serial_number')
            ->limit(500)
            ->get(['serial_number', 'harga_jual']);

        $units = $serials->map(fn ($u) => [
            'serial_number' => (string) $u->serial_number,
            'harga_jual' => (float) ($u->harga_jual ?? 0),
        ])->values();
        $serialNumbers = $units->pluck('serial_number')->all();

        foreach ($used as $sn) {
            if (! in_array($sn, $serialNumbers, true)) {
                $serialNumbers[] = $sn;
                $units->push([
                    'serial_number' => $sn,
                    'harga_jual' => (float) ($product->selling_price ?? 0),
                ]);
            }
        }
        $serialNumbers = array_values(array_unique($serialNumbers));
        sort($serialNumbers);

        return response()->json([
            'uses_serial' => true,
            'serial_numbers' => $serialNumbers,
            'units' => $units->values()->all(),
            'selling_price' => (float) ($product->selling_price ?? 0),
        ]);
    }

    public function store(ServiceRequest $request): RedirectResponse
    {
        try {
            $user = $request->user();
            if (! $user->isSuperAdmin() && ! $user->isAdminPusat() && $user->warehouse_id) {
                $request->merge([
                    'location_type' => 'warehouse',
                    'warehouse_id' => $user->warehouse_id,
                ]);
            }
            $locationType = $request->input('location_type', 'branch');
            $branchId = null;
            $warehouseId = null;

            if ($locationType === 'warehouse') {
                $warehouseId = $user->isSuperAdmin()
                    ? (int) $request->warehouse_id
                    : (int) $user->warehouse_id;
                if (! $warehouseId) {
                    abort(403, __('Warehouse is required.'));
                }
            } else {
                $branchId = $user->isSuperAdmin()
                    ? (int) $request->branch_id
                    : (int) $user->branch_id;
                if (! $branchId) {
                    abort(403, __('Branch is required.'));
                }
            }

            $customerId = $this->resolveCustomerId($request);
            $status = $request->input('status', 'open');
            if (app(\App\Services\AuthorizationService::class)->enabled('services') && $status === 'release') {
                $status = 'open';
            }
            $isRelease = $status === 'release';
            if (! $user->isSuperAdminOrAdminPusat()) {
                $request->merge([
                    'entry_date' => \Illuminate\Support\Carbon::now('Asia/Makassar')->toDateString(),
                ]);
            }

            $this->proofs->validateUploads($request, null, $isRelease);

            $materialsInput = $isRelease ? ($request->input('materials', []) ?? []) : [];
            $materialsTotal = $isRelease ? $this->sumMaterialsTotalPrice($materialsInput) : 0.0;

            $service = $this->serviceService->create(
                $branchId,
                $customerId,
                $request->laptop_type,
                $request->laptop_detail,
                $request->damage_description,
                (float) $request->input('service_cost', 0),
                (float) ($request->service_fee ?? 0),
                $request->entry_date,
                $request->input('payments', []),
                $request->description,
                $user->id,
                $materialsTotal,
                $status,
                $locationType,
                $warehouseId
            );

            if ($isRelease && is_array($materialsInput) && ! empty($materialsInput)) {
                $this->storeMaterials($service, $materialsInput, replace: true, userId: $user->id);
                $this->refreshPaymentStatus($service);
            }

            $this->proofs->storeUploaded($request, $service, $user->id);
            app(\App\Services\AuthorizationService::class)->attach($service);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Service berhasil disimpan.'));
    }

    public function show(Service $service): View
    {
        $this->authorizeServiceAccess($service);

        $service->load(['branch', 'warehouse', 'user', 'customer', 'payments.paymentMethod', 'serviceMaterials', 'sparePartServicePurchases.details.product', 'sparePartServicePurchases.distributor', 'proofs']);

        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->forLocation($service->branch_id, $service->warehouse_id)
            ->orderBy('jenis_pembayaran')
            ->orderBy('nama_bank')
            ->orderBy('id')
            ->get(['id', 'jenis_pembayaran', 'nama_bank', 'atas_nama_bank', 'no_rekening']);
        $materialProducts = $this->getInStockProductsForBranch((int) $service->branch_id);

        $kasBalanceService = new KasBalanceService();
        $saldoMapBranch = [];
        if (($service->location_type ?? 'branch') === 'warehouse' && $service->warehouse_id) {
            $saldoMapBranch[(int) $service->warehouse_id] = $kasBalanceService->getSaldoPerPaymentMethodForWarehouse((int) $service->warehouse_id);
        } elseif ($service->branch_id) {
            $saldoMapBranch[(int) $service->branch_id] = $kasBalanceService->getSaldoPerPaymentMethod((int) $service->branch_id);
        }

        return view('services.show', compact('service', 'paymentMethods', 'saldoMapBranch'));
    }

    public function edit(Service $service): View
    {
        $this->authorizeServiceAccess($service);
        if ($service->status !== Service::STATUS_OPEN) {
            abort(403, __('Service tidak dapat diedit (sudah selesai atau dibatalkan).'));
        }

        $user = auth()->user();
        $branches = $user->isSuperAdminOrAdminPusat()
            ? Branch::orderBy('name')->get()
            : ($user->branch_id ? Branch::whereKey($user->branch_id)->get() : collect());
        $warehouses = $user->isSuperAdminOrAdminPusat()
            ? Warehouse::orderBy('name')->get()
            : ($user->warehouse_id ? Warehouse::whereKey($user->warehouse_id)->get() : collect());

        $service->load(['customer', 'payments.paymentMethod', 'serviceMaterials', 'sparePartServicePurchases.details.product', 'sparePartServicePurchases.distributor', 'proofs']);

        $customers = $this->customersForServiceForm($service);

        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->forLocation($service->branch_id, $service->warehouse_id)
            ->orderBy('jenis_pembayaran')
            ->orderBy('nama_bank')
            ->orderBy('id')
            ->get(['id', 'jenis_pembayaran', 'nama_bank', 'atas_nama_bank', 'no_rekening']);
        $stockLocation = $service->stockLocation();
        $materialProducts = $stockLocation
            ? $this->mapMaterialProducts(
                $this->getInStockProductsForLocation($stockLocation[0], $stockLocation[1]),
                $stockLocation[0],
                $stockLocation[1],
                $service
            )
            : collect();

        $kasBalanceService = new KasBalanceService();
        $saldoMapBranch = [];
        if (($service->location_type ?? 'branch') === 'warehouse' && $service->warehouse_id) {
            $saldoMapBranch[(int) $service->warehouse_id] = $kasBalanceService->getSaldoPerPaymentMethodForWarehouse((int) $service->warehouse_id);
        } else {
            $saldoMapBranch = $kasBalanceService->getSaldoPerBranchAndPm($branches->pluck('id')->toArray());
        }

        return view('services.edit', compact('service', 'branches', 'warehouses', 'customers', 'paymentMethods', 'saldoMapBranch', 'materialProducts'));
    }

    public function update(ServiceRequest $request, Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);
        $user = $request->user();

        try {
            $customerId = $this->resolveCustomerId($request);

            $materialsInput = $request->input('materials', null);
            $materialsTotal = is_array($materialsInput) ? $this->sumMaterialsTotalPrice($materialsInput) : null;

            $markAsReleased = (bool) $request->input('mark_release');
            $markPickedUp = $request->boolean('mark_picked_up');
            $this->proofs->validateUploads($request, $service, $markAsReleased);
            if (! $user->isSuperAdminOrAdminPusat()) {
                $request->merge([
                    'entry_date' => $service->entry_date?->toDateString()
                        ?? \Illuminate\Support\Carbon::now('Asia/Makassar')->toDateString(),
                ]);
            }

            $this->serviceService->update(
                $service,
                $customerId,
                $request->laptop_type,
                $request->laptop_detail,
                $request->damage_description,
                \App\Support\Rupiah::parseOrZero($request->input('service_cost', $service->service_cost)),
                \App\Support\Rupiah::parseOrZero($request->service_fee),
                $request->entry_date,
                $request->input('payments', []),
                $request->description,
                $materialsTotal,
                $markAsReleased,
                $markPickedUp
            );

            if (is_array($materialsInput)) {
                $this->storeMaterials($service, $materialsInput, replace: true, userId: $user->id);
                $this->refreshPaymentStatus($service);
            }

            $this->proofs->storeUploaded($request, $service, $user->id);

            $pickupStatus = $markPickedUp ? Service::PICKUP_SUDAH : Service::PICKUP_BELUM;
            $service->update(['pickup_status' => $pickupStatus]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'service.update',
                'reference_type' => 'service',
                'reference_id' => $service->id,
                'description' => 'Update service ' . $service->invoice_number,
            ]);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Service berhasil diperbarui.'));
    }

    public function addPayment(Request $request, Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);
        $user = $request->user();

        if ($request->boolean('mark_completed')) {
            $this->proofs->assertHasProof($service);
        }

        $payments = $request->input('payments', []);
        if (is_array($payments)) {
            foreach ($payments as $i => $payment) {
                if (is_array($payment) && array_key_exists('amount', $payment)) {
                    $payments[$i]['amount'] = \App\Support\Rupiah::parse($payment['amount']);
                }
            }
            $request->merge(['payments' => $payments]);
        }

        $validated = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'exists:payment_methods,id'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.notes' => ['nullable', 'string'],
            'exit_date' => ['nullable', 'date'],
            'mark_completed' => ['nullable', 'boolean'],
            'mark_picked_up' => ['nullable', 'boolean'],
        ]);

        try {
            $this->serviceService->addPayment(
                $service,
                $validated['payments'],
                $validated['exit_date'] ?? null,
                (bool) ($validated['mark_completed'] ?? false),
                (bool) ($validated['mark_picked_up'] ?? false),
                $user->id
            );
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Pembayaran berhasil ditambahkan.'));
    }

    public function addMaterials(Request $request, Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);
        $user = $request->user();
        if ($service->status !== Service::STATUS_OPEN) {
            abort(403, __('Service tidak dapat diedit (sudah selesai atau dibatalkan).'));
        }
        try {
            app(\App\Services\AuthorizationService::class)->assertFollowUp($service);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $materials = $request->input('materials', []);
        if (is_array($materials)) {
            foreach ($materials as $i => $material) {
                if (is_array($material) && array_key_exists('price', $material)) {
                    $materials[$i]['price'] = \App\Support\Rupiah::parse($material['price']);
                }
            }
            $request->merge(['materials' => $materials]);
        }

        $validated = $request->validate([
            'materials' => ['required', 'array', 'min:1'],
            'materials.*.product_id' => ['required', 'exists:products,id'],
            'materials.*.quantity' => ['required', 'integer', 'min:1'],
            'materials.*.serial_numbers' => ['nullable', 'array'],
            'materials.*.serial_numbers.*' => ['nullable', 'string', 'max:191'],
            'materials.*.price' => ['required', 'numeric', 'min:0'],
            'materials.*.notes' => ['nullable', 'string'],
        ]);

        try {
            $this->storeMaterials($service, $validated['materials'], replace: false, userId: $user->id);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $this->refreshPaymentStatus($service);

        return redirect()->route('services.show', $service)->with('success', __('Material service berhasil disimpan.'));
    }

    public function deleteMaterial(Service $service, ServiceMaterial $material): RedirectResponse
    {
        $this->authorizeServiceAccess($service);
        if ($service->status !== Service::STATUS_OPEN) {
            abort(403, __('Service tidak dapat diedit (sudah selesai atau dibatalkan).'));
        }
        if ($material->service_id !== $service->id) {
            abort(404);
        }

        try {
            DB::transaction(function () use ($service, $material) {
                $this->restoreMaterialStock($service, $material, auth()->id());
                CashFlow::where('reference_type', CashFlow::REFERENCE_EXPENSE)
                    ->where('reference_id', $material->id)
                    ->where('expense_category_id', $this->getSparepartExpenseCategoryId())
                    ->delete();
                $material->delete();
            });
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->refreshPaymentStatus($service);

        return redirect()->route('services.show', $service)->with('success', __('Material service berhasil dihapus.'));
    }

    public function complete(Request $request, Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);
        $this->proofs->assertHasProof($service);

        $validated = $request->validate([
            'exit_date' => ['nullable', 'date'],
            'mark_picked_up' => ['nullable', 'boolean'],
        ]);

        try {
            $this->serviceService->complete(
                $service,
                $validated['exit_date'] ?? null,
                (bool) ($validated['mark_picked_up'] ?? false)
            );
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Service berhasil diselesaikan.'));
    }

    public function release(Request $request, Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);

        try {
            if ($service->status !== Service::STATUS_OPEN) {
                throw new InvalidArgumentException(__('Service sudah selesai atau dibatalkan.'));
            }
            $auth = app(\App\Services\AuthorizationService::class);
            $auth->assertCanRelease($service);
            $this->proofs->assertHasProof($service);
            $auth->assertReadyForRelease($service);

            $this->serviceService->complete(
                $service,
                $service->exit_date?->toDateString() ?? now()->toDateString(),
                true
            );
        } catch (InvalidArgumentException $e) {
            return $this->redirectReleaseFailure($request, $service, $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Service berhasil di-release.'));
    }

    public function markPickedUp(Service $service): RedirectResponse
    {
        $this->authorizeServiceAccess($service);

        try {
            $this->serviceService->markPickedUp($service);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Status pengambilan berhasil diperbarui.'));
    }

    public function cancel(Request $request, Service $service): RedirectResponse
    {
        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            abort(403, __('Unauthorized.'));
        }
        if (! $user->isSuperAdmin() && $user->branch_id && $service->branch_id !== $user->branch_id) {
            abort(403, __('Unauthorized.'));
        }
        if (! in_array($service->status, [Service::STATUS_OPEN, Service::STATUS_COMPLETED], true)) {
            return back()->with('error', __('Service tidak dapat dibatalkan.'));
        }

        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', 'max:255'],
            'confirm_released' => ['nullable', 'boolean'],
        ]);
        if ($service->status === Service::STATUS_COMPLETED && empty($validated['confirm_released'])) {
            return back()->with('error', __('Konfirmasi tambahan wajib untuk membatalkan transaksi released.'));
        }

        try {
            $this->serviceService->cancel($service, $user->id, $validated['cancel_reason']);
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'service.cancel',
                'reference_type' => 'service',
                'reference_id' => $service->id,
                'description' => 'Cancel service ' . $service->invoice_number . '. Alasan: ' . $validated['cancel_reason'],
            ]);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('services.show', $service)->with('success', __('Service berhasil dibatalkan.'));
    }

    public function invoice(Service $service): View
    {
        $this->authorizeServiceAccess($service);
        try {
            app(\App\Services\AuthorizationService::class)->assertInvoice($service);
        } catch (\InvalidArgumentException $e) {
            abort(403, $e->getMessage());
        }

        $service->load(['branch', 'warehouse', 'user', 'customer', 'payments.paymentMethod', 'serviceMaterials', 'sparePartServicePurchases.details.product', 'sparePartServicePurchases.distributor']);

        return view('services.invoice', compact('service'));
    }

    public function report(Service $service): View
    {
        $this->authorizeServiceAccess($service);

        $service->load(['branch', 'warehouse', 'user', 'customer', 'payments.paymentMethod', 'serviceMaterials', 'sparePartServicePurchases.details.product', 'sparePartServicePurchases.distributor', 'proofs']);

        return view('services.report', compact('service'));
    }

    /**
     * Pelanggan di lokasi service, plus pelanggan yang sudah tersimpan agar tetap terpilih di form edit.
     */
    private function customersForServiceForm(Service $service)
    {
        $query = Customer::query()->orderBy('name');

        if (($service->location_type ?? 'branch') === Service::LOCATION_WAREHOUSE && $service->warehouse_id) {
            $query->where('warehouse_id', $service->warehouse_id);
        } elseif ($service->branch_id) {
            $query->where('branch_id', $service->branch_id);
        }

        $customers = $query
            ->where('is_active', true)
            ->limit(500)
            ->get(['id', 'name', 'phone']);

        $currentId = (int) ($service->customer_id ?? 0);
        if ($currentId > 0 && ! $customers->contains(fn ($c) => (int) $c->id === $currentId)) {
            $current = $service->relationLoaded('customer') && $service->customer
                ? $service->customer
                : Customer::query()->find($currentId, ['id', 'name', 'phone']);
            if ($current) {
                $customers->prepend($current);
            }
        }

        return $customers;
    }

    private function isWarehouseStaff($user): bool
    {
        return (bool) $user->warehouse_id
            && ! $user->hasUnrestrictedLocationAccess()
            && ! $user->isAdminPusat();
    }

    private function authorizeServiceAccess(Service $service): void
    {
        $user = auth()->user();
        \App\Support\UserLocationScope::assertCanAccessLocation(
            $user,
            $service->branch_id ? (int) $service->branch_id : null,
            $service->warehouse_id ? (int) $service->warehouse_id : null
        );
    }

    private function resolveCustomerId(Request $request): ?int
    {
        if ($request->filled('customer_id')) {
            return (int) $request->input('customer_id');
        }

        $name = trim((string) $request->input('customer_new_name', ''));
        if ($name === '') {
            return null;
        }

        $user = $request->user();
        $locationType = (string) $request->input('location_type', 'branch');
        $customer = [
            'name' => $name,
            'phone' => $request->input('customer_new_phone'),
            'address' => $request->input('customer_new_address'),
            'is_active' => true,
        ];

        if ($locationType === 'warehouse') {
            $warehouseId = $user->isSuperAdmin()
                ? (int) $request->warehouse_id
                : (int) ($user->warehouse_id ?: $request->warehouse_id);
            $customer['placement_type'] = Customer::PLACEMENT_GUDANG;
            $customer['warehouse_id'] = $warehouseId ?: null;
            $customer['branch_id'] = null;
        } else {
            $branchId = $user->isSuperAdmin()
                ? (int) $request->branch_id
                : (int) ($user->branch_id ?: $request->branch_id);
            $customer['placement_type'] = $branchId ? Customer::PLACEMENT_CABANG : null;
            $customer['branch_id'] = $branchId ?: null;
            $customer['warehouse_id'] = null;
        }

        return (int) Customer::create($customer)->id;
    }

    /**
     * @param  array<int, array{product_id?: int, name?: string, quantity?: int, serial_numbers?: array<int, string>|string|null, price?: float, notes?: string|null}>  $materials
     */
    private function storeMaterials(Service $service, array $materials, bool $replace = false, ?int $userId = null): void
    {
        $stockService = app(StockMutationService::class);
        $stockLocation = $service->stockLocation();
        if (! $stockLocation) {
            throw new InvalidArgumentException(__('Lokasi service tidak valid.'));
        }
        [$locationType, $locationId] = $stockLocation;
        $txDate = now()->toDateString();
        $actorId = $userId ?? auth()->id();

        DB::transaction(function () use ($service, $materials, $replace, $stockService, $locationType, $locationId, $txDate, $actorId) {
            $previousSerialsByProduct = [];
            if ($replace) {
                $oldMaterials = ServiceMaterial::where('service_id', $service->id)->get();
                $oldMaterialIds = $oldMaterials->pluck('id')->toArray();

                foreach ($oldMaterials as $old) {
                    $pid = (int) ($old->product_id ?? 0);
                    if ($pid > 0) {
                        foreach ($old->serialList() as $sn) {
                            $previousSerialsByProduct[$pid][] = $sn;
                        }
                    }
                    $this->restoreMaterialStock($service, $old, $actorId);
                }

                if (! empty($oldMaterialIds)) {
                    CashFlow::where('reference_type', CashFlow::REFERENCE_EXPENSE)
                        ->whereIn('reference_id', $oldMaterialIds)
                        ->where('expense_category_id', $this->getSparepartExpenseCategoryId())
                        ->delete();
                }
                ServiceMaterial::where('service_id', $service->id)->delete();
            }

            $usedSerials = [];
            foreach ($materials as $mat) {
                $productId = (int) ($mat['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }
                $product = Product::with('category')->find($productId);
                if (! $product) {
                    continue;
                }

                $serials = $this->normalizeMaterialSerials($mat['serial_numbers'] ?? []);
                $usesSerial = $this->productUsesSerial($product, $locationType, $locationId)
                    || ! empty($previousSerialsByProduct[$productId]);
                if ($usesSerial) {
                    if ($serials === [] && ! empty($previousSerialsByProduct[$productId])) {
                        $serials = $this->normalizeMaterialSerials($previousSerialsByProduct[$productId]);
                        unset($previousSerialsByProduct[$productId]);
                    }
                    if ($serials === []) {
                        throw new InvalidArgumentException(__('Pilih nomor serial untuk produk :sku.', ['sku' => $product->sku ?: $product->id]));
                    }
                    foreach ($serials as $sn) {
                        $key = strtoupper($sn);
                        if (isset($usedSerials[$key])) {
                            throw new InvalidArgumentException(__('Nomor serial :serial dipilih lebih dari sekali.', ['serial' => $sn]));
                        }
                        $usedSerials[$key] = true;
                    }
                    $qty = count($serials);
                    $stockService->sellUnits($product, $locationType, $locationId, $serials);
                } else {
                    $qty = (int) ($mat['quantity'] ?? 0);
                    if ($qty <= 0) {
                        continue;
                    }
                    $serials = [];
                    $stockService->reduceStock($product, $locationType, $locationId, $qty);
                }

                $name = trim(($product->sku ?? '').' '.($product->brand ?? '').' '.($product->series ?? ''));
                if ($name === '') {
                    $name = 'Produk #' . $product->id;
                }
                $serialText = $serials !== [] ? implode("\n", $serials) : null;
                $material = ServiceMaterial::create([
                    'service_id' => $service->id,
                    'product_id' => $product->id,
                    'payment_method_id' => null,
                    'name' => $name,
                    'quantity' => $qty,
                    'serial_numbers' => $serialText,
                    'hpp' => round((float) ($product->purchase_price ?? 0), 2),
                    'price' => round(\App\Support\Rupiah::parseOrZero($mat['price'] ?? 0), 2),
                    'notes' => $mat['notes'] ?? null,
                ]);
                StockMutation::create([
                    'invoice_number' => $service->invoice_number,
                    'product_id' => $product->id,
                    'from_location_type' => $locationType,
                    'from_location_id' => $locationId,
                    'to_location_type' => $locationType,
                    'to_location_id' => $locationId,
                    'quantity' => $qty,
                    'biaya_distribusi_per_unit' => 0,
                    'distribution_payment_method_id' => null,
                    'mutation_date' => $txDate,
                    'notes' => 'OUT Material Service - ' . $service->invoice_number . ' - ' . $material->name,
                    'serial_numbers' => $serialText,
                    'user_id' => $actorId,
                ]);
            }
        });
    }

    private function restoreMaterialStock(Service $service, ServiceMaterial $material, ?int $userId = null): void
    {
        $stockLocation = $service->stockLocation();
        if (! $stockLocation) {
            throw new InvalidArgumentException(__('Lokasi service tidak valid.'));
        }
        [$locationType, $locationId] = $stockLocation;

        $productId = (int) ($material->product_id ?? 0);
        $qty = (int) round((float) ($material->quantity ?? 0));
        if ($productId <= 0 || $qty <= 0) {
            return;
        }
        $product = Product::find($productId);
        if (! $product) {
            return;
        }

        $serials = $material->serialList();
        $stockService = app(StockMutationService::class);
        if ($serials !== []) {
            ProductUnit::query()
                ->where('product_id', $product->id)
                ->whereIn('serial_number', $serials)
                ->update([
                    'status' => ProductUnit::STATUS_IN_STOCK,
                    'sold_at' => null,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                ]);
            $stockService->recalculateStockQuantityIfExists($product->id, $locationType, $locationId);
            $product->loadMissing('category');
            if (! ($product->category?->requires_serial ?? true)) {
                $stockService->addStock(
                    $product,
                    $locationType,
                    $locationId,
                    count($serials),
                    $userId ?? auth()->id()
                );
            }
        } else {
            $stockService->addStock(
                $product,
                $locationType,
                $locationId,
                $qty,
                $userId ?? auth()->id(),
                null,
                now()->toDateString()
            );
        }
        StockMutation::create([
            'invoice_number' => $service->invoice_number,
            'product_id' => $product->id,
            'from_location_type' => $locationType,
            'from_location_id' => $locationId,
            'to_location_type' => $locationType,
            'to_location_id' => $locationId,
            'quantity' => $serials !== [] ? count($serials) : $qty,
            'biaya_distribusi_per_unit' => 0,
            'distribution_payment_method_id' => null,
            'mutation_date' => now()->toDateString(),
            'notes' => 'IN Koreksi Material Service - ' . $service->invoice_number,
            'serial_numbers' => $serials !== [] ? implode("\n", $serials) : null,
            'user_id' => $userId ?? auth()->id(),
        ]);
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private function normalizeMaterialSerials(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $sn) {
            $sn = trim((string) $sn);
            if ($sn === '') {
                continue;
            }
            $clean[strtoupper($sn)] = $sn;
        }

        return array_values($clean);
    }

    private function productUsesSerial(Product $product, string $locationType, int $locationId): bool
    {
        $product->loadMissing('category');
        if ($product->requiresSerialTracking()) {
            return true;
        }
        if ($locationId <= 0) {
            return false;
        }

        return ProductUnit::query()
            ->where('product_id', $product->id)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('status', ProductUnit::STATUS_IN_STOCK)
            ->exists();
    }

    /**
     * @param  array<int, array{product_id?: int, quantity?: int, price?: float}>  $materials
     */
    private function sumMaterialsTotalPrice(array $materials): float
    {
        $sum = 0.0;
        foreach ($materials as $mat) {
            $productId = (int) ($mat['product_id'] ?? 0);
            $qty = (int) ($mat['quantity'] ?? 0);
            $price = \App\Support\Rupiah::parseOrZero($mat['price'] ?? 0);
            if ($productId > 0 && $qty > 0 && $price >= 0) {
                $sum += $qty * $price;
            }
        }

        return round($sum, 2);
    }

    private function getSparepartExpenseCategoryId(): int
    {
        $category = ExpenseCategory::firstOrCreate(
            ['code' => 'SP-SVC'],
            [
                'name' => 'Pembelian Sparepart User (SERVICE)',
                'code' => 'SP-SVC',
                'description' => 'Pengeluaran pembelian sparepart untuk service pelanggan',
                'is_active' => true,
            ]
        );

        return (int) $category->id;
    }

    /**
     * @param  array<int, array{name?: string, payment_method_id?: int, quantity?: float, price?: float}>  $materials
     */
    private function ensureMaterialSaldo(int $branchId, array $materials): void
    {
        $totals = [];
        foreach ($materials as $mat) {
            $name = trim((string) ($mat['name'] ?? ''));
            $pmId = (int) ($mat['payment_method_id'] ?? 0);
            $qty = (float) ($mat['quantity'] ?? 0);
            $price = (float) ($mat['price'] ?? 0);
            if ($name === '' || $pmId <= 0 || $qty <= 0 || $price < 0) {
                continue;
            }
            $totals[$pmId] = ($totals[$pmId] ?? 0) + ($qty * $price);
        }
        if (empty($totals)) {
            return;
        }

        $kasService = new KasBalanceService();
        foreach ($totals as $pmId => $total) {
            $saldo = $kasService->getSaldoForLocation('branch', $branchId, (int) $pmId);
            if ($saldo <= 0) {
                throw new InvalidArgumentException(__('Sumber dana tidak tersedia (saldo 0).'));
            }
            if ($total > $saldo) {
                throw new InvalidArgumentException(__('Saldo tidak mencukupi untuk pembelian material. Saldo tersedia: Rp :saldo', [
                    'saldo' => number_format($saldo, 0, ',', '.'),
                ]));
            }
        }
    }

    private function createMaterialCashOut(Service $service, ServiceMaterial $material, int $paymentMethodId, int $userId): void
    {
        $amount = round((float) $material->quantity * (float) $material->price, 2);
        if ($amount <= 0) {
            return;
        }

        CashFlow::create([
            'branch_id' => $service->branch_id ?: null,
            'warehouse_id' => $service->warehouse_id ?: null,
            'type' => CashFlow::TYPE_OUT,
            'amount' => $amount,
            'description' => 'Pembelian Sparepart User (SERVICE) - ' . $service->invoice_number . ' - ' . $material->name,
            'reference_type' => CashFlow::REFERENCE_EXPENSE,
            'reference_id' => $material->id,
            'expense_category_id' => $this->getSparepartExpenseCategoryId(),
            'payment_method_id' => $paymentMethodId,
            'transaction_date' => now()->toDateString(),
            'user_id' => $userId,
        ]);
    }

    private function getInStockProductsForBranch(int $branchId)
    {
        return $this->getInStockProductsForLocation(Stock::LOCATION_BRANCH, $branchId);
    }

    private function getInStockProductsForLocation(string $locationType, int $locationId)
    {
        if ($locationId <= 0) {
            return collect();
        }

        return LocationAvailableProducts::forLocation($locationType, $locationId);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, mixed>  $products
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function mapMaterialProducts($products, string $locationType, int $locationId, ?Service $service = null)
    {
        $rows = collect($products)->map(function ($p) {
            return (object) [
                'id' => (int) $p->id,
                'category_id' => (int) ($p->category_id ?? 0),
                'category_name' => (string) ($p->category_name ?? '-'),
                'sku' => (string) ($p->sku ?? ''),
                'brand' => (string) ($p->brand ?? ''),
                'series' => (string) ($p->series ?? ''),
                'label' => trim(($p->sku ?? '').' - '.($p->brand ?? '').' '.($p->series ?? '')),
                'stock_qty' => (int) ($p->stock_qty ?? 0),
                'uses_serial' => (bool) ($p->uses_serial ?? false),
                'serials' => is_array($p->serials ?? null) ? $p->serials : [],
                'units' => is_array($p->units ?? null) ? $p->units : [],
                'selling_price' => (float) ($p->selling_price ?? 0),
            ];
        })->keyBy('id');

        $savedSerialsByProduct = [];
        if ($service) {
            foreach ($service->serviceMaterials as $mat) {
                $pid = (int) ($mat->product_id ?? 0);
                $savedSerials = $mat->serialList();
                if ($pid > 0 && $savedSerials !== []) {
                    $savedSerialsByProduct[$pid] = array_values(array_unique(array_merge(
                        $savedSerialsByProduct[$pid] ?? [],
                        $savedSerials
                    )));
                }
                if ($pid <= 0 || $rows->has($pid)) {
                    if ($pid > 0 && $rows->has($pid)) {
                        $row = $rows->get($pid);
                        $row->stock_qty = (int) $row->stock_qty + (int) round((float) $mat->quantity);
                        $rows->put($pid, $row);
                    }
                    continue;
                }
                $product = Product::with('category')->find($pid);
                if (! $product) {
                    continue;
                }
                $rows->put($pid, (object) [
                    'id' => $pid,
                    'category_id' => (int) ($product->category_id ?? 0),
                    'category_name' => (string) ($product->category?->name ?? '-'),
                    'sku' => (string) ($product->sku ?? ''),
                    'brand' => (string) ($product->brand ?? ''),
                    'series' => (string) ($product->series ?? ''),
                    'label' => trim(($product->sku ?? '').' - '.($product->brand ?? '').' '.($product->series ?? '')),
                    'stock_qty' => (int) round((float) $mat->quantity),
                    'uses_serial' => $savedSerials !== [],
                    'serials' => $savedSerials,
                    'units' => [],
                    'selling_price' => (float) ($product->selling_price ?? 0),
                ]);
            }
        }

        $ids = $rows->keys()->map(fn ($id) => (int) $id)->all();
        $serialIds = [];
        if ($ids !== [] && $locationId > 0) {
            $serialIds = ProductUnit::query()
                ->whereIn('product_id', $ids)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->where('status', ProductUnit::STATUS_IN_STOCK)
                ->distinct()
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $tracked = Product::query()->with('category')->whereIn('id', $ids)->get()
                ->filter(fn (Product $product) => $product->requiresSerialTracking())
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $serialIds = array_values(array_unique(array_merge($serialIds, $tracked)));
        }

        $serialsByProduct = collect();
        if ($ids !== [] && $locationId > 0) {
            $serialsByProduct = ProductUnit::query()
                ->whereIn('product_id', $ids)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->where('status', ProductUnit::STATUS_IN_STOCK)
                ->orderBy('serial_number')
                ->get(['product_id', 'serial_number'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('serial_number')->values()->all());
        }

        return $rows->map(function ($row) use ($serialIds, $serialsByProduct, $savedSerialsByProduct) {
            $saved = $savedSerialsByProduct[(int) $row->id] ?? [];
            $row->uses_serial = in_array((int) $row->id, $serialIds, true)
                || (bool) ($row->uses_serial ?? false)
                || $saved !== [];
            $existing = is_array($row->serials ?? null) ? $row->serials : [];
            $fromUnits = $serialsByProduct->get((int) $row->id, []);
            $row->serials = array_values(array_unique(array_merge($existing, $fromUnits, $saved)));

            return $row;
        })->values();
    }

    private function refreshPaymentStatus(Service $service): void
    {
        $service->refresh();
        $service->loadMissing(['payments', 'serviceMaterials', 'sparePartServicePurchases']);
        $service->update([
            'payment_status' => $service->isPaidOff() ? Service::PAYMENT_LUNAS : Service::PAYMENT_BELUM_LUNAS,
        ]);
    }
}
