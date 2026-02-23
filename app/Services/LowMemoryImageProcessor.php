<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 低内存图片处理器
 * 专为2GB内存服务器优化，避免内存溢出
 */
class LowMemoryImageProcessor
{
    // 内存限制 (留出系统和PHP运行空间)
    const MAX_MEMORY_FOR_IMAGE = 128 * 1024 * 1024; // 128MB用于图片处理
    
    // 最大允许处理的像素数 (宽*高)
    const MAX_PIXELS = 8000000; // 8百万像素 (~3000x2700)
    
    // 最大文件大小
    const MAX_FILE_SIZE = 15 * 1024 * 1024; // 15MB
    
    /**
     * 检查图片是否可以安全处理
     */
    public static function canProcess(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return ['can_process' => false, 'reason' => '文件不存在'];
        }
        
        $fileSize = filesize($filePath);
        if ($fileSize > self::MAX_FILE_SIZE) {
            return [
                'can_process' => false, 
                'reason' => '文件过大',
                'file_size' => $fileSize,
                'max_size' => self::MAX_FILE_SIZE
            ];
        }
        
        // 获取图片尺寸
        $info = @getimagesize($filePath);
        if (!$info) {
            return ['can_process' => false, 'reason' => '无法读取图片信息'];
        }
        
        $width = $info[0];
        $height = $info[1];
        $pixels = $width * $height;
        
        if ($pixels > self::MAX_PIXELS) {
            return [
                'can_process' => false,
                'reason' => '图片分辨率过高',
                'pixels' => $pixels,
                'max_pixels' => self::MAX_PIXELS,
                'dimensions' => "{$width}x{$height}"
            ];
        }
        
        // 估算内存需求 (每像素约4字节 + 处理开销)
        $estimatedMemory = $pixels * 4 * 2.5; // 2.5倍安全系数
        
        if ($estimatedMemory > self::MAX_MEMORY_FOR_IMAGE) {
            return [
                'can_process' => false,
                'reason' => '预计内存需求过高',
                'estimated_memory' => $estimatedMemory,
                'max_memory' => self::MAX_MEMORY_FOR_IMAGE
            ];
        }
        
        return [
            'can_process' => true,
            'width' => $width,
            'height' => $height,
            'pixels' => $pixels,
            'file_size' => $fileSize,
            'estimated_memory' => $estimatedMemory
        ];
    }
    
    /**
     * 安全地处理图片（带内存保护）
     */
    public static function safeProcess(string $filePath, callable $processor): array
    {
        // 检查是否可以处理
        $check = self::canProcess($filePath);
        if (!$check['can_process']) {
            Logger::warning("图片无法安全处理: " . $check['reason'] . ", 文件: $filePath");
            return ['success' => false, 'error' => $check['reason'], 'details' => $check];
        }
        
        // 设置内存限制
        $oldLimit = ini_get('memory_limit');
        $memoryLimit = \App\Config\Security::getMemoryLimit();
        if ($memoryLimit) {
            @ini_set('memory_limit', $memoryLimit);
        }
        
        // 设置执行时间限制
        $oldTimeLimit = ini_get('max_execution_time');
        @set_time_limit(120);
        
        try {
            $result = $processor($filePath);
            return $result;
        } catch (\Throwable $e) {
            Logger::error("图片处理失败: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            // 恢复设置
            @ini_set('memory_limit', $oldLimit);
            @set_time_limit($oldTimeLimit ?: 30);
            
            // 强制垃圾回收
            gc_collect_cycles();
        }
    }
    
    /**
     * 使用命令行工具处理大图片（不占用PHP内存）
     */
    public static function processWithCli(string $source, string $destination, array $options = []): array
    {
        $maxWidth = $options['max_width'] ?? 1920;
        $quality = $options['quality'] ?? 80;
        
        // 检查cwebp是否可用
        $cwebp = self::findCwebp();
        if (!$cwebp) {
            return ['success' => false, 'error' => 'cwebp命令不可用'];
        }
        
        // 构建命令
        $cmd = sprintf(
            '%s -q %d -resize %d 0 -mt %s -o %s 2>&1',
            escapeshellcmd($cwebp),
            $quality,
            $maxWidth,
            escapeshellarg($source),
            escapeshellarg($destination)
        );
        
        $output = [];
        $returnCode = 0;
        exec($cmd, $output, $returnCode);
        
        if ($returnCode === 0 && file_exists($destination)) {
            return [
                'success' => true,
                'method' => 'cwebp_cli',
                'size' => filesize($destination)
            ];
        }
        
        return [
            'success' => false,
            'error' => 'cwebp处理失败',
            'output' => implode("\n", $output),
            'return_code' => $returnCode
        ];
    }
    
    /**
     * 查找cwebp命令路径
     */
    private static function findCwebp(): ?string
    {
        $paths = ['/usr/bin/cwebp', '/usr/local/bin/cwebp', 'cwebp'];
        
        foreach ($paths as $path) {
            $output = [];
            $returnCode = 0;
            @exec("$path -version 2>&1", $output, $returnCode);
            if ($returnCode === 0) {
                return $path;
            }
        }
        
        return null;
    }
    
    /**
     * 检测MIME类型（不使用finfo扩展）
     * 
     * @param string $filePath 文件路径
     * @return string MIME类型
     */
    public static function detectMimeType(string $filePath): string
    {
        // 读取文件头
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            Logger::error("Cannot open file for MIME detection: $filePath");
            return 'application/octet-stream';
        }
        
        $header = @fread($handle, 16);
        fclose($handle);
        
        if ($header === false || strlen($header) < 4) {
            Logger::warning("Failed to read file header: $filePath");
            // 使用getimagesize作为备选
            $info = @getimagesize($filePath);
            return $info && isset($info['mime']) ? $info['mime'] : 'application/octet-stream';
        }
        
        // 检查魔数
        if (substr($header, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }
        if (substr($header, 0, 8) === "\x89PNG\r\n\x1A\n") {
            return 'image/png';
        }
        if (substr($header, 0, 6) === 'GIF87a' || substr($header, 0, 6) === 'GIF89a') {
            return 'image/gif';
        }
        if (substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        
        // 使用getimagesize作为备选
        $info = @getimagesize($filePath);
        return $info && isset($info['mime']) ? $info['mime'] : 'application/octet-stream';
    }
    
    /**
     * 流式复制文件（低内存）
     * 
     * @param string $source 源文件路径
     * @param string $destination 目标文件路径
     * @param int $chunkSize 块大小
     * @return bool 是否成功
     */
    public static function streamCopy(string $source, string $destination, int $chunkSize = 8192): bool
    {
        $src = @fopen($source, 'rb');
        if ($src === false) {
            Logger::error("Cannot open source file: $source");
            return false;
        }
        
        $dst = @fopen($destination, 'wb');
        if ($dst === false) {
            fclose($src);
            Logger::error("Cannot open destination file: $destination");
            return false;
        }
        
        try {
            while (!feof($src)) {
                $chunk = @fread($src, $chunkSize);
                if ($chunk === false) {
                    Logger::error("Failed to read chunk from: $source");
                    break;
                }
                
                $written = @fwrite($dst, $chunk);
                if ($written === false) {
                    Logger::error("Failed to write chunk to: $destination");
                    break;
                }
            }
        } finally {
            fclose($src);
            fclose($dst);
        }
        
        return file_exists($destination);
    }
    
    /**
     * 计算文件哈希（流式，低内存）
     * 
     * @param string $filePath 文件路径
     * @param string $algo 哈希算法
     * @return string|null 哈希值，失败返回null
     */
    public static function streamHash(string $filePath, string $algo = 'sha256'): ?string
    {
        $ctx = hash_init($algo);
        if ($ctx === false) {
            Logger::error("Failed to initialize hash context");
            return null;
        }
        
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            Logger::error("Cannot open file for hashing: $filePath");
            return null;
        }
        
        try {
            while (!feof($handle)) {
                $chunk = @fread($handle, 8192);
                if ($chunk === false) {
                    Logger::error("Failed to read chunk for hashing: $filePath");
                    fclose($handle);
                    return null;
                }
                hash_update($ctx, $chunk);
            }
        } finally {
            fclose($handle);
        }
        
        return hash_final($ctx);
    }
}
