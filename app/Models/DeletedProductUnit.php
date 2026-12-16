<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeletedProductUnit extends Model
{
    protected $fillable = [
        'product_unit_id',
        'product_id',
        'serial_number',
        'sku',
        'product_label',
        'location_type',
        'location_id',
        'location_name',
        'status',
        'reason',
        'deleted_by',
        'deleted_by_name',
        'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'deleted_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function locationLabel(): string
    {
        $stored = trim((string) ($this->location_name ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return app(\App\Services\ProductUnitDeletionService::class)
            ->locationLabel($this->location_type, $this->location_id ? (int) $this->location_id : null);
    }

    public function previousStatusLabel(): string
    {
        $status = trim((string) ($this->status ?? ''));
        if ($status === '') {
            return '-';
        }

        $unit = new ProductUnit(['status' => $status]);

        return $unit->statusLabel();
    }
}
