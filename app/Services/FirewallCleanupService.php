<?php

namespace App\Services;

use App\Core\Firewall;
use App\Core\Logger;

/**
 * 防火墙自动清理服务
 * 
 * 功能说明：
 * - 定期清理过期的速率限制文件
 * - 清理过期的IP封禁记录
 * - 支持普通清理和深度清理模式
 * - 自动记录最后清理时间
 * 
 * 使用方式：
 * $service = FirewallCleanupService::getInstance();
 * $stats = $service->checkAndCleanup();
 */
class FirewallCleanupService
{
	private static ?FirewallCleanupService $instance = null;
	private string $lastCleanupFile;
	private int $cleanupInterval = 3600; // 默认每小时清理一次
	
	/**
	 * 构造函数
	 * 初始化清理时间记录文件路径
	 */
	public function __construct()
	{
		$this->lastCleanupFile = __DIR__ . '/../../storage/.last_firewall_cleanup';
	}
	
	/**
	 * 获取服务单例
	 * @return self 服务实例
	 */
	public static function getInstance(): self
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}
	
	/**
	 * 检查是否需要清理，如果需要则执行
	 * @param bool $force 强制执行清理
	 * @return array|null 清理统计信息，如果未执行则返回 null
	 */
	public function checkAndCleanup(bool $force = false): ?array
	{
		if (!$force && !$this->shouldCleanup()) {
			return null;
		}
		
		$stats = $this->performCleanup();
		$this->updateLastCleanupTime();
		
		return $stats;
	}
	
	/**
	 * 判断是否应该执行清理
	 * @return bool 是否需要清理
	 */
	private function shouldCleanup(): bool
	{
		if (!file_exists($this->lastCleanupFile)) {
			return true;
		}
		
		$content = @file_get_contents($this->lastCleanupFile);
		if ($content === false) {
			Logger::warning("shouldCleanup: 无法读取清理时间文件");
			return true;
		}
		
		$lastCleanup = (int) $content;
		return (time() - $lastCleanup) >= $this->cleanupInterval;
	}
	
	/**
	 * 执行清理操作
	 * @return array 清理统计信息
	 */
	private function performCleanup(): array
	{
		$firewall = Firewall::getInstance();
		$config = FirewallConfig::getInstance();
		
		// 获取配置的清理参数
		$maxAge = $config->get('cleanup_max_age', 3600); // 默认1小时
		$deepCleanup = $config->get('cleanup_deep_mode', false); // 是否启用深度清理
		
		if ($deepCleanup) {
			$stats = $firewall->deepCleanup();
		} else {
			$stats = $firewall->cleanup($maxAge);
		}
		
		return $stats;
	}
	
	/**
	 * 更新最后清理时间
	 * @return bool 是否成功
	 */
	private function updateLastCleanupTime(): bool
	{
		$result = @file_put_contents($this->lastCleanupFile, (string)time());
		if ($result === false) {
			Logger::error("updateLastCleanupTime: 无法写入清理时间文件");
			return false;
		}
		return true;
	}
	
	/**
	 * 获取最后清理时间
	 * @return int|null 最后清理时间戳，失败返回null
	 */
	public function getLastCleanupTime(): ?int
	{
		if (!file_exists($this->lastCleanupFile)) {
			return null;
		}
		
		$content = @file_get_contents($this->lastCleanupFile);
		if ($content === false) {
			Logger::warning("getLastCleanupTime: 无法读取清理时间文件");
			return null;
		}
		
		return (int) $content;
	}
	
	/**
	 * 设置清理间隔
	 * @param int $seconds 清理间隔（秒），最小5分钟
	 * @return void
	 */
	public function setCleanupInterval(int $seconds): void
	{
		$this->cleanupInterval = max(300, $seconds); // 最小5分钟
	}
	
	/**
	 * 获取清理间隔
	 * @return int 清理间隔（秒）
	 */
	public function getCleanupInterval(): int
	{
		return $this->cleanupInterval;
	}
	
	/**
	 * 获取下次清理时间
	 * @return int|null 下次清理时间戳，如果从未清理过则返回当前时间
	 */
	public function getNextCleanupTime(): ?int
	{
		$lastCleanup = $this->getLastCleanupTime();
		if ($lastCleanup === null) {
			return time();
		}
		
		return $lastCleanup + $this->cleanupInterval;
	}
	
	/**
	 * 获取清理统计信息
	 * @return array 包含最后清理时间、下次清理时间等信息
	 */
	public function getCleanupStats(): array
	{
		$lastCleanup = $this->getLastCleanupTime();
		$nextCleanup = $this->getNextCleanupTime();
		$now = time();
		
		return [
			'last_cleanup' => $lastCleanup,
			'last_cleanup_ago' => $lastCleanup ? $now - $lastCleanup : null,
			'next_cleanup' => $nextCleanup,
			'next_cleanup_in' => $nextCleanup ? max(0, $nextCleanup - $now) : null,
			'cleanup_interval' => $this->cleanupInterval,
		];
	}
}
