<?php

namespace App\Core;

/**
 * 请求频率限制器
 */
class RateLimiter
{
	// Bot UA pattern (pre-compiled, excludes googlebot/bingbot)
	const BOT_PATTERN = '/python|curl|wget|httpclient|scrapy|bot|spider|crawler/i';
	const LEGIT_BOT_PATTERN = '/googlebot|bingbot/i';

	// Stricter limit for suspected bots
	const BOT_LIMIT = 10;

	public static function check(int $limit = 100, int $period = 60, ?string $identifier = null): void
	{
		$ip = $identifier ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
		$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

		// Bot detection via single regex (only for IP based checks)
		if ($identifier === null && preg_match(self::BOT_PATTERN, $ua) && !preg_match(self::LEGIT_BOT_PATTERN, $ua)) {
			$limit = min($limit, self::BOT_LIMIT);
		}

		try {
			$firewall = Firewall::getInstance();
			$result = $firewall->checkRateLimit($ip, 'rl', $limit, $period);
			if (!$result['allowed']) {
				Logger::info('Rate limit exceeded for IP: ' . $ip . ' (UA: ' . $ua . ')');
				http_response_code(429);
				header('Content-Type: application/json');
				echo json_encode(['status' => 'error', 'message' => '请求频率超限']);
				exit;
			}
		} catch (\Throwable $e) {
			Logger::error('RateLimiter 错误: ' . $e->getMessage());
			http_response_code(429);
			header('Content-Type: application/json');
			echo json_encode(['status' => 'error', 'message' => '请求频率超限']);
			exit;
		}
	}
}
