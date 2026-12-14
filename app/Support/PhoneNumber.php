<?php

namespace App\Support;

/**
 * Normalizes phone numbers to E.164 (e.g. +919876543210).
 *
 * Accepts "+<country><number>", "00<country><number>", or a national number
 * (with optional leading 0) that gets the configured default country code.
 */
final class PhoneNumber
{
    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $value = preg_replace('/[\s\-().]/', '', trim($input)) ?? '';

        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        if (! str_starts_with($value, '+')) {
            $digits = ltrim($value, '0');
            if ($digits === '' || ! ctype_digit($digits)) {
                return null;
            }
            $country = (string) config('legalworkspace.auth.otp.default_country_code', '+91');
            $value = $country.$digits;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $value) === 1 ? $value : null;
    }
}
