<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CashFlow;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\PaymentMethod;
use App\Models\ProductUnit;
use App\Models\ProductUnitChangeLog;
use App\Models\ProductUnitReturn;
use App\Models\Stock;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitReturnService
{
    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        ProductUnit::STATUS_IN_STOCK,
        ProductUnit::STATUS_KEEP,
    ];

    public function __construct(
        private StockMutationService $stockMutationService
    ) {}

    /**
     * Retur unit ke distributor:
     * - status → reture (keluar stok jual), stok dihitung ulang
     * - TIDAK mengubah qty_baik / qty_reture / utang pembelian
     * - opsional menunggu penggantian unit (spesifikasi sama)
     * - opsional penyesuaian harga: kas keluar / kas masuk
     *
     * @param  array{
     *   reason: string,
     *   awaits_replacement?: bool,
     *   fund_adjustment?: string,
     *   payment_method_id?: int|null,
     *   fund_amount?: float|null,
     *   return_date?: string|null,
     *   notes?: string|null
     * }  $input
     */
    public function returnUnit(ProductUnit $unit, User $user, array $input): ProductUnitReturn
    {
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('Alasan retur wajib diisi.'),
            ]);
        }

        $awaitsReplacement = (bool) ($input['awaits_replacement'] ?? false);
        $fundAdjustment = (string) ($input['fund_adjustment'] ?? ProductUnitReturn::FUND_NONE);
        if (! array_key_exists($fundAdjustment, ProductUnitReturn::fundAdjustmentOptions())) {
            throw ValidationException::withMessages([
                'fund_adjustment' => __('Jenis penyesuaian dana tidak valid.'),
            ]);
        }

        $hasFundReturn = $fundAdjustment !== ProductUnitReturn::FUND_NONE;
        $paymentMethodId = (int) ($input['payment_method_id'] ?? 0);
        $fundAmount = round((float) ($input['fund_amount'] ?? 0), 2);
        $returnDate = ! empty($input['return_date'])
            ? Carbon::parse((string) $input['return_date'])->toDateString()
            : Carbon::today()->toDateString();
        $notes = trim((string) ($input['notes'] ?? ''));
        $notes = $notes !== '' ? $notes : null;

        if ($hasFundReturn) {
            if ($paymentMethodId <= 0) {
                throw ValidationException::withMessages([
                    'payment_method_id' => __('Pilih jenis pembayaran untuk penyesuaian dana.'),
                ]);
            }
            if ($fundAmount <= 0) {
                throw ValidationException::withMessages([
                    'fund_amount' => __('Nominal penyesuaian dana harus lebih dari 0.'),
                ]);
            }
        } else {
            $paymentMethodId = 0;
            $fundAmount = 0.0;
        }

        return DB::transaction(function () use (
            $unit,
            $user,
            $reason,
            $awaitsReplacement,
            $fundAdjustment,
            $hasFundReturn,
            $paymentMethodId,
            $fundAmount,
            $returnDate,
            $notes
        ) {
            /** @var ProductUnit $locked */
            $locked = ProductUnit::query()
                ->with(['product'])
                ->lockForUpdate()
                ->findOrFail($unit->id);

            if (! in_array((string) $locked->status, self::ALLOWED_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'product_unit_id' => __('Unit berstatus :status tidak bisa diretur. Hanya unit In Stock / Keep.', [
                        'status' => $locked->status,
                    ]),
                ]);
            }

            $alreadyReturned = ProductUnitReturn::query()
                ->where('product_unit_id', $locked->id)
                ->whereNull('cancelled_at')
                ->exists();
            if ($alreadyReturned) {
                throw ValidationException::withMessages([
                    'product_unit_id' => __('Unit ini sudah pernah diretur.'),
                ]);
            }

            $fromStatus = (string) $locked->status;
            $toStatus = ProductUnit::STATUS_RETURE;
            $locationType = (string) $locked->location_type;
            $locationId = (int) $locked->location_id;
            $branchId = $locationType === Stock::LOCATION_BRANCH ? $locationId : null;
            $warehouseId = $locationType === Stock::LOCATION_WAREHOUSE ? $locationId : null;

            $cashFlowId = null;
            if ($hasFundReturn) {
                $cashFlowId = $this->createFundAdjustmentCashFlow(
                    $locked,
                    $user,
                    $fundAdjustment,
                    $paymentMethodId,
                    $fundAmount,
                    $returnDate,
                    $branchId,
                    $warehouseId,
                    $reason,
                    $notes
                );
            }

            $locked->update([
                'status' => $toStatus,
            ]);

            // Utang pembelian tidak diubah: qty_baik / qty_reture tetap.
            // Status reture dari modul ini tetap dihitung sebagai utang (lihat PurchaseReceivingService).

            $return = ProductUnitReturn::query()->create([
                'product_unit_id' => $locked->id,
                'product_id' => (int) $locked->product_id,
                'purchase_id' => $locked->purchase_id,
                'purchase_detail_id' => $locked->purchase_detail_id,
                'serial_number' => (string) $locked->serial_number,
                'sku' => $locked->product?->sku,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'location_type' => $locationType !== '' ? $locationType : null,
                'location_id' => $locationId > 0 ? $locationId : null,
                'reason' => $reason,
                'awaits_replacement' => $awaitsReplacement,
                'status' => $awaitsReplacement
                    ? ProductUnitReturn::STATUS_WAITING
                    : ProductUnitReturn::STATUS_COMPLETED,
                'fund_adjustment' => $fundAdjustment,
                'has_fund_return' => $hasFundReturn,
                'fund_amount' => $hasFundReturn ? $fundAmount : null,
                'payment_method_id' => $hasFundReturn ? $paymentMethodId : null,
                'cash_flow_id' => $cashFlowId,
                'return_date' => $returnDate,
                'user_id' => $user->id,
                'returned_at' => Carbon::now(),
                'notes' => $notes,
            ]);

            if ($cashFlowId) {
                CashFlow::query()->whereKey($cashFlowId)->update([
                    'reference_id' => $return->id,
                ]);
            }

            ProductUnitChangeLog::create([
                'product_unit_id' => $locked->id,
                'user_id' => $user->id,
                'changed_at' => Carbon::now(),
                'serial_snapshot' => (string) $locked->serial_number,
                'reason' => $reason,
                'changes' => [
                    'status' => ['old' => $fromStatus, 'new' => $toStatus],
                    'unit_return' => [
                        'old' => null,
                        'new' => $this->changeLogSummary($awaitsReplacement, $fundAdjustment, $fundAmount),
                    ],
                ],
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'product_unit.return',
                'reference_type' => 'product_unit',
                'reference_id' => $locked->id,
                'description' => 'Retur unit '.$locked->serial_number
                    .($awaitsReplacement ? ' · menunggu penggantian (spesifikasi sama)' : '')
                    .($hasFundReturn
                        ? ' · '.$return->fundAdjustmentLabel().' '.number_format($fundAmount, 0, ',', '.')
                        : ''),
            ]);

            if ($locationType !== '' && $locationId > 0) {
                $this->stockMutationService->recalculateStockQuantityIfExists(
                    (int) $locked->product_id,
                    $locationType,
                    $locationId
                );
            }

            return $return->fresh(['paymentMethod', 'cashFlow', 'product', 'user']);
        });
    }

    private function changeLogSummary(bool $awaitsReplacement, string $fundAdjustment, float $fundAmount): string
    {
        $parts = [];
        $parts[] = $awaitsReplacement
            ? __('Menunggu penggantian unit (spesifikasi sama)')
            : __('Tanpa penggantian unit');

        if ($fundAdjustment === ProductUnitReturn::FUND_PAY_DISTRIBUTOR) {
            $parts[] = __('Tambah bayar ke distributor :amount', [
                'amount' => number_format($fundAmount, 0, ',', '.'),
            ]);
        } elseif ($fundAdjustment === ProductUnitReturn::FUND_RECEIVE_REFUND) {
            $parts[] = __('Terima dana dari distributor :amount', [
                'amount' => number_format($fundAmount, 0, ',', '.'),
            ]);
        } else {
            $parts[] = __('Tanpa penyesuaian kas');
        }

        return implode(' · ', $parts);
    }

    private function createFundAdjustmentCashFlow(
        ProductUnit $locked,
        User $user,
        string $fundAdjustment,
        int $paymentMethodId,
        float $fundAmount,
        string $returnDate,
        ?int $branchId,
        ?int $warehouseId,
        string $reason,
        ?string $notes
    ): int {
        $paymentMethod = PaymentMethod::query()->find($paymentMethodId);
        if (! $paymentMethod || ! $paymentMethod->is_active) {
            throw ValidationException::withMessages([
                'payment_method_id' => __('Metode pembayaran tidak valid.'),
            ]);
        }

        if ($branchId && (int) $paymentMethod->branch_id !== $branchId) {
            throw ValidationException::withMessages([
                'payment_method_id' => __('Metode pembayaran tidak sesuai lokasi unit.'),
            ]);
        }
        if ($warehouseId && (int) $paymentMethod->warehouse_id !== $warehouseId) {
            throw ValidationException::withMessages([
                'payment_method_id' => __('Metode pembayaran tidak sesuai lokasi unit.'),
            ]);
        }

        $isPayOut = $fundAdjustment === ProductUnitReturn::FUND_PAY_DISTRIBUTOR;
        $kas = new KasBalanceService;
        $locationKey = $warehouseId ? 'warehouse' : 'branch';
        $locationForSaldo = $warehouseId ?: $branchId;

        if ($isPayOut && $locationForSaldo) {
            $saldo = $kas->getSaldoForLocation($locationKey, (int) $locationForSaldo, $paymentMethodId);
            if ($saldo + 0.02 < $fundAmount) {
                throw ValidationException::withMessages([
                    'fund_amount' => __('Saldo kas tidak mencukupi. Saldo tersedia: :saldo', [
                        'saldo' => number_format($saldo, 0, ',', '.'),
                    ]),
                ]);
            }
        }

        $pmLabel = $paymentMethod->display_label;
        $extra = $notes ? ' | '.$notes : '';

        if ($isPayOut) {
            $expenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'RETUR-UNIT'],
                [
                    'name' => 'Retur Unit / Penyesuaian Distributor',
                    'description' => 'Kas keluar saat retur unit (tambah bayar / penyesuaian harga ke distributor)',
                    'is_active' => true,
                    'affects_profit_loss' => true,
                ]
            );

            $cashFlow = CashFlow::create([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'type' => CashFlow::TYPE_OUT,
                'amount' => $fundAmount,
                'description' => __('Retur Unit').' '.$locked->serial_number
                    .' — '.__('tambah bayar ke distributor').' - '.$pmLabel
                    .' · '.$reason.$extra,
                'reference_type' => CashFlow::REFERENCE_UNIT_RETURN,
                'reference_id' => null,
                'expense_category_id' => $expenseCategory->id,
                'income_category_id' => null,
                'payment_method_id' => $paymentMethodId,
                'transaction_date' => $returnDate,
                'user_id' => $user->id,
            ]);
        } else {
            $incomeCategory = IncomeCategory::resolveByCode(
                'RETUR-UNIT-REFUND',
                'Pengembalian / Penyesuaian Retur Unit',
                'Kas masuk saat retur unit (pengurangan dana / refund dari distributor)'
            );

            $cashFlow = CashFlow::create([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'type' => CashFlow::TYPE_IN,
                'amount' => $fundAmount,
                'description' => __('Retur Unit').' '.$locked->serial_number
                    .' — '.__('terima pengurangan dana dari distributor').' - '.$pmLabel
                    .' · '.$reason.$extra,
                'reference_type' => CashFlow::REFERENCE_UNIT_RETURN,
                'reference_id' => null,
                'expense_category_id' => null,
                'income_category_id' => $incomeCategory->id,
                'payment_method_id' => $paymentMethodId,
                'transaction_date' => $returnDate,
                'user_id' => $user->id,
            ]);
        }

        return (int) $cashFlow->id;
    }

    /**
     * Batalkan retur: kembalikan status unit, stok, dan kas penyesuaian ke posisi semula.
     * Qty/utang pembelian tetap tidak disentuh (memang tidak diubah saat retur).
     */
    public function cancelReturn(ProductUnitReturn $return, User $user, string $cancelReason): ProductUnitReturn
    {
        $cancelReason = trim($cancelReason);
        if ($cancelReason === '') {
            throw ValidationException::withMessages([
                'cancel_reason' => __('Alasan pembatalan wajib diisi.'),
            ]);
        }

        return DB::transaction(function () use ($return, $user, $cancelReason) {
            /** @var ProductUnitReturn $lockedReturn */
            $lockedReturn = ProductUnitReturn::query()
                ->lockForUpdate()
                ->findOrFail($return->id);

            if ($lockedReturn->cancelled_at) {
                throw ValidationException::withMessages([
                    'cancel_reason' => __('Retur unit ini sudah dibatalkan.'),
                ]);
            }

            if ($lockedReturn->replacement_unit_id) {
                throw ValidationException::withMessages([
                    'cancel_reason' => __('Retur sudah menerima unit pengganti dan tidak dapat dibatalkan.'),
                ]);
            }

            /** @var ProductUnit $lockedUnit */
            $lockedUnit = ProductUnit::query()
                ->with(['product'])
                ->lockForUpdate()
                ->findOrFail($lockedReturn->product_unit_id);

            if ((string) $lockedUnit->status !== ProductUnit::STATUS_RETURE) {
                throw ValidationException::withMessages([
                    'cancel_reason' => __('Unit sudah tidak berstatus Reture, pembatalan tidak dapat diproses.'),
                ]);
            }

            $restoreStatus = (string) ($lockedReturn->from_status ?: ProductUnit::STATUS_IN_STOCK);
            if (! in_array($restoreStatus, self::ALLOWED_STATUSES, true)) {
                $restoreStatus = ProductUnit::STATUS_IN_STOCK;
            }

            if ($lockedReturn->cash_flow_id) {
                $this->reverseReturnCashFlow($lockedReturn, $user, $cancelReason);
            }

            $fromStatus = (string) $lockedUnit->status;
            $lockedUnit->update(['status' => $restoreStatus]);

            $lockedReturn->update([
                'cancelled_at' => Carbon::now(),
                'cancel_user_id' => $user->id,
                'cancel_reason' => $cancelReason,
            ]);

            ProductUnitChangeLog::create([
                'product_unit_id' => $lockedUnit->id,
                'user_id' => $user->id,
                'changed_at' => Carbon::now(),
                'serial_snapshot' => (string) $lockedUnit->serial_number,
                'reason' => $cancelReason,
                'changes' => [
                    'status' => ['old' => $fromStatus, 'new' => $restoreStatus],
                    'unit_return_cancel' => [
                        'old' => 'RU-'.$lockedReturn->id,
                        'new' => __('Dibatalkan'),
                    ],
                ],
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'product_unit.return_cancel',
                'reference_type' => 'product_unit',
                'reference_id' => $lockedUnit->id,
                'description' => 'Batal retur unit '.$lockedUnit->serial_number
                    .' (RU-'.$lockedReturn->id.'). Alasan: '.$cancelReason,
            ]);

            $locationType = (string) ($lockedReturn->location_type ?: $lockedUnit->location_type);
            $locationId = (int) ($lockedReturn->location_id ?: $lockedUnit->location_id);
            if ($locationType !== '' && $locationId > 0) {
                $this->stockMutationService->recalculateStockQuantityIfExists(
                    (int) $lockedUnit->product_id,
                    $locationType,
                    $locationId
                );
            }

            return $lockedReturn->fresh(['paymentMethod', 'cashFlow', 'product', 'user', 'cancelUser']);
        });
    }

    /**
     * Terima unit pengganti (SKU sama) untuk retur yang menunggu.
     * Setelah berhasil, status retur menjadi Retur Selesai.
     */
    public function receiveReplacement(ProductUnitReturn $return, User $user, string $serialNumber): ProductUnitReturn
    {
        $serialNumber = trim($serialNumber);
        if ($serialNumber === '') {
            throw ValidationException::withMessages([
                'replacement_serial_number' => __('Nomor serial unit pengganti wajib diisi.'),
            ]);
        }

        return DB::transaction(function () use ($return, $user, $serialNumber) {
            /** @var ProductUnitReturn $lockedReturn */
            $lockedReturn = ProductUnitReturn::query()
                ->with(['product', 'unit'])
                ->lockForUpdate()
                ->findOrFail($return->id);

            if ($lockedReturn->cancelled_at) {
                throw ValidationException::withMessages([
                    'replacement_serial_number' => __('Retur sudah dibatalkan.'),
                ]);
            }

            if (! $lockedReturn->awaits_replacement || $lockedReturn->status !== ProductUnitReturn::STATUS_WAITING) {
                throw ValidationException::withMessages([
                    'replacement_serial_number' => __('Retur ini tidak menunggu unit pengganti.'),
                ]);
            }

            if ($lockedReturn->replacement_unit_id) {
                throw ValidationException::withMessages([
                    'replacement_serial_number' => __('Unit pengganti sudah pernah diinput.'),
                ]);
            }

            $exists = ProductUnit::query()
                ->where('serial_number', $serialNumber)
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages([
                    'replacement_serial_number' => __('Nomor serial sudah terpakai.'),
                ]);
            }

            /** @var ProductUnit $oldUnit */
            $oldUnit = ProductUnit::query()
                ->with('product')
                ->lockForUpdate()
                ->findOrFail($lockedReturn->product_unit_id);

            $productId = (int) ($lockedReturn->product_id ?: $oldUnit->product_id);
            $sku = $oldUnit->product?->sku ?: $lockedReturn->sku;

            $newUnit = ProductUnit::query()->create([
                'product_id' => $productId,
                'purchase_id' => $oldUnit->purchase_id,
                'purchase_detail_id' => $oldUnit->purchase_detail_id,
                'previous_purchase_id' => $oldUnit->previous_purchase_id,
                'previous_purchase_detail_id' => $oldUnit->previous_purchase_detail_id,
                'user_id' => $user->id,
                'harga_hpp' => $oldUnit->harga_hpp,
                'harga_jual' => $oldUnit->harga_jual,
                'serial_number' => $serialNumber,
                'location_type' => $lockedReturn->location_type ?: $oldUnit->location_type,
                'location_id' => $lockedReturn->location_id ?: $oldUnit->location_id,
                'status' => ProductUnit::STATUS_IN_STOCK,
                'check_status' => ProductUnit::CHECK_CHECKED,
                'checked_at' => Carbon::now(),
                'checked_by' => $user->id,
                'received_date' => Carbon::today()->toDateString(),
                'notes' => __('Pengganti retur RU-:id (serial lama :old)', [
                    'id' => $lockedReturn->id,
                    'old' => $lockedReturn->serial_number,
                ]),
            ]);

            $lockedReturn->update([
                'replacement_unit_id' => $newUnit->id,
                'replacement_serial_number' => $serialNumber,
                'replacement_received_at' => Carbon::now(),
                'replacement_received_by' => $user->id,
                'status' => ProductUnitReturn::STATUS_COMPLETED,
            ]);

            ProductUnitChangeLog::create([
                'product_unit_id' => $oldUnit->id,
                'user_id' => $user->id,
                'changed_at' => Carbon::now(),
                'serial_snapshot' => (string) $oldUnit->serial_number,
                'reason' => __('Terima unit pengganti :serial (SKU :sku)', [
                    'serial' => $serialNumber,
                    'sku' => $sku,
                ]),
                'changes' => [
                    'unit_return_replacement' => [
                        'old' => $lockedReturn->serial_number,
                        'new' => $serialNumber,
                    ],
                ],
            ]);

            ProductUnitChangeLog::create([
                'product_unit_id' => $newUnit->id,
                'user_id' => $user->id,
                'changed_at' => Carbon::now(),
                'serial_snapshot' => $serialNumber,
                'reason' => __('Unit pengganti retur RU-:id', ['id' => $lockedReturn->id]),
                'changes' => [
                    'status' => ['old' => null, 'new' => ProductUnit::STATUS_IN_STOCK],
                    'unit_return_replacement' => [
                        'old' => $lockedReturn->serial_number,
                        'new' => $serialNumber,
                    ],
                ],
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'product_unit.return_replacement',
                'reference_type' => 'product_unit',
                'reference_id' => $newUnit->id,
                'description' => 'Terima unit pengganti '.$serialNumber
                    .' untuk retur '.$lockedReturn->serial_number
                    .' (RU-'.$lockedReturn->id.', SKU '.$sku.')',
            ]);

            $locationType = (string) ($newUnit->location_type ?? '');
            $locationId = (int) ($newUnit->location_id ?? 0);
            if ($locationType !== '' && $locationId > 0) {
                $this->stockMutationService->recalculateStockQuantityIfExists(
                    $productId,
                    $locationType,
                    $locationId
                );
            }

            return $lockedReturn->fresh([
                'paymentMethod',
                'cashFlow',
                'product',
                'user',
                'replacementUnit',
                'replacementReceivedByUser',
            ]);
        });
    }

    private function reverseReturnCashFlow(ProductUnitReturn $return, User $user, string $cancelReason): void
    {
        /** @var CashFlow|null $cashFlow */
        $cashFlow = CashFlow::query()
            ->lockForUpdate()
            ->find($return->cash_flow_id);

        if (! $cashFlow || $cashFlow->cancelled_at) {
            return;
        }

        $reversalType = $cashFlow->type === CashFlow::TYPE_IN
            ? CashFlow::TYPE_OUT
            : CashFlow::TYPE_IN;

        if ($reversalType === CashFlow::TYPE_OUT && $cashFlow->payment_method_id) {
            $branchId = $cashFlow->branch_id ? (int) $cashFlow->branch_id : null;
            $warehouseId = $cashFlow->warehouse_id ? (int) $cashFlow->warehouse_id : null;
            $locationKey = $warehouseId ? 'warehouse' : 'branch';
            $locationId = $warehouseId ?: $branchId;
            if ($locationId) {
                $kas = new KasBalanceService;
                $saldo = $kas->getSaldoForLocation(
                    $locationKey,
                    (int) $locationId,
                    (int) $cashFlow->payment_method_id
                );
                if ($saldo + 0.02 < (float) $cashFlow->amount) {
                    throw ValidationException::withMessages([
                        'cancel_reason' => __('Saldo kas tidak mencukupi untuk membatalkan kas masuk retur. Saldo: :saldo', [
                            'saldo' => number_format($saldo, 0, ',', '.'),
                        ]),
                    ]);
                }
            }
        }

        $payload = [
            'branch_id' => $cashFlow->branch_id,
            'warehouse_id' => $cashFlow->warehouse_id,
            'type' => $reversalType,
            'amount' => $cashFlow->amount,
            'description' => __('Reversal batal retur unit').' RU-'.$return->id
                .' · '.$return->serial_number.' · '.$cancelReason,
            'reference_type' => CashFlow::REFERENCE_REVERSAL,
            'reference_id' => $cashFlow->id,
            'payment_method_id' => $cashFlow->payment_method_id,
            'transaction_date' => now()->toDateString(),
            'user_id' => $user->id,
        ];

        if ($reversalType === CashFlow::TYPE_OUT) {
            $payload['expense_category_id'] = ExpenseCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Pengembalian dana pembatalan transaksi',
                    'is_active' => true,
                    'affects_profit_loss' => true,
                ]
            )->id;
        } else {
            $payload['income_category_id'] = IncomeCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Koreksi pemasukan dari pembatalan transaksi',
                    'is_active' => true,
                    'affects_profit_loss' => true,
                ]
            )->id;
        }

        CashFlow::create($payload);

        $cashFlow->update([
            'cancelled_at' => now(),
            'cancel_user_id' => $user->id,
            'cancel_reason' => __('Batal retur unit').' RU-'.$return->id.': '.$cancelReason,
        ]);
    }
}
