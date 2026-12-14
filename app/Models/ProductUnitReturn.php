<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUnitReturn extends Model
{
    public const FUND_NONE = 'none';
    public const FUND_PAY_DISTRIBUTOR = 'pay_distributor';
    public const FUND_RECEIVE_REFUND = 'receive_refund';

    public const STATUS_WAITING = 'waiting';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'product_unit_id',
        'replacement_unit_id',
        'replacement_serial_number',
        'product_id',
        'purchase_id',
        'purchase_detail_id',
        'serial_number',
        'sku',
        'from_status',
        'to_status',
        'location_type',
        'location_id',
        'reason',
        'awaits_replacement',
        'status',
        'fund_adjustment',
        'has_fund_return',
        'fund_amount',
        'payment_method_id',
        'cash_flow_id',
        'return_date',
        'user_id',
        'returned_at',
        'replacement_received_at',
        'replacement_received_by',
        'notes',
        'cancelled_at',
        'cancel_user_id',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'awaits_replacement' => 'boolean',
            'has_fund_return' => 'boolean',
            'fund_amount' => 'decimal:2',
            'return_date' => 'date',
            'returned_at' => 'datetime',
            'replacement_received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isWaitingReplacement(): bool
    {
        return ! $this->isCancelled()
            && $this->awaits_replacement
            && $this->status === self::STATUS_WAITING
            && ! $this->replacement_unit_id;
    }

    public function statusLabel(): string
    {
        if ($this->isCancelled()) {
            return 'Dibatalkan';
        }

        return match ($this->status) {
            self::STATUS_WAITING => 'Retur yang Menunggu',
            default => 'Retur Selesai',
        };
    }

    public function typeLabel(): string
    {
        return $this->awaits_replacement ? 'Retur & Ganti Unit' : 'Retur';
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function replacementUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'replacement_unit_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function purchaseDetail(): BelongsTo
    {
        return $this->belongsTo(PurchaseDetail::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function cashFlow(): BelongsTo
    {
        return $this->belongsTo(CashFlow::class);
    }

    public function cancelUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_user_id');
    }

    public function replacementReceivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_received_by');
    }

    public function fundAdjustmentLabel(): string
    {
        return match ($this->fund_adjustment) {
            self::FUND_PAY_DISTRIBUTOR => 'Tambah Bayar Ke Distributor',
            self::FUND_RECEIVE_REFUND => 'Terima Pengurangan Dana Dari Distributor',
            default => 'Tanpa Penyesuaian Kas',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function fundAdjustmentOptions(): array
    {
        return [
            self::FUND_NONE => 'Tanpa Penyesuaian Kas',
            self::FUND_PAY_DISTRIBUTOR => 'Tambah Bayar Ke Distributor (Kas Keluar)',
            self::FUND_RECEIVE_REFUND => 'Terima Pengurangan Dana Dari Distributor (Kas Masuk)',
        ];
    }
}
