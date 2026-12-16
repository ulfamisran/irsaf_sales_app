<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerialBarcodePrintLog extends Model
{
    protected $fillable = [
        'batch_id',
        'temp_id',
        'serial_number',
        'copies',
        'template_id',
        'printed_by',
        'printed_at',
    ];

    protected function casts(): array
    {
        return [
            'copies' => 'integer',
            'printed_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(SerialBarcodePrintBatch::class, 'batch_id');
    }

    public function temp(): BelongsTo
    {
        return $this->belongsTo(SerialBarcodeTemp::class, 'temp_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(BarcodeLabelTemplate::class, 'template_id');
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }
}
