<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Image;
use App\Models\User;
use App\Models\ApiAccessLog;
use App\Core\Logger;

class ImageController extends Controller
{
    // File size constants (bytes)
    const MAX_UPLOAD_SIZE = 262144; // 250KB
    const TARGET_COMPRESS_SIZE = 204800; // 200KB
    const OPTIMAL_SIZE = 102400; // 100KB
    const MIN_FILE_SIZE = 1024; // 1KB
    
    // Image quality thresholds
    const MIN_IMAGE_SIDE = 480; // Minimum side length for quality check
    
    // Stream buffer size
    const STREAM_BUFFER_SIZE = 8192; // 8KB
    
    // Cache duration
    const API_CACHE_DURATION = 300; // 5 minutes
    
    // Rate limit
    const RATE_LIMIT_INTERVAL = 1.0; // 1 second
    
    // Retry attempts
    const MAX_RETRY_ATTEMPTS = 10;
    
    private $auth;
    private $imageModel;

    // Cached allow_low_res list (loaded once per request)
    private static ?array $allowLowResCache = null;

    public function __construct()
    {
        $this->auth = new AuthController();
        $this->imageModel = new Image();
    }

    /**
     * Load allow_low_res.json (cached per request)
     * 
     * @return array Lowercase hash list
     */
    private function loadAllowLowRes(): array
    {
        if (self::$allowLowResCache !== null) {
            return self::$allowLowResCache;
        }

        $path = __DIR__ . '/../../public/temp/allow_low_res.json';
        self::$allowLowResCache = [];

        if (!file_exists($path)) {
            return self::$allowLowResCache;
        }

        $json = @file_get_contents($path);
        if ($json === false) {
            Logger::warning('Failed to read allow_low_res.json');
            return self::$allowLowResCache;
        }

        $arr = @json_decode($json, true);
        if (is_array($arr)) {
            self::$allowLowResCache = array_map('strtolower', $arr);
        }

        return self::$allowLowResCache;
    }

    /**
     * 记录API访问统计（非阻塞）
     *
     * @param int $userId 分类用户ID
     * @param string $endpoint 端点名称
     * @param string $imageType 图片类型
     * @param string|null $imageHash 命中的图片哈希
     */
    private function recordAccess(
        int $userId,
        string $endpoint,
        string $imageType,
        ?string $imageHash
    ): void {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $referer = $_SERVER['HTTP_REFERER'] ?? '';

            $log = new ApiAccessLog();
            $log->record($userId, $endpoint, $ip, $ua, $referer, $imageType, $imageHash);
        } catch (\Throwable $e) {
            Logger::error('记录访问统计失败: ' . $e->getMessage());
        }
    }

    /**
     * 上传图片（优化版）
    public function upload()
    {
        $user = $this->auth->authenticate();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['status' => 'error', 'message' => '方法不允�?], 405);
        }

        if (!isset($_FILES['image']) || !isset($_POST['type'])) {
            $this->json(['status' => 'error', 'message' => '缺少图片或类型参�?], 400);
        }

        $file = $_FILES['image'];
        $type = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['type']);
        $username = $user['username'];
        $browserCompressed = isset($_POST['browser_compressed']) && $_POST['browser_compressed'] === 'true';

        // 验证 MIME 类型（使用轻量级检测）
        $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $mime = $this->detectMimeTypeFast($file['tmp_name']);

        if (!in_array($mime, $allowedMimes)) {
            $this->json(['status' => 'error', 'message' => '无效的文件类�?], 400);
        }

        // 流式计算哈希（节省内存）
        $hash = $this->calculateHashStream($file['tmp_name']);
        if (empty($hash)) {
            Logger::error('Failed to calculate file hash');
            $this->json(['status' => 'error', 'message' => '文件哈希计算失败'], 500);
        }
        
        $fileSize = @filesize($file['tmp_name']);
        if ($fileSize === false) {
            Logger::error('Failed to get file size: ' . $file['tmp_name']);
            $this->json(['status' => 'error', 'message' => '无法获取文件大小'], 500);
        }
        
        // 验证文件名格式（如果是浏览器压缩的）
        if ($browserCompressed) {
            $expectedFilename = $hash . '.webp';
            if ($file['name'] !== $expectedFilename) {
                Logger::warning("浏览器压缩文件名不匹�? 期望 $expectedFilename, 实际 {$file['name']}");
                $this->json(['status' => 'error', 'message' => '文件名必须为哈希�?webp格式'], 400);
            }
            
            // 验证文件大小
            if ($fileSize > self::MAX_UPLOAD_SIZE) {
                $this->json(['status' => 'error', 'message' => "文件过大，最大允�?50KB，当�? . round($fileSize/1024, 2) . "KB"], 400);
            }
            
            if ($fileSize < self::MIN_FILE_SIZE) {
                $this->json(['status' => 'error', 'message' => '文件过小，可能损�?], 400);
            }
            
            $quality = 'good';
            if ($fileSize <= self::OPTIMAL_SIZE) {
                $quality = 'excellent';
            } elseif ($fileSize > self::TARGET_COMPRESS_SIZE) {
                $quality = 'acceptable';
            }
            
            Logger::info("浏览器压缩上�? hash=$hash, size=" . round($fileSize/1024, 2) . "KB, quality=$quality");
        }
        
        // 检查哈希去�?        $existing = $this->imageModel->findByHash($hash);
        if ($existing) {
             $this->json(['status' => 'success', 'data' => ['url' => "/uploads/$username/$type/$hash.webp", 'hash' => $hash, 'message' => '图片已存在（去重�?]]);
        }

        // 路径处理
        $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
        if (!is_dir($uploadDir)) {
            $created = @mkdir($uploadDir, 0755, true);
            if (!$created) {
                Logger::error("Failed to create upload directory: $uploadDir");
                $this->json(['status' => 'error', 'message' => '无法创建上传目录'], 500);
            }
        }

        $webpPath = $uploadDir . '/' . $hash . '.webp';
        
        // 如果是浏览器压缩的webp，直接保�?        if ($browserCompressed && $mime === 'image/webp') {
            if (!move_uploaded_file($file['tmp_name'], $webpPath)) {
                Logger::error("Failed to move uploaded file: {$file['tmp_name']} to $webpPath");
                $this->json(['status' => 'error', 'message' => '保存文件失败'], 500);
            }
        } else {
            // 否则需要转�?            $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
            if (!$ext) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                $ext = $extMap[$mime] ?? 'bin';
            }
            
            $originalPath = $uploadDir . '/' . $hash . '.' . $ext;

            if (!move_uploaded_file($file['tmp_name'], $originalPath)) {
                Logger::error("Failed to move uploaded file: {$file['tmp_name']} to $originalPath");
                $this->json(['status' => 'error', 'message' => '保存文件失败'], 500);
            }

            if (!$this->convertToWebP($originalPath, $webpPath, $mime)) {
                Logger::error('WebP conversion failed for ' . $originalPath);
                if (file_exists($originalPath)) { @unlink($originalPath); }
                $this->json(['status' => 'error', 'message' => '图片转换失败'], 500);
            }
            if (file_exists($originalPath)) { @unlink($originalPath); }
        }

        $finalSize = file_exists($webpPath) ? filesize($webpPath) : 0;
        
        // 优化：客户端已压缩的文件跳过服务器压缩队�?        if (!$browserCompressed && $finalSize > self::TARGET_COMPRESS_SIZE) {
            Logger::warning("上传文件超过200KB: $webpPath, size=" . round($finalSize/1024, 2) . "KB, 加入压缩队列");
            $this->enqueueCompression($webpPath, $hash, $username, $type);
        } elseif ($browserCompressed) {
            Logger::info("客户端已压缩，跳过服务器压缩队列: " . round($finalSize/1024, 2) . "KB");
        }
        
        $this->imageModel->create($user['id'], $type, $hash, $file['name'], $mime, $finalSize);

        $this->json(['status' => 'success', 'data' => [
            'hash' => $hash,
            'url' => "/uploads/$username/$type/$hash.webp",
            'size' => $finalSize,
            'quality' => isset($quality) ? $quality : 'converted',
            'server_processing_skipped' => $browserCompressed
        ]]);
    }
    
    /**
     * 快速检�?MIME 类型（避�?finfo 开销�?     * 使用文件头魔数识别，失败时回退�?getimagesize
     * 
     * @param string $filePath 文件路径
     * @return string MIME 类型
     */
    private function detectMimeTypeFast(string $filePath): string
    {
        if (!file_exists($filePath)) {
            Logger::error("File not found: $filePath");
            return 'application/octet-stream';
        }
        
        // 读取文件头魔�?        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            Logger::error("Cannot open file for MIME detection: $filePath");
            return 'application/octet-stream';
        }
        
        $header = @fread($fp, 12);
        fclose($fp);
        
        if ($header === false || strlen($header) < 4) {
            Logger::warning("Failed to read file header: $filePath");
            // 回退�?getimagesize
            $info = @getimagesize($filePath);
            return $info ? $info['mime'] : 'application/octet-stream';
        }
        
        // WebP: RIFF....WEBP
        if (strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        
        // JPEG: FF D8 FF
        if (strlen($header) >= 3 && substr($header, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }
        
        // PNG: 89 50 4E 47
        if (strlen($header) >= 4 && substr($header, 0, 4) === "\x89PNG") {
            return 'image/png';
        }
        
        // GIF: GIF87a or GIF89a
        if (strlen($header) >= 3 && substr($header, 0, 3) === 'GIF') {
            return 'image/gif';
        }
        
        // 回退�?getimagesize
        $info = @getimagesize($filePath);
        return $info ? $info['mime'] : 'application/octet-stream';
    }
    
    /**
     * 流式计算哈希（节省内存）
     * 使用流式读取避免大文件一次性加载到内存
     * 
     * @param string $filePath 文件路径
     * @return string SHA256 哈希值，失败返回空字符串
     */
    private function calculateHashStream(string $filePath): string
    {
        if (!file_exists($filePath)) {
            Logger::error("File not found for hash calculation: $filePath");
            return '';
        }
        
        // 初始化哈希上下文
        $ctx = hash_init('sha256');
        if ($ctx === false) {
            Logger::error("Failed to initialize hash context");
            return '';
        }
        
        // 打开文件�?        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            Logger::error("Cannot open file for hash calculation: $filePath");
            // 回退�?hash_file
            $hash = @hash_file('sha256', $filePath);
            return $hash !== false ? $hash : '';
        }
        
        // 流式读取并更新哈�?        try {
            while (!feof($fp)) {
                $chunk = @fread($fp, self::STREAM_BUFFER_SIZE);
                if ($chunk === false) {
                    Logger::error("Failed to read file chunk: $filePath");
                    fclose($fp);
                    return '';
                }
                hash_update($ctx, $chunk);
            }
        } finally {
            fclose($fp);
        }
        
        return hash_final($ctx);
    }

    /**
     * 将文件加入压缩队�?     * 
     * @param string $filePath 文件路径
     * @param string $hash 文件哈希
     * @param string $username 用户�?     * @param string $type 图片类型
     */
    private function enqueueCompression(string $filePath, string $hash, string $username, string $type): void
    {
        $queue = new \App\Core\Queue('compression');
        $queue->push([
            'action' => 'compress',
            'file' => $filePath,
            'hash' => $hash,
            'username' => $username,
            'type' => $type,
            'target_size' => self::TARGET_COMPRESS_SIZE
        ]);
    }

    /**
     * 转换�?WebP
     */
    private function convertToWebP($source, $destination, $mime)
    {
        @ini_set('memory_limit', '512M');
        $execAvailable = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))));
        
        Logger::info("Start convertToWebP: $source ($mime) -> $destination");

        // 1. Try GD
        $image = null;
        if (extension_loaded('gd')) {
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
                    @copy($source, $destination);
                    return true;
            }
        } else {
            Logger::info("GD extension not loaded");
        }

        if ($image) {
            if (function_exists('imagewebp')) {
                $ok = @imagewebp($image, $destination, 92);
                imagedestroy($image);
                if ($ok) {
                    Logger::info("GD convert success");
                    return true;
                }
                Logger::error("GD imagewebp failed");
            } else {
                imagedestroy($image);
                Logger::error("GD imagewebp function missing");
            }
        } else {
             if (extension_loaded('gd') && $mime !== 'image/webp') {
                 Logger::error("GD create image failed for mime: $mime");
             }
        }

        // 2. Try Imagick
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($source);
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality(92);
                $okI = $im->writeImage($destination);
                $im->clear();
                $im->destroy();
                if ($okI && file_exists($destination)) {
                    Logger::info("Imagick convert success");
                    return true;
                }
            } catch (\Throwable $e) {
                Logger::error('Imagick 转换失败: ' . $e->getMessage());
            }
        }
        
        // 3. Try Exec (cwebp)
        if ($execAvailable) {
            $bin = 'cwebp';
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                $local = __DIR__ . '/../../bin/cwebp.exe';
                if (file_exists($local)) $bin = '"' . $local . '"';
            } else {
                $local = __DIR__ . '/../../bin/cwebp';
                if (file_exists($local)) {
                    if (!is_executable($local)) { 
                        @chmod($local, 0755); 
                        clearstatcache(true, $local);
                    }
                    if (is_executable($local)) {
                        $bin = '"' . $local . '"';
                    } else {
                        Logger::error("Local cwebp exists but not executable: $local");
                    }
                }
            }

            $cmd = ($mime === 'image/jpeg')
                ? ($bin . ' -q 100 -m 6 -mt -sharp_yuv ' . escapeshellarg($source) . ' -o ' . escapeshellarg($destination))
                : ($bin . ' -q 100 -m 6 -mt -near_lossless 80 -alpha_q 90 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($destination));
            
            Logger::info("Exec WebP Cmd: " . $cmd);
            
            if (function_exists('exec')) { 
                $out = []; $code = 0;
                \exec($cmd . ' 2>&1', $out, $code); 
            } else { 
                $out = []; $code = 127; 
                Logger::error('exec() 不可�? ' . $cmd); 
            }
            
            if ($code !== 0 || !file_exists($destination)) { 
                Logger::error('cwebp 转换失败: ' . $source . ' -> ' . $destination . ' mime=' . $mime . ' code=' . $code . ' out=' . json_encode($out)); 
            } else {
                Logger::info("cwebp convert success");
            }
            return $code === 0 && file_exists($destination);
        }
        
        Logger::error("convertToWebP: All strategies failed for $source ($mime)");
        return false;
    }

    /**
     * 获取随机图片
     */
    public function random($username, $type)
    {
        $username = trim($username);
        if (strtolower($username) === 'temp') { http_response_code(404); echo 'Not Found'; return; }
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') {
            Logger::info("分类不存�? $username");
            http_response_code(404);
            echo '分类不存�?;
            return;
        }
        // API 响应缓存 (5分钟)
        header('Cache-Control: public, max-age=' . self::API_CACHE_DURATION);
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + self::API_CACHE_DURATION) . ' GMT');

        $tries = 0;
        $image = null;
        $allow = $this->loadAllowLowRes();
        while ($tries < self::MAX_RETRY_ATTEMPTS) {
            $candidate = $this->imageModel->getRandom($username, $type);
            if (!$candidate) { break; }
            $dirFs = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $src = file_exists($dirFs . '/' . $candidate['hash'] . '.webp')
                ? ($dirFs . '/' . $candidate['hash'] . '.webp')
                : (file_exists($dirFs . '/' . $candidate['hash'] . '.jpg') ? ($dirFs . '/' . $candidate['hash'] . '.jpg') : (file_exists($dirFs . '/' . $candidate['hash'] . '.png') ? ($dirFs . '/' . $candidate['hash'] . '.png') : (file_exists($dirFs . '/' . $candidate['hash'] . '.gif') ? ($dirFs . '/' . $candidate['hash'] . '.gif') : null)));
            $info = $src ? @getimagesize($src) : null;
            $minSide = ($info && $info[0] > 0 && $info[1] > 0) ? min($info[0], $info[1]) : null;
            if ($minSide === null || $minSide >= self::MIN_IMAGE_SIDE || in_array(strtolower($candidate['hash']), $allow, true)) { $image = $candidate; break; }
            $tries++;
        }
        
        if (!$image) {
             // 错误不缓存，或短时间缓存
             header('Cache-Control: no-cache');
             Logger::info("随机图片未找�? 用户 $username, 类型 $type");
             http_response_code(404);
             echo "图片未找�?;
             return;
        }

        // 301 Redirect 处理
        $this->recordAccess((int)$u['id'], 'random', $type, $image['hash'] ?? null);
        if ($image['mime_type'] === 'application/x-url-redirect') {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $urlFile = $uploadDir . '/' . $image['hash'] . '.url';
            if (file_exists($urlFile)) {
                $url = trim(file_get_contents($urlFile));
                header("Location: $url", true, 301);
                exit;
            }
        }

        $ext = ($image['mime_type'] === 'image/jpeg') ? 'jpg' : 'png';
        $publicBase = "/$username/$type/" . $image['hash'] . ".$ext";
        if (isset($_GET['api']) && $_GET['api'] === 'true') {
            $this->json(['image' => $publicBase . '@webp']);
            return;
        }
        $dir = "/uploads/$username/$type";
        $webp = $dir . "/" . $image['hash'] . ".webp";
        $fsDir = __DIR__ . '/../../public' . $dir;
        if (file_exists($fsDir . "/" . $image['hash'] . ".webp")) {
            $this->redirect($webp);
        } else {
            $orig = $dir . "/" . $image['hash'] . ".$ext";
            if (file_exists($fsDir . "/" . $image['hash'] . ".$ext")) {
                $this->redirect($orig);
            } else {
                Logger::error("图片文件缺失: hash={$image['hash']} path=$orig");
                http_response_code(404);
                echo '图片文件缺失';
            }
        }
    }

    public function adaptive($username)
    {
        $username = trim($username);
        if (strtolower($username) === 'temp') { http_response_code(404); echo 'Not Found'; return; }
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') {
            Logger::info("分类不存�? $username");
            http_response_code(404);
            echo '分类不存�?;
            return;
        }
        $now = microtime(true);
        $last = $_SESSION['last_random_ts'] ?? 0;
        if ($now - $last < self::RATE_LIMIT_INTERVAL) {
            Logger::info("Rate limit (adaptive) exceeded for user: $username IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            http_response_code(429);
            echo 'Too Many Requests';
            return;
        }
        $_SESSION['last_random_ts'] = $now;

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $isMobile = preg_match('/Mobile|Android|iPhone|iPad|Windows Phone/i', $ua);
        $type = $isMobile ? 'mobile' : 'pc';

        // 检查自适应开关
        $adaptiveEnabled = (int)($u['adaptive_enabled'] ?? 1) === 1;

        $image = null;
        $tries = 0;
        $allow = $this->loadAllowLowRes();

        if (!$adaptiveEnabled) {
            // 关闭自适应：不区分pc/mobile，从全部图片中随机
            $image = $this->findValidImageAny($username, $allow);
        } else {
            // 开启自适应：先按type查找，找不到再回退
            $image = $this->findValidImage($username, $type, $allow);
            if (!$image) {
                $fallbackType = $isMobile ? 'pc' : 'mobile';
                $image = $this->findValidImage($username, $fallbackType, $allow);
            }
        }
        if (!$image) {
            Logger::info("随机图片未找到(adaptive): 用户 $username");
            http_response_code(404);
            echo '图片未找到';
            return;
        }

        $actualType = $image['type'] ?? $type;
        $this->recordAccess((int)$u['id'], 'adaptive', $actualType, $image['hash'] ?? null);

        if ($image['mime_type'] === 'application/x-url-redirect') {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $image['type'];
            $urlFile = $uploadDir . '/' . $image['hash'] . '.url';
            if (file_exists($urlFile)) {
                $url = trim(file_get_contents($urlFile));
                if (isset($_GET['api']) && $_GET['api'] === 'true') {
                    $ext = 'png';
                    $publicBase = "/$username/" . $image['type'] . "/" . $image['hash'] . ".$ext";
                    $this->json(['image' => $publicBase . '@webp']);
                } else {
                    header("Location: $url", true, 301);
                }
                exit;
            }
        }

        $ext = ($image['mime_type'] === 'image/jpeg') ? 'jpg' : 'png';
        $publicBase = "/$username/" . $image['type'] . "/" . $image['hash'] . ".$ext";
        if (isset($_GET['api']) && $_GET['api'] === 'true') {
            $this->json(['image' => $publicBase . '@webp']);
            return;
        }
        $dir = "/uploads/$username/" . $image['type'];
        $webp = $dir . "/" . $image['hash'] . ".webp";
        $fsDir = __DIR__ . '/../../public' . $dir;
        if (file_exists($fsDir . "/" . $image['hash'] . ".webp")) {
            $this->redirect($webp);
        } else {
            $orig = $dir . "/" . $image['hash'] . ".$ext";
            if (file_exists($fsDir . "/" . $image['hash'] . ".$ext")) {
                $this->redirect($orig);
            } else {
                http_response_code(404);
                echo '图片文件缺失';
            }
        }
    }

    /**
     * 查找有效图片（按type）
     *
     * @param string $username 用户名
     * @param string $type 图片类型
     * @param array $allow 允许低分辨率的哈希列表
     * @return array|null
     */
    private function findValidImage(string $username, string $type, array $allow): ?array
    {
        $tries = 0;
        while ($tries < self::MAX_RETRY_ATTEMPTS) {
            $candidate = $this->imageModel->getRandom($username, $type);
            if (!$candidate) {
                return null;
            }
            if ($this->isImageValid($candidate, $username, $allow)) {
                return $candidate;
            }
            $tries++;
        }
        return null;
    }

    /**
     * 查找有效图片（不区分type）
     *
     * @param string $username 用户名
     * @param array $allow 允许低分辨率的哈希列表
     * @return array|null
     */
    private function findValidImageAny(string $username, array $allow): ?array
    {
        $tries = 0;
        while ($tries < self::MAX_RETRY_ATTEMPTS) {
            $candidate = $this->imageModel->getRandomAny($username);
            if (!$candidate) {
                return null;
            }
            if ($this->isImageValid($candidate, $username, $allow)) {
                return $candidate;
            }
            $tries++;
        }
        return null;
    }

    /**
     * 检查图片是否满足分辨率要求
     *
     * @param array $candidate 图片记录
     * @param string $username 用户名
     * @param array $allow 允许低分辨率的哈希列表
     * @return bool
     */
    private function isImageValid(array $candidate, string $username, array $allow): bool
    {
        $hash = $candidate['hash'] ?? '';
        $imgType = $candidate['type'] ?? 'pc';
        $dirFs = __DIR__ . '/../../public/uploads/' . $username . '/' . $imgType;

        $src = $this->findImageFile($dirFs, $hash);
        $info = $src ? @getimagesize($src) : null;
        $minSide = ($info && $info[0] > 0 && $info[1] > 0) ? min($info[0], $info[1]) : null;

        if ($minSide === null) {
            return true;
        }
        if ($minSide >= self::MIN_IMAGE_SIDE) {
            return true;
        }
        return in_array(strtolower($hash), $allow, true);
    }

    /**
     * 查找图片文件路径（按优先级：webp > jpg > png > gif）
     *
     * @param string $dir 目录路径
     * @param string $hash 图片哈希
     * @return string|null 文件路径或null
     */
    private function findImageFile(string $dir, string $hash): ?string
    {
        $exts = ['webp', 'jpg', 'png', 'gif'];
        foreach ($exts as $ext) {
            $path = $dir . '/' . $hash . '.' . $ext;
            if (file_exists($path)) {
                return $path;
            }
        }
        return null;
    }

    public function previewRandom($username, $type)
    {
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') { http_response_code(404); echo '分类不存�?; return; }
        $type = in_array($type, ['pc','mobile']) ? $type : 'pc';
        $image = $this->imageModel->getRandom($username, $type);
        if (!$image) { $image = $this->imageModel->getRandom($username, $type === 'pc' ? 'mobile' : 'pc'); }
        if (!$image) { http_response_code(404); echo '图片未找�?; return; }
        if ($image['mime_type'] === 'application/x-url-redirect') {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $urlFile = $uploadDir . '/' . $image['hash'] . '.url';
            if (file_exists($urlFile)) { $url = trim(file_get_contents($urlFile)); header("Location: $url", true, 301); exit; }
        }
        $dir = "/uploads/$username/" . $image['type'];
        $fsDir = __DIR__ . '/../../public' . $dir;
        $hash = $image['hash'];
        if (file_exists($fsDir . "/$hash.webp")) {
            $this->redirect($dir . "/$hash.webp");
        }
        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        $ext = $extMap[$image['mime_type']] ?? null;
        if ($ext && file_exists($fsDir . "/$hash.$ext")) {
            $this->redirect($dir . "/$hash.$ext");
        }
        $fallbacks = ['jpg', 'png', 'gif'];
        foreach ($fallbacks as $ext) {
            if (file_exists($fsDir . "/$hash.$ext")) {
                $this->redirect($dir . "/$hash.$ext");
            }
        }
        http_response_code(404);
        echo '图片文件缺失';
    }

    public function serveByFilename($username, $type, $filename)
    {
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') { http_response_code(404); echo '分类不存�?; return; }
        $wantWebp = false;
        if (substr($filename, -6) === '@webp') { $wantWebp = true; $filename = substr($filename, 0, -6); }
        $m = [];
        if (!preg_match('/^([A-Za-z0-9]+)\.(png|jpg)$/', $filename, $m)) { http_response_code(404); echo '格式不支�?; return; }
        $hash = $m[1];
        $ext = $m[2];
        $dir = "/uploads/$username/$type";
        $fsDir = __DIR__ . '/../../public' . $dir;
        if ($wantWebp) {
            $path = $dir . "/$hash.webp";
            if (file_exists($fsDir . "/$hash.webp")) { $this->redirect($path); return; }
            // 回退到原�?            $orig = $dir . "/$hash.$ext";
            if (file_exists($fsDir . "/$hash.$ext")) { $this->redirect($orig); return; }
            http_response_code(404); echo '图片文件缺失'; return;
        } else {
            $orig = $dir . "/$hash.$ext";
            if (file_exists($fsDir . "/$hash.$ext")) { $this->redirect($orig); return; }
            http_response_code(404); echo '图片文件缺失'; return;
        }
    }

    public function serveAlias($alias, $filename)
    {
        $type = null;
        if ($alias === 'images_pc') $type = 'pc';
        if ($alias === 'images_mobile') $type = 'mobile';
        if (!$type) { http_response_code(404); echo '分类不存�?; return; }
        $m = [];
        if (!preg_match('/^([A-Za-z0-9]+)\.webp$/', $filename, $m)) { http_response_code(404); echo '格式不支�?; return; }
        $hash = $m[1];
        $image = $this->imageModel->findByHash($hash);
        if (!$image || $image['type'] !== $type || ($image['deleted_at'] ?? null)) { http_response_code(404); echo '图片未找�?; return; }
        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        if (!$user || ($user['role'] ?? 'user') === 'admin') { http_response_code(404); echo '分类不存�?; return; }
        $dir = "/uploads/" . $user['username'] . "/" . $type;
        $fsDir = __DIR__ . '/../../public' . $dir;
        if (file_exists($fsDir . "/$hash.webp")) { $this->redirect($dir . "/$hash.webp"); return; }
        $extMap = ['image/jpeg' => 'jpg','image/png' => 'png','image/gif' => 'gif','image/webp' => 'webp'];
        $ext = $extMap[$image['mime_type']] ?? 'bin';
        if (file_exists($fsDir . "/$hash.$ext")) { $this->redirect($dir . "/$hash.$ext"); return; }
        http_response_code(404); echo '图片文件缺失';
    }

    /**
     * 删除图片（管理员�?     */
    public function delete($hash)
    {
        $user = $this->auth->authenticate();
        
        if ($user['role'] !== 'admin') {
            $this->json(['status' => 'error', 'message' => '禁止访问'], 403);
        }

        $image = $this->imageModel->findByHash($hash);
        if (!$image) {
            $this->json(['status' => 'error', 'message' => '未找�?], 404);
        }

        $userModel = new User();
        $owner = $userModel->findById($image['user_id']);
        $username = $owner['username'];
        $type = $image['type'];
        
        $ext = pathinfo($image['original_name'], PATHINFO_EXTENSION);
        if (!$ext) {
             // 如果扩展名丢失，尝试根据 MIME 类型猜测
             $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
             $ext = $extMap[$image['mime_type']] ?? 'bin';
        }

        $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
        $originalPath = $uploadDir . '/' . $hash . '.' . $ext;
        $webpPath = $uploadDir . '/' . $hash . '.webp';

        if (file_exists($originalPath)) unlink($originalPath);
        if (file_exists($webpPath)) unlink($webpPath);

        $this->imageModel->delete($hash);

        $this->json(['status' => 'success', 'message' => '已删�?]);
    }
}
