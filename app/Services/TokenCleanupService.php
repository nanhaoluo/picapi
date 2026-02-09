<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 令牌清理服务
 * 自动清理过期令牌，避免服务器资源浪费
 */
class TokenCleanupService
{
    private static ?TokenCleanupService $instance = null;
    private string $lockFile;
    private string $lastCleanupFile;
    private int $cleanupInterval = 300; // 5分钟清理一次
    private int $lockTimeout = 60; // 锁超时时间60秒
    
    public function __construct()
    {
        $storageDir = __DIR__ . '/../../storage';
        $this->lockFile = $storageDir . '/.token_cleanup.lock';
        $this->lastCleanupFile = $storageDir . '/.last_token_cleanup';
    }
    
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 尝试执行清理（非阻塞）
     * 在每次请求时调用，但只有满足条件时才真正执行
     */
    public function tryCleanup(): void
    {
        // 检查是否需要清理
        if (!$this->shouldCleanup()) {
            return;
        }
        
        // 尝试获取锁（非阻塞）
        if (!$this->acquireLock()) {
            return;
        }
        
        try {
            $this->performCleanup();
        } finally {
            $this->releaseLock();
        }
    }
    
    /**
     * 强制执行清理（用于手动触发或定时任务）
     */
    public function forceCleanup(): array
    {
        // 等待获取锁（最多等待5秒）
        $maxWait = 5;
        $waited = 0;
        while (!$this->acquireLock() && $waited < $maxWait) {
            usleep(100000); // 100ms
            $waited += 0.1;
        }
        
        if ($waited >= $maxWait) {
            return [
                'success' => false,
                'reason' => 'cleanup_in_progress'
            ];
        }
        
        try {
            return $this->performCleanup();
        } finally {
            $this->releaseLock();
        }
    }
    
    /**
     * 检查是否应该执行清理
     * 
     * @return bool 是否需要清理
     */
    private function shouldCleanup(): bool
    {
        // 检查上次清理时间
        if (!file_exists($this->lastCleanupFile)) {
            return true;
        }
        
        $content = @file_get_contents($this->lastCleanupFile);
        if ($content === false) {
            Logger::warning("Failed to read last cleanup file: {$this->lastCleanupFile}");
            return true;
        }
        
        $lastCleanup = (int)$content;
        $elapsed = time() - $lastCleanup;
        
        return $elapsed >= $this->cleanupInterval;
    }
    
    /**
     * 获取锁（非阻塞）
     * 
     * @return bool 是否成功获取锁
     */
    private function acquireLock(): bool
    {
        // 检查锁文件是否存在
        if (file_exists($this->lockFile)) {
            $content = @file_get_contents($this->lockFile);
            if ($content === false) {
                Logger::warning("Failed to read lock file: {$this->lockFile}");
                // 无法读取锁文件，尝试删除
                @unlink($this->lockFile);
            } else {
                $lockTime = (int)$content;
                
                // 如果锁超时，删除旧锁
                if (time() - $lockTime > $this->lockTimeout) {
                    @unlink($this->lockFile);
                } else {
                    return false; // 锁被占用
                }
            }
        }
        
        // 创建锁文件
        $result = @file_put_contents($this->lockFile, time(), LOCK_EX);
        if ($result === false) {
            Logger::error("Failed to create lock file: {$this->lockFile}");
            return false;
        }
        
        return true;
    }
    
    /**
     * 释放锁
     */
    private function releaseLock(): void
    {
        @unlink($this->lockFile);
    }
    
    /**
     * 执行清理
     */
    private function performCleanup(): array
    {
        $startTime = microtime(true);
        $startMemory = memory_get_usage();
        
        try {
            // 清理过期令牌
            $tokenService = SecurityToken::getInstance();
            $deletedTokens = $tokenService->cleanup();
            
            // 清理其他过期数据（如果有）
            $deletedOther = $this->cleanupOtherExpiredData();
            
            $endTime = microtime(true);
            $endMemory = memory_get_usage();
            
            $result = [
                'success' => true,
                'deleted_tokens' => $deletedTokens,
                'deleted_other' => $deletedOther,
                'total_deleted' => $deletedTokens + $deletedOther,
                'duration_ms' => round(($endTime - $startTime) * 1000, 2),
                'memory_used_kb' => round(($endMemory - $startMemory) / 1024, 2),
                'timestamp' => time()
            ];
            
            // 记录清理日志
            if ($deletedTokens > 0 || $deletedOther > 0) {
                Logger::info('Token cleanup completed ' . json_encode($result));
            }
            
            // 更新最后清理时间
            $written = @file_put_contents($this->lastCleanupFile, (string)time());
            if ($written === false) {
                Logger::error("Failed to update last cleanup file: {$this->lastCleanupFile}");
            }
            
            return $result;
            
        } catch (\Throwable $e) {
            Logger::error("Token cleanup failed: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * 清理其他过期数据
     * 可以扩展清理其他临时文件、缓存等
     * 
     * @return int 删除的文件数量
     */
    private function cleanupOtherExpiredData(): int
    {
        $deleted = 0;
        
        // 清理临时上传文件（超过24小时）
        $tempDir = __DIR__ . '/../../storage/temp';
        if (is_dir($tempDir)) {
            $cutoff = time() - 86400; // 24小时前
            $files = @glob($tempDir . '/*');
            if ($files === false) {
                Logger::warning("Failed to glob temp directory: $tempDir");
                $files = [];
            }
            
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                
                $mtime = @filemtime($file);
                if ($mtime === false) {
                    Logger::warning("Failed to get mtime for file: $file");
                    continue;
                }
                
                if ($mtime < $cutoff) {
                    @unlink($file);
                    $deleted++;
                }
            }
        }
        
        // 清理旧日志文件（超过30天）
        $logDir = __DIR__ . '/../../log';
        if (is_dir($logDir)) {
            $cutoff = time() - (86400 * 30); // 30天前
            $files = @glob($logDir . '/*.log');
            if ($files === false) {
                Logger::warning("Failed to glob log directory: $logDir");
                $files = [];
            }
            
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                
                $mtime = @filemtime($file);
                if ($mtime === false) {
                    Logger::warning("Failed to get mtime for file: $file");
                    continue;
                }
                
                if ($mtime < $cutoff) {
                    @unlink($file);
                    $deleted++;
                }
            }
        }
        
        return $deleted;
    }
    
    /**
     * 获取清理统计信息
     * 
     * @return array 统计信息
     */
    public function getCleanupStats(): array
    {
        $lastCleanup = 0;
        if (file_exists($this->lastCleanupFile)) {
            $content = @file_get_contents($this->lastCleanupFile);
            if ($content !== false) {
                $lastCleanup = (int)$content;
            }
        }
        
        $tokenDir = __DIR__ . '/../../storage/tokens';
        $tokenCount = 0;
        $expiredCount = 0;
        
        if (is_dir($tokenDir)) {
            $files = @glob($tokenDir . '/*.json');
            if ($files === false) {
                Logger::warning("Failed to glob token directory: $tokenDir");
                $files = [];
            }
            
            foreach ($files as $file) {
                $tokenCount++;
                $content = @file_get_contents($file);
                if ($content === false) {
                    continue;
                }
                
                $data = @json_decode($content, true);
                if ($data && ($data['expires_at'] ?? 0) < time()) {
                    $expiredCount++;
                }
            }
        }
        
        return [
            'last_cleanup' => $lastCleanup,
            'last_cleanup_ago' => $lastCleanup > 0 ? time() - $lastCleanup : null,
            'next_cleanup_in' => $lastCleanup > 0 ? max(0, $this->cleanupInterval - (time() - $lastCleanup)) : 0,
            'total_tokens' => $tokenCount,
            'expired_tokens' => $expiredCount,
            'cleanup_interval' => $this->cleanupInterval,
            'is_locked' => file_exists($this->lockFile)
        ];
    }
}
