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
     */
    private function shouldCleanup(): bool
    {
        // 检查上次清理时间
        if (!file_exists($this->lastCleanupFile)) {
            return true;
        }
        
        $lastCleanup = (int)@file_get_contents($this->lastCleanupFile);
        $elapsed = time() - $lastCleanup;
        
        return $elapsed >= $this->cleanupInterval;
    }
    
    /**
     * 获取锁（非阻塞）
     */
    private function acquireLock(): bool
    {
        // 检查锁文件是否存在
        if (file_exists($this->lockFile)) {
            $lockTime = (int)@file_get_contents($this->lockFile);
            
            // 如果锁超时，删除旧锁
            if (time() - $lockTime > $this->lockTimeout) {
                @unlink($this->lockFile);
            } else {
                return false; // 锁被占用
            }
        }
        
        // 创建锁文件
        return @file_put_contents($this->lockFile, time(), LOCK_EX) !== false;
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
                Logger::info("Token cleanup completed", $result);
            }
            
            // 更新最后清理时间
            @file_put_contents($this->lastCleanupFile, time());
            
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
     */
    private function cleanupOtherExpiredData(): int
    {
        $deleted = 0;
        
        // 清理临时上传文件（超过24小时）
        $tempDir = __DIR__ . '/../../storage/temp';
        if (is_dir($tempDir)) {
            $cutoff = time() - 86400; // 24小时前
            foreach (glob($tempDir . '/*') ?: [] as $file) {
                if (is_file($file) && filemtime($file) < $cutoff) {
                    @unlink($file);
                    $deleted++;
                }
            }
        }
        
        // 清理旧日志文件（超过30天）
        $logDir = __DIR__ . '/../../log';
        if (is_dir($logDir)) {
            $cutoff = time() - (86400 * 30); // 30天前
            foreach (glob($logDir . '/*.log') ?: [] as $file) {
                if (is_file($file) && filemtime($file) < $cutoff) {
                    @unlink($file);
                    $deleted++;
                }
            }
        }
        
        return $deleted;
    }
    
    /**
     * 获取清理统计信息
     */
    public function getCleanupStats(): array
    {
        $lastCleanup = 0;
        if (file_exists($this->lastCleanupFile)) {
            $lastCleanup = (int)@file_get_contents($this->lastCleanupFile);
        }
        
        $tokenDir = __DIR__ . '/../../storage/tokens';
        $tokenCount = 0;
        $expiredCount = 0;
        
        if (is_dir($tokenDir)) {
            foreach (glob($tokenDir . '/*.json') ?: [] as $file) {
                $tokenCount++;
                $data = @json_decode(@file_get_contents($file), true);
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
