<?php

use App\Http\Controllers\BranchController;
use App\Http\Controllers\CashFlowController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DamagedGoodController;
use App\Http\Controllers\DistributorController;
use App\Http\Controllers\IncomingGoodsController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\IncomeCategoryController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\LandingPageAdminController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DailyReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RentalController;
use App\Http\Controllers\TransactionVerificationController;
use App\Http\Controllers\VerificationCutoffController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\StockMutationController;
use App\Http\Controllers\StockMonitoringController;
use App\Http\Controllers\StockInOutController;
use App\Http\Controllers\MovementHistoryController;
use App\Http\Controllers\StockUnitController;
use App\Http\Controllers\UnitSkuTransferController;
use App\Http\Controllers\UnitReturnController;
use App\Http\Controllers\GenerateBarcodeController;
use App\Http\Controllers\DeviceIpCheckController;
use App\Http\Controllers\DeviceRegistrationRequestController;
use App\Http\Controllers\UserDeviceController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\AdminTransactionUpdateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

Route::get('/', [LandingPageController::class, 'index'])->name('landing.index');

Route::get('/dashboard', function (Request $request) {
    $user = auth()->user();

    // Date range (default: last 7 days)
    $end = $request->filled('date_to') ? Carbon::parse($request->input('date_to')) : Carbon::today();
    $start = $request->filled('date_from') ? Carbon::parse($request->input('date_from')) : (clone $end)->subDays(6);

    $start = $start->startOfDay();
    $end = $end->startOfDay();
    if ($start->gt($end)) {
        [$start, $end] = [$end, $start];
    }

    // Safety limit to avoid overly large charts
    $maxDays = 120;
    $days = (int) round($start->diffInDays($end)) + 1;
    if ($days > $maxDays) {
        $start = (clone $end)->subDays($maxDays - 1);
        $days = $maxDays;
    }

    $dates = collect(range(0, $days - 1))->map(fn ($i) => (clone $start)->addDays($i));
    $labels = $dates->map(fn ($d) => $d->format('d/m'))->values();
    $keys = $dates->map(fn ($d) => $d->toDateString())->values();

    $isBranchUser = $user
        && ! $user->isSuperAdmin()
        && $user->hasAnyRole([\App\Models\Role::ADMIN_CABANG, \App\Models\Role::KASIR, \App\Models\Role::KEPALA_CABANG])
        && $user->branch_id;

    // 1) Pergerakan jumlah barang masuk dan barang terjual
    if ($isBranchUser) {
        // Barang masuk untuk cabang: Distribusi masuk ke cabang
        $incomingMap = DB::table('stock_mutations')
            ->selectRaw('mutation_date as d, SUM(quantity) as qty')
            ->where('to_location_type', \App\Models\Stock::LOCATION_BRANCH)
            ->where('to_location_id', (int) $user->branch_id)
            ->whereBetween('mutation_date', [$start->toDateString(), $end->toDateString()])
            ->groupBy('mutation_date')
            ->pluck('qty', 'd');

        $incomingLabel = 'Barang Masuk (Distribusi)';
        // Barang terjual untuk cabang: penjualan (sale_details)
        $soldMap = DB::table('sale_details')
            ->join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->selectRaw('sales.sale_date as d, SUM(sale_details.quantity) as qty')
            ->where('sales.branch_id', (int) $user->branch_id)
            ->whereBetween('sales.sale_date', [$start->toDateString(), $end->toDateString()])
            ->groupBy('sales.sale_date')
            ->pluck('qty', 'd');
    } else {
        // Barang masuk global: Incoming Goods (ke gudang)
        $incomingMap = DB::table('incoming_goods')
            ->selectRaw('received_date as d, SUM(quantity) as qty')
            ->whereBetween('received_date', [$start->toDateString(), $end->toDateString()])
            ->groupBy('received_date')
            ->pluck('qty', 'd');

        $incomingLabel = 'Barang Masuk';

        // Barang terjual global: penjualan (sale_details)
        $soldMap = DB::table('sale_details')
            ->join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->selectRaw('sales.sale_date as d, SUM(sale_details.quantity) as qty')
            ->whereBetween('sales.sale_date', [$start->toDateString(), $end->toDateString()])
            ->groupBy('sales.sale_date')
            ->pluck('qty', 'd');
    }

    $incomingSeries = $keys->map(fn ($k) => (int) ($incomingMap[$k] ?? 0))->values();
    $soldSeries = $keys->map(fn ($k) => (int) ($soldMap[$k] ?? 0))->values();

    // 2) Pergerakan dana masuk dan dana keluar (Cash Flow)
    $cashBase = DB::table('cash_flows')
        ->whereBetween('transaction_date', [$start->toDateString(), $end->toDateString()]);
    if ($isBranchUser) {
        $cashBase->where('branch_id', (int) $user->branch_id);
    }

    $cashInMap = (clone $cashBase)
        ->selectRaw('transaction_date as d, SUM(amount) as amt')
        ->where('type', \App\Models\CashFlow::TYPE_IN)
        ->groupBy('transaction_date')
        ->pluck('amt', 'd');

    $cashOutMap = (clone $cashBase)
        ->selectRaw('transaction_date as d, SUM(amount) as amt')
        ->where('type', \App\Models\CashFlow::TYPE_OUT)
        ->groupBy('transaction_date')
        ->pluck('amt', 'd');

    $cashInSeries = $keys->map(fn ($k) => (float) ($cashInMap[$k] ?? 0))->values();
    $cashOutSeries = $keys->map(fn ($k) => (float) ($cashOutMap[$k] ?? 0))->values();

    return view('dashboard', [
        'chartLabels' => $labels,
        'chartIncomingLabel' => $incomingLabel,
        'chartIncomingQty' => $incomingSeries,
        'chartSoldQty' => $soldSeries,
        'chartCashIn' => $cashInSeries,
        'chartCashOut' => $cashOutSeries,
        'chartRangeText' => $start->format('d/m/Y') . ' - ' . $end->format('d/m/Y'),
        'chartDateFrom' => $start->toDateString(),
        'chartDateTo' => $end->toDateString(),
    ]);
})->middleware(['auth', 'verified', 'module.access'])->name('dashboard');

// Profil & ganti password sendiri: semua role yang login, tanpa cek akses modul.
Route::middleware(['auth'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::put('/password', [\App\Http\Controllers\Auth\PasswordController::class, 'update'])->name('password.update');

    Route::get('pengaturan-ip-perangkat', [DeviceIpCheckController::class, 'edit'])->name('device-ip-check.edit');
    Route::put('pengaturan-ip-perangkat', [DeviceIpCheckController::class, 'update'])->name('device-ip-check.update');

    Route::get('perangkat-user', [UserDeviceController::class, 'index'])->name('user-devices.index');
    Route::get('permintaan-perangkat', [DeviceRegistrationRequestController::class, 'index'])->name('device-requests.index');
    Route::post('permintaan-perangkat/{userDevice}/setujui', [DeviceRegistrationRequestController::class, 'approve'])->name('device-requests.approve');
    Route::post('permintaan-perangkat/{userDevice}/tolak', [DeviceRegistrationRequestController::class, 'reject'])->name('device-requests.reject');
});

Route::middleware(['auth', 'module.access', 'public.ip'])->group(function () {
    Route::get('verification-cutoff', [VerificationCutoffController::class, 'edit'])->name('verification-cutoff.edit');
    Route::put('verification-cutoff', [VerificationCutoffController::class, 'update'])->name('verification-cutoff.update');

    Route::get('authorization-settings', [\App\Http\Controllers\AuthorizationSettingController::class, 'edit'])->name('authorization-settings.edit');
    Route::put('authorization-settings', [\App\Http\Controllers\AuthorizationSettingController::class, 'update'])->name('authorization-settings.update');
    Route::get('authorizations', [\App\Http\Controllers\AuthorizationController::class, 'index'])->name('authorizations.index');
    Route::get('authorizations/pending-feed', [\App\Http\Controllers\AuthorizationController::class, 'pendingFeed'])->name('authorizations.pending-feed');
    Route::get('authorizations/{authorizationRequest}', [\App\Http\Controllers\AuthorizationController::class, 'show'])->name('authorizations.show');
    Route::post('authorizations', [\App\Http\Controllers\AuthorizationController::class, 'submit'])->name('authorizations.submit');
    Route::post('authorizations/approve-many', [\App\Http\Controllers\AuthorizationController::class, 'approveMany'])->name('authorizations.approve-many');
    Route::post('authorizations/{authorizationRequest}/approve', [\App\Http\Controllers\AuthorizationController::class, 'approve'])->name('authorizations.approve');
    Route::post('authorizations/{authorizationRequest}/reject', [\App\Http\Controllers\AuthorizationController::class, 'reject'])->name('authorizations.reject');
    Route::post('authorizations/{authorizationRequest}/revoke', [\App\Http\Controllers\AuthorizationController::class, 'revoke'])->name('authorizations.revoke');
    Route::get('push/vapid-public-key', [\App\Http\Controllers\PushSubscriptionController::class, 'vapidPublicKey'])->name('push.vapid-public-key');
    Route::post('push/subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'store'])->name('push.subscriptions.store');
    Route::delete('push/subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->name('push.subscriptions.destroy');

    Route::get('activity-logs', [\App\Http\Controllers\UserActivityLogController::class, 'index'])->name('activity-logs.index');
    Route::get('riwayat-hapus-unit', [\App\Http\Controllers\UnitDeletionLogController::class, 'index'])->name('unit-deletion-logs.index');
    Route::post('riwayat-hapus-unit', [\App\Http\Controllers\UnitDeletionLogController::class, 'destroy'])->name('unit-deletion-logs.destroy');
    Route::get('role-access', [\App\Http\Controllers\RoleAccessController::class, 'index'])->name('role-access.index');
    Route::post('role-access', [\App\Http\Controllers\RoleAccessController::class, 'store'])->name('role-access.store');
    Route::get('role-access/{role}/edit', [\App\Http\Controllers\RoleAccessController::class, 'edit'])->name('role-access.edit');
    Route::put('role-access/{role}', [\App\Http\Controllers\RoleAccessController::class, 'update'])->name('role-access.update');

    Route::get('branches/{branch}/units', [BranchController::class, 'units'])
        ->middleware('role:admin_cabang')
        ->name('branches.units');
    Route::resource('branches', BranchController::class)->middleware('role:admin_cabang');
    Route::resource('categories', CategoryController::class)
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat');
    Route::resource('distributors', DistributorController::class)
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat');
    Route::patch('products/{product}/toggle-active', [ProductController::class, 'toggleActive'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('products.toggle-active');
    Route::delete('products/{product}/units/{unit}', [ProductController::class, 'destroyUnit'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('products.units.destroy');
    Route::middleware('role:super_admin,admin_pusat')->group(function () {
        Route::get('products/{product}/units/{unit}/edit', [ProductController::class, 'editUnit'])
            ->name('products.units.edit');
        Route::patch('products/{product}/units/{unit}', [ProductController::class, 'updateUnit'])
            ->name('products.units.update');
        Route::get('sales/{sale}/edit-hpp', [SaleController::class, 'editHpp'])
            ->name('sales.edit-hpp');
        Route::patch('sales/{sale}/hpp', [SaleController::class, 'updateHpp'])
            ->name('sales.update-hpp');

        Route::get('sales/{sale}/admin-update', [AdminTransactionUpdateController::class, 'editSale'])
            ->name('admin-tx.edit-sale');
        Route::put('sales/{sale}/admin-update', [AdminTransactionUpdateController::class, 'updateSale'])
            ->name('admin-tx.update-sale');
        Route::get('services/{service}/admin-update', [AdminTransactionUpdateController::class, 'editService'])
            ->name('admin-tx.edit-service');
        Route::put('services/{service}/admin-update', [AdminTransactionUpdateController::class, 'updateService'])
            ->name('admin-tx.update-service');
        Route::get('rentals/{rental}/admin-update', [AdminTransactionUpdateController::class, 'editRental'])
            ->name('admin-tx.edit-rental');
        Route::put('rentals/{rental}/admin-update', [AdminTransactionUpdateController::class, 'updateRental'])
            ->name('admin-tx.update-rental');
        Route::get('purchases/{purchase}/admin-update', [AdminTransactionUpdateController::class, 'editPurchase'])
            ->name('admin-tx.edit-purchase');
        Route::put('purchases/{purchase}/admin-update', [AdminTransactionUpdateController::class, 'updatePurchase'])
            ->name('admin-tx.update-purchase');
    });
    Route::resource('products', ProductController::class)
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat');
    Route::resource('customers', CustomerController::class)
        ->middleware('role:admin_cabang,kasir')
        ->except(['show']);
    Route::resource('payment-methods', PaymentMethodController::class)
        ->middleware('role:admin_cabang')
        ->except(['show']);
    Route::resource('warehouses', WarehouseController::class)->middleware('role:admin_gudang');

    Route::get('stock-mutations', [StockMutationController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.index');
    Route::get('stock-mutations/export', [StockMutationController::class, 'export'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.export');
    Route::get('stock-mutations/export-pdf', [StockMutationController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.export-pdf');
    Route::get('stock-units', [StockUnitController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-units.index');
    Route::get('stock-units/export', [StockUnitController::class, 'export'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-units.export');
    Route::get('stock-units/export-pdf', [StockUnitController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-units.export-pdf');
    Route::get('stock-units/pergerakan', [MovementHistoryController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-units.movement');
    Route::get('stock-units/{unit}', [StockUnitController::class, 'show'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-units.show');

    Route::get('unit-sku-transfers', [UnitSkuTransferController::class, 'index'])
        ->name('unit-sku-transfers.index');
    Route::get('unit-sku-transfers/create', [UnitSkuTransferController::class, 'create'])
        ->name('unit-sku-transfers.create');
    Route::get('unit-sku-transfers/find-unit', [UnitSkuTransferController::class, 'findUnit'])
        ->name('unit-sku-transfers.find-unit');
    Route::get('unit-sku-transfers/search-products', [UnitSkuTransferController::class, 'searchProducts'])
        ->name('unit-sku-transfers.search-products');
    Route::post('unit-sku-transfers', [UnitSkuTransferController::class, 'store'])
        ->name('unit-sku-transfers.store');

    Route::get('unit-returns', [UnitReturnController::class, 'index'])
        ->name('unit-returns.index');
    Route::get('unit-returns/create', [UnitReturnController::class, 'create'])
        ->name('unit-returns.create');
    Route::get('unit-returns/find-unit', [UnitReturnController::class, 'findUnit'])
        ->name('unit-returns.find-unit');
    Route::post('unit-returns', [UnitReturnController::class, 'store'])
        ->name('unit-returns.store');
    Route::post('unit-returns/{unitReturn}/cancel', [UnitReturnController::class, 'cancel'])
        ->name('unit-returns.cancel');
    Route::post('unit-returns/{unitReturn}/receive-replacement', [UnitReturnController::class, 'receiveReplacement'])
        ->name('unit-returns.receive-replacement');

    Route::get('generate-barcodes', [GenerateBarcodeController::class, 'index'])
        ->name('generate-barcodes.index');
    Route::get('generate-barcodes/create', [GenerateBarcodeController::class, 'create'])
        ->name('generate-barcodes.create');
    Route::post('generate-barcodes', [GenerateBarcodeController::class, 'store'])
        ->name('generate-barcodes.store');
    Route::get('generate-barcodes/print', [GenerateBarcodeController::class, 'printForm'])
        ->name('generate-barcodes.print-form');
    Route::post('generate-barcodes/print', [GenerateBarcodeController::class, 'print'])
        ->name('generate-barcodes.print');
    Route::get('generate-barcodes/history', [GenerateBarcodeController::class, 'history'])
        ->name('generate-barcodes.history');
    Route::get('generate-barcodes/templates', [GenerateBarcodeController::class, 'templates'])
        ->name('generate-barcodes.templates');
    Route::post('generate-barcodes/templates', [GenerateBarcodeController::class, 'storeTemplate'])
        ->name('generate-barcodes.templates.store');
    Route::put('generate-barcodes/templates/{template}', [GenerateBarcodeController::class, 'updateTemplate'])
        ->name('generate-barcodes.templates.update');
    Route::post('generate-barcodes/{temp}/cancel', [GenerateBarcodeController::class, 'cancel'])
        ->name('generate-barcodes.cancel');

    Route::get('stock-monitoring', [StockMonitoringController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-monitoring.index');
    Route::get('stock-mutations/create', [StockMutationController::class, 'create'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.create');
    Route::get('stock-mutations/available-serials', [StockMutationController::class, 'availableSerials'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.available-serials');
    Route::get('stock-mutations/available-products', [StockMutationController::class, 'availableProducts'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.available-products');
    Route::post('stock-mutations', [StockMutationController::class, 'store'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.store');
    Route::get('stock-mutations/{distribution}/proofs', [StockMutationController::class, 'proofs'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.proofs');
    Route::post('stock-mutations/{distribution}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.proofs.store');
    Route::get('stock-mutations/{distribution}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.proofs.show');
    Route::delete('stock-mutations/{distribution}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.proofs.destroy');
    Route::get('stock-mutations/{distribution}/invoice', [StockMutationController::class, 'invoice'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.invoice');
    Route::get('stock-mutations/{distribution}/report', [StockMutationController::class, 'report'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.report');
    Route::get('stock-mutations/{distribution}/add-payment', [StockMutationController::class, 'addPayment'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.add-payment');
    Route::post('stock-mutations/{distribution}/add-payment', [StockMutationController::class, 'storePayment'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.store-payment');
    Route::get('stock-mutations/{distribution}/cancel', [StockMutationController::class, 'showCancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('stock-mutations.cancel.show');
    Route::post('stock-mutations/{distribution}/release', [StockMutationController::class, 'release'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.release');
    Route::post('stock-mutations/{distribution}/cancel', [StockMutationController::class, 'cancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('stock-mutations.cancel');
    Route::get('stock-mutations/{distribution}', [StockMutationController::class, 'show'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-mutations.show');

    Route::get('stock-inout', [StockInOutController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-inout.index');
    Route::get('stock-inout/export', [StockInOutController::class, 'export'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-inout.export');
    Route::get('stock-inout/export-pdf', [StockInOutController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('stock-inout.export-pdf');
    Route::get('damaged-goods', [DamagedGoodController::class, 'index'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.index');
    Route::get('damaged-goods/create', [DamagedGoodController::class, 'create'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.create');
    Route::get('damaged-goods/available-products', [DamagedGoodController::class, 'availableProducts'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.available-products');
    Route::get('damaged-goods/available-serials', [DamagedGoodController::class, 'availableSerials'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.available-serials');
    Route::post('damaged-goods', [DamagedGoodController::class, 'store'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.store');
    Route::get('damaged-goods/{damagedGood}/reactivate', [DamagedGoodController::class, 'reactivateForm'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.reactivate-form');
    Route::post('damaged-goods/{damagedGood}/reactivate', [DamagedGoodController::class, 'reactivate'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.reactivate');
    Route::get('damaged-goods/{damagedGood}', [DamagedGoodController::class, 'show'])
        ->middleware('role:admin_cabang,super_admin,admin_pusat')
        ->name('damaged-goods.show');

    Route::get('incoming-goods', [IncomingGoodsController::class, 'index'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.index');
    Route::get('incoming-goods/create', [IncomingGoodsController::class, 'create'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.create');
    Route::post('incoming-goods', [IncomingGoodsController::class, 'store'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.store');
    Route::get('incoming-goods/available-products', [IncomingGoodsController::class, 'availableProducts'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.available-products');
    Route::get('incoming-goods/{incomingGood}/detail', [IncomingGoodsController::class, 'detail'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.detail');
    Route::get('incoming-goods/{incomingGood}', [IncomingGoodsController::class, 'show'])
        ->middleware('role:admin_gudang,admin_cabang')
        ->name('incoming-goods.show');

    Route::get('purchases/distributors', [PurchaseController::class, 'distributors'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.distributors');
    Route::get('purchases/form-data', [PurchaseController::class, 'formData'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.form-data');
    Route::post('purchases/check-reusable-serials', [PurchaseController::class, 'checkReusableSerials'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.check-reusable-serials');
    Route::get('purchases/search-unit-by-serial', [PurchaseController::class, 'searchUnitBySerial'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.search-unit-by-serial');
    Route::get('purchases/export', [PurchaseController::class, 'export'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.export');
    Route::get('purchases/export-pdf', [PurchaseController::class, 'exportPdf'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.export-pdf');
    Route::post('purchases/{purchase}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->name('purchases.proofs.store');
    Route::get('purchases/{purchase}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->name('purchases.proofs.show');
    Route::delete('purchases/{purchase}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->name('purchases.proofs.destroy');
    Route::post('purchases/{purchase}/add-payment', [PurchaseController::class, 'addPayment'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.add-payment');
    Route::post('purchases/{purchase}/resolve-deferred', [PurchaseController::class, 'resolveDeferred'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.resolve-deferred');
    Route::post('purchases/{purchase}/release', [PurchaseController::class, 'release'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.release');
    Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])
        ->middleware('role:admin_gudang,super_admin,admin_pusat')
        ->name('purchases.cancel');
    Route::get('purchases/{purchase}/report', [PurchaseController::class, 'report'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchases.report');
    Route::resource('purchases', PurchaseController::class)
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->only(['index', 'create', 'store', 'show', 'edit', 'update']);

    Route::get('purchase-receiving', [\App\Http\Controllers\PurchaseReceivingController::class, 'index'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.index');
    Route::get('purchase-receiving/logs/{log}/edit', [\App\Http\Controllers\PurchaseReceivingController::class, 'editLog'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.logs.edit');
    Route::put('purchase-receiving/logs/{log}', [\App\Http\Controllers\PurchaseReceivingController::class, 'updateLog'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.logs.update');
    Route::get('purchase-receiving/{purchase}/history', [\App\Http\Controllers\PurchaseReceivingController::class, 'history'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.history');
    Route::get('purchase-receiving/{purchase}', [\App\Http\Controllers\PurchaseReceivingController::class, 'show'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.show');
    Route::post('purchase-receiving/{purchase}', [\App\Http\Controllers\PurchaseReceivingController::class, 'store'])
        ->middleware('role:admin_gudang,admin_cabang,super_admin,admin_pusat')
        ->name('purchase-receiving.store');

    Route::get('data-by-location/distributors', [\App\Http\Controllers\DataByLocationController::class, 'distributors'])
        ->name('data-by-location.distributors');
    Route::get('data-by-location/form-data', [\App\Http\Controllers\DataByLocationController::class, 'formData'])
        ->name('data-by-location.form-data');

    Route::get('print-reports', [\App\Http\Controllers\PrintReportController::class, 'index'])
        ->name('print-reports.index');
    Route::get('print-reports/{type}', [\App\Http\Controllers\PrintReportController::class, 'show'])
        ->name('print-reports.show');

    Route::get('sales/unit-exchanges', [\App\Http\Controllers\UnitExchangeController::class, 'index'])
        ->name('sales.unit-exchanges.index');
    Route::get('sales/unit-exchanges/create', [\App\Http\Controllers\UnitExchangeController::class, 'create'])
        ->name('sales.unit-exchanges.create');
    Route::post('sales/unit-exchanges', [\App\Http\Controllers\UnitExchangeController::class, 'store'])
        ->name('sales.unit-exchanges.store');
    Route::get('sales/unit-exchanges/invoices', [\App\Http\Controllers\UnitExchangeController::class, 'searchInvoices'])
        ->name('sales.unit-exchanges.invoices');
    Route::get('sales/unit-exchanges/invoices/{sale}', [\App\Http\Controllers\UnitExchangeController::class, 'invoice'])
        ->name('sales.unit-exchanges.invoice');
    Route::get('sales/unit-exchanges/serials', [\App\Http\Controllers\UnitExchangeController::class, 'searchSerials'])
        ->name('sales.unit-exchanges.serials');
    Route::get('sales/unit-exchanges/products', [\App\Http\Controllers\UnitExchangeController::class, 'replacementProducts'])
        ->name('sales.unit-exchanges.products');
    Route::get('sales/unit-exchanges/{exchange}/edit', [\App\Http\Controllers\UnitExchangeController::class, 'edit'])
        ->name('sales.unit-exchanges.edit');
    Route::post('sales/unit-exchanges/{exchange}', [\App\Http\Controllers\UnitExchangeController::class, 'update'])
        ->name('sales.unit-exchanges.update');
    Route::post('sales/unit-exchanges/{exchange}/release', [\App\Http\Controllers\UnitExchangeController::class, 'release'])
        ->name('sales.unit-exchanges.release');
    Route::post('sales/unit-exchanges/{exchange}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->name('sales.unit-exchanges.proofs.store');
    Route::get('sales/unit-exchanges/{exchange}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->name('sales.unit-exchanges.proofs.show');
    Route::delete('sales/unit-exchanges/{exchange}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->name('sales.unit-exchanges.proofs.destroy');
    Route::get('sales/unit-exchanges/{exchange}/report', [\App\Http\Controllers\UnitExchangeController::class, 'report'])
        ->name('sales.unit-exchanges.report');
    Route::get('sales/unit-exchanges/{exchange}', [\App\Http\Controllers\UnitExchangeController::class, 'show'])
        ->name('sales.unit-exchanges.show');

    Route::get('sales/search-units', [SaleController::class, 'searchSaleUnits'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.search-units');
    Route::get('sales/available-serials', [SaleController::class, 'availableSerials'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.available-serials');
    Route::get('sales/available-products', [SaleController::class, 'availableProducts'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.available-products');
    Route::post('sales/check-reusable-trade-in-serials', [SaleController::class, 'checkReusableTradeInSerials'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.check-reusable-trade-in-serials');
    Route::get('sales/trade-in-search-serial', [SaleController::class, 'searchTradeInSerial'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.trade-in-search-serial');
    Route::get('sales/export', [SaleController::class, 'export'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.export');
    Route::get('sales/export-pdf', [SaleController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.export-pdf');
    Route::get('sales/{sale}/invoice', [SaleController::class, 'invoice'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('sales.invoice');
    Route::get('sales/{sale}/report', [SaleController::class, 'report'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('sales.report');
    Route::post('sales/{sale}/release', [SaleController::class, 'release'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('sales.release');
    Route::post('sales/{sale}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->name('sales.proofs.store');
    Route::get('sales/{sale}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->name('sales.proofs.show');
    Route::delete('sales/{sale}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->name('sales.proofs.destroy');
    Route::post('sales/{sale}/payment', [SaleController::class, 'storePayment'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('sales.store-payment');
    Route::post('sales/{sale}/cancel', [SaleController::class, 'cancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('sales.cancel');
    Route::resource('sales', SaleController::class)
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->only(['index', 'create', 'store', 'show']);
    Route::resource('sales', SaleController::class)
        ->middleware('role:super_admin,admin_pusat')
        ->only(['edit', 'update']);

    Route::get('rentals/available-serials', [RentalController::class, 'availableSerials'])
        ->middleware('role:admin_gudang,admin_cabang,kasir,super_admin,admin_pusat')
        ->name('rentals.available-serials');
    Route::get('rentals/available-products', [RentalController::class, 'availableProducts'])
        ->middleware('role:admin_gudang,admin_cabang,kasir,super_admin,admin_pusat')
        ->name('rentals.available-products');
    Route::get('rentals/export', [RentalController::class, 'export'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.export');
    Route::get('rentals/export-pdf', [RentalController::class, 'exportPdf'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.export-pdf');
    Route::get('rentals/{rental}/invoice', [RentalController::class, 'invoice'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.invoice');
    Route::get('rentals/{rental}/report', [RentalController::class, 'report'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.report');
    Route::post('rentals/{rental}/add-payment', [RentalController::class, 'addPayment'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.add-payment');
    Route::post('rentals/{rental}/release', [RentalController::class, 'release'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.release');
    Route::post('rentals/{rental}/mark-returned', [RentalController::class, 'markReturned'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.mark-returned');
    Route::post('rentals/{rental}/finalize-release', [RentalController::class, 'finalizeRelease'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.finalize-release');
    Route::post('rentals/{rental}/list-release', [RentalController::class, 'listRelease'])
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->name('rentals.list-release');
    Route::post('rentals/{rental}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->name('rentals.proofs.store');
    Route::get('rentals/{rental}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->name('rentals.proofs.show');
    Route::delete('rentals/{rental}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->name('rentals.proofs.destroy');
    Route::post('rentals/{rental}/cancel', [RentalController::class, 'cancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('rentals.cancel');
    Route::resource('rentals', RentalController::class)
        ->middleware('role:admin_gudang,admin_cabang,kasir')
        ->only(['index', 'create', 'store', 'show']);
    Route::resource('rentals', RentalController::class)
        ->middleware('role:super_admin,admin_pusat')
        ->only(['edit', 'update']);

    Route::get('services/available-serials', [ServiceController::class, 'availableSerials'])
        ->middleware('role:admin_cabang,kasir,admin_gudang,super_admin,admin_pusat')
        ->name('services.available-serials');
    Route::get('services/{service}/invoice', [ServiceController::class, 'invoice'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('services.invoice');
    Route::get('services/{service}/report', [ServiceController::class, 'report'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('services.report');
    Route::get('services/export', [ServiceController::class, 'export'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('services.export');
    Route::get('services/export-pdf', [ServiceController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('services.export-pdf');
    Route::post('services/{service}/add-payment', [ServiceController::class, 'addPayment'])
        ->middleware('role:admin_cabang,kasir')
        ->name('services.add-payment');
    Route::post('services/{service}/proofs', [\App\Http\Controllers\TransactionProofController::class, 'store'])
        ->name('services.proofs.store');
    Route::get('services/{service}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'show'])
        ->name('services.proofs.show');
    Route::delete('services/{service}/proofs/{proof}', [\App\Http\Controllers\TransactionProofController::class, 'destroy'])
        ->name('services.proofs.destroy');
    Route::post('services/{service}/materials', [ServiceController::class, 'addMaterials'])
        ->middleware('role:admin_cabang,kasir')
        ->name('services.materials.store');
    Route::delete('services/{service}/materials/{material}', [ServiceController::class, 'deleteMaterial'])
        ->middleware('role:admin_cabang,kasir')
        ->name('services.materials.destroy');
    Route::post('services/{service}/complete', [ServiceController::class, 'complete'])
        ->middleware('role:admin_cabang,kasir')
        ->name('services.complete');
    Route::post('services/{service}/release', [ServiceController::class, 'release'])
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->name('services.release');
    Route::post('services/{service}/mark-picked-up', [ServiceController::class, 'markPickedUp'])
        ->middleware('role:admin_cabang,kasir')
        ->name('services.mark-picked-up');
    Route::post('services/{service}/cancel', [ServiceController::class, 'cancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('services.cancel');
    Route::resource('services', ServiceController::class)
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->only(['index', 'create', 'store']);
    Route::resource('services', ServiceController::class)
        ->middleware('role:admin_cabang,kasir,admin_gudang')
        ->only(['show']);
    Route::resource('services', ServiceController::class)
        ->middleware('role:super_admin,admin_pusat,admin_cabang,kasir,admin_gudang')
        ->only(['edit', 'update']);

    Route::get('debts', [DebtController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('debts.index');
    Route::get('debts/export', [DebtController::class, 'export'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('debts.export');
    Route::get('debts/export-pdf', [DebtController::class, 'exportPdf'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('debts.export-pdf');
    Route::get('debts/{purchase}/payment-history', [DebtController::class, 'paymentHistory'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('debts.payment-history');

    Route::get('cash-flows', [CashFlowController::class, 'index'])
        ->middleware('role:admin_cabang')
        ->name('cash-flows.index');
    Route::get('cash-flows/export', [CashFlowController::class, 'export'])
        ->middleware('role:admin_cabang')
        ->name('cash-flows.export');
    Route::get('cash-flows/export-pdf', [CashFlowController::class, 'exportPdf'])
        ->middleware('role:admin_cabang')
        ->name('cash-flows.export-pdf');
    Route::get('verification', [TransactionVerificationController::class, 'index'])
        ->name('verification.index');
    Route::post('verification/accept', [TransactionVerificationController::class, 'accept'])
        ->name('verification.accept');
    Route::post('verification/reject', [TransactionVerificationController::class, 'reject'])
        ->name('verification.reject');

    Route::get('cash-flows/in', [CashFlowController::class, 'inIndex'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.in.index');
    Route::get('cash-flows/in/create', [CashFlowController::class, 'createIn'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.in.create');
    Route::get('cash-flows/in/{cashFlow}/edit', [CashFlowController::class, 'editIn'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.in.edit');
    Route::get('cash-flows/in/{cashFlow}', [CashFlowController::class, 'showIn'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.in.show');
    Route::put('cash-flows/in/{cashFlow}', [CashFlowController::class, 'updateIn'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.in.update');
    Route::delete('cash-flows/in/{cashFlow}', [CashFlowController::class, 'destroyIn'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.in.destroy');
    Route::post('cash-flows/in', [CashFlowController::class, 'storeIn'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.in.store');
    Route::post('cash-flows/in/{cashFlow}/cancel', [CashFlowController::class, 'cancelIn'])
        ->name('cash-flows.in.cancel');
    Route::get('cash-flows/out/list', [CashFlowController::class, 'outIndex'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.index');
    Route::get('cash-flows/out/create', [CashFlowController::class, 'createOut'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.create');
    Route::get('cash-flows/out/{cashFlow}/edit', [CashFlowController::class, 'editOut'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.edit');
    Route::put('cash-flows/out/{cashFlow}', [CashFlowController::class, 'updateOut'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.update');
    Route::delete('cash-flows/out/{cashFlow}', [CashFlowController::class, 'destroyOut'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.destroy');
    Route::get('cash-flows/out/external/list', [CashFlowController::class, 'outExternalIndex'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.external.index');
    Route::get('cash-flows/out/external/create', [CashFlowController::class, 'createOutExternal'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.external.create');
    Route::get('cash-flows/out/external/{cashFlow}/edit', [CashFlowController::class, 'editOutExternal'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.external.edit');
    Route::put('cash-flows/out/external/{cashFlow}', [CashFlowController::class, 'updateOutExternal'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.external.update');
    Route::delete('cash-flows/out/external/{cashFlow}', [CashFlowController::class, 'destroyOutExternal'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('cash-flows.out.external.destroy');
    Route::post('cash-flows/out/external', [CashFlowController::class, 'storeOutExternal'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.external.store');
    Route::get('cash-flows/out/{cashFlow}', [CashFlowController::class, 'showOut'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.show');
    Route::post('cash-flows/out', [CashFlowController::class, 'storeOut'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('cash-flows.out.store');
    Route::post('cash-flows/out/{cashFlow}/cancel', [CashFlowController::class, 'cancelOut'])
        ->name('cash-flows.out.cancel');

    Route::get('cash-flows/saldo-adjustment', [\App\Http\Controllers\SaldoAdjustmentController::class, 'index'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('saldo-adjustment.index');
    Route::get('cash-flows/saldo-adjustment/create', [\App\Http\Controllers\SaldoAdjustmentController::class, 'create'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('saldo-adjustment.create');
    Route::get('cash-flows/saldo-adjustment/form-data', [\App\Http\Controllers\SaldoAdjustmentController::class, 'formData'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('saldo-adjustment.form-data');
    Route::post('cash-flows/saldo-adjustment', [\App\Http\Controllers\SaldoAdjustmentController::class, 'store'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('saldo-adjustment.store');

    Route::get('mutasi-dana', [\App\Http\Controllers\MutasiDanaController::class, 'index'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('mutasi-dana.index');
    Route::get('mutasi-dana/create', [\App\Http\Controllers\MutasiDanaController::class, 'create'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('mutasi-dana.create');
    Route::post('mutasi-dana', [\App\Http\Controllers\MutasiDanaController::class, 'store'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('mutasi-dana.store');
    Route::post('mutasi-dana/{cashFlow}/cancel', [\App\Http\Controllers\MutasiDanaController::class, 'cancel'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('mutasi-dana.cancel');
    Route::get('mutasi-dana/form-data', [\App\Http\Controllers\MutasiDanaController::class, 'formData'])
        ->middleware('role:admin_cabang,admin_gudang,super_admin,admin_pusat')
        ->name('mutasi-dana.form-data');

    Route::resource('expense-categories', ExpenseCategoryController::class)
        ->middleware('role:admin_cabang')
        ->except(['show']);
    Route::resource('income-categories', IncomeCategoryController::class)
        ->middleware('role:admin_cabang')
        ->except(['show']);

    Route::get('finance/profit-loss', [FinanceController::class, 'profitLoss'])
        ->middleware('role:admin_cabang')
        ->name('finance.profit-loss');
    Route::get('finance/profit-loss/export', [FinanceController::class, 'profitLossExport'])
        ->middleware('role:admin_cabang')
        ->name('finance.profit-loss.export');
    Route::get('finance/profit-loss/export-pdf', [FinanceController::class, 'profitLossExportPdf'])
        ->middleware('role:admin_cabang')
        ->name('finance.profit-loss.export-pdf');
    Route::get('finance/profit-loss-comparison', [FinanceController::class, 'profitLossComparison'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('finance.profit-loss-comparison');
    Route::get('finance/profit-loss-comparison/export', [FinanceController::class, 'profitLossComparisonExport'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('finance.profit-loss-comparison.export');
    Route::get('finance/profit-loss-comparison/export-pdf', [FinanceController::class, 'profitLossComparisonExportPdf'])
        ->middleware('role:super_admin,admin_pusat')
        ->name('finance.profit-loss-comparison.export-pdf');
    Route::get('finance/cash-monitoring', [FinanceController::class, 'cashMonitoring'])
        ->middleware('role:admin_cabang')
        ->name('finance.cash-monitoring');
    Route::get('finance/cash-monitoring/export', [FinanceController::class, 'cashMonitoringExport'])
        ->middleware('role:admin_cabang')
        ->name('finance.cash-monitoring.export');
    Route::get('finance/cash-monitoring/export-pdf', [FinanceController::class, 'cashMonitoringExportPdf'])
        ->middleware('role:admin_cabang')
        ->name('finance.cash-monitoring.export-pdf');
    Route::get('finance/cash-monitoring/detail', [FinanceController::class, 'cashMonitoringDetail'])
        ->middleware('role:admin_cabang')
        ->name('finance.cash-monitoring.detail');

    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('reports/stock-warehouse', [ReportController::class, 'stockWarehouse'])
        ->middleware('role:admin_gudang')
        ->name('reports.stock-warehouse');
    Route::get('reports/stock-branch', [ReportController::class, 'stockBranch'])
        ->middleware('role:admin_cabang')
        ->name('reports.stock-branch');

    Route::middleware('role:super_admin')->group(function () {
        Route::get('daily-reports', [DailyReportController::class, 'index'])->name('daily-reports.index');
        Route::get('daily-reports/barang-masuk', [DailyReportController::class, 'barangMasuk'])->name('daily-reports.barang-masuk');
        Route::get('daily-reports/barang-masuk/export', [DailyReportController::class, 'barangMasukExport'])->name('daily-reports.barang-masuk.export');
        Route::get('daily-reports/barang-masuk/export-pdf', [DailyReportController::class, 'barangMasukExportPdf'])->name('daily-reports.barang-masuk.export-pdf');
        Route::get('daily-reports/user-activity', [DailyReportController::class, 'userActivity'])->name('daily-reports.user-activity');
        Route::get('daily-reports/user-activity/export', [DailyReportController::class, 'userActivityExport'])->name('daily-reports.user-activity.export');
        Route::get('daily-reports/user-activity/export-pdf', [DailyReportController::class, 'userActivityExportPdf'])->name('daily-reports.user-activity.export-pdf');
        Route::get('daily-reports/barang-terjual', [DailyReportController::class, 'barangTerjual'])->name('daily-reports.barang-terjual');
        Route::get('daily-reports/barang-terjual/export', [DailyReportController::class, 'barangTerjualExport'])->name('daily-reports.barang-terjual.export');
        Route::get('daily-reports/barang-terjual/export-pdf', [DailyReportController::class, 'barangTerjualExportPdf'])->name('daily-reports.barang-terjual.export-pdf');
        Route::get('daily-reports/service', [DailyReportController::class, 'service'])->name('daily-reports.service');
        Route::get('daily-reports/service/export', [DailyReportController::class, 'serviceExport'])->name('daily-reports.service.export');
        Route::get('daily-reports/service/export-pdf', [DailyReportController::class, 'serviceExportPdf'])->name('daily-reports.service.export-pdf');
        Route::get('daily-reports/barang-rusak', [DailyReportController::class, 'barangRusak'])->name('daily-reports.barang-rusak');
        Route::get('daily-reports/barang-rusak/export', [DailyReportController::class, 'barangRusakExport'])->name('daily-reports.barang-rusak.export');
        Route::get('daily-reports/barang-rusak/export-pdf', [DailyReportController::class, 'barangRusakExportPdf'])->name('daily-reports.barang-rusak.export-pdf');

        Route::get('landing-page', [LandingPageAdminController::class, 'index'])
            ->name('landing-page.manage');
        Route::put('landing-page/settings', [LandingPageAdminController::class, 'updateSettings'])
            ->name('landing-page.settings.update');
        Route::post('landing-page/slides', [LandingPageAdminController::class, 'storeSlide'])
            ->name('landing-page.slides.store');
        Route::put('landing-page/slides/{slide}', [LandingPageAdminController::class, 'updateSlide'])
            ->name('landing-page.slides.update');
        Route::delete('landing-page/slides/{slide}', [LandingPageAdminController::class, 'destroySlide'])
            ->name('landing-page.slides.destroy');
        Route::post('landing-page/features', [LandingPageAdminController::class, 'storeFeature'])
            ->name('landing-page.features.store');
        Route::put('landing-page/features/{feature}', [LandingPageAdminController::class, 'updateFeature'])
            ->name('landing-page.features.update');
        Route::delete('landing-page/features/{feature}', [LandingPageAdminController::class, 'destroyFeature'])
            ->name('landing-page.features.destroy');
        Route::post('landing-page/instagram', [LandingPageAdminController::class, 'storeInstagramPost'])
            ->name('landing-page.instagram.store');
        Route::put('landing-page/instagram/{post}', [LandingPageAdminController::class, 'updateInstagramPost'])
            ->name('landing-page.instagram.update');
        Route::delete('landing-page/instagram/{post}', [LandingPageAdminController::class, 'destroyInstagramPost'])
            ->name('landing-page.instagram.destroy');

        Route::get('users', [UserManagementController::class, 'index'])->name('users.index');
        Route::get('users/create', [UserManagementController::class, 'create'])->name('users.create');
        Route::post('users', [UserManagementController::class, 'store'])->name('users.store');
        Route::get('users/{user}/edit', [UserManagementController::class, 'edit'])->name('users.edit');
        Route::post('users/{user}/public-ips', [UserManagementController::class, 'storePublicIp'])->name('users.public-ips.store');
        Route::delete('users/{user}/public-ips/{publicIp}', [UserManagementController::class, 'destroyPublicIp'])->name('users.public-ips.destroy');
        Route::put('users/{user}', [UserManagementController::class, 'update'])->name('users.update');
        Route::put('users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])->name('users.reset-password');
        Route::patch('users/{user}/toggle-active', [UserManagementController::class, 'toggleActive'])->name('users.toggle-active');
    });
});

require __DIR__.'/auth.php';
