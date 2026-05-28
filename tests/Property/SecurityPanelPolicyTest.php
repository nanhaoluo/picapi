<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Services\SecurityPanelPolicy;
use PHPUnit\Framework\TestCase;

class SecurityPanelPolicyTest extends TestCase
{
    public function testRejectsUnknownKeysAndInvalidRanges(): void
    {
        $policy = new SecurityPanelPolicy();

        $result = $policy->validate([
            'token_validity_minutes' => 1440,
            'unknown_setting' => true,
        ]);

        self::assertFalse($result['valid']);
        self::assertArrayHasKey('token_validity_minutes', $result['errors']);
        self::assertArrayHasKey('unknown_setting', $result['errors']);
    }

    public function testNormalizesPortableExportPayload(): void
    {
        $policy = new SecurityPanelPolicy();

        $payload = $policy->exportPayload([
            'guest_rate_limit' => '45',
            'enabled' => 'true',
            'trusted_cdn_ips' => ['203.0.113.0/24'],
        ]);

        self::assertSame('picapi.security-panel.v1', $payload['format']);
        self::assertSame(45, $payload['config']['guest_rate_limit']);
        self::assertTrue($payload['config']['enabled']);
        self::assertSame(['203.0.113.0/24'], $payload['config']['trusted_cdn_ips']);
    }

    public function testRejectsUnsafeListItems(): void
    {
        $policy = new SecurityPanelPolicy();

        $result = $policy->validate([
            'ip_blacklist' => ['10.0.0.0/8', 'not an ip'],
            'bad_user_agents' => ['sqlmap', '<script>'],
        ]);

        self::assertFalse($result['valid']);
        self::assertArrayHasKey('ip_blacklist', $result['errors']);
        self::assertArrayHasKey('bad_user_agents', $result['errors']);
    }

    public function testImportsWrappedPortableJson(): void
    {
        $policy = new SecurityPanelPolicy();

        $result = $policy->importJson(json_encode([
            'format' => 'picapi.security-panel.v1',
            'config' => [
                'token_validity_minutes' => 10,
                'cdn_mode' => true,
                'trusted_cdn_ips' => ['2001:db8::/32'],
            ],
        ]));

        self::assertTrue($result['valid']);
        self::assertSame(10, $result['config']['token_validity_minutes']);
        self::assertTrue($result['config']['cdn_mode']);
        self::assertSame(['2001:db8::/32'], $result['config']['trusted_cdn_ips']);
    }
}
