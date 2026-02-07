<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\SecurityMiddleware;
use App\Config\Security;
use App\Core\Logger;

/**
 * 安全增强的管理API控制器示例
 * 展示如何使用SecurityMiddleware
 */
class SecureAdminApiController extends Controller
{
    public function __construct()
    {
        // 启动会话
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        
        // 应用安全HTTP头部
        SecurityMiddleware::applySecurityHeaders();
        
        // 验证会话
        if (!SecurityMiddleware::validateSession()) {
            Logger::warning('会话验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => '会话已过期，请重新登录'], 401);
            exit;
        }
        
        // 验证CSRF令牌（非GET请求）
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            if (!SecurityMiddleware::validateCsrfToken()) {
                Logger::warning('CSRF验证失败: ' . SecurityMiddleware::getClientIp());
                $this->json(['error' => 'CSRF验证失败'], 403);
                exit;
            }
        }
        
        // 检查速率限制
        $ip = SecurityMiddleware::getClientIp();
        $endpoint = $_SERVER['REQUEST_URI'] ?? '';
        
        if (!SecurityMiddleware::checkRateLimit("api_{$ip}_{$endpoint}", Security::RATE_LIMIT_PER_MINUTE)) {
            Logger::warning("速率限制触发: $ip - $endpoint");
            $this->json(['error' => '请求过于频繁，请稍后再试'], 429);
            exit;
        }
        
        // 清理输入数据
        $_GET = SecurityMiddleware::sanitizeInput($_GET);
        $_POST = SecurityMiddleware::sanitizeInput($_POST);
        
        Logger::info("API请求: $endpoint - IP: $ip");
    }
    
    /**
     * 示例：安全的文件上传
     */
    public function secureUpload()
    {
        try {
            // 额外的上传速率限制
            $ip = SecurityMiddleware::getClientIp();
            if (!SecurityMiddleware::checkRateLimit("upload_$ip", Security::UPLOAD_RATE_LIMIT)) {
                $this->json(['error' => '上传过于频繁'], 429);
                return;
            }
            
            // 验证文件
            if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $this->json(['error' => '文件上传失败'], 400);
                return;
            }
            
            $file = $_FILES['file'];
            
            // 验证文件大小
            if (!Security::validateFileSize($file['size'])) {
                $this->json(['error' => '文件大小超过限制'], 400);
                return;
            }
            
            // 验证文件扩展名
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!Security::validateExtension($ext)) {
                $this->json(['error' => '不支持的文件类型'], 400);
                return;
            }
            
            // 清理文件名
            $safeFilename = Security::sanitizeFilename($file['name']);
            
            // 验证MIME类型（使用魔数检测）
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            
            if (!Security::validateMimeType($mime)) {
                $this->json(['error' => '不支持的文件类型'], 400);
                return;
            }
            
            // 生成安全的文件名
            $hash = hash_file('sha256', $file['tmp_name']);
            $newFilename = $hash . '.' . $ext;
            
            // 验证目标路径
            $uploadDir = __DIR__ . '/../../public/uploads';
            $targetPath = $uploadDir . '/' . $newFilename;
            
            if (!Security::validatePath($targetPath)) {
                Logger::error('路径验证失败: ' . $targetPath);
                $this->json(['error' => '无效的文件路径'], 400);
                return;
            }
            
            // 移动文件
            if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
                $this->json(['error' => '文件保存失败'], 500);
                return;
            }
            
            Logger::info("文件上传成功: $newFilename - IP: $ip");
            
            $this->json([
                'success' => true,
                'filename' => $newFilename,
                'hash' => $hash
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('上传失败: ' . $e->getMessage());
            $this->json(['error' => '上传失败'], 500);
        }
    }
    
    /**
     * 示例：安全的数据查询
     */
    public function secureQuery()
    {
        try {
            // 获取并验证参数
            $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1;
            $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 20;
            
            // 限制每页数量
            $limit = min($limit, 100);
            
            // 执行查询...
            
            $this->json([
                'success' => true,
                'data' => [],
                'page' => $page,
                'limit' => $limit
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('查询失败: ' . $e->getMessage());
            $this->json(['error' => '查询失败'], 500);
        }
    }
}
