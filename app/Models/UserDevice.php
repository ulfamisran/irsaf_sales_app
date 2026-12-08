<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class UserDevice extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REVOKED = 'revoked';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'device_uuid',
        'credential_hash',
        'device_name',
        'device_type',
        'operating_system',
        'browser',
        'user_agent',
        'status',
        'approved_by',
        'approved_at',
        'last_login_at',
    ];

    protected $hidden = [
        'credential_hash',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public static function pendingCount(): int
    {
        if (! Schema::hasTable('user_devices')) {
            return 0;
        }

        return static::query()->where('status', self::PENDING)->count();
    }
}
