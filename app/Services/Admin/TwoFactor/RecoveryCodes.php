<?php

namespace App\Services\Admin\TwoFactor;

/**
 * Single-use recovery codes for two-factor sign-in (Phase 19, D1): `xxxxx-xxxxx` from an unambiguous alphabet, shown once,
 * stored only as SHA-256 hashes of the normalised code.
 */
class RecoveryCodes
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** @return list<string> plain codes (to show once) */
    public function generate(int $count = 10): array
    {
        $codes = [];
        while (count($codes) < $count) {
            $raw = '';
            for ($i = 0; $i < 10; $i++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[substr($raw, 0, 5).'-'.substr($raw, 5)] = true;
        }

        return array_keys($codes);
    }

    public function hash(string $code): string
    {
        return hash('sha256', $this->normalise($code));
    }

    /** @param  list<string>  $codes @return list<string> */
    public function hashAll(array $codes): array
    {
        return array_map(fn (string $c) => $this->hash($c), $codes);
    }

    public function looksLikeCode(string $code): bool
    {
        return strlen($this->normalise($code)) === 10;
    }

    private function normalise(string $code): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}
