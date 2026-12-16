<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceMaterial extends Model
{
    use HasFactory;

    protected $fillable = [
        'service_id',
        'product_id',
        'payment_method_id',
        'name',
        'quantity',
        'serial_numbers',
        'hpp',
        'price',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'hpp' => 'decimal:2',
            'price' => 'decimal:2',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return list<string>
     */
    public function serialList(): array
    {
        $raw = trim((string) ($this->serial_numbers ?? ''));
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];

        return array_values(array_filter(array_map(
            static fn ($sn) => trim((string) $sn),
            $parts
        ), static fn ($sn) => $sn !== ''));
    }
}
