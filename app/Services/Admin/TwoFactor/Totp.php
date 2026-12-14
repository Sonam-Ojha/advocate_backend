<?php

namespace App\Services\Admin\TwoFactor;

use InvalidArgumentException;

/**
 * Time-based one-time passwords (RFC 6238 over RFC 4226 HOTP): HMAC-SHA-1, 6 digits, 30-second steps, one step of drift
 * either way (Phase 19, D1). In-house on purpose: no package and no outside service. Secrets are RFC 4648 base32 (what
 * authenticator apps expect in the `otpauth://` URI); the raw bytes never leave this class except through `secret()`.
 */
class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    public const WINDOW = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new random secret (160 bits, the RFC 4226 recommendation), base32 without padding. */
    public function secret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    /** The time step of a Unix timestamp. */
    public function step(?int $timestamp = null): int
    {
        return intdiv($timestamp ?? now()->getTimestamp(), self::PERIOD);
    }

    /** The code for one time step (HOTP of the step counter). */
    public function code(string $base32Secret, int $step, int $digits = self::DIGITS): string
    {
        return $this->hotp(self::base32Decode($base32Secret), $step, $digits);
    }

    /**
     * The matching time step for $code within ±WINDOW of $timestamp, or null. A step at or before $afterStep (the last one
     * used) never matches, so a code cannot be used twice.
     */
    public function verify(string $base32Secret, string $code, ?int $afterStep = null, ?int $timestamp = null, int $digits = self::DIGITS): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{'.$digits.'}$/', $code)) {
            return null;
        }
        $key = self::base32Decode($base32Secret);
        $current = $this->step($timestamp);
        $match = null;
        // Compare every candidate (no early exit) so timing does not reveal which step matched.
        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            $step = $current + $offset;
            if ($step < 0 || ($afterStep !== null && $step <= $afterStep)) {
                continue;
            }
            if (hash_equals($this->hotp($key, $step, $digits), $code) && $match === null) {
                $match = $step;
            }
        }

        return $match;
    }

    /** The `otpauth://` URI an authenticator app reads (drawn as a QR code by the website). */
    public function uri(string $base32Secret, string $issuer, string $account): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $base32Secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** RFC 4226 §5.3: dynamic truncation of HMAC-SHA-1(key, counter). */
    private function hotp(string $key, int $counter, int $digits): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $bytes === '' ? '' : $out;
    }

    public static function base32Decode(string $base32): string
    {
        $base32 = strtoupper(preg_replace('/[\s=-]+/', '', $base32) ?? '');
        if ($base32 === '' || strspn($base32, self::ALPHABET) !== strlen($base32)) {
            throw new InvalidArgumentException('Invalid base32 secret.');
        }
        $bits = '';
        foreach (str_split($base32) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
