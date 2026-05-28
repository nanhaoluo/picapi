<?php

// Disable error display in production
@ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Router;
use App\Core\Logger;

// 初始化日志目录
Logger::init();
if (extension_loaded('imagick') && class_exists('\\Imagick')) {
    try {
        if (defined('\Imagick::RESOURCETYPE_MEMORY')) {
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 64 * 1024 * 1024);
        }
        if (defined('\Imagick::RESOURCETYPE_MAP')) {
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 64 * 1024 * 1024);
        }
    } catch (\Throwable $e) { Logger::error('设置 Imagick 资源限制失败: ' . $e->getMessage()); }
}

set_error_handler(function ($severity, $message, $file, $line) {
    $levels = [
        E_ERROR => 'E_ERROR', E_WARNING => 'E_WARNING', E_PARSE => 'E_PARSE', E_NOTICE => 'E_NOTICE',
        E_CORE_ERROR => 'E_CORE_ERROR', E_CORE_WARNING => 'E_CORE_WARNING', E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        E_COMPILE_WARNING => 'E_COMPILE_WARNING', E_USER_ERROR => 'E_USER_ERROR', E_USER_WARNING => 'E_USER_WARNING',
        E_USER_NOTICE => 'E_USER_NOTICE', E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        E_DEPRECATED => 'E_DEPRECATED', E_USER_DEPRECATED => 'E_USER_DEPRECATED'
    ];
    $lvl = $levels[$severity] ?? (string) $severity;
    Logger::error("$lvl $message at $file:$line");
    return false;
});

set_exception_handler(function ($e) {
    $msg = $e->getMessage();
    $file = $e->getFile();
    $line = $e->getLine();
    Logger::error("Uncaught Exception: $msg at $file:$line\n" . $e->getTraceAsString());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => '服务器异常']);
});

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        Logger::error("Fatal {$err['type']} {$err['message']} at {$err['file']}:{$err['line']}");
    }
});

// 应用安全头部（必须在任何输出之前）
\App\Core\SecurityMiddleware::applySecurityHeaders();

// 强制 HTTPS（生产环境）
if (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on') {
	// 允许本地开发环境跳过 HTTPS 检查
	$isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
	if (!$isLocal && !str_starts_with($_SERVER['HTTP_HOST'] ?? '', 'localhost')) {
		$redirectUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['REQUEST_URI'] ?? '/');
		header("Location: $redirectUrl", true, 301);
		exit;
	}
}

// 防火墙检查
$firewall = \App\Core\Firewall::getInstance();
$firewallCheck = $firewall->check();
if (!$firewallCheck['allowed']) {
    http_response_code($firewallCheck['code'] ?? 403);
    header('Content-Type: application/json');
    echo json_encode(['error' => $firewallCheck['reason']]);
    exit;
}

// RateLimiter 已由 Firewall 统一处理，不再重复检查
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// 初始化依赖注入容器
$container = new \App\Core\Container();

// 注册基础服务
// 这里可以注册更多服务，如 Database, Logger 等，以便在控制器中注入
// 目前主要用于自动注入 Controller 的依赖（如 Model）

$router = new Router($container);

// 首页路由
$router->get('/', ['App\Controllers\HomeController', 'index']);

// API 路由
$router->post('/api/upload', ['App\Controllers\ImageController', 'upload']);
$router->delete('/api/delete/{hash}', ['App\Controllers\ImageController', 'delete']);
$router->get('/api/gallery', ['App\Controllers\ImageController', 'gallery']);
$router->get('/api/galleries', ['App\Controllers\ImageController', 'listGalleries']);
$router->get('/api/images/{id}/versions', ['App\Controllers\ImageController', 'imageVersions']);

// Auth & API Keys
$router->get('/login', ['App\Controllers\UserDashboardController', 'login']);
$router->post('/login', ['App\Controllers\UserDashboardController', 'doLogin']);
$router->get('/logout', ['App\Controllers\UserDashboardController', 'logout']);
$router->get('/register', ['App\Controllers\UserDashboardController', 'register']);
$router->post('/register', ['App\Controllers\UserDashboardController', 'doRegister']);
$router->get('/dashboard', ['App\Controllers\UserDashboardController', 'index']);

// User profile page
$router->get('/u/{username}', ['App\Controllers\UserDashboardController', 'userProfile']);
$router->get('/u/{username}/{slug}', ['App\Controllers\UserDashboardController', 'categoryRandom']);
$router->get('/u/{username}/{slug}/list', ['App\Controllers\UserDashboardController', 'categoryList']);

// User API Routes
$router->get('/api/user/keys', ['App\Controllers\UserApiController', 'getKeys']);
$router->post('/api/user/keys', ['App\Controllers\UserApiController', 'createKey']);
$router->delete('/api/user/keys/{id}', ['App\Controllers\UserApiController', 'revokeKey']);
$router->get('/api/user/images', ['App\Controllers\UserApiController', 'getImages']);
$router->post('/api/user/images', ['App\Controllers\UserApiController', 'uploadImage']);
$router->delete('/api/user/images/{hash}', ['App\Controllers\UserApiController', 'deleteImage']);
$router->get('/api/user/categories', ['App\Controllers\UserApiController', 'getCategories']);
$router->post('/api/user/categories', ['App\Controllers\UserApiController', 'createCategory']);
$router->post('/api/user/categories/{id}', ['App\Controllers\UserApiController', 'updateCategory']);
$router->delete('/api/user/categories/{id}', ['App\Controllers\UserApiController', 'deleteCategory']);
$router->post('/api/user/categories/{id}/toggle', ['App\Controllers\UserApiController', 'toggleCategory']);
$router->post('/api/user/categories/sort', ['App\Controllers\UserApiController', 'sortCategories']);
$router->post('/api/user/images/{id}/move', ['App\Controllers\UserApiController', 'moveImage']);
$router->post('/api/user/password', ['App\Controllers\UserApiController', 'changePassword']);
$router->post('/api/user/account/delete', ['App\Controllers\UserApiController', 'deleteAccount']);

// Auth & API Keys
$router->post('/auth/api-keys', ['App\Controllers\AuthController', 'createApiKey']);
$router->get('/auth/api-keys', ['App\Controllers\AuthController', 'listApiKeys']);
$router->delete('/auth/api-keys/{id}', ['App\Controllers\AuthController', 'revokeApiKey']);

// 管理后台路由（登录/登出已统一到 /login /logout）
$router->get('/imgadmin', ['App\Controllers\AdminController', 'index']);
$router->get('/imgadmin/login', function() { header('Location: /login', true, 302); exit; });
$router->get('/imgadmin/logout', function() { header('Location: /logout', true, 302); exit; });
$router->post('/imgadmin/password', ['App\Controllers\AdminController', 'changePassword']);

// 管理后台 API 路由
$router->get('/api/admin/users', ['App\Controllers\Admin\UserController', 'getUsers']);
$router->post('/api/admin/users/create', ['App\Controllers\Admin\UserController', 'createUser']);
$router->post('/api/admin/users/update', ['App\Controllers\Admin\UserController', 'updateUser']);
$router->post('/api/admin/users/delete', ['App\Controllers\Admin\UserController', 'deleteUser']);
$router->post('/api/admin/users/impersonate', ['App\Controllers\Admin\UserController', 'impersonateUser']);
$router->post('/api/admin/users/stop-impersonate', ['App\Controllers\Admin\UserController', 'stopImpersonate']);
$router->post('/api/admin/users/bulk-update', ['App\Controllers\Admin\UserController', 'bulkUpdateUsers']);
$router->post('/api/admin/users/status', ['App\Controllers\Admin\UserController', 'updateUserStatus']);
$router->get('/api/admin/users/cleanup-deleted/preview', ['App\Controllers\Admin\UserController', 'previewCleanupDeletedUsers']);
$router->post('/api/admin/users/cleanup-deleted', ['App\Controllers\Admin\UserController', 'cleanupDeletedUsers']);
$router->post('/api/admin/users/reset-password', ['App\Controllers\Admin\UserController', 'resetPassword']);
$router->post('/api/admin/users/adaptive', ['App\Controllers\Admin\UserController', 'updateAdaptive']);
$router->post('/api/admin/users/secure-mode', ['App\Controllers\Admin\UserController', 'updateSecureMode']);
$router->post('/api/admin/users/toggle-account', ['App\Controllers\Admin\UserController', 'toggleAccountMode']);
$router->post('/api/admin/users/show-in-home', ['App\Controllers\Admin\UserController', 'updateShowInHome']);
$router->post('/api/admin/users/batch', ['App\Controllers\Admin\UserController', 'bulkUpdateUsers']);

$router->get('/api/admin/images', ['App\Controllers\Admin\ImageController', 'getImagesList']);
$router->post('/api/admin/images/upload', ['App\Controllers\Admin\ImageController', 'uploadImage']);
$router->post('/api/admin/images/move', ['App\Controllers\Admin\ImageController', 'moveImage']);
$router->post('/api/admin/images/delete', ['App\Controllers\Admin\ImageController', 'softDeleteImage']);
$router->post('/api/admin/images/restore', ['App\Controllers\Admin\ImageController', 'restoreImage']);
$router->post('/api/admin/images/destroy', ['App\Controllers\Admin\ImageController', 'deleteImagePermanent']);
$router->post('/api/admin/trash/clear', ['App\Controllers\Admin\ImageController', 'clearTrash']);
$router->post('/api/admin/images/regenerate-thumb', ['App\Controllers\Admin\ImageController', 'refreshImageCache']);
$router->post('/api/admin/thumbs/enqueue', ['App\Controllers\Admin\ImageController', 'enqueueThumb']);
$router->get('/api/admin/thumbs/status', ['App\Controllers\Admin\ImageController', 'thumbStatus']);
$router->post('/api/admin/thumbs/tick', ['App\Controllers\Admin\ImageController', 'processThumbQueue']);
$router->get('/api/admin/stats', ['App\Controllers\Admin\StatsController', 'getStats']);
$router->get('/api/admin/health', ['App\Controllers\Admin\StatsController', 'healthCheck']);
$router->get('/api/admin/queue/tasks', ['App\Controllers\Admin\QueueController', 'getTasks']);
$router->post('/api/admin/uploads/scan', ['App\Controllers\Admin\ImageController', 'scanUploads']);
$router->post('/api/admin/images/refresh', ['App\Controllers\Admin\ImageController', 'refreshImages']);
$router->post('/api/admin/images/enhance', ['App\Controllers\Admin\ImageController', 'enhanceImage']);
$router->post('/api/admin/images/replace', ['App\Controllers\Admin\ImageController', 'replaceImage']);
$router->post('/api/admin/images/update-size', ['App\Controllers\Admin\ImageController', 'updateImageSize']);
$router->post('/api/admin/images/lowres/allow', ['App\Controllers\Admin\ImageController', 'allowLowRes']);
$router->post('/api/admin/images/lowres/disallow', ['App\Controllers\Admin\ImageController', 'disallowLowRes']);
$router->get('/api/admin/uploads/invalids', ['App\Controllers\Admin\ImageController', 'listInvalids']);
$router->post('/api/admin/uploads/invalids/delete', ['App\Controllers\Admin\ImageController', 'deleteInvalids']);
$router->post('/api/admin/uploads/invalids/archive', ['App\Controllers\Admin\ImageController', 'archiveInvalids']);
$router->get('/api/admin/download-progress', ['App\Controllers\Admin\ImageController', 'getDownloadProgress']);
$router->post('/api/admin/uploads/init', ['App\Controllers\Admin\ImageController', 'initResumableUpload']);
$router->post('/api/admin/uploads/chunk', ['App\Controllers\Admin\ImageController', 'uploadChunk']);
$router->post('/api/admin/uploads/complete', ['App\Controllers\Admin\ImageController', 'completeUpload']);
$router->get('/api/admin/uploads/status', ['App\Controllers\Admin\ImageController', 'getUploadStatus']);
$router->get('/api/admin/images/download/{hash}', ['App\Controllers\Admin\ImageController', 'downloadImage']);
$router->post('/api/admin/compression/scan', ['App\Controllers\Admin\ImageController', 'scanOversizedImages']);
$router->post('/api/admin/compression/process', ['App\Controllers\Admin\ImageController', 'processCompressionQueue']);
$router->get('/api/admin/compression/status', ['App\Controllers\Admin\ImageController', 'getCompressionQueueStatus']);

// 防火墙管理 API
$router->get('/api/admin/firewall/stats', ['App\Controllers\Admin\FirewallController', 'getStats']);
$router->get('/api/admin/firewall/banned', ['App\Controllers\Admin\FirewallController', 'getBannedIPs']);
$router->post('/api/admin/firewall/ban', ['App\Controllers\Admin\FirewallController', 'banIP']);
$router->post('/api/admin/firewall/unban', ['App\Controllers\Admin\FirewallController', 'unbanIP']);
$router->get('/api/admin/firewall/config', ['App\Controllers\Admin\FirewallController', 'getFirewallConfig']);
$router->post('/api/admin/firewall/config', ['App\Controllers\Admin\FirewallController', 'updateFirewallConfig']);
$router->post('/api/admin/firewall/config/reset', ['App\Controllers\Admin\FirewallController', 'resetFirewallConfig']);
$router->get('/api/admin/firewall/config/export', ['App\Controllers\Admin\FirewallController', 'exportFirewallConfig']);
$router->post('/api/admin/firewall/config/import', ['App\Controllers\Admin\FirewallController', 'importFirewallConfig']);

// Crypto API (RSA handshake + AES session key exchange)
$router->post('/api/admin/crypto/handshake', ['App\Controllers\CryptoController', 'handshake']);
$router->post('/api/admin/crypto/session', ['App\Controllers\CryptoController', 'session']);

// 批量API（减少HTTP请求）
$router->post('/api/admin/access-control/batch', ['App\Controllers\Admin\FirewallController', 'getAccessControlBatch']);

// 管理后台高危操作控制
$router->post('/api/admin/access-control/delete-admin', ['App\Controllers\AccessControlController', 'deleteAdmin']);
$router->post('/api/admin/access-control/reset-admin-password', ['App\Controllers\AccessControlController', 'resetAdminPassword']);

// 安全令牌 API
$router->post('/api/admin/security/token', ['App\Controllers\Admin\FirewallController', 'generateSecurityToken']);
$router->post('/api/admin/security/token/renew', ['App\Controllers\Admin\FirewallController', 'renewSecurityToken']);
$router->post('/api/admin/security/token/verify', ['App\Controllers\Admin\FirewallController', 'verifySecurityToken']);
$router->post('/api/admin/security/token/revoke', ['App\Controllers\Admin\FirewallController', 'revokeSecurityToken']);
$router->post('/api/admin/security/violation', ['App\Controllers\Admin\FirewallController', 'reportSecurityViolation']);
$router->get('/api/admin/security/violation', ['App\Controllers\Admin\FirewallController', 'reportSecurityViolation']);

// 分类管理
$router->get('/api/admin/categories', ['App\Controllers\Admin\CategoryController', 'getCategories']);
$router->post('/api/admin/categories', ['App\Controllers\Admin\CategoryController', 'createCategory']);
$router->post('/api/admin/categories/update', ['App\Controllers\Admin\CategoryController', 'updateCategory']);
$router->post('/api/admin/categories/delete', ['App\Controllers\Admin\CategoryController', 'deleteCategory']);
$router->post('/api/admin/categories/sort', ['App\Controllers\Admin\CategoryController', 'updateCategorySort']);

// 迁移管理
$router->get('/api/admin/migration/status', ['App\Controllers\Admin\MigrationController', 'getMigrationStatus']);
$router->post('/api/admin/migration/run', ['App\Controllers\Admin\MigrationController', 'runMigrations']);
$router->post('/api/admin/migration/rollback', ['App\Controllers\Admin\MigrationController', 'rollbackMigration']);

// 统计与访问日志
$router->get('/api/admin/access-stats', ['App\Controllers\Admin\StatsController', 'getAccessStats']);
$router->get('/api/admin/access-logs', ['App\Controllers\Admin\StatsController', 'getAccessLogs']);
$router->post('/api/admin/access-logs/cleanup', ['App\Controllers\Admin\StatsController', 'cleanupAccessLogs']);
$router->post('/api/admin/security/operation-token', ['App\Controllers\Admin\StatsController', 'generateOperationToken']);

// 站点配置与负载均衡
$router->get('/api/admin/site-config', ['App\Controllers\Admin\ConfigController', 'getSiteConfig']);
$router->post('/api/admin/site-config', ['App\Controllers\Admin\ConfigController', 'updateSiteConfig']);
$router->get('/api/admin/load-balancer', ['App\Controllers\Admin\ConfigController', 'getLoadBalancerStatus']);
$router->post('/api/admin/load-balancer', ['App\Controllers\Admin\ConfigController', 'updateLoadBalancerConfig']);
$router->post('/api/admin/load-balancer/refresh', ['App\Controllers\Admin\ConfigController', 'refreshLoadBalancerHealth']);

// 令牌清理
$router->get('/api/admin/cleanup-stats', ['App\Controllers\Admin\StatsController', 'getCleanupStats']);
$router->post('/api/admin/cleanup/trigger', ['App\Controllers\Admin\StatsController', 'triggerCleanup']);

// 管理后台预览（不参与速率限制，不记录访问日志）
$router->get('/imgadmin/preview/{username}/{type}', ['App\\Controllers\\ImageController', 'previewRandom']);

// 首页内部预览通道（HMAC 签名验证，不记录访问日志）
$router->get('/api/internal/preview/{username}', ['App\\Controllers\\ImageController', 'internalPreview']);

// Prevent log spam for temp directory (e.g. thumbnails not generated yet)
$router->get('/temp/{filename}', function($filename) {
    http_response_code(404);
    echo 'File not found';
});

// 单图短链路由
$router->get('/i/{hash}', ['App\\Controllers\\ImageController', 'showByHash']);
$router->get('/i/{hash}/info', ['App\\Controllers\\ImageController', 'showByHashInfo']);

// 一次性安全令牌图片路由
$router->get('/imgs/{token}', ['App\\Controllers\\ImageController', 'serveByToken']);

// 负载均衡节点间 token 生成 API（CDN 节点接收主节点请求）
$router->post('/api/lb/token', ['App\\Controllers\\ImageController', 'generateLbToken']);

// 随机图片路由（必须放在最后，作为通配符）
$router->get('/favicon.ico', function() {
    http_response_code(204);
});

$router->get('/images/{alias}/{filename}', ['App\\Controllers\\ImageController', 'serveAlias']);
$router->get('/{username}', ['App\\Controllers\\ImageController', 'adaptive']);
$router->get('/{username}/{type}', ['App\Controllers\ImageController', 'random']);
$router->get('/{username}/{type}/{filename}', ['App\\Controllers\\ImageController', 'serveByFilename']);

$router->dispatch();
