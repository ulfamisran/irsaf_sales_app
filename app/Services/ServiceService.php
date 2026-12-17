<?php

namespace App\Services;

use App\Models\CashFlow;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Stock;
use App\Models\Warehouse;
use App\Models\StockMutation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ServiceService
{
    public function __construct(
        protected StockMutationService $stockMutationService
    ) {}

    /**
     * Create a new service.
     * Status open: hanya pelanggan & info laptop, tanpa material dan pembayaran.
     * Status release: wajib pembayaran lengkap.
     */
    public function create(
        ?int $branchId,
        ?int $customerId,
        string $laptopType,
        ?string $laptopDetail,
        ?string $damageDescription,
        float $serviceCost,
        float $servicePrice,
        string $entryDate,
        array $payments,
        ?string $description = null,
        ?int $userId = null,
        float $materialsTotalPrice = 0.0,
        string $status = 'open',
        string $locationType = 'branch',
        ?int $warehouseId = null
    ): Service {
        $isRelease = $status === 'release';

        if ($isRelease) {
            if (empty($payments)) {
                throw new InvalidArgumentException(__('Pembayaran wajib diisi untuk status Release.'));
            }
            $paymentSum = $this->sumPayments($payments);
            if ($paymentSum < 0.01) {
                throw new InvalidArgumentException(__('Pembayaran minimal Rp 0,01.'));
            }
        } else {
            $paymentSum = 0.0;
            $servicePrice = 0.0;
            $materialsTotalPrice = 0.0;
        }

        $totalPrice = $servicePrice + max(0, $materialsTotalPrice);
        if ($paymentSum > $totalPrice + 0.02) {
            throw new InvalidArgumentException(
                __('Total pembayaran (:sum) tidak boleh melebihi total service (:total).', [
                    'sum' => number_format($paymentSum, 2, ',', '.'),
                    'total' => number_format($totalPrice, 2, ',', '.'),
                ])
            );
        }

        $branch = $branchId ? Branch::find($branchId) : null;
        if ($locationType === 'branch' && ! $branch) {
            throw new InvalidArgumentException(__('Cabang tidak ditemukan.'));
        }
        if ($locationType === 'warehouse' && (! $warehouseId || ! Warehouse::find($warehouseId))) {
            throw new InvalidArgumentException(__('Gudang tidak ditemukan.'));
        }
        $targetStatus = $isRelease ? Service::STATUS_COMPLETED : Service::STATUS_OPEN;

        return DB::transaction(function () use (
            $branch,
            $branchId,
            $customerId,
            $laptopType,
            $laptopDetail,
            $damageDescription,
            $serviceCost,
            $servicePrice,
            $entryDate,
            $payments,
            $paymentSum,
            $totalPrice,
            $description,
            $userId,
            $targetStatus,
            $locationType,
            $warehouseId
        ) {
            $invoiceNumber = $this->generateInvoiceNumber();
            $isPaidOff = $paymentSum >= $totalPrice - 0.02;

            $service = Service::create([
                'invoice_number' => $invoiceNumber,
                'location_type' => $locationType,
                'branch_id' => $branchId ?: null,
                'warehouse_id' => $warehouseId ?: null,
                'user_id' => $userId ?? auth()->id(),
                'customer_id' => $customerId,
                'laptop_type' => $laptopType,
                'laptop_detail' => $laptopDetail,
                'damage_description' => $damageDescription,
                'service_cost' => $serviceCost,
                'service_price' => $servicePrice,
                'total_paid' => $paymentSum,
                'entry_date' => $entryDate,
                'exit_date' => $targetStatus === Service::STATUS_COMPLETED ? $entryDate : null,
                'pickup_status' => Service::PICKUP_BELUM,
                'payment_status' => $isPaidOff ? Service::PAYMENT_LUNAS : Service::PAYMENT_BELUM_LUNAS,
                'status' => $targetStatus,
                'description' => $description,
            ]);

            $postCash = $targetStatus === Service::STATUS_COMPLETED;
            $serviceCategory = $postCash ? IncomeCategory::resolveByCode('SERV', 'Service') : null;
            foreach ($payments as $p) {
                $amt = round(\App\Support\Rupiah::parseOrZero($p['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $cashFlowId = null;
                if ($postCash) {
                    $pm = \App\Models\PaymentMethod::find($p['payment_method_id'] ?? 0);
                    $pmLabel = $pm ? $pm->display_label : __('Payment');
                    $cashFlow = CashFlow::create([
                        'branch_id' => $branchId ?: null,
                        'warehouse_id' => $warehouseId ?: null,
                        'type' => CashFlow::TYPE_IN,
                        'amount' => $amt,
                        'description' => $this->serviceCashInDescription($service->invoice_number, $totalPrice, $pmLabel),
                        'reference_type' => CashFlow::REFERENCE_SERVICE,
                        'reference_id' => $service->id,
                        'income_category_id' => $serviceCategory->id,
                        'payment_method_id' => (int) ($p['payment_method_id'] ?? 0),
                        'transaction_date' => $entryDate,
                        'user_id' => $userId ?? auth()->id(),
                    ]);
                    $cashFlowId = $cashFlow->id;
                }
                ServicePayment::create([
                    'cash_flow_id' => $cashFlowId,
                    'service_id' => $service->id,
                    'payment_method_id' => (int) $p['payment_method_id'],
                    'amount' => $amt,
                    'notes' => $p['notes'] ?? null,
                ]);
            }

            if ($targetStatus === Service::STATUS_COMPLETED) {
                if ($service->requires_authorization) {
                    app(AuthorizationService::class)->assertSparepartsReady($service);
                }
                $this->consumeLinkedSparepartOnRelease($service, $userId, $entryDate);
            }

            return $service->fresh()->load(['payments.paymentMethod', 'branch', 'user', 'customer']);
        });
    }

    /**
     * Update service (only when status open).
     * When $markAsReleased=true: wajib lunas + barang sudah diambil, set status ke completed.
     */
    public function update(
        Service $service,
        ?int $customerId,
        string $laptopType,
        ?string $laptopDetail,
        ?string $damageDescription,
        float $serviceCost,
        float $servicePrice,
        string $entryDate,
        array $payments,
        ?string $description = null,
        ?float $materialsTotalPrice = null,
        bool $markAsReleased = false,
        bool $markPickedUp = false
    ): Service {
        if ($service->status !== Service::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Service sudah completed atau dibatalkan.'));
        }

        $authorization = app(AuthorizationService::class);
        if ($authorization->blocksMutation($service)) {
            throw new InvalidArgumentException(__('Service sedang menunggu otorisasi.'));
        }
        // Simpan data lengkap (termasuk pembayaran) boleh setelah otorisasi open.
        // Release ke completed hanya setelah otorisasi kedua.
        if ($markAsReleased) {
            $authorization->assertCanRelease($service);
            if ($service->requires_authorization) {
                $authorization->assertSparepartsReady($service);
            }
        }

        if ($markAsReleased || ! empty($payments)) {
            if (empty($payments)) {
                throw new InvalidArgumentException(__('Pembayaran wajib diisi saat ubah ke Release.'));
            }
            $paymentSum = $this->sumPayments($payments);
            if ($paymentSum < 0.01) {
                throw new InvalidArgumentException(__('Pembayaran minimal Rp 0,01.'));
            }
        } else {
            $paymentSum = 0.0;
        }
        $materialTotal = $materialsTotalPrice !== null
            ? (float) $materialsTotalPrice
            : (float) $service->materials_total_price;
        $totalPrice = $servicePrice + $materialTotal;
        if ($paymentSum > $totalPrice + 0.02) {
            throw new InvalidArgumentException(__('Total pembayaran tidak boleh melebihi total service.'));
        }
        if ($markAsReleased && $totalPrice > 0 && $paymentSum < $totalPrice - 0.02) {
            throw new InvalidArgumentException(__('Transaksi harus lunas sebelum release. Lengkapi pembayaran di form edit.'));
        }
        $willBePickedUp = $markPickedUp || $service->pickup_status === Service::PICKUP_SUDAH;
        if ($markAsReleased && ! $willBePickedUp) {
            throw new InvalidArgumentException(__('Barang service harus sudah diambil sebelum release. Tandai pengambilan di form edit.'));
        }

        $branch = $service->branch_id ? Branch::find($service->branch_id) : null;
        $isPaidOff = $paymentSum >= $totalPrice - 0.02;

        return DB::transaction(function () use (
            $service,
            $branch,
            $customerId,
            $laptopType,
            $laptopDetail,
            $damageDescription,
            $serviceCost,
            $servicePrice,
            $entryDate,
            $payments,
            $paymentSum,
            $totalPrice,
            $isPaidOff,
            $description,
            $markAsReleased,
            $markPickedUp
        ) {
            $oldPayments = ServicePayment::where('service_id', $service->id)->get();
            $oldTotal = $oldPayments->sum('amount');

            $updates = [
                'customer_id' => $customerId,
                'laptop_type' => $laptopType,
                'laptop_detail' => $laptopDetail,
                'damage_description' => $damageDescription,
                'service_cost' => $serviceCost,
                'service_price' => $servicePrice,
                'total_paid' => $paymentSum,
                'entry_date' => $entryDate,
                'payment_status' => $isPaidOff ? Service::PAYMENT_LUNAS : Service::PAYMENT_BELUM_LUNAS,
                'description' => $description,
            ];
            if ($markPickedUp) {
                $updates['pickup_status'] = Service::PICKUP_SUDAH;
            }
            if ($markAsReleased) {
                $updates['status'] = Service::STATUS_COMPLETED;
                $updates['exit_date'] = $entryDate;
            }
            $service->update($updates);

            ServicePayment::where('service_id', $service->id)->delete();
            // Hapus kas lama (jika pernah tercatat prematur); kas masuk hanya ditulis saat release.
            CashFlow::where('reference_type', CashFlow::REFERENCE_SERVICE)
                ->where('reference_id', $service->id)
                ->where('type', CashFlow::TYPE_IN)
                ->delete();

            $postCash = $markAsReleased;
            $serviceCategory = $postCash ? IncomeCategory::resolveByCode('SERV', 'Service') : null;
            foreach ($payments as $p) {
                $amt = round(\App\Support\Rupiah::parseOrZero($p['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $cashFlowId = null;
                if ($postCash) {
                    $pm = \App\Models\PaymentMethod::find($p['payment_method_id'] ?? 0);
                    $pmLabel = $pm ? $pm->display_label : __('Payment');
                    $cashFlow = CashFlow::create([
                        'branch_id' => $service->branch_id ?: null,
                        'warehouse_id' => $service->warehouse_id ?: null,
                        'type' => CashFlow::TYPE_IN,
                        'amount' => $amt,
                        'description' => $this->serviceCashInDescription($service->invoice_number, $totalPrice, $pmLabel),
                        'reference_type' => CashFlow::REFERENCE_SERVICE,
                        'reference_id' => $service->id,
                        'income_category_id' => $serviceCategory->id,
                        'payment_method_id' => (int) ($p['payment_method_id'] ?? 0),
                        'transaction_date' => $entryDate,
                        'user_id' => auth()->id(),
                    ]);
                    $cashFlowId = $cashFlow->id;
                }
                ServicePayment::create([
                    'cash_flow_id' => $cashFlowId,
                    'service_id' => $service->id,
                    'payment_method_id' => (int) $p['payment_method_id'],
                    'amount' => $amt,
                    'notes' => $p['notes'] ?? null,
                ]);
            }

            if ($markAsReleased) {
                $this->consumeLinkedSparepartOnRelease($service, auth()->id(), $entryDate);
            }

            return $service->fresh()->load(['payments.paymentMethod', 'branch', 'user', 'customer']);
        });
    }

    /**
     * Add payment (pelunasan) and optionally complete service.
     */
    public function addPayment(
        Service $service,
        array $payments,
        ?string $exitDate = null,
        bool $markCompleted = false,
        bool $markPickedUp = false,
        ?int $userId = null
    ): Service {
        if ($service->status !== Service::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Service sudah completed atau dibatalkan.'));
        }

        if (empty($payments)) {
            throw new InvalidArgumentException(__('Pembayaran wajib diisi.'));
        }

        $newSum = $this->sumPayments($payments);
        if ($newSum < 0.01) {
            throw new InvalidArgumentException(__('Nominal pembayaran minimal Rp 0,01.'));
        }

        $totalPrice = (float) $service->total_service_price;
        $currentPaid = (float) $service->total_paid;
        $totalPaid = $currentPaid + $newSum;

        if ($totalPaid > $totalPrice + 0.02) {
            throw new InvalidArgumentException(
                __('Total pembayaran tidak boleh melebihi total service.')
            );
        }

        return DB::transaction(function () use (
            $service,
            $payments,
            $newSum,
            $totalPaid,
            $totalPrice,
            $exitDate,
            $markCompleted,
            $markPickedUp,
            $userId
        ) {
            $txDate = $exitDate ?? $service->entry_date->toDateString();
            $postCash = $markCompleted;
            $serviceCategory = $postCash ? IncomeCategory::resolveByCode('SERV', 'Service') : null;
            foreach ($payments as $p) {
                $amt = round(\App\Support\Rupiah::parseOrZero($p['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $cashFlowId = null;
                if ($postCash) {
                    $pm = \App\Models\PaymentMethod::find($p['payment_method_id'] ?? 0);
                    $pmLabel = $pm ? $pm->display_label : __('Payment');
                    $cashFlow = CashFlow::create([
                        'branch_id' => $service->branch_id ?: null,
                        'warehouse_id' => $service->warehouse_id ?: null,
                        'type' => CashFlow::TYPE_IN,
                        'amount' => $amt,
                        'description' => $this->serviceCashInDescription($service->invoice_number, $totalPrice, $pmLabel),
                        'reference_type' => CashFlow::REFERENCE_SERVICE,
                        'reference_id' => $service->id,
                        'income_category_id' => $serviceCategory->id,
                        'payment_method_id' => (int) ($p['payment_method_id'] ?? 0),
                        'transaction_date' => $txDate,
                        'user_id' => $userId ?? auth()->id(),
                    ]);
                    $cashFlowId = $cashFlow->id;
                }
                ServicePayment::create([
                    'cash_flow_id' => $cashFlowId,
                    'service_id' => $service->id,
                    'payment_method_id' => (int) $p['payment_method_id'],
                    'amount' => $amt,
                    'notes' => $p['notes'] ?? null,
                ]);
            }

            $updates = [
                'total_paid' => $totalPaid,
                'payment_status' => $totalPaid >= $totalPrice - 0.02 ? Service::PAYMENT_LUNAS : Service::PAYMENT_BELUM_LUNAS,
            ];
            if ($exitDate) {
                $updates['exit_date'] = $exitDate;
            }
            if ($markCompleted) {
                $updates['status'] = Service::STATUS_COMPLETED;
            }
            if ($markPickedUp) {
                $updates['pickup_status'] = Service::PICKUP_SUDAH;
            }

            $service->update($updates);

            if ($markCompleted) {
                $this->postDeferredServiceCashIns($service->fresh(), $txDate, $userId);
                $this->consumeLinkedSparepartOnRelease($service, $userId, $txDate);
            }

            return $service->fresh()->load(['payments.paymentMethod', 'branch', 'user', 'customer']);
        });
    }

    /**
     * Mark service as completed and/or picked up.
     */
    public function complete(
        Service $service,
        ?string $exitDate = null,
        bool $markPickedUp = false
    ): Service {
        if ($service->status !== Service::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Service sudah completed atau dibatalkan.'));
        }

        $authorization = app(AuthorizationService::class);
        $authorization->assertCanRelease($service);
        if ($service->requires_authorization) {
            $authorization->assertSparepartsReady($service);
        }

        $updates = [
            'status' => Service::STATUS_COMPLETED,
            'exit_date' => $exitDate ?? now()->toDateString(),
        ];
        if ($markPickedUp) {
            $updates['pickup_status'] = Service::PICKUP_SUDAH;
        }

        return DB::transaction(function () use ($service, $updates) {
            $service->update($updates);
            $fresh = $service->fresh()->load(['payments', 'serviceMaterials', 'sparePartServicePurchases']);
            $fresh->update([
                'payment_status' => $fresh->isPaidOff() ? Service::PAYMENT_LUNAS : Service::PAYMENT_BELUM_LUNAS,
            ]);
            $this->postDeferredServiceCashIns($fresh->fresh(), $updates['exit_date'], auth()->id());
            $this->consumeLinkedSparepartOnRelease($service, auth()->id(), $updates['exit_date']);

            return $service->fresh()->load(['payments.paymentMethod', 'branch', 'user', 'customer']);
        });
    }

    /**
     * Mark as picked up.
     */
    public function markPickedUp(Service $service): Service
    {
        $service->update(['pickup_status' => Service::PICKUP_SUDAH]);
        return $service->fresh();
    }

    /**
     * Cancel service.
     */
    public function cancel(Service $service, int $userId, string $reason): Service
    {
        if (! in_array($service->status, [Service::STATUS_OPEN, Service::STATUS_COMPLETED], true)) {
            throw new InvalidArgumentException(__('Hanya service open atau selesai yang bisa dibatalkan.'));
        }

        return DB::transaction(function () use ($service, $userId, $reason) {
            $wasReleased = $service->status === Service::STATUS_COMPLETED;

            // Cancel OPEN: jangan catat kas. Hapus kas masuk prematur (jika ada) tanpa reversal.
            if (! $wasReleased) {
                $orphanIns = CashFlow::where('reference_type', CashFlow::REFERENCE_SERVICE)
                    ->where('reference_id', $service->id)
                    ->where('type', CashFlow::TYPE_IN)
                    ->pluck('id');
                if ($orphanIns->isNotEmpty()) {
                    ServicePayment::where('service_id', $service->id)
                        ->whereIn('cash_flow_id', $orphanIns)
                        ->update(['cash_flow_id' => null]);
                    CashFlow::whereIn('id', $orphanIns)->delete();
                }
            } else {
                $refundDate = now()->toDateString();
                $reversalCategory = ExpenseCategory::firstOrCreate(
                    ['code' => 'REVERSAL'],
                    [
                        'name' => 'Reversal',
                        'description' => 'Pengembalian dana pembatalan transaksi',
                        'is_active' => true,
                    ]
                );

                // Hanya reverse CashFlow IN yang benar-benar sudah tercatat (saat release).
                $refundSources = CashFlow::where('reference_type', CashFlow::REFERENCE_SERVICE)
                    ->where('reference_id', $service->id)
                    ->where('type', CashFlow::TYPE_IN)
                    ->get();

                foreach ($refundSources as $cf) {
                    $amt = (float) $cf->amount;
                    if ($amt <= 0) {
                        continue;
                    }
                    $pmLabel = $cf->paymentMethod?->display_label ?? __('Payment');
                    CashFlow::create([
                        'branch_id' => $service->branch_id ?: null,
                        'warehouse_id' => $service->warehouse_id ?: null,
                        'type' => CashFlow::TYPE_OUT,
                        'amount' => $amt,
                        'description' => __('Pengembalian dana pembatalan service') . ' ' . $service->invoice_number . ' - ' . $pmLabel,
                        'reference_type' => CashFlow::REFERENCE_SERVICE,
                        'reference_id' => $service->id,
                        'expense_category_id' => $reversalCategory->id,
                        'payment_method_id' => $cf->payment_method_id,
                        'transaction_date' => $refundDate,
                        'user_id' => $userId ?? auth()->id(),
                    ]);
                }

                // Retur material hanya jika ada kas keluar material yang sudah tercatat.
                $materialOuts = CashFlow::where('reference_type', CashFlow::REFERENCE_SERVICE)
                    ->where('reference_id', $service->id)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->whereNotNull('expense_category_id')
                    ->where('expense_category_id', '!=', $reversalCategory->id)
                    ->get();

                if ($materialOuts->isNotEmpty()) {
                    $returPembelianCategory = IncomeCategory::firstOrCreate(
                        ['code' => 'RTR'],
                        [
                            'name' => 'Retur Pembelian',
                            'description' => 'Pengembalian dana dari pembatalan/retur pembelian',
                            'is_active' => true,
                        ]
                    );
                    foreach ($materialOuts as $cf) {
                        $amt = (float) $cf->amount;
                        if ($amt <= 0) {
                            continue;
                        }
                        CashFlow::create([
                            'branch_id' => $service->branch_id ?: null,
                            'warehouse_id' => $service->warehouse_id ?: null,
                            'type' => CashFlow::TYPE_IN,
                            'amount' => $amt,
                            'description' => __('Pembatalan Service') . ' - ' . __('Retur Pembelian material') . ' ' . $service->invoice_number,
                            'reference_type' => CashFlow::REFERENCE_SERVICE,
                            'reference_id' => $service->id,
                            'income_category_id' => $returPembelianCategory->id,
                            'payment_method_id' => $cf->payment_method_id,
                            'transaction_date' => $refundDate,
                            'user_id' => $userId ?? auth()->id(),
                        ]);
                    }
                }
            }

            $service->update([
                'status' => Service::STATUS_CANCEL,
                'cancel_date' => now()->toDateString(),
                'cancel_user_id' => $userId,
                'cancel_reason' => $reason,
            ]);

            return $service->fresh();
        });
    }

    /**
     * Post kas masuk untuk pembayaran service yang belum punya CashFlow (disimpan saat OPEN).
     */
    private function postDeferredServiceCashIns(Service $service, string $transactionDate, ?int $userId = null): void
    {
        $pending = ServicePayment::with('paymentMethod')
            ->where('service_id', $service->id)
            ->whereNull('cash_flow_id')
            ->get();
        if ($pending->isEmpty()) {
            return;
        }

        $totalPrice = (float) $service->total_service_price;
        $serviceCategory = IncomeCategory::resolveByCode('SERV', 'Service');
        foreach ($pending as $sp) {
            $amt = (float) $sp->amount;
            if ($amt <= 0) {
                continue;
            }
            $pmLabel = $sp->paymentMethod?->display_label ?? __('Payment');
            $cashFlow = CashFlow::create([
                'branch_id' => $service->branch_id ?: null,
                'warehouse_id' => $service->warehouse_id ?: null,
                'type' => CashFlow::TYPE_IN,
                'amount' => $amt,
                'description' => $this->serviceCashInDescription($service->invoice_number, $totalPrice, $pmLabel),
                'reference_type' => CashFlow::REFERENCE_SERVICE,
                'reference_id' => $service->id,
                'income_category_id' => $serviceCategory->id,
                'payment_method_id' => (int) $sp->payment_method_id,
                'transaction_date' => $transactionDate,
                'user_id' => $userId ?? auth()->id(),
            ]);
            $sp->update(['cash_flow_id' => $cashFlow->id]);
        }
    }

    private function sumPayments(array $payments): float
    {
        $sum = 0.0;
        foreach ($payments as $p) {
            $amt = \App\Support\Rupiah::parseOrZero($p['amount'] ?? 0);
            if ($amt > 0) {
                $sum += $amt;
            }
        }
        return round($sum, 2);
    }

    /**
     * Deskripsi kas masuk service: menyertakan total transaksi (tagihan) dan metode pembayaran.
     * Nominal baris kas = jumlah per metode (amount pada CashFlow).
     */
    private function serviceCashInDescription(string $invoiceNumber, float $totalTransaksi, string $paymentMethodLabel): string
    {
        return __('Service') . ' ' . $invoiceNumber
            . ' — ' . __('Total transaksi') . ' Rp ' . number_format($totalTransaksi, 0, ',', '.')
            . ' — ' . $paymentMethodLabel;
    }

    /**
     * Saat service release/completed: konsumsi sparepart dari pembelian terhubung.
     * Efek: stok berkurang + tercatat mutasi stok OUT.
     */
    private function consumeLinkedSparepartOnRelease(Service $service, ?int $userId = null, ?string $mutationDate = null): void
    {
        $alreadyConsumed = StockMutation::where('invoice_number', $service->invoice_number)
            ->where('notes', 'like', 'OUT Service Sparepart (SERVICE)%')
            ->exists();
        if ($alreadyConsumed) {
            return;
        }

        $purchases = Purchase::with(['details.product'])
            ->where('service_id', $service->id)
            ->where('jenis_pembelian', Purchase::JENIS_PEMBELIAN_SPAREPART_SERVICE)
            ->where('status', '!=', Purchase::STATUS_CANCELLED)
            ->get();

        if ($purchases->isEmpty()) {
            return;
        }

        $date = $mutationDate ?: now()->toDateString();
        $consumedByProduct = [];

        foreach ($purchases as $purchase) {
            [$locationType, $locationId] = $this->purchaseStockLocation($purchase);
            foreach ($purchase->details as $detail) {
                $productId = (int) $detail->product_id;
                $qty = (int) $detail->quantity;
                if ($productId <= 0 || $qty <= 0) {
                    continue;
                }
                $key = $locationType.'|'.$locationId.'|'.$productId;
                if (! isset($consumedByProduct[$key])) {
                    $consumedByProduct[$key] = [
                        'product_id' => $productId,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                        'qty' => 0,
                        'purchase_invoice_numbers' => [],
                    ];
                }
                $consumedByProduct[$key]['qty'] += $qty;
                $consumedByProduct[$key]['purchase_invoice_numbers'][$purchase->invoice_number] = true;
            }
        }

        foreach ($consumedByProduct as $payload) {
            $qty = (int) ($payload['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $product = Product::find((int) $payload['product_id']);
            if (! $product) {
                continue;
            }

            $locationType = (string) $payload['location_type'];
            $locationId = (int) $payload['location_id'];

            $this->stockMutationService->reduceStock(
                $product,
                $locationType,
                $locationId,
                $qty
            );

            $refInvoices = implode(', ', array_keys($payload['purchase_invoice_numbers'] ?? []));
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
                'mutation_date' => $date,
                'notes' => 'OUT Service Sparepart (SERVICE) - Ref: ' . $refInvoices,
                'serial_numbers' => null,
                'user_id' => $userId ?? auth()->id(),
            ]);
        }
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function purchaseStockLocation(Purchase $purchase): array
    {
        $locationType = (string) ($purchase->location_type ?: '');
        if ($locationType === Stock::LOCATION_WAREHOUSE || ($locationType === '' && $purchase->warehouse_id)) {
            $locationId = (int) $purchase->warehouse_id;
            if ($locationId > 0) {
                return [Stock::LOCATION_WAREHOUSE, $locationId];
            }
        }

        $locationId = (int) $purchase->branch_id;
        if ($locationId > 0) {
            return [Stock::LOCATION_BRANCH, $locationId];
        }

        throw new InvalidArgumentException(__('Lokasi stok pembelian sparepart tidak valid.'));
    }

    private function generateInvoiceNumber(): string
    {
        $prefix = 'SRV-' . date('Ymd') . '-';
        $last = Service::where('invoice_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->first();
        $seq = $last ? (int) substr($last->invoice_number, -4) + 1 : 1;
        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
