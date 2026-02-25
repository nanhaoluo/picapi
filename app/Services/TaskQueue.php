<?php

namespace App\Services;

use App\Core\Logger;
use App\Core\Queue;

/**
 * 后台任务队列服务
 * 用于处理高计算量任务，避免阻塞请求
 */
class TaskQueue
{
    private Queue $queue;
    private static ?TaskQueue $instance = null;
    
    const TASK_COMPRESS = 'compress';
    const TASK_THUMBNAIL = 'thumbnail';
    const TASK_BATCH_COMPRESS = 'batch_compress';
    
    const MAX_CONCURRENT = 2;
    const LOCK_FILE = '/tmp/picapi_task_lock';
    
    public function __construct()
    {
        $this->queue = new Queue('tasks');
    }
    
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function addCompressTask(string $filePath, string $hash, array $options = []): string
    {
        return $this->queue->push([
            'type' => self::TASK_COMPRESS,
            'file_path' => $filePath,
            'hash' => $hash,
            'options' => $options
        ]);
    }
    
    public function addThumbnailTask(string $sourcePath, string $thumbPath, int $size = 360): string
    {
        return $this->queue->push([
            'type' => self::TASK_THUMBNAIL,
            'source_path' => $sourcePath,
            'thumb_path' => $thumbPath,
            'size' => $size
        ]);
    }
    
    public function addBatchCompressTask(array $files): string
    {
        return $this->queue->push([
            'type' => self::TASK_BATCH_COMPRESS,
            'files' => $files
        ]);
    }
    
    public function getTaskStatus(string $taskId): ?array
    {
        return $this->queue->get($taskId);
    }
    
    public function processTasks(int $maxTasks = 1): array
    {
        $results = [];
        $processed = 0;
        
        if (!$this->acquireLock()) {
            return ['skipped' => true, 'reason' => '另一个工作进程正在运行'];
        }
        
        try {
            while ($processed < $maxTasks) {
                $job = $this->queue->claim();
                if (!$job) break;
                
                $taskId = $job['id'];
                $payload = $job['payload'] ?? [];
                
                try {
                    $result = $this->executeTask($payload);
                    $this->queue->complete($taskId, $result);
                    $results[] = ['id' => $taskId, 'success' => true, 'result' => $result];
                } catch (\Throwable $e) {
                    Logger::error("任务 {$taskId} 失败: " . $e->getMessage());
                    $attempts = (int)($job['attempts'] ?? 1);
                    $maxAttempts = (int)($payload['max_attempts'] ?? 3);
                    if ($maxAttempts > 0 && $attempts < $maxAttempts) {
                        $delay = min(300, (int)(pow(2, max(0, $attempts - 1)) * 5));
                        $this->queue->update($taskId, [
                            'status' => 'queued',
                            'available_at' => time() + $delay,
                            'last_error' => $e->getMessage()
                        ]);
                        $results[] = ['id' => $taskId, 'success' => false, 'error' => $e->getMessage(), 'retry' => true];
                    } else {
                        $this->queue->fail($taskId, $e->getMessage());
                        $results[] = ['id' => $taskId, 'success' => false, 'error' => $e->getMessage()];
                    }
                }
                
                $processed++;
                usleep(10000);
            }
        } finally {
            $this->releaseLock();
        }
        
        return ['processed' => $processed, 'results' => $results];
    }
    
    private function executeTask(array $payload): array
    {
        $type = $payload['type'] ?? '';
        switch ($type) {
            case self::TASK_COMPRESS: return $this->executeCompressTask($payload);
            case self::TASK_THUMBNAIL: return $this->executeThumbnailTask($payload);
            case self::TASK_BATCH_COMPRESS: return $this->executeBatchCompressTask($payload);
            default: throw new \Exception("未知任务类型: $type");
        }
    }
    
    private function executeCompressTask(array $payload): array
    {
        $filePath = $payload['file_path'] ?? '';
        $hash = $payload['hash'] ?? '';
        if (!file_exists($filePath)) {
            return ['success' => false, 'error' => '文件不存在'];
        }
        $compressor = new ImageCompressor();
        $result = $compressor->smartCompress($filePath);
        if ($result['success'] && $hash) {
            clearstatcache(true, $filePath);
            $newSize = filesize($filePath);
            $imageModel = new \App\Models\Image();
            $imageModel->updateSize($hash, $newSize);
        }
        return $result;
    }
    
    private function executeThumbnailTask(array $payload): array
    {
        $sourcePath = $payload['source_path'] ?? '';
        $thumbPath = $payload['thumb_path'] ?? '';
        $size = $payload['size'] ?? 360;
        if (!file_exists($sourcePath)) {
            return ['success' => false, 'error' => '源文件不存在'];
        }
        $success = $this->generateThumbnail($sourcePath, $thumbPath, $size);
        return ['success' => $success];
    }
    
    private function executeBatchCompressTask(array $payload): array
    {
        $files = $payload['files'] ?? [];
        $results = [];
        $compressor = new ImageCompressor();
        foreach ($files as $file) {
            $filePath = $file['path'] ?? '';
            $hash = $file['hash'] ?? '';
            if (!file_exists($filePath)) {
                $results[] = ['hash' => $hash, 'success' => false, 'error' => '文件不存在'];
                continue;
            }
            $result = $compressor->smartCompress($filePath);
            if ($result['success'] && $hash) {
                clearstatcache(true, $filePath);
                $newSize = filesize($filePath);
                $imageModel = new \App\Models\Image();
                $imageModel->updateSize($hash, $newSize);
            }
            $results[] = ['hash' => $hash, 'success' => $result['success']];
            usleep(50000);
        }
        return ['processed' => count($results), 'results' => $results];
    }
    
    private function generateThumbnail(string $source, string $target, int $size): bool
    {
        try {
            if (extension_loaded('imagick') && class_exists('\\Imagick')) {
                $im = new \Imagick($source);
                $im->thumbnailImage($size, $size, true);
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality(80);
                $im->writeImage($target);
                $im->clear();
                $im->destroy();
                return true;
            }
            if (extension_loaded('gd')) {
                $image = @imagecreatefromwebp($source);
                if (!$image) return false;
                $w = imagesx($image);
                $h = imagesy($image);
                $ratio = min($size / $w, $size / $h);
                $newW = (int)($w * $ratio);
                $newH = (int)($h * $ratio);
                $thumb = imagecreatetruecolor($newW, $newH);
                imagealphablending($thumb, false);
                imagesavealpha($thumb, true);
                imagecopyresampled($thumb, $image, 0, 0, 0, 0, $newW, $newH, $w, $h);
                imagewebp($thumb, $target, 80);
                imagedestroy($image);
                imagedestroy($thumb);
                return true;
            }
        } catch (\Throwable $e) {
            Logger::error("缩略图生成失败: " . $e->getMessage());
        }
        return false;
    }
    
    private function getLockFile(): string
    {
        $dir = __DIR__ . '/../../storage/queue';
        if (!is_dir($dir)) {
            $result = @mkdir($dir, 0755, true);
            if (!$result) {
                Logger::error("创建队列目录失败: $dir");
            }
        }
        return $dir . '/task_worker.lock';
    }
    
    private function acquireLock(): bool
    {
        $lockFile = $this->getLockFile();
        if (file_exists($lockFile)) {
            $lockTime = @filemtime($lockFile);
            if ($lockTime === false) {
                Logger::warning("获取锁文件修改时间失败: $lockFile");
                @unlink($lockFile);
            } elseif ((time() - $lockTime) > 300) {
                @unlink($lockFile);
            } else {
                return false;
            }
        }
        $result = @file_put_contents($lockFile, getmypid());
        if ($result === false) {
            Logger::error("创建锁文件失败: $lockFile");
            return false;
        }
        return true;
    }
    
    private function releaseLock(): void
    {
        @unlink($this->getLockFile());
    }
    
    public function getStats(): array
    {
        $dir = __DIR__ . '/../../storage/queue/tasks';
        if (!is_dir($dir)) {
            return ['queued' => 0, 'processing' => 0, 'done' => 0, 'failed' => 0];
        }
        $stats = ['queued' => 0, 'processing' => 0, 'done' => 0, 'failed' => 0];
        $files = @glob($dir . '/*.json');
        if ($files === false) {
            Logger::warning("遍历队列目录失败: $dir");
            return $stats;
        }
        foreach ($files as $file) {
            $content = @file_get_contents($file);
            if ($content === false) continue;
            $data = @json_decode($content, true);
            if (!is_array($data)) continue;
            $status = $data['status'] ?? 'unknown';
            if (isset($stats[$status])) $stats[$status]++;
        }
        return $stats;
    }
    
    public function cleanup(): int
    {
        $dir = __DIR__ . '/../../storage/queue/tasks';
        if (!is_dir($dir)) return 0;
        $deleted = 0;
        $files = @glob($dir . '/*.json');
        if ($files === false) {
            Logger::warning("遍历队列目录失败: $dir");
            return 0;
        }
        $cutoff = time() - 3600;
        foreach ($files as $file) {
            $content = @file_get_contents($file);
            if ($content === false) continue;
            $data = @json_decode($content, true);
            if (!is_array($data)) continue;
            $status = $data['status'] ?? '';
            $updatedAt = $data['updated_at'] ?? 0;
            if (in_array($status, ['done', 'failed']) && $updatedAt < $cutoff) {
                @unlink($file);
                $deleted++;
            }
        }
        return $deleted;
    }
}
