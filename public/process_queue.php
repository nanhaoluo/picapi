<?php
/**
 * 后台队列处理脚本
 * 
 * 使用方法：
 * 1. 命令行: php public/process_queue.php
 * 2. Cron: * * * * * cd /path/to/project && php public/process_queue.php >> /dev/null 2>&1
 * 3. Web访问: curl http://yoursite.com/process_queue.php?secret=YOUR_SECRET
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\BackgroundTaskProcessor;
use App\Core\Logger;

// 设置执行时间限制
set_time_limit(60);
@ini_set('memory_limit', '256M');

// 安全检查（Web访问时需要密钥）
if (php_sapi_name() !== 'cli') {
	$secretFile = __DIR__ . '/../storage/.secret_key';
	$secret = file_exists($secretFile) ? trim(file_get_contents($secretFile)) : '';
	
	$providedSecret = $_GET['secret'] ?? '';
	
	if (empty($secret) || $providedSecret !== $secret) {
		http_response_code(403);
		die('Forbidden');
	}
}

Logger::info("========== 开始处理后台队列 ==========");

try {
	$processor = new BackgroundTaskProcessor();
	
	// 处理待处理任务
	$result = $processor->processPendingTasks();
	
	Logger::info("队列处理完成: 成功 {$result['processed']}, 失败 {$result['failed']}, 耗时 {$result['duration']}秒");
	
	// 每小时清理一次旧任务
	$lastCleanupFile = __DIR__ . '/../storage/.last_queue_cleanup';
	$lastCleanup = file_exists($lastCleanupFile) ? (int)file_get_contents($lastCleanupFile) : 0;
	
	if (time() - $lastCleanup > 3600) {
		$cleaned = $processor->cleanupOldTasks(7);
		file_put_contents($lastCleanupFile, time());
		Logger::info("清理旧任务: $cleaned 个");
	}
	
	// 输出统计
	$stats = $processor->getQueueStats();
	Logger::info("队列统计: " . json_encode($stats));
	
	if (php_sapi_name() !== 'cli') {
		header('Content-Type: application/json');
		echo json_encode([
			'success' => true,
			'result' => $result,
			'stats' => $stats
		]);
	}
	
} catch (\Throwable $e) {
	Logger::error("队列处理异常: " . $e->getMessage());
	
	if (php_sapi_name() !== 'cli') {
		http_response_code(500);
		header('Content-Type: application/json');
		echo json_encode([
			'success' => false,
			'error' => $e->getMessage()
		]);
	}
}

Logger::info("========== 队列处理结束 ==========");
