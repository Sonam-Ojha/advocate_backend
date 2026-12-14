<?php

namespace Tests\Feature\Phase19\Security;

use App\Services\Admin\TwoFactor\RecoveryCodes;
use App\Services\Admin\TwoFactor\Totp;
use App\Services\Security\DeviceLabel;
use App\Services\Security\NetworkMask;
use Tests\TestCase;

/** Phase 19 (D1, D3): the in-house TOTP against the RFC 6238 vectors, recovery codes, device labels and network masks. */
class TotpTest extends TestCase
{
    /** RFC 6238 Appendix B, SHA-1, secret "12345678901234567890". */
    public function test_rfc_6238_sha1_test_vectors(): void
    {
        $totp = new Totp;
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
            2000000000 => '69279037', 20000000000 => '65353130'];
        foreach ($vectors as $time => $code) {
            $this->assertSame($code, $totp->code($secret, $totp->step($time), 8), "T={$time}");
            // Six digits (what authenticator apps show) are the last six of the same value.
            $this->assertSame(substr($code, -6), $totp->code($secret, $totp->step($time)), "T={$time} (6 digits)");
            $this->assertSame($totp->step($time), $totp->verify($secret, $code, null, $time, 8));
        }
    }

    public function test_one_step_of_drift_is_accepted_and_used_steps_never_again(): void
    {
        $totp = new Totp;
        $secret = $totp->secret();
        $this->assertSame(32, strlen($secret));
        $now = 1_700_000_000;
        $step = $totp->step($now);

        $this->assertSame($step - 1, $totp->verify($secret, $totp->code($secret, $step - 1), null, $now));
        $this->assertSame($step + 1, $totp->verify($secret, $totp->code($secret, $step + 1), null, $now));
        $this->assertNull($totp->verify($secret, $totp->code($secret, $step - 2), null, $now));
        $this->assertNull($totp->verify($secret, $totp->code($secret, $step + 2), null, $now));
        // Replay: a step at or before the last used one never matches.
        $this->assertNull($totp->verify($secret, $totp->code($secret, $step), $step, $now));
        $this->assertNull($totp->verify($secret, 'abcdef', null, $now));
        $this->assertNull($totp->verify($secret, '12345', null, $now));
        $this->assertSame($step, $totp->verify($secret, ' '.substr($totp->code($secret, $step), 0, 3).' '.substr($totp->code($secret, $step), 3), null, $now));

        $bytes = random_bytes(20);
        $this->assertSame($bytes, Totp::base32Decode(Totp::base32Encode($bytes)));
        $uri = $totp->uri($secret, 'Workspace Test', 'admin@example.test');
        $this->assertStringStartsWith('otpauth://totp/Workspace%20Test:admin%40example.test?secret='.$secret, $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function test_recovery_codes_are_unique_and_hashed_after_normalising(): void
    {
        $codes = new RecoveryCodes;
        $list = $codes->generate(10);
        $this->assertCount(10, array_unique($list));
        foreach ($list as $code) {
            $this->assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $code);
        }
        $this->assertSame($codes->hash('abcde-fghjk'), $codes->hash(' ABCDE FGHJK '));
        $this->assertSame(64, strlen($codes->hash('abcde-fghjk')));
        $this->assertFalse($codes->looksLikeCode('123'));
    }

    public function test_device_labels_and_network_masks(): void
    {
        $this->assertSame('Chrome · Windows', DeviceLabel::fromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        $this->assertSame('Edge · Windows', DeviceLabel::fromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0'));
        $this->assertSame('Safari · iOS', DeviceLabel::fromUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Firefox · Linux', DeviceLabel::fromUserAgent('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        $this->assertSame('App · Android', DeviceLabel::fromUserAgent('okhttp/4.12.0'));
        $this->assertSame('Unknown device', DeviceLabel::fromUserAgent(null));

        $this->assertSame('203.0.113.0/24', NetworkMask::mask('203.0.113.77'));
        $this->assertSame('2001:db8:85a3::/48', NetworkMask::mask('2001:0db8:85a3:0000:0000:8a2e:0370:7334'));
        $this->assertSame('192.0.2.0/24', NetworkMask::mask('::ffff:192.0.2.9'));
        $this->assertNull(NetworkMask::mask('not-an-ip'));
        $this->assertNull(NetworkMask::mask(null));
    }
}
