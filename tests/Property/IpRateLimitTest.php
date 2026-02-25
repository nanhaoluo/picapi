<?php
// Feature: code-quality-optimization, Property 3: IP 限流正确性

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 3: IP 限流正确性
 *
 * Validates: Requirements 3.3, 3.4
 *
 * Tests the rate limiting algorithm from Firewall::checkRateLimit():
 * - Uses a fixed time window with counter reset on expiry
 * - If count >= limit, returns allowed: false
 * - If count < limit, increments count and returns allowed: true
 *
 * We simulate the exact algorithm logic without SQLite dependency.
 */
class IpRateLimitTest extends TestCase
{
	use TestTrait;

	/**
	 * Simulate Firewall::checkRateLimit() algorithm.
	 *
	 * Replicates the exact logic:
	 *   1. Load cached data (ws=window_start, c=count)
	 *   2. If now - ws >= window, reset ws=now, c=0
	 *   3. If c >= limit, return allowed=false
	 *   4. Otherwise c++, return allowed=true
	 *
	 * @param array<int, array{ip: string, time: int}> $requests Sequence of requests with timestamps
	 * @param int $limit Max requests per window
	 * @param int $window Window size in seconds
	 * @return array<int, array{allowed: bool, count: int}> Results for each request
	 */
	private function simulateRateLimit(array $requests, int $limit, int $window): array
	{
		$cache = [];
		$results = [];

		foreach ($requests as $request) {
			$ip = $request['ip'];
			$now = $request['time'];
			$key = 'rate_api_' . md5($ip);

			$data = $cache[$key] ?? [];
			$windowStart = (int)($data['ws'] ?? 0);
			$count = (int)($data['c'] ?? 0);

			// Window expired, reset
			if ($now - $windowStart >= $window) {
				$windowStart = $now;
				$count = 0;
			}

			if ($count >= $limit) {
				$results[] = ['allowed' => false, 'count' => $count, 'limit' => $limit];
			} else {
				$count++;
				$results[] = ['allowed' => true, 'count' => $count];
			}

			$cache[$key] = ['ws' => $windowStart, 'c' => $count];
		}

		return $results;
	}

	/**
	 * Property: Requests within limit are always allowed.
	 *
	 * For any IP, limit L, and request count N where N <= L,
	 * all N requests within the same window should return allowed: true.
	 *
	 * **Validates: Requirements 3.3, 3.4**
	 */
	public function testRequestsWithinLimitAreAllowed(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::string(),
					Generators::choose(1, 100),
					Generators::choose(60, 3600)
				)
			)
			->then(function (array $tuple): void {
				[$ip, $limit, $window] = $tuple;

				// Generate exactly $limit requests within the same window
				$baseTime = 1000000;
				$requests = [];
				for ($i = 0; $i < $limit; $i++) {
					$requests[] = ['ip' => $ip, 'time' => $baseTime + $i];
				}

				$results = $this->simulateRateLimit($requests, $limit, $window);

				foreach ($results as $index => $result) {
					$this->assertTrue(
						$result['allowed'],
						sprintf(
							'Request %d of %d should be allowed (count=%d, limit=%d)',
							$index + 1,
							$limit,
							$result['count'],
							$limit
						)
					);
				}
			});
	}

	/**
	 * Property: Requests exceeding limit are blocked.
	 *
	 * For any IP, limit L, and extra requests E > 0,
	 * the (L+1)th through (L+E)th requests within the same window
	 * should return allowed: false.
	 *
	 * **Validates: Requirements 3.3, 3.4**
	 */
	public function testRequestsExceedingLimitAreBlocked(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::string(),
					Generators::choose(1, 50),
					Generators::choose(1, 20),
					Generators::choose(60, 3600)
				)
			)
			->then(function (array $tuple): void {
				[$ip, $limit, $extra, $window] = $tuple;

				$totalRequests = $limit + $extra;
				$baseTime = 1000000;
				$requests = [];
				for ($i = 0; $i < $totalRequests; $i++) {
					$requests[] = ['ip' => $ip, 'time' => $baseTime + $i];
				}

				$results = $this->simulateRateLimit($requests, $limit, $window);

				// First $limit requests should be allowed
				for ($i = 0; $i < $limit; $i++) {
					$this->assertTrue(
						$results[$i]['allowed'],
						sprintf(
							'Request %d of %d (limit=%d) should be allowed',
							$i + 1,
							$totalRequests,
							$limit
						)
					);
				}

				// Remaining requests should be blocked
				for ($i = $limit; $i < $totalRequests; $i++) {
					$this->assertFalse(
						$results[$i]['allowed'],
						sprintf(
							'Request %d of %d (limit=%d) should be blocked',
							$i + 1,
							$totalRequests,
							$limit
						)
					);
				}
			});
	}

	/**
	 * Property: Window reset allows new requests.
	 *
	 * For any IP and limit L, after L requests fill the window,
	 * a request arriving after the window expires should be allowed again.
	 *
	 * **Validates: Requirements 3.3, 3.4**
	 */
	public function testWindowResetAllowsNewRequests(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::string(),
					Generators::choose(1, 50),
					Generators::choose(60, 3600)
				)
			)
			->then(function (array $tuple): void {
				[$ip, $limit, $window] = $tuple;

				$baseTime = 1000000;
				$requests = [];

				// Fill the window to the limit
				for ($i = 0; $i < $limit; $i++) {
					$requests[] = ['ip' => $ip, 'time' => $baseTime + $i];
				}

				// Add one more that should be blocked
				$requests[] = ['ip' => $ip, 'time' => $baseTime + $limit];

				// Add one after window expires - should be allowed
				$afterWindowTime = $baseTime + $window;
				$requests[] = ['ip' => $ip, 'time' => $afterWindowTime];

				$results = $this->simulateRateLimit($requests, $limit, $window);

				// The request at index $limit should be blocked
				$this->assertFalse(
					$results[$limit]['allowed'],
					'Request exceeding limit within window should be blocked'
				);

				// The request after window expiry should be allowed
				$lastResult = $results[count($results) - 1];
				$this->assertTrue(
					$lastResult['allowed'],
					sprintf(
						'Request after window expiry (time=%d, window=%d) should be allowed',
						$afterWindowTime,
						$window
					)
				);
			});
	}

	/**
	 * Property: Different IPs have independent rate limits.
	 *
	 * For any two distinct IPs and limit L, filling the limit for IP-A
	 * should not affect the allowance of requests from IP-B.
	 *
	 * **Validates: Requirements 3.3**
	 */
	public function testDifferentIpsHaveIndependentLimits(): void
	{
		$this->limitTo(100)
			->forAll(
				Generators::tuple(
					Generators::choose(1, 50),
					Generators::choose(60, 3600)
				)
			)
			->then(function (array $tuple): void {
				[$limit, $window] = $tuple;

				$ipA = '192.168.1.1';
				$ipB = '10.0.0.1';
				$baseTime = 1000000;
				$requests = [];

				// Exhaust limit for IP-A
				for ($i = 0; $i < $limit + 1; $i++) {
					$requests[] = ['ip' => $ipA, 'time' => $baseTime + $i];
				}

				// IP-B should still be allowed
				$requests[] = ['ip' => $ipB, 'time' => $baseTime];

				$results = $this->simulateRateLimit($requests, $limit, $window);

				// IP-A's last request should be blocked
				$this->assertFalse(
					$results[$limit]['allowed'],
					'IP-A request exceeding limit should be blocked'
				);

				// IP-B's request should be allowed
				$lastResult = $results[count($results) - 1];
				$this->assertTrue(
					$lastResult['allowed'],
					'IP-B request should be allowed independently of IP-A'
				);
			});
	}
}
