<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Image;
use App\Models\User;
use App\Models\ApiAccessLog;
use App\Core\Logger;
use App\Services\ImageTokenService;
use App\Services\ImageUploader;

class ImageController extends Controller
{
    use RateLimitTrait;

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

    // 当前请求的安全模式状态缓存
    private ?bool $secureMode = null;

    public function __construct(?AuthController $auth = null, ?Image $imageModel = null)
    {
        $this->auth = $auth ?? new AuthController();
        $this->imageModel = $imageModel ?? new Image();
    }

    /**
     * Public Gallery Endpoint
     * GET /api/gallery
     */
    public function gallery()
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
        $tag = $_GET['tag'] ?? null;
        $search = $_GET['search'] ?? null;
        
        // Rate limit for public gallery to prevent scraping
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (!$this->checkIpRateLimit("gallery_$ip", 60, 60)) {
            $this->json(['error' => 'Too Many Requests'], 429);
            return;
        }

        $offset = ($page - 1) * $limit;
        
        $params = [];
        $where = "WHERE is_public = 1 AND deleted_at IS NULL";
        
        if ($search) {
            $where .= " AND (title LIKE ? OR description LIKE ? OR original_name LIKE ?)";
            $term = "%$search%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }
        
        // Tag filtering requires join
        $join = "";
        if ($tag) {
            $join = "JOIN image_tags it ON i.id = it.image_id JOIN tags t ON it.tag_id = t.id";
            $where .= " AND t.name = ?";
            $params[] = $tag;
        }
        
        $db = \App\Core\Database::getInstance()->getConnection();
        
        // Count total
        $countSql = "SELECT COUNT(DISTINCT i.id) FROM images i $join $where";
        $stmt = $db->prepare($countSql);
        $stmt->execute($params);
        $total = $stmt->fetchColumn();
        
        // Fetch items
        $sql = "SELECT i.id, i.hash, i.title, i.description, i.created_at, u.username, i.type, i.mime_type 
                FROM images i 
                JOIN users u ON i.user_id = u.id 
                $join 
                $where 
                ORDER BY i.created_at DESC 
                LIMIT $limit OFFSET $offset";
                
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $images = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        
        // Format response
        $data = array_map(function($img) {
            return [
                'hash' => $img['hash'],
                'title' => $img['title'],
                'description' => $img['description'],
                'username' => $img['username'],
                'created_at' => $img['created_at'],
                'url' => "/uploads/{$img['username']}/{$img['type']}/{$img['hash']}.webp",
                'thumbnail' => "/temp/{$img['hash']}.webp" // Assuming thumbnails in temp
            ];
        }, $images);
        
        $this->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $total,
                'last_page' => ceil($total / $limit)
            ]
        ]);
    }

    /**
     * Search Endpoint (Internal/Admin usage or advanced public search)
     */
    public function search()
    {
        // Reuse gallery logic or implement specific search logic
        $this->gallery();
    }

    /**
     * 设置当前请求的安全模式状态
     *
     * @param array $user 用户记录
     */
    private function setSecureMode(array $user): void
    {
        $this->secureMode = (int)($user['secure_mode'] ?? 1) === 1;
    }

    /**
     * 检查当前是否处于安全模式
     * force_secure 站点级开关优先于用户级 secure_mode
     *
     * @return bool
     */
    private function isSecureMode(): bool
    {
        // 站点级强制安全模式（用于网站本身套 CDN 的场景）
        if ($this->isForceSecure()) {
            return true;
        }
        // 用户级安全模式，默认开启
        return $this->secureMode ?? true;
    }

    /**
     * 检查站点级强制安全模式
     *
     * @return bool
     */
    private function isForceSecure(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        if (!file_exists($configFile)) {
            $cached = false;
            return false;
        }

        $config = require $configFile;
        if (!is_array($config)) {
            $cached = false;
            return false;
        }

        $cached = (bool)($config['force_secure'] ?? false);
        return $cached;
    }

    /**
     * 覆盖基类 redirect，安全模式下通过一次性 token 跳转
     *
     * @param string $url 目标 URL
     */
    protected function redirect($url)
    {
        if (!$this->isSecureMode()) {
            parent::redirect($url);
            return;
        }

        $tokenService = new ImageTokenService();
        $token = $tokenService->generate($url);

        if ($token === null) {
            Logger::error('生成安全 token 失败，回退直接跳转: ' . $url);
            parent::redirect($url);
            return;
        }

        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Location: /imgs/' . $token);
        exit;
    }

    /**
     * 安全模式下的外部 URL 跳转
     *
     * @param string $url 外部目标 URL
     */
    private function secureExternalRedirect(string $url): void
    {
        if (!$this->isSecureMode()) {
            header("Location: $url", true, 301);
            exit;
        }

        $tokenService = new ImageTokenService();
        $token = $tokenService->generate($url);

        if ($token === null) {
            Logger::error('生成安全 token 失败（外部URL），回退直接跳转: ' . $url);
            header("Location: $url", true, 301);
            exit;
        }

        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Location: /imgs/' . $token);
        exit;
    }

    /**
     * 处理 /imgs/{token} 请求：消费一次性 token 并直接输出图片
     *
     * @param string $token 一次性令牌
     */
    public function serveByToken(string $token): void
    {
        $tokenService = new ImageTokenService();
        $targetUrl = $tokenService->consume($token);

        if ($targetUrl === null) {
            http_response_code(410);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '链接已失效或已被使用']);
            return;
        }

        // 外部 URL：只能 302 跳转
        if (preg_match('#^https?://#i', $targetUrl)) {
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
            header("Location: $targetUrl", true, 302);
            exit;
        }

        // 尝试通过负载均衡获取图片
        $lb = new \App\Services\LoadBalancerService();
        if ($lb->isEnabled()) {
            // CDN 模式：302 跳转到 CDN 节点，允许 CDN 缓存图片
            // token 已消费（一次性），CDN 上的图片 URL 可被缓存
            if ($lb->isCdnMode()) {
                $cdnUrl = $lb->getCdnUrl($targetUrl);
                if ($cdnUrl !== null) {
                    header('Cache-Control: no-store, no-cache, must-revalidate');
                    header('Pragma: no-cache');
                    header('Location: ' . $cdnUrl, true, 302);
                    exit;
                }
                Logger::warning('CDN URL generation failed, falling back: ' . $targetUrl);
            }

            // 反向代理模式：流式转发，不暴露真实路径
            $proxied = $lb->proxyImage($targetUrl);
            if ($proxied) {
                return;
            }
            Logger::info('LoadBalancer proxy failed, falling back to local: ' . $targetUrl);
        }

        // 本地文件：直接流式输出
        $this->streamLocalFile($targetUrl);
    }

    /**
     * 负载均衡节点间 token 生成 API
     * CDN 节点接收主节点请求，为指定本地路径生成一次性 token
     * 通过 X-LB-Secret 头验证节点间身份
     */
    public function generateLbToken(): void
    {
        // Verify shared secret
        $secret = $this->getLbSharedSecret();
        $provided = $_SERVER['HTTP_X_LB_SECRET'] ?? '';

        if (empty($secret) || !hash_equals($secret, $provided)) {
            Logger::warning('LB token request with invalid secret from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Forbidden']);
            return;
        }

        $raw = file_get_contents('php://input');
        if ($raw === false) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Cannot read body']);
            return;
        }

        $data = @json_decode($raw, true);
        if (!is_array($data)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Invalid JSON']);
            return;
        }

        $path = $data['path'] ?? '';
        if (!is_string($path) || empty($path)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Missing path']);
            return;
        }

        // Validate path format: must start with / and not contain ..
        if (strpos($path, '..') !== false || $path[0] !== '/') {
            Logger::warning('LB token request with suspicious path: ' . $path);
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Invalid path']);
            return;
        }

        $tokenService = new ImageTokenService();
        $token = $tokenService->generate($path);

        if ($token === null) {
            Logger::error('LB token generation failed for path: ' . $path);
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Token generation failed']);
            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['token' => $token]);
    }

    /**
     * 读取节点间通信密钥
     *
     * @return string 密钥字符串
     */
    private function getLbSharedSecret(): string
    {
        $secretFile = __DIR__ . '/../../storage/.secret_key';
        if (!file_exists($secretFile)) {
            return '';
        }

        $secret = @file_get_contents($secretFile);
        if ($secret === false) {
            Logger::error('Cannot read LB secret key file');
            return '';
        }

        return trim($secret);
    }

    /**
     * 流式输出本地文件
     *
     * @param string $relativePath 相对于 public 目录的路径
     */
    private function streamLocalFile(string $relativePath): void
    {
        $baseDir = realpath(__DIR__ . '/../../public');
        $filePath = $baseDir . '/' . ltrim($relativePath, '/');
        $realPath = realpath($filePath);

        // Security check: ensure path is within public directory
        if ($realPath === false || !str_starts_with($realPath, $baseDir)) {
            Logger::error('Security violation or file not found: ' . $relativePath);
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '文件不存在']);
            return;
        }

        if (!is_file($realPath)) {
            Logger::error('安全令牌目标文件不存在: ' . $relativePath);
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '文件不存在']);
            return;
        }

        $fileSize = @filesize($realPath);
        if ($fileSize === false) {
            Logger::error('无法获取文件大小: ' . $realPath);
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '服务器内部错误']);
            return;
        }

        // 根据扩展名确定 MIME 类型
        $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        $mimeMap = [
            'webp' => 'image/webp',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
        ];
        $mime = $mimeMap[$ext] ?? 'application/octet-stream';

        // HTTP 缓存：ETag + Last-Modified + 条件请求
        $mtime = @filemtime($realPath);
        $etag = '"' . md5($realPath . $fileSize . $mtime) . '"';
        $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        // 条件请求：304 Not Modified
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
        if ($ifNoneMatch === $etag || ($ifModifiedSince && strtotime($ifModifiedSince) >= $mtime)) {
            http_response_code(304);
            return;
        }

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $fileSize);
        header('ETag: ' . $etag);
        header('Last-Modified: ' . $lastModified);
        header('Cache-Control: public, max-age=86400, immutable');
        header('X-Content-Type-Options: nosniff');

        // 流式输出，避免大文件占用内存
        $fp = @fopen($realPath, 'rb');
        if ($fp === false) {
            Logger::error('无法打开文件: ' . $realPath);
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '服务器内部错误']);
            return;
        }

        try {
            while (!feof($fp)) {
                $chunk = @fread($fp, self::STREAM_BUFFER_SIZE);
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
                if (connection_aborted()) {
                    break;
                }
            }
        } finally {
            fclose($fp);
        }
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
     * 上传图片（使用 ImageUploader 服务）
     * POST /api/upload
     */
    public function upload()
    {
        $user = $this->auth->authenticate();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['status' => 'error', 'message' => '方法不允许'], 405);
            return;
        }

        if (!isset($_FILES['image'])) {
            $this->json(['status' => 'error', 'message' => '缺少图片文件'], 400);
            return;
        }

        $file = $_FILES['image'];
        $manualType = $_POST['type'] ?? null;
        $clientCompressed = isset($_POST['browser_compressed']) && $_POST['browser_compressed'] === 'true';
        
        try {
            // 使用 ImageUploader 服务处理上传（包含存储抽象、配额检查、原图保留）
            $uploader = new ImageUploader();
            $result = $uploader->uploadSingleFile($file, $user['id'], $manualType, $clientCompressed);
            
            // Add Quota Headers
            $userModel = new User();
            $userData = $userModel->findById($user['id']);
            if ($userData) {
                $quota = (int)($userData['storage_quota'] ?? 0);
                $used = (int)($userData['storage_used'] ?? 0);
                header('X-Storage-Used: ' . $used);
                header('X-Storage-Limit: ' . $quota);
                header('X-Storage-Remaining: ' . ($quota > 0 ? max(0, $quota - $used) : -1));
            }
            
            if ($result['success']) {
                $this->json(['status' => 'success', 'data' => [
                    'hash' => $result['hash'] ?? '',
                    'url' => $result['image'] ?? ($result['data']['url'] ?? ''),
                    'type' => $result['type'] ?? '',
                    'is_low_res' => $result['is_low_res'] ?? false
                ]]);
            } else {
                $this->json(['status' => 'error', 'message' => $result['error'] ?? '上传失败', 'details' => $result['details'] ?? ''], 400);
            }
        } catch (\Throwable $e) {
            Logger::error("Upload error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '服务器内部错误'], 500);
        }
    }

    /**
     * Public Galleries List
     * GET /api/galleries
     */
    public function listGalleries()
    {
        $db = \App\Core\Database::getInstance()->getConnection();
        $stmt = $db->query("SELECT * FROM galleries WHERE is_public = 1 ORDER BY created_at DESC");
        $galleries = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->json(['status' => 'success', 'data' => $galleries]);
    }

    /**
     * Get Image Versions
     * GET /api/images/:id/versions
     */
    public function imageVersions($id)
    {
        $user = $this->auth->authenticate();
        $db = \App\Core\Database::getInstance()->getConnection();
        
        $stmt = $db->prepare("SELECT * FROM images WHERE id = ?");
        $stmt->execute([$id]);
        $image = $stmt->fetch(\PDO::FETCH_ASSOC);
        
        if (!$image || $image['user_id'] != $user['id']) {
            $this->json(['error' => 'Not found or forbidden'], 404);
            return;
        }
        
        $versions = [];
        // WebP (Default)
        $versions[] = [
            'version' => 'optimized',
            'type' => 'webp',
            'url' => "/uploads/{$user['username']}/{$image['type']}/{$image['hash']}.webp",
            'size' => $image['size']
        ];
        
        // Original
        if (!empty($image['original_path']) || !empty($image['has_original'])) {
            $versions[] = [
                'version' => 'original',
                'type' => 'original',
                // Assuming original path is relative to storage root
                'path' => $image['original_path'], 
                'url' => '/original/' . $image['hash'] // Needs dedicated endpoint to serve/download
            ];
        }
        
        $this->json(['status' => 'success', 'data' => $versions]);
    }
    
    /**
     * 快速检测 MIME 类型（避免 finfo 开销）
     * 使用文件头魔数识别，失败时回退到 getimagesize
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
        
        // 读取文件头魔数
        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            Logger::error("Cannot open file for MIME detection: $filePath");
            return 'application/octet-stream';
        }
        
        $header = @fread($fp, 12);
        fclose($fp);
        
        if ($header === false || strlen($header) < 4) {
            Logger::warning("Failed to read file header: $filePath");
            // 回退到 getimagesize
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
        
        // 回退到 getimagesize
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
        
        // 打开文件流
        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            Logger::error("Cannot open file for hash calculation: $filePath");
            // 回退到 hash_file
            $hash = @hash_file('sha256', $filePath);
            return $hash !== false ? $hash : '';
        }
        
        // 流式读取并更新哈希
        try {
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
     * 将文件加入压缩队列
     * 
     * @param string $filePath 文件路径
     * @param string $hash 文件哈希
     * @param string $username 用户名
     * @param string $type 图片类型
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
     * 转换为 WebP
     */
    private function convertToWebP($source, $destination, $mime)
    {
        $memoryLimit = \App\Config\Security::getMemoryLimit('admin');
        if ($memoryLimit) {
            @ini_set('memory_limit', $memoryLimit);
        }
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
                unset($image);
                if ($ok) {
                    Logger::info("GD convert success");
                    return true;
                }
                Logger::error("GD imagewebp failed");
            } else {
                unset($image);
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
                Logger::error('exec() 不可用: ' . $cmd); 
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
        if (strtolower($username) === 'temp') {
            http_response_code(404);
            echo 'Not Found';
            return;
        }

        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') {
            Logger::info("分类不存在: $username");
            http_response_code(404);
            echo '分类不存在';
            return;
        }

        $this->setSecureMode($u);

        // 安全模式下禁止缓存，防止一次性 token 被缓存复用
        if ($this->isSecureMode()) {
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
        } else {
            header('Cache-Control: public, max-age=' . self::API_CACHE_DURATION);
            header('Expires: ' . gmdate('D, d M Y H:i:s', time() + self::API_CACHE_DURATION) . ' GMT');
        }

        $allow = $this->loadAllowLowRes();
        $adaptiveEnabled = (int)($u['adaptive_enabled'] ?? 1) === 1;

        // 关闭自适应时，/pc 和 /mobile 不区分类型
        if (!$adaptiveEnabled) {
            $image = $this->findValidImageAny($username, $allow);
        } else {
            $image = $this->findValidImage($username, $type, $allow);
        }

        if (!$image) {
            header('Cache-Control: no-cache');
            Logger::info("随机图片未找到: 用户 $username, 类型 $type");
            http_response_code(404);
            echo '图片未找到';
            return;
        }

        $actualType = $image['type'] ?? $type;
        $this->recordAccess((int)$u['id'], 'random', $actualType, $image['hash'] ?? null);

        // 301 Redirect 处理
        if (($image['mime_type'] ?? '') === 'application/x-url-redirect') {
            $this->serveUrlRedirect($username, $actualType, $image);
            return;
        }

        $this->serveImageResponse($username, $actualType, $image);
    }

    /**
     * 处理 URL 重定向类型图片
     *
     * @param string $username 用户名
     * @param string $type 图片类型
     * @param array $image 图片记录
     */
    private function serveUrlRedirect(string $username, string $type, array $image): void
    {
        $hash = $image['hash'] ?? '';
        $url = trim((string)($image['description'] ?? ''));
        if ($url === '') {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $urlFile = $uploadDir . '/' . $hash . '.url';
            if (file_exists($urlFile)) {
                $url = trim((string)@file_get_contents($urlFile));
            }
        }

        if ($url === '') {
            Logger::error("URL内容缺失: $hash");
            http_response_code(404);
            echo '图片文件缺失';
            return;
        }

        if (isset($_GET['api']) && $_GET['api'] === 'true') {
            $ext = 'png';
            $publicBase = "/$username/$type/$hash.$ext";
            $this->json(['image' => $publicBase . '@webp']);
            return;
        }

        $this->secureExternalRedirect($url);
    }

    /**
     * 输出图片响应（重定向到文件或返回JSON）
     *
     * @param string $username 用户名
     * @param string $type 图片类型
     * @param array $image 图片记录
     */
    private function serveImageResponse(string $username, string $type, array $image): void
    {
        $hash = $image['hash'] ?? '';
        $mime = $image['mime_type'] ?? 'image/png';
        $ext = ($mime === 'image/jpeg') ? 'jpg' : 'png';
        $publicBase = "/$username/$type/$hash.$ext";

        if (isset($_GET['api']) && $_GET['api'] === 'true') {
            $this->json(['image' => $publicBase . '@webp']);
            return;
        }

        $dir = "/uploads/$username/$type";
        $fsDir = __DIR__ . '/../../public' . $dir;
        $webpPath = $fsDir . '/' . $hash . '.webp';
        $origPath = $fsDir . '/' . $hash . '.' . $ext;

        if (file_exists($webpPath)) {
            $this->redirect($dir . '/' . $hash . '.webp');
        } elseif (file_exists($origPath)) {
            $this->redirect($dir . '/' . $hash . '.' . $ext);
        } else {
            Logger::error("图片文件缺失: hash=$hash path=$dir");
            http_response_code(404);
            echo '图片文件缺失';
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
            Logger::info("分类不存在: $username");
            http_response_code(404);
            echo '分类不存在';
            return;
        }
        $this->setSecureMode($u);
        
        // IP Rate Limit for public API
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (!$this->checkIpRateLimit("api_" . $ip, 300, 60)) { // 300 requests per minute
            Logger::info("Rate limit (IP) exceeded for API: $ip");
            http_response_code(429);
            echo 'Too Many Requests';
            return;
        }

        $now = microtime(true);
        $last = $_SESSION['last_random_ts'] ?? 0;
        if ($now - $last < self::RATE_LIMIT_INTERVAL) {
            Logger::info("Rate limit (adaptive) exceeded for user: $username IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            header('Retry-After: 1');
            echo json_encode(['status' => 'error', 'message' => '请求过于频繁，请稍后再试']);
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

        if (($image['mime_type'] ?? '') === 'application/x-url-redirect') {
            $this->serveUrlRedirect($username, $actualType, $image);
            return;
        }

        $this->serveImageResponse($username, $actualType, $image);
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

    // 内部预览通道常量
    const INTERNAL_PREVIEW_SIGN_TTL = 300; // 签名有效期 5 分钟
    const INTERNAL_PREVIEW_PER_USER_INTERVAL = 0.5; // 单分类最小间隔 500ms
    const INTERNAL_PREVIEW_GLOBAL_LIMIT = 30; // 全局 IP 每分钟最大请求数

    /**
     * 生成内部预览签名
     *
     * @param string $username 分类名
     * @return string 签名参数字符串 sig=xxx&ts=xxx
     */
    public static function generatePreviewSign(string $username): string
    {
        $secretFile = __DIR__ . '/../../storage/.secret_key';
        $secret = @file_get_contents($secretFile);
        if ($secret === false || trim($secret) === '') {
            Logger::error('无法读取 secret_key 用于预览签名');
            return '';
        }
        $secret = trim($secret);
        $ts = time();
        $sig = hash_hmac('sha256', "preview:{$username}:{$ts}", $secret);
        return 'sig=' . $sig . '&ts=' . $ts;
    }

    /**
     * 验证内部预览签名
     *
     * @param string $username 分类名
     * @param string $sig 签名
     * @param int $ts 时间戳
     * @return bool
     */
    private function verifyPreviewSign(string $username, string $sig, int $ts): bool
    {
        if (empty($sig) || $ts <= 0) {
            return false;
        }
        // 检查时间窗口
        $now = time();
        if (abs($now - $ts) > self::INTERNAL_PREVIEW_SIGN_TTL) {
            return false;
        }
        $secretFile = __DIR__ . '/../../storage/.secret_key';
        $secret = @file_get_contents($secretFile);
        if ($secret === false || trim($secret) === '') {
            Logger::error('无法读取 secret_key 用于预览签名验证');
            return false;
        }
        $secret = trim($secret);
        $expected = hash_hmac('sha256', "preview:{$username}:{$ts}", $secret);
        return hash_equals($expected, $sig);
    }

    /**
     * 内部预览通道限流检查
     * 双层限流：按 username 独立 + 全局 IP 级防刷
     *
     * @param string $username 分类名
     * @return bool true=通过, false=被限流
     */
    private function checkInternalPreviewRateLimit(string $username): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $now = microtime(true);
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        // 1. 全局 IP 级限流：每分钟最多 N 次（防止伪造不同 username 刷接口）
        $globalKey = 'ipreview_global';
        $globalLog = $_SESSION[$globalKey] ?? [];
        // 清理 60 秒前的记录
        $globalLog = array_values(array_filter($globalLog, function ($t) use ($now) {
            return ($now - $t) < 60;
        }));
        if (count($globalLog) >= self::INTERNAL_PREVIEW_GLOBAL_LIMIT) {
            Logger::info("内部预览全局限流: IP=$ip count=" . count($globalLog));
            return false;
        }
        $globalLog[] = $now;
        $_SESSION[$globalKey] = $globalLog;

        // 2. 按 username 独立限流
        $userKey = 'ipreview_' . $username;
        $lastTs = $_SESSION[$userKey] ?? 0;
        if (($now - $lastTs) < self::INTERNAL_PREVIEW_PER_USER_INTERVAL) {
            return false;
        }
        $_SESSION[$userKey] = $now;

        return true;
    }

    /**
     * 首页内部预览通道
     * 无访问记录、HMAC 签名验证、双层限流
     *
     * @param string $username 分类名
     */
    public function internalPreview(string $username): void
    {
        // 1. 验证签名
        $sig = $_GET['sig'] ?? '';
        $ts = (int)($_GET['ts'] ?? 0);
        if (!$this->verifyPreviewSign($username, $sig, $ts)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '签名无效或已过期']);
            return;
        }

        // 2. 限流检查
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (!$this->checkIpRateLimit("preview_" . $ip, 30, 60)) {
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            header('Retry-After: 60');
            echo json_encode(['status' => 'error', 'message' => '请求过于频繁']);
            return;
        }

        // 3. 查找用户
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if ($u === null || ($u['role'] ?? '') === 'admin') {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '分类不存在']);
            return;
        }

        $this->setSecureMode($u);

        // 4. 自适应选图
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $isMobile = (bool)preg_match('/Mobile|Android|iPhone|iPad|Windows Phone/i', $ua);
        $type = $isMobile ? 'mobile' : 'pc';
        $adaptiveEnabled = (int)($u['adaptive_enabled'] ?? 1) === 1;
        $allow = $this->loadAllowLowRes();

        $image = null;
        if (!$adaptiveEnabled) {
            $image = $this->findValidImageAny($username, $allow);
        } else {
            $image = $this->findValidImage($username, $type, $allow);
            if ($image === null) {
                $image = $this->findValidImage($username, $isMobile ? 'pc' : 'mobile', $allow);
            }
        }

        if ($image === null) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => '暂无图片']);
            return;
        }

        // 5. 记录访问日志（安全审计要求）
        $actualType = $image['type'] ?? $type;
        // 尽管是预览，为了防止滥用，建议记录，或者至少记录高频访问
        // 这里我们选择记录，但标记 endpoint 为 'preview'
        $this->recordAccess((int)$u['id'], 'preview', $actualType, $image['hash'] ?? null);

        if (($image['mime_type'] ?? '') === 'application/x-url-redirect') {
            $this->serveUrlRedirect($username, $actualType, $image);
            return;
        }

        $this->serveImageResponse($username, $actualType, $image);
    }

    public function previewRandom($username, $type)
    {
        $userModel = new User();
        $u = $userModel->findByUsername($username);
        if (!$u || $u['role'] === 'admin') { http_response_code(404); echo '分类不存在'; return; }
        $this->setSecureMode($u);
        $type = in_array($type, ['pc','mobile']) ? $type : 'pc';
        $image = $this->imageModel->getRandom($username, $type);
        if (!$image) { $image = $this->imageModel->getRandom($username, $type === 'pc' ? 'mobile' : 'pc'); }
        if (!$image) { http_response_code(404); echo '图片未找到'; return; }
        if ($image['mime_type'] === 'application/x-url-redirect') {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $urlFile = $uploadDir . '/' . $image['hash'] . '.url';
            if (file_exists($urlFile)) { $url = trim(file_get_contents($urlFile)); $this->secureExternalRedirect($url); }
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
        if (!$u || $u['role'] === 'admin') { http_response_code(404); echo '分类不存在'; return; }
        $this->setSecureMode($u);
        $wantWebp = false;
        if (substr($filename, -6) === '@webp') { $wantWebp = true; $filename = substr($filename, 0, -6); }
        $m = [];
        if (!preg_match('/^([A-Za-z0-9]+)\.(png|jpg)$/', $filename, $m)) { http_response_code(404); echo '格式不支持'; return; }
        $hash = $m[1];
        $ext = $m[2];
        $dir = "/uploads/$username/$type";
        $fsDir = __DIR__ . '/../../public' . $dir;
        if ($wantWebp) {
            $path = $dir . "/$hash.webp";
            if (file_exists($fsDir . "/$hash.webp")) { $this->redirect($path); return; }
            // 回退到原始格式
            $orig = $dir . "/$hash.$ext";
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
        if (!$type) { http_response_code(404); echo '分类不存在'; return; }
        $m = [];
        if (!preg_match('/^([A-Za-z0-9]+)\.webp$/', $filename, $m)) { http_response_code(404); echo '格式不支持'; return; }
        $hash = $m[1];
        $image = $this->imageModel->findByHash($hash);
        if (!$image || $image['type'] !== $type || ($image['deleted_at'] ?? null)) { http_response_code(404); echo '图片未找到'; return; }
        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        if (!$user || ($user['role'] ?? 'user') === 'admin') { http_response_code(404); echo '分类不存在'; return; }
        $this->setSecureMode($user);
        $dir = "/uploads/" . $user['username'] . "/" . $type;
        $fsDir = __DIR__ . '/../../public' . $dir;
        if (file_exists($fsDir . "/$hash.webp")) { $this->redirect($dir . "/$hash.webp"); return; }
        $extMap = ['image/jpeg' => 'jpg','image/png' => 'png','image/gif' => 'gif','image/webp' => 'webp'];
        $ext = $extMap[$image['mime_type']] ?? 'bin';
        if (file_exists($fsDir . "/$hash.$ext")) { $this->redirect($dir . "/$hash.$ext"); return; }
        http_response_code(404); echo '图片文件缺失';
    }

    /**
     * 删除图片（管理员）
     */
    public function delete($hash)
    {
        $user = $this->auth->authenticate();
        
        if ($user['role'] !== 'admin') {
            $this->json(['status' => 'error', 'message' => '禁止访问'], 403);
        }

        $image = $this->imageModel->findByHash($hash);
        if (!$image) {
            $this->json(['status' => 'error', 'message' => '未找到'], 404);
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

        $this->json(['status' => 'success', 'message' => '已删除']);
    }

    /**
     * 短链直链：GET /i/{hash}
     * 直接输出图片文件或 302 跳转
     */
    public function showByHash(string $hash): void
    {
        $image = $this->imageModel->findByHash($hash);
        if (!$image || ($image['deleted_at'] ?? null)) {
            http_response_code(404);
            echo '图片未找到';
            return;
        }

        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        if (!$user) {
            http_response_code(404);
            echo '图片未找到';
            return;
        }

        $this->setSecureMode($user);
        $username = $user['username'];
        $type = $image['type'];

        // URL 重定向类型
        if (($image['mime_type'] ?? '') === 'application/x-url-redirect') {
            $url = trim((string)($image['description'] ?? ''));
            if ($url !== '') {
                $this->secureExternalRedirect($url);
                return;
            }
        }

        $this->serveImageResponse($username, $type, $image);
    }

    /**
     * 短链元信息：GET /i/{hash}/info
     * 返回图片元信息 JSON
     */
    public function showByHashInfo(string $hash): void
    {
        $image = $this->imageModel->findByHash($hash);
        if (!$image || ($image['deleted_at'] ?? null)) {
            $this->json(['status' => 'error', 'message' => '图片未找到'], 404);
            return;
        }

        $userModel = new User();
        $user = $userModel->findById($image['user_id']);

        $this->json([
            'status' => 'success',
            'data' => [
                'hash' => $image['hash'],
                'type' => $image['type'],
                'mime_type' => $image['mime_type'],
                'size' => (int)$image['size'],
                'username' => $user ? $user['username'] : null,
                'created_at' => $image['created_at'] ?? null,
                'url' => '/i/' . $image['hash'],
            ]
        ]);
    }
}
