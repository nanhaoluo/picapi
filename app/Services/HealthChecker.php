<?php

namespace App\Services;

use App\Core\Logger;
use App\Core\Database;

/**
 * System health check service
 * Checks database, storage, dependencies, queue status, etc.
 */
class HealthChecker
{
	// Disk usage warning threshold (90%)
	const DISK_WARN_PERCENT = 90;

	// Disk usage critical threshold (95%)
	const DISK_CRITICAL_PERCENT = 95;

	// Queue backlog warning threshold
	const QUEUE_WARN_THRESHOLD = 50;

	// Max acceptable DB response time (ms)
	const DB_SLOW_THRESHOLD_MS = 500;

	// Minimum recommended memory for image processing
	const MIN_MEMORY_BYTES = 128 * 1024 * 1024;

	// Minimum recommended upload size
	const MIN_UPLOAD_BYTES = 10 * 1024 * 1024;

	/**
	 * Run all health checks
	 *
	 * @return array Overall health report
	 */
	public function runAll(): array
	{
		$checks = [];
		$overallStatus = 'healthy';

		$checks['database'] = $this->checkDatabase();
		$checks['storage'] = $this->checkStorage();
		$checks['directories'] = $this->checkDirectories();
		$checks['extensions'] = $this->checkExtensions();
		$checks['queue'] = $this->checkQueue();
		$checks['php'] = $this->checkPhpConfig();

		foreach ($checks as $check) {
			$status = $check['status'] ?? 'unknown';
			if ($status === 'critical') {
				$overallStatus = 'critical';
				break;
			}
			if ($status === 'warning') {
				$overallStatus = 'warning';
			}
		}

		return [
			'status' => $overallStatus,
			'timestamp' => date('Y-m-d H:i:s'),
			'checks' => $checks,
		];
	}

	/**
	 * Check database connectivity and response time
	 *
	 * @return array Check result
	 */
	public function checkDatabase(): array
	{
		try {
			$start = microtime(true);
			$db = Database::getInstance();
			$pdo = $db->getConnection();

			$stmt = $pdo->query('SELECT 1');
			if ($stmt === false) {
				return [
					'status' => 'critical',
					'message' => 'Database query failed',
				];
			}
			$stmt->closeCursor();

			$elapsed = round((microtime(true) - $start) * 1000, 2);

			$status = ($elapsed > self::DB_SLOW_THRESHOLD_MS) ? 'warning' : 'healthy';

			$version = $this->fetchDbVersion($pdo);

			return [
				'status' => $status,
				'response_ms' => $elapsed,
				'version' => $version,
				'message' => $status === 'healthy'
					? 'Database connection OK'
					: 'Database response slow (' . $elapsed . 'ms)',
			];
		} catch (\Throwable $e) {
			Logger::error('Health check - DB failed: ' . $e->getMessage());
			return [
				'status' => 'critical',
				'message' => 'Database connection failed: ' . $e->getMessage(),
			];
		}
	}

	/**
	 * Fetch MySQL version string
	 *
	 * @param \PDO $pdo Database connection
	 * @return string Version string
	 */
	private function fetchDbVersion(\PDO $pdo): string
	{
		try {
			$stmt = $pdo->query('SELECT VERSION() AS v');
			if ($stmt === false) {
				return 'unknown';
			}
			$row = $stmt->fetch(\PDO::FETCH_ASSOC);
			$stmt->closeCursor();
			return $row['v'] ?? 'unknown';
		} catch (\Throwable $e) {
			Logger::warning('Failed to fetch DB version: ' . $e->getMessage());
			return 'unknown';
		}
	}

	/**
	 * Check disk storage usage
	 *
	 * @return array Check result
	 */
	public function checkStorage(): array
	{
		$baseDir = realpath(__DIR__ . '/../../');
		if ($baseDir === false) {
			return [
				'status' => 'critical',
				'message' => 'Cannot resolve base directory',
			];
		}

		$totalBytes = @disk_total_space($baseDir);
		$freeBytes = @disk_free_space($baseDir);

		if ($totalBytes === false || $freeBytes === false) {
			return [
				'status' => 'warning',
				'message' => 'Cannot read disk space info',
			];
		}

		$usedBytes = $totalBytes - $freeBytes;
		$usedPercent = ($totalBytes > 0)
			? round(($usedBytes / $totalBytes) * 100, 1)
			: 0;

		$status = $this->evaluateDiskStatus($usedPercent);
		$uploadsSize = $this->getDirectorySize(__DIR__ . '/../../public/uploads');

		return [
			'status' => $status,
			'disk_total' => $this->formatBytes((int)$totalBytes),
			'disk_used' => $this->formatBytes((int)$usedBytes),
			'disk_free' => $this->formatBytes((int)$freeBytes),
			'disk_used_percent' => $usedPercent,
			'uploads_size' => $this->formatBytes($uploadsSize),
			'message' => 'Storage ' . $status . ' (' . $usedPercent . '% used)',
		];
	}

	/**
	 * Evaluate disk usage status level
	 *
	 * @param float $usedPercent Disk usage percentage
	 * @return string Status level
	 */
	private function evaluateDiskStatus(float $usedPercent): string
	{
		if ($usedPercent >= self::DISK_CRITICAL_PERCENT) {
			return 'critical';
		}
		if ($usedPercent >= self::DISK_WARN_PERCENT) {
			return 'warning';
		}
		return 'healthy';
	}

	/**
	 * Check critical directories exist and are writable
	 *
	 * @return array Check result
	 */
	public function checkDirectories(): array
	{
		$dirs = [
			'uploads' => __DIR__ . '/../../public/uploads',
			'temp' => __DIR__ . '/../../public/temp',
			'log' => __DIR__ . '/../../log',
			'storage' => __DIR__ . '/../../storage',
			'cache' => __DIR__ . '/../../storage/cache',
			'queue' => __DIR__ . '/../../storage/queue',
		];

		$results = [];
		$hasIssue = false;

		foreach ($dirs as $name => $path) {
			$realPath = realpath($path);
			$exists = ($realPath !== false) && is_dir($realPath);
			$writable = $exists && is_writable($realPath);

			$results[$name] = [
				'exists' => $exists,
				'writable' => $writable,
			];

			if (!$exists || !$writable) {
				$hasIssue = true;
			}
		}

		return [
			'status' => $hasIssue ? 'warning' : 'healthy',
			'directories' => $results,
			'message' => $hasIssue
				? 'Some directories have permission issues'
				: 'All directories OK',
		];
	}

	/**
	 * Check required and optional PHP extensions
	 *
	 * @return array Check result
	 */
	public function checkExtensions(): array
	{
		$required = ['pdo', 'pdo_mysql', 'json', 'mbstring', 'fileinfo'];
		$optional = ['imagick', 'gd', 'zip', 'curl'];

		$missing = [];
		$loaded = [];

		foreach ($required as $ext) {
			if (extension_loaded($ext)) {
				$loaded[] = $ext;
			} else {
				$missing[] = $ext;
			}
		}

		$optionalStatus = [];
		foreach ($optional as $ext) {
			$optionalStatus[$ext] = extension_loaded($ext);
		}

		$hasImageProcessor = extension_loaded('imagick') || extension_loaded('gd');

		$status = 'healthy';
		if (count($missing) > 0) {
			$status = 'critical';
		} elseif (!$hasImageProcessor) {
			$status = 'warning';
		}

		return [
			'status' => $status,
			'required_loaded' => $loaded,
			'required_missing' => $missing,
			'optional' => $optionalStatus,
			'image_processor' => $hasImageProcessor,
			'message' => $this->buildExtensionMessage($status, $missing, $hasImageProcessor),
		];
	}

	/**
	 * Build extension check message
	 *
	 * @param string $status Check status
	 * @param array $missing Missing required extensions
	 * @param bool $hasImageProcessor Whether image processor is available
	 * @return string Message
	 */
	private function buildExtensionMessage(string $status, array $missing, bool $hasImageProcessor): string
	{
		if ($status === 'critical') {
			return 'Missing required extensions: ' . implode(', ', $missing);
		}
		if (!$hasImageProcessor) {
			return 'No image processor (imagick/gd) available';
		}
		return 'All extensions OK';
	}

	/**
	 * Check task queue status
	 *
	 * @return array Check result
	 */
	public function checkQueue(): array
	{
		try {
			$taskQueue = TaskQueue::getInstance();
			$stats = $taskQueue->getStats();

			$queued = (int)($stats['queued'] ?? 0);
			$processing = (int)($stats['processing'] ?? 0);
			$failed = (int)($stats['failed'] ?? 0);
			$done = (int)($stats['done'] ?? 0);

			$status = 'healthy';
			if ($failed > 0 || $queued > self::QUEUE_WARN_THRESHOLD) {
				$status = 'warning';
			}

			return [
				'status' => $status,
				'queued' => $queued,
				'processing' => $processing,
				'done' => $done,
				'failed' => $failed,
				'message' => $status === 'healthy'
					? 'Queue OK (pending: ' . $queued . ')'
					: 'Queue backlog: ' . $queued . ' pending, ' . $failed . ' failed',
			];
		} catch (\Throwable $e) {
			Logger::error('Health check - Queue failed: ' . $e->getMessage());
			return [
				'status' => 'warning',
				'message' => 'Cannot read queue status: ' . $e->getMessage(),
			];
		}
	}

	/**
	 * Check PHP runtime configuration
	 *
	 * @return array Check result
	 */
	public function checkPhpConfig(): array
	{
		$memoryLimit = ini_get('memory_limit') ?: '0';
		$uploadMax = ini_get('upload_max_filesize') ?: '0';
		$postMax = ini_get('post_max_size') ?: '0';
		$maxExecTime = (int)ini_get('max_execution_time');

		$memoryBytes = $this->parseIniSize($memoryLimit);
		$uploadBytes = $this->parseIniSize($uploadMax);
		$postBytes = $this->parseIniSize($postMax);

		$issues = $this->detectPhpConfigIssues(
			$memoryLimit, $memoryBytes,
			$uploadMax, $uploadBytes,
			$postMax, $postBytes
		);

		$status = count($issues) > 0 ? 'warning' : 'healthy';

		return [
			'status' => $status,
			'php_version' => PHP_VERSION,
			'memory_limit' => $memoryLimit,
			'upload_max_filesize' => $uploadMax,
			'post_max_size' => $postMax,
			'max_execution_time' => $maxExecTime,
			'issues' => $issues,
			'message' => $status === 'healthy'
				? 'PHP config OK'
				: implode('; ', $issues),
		];
	}

	/**
	 * Detect PHP configuration issues
	 *
	 * @param string $memoryLimit Raw memory_limit value
	 * @param int $memoryBytes Parsed memory bytes
	 * @param string $uploadMax Raw upload_max_filesize value
	 * @param int $uploadBytes Parsed upload bytes
	 * @param string $postMax Raw post_max_size value
	 * @param int $postBytes Parsed post bytes
	 * @return array List of issue descriptions
	 */
	private function detectPhpConfigIssues(
		string $memoryLimit, int $memoryBytes,
		string $uploadMax, int $uploadBytes,
		string $postMax, int $postBytes
	): array {
		$issues = [];

		if ($memoryBytes > 0 && $memoryBytes < self::MIN_MEMORY_BYTES) {
			$issues[] = 'memory_limit (' . $memoryLimit . ') below recommended 128M';
		}

		if ($uploadBytes > 0 && $uploadBytes < self::MIN_UPLOAD_BYTES) {
			$issues[] = 'upload_max_filesize (' . $uploadMax . ') below recommended 10M';
		}

		if ($postBytes > 0 && $uploadBytes > 0 && $postBytes < $uploadBytes) {
			$issues[] = 'post_max_size (' . $postMax . ') is less than upload_max_filesize (' . $uploadMax . ')';
		}

		return $issues;
	}

	/**
	 * Calculate directory size recursively
	 *
	 * @param string $dir Directory path
	 * @return int Size in bytes
	 */
	private function getDirectorySize(string $dir): int
	{
		$realDir = realpath($dir);
		if ($realDir === false || !is_dir($realDir)) {
			return 0;
		}

		$size = 0;
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($realDir, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ($iterator as $file) {
				if ($file->isFile()) {
					$size += $file->getSize();
				}
			}
		} catch (\Throwable $e) {
			Logger::warning('Failed to calculate directory size: ' . $dir . ' - ' . $e->getMessage());
		}

		return $size;
	}

	/**
	 * Format bytes to human-readable string
	 *
	 * @param int $bytes Byte count
	 * @return string Formatted string
	 */
	private function formatBytes(int $bytes): string
	{
		if ($bytes <= 0) {
			return '0 B';
		}

		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$pow = (int)floor(log($bytes, 1024));
		$pow = min($pow, count($units) - 1);

		return round($bytes / pow(1024, $pow), 2) . ' ' . $units[$pow];
	}

	/**
	 * Parse PHP ini size value to bytes
	 *
	 * @param string $value INI size string (e.g. '128M')
	 * @return int Size in bytes (-1 for unlimited)
	 */
	private function parseIniSize(string $value): int
	{
		$value = trim($value);
		if ($value === '' || $value === '-1') {
			return -1;
		}

		$num = (int)$value;
		$suffix = strtoupper(substr($value, -1));

		switch ($suffix) {
			case 'G':
				$num *= 1024 * 1024 * 1024;
				break;
			case 'M':
				$num *= 1024 * 1024;
				break;
			case 'K':
				$num *= 1024;
				break;
		}

		return $num;
	}
}
