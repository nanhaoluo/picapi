<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Controllers\AuthController;
use App\Controllers\ImageController;
use App\Models\Image;
use PHPUnit\Framework\TestCase;

final class RandomImageServeTypeRegressionTest extends TestCase
{
    private function newControllerWithoutDatabase(): ImageController
    {
        $image = (new \ReflectionClass(Image::class))->newInstanceWithoutConstructor();

        return new ImageController(new AuthController(), $image);
    }

    private function invokeResolveServedImageType(array $image, string $requestedType): string
    {
        $method = new \ReflectionMethod(ImageController::class, 'resolveServedImageType');
        $method->setAccessible(true);

        return $method->invoke($this->newControllerWithoutDatabase(), $image, $requestedType);
    }

    private function methodSource(string $methodName): string
    {
        $ref = new \ReflectionMethod(ImageController::class, $methodName);
        $file = $ref->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    public function testServeRandomResultResolvesActualImageTypeBeforeRecording(): void
    {
        $source = $this->methodSource('serveRandomResult');

        self::assertStringContainsString(
            '$actualType = $this->resolveServedImageType($image, $type);',
            $source
        );
        self::assertStringContainsString(
            '$this->recordAccess($userId, $endpoint, $actualType, $image[\'hash\'] ?? null);',
            $source
        );
        self::assertStringContainsString(
            '$this->serveImageOrRedirect($username, $actualType, $image);',
            $source
        );
    }

    public function testServeTypePrefersImageRecordTypeAfterAdaptiveFallback(): void
    {
        self::assertSame(
            'pc',
            $this->invokeResolveServedImageType(['type' => 'pc'], 'mobile')
        );
    }

    public function testServeTypeFallsBackWhenLegacyImageRecordHasNoType(): void
    {
        self::assertSame(
            'mobile',
            $this->invokeResolveServedImageType(['hash' => 'legacy_hash'], 'mobile')
        );
    }

    public function testServeTypeNeverReturnsNullForInvalidLegacyData(): void
    {
        self::assertSame(
            'pc',
            $this->invokeResolveServedImageType(['type' => null], 'legacy')
        );
    }
}
