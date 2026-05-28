<?php

namespace App\Core;

use App\Services\FirewallConfig;

/**
 * API 防火墙
 *
 * 存储后端：SQLite WAL 模式，解决 JSON 文件锁高并发瓶颈
 * - 内存缓存减少数据库查询
 * - 固定窗口计数器
 * - 批量写入，shutdown 时刷盘
 */
class Firewall
{
	private static ?Firewall $instance = null;
	private string $storageDir;
	private ?\PDO $db = null;
	private ?FirewallConfig $configService = null;

	/** @var array|null Memory cache for banned IPs */
	private ?array $bannedCache = null;

	/** @var array Pending rate limit writes (key => data) */
	private array $pendingWrites = [];

	/** @var bool Whether shutdown handler is registered */
	private static bool $shutdownRegistered = false;

	/** @var array In-memory rate limit cache for current request */
	private array $rateLimitCache = [];

	public function __construct()
	{
		$this->storageDir = __DIR__ . '/../../storage/firewall';
		if (!is_dir($this->storageDir)) {
			@mkdir($this->storageDir, 0755, true);
		}

		$this->initDatabase();

		if (!self::$shutdownRegistered) {
			self::$shutdownRegistered = true;
			register_shutdown_function([$this, 'flushPendingWrites']);
		}
	}

	private function initDatabase(): void
	{
		$dbPath = $this->storageDir . '/firewall.sqlite';
		try {
			$this->db = new \PDO('sqlite:' . $dbPath);
			$this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
			$this->db->exec('PRAGMA journal_mode=WAL');
			$this->db->exec('PRAGMA synchronous=NORMAL');
			$this->db->exec('PRAGMA busy_timeout=3000');
			$this->db->exec('CREATE TABLE IF NOT EXISTS rate_limits (
				key TEXT PRIMARY KEY,
				window_start INTEGER NOT NULL,
				count INTEGER NOT NULL DEFAULT 0,
				data TEXT DEFAULT NULL
			)');
			$this->db->exec('CREATE TABLE IF NOT EXISTS banned_ips (
				ip TEXT PRIMARY KEY,
				banned_at INTEGER NOT NULL,
				expires_at INTEGER NOT NULL,
				reason TEXT DEFAULT ""
			)');
		} catch (\Throwable $e) {
			Logger::error('防火墙SQLite初始化失败: ' . $e->getMessage());
			$this->db = null;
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
		if (!empty($whitelist) && $this->isInTrustedRange($ip, $whitelist)) {
			return ['allowed' => true];
		}

		// 1. IP blacklist
		$blacklist = $config->get('ip_blacklist', []);
		if (!empty($blacklist) && $this->isInTrustedRange($ip, $blacklist)) {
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

	/**
	 * 检查可疑请求特征
	 */
	private function checkSuspiciousRequest(): array
	{
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
		
		// 1. User-Agent 检查
		if (empty($userAgent)) {
			return ['allowed' => false, 'reason' => 'UA缺失', 'code' => 403];
		}
		
		if (preg_match('/(sqlmap|nikto|curl|wget|python|libwww|scanner)/i', $userAgent)) {
			return ['allowed' => false, 'reason' => '非法User-Agent', 'code' => 403];
		}

		// Configured bad agents
		$badAgents = $this->getConfig()->get('bad_user_agents', []);
		foreach ($badAgents as $bad) {
			if (stripos($userAgent, $bad) !== false) {
				return ['allowed' => false, 'reason' => '请求被拒绝', 'code' => 403];
			}
		}

		// 2. SQL注入特征（辅助检测层，核心防御靠参数化查询）
		$sqliPatterns = [
			'/\b(union\s+select|select\s+.*?\s+from|information_schema|benchmark\s*\(|sleep\s*\(|extractvalue\s*\(|updatexml\s*\(|load_file\s*\()/i',
			'/\b(or\s+1=1|and\s+1=1)\b/i',
			'/--\s*$/',
			'/\/\*.*\*\//',
			'/\b(waitfor\s+delay|system\s*\(|exec\s*\(|cmd\s*\(|passthru\s*\(|eval\s*\()/i',
			'/\b(if\s*\(\s*\d|case\s+when\s)/i',
			'/\b(concat\s*\(|char\s*\(|hex\s*\(|unhex\s*\(|ascii\s*\(|ord\s*\()/i',
		];

		// 3. XSS特征（辅助检测层，核心防御靠输出转义）
		$xssPatterns = [
			'/(<script|javascript:|vbscript:|data:text\/html)/i',
			'/<(svg|img|iframe|object|embed|math|details|marquee)\b[^>]*\bon\w+\s*=/i',
			'/\bon(load|error|mouseover|focus|click|dblclick|keydown|keyup|keypress|input|change|submit|animationend|toggle)\s*=/i',
			'/alert\s*\(/i',
			'/document\.(cookie|domain|write)/i',
		];

		// 4. 路径遍历特征（辅助检测层，核心防御靠 realpath 校验）
		$pathPatterns = [
			'/(\.\.[\/\\\\]|%2e%2e[\/\\\\%]|\.\.%2f|%2e%2e%5c)/i',
			'/[\/\\\\]etc[\/\\\\]passwd/i',
			'/[\/\\\\](windows|boot)[\/\\\\]win\.ini/i',
			'/\.(env|git|htaccess|htpasswd)\b/i',
		];

		// Only read first 8KB of body for pattern matching to avoid memory issues on large uploads
		// Use Request helper to avoid consuming php://input stream (read-once)
		$fullBody = Request::getRawBody();
		$postBody = substr($fullBody, 0, 8192);

		// 双重 URL 解码防绕过
		$decodedUri = rawurldecode(rawurldecode($uri));
		$decodedQuery = rawurldecode($_SERVER['QUERY_STRING'] ?? '');

		$checkTargets = [
			'uri' => $decodedUri,
			'query' => $decodedQuery,
			'post' => $postBody
		];

		// WAF 模式匹配为辅助日志层，仅记录可疑请求
		// 核心防御靠参数化查询、输出转义、realpath 校验
		$wafMode = $this->getConfig()->get('waf_block_mode', false);
		$ip = $this->getClientIP();

		foreach ($checkTargets as $key => $value) {
			if (empty($value)) continue;

			foreach ($sqliPatterns as $pattern) {
				if (preg_match($pattern, $value)) {
					Logger::warning("WAF-SQL注入: IP=$ip 目标=$key 规则=$pattern");
					if ($wafMode) {
						return ['allowed' => false, 'reason' => '检测到SQL注入特征', 'code' => 403];
					}
				}
			}

			foreach ($xssPatterns as $pattern) {
				if (preg_match($pattern, $value)) {
					Logger::warning("WAF-XSS: IP=$ip 目标=$key 规则=$pattern");
					if ($wafMode) {
						return ['allowed' => false, 'reason' => '检测到XSS特征', 'code' => 403];
					}
				}
			}

			if ($key === 'uri') {
				foreach ($pathPatterns as $pattern) {
					if (preg_match($pattern, $value)) {
						Logger::warning("WAF-路径遍历: IP=$ip 规则=$pattern");
						if ($wafMode) {
							return ['allowed' => false, 'reason' => '非法路径请求', 'code' => 403];
						}
					}
				}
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
		$ipBin = @inet_pton($ip);
		if ($ipBin === false) {
			return false;
		}

		foreach ($ranges as $range) {
			$range = trim((string)$range);
			if ($range === '') {
				continue;
			}
			if (strpos($range, '/') !== false) {
				list($subnet, $bits) = explode('/', $range);
				$subnetBin = @inet_pton($subnet);
				if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
					continue;
				}
				if ($this->cidrMatch($ipBin, $subnetBin, (int)$bits)) {
					return true;
				}
			} else {
				$rangeBin = @inet_pton($range);
				if ($rangeBin !== false && hash_equals($rangeBin, $ipBin)) {
					return true;
				}
			}
		}
		return false;
	}

	private function cidrMatch(string $ipBin, string $subnetBin, int $bits): bool
	{
		$maxBits = strlen($ipBin) * 8;
		if ($bits < 0 || $bits > $maxBits) {
			return false;
		}

		$fullBytes = intdiv($bits, 8);
		$remainingBits = $bits % 8;

		if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
			return false;
		}

		if ($remainingBits === 0) {
			return true;
		}

		$mask = (0xFF << (8 - $remainingBits)) & 0xFF;
		return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
	}

	// ========== Storage Layer (SQLite WAL) ==========

	private function loadBannedIPs(): array
	{
		if ($this->bannedCache !== null) {
			return $this->bannedCache;
		}
		if (!$this->db) { return []; }
		try {
			$stmt = $this->db->query('SELECT ip, banned_at, expires_at, reason FROM banned_ips');
			$rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
			$bans = [];
			foreach ($rows as $row) {
				$bans[$row['ip']] = [
					'banned_at' => (int)$row['banned_at'],
					'expires_at' => (int)$row['expires_at'],
					'reason' => $row['reason'],
				];
			}
			$this->bannedCache = $bans;
		} catch (\Throwable $e) {
			Logger::error('加载封禁IP列表失败: ' . $e->getMessage());
			$this->bannedCache = [];
		}
		return $this->bannedCache;
	}

	private function saveBannedIPs(array $bans): void
	{
		if (!$this->db) { return; }
		try {
			$this->db->exec('DELETE FROM banned_ips');
			$stmt = $this->db->prepare('INSERT INTO banned_ips (ip, banned_at, expires_at, reason) VALUES (?, ?, ?, ?)');
			foreach ($bans as $ip => $info) {
				$stmt->execute([$ip, $info['banned_at'] ?? 0, $info['expires_at'] ?? 0, $info['reason'] ?? '']);
			}
		} catch (\Throwable $e) {
			Logger::error('保存封禁IP列表失败: ' . $e->getMessage());
		}
		$this->bannedCache = $bans;
	}

	private function getRateLimitData(string $key): array
	{
		if (!$this->db) { return []; }
		try {
			$stmt = $this->db->prepare('SELECT window_start, count, data FROM rate_limits WHERE key = ?');
			$stmt->execute([$key]);
			$row = $stmt->fetch(\PDO::FETCH_ASSOC);
			if (!$row) { return []; }
			if ($row['data']) {
				return json_decode($row['data'], true) ?: [];
			}
			return ['ws' => (int)$row['window_start'], 'c' => (int)$row['count']];
		} catch (\Throwable $e) {
			Logger::error('获取限流数据失败: ' . $e->getMessage());
			return [];
		}
	}

	private function saveRateLimitData(string $key, array $data): void
	{
		$this->rateLimitCache[$key] = $data;
		$this->pendingWrites[$key] = $data;
	}

	private function saveRateLimitDataDirect(string $key, array $data): void
	{
		if (!$this->db) { return; }
		try {
			$ws = (int)($data['ws'] ?? 0);
			$c = (int)($data['c'] ?? 0);
			$extra = null;
			if (isset($data['attempts'])) {
				$extra = json_encode($data);
			}
			$stmt = $this->db->prepare('INSERT OR REPLACE INTO rate_limits (key, window_start, count, data) VALUES (?, ?, ?, ?)');
			$stmt->execute([$key, $ws, $c, $extra]);
		} catch (\Throwable $e) {
			Logger::error('保存限流数据失败: ' . $e->getMessage());
		}
	}

	private function deleteRateLimitData(string $key): void
	{
		if ($this->db) {
			try {
				$stmt = $this->db->prepare('DELETE FROM rate_limits WHERE key = ?');
				$stmt->execute([$key]);
			} catch (\Throwable $e) {
				Logger::error('删除限流数据失败: ' . $e->getMessage());
			}
		}
		unset($this->rateLimitCache[$key], $this->pendingWrites[$key]);
	}

	/**
	 * 清理过期数据
	 */
	public function cleanup(int $maxAge = 3600): array
	{
		$stats = ['rate_rows_deleted' => 0, 'expired_bans_removed' => 0];
		if (!$this->db) { return $stats; }
		$now = time();
		try {
			$stmt = $this->db->prepare('DELETE FROM rate_limits WHERE window_start < ?');
			$stmt->execute([$now - $maxAge]);
			$stats['rate_rows_deleted'] = $stmt->rowCount();

			$stmt = $this->db->prepare('DELETE FROM banned_ips WHERE expires_at <= ?');
			$stmt->execute([$now]);
			$stats['expired_bans_removed'] = $stmt->rowCount();
			if ($stats['expired_bans_removed'] > 0) { $this->bannedCache = null; }
		} catch (\Throwable $e) {
			Logger::error('防火墙清理失败: ' . $e->getMessage());
		}
		if ($stats['rate_rows_deleted'] > 0 || $stats['expired_bans_removed'] > 0) {
			Logger::info("防火墙清理: 删除 {$stats['rate_rows_deleted']} 条限流记录, 移除 {$stats['expired_bans_removed']} 个过期封禁");
		}
		return $stats;
	}

	/**
	 * 深度清理
	 */
	public function deepCleanup(): array
	{
		$stats = $this->cleanup(3600);
		if ($this->db) {
			try { $this->db->exec('VACUUM'); } catch (\Throwable $e) {}
		}
		return $stats;
	}

	public function getStats(): array
	{
		$rateRows = 0;
		if ($this->db) {
			try {
				$rateRows = (int)$this->db->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn();
			} catch (\Throwable $e) {}
		}
		return [
			'banned_ips' => count($this->getBannedIPs()),
			'rate_rows' => $rateRows,
		];
	}
}
