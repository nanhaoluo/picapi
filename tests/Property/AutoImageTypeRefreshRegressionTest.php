<?php

declare(strict_types=1);

namespace Tests\Property;

use PHPUnit\Framework\TestCase;

final class AutoImageTypeRefreshRegressionTest extends TestCase
{
    private function methodSource(string $className, string $methodName): string
    {
        $ref = new \ReflectionMethod($className, $methodName);
        $file = $ref->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    public function testAdminUploadKeepsEmptyTypeAsAutomaticDetection(): void
    {
        $uploadJs = file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/admin/upload.js');
        self::assertIsString($uploadJs);

        self::assertStringNotContainsString("this._getSelectedUploadType() || 'pc'", $uploadJs);
        self::assertStringContainsString("formData.append('manual_type', this._getSelectedUploadType())", $uploadJs);
        self::assertStringContainsString('manual_type: manualType || null', $uploadJs);
    }

    public function testLegacyOptimizedUploaderDoesNotDefaultAutomaticTypeToPc(): void
    {
        $optimizedJs = file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/optimized-uploader.js');
        $integrationJs = file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/upload-ui-integration.js');
        self::assertIsString($optimizedJs);
        self::assertIsString($integrationJs);

        self::assertStringNotContainsString("options.type || 'pc'", $optimizedJs);
        self::assertStringNotContainsString("typeSelect ? typeSelect.value : 'pc'", $integrationJs);
    }

    public function testRefreshReconcilesDatabaseAndFilesystemTypeFromDimensions(): void
    {
        $source = $this->methodSource(\App\Controllers\Admin\ImageController::class, 'refreshImages');

        self::assertStringContainsString('detectImageTypeFromDimensions', $source);
        self::assertStringContainsString('safeMoveFile', $source);
        self::assertStringContainsString('updateTypeAndDimensions', $source);
        self::assertStringContainsString("'type_fixed' => \$typeFixed", $source);
        self::assertStringContainsString("application/x-url-redirect", $source);
    }

    public function testImageModelUpdatesTypeAndDimensionsTogether(): void
    {
        $source = $this->methodSource(\App\Models\Image::class, 'updateTypeAndDimensions');

        self::assertStringContainsString('UPDATE images SET type = ?, width = ?, height = ?', $source);
    }
}
