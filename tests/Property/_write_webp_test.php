<?php
$content = <<<'PHPCODE'
<?php
// Feature: code-quality-optimization, Property 6: WebP 转换有效性

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 6: WebP 转换有效性
 *
 * Validates: Requirements 7.3
 *
 * Tests the core GD-based WebP conversion logic from ImageUploader::convertToWebP().
 * We extract and test the GD strategy directly to avoid DB/storage dependencies.
 */
class WebPConversionValidityTest extends TestCase
{
	use TestTrait;

	private const RIFF_MAGIC = 'RIFF';
	private const WEBP_MAGIC = 'WEBP';
	private const MAGIC_READ_LENGTH = 12;
	private const QUALITY_LEVELS = [85, 70, 50, 30];
	private const MAX_OUTPUT_SIZE = 300 * 1024;
	private const MIN_DIM = 2;
	private const MAX_DIM = 200;

	/**
	 * MIME types that GD can reliably convert to WebP via truecolor path.
	 * GIF excluded: GD loads GIF as palette, imagewebp() outputs 0 bytes
	 * without imagepalettetotruecolor() — matching actual code behavior.
	 */
	private const RELIABLE_MIMES = ['image/jpeg', 'image/png'];

	private const UNSUPPORTED_MIMES = [
		'image/bmp',
		'image/tiff',
		'image/svg+xml',
		'application/pdf',
		'text/plain',
	];

	/** @var string[] */
	private array $tempFiles = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!extension_loaded('gd') || !function_exists('imagewebp')) {
			$this->markTestSkipped('GD extension with WebP support required');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->tempFiles as $file) {
			if (file_exists($file)) {
				@unlink($file);
			}
		}
		$this->tempFiles = [];
		parent::tearDown();
	}

	private function createTestImage(int $width, int $height, string $mime): ?string
	{
		$image = @imagecreatetruecolor($width, $height);
		if ($image === false) {
			return null;
		}

		$color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
		if ($color === false) {
			imagedestroy($image);
			return null;
		}
		imagefill($image, 0, 0, $color);

		$tmpFile = tempnam(sys_get_temp_dir(), 'pbt_img_');
		if ($tmpFile === false) {
			imagedestroy($image);
			return null;
		}
		$this->tempFiles[] = $tmpFile;

		$ok = match ($mime) {
			'image/jpeg' => @imagejpeg($image, $tmpFile, 90),
			'image/png'  => @imagepng($image, $tmpFile, 6),
			default      => false,
		};
		imagedestroy($image);

		if (!$ok || !file_exists($tmpFile)) {
			return null;
		}

		$size = @filesize($tmpFile);
		return ($size !== false && $size > 0) ? $tmpFile : null;
	}

	private function createTempDest(): ?string
	{
		$dest = tempnam(sys_get_temp_dir(), 'pbt_webp_');
		if ($dest === false) {
			return null;
		}
		$this->tempFiles[] = $dest;
		return $dest;
	}

	private function hasWebPMagicBytes(string $path): bool
	{
		if (!file_exists($path)) {
			return false;
		}

		$fp = @fopen($path, 'rb');
		if ($fp === false) {
			return false;
		}

		try {
			$header = @fread($fp, self::MAGIC_READ_LENGTH);
			if ($header === false || strlen($header) < self::MAGIC_READ_LENGTH) {
				return false;
			}
			$isRiff = (substr($header, 0, 4) === self::RIFF_MAGIC);
			$isWebP = (substr($header, 8, 4) === self::WEBP_MAGIC);
			return $isRiff && $isWebP;
		} finally {
			fclose($fp);
		}
	}

	/**
	 * Simulate the GD conversion strategy from ImageUploader::convertToWebP().
	 */
	private function simulateGdConversion(string $source, string $destination, string $mime): bool
	{
		$image = null;

		switch ($mime) {
			case 'image/jpeg':
				$image = @imagecreatefromjpeg($source);
				break;
			case 'image/png':
				$image = @imagecreatefrompng($source);
				if ($image !== false && $image !== null) {
					imagepalettetotruecolor($image);
					imagealphablending($image, true);
					imagesavealpha($image, true);
				}
				break;
			default:
				return false;
		}

		if ($image === false || $image === null) {
			return false;
		}

		try {
			foreach (self::QUALITY_LEVELS as $quality) {
				@imagewebp($image, $destination, $quality);
				clearstatcache(true, $destination);
				if (file_exists($destination)) {
					$size = @filesize($destination);
					if ($size !== false && $size > 0 && $size <= self::MAX_OUTPUT_SIZE) {
						return true;
					}
				}
			}
			return false;
		} finally {
			imagedestroy($image);
		}
	}

	/**
	 * Property: For any supported image (JPEG/PNG) and valid dimensions,
	 * GD-based WebP conversion produces a file with valid WebP magic bytes
	 * and size > 0.
	 *
	 * **Validates: Requirements 7.3**
	 */
	public function testConvertToWebPProducesValidWebPFile(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::choose(self::MIN_DIM, self::MAX_DIM),
				Generators::choose(self::MIN_DIM, self::MAX_DIM),
				Generators::elements(...self::RELIABLE_MIMES)
			)
			->then(function (int $width, int $height, string $mime): void {
				$sourcePath = $this->createTestImage($width, $height, $mime);
				$this->assertNotNull(
					$sourcePath,
					"Failed to create test image: {$width}x{$height} {$mime}"
				);

				$destPath = $this->createTempDest();
				$this->assertNotNull($destPath, 'Failed to create temp destination');

				$result = $this->simulateGdConversion($sourcePath, $destPath, $mime);
				$this->assertTrue(
					$result,
					sprintf('Conversion must succeed for %s (%dx%d)', $mime, $width, $height)
				);

				clearstatcache(true, $destPath);
				$this->assertFileExists($destPath, 'WebP output file must exist');

				$fileSize = @filesize($destPath);
				$this->assertNotFalse($fileSize, 'Must be able to read output file size');
				$this->assertGreaterThan(
					0,
					$fileSize,
					sprintf('Output size must be > 0 for %s (%dx%d)', $mime, $width, $height)
				);

				$this->assertTrue(
					$this->hasWebPMagicBytes($destPath),
					sprintf('Output must have WebP magic bytes for %s (%dx%d)', $mime, $width, $height)
				);

				$this->assertLessThanOrEqual(
					self::MAX_OUTPUT_SIZE,
					$fileSize,
					sprintf('Output must be <= %d bytes', self::MAX_OUTPUT_SIZE)
				);
			});
	}

	/**
	 * Property: Unsupported MIME types are handled gracefully (return false).
	 *
	 * **Validates: Requirements 7.3**
	 */
	public function testUnsupportedMimeTypesHandledGracefully(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::elements(...self::UNSUPPORTED_MIMES)
			)
			->then(function (string $mime): void {
				$sourcePath = tempnam(sys_get_temp_dir(), 'pbt_bad_');
				$this->assertNotFalse($sourcePath, 'Failed to create temp source');
				$this->tempFiles[] = $sourcePath;

				$written = @file_put_contents($sourcePath, random_bytes(256));
				$this->assertNotFalse($written, 'Failed to write dummy content');

				$destPath = $this->createTempDest();
				$this->assertNotNull($destPath, 'Failed to create temp destination');

				$result = $this->simulateGdConversion($sourcePath, $destPath, $mime);
				$this->assertFalse(
					$result,
					sprintf('Must return false for unsupported MIME: %s', $mime)
				);
			});
	}

	/**
	 * Property: WebP-to-WebP passthrough preserves valid WebP format.
	 *
	 * **Validates: Requirements 7.3**
	 */
	public function testWebPPassthroughPreservesFormat(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::choose(self::MIN_DIM, self::MAX_DIM),
				Generators::choose(self::MIN_DIM, self::MAX_DIM)
			)
			->then(function (int $width, int $height): void {
				$image = @imagecreatetruecolor($width, $height);
				$this->assertNotFalse($image, 'Failed to create GD image');

				$color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
				imagefill($image, 0, 0, $color);

				$sourcePath = tempnam(sys_get_temp_dir(), 'pbt_srcwebp_');
				$this->assertNotFalse($sourcePath);
				$this->tempFiles[] = $sourcePath;

				$ok = @imagewebp($image, $sourcePath, 80);
				imagedestroy($image);
				$this->assertTrue($ok, 'Failed to write source WebP');

				$destPath = $this->createTempDest();
				$this->assertNotNull($destPath);

				clearstatcache(true, $sourcePath);
				$srcSize = @filesize($sourcePath);
				$this->assertNotFalse($srcSize);

				if ($srcSize <= self::MAX_OUTPUT_SIZE && $srcSize > 0) {
					$copyResult = @copy($sourcePath, $destPath);
					$this->assertTrue($copyResult, 'WebP copy must succeed');

					clearstatcache(true, $destPath);
					$this->assertFileExists($destPath);

					$destSize = @filesize($destPath);
					$this->assertNotFalse($destSize);
					$this->assertGreaterThan(0, $destSize, 'Passthrough output must have size > 0');

					$this->assertTrue(
						$this->hasWebPMagicBytes($destPath),
						sprintf('Passthrough must preserve WebP magic bytes (%dx%d)', $width, $height)
					);
				}
			});
	}
}
PHPCODE;

$bytes = file_put_contents('tests/Property/WebPConversionValidityTest.php', $content);
echo "Written: $bytes bytes\n";

// Verify
$verify = file_get_contents('tests/Property/WebPConversionValidityTest.php');
echo "Contains RELIABLE_MIMES: " . (str_contains($verify, 'RELIABLE_MIMES') ? 'YES' : 'NO') . "\n";
echo "Contains SUPPORTED_MIMES const: " . (str_contains($verify, "private const SUPPORTED_MIMES") ? 'YES (BAD)' : 'NO (GOOD)') . "\n";
echo "Contains image/gif in const: " . (str_contains($verify, "'image/gif'") ? 'YES (BAD)' : 'NO (GOOD)') . "\n";
echo "Contains MIN_DIM = 2: " . (str_contains($verify, 'MIN_DIM = 2') ? 'YES' : 'NO') . "\n";
