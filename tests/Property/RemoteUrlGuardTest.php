<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Services\RemoteUrlGuard;
use PHPUnit\Framework\TestCase;

class RemoteUrlGuardTest extends TestCase
{
    public function testRejectsPrivateAndReservedIpUrls(): void
    {
        $blocked = [
            'http://127.0.0.1/image.png',
            'http://10.0.0.1/image.png',
            'http://172.16.0.1/image.png',
            'http://192.168.1.1/image.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/image.png',
            'file:///etc/passwd',
        ];

        foreach ($blocked as $url) {
            $resolvedIp = null;
            self::assertFalse(RemoteUrlGuard::validate($url, $resolvedIp), $url);
            self::assertNull($resolvedIp, $url);
        }
    }

    public function testAcceptsPublicIpAndReturnsPinnedIp(): void
    {
        $resolvedIp = null;

        self::assertTrue(RemoteUrlGuard::validate('https://93.184.216.34/image.png', $resolvedIp));
        self::assertSame('93.184.216.34', $resolvedIp);
    }
}
