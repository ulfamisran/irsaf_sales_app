<?php

namespace App\Models;

use App\Models\Concerns\RecordsClientDevice;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Distribution extends Model
{
    use HasFactory;
    use RecordsClientDevice;

    public const STATUS_OPEN = 'open';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'invoice_number',
        'from_location_type',
        'from_location_id',
        'to_location_type',
        'to_location_id',
        'total',
        'total_paid',
        'notes',
        'user_id',
        'client_ip',
        'client_user_agent',
        'distribution_date',
        'status',
        'requires_authorization',
        'cancel_date',
        'cancel_user_id',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'total_paid' => 'decimal:2',
            'distribution_date' => 'date',
            'cancel_date' => 'date',
            'requires_authorization' => 'boolean',
        ];
    }

    public function isCancelled(): bool
    {
        return ($this->status ?? self::STATUS_ACTIVE) === self::STATUS_CANCELLED;
    }

    public function isPaidOff(): bool
    {
        $total = (float) $this->total;
        if ($total <= 0) {
            return true;
        }
        $paid = (float) $this->total_paid;
        if ($paid <= 0 && $this->relationLoaded('payments')) {
            $paid = (float) $this->payments->sum('amount');
        }

        return $paid >= $total - 0.02;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cancelUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_user_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(DistributionDetail::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(DistributionPayment::class);
    }

    public function stockMutations(): HasMany
    {
        return $this->hasMany(StockMutation::class);
    }

    public function proofs(): MorphMany
    {
        return $this->morphMany(TransactionProof::class, 'proofable');
    }

    public function fromLocationName(): string
    {
        return $this->locationDisplayName((string) $this->from_location_type, (int) $this->from_location_id);
    }

    public function toLocationName(): string
    {
        return $this->locationDisplayName((string) $this->to_location_type, (int) $this->to_location_id);
    }

    private function locationDisplayName(string $locationType, int $locationId): string
    {
        $type = strtolower(trim($locationType));
        if ($type === Stock::LOCATION_WAREHOUSE || $type === 'gudang') {
            return Warehouse::find($locationId)?->name ?? '#'.$locationId;
        }

        return Branch::find($locationId)?->name ?? '#'.$locationId;
    }
}
