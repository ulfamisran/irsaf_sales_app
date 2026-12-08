<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashFlow;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchasePayment;
use App\Models\Service;
use App\Models\Stock;
use App\Models\StockMutation;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class PurchaseService
{
    public function __construct(
        protected StockMutationService $stockMutationService
    ) {}

    /**
     * Create a purchase with details and optional initial payments.
     * Adds stock to the selected location and creates CashFlow OUT for each payment.
     *
     * @param  array<int, array{product_id: int, quantity: int, unit_price: float, serial_numbers?: array<int,string>}>  $items
     * @param  array<int, array{payment_method_id: int, amount: float, notes?: string|null}>  $payments
     */
    public function createPurchase(
        int $distributorId,
        string $locationType,
        int $locationId,
        array $items,
        string $purchaseDate,
        ?string $description = null,
        ?string $termin = null,
        ?string $dueDate = null,
        ?int $userId = null,
        array $payments = [],
        ?string $invoiceNumber = null,
        bool $allowSoldSerialReuse = false,
        string $jenisPembelian = Purchase::JENIS_PEMBELIAN_UNIT,
        ?int $serviceId = null,
        bool $deferCommit = false
    ): Purchase {
        $userId = $userId ?? auth()->id();
        $this->validateLocation($locationType, $locationId);

        $allowedJenis = [
            Purchase::JENIS_PEMBELIAN_UNIT,
            Purchase::JENIS_DISTRIBUSI_UNIT,
            Purchase::JENIS_PEMBELIAN_SPAREPART_SERVICE,
            Purchase::JENIS_PEMBELIAN_SPAREPART_SERVICE_LAPTOP_TOKO,
        ];
        if (! in_array($jenisPembelian, $allowedJenis, true)) {
            $jenisPembelian = Purchase::JENIS_PEMBELIAN_UNIT;
        }

        if ($jenisPembelian === Purchase::JENIS_PEMBELIAN_SPAREPART_SERVICE) {
            if (! $serviceId) {
                throw new InvalidArgumentException(__('Pilih nomor invoice service sebagai referensi.'));
            }
            $service = Service::find($serviceId);
            if (! $service || $service->status !== Service::STATUS_OPEN) {
                throw new InvalidArgumentException(__('Invoice service tidak valid atau sudah tidak berstatus open.'));
            }
            $this->assertSparepartServiceMatchesLocation($service, $locationType, $locationId);
            app(AuthorizationService::class)->assertFollowUp($service);
        } else {
            $serviceId = null;
        }

        if (empty($items)) {
            throw new InvalidArgumentException(__('Pembelian harus memiliki minimal satu barang.'));
        }

        $totalPaid = $this->sumPayments($payments);
        [$details, $total] = $this->buildDetails($items);

        if ($totalPaid > $total + 0.02) {
            throw new InvalidArgumentException(
                __('Total pembayaran tidak boleh melebihi total pembelian.')
            );
        }

        $warehouseId = $locationType === Stock::LOCATION_WAREHOUSE ? $locationId : null;
        $branchId = $locationType === Stock::LOCATION_BRANCH ? $locationId : null;

        return DB::transaction(function () use (
            $distributorId,
            $locationType,
            $locationId,
            $warehouseId,
            $branchId,
            $details,
            $total,
            $totalPaid,
            $purchaseDate,
            $description,
            $termin,
            $dueDate,
            $userId,
            $payments,
            $invoiceNumber,
            $allowSoldSerialReuse,
            $jenisPembelian,
            $serviceId,
            $deferCommit
        ) {
            $invoiceNumber = ! empty(trim((string) $invoiceNumber))
                ? trim($invoiceNumber)
                : $this->generateInvoiceNumber();
            $purchase = Purchase::create([
                'invoice_number' => $invoiceNumber,
                'jenis_pembelian' => $jenisPembelian,
                'distributor_id' => $distributorId,
                'location_type' => $locationType,
                'warehouse_id' => $warehouseId,
                'branch_id' => $branchId,
                'service_id' => $serviceId,
                'purchase_date' => $purchaseDate,
                'total' => $total,
                'total_paid' => $totalPaid,
                'description' => $description,
                'termin' => $termin,
                'due_date' => $dueDate ?: null,
                'user_id' => $userId,
                'status' => $deferCommit ? Purchase::STATUS_OPEN : Purchase::STATUS_ACTIVE,
                'requires_authorization' => $deferCommit,
            ]);

            $this->persistPurchaseLineItems(
                $purchase,
                $details,
                $locationType,
                $locationId,
                $purchaseDate,
                (int) $userId,
                $allowSoldSerialReuse,
                $deferCommit
            );

            foreach ($payments as $p) {
                $amt = round((float) ($p['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $this->recordPurchasePayment($purchase, (int) $p['payment_method_id'], $amt, $purchaseDate, $userId, $p['notes'] ?? null, ! $deferCommit);
            }

            return $purchase->fresh()->load(['details.product', 'payments.paymentMethod', 'distributor', 'service']);
        });
    }

    /**
     * Update purchase line items and totals after reversing prior stock effects.
     * Allowed only when there are no recorded payments and the purchase is not distribution-linked.
     *
     * @param  array<int, array{product_id: int, quantity: int, unit_price: float, serial_numbers?: array<int,string>}>  $items
     */
    public function updatePurchase(
        Purchase $purchase,
        int $distributorId,
        array $items,
        string $purchaseDate,
        ?string $description,
        ?string $termin,
        ?string $dueDate,
        ?int $userId,
        ?string $invoiceNumber,
        bool $allowSoldSerialReuse
    ): Purchase {
        $userId = $userId ?? (int) auth()->id();

        if ($purchase->isCancelled()) {
            throw new InvalidArgumentException(__('Pembelian yang dibatalkan tidak dapat diubah.'));
        }
        if ((float) $purchase->total_paid > 0.02) {
            throw new InvalidArgumentException(__('Pembelian yang sudah ada pembayaran tidak dapat diubah.'));
        }
        if ($purchase->isDistribusiUnit()) {
            throw new InvalidArgumentException(__('Pembelian distribusi tidak dapat diedit di sini.'));
        }
        if ($purchase->stock_mutation_id) {
            throw new InvalidArgumentException(__('Pembelian terhubung mutasi stok tidak dapat diedit di sini.'));
        }

        $locationType = $purchase->warehouse_id ? Stock::LOCATION_WAREHOUSE : Stock::LOCATION_BRANCH;
        $locationId = (int) ($purchase->warehouse_id ?? $purchase->branch_id);
        $this->validateLocation($locationType, $locationId);

        if (empty($items)) {
            throw new InvalidArgumentException(__('Pembelian harus memiliki minimal satu barang.'));
        }

        $jenisPembelian = (string) $purchase->jenis_pembelian;
        $serviceId = $purchase->service_id;

        if ($jenisPembelian === Purchase::JENIS_PEMBELIAN_SPAREPART_SERVICE) {
            if (! $serviceId) {
                throw new InvalidArgumentException(__('Pilih nomor invoice service sebagai referensi.'));
            }
            $service = Service::find($serviceId);
            if (! $service || $service->status !== Service::STATUS_OPEN) {
                throw new InvalidArgumentException(__('Invoice service tidak valid atau sudah tidak berstatus open.'));
            }
            $this->assertSparepartServiceMatchesLocation($service, $locationType, $locationId);
        }

        [$details, $total] = $this->buildDetails($items);

        return DB::transaction(function () use (
            $purchase,
            $distributorId,
            $details,
            $total,
            $purchaseDate,
            $description,
            $termin,
            $dueDate,
            $userId,
            $invoiceNumber,
            $allowSoldSerialReuse,
            $locationType,
            $locationId
        ) {
            $oldInvoice = (string) $purchase->invoice_number;

            $purchase->load('details.product');
            $this->revertPurchaseStockFromCurrentDetails($purchase, $locationType, $locationId);
            $this->deleteSparepartInMutationsForPurchaseInvoice($oldInvoice);

            PurchaseDetail::where('purchase_id', $purchase->id)->delete();
            $purchase->unsetRelation('details');

            $newInvoice = ! empty(trim((string) $invoiceNumber))
                ? trim((string) $invoiceNumber)
                : $oldInvoice;

            if ($newInvoice !== $oldInvoice && Purchase::where('invoice_number', $newInvoice)->whereKeyNot($purchase->id)->exists()) {
                throw new InvalidArgumentException(__('Nomor invoice sudah dipakai pembelian lain.'));
            }

            $purchase->update([
                'invoice_number' => $newInvoice,
                'distributor_id' => $distributorId,
                'purchase_date' => $purchaseDate,
                'total' => $total,
                'description' => $description,
                'termin' => $termin,
                'due_date' => $dueDate ?: null,
            ]);
            $purchase = $purchase->fresh();

            $this->persistPurchaseLineItems(
                $purchase,
                $details,
                $locationType,
                $locationId,
                $purchaseDate,
                $userId,
                $allowSoldSerialReuse
            );

            return $purchase->fresh()->load(['details.product', 'payments.paymentMethod', 'distributor', 'service']);
        });
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int, unit_price: float, subtotal: float, serial_numbers: array<int, string>}>  $details
     */
    private function persistPurchaseLineItems(
        Purchase $purchase,
        array $details,
        string $locationType,
        int $locationId,
        string $purchaseDate,
        int $userId,
        bool $allowSoldSerialReuse,
        bool $deferStock = false
    ): void {
        foreach ($details as $detail) {
            $product = Product::with('category')->findOrFail($detail['product_id']);
            $product->update(['is_active' => true]);
            $serialNumbers = $detail['serial_numbers'] ?? [];
            // Kategori non-serial: stok berbasis qty; serial tidak dipakai/disimpan.
            if (! ($product->category?->requires_serial ?? true)) {
                $serialNumbers = [];
            }
            $unitPrice = round((float) ($detail['unit_price'] ?? 0), 2);
            $sellingPrice = round((float) ($product->selling_price ?? 0), 2);

            // Pembelian Unit: stok menunggu Cek Pembelian Barang.
            // Sparepart/distribusi: langsung stok (qty_baik = quantity).
            $requireReceivingCheck = $deferStock
                || $purchase->jenis_pembelian === Purchase::JENIS_PEMBELIAN_UNIT
                || $purchase->jenis_pembelian === null
                || $purchase->jenis_pembelian === '';

            $purchaseDetail = PurchaseDetail::create([
                'purchase_id' => $purchase->id,
                'product_id' => $detail['product_id'],
                'quantity' => $detail['quantity'],
                'qty_baik' => $requireReceivingCheck ? 0 : (int) $detail['quantity'],
                'qty_reture' => 0,
                'qty_pending' => 0,
                'unit_price' => $detail['unit_price'],
                'subtotal' => $detail['subtotal'],
                'serial_numbers' => ! empty($serialNumbers) ? implode("\n", $serialNumbers) : null,
            ]);

            $this->stockMutationService->addStock(
                $product,
                $locationType,
                $locationId,
                $detail['quantity'],
                $userId,
                ! empty($serialNumbers) ? $serialNumbers : null,
                $purchaseDate,
                $unitPrice,
                $sellingPrice,
                $allowSoldSerialReuse,
                (int) $purchase->id,
                (int) $purchaseDetail->id,
                $requireReceivingCheck
            );

            if ($purchase->isSparepartService() && ! $deferStock) {
                StockMutation::create([
                    'invoice_number' => $purchase->invoice_number,
                    'product_id' => $product->id,
                    'from_location_type' => $locationType,
                    'from_location_id' => $locationId,
                    'to_location_type' => $locationType,
                    'to_location_id' => $locationId,
                    'quantity' => (int) $detail['quantity'],
                    'biaya_distribusi_per_unit' => 0,
                    'distribution_payment_method_id' => null,
                    'mutation_date' => $purchaseDate,
                    'notes' => 'IN Pembelian Sparepart User (SERVICE) - '.$purchase->invoice_number,
                    'serial_numbers' => ! empty($serialNumbers) ? implode("\n", $serialNumbers) : null,
                    'user_id' => $userId,
                ]);
            }
        }
    }

    private function revertPurchaseStockFromCurrentDetails(Purchase $purchase, string $locationType, int $locationId): void
    {
        foreach ($purchase->details as $detail) {
            $product = $detail->product;
            if (! $product) {
                continue;
            }
            $serialNumbers = $detail->serial_numbers
                ? array_filter(array_map('trim', explode("\n", $detail->serial_numbers)))
                : [];

            if (! empty($serialNumbers)) {
                $units = ProductUnit::where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->whereIn('serial_number', $serialNumbers)
                    ->whereIn('status', [ProductUnit::STATUS_IN_STOCK, ProductUnit::STATUS_KEEP])
                    ->get();

                ProductUnit::whereIn('id', $units->pluck('id'))->update([
                    'status' => ProductUnit::STATUS_NOT_IN_STOCK,
                ]);

                $this->stockMutationService->recalculateStockQuantityIfExists($product->id, $locationType, $locationId);
            } else {
                $stock = Stock::firstOrCreate(
                    [
                        'product_id' => $product->id,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                    ],
                    ['quantity' => 0]
                );
                $qty = min((int) $detail->quantity, (int) $stock->quantity);
                if ($qty > 0) {
                    $stock->decrement('quantity', $qty);
                }
            }

            $product->update(['is_active' => false]);
        }
    }

    private function deleteSparepartInMutationsForPurchaseInvoice(string $invoiceNumber): void
    {
        StockMutation::query()
            ->where('invoice_number', $invoiceNumber)
            ->where('notes', 'like', 'IN Pembelian Sparepart User (SERVICE)%')
            ->delete();
    }

    /**
     * Add a partial payment to an existing purchase.
     */
    public function addPayment(
        Purchase $purchase,
        int $paymentMethodId,
        float $amount,
        string $paymentDate,
        ?int $userId = null,
        ?string $notes = null
    ): PurchasePayment {
        $userId = $userId ?? auth()->id();
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException(__('Nominal pembayaran harus lebih dari 0.'));
        }

        $total = (float) $purchase->total;
        $totalPaid = (float) $purchase->total_paid;
        $remaining = $total - $totalPaid;
        if ($amount > $remaining + 0.02) {
            throw new InvalidArgumentException(
                __('Pembayaran tidak boleh melebihi sisa hutang: Rp :sisa', [
                    'sisa' => number_format($remaining, 0, ',', '.'),
                ])
            );
        }

        return DB::transaction(function () use ($purchase, $paymentMethodId, $amount, $paymentDate, $userId, $notes) {
            $payment = PurchasePayment::create([
                'purchase_id' => $purchase->id,
                'payment_method_id' => $paymentMethodId,
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'notes' => $notes,
                'user_id' => $userId,
            ]);

            $purchase->increment('total_paid', $amount);

            $this->createCashFlowForPayment($purchase, $payment, $userId);

            return $payment->load('paymentMethod');
        });
    }

    private function recordPurchasePayment(
        Purchase $purchase,
        int $paymentMethodId,
        float $amount,
        string $paymentDate,
        ?int $userId,
        ?string $notes,
        bool $postCash = true
    ): PurchasePayment {
        $payment = PurchasePayment::create([
            'purchase_id' => $purchase->id,
            'payment_method_id' => $paymentMethodId,
            'amount' => $amount,
            'payment_date' => $paymentDate,
            'notes' => $notes,
            'user_id' => $userId,
        ]);

        if ($postCash) {
            $this->createCashFlowForPayment($purchase, $payment, $userId);
        }

        return $payment;
    }

    /**
     * Cancel a purchase: mark units as not_in_stock, deactivate products, refund payments via Cash In.
     */
    public function releasePurchase(Purchase $purchase, ?int $userId = null): Purchase
    {
        if ($purchase->status !== Purchase::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Pembelian ini sudah diproses.'));
        }

        $userId = $userId ?? auth()->id();
        $locationType = $purchase->warehouse_id ? Stock::LOCATION_WAREHOUSE : Stock::LOCATION_BRANCH;
        $locationId = (int) ($purchase->warehouse_id ?? $purchase->branch_id);

        return DB::transaction(function () use ($purchase, $userId, $locationType, $locationId) {
            $purchase->load(['details.product.category', 'payments']);
            foreach ($purchase->payments as $payment) {
                if ($payment->cash_flow_id) {
                    continue;
                }
                $this->createCashFlowForPayment($purchase, $payment, $userId);
            }

            $isSparepart = $purchase->isSparepartService() || $purchase->isSparepartServiceLaptopToko();
            if ($isSparepart) {
                foreach ($purchase->details as $detail) {
                    $product = $detail->product;
                    if (! $product) {
                        continue;
                    }
                    $serials = $detail->serial_numbers
                        ? array_values(array_filter(array_map('trim', explode("\n", (string) $detail->serial_numbers))))
                        : [];
                    if ($serials !== []) {
                        ProductUnit::query()
                            ->where('purchase_id', $purchase->id)
                            ->where('product_id', $product->id)
                            ->whereIn('serial_number', $serials)
                            ->where('status', ProductUnit::STATUS_NOT_IN_STOCK)
                            ->update([
                                'status' => ProductUnit::STATUS_IN_STOCK,
                                'check_status' => ProductUnit::CHECK_CHECKED,
                            ]);
                        $this->stockMutationService->recalculateStockQuantityIfExists($product->id, $locationType, $locationId);
                    } else {
                        $stock = Stock::firstOrCreate(
                            [
                                'product_id' => $product->id,
                                'location_type' => $locationType,
                                'location_id' => $locationId,
                            ],
                            ['quantity' => 0]
                        );
                        $stock->increment('quantity', (int) $detail->quantity);
                    }

                    $detail->update(['qty_baik' => (int) $detail->quantity]);
                    StockMutation::create([
                        'invoice_number' => $purchase->invoice_number,
                        'product_id' => $product->id,
                        'from_location_type' => $locationType,
                        'from_location_id' => $locationId,
                        'to_location_type' => $locationType,
                        'to_location_id' => $locationId,
                        'quantity' => (int) $detail->quantity,
                        'biaya_distribusi_per_unit' => 0,
                        'mutation_date' => $purchase->purchase_date?->toDateString() ?? now()->toDateString(),
                        'notes' => 'IN '.$purchase->jenis_pembelian.' - '.$purchase->invoice_number,
                        'serial_numbers' => $serials !== [] ? implode("\n", $serials) : null,
                        'user_id' => $userId,
                    ]);
                }
            }

            $purchase->update(['status' => Purchase::STATUS_ACTIVE]);

            return $purchase->fresh();
        });
    }

    public function cancelPurchase(Purchase $purchase, ?int $userId = null, ?string $reason = null): void
    {
        $userId = $userId ?? auth()->id();

        if ($purchase->status === Purchase::STATUS_CANCELLED) {
            throw new InvalidArgumentException(__('Pembelian ini sudah dibatalkan.'));
        }

        $locationType = $purchase->warehouse_id ? Stock::LOCATION_WAREHOUSE : Stock::LOCATION_BRANCH;
        $locationId = (int) ($purchase->warehouse_id ?? $purchase->branch_id);

        DB::transaction(function () use ($purchase, $locationType, $locationId, $userId, $reason) {
            $purchase->load(['details.product', 'payments.paymentMethod']);
            $wasOpen = $purchase->status === Purchase::STATUS_OPEN;

            if (! $wasOpen) {
            foreach ($purchase->details as $detail) {
                $product = $detail->product;
                $serialNumbers = $detail->serial_numbers
                    ? array_filter(array_map('trim', explode("\n", $detail->serial_numbers)))
                    : [];

                if (! empty($serialNumbers)) {
                    $units = ProductUnit::where('product_id', $product->id)
                        ->where('location_type', $locationType)
                        ->where('location_id', $locationId)
                        ->whereIn('serial_number', $serialNumbers)
                        ->whereIn('status', [ProductUnit::STATUS_IN_STOCK, ProductUnit::STATUS_KEEP])
                        ->get();

                    ProductUnit::whereIn('id', $units->pluck('id'))->update([
                        'status' => ProductUnit::STATUS_NOT_IN_STOCK,
                    ]);

                    $this->stockMutationService->recalculateStockQuantityIfExists($product->id, $locationType, $locationId);
                } else {
                    $stock = Stock::firstOrCreate(
                        [
                            'product_id' => $product->id,
                            'location_type' => $locationType,
                            'location_id' => $locationId,
                        ],
                        ['quantity' => 0]
                    );
                    $qty = min($detail->quantity, $stock->quantity);
                    if ($qty > 0) {
                        $stock->decrement('quantity', $qty);
                    }
                }

                $product->update(['is_active' => false]);
            }
            }

            // Cancel OPEN: kas keluar belum tercatat → jangan buat retur kas.
            // Cancel setelah aktif/release: reverse hanya payment yang punya CashFlow.
            if (! $wasOpen) {
                $incomeCategory = IncomeCategory::firstOrCreate(
                    ['code' => 'RTR'],
                    [
                        'name' => 'Retur Pembelian',
                        'description' => 'Pengembalian dana dari pembatalan/retur pembelian',
                        'is_active' => true,
                    ]
                );

                foreach ($purchase->payments as $payment) {
                    if (! $payment->cash_flow_id) {
                        continue;
                    }
                    $pmLabel = $payment->paymentMethod?->display_label ?? __('Pembayaran');
                    CashFlow::create([
                        'branch_id' => $purchase->branch_id,
                        'warehouse_id' => $purchase->warehouse_id,
                        'type' => CashFlow::TYPE_IN,
                        'amount' => $payment->amount,
                        'description' => __('Retur Pembelian') . ' ' . $purchase->invoice_number . ' - ' . $pmLabel,
                        'reference_type' => CashFlow::REFERENCE_PURCHASE_RETURN,
                        'reference_id' => $purchase->id,
                        'income_category_id' => $incomeCategory->id,
                        'payment_method_id' => $payment->payment_method_id,
                        'transaction_date' => $payment->payment_date,
                        'user_id' => $userId,
                    ]);
                }
            }

            $purchase->update([
                'status' => Purchase::STATUS_CANCELLED,
                'cancel_user_id' => $userId,
                'cancel_reason' => $reason,
            ]);

            $this->restoreSerialsFromCancelledPurchase($purchase);
        });
    }

    /**
     * Unit yang ikut pindah ke pembelian ini dikembalikan ke pembelian lain
     * yang masih mencantumkan serial yang sama dan masih menunggu cek.
     * Tanpa pembelian tujuan, unit yang masih di stok dikeluarkan dari stok
     * supaya pembelian berikutnya bisa memakai serial itu lagi.
     */
    public function restoreSerialsFromCancelledPurchase(Purchase $purchase): void
    {
        $units = ProductUnit::query()
            ->where('purchase_id', $purchase->id)
            ->get();

        DB::transaction(function () use ($units, $purchase) {
            $this->restoreCancelledPurchaseUnits($purchase, $units);
        });
    }

    private function restoreCancelledPurchaseUnits(Purchase $purchase, $units): void
    {
        foreach ($units as $unit) {
            $detail = $this->previousDetailForUnit($unit, (int) $purchase->id)
                ?? $this->survivingDetailForSerial((string) $unit->serial_number, (int) $purchase->id);
            if ($detail) {
                $this->reattachUnitToPurchaseDetail($unit, $detail);
                continue;
            }

            if (! in_array($unit->status, [ProductUnit::STATUS_IN_STOCK, ProductUnit::STATUS_KEEP], true)) {
                continue;
            }

            $productId = (int) $unit->product_id;
            $locationType = (string) $unit->location_type;
            $locationId = (int) $unit->location_id;
            $unit->update(['status' => ProductUnit::STATUS_NOT_IN_STOCK]);
            $this->stockMutationService->recalculateStockQuantityIfExists($productId, $locationType, $locationId);
        }
    }

    private function previousDetailForUnit(ProductUnit $unit, int $excludePurchaseId): ?PurchaseDetail
    {
        if (! Schema::hasColumn('product_units', 'previous_purchase_detail_id')) {
            return null;
        }

        $detailId = (int) ($unit->previous_purchase_detail_id ?? 0);
        if ($detailId <= 0) {
            return null;
        }

        $detail = PurchaseDetail::query()->with('purchase')->find($detailId);
        if (! $detail || ! $detail->purchase || $detail->purchase->isCancelled()) {
            return null;
        }
        if ((int) $detail->purchase_id === $excludePurchaseId) {
            return null;
        }

        $remaining = (int) $detail->quantity - (int) $detail->qty_baik - (int) $detail->qty_reture - (int) $detail->qty_pending;
        if ($remaining <= 0 || ! $this->detailListsSerial($detail, $this->serialKey((string) $unit->serial_number))) {
            return null;
        }

        return $detail;
    }

    private function survivingDetailForSerial(string $serial, int $excludePurchaseId): ?PurchaseDetail
    {
        $needle = $this->serialKey($serial);
        if ($needle === '') {
            return null;
        }

        $details = PurchaseDetail::query()
            ->with('purchase')
            ->whereHas('purchase', function ($query) use ($excludePurchaseId) {
                $query->where('id', '!=', $excludePurchaseId)
                    ->where('status', '!=', Purchase::STATUS_CANCELLED);
            })
            ->whereRaw(
                "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(serial_numbers, ''), '-', ''), ' ', ''), '.', ''), ',', ''), CHAR(13), ''), CHAR(10), '')) LIKE ?",
                ['%'.$needle.'%']
            )
            ->orderBy('id')
            ->get();

        foreach ($details as $detail) {
            if (! $this->detailListsSerial($detail, $needle)) {
                continue;
            }

            $remaining = (int) $detail->quantity - (int) $detail->qty_baik - (int) $detail->qty_reture - (int) $detail->qty_pending;
            if ($remaining <= 0) {
                continue;
            }

            $alreadyLinked = $detail->units()
                ->where('purchase_id', $detail->purchase_id)
                ->get()
                ->contains(fn (ProductUnit $unit) => $this->serialKey((string) $unit->serial_number) === $needle);
            if ($alreadyLinked) {
                continue;
            }

            return $detail;
        }

        return null;
    }

    private function reattachUnitToPurchaseDetail(ProductUnit $unit, PurchaseDetail $detail): void
    {
        $target = $detail->purchase;
        if (! $target) {
            return;
        }

        $locationType = $target->warehouse_id ? Stock::LOCATION_WAREHOUSE : Stock::LOCATION_BRANCH;
        $locationId = (int) ($target->warehouse_id ?? $target->branch_id);
        $oldProductId = (int) $unit->product_id;
        $oldLocationType = (string) $unit->location_type;
        $oldLocationId = (int) $unit->location_id;
        $product = Product::query()->find($detail->product_id);

        $unit->update([
            'product_id' => $detail->product_id,
            'purchase_id' => $target->id,
            'purchase_detail_id' => $detail->id,
            'location_type' => $locationType,
            'location_id' => $locationId,
            'status' => ProductUnit::STATUS_NOT_IN_STOCK,
            'check_status' => ProductUnit::CHECK_UNCHECKED,
            'checked_at' => null,
            'checked_by' => null,
            'harga_hpp' => round((float) $detail->unit_price, 2),
            'harga_jual' => $product && (float) $product->selling_price > 0
                ? round((float) $product->selling_price, 2)
                : $unit->harga_jual,
            'received_date' => $target->purchase_date?->toDateString() ?? $unit->received_date,
        ]);

        if (Schema::hasColumn('product_units', 'previous_purchase_id')) {
            $unit->update([
                'previous_purchase_id' => null,
                'previous_purchase_detail_id' => null,
            ]);
        }

        if ($product && ! $product->is_active) {
            $product->update(['is_active' => true]);
        }

        $this->stockMutationService->recalculateStockQuantityIfExists($oldProductId, $oldLocationType, $oldLocationId);
        if ($oldProductId !== (int) $detail->product_id || $oldLocationType !== $locationType || $oldLocationId !== $locationId) {
            $this->stockMutationService->recalculateStockQuantityIfExists((int) $detail->product_id, $locationType, $locationId);
        }
    }

    private function detailListsSerial(PurchaseDetail $detail, string $needle): bool
    {
        $text = (string) $detail->serial_numbers;
        $parts = preg_split('/[\r\n,]+/', $text) ?: [];
        foreach ($parts as $part) {
            if ($this->serialKey((string) $part) === $needle) {
                return true;
            }
        }

        return false;
    }

    private function serialKey(string $serial): string
    {
        $normalized = strtoupper(trim($serial));

        return preg_replace('/[^A-Z0-9]/', '', $normalized) ?? '';
    }

    private function createCashFlowForPayment(Purchase $purchase, PurchasePayment $payment, ?int $userId): void
    {
        if ($purchase->isDistribusiUnit()) {
            $expenseCategory = ExpenseCategory::updateOrCreate(
                ['code' => ExpenseCategory::CODE_DISTRIBUSI_BARANG],
                [
                    'name' => 'Distribusi Barang',
                    'description' => __('Kas keluar pembayaran hutang biaya distribusi barang antar lokasi (tidak mempengaruhi laba rugi).'),
                    'is_active' => true,
                    'affects_profit_loss' => false,
                ]
            );
            $descPrefix = __('Distribusi Barang');
        } elseif ($purchase->isSparepartService()) {
            $expenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'SP-SVC'],
                [
                    'name' => 'Pembelian Sparepart User (SERVICE)',
                    'description' => 'Pengeluaran pembelian sparepart untuk service pelanggan',
                    'is_active' => true,
                ]
            );
            $descPrefix = 'Pembelian Sparepart User (SERVICE)';
        } elseif ($purchase->isSparepartServiceLaptopToko()) {
            $expenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'SP-TOKO'],
                [
                    'name' => 'Biaya Pembenahan Laptop Toko',
                    'description' => 'Pengeluaran pembelian sparepart untuk pembenahan laptop toko',
                    'is_active' => true,
                    'affects_profit_loss' => true,
                ]
            );
            $descPrefix = 'Pembenahan Laptop Toko';
        } else {
            $expenseCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'PEMBELIAN'],
                [
                    'name' => 'Pembelian',
                    'description' => 'Pembelian barang dari distributor',
                    'is_active' => true,
                ]
            );
            $descPrefix = __('Pembelian');
        }

        $branchId = $purchase->branch_id;
        $warehouseId = $purchase->warehouse_id;
        $pmLabel = $payment->paymentMethod?->display_label ?? __('Pembayaran');

        $cashFlow = CashFlow::create([
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'type' => CashFlow::TYPE_OUT,
            'amount' => $payment->amount,
            'description' => $descPrefix . ' ' . $purchase->invoice_number . ' - ' . $pmLabel,
            'reference_type' => CashFlow::REFERENCE_PURCHASE,
            'reference_id' => $purchase->id,
            'expense_category_id' => $expenseCategory->id,
            'payment_method_id' => $payment->payment_method_id,
            'transaction_date' => $payment->payment_date,
            'user_id' => $userId,
        ]);
        $payment->update(['cash_flow_id' => $cashFlow->id]);
    }

    /**
     * @param  array<int, array{amount?: float}>  $payments
     */
    private function sumPayments(array $payments): float
    {
        $sum = 0.0;
        foreach ($payments as $p) {
            $amt = (float) ($p['amount'] ?? 0);
            if ($amt > 0) {
                $sum += $amt;
            }
        }

        return round($sum, 2);
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int, unit_price: float, serial_numbers?: array<int,string>}>  $items
     * @return array{0: array<int, array{product_id:int, quantity:int, unit_price:float, subtotal:float, serial_numbers: array<int,string>}>, 1: float}
     */
    private function buildDetails(array $items): array
    {
        $total = 0.0;
        $details = [];

        foreach ($items as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPrice = round((float) ($item['unit_price'] ?? 0), 2);
            if ($quantity <= 0 || $unitPrice < 0) {
                continue;
            }
            $serialNumbers = $item['serial_numbers'] ?? [];
            if (! is_array($serialNumbers)) {
                $serialNumbers = [];
            }
            $serialNumbers = array_values(array_unique(array_filter(array_map('trim', $serialNumbers))));

            if (! empty($serialNumbers) && count($serialNumbers) !== $quantity) {
                $product = Product::find($item['product_id']);
                throw new InvalidArgumentException(
                    __('Jumlah nomor serial harus sama dengan quantity untuk :sku', [
                        'sku' => $product?->sku ?? $item['product_id'],
                    ])
                );
            }

            $subtotal = round($quantity * $unitPrice, 2);
            $details[] = [
                'product_id' => (int) $item['product_id'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'serial_numbers' => $serialNumbers,
            ];
            $total += $subtotal;
        }

        if (empty($details)) {
            throw new InvalidArgumentException(__('Data barang pembelian tidak valid.'));
        }

        return [$details, round($total, 2)];
    }

    private function validateLocation(string $locationType, int $locationId): void
    {
        if ($locationType === Stock::LOCATION_WAREHOUSE) {
            if (! Warehouse::find($locationId)) {
                throw new InvalidArgumentException(__('Gudang tidak valid.'));
            }
        } elseif ($locationType === Stock::LOCATION_BRANCH) {
            if (! Branch::find($locationId)) {
                throw new InvalidArgumentException(__('Cabang tidak valid.'));
            }
        } else {
            throw new InvalidArgumentException(__('Tipe lokasi tidak valid.'));
        }
    }

    private function assertSparepartServiceMatchesLocation(Service $service, string $locationType, int $locationId): void
    {
        if ($locationType === Stock::LOCATION_WAREHOUSE) {
            if ((int) $service->warehouse_id !== $locationId) {
                throw new InvalidArgumentException(__('Gudang pembelian harus sama dengan gudang invoice service.'));
            }

            return;
        }

        if ((int) $service->branch_id !== $locationId) {
            throw new InvalidArgumentException(__('Cabang pembelian harus sama dengan cabang invoice service.'));
        }
    }

    private function generateInvoiceNumber(): string
    {
        $prefix = 'PBL-' . date('Ymd') . '-';
        $last = Purchase::where('invoice_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->first();
        $seq = $last ? (int) substr($last->invoice_number, -4) + 1 : 1;

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
