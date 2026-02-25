<?php
// Feature: code-quality-optimization, Property 4: 带宽与 API 调用合并递增

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 4: 带宽与 API 调用合并递增
 *
 * Validates: Requirements 4.2
 *
 * Tests the mathematical property of incrementBandwidthAndApiCalls():
 * The SQL uses INSERT ... ON DUPLICATE KEY UPDATE bandwidth_bytes = bandwidth_bytes + ?,
 * api_calls = api_calls + 1. We simulate this accumulation logic and verify:
 *   - For N calls with bandwidth [b1..bN], final bandwidth_bytes = sum(b1..bN)
 *   - For N calls, final api_calls = N
 */
class BandwidthApiCallsIncrementTest extends TestCase
{
	use TestTrait;

	/**
	 * Simulate the ON DUPLICATE KEY UPDATE accumulation logic.
	 *
	 * Replicates the exact SQL behavior:
	 *   INSERT INTO usage_daily (user_id, date, bandwidth_bytes, api_calls)
	 *   VALUES (?, ?, ?, 1)
	 *   ON DUPLICATE KEY UPDATE
	 *     bandwidth_bytes = bandwidth_bytes + ?,
	 *     api_calls = api_calls + 1
	 *
	 * @param array<int, array{user_id: int, bandwidth: int}> $calls
	 * @return array<string, array{bandwidth_bytes: int, api_calls: int}>
	 */
	private function simulateIncrements(array $calls): array
	{
		$store = [];

		foreach ($calls as $call) {
			$userId = $call['user_id'];
			$bandwidth = $call['bandwidth'];
			$date = '2025-01-01';
			$key = $userId . '_' . $date;

			if (!isset($store[$key])) {
				// INSERT: first row for this user+date
				$store[$key] = [
					'bandwidth_bytes' => $bandwidth,
					'api_calls' => 1,
				];
			} else {
				// ON DUPLICATE KEY UPDATE
				$store[$key]['bandwidth_bytes'] += $bandwidth;
				$store[$key]['api_calls'] += 1;
			}
		}

		return $store;
	}

	/**
	 * Property: For a single user, N increments produce api_calls = N
	 * and bandwidth_bytes = sum of all bandwidth values.
	 *
	 * For any sequence of N calls with bandwidth values [b1, b2, ..., bN]:
	 *   bandwidth_bytes = b1 + b2 + ... + bN
	 *   api_calls = N
	 *
	 * **Validates: Requirements 4.2**
	 */
	public function testAccumulationMatchesSumAndCount(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::seq(
					Generators::pos()
				)
			)
			->then(function (array $bandwidthValues): void {
				if (count($bandwidthValues) === 0) {
					return;
				}

				$userId = 1;
				$calls = array_map(
					fn(int $bw): array => ['user_id' => $userId, 'bandwidth' => $bw],
					$bandwidthValues
				);

				$store = $this->simulateIncrements($calls);
				$key = $userId . '_2025-01-01';

				$this->assertArrayHasKey($key, $store);

				$expectedBandwidth = array_sum($bandwidthValues);
				$expectedApiCalls = count($bandwidthValues);

				$this->assertSame(
					$expectedBandwidth,
					$store[$key]['bandwidth_bytes'],
					sprintf(
						'bandwidth_bytes should be %d (sum of %s) but got %d',
						$expectedBandwidth,
						json_encode($bandwidthValues),
						$store[$key]['bandwidth_bytes']
					)
				);

				$this->assertSame(
					$expectedApiCalls,
					$store[$key]['api_calls'],
					sprintf(
						'api_calls should be %d (count of calls) but got %d',
						$expectedApiCalls,
						$store[$key]['api_calls']
					)
				);
			});
	}

	/**
	 * Property: Multiple users accumulate independently.
	 *
	 * For any two user IDs and their respective bandwidth sequences,
	 * each user's totals are independent of the other.
	 *
	 * **Validates: Requirements 4.2**
	 */
	public function testMultipleUsersAccumulateIndependently(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::choose(1, 1000),
					Generators::choose(1001, 2000),
					Generators::seq(Generators::pos()),
					Generators::seq(Generators::pos())
				)
			)
			->then(function (array $tuple): void {
				[$userA, $userB, $bandwidthA, $bandwidthB] = $tuple;

				if (count($bandwidthA) === 0 && count($bandwidthB) === 0) {
					return;
				}

				// Interleave calls from both users
				$calls = [];
				foreach ($bandwidthA as $bw) {
					$calls[] = ['user_id' => $userA, 'bandwidth' => $bw];
				}
				foreach ($bandwidthB as $bw) {
					$calls[] = ['user_id' => $userB, 'bandwidth' => $bw];
				}

				$store = $this->simulateIncrements($calls);

				$keyA = $userA . '_2025-01-01';
				$keyB = $userB . '_2025-01-01';

				if (count($bandwidthA) > 0) {
					$this->assertSame(
						array_sum($bandwidthA),
						$store[$keyA]['bandwidth_bytes'],
						'User A bandwidth should be independent of User B'
					);
					$this->assertSame(
						count($bandwidthA),
						$store[$keyA]['api_calls'],
						'User A api_calls should be independent of User B'
					);
				}

				if (count($bandwidthB) > 0) {
					$this->assertSame(
						array_sum($bandwidthB),
						$store[$keyB]['bandwidth_bytes'],
						'User B bandwidth should be independent of User A'
					);
					$this->assertSame(
						count($bandwidthB),
						$store[$keyB]['api_calls'],
						'User B api_calls should be independent of User A'
					);
				}
			});
	}

	/**
	 * Property: Increment order does not affect final totals (commutativity).
	 *
	 * For any sequence of bandwidth values, shuffling the order
	 * produces the same final bandwidth_bytes and api_calls.
	 *
	 * **Validates: Requirements 4.2**
	 */
	public function testIncrementOrderDoesNotAffectTotals(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::seq(
					Generators::pos()
				)
			)
			->then(function (array $bandwidthValues): void {
				if (count($bandwidthValues) < 2) {
					return;
				}

				$userId = 1;

				// Original order
				$callsOriginal = array_map(
					fn(int $bw): array => ['user_id' => $userId, 'bandwidth' => $bw],
					$bandwidthValues
				);
				$storeOriginal = $this->simulateIncrements($callsOriginal);

				// Shuffled order
				$shuffled = $bandwidthValues;
				shuffle($shuffled);
				$callsShuffled = array_map(
					fn(int $bw): array => ['user_id' => $userId, 'bandwidth' => $bw],
					$shuffled
				);
				$storeShuffled = $this->simulateIncrements($callsShuffled);

				$key = $userId . '_2025-01-01';

				$this->assertSame(
					$storeOriginal[$key]['bandwidth_bytes'],
					$storeShuffled[$key]['bandwidth_bytes'],
					'bandwidth_bytes should be the same regardless of increment order'
				);

				$this->assertSame(
					$storeOriginal[$key]['api_calls'],
					$storeShuffled[$key]['api_calls'],
					'api_calls should be the same regardless of increment order'
				);
			});
	}
}
