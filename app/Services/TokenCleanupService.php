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
        if (!$this->shouldCleanup()) {
            return;
        }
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
        $maxWait = 5;
        $waited = 0;
        while (!$this->acquireLock() && $waited < $maxWait) {
            usleep(100000);
            $waited += 0.1;
        }
        
        if ($waited >= $maxWait) {
            return ['success' => false, 'reason' => 'cleanup_in_progress'];
        }
        
        try {
            return $this->performCleanup();
        } finally {
            $this->releaseLock();
        }
    }
    
    private function shouldCleanup(): bool
    {
        if (!file_exists($this->lastCleanupFile)) {
            return true;
        }
        $content = @file_get_contents($this->lastCleanupFile);
        if ($content === false) {
            Logger::warning("读取上次清理时间文件失败: {$this->lastCleanupFile}");
            return true;
        }
        $lastCleanup = (int)$content;
        return (time() - $lastCleanup) >= $this->cleanupInterval;
    }
    
    private function acquireLock(): bool
    {
        if (file_exists($this->lockFile)) {
            $content = @file_get_contents($this->lockFile);
            if ($content === false) {
                Logger::warning("读取锁文件失败: {$this->lockFile}");
                @unlink($this->lockFile);
            } else {
                $lockTime = (int)$content;
                if (time() - $lockTime > $this->lockTimeout) {
                    @unlink($this->lockFile);
                } else {
                    return false;
                }
            }
        }
        $result = @file_put_contents($this->lockFile, time(), LOCK_EX);
        if ($result === false) {
            Logger::error("创建锁文件失败: {$this->lockFile}");
            return false;
        }
        return true;
    }
    
    private function releaseLock(): void
    {
        @unlink($this->lockFile);
    }
    
    private function performCleanup(): array
    {
        $startTime = microtime(true);
        $startMemory = memory_get_usage();
        
        try {
            $tokenService = SecurityToken::getInstance();
            $deletedTokens = $tokenService->cleanup();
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
            
            if ($deletedTokens > 0 || $deletedOther > 0) {
                Logger::info('令牌清理完成 ' . json_encode($result));
            }
            
            $written = @file_put_contents($this->lastCleanupFile, (string)time());
            if ($written === false) {
                Logger::error("更新上次清理时间文件失败: {$this->lastCleanupFile}");
            }
            
            return $result;
            
        } catch (\Throwable $e) {
            Logger::error("令牌清理失败: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    private function cleanupOtherExpiredData(): int
    {
        $deleted = 0;
        
        $tempDir = __DIR__ . '/../../storage/temp';
        if (is_dir($tempDir)) {
            $cutoff = time() - 86400;
            $files = @glob($tempDir . '/*');
            if ($files === false) {
                Logger::warning("遍历临时目录失败: $tempDir");
                $files = [];
            }
            foreach ($files as $file) {
                if (!is_file($file)) continue;
                $mtime = @filemtime($file);
                if ($mtime === false) { Logger::warning("获取文件修改时间失败: $file"); continue; }
                if ($mtime < $cutoff) { @unlink($file); $deleted++; }
            }
        }
        
        $logDir = __DIR__ . '/../../log';
        if (is_dir($logDir)) {
            $cutoff = time() - (86400 * 30);
            $files = @glob($logDir . '/*.log');
            if ($files === false) {
                Logger::warning("遍历日志目录失败: $logDir");
                $files = [];
            }
            foreach ($files as $file) {
                if (!is_file($file)) continue;
                $mtime = @filemtime($file);
                if ($mtime === false) { Logger::warning("获取文件修改时间失败: $file"); continue; }
                if ($mtime < $cutoff) { @unlink($file); $deleted++; }
            }
        }
        
        return $deleted;
    }
    
    public function getCleanupStats(): array
    {
        $lastCleanup = 0;
        if (file_exists($this->lastCleanupFile)) {
            $content = @file_get_contents($this->lastCleanupFile);
            if ($content !== false) $lastCleanup = (int)$content;
        }
        
        $tokenDir = __DIR__ . '/../../storage/tokens';
        $tokenCount = 0;
        $expiredCount = 0;
        
        if (is_dir($tokenDir)) {
            $files = @glob($tokenDir . '/*.json');
            if ($files === false) {
                Logger::warning("遍历令牌目录失败: $tokenDir");
                $files = [];
            }
            foreach ($files as $file) {
                $tokenCount++;
                $content = @file_get_contents($file);
                if ($content === false) continue;
                $data = @json_decode($content, true);
                if ($data && ($data['expires_at'] ?? 0) < time()) $expiredCount++;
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
