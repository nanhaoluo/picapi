<?php

namespace App\Core;

/**
 * 日志记录类（带写入缓冲优化）
 * 
 * 支持的日志级别：
 * - INFO: 一般信息
 * - WARNING: 警告信息
 * - ERROR: 错误信息
 * - DEBUG: 调试信息
 * 
 * 性能优化：
 * - 使用内存缓冲区批量写入，减少磁盘 I/O 次数
 * - ERROR/SECURITY/ALERT 级别立即刷新，确保关键日志不丢失
 * - 请求结束时自动刷新缓冲区（register_shutdown_function）
 */
class Logger
{
    private static $logDir;

    // Write buffer to reduce I/O
    private static array $buffer = [];
    private static int $bufferSize = 0;
    private static bool $shutdownRegistered = false;

    // Buffer flush threshold (4KB)
    const BUFFER_FLUSH_SIZE = 4096;

    // Max log retention days
    const MAX_LOG_DAYS = 30;

    public static function init(): void
    {
        // Root log directory
        self::$logDir = __DIR__ . '/../../log';
        if (!is_dir(self::$logDir)) {
            mkdir(self::$logDir, 0755, true);
        }

        // Register shutdown flush once
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flush']);
            // Rotate old logs once per process
            self::rotate();
        }
    }

    /**
     * Record a log entry
     * 
     * @param string $message Log message
     * @param string $level Log level
     */
    public static function log(string $message, string $level = 'INFO'): void
    {
        if (!self::$logDir) {
            self::init();
        }

        $date = date('Y-m-d');
        $time = date('H:i:s');
        
        // Format: [Time] [Level] Message
        $content = "[$time] [$level] $message" . PHP_EOL;
        $contentLen = strlen($content);

        // Accumulate into buffer keyed by date
        if (!isset(self::$buffer[$date])) {
            self::$buffer[$date] = '';
        }
        self::$buffer[$date] .= $content;
        self::$bufferSize += $contentLen;

        // Immediate flush for critical levels
        $critical = ($level === 'ERROR' || $level === 'SECURITY' || $level === 'ALERT');
        if ($critical || self::$bufferSize >= self::BUFFER_FLUSH_SIZE) {
            self::flush();
        }
    }

    /**
     * Flush buffered log entries to disk
     */
    public static function flush(): void
    {
        if (self::$bufferSize === 0) {
            return;
        }

        foreach (self::$buffer as $date => $content) {
            if ($content === '') {
                continue;
            }
            $file = self::$logDir . '/' . $date . '.log';
            $result = @file_put_contents($file, $content, FILE_APPEND | LOCK_EX);
            if ($result === false) {
                error_log("Failed to write log file: $file");
            }
        }

        self::$buffer = [];
        self::$bufferSize = 0;
    }

    /**
     * Delete log files older than MAX_LOG_DAYS
     */
    public static function rotate(): void
    {
        if (!self::$logDir) {
            self::init();
        }

        $cutoff = strtotime('-' . self::MAX_LOG_DAYS . ' days');
        $files = glob(self::$logDir . '/*.log');
        if (!$files) return;

        foreach ($files as $file) {
            $basename = basename($file, '.log');
            $ts = strtotime($basename);
            if ($ts && $ts < $cutoff) {
                @unlink($file);
            }
        }
    }

    public static function info($message, $context = []): void
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'INFO');
    }

    public static function error($message, $context = []): void
    {
        if (
            PHP_SAPI === 'cli'
            && isset($context['file'])
            && preg_match('#[\\\\/]tests[\\\\/]#', (string)$context['file']) === 1
        ) {
            return;
        }

        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'ERROR');
    }
    
    public static function warning($message, $context = []): void
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'WARNING');
    }
    
    public static function debug($message, $context = []): void
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'DEBUG');
    }
    
    public static function security($event, $context = []): void
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log("SECURITY_EVENT: $event" . $contextStr, 'SECURITY');
    }
    
    public static function alert($message, $context = []): void
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'ALERT');
    }
}
