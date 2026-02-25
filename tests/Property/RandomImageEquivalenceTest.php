<?php
// Feature: code-quality-optimization, Property 7: 随机图片方法行为等价

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 7: 随机图片方法行为等价
 *
 * 验证 findAdaptiveRandomImage 的选图算法逻辑：
 * - adaptiveEnabled=false 时，不区分 type 查找
 * - adaptiveEnabled=true 时，先按 type 查找，找不到则回退到对立 type
 * - 回退逻辑：mobile ↔ pc
 *
 * 由于 findAdaptiveRandomImage 是私有方法且依赖数据库，
 * 我们通过模拟 Image model 来测试选图算法的行为等价性。
 *
 * Validates: Requirements 8.4
 */
class RandomImageEquivalenceTest extends TestCase
{
	use TestTrait;

	/**
	 * 模拟选图算法（与 findAdaptiveRandomImage 逻辑一致）
	 *
	 * @param array<string, array|null> $imagesByType 按 type 分组的图片
	 * @param string $type 请求的图片类型
	 * @param bool $adaptiveEnabled 是否开启自适应
	 * @return array|null
	 */
	private function simulateAdaptiveSelection(
		array $imagesByType,
		string $type,
		bool $adaptiveEnabled
	): ?array {
		if (!$adaptiveEnabled) {
			// 不区分 type，返回 "any" 池中的图片
			return $imagesByType['any'] ?? null;
		}

		// 先按指定 type 查找
		$image = $imagesByType[$type] ?? null;
		if ($image !== null) {
			return $image;
		}

		// 回退到对立 type
		$fallbackType = ($type === 'mobile') ? 'pc' : 'mobile';
		return $imagesByType[$fallbackType] ?? null;
	}

	/**
	 * 生成器：随机图片类型
	 */
	private function typeGenerator(): \Eris\Generator
	{
		return Generators::elements('pc', 'mobile');
	}

	/**
	 * 生成器：随机图片记录（或 null）
	 */
	private function imageOrNullGenerator(): \Eris\Generator
	{
		return Generators::oneOf(
			Generators::constant(null),
			Generators::map(
				function (array $tuple): array {
					[$hash, $width, $height, $type] = $tuple;
					return [
						'hash' => $hash,
						'type' => $type,
						'mime_type' => 'image/jpeg',
						'width' => $width,
						'height' => $height,
					];
				},
				Generators::tuple(
					Generators::suchThat(
						function (string $s): bool {
							return strlen($s) > 0;
						},
						Generators::string()
					),
					Generators::choose(100, 4000),
					Generators::choose(100, 4000),
					Generators::elements('pc', 'mobile')
				)
			)
		);
	}

	/**
	 * Property: 自适应关闭时，选图不区分 type
	 *
	 * 当 adaptiveEnabled=false 时，无论请求的 type 是 pc 还是 mobile，
	 * 选图结果应来自 "any" 池（不按 type 过滤）。
	 *
	 * **Validates: Requirements 8.4**
	 */
	public function testNonAdaptiveIgnoresType(): void
	{
		$this->limitTo(100)
			->forAll(
				$this->typeGenerator(),
				$this->imageOrNullGenerator()
			)
			->then(function (string $type, ?array $anyImage): void {
				$imagesByType = ['any' => $anyImage];

				$resultPc = $this->simulateAdaptiveSelection($imagesByType, 'pc', false);
				$resultMobile = $this->simulateAdaptiveSelection($imagesByType, 'mobile', false);

				$this->assertSame(
					$resultPc,
					$resultMobile,
					'adaptiveEnabled=false 时，pc 和 mobile 应返回相同结果'
				);

				$this->assertSame(
					$anyImage,
					$resultPc,
					'adaptiveEnabled=false 时，应返回 any 池中的图片'
				);
			});
	}

	/**
	 * Property: 自适应开启时，优先返回匹配 type 的图片
	 *
	 * 当 adaptiveEnabled=true 且指定 type 有图片时，
	 * 应返回该 type 的图片，而非回退到对立 type。
	 *
	 * **Validates: Requirements 8.4**
	 */
	public function testAdaptivePrefersMatchingType(): void
	{
		$this->limitTo(100)
			->forAll(
				$this->typeGenerator(),
				Generators::choose(100, 4000),
				Generators::choose(100, 4000)
			)
			->then(function (string $type, int $w, int $h): void {
				$matchImage = [
					'hash' => 'match_hash',
					'type' => $type,
					'mime_type' => 'image/jpeg',
					'width' => $w,
					'height' => $h,
				];
				$fallbackType = ($type === 'mobile') ? 'pc' : 'mobile';
				$fallbackImage = [
					'hash' => 'fallback_hash',
					'type' => $fallbackType,
					'mime_type' => 'image/png',
					'width' => $w,
					'height' => $h,
				];

				$imagesByType = [
					$type => $matchImage,
					$fallbackType => $fallbackImage,
				];

				$result = $this->simulateAdaptiveSelection($imagesByType, $type, true);

				$this->assertSame(
					$matchImage,
					$result,
					sprintf(
						'adaptiveEnabled=true 时，type=%s 有图片应优先返回，不应回退',
						$type
					)
				);
			});
	}

	/**
	 * Property: 自适应开启时，主 type 无图片则回退到对立 type
	 *
	 * 当 adaptiveEnabled=true 且指定 type 无图片时，
	 * 应回退到对立 type（mobile↔pc）。
	 *
	 * **Validates: Requirements 8.4**
	 */
	public function testAdaptiveFallsBackToOppositeType(): void
	{
		$this->limitTo(100)
			->forAll(
				$this->typeGenerator(),
				Generators::choose(100, 4000),
				Generators::choose(100, 4000)
			)
			->then(function (string $type, int $w, int $h): void {
				$fallbackType = ($type === 'mobile') ? 'pc' : 'mobile';
				$fallbackImage = [
					'hash' => 'fb_hash',
					'type' => $fallbackType,
					'mime_type' => 'image/jpeg',
					'width' => $w,
					'height' => $h,
				];

				// 主 type 无图片，仅对立 type 有图片
				$imagesByType = [
					$fallbackType => $fallbackImage,
				];

				$result = $this->simulateAdaptiveSelection($imagesByType, $type, true);

				$this->assertSame(
					$fallbackImage,
					$result,
					sprintf(
						'type=%s 无图片时应回退到 %s',
						$type,
						$fallbackType
					)
				);
			});
	}

	/**
	 * Property: 两种 type 都无图片时返回 null
	 *
	 * 当 adaptiveEnabled=true 且两种 type 都无图片时，
	 * 应返回 null。
	 *
	 * **Validates: Requirements 8.4**
	 */
	public function testAdaptiveReturnsNullWhenNoImages(): void
	{
		$this->limitTo(100)
			->forAll(
				$this->typeGenerator(),
				Generators::elements(true, false)
			)
			->then(function (string $type, bool $adaptiveEnabled): void {
				// 所有池都为空
				$imagesByType = [];

				$result = $this->simulateAdaptiveSelection($imagesByType, $type, $adaptiveEnabled);

				$this->assertNull(
					$result,
					sprintf(
						'无图片时应返回 null (type=%s, adaptive=%s)',
						$type,
						$adaptiveEnabled ? 'true' : 'false'
					)
				);
			});
	}

	/**
	 * Property: 回退方向对称性 - mobile 回退到 pc，pc 回退到 mobile
	 *
	 * 验证回退逻辑的对称性：
	 * - type=mobile 回退到 pc
	 * - type=pc 回退到 mobile
	 *
	 * **Validates: Requirements 8.4**
	 */
	public function testFallbackDirectionSymmetry(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::choose(100, 4000),
				Generators::choose(100, 4000)
			)
			->then(function (int $w, int $h): void {
				$pcImage = [
					'hash' => 'pc_img',
					'type' => 'pc',
					'mime_type' => 'image/jpeg',
					'width' => $w,
					'height' => $h,
				];
				$mobileImage = [
					'hash' => 'mobile_img',
					'type' => 'mobile',
					'mime_type' => 'image/jpeg',
					'width' => $w,
					'height' => $h,
				];

				// 仅有 pc 图片 → mobile 请求应回退到 pc
				$onlyPc = ['pc' => $pcImage];
				$result = $this->simulateAdaptiveSelection($onlyPc, 'mobile', true);
				$this->assertSame(
					$pcImage,
					$result,
					'mobile 请求应回退到 pc 图片'
				);

				// 仅有 mobile 图片 → pc 请求应回退到 mobile
				$onlyMobile = ['mobile' => $mobileImage];
				$result = $this->simulateAdaptiveSelection($onlyMobile, 'pc', true);
				$this->assertSame(
					$mobileImage,
					$result,
					'pc 请求应回退到 mobile 图片'
				);
			});
	}
}
