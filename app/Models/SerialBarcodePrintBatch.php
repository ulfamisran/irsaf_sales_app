<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SerialBarcodePrintBatch extends Model
{
    protected $fillable = [
        'batch_code',
        'template_id',
        'duplicates',
        'serial_count',
        'label_count',
        'printed_by',
        'printed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'duplicates' => 'integer',
            'serial_count' => 'integer',
            'label_count' => 'integer',
            'printed_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(BarcodeLabelTemplate::class, 'template_id');
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SerialBarcodePrintLog::class, 'batch_id');
    }
}
