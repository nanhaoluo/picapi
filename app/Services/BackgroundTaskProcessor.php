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
	private int $maxExecutionTime = 30;
	private int $batchSize = 5;
	
	public function __construct()
	{
		$this->queueDir = __DIR__ . '/../../storage/queue/tasks';
		$this->ensureQueueDir();
	}
	
	private function ensureQueueDir(): void
	{
		if (!is_dir($this->queueDir)) {
			@mkdir($this->queueDir, 0755, true);
		}
	}
	
	public function addCompressionTask(string $filePath, string $hash, array $metadata = []): string
	{
		$taskId = $this->generateTaskId();
		$task = [
			'id' => $taskId, 'type' => 'compression', 'status' => 'pending',
			'payload' => ['file' => $filePath, 'hash' => $hash, 'metadata' => $metadata],
			'created_at' => time(), 'attempts' => 0
		];
		$this->saveTask($task);
		Logger::info("添加压缩任务: $taskId, 文件: $filePath");
		return $taskId;
	}
	
	public function addThumbnailTask(string $sourcePath, string $targetPath, int $size = 300): string
	{
		$taskId = $this->generateTaskId();
		$task = [
			'id' => $taskId, 'type' => 'thumbnail', 'status' => 'pending',
			'payload' => ['source' => $sourcePath, 'target' => $targetPath, 'size' => $size],
			'created_at' => time(), 'attempts' => 0
		];
		$this->saveTask($task);
		Logger::info("添加缩略图任务: $taskId");
		return $taskId;
	}
	
	public function processPendingTasks(): array
	{
		$startTime = time();
		$processed = 0;
		$failed = 0;
		$tasks = $this->getPendingTasks($this->batchSize);
		
		foreach ($tasks as $task) {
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
		return ['processed' => $processed, 'failed' => $failed, 'duration' => time() - $startTime];
	}
	
	private function processTask(array $task): void
	{
		Logger::info("开始处理任务: {$task['id']}, 类型: {$task['type']}");
		$this->updateTaskStatus($task['id'], 'processing');
		switch ($task['type']) {
			case 'compression': $this->processCompressionTask($task); break;
			case 'thumbnail': $this->processThumbnailTask($task); break;
			default: throw new \Exception("未知任务类型: {$task['type']}");
		}
		$this->updateTaskStatus($task['id'], 'completed');
		Logger::info("任务完成: {$task['id']}");
	}
	
	private function processCompressionTask(array $task): void
	{
		$filePath = $task['payload']['file'];
		if (!file_exists($filePath)) throw new \Exception("文件不存在: $filePath");
		$compressor = new ImageCompressor();
		$result = $compressor->smartCompress($filePath);
		if (!$result['success']) throw new \Exception("压缩失败: " . ($result['error'] ?? '未知错误'));
		$this->updateTaskResult($task['id'], $result);
	}
	
	private function processThumbnailTask(array $task): void
	{
		$payload = $task['payload'];
		if (!file_exists($payload['source'])) throw new \Exception("源文件不存在: {$payload['source']}");
		$processor = new LowMemoryImageProcessor();
		$success = $processor->generateThumbnail($payload['source'], $payload['target'], $payload['size'] ?? 300);
		if (!$success) throw new \Exception("缩略图生成失败");
		$this->updateTaskResult($task['id'], ['thumbnail_path' => $payload['target'], 'size' => filesize($payload['target'])]);
	}
	
	private function getPendingTasks(int $limit = 10): array
	{
		if ($limit <= 0) { Logger::warning('无效的limit值，使用默认值: 10'); $limit = 10; }
		$tasks = [];
		$files = glob($this->queueDir . '/*.json') ?: [];
		foreach ($files as $file) {
			if (count($tasks) >= $limit) break;
			$content = @file_get_contents($file);
			if ($content === false) { Logger::warning("读取任务文件失败: $file"); continue; }
			$task = json_decode($content, true);
			if (!is_array($task)) { Logger::warning("任务JSON无效: $file"); continue; }
			if (!isset($task['status'])) { Logger::warning("任务缺少status字段: $file"); continue; }
			if ($task['status'] === 'pending') $tasks[] = $task;
		}
		usort($tasks, fn($a, $b) => ($a['created_at'] ?? 0) <=> ($b['created_at'] ?? 0));
		return $tasks;
	}
	
	private function saveTask(array $task): void
	{
		if (!isset($task['id'])) { Logger::error('任务ID不能为空'); throw new \InvalidArgumentException('任务ID不能为空'); }
		$filePath = $this->queueDir . '/' . $task['id'] . '.json';
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) { Logger::error('任务JSON编码失败'); throw new \RuntimeException('任务JSON编码失败'); }
		$result = @file_put_contents($filePath, $json, LOCK_EX);
		if ($result === false) { Logger::error("保存任务文件失败: $filePath"); throw new \RuntimeException("保存任务文件失败: $filePath"); }
	}
	
	private function updateTaskStatus(string $taskId, string $status): void
	{
		if (empty($taskId)) { Logger::error('任务ID不能为空'); return; }
		if (empty($status)) { Logger::error('状态不能为空'); return; }
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		if (!file_exists($filePath)) { Logger::warning("任务文件不存在: $filePath"); return; }
		$content = @file_get_contents($filePath);
		if ($content === false) { Logger::error("读取任务文件失败: $filePath"); return; }
		$task = json_decode($content, true);
		if (!is_array($task)) { Logger::error("任务JSON无效: $filePath"); return; }
		$task['status'] = $status;
		$task['updated_at'] = time();
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) { Logger::error("任务JSON编码失败: $filePath"); return; }
		$result = @file_put_contents($filePath, $json, LOCK_EX);
		if ($result === false) Logger::error("更新任务文件失败: $filePath");
	}
	
	private function updateTaskResult(string $taskId, array $result): void
	{
		if (empty($taskId)) { Logger::error('任务ID不能为空'); return; }
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		if (!file_exists($filePath)) { Logger::warning("任务文件不存在: $filePath"); return; }
		$content = @file_get_contents($filePath);
		if ($content === false) { Logger::error("读取任务文件失败: $filePath"); return; }
		$task = json_decode($content, true);
		if (!is_array($task)) { Logger::error("任务JSON无效: $filePath"); return; }
		$task['result'] = $result;
		$task['updated_at'] = time();
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) { Logger::error("任务JSON编码失败: $filePath"); return; }
		$writeResult = @file_put_contents($filePath, $json, LOCK_EX);
		if ($writeResult === false) Logger::error("更新任务结果失败: $filePath");
	}
	
	private function markTaskFailed(string $taskId, string $error): void
	{
		if (empty($taskId)) { Logger::error('任务ID不能为空'); return; }
		if (empty($error)) { Logger::error('错误信息不能为空'); return; }
		$filePath = $this->queueDir . '/' . $taskId . '.json';
		if (!file_exists($filePath)) { Logger::warning("任务文件不存在: $filePath"); return; }
		$content = @file_get_contents($filePath);
		if ($content === false) { Logger::error("读取任务文件失败: $filePath"); return; }
		$task = json_decode($content, true);
		if (!is_array($task)) { Logger::error("任务JSON无效: $filePath"); return; }
		$task['status'] = 'failed';
		$task['error'] = $error;
		$task['attempts'] = ($task['attempts'] ?? 0) + 1;
		$task['updated_at'] = time();
		$json = json_encode($task, JSON_PRETTY_PRINT);
		if ($json === false) { Logger::error("任务JSON编码失败: $filePath"); return; }
		$writeResult = @file_put_contents($filePath, $json, LOCK_EX);
		if ($writeResult === false) Logger::error("标记任务失败写入失败: $filePath");
	}
	
	private function generateTaskId(): string
	{
		return 'task_' . time() . '_' . bin2hex(random_bytes(8));
	}
	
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
			if (isset($task['status']) && in_array($task['status'], ['completed', 'failed']) && ($task['updated_at'] ?? 0) < $cutoffTime) {
				@unlink($file);
				$cleaned++;
			}
		}
		Logger::info("清理旧任务: $cleaned 个");
		return $cleaned;
	}
	
	public function getQueueStats(): array
	{
		$stats = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0, 'total' => 0];
		$files = glob($this->queueDir . '/*.json') ?: [];
		foreach ($files as $file) {
			$content = @file_get_contents($file);
			if ($content === false) { Logger::warning("读取任务文件失败: $file"); continue; }
			$task = json_decode($content, true);
			if (!is_array($task)) { Logger::warning("任务JSON无效: $file"); continue; }
			if (!isset($task['status'])) { Logger::warning("任务缺少status字段: $file"); continue; }
			$status = $task['status'];
			if (isset($stats[$status])) $stats[$status]++;
			$stats['total']++;
		}
		return $stats;
	}
}
