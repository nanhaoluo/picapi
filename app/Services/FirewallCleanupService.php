<?php

namespace App\Services;

use App\Core\Firewall;
use App\Core\Logger;

/**
 * 防火墙自动清理服务
 *
 * 优化：
 * - 概率触发已移至 SecurityMiddleware 层（1/200），避免每次实例化服务
 * - 使用 filemtime 替代读取文件内容判断时间
 * - 清理失败不影响正常请求
 */
class FirewallCleanupService
{
	private static ?FirewallCleanupService $instance = null;
	private string $lastCleanupFile;
	private int $cleanupInterval = 3600;

	public function __construct()
	{
		$this->lastCleanupFile = __DIR__ . '/../../storage/.last_firewall_cleanup';
	}

	public static function getInstance(): self
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 检查并执行清理（概率过滤已在中间件层完成）
	 *
	 * @param bool $force 强制执行
	 * @return array|null 清理统计，未执行返回 null
	 */
	public function checkAndCleanup(bool $force = false): ?array
	{
		if (!$force && !$this->shouldCleanup()) {
			return null;
		}

		try {
			$stats = $this->performCleanup();
			$this->updateLastCleanupTime();
			return $stats;
		} catch (\Throwable $e) {
			Logger::error('防火墙清理异常: ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * 判断是否需要清理（用 filemtime 替代读文件）
	 */
	private function shouldCleanup(): bool
	{
		if (!file_exists($this->lastCleanupFile)) {
			return true;
		}

		$mtime = @filemtime($this->lastCleanupFile);
		if ($mtime === false) {
			return true;
		}

		return (time() - $mtime) >= $this->cleanupInterval;
	}

	private function performCleanup(): array
	{
		$firewall = Firewall::getInstance();
		$config = FirewallConfig::getInstance();

		$maxAge = $config->get('cleanup_max_age', 3600);
		$deepCleanup = $config->get('cleanup_deep_mode', false);

		if ($deepCleanup) {
			return $firewall->deepCleanup();
		}

		return $firewall->cleanup($maxAge);
	}

	/**
	 * 更新清理时间（用 touch 替代写文件内容）
	 */
	private function updateLastCleanupTime(): bool
	{
		$result = @touch($this->lastCleanupFile);
		if ($result === false) {
			$result = @file_put_contents($this->lastCleanupFile, (string)time());
			if ($result === false) {
				Logger::error('updateLastCleanupTime: 无法更新清理时间');
				return false;
			}
		}
		return true;
	}

	public function getLastCleanupTime(): ?int
	{
		if (!file_exists($this->lastCleanupFile)) {
			return null;
		}

		$mtime = @filemtime($this->lastCleanupFile);
		return ($mtime !== false) ? $mtime : null;
	}

	public function setCleanupInterval(int $seconds): void
	{
		$this->cleanupInterval = max(300, $seconds);
	}

	public function getCleanupInterval(): int
	{
		return $this->cleanupInterval;
	}

	public function getNextCleanupTime(): ?int
	{
		$lastCleanup = $this->getLastCleanupTime();
		if ($lastCleanup === null) {
			return time();
		}
		return $lastCleanup + $this->cleanupInterval;
	}

	public function getCleanupStats(): array
	{
		$lastCleanup = $this->getLastCleanupTime();
		$nextCleanup = $this->getNextCleanupTime();
		$now = time();

		return [
			'last_cleanup' => $lastCleanup,
			'last_cleanup_ago' => $lastCleanup !== null ? $now - $lastCleanup : null,
			'next_cleanup' => $nextCleanup,
			'next_cleanup_in' => $nextCleanup !== null ? max(0, $nextCleanup - $now) : null,
			'cleanup_interval' => $this->cleanupInterval,
		];
	}
}
