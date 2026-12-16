<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SerialBarcodeTemp extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PRINTED = 'printed';
    public const STATUS_REGISTERED = 'registered';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'serial_number',
        'status',
        'print_count',
        'last_printed_at',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'print_count' => 'integer',
            'last_printed_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function printLogs(): HasMany
    {
        return $this->hasMany(SerialBarcodePrintLog::class, 'temp_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PRINTED => 'Sudah Cetak',
            self::STATUS_REGISTERED => 'Terdaftar Unit',
            self::STATUS_CANCELLED => 'Dibatalkan',
            default => 'Draft',
        };
    }

    public function isActiveQueue(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_PRINTED], true);
    }
}
