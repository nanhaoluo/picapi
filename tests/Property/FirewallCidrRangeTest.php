<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Core\Firewall;
use PHPUnit\Framework\TestCase;

class FirewallCidrRangeTest extends TestCase
{
    public function testPrivateCidrProxyRangeMatches(): void
    {
        $method = new \ReflectionMethod(Firewall::class, 'isInTrustedRange');
        $method->setAccessible(true);

        $firewall = Firewall::getInstance();

        self::assertTrue($method->invoke($firewall, '192.168.1.25', ['192.168.1.0/24']));
        self::assertFalse($method->invoke($firewall, '192.168.2.25', ['192.168.1.0/24']));
    }

    public function testIpv6CidrRangeMatches(): void
    {
        $method = new \ReflectionMethod(Firewall::class, 'isInTrustedRange');
        $method->setAccessible(true);

        $firewall = Firewall::getInstance();

        self::assertTrue($method->invoke($firewall, '2001:db8::10', ['2001:db8::/32']));
        self::assertFalse($method->invoke($firewall, '2001:db9::10', ['2001:db8::/32']));
    }
}
