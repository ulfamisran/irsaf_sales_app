<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BarcodeLabelTemplate extends Model
{
    protected $fillable = [
        'name',
        'width_mm',
        'height_mm',
        'is_active',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'width_mm' => 'decimal:2',
            'height_mm' => 'decimal:2',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    public function printLogs(): HasMany
    {
        return $this->hasMany(SerialBarcodePrintLog::class, 'template_id');
    }

    public function sizeLabel(): string
    {
        return rtrim(rtrim(number_format((float) $this->width_mm, 2, '.', ''), '0'), '.')
            .'×'
            .rtrim(rtrim(number_format((float) $this->height_mm, 2, '.', ''), '0'), '.')
            .' mm';
    }
}
