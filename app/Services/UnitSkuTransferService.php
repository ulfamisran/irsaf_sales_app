<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductUnitChangeLog;
use App\Models\ProductUnitSkuTransfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitSkuTransferService
{
    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        ProductUnit::STATUS_IN_STOCK,
        ProductUnit::STATUS_KEEP,
        ProductUnit::STATUS_NOT_IN_STOCK,
        ProductUnit::STATUS_PENDING,
        ProductUnit::STATUS_RETURE,
    ];

    public function __construct(
        private StockMutationService $stockMutationService
    ) {}

    public function transfer(ProductUnit $unit, Product $toProduct, User $user, string $reason, bool $syncSellingPrice = true): ProductUnitSkuTransfer
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('Alasan perubahan SKU wajib diisi.'),
            ]);
        }

        if ((int) $unit->product_id === (int) $toProduct->id) {
            throw ValidationException::withMessages([
                'to_product_id' => __('SKU tujuan harus berbeda dari SKU saat ini.'),
            ]);
        }

        if (! $toProduct->is_active) {
            throw ValidationException::withMessages([
                'to_product_id' => __('SKU tujuan tidak aktif.'),
            ]);
        }

        if (! in_array((string) $unit->status, self::ALLOWED_STATUSES, true)) {
            throw ValidationException::withMessages([
                'product_unit_id' => __('Unit berstatus :status tidak bisa dipindahkan SKU-nya.', [
                    'status' => $unit->status,
                ]),
            ]);
        }

        return DB::transaction(function () use ($unit, $toProduct, $user, $reason, $syncSellingPrice) {
            /** @var ProductUnit $locked */
            $locked = ProductUnit::query()->lockForUpdate()->findOrFail($unit->id);
            $fromProduct = Product::query()->lockForUpdate()->findOrFail($locked->product_id);
            $toProduct = Product::query()->lockForUpdate()->findOrFail($toProduct->id);

            if ((int) $locked->product_id === (int) $toProduct->id) {
                throw ValidationException::withMessages([
                    'to_product_id' => __('SKU tujuan harus berbeda dari SKU saat ini.'),
                ]);
            }

            if (! in_array((string) $locked->status, self::ALLOWED_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'product_unit_id' => __('Unit berstatus :status tidak bisa dipindahkan SKU-nya.', [
                        'status' => $locked->status,
                    ]),
                ]);
            }

            $oldProductId = (int) $locked->product_id;
            $oldSku = (string) $fromProduct->sku;
            $oldHargaJual = round((float) $locked->harga_jual, 2);
            $newSku = (string) $toProduct->sku;
            $payload = [
                'product_id' => (int) $toProduct->id,
            ];

            $changes = [
                'sku' => ['old' => $oldSku, 'new' => $newSku],
                'product_id' => ['old' => $oldProductId, 'new' => (int) $toProduct->id],
            ];

            if ($syncSellingPrice && (float) $toProduct->selling_price > 0) {
                $newHargaJual = round((float) $toProduct->selling_price, 2);
                if (abs($oldHargaJual - $newHargaJual) > 0.001) {
                    $payload['harga_jual'] = $newHargaJual;
                    $changes['harga_jual'] = ['old' => $oldHargaJual, 'new' => $newHargaJual];
                }
            }

            $locked->update($payload);

            $transfer = ProductUnitSkuTransfer::query()->create([
                'product_unit_id' => $locked->id,
                'from_product_id' => $oldProductId,
                'to_product_id' => (int) $toProduct->id,
                'from_sku' => $oldSku,
                'to_sku' => $newSku,
                'serial_number' => (string) $locked->serial_number,
                'location_type' => $locked->location_type,
                'location_id' => $locked->location_id,
                'reason' => $reason,
                'user_id' => $user->id,
                'transferred_at' => Carbon::now(),
            ]);

            ProductUnitChangeLog::create([
                'product_unit_id' => $locked->id,
                'user_id' => $user->id,
                'changed_at' => Carbon::now(),
                'serial_snapshot' => (string) $locked->serial_number,
                'reason' => $reason,
                'changes' => $changes,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'product_unit.move_sku',
                'reference_type' => 'product_unit',
                'reference_id' => $locked->id,
                'description' => 'Pindah SKU unit '.$locked->serial_number.' dari '.$oldSku.' ke '.$newSku,
            ]);

            $locationType = (string) $locked->location_type;
            $locationId = (int) $locked->location_id;
            if ($locationType !== '' && $locationId > 0) {
                $this->stockMutationService->recalculateStockQuantityIfExists($oldProductId, $locationType, $locationId);
                $this->stockMutationService->recalculateStockQuantityIfExists((int) $toProduct->id, $locationType, $locationId);
            }

            return $transfer;
        });
    }
}
