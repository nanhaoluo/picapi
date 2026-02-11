<?php

namespace App\Services;

use App\Core\Logger;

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
		return $this->enabled && count($this->nodes) > 0;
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
		$token = $this->requestRemoteToken($nodeUrl, $localPath);
		if ($token === null) {
			Logger::warning('LoadBalancer: failed to get remote token from ' . $nodeUrl);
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
	private function requestRemoteToken(string $nodeUrl, string $localPath): ?string
	{
		if (!function_exists('curl_init')) {
			Logger::error('LoadBalancer: cURL extension not available');
			return null;
		}

		$apiUrl = $nodeUrl . '/api/lb/token';
		$payload = json_encode(['path' => $localPath]);
		if ($payload === false) {
			Logger::error('LoadBalancer: json_encode failed for remote token request');
			return null;
		}

		$ch = @curl_init();
		if ($ch === false) {
			Logger::error('LoadBalancer: curl_init failed for remote token');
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

			$response = curl_exec($ch);
			$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

			if ($response === false) {
				Logger::error('LoadBalancer: remote token request failed: ' . curl_error($ch));
				return null;
			}

			if ($httpCode < 200 || $httpCode >= 300) {
				Logger::warning('LoadBalancer: remote token HTTP ' . $httpCode . ' from ' . $nodeUrl);
				return null;
			}

			$data = @json_decode($response, true);
			if (!is_array($data)) {
				Logger::warning('LoadBalancer: invalid remote token response from ' . $nodeUrl);
				return null;
			}

			$token = $data['token'] ?? null;
			if (!is_string($token) || empty($token)) {
				Logger::warning('LoadBalancer: empty token from ' . $nodeUrl);
				return null;
			}

			return $token;
		} catch (\Throwable $e) {
			Logger::error('LoadBalancer: remote token exception: ' . $e->getMessage());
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
			Logger::warning('LoadBalancer: secret key file not found');
			return '';
		}

		$secret = @file_get_contents($secretFile);
		if ($secret === false) {
			Logger::error('LoadBalancer: cannot read secret key file');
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
			// Must be a valid HTTP(S) URL
			if (!preg_match('#^https?://#i', $url)) {
				Logger::warning('LoadBalancer: invalid node URL: ' . $url);
				continue;
			}
			$this->nodes[] = [
				'url'    => $url,
				'weight' => max(1, (int)($node['weight'] ?? 1)),
				'name'   => $node['name'] ?? $url,
			];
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
			Logger::warning('LoadBalancer: no healthy nodes available');
			return null;
		}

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
	 * @param array $nodes Healthy nodes
	 * @return array Selected node
	 */
	private function selectByWeightedRR(array $nodes): array
	{
		// Build weighted list
		$weighted = [];
		foreach ($nodes as $node) {
			$w = $node['weight'] ?? 1;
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
	 * @param array $nodes Healthy nodes
	 * @return array Selected node
	 */
	private function selectByRandom(array $nodes): array
	{
		$totalWeight = 0;
		foreach ($nodes as $node) {
			$totalWeight += $node['weight'] ?? 1;
		}

		if ($totalWeight <= 0) {
			return $nodes[0];
		}

		$rand = mt_rand(1, $totalWeight);
		$cumulative = 0;
		foreach ($nodes as $node) {
			$cumulative += $node['weight'] ?? 1;
			if ($rand <= $cumulative) {
				return $node;
			}
		}

		return $nodes[0];
	}

	/**
	 * IP hash selection for session affinity
	 *
	 * @param array $nodes Healthy nodes
	 * @param string $ip Client IP
	 * @return array Selected node
	 */
	private function selectByIpHash(array $nodes, string $ip): array
	{
		$hash = crc32($ip);
		$index = abs($hash) % count($nodes);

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
			Logger::warning('LoadBalancer: cannot open RR counter file');
			return mt_rand(0, 9999);
		}

		try {
			if (!flock($fp, LOCK_EX)) {
				Logger::warning('LoadBalancer: cannot lock RR counter file');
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

		foreach ($this->nodes as $node) {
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
				Logger::info('LoadBalancer: skipping unhealthy node: ' . $url);
				continue;
			}

			$healthy[] = $node;
		}

		// If all nodes are unhealthy, return all (fallback)
		if (count($healthy) === 0 && count($this->nodes) > 0) {
			Logger::warning('LoadBalancer: all nodes unhealthy, using all as fallback');
			return $this->nodes;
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
	public function markNodeFailed(string $nodeUrl): void
	{
		$health = $this->loadHealthStatus();
		$now = time();

		$existing = $health[$nodeUrl] ?? ['fail_count' => 0, 'last_fail' => 0];
		$existing['fail_count'] = (int)($existing['fail_count'] ?? 0) + 1;
		$existing['last_fail'] = $now;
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
			Logger::error('LoadBalancer: failed to write health file');
		}
	}

	/**
	 * Mark a node as healthy (reset failure count)
	 *
	 * @param string $nodeUrl Node URL
	 */
	public function markNodeHealthy(string $nodeUrl): void
	{
		$health = $this->loadHealthStatus();

		if (!isset($health[$nodeUrl])) {
			return;
		}

		unset($health[$nodeUrl]);

		$result = @file_put_contents(
			self::HEALTH_FILE,
			json_encode($health, JSON_UNESCAPED_SLASHES),
			LOCK_EX
		);
		if ($result === false) {
			Logger::error('LoadBalancer: failed to write health file');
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
		$maxRetries = min(count($this->nodes), 3);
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
			$result = $this->fetchAndStream($fullUrl, $nodeUrl);
			if ($result) {
				$this->markNodeHealthy($nodeUrl);
				return true;
			}

			$this->markNodeFailed($nodeUrl);

			// If headers already sent (partial stream started), cannot retry or fallback
			if (headers_sent()) {
				Logger::error('LoadBalancer: headers already sent, cannot fallback');
				return true; // Prevent double output
			}

			Logger::warning('LoadBalancer: node failed, trying next: ' . $nodeUrl);
		}

		Logger::warning('LoadBalancer: all retries exhausted, falling back to local');
		return false;
	}

	/**
	 * Fetch remote image and stream to client
	 *
	 * @param string $url Full remote URL
	 * @param string $nodeUrl Node base URL (for logging)
	 * @return bool Success
	 */
	private function fetchAndStream(string $url, string $nodeUrl): bool
	{
		if (!function_exists('curl_init')) {
			Logger::error('LoadBalancer: cURL extension not available');
			return false;
		}

		$ch = @curl_init();
		if ($ch === false) {
			Logger::error('LoadBalancer: curl_init failed');
			return false;
		}

		try {
			curl_setopt_array($ch, [
				CURLOPT_URL            => $url,
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_HEADER         => false,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS      => 3,
				CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT        => self::TRANSFER_TIMEOUT,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_USERAGENT      => 'PicAPI-LB/1.0',
				CURLOPT_HTTPHEADER     => [
					'Accept: image/webp,image/*,*/*',
				],
			]);

			// First do a HEAD request to check availability and get content info
			curl_setopt($ch, CURLOPT_NOBODY, true);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_exec($ch);

			$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode < 200 || $httpCode >= 400) {
				Logger::warning('LoadBalancer: HEAD check failed: ' . $url . ' HTTP ' . $httpCode);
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
				Logger::error('LoadBalancer: stream failed from ' . $nodeUrl . ': ' . $err);
				return false;
			}

			if ($finalCode < 200 || $finalCode >= 400) {
				Logger::warning('LoadBalancer: GET failed: ' . $url . ' HTTP ' . $finalCode);
				return false;
			}

			return true;
		} catch (\Throwable $e) {
			Logger::error('LoadBalancer: exception during proxy: ' . $e->getMessage());
			return false;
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

		foreach ($this->nodes as $node) {
			$url = $node['url'] ?? '';
			$h = $health[$url] ?? null;
			$nodeStatus[] = [
				'name'       => $node['name'] ?? $url,
				'url'        => $url,
				'weight'     => $node['weight'] ?? 1,
				'healthy'    => $h === null || (time() - ($h['last_fail'] ?? 0)) >= self::HEALTH_CACHE_TTL,
				'fail_count' => $h['fail_count'] ?? 0,
				'last_fail'  => $h['last_fail'] ?? null,
			];
		}

		return [
			'enabled'  => $this->enabled,
			'strategy' => $this->strategy,
			'nodes'    => $nodeStatus,
		];
	}
}
