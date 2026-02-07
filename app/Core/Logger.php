<?php

namespace App\Core;

/**
 * 日志记录类
 * 
 * 支持的日志级别：
 * - INFO: 一般信息
 * - WARNING: 警告信息
 * - ERROR: 错误信息
 * - DEBUG: 调试信息
 */
class Logger
{
    private static $logDir;

    public static function init()
    {
        // 根目录下的 log 文件夹
        self::$logDir = __DIR__ . '/../../log';
        if (!is_dir(self::$logDir)) {
            mkdir(self::$logDir, 0755, true);
        }
    }

    public static function log($message, $level = 'INFO')
    {
        if (!self::$logDir) {
            self::init();
        }

        $date = date('Y-m-d');
        $time = date('H:i:s');
        $file = self::$logDir . '/' . $date . '.log';
        
        // 格式: [Time] [Level] Message
        $content = "[$time] [$level] $message" . PHP_EOL;
        
        @file_put_contents($file, $content, FILE_APPEND);
    }

    public static function info($message, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'INFO');
    }

    public static function error($message, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'ERROR');
    }
    
    public static function warning($message, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'WARNING');
    }
    
    public static function debug($message, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'DEBUG');
    }
    
    public static function security($event, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log("SECURITY_EVENT: $event" . $contextStr, 'SECURITY');
    }
    
    public static function alert($message, $context = [])
    {
        $contextStr = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        self::log($message . $contextStr, 'ALERT');
    }
}
