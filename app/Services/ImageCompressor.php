<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 图片压缩服务
 * 负责所有图片压缩相关的操作，包括：
 * - WebP质量压缩
 * - 分辨率限制
 * - 激进尺寸压缩
 * - 极限压缩
 * - 不兼容WebP文件的备用压缩
 * 
 * 针对低内存服务器优化
 */
class ImageCompressor
{
    // 压缩目标大小 (200KB)
    const TARGET_SIZE = 200 * 1024;
    
    // 最大容许大小 (250KB)
    const MAX_ALLOWED_SIZE = 250 * 1024;
    
    // 最大分辨率 (降低以节省内存)
    const MAX_DIMENSION = 2560;
    
    // 最大像素数 (宽*高，用于内存保护)
    const MAX_PIXELS = 6000000; // 6百万像素
    
    private static $toolsChecked = false;
    private static $hasImagick = false;
    private static $hasGD = false;
    private static $hasExec = false;

    /**
     * 智能压缩入口
     * 根据文件大小自动选择压缩策略
     * @param string $filePath 文件路径
     * @return array 压缩结果
     */
    public function smartCompress(string $filePath): array
    {
        $memoryLimit = \App\Config\Security::getMemoryLimit();
        if ($memoryLimit) {
            @ini_set('memory_limit', $memoryLimit);
        }
        
        if (!file_exists($filePath)) {
            Logger::error("smartCompress: 文件不存在 $filePath");
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $originalSize = @filesize($filePath);
        if ($originalSize === false) {
            Logger::error("smartCompress: 无法获取文件大小 $filePath");
            return ['success' => false, 'error' => '无法获取文件大小'];
        }
        
        Logger::info("smartCompress开始: $filePath, 大小: " . round($originalSize/1024, 2) . "KB");
        
        // 检查图片尺寸，防止内存溢出
        $info = @getimagesize($filePath);
        if ($info && isset($info[0]) && isset($info[1])) {
            $pixels = $info[0] * $info[1];
            if ($pixels > self::MAX_PIXELS) {
                Logger::warning("图片像素过高 ({$info[0]}x{$info[1]}={$pixels})，先缩小尺寸");
                $this->limitResolution($filePath, self::MAX_DIMENSION);
            }
        }
        
        // 文件已经符合要求
        if ($originalSize <= self::TARGET_SIZE) {
            Logger::info("smartCompress: 文件已符合大小要求，无需压缩");
            return [
                'success' => true,
                'original_size' => round($originalSize / 1024, 2),
                'new_size' => round($originalSize / 1024, 2),
                'message' => '文件已符合大小要求'
            ];
        }
        
        // 超过最大容许，强制压缩
        $aggressive = ($originalSize > self::MAX_ALLOWED_SIZE);
        
        if ($aggressive) {
            Logger::warning("文件超过最大容许250KB (" . round($originalSize/1024, 2) . "KB)，开始智能压缩");
        }
        
        // 检查可用的压缩工具 (Cached)
        if (!self::$toolsChecked) {
            self::$hasImagick = extension_loaded('imagick') && class_exists('\\Imagick');
            self::$hasGD = extension_loaded('gd');
            self::$hasExec = $this->isExecAvailable();
            self::$toolsChecked = true;
            Logger::info("压缩工具检测: Imagick=" . (self::$hasImagick ? 'YES' : 'NO') . ", GD=" . (self::$hasGD ? 'YES' : 'NO') . ", exec=" . (self::$hasExec ? 'YES' : 'NO'));
        }
        
        $hasImagick = self::$hasImagick;
        $hasGD = self::$hasGD;
        $hasExec = self::$hasExec;
        
        // 第一步：限制分辨率
        $resolutionResult = $this->limitResolution($filePath, self::MAX_DIMENSION);
        if ($resolutionResult['resized']) {
            Logger::info("分辨率限制: {$resolutionResult['original_width']}x{$resolutionResult['original_height']} -> {$resolutionResult['new_width']}x{$resolutionResult['new_height']}");
            clearstatcache(true, $filePath);
            $newSize = @filesize($filePath);
            if ($newSize !== false && $newSize <= self::TARGET_SIZE) {
                return [
                    'success' => true,
                    'original_size' => round($originalSize / 1024, 2),
                    'new_size' => round($newSize / 1024, 2),
                    'method' => 'resolution_limit'
                ];
            }
        }
        
        // 第二步：质量压缩（applyEnhancement已集成在Imagick压缩中，无需单独降噪）
        Logger::info('开始质量压缩...');
        $compressed = $this->compressWebP($filePath, self::TARGET_SIZE, $aggressive);
        if ($compressed['success']) {
            return $compressed;
        }
        Logger::warning('质量压缩失败: ' . ($compressed['error'] ?? '未知'));
        
        // 第三步：激进尺寸压缩
        Logger::warning('尝试激进尺寸压缩');
        $aggressiveResult = $this->aggressiveResize($filePath, self::TARGET_SIZE);
        if ($aggressiveResult['success']) {
            return $aggressiveResult;
        }
        
        // 第四步：极限压缩
        Logger::warning('激进压缩失败，尝试极限压缩');
        $extremeResult = $this->extremeCompress($filePath, self::TARGET_SIZE);
        if ($extremeResult['success']) {
            return $extremeResult;
        }
        
        // 所有方法都失败，保留原文件
        Logger::warning("所有压缩方法都失败，保存原文件: " . round($originalSize/1024, 2) . "KB");
        return [
            'success' => false,
            'error' => '所有压缩方法都失败',
            'original_size' => round($originalSize / 1024, 2)
        ];
    }

    /**
     * WebP质量压缩
     * @param string $filePath 文件路径
     * @param int $targetSize 目标大小（字节）
     * @param bool $aggressive 是否激进模式
     * @return array 压缩结果
     */
    public function compressWebP(string $filePath, int $targetSize, bool $aggressive = false): array
    {
        if (!file_exists($filePath)) {
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $originalSize = @filesize($filePath);
        if ($originalSize === false) {
            Logger::error("compressWebP: 无法获取文件大小 $filePath");
            return ['success' => false, 'error' => '无法获取文件大小'];
        }
        
        if ($originalSize <= $targetSize) {
            return [
                'success' => true,
                'original_size' => round($originalSize / 1024, 2),
                'new_size' => round($originalSize / 1024, 2),
                'message' => '文件已符合大小要求'
            ];
        }
        
        // 根据模式设置压缩参数
        $sizeRatio = $originalSize / $targetSize;
        
        if ($aggressive) {
            $startQuality = 80;
            $minQuality = 20;
            $maxAttempts = 20;
        } else {
            if ($sizeRatio < 1.5) {
                $startQuality = 85;
                $minQuality = 50;
                $maxAttempts = 10;
            } else {
                $startQuality = 80;
                $minQuality = 35;
                $maxAttempts = 15;
            }
        }
        
        // 1. 尝试 Imagick
        $result = $this->compressWithImagick($filePath, $targetSize, $startQuality, $minQuality, $maxAttempts, $aggressive);
        if ($result['success']) return $result;
        
        // 2. 尝试 cwebp 命令行
        $result = $this->compressWithCwebp($filePath, $targetSize, $startQuality, $minQuality, $maxAttempts, $aggressive);
        if ($result['success']) return $result;
        
        // 3. 尝试 GD
        $result = $this->compressWithGD($filePath, $targetSize, $startQuality, $minQuality, $maxAttempts, $aggressive);
        if ($result['success']) return $result;
        
        // 4. 尝试备用压缩方法（针对不兼容的WebP）
        $result = $this->compressIncompatibleWebP($filePath, $targetSize);
        if ($result['success']) return $result;
        
        Logger::warning("所有压缩方法都失败: $filePath, 原始大小: " . round($originalSize / 1024, 2) . "KB");
        
        return [
            'success' => false,
            'error' => '无法压缩到目标大小（所有方法都失败）',
            'original_size' => round($originalSize / 1024, 2)
        ];
    }
    
    /**
     * 使用 Imagick 压缩（二分查找优化）
     *
     * 优化点：
     * - 二分查找质量值替代线性递减，减少迭代次数（20次→6次）
     * - 复用 Imagick 对象的 Blob 输出替代反复写磁盘
     * - 仅在最终结果写入磁盘，减少 I/O
     *
     * @param string $filePath 文件路径
     * @param int $targetSize 目标大小
     * @param int $startQuality 起始质量
     * @param int $minQuality 最小质量
     * @param int $maxAttempts 最大尝试次数
     * @param bool $aggressive 是否激进模式
     * @return array 压缩结果
     */
    private function compressWithImagick(string $filePath, int $targetSize, int $startQuality, int $minQuality, int $maxAttempts, bool $aggressive): array
    {
        if (!extension_loaded('imagick') || !class_exists('\\Imagick')) {
            return ['success' => false, 'error' => 'Imagick不可用'];
        }

        $originalSize = @filesize($filePath);
        if ($originalSize === false) {
            Logger::error('compressWithImagick: 无法获取文件大小');
            return ['success' => false, 'error' => '无法获取文件大小'];
        }

        try {
            $im = new \Imagick($filePath);
            $this->applyEnhancement($im);
            $im->setImageFormat('webp');

            // Binary search for optimal quality
            $lo = $minQuality;
            $hi = $startQuality;
            $bestBlob = null;
            $bestQuality = -1;
            $attempts = 0;

            while ($lo <= $hi && $attempts < $maxAttempts) {
                $mid = (int)(($lo + $hi) / 2);
                $im->setImageCompressionQuality($mid);
                $blob = $im->getImageBlob();
                $blobSize = strlen($blob);
                $attempts++;

                if ($blobSize <= $targetSize && $blobSize > 0) {
                    $bestBlob = $blob;
                    $bestQuality = $mid;
                    // Try higher quality
                    $lo = $mid + 1;
                } else {
                    // Need lower quality
                    $hi = $mid - 1;
                }
            }

            $im->clear();
            $im->destroy();

            if ($bestBlob !== null) {
                $tempPath = $filePath . '.tmp';
                $result = @file_put_contents($tempPath, $bestBlob, LOCK_EX);
                $bestBlob = null; // Free memory

                if ($result === false) {
                    Logger::error('compressWithImagick: 写入临时文件失败');
                    return ['success' => false, 'error' => '写入失败'];
                }

                if (!@rename($tempPath, $filePath)) {
                    @unlink($tempPath);
                    Logger::error('compressWithImagick: 重命名失败');
                    return ['success' => false, 'error' => '保存失败'];
                }

                clearstatcache(true, $filePath);
                $newSize = @filesize($filePath) ?: 0;

                Logger::info("Imagick压缩成功(二分): $filePath, {$originalSize}B -> {$newSize}B, quality=$bestQuality, attempts=$attempts");

                return [
                    'success' => true,
                    'original_size' => round($originalSize / 1024, 2),
                    'new_size' => round($newSize / 1024, 2),
                    'quality' => $bestQuality,
                    'method' => 'imagick'
                ];
            }
        } catch (\Throwable $e) {
            Logger::error('Imagick压缩失败: ' . $e->getMessage());
        }

        return ['success' => false, 'error' => 'Imagick压缩失败'];
    }

    /**
     * 使用 cwebp 命令行压缩（二分查找优化）
     *
     * 优化点：
     * - 二分查找质量值替代线性递减
     * - 使用 cwebp -size 参数直接指定目标大小（如果支持）
     *
     * @param string $filePath 文件路径
     * @param int $targetSize 目标大小
     * @param int $startQuality 起始质量
     * @param int $minQuality 最小质量
     * @param int $maxAttempts 最大尝试次数
     * @param bool $aggressive 是否激进模式
     * @return array 压缩结果
     */
    private function compressWithCwebp(string $filePath, int $targetSize, int $startQuality, int $minQuality, int $maxAttempts, bool $aggressive): array
    {
        if (!$this->isExecAvailable()) {
            return ['success' => false, 'error' => 'exec不可用'];
        }

        $originalSize = @filesize($filePath);
        if ($originalSize === false) {
            return ['success' => false, 'error' => '无法获取文件大小'];
        }

        $bin = $this->getCwebpPath();
        $tempPath = $filePath . '.tmp';

        $targetCmd = $bin
            . ' -quiet -m 4 -mt -pass 5'
            . ' -size ' . (int)$targetSize
            . ' -qrange ' . (int)$minQuality . ' ' . (int)$startQuality
            . ' ' . escapeshellarg($filePath)
            . ' -o ' . escapeshellarg($tempPath)
            . ' 2>&1';
        $out = [];
        $code = 0;
        @\exec($targetCmd, $out, $code);
        if ($code === 0 && file_exists($tempPath)) {
            clearstatcache(true, $tempPath);
            $newSize = @filesize($tempPath);
            if ($newSize !== false && $newSize > 0 && $newSize <= $targetSize) {
                if (!@rename($tempPath, $filePath)) {
                    @unlink($tempPath);
                    return ['success' => false, 'error' => '淇濆瓨澶辫触'];
                }

                Logger::info("cwebp鍘嬬缉鎴愬姛(target-size): $filePath, {$originalSize}B -> {$newSize}B");

                return [
                    'success' => true,
                    'original_size' => round($originalSize / 1024, 2),
                    'new_size' => round($newSize / 1024, 2),
                    'method' => 'cwebp_size'
                ];
            }

            @unlink($tempPath);
        } elseif (file_exists($tempPath)) {
            @unlink($tempPath);
        }

        // Binary search for optimal quality
        $lo = $minQuality;
        $hi = $startQuality;
        $bestQuality = -1;
        $bestSize = 0;
        $attempts = 0;

        while ($lo <= $hi && $attempts < $maxAttempts) {
            $mid = (int)(($lo + $hi) / 2);
            $cmd = $bin . ' -q ' . $mid . ' -m 4 -mt ' . escapeshellarg($filePath) . ' -o ' . escapeshellarg($tempPath) . ' 2>&1';
            $out = [];
            $code = 0;
            @\exec($cmd, $out, $code);
            $attempts++;

            if ($code !== 0 || !file_exists($tempPath)) {
                $hi = $mid - 1;
                continue;
            }

            clearstatcache(true, $tempPath);
            $newSize = @filesize($tempPath);
            if ($newSize === false || $newSize === 0) {
                @unlink($tempPath);
                $hi = $mid - 1;
                continue;
            }

            if ($newSize <= $targetSize) {
                $bestQuality = $mid;
                $bestSize = $newSize;
                $lo = $mid + 1; // Try higher quality
            } else {
                $hi = $mid - 1;
            }

            @unlink($tempPath);
        }

        // Final pass with best quality
        if ($bestQuality >= 0) {
            $cmd = $bin . ' -q ' . $bestQuality . ' -m 4 -mt ' . escapeshellarg($filePath) . ' -o ' . escapeshellarg($tempPath) . ' 2>&1';
            $out = [];
            $code = 0;
            @\exec($cmd, $out, $code);

            if ($code === 0 && file_exists($tempPath)) {
                if (!@rename($tempPath, $filePath)) {
                    @unlink($tempPath);
                    return ['success' => false, 'error' => '保存失败'];
                }

                Logger::info("cwebp压缩成功(二分): $filePath, {$originalSize}B -> {$bestSize}B, quality=$bestQuality, attempts=$attempts");

                return [
                    'success' => true,
                    'original_size' => round($originalSize / 1024, 2),
                    'new_size' => round($bestSize / 1024, 2),
                    'quality' => $bestQuality,
                    'method' => 'cwebp'
                ];
            }
        }

        if (file_exists($tempPath)) {
            @unlink($tempPath);
        }

        return ['success' => false, 'error' => 'cwebp压缩失败'];
    }
    
    /**
     * 使用 GD 压缩（二分查找优化）
     *
     * 优化点：
     * - 二分查找质量值替代线性递减，减少迭代次数
     * - 复用 GD 图像资源，仅在最终结果写入磁盘
     *
     * @param string $filePath 文件路径
     * @param int $targetSize 目标大小
     * @param int $startQuality 起始质量
     * @param int $minQuality 最小质量
     * @param int $maxAttempts 最大尝试次数
     * @param bool $aggressive 是否激进模式
     * @return array 压缩结果
     */
    private function compressWithGD(string $filePath, int $targetSize, int $startQuality, int $minQuality, int $maxAttempts, bool $aggressive): array
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromwebp') || !function_exists('imagewebp')) {
            return ['success' => false, 'error' => 'GD不可用'];
        }

        $originalSize = @filesize($filePath);
        if ($originalSize === false) {
            Logger::error('compressWithGD: 无法获取文件大小');
            return ['success' => false, 'error' => '无法获取文件大小'];
        }

        try {
            $image = @imagecreatefromwebp($filePath);
            if ($image === false) {
                Logger::warning('GD无法读取WebP文件（可能是格式不兼容）: ' . $filePath);
                return ['success' => false, 'error' => 'GD无法读取WebP'];
            }

            $tempPath = $filePath . '.tmp';
            $lo = $minQuality;
            $hi = $startQuality;
            $bestQuality = -1;
            $bestSize = 0;
            $attempts = 0;

            while ($lo <= $hi && $attempts < $maxAttempts) {
                $mid = (int)(($lo + $hi) / 2);
                $result = @imagewebp($image, $tempPath, $mid);
                $attempts++;

                if (!$result || !file_exists($tempPath)) {
                    $hi = $mid - 1;
                    continue;
                }

                clearstatcache(true, $tempPath);
                $newSize = @filesize($tempPath);
                if ($newSize === false || $newSize === 0) {
                    @unlink($tempPath);
                    $hi = $mid - 1;
                    continue;
                }

                if ($newSize <= $targetSize) {
                    $bestQuality = $mid;
                    $bestSize = $newSize;
                    $lo = $mid + 1;
                } else {
                    $hi = $mid - 1;
                }

                @unlink($tempPath);
            }

            if ($bestQuality >= 0) {
                $result = @imagewebp($image, $tempPath, $bestQuality);
                imagedestroy($image);

                if ($result && file_exists($tempPath)) {
                    if (!@rename($tempPath, $filePath)) {
                        @unlink($tempPath);
                        Logger::error('compressWithGD: 重命名失败');
                        return ['success' => false, 'error' => '保存失败'];
                    }

                    Logger::info("GD压缩成功(二分): $filePath, {$originalSize}B -> {$bestSize}B, quality=$bestQuality, attempts=$attempts");

                    return [
                        'success' => true,
                        'original_size' => round($originalSize / 1024, 2),
                        'new_size' => round($bestSize / 1024, 2),
                        'quality' => $bestQuality,
                        'method' => 'gd'
                    ];
                }

                if (file_exists($tempPath)) {
                    @unlink($tempPath);
                }
            } else {
                imagedestroy($image);
            }

            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        } catch (\Throwable $e) {
            Logger::error('GD压缩失败: ' . $e->getMessage() . ', 文件: ' . $filePath);
        }

        return ['success' => false, 'error' => 'GD压缩失败'];
    }
    
    /**
     * 限制图片分辨率
     */
    public function limitResolution(string $filePath, int $maxDimension = 4096): array
    {
        if (!file_exists($filePath)) {
            return ['resized' => false, 'error' => '文件不存在'];
        }
        
        // 尝试 Imagick
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($filePath);
                $width = $im->getImageWidth();
                $height = $im->getImageHeight();
                
                if ($width <= $maxDimension && $height <= $maxDimension) {
                    $im->clear();
                    $im->destroy();
                    return ['resized' => false, 'message' => '分辨率在限制内'];
                }
                
                // 计算新尺寸
                if ($width > $height) {
                    $newWidth = min($width, $maxDimension);
                    $newHeight = (int)($height * ($newWidth / $width));
                } else {
                    $newHeight = min($height, $maxDimension);
                    $newWidth = (int)($width * ($newHeight / $height));
                }
                
                $im->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
                $im->setImageFormat('webp');
                $im->writeImage($filePath);
                $im->clear();
                $im->destroy();
                
                return [
                    'resized' => true,
                    'original_width' => $width,
                    'original_height' => $height,
                    'new_width' => $newWidth,
                    'new_height' => $newHeight
                ];
                
            } catch (\Throwable $e) {
                Logger::error('Imagick限制分辨率失败: ' . $e->getMessage());
            }
        }
        
        // 尝试 GD
        if (extension_loaded('gd') && function_exists('imagecreatefromwebp')) {
            try {
                $image = @imagecreatefromwebp($filePath);
                if ($image !== false) {
                    $width = imagesx($image);
                    $height = imagesy($image);
                    
                    if ($width <= $maxDimension && $height <= $maxDimension) {
                        imagedestroy($image);
                        return ['resized' => false, 'message' => '分辨率在限制内'];
                    }
                    
                    if ($width > $height) {
                        $newWidth = min($width, $maxDimension);
                        $newHeight = (int)($height * ($newWidth / $width));
                    } else {
                        $newHeight = min($height, $maxDimension);
                        $newWidth = (int)($width * ($newHeight / $height));
                    }
                    
                    $resized = imagecreatetruecolor($newWidth, $newHeight);
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                    
                    imagewebp($resized, $filePath, 92);
                    imagedestroy($image);
                    imagedestroy($resized);
                    
                    return [
                        'resized' => true,
                        'original_width' => $width,
                        'original_height' => $height,
                        'new_width' => $newWidth,
                        'new_height' => $newHeight
                    ];
                }
            } catch (\Throwable $e) {
                Logger::error('GD限制分辨率失败: ' . $e->getMessage());
            }
        }
        
        return ['resized' => false, 'error' => '无法限制分辨率'];
    }

    /**
     * 激进尺寸压缩（缩放到30%-50%）
     */
    public function aggressiveResize(string $filePath, int $targetSize): array
    {
        if (!file_exists($filePath)) {
            Logger::error("激进压缩：文件不存在 $filePath");
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $originalSize = filesize($filePath);
        Logger::info("激进压缩开始：原始大小 " . round($originalSize/1024, 2) . "KB，目标 " . round($targetSize/1024, 2) . "KB");
        
        $scales = [0.5, 0.4, 0.3, 0.25, 0.2];
        
        // 尝试 Imagick
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($filePath);
                $width = $im->getImageWidth();
                $height = $im->getImageHeight();
                Logger::info("激进压缩：原始尺寸 {$width}x{$height}");
                
                foreach ($scales as $scale) {
                    $newWidth = max(200, (int)($width * $scale));
                    $newHeight = max(200, (int)($height * $scale));
                    
                    Logger::info("激进压缩：尝试缩放 {$scale} -> {$newWidth}x{$newHeight}");
                    
                    $im->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
                    $im->setImageFormat('webp');
                    $im->setImageCompressionQuality(75);
                    
                    $tempPath = $filePath . '.tmp';
                    $im->writeImage($tempPath);
                    
                    $newSize = filesize($tempPath);
                    Logger::info("激进压缩：缩放后大小 " . round($newSize/1024, 2) . "KB");
                    
                    if ($newSize <= $targetSize && $newSize > 0) {
                        $im->clear();
                        $im->destroy();
                        rename($tempPath, $filePath);
                        
                        Logger::info("激进压缩成功：{$width}x{$height} -> {$newWidth}x{$newHeight}, " . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                        
                        return [
                            'success' => true,
                            'original_size' => round($originalSize / 1024, 2),
                            'new_size' => round($newSize / 1024, 2),
                            'scale' => $scale,
                            'method' => 'imagick_aggressive'
                        ];
                    }
                    
                    @unlink($tempPath);
                    $im->clear();
                    $im = new \Imagick($filePath);
                }
                
                $im->clear();
                $im->destroy();
                Logger::warning("激进压缩：所有缩放比例都失败");
            } catch (\Throwable $e) {
                Logger::error('激进尺寸压缩异常: ' . $e->getMessage());
            }
        } else {
            Logger::warning("激进压缩：Imagick 不可用，尝试 GD");
        }
        
        // 尝试 GD
        if (extension_loaded('gd') && function_exists('imagecreatefromwebp') && function_exists('imagewebp')) {
            try {
                $image = @imagecreatefromwebp($filePath);
                if ($image !== false) {
                    $width = imagesx($image);
                    $height = imagesy($image);
                    Logger::info("激进压缩(GD)：原始尺寸 {$width}x{$height}");
                    
                    foreach ($scales as $scale) {
                        $newWidth = max(200, (int)($width * $scale));
                        $newHeight = max(200, (int)($height * $scale));
                        
                        $resized = imagecreatetruecolor($newWidth, $newHeight);
                        imagealphablending($resized, false);
                        imagesavealpha($resized, true);
                        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                        
                        $tempPath = $filePath . '.tmp';
                        imagewebp($resized, $tempPath, 75);
                        imagedestroy($resized);
                        
                        $newSize = filesize($tempPath);
                        
                        if ($newSize <= $targetSize && $newSize > 0) {
                            imagedestroy($image);
                            rename($tempPath, $filePath);
                            
                            Logger::info("激进压缩(GD)成功：" . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                            
                            return [
                                'success' => true,
                                'original_size' => round($originalSize / 1024, 2),
                                'new_size' => round($newSize / 1024, 2),
                                'scale' => $scale,
                                'method' => 'gd_aggressive'
                            ];
                        }
                        
                        @unlink($tempPath);
                    }
                    
                    imagedestroy($image);
                }
            } catch (\Throwable $e) {
                Logger::error('激进压缩(GD)异常: ' . $e->getMessage());
            }
        }
        
        return ['success' => false, 'error' => '激进压缩失败'];
    }
    
    /**
     * 极限压缩（质量10，尺寸30%）
     */
    public function extremeCompress(string $filePath, int $targetSize): array
    {
        if (!file_exists($filePath)) {
            Logger::error("极限压缩：文件不存在 $filePath");
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $originalSize = filesize($filePath);
        Logger::info("极限压缩开始：原始大小 " . round($originalSize/1024, 2) . "KB");
        
        // 尝试 Imagick
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($filePath);
                $width = $im->getImageWidth();
                $height = $im->getImageHeight();
                
                Logger::info("极限压缩：原始尺寸 {$width}x{$height}");
                
                $newWidth = max(150, (int)($width * 0.3));
                $newHeight = max(150, (int)($height * 0.3));
                
                Logger::info("极限压缩：缩放到 {$newWidth}x{$newHeight}，质量 10");
                
                $im->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality(10);
                $im->writeImage($filePath);
                $im->clear();
                $im->destroy();
                
                $newSize = filesize($filePath);
                
                Logger::info("极限压缩成功：" . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                
                return [
                    'success' => true,
                    'original_size' => round($originalSize / 1024, 2),
                    'new_size' => round($newSize / 1024, 2),
                    'quality' => 10,
                    'scale' => 0.3,
                    'method' => 'imagick_extreme'
                ];
                
            } catch (\Throwable $e) {
                Logger::error('极限压缩异常: ' . $e->getMessage());
            }
        } else {
            Logger::warning("极限压缩：Imagick 不可用，尝试 GD");
        }
        
        // 尝试 GD
        if (extension_loaded('gd') && function_exists('imagecreatefromwebp') && function_exists('imagewebp')) {
            try {
                $image = @imagecreatefromwebp($filePath);
                if ($image !== false) {
                    $width = imagesx($image);
                    $height = imagesy($image);
                    
                    $newWidth = max(150, (int)($width * 0.3));
                    $newHeight = max(150, (int)($height * 0.3));
                    
                    Logger::info("极限压缩(GD)：{$width}x{$height} -> {$newWidth}x{$newHeight}");
                    
                    $resized = imagecreatetruecolor($newWidth, $newHeight);
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                    
                    imagewebp($resized, $filePath, 10);
                    imagedestroy($image);
                    imagedestroy($resized);
                    
                    $newSize = filesize($filePath);
                    
                    Logger::info("极限压缩(GD)成功：" . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                    
                    return [
                        'success' => true,
                        'original_size' => round($originalSize / 1024, 2),
                        'new_size' => round($newSize / 1024, 2),
                        'quality' => 10,
                        'scale' => 0.3,
                        'method' => 'gd_extreme'
                    ];
                }
            } catch (\Throwable $e) {
                Logger::error('极限压缩(GD)异常: ' . $e->getMessage());
            }
        }
        
        return ['success' => false, 'error' => '极限压缩失败'];
    }

    /**
     * 压缩不兼容的WebP文件
     * 
     * 针对某些WebP文件格式不兼容的情况，使用多种方法尝试压缩：
     * 1. 优先使用Imagick（支持更多WebP格式）
     * 2. 尝试cwebp命令行工具
     * 3. 通过PNG中转（dwebp -> PNG -> WebP）
     * 
     * @param string $filePath 文件路径
     * @param int $targetSize 目标大小（字节）
     * @return array 压缩结果
     */
    public function compressIncompatibleWebP(string $filePath, int $targetSize): array
    {
        if (!file_exists($filePath)) {
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $originalSize = filesize($filePath);
        $tempPng = $filePath . '.temp.png';
        $tempWebp = $filePath . '.temp.webp';
        
        try {
            // 方法0: 优先尝试Imagick（支持更多WebP格式）
            if (extension_loaded('imagick') && class_exists('\\Imagick')) {
                try {
                    Logger::info("尝试使用Imagick处理不兼容WebP: $filePath");
                    $im = new \Imagick($filePath);
                    
                    $quality = 75;
                    $attempts = 0;
                    $maxAttempts = 8;
                    
                    while ($attempts < $maxAttempts) {
                        // 每次迭代重新加载
                        if ($attempts > 0) {
                            $im->clear();
                            $im->destroy();
                            $im = new \Imagick($filePath);
                        }
                        
                        $im->setImageFormat('webp');
                        $im->setImageCompressionQuality($quality);
                        $im->writeImage($tempWebp);
                        
                        clearstatcache(true, $tempWebp);
                        $newSize = filesize($tempWebp);
                        
                        if ($newSize <= $targetSize && $newSize > 0) {
                            $im->clear();
                            $im->destroy();
                            rename($tempWebp, $filePath);
                            
                            Logger::info("Imagick处理不兼容WebP成功: quality=$quality, " . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                            
                            return [
                                'success' => true,
                                'original_size' => round($originalSize / 1024, 2),
                                'new_size' => round($newSize / 1024, 2),
                                'quality' => $quality,
                                'method' => 'imagick_incompatible'
                            ];
                        }
                        
                        @unlink($tempWebp);
                        $quality -= 8;
                        if ($quality < 20) break;
                        $attempts++;
                    }
                    
                    // 质量压缩不够，尝试缩小尺寸
                    $im->clear();
                    $im->destroy();
                    $im = new \Imagick($filePath);
                    
                    $width = $im->getImageWidth();
                    $height = $im->getImageHeight();
                    $scales = [0.7, 0.5, 0.4, 0.3];
                    
                    foreach ($scales as $scale) {
                        $newWidth = max(200, (int)($width * $scale));
                        $newHeight = max(200, (int)($height * $scale));
                        
                        $im->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
                        $im->setImageFormat('webp');
                        $im->setImageCompressionQuality(60);
                        $im->writeImage($tempWebp);
                        
                        clearstatcache(true, $tempWebp);
                        $newSize = filesize($tempWebp);
                        
                        if ($newSize <= $targetSize && $newSize > 0) {
                            $im->clear();
                            $im->destroy();
                            rename($tempWebp, $filePath);
                            
                            Logger::info("Imagick缩放不兼容WebP成功: scale=$scale, " . round($originalSize/1024, 2) . "KB -> " . round($newSize/1024, 2) . "KB");
                            
                            return [
                                'success' => true,
                                'original_size' => round($originalSize / 1024, 2),
                                'new_size' => round($newSize / 1024, 2),
                                'scale' => $scale,
                                'method' => 'imagick_resize_incompatible'
                            ];
                        }
                        
                        @unlink($tempWebp);
                        // 重新加载原图进行下一次缩放
                        $im->clear();
                        $im->destroy();
                        $im = new \Imagick($filePath);
                    }
                    
                    $im->clear();
                    $im->destroy();
                    
                } catch (\Throwable $e) {
                    Logger::warning("Imagick处理不兼容WebP失败: " . $e->getMessage());
                    if (file_exists($tempWebp)) @unlink($tempWebp);
                }
            } else {
                Logger::info("Imagick不可用，跳过Imagick处理不兼容WebP");
            }
            
            // 方法1: 尝试使用cwebp命令行工具
            if ($this->isCwebpAvailable()) {
                $quality = 75;
                $attempts = 0;
                $maxAttempts = 5;
                
                while ($attempts < $maxAttempts) {
                    $cmd = sprintf(
                        'cwebp -q %d "%s" -o "%s" 2>&1',
                        $quality,
                        $filePath,
                        $tempWebp
                    );
                    
                    @\exec($cmd, $output, $returnCode);
                    
                    if ($returnCode === 0 && file_exists($tempWebp)) {
                        $newSize = filesize($tempWebp);
                        
                        if ($newSize <= $targetSize && $newSize > 0) {
                            rename($tempWebp, $filePath);
                            Logger::info("cwebp压缩成功: quality=$quality, {$originalSize}B -> {$newSize}B");
                            
                            return [
                                'success' => true,
                                'original_size' => round($originalSize / 1024, 2),
                                'new_size' => round($newSize / 1024, 2),
                                'method' => 'cwebp_incompatible'
                            ];
                        }
                        
                        @unlink($tempWebp);
                    }
                    
                    $quality -= 10;
                    if ($quality < 30) break;
                    $attempts++;
                }
            }
            
            // 方法2: 尝试通过PNG中转
            if ($this->isDwebpAvailable()) {
                $cmd = sprintf('dwebp "%s" -o "%s" 2>&1', $filePath, $tempPng);
                @\exec($cmd, $output, $returnCode);
                
                if ($returnCode === 0 && file_exists($tempPng) && filesize($tempPng) > 0) {
                    // 使用GD读取PNG并压缩为WebP
                    if (function_exists('imagecreatefrompng') && function_exists('imagewebp')) {
                        $img = @imagecreatefrompng($tempPng);
                        if ($img !== false) {
                            $quality = 75;
                            $attempts = 0;
                            
                            while ($attempts < 5) {
                                $result = @imagewebp($img, $tempWebp, $quality);
                                
                                if ($result && file_exists($tempWebp)) {
                                    $newSize = filesize($tempWebp);
                                    
                                    if ($newSize <= $targetSize && $newSize > 0) {
                                        imagedestroy($img);
                                        @unlink($tempPng);
                                        rename($tempWebp, $filePath);
                                        
                                        Logger::info("PNG中转压缩成功: quality=$quality, {$originalSize}B -> {$newSize}B");
                                        
                                        return [
                                            'success' => true,
                                            'original_size' => round($originalSize / 1024, 2),
                                            'new_size' => round($newSize / 1024, 2),
                                            'method' => 'png_transit'
                                        ];
                                    }
                                    
                                    @unlink($tempWebp);
                                }
                                
                                $quality -= 10;
                                if ($quality < 30) break;
                                $attempts++;
                            }
                            
                            imagedestroy($img);
                        }
                    }
                    
                    @unlink($tempPng);
                }
            }
            
            // 清理临时文件
            if (file_exists($tempPng)) @unlink($tempPng);
            if (file_exists($tempWebp)) @unlink($tempWebp);
            
            return [
                'success' => false,
                'error' => '所有备用压缩方法都失败',
                'original_size' => round($originalSize / 1024, 2)
            ];
            
        } catch (\Throwable $e) {
            if (file_exists($tempPng)) @unlink($tempPng);
            if (file_exists($tempWebp)) @unlink($tempWebp);
            
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * 检查exec函数是否可用
     * 
     * 检查项：
     * 1. exec函数是否存在
     * 2. exec是否在disable_functions中被禁用
     * 
     * @return bool 是否可用
     */
    public function isExecAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        
        $disabled = array_map('trim', explode(',', ini_get('disable_functions')));
        return !in_array('exec', $disabled);
    }
    
    /**
     * 检查cwebp命令是否可用
     * 
     * 通过执行 cwebp -version 检测命令是否存在
     * 结果会被缓存以提高性能
     * 
     * @return bool 是否可用
     */
    public function isCwebpAvailable(): bool
    {
        static $available = null;
        
        if ($available === null) {
            if (!$this->isExecAvailable()) {
                Logger::info("exec函数不可用，无法使用cwebp");
                $available = false;
                return $available;
            }
            
            try {
                @\exec('cwebp -version 2>&1', $output, $returnCode);
                $available = ($returnCode === 0 || $returnCode === 1);
                if ($available) {
                    Logger::info("cwebp命令可用");
                } else {
                    Logger::info("cwebp命令不可用或未安装");
                }
            } catch (\Throwable $e) {
                $available = false;
            }
        }
        
        return $available;
    }
    
    /**
     * 检查dwebp命令是否可用
     * 
     * 通过执行 dwebp -version 检测命令是否存在
     * 结果会被缓存以提高性能
     * dwebp用于将WebP转换为PNG
     * 
     * @return bool 是否可用
     */
    public function isDwebpAvailable(): bool
    {
        static $available = null;
        
        if ($available === null) {
            if (!$this->isExecAvailable()) {
                Logger::info("exec函数不可用，无法使用dwebp");
                $available = false;
                return $available;
            }
            
            try {
                @\exec('dwebp -version 2>&1', $output, $returnCode);
                $available = ($returnCode === 0 || $returnCode === 1);
                if ($available) {
                    Logger::info("dwebp命令可用");
                } else {
                    Logger::info("dwebp命令不可用或未安装");
                }
            } catch (\Throwable $e) {
                $available = false;
            }
        }
        
        return $available;
    }
    
    /**
     * 获取cwebp命令路径
     * 
     * 查找顺序：
     * 1. Windows: bin/cwebp.exe
     * 2. Linux/Mac: bin/cwebp（需要可执行权限）
     * 3. 系统PATH中的cwebp
     * 
     * @return string cwebp命令路径
     */
    private function getCwebpPath(): string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $local = __DIR__ . '/../../bin/cwebp.exe';
            if (file_exists($local)) return '"' . $local . '"';
        } else {
            $local = __DIR__ . '/../../bin/cwebp';
            if (file_exists($local) && is_executable($local)) {
                return '"' . $local . '"';
            }
        }
        return 'cwebp';
    }
    
    /**
     * 应用轻微图像增强（降噪+锐化）
     * 
     * 目的：在压缩后保持更好的清晰度，避免涂抹感
     * 
     * 处理步骤：
     * 1. despeckleImage - 轻量级降噪，不会造成涂抹
     * 2. unsharpMaskImage - 自适应锐化
     *    - radius=0: 让Imagick自动选择
     *    - sigma=0.5: 轻微模糊半径
     *    - amount=0.8: 锐化强度80%（适中）
     *    - threshold=0.03: 只锐化对比度高于3%的边缘，避免锐化噪点
     * 
     * @param \Imagick $im Imagick对象
     * @return void
     */
    private function applyEnhancement(\Imagick $im): void
    {
        try {
            // 轻微降噪 - 使用非常保守的参数避免涂抹
            // despeckleImage 是最轻量的降噪，不会造成涂抹
            $im->despeckleImage();
            
            // 轻微锐化 - 使用 unsharpMask 进行自适应锐化
            // 参数: radius, sigma, amount, threshold
            // radius=0 让Imagick自动选择
            // sigma=0.5 轻微模糊半径
            // amount=0.8 锐化强度80%（适中）
            // threshold=0.03 只锐化对比度高于3%的边缘，避免锐化噪点
            $im->unsharpMaskImage(0, 0.5, 0.8, 0.03);
            
        } catch (\Throwable $e) {
            // 增强失败不影响压缩流程
            Logger::warning("图像增强失败: " . $e->getMessage());
        }
    }
    
    /**
     * 压缩后自动降噪
     * 
     * 使用轻微降噪减少压缩产生的噪点，不会显著增加文件大小
     * 使用 despeckle 进行轻微降噪，这是最保守的降噪方法，不会造成涂抹
     * 
     * @param string $filePath 文件路径
     * @return bool 是否成功
     */
    public function applyDenoise(string $filePath): bool
    {
        if (!extension_loaded('imagick') || !class_exists('\\Imagick')) {
            Logger::info("applyDenoise: Imagick不可用，跳过降噪");
            return false;
        }
        
        if (!file_exists($filePath)) {
            return false;
        }
        
        try {
            $im = new \Imagick($filePath);
            
            // 使用 despeckle 进行轻微降噪
            // 这是最保守的降噪方法，不会造成涂抹
            $im->despeckleImage();
            
            // 保存
            $im->writeImage($filePath);
            $im->clear();
            $im->destroy();
            
            Logger::info("压缩后降噪完成: $filePath");
            return true;
            
        } catch (\Throwable $e) {
            Logger::warning("压缩后降噪失败: " . $e->getMessage());
            return false;
        }
    }
}
