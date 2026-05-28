<?php

namespace App\Services;

use App\Core\Logger;
use App\Services\RemoteUrlGuard;

/**
 * Load Balancer Service
 *
 * Reverse proxy mode: select a backend node and fetch the image,
 * then stream it to the client. The real source URL is never exposed.
 *
 * CDN mode: redirect client to CDN node via 302, lower latency.
 *
 * Supported strategies: weighted-round-robin, random, ip-hash, cdn
 */
class LoadBalancerService
{
	// Connection timeout (seconds)
	const CONNECT_TIMEOUT = 3;

	// Transfer timeout (seconds)
	const TRANSFER_TIMEOUT = 10;

	// Stream buffer size
	const STREAM_BUFFER = 8192;

	// Health check cache TTL (seconds)
	const HEALTH_CACHE_TTL = 60;

	// Config file path
	const CONFIG_FILE = __DIR__ . '/../../storage/config.php';

	// Health status file
	const HEALTH_FILE = __DIR__ . '/../../storage/cache/lb_health.json';

	/** @var array Loaded node list */
	private array $nodes = [];

	/** @var string Strategy: weighted-round-robin | random | ip-hash | cdn */
	private string $strategy = 'weighted-round-robin';

	/** @var bool Whether load balancing is enabled */
	private bool $enabled = false;

	private string $topologyMode = 'flat';
	private array $primaryGroups = [];
	private array $backupGroups = [];
	private bool $attackMigration = false;
	private string $attackMigrationGroup = '';
	private int $attackFailThreshold = 5;
	private int $attackWindow = 120;

	/** @var int Round-robin counter file */
	const RR_COUNTER_FILE = __DIR__ . '/../../storage/cache/lb_rr_counter.txt';

	public function __construct()
	{
		$this->loadConfig();
	}

	/**
	 * Check if load balancing is enabled and has valid nodes
	 *
	 * @return bool
	 */
	public function isEnabled(): bool
	{
		return $this->enabled && count($this->getEnabledNodes()) > 0;
	}

	/**
	 * Check if CDN mode is active
	 *
	 * @return bool
	 */
	public function isCdnMode(): bool
	{
		return $this->isEnabled() && $this->strategy === 'cdn';
	}

	/**
	 * Get CDN redirect URL with a one-time token
	 * Generates a token on the CDN node side so the final URL is also one-time.
	 * CDN node must run the same PicAPI to consume the token.
	 *
	 * @param string $localPath Local relative path (e.g. /uploads/user/pc/hash.webp)
	 * @return string|null CDN token URL (e.g. https://cdn.example.com/imgs/{token}) or null
	 */
	public function getCdnUrl(string $localPath): ?string
	{
		if (!$this->isCdnMode()) {
			return null;
		}

		$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$node = $this->selectNode($clientIp);
		if ($node === null) {
			return null;
		}

		$nodeUrl = $node['url'] ?? '';
		if (empty($nodeUrl)) {
			return null;
		}

		// Request a one-time token from the CDN node
		$token = $this->requestRemoteToken($nodeUrl, $localPath, $node['resolved_ip'] ?? null);
		if ($token === null) {
			Logger::warning('负载均衡: 从远程节点获取令牌失败 ' . $nodeUrl);
			return null;
		}

		return $nodeUrl . '/imgs/' . $token;
	}

	/**
	 * Request a one-time image token from a remote CDN node
	 *
	 * @param string $nodeUrl CDN node base URL
	 * @param string $localPath Local image path
	 * @return string|null Remote token or null on failure
	 */
	private function requestRemoteToken(string $nodeUrl, string $localPath, ?string $resolvedIp = null): ?string
	{
		if (!function_exists('curl_init')) {
			Logger::error('负载均衡: cURL扩展不可用');
			return null;
		}

		$apiUrl = $nodeUrl . '/api/lb/token';
		$payload = json_encode(['path' => $localPath]);
		if ($payload === false) {
			Logger::error('负载均衡: 远程令牌请求JSON编码失败');
			return null;
		}

		$ch = @curl_init();
		if ($ch === false) {
			Logger::error('负载均衡: 远程令牌curl_init失败');
			return null;
		}

		try {
			// Read shared secret for inter-node auth
			$secret = $this->getSharedSecret();

			curl_setopt_array($ch, [
				CURLOPT_URL            => $apiUrl,
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $payload,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT        => 5,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_HTTPHEADER     => [
					'Content-Type: application/json',
					'X-LB-Secret: ' . $secret,
				],
			]);

			$this->pinResolvedIp($ch, $apiUrl, $resolvedIp);

			$response = curl_exec($ch);
			$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

			if ($response === false) {
				Logger::error('负载均衡: 远程令牌请求失败: ' . curl_error($ch));
				return null;
			}

			if ($httpCode < 200 || $httpCode >= 300) {
				Logger::warning('负载均衡: 远程令牌HTTP ' . $httpCode . ' 来自 ' . $nodeUrl);
				return null;
			}

			$data = @json_decode($response, true);
			if (!is_array($data)) {
				Logger::warning('负载均衡: 远程令牌响应无效 来自 ' . $nodeUrl);
				return null;
			}

			$token = $data['token'] ?? null;
			if (!is_string($token) || empty($token)) {
				Logger::warning('负载均衡: 远程令牌为空 来自 ' . $nodeUrl);
				return null;
			}

			return $token;
		} catch (\Throwable $e) {
			Logger::error('负载均衡: 远程令牌异常: ' . $e->getMessage());
			return null;
		} finally {
			curl_close($ch);
		}
	}

	/**
	 * Get shared secret for inter-node authentication
	 *
	 * @return string Secret key
	 */
	private function getSharedSecret(): string
	{
		$secretFile = __DIR__ . '/../../storage/.secret_key';
		if (!file_exists($secretFile)) {
			Logger::warning('负载均衡: 密钥文件不存在');
			return '';
		}

		$secret = @file_get_contents($secretFile);
		if ($secret === false) {
			Logger::error('负载均衡: 无法读取密钥文件');
			return '';
		}

		return trim($secret);
	}

	/**
	 * Load configuration from storage/config.php
	 */
	private function loadConfig(): void
	{
		if (!file_exists(self::CONFIG_FILE)) {
			return;
		}

		$config = require self::CONFIG_FILE;
		if (!is_array($config)) {
			return;
		}

		$lb = $config['load_balancer'] ?? null;
		if (!is_array($lb)) {
			return;
		}

		$this->enabled = (bool)($lb['enabled'] ?? false);
		$this->strategy = $lb['strategy'] ?? 'weighted-round-robin';

		$nodes = $lb['nodes'] ?? [];
		if (!is_array($nodes)) {
			return;
		}

		// Validate and normalize nodes
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$url = rtrim($node['url'] ?? '', '/');
			if (empty($url)) {
				continue;
			}
			// Must be a valid public HTTP(S) URL.
			$resolvedIp = null;
			if (!RemoteUrlGuard::validate($url, $resolvedIp)) {
				Logger::warning('负载均衡: 不安全或无效的节点URL: ' . $url);
				continue;
			}
			$this->nodes[] = [
				'url'         => $url,
				'resolved_ip' => $resolvedIp,
				'weight'      => max(1, (int)($node['weight'] ?? 1)),
				'name'        => $node['name'] ?? $url,
				'enabled'     => isset($node['enabled']) ? (bool)$node['enabled'] : true,
				'group'       => is_string($node['group'] ?? null) ? trim((string)$node['group']) : '',
			];
		}

		// Ensure at least one node exists (self) if enabled and empty
		if ($this->enabled && empty($this->nodes)) {
			$scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
			$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
			$selfUrl = $scheme . '://' . $host;
			$this->nodes[] = [
				'url'         => $selfUrl,
				'resolved_ip' => null,
				'weight'      => 1,
				'name'        => 'Local Node (Auto)',
				'enabled'     => true,
				'group'       => 'default'
			];
			Logger::info('负载均衡: 未配置节点，已添加自身为默认节点: ' . $selfUrl);
		}

		$topology = $lb['topology'] ?? [];
		if (is_array($topology)) {
			$mode = $topology['mode'] ?? 'flat';
			$this->topologyMode = in_array($mode, ['flat', 'priority'], true) ? $mode : 'flat';
			$this->primaryGroups = $this->normalizeGroupList($topology['primary_groups'] ?? []);
			$this->backupGroups = $this->normalizeGroupList($topology['backup_groups'] ?? []);
			$this->attackMigration = (bool)($topology['attack_migration'] ?? false);
			$this->attackMigrationGroup = is_string($topology['attack_group'] ?? null) ? trim((string)$topology['attack_group']) : '';
			$threshold = (int)($topology['attack_fail_threshold'] ?? $this->attackFailThreshold);
			$this->attackFailThreshold = max(1, min(20, $threshold));
			$window = (int)($topology['attack_window'] ?? $this->attackWindow);
			$this->attackWindow = max(30, min(1800, $window));
		}
	}

	/**
	 * Get all configured nodes
	 *
	 * @return array
	 */
	public function getNodes(): array
	{
		return $this->nodes;
	}

	private function getEnabledNodes(): array
	{
		$enabled = [];
		foreach ($this->nodes as $node) {
			if (($node['enabled'] ?? true) === true) {
				$enabled[] = $node;
			}
		}
		return $enabled;
	}

	private function pinResolvedIp($ch, string $url, ?string $resolvedIp): void
	{
		if ($resolvedIp === null || $resolvedIp === '') {
			return;
		}

		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['host'])) {
			return;
		}

		$scheme = strtolower((string)($parts['scheme'] ?? 'http'));
		$port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
		curl_setopt($ch, CURLOPT_RESOLVE, [$parts['host'] . ':' . $port . ':' . $resolvedIp]);
	}

	private function normalizeGroupList($groups): array
	{
		if (!is_array($groups)) {
			return [];
		}
		$list = [];
		foreach ($groups as $group) {
			$g = trim((string)$group);
			if ($g === '') {
				continue;
			}
			$list[] = $g;
		}
		return array_values(array_unique($list));
	}

	private function getGroupKey(array $node): string
	{
		$group = trim((string)($node['group'] ?? ''));
		if ($group === '') {
			return '__default__';
		}
		return mb_strtolower($group);
	}

	private function getUnderAttackGroups(array $health, int $now): array
	{
		$groups = [];
		foreach ($this->nodes as $node) {
			$url = $node['url'] ?? '';
			if ($url === '') {
				continue;
			}
			$h = $health[$url] ?? null;
			if (!is_array($h)) {
				continue;
			}
			$failCount = (int)($h['fail_count'] ?? 0);
			$lastFail = (int)($h['last_fail'] ?? 0);
			if ($failCount >= $this->attackFailThreshold && $lastFail > 0 && ($now - $lastFail) <= $this->attackWindow) {
				$groups[$this->getGroupKey($node)] = true;
			}
		}
		return array_keys($groups);
	}

	private function applyTopology(array $nodes, array $attackGroups): array
	{
		if ($this->topologyMode !== 'priority') {
			return $nodes;
		}

		$ordered = [];
		if ($this->attackMigration && count($attackGroups) > 0 && $this->attackMigrationGroup !== '') {
			$ordered[] = $this->attackMigrationGroup;
		}
		$ordered = array_merge($ordered, $this->primaryGroups, $this->backupGroups);
		$ordered = array_values(array_unique(array_map('mb_strtolower', array_map('trim', $ordered))));

		if (count($ordered) === 0) {
			return $nodes;
		}

		foreach ($ordered as $group) {
			if ($group === '') {
				continue;
			}
			if (in_array($group, $attackGroups, true)) {
				continue;
			}
			$groupNodes = array_values(array_filter($nodes, function ($node) use ($group) {
				return $this->getGroupKey($node) === $group;
			}));
			if (count($groupNodes) > 0) {
				return $groupNodes;
			}
		}

		return $nodes;
	}

	/**
	 * Get current strategy
	 *
	 * @return string
	 */
	public function getStrategy(): string
	{
		return $this->strategy;
	}

	/**
	 * Select a backend node based on current strategy
	 *
	 * @param string|null $clientIp Client IP for ip-hash strategy
	 * @return array|null Selected node or null if none available
	 */
	public function selectNode(?string $clientIp = null): ?array
	{
		if (!$this->isEnabled()) {
			return null;
		}

		$healthy = $this->getHealthyNodes();
		if (count($healthy) === 0) {
			Logger::warning('负载均衡: 无可用健康节点');
			return null;
		}

		// Re-index array to ensure continuous keys for random/ip-hash access
		$healthy = array_values($healthy);

		switch ($this->strategy) {
			case 'ip-hash':
				return $this->selectByIpHash($healthy, $clientIp ?? '127.0.0.1');
			case 'random':
				return $this->selectByRandom($healthy);
			case 'weighted-round-robin':
			default:
				return $this->selectByWeightedRR($healthy);
		}
	}

	/**
	 * Weighted round-robin selection
	 *
	 * @param array $nodes Healthy nodes (indexed 0..N)
	 * @return array Selected node
	 */
	private function selectByWeightedRR(array $nodes): array
	{
		// Build weighted list
		$weighted = [];
		foreach ($nodes as $node) {
			$w = max(1, (int)($node['weight'] ?? 1));
			for ($i = 0; $i < $w; $i++) {
				$weighted[] = $node;
			}
		}

		$total = count($weighted);
		if ($total === 0) {
			return $nodes[0];
		}

		// Atomic counter via file
		$counter = $this->getAndIncrementCounter();
		$index = $counter % $total;

		return $weighted[$index];
	}

	/**
	 * Random selection (weighted)
	 *
	 * @param array $nodes Healthy nodes (indexed 0..N)
	 * @return array Selected node
	 */
	private function selectByRandom(array $nodes): array
	{
		$totalWeight = 0;
		foreach ($nodes as $node) {
			$totalWeight += max(1, (int)($node['weight'] ?? 1));
		}

		if ($totalWeight <= 0) {
			return $nodes[0];
		}

		$rand = mt_rand(1, $totalWeight);
		$cumulative = 0;
		foreach ($nodes as $node) {
			$cumulative += max(1, (int)($node['weight'] ?? 1));
			if ($rand <= $cumulative) {
				return $node;
			}
		}

		return $nodes[0];
	}

	/**
	 * IP hash selection for session affinity
	 *
	 * @param array $nodes Healthy nodes (indexed 0..N)
	 * @param string $ip Client IP
	 * @return array Selected node
	 */
	private function selectByIpHash(array $nodes, string $ip): array
	{
		$hash = crc32($ip);
		$count = count($nodes);
		if ($count === 0) return $nodes[0] ?? []; // Should not happen given check in selectNode
		
		$index = abs($hash) % $count;

		return $nodes[$index];
	}

	/**
	 * Get and increment atomic round-robin counter
	 *
	 * @return int Current counter value
	 */
	private function getAndIncrementCounter(): int
	{
		$dir = dirname(self::RR_COUNTER_FILE);
		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}

		$fp = @fopen(self::RR_COUNTER_FILE, 'c+');
		if ($fp === false) {
			Logger::warning('负载均衡: 无法打开轮询计数器文件');
			return mt_rand(0, 9999);
		}

		try {
			if (!flock($fp, LOCK_EX)) {
				Logger::warning('负载均衡: 无法锁定轮询计数器文件');
				return mt_rand(0, 9999);
			}

			$raw = @fread($fp, 20);
			$counter = ($raw !== false && $raw !== '') ? (int)$raw : 0;
			$next = $counter + 1;

			// Prevent overflow
			if ($next > 999999999) {
				$next = 0;
			}

			rewind($fp);
			ftruncate($fp, 0);
			fwrite($fp, (string)$next);
			flock($fp, LOCK_UN);

			return $counter;
		} finally {
			fclose($fp);
		}
	}

	/**
	 * Get healthy nodes (filter out recently failed nodes)
	 *
	 * @return array Healthy node list
	 */
	private function getHealthyNodes(): array
	{
		$health = $this->loadHealthStatus();
		$now = time();
		$healthy = [];
		$enabledNodes = $this->getEnabledNodes();

		foreach ($enabledNodes as $node) {
			$url = $node['url'] ?? '';
			$status = $health[$url] ?? null;

			if ($status === null) {
				// No health record, assume healthy
				$healthy[] = $node;
				continue;
			}

			$failCount = (int)($status['fail_count'] ?? 0);
			$lastFail = (int)($status['last_fail'] ?? 0);

			// Node recovers after HEALTH_CACHE_TTL seconds since last failure
			if ($failCount > 0 && ($now - $lastFail) < self::HEALTH_CACHE_TTL) {
				Logger::info('负载均衡: 跳过不健康节点: ' . $url);
				continue;
			}

			$healthy[] = $node;
		}

		$attackGroups = $this->attackMigration ? $this->getUnderAttackGroups($health, $now) : [];
		if ($this->attackMigration && count($attackGroups) > 0) {
			$healthy = array_values(array_filter($healthy, function ($node) use ($attackGroups) {
				return !in_array($this->getGroupKey($node), $attackGroups, true);
			}));
		}
		$healthy = $this->applyTopology($healthy, $attackGroups);

		// If all nodes are unhealthy, return all (fallback)
		if (count($healthy) === 0 && count($enabledNodes) > 0) {
			Logger::warning('负载均衡: 所有节点不健康，使用全部节点作为回退');
			return $this->applyTopology($enabledNodes, $attackGroups);
		}

		return $healthy;
	}

	/**
	 * Load health status from cache file
	 *
	 * @return array Health status map [url => {fail_count, last_fail}]
	 */
	private function loadHealthStatus(): array
	{
		if (!file_exists(self::HEALTH_FILE)) {
			return [];
		}

		$raw = @file_get_contents(self::HEALTH_FILE);
		if ($raw === false) {
			return [];
		}

		$data = @json_decode($raw, true);

		return is_array($data) ? $data : [];
	}

	/**
	 * Mark a node as failed
	 *
	 * @param string $nodeUrl Node URL
	 */
	public function markNodeFailed(string $nodeUrl, ?int $latencyMs = null): void
	{
		$health = $this->loadHealthStatus();
		$now = time();

		$existing = $health[$nodeUrl] ?? ['fail_count' => 0, 'last_fail' => 0];
		$existing['fail_count'] = (int)($existing['fail_count'] ?? 0) + 1;
		$existing['last_fail'] = $now;
		$existing['last_check'] = $now;
		if ($latencyMs !== null) {
			$existing['last_latency'] = $latencyMs;
		}
		$health[$nodeUrl] = $existing;

		$dir = dirname(self::HEALTH_FILE);
		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}

		$result = @file_put_contents(
			self::HEALTH_FILE,
			json_encode($health, JSON_UNESCAPED_SLASHES),
			LOCK_EX
		);
		if ($result === false) {
			Logger::error('负载均衡: 写入健康状态文件失败');
		}
	}

	/**
		* Mark a node as healthy (reset failure count)
		*
		* @param string $nodeUrl Node URL
		*/
	public function markNodeHealthy(string $nodeUrl, ?int $latencyMs = null): void
	{
		$health = $this->loadHealthStatus();
		$now = time();
		$existing = $health[$nodeUrl] ?? ['fail_count' => 0, 'last_fail' => 0];
		$existing['fail_count'] = 0;
		$existing['last_fail'] = 0;
		$existing['last_check'] = $now;
		if ($latencyMs !== null) {
			$existing['last_latency'] = $latencyMs;
		}
		$health[$nodeUrl] = $existing;

		$result = @file_put_contents(
			self::HEALTH_FILE,
			json_encode($health, JSON_UNESCAPED_SLASHES),
			LOCK_EX
		);
		if ($result === false) {
			Logger::error('负载均衡: 写入健康状态文件失败');
		}
	}

	/**
	 * Fetch image from a backend node and stream to client (reverse proxy)
	 *
	 * The client never sees the real backend URL.
	 *
	 * @param string $localPath Local relative path (e.g. /uploads/user/pc/hash.webp)
	 * @return bool true if successfully proxied, false to fallback to local
	 */
	public function proxyImage(string $localPath): bool
	{
		if (!$this->isEnabled()) {
			return false;
		}

		$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$maxRetries = min(count($this->getEnabledNodes()), 3);
		$tried = [];

		for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
			$node = $this->selectNode($clientIp);
			if ($node === null) {
				return false;
			}

			$nodeUrl = $node['url'] ?? '';
			// Avoid retrying the same node
			if (in_array($nodeUrl, $tried, true)) {
				continue;
			}
			$tried[] = $nodeUrl;

			$fullUrl = $nodeUrl . $localPath;
			$result = $this->fetchAndStream($fullUrl, $nodeUrl, $node['resolved_ip'] ?? null);
			if ($result) {
				$this->markNodeHealthy($nodeUrl);
				return true;
			}

			$this->markNodeFailed($nodeUrl);

			// If headers already sent (partial stream started), cannot retry or fallback
			if (headers_sent()) {
				Logger::error('负载均衡: 响应头已发送，无法回退');
				return true; // Prevent double output
			}

			Logger::warning('负载均衡: 节点失败，尝试下一个: ' . $nodeUrl);
		}

		Logger::warning('负载均衡: 所有重试已耗尽，回退到本地');
		return false;
	}

	/**
	 * Fetch remote image and stream to client
	 *
	 * @param string $url Full remote URL
	 * @param string $nodeUrl Node base URL (for logging)
	 * @return bool Success
	 */
	private function fetchAndStream(string $url, string $nodeUrl, ?string $resolvedIp = null): bool
	{
		if (!function_exists('curl_init')) {
			Logger::error('负载均衡: cURL扩展不可用');
			return false;
		}

		$ch = @curl_init();
		if ($ch === false) {
			Logger::error('负载均衡: curl_init失败');
			return false;
		}

		try {
			curl_setopt_array($ch, [
				CURLOPT_URL            => $url,
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_HEADER         => false,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_MAXREDIRS      => 3,
				CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT        => self::TRANSFER_TIMEOUT,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_USERAGENT      => 'PicAPI-LB/1.0',
				CURLOPT_HTTPHEADER     => [
					'Accept: image/webp,image/*,*/*',
				],
			]);

			$this->pinResolvedIp($ch, $url, $resolvedIp);

			// First do a HEAD request to check availability and get content info
			curl_setopt($ch, CURLOPT_NOBODY, true);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_exec($ch);

			$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode < 200 || $httpCode >= 400) {
				Logger::warning('负载均衡: HEAD检查失败: ' . $url . ' HTTP ' . $httpCode);
				return false;
			}

			$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/webp';
			$contentLength = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);

			// Now do the actual GET request with streaming
			curl_setopt($ch, CURLOPT_NOBODY, false);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);

			// Set response headers before streaming
			if (!headers_sent()) {
				header('Content-Type: ' . $contentType);
				if ($contentLength > 0) {
					header('Content-Length: ' . $contentLength);
				}
				header('Cache-Control: no-store, no-cache, must-revalidate');
				header('Pragma: no-cache');
				header('X-Content-Type-Options: nosniff');
			}

			// Stream callback
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, string $data) {
				$len = strlen($data);
				echo $data;
				if (connection_aborted()) {
					return 0; // Abort transfer
				}
				return $len;
			});

			$result = curl_exec($ch);
			$finalCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

			if ($result === false) {
				$err = curl_error($ch);
				Logger::error('负载均衡: 流式传输失败 来自 ' . $nodeUrl . ': ' . $err);
				return false;
			}

			if ($finalCode < 200 || $finalCode >= 400) {
				Logger::warning('负载均衡: GET请求失败: ' . $url . ' HTTP ' . $finalCode);
				return false;
			}

			return true;
		} catch (\Throwable $e) {
			Logger::error('负载均衡: 代理过程异常: ' . $e->getMessage());
			return false;
		} finally {
			curl_close($ch);
		}
	}

	public function refreshHealth(): array
	{
		if (!$this->isEnabled()) {
			return $this->getStatus();
		}

		foreach ($this->getEnabledNodes() as $node) {
			$url = $node['url'] ?? '';
			if ($url === '') {
				continue;
			}
			$result = $this->checkNodeHealth($url, $node['resolved_ip'] ?? null);
			if ($result['ok']) {
				$this->markNodeHealthy($url, $result['latency']);
			} else {
				$this->markNodeFailed($url, $result['latency']);
			}
		}

		return $this->getStatus();
	}

	private function checkNodeHealth(string $nodeUrl, ?string $resolvedIp = null): array
	{
		if (!function_exists('curl_init')) {
			Logger::error('负载均衡: cURL扩展不可用');
			return ['ok' => false, 'latency' => null];
		}

		$target = rtrim($nodeUrl, '/') . '/';
		$ch = @curl_init();
		if ($ch === false) {
			Logger::error('负载均衡: curl_init失败');
			return ['ok' => false, 'latency' => null];
		}

		try {
			$start = microtime(true);
			curl_setopt_array($ch, [
				CURLOPT_URL            => $target,
				CURLOPT_NOBODY         => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_MAXREDIRS      => 2,
				CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT        => self::CONNECT_TIMEOUT,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_USERAGENT      => 'PicAPI-LB-Health/1.0',
			]);

			$this->pinResolvedIp($ch, $target, $resolvedIp);

			curl_exec($ch);
			$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$latency = (int)round((microtime(true) - $start) * 1000);
			if ($httpCode >= 200 && $httpCode < 400) {
				return ['ok' => true, 'latency' => $latency];
			}

			Logger::warning('负载均衡: 健康检查失败: ' . $target . ' HTTP ' . $httpCode);
			return ['ok' => false, 'latency' => $latency];
		} catch (\Throwable $e) {
			Logger::error('负载均衡: 健康检查异常: ' . $e->getMessage());
			return ['ok' => false, 'latency' => null];
		} finally {
			curl_close($ch);
		}
	}

	/**
	 * Get load balancer status for admin API
	 *
	 * @return array Status info
	 */
	public function getStatus(): array
	{
		$health = $this->loadHealthStatus();
		$nodeStatus = [];
		$now = time();
		$attackGroups = $this->attackMigration ? $this->getUnderAttackGroups($health, $now) : [];

		foreach ($this->nodes as $node) {
			$url = $node['url'] ?? '';
			$h = $health[$url] ?? null;
			$nodeEnabled = ($node['enabled'] ?? true) === true;
			$healthy = $nodeEnabled && ($h === null || (time() - ($h['last_fail'] ?? 0)) >= self::HEALTH_CACHE_TTL);
			$nodeStatus[] = [
				'name'         => $node['name'] ?? $url,
				'url'          => $url,
				'weight'       => $node['weight'] ?? 1,
				'enabled'      => $nodeEnabled,
				'group'        => $node['group'] ?? '',
				'healthy'      => $healthy,
				'fail_count'   => $h['fail_count'] ?? 0,
				'last_fail'    => $h['last_fail'] ?? null,
				'last_check'   => $h['last_check'] ?? null,
				'last_latency' => $h['last_latency'] ?? null,
			];
		}

		return [
			'enabled'  => $this->enabled,
			'strategy' => $this->strategy,
			'nodes'    => $nodeStatus,
			'topology' => [
				'mode' => $this->topologyMode,
				'primary_groups' => $this->primaryGroups,
				'backup_groups' => $this->backupGroups,
				'attack_migration' => $this->attackMigration,
				'attack_group' => $this->attackMigrationGroup,
				'attack_fail_threshold' => $this->attackFailThreshold,
				'attack_window' => $this->attackWindow
			],
			'attack_groups' => $attackGroups
		];
	}
}
