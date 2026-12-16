<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DeletedProductUnit;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductUnitChangeLog;
use App\Models\Stock;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductUnitDeletionService
{
    public function findBySerial(string $serial): ?ProductUnit
    {
        $serial = trim($serial);
        if ($serial === '') {
            return null;
        }

        return ProductUnit::query()
            ->with(['product.category', 'warehouse', 'branch'])
            ->where('serial_number', $serial)
            ->first();
    }

    public function locationLabel(?string $locationType, ?int $locationId, ?ProductUnit $unit = null): string
    {
        if ($locationType === Stock::LOCATION_WAREHOUSE) {
            $name = $unit?->warehouse?->name
                ?: Warehouse::query()->whereKey($locationId)->value('name');

            return $name ? 'Gudang: '.$name : 'Gudang #'.(int) $locationId;
        }

        $name = $unit?->branch?->name
            ?: Branch::query()->whereKey($locationId)->value('name');

        return $name ? 'Cabang: '.$name : 'Cabang #'.(int) $locationId;
    }

    public function assertCanDelete(User $user, ProductUnit $unit): void
    {
        if ($unit->status !== ProductUnit::STATUS_IN_STOCK) {
            throw ValidationException::withMessages([
                'serial_number' => __('Hanya unit dengan status In Stock yang dapat dihapus.'),
            ]);
        }

        if ($user->isSuperAdmin() || $user->isAdminPusat()) {
            return;
        }

        if ($unit->location_type === Stock::LOCATION_BRANCH) {
            if (! $user->canAccessBranch((int) $unit->location_id)) {
                throw ValidationException::withMessages([
                    'serial_number' => __('Anda tidak dapat menghapus unit di cabang lain.'),
                ]);
            }

            return;
        }

        if ($unit->location_type === Stock::LOCATION_WAREHOUSE) {
            if (! $user->canAccessWarehouse((int) $unit->location_id)) {
                throw ValidationException::withMessages([
                    'serial_number' => __('Anda tidak dapat menghapus unit di gudang lain.'),
                ]);
            }

            return;
        }

        throw ValidationException::withMessages([
            'serial_number' => __('Unauthorized.'),
        ]);
    }

    public function delete(ProductUnit $unit, User $user, string $reason): DeletedProductUnit
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('Alasan hapus wajib diisi.'),
            ]);
        }

        $this->assertCanDelete($user, $unit);
        $unit->loadMissing(['product.category', 'warehouse', 'branch']);
        $product = $unit->product;
        if (! $product) {
            throw ValidationException::withMessages([
                'serial_number' => __('Produk unit tidak ditemukan.'),
            ]);
        }

        return DB::transaction(function () use ($unit, $product, $user, $reason) {
            $locked = ProductUnit::query()->whereKey($unit->id)->lockForUpdate()->first();
            if (! $locked) {
                throw ValidationException::withMessages([
                    'serial_number' => __('Unit tidak ditemukan.'),
                ]);
            }
            $this->assertCanDelete($user, $locked);

            $log = DeletedProductUnit::create([
                'product_unit_id' => $locked->id,
                'product_id' => $locked->product_id,
                'serial_number' => $locked->serial_number,
                'sku' => $product->sku,
                'product_label' => trim(($product->brand ?? '').' '.($product->series ?? '')),
                'location_type' => $locked->location_type,
                'location_id' => $locked->location_id,
                'location_name' => $this->locationLabel($locked->location_type, (int) $locked->location_id, $unit),
                'status' => $locked->status,
                'reason' => $reason,
                'deleted_by' => $user->id,
                'deleted_by_name' => $user->name,
                'deleted_at' => now(),
            ]);

            $locationType = (string) $locked->location_type;
            $locationId = (int) $locked->location_id;
            $productId = (int) $locked->product_id;
            $locked->update([
                'status' => ProductUnit::STATUS_DELETED,
            ]);

            ProductUnitChangeLog::create([
                'product_unit_id' => $locked->id,
                'user_id' => $user->id,
                'changed_at' => now(),
                'serial_snapshot' => $locked->serial_number,
                'reason' => $reason,
                'changes' => [
                    'status' => [
                        'old' => ProductUnit::STATUS_IN_STOCK,
                        'new' => ProductUnit::STATUS_DELETED,
                    ],
                ],
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'product_unit.delete',
                'reference_type' => 'product_unit',
                'reference_id' => $locked->id,
                'description' => 'Hapus unit '.$locked->serial_number.' (SKU '.$product->sku.') · '.$reason,
            ]);

            $this->syncStockAfterDelete($product, $locationType, $locationId, $productId);

            return $log;
        });
    }

    public function deleteBySerial(string $serial, User $user, string $reason): DeletedProductUnit
    {
        $unit = $this->findBySerial($serial);
        if (! $unit) {
            throw ValidationException::withMessages([
                'serial_number' => __('Nomor serial tidak ditemukan.'),
            ]);
        }

        return $this->delete($unit, $user, $reason);
    }

    private function syncStockAfterDelete(Product $product, string $locationType, int $locationId, int $productId): void
    {
        $product->loadMissing('category');
        $requiresSerial = (bool) ($product->category?->requires_serial ?? true);

        if ($requiresSerial) {
            $qty = ProductUnit::query()
                ->where('product_id', $productId)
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

            return;
        }

        $stock = Stock::query()
            ->where('product_id', $productId)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->lockForUpdate()
            ->first();

        if ($stock && (int) $stock->quantity > 0) {
            $stock->decrement('quantity', 1);
        }
    }
}
