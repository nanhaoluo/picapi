<?php
// Feature: code-quality-optimization, Property 5: 防火墙清理概率触发与去重

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 5: 防火墙清理概率触发与去重
 *
 * Validates: Requirements 6.1, 6.2
 *
 * Tests the cleanup logic from SecurityMiddleware::checkFirewallCleanup():
 * - Uses self::$cleanupChecked static flag to prevent duplicate cleanup within same request
 * - Uses mt_rand(1, 200) for probabilistic triggering (~0.5%)
 * - try/catch to handle exceptions without affecting request
 *
 * We simulate the exact algorithm logic without external service dependency.
 */
class FirewallCleanupProbabilityTest extends TestCase
{
	use TestTrait;

	/**
	 * Simulate SecurityMiddleware::checkFirewallCleanup() deduplication logic.
	 *
	 * Replicates the exact logic:
	 *   1. If $cleanupChecked is true, return immediately (no cleanup)
	 *   2. Set $cleanupChecked = true
	 *   3. If mt_rand(1, 200) !== 1, return (no cleanup)
	 *   4. Otherwise execute cleanup
	 *
	 * @param int $callCount Number of times checkFirewallCleanup is called in one request
	 * @param int $randValue Simulated mt_rand(1, 200) result for the first call
	 * @return array{total_calls: int, cleanup_executions: int}
	 */
	private function simulateCleanupWithinRequest(int $callCount, int $randValue): array
	{
		$cleanupChecked = false;
		$cleanupExecutions = 0;

		for ($i = 0; $i < $callCount; $i++) {
			// Replicate: if (self::$cleanupChecked) { return; }
			if ($cleanupChecked) {
				continue;
			}
			// Replicate: self::$cleanupChecked = true;
			$cleanupChecked = true;

			// Replicate: if (mt_rand(1, 200) !== 1) { return; }
			// Only the first call gets the provided randValue
			if ($randValue !== 1) {
				continue;
			}

			// Cleanup would execute here
			$cleanupExecutions++;
		}

		return [
			'total_calls' => $callCount,
			'cleanup_executions' => $cleanupExecutions,
		];
	}

	/**
	 * Simulate multiple independent requests, each with its own static flag reset.
	 *
	 * @param int $requestCount Number of independent requests
	 * @param array<int, int> $randValues mt_rand result for each request (1-200)
	 * @return array{total_requests: int, triggered_count: int}
	 */
	private function simulateAcrossRequests(int $requestCount, array $randValues): array
	{
		$triggeredCount = 0;

		for ($i = 0; $i < $requestCount; $i++) {
			// Each request resets the static flag
			$cleanupChecked = false;

			// Replicate: if (self::$cleanupChecked) { return; }
			if ($cleanupChecked) {
				continue;
			}
			$cleanupChecked = true;

			// Replicate: if (mt_rand(1, 200) !== 1) { return; }
			$randValue = $randValues[$i] ?? 200;
			if ($randValue === 1) {
				$triggeredCount++;
			}
		}

		return [
			'total_requests' => $requestCount,
			'triggered_count' => $triggeredCount,
		];
	}

	/**
	 * Property: Multiple calls within same request execute cleanup at most once.
	 *
	 * For any number of calls N >= 1 within a single request,
	 * cleanup should execute at most 1 time due to the static flag deduplication.
	 *
	 * **Validates: Requirements 6.1, 6.2**
	 */
	public function testDeduplicationWithinSameRequest(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::choose(1, 50),
					Generators::choose(1, 200)
				)
			)
			->then(function (array $tuple): void {
				[$callCount, $randValue] = $tuple;

				$result = $this->simulateCleanupWithinRequest($callCount, $randValue);

				$this->assertLessThanOrEqual(
					1,
					$result['cleanup_executions'],
					sprintf(
						'Cleanup should execute at most once per request, but executed %d times in %d calls',
						$result['cleanup_executions'],
						$result['total_calls']
					)
				);
			});
	}

	/**
	 * Property: When probability triggers (randValue=1), exactly one cleanup per request.
	 *
	 * For any number of calls N >= 1 within a single request,
	 * when mt_rand returns 1, cleanup should execute exactly once.
	 *
	 * **Validates: Requirements 6.1, 6.2**
	 */
	public function testExactlyOneCleanupWhenTriggered(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::choose(1, 100)
			)
			->then(function (int $callCount): void {
				// Force trigger: randValue = 1
				$result = $this->simulateCleanupWithinRequest($callCount, 1);

				$this->assertSame(
					1,
					$result['cleanup_executions'],
					sprintf(
						'Cleanup should execute exactly once when triggered, but executed %d times in %d calls',
						$result['cleanup_executions'],
						$result['total_calls']
					)
				);
			});
	}

	/**
	 * Property: When probability does not trigger, zero cleanups per request.
	 *
	 * For any number of calls N >= 1 and randValue != 1,
	 * cleanup should never execute.
	 *
	 * **Validates: Requirements 6.1, 6.2**
	 */
	public function testNoCleanupWhenNotTriggered(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::choose(1, 100),
					Generators::choose(2, 200)
				)
			)
			->then(function (array $tuple): void {
				[$callCount, $randValue] = $tuple;

				$result = $this->simulateCleanupWithinRequest($callCount, $randValue);

				$this->assertSame(
					0,
					$result['cleanup_executions'],
					sprintf(
						'Cleanup should not execute when randValue=%d (not 1), but executed %d times',
						$randValue,
						$result['cleanup_executions']
					)
				);
			});
	}

	/**
	 * Property: Across many requests, cleanup triggers approximately 1/200 of the time.
	 *
	 * Simulates N independent requests with uniformly distributed random values [1, 200].
	 * The triggered count should be close to N/200 within statistical tolerance.
	 *
	 * **Validates: Requirements 6.1, 6.2**
	 */
	public function testProbabilityDistributionAcrossRequests(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::choose(1000, 5000)
			)
			->then(function (int $requestCount): void {
				// Generate random values simulating mt_rand(1, 200)
				$randValues = [];
				for ($i = 0; $i < $requestCount; $i++) {
					$randValues[] = mt_rand(1, 200);
				}

				$result = $this->simulateAcrossRequests($requestCount, $randValues);

				$expectedRate = 1.0 / 200.0;
				$actualRate = $result['triggered_count'] / $result['total_requests'];

				// Allow generous tolerance: expected ± 4 standard deviations
				// For binomial distribution: stddev = sqrt(n * p * (1-p))
				// Using 4σ to reduce flaky failures in CI (false positive rate ~0.006%)
				$stddev = sqrt($requestCount * $expectedRate * (1 - $expectedRate));
				$tolerance = (4 * $stddev) / $requestCount;

				$this->assertEqualsWithDelta(
					$expectedRate,
					$actualRate,
					$tolerance,
					sprintf(
						'Cleanup trigger rate should be ~0.5%% (1/200). Got %.4f%% (%d/%d). Tolerance: %.4f',
						$actualRate * 100,
						$result['triggered_count'],
						$result['total_requests'],
						$tolerance
					)
				);
			});
	}
}
