<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 后台任务处理器
 * 异步处理图片压缩、缩略图生成等耗时任务
 * 避免阻塞用户请求
 */
class BackgroundTaskProcessor
{
	private string $queueDir;
	private int $maxExecutionTime = 30; // 最大执行时间（秒）
	private int $batchSize = 5; // 每批处理数量
	
	public function __construct()
	{
		$this->queueDir = __DIR__ . '/../../storage/queue/tasks';
		$this->ensureQueueDir();
	}
	
	/**
	 * 确保队列目录存在
	 */
	private function ensureQueueDir(): void
	{
		if (!is_dir($this->queueDir)) {
			@mkdir($this->queueDir, 0755, true);
		}
	}
	
	/**
	 * 添加压缩任务
	 */
	public function addCompressionTask(string $filePath, string $hash, array $metadata = []): string
	{
		$taskId = $this->generateTaskId();
		
		$task = [
			'id' => $taskId,
			'type' => 'compression',
			'status' => 'pending',
			'payload' => [
				'file' => $filePath,
				'hash' => $hash,
				'metadata' => $metadata
			],
			'created_at' => time(),
			'attempts' => 0
		];
		
		$this->saveTask($task);
		Logger::info("添加压缩任务: $taskId, 文件: $filePath");
		
		return $taskId;
	}
	
	/**
	 * 添加缩略图任务
	 */
	public function addThumbnailTask(string $sourcePath, string $targetPath, int $size = 300): string
	{
		$taskId = $this->generateTaskId();
		
		$task = [
			'id' => $taskId,
			'type' => 'thumbnail',
			'status' => 'pending',
			'payload' => [
				'source' => $sourcePath,
				'target' => $targetPath,
				'size' => $size
			],
			'created_at' => time(),
			'attempts' => 0
		];
		
		$this->saveTask($task);
		Logger::info("添加缩略图任务: $taskId");
		
		return $taskId;
	}
	
	/**
	 * 处理待处理任务（批量）
	 */
	public function processPendingTasks(): array
	{
		$startTime = time();
		$processed = 0;
		$failed = 0;
		
		$tasks = $this->getPendingTasks($this->batchSize);
		
		foreach ($tasks as $task) {
			// 检查执行时间
			if (time() - $startTime >= $this->maxExecutionTime) {
				Logger::info("达到最大执行时间，停止处理");
				break;
			}
			
			try {
				$this->processTask($task);
				$processed++;
			} catch (\Throwable $e) {
				Logger::error("任务处理失败: {$task['id']}, 错误: " . $e->getMessage());
				$this->markTaskFailed($task['id'], $e->getMessage());
				$failed++;
			}
		}
		
		return [
			'processed' => $processed,
			'failed' => $failed,
			'duration' => time() - $startTime
		];
	}
	
	/**
	 * 处理单个任务
	 */
	private function processTask(array $task): void
	{
		Logger::info("开始处理任务: {$task['id']}, 类型: {$task['type']}");
		
		$this->updateTaskStatus($task['id'], 'processing');
		
		switch ($task['type']) {
			case 'compression':
				$this->processCompressionTask($task);
				break;
				
			case 'thumbnail':
				$this->processThumbnailTask($task);
				break;
				
			default:
				throw new \Exception("未知任务类型: {$task['type']}");
		}
		
		$this->updateTaskStatus($task['id'], 'completed');
		Logger::info("任务完成: {$task['id']}");
	}
	
	/**
	 * 处理压缩任务
	 */
	private function processCompressionTask(array $task): void
	{
		$payload = $task['payload'];
		$filePath = $payload['file'];
		
		if (!file_exists($filePath)) {
			throw new \Exception("文件不存在: $filePath");
		}
		
		$compressor = new ImageCompressor();
		$result = $compressor->smartCompress($filePath);
		
		if (!$result['success']) {
			throw new \Exception("压缩失败: " . ($result['error'] ?? '未知错误'));
		}
		
		$this->updateTaskResult($task['id'], $result);
	}
	
	/**
	 * 处理缩略图任务
	 */
	private function processThumbnailTask(array $task): void
	{
		$payload = $task['payload'];
		$sourcePath = $payload['source'];
		$targetPath = $payload['target'];
		$size = $payload['size'] ?? 300;
		
		if (!file_exists($sourcePath)) {
			throw new \Exception("源文件不存在: $sourcePath");
		}
		
		// 使用低内存处理器生成缩略图
		$processor = new LowMemoryImageProcessor();
		$success = $processor->generateThumbnail($sourcePath, $targetPath, $size);
		
		if (!$success) {
			throw new \Exception("缩略图生成失败");
		}
		
		$this->updateTaskResult($task['id'], [
			'thumbnail_path' => $targetPath,
			'size' => filesize($targetPath)
		]);
	}
	
	/**
	 * 获取待处理任务
	 */
	private function getPendingTasks(int $limit = 10): array
	{
		if ($limit <= 0) {
			Logger::warning('Invalid limit value, using default: 10');
			$limit = 10;
		}
		
		$tasks = [];
		$files = glob($this->queueDir . '/*.json') ?: [];
		
		foreach ($files as $file) {
			if (count($tasks) >= $limit) {
				break;
			}
			
			$content = @file_get_contents($file);
			if ($content === false) {
				Logger::warning("Failed to read task file: $file");
				continue;
			}
			
			$task = json_decode($content, true);
			if (!is_array($task)) {
				Logger::warning("Invalid task JSON: $file");
				continue;
			}
			
			if (!isset($task['status'])) {
				Logger::warning("Task missing status field: $file");
				continue;
			}
			
			if ($task['status'] === 'pending') {
				$tasks[] = $task;
			}
		}
		
		// 按创建时间排序
		usort($tasks, function($a, $b) {
			return ($a['created_at'] ?? 0) <=> ($b['created_at'] ?? 0);
		});
		
		return $tasks;
	}
	
	/**
	 * 保存任务
	 */
	private function saveTask(array $task): void
	{
		if (!isset($task['id'])) {
			Logger::error('Task ID is required');
			throw new \InvalidArgumentException('Task ID is required');
		}
		
		$filePath = $this->queueDir . '/' . $task['id'] . '.json';
		$json = json_encode($task, JSON_PRETTY_PRINT);
		
		if ($json === false) {
			Logger::error('Failed to encode task JSON');
			throw new \RuntimeException('Failed to encode task JSON');
		}
		
		$result = @file_put_contents($filePath, $json, LOCK_EX);
		
		if ($result === false) {
			Logger::error("Failed to save task file: $filePath");
			throw new \RuntimeException("Failed to save task file: $filePath");
		}
	}
	
	/**
	 * 更新任务状态
	 */
	private function updateTaskStatus(string $taskId, string $status): void
	{
		if (empty($taskId)) {
			Logger::error('Task ID cannot be empty');
			return;
		}
		
		if (empty($status)) {
			Logger::error('Status cannot be empty');
			return;
		}
		
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		
		if (!file_exists($filePath)) {
			Logger::warning("Task file not found: $filePath");
			return;
		}
		
		$content = @file_get_contents($filePath);
		if ($content === false) {
			Logger::error("Failed to read task file: $filePath");
			return;
		}
		
		$task = json_decode($content, true);
		if (!is_array($task)) {
			Logger::error("Invalid task JSON: $filePath");
			return;
		}
		
		$task['status'] = $status;
		$task['updated_at'] = time();
		
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) {
			Logger::error("Failed to encode task JSON: $filePath");
			return;
		}
		
		$result = @file_put_contents($filePath, $json, LOCK_EX);
		if ($result === false) {
			Logger::error("Failed to update task file: $filePath");
		}
	}
	
	/**
	 * 更新任务结果
	 */
	private function updateTaskResult(string $taskId, array $result): void
	{
		if (empty($taskId)) {
			Logger::error('Task ID cannot be empty');
			return;
		}
		
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		
		if (!file_exists($filePath)) {
			Logger::warning("Task file not found: $filePath");
			return;
		}
		
		$content = @file_get_contents($filePath);
		if ($content === false) {
			Logger::error("Failed to read task file: $filePath");
			return;
		}
		
		$task = json_decode($content, true);
		if (!is_array($task)) {
			Logger::error("Invalid task JSON: $filePath");
			return;
		}
		
		$task['result'] = $result;
		$task['updated_at'] = time();
		
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) {
			Logger::error("Failed to encode task JSON: $filePath");
			return;
		}
		
		$writeResult = @file_put_contents($filePath, $json, LOCK_EX);
		if ($writeResult === false) {
			Logger::error("Failed to update task result: $filePath");
		}
	}
	
	/**
	 * 标记任务失败
	 */
	private function markTaskFailed(string $taskId, string $error): void
	{
		if (empty($taskId)) {
			Logger::error('Task ID cannot be empty');
			return;
		}
		
		if (empty($error)) {
			Logger::error('Error message cannot be empty');
			return;
		}
		
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		
		if (!file_exists($filePath)) {
			Logger::warning("Task file not found: $filePath");
			return;
		}
		
		$content = @file_get_contents($filePath);
		if ($content === false) {
			Logger::error("Failed to read task file: $filePath");
			return;
		}
		
		$task = json_decode($content, true);
		if (!is_array($task)) {
			Logger::error("Invalid task JSON: $filePath");
			return;
		}
		
		$task['status'] = 'failed';
		$task['error'] = $error;
		$task['attempts'] = ($task['attempts'] ?? 0) + 1;
		$task['updated_at'] = time();
		
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) {
			Logger::error("Failed to encode task JSON: $filePath");
			return;
		}
		
		$writeResult = @file_put_contents($filePath, $json, LOCK_EX);
		if ($writeResult === false) {
			Logger::error("Failed to mark task as failed: $filePath");
		}
	}
	
	/**
	 * 生成任务 ID
	 */
	private function generateTaskId(): string
	{
		return 'task_' . time() . '_' . bin2hex(random_bytes(8));
	}
	
	/**
	 * 清理已完成的任务（保留最近7天）
	 */
	public function cleanupOldTasks(int $daysToKeep = 7): int
	{
		$cutoffTime = time() - ($daysToKeep * 86400);
		$cleaned = 0;
		
		$files = glob($this->queueDir . '/*.json') ?: [];
		
		foreach ($files as $file) {
			$content = @file_get_contents($file);
			if (!$content) continue;
			
			$task = json_decode($content, true);
			if (!$task) continue;
			
			// 删除已完成且超过保留期的任务
			if (
				isset($task['status']) && 
				in_array($task['status'], ['completed', 'failed']) &&
				($task['updated_at'] ?? 0) < $cutoffTime
			) {
				@unlink($file);
				$cleaned++;
			}
		}
		
		Logger::info("清理旧任务: $cleaned 个");
		return $cleaned;
	}
	
	/**
	 * 获取队列统计
	 */
	public function getQueueStats(): array
	{
		$stats = [
			'pending' => 0,
			'processing' => 0,
			'completed' => 0,
			'failed' => 0,
			'total' => 0
		];
		
		$files = glob($this->queueDir . '/*.json') ?: [];
		
		foreach ($files as $file) {
			$content = @file_get_contents($file);
			if ($content === false) {
				Logger::warning("Failed to read task file: $file");
				continue;
			}
			
			$task = json_decode($content, true);
			if (!is_array($task)) {
				Logger::warning("Invalid task JSON: $file");
				continue;
			}
			
			if (!isset($task['status'])) {
				Logger::warning("Task missing status field: $file");
				continue;
			}
			
			$status = $task['status'];
			if (isset($stats[$status])) {
				$stats[$status]++;
			}
			$stats['total']++;
		}
		
		return $stats;
	}
}
