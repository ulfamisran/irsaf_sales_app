<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashFlow;
use App\Models\Distribution;
use App\Models\Distributor;
use App\Models\UnitExchange;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchasePayment;
use App\Models\Stock;
use App\Models\StockMutation;
use App\Models\ProductUnit;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class StockMutationService
{
    /**
     * Execute stock mutation from one location to another.
     *
     * @param  array<int, string>|null  $serialNumbers
     *
     * @throws InvalidArgumentException
     */
    public function mutate(
        Product $product,
        string $fromLocationType,
        int $fromLocationId,
        string $toLocationType,
        int $toLocationId,
        int $quantity,
        string $mutationDate,
        ?string $notes = null,
        ?int $userId = null,
        ?array $serialNumbers = null,
        float $biayaDistribusiPerUnit = 0,
        array $distributionPayments = [],
        ?string $invoiceNumber = null,
        ?int $distributionId = null,
        bool $affectsHpp = true
    ): StockMutation {
        $serialNumbers = $this->normalizeSerialNumbers($serialNumbers);

        if (! empty($serialNumbers)) {
            return $this->mutateBySerialNumbers(
                $product,
                $fromLocationType,
                $fromLocationId,
                $toLocationType,
                $toLocationId,
                $serialNumbers,
                $mutationDate,
                $notes,
                $userId,
                $biayaDistribusiPerUnit,
                $distributionPayments,
                $invoiceNumber,
                $distributionId,
                $affectsHpp
            );
        }

        if ($quantity <= 0) {
            throw new InvalidArgumentException(__('Quantity must be positive.'));
        }

        if ($fromLocationType === $toLocationType && $fromLocationId === $toLocationId) {
            throw new InvalidArgumentException(__('Source and destination cannot be the same.'));
        }

        $this->validateLocation($fromLocationType, $fromLocationId);
        $this->validateLocation($toLocationType, $toLocationId);
        $biayaDistribusiPerUnit = round((float) $biayaDistribusiPerUnit, 2);

        return DB::transaction(function () use (
            $product,
            $fromLocationType,
            $fromLocationId,
            $toLocationType,
            $toLocationId,
            $quantity,
            $mutationDate,
            $notes,
            $userId,
            $biayaDistribusiPerUnit,
            $distributionPayments,
            $invoiceNumber,
            $distributionId,
            $affectsHpp
        ) {
            // Ada unit siap distribusi (in_stock) → wajib pilih serial, jangan kurangi qty saja.
            $hasSelectableUnitsAtFrom = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $fromLocationType)
                ->where('location_id', $fromLocationId)
                ->where('status', ProductUnit::STATUS_IN_STOCK)
                ->exists();
            if ($hasSelectableUnitsAtFrom) {
                throw new InvalidArgumentException(__('Stok produk ini memakai nomor serial. Pilih serial yang akan didistribusikan.'));
            }

            $fromStock = Stock::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'location_type' => $fromLocationType,
                    'location_id' => $fromLocationId,
                ],
                ['quantity' => 0]
            );

            if ($fromStock->quantity < $quantity) {
                throw new InvalidArgumentException(
                    __('Insufficient stock. Available: :quantity', ['quantity' => $fromStock->quantity])
                );
            }

            $toStock = Stock::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'location_type' => $toLocationType,
                    'location_id' => $toLocationId,
                ],
                ['quantity' => 0]
            );

            $fromStock->decrement('quantity', $quantity);
            $toStock->increment('quantity', $quantity);

            $stockMutation = StockMutation::create([
                'distribution_id' => $distributionId,
                'invoice_number' => $invoiceNumber ?? $this->generateDistributionInvoiceNumber(),
                'product_id' => $product->id,
                'from_location_type' => $fromLocationType,
                'from_location_id' => $fromLocationId,
                'to_location_type' => $toLocationType,
                'to_location_id' => $toLocationId,
                'quantity' => $quantity,
                'biaya_distribusi_per_unit' => $biayaDistribusiPerUnit,
                'affects_hpp' => $affectsHpp,
                'hpp_per_unit' => 0,
                'distribution_payment_method_id' => null,
                'mutation_date' => $mutationDate,
                'notes' => $notes,
                'serial_numbers' => null,
                'user_id' => $userId,
            ]);

            $this->postDistributionIncomeAndDebt(
                $stockMutation,
                $product,
                $fromLocationType,
                $fromLocationId,
                $toLocationType,
                $toLocationId,
                $quantity,
                $biayaDistribusiPerUnit,
                $distributionPayments,
                $mutationDate,
                $userId,
                null
            );

            return $stockMutation;
        });
    }

    private function insufficientStockMessage(Product $product, int $requested, int $available): string
    {
        $label = trim(implode(' ', array_filter([
            $product->sku,
            $product->brand,
            $product->series,
        ], fn ($part) => is_string($part) && trim($part) !== '')));

        if ($label === '') {
            $label = 'produk #'.$product->id;
        }

        return __('Stok tidak cukup untuk :product. Diminta :requested, tersedia :available.', [
            'product' => $label,
            'requested' => $requested,
            'available' => $available,
        ]);
    }

    private function validateLocation(string $locationType, int $locationId): void
    {
        if ($locationType === Stock::LOCATION_WAREHOUSE) {
            if (! Warehouse::find($locationId)) {
                throw new InvalidArgumentException(__('Invalid warehouse.'));
            }
        } elseif ($locationType === Stock::LOCATION_BRANCH) {
            if (! Branch::find($locationId)) {
                throw new InvalidArgumentException(__('Invalid branch.'));
            }
        } else {
            throw new InvalidArgumentException(__('Invalid location type.'));
        }
    }

    /**
     * Add stock to a location (e.g., incoming goods).
     */
    public function addStock(
        Product $product,
        string $locationType,
        int $locationId,
        int $quantity,
        ?int $userId = null,
        ?array $serialNumbers = null,
        ?string $receivedDate = null,
        ?float $purchasePrice = null,
        ?float $sellingPrice = null,
        bool $allowSoldSerialReuse = false,
        ?int $purchaseId = null,
        ?int $purchaseDetailId = null,
        bool $requireReceivingCheck = false
    ): Stock {
        $this->validateLocation($locationType, $locationId);

        $product->loadMissing('category');
        $categoryRequiresSerial = $product->category?->requires_serial ?? true;
        $serialNumbers = $this->normalizeSerialNumbers($serialNumbers);

        // Aksesoris / kategori non-serial: stok qty.
        // Jika wajib cek penerimaan: jangan naikkan qty sampai lolos cek "baik".
        if (! $categoryRequiresSerial) {
            if (! empty($serialNumbers)) {
                $quantity = max($quantity, count($serialNumbers));
            }

            return DB::transaction(function () use ($product, $locationType, $locationId, $quantity, $requireReceivingCheck) {
                $this->syncNonSerialStockFloor($product, $locationType, $locationId);

                $stock = Stock::firstOrCreate(
                    [
                        'product_id' => $product->id,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                    ],
                    ['quantity' => 0]
                );

                if (! $requireReceivingCheck) {
                    $stock->increment('quantity', $quantity);
                }

                return $stock->fresh();
            });
        }

        if (! empty($serialNumbers)) {
            return $this->addStockUnits(
                $product,
                $locationType,
                $locationId,
                $serialNumbers,
                $receivedDate,
                $userId,
                $purchasePrice,
                $sellingPrice,
                $allowSoldSerialReuse,
                $purchaseId,
                $purchaseDetailId,
                $requireReceivingCheck
            );
        }

        return DB::transaction(function () use ($product, $locationType, $locationId, $quantity, $requireReceivingCheck) {
            // Kategori berserial yang sudah punya unit wajib input serial.
            if (ProductUnit::where('product_id', $product->id)->exists()) {
                throw new InvalidArgumentException(__('Produk ini memakai nomor serial. Mohon masukkan nomor serial.'));
            }

            $stock = Stock::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                ],
                ['quantity' => 0]
            );

            if (! $requireReceivingCheck) {
                $stock->increment('quantity', $quantity);
            }

            return $stock->fresh();
        });
    }

    /**
     * Reduce stock from a location (e.g., sales).
     */
    public function reduceStock(
        Product $product,
        string $locationType,
        int $locationId,
        int $quantity
    ): Stock {
        $this->validateLocation($locationType, $locationId);

        return DB::transaction(function () use ($product, $locationType, $locationId, $quantity) {
            if ($quantity <= 0) {
                throw new InvalidArgumentException(__('Quantity must be positive.'));
            }

            $product->loadMissing('category');
            $categoryRequiresSerial = $product->category?->requires_serial ?? true;

            // Aksesoris: pastikan sisa unit berserial masuk ke qty, jual FIFO unit lalu kurangi Stock.quantity.
            if (! $categoryRequiresSerial) {
                $this->syncNonSerialStockFloor($product, $locationType, $locationId);

                $stock = Stock::firstOrCreate(
                    [
                        'product_id' => $product->id,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                    ],
                    ['quantity' => 0]
                );

                if ($stock->quantity < $quantity) {
                    throw new InvalidArgumentException($this->insufficientStockMessage($product, $quantity, (int) $stock->quantity));
                }

                // Habiskan dulu unit berserial lama (FIFO), sisanya dari stok qty murni.
                $unitIds = ProductUnit::where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->where('status', ProductUnit::STATUS_IN_STOCK)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->limit($quantity)
                    ->pluck('id')
                    ->all();

                if (! empty($unitIds)) {
                    ProductUnit::whereIn('id', $unitIds)->update([
                        'status' => ProductUnit::STATUS_SOLD,
                        'sold_at' => Carbon::now(),
                    ]);
                }

                $stock->decrement('quantity', $quantity);

                return $stock->fresh();
            }

            // If this location/product is serial-tracked, reduce by marking units as sold.
            $isSerialTrackedAtLocation = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->exists();

            if ($isSerialTrackedAtLocation) {
                $unitIds = ProductUnit::where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->where('status', ProductUnit::STATUS_IN_STOCK)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->limit($quantity)
                    ->pluck('id')
                    ->all();

                if (count($unitIds) < $quantity) {
                    throw new InvalidArgumentException($this->insufficientStockMessage($product, $quantity, count($unitIds)));
                }

                ProductUnit::whereIn('id', $unitIds)->update([
                    'status' => ProductUnit::STATUS_SOLD,
                    'sold_at' => Carbon::now(),
                ]);

                $this->recalculateStockQuantity($product->id, $locationType, $locationId);

                return Stock::firstOrCreate(
                    [
                        'product_id' => $product->id,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                    ],
                    ['quantity' => 0]
                )->fresh();
            }

            $stock = Stock::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                ],
                ['quantity' => 0]
            );

            if ($stock->quantity < $quantity) {
                throw new InvalidArgumentException($this->insufficientStockMessage($product, $quantity, (int) $stock->quantity));
            }

            $stock->decrement('quantity', $quantity);

            return $stock->fresh();
        });
    }

    /**
     * Sell specific serial-numbered units from a location.
     *
     * @param  array<int, string>  $serialNumbers
     */
    public function sellUnits(
        Product $product,
        string $locationType,
        int $locationId,
        array $serialNumbers,
        ?\DateTimeInterface $soldAt = null
    ): void {
        $this->validateLocation($locationType, $locationId);

        $serialNumbers = $this->normalizeSerialNumbers($serialNumbers);
        if (empty($serialNumbers)) {
            throw new InvalidArgumentException(__('Serial numbers are required.'));
        }

        $soldAt = $soldAt ? Carbon::instance($soldAt) : Carbon::now();

        DB::transaction(function () use ($product, $locationType, $locationId, $serialNumbers, $soldAt) {
            $units = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->where('status', ProductUnit::STATUS_IN_STOCK)
                ->whereIn('serial_number', $serialNumbers)
                ->lockForUpdate()
                ->get(['id', 'serial_number']);

            if ($units->count() !== count($serialNumbers)) {
                $found = $units->pluck('serial_number')->all();
                $missing = array_values(array_diff($serialNumbers, $found));
                throw new InvalidArgumentException(
                    __('Some serial numbers are not available: :serials', ['serials' => implode(', ', $missing)])
                );
            }

            $product->loadMissing('category');
            $requiresSerial = $product->category?->requires_serial ?? true;
            $soldCount = count($serialNumbers);
            $stock = null;

            // Sinkronkan qty sebelum unit ditandai terjual. Kalau tidak, unit in-stock
            // yang baru dipilih tidak ikut terhitung dan stok cabang terbaca 0.
            if (! $requiresSerial) {
                $this->syncNonSerialStockFloor($product, $locationType, $locationId);
                $stock = Stock::query()
                    ->where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->lockForUpdate()
                    ->first();
                if (! $stock) {
                    $stock = Stock::firstOrCreate(
                        [
                            'product_id' => $product->id,
                            'location_type' => $locationType,
                            'location_id' => $locationId,
                        ],
                        ['quantity' => 0]
                    );
                }
                if ((int) $stock->quantity < $soldCount) {
                    throw new InvalidArgumentException($this->insufficientStockMessage($product, $soldCount, (int) $stock->quantity));
                }
            }

            ProductUnit::whereIn('id', $units->pluck('id')->all())->update([
                'status' => ProductUnit::STATUS_SOLD,
                'sold_at' => $soldAt,
            ]);

            if (! $requiresSerial) {
                $stock->decrement('quantity', $soldCount);
            } else {
                $this->recalculateStockQuantity($product->id, $locationType, $locationId);
            }
        });
    }

    /**
     * Reserve specific units for an OPEN (draft/unpaid) sale.
     * This will mark units from in_stock -> keep, so they are no longer selectable by other sales.
     *
     * @param  array<int, string>  $serialNumbers
     */
    public function reserveUnits(
        Product $product,
        string $locationType,
        int $locationId,
        array $serialNumbers
    ): void {
        $this->validateLocation($locationType, $locationId);

        $serialNumbers = $this->normalizeSerialNumbers($serialNumbers);
        if (empty($serialNumbers)) {
            throw new InvalidArgumentException(__('Serial numbers are required.'));
        }

        DB::transaction(function () use ($product, $locationType, $locationId, $serialNumbers) {
            $units = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->whereIn('serial_number', $serialNumbers)
                ->lockForUpdate()
                ->get(['id', 'serial_number', 'status']);

            if ($units->count() !== count($serialNumbers)) {
                $found = $units->pluck('serial_number')->all();
                $missing = array_values(array_diff($serialNumbers, $found));
                throw new InvalidArgumentException(
                    __('Some serial numbers are not found: :serials', ['serials' => implode(', ', $missing)])
                );
            }

            $notAvailable = $units
                ->filter(fn ($u) => $u->status !== ProductUnit::STATUS_IN_STOCK)
                ->pluck('serial_number')
                ->all();
            if (! empty($notAvailable)) {
                throw new InvalidArgumentException(
                    __('Some serial numbers are not available: :serials', ['serials' => implode(', ', $notAvailable)])
                );
            }

            ProductUnit::whereIn('id', $units->pluck('id')->all())->update([
                'status' => ProductUnit::STATUS_KEEP,
            ]);

            $this->recalculateStockQuantity($product->id, $locationType, $locationId);
        });
    }

    /**
     * Release reservations for units (keep -> in_stock).
     *
     * When $strict is false, missing units will be ignored (useful for cleanup on delete).
     *
     * @param  array<int, string>  $serialNumbers
     */
    public function unreserveUnits(
        Product $product,
        string $locationType,
        int $locationId,
        array $serialNumbers,
        bool $strict = true
    ): void {
        $this->validateLocation($locationType, $locationId);

        $serialNumbers = $this->normalizeSerialNumbers($serialNumbers);
        if (empty($serialNumbers)) {
            return;
        }

        DB::transaction(function () use ($product, $locationType, $locationId, $serialNumbers, $strict) {
            $units = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->whereIn('serial_number', $serialNumbers)
                ->lockForUpdate()
                ->get(['id', 'serial_number', 'status']);

            if ($units->count() !== count($serialNumbers)) {
                if ($strict) {
                    $found = $units->pluck('serial_number')->all();
                    $missing = array_values(array_diff($serialNumbers, $found));
                    throw new InvalidArgumentException(
                        __('Some serial numbers are not found: :serials', ['serials' => implode(', ', $missing)])
                    );
                }
            }

            $sold = $units
                ->filter(fn ($u) => $u->status === ProductUnit::STATUS_SOLD)
                ->pluck('serial_number')
                ->all();
            if (! empty($sold)) {
                throw new InvalidArgumentException(
                    __('Some serial numbers are already sold: :serials', ['serials' => implode(', ', $sold)])
                );
            }

            $toUpdateIds = $units
                ->filter(fn ($u) => $u->status === ProductUnit::STATUS_KEEP)
                ->pluck('id')
                ->all();
            if (empty($toUpdateIds)) {
                return;
            }

            ProductUnit::whereIn('id', $toUpdateIds)->update([
                'status' => ProductUnit::STATUS_IN_STOCK,
            ]);

            $this->recalculateStockQuantity($product->id, $locationType, $locationId);
        });
    }

    /**
     * @param  array<int, string>  $serialNumbers
     */
    private function mutateBySerialNumbers(
        Product $product,
        string $fromLocationType,
        int $fromLocationId,
        string $toLocationType,
        int $toLocationId,
        array $serialNumbers,
        string $mutationDate,
        ?string $notes = null,
        ?int $userId = null,
        float $biayaDistribusiPerUnit = 0,
        array $distributionPayments = [],
        ?string $invoiceNumber = null,
        ?int $distributionId = null,
        bool $affectsHpp = true
    ): StockMutation {
        if ($fromLocationType === $toLocationType && $fromLocationId === $toLocationId) {
            throw new InvalidArgumentException(__('Source and destination cannot be the same.'));
        }

        $this->validateLocation($fromLocationType, $fromLocationId);
        $this->validateLocation($toLocationType, $toLocationId);

        $biayaDistribusiPerUnit = round((float) $biayaDistribusiPerUnit, 2);
        $quantity = count($serialNumbers);

        return DB::transaction(function () use (
            $product,
            $fromLocationType,
            $fromLocationId,
            $toLocationType,
            $toLocationId,
            $serialNumbers,
            $quantity,
            $mutationDate,
            $notes,
            $userId,
            $biayaDistribusiPerUnit,
            $distributionPayments,
            $invoiceNumber,
            $distributionId,
            $affectsHpp
        ) {
            $units = ProductUnit::where('product_id', $product->id)
                ->where('location_type', $fromLocationType)
                ->where('location_id', $fromLocationId)
                ->where('status', ProductUnit::STATUS_IN_STOCK)
                ->whereIn('serial_number', $serialNumbers)
                ->lockForUpdate()
                ->get(['id', 'serial_number', 'harga_hpp', 'harga_jual']);

            if ($units->count() !== $quantity) {
                $found = $units->pluck('serial_number')->all();
                $missing = array_values(array_diff($serialNumbers, $found));
                throw new InvalidArgumentException(
                    __('Some serial numbers are not available in source location: :serials', ['serials' => implode(', ', $missing)])
                );
            }

            $distributionSnapshot = [];
            $totalSnapshotHpp = 0.0;
            foreach ($units as $unit) {
                $unitHpp = round((float) ($unit->harga_hpp ?? 0), 2);
                $totalSnapshotHpp += $unitHpp;
                $distributionSnapshot[] = [
                    'serial_number' => (string) $unit->serial_number,
                    'harga_hpp' => $unitHpp,
                    'harga_jual' => round((float) ($unit->harga_jual ?? 0), 2),
                ];
            }
            $avgHppPerUnit = $quantity > 0 ? round($totalSnapshotHpp / $quantity, 2) : 0;

            foreach ($units as $unit) {
                $oldHpp = round((float) ($unit->harga_hpp ?? 0), 2);
                $oldJual = round((float) ($unit->harga_jual ?? 0), 2);
                $newHpp = ($affectsHpp && $biayaDistribusiPerUnit > 0)
                    ? round($oldHpp + $biayaDistribusiPerUnit, 2)
                    : $oldHpp;

                ProductUnit::where('id', $unit->id)->update([
                    'location_type' => $toLocationType,
                    'location_id' => $toLocationId,
                    'harga_hpp' => $newHpp,
                    'harga_jual' => $oldJual,
                ]);
            }

            $stockMutation = StockMutation::create([
                'distribution_id' => $distributionId,
                'invoice_number' => $invoiceNumber ?? $this->generateDistributionInvoiceNumber(),
                'product_id' => $product->id,
                'from_location_type' => $fromLocationType,
                'from_location_id' => $fromLocationId,
                'to_location_type' => $toLocationType,
                'to_location_id' => $toLocationId,
                'quantity' => $quantity,
                'biaya_distribusi_per_unit' => $biayaDistribusiPerUnit,
                'affects_hpp' => $affectsHpp,
                'hpp_per_unit' => $avgHppPerUnit,
                'distribution_payment_method_id' => null,
                'mutation_date' => $mutationDate,
                'notes' => $notes,
                'serial_numbers' => implode("\n", $serialNumbers),
                'distribution_unit_snapshot' => $distributionSnapshot,
                'user_id' => $userId,
            ]);

            $this->postDistributionIncomeAndDebt(
                $stockMutation,
                $product,
                $fromLocationType,
                $fromLocationId,
                $toLocationType,
                $toLocationId,
                $quantity,
                $biayaDistribusiPerUnit,
                $distributionPayments,
                $mutationDate,
                $userId,
                implode("\n", $serialNumbers)
            );

            $this->recalculateStockQuantity($product->id, $fromLocationType, $fromLocationId);
            $this->recalculateStockQuantity($product->id, $toLocationType, $toLocationId);

            return $stockMutation;
        });
    }

    /**
     * Catat pemasukan biaya distribusi (jika ada pembayaran) dan utang internal di tujuan.
     * Total utang = qty × biaya satuan. Biaya 0 tidak membuat dokumen utang.
     *
     * @param  array<int, array{payment_method_id?: int, amount?: float|int|string}>  $distributionPayments
     */
    private function postDistributionIncomeAndDebt(
        StockMutation $stockMutation,
        Product $product,
        string $fromLocationType,
        int $fromLocationId,
        string $toLocationType,
        int $toLocationId,
        int $quantity,
        float $biayaDistribusiPerUnit,
        array $distributionPayments,
        string $mutationDate,
        ?int $userId,
        ?string $serialNumbersText
    ): void {
        $fromBranchId = $fromLocationType === Stock::LOCATION_BRANCH ? $fromLocationId : null;
        $fromWarehouseId = $fromLocationType === Stock::LOCATION_WAREHOUSE ? $fromLocationId : null;
        $toBranchId = $toLocationType === Stock::LOCATION_BRANCH ? $toLocationId : null;
        $toWarehouseId = $toLocationType === Stock::LOCATION_WAREHOUSE ? $toLocationId : null;

        if ($biayaDistribusiPerUnit > 0 && ! empty($distributionPayments)) {
            $incomeCategory = IncomeCategory::firstOrCreate(
                ['code' => 'DIST-BRG'],
                [
                    'name' => 'Distribusi Barang',
                    'description' => 'Pemasukan dari biaya distribusi barang antar lokasi',
                    'is_active' => true,
                ]
            );
            foreach ($distributionPayments as $payment) {
                $pmId = (int) ($payment['payment_method_id'] ?? 0);
                $amount = round((float) ($payment['amount'] ?? 0), 2);
                if ($pmId <= 0 || $amount <= 0) {
                    continue;
                }
                $pm = \App\Models\PaymentMethod::find($pmId);
                if ($pm) {
                    $pmBranch = (int) ($pm->branch_id ?? 0);
                    $pmWarehouse = (int) ($pm->warehouse_id ?? 0);
                    $validPm = ($fromLocationType === Stock::LOCATION_BRANCH && $pmBranch === $fromLocationId)
                        || ($fromLocationType === Stock::LOCATION_WAREHOUSE && $pmWarehouse === $fromLocationId);
                    if (! $validPm) {
                        throw new InvalidArgumentException(__('Metode pembayaran harus dari lokasi asal.'));
                    }
                }
                $pmLabel = $pm?->display_label ?? __('Pembayaran');
                CashFlow::create([
                    'branch_id' => $fromBranchId,
                    'warehouse_id' => $fromWarehouseId,
                    'type' => CashFlow::TYPE_IN,
                    'amount' => $amount,
                    'description' => __('Distribusi Barang').' #'.$stockMutation->id.' - '.$pmLabel,
                    'reference_type' => CashFlow::REFERENCE_DISTRIBUTION,
                    'reference_id' => $stockMutation->id,
                    'income_category_id' => $incomeCategory->id,
                    'payment_method_id' => $pmId,
                    'transaction_date' => $mutationDate,
                    'user_id' => $userId,
                ]);
            }
        }

        $totalBiayaDistribusi = round($quantity * $biayaDistribusiPerUnit, 2);
        if ($biayaDistribusiPerUnit > 0 && $totalBiayaDistribusi > 0) {
            $distributor = Distributor::firstOrCreate(
                ['name' => 'Distribusi Internal'],
                [
                    'placement_type' => Distributor::PLACEMENT_SEMUA,
                    'branch_id' => null,
                    'warehouse_id' => null,
                    'address' => null,
                    'phone' => null,
                ]
            );
            $invoiceNumber = 'DST-'.date('Ymd').'-'.str_pad((string) $stockMutation->id, 4, '0', STR_PAD_LEFT);
            $purchase = Purchase::create([
                'invoice_number' => $invoiceNumber,
                'jenis_pembelian' => Purchase::JENIS_DISTRIBUSI_UNIT,
                'distributor_id' => $distributor->id,
                'location_type' => $toLocationType,
                'warehouse_id' => $toWarehouseId,
                'branch_id' => $toBranchId,
                'purchase_date' => $mutationDate,
                'total' => $totalBiayaDistribusi,
                'total_paid' => 0,
                'description' => __('Pembelian dari distribusi').' #'.$stockMutation->id,
                'termin' => null,
                'due_date' => null,
                'user_id' => $userId,
                'stock_mutation_id' => $stockMutation->id,
            ]);
            PurchaseDetail::create([
                'purchase_id' => $purchase->id,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $biayaDistribusiPerUnit,
                'subtotal' => $totalBiayaDistribusi,
                'serial_numbers' => $serialNumbersText,
            ]);
        }
    }

    /**
     * @param  array<int, string>  $serialNumbers
     */
    private function addStockUnits(
        Product $product,
        string $locationType,
        int $locationId,
        array $serialNumbers,
        ?string $receivedDate = null,
        ?int $userId = null,
        ?float $purchasePrice = null,
        ?float $sellingPrice = null,
        bool $allowSoldSerialReuse = false,
        ?int $purchaseId = null,
        ?int $purchaseDetailId = null,
        bool $requireReceivingCheck = false
    ): Stock {
        $this->validateLocation($locationType, $locationId);

        $receivedDate = $receivedDate ?: Carbon::now()->toDateString();
        $hpp = $purchasePrice !== null ? round((float) $purchasePrice, 2) : (float) ($product->purchase_price ?? 0);
        $jual = $sellingPrice !== null ? round((float) $sellingPrice, 2) : (float) ($product->selling_price ?? 0);
        if ($requireReceivingCheck) {
            $unitStatus = ProductUnit::STATUS_NOT_IN_STOCK;
            $checkStatus = ProductUnit::CHECK_UNCHECKED;
        } else {
            $unitStatus = $jual > 0 ? ProductUnit::STATUS_IN_STOCK : ProductUnit::STATUS_INACTIVE;
            $checkStatus = ProductUnit::CHECK_CHECKED;
        }

        return DB::transaction(function () use ($product, $locationType, $locationId, $serialNumbers, $receivedDate, $userId, $hpp, $jual, $unitStatus, $checkStatus, $allowSoldSerialReuse, $purchaseId, $purchaseDetailId, $requireReceivingCheck) {
            $existingColumns = ['id', 'serial_number', 'status', 'product_id', 'location_type', 'location_id', 'purchase_id', 'purchase_detail_id'];
            if (Schema::hasColumn('product_units', 'previous_purchase_id')) {
                $existingColumns[] = 'previous_purchase_id';
                $existingColumns[] = 'previous_purchase_detail_id';
            }
            $existingUnits = ProductUnit::whereIn('serial_number', $serialNumbers)
                ->lockForUpdate()
                ->get($existingColumns);
            $existingBySerial = $existingUnits->keyBy(fn (ProductUnit $u) => strtoupper((string) $u->serial_number));
            $blockedSerials = [];
            $openPurchaseIds = Purchase::query()
                ->whereIn('id', $existingUnits->pluck('purchase_id')->filter()->unique()->all())
                ->where('status', Purchase::STATUS_OPEN)
                ->pluck('id')
                ->all();
            foreach ($existingUnits as $unit) {
                if ($unit->status === ProductUnit::STATUS_NOT_IN_STOCK && in_array((int) $unit->purchase_id, $openPurchaseIds, true)) {
                    $blockedSerials[] = $unit->serial_number;
                    continue;
                }
                if ($unit->status === ProductUnit::STATUS_SOLD
                    || $unit->status === ProductUnit::STATUS_NOT_IN_STOCK
                    || $unit->status === ProductUnit::STATUS_CANCEL
                    || $unit->status === ProductUnit::STATUS_RETURE
                    || $unit->status === ProductUnit::STATUS_PENDING) {
                    continue;
                }
                $blockedSerials[] = $unit->serial_number;
            }
            if (! empty($blockedSerials)) {
                throw new InvalidArgumentException(
                    __('Nomor serial sudah terdaftar dengan status yang tidak didukung untuk pembelian ulang: :serials', ['serials' => implode(', ', array_values(array_unique($blockedSerials)))])
                );
            }

            foreach ($serialNumbers as $sn) {
                $serialKey = strtoupper((string) $sn);
                $existingUnit = $existingBySerial->get($serialKey);
                if ($existingUnit && $existingUnit->status === ProductUnit::STATUS_SOLD && ! $allowSoldSerialReuse) {
                    throw new InvalidArgumentException(
                        __('Nomor serial sudah pernah terjual. Konfirmasi update data terlebih dahulu: :serial', ['serial' => $sn])
                    );
                }

                $payload = [
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'harga_hpp' => $hpp,
                    'harga_jual' => $jual,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                    'status' => $unitStatus,
                    'check_status' => $checkStatus,
                    'received_date' => $receivedDate,
                    'sold_at' => null,
                    'notes' => null,
                    'purchase_id' => $purchaseId,
                    'purchase_detail_id' => $purchaseDetailId,
                    'checked_at' => $requireReceivingCheck ? null : Carbon::now(),
                    'checked_by' => $requireReceivingCheck ? null : $userId,
                ];

                if ($existingUnit) {
                    $oldProductId = (int) $existingUnit->product_id;
                    $oldLocationType = (string) $existingUnit->location_type;
                    $oldLocationId = (int) $existingUnit->location_id;
                    if (
                        Schema::hasColumn('product_units', 'previous_purchase_id')
                        && (int) $existingUnit->purchase_id !== (int) $purchaseId
                        && $existingUnit->purchase_id
                    ) {
                        $payload['previous_purchase_id'] = $existingUnit->purchase_id;
                        $payload['previous_purchase_detail_id'] = $existingUnit->purchase_detail_id;
                    }
                    $existingUnit->update($payload);
                    $this->recalculateStockQuantity($oldProductId, $oldLocationType, $oldLocationId);
                } else {
                    ProductUnit::create(array_merge($payload, [
                        'serial_number' => $sn,
                    ]));
                }
            }

            $this->recalculateStockQuantity($product->id, $locationType, $locationId);

            return Stock::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                ],
                ['quantity' => 0]
            )->fresh();
        });
    }

    public function recalculateStockQuantityIfExists(int $productId, string $locationType, int $locationId): void
    {
        $this->recalculateStockQuantity($productId, $locationType, $locationId);
    }

    private function recalculateStockQuantity(int $productId, string $locationType, int $locationId): void
    {
        $product = Product::with('category')->find($productId);
        // Jangan timpa stok qty untuk kategori non-serial (mis. Aksesoris).
        if (! $product || ! ($product->category?->requires_serial ?? true)) {
            return;
        }

        if (! ProductUnit::where('product_id', $productId)->exists()) {
            return;
        }

        $qty = ProductUnit::where('product_id', $productId)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('status', ProductUnit::STATUS_IN_STOCK)
            ->count();

        Stock::updateOrCreate(
            [
                'product_id' => $productId,
                'location_type' => $locationType,
                'location_id' => $locationId,
            ],
            ['quantity' => $qty]
        );
    }

    /**
     * Pastikan Stock.quantity tidak lebih rendah dari sisa unit berserial aksesoris.
     * Unit yang sempat dinonaktifkan (migrasi qty) dihidupkan lagi agar tetap bisa dijual.
     */
    private function syncNonSerialStockFloor(
        Product $product,
        string $locationType,
        int $locationId
    ): void {
        $product->loadMissing('category');
        if ($product->category?->requires_serial ?? true) {
            return;
        }

        // Pulihkan unit yang sebelumnya dialihkan ke qty agar masih bisa dipilih/dijual.
        $absorbedIds = ProductUnit::where('product_id', $product->id)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('status', ProductUnit::STATUS_NOT_IN_STOCK)
            ->where('notes', 'Dialihkan ke stok qty (kategori non-serial)')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if (! empty($absorbedIds)) {
            ProductUnit::whereIn('id', $absorbedIds)->update([
                'status' => ProductUnit::STATUS_IN_STOCK,
                'notes' => null,
            ]);
        }

        $unitCount = ProductUnit::where('product_id', $product->id)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->whereIn('status', [ProductUnit::STATUS_IN_STOCK, ProductUnit::STATUS_KEEP])
            ->lockForUpdate()
            ->count();

        $stock = Stock::firstOrCreate(
            [
                'product_id' => $product->id,
                'location_type' => $locationType,
                'location_id' => $locationId,
            ],
            ['quantity' => 0]
        );

        if ((int) $stock->quantity < $unitCount) {
            $stock->update(['quantity' => $unitCount]);
        }
    }

    /**
     * @param  array<int, string>|null  $serialNumbers
     * @return array<int, string>
     */
    private function normalizeSerialNumbers(?array $serialNumbers): array
    {
        if (! $serialNumbers) {
            return [];
        }

        $clean = [];
        foreach ($serialNumbers as $sn) {
            $sn = trim((string) $sn);
            if ($sn === '') {
                continue;
            }
            $clean[] = $sn;
        }

        $clean = array_values(array_unique($clean));

        return $clean;
    }

    public function generateDistributionInvoiceNumber(): string
    {
        $prefix = 'DIST-' . date('Ymd') . '-';
        $lock = DB::transactionLevel() > 0;

        $distributionQuery = Distribution::query()->where('invoice_number', 'like', $prefix . '%');
        $mutationQuery = StockMutation::query()->where('invoice_number', 'like', $prefix . '%');
        if ($lock) {
            $distributionQuery->lockForUpdate();
            $mutationQuery->lockForUpdate();
        }

        $maxSeq = 0;
        foreach ($distributionQuery->pluck('invoice_number')->merge($mutationQuery->pluck('invoice_number')) as $invoiceNumber) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', (string) $invoiceNumber, $matches) !== 1) {
                continue;
            }
            $maxSeq = max($maxSeq, (int) $matches[1]);
        }

        return $prefix . str_pad((string) ($maxSeq + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Cancel a distribution and all its related stock mutations, purchases, and cash flows.
     *
     * @throws InvalidArgumentException
     */
    public function reserveDistributionUnits(Distribution $distribution): void
    {
        $distribution->loadMissing('details.product');
        foreach ($distribution->details as $detail) {
            $serials = $this->serialList($detail->serial_numbers ?? null);
            if ($serials === [] || ! $detail->product) {
                continue;
            }
            $this->reserveUnits($detail->product, $distribution->from_location_type, (int) $distribution->from_location_id, $serials);
        }
    }

    public function unreserveDistributionUnits(Distribution $distribution): void
    {
        $distribution->loadMissing('details.product');
        foreach ($distribution->details as $detail) {
            $serials = $this->serialList($detail->serial_numbers ?? null);
            if ($serials === [] || ! $detail->product) {
                continue;
            }
            $this->unreserveUnits($detail->product, $distribution->from_location_type, (int) $distribution->from_location_id, $serials, false);
        }
    }

    /**
     * @return array<int, StockMutation>
     */
    public function releaseOpenDistribution(Distribution $distribution, int $userId): array
    {
        if ($distribution->status !== Distribution::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Distribusi ini sudah diproses.'));
        }

        return DB::transaction(function () use ($distribution, $userId) {
            $distribution->load('details.product');
            $this->unreserveDistributionUnits($distribution);
            $date = $distribution->distribution_date?->toDateString() ?? now()->toDateString();
            $mutations = [];
            foreach ($distribution->details as $detail) {
                if (! $detail->product) {
                    continue;
                }
                $mutations[] = $this->mutate(
                    $detail->product,
                    $distribution->from_location_type,
                    (int) $distribution->from_location_id,
                    $distribution->to_location_type,
                    (int) $distribution->to_location_id,
                    (int) $detail->quantity,
                    $date,
                    $distribution->notes,
                    $userId,
                    $this->serialList($detail->serial_numbers ?? null),
                    (float) $detail->biaya_distribusi_per_unit,
                    [],
                    $distribution->invoice_number,
                    (int) $distribution->id,
                    (bool) $detail->affects_hpp
                );
            }
            $distribution->update(['status' => Distribution::STATUS_ACTIVE]);

            return $mutations;
        });
    }

    public function cancelOpenDistribution(Distribution $distribution, int $userId, string $reason): void
    {
        if ($distribution->status !== Distribution::STATUS_OPEN) {
            throw new InvalidArgumentException(__('Hanya distribusi open yang bisa dibatalkan dari antrian otorisasi.'));
        }

        DB::transaction(function () use ($distribution, $userId, $reason) {
            $this->unreserveDistributionUnits($distribution);
            $distribution->update([
                'status' => Distribution::STATUS_CANCELLED,
                'cancel_date' => now()->toDateString(),
                'cancel_user_id' => $userId,
                'cancel_reason' => $reason,
            ]);
        });
    }

    public function reserveExchangeUnits(UnitExchange $exchange): void
    {
        $exchange->loadMissing('items.product');
        [$locationType, $locationId] = $this->exchangeLocation($exchange);
        foreach ($exchange->items as $item) {
            $serial = trim((string) $item->new_serial);
            if ($serial === '' || ! $item->product) {
                continue;
            }
            $unit = ProductUnit::query()
                ->where('product_id', $item->product_id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->where('serial_number', $serial)
                ->first();
            if ($unit && $unit->status === ProductUnit::STATUS_KEEP) {
                continue;
            }
            $this->reserveUnits($item->product, $locationType, $locationId, [$serial]);
        }
    }

    public function unreserveExchangeUnits(UnitExchange $exchange): void
    {
        $exchange->loadMissing('items.product');
        [$locationType, $locationId] = $this->exchangeLocation($exchange);
        foreach ($exchange->items as $item) {
            $serial = trim((string) $item->new_serial);
            if ($serial === '' || ! $item->product) {
                continue;
            }
            $this->unreserveUnits($item->product, $locationType, $locationId, [$serial], false);
        }
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function exchangeLocation(UnitExchange $exchange): array
    {
        if ($exchange->warehouse_id) {
            return [Stock::LOCATION_WAREHOUSE, (int) $exchange->warehouse_id];
        }

        return [Stock::LOCATION_BRANCH, (int) $exchange->branch_id];
    }

    /**
     * @return array<int, string>
     */
    private function serialList(mixed $input): array
    {
        if (is_array($input)) {
            return $this->normalizeSerialNumbers($input);
        }

        $lines = is_string($input) ? preg_split('/\r\n|\r|\n/', $input) : [];

        return $this->normalizeSerialNumbers(is_array($lines) ? $lines : []);
    }

    public function cancelDistribution(\App\Models\Distribution $distribution, int $userId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(__('Alasan pembatalan wajib diisi.'));
        }

        if ($distribution->isCancelled()) {
            throw new InvalidArgumentException(__('Distribusi ini sudah dibatalkan.'));
        }

        DB::transaction(function () use ($distribution, $userId, $reason) {
            $mutations = StockMutation::where('distribution_id', $distribution->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $mutationIds = $mutations->pluck('id')->all();
            $refundDate = now()->toDateString();

            $reversalCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Pengembalian dana pembatalan transaksi',
                    'is_active' => true,
                ]
            );

            $returCategory = IncomeCategory::firstOrCreate(
                ['code' => 'RTR'],
                [
                    'name' => 'Retur Pembelian',
                    'description' => 'Pengembalian dana dari pembatalan/retur pembelian',
                    'is_active' => true,
                ]
            );

            foreach ($mutations as $mutation) {
                $serialText = trim((string) ($mutation->serial_numbers ?? ''));
                if ($serialText !== '') {
                    $parts = preg_split('/[\r\n,]+/', $serialText) ?: [];
                    $serialNumbers = [];
                    foreach ($parts as $p) {
                        $p = trim((string) $p);
                        if ($p !== '') {
                            $serialNumbers[] = $p;
                        }
                    }
                    $serialNumbers = array_values(array_unique($serialNumbers));
                    if (count($serialNumbers) !== (int) $mutation->quantity) {
                        throw new InvalidArgumentException(
                            __('Jumlah serial pada distribusi #:id tidak cocok dengan qty.', ['id' => $mutation->id])
                        );
                    }

                    $product = Product::find($mutation->product_id);
                    if (! $product) {
                        throw new InvalidArgumentException(__('Produk tidak ditemukan.'));
                    }

                    $units = ProductUnit::where('product_id', $mutation->product_id)
                        ->where('location_type', $mutation->to_location_type)
                        ->where('location_id', $mutation->to_location_id)
                        ->whereIn('serial_number', $serialNumbers)
                        ->lockForUpdate()
                        ->get();

                    if ($units->count() !== count($serialNumbers)) {
                        throw new InvalidArgumentException(
                            __('Unit tidak lengkap di lokasi tujuan atau sudah tidak tersedia. Pastikan unit belum terjual.')
                        );
                    }

                    $snapshotRows = $mutation->distribution_unit_snapshot;
                    $snapshotBySerial = [];
                    if (is_array($snapshotRows) && $snapshotRows !== []) {
                        foreach ($snapshotRows as $row) {
                            $sn = strtoupper(trim((string) ($row['serial_number'] ?? '')));
                            if ($sn !== '') {
                                $snapshotBySerial[$sn] = $row;
                            }
                        }
                    }

                    $biaya = round((float) ($mutation->biaya_distribusi_per_unit ?? 0), 2);

                    foreach ($units as $unit) {
                        if ($unit->status !== ProductUnit::STATUS_IN_STOCK) {
                            throw new InvalidArgumentException(
                                __('Unit :sn tidak dapat dibatalkan (bukan status stok tersedia).', ['sn' => $unit->serial_number])
                            );
                        }

                        if ($snapshotBySerial !== []) {
                            $serialKey = strtoupper(trim((string) $unit->serial_number));
                            if (! isset($snapshotBySerial[$serialKey])) {
                                throw new InvalidArgumentException(
                                    __('Data snapshot HPP distribusi tidak lengkap untuk serial :sn.', ['sn' => $unit->serial_number])
                                );
                            }
                            $prev = $snapshotBySerial[$serialKey];
                            $restoreHpp = round((float) ($prev['harga_hpp'] ?? 0), 2);
                            $restoreJual = round((float) ($prev['harga_jual'] ?? 0), 2);

                            ProductUnit::whereKey($unit->id)->update([
                                'location_type' => $mutation->from_location_type,
                                'location_id' => $mutation->from_location_id,
                                'harga_hpp' => max(0, $restoreHpp),
                                'harga_jual' => max(0, $restoreJual),
                            ]);
                        } else {
                            $affects = $mutation->affects_hpp;
                            $currentHpp = round((float) $unit->harga_hpp, 2);
                            $currentJual = round((float) $unit->harga_jual, 2);
                            if ($affects === false) {
                                $newHpp = $currentHpp;
                                $newJual = $currentJual;
                            } elseif ($affects === true) {
                                $newHpp = round($currentHpp - $biaya, 2);
                                $newJual = $currentJual;
                            } else {
                                $newHpp = round($currentHpp - $biaya, 2);
                                $newJual = round($currentJual - $biaya, 2);
                            }

                            ProductUnit::whereKey($unit->id)->update([
                                'location_type' => $mutation->from_location_type,
                                'location_id' => $mutation->from_location_id,
                                'harga_hpp' => max(0, $newHpp),
                                'harga_jual' => max(0, $newJual),
                            ]);
                        }
                    }

                    $this->recalculateStockQuantity($mutation->product_id, $mutation->from_location_type, $mutation->from_location_id);
                    $this->recalculateStockQuantity($mutation->product_id, $mutation->to_location_type, $mutation->to_location_id);
                } else {
                    $qty = (int) $mutation->quantity;
                    $toStock = Stock::firstOrCreate(
                        [
                            'product_id' => $mutation->product_id,
                            'location_type' => $mutation->to_location_type,
                            'location_id' => $mutation->to_location_id,
                        ],
                        ['quantity' => 0]
                    );
                    if ($toStock->quantity < $qty) {
                        throw new InvalidArgumentException(__('Stok di lokasi tujuan tidak mencukupi untuk membatalkan distribusi.'));
                    }
                    $toStock->decrement('quantity', $qty);
                    $fromStock = Stock::firstOrCreate(
                        [
                            'product_id' => $mutation->product_id,
                            'location_type' => $mutation->from_location_type,
                            'location_id' => $mutation->from_location_id,
                        ],
                        ['quantity' => 0]
                    );
                    $fromStock->increment('quantity', $qty);
                }
            }

            $fromBranchId = $distribution->from_location_type === Stock::LOCATION_BRANCH ? (int) $distribution->from_location_id : null;
            $fromWarehouseId = $distribution->from_location_type === Stock::LOCATION_WAREHOUSE ? (int) $distribution->from_location_id : null;

            $distributionIns = CashFlow::query()
                ->where('reference_type', CashFlow::REFERENCE_DISTRIBUTION)
                ->where('reference_id', $distribution->id)
                ->where('type', CashFlow::TYPE_IN)
                ->with('paymentMethod')
                ->lockForUpdate()
                ->get();

            $purchases = Purchase::query()
                ->whereIn('stock_mutation_id', $mutationIds)
                ->where('jenis_pembelian', Purchase::JENIS_DISTRIBUSI_UNIT)
                ->lockForUpdate()
                ->get()
                ->unique('id');

            $hasOriginCashIn = $distributionIns->isNotEmpty();
            $hasDestCashOut = $purchases->contains(function (Purchase $p) {
                return CashFlow::query()
                    ->where('reference_type', CashFlow::REFERENCE_PURCHASE)
                    ->where('reference_id', $p->id)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->exists();
            });

            $totalTrx = (float) $distribution->total;
            $doCashReversals = $totalTrx > 0.01 && $hasOriginCashIn && $hasDestCashOut;

            if ($doCashReversals) {
                foreach ($distributionIns as $cf) {
                    $pmLabel = $cf->paymentMethod?->display_label ?? __('Pembayaran');
                    CashFlow::create([
                        'branch_id' => $cf->branch_id ?? $fromBranchId,
                        'warehouse_id' => $cf->warehouse_id ?? $fromWarehouseId,
                        'type' => CashFlow::TYPE_OUT,
                        'amount' => $cf->amount,
                        'description' => __('Pengembalian pembatalan distribusi') . ' ' . $distribution->invoice_number . ' - ' . $pmLabel,
                        'reference_type' => CashFlow::REFERENCE_DISTRIBUTION,
                        'reference_id' => $distribution->id,
                        'expense_category_id' => $reversalCategory->id,
                        'payment_method_id' => $cf->payment_method_id,
                        'transaction_date' => $refundDate,
                        'user_id' => $userId,
                    ]);
                }
            }

            foreach ($purchases as $purchase) {
                if ($purchase->status === Purchase::STATUS_CANCELLED) {
                    continue;
                }
                $purchase->load(['payments.paymentMethod']);

                $hasPurchaseCashOut = CashFlow::query()
                    ->where('reference_type', CashFlow::REFERENCE_PURCHASE)
                    ->where('reference_id', $purchase->id)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->exists();

                if ($doCashReversals && $hasPurchaseCashOut && $purchase->payments->isNotEmpty()) {
                    foreach ($purchase->payments as $payment) {
                        $pmLabel = $payment->paymentMethod?->display_label ?? __('Pembayaran');
                        CashFlow::create([
                            'branch_id' => $purchase->branch_id,
                            'warehouse_id' => $purchase->warehouse_id,
                            'type' => CashFlow::TYPE_IN,
                            'amount' => $payment->amount,
                            'description' => __('Retur pembatalan distribusi') . ' ' . $distribution->invoice_number . ' / ' . $purchase->invoice_number . ' - ' . $pmLabel,
                            'reference_type' => CashFlow::REFERENCE_PURCHASE_RETURN,
                            'reference_id' => $purchase->id,
                            'income_category_id' => $returCategory->id,
                            'payment_method_id' => $payment->payment_method_id,
                            'transaction_date' => $refundDate,
                            'user_id' => $userId,
                        ]);
                    }
                }

                PurchasePayment::where('purchase_id', $purchase->id)->delete();
                $purchase->update([
                    'status' => Purchase::STATUS_CANCELLED,
                    'total_paid' => 0,
                ]);
            }

            foreach ($mutations as $mutation) {
                $mutation->update([
                    'status' => StockMutation::STATUS_CANCELLED,
                    'cancel_date' => $refundDate,
                    'cancel_user_id' => $userId,
                    'cancel_reason' => $reason,
                ]);
            }

            $distribution->update([
                'status' => \App\Models\Distribution::STATUS_CANCELLED,
                'cancel_date' => $refundDate,
                'cancel_user_id' => $userId,
                'cancel_reason' => $reason,
            ]);
        });
    }

    /**
     * Batalkan satu invoice distribusi (semua baris dengan nomor invoice sama).
     * @deprecated Use cancelDistribution() instead
     *
     * @throws InvalidArgumentException
     */
    public function cancelDistributionInvoice(StockMutation $anyMutation, int $userId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(__('Alasan pembatalan wajib diisi.'));
        }

        $invoiceNumber = trim((string) ($anyMutation->invoice_number ?? ''));
        if ($invoiceNumber === '') {
            throw new InvalidArgumentException(__('Distribusi tanpa nomor invoice tidak dapat dibatalkan.'));
        }

        DB::transaction(function () use ($invoiceNumber, $userId, $reason) {
            $mutations = StockMutation::query()
                ->where('invoice_number', $invoiceNumber)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($mutations->isEmpty()) {
                throw new InvalidArgumentException(__('Data distribusi tidak ditemukan.'));
            }

            foreach ($mutations as $m) {
                if ($m->isCancelled()) {
                    throw new InvalidArgumentException(__('Distribusi ini sudah dibatalkan.'));
                }
            }

            $first = $mutations->first();
            foreach ($mutations as $m) {
                if ($m->from_location_type !== $first->from_location_type
                    || (int) $m->from_location_id !== (int) $first->from_location_id
                    || $m->to_location_type !== $first->to_location_type
                    || (int) $m->to_location_id !== (int) $first->to_location_id) {
                    throw new InvalidArgumentException(__('Struktur invoice distribusi tidak konsisten.'));
                }
            }

            $mutationIds = $mutations->pluck('id')->all();
            $refundDate = now()->toDateString();

            $totalTrx = round(
                $mutations->sum(fn ($m) => (float) ($m->biaya_distribusi_per_unit ?? 0) * (int) $m->quantity),
                2
            );

            $reversalCategory = ExpenseCategory::firstOrCreate(
                ['code' => 'REVERSAL'],
                [
                    'name' => 'Reversal',
                    'description' => 'Pengembalian dana pembatalan transaksi',
                    'is_active' => true,
                ]
            );

            $returCategory = IncomeCategory::firstOrCreate(
                ['code' => 'RTR'],
                [
                    'name' => 'Retur Pembelian',
                    'description' => 'Pengembalian dana dari pembatalan/retur pembelian',
                    'is_active' => true,
                ]
            );

            foreach ($mutations as $mutation) {
                $serialText = trim((string) ($mutation->serial_numbers ?? ''));
                if ($serialText !== '') {
                    $parts = preg_split('/[\r\n,]+/', $serialText) ?: [];
                    $serialNumbers = [];
                    foreach ($parts as $p) {
                        $p = trim((string) $p);
                        if ($p !== '') {
                            $serialNumbers[] = $p;
                        }
                    }
                    $serialNumbers = array_values(array_unique($serialNumbers));
                    if (count($serialNumbers) !== (int) $mutation->quantity) {
                        throw new InvalidArgumentException(
                            __('Jumlah serial pada distribusi #:id tidak cocok dengan qty.', ['id' => $mutation->id])
                        );
                    }

                    $product = Product::find($mutation->product_id);
                    if (! $product) {
                        throw new InvalidArgumentException(__('Produk tidak ditemukan.'));
                    }

                    $biaya = round((float) ($mutation->biaya_distribusi_per_unit ?? 0), 2);

                    $units = ProductUnit::where('product_id', $mutation->product_id)
                        ->where('location_type', $mutation->to_location_type)
                        ->where('location_id', $mutation->to_location_id)
                        ->whereIn('serial_number', $serialNumbers)
                        ->lockForUpdate()
                        ->get();

                    if ($units->count() !== count($serialNumbers)) {
                        throw new InvalidArgumentException(
                            __('Unit tidak lengkap di lokasi tujuan atau sudah tidak tersedia. Pastikan unit belum terjual.')
                        );
                    }

                    $snapshotRows = $mutation->distribution_unit_snapshot;
                    $snapshotBySerial = [];
                    if (is_array($snapshotRows) && $snapshotRows !== []) {
                        foreach ($snapshotRows as $row) {
                            $sn = strtoupper(trim((string) ($row['serial_number'] ?? '')));
                            if ($sn !== '') {
                                $snapshotBySerial[$sn] = $row;
                            }
                        }
                    }

                    foreach ($units as $unit) {
                        if ($unit->status !== ProductUnit::STATUS_IN_STOCK) {
                            throw new InvalidArgumentException(
                                __('Unit :sn tidak dapat dibatalkan (bukan status stok tersedia).', ['sn' => $unit->serial_number])
                            );
                        }

                        if ($snapshotBySerial !== []) {
                            $serialKey = strtoupper(trim((string) $unit->serial_number));
                            if (! isset($snapshotBySerial[$serialKey])) {
                                throw new InvalidArgumentException(
                                    __('Data snapshot HPP distribusi tidak lengkap untuk serial :sn.', ['sn' => $unit->serial_number])
                                );
                            }
                            $prev = $snapshotBySerial[$serialKey];
                            $restoreHpp = round((float) ($prev['harga_hpp'] ?? 0), 2);
                            $restoreJual = round((float) ($prev['harga_jual'] ?? 0), 2);
                            if ($restoreHpp < -0.02 || $restoreJual < -0.02) {
                                throw new InvalidArgumentException(__('Data HPP/jual unit tidak valid untuk pembatalan.'));
                            }

                            ProductUnit::whereKey($unit->id)->update([
                                'location_type' => $mutation->from_location_type,
                                'location_id' => $mutation->from_location_id,
                                'harga_hpp' => max(0, $restoreHpp),
                                'harga_jual' => max(0, $restoreJual),
                            ]);
                        } else {
                            $affects = $mutation->affects_hpp;
                            $currentHpp = round((float) $unit->harga_hpp, 2);
                            $currentJual = round((float) $unit->harga_jual, 2);
                            if ($affects === false) {
                                $newHpp = $currentHpp;
                                $newJual = $currentJual;
                            } elseif ($affects === true) {
                                $newHpp = round($currentHpp - $biaya, 2);
                                $newJual = $currentJual;
                            } else {
                                $newHpp = round($currentHpp - $biaya, 2);
                                $newJual = round($currentJual - $biaya, 2);
                            }
                            if ($newHpp < -0.02 || $newJual < -0.02) {
                                throw new InvalidArgumentException(__('Data HPP/jual unit tidak valid untuk pembatalan.'));
                            }

                            ProductUnit::whereKey($unit->id)->update([
                                'location_type' => $mutation->from_location_type,
                                'location_id' => $mutation->from_location_id,
                                'harga_hpp' => max(0, $newHpp),
                                'harga_jual' => max(0, $newJual),
                            ]);
                        }
                    }

                    $this->recalculateStockQuantity($mutation->product_id, $mutation->from_location_type, $mutation->from_location_id);
                    $this->recalculateStockQuantity($mutation->product_id, $mutation->to_location_type, $mutation->to_location_id);
                } else {
                    $product = Product::find($mutation->product_id);
                    if (! $product) {
                        throw new InvalidArgumentException(__('Produk tidak ditemukan.'));
                    }
                    $qty = (int) $mutation->quantity;
                    $toStock = Stock::firstOrCreate(
                        [
                            'product_id' => $mutation->product_id,
                            'location_type' => $mutation->to_location_type,
                            'location_id' => $mutation->to_location_id,
                        ],
                        ['quantity' => 0]
                    );
                    if ($toStock->quantity < $qty) {
                        throw new InvalidArgumentException(__('Stok di lokasi tujuan tidak mencukupi untuk membatalkan distribusi.'));
                    }
                    $toStock->decrement('quantity', $qty);
                    $fromStock = Stock::firstOrCreate(
                        [
                            'product_id' => $mutation->product_id,
                            'location_type' => $mutation->from_location_type,
                            'location_id' => $mutation->from_location_id,
                        ],
                        ['quantity' => 0]
                    );
                    $fromStock->increment('quantity', $qty);
                }
            }

            $fromBranchId = $first->from_location_type === Stock::LOCATION_BRANCH ? (int) $first->from_location_id : null;
            $fromWarehouseId = $first->from_location_type === Stock::LOCATION_WAREHOUSE ? (int) $first->from_location_id : null;

            $distributionIns = CashFlow::query()
                ->where('reference_type', CashFlow::REFERENCE_DISTRIBUTION)
                ->whereIn('reference_id', $mutationIds)
                ->where('type', CashFlow::TYPE_IN)
                ->with('paymentMethod')
                ->lockForUpdate()
                ->get();

            $purchases = Purchase::query()
                ->whereIn('stock_mutation_id', $mutationIds)
                ->where('jenis_pembelian', Purchase::JENIS_DISTRIBUSI_UNIT)
                ->lockForUpdate()
                ->get()
                ->unique('id');

            $hasOriginCashIn = $distributionIns->isNotEmpty();
            $hasDestCashOut = $purchases->contains(function (Purchase $p) {
                return CashFlow::query()
                    ->where('reference_type', CashFlow::REFERENCE_PURCHASE)
                    ->where('reference_id', $p->id)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->exists();
            });

            // Reversal kas asal + retur kas tujuan hanya jika total biaya > 0, sudah ada kas masuk di asal,
            // dan sudah ada kas keluar pembelian (hutang distribusi) di lokasi tujuan.
            $doCashReversals = $totalTrx > 0.01 && $hasOriginCashIn && $hasDestCashOut;

            if ($doCashReversals) {
                foreach ($distributionIns as $cf) {
                    $pmLabel = $cf->paymentMethod?->display_label ?? __('Pembayaran');
                    CashFlow::create([
                        'branch_id' => $cf->branch_id ?? $fromBranchId,
                        'warehouse_id' => $cf->warehouse_id ?? $fromWarehouseId,
                        'type' => CashFlow::TYPE_OUT,
                        'amount' => $cf->amount,
                        'description' => __('Pengembalian pembatalan distribusi') . ' ' . $invoiceNumber . ' - ' . $pmLabel,
                        'reference_type' => CashFlow::REFERENCE_DISTRIBUTION,
                        'reference_id' => $cf->reference_id,
                        'expense_category_id' => $reversalCategory->id,
                        'payment_method_id' => $cf->payment_method_id,
                        'transaction_date' => $refundDate,
                        'user_id' => $userId,
                    ]);
                }
            }

            foreach ($purchases as $purchase) {
                if ($purchase->status === Purchase::STATUS_CANCELLED) {
                    continue;
                }
                $purchase->load(['payments.paymentMethod']);

                $hasPurchaseCashOut = CashFlow::query()
                    ->where('reference_type', CashFlow::REFERENCE_PURCHASE)
                    ->where('reference_id', $purchase->id)
                    ->where('type', CashFlow::TYPE_OUT)
                    ->exists();

                if ($doCashReversals && $hasPurchaseCashOut && $purchase->payments->isNotEmpty()) {
                    foreach ($purchase->payments as $payment) {
                        $pmLabel = $payment->paymentMethod?->display_label ?? __('Pembayaran');
                        CashFlow::create([
                            'branch_id' => $purchase->branch_id,
                            'warehouse_id' => $purchase->warehouse_id,
                            'type' => CashFlow::TYPE_IN,
                            'amount' => $payment->amount,
                            'description' => __('Retur pembatalan distribusi') . ' ' . $invoiceNumber . ' / ' . $purchase->invoice_number . ' - ' . $pmLabel,
                            'reference_type' => CashFlow::REFERENCE_PURCHASE_RETURN,
                            'reference_id' => $purchase->id,
                            'income_category_id' => $returCategory->id,
                            'payment_method_id' => $payment->payment_method_id,
                            'transaction_date' => $refundDate,
                            'user_id' => $userId,
                        ]);
                    }
                }

                PurchasePayment::where('purchase_id', $purchase->id)->delete();
                $purchase->update([
                    'status' => Purchase::STATUS_CANCELLED,
                    'total_paid' => 0,
                ]);
            }

            foreach ($mutations as $mutation) {
                $mutation->update([
                    'status' => StockMutation::STATUS_CANCELLED,
                    'cancel_date' => $refundDate,
                    'cancel_user_id' => $userId,
                    'cancel_reason' => $reason,
                ]);
            }
        });
    }
}
