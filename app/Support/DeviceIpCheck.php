<?php

namespace App\Support;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Schema;

class DeviceIpCheck
{
    public const KEY = 'device_ip_check_enabled';

    private static ?bool $cached = null;

    public static function enabled(): bool
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        if (! Schema::hasTable('app_settings')) {
            return self::$cached = true;
        }

        $value = AppSetting::query()->where('key', self::KEY)->value('value');
        if (! is_string($value) || $value === '') {
            return self::$cached = true;
        }

        return self::$cached = $value === '1';
    }

    public static function save(bool $enabled): void
    {
        AppSetting::query()->updateOrCreate(
            ['key' => self::KEY],
            ['value' => $enabled ? '1' : '0']
        );
        self::$cached = $enabled;
    }
}
