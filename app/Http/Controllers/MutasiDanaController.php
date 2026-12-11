<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CashFlow;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Warehouse;
use App\Models\AuditLog;
use App\Services\KasBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class MutasiDanaController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $query = CashFlow::with(['paymentMethod', 'branch', 'warehouse', 'user'])
            ->where(function ($q) {
                $q->where('reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                  ->orWhere('reference_type', CashFlow::REFERENCE_SETOR_TUNAI);
            })
            ->where('type', CashFlow::TYPE_OUT)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');
        $hasReferenceIdColumn = Schema::hasColumn('cash_flows', 'reference_id');
        if ($hasReferenceIdColumn) {
            $query->whereNull('reference_id');
        }

        $filterLocked = false;
        $locationLabel = null;
        $canFilterLocation = false;

        if (! $user->isSuperAdminOrAdminPusat()) {
            if ($user->hasAnyRole([Role::ADMIN_CABANG, Role::KASIR, Role::KEPALA_CABANG]) && $user->branch_id) {
                $query->where('branch_id', $user->branch_id);
                $filterLocked = true;
                $locationLabel = __('Cabang') . ': ' . (Branch::find($user->branch_id)?->name ?? '');
            } elseif ($user->hasAnyRole([Role::ADMIN_GUDANG, Role::KEPALA_GUDANG]) && $user->warehouse_id) {
                $query->where('warehouse_id', $user->warehouse_id);
                $filterLocked = true;
                $locationLabel = __('Gudang') . ': ' . (Warehouse::find($user->warehouse_id)?->name ?? '');
            }
        } else {
            $canFilterLocation = true;
            if ($request->filled('location_type') && $request->filled('location_id')) {
                $locType = $request->location_type;
                $locId = (int) $request->location_id;
                if ($locType === 'branch' && $locId > 0) {
                    $query->where('branch_id', $locId);
                } elseif ($locType === 'warehouse' && $locId > 0) {
                    $query->where('warehouse_id', $locId);
                }
            }
        }

        if ($request->filled('date_from')) {
            $query->whereDate('transaction_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('transaction_date', '<=', $request->date_to);
        }

        $status = (string) $request->query('status', 'all');
        if (! in_array($status, ['all', 'active', 'cancelled'], true)) {
            $status = 'all';
        }

        $reversalExpenseCategoryId = ExpenseCategory::query()->where('code', 'REVERSAL')->value('id');
        if ($hasReferenceIdColumn && $reversalExpenseCategoryId && $status !== 'all') {
            $cancelledExists = function ($q) use ($reversalExpenseCategoryId) {
                $q->select(DB::raw(1))
                    ->from('cash_flows as rev')
                    ->whereColumn('rev.reference_id', 'cash_flows.id')
                    ->where('rev.reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                    ->where('rev.type', CashFlow::TYPE_OUT)
                    ->where('rev.expense_category_id', $reversalExpenseCategoryId);
            };
            if ($status === 'cancelled') {
                $query->whereExists($cancelledExists);
            } else {
                $query->whereNotExists($cancelledExists);
            }
        }

        $records = $query->paginate(20)->withQueryString();

        $outIds = $records->pluck('id')->all();
        $inRecords = (! empty($outIds) && $hasReferenceIdColumn)
            ? CashFlow::with('paymentMethod')
                ->where(function ($q) {
                    $q->where('reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                      ->orWhere('reference_type', CashFlow::REFERENCE_SETOR_TUNAI);
                })
                ->where('type', CashFlow::TYPE_IN)
                ->whereIn('reference_id', $outIds)
                ->get()
                ->keyBy('reference_id')
            : collect();
        $cancelledOutIds = (! empty($outIds) && $reversalExpenseCategoryId && $hasReferenceIdColumn)
            ? CashFlow::query()
                ->where('reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                ->where('type', CashFlow::TYPE_OUT)
                ->where('expense_category_id', $reversalExpenseCategoryId)
                ->whereIn('reference_id', $outIds)
                ->pluck('reference_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $branches = Branch::orderBy('name')->get(['id', 'name']);
        $warehouses = Warehouse::orderBy('name')->get(['id', 'name']);

        return view('mutasi-dana.index', compact(
            'records',
            'inRecords',
            'cancelledOutIds',
            'branches',
            'warehouses',
            'canFilterLocation',
            'filterLocked',
            'locationLabel',
            'status'
        ));
    }

    public function create(Request $request): View
    {
        $user = $request->user();

        $branches = $user->isSuperAdminOrAdminPusat()
            ? Branch::orderBy('name')->get(['id', 'name'])
            : ($user->branch_id ? Branch::whereKey($user->branch_id)->get(['id', 'name']) : collect());

        $warehouses = $user->isSuperAdminOrAdminPusat()
            ? Warehouse::orderBy('name')->get(['id', 'name'])
            : ($user->warehouse_id ? Warehouse::whereKey($user->warehouse_id)->get(['id', 'name']) : collect());

        return view('mutasi-dana.create', compact('branches', 'warehouses'));
    }

    public function formData(Request $request): JsonResponse
    {
        $locationType = $request->get('location_type');
        $locationId = (int) $request->get('location_id', 0);

        if (! $locationType || $locationId <= 0) {
            return response()->json(['payment_methods' => []]);
        }

        $branchId = $locationType === 'branch' ? $locationId : null;
        $warehouseId = $locationType === 'warehouse' ? $locationId : null;

        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when(! $branchId && ! $warehouseId, fn ($q) => $q->whereRaw('1=0'))
            ->orderBy('jenis_pembayaran')
            ->orderBy('nama_bank')
            ->get();

        $kasService = new KasBalanceService;
        $saldoMap = $kasService->getSaldoPerPaymentMethodForLocation($locationType, $locationId);

        $result = [];
        foreach ($paymentMethods as $pm) {
            $saldo = round($saldoMap[$pm->id] ?? 0, 2);
            $result[] = [
                'id' => $pm->id,
                'label' => $pm->display_label,
                'saldo' => $saldo,
            ];
        }

        return response()->json(['payment_methods' => $result]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'location_type' => ['required', 'in:branch,warehouse'],
            'location_id' => ['required', 'integer', 'min:1'],
            'source_payment_method_id' => ['required', 'exists:payment_methods,id'],
            'destination_payment_method_id' => ['required', 'exists:payment_methods,id', 'different:source_payment_method_id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'transaction_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $locationType = $validated['location_type'];
        $locationId = (int) $validated['location_id'];
        $amount = round((float) $validated['amount'], 2);
        $sourcePmId = (int) $validated['source_payment_method_id'];
        $destPmId = (int) $validated['destination_payment_method_id'];

        $branchId = $locationType === 'branch' ? $locationId : null;
        $warehouseId = $locationType === 'warehouse' ? $locationId : null;

        $sourcePm = PaymentMethod::find($sourcePmId);
        $destPm = PaymentMethod::find($destPmId);
        $desc = $validated['description']
            ? __('Mutasi Dana') . ' - ' . $validated['description']
            : __('Mutasi Dana') . ' (' . ($sourcePm?->display_label ?? '-') . ' → ' . ($destPm?->display_label ?? '-') . ')';

        DB::beginTransaction();
        try {
            $expenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'MUTASI-DANA'],
                ['name' => 'Mutasi Dana', 'description' => 'Pengeluaran dana untuk mutasi antar metode pembayaran', 'is_active' => true]
            );

            $incomeCategory = IncomeCategory::firstOrCreate(
                ['code' => 'MUTASI-DANA'],
                ['name' => 'Mutasi Dana', 'description' => 'Pemasukan dana dari mutasi antar metode pembayaran', 'is_active' => true]
            );

            $outRecord = CashFlow::create([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'type' => CashFlow::TYPE_OUT,
                'amount' => $amount,
                'description' => $desc,
                'reference_type' => CashFlow::REFERENCE_MUTASI_DANA,
                'reference_id' => null,
                'expense_category_id' => $expenseCategory->id,
                'payment_method_id' => $sourcePmId,
                'transaction_date' => $validated['transaction_date'],
                'user_id' => $user->id,
            ]);

            CashFlow::create([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'type' => CashFlow::TYPE_IN,
                'amount' => $amount,
                'description' => $desc,
                'reference_type' => CashFlow::REFERENCE_MUTASI_DANA,
                'reference_id' => $outRecord->id,
                'income_category_id' => $incomeCategory->id,
                'payment_method_id' => $destPmId,
                'transaction_date' => $validated['transaction_date'],
                'user_id' => $user->id,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('mutasi-dana.index')->with('success', __('Mutasi dana berhasil dicatat.'));
    }

    public function cancel(Request $request, CashFlow $cashFlow): RedirectResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdminOrAdminPusat()) {
            abort(403, __('Unauthorized.'));
        }

        if (! in_array($cashFlow->reference_type, [CashFlow::REFERENCE_MUTASI_DANA], true)
            || $cashFlow->type !== CashFlow::TYPE_OUT
            || $cashFlow->reference_id !== null) {
            abort(404);
        }

        DB::beginTransaction();
        try {
            $outRecord = CashFlow::query()->lockForUpdate()->findOrFail($cashFlow->id);
            $inRecord = CashFlow::query()
                ->lockForUpdate()
                ->where('reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                ->where('type', CashFlow::TYPE_IN)
                ->where('reference_id', $outRecord->id)
                ->first();

            if (! $inRecord) {
                DB::rollBack();
                return back()->with('error', __('Mutasi tujuan tidak ditemukan. Cancel tidak dapat diproses.'));
            }

            $reversalExpenseCategoryId = ExpenseCategory::query()->where('code', 'REVERSAL')->value('id');
            $alreadyCancelled = $reversalExpenseCategoryId
                ? CashFlow::query()
                    ->where('reference_type', CashFlow::REFERENCE_MUTASI_DANA)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->where('expense_category_id', $reversalExpenseCategoryId)
                    ->where('reference_id', $outRecord->id)
                    ->exists()
                : false;
            if ($alreadyCancelled) {
                DB::rollBack();
                return back()->with('error', __('Mutasi dana ini sudah dibatalkan.'));
            }

            $descBase = __('Reversal cancel mutasi dana') . ' #' . $outRecord->id;
            $today = now()->toDateString();

            $reversalExpenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Pengembalian dana pembatalan transaksi',
                    'is_active' => true,
                ]
            );
            $reversalIncomeCategory = IncomeCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Koreksi pemasukan dari pembatalan transaksi',
                    'is_active' => true,
                ]
            );

            // Reversal kas sumber: dana dikembalikan (IN) ke metode asal.
            CashFlow::create([
                'branch_id' => $outRecord->branch_id,
                'warehouse_id' => $outRecord->warehouse_id,
                'type' => CashFlow::TYPE_IN,
                'amount' => (float) $outRecord->amount,
                'description' => $descBase . ' - ' . __('Kembali ke kas sumber'),
                'reference_type' => CashFlow::REFERENCE_MUTASI_DANA,
                'reference_id' => $inRecord->id,
                'income_category_id' => $reversalIncomeCategory->id,
                'payment_method_id' => $outRecord->payment_method_id,
                'transaction_date' => $today,
                'user_id' => $user->id,
            ]);

            // Reversal kas tujuan: tarik balik dana dari metode tujuan (OUT).
            CashFlow::create([
                'branch_id' => $inRecord->branch_id,
                'warehouse_id' => $inRecord->warehouse_id,
                'type' => CashFlow::TYPE_OUT,
                'amount' => (float) $inRecord->amount,
                'description' => $descBase . ' - ' . __('Tarik dari kas tujuan'),
                'reference_type' => CashFlow::REFERENCE_MUTASI_DANA,
                'reference_id' => $outRecord->id,
                'expense_category_id' => $reversalExpenseCategory->id,
                'payment_method_id' => $inRecord->payment_method_id,
                'transaction_date' => $today,
                'user_id' => $user->id,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'mutasi_dana.cancel',
                'reference_type' => 'cash_flow',
                'reference_id' => $outRecord->id,
                'description' => 'Cancel mutasi dana #' . $outRecord->id,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('mutasi-dana.index')->with('success', __('Mutasi dana berhasil dibatalkan (reversal kas sumber & kas tujuan sudah dicatat).'));
    }
}
