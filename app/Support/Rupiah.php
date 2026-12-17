<?php

namespace App\Support;

class Rupiah
{
    /**
     * Parse Indonesian rupiah input into a number.
     * "100.000" is 100000, not 100. "100000.00" stays 100000.
     */
    public static function parse(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $str = trim((string) $value);
        $str = preg_replace('/^rp\.?\s*/i', '', $str) ?? $str;
        $str = trim($str);
        if ($str === '') {
            return null;
        }

        if (preg_match('/^\d+\.\d{1,2}$/', $str) === 1) {
            return round((float) $str, 2);
        }

        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $str) === 1) {
            $head = explode(',', $str)[0] ?? '';

            return (float) str_replace('.', '', $head);
        }

        if (preg_match('/^\d+,\d{1,2}$/', $str) === 1) {
            return round((float) str_replace(',', '.', $str), 2);
        }

        if (is_numeric($str) && ! str_contains($str, '.')) {
            return (float) $str;
        }

        $digits = preg_replace('/[^\d]/', '', $str);

        return ($digits !== null && $digits !== '') ? (float) $digits : null;
    }

    public static function parseOrZero(mixed $value): float
    {
        return self::parse($value) ?? 0.0;
    }
}
