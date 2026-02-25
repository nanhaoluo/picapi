<?php

namespace App\Services;

use App\Core\Logger;
use App\Models\User;
use App\Models\Image;
use App\Services\TaskQueue;
use App\Services\LowMemoryImageProcessor;
use App\Services\Storage\LocalStorageAdapter;
use App\Services\Storage\StorageInterface;
use App\Services\Storage\S3StorageAdapter;
use App\Services\Storage\OSSStorageAdapter;
use App\Services\Storage\COSStorageAdapter;

/**
 * 图片上传服务
 * 负责所有图片上传相关的操作，包括：
 * - 文件上传
 * - URL下载
 * - ZIP批量导入
 * - 301跳转链接
 * - WebP转换
 * - 缩略图生成
 * - 去重检测
 * 
 * 针对低内存服务器(2GB)优化
 */
class ImageUploader
{
    private ImageCompressor $compressor;
    private StorageInterface $storage;
    private User $userModel;
    private Image $imageModel;
    private string $tempDir;
    private string $uploadBaseDir;
    private ?string $memoryLimit;
    
    // 空文件的SHA256哈希值
    const EMPTY_FILE_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    
    // 支持的MIME类型
    const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    
    // MIME类型到扩展名的映射
    const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ];
    
    // 低内存模式阈值
    const LOW_MEMORY_THRESHOLD = 5 * 1024 * 1024; // 5MB以上文件使用低内存模式
    
    // 后台队列压缩阈值
    const QUEUE_COMPRESS_THRESHOLD = 500 * 1024; // 500KB以上放入后台队列
    
    public function __construct(?StorageInterface $storage = null, ?User $userModel = null, ?Image $imageModel = null)
    {
        $this->compressor = new ImageCompressor();
        $this->userModel = $userModel ?? new User();
        $this->imageModel = $imageModel ?? new Image();
        $this->uploadBaseDir = __DIR__ . '/../../public/uploads';
        
        $configFile = __DIR__ . '/../../storage/config.php';
        $config = file_exists($configFile) ? require $configFile : [];

        if ($storage) {
            $this->storage = $storage;
        } else {
            $storageConfig = $config['storage'] ?? ['driver' => 'local'];
            switch ($storageConfig['driver'] ?? 'local') {
                case 's3':
                    $this->storage = new S3StorageAdapter($storageConfig['s3'] ?? []);
                    break;
                case 'oss':
                    $this->storage = new OSSStorageAdapter($storageConfig['oss'] ?? []);
                    break;
                case 'cos':
                    $this->storage = new COSStorageAdapter($storageConfig['cos'] ?? []);
                    break;
                case 'local':
                default:
                    $this->storage = new LocalStorageAdapter(
                        __DIR__ . '/../../public/uploads', 
                        '/uploads'
                    );
                    break;
            }
        }
        
        $this->tempDir = __DIR__ . '/../../public/temp';
        $this->memoryLimit = null;
        if (is_array($config)) {
            $memoryLimit = $config['memory_limit'] ?? null;
            if (is_string($memoryLimit) && $memoryLimit !== '') {
                $this->memoryLimit = $memoryLimit;
                @ini_set('memory_limit', $memoryLimit);
            }
        }
    }
    
    /**
     * 处理单文件上传
     * 
     * @param array $file 上传文件信息（$_FILES格式）
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param bool $clientCompressed 是否已在客户端压缩
     * @param int|null $categoryId 分类ID
     * @return array 上传结果
     */
    public function uploadSingleFile(array $file, int $userId, ?string $manualType = null, bool $clientCompressed = false, ?int $categoryId = null): array
    {
        try {
            // 验证文件
            if ($file['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'error' => '上传失败', 'details' => $file['error']];
            }
            
            $filePath = $file['tmp_name'];
            $originalName = $file['name'];
            $fileSize = filesize($filePath);
            
            // 客户端已压缩的文件，放宽服务器端检查
            if ($clientCompressed) {
                Logger::info("客户端已压缩，跳过服务器压缩: $originalName, 大小: " . round($fileSize/1024, 2) . "KB");
            }
            
            // 大文件检查（客户端已压缩的文件放宽限制）
            $threshold = $clientCompressed ? (self::LOW_MEMORY_THRESHOLD * 2) : self::LOW_MEMORY_THRESHOLD;
            if ($fileSize > $threshold) {
                $check = LowMemoryImageProcessor::canProcess($filePath);
                if (!$check['can_process']) {
                    Logger::warning("文件过大无法处理: " . $check['reason']);
                    return ['success' => false, 'error' => '图片过大，请压缩后重试', 'details' => $check['reason']];
                }
            }
            
            return $this->processImageFile($filePath, $originalName, $userId, $manualType, null, $clientCompressed, $categoryId);
            
        } catch (\Throwable $e) {
            Logger::error('单文件上传失败: ' . $e->getMessage());
            // 强制垃圾回收
            gc_collect_cycles();
            return ['success' => false, 'error' => '上传失败', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 处理多文件上传
     * 
     * @param array $files 多文件上传信息（$_FILES格式）
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param int|null $categoryId 分类ID
     * @return array 上传结果，包含所有文件的处理结果
     */
    public function uploadMultipleFiles(array $files, int $userId, ?string $manualType = null, ?int $categoryId = null): array
    {
        $results = [];
        $count = count($files['name']);
        
        for ($i = 0; $i < $count; $i++) {
            $file = [
                'tmp_name' => $files['tmp_name'][$i],
                'name' => $files['name'][$i],
                'error' => $files['error'][$i]
            ];
            
            $results[] = $this->uploadSingleFile($file, $userId, $manualType, false, $categoryId);
        }
        
        return ['success' => true, 'images' => $results];
    }
    
    /**
     * 处理URL上传
     * 
     * 从远程URL下载图片并上传
     * 
     * @param string $url 图片URL
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param string|null $taskId 任务ID，用于跟踪下载进度
     * @param int|null $categoryId 分类ID
     * @return array 上传结果
     */
    public function uploadFromUrl(string $url, int $userId, ?string $manualType = null, ?string $taskId = null, ?int $categoryId = null): array
    {
        try {
            if (!$this->isSafeRemoteUrl($url)) {
                return ['success' => false, 'error' => '无效或不安全的 URL', 'details' => $url];
            }
            
            $taskId = $taskId ?? (string)(time() . rand(1000, 9999));
            
            // 下载文件
            $downloadResult = $this->downloadUrlToTemp($url, $taskId);
            if (!$downloadResult['success']) {
                return ['success' => false, 'error' => '无法下载图片', 'details' => $downloadResult['error']];
            }
            
            $result = $this->processImageFile(
                $downloadResult['path'],
                $downloadResult['original_name'],
                $userId,
                $manualType,
                $downloadResult['mime'],
                false,
                $categoryId
            );
            
            // 清理临时文件
            if (file_exists($downloadResult['path'])) {
                @unlink($downloadResult['path']);
            }
            
            return $result;
            
        } catch (\Throwable $e) {
            Logger::error('URL上传失败: ' . $e->getMessage());
            return ['success' => false, 'error' => '上传失败', 'details' => $e->getMessage()];
        }
    }

    /**
     * 处理301跳转链接
     * 
     * @param string $url 跳转目标URL
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则默认pc
     * @return array 创建结果
     */
    public function create301Redirect(string $url, int $userId, ?string $manualType = null): array
    {
        try {
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                return ['success' => false, 'error' => '无效的 URL'];
            }
            
            // Security: Prevent redirect to internal/private IPs
            if (!$this->isSafeRemoteUrl($url)) {
                 return ['success' => false, 'error' => 'URL 不安全（禁止内网 IP）'];
            }
            
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => '用户不存在'];
            }
            
            $username = $user['username'];
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => '用户名包含非法字符'];
            }
            $hash = hash('sha256', $url . microtime());
            $type = $manualType && in_array($manualType, ['pc', 'mobile']) ? $manualType : 'pc';
            
            $created = $this->imageModel->createRedirect($userId, $type, $hash, $url);
            if (!$created) {
                return ['success' => false, 'error' => '创建失败'];
            }
            
            return [
                'success' => true,
                'message' => '301链接添加成功',
                'data' => [
                    'hash' => $hash,
                    'url' => $url,
                    'type' => $type
                ]
            ];
            
        } catch (\Throwable $e) {
            Logger::error('301跳转创建失败: ' . $e->getMessage());
            return ['success' => false, 'error' => '创建失败', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 处理ZIP批量导入
     * 
     * 从ZIP文件中提取所有图片并批量上传
     * 
     * @param array $file ZIP文件信息（$_FILES格式）
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param int|null $categoryId 分类ID
     * @return array 导入结果，包含导入数量、低分辨率数量、跳过数量等
     */
    public function uploadFromZip(array $file, int $userId, ?string $manualType = null, ?int $categoryId = null): array
    {
        try {
            if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'error' => '缺少ZIP文件'];
            }
            
            if (!class_exists('ZipArchive')) {
                Logger::error('服务器不支持 ZipArchive');
                return ['success' => false, 'error' => '服务器不支持 ZipArchive'];
            }
            
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => '用户不存在'];
            }
            
            $username = $user['username'];
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => '用户名包含非法字符'];
            }
            $zipPath = $file['tmp_name'];
            
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                return ['success' => false, 'error' => '无法打开ZIP'];
            }
            
            $imported = 0;
            $lowCount = 0;
            $skipped = 0;
            $results = [];
            
            // Reuse model instances across ZIP entries to reduce overhead
            $imageModel = $this->imageModel;
            
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (!$entry || substr($entry, -1) === '/') continue;
                
                $result = $this->processZipEntry($zip, $zipPath, $entry, $userId, $username, $manualType, $categoryId, $imageModel);
                
                if ($result['success']) {
                    $imported++;
                    if (isset($result['is_low_res']) && $result['is_low_res']) {
                        $lowCount++;
                    }
                } else {
                    $skipped++;
                }
                
                $results[] = $result;
                
                // Periodic GC for large archives
                if ($i > 0 && $i % 10 === 0) {
                    gc_collect_cycles();
                }
            }
            
            $zip->close();
            
            return [
                'success' => true,
                'imported' => $imported,
                'low_res_count' => $lowCount,
                'skipped' => $skipped,
                'results' => $results
            ];
            
        } catch (\Throwable $e) {
            Logger::error('ZIP导入失败: ' . $e->getMessage());
            return ['success' => false, 'error' => 'ZIP导入失败', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 处理ZIP中的单个文件
     * 
     * @param \ZipArchive $zip ZIP对象
     * @param string $zipPath ZIP文件路径
     * @param string $entry 文件条目名称
     * @param int $userId 用户ID
     * @param string $username 用户名
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param int|null $categoryId 分类ID
     * @param Image|null $imageModel 复用的Image模型实例
     * @return array 处理结果
     */
    private function processZipEntry(\ZipArchive $zip, string $zipPath, string $entry, int $userId, string $username, ?string $manualType, ?int $categoryId = null, ?Image $imageModel = null): array
    {
        if ($imageModel === null) {
            $imageModel = $this->imageModel;
        }
        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        
        // 验证文件类型
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
            $info = @getimagesize("zip://" . $zipPath . "#" . $entry);
            if (!$info) {
                return ['success' => false, 'error' => '不支持的文件类型'];
            }
        }
        
        // 提取文件到临时目录
        $fp = $zip->getStream($entry);
        if (!$fp) {
            return ['success' => false, 'error' => '无法读取文件'];
        }
        
        $tmp = tempnam(sys_get_temp_dir(), 'unz_');
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($fp, $out);
        fclose($fp);
        fclose($out);
        
        // 验证图片
        $info = @getimagesize($tmp);
        if (!$info) {
            @unlink($tmp);
            return ['success' => false, 'error' => '图片无效'];
        }
        
        // 验证文件非空
        if (!file_exists($tmp)) {
            @unlink($tmp);
            Logger::error("upload: 临时文件不存在 $tmp");
            return ['success' => false, 'error' => '文件不存在'];
        }
        
        $tmpSize = @filesize($tmp);
        if ($tmpSize === false || $tmpSize === 0) {
            @unlink($tmp);
            Logger::error("upload: 文件为空或无法获取大小 $tmp");
            return ['success' => false, 'error' => '文件为空或不存在'];
        }
        
        // Check Quota
        $quotaCheck = $this->userModel->checkQuota($userId, $tmpSize);
        if (!$quotaCheck['allowed']) {
             @unlink($tmp);
             return ['success' => false, 'error' => $quotaCheck['reason']];
        }
        
        // 获取真实MIME类型
        $realMime = $info['mime'];
        $realExt = self::MIME_TO_EXT[$realMime] ?? null;
        if (!$realExt) {
            @unlink($tmp);
            return ['success' => false, 'error' => '不支持的类型'];
        }
        
        // 确定类型
        $type = $manualType && in_array($manualType, ['pc', 'mobile']) 
            ? $manualType 
            : (($info[0] > $info[1]) ? 'pc' : 'mobile');
        
        // 计算哈希
        $hash = @hash_file('sha256', $tmp);
        if (empty($hash) || $hash === self::EMPTY_FILE_HASH) {
            @unlink($tmp);
            return ['success' => false, 'error' => '文件内容无效', 'hash' => $hash];
        }
        
        // 检查去重
        if ($imageModel->findByHash($hash)) {
            @unlink($tmp);
            return ['success' => false, 'error' => '图片已存在', 'hash' => $hash];
        }
        
        // 准备上传目录
        $uploadDir = $this->uploadBaseDir . '/' . $username . '/' . $type;
        $this->ensureDirectoryWritable($uploadDir);
        
        $webpPath = $uploadDir . '/' . $hash . '.webp';
        
        // 转换为WebP
        if ($realExt === 'webp') {
            @copy($tmp, $webpPath);
        } else {
            $this->convertToWebP($tmp, $webpPath, $realMime);
        }
        
        @unlink($tmp);
        
        // 智能压缩：小文件同步处理，大文件放入队列
        if (file_exists($webpPath)) {
            clearstatcache(true, $webpPath);
            $fileSize = @filesize($webpPath);
            if ($fileSize === false) {
                Logger::warning("upload: 无法获取WebP文件大小 $webpPath");
                $fileSize = 0;
            }
            
            // 超过阈值的文件放入后台队列处理，避免阻塞
            if ($fileSize > self::QUEUE_COMPRESS_THRESHOLD) {
                $taskQueue = TaskQueue::getInstance();
                $taskQueue->addCompressTask($webpPath, $hash, ['source' => 'upload']);
                Logger::info("大文件加入压缩队列: $hash (" . round($fileSize/1024, 2) . "KB)");
            } else {
                $this->compressor->smartCompress($webpPath);
            }
        }
        
        clearstatcache(true, $webpPath);
        $size = 0;
        if (file_exists($webpPath)) {
            $sizeResult = @filesize($webpPath);
            $size = ($sizeResult !== false) ? $sizeResult : 0;
        }
        
        // 生成缩略图
        $this->ensureDirectoryWritable($this->tempDir);
        $thumbPath = $this->tempDir . '/' . $hash . '.webp';
        if (!file_exists($thumbPath) && file_exists($webpPath)) {
            $this->generateThumbnail($webpPath, $thumbPath, 300);
        }
        
        // 数据库操作使用事务保护（配额更新 + 图片记录必须原子性）
        $db = \App\Core\Database::getInstance()->getConnection();
        $db->beginTransaction();
        try {
            // 更新存储配额
            $this->userModel->updateStorageUsed($userId, $size);
            
            // 保存到数据库
            $this->imageModel->create($userId, $type, $hash, $entry, $realMime, $size, $info[0], $info[1], $categoryId);
            
            // 记录上传用量
            (new \App\Models\UsageDaily())->incrementUpload($userId, $size);
            
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            // 回滚文件：尝试删除已上传的存储文件
            if (file_exists($webpPath)) {
                $deleted = @unlink($webpPath);
                if (!$deleted) {
                    Logger::warning('事务回滚后清理存储文件失败: ' . $webpPath);
                }
            }
            Logger::error('ZIP条目事务失败: ' . $e->getMessage());
            return ['success' => false, 'error' => '保存失败'];
        }
        
        $minSide = min($info[0], $info[1]);
        
        return [
            'success' => true,
            'hash' => $hash,
            'type' => $type,
            'is_low_res' => ($minSide < 480)
        ];
    }

    /**
     * 处理图片文件（核心方法）
     * 
     * 完整的图片处理流程：
     * 1. 验证用户和MIME类型
     * 2. 获取图片信息并确定类型（PC/Mobile）
     * 3. 转换为WebP格式
     * 4. 智能压缩（客户端已压缩的跳过）
     * 5. 计算哈希并检查去重
     * 6. 保存文件到目标目录
     * 7. 生成缩略图
     * 8. 保存到数据库
     * 
     * @param string $filePath 文件路径
     * @param string $originalName 原始文件名
     * @param int $userId 用户ID
     * @param string|null $manualType 手动指定类型（pc/mobile），null则自动判断
     * @param string|null $mimeFromHttp HTTP头中的MIME类型
     * @param bool $clientCompressed 是否已在客户端压缩
     * @param int|null $categoryId 分类ID
     * @return array 处理结果
     */
    public function processImageFile(string $filePath, string $originalName, int $userId, ?string $manualType = null, ?string $mimeFromHttp = null, bool $clientCompressed = false, ?int $categoryId = null): array
    {
        try {
            // 获取用户信息
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => '用户不存在'];
            }
            $username = $user['username'];
            // Sanitize username to prevent path traversal
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => '用户名包含非法字符'];
            }
            
            // Check Quota
            $tempSize = @filesize($filePath);
            if ($tempSize !== false) {
                 $quotaCheck = $this->userModel->checkQuota($userId, $tempSize);
                 if (!$quotaCheck['allowed']) {
                      return ['success' => false, 'error' => $quotaCheck['reason']];
                 }
            }
            
            // 验证MIME类型
            $mime = $this->detectMimeType($filePath, $originalName, $mimeFromHttp);
            if (!in_array($mime, self::ALLOWED_MIMES)) {
                Logger::error('不支持的文件类型: ' . $mime);
                return ['success' => false, 'error' => '不支持的文件类型: ' . $mime, 'details' => $mime];
            }

            // Strip EXIF metadata to protect privacy
            $this->stripExif($filePath, $mime);
            
            // 获取图片信息
            $imageInfo = @getimagesize($filePath);
            if (!$imageInfo) {
                return ['success' => false, 'error' => '图片无效'];
            }
            
            $width = $imageInfo[0];
            $height = $imageInfo[1];
            
            // 确定类型（PC/Mobile）
            $type = $manualType && in_array($manualType, ['pc', 'mobile']) 
                ? $manualType 
                : (($width > $height) ? 'pc' : 'mobile');
            
            // 转换为WebP
            $tempWebP = tempnam(sys_get_temp_dir(), 'webp_');
            
            if ($mime === 'image/webp') {
                // WebP文件直接复制
                if (!LowMemoryImageProcessor::streamCopy($filePath, $tempWebP)) {
                    @unlink($tempWebP);
                    Logger::error('WebP文件复制失败: ' . $originalName);
                    return ['success' => false, 'error' => 'WebP文件处理失败'];
                }
            } else {
                if (!$this->convertToWebP($filePath, $tempWebP, $mime)) {
                    @unlink($tempWebP);
                    Logger::error('WebP转换失败: ' . $originalName);
                    return ['success' => false, 'error' => '转换失败'];
                }
            }
            
            // 验证WebP文件
            if (!file_exists($tempWebP)) {
                @unlink($tempWebP);
                Logger::error('WebP文件不存在: ' . $originalName);
                return ['success' => false, 'error' => '转换失败：生成的文件不存在'];
            }
            
            $webpSize = @filesize($tempWebP);
            if ($webpSize === false || $webpSize === 0) {
                @unlink($tempWebP);
                Logger::error('WebP文件为空或无法获取大小: ' . $originalName);
                return ['success' => false, 'error' => '转换失败：生成的文件为空'];
            }
            
            // 智能压缩（客户端已压缩的跳过，节省服务器资源）
            $fileSize = $webpSize;
            $skipCompress = $clientCompressed;
            $queueCompress = false;
            
            if ($skipCompress) {
                Logger::info("跳过服务器压缩（客户端已压缩）: " . round($fileSize/1024, 2) . "KB");
            } elseif ($fileSize > self::QUEUE_COMPRESS_THRESHOLD) {
                $queueCompress = true;
                Logger::info("大文件延迟压缩: " . round($fileSize/1024, 2) . "KB");
            } else {
                $compressResult = $this->compressor->smartCompress($tempWebP);
                if ($compressResult['success']) {
                    Logger::info("压缩成功: " . ($compressResult['original_size'] ?? '?') . "KB -> " . ($compressResult['new_size'] ?? '?') . "KB");
                }
            }
            
            // 计算哈希（使用流式计算，低内存）
            $hash = LowMemoryImageProcessor::streamHash($tempWebP);
            if (empty($hash) || $hash === self::EMPTY_FILE_HASH) {
                @unlink($tempWebP);
                Logger::error('计算hash失败或文件为空: ' . $originalName . ', hash: ' . $hash);
                return ['success' => false, 'error' => '文件内容无效'];
            }
            
            // 检查去重
            $existing = $this->imageModel->findByHash($hash);
            if ($existing) {
                @unlink($tempWebP);
                Logger::info("图片已存在: $hash");
                return [
                    'success' => true,
                    'hash' => $hash,
                    'url' => $this->getServedPath($username, $existing['type'], $hash, $existing['mime_type']),
                    'message' => '图片已存在'
                ];
            }
            
            // 准备上传目录
            $relUploadDir = $username . '/' . $type;
            
            $keepOriginal = (int)($user['keep_original'] ?? 0);
            $origRelPath = null;
            
            // 保存原图逻辑
            if ($keepOriginal) {
                $ext = self::MIME_TO_EXT[$mime] ?? 'bin';
                $origFilename = $hash . '.' . $ext;
                $origRelPath = $relUploadDir . '/' . $origFilename;
                
                // 流式上传原图，避免大文件全量读入内存
                $origStream = fopen($filePath, 'rb');
                if ($origStream) {
                    try {
                        $this->storage->putStream($origRelPath, $origStream);
                    } catch (\Throwable $e) {
                        Logger::error("保存原图失败: $origRelPath - " . $e->getMessage());
                    } finally {
                        fclose($origStream);
                    }
                }
            }
            
            $targetWebpRel = $relUploadDir . '/' . $hash . '.webp';
            
            // 流式上传 WebP，避免大文件全量读入内存
            $webpStream = fopen($tempWebP, 'rb');
            if (!$webpStream) {
                @unlink($tempWebP);
                Logger::error("无法打开 WebP 临时文件: $tempWebP");
                return ['success' => false, 'error' => '保存文件失败'];
            }
            try {
                $this->storage->putStream($targetWebpRel, $webpStream);
            } catch (\Throwable $e) {
                @unlink($tempWebP);
                Logger::error("保存 WebP 到存储失败: $targetWebpRel - " . $e->getMessage());
                return ['success' => false, 'error' => '保存文件失败'];
            } finally {
                fclose($webpStream);
            }
            
            // 最终大小
            $finalSize = filesize($tempWebP);
            @unlink($tempWebP);
            
            // 数据库操作使用事务保护（配额更新 + 图片记录必须原子性）
            $db = \App\Core\Database::getInstance()->getConnection();
            $db->beginTransaction();
            try {
                // Update Quota
                $this->userModel->updateStorageUsed($userId, $finalSize);
                
                // 保存到数据库
                $this->imageModel->create($userId, $type, $hash, $originalName, $mime, $finalSize, $width, $height, $categoryId);
                
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                // 回滚文件：尝试删除已上传的存储文件
                try {
                    $this->storage->delete($targetWebpRel);
                } catch (\Throwable $ignored) {
                    Logger::warning('事务回滚后清理存储文件失败: ' . $targetWebpRel);
                }
                // 回滚原图文件（如有）
                if ($origRelPath !== null) {
                    try {
                        $this->storage->delete($origRelPath);
                    } catch (\Throwable $ignored) {
                        Logger::warning('事务回滚后清理原图文件失败: ' . $origRelPath);
                    }
                }
                Logger::error('上传事务失败: ' . $e->getMessage());
                return ['success' => false, 'error' => '保存失败'];
            }
            
            // Update metadata for original if needed
            if ($keepOriginal) {
                // We need a way to update `has_original` column.
                // Assuming Image model has an update method or we run a raw query.
                // $imageModel->updateHasOriginal($hash, 1); // Placeholder
            }
            
            if ($queueCompress) {
                $taskQueue = TaskQueue::getInstance();
                $taskQueue->addCompressTask($hash, $hash, ['source' => 'upload']); // TaskQueue needs update for storage path
            }
            
            return [
                'success' => true,
                'image' => $this->getServedPath($username, $type, $hash, $mime),
                'hash' => $hash,
                'type' => $type,
                'short_url' => '/i/' . $hash,
                'data' => [
                    'hash' => $hash,
                    'url' => $this->getServedPath($username, $type, $hash, $mime),
                    'short_url' => '/i/' . $hash,
                    'type' => $type
                ]
            ];
            
        } catch (\Throwable $e) {
            Logger::error('处理图片文件失败: ' . $e->getMessage());
            return ['success' => false, 'error' => '处理失败', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * Strip EXIF/Metadata from image
     * 
     * @param string $filePath Path to image file
     * @param string $mime MIME type
     */
    private function stripExif(string $filePath, string $mime): void
    {
        // 1. Try Imagick (Preferred)
        if (extension_loaded('imagick') && class_exists('Imagick')) {
            try {
                $img = new \Imagick($filePath);
                call_user_func([$img, 'stripImage']);
                // For JPEG, try to maintain quality
                if ($mime === 'image/jpeg') {
                    $img->setImageCompressionQuality(100); 
                }
                $img->writeImage($filePath);
                $img->clear();
                $img->destroy();
                Logger::info("Imagick清除EXIF成功: $filePath");
                return;
               } catch (\Throwable $e) {
                Logger::warning("Imagick清除EXIF失败: " . $e->getMessage());
            }
        }
        
        // 2. Try GD (Fallback)
        if (extension_loaded('gd')) {
            $img = null;
            try {
                switch ($mime) {
                    case 'image/jpeg': 
                        $img = @imagecreatefromjpeg($filePath); 
                        break;
                    case 'image/png': 
                        $img = @imagecreatefrompng($filePath); 
                        break;
                    case 'image/gif': 
                        $img = @imagecreatefromgif($filePath); 
                        break;
                    case 'image/webp':
                        $img = @imagecreatefromwebp($filePath);
                        break;
                }
                
                if ($img) {
                    // Save back to file (stripping metadata by re-encoding)
                    switch ($mime) {
                        case 'image/jpeg': 
                            imagejpeg($img, $filePath, 100); 
                            break;
                        case 'image/png': 
                            imagealphablending($img, false);
                            imagesavealpha($img, true);
                            imagepng($img, $filePath, 9); // Max compression (lossless)
                            break;
                        case 'image/gif': 
                            imagegif($img, $filePath); 
                            break;
                        case 'image/webp':
                            imagewebp($img, $filePath, 100);
                            break;
                    }
                    unset($img);
                    Logger::info("GD清除EXIF成功: $filePath");
                }
               } catch (\Throwable $e) {
                Logger::warning("GD清除EXIF失败: " . $e->getMessage());
            }
        }
    }

    /**
     * 检测MIME类型（不依赖finfo扩展）
     * 
     * @param string $filePath 文件路径
     * @param string $originalName 原始文件名
     * @param string|null $mimeFromHttp HTTP头中的MIME类型
     * @return string MIME类型
     */
    private function detectMimeType(string $filePath, string $originalName, ?string $mimeFromHttp = null): string
    {
        return MimeDetector::detect($filePath, $originalName, $mimeFromHttp);
    }

    /**
     * 下载URL到临时文件
     * 
     * 使用cURL下载远程图片，支持：
     * - 进度跟踪
     * - 大小限制
     * - 超时控制
     * - SSL验证
     * - 自动重定向
     * 
     * @param string $url 图片URL
     * @param string $taskId 任务ID，用于跟踪进度
     * @return array 下载结果，包含临时文件路径、原始文件名、MIME类型
     */
    private function downloadUrlToTemp(string $url, string $taskId): array
    {
        $progressFile = sys_get_temp_dir() . '/dl_progress_' . $taskId . '.json';
        
        try {
            $tmpFile = tempnam(sys_get_temp_dir(), 'url_');
            $fp = @fopen($tmpFile, 'wb');
            if (!$fp) {
                return ['success' => false, 'error' => '无法创建临时文件'];
            }
            
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
            
            $mime = null;
            $originalName = basename(parse_url($url, PHP_URL_PATH)) ?: 'downloaded_image';
            $maxSize = \App\Config\Security::MAX_FILE_SIZE;
            $downloaded = 0;
            $lastReport = 0;
            
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$mime, &$originalName) {
                $len = strlen($header);
                if (stripos($header, 'Content-Type:') === 0) {
                    $mime = trim(substr($header, 13));
                    $mime = explode(';', $mime)[0];
                }
                if (stripos($header, 'Content-Disposition:') === 0) {
                    if (preg_match('/filename[^;=\n]*=(([\'"]).*?\2|[^;\n]*)/', $header, $matches)) {
                        $originalName = trim($matches[1], " \t\n\r\0\x0B\"'");
                    }
                }
                return $len;
            });
            
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use ($fp, &$downloaded, $maxSize, $progressFile, &$lastReport) {
                $len = strlen($data);
                $downloaded += $len;
                if ($downloaded > $maxSize) {
                    return 0;
                }
                $written = fwrite($fp, $data);
                if ($written === false) {
                    return 0;
                }
                if ($downloaded - $lastReport >= 262144) {
                    $lastReport = $downloaded;
                    @file_put_contents($progressFile, json_encode([
                        'status' => 'downloading',
                        'downloaded' => $downloaded,
                        'total' => null
                    ]));
                }
                return $len;
            });
            
            $ok = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            unset($ch);
            fclose($fp);
            
            if (!$ok || $httpCode !== 200) {
                @unlink($tmpFile);
                return ['success' => false, 'error' => "HTTP $httpCode: $error"];
            }
            
            if ($downloaded > $maxSize) {
                @unlink($tmpFile);
                return ['success' => false, 'error' => '文件超过大小限制'];
            }
            
            if (!file_exists($tmpFile)) {
                @unlink($tmpFile);
                Logger::error("downloadFromUrl: 下载文件不存在 $url");
                return ['success' => false, 'error' => '下载失败'];
            }
            
            $tmpSize = @filesize($tmpFile);
            if ($tmpSize === false || $tmpSize === 0) {
                @unlink($tmpFile);
                Logger::error("downloadFromUrl: 下载内容为空 $url");
                return ['success' => false, 'error' => '下载内容为空'];
            }
            
            // 更新进度
            @file_put_contents($progressFile, json_encode([
                'status' => 'complete',
                'downloaded' => $downloaded,
                'total' => $downloaded
            ]));
            
            return [
                'success' => true,
                'path' => $tmpFile,
                'original_name' => $originalName,
                'mime' => $mime
            ];
            
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 检查远程URL是否安全
     * 
     * 安全检查：
     * 1. URL格式验证
     * 2. 协议检查（仅允许http/https）
     * 3. IP地址检查（禁止内网IP）
     * 4. DNS解析检查（禁止解析到内网IP）
     * 
     * @param string $url URL地址
     * @return bool 是否安全
     */
    private function isSafeRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = $parts['host'];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }
        $records = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        }
        if (!$records) {
            $ipv4 = @gethostbyname($host);
            if ($ipv4 && $ipv4 !== $host) {
                $records = [['ip' => $ipv4]];
            }
        }
        if (!$records) {
            return false;
        }
        foreach ($records as $rec) {
            $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
            if ($ip && !$this->isPublicIp($ip)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 检查IP是否为公网IP
     * 
     * 排除：
     * - 私有IP（10.x.x.x, 172.16-31.x.x, 192.168.x.x）
     * - 保留IP（127.x.x.x, 0.0.0.0等）
     * 
     * @param string $ip IP地址
     * @return bool 是否为公网IP
     */
    private function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
    
    /**
     * 转换为WebP格式
     * 
     * 转换策略（按优先级）：
     * 1. WebP文件直接复制（如果小于300KB）
     * 2. 大文件优先使用cwebp命令行（不占用PHP内存）
     * 3. 小文件使用GD库
     * 4. 使用Imagick
     * 5. 最后尝试cwebp命令行
     * 
     * 目标：生成小于300KB的WebP文件
     * 
     * @param string $source 源文件路径
     * @param string $destination 目标文件路径
     * @param string $mime 源文件MIME类型
     * @return bool 是否成功
     */
    public function convertToWebP(string $source, string $destination, string $mime): bool
    {
        $maxSize = 300 * 1024;
        $checkSize = function($path) use ($maxSize) {
            clearstatcache(true, $path);
            if (!file_exists($path)) {
                return false;
            }
            $size = @filesize($path);
            return ($size !== false && $size <= $maxSize);
        };
        
        // WebP文件直接复制
        if ($mime === 'image/webp') {
            $srcSize = @filesize($source);
            if ($srcSize <= $maxSize) {
                if ($source !== $destination) {
                    return LowMemoryImageProcessor::streamCopy($source, $destination);
                }
                return true;
            }
        }
        
        // 检查文件大小，大文件优先使用命令行工具（不占用PHP内存）
        $fileSize = @filesize($source) ?: 0;
        $useCli = ($fileSize > 2 * 1024 * 1024); // 2MB以上优先用CLI
        
        // 优先尝试cwebp命令行（不占用PHP内存）
        if ($useCli && $this->compressor->isExecAvailable()) {
            $cwebp = $this->getCwebpPath();
            if ($cwebp) {
                foreach ([80, 65, 50, 40] as $q) {
                    $cmd = $cwebp . ' -q ' . $q . ' -m 4 -mt ' . escapeshellarg($source) . ' -o ' . escapeshellarg($destination) . ' 2>&1';
                    $out = [];
                    $code = 0;
                    @exec($cmd, $out, $code);
                    if ($code === 0 && $checkSize($destination)) {
                        Logger::info("cwebp转换成功 (quality=$q, CLI优先)");
                        return true;
                    }
                }
            }
        }
        
        // 检查是否可以安全使用GD处理
        $canUseGd = false;
        if (extension_loaded('gd')) {
            $infoMeta = @getimagesize($source);
            $pixels = $infoMeta ? ($infoMeta[0] * $infoMeta[1]) : 0;
            // 降低像素限制以保护内存
            $canUseGd = ($pixels > 0 && $pixels <= 8000000 && $fileSize <= 10 * 1024 * 1024);
        }
        
        // 尝试GD（小文件）
        if ($canUseGd) {
            $image = null;
            try {
                switch ($mime) {
                    case 'image/jpeg':
                        if (function_exists('imagecreatefromjpeg')) $image = @imagecreatefromjpeg($source);
                        break;
                    case 'image/png':
                        if (function_exists('imagecreatefrompng')) {
                            $image = @imagecreatefrompng($source);
                            if ($image) {
                                if (function_exists('imagepalettetotruecolor')) imagepalettetotruecolor($image);
                                if (function_exists('imagealphablending')) imagealphablending($image, true);
                                if (function_exists('imagesavealpha')) imagesavealpha($image, true);
                            }
                        }
                        break;
                    case 'image/gif':
                        if (function_exists('imagecreatefromgif')) $image = @imagecreatefromgif($source);
                        break;
                    case 'image/webp':
                        if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                        break;
                }
                
                if ($image && function_exists('imagewebp')) {
                    foreach ([85, 70, 50, 30] as $q) {
                        @imagewebp($image, $destination, $q);
                        if ($checkSize($destination)) {
                            unset($image);
                            gc_collect_cycles(); // 强制垃圾回收
                            Logger::info("GD转换成功 (quality=$q)");
                            return true;
                        }
                    }
                    
                    // 尝试缩小尺寸
                    $w = imagesx($image);
                    $h = imagesy($image);
                    foreach ([1920, 1280, 800] as $targetW) {
                        if ($w > $targetW) {
                            $targetH = (int)($h * ($targetW / $w));
                            $scaled = @imagescale($image, $targetW, $targetH);
                            if ($scaled) {
                                @imagewebp($scaled, $destination, 50);
                                unset($scaled);
                                if ($checkSize($destination)) {
                                    unset($image);
                                    gc_collect_cycles();
                                    Logger::info("GD转换成功 (缩放=$targetW)");
                                    return true;
                                }
                            }
                        }
                    }
                    unset($image);
                    gc_collect_cycles();
                }
            } catch (\Throwable $e) {
                if (isset($image)) unset($image);
                gc_collect_cycles();
                Logger::error('GD转换失败: ' . $e->getMessage());
            }
        }
        
        // 尝试Imagick（如果可用）
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($source);
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality(85);
                $ok = $im->writeImage($destination);
                $im->clear();
                $im->destroy();
                gc_collect_cycles();
                if ($ok && file_exists($destination)) {
                    Logger::info("Imagick转换成功");
                    return true;
                }
            } catch (\Throwable $e) {
                gc_collect_cycles();
                Logger::error('Imagick 转换失败: ' . $e->getMessage());
            }
        }
        
        // 最后尝试cwebp命令行（如果之前没用过）
        if (!$useCli && $this->compressor->isExecAvailable()) {
            $cwebp = $this->getCwebpPath();
            if ($cwebp) {
                foreach ([80, 65, 50, 40] as $q) {
                    $cmd = $cwebp . ' -q ' . $q . ' -m 6 -mt -sharp_yuv ' . escapeshellarg($source) . ' -o ' . escapeshellarg($destination);
                    $out = [];
                    $code = 0;
                    @\exec($cmd, $out, $code);
                    if ($code === 0 && $checkSize($destination)) {
                        Logger::info("cwebp转换成功 (quality=$q)");
                        return true;
                    }
                }
            }
        }
        
        $res = file_exists($destination);
        if (!$res) {
            Logger::error("convertToWebP: 所有转换策略均失败 $source ($mime)");
        }
        return $res;
    }

    /**
     * 生成缩略图
     * 
     * 生成策略（按优先级）：
     * 1. 使用Imagick（质量最好）
     * 2. 使用GD库
     * 3. 使用cwebp命令行
     * 
     * @param string $source 源文件路径
     * @param string $destination 目标文件路径
     * @param int $maxWidth 最大宽度，默认300px
     * @return bool 是否成功
     */
    public function generateThumbnail(string $source, string $destination, int $maxWidth = 300): bool
    {
        $info = @getimagesize($source);
        $wOrig = $info ? $info[0] : 0;
        $hOrig = $info ? $info[1] : 0;
        $srcMime = $info['mime'] ?? '';
        
        // 尝试Imagick
        if (class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($source);
                $wI = method_exists($im, 'getImageWidth') ? (int)call_user_func([$im, 'getImageWidth']) : 0;
                $hI = method_exists($im, 'getImageHeight') ? (int)call_user_func([$im, 'getImageHeight']) : 0;
                
                if ($wI > 0 && $hI > 0) {
                    $nw = min($maxWidth, $wI);
                    $nh = (int)round($hI * ($nw / $wI));
                    
                    if (method_exists($im, 'setImageFormat')) {
                        call_user_func([$im, 'setImageFormat'], 'webp');
                    }
                    $resized = false;
                    if (method_exists($im, 'scaleImage')) {
                        call_user_func([$im, 'scaleImage'], $nw, $nh);
                        $resized = true;
                    }
                    if (!$resized && method_exists($im, 'resizeImage')) {
                        $filter = defined('\Imagick::FILTER_LANCZOS') ? constant('\Imagick::FILTER_LANCZOS') : 22;
                        call_user_func([$im, 'resizeImage'], $nw, $nh, $filter, 1);
                        $resized = true;
                    }
                    if (method_exists($im, 'setImageCompressionQuality')) {
                        call_user_func([$im, 'setImageCompressionQuality'], 60);
                    }
                    if (method_exists($im, 'stripImage')) {
                        call_user_func([$im, 'stripImage']);
                    }
                    
                    $ok = method_exists($im, 'writeImage') ? (bool)call_user_func([$im, 'writeImage'], $destination) : false;
                    $im->clear();
                    $im->destroy();
                    
                    if ($ok && file_exists($destination)) return true;
                }
            } catch (\Throwable $e) {
                Logger::error('Imagick缩略图生成失败: ' . $e->getMessage());
            }
        }
        
        // 尝试GD
        if (extension_loaded('gd')) {
            try {
                $image = null;
                switch ($srcMime) {
                    case 'image/webp':
                        if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                        break;
                    case 'image/jpeg':
                        if (function_exists('imagecreatefromjpeg')) $image = @imagecreatefromjpeg($source);
                        break;
                    case 'image/png':
                        if (function_exists('imagecreatefrompng')) $image = @imagecreatefrompng($source);
                        break;
                    case 'image/gif':
                        if (function_exists('imagecreatefromgif')) $image = @imagecreatefromgif($source);
                        break;
                }
                
                if ($image) {
                    $w = imagesx($image);
                    $h = imagesy($image);
                    $nw = min($maxWidth, $w);
                    $nh = (int)round($h * ($nw / $w));
                    
                    $thumb = imagecreatetruecolor($nw, $nh);
                    imagealphablending($thumb, false);
                    imagesavealpha($thumb, true);
                    imagecopyresampled($thumb, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
                    
                    $ok = @imagewebp($thumb, $destination, 60);
                    unset($image);
                    unset($thumb);
                    
                    if ($ok && file_exists($destination)) return true;
                }
            } catch (\Throwable $e) {
                Logger::error('GD缩略图生成失败: ' . $e->getMessage());
            }
        }
        
        // 尝试cwebp命令行
        if ($this->compressor->isExecAvailable()) {
            $cwebp = $this->getCwebpPath();
            $cmd = $cwebp . ' -q 60 -resize ' . $maxWidth . ' 0 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($destination);
            $out = [];
            $code = 0;
            @\exec($cmd, $out, $code);
            if ($code === 0 && file_exists($destination)) return true;
        }
        
        return false;
    }
    
    /**
     * 确保目录可写
     * 
     * 检查并创建目录，设置正确的权限
     * 
     * @param string $dir 目录路径
     * @return bool 是否成功
     */
    public function ensureDirectoryWritable(string $dir): bool
    {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                Logger::error("无法创建目录: $dir");
                return false;
            }
        }
        
        if (!is_writable($dir)) {
            @chmod($dir, 0755);
            if (!is_writable($dir)) {
                Logger::error("目录不可写: $dir");
                return false;
            }
        }
        
        return true;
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
     * 获取服务路径
     * 
     * 生成图片的访问URL路径
     * 
     * @param string $username 用户名
     * @param string $type 类型（pc/mobile）
     * @param string $hash 文件哈希
     * @param string $mime MIME类型（未使用，保留用于扩展）
     * @return string URL路径
     */
    private function getServedPath(string $username, string $type, string $hash, string $mime): string
    {
        return "/uploads/$username/$type/$hash.webp";
    }
}
