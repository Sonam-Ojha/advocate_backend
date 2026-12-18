<?php

namespace Tests\Feature\Phase19\Security;

use App\Services\Security\DeviceLabel;
use App\Services\Security\NetworkMask;
use Tests\TestCase;

/** Phase 19 (D3): device labels and network masks. */
class DeviceLabelTest extends TestCase
{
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
