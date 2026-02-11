<?php

namespace App\Core;

use App\Services\FirewallConfig;

/**
 * API 防火墙
 * 
 * 性能优化版本：
 * - 使用内存缓存减少文件 I/O
 * - 使用固定窗口计数器替代滑动窗口（减少存储开销）
 * - 封禁列表内存缓存，避免每次请求都读文件
 * - 速率限制数据使用紧凑格式存储
 * - 批量写入，减少磁盘操作
 */
class Firewall
{
	private static ?Firewall $instance = null;
	private string $storageDir;
	private ?FirewallConfig $configService = null;

	/** @var array|null Memory cache for banned IPs */
	private ?array $bannedCache = null;

	/** @var array Pending rate limit writes (key => data) */
	private array $pendingWrites = [];

	/** @var bool Whether shutdown handler is registered */
	private static bool $shutdownRegistered = false;

	/** @var array In-memory rate limit cache for current request */
	private array $rateLimitCache = [];

	/**
	 * Max rate limit files before triggering inline cleanup
	 */
	private const CLEANUP_THRESHOLD = 1000;

	/**
	 * Compact rate data format: [window_start, count]
	 * Instead of storing every timestamp, store window start + count
	 */

	public function __construct()
	{
		$this->storageDir = __DIR__ . '/../../storage/firewall';
		if (!is_dir($this->storageDir)) {
			@mkdir($this->storageDir, 0755, true);
		}

		// Register shutdown to flush pending writes
		if (!self::$shutdownRegistered) {
			self::$shutdownRegistered = true;
			register_shutdown_function([$this, 'flushPendingWrites']);
		}
	}

	public static function getInstance(): self
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function getConfig(): FirewallConfig
	{
		if ($this->configService === null) {
			$this->configService = FirewallConfig::getInstance();
		}
		return $this->configService;
	}

	/**
	 * 检查请求是否允许通过
	 * 
	 * @return array ['allowed' => bool, 'reason' => string, 'code' => int]
	 */
	public function check(): array
	{
		$config = $this->getConfig();

		if (!$config->get('enabled', true)) {
			return ['allowed' => true];
		}

		$ip = $this->getClientIP();
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		$isAdminApi = strpos($uri, '/api/admin/') === 0;

		if (session_status() === PHP_SESSION_NONE) {
			@session_start();
		}
		$isLoggedIn = isset($_SESSION['user_id']);

		// 0. IP whitelist
		$whitelist = $config->get('ip_whitelist', []);
		if (!empty($whitelist) && in_array($ip, $whitelist, true)) {
			return ['allowed' => true];
		}

		// 1. IP blacklist
		$blacklist = $config->get('ip_blacklist', []);
		if (!empty($blacklist) && in_array($ip, $blacklist, true)) {
			return ['allowed' => false, 'reason' => 'IP已被永久封禁', 'code' => 403];
		}

		// 2. Temp ban check (cached)
		if ($this->isIPBanned($ip)) {
			return ['allowed' => false, 'reason' => 'IP已被封禁', 'code' => 403];
		}

		// 3. Admin API without login - strict rate limit
		if ($isAdminApi && !$isLoggedIn) {
			if ($config->get('suspicious_detection_enabled', true)) {
				$this->incrementSuspiciousCount($ip);
			}

			if ($config->get('rate_limit_enabled', true)) {
				$rateCheck = $this->checkRateLimit(
					$ip, 'guest',
					$config->get('guest_rate_limit', 30),
					$config->get('guest_rate_window', 60)
				);

				if (!$rateCheck['allowed']) {
					if ($config->get('auto_ban_enabled', true) &&
						$rateCheck['count'] > $config->get('auto_ban_threshold', 200)) {
						$this->banIP($ip, $config->get('auto_ban_duration', 3600), 'unauthorized_api_abuse');
					}
					return ['allowed' => false, 'reason' => '请求过于频繁', 'code' => 429];
				}
			}
			return ['allowed' => true];
		}

		// 4. Request body size
		$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
		$maxBody = $config->get('max_body_size', 52428800);
		if ($contentLength > $maxBody) {
			return ['allowed' => false, 'reason' => '请求体过大', 'code' => 413];
		}

		// 5. Heavy API rate limit
		if ($config->get('rate_limit_enabled', true) && $this->isHeavyApi($uri)) {
			$rateCheck = $this->checkRateLimit(
				$ip, 'heavy',
				$config->get('heavy_rate_limit', 10),
				$config->get('heavy_rate_window', 60)
			);

			if (!$rateCheck['allowed']) {
				return ['allowed' => false, 'reason' => '操作过于频繁，请稍后再试', 'code' => 429];
			}
		}

		// 6. Normal rate limit
		if ($config->get('rate_limit_enabled', true)) {
			$type = $isLoggedIn ? 'user' : 'guest';
			$limit = $isLoggedIn
				? $config->get('user_rate_limit', 120)
				: $config->get('guest_rate_limit', 30);
			$window = $isLoggedIn
				? $config->get('user_rate_window', 60)
				: $config->get('guest_rate_window', 60);

			$rateCheck = $this->checkRateLimit($ip, $type, $limit, $window);

			if (!$rateCheck['allowed']) {
				if ($config->get('auto_ban_enabled', true) &&
					$rateCheck['count'] > $config->get('auto_ban_threshold', 200)) {
					$this->banIP($ip, $config->get('auto_ban_duration', 3600), 'rate_limit_exceeded');
				}
				return ['allowed' => false, 'reason' => '请求过于频繁', 'code' => 429];
			}
		}

		// 7. Suspicious request detection
		if ($config->get('suspicious_detection_enabled', true)) {
			$suspiciousCheck = $this->checkSuspiciousRequest();
			if (!$suspiciousCheck['allowed']) {
				$this->incrementSuspiciousCount($ip);
				return $suspiciousCheck;
			}
		}

		return ['allowed' => true];
	}

	private function isHeavyApi(string $uri): bool
	{
		$path = parse_url($uri, PHP_URL_PATH);
		if ($path === false || $path === null) {
			return false;
		}

		$heavyApis = $this->getConfig()->get('heavy_apis', []);
		foreach ($heavyApis as $api) {
			if (strpos($path, $api) === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 检查登录尝试
	 */
	public function checkLoginAttempt(string $username): array
	{
		$config = $this->getConfig();
		$ip = $this->getClientIP();
		$key = 'login_' . md5($ip . '_' . $username);

		// Check memory cache first, then file
		$data = $this->rateLimitCache[$key] ?? $this->getRateLimitData($key);
		$this->rateLimitCache[$key] = $data;

		$now = time();
		$lockoutTime = $config->get('login_lockout_time', 300);
		$windowStart = $now - $lockoutTime;

		$attempts = $data['attempts'] ?? [];
		if (!is_array($attempts)) {
			$attempts = [];
		}
		$data['attempts'] = array_values(array_filter($attempts, fn($t) => is_numeric($t) && $t > $windowStart));

		$maxAttempts = $config->get('login_max_attempts', 5);
		if (count($data['attempts']) >= $maxAttempts) {
			$oldest = !empty($data['attempts']) ? min($data['attempts']) : $now;
			$remaining = max(0, $lockoutTime - ($now - $oldest));
			return ['allowed' => false, 'reason' => "登录尝试次数过多，请 {$remaining} 秒后再试", 'code' => 429];
		}

		return ['allowed' => true];
	}

	public function recordLoginFailure(string $username): void
	{
		$ip = $this->getClientIP();
		$key = 'login_' . md5($ip . '_' . $username);
		$data = $this->getRateLimitData($key);

		$attempts = $data['attempts'] ?? [];
		if (!is_array($attempts)) {
			$attempts = [];
		}
		$attempts[] = time();
		$data['attempts'] = $attempts;

		// Immediate write for login failures (must be visible to next checkLoginAttempt)
		$this->saveRateLimitDataDirect($key, $data);
		$this->rateLimitCache[$key] = $data;

		if (count($attempts) >= 3) {
			$this->incrementSuspiciousCount($ip);
		}

		Logger::warning("登录失败: IP=$ip, username=$username");
	}

	public function clearLoginFailures(string $username): void
	{
		$ip = $this->getClientIP();
		$key = 'login_' . md5($ip . '_' . $username);
		$this->deleteRateLimitData($key);
	}

	public function checkUploadRate(): array
	{
		$config = $this->getConfig();
		$ip = $this->getClientIP();
		return $this->checkRateLimit(
			$ip, 'upload',
			$config->get('upload_rate_limit', 20),
			$config->get('upload_rate_window', 60)
		);
	}

	/**
	 * 速率限制 - 固定窗口计数器
	 * 
	 * 优化：用 [window_start, count] 替代存储每个请求时间戳
	 * 大幅减少文件大小和 array_filter 开销
	 */
	public function checkRateLimit(string $ip, string $type, int $limit, int $window): array
	{
		$key = "rate_{$type}_" . md5($ip);

		// Check in-memory cache first
		if (isset($this->rateLimitCache[$key])) {
			$data = $this->rateLimitCache[$key];
		} else {
			$data = $this->getRateLimitData($key);
			$this->rateLimitCache[$key] = $data;
		}

		$now = time();
		$windowStart = (int)($data['ws'] ?? 0);
		$count = (int)($data['c'] ?? 0);

		// Window expired, reset
		if ($now - $windowStart >= $window) {
			$windowStart = $now;
			$count = 0;
		}

		if ($count >= $limit) {
			return ['allowed' => false, 'count' => $count, 'limit' => $limit];
		}

		$count++;
		$newData = ['ws' => $windowStart, 'c' => $count];
		$this->rateLimitCache[$key] = $newData;

		// Defer write to shutdown
		$this->pendingWrites[$key] = $newData;

		return ['allowed' => true, 'count' => $count];
	}

	/**
	 * Flush all pending rate limit writes at shutdown
	 */
	public function flushPendingWrites(): void
	{
		foreach ($this->pendingWrites as $key => $data) {
			$this->saveRateLimitDataDirect($key, $data);
		}
		$this->pendingWrites = [];
	}

	private function checkSuspiciousRequest(): array
	{
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

		// Path traversal
		if (preg_match('/\.\.[\/\\\\]/', $uri) || preg_match('/\.\.[\/\\\\]/', urldecode($uri))) {
			return ['allowed' => false, 'reason' => '非法请求', 'code' => 400];
		}

		// Bad user agents
		$badAgents = $this->getConfig()->get('bad_user_agents', []);
		$userAgentLower = strtolower($userAgent);
		foreach ($badAgents as $bad) {
			if (strpos($userAgentLower, strtolower($bad)) !== false) {
				return ['allowed' => false, 'reason' => '请求被拒绝', 'code' => 403];
			}
		}

		return ['allowed' => true];
	}

	/**
	 * 封禁IP
	 */
	public function banIP(string $ip, int $duration = 3600, string $reason = ''): void
	{
		$bans = $this->loadBannedIPs();
		$bans[$ip] = [
			'banned_at' => time(),
			'expires_at' => time() + $duration,
			'reason' => $reason,
		];
		$this->saveBannedIPs($bans);
		$this->bannedCache = $bans;
		Logger::warning("IP封禁: $ip, 原因: $reason");
	}

	public function unbanIP(string $ip): void
	{
		$bans = $this->loadBannedIPs();
		unset($bans[$ip]);
		$this->saveBannedIPs($bans);
		$this->bannedCache = $bans;
	}

	/**
	 * 检查IP是否被封禁（带内存缓存）
	 */
	public function isIPBanned(string $ip): bool
	{
		$bans = $this->loadBannedIPs();

		if (!isset($bans[$ip])) {
			return false;
		}

		$expiresAt = $bans[$ip]['expires_at'] ?? 0;
		if ($expiresAt < time()) {
			// Expired - remove lazily, don't write immediately
			unset($bans[$ip]);
			$this->bannedCache = $bans;
			// Defer cleanup to avoid write on every request
			return false;
		}

		return true;
	}

	public function getBannedIPs(): array
	{
		$bans = $this->loadBannedIPs();
		$now = time();
		$changed = false;

		foreach ($bans as $ip => $info) {
			$expiresAt = $info['expires_at'] ?? 0;
			if ($expiresAt <= $now) {
				unset($bans[$ip]);
				$changed = true;
			}
		}

		if ($changed) {
			$this->saveBannedIPs($bans);
			$this->bannedCache = $bans;
		}

		return $bans;
	}

	private function incrementSuspiciousCount(string $ip): void
	{
		$config = $this->getConfig();
		$key = 'suspicious_' . md5($ip);
		$data = $this->getRateLimitData($key);
		$now = time();

		$window = $config->get('suspicious_window', 300);
		$windowStart = (int)($data['ws'] ?? 0);
		$count = (int)($data['c'] ?? 0);

		// Reset if window expired
		if ($now - $windowStart >= $window) {
			$windowStart = $now;
			$count = 0;
		}

		$count++;

		$threshold = $config->get('suspicious_threshold', 20);
		if ($config->get('auto_ban_enabled', true) && $count >= $threshold) {
			$this->banIP($ip, $config->get('auto_ban_duration', 3600), 'suspicious_requests');
			$count = 0;
			$windowStart = $now;
		}

		$this->saveRateLimitData($key, ['ws' => $windowStart, 'c' => $count]);
	}

	/**
	 * Get client IP with proxy spoofing protection.
	 * Only trust proxy headers when REMOTE_ADDR is a trusted proxy.
	 * CDN mode: also trust proxy headers when REMOTE_ADDR matches trusted CDN IP ranges.
	 */
	public function getClientIP(): string
	{
		$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
		
		// Trusted proxy ranges (loopback + private networks)
		$trustedProxies = ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
		
		$isTrusted = $this->isInTrustedRange($remoteAddr, $trustedProxies);
		
		// CDN mode: extend trust to CDN IP ranges
		if (!$isTrusted) {
			$config = $this->getConfig();
			$cdnMode = $config->get('cdn_mode', false);
			if ($cdnMode) {
				$cdnRanges = $config->get('trusted_cdn_ips', []);
				if (is_array($cdnRanges) && count($cdnRanges) > 0) {
					// Trust only specified CDN IP ranges
					$isTrusted = $this->isInTrustedRange($remoteAddr, $cdnRanges);
				} else {
					// No specific ranges: trust all proxy headers in CDN mode
					$isTrusted = true;
				}
			}
		}
		
		if ($isTrusted) {
			$proxyHeaders = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'];
			foreach ($proxyHeaders as $header) {
				if (!empty($_SERVER[$header])) {
					$ip = $_SERVER[$header];
					if (strpos($ip, ',') !== false) {
						$ip = trim(explode(',', $ip)[0]);
					}
					if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
						return $ip;
					}
				}
			}
		}
		
		if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
			return ($remoteAddr === '::1') ? '127.0.0.1' : $remoteAddr;
		}
		
		return '0.0.0.0';
	}
	
	/**
	 * Check if IP is within trusted proxy ranges
	 */
	private function isInTrustedRange(string $ip, array $ranges): bool
	{
		foreach ($ranges as $range) {
			if (strpos($range, '/') !== false) {
				list($subnet, $bits) = explode('/', $range);
				$subnetLong = ip2long($subnet);
				$ipLong = ip2long($ip);
				if ($subnetLong === false || $ipLong === false) {
					continue;
				}
				$mask = -1 << (32 - (int)$bits);
				if (($ipLong & $mask) === ($subnetLong & $mask)) {
					return true;
				}
			} else {
				if ($ip === $range) {
					return true;
				}
			}
		}
		return false;
	}

	// ========== Storage Layer ==========

	/**
	 * Load banned IPs with memory cache
	 */
	private function loadBannedIPs(): array
	{
		if ($this->bannedCache !== null) {
			return $this->bannedCache;
		}

		$banFile = $this->storageDir . '/banned_ips.json';
		$this->bannedCache = $this->loadJson($banFile);
		return $this->bannedCache;
	}

	private function saveBannedIPs(array $bans): void
	{
		$banFile = $this->storageDir . '/banned_ips.json';
		$this->saveJson($banFile, $bans);
		$this->bannedCache = $bans;
	}

	private function getRateLimitData(string $key): array
	{
		$file = $this->storageDir . '/rate_' . $key . '.json';
		return $this->loadJson($file);
	}

	/**
	 * Save rate limit data (queued for batch write)
	 */
	private function saveRateLimitData(string $key, array $data): void
	{
		$this->rateLimitCache[$key] = $data;
		$this->pendingWrites[$key] = $data;
	}

	/**
	 * Direct write (used by flush)
	 */
	private function saveRateLimitDataDirect(string $key, array $data): void
	{
		$file = $this->storageDir . '/rate_' . $key . '.json';
		$this->saveJson($file, $data);
	}

	private function deleteRateLimitData(string $key): void
	{
		$file = $this->storageDir . '/rate_' . $key . '.json';
		if (file_exists($file)) {
			@unlink($file);
		}
		unset($this->rateLimitCache[$key], $this->pendingWrites[$key]);
	}

	private function loadJson(string $file): array
	{
		if (!file_exists($file)) {
			return [];
		}

		$content = @file_get_contents($file);
		if ($content === false || $content === '') {
			return [];
		}

		$data = json_decode($content, true);
		if (!is_array($data)) {
			Logger::error("loadJson: JSON解析失败 $file");
			return [];
		}

		return $data;
	}

	private function saveJson(string $file, array $data): bool
	{
		$json = json_encode($data);
		if ($json === false) {
			Logger::error("saveJson: JSON编码失败 - " . json_last_error_msg());
			return false;
		}

		$result = @file_put_contents($file, $json, LOCK_EX);
		if ($result === false) {
			Logger::error("saveJson: 写入失败 $file");
			return false;
		}

		return true;
	}

	/**
	 * 清理过期数据
	 */
	public function cleanup(int $maxAge = 3600): array
	{
		$stats = [
			'rate_files_deleted' => 0,
			'expired_bans_removed' => 0,
			'total_files_before' => 0,
			'total_files_after' => 0,
		];

		$files = glob($this->storageDir . '/rate_*.json');
		if ($files === false) {
			$files = [];
		}
		$stats['total_files_before'] = count($files);

		$now = time();
		foreach ($files as $file) {
			$mtime = @filemtime($file);
			if ($mtime === false || $mtime < $now - $maxAge) {
				if (@unlink($file)) {
					$stats['rate_files_deleted']++;
				}
			}
		}

		// Clean expired bans
		$bans = $this->loadBannedIPs();
		$originalCount = count($bans);
		$bans = array_filter($bans, fn($b) => isset($b['expires_at']) && $b['expires_at'] > $now);
		$stats['expired_bans_removed'] = $originalCount - count($bans);

		if ($stats['expired_bans_removed'] > 0) {
			$this->saveBannedIPs($bans);
		}

		$remaining = glob($this->storageDir . '/rate_*.json');
		$stats['total_files_after'] = ($remaining !== false) ? count($remaining) : 0;

		if ($stats['rate_files_deleted'] > 0 || $stats['expired_bans_removed'] > 0) {
			Logger::info("防火墙清理: 删除 {$stats['rate_files_deleted']} 个文件, 移除 {$stats['expired_bans_removed']} 个过期封禁");
		}

		return $stats;
	}

	/**
	 * 深度清理
	 */
	public function deepCleanup(): array
	{
		$stats = [
			'rate_files_deleted' => 0,
			'expired_bans_removed' => 0,
			'empty_files_deleted' => 0,
			'total_size_freed' => 0,
		];

		$now = time();
		$files = glob($this->storageDir . '/rate_*.json');
		if ($files === false) {
			$files = [];
		}

		foreach ($files as $file) {
			$size = @filesize($file) ?: 0;
			$data = $this->loadJson($file);

			$shouldDelete = false;

			if (empty($data)) {
				$shouldDelete = true;
			} else {
				// New compact format: check window expiry
				if (isset($data['ws'])) {
					$windowStart = (int)$data['ws'];
					// If window is older than 1 hour, data is stale
					if ($now - $windowStart > 3600) {
						$shouldDelete = true;
					}
				}

				// Legacy format: check requests/attempts/times arrays
				if (isset($data['requests']) && is_array($data['requests'])) {
					$data['requests'] = array_filter($data['requests'], fn($t) => is_numeric($t) && $t > $now - 3600);
					if (empty($data['requests'])) {
						$shouldDelete = true;
					}
				}
				if (isset($data['attempts']) && is_array($data['attempts'])) {
					$data['attempts'] = array_filter($data['attempts'], fn($t) => is_numeric($t) && $t > $now - 3600);
					if (empty($data['attempts'])) {
						$shouldDelete = true;
					}
				}
				if (isset($data['times']) && is_array($data['times'])) {
					$data['times'] = array_filter($data['times'], fn($t) => is_numeric($t) && $t > $now - 3600);
					if (empty($data['times'])) {
						$shouldDelete = true;
					}
				}
			}

			if ($shouldDelete) {
				if (@unlink($file)) {
					$stats['rate_files_deleted']++;
					$stats['total_size_freed'] += $size;
				}
			}
		}

		// Clean expired bans
		$bans = $this->loadBannedIPs();
		$originalCount = count($bans);
		$bans = array_filter($bans, fn($b) => isset($b['expires_at']) && $b['expires_at'] > $now);
		$stats['expired_bans_removed'] = $originalCount - count($bans);

		if ($stats['expired_bans_removed'] > 0) {
			$this->saveBannedIPs($bans);
		}

		Logger::info("防火墙深度清理: 删除 {$stats['rate_files_deleted']} 个文件, 释放 " . round($stats['total_size_freed'] / 1024, 2) . " KB");

		return $stats;
	}

	public function getStats(): array
	{
		$files = glob($this->storageDir . '/rate_*.json');
		$rateFiles = ($files !== false) ? count($files) : 0;

		return [
			'banned_ips' => count($this->getBannedIPs()),
			'rate_files' => $rateFiles,
		];
	}
}
