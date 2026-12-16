<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Stock;
use Illuminate\Support\Collection;

class LocationAvailableProducts
{
    /**
     * Produk yang bisa dipakai di lokasi: stok qty > 0, atau ada unit in-stock di lokasi itu.
     *
     * @return Collection<int, object>
     */
    public static function forLocation(string $locationType, int $locationId): Collection
    {
        if ($locationId <= 0) {
            return collect();
        }

        $stockQty = Stock::query()
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('quantity', '>', 0)
            ->pluck('quantity', 'product_id');

        $unitRows = ProductUnit::query()
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->where('status', ProductUnit::STATUS_IN_STOCK)
            ->orderBy('serial_number')
            ->get(['product_id', 'serial_number', 'harga_jual']);

        $unitCounts = $unitRows->groupBy('product_id')->map->count();
        $serialsByProduct = $unitRows->groupBy('product_id')->map(
            fn (Collection $rows) => $rows->pluck('serial_number')->values()->all()
        );
        $unitsByProduct = $unitRows->groupBy('product_id')->map(
            fn (Collection $rows) => $rows->map(fn ($u) => [
                'serial_number' => (string) $u->serial_number,
                'harga_jual' => (float) ($u->harga_jual ?? 0),
            ])->values()->all()
        );

        $ids = $stockQty->keys()
            ->merge($unitCounts->keys())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Product::query()
            ->with('category')
            ->whereIn('id', $ids->all())
            ->get()
            ->map(function (Product $product) use ($stockQty, $unitCounts, $serialsByProduct, $unitsByProduct) {
                $qty = max(
                    (int) ($stockQty[$product->id] ?? 0),
                    (int) ($unitCounts[$product->id] ?? 0)
                );
                $serials = $serialsByProduct->get($product->id, []);
                $units = $unitsByProduct->get($product->id, []);
                $usesSerial = $serials !== [] || $product->requiresSerialTracking();
                $unitPrice = collect($units)->pluck('harga_jual')->first(fn ($v) => (float) $v > 0);
                $sellingPrice = (float) ($product->selling_price ?? 0);
                if ($sellingPrice <= 0 && $unitPrice) {
                    $sellingPrice = (float) $unitPrice;
                }

                return (object) [
                    'id' => (int) $product->id,
                    'category_id' => (int) ($product->category_id ?? 0),
                    'category_name' => (string) ($product->category?->name ?? '-'),
                    'sku' => (string) ($product->sku ?? ''),
                    'brand' => (string) ($product->brand ?? ''),
                    'series' => (string) ($product->series ?? ''),
                    'label' => trim(($product->sku ?? '').' - '.($product->brand ?? '').' '.($product->series ?? '')),
                    'stock_qty' => $qty,
                    'uses_serial' => $usesSerial,
                    'serials' => $serials,
                    'units' => $units,
                    'purchase_price' => $product->purchase_price,
                    'selling_price' => $sellingPrice,
                ];
            })
            ->sortBy([
                ['category_name', 'asc'],
                ['sku', 'asc'],
            ])
            ->values();
    }
}
