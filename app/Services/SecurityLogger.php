<?php

namespace App\Services;

use App\Core\Logger;
use App\Core\SecurityMiddleware;

/**
 * Security Logger - Structured security event logging
 * Requirements: 12.6
 */
class SecurityLogger
{
	const LOG_FILE = __DIR__ . '/../../log/security.log';
	const MAX_LOG_SIZE = 10 * 1024 * 1024; // 10MB
	const MAX_RECENT_EVENTS = 500;

	/**
	 * Log a security event with structured data
	 * @param string $event Event type (e.g. 'hmac_mismatch', 'login_failed')
	 * @param array $context Additional context data
	 */
	public static function log(string $event, array $context = []): void
	{
		if (empty($event)) {
			Logger::warning('SecurityLogger: empty event type');
			return;
		}

		$entry = [
			'timestamp' => date('c'),
			'event' => $event,
			'ip' => SecurityMiddleware::getClientIp(),
			'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
			'details' => $context,
		];

		$json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			Logger::error('SecurityLogger: failed to encode log entry');
			return;
		}

		// Rotate if file is too large
		self::rotateIfNeeded();

		$result = @file_put_contents(self::LOG_FILE, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
		if ($result === false) {
			Logger::error('SecurityLogger: failed to write security log');
		}

		// Also log to main logger for visibility
		Logger::security($event, $context);
	}

	/**
	 * Get recent security events
	 * @param int $limit Maximum number of events to return
	 * @return array Array of event objects
	 */
	public static function getRecentEvents(int $limit = 50): array
	{
		if ($limit < 1) {
			$limit = 1;
		}
		if ($limit > self::MAX_RECENT_EVENTS) {
			$limit = self::MAX_RECENT_EVENTS;
		}

		if (!file_exists(self::LOG_FILE)) {
			return [];
		}

		$content = @file_get_contents(self::LOG_FILE);
		if ($content === false) {
			Logger::error('SecurityLogger: failed to read security log');
			return [];
		}

		$lines = array_filter(explode(PHP_EOL, trim($content)));
		$lines = array_slice($lines, -$limit);
		$lines = array_reverse($lines);

		$events = [];
		foreach ($lines as $line) {
			$decoded = @json_decode($line, true);
			if (is_array($decoded)) {
				$events[] = $decoded;
			}
		}

		return $events;
	}

	/**
	 * Rotate log file if it exceeds max size
	 * @private
	 */
	private static function rotateIfNeeded(): void
	{
		if (!file_exists(self::LOG_FILE)) {
			return;
		}

		$size = @filesize(self::LOG_FILE);
		if ($size === false || $size < self::MAX_LOG_SIZE) {
			return;
		}

		$backupFile = self::LOG_FILE . '.' . date('Y-m-d-His') . '.bak';
		@rename(self::LOG_FILE, $backupFile);
		Logger::info('SecurityLogger: log rotated to ' . basename($backupFile));
	}
}
