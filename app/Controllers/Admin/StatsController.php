<?php

namespace App\Controllers\Admin;

use App\Core\Logger;
use App\Core\DatabaseErrorHandler;
use App\Models\User;
use App\Models\Image;
use App\Services\QueueInspector;

class StatsController extends BaseController
{
    public function getStats()
    {
        $userModel = new User();
        $imageModel = new Image();
        
        $stats = [];
        
        if (!User::isSessionAdmin()) {
            $userStats = $userModel->getStorageStats(User::sessionUserId());
            $stats['count'] = (int)($userStats['count'] ?? 0);
            $stats['size'] = (int)($userStats['size'] ?? 0);
            $stats['trash_count'] = (int)$imageModel->countTrash($_SESSION['user_id']);
            $stats['temp_size_bytes'] = 0;
            $stats['temp_count'] = 0;
            $stats['cache_size_bytes'] = 0;
            $stats['cache_count'] = 0;
            $stats['queue'] = null;
        } else {
            $globalStats = $userModel->getStorageStats();
            $stats['count'] = (int)($globalStats['count'] ?? 0);
            $stats['size'] = (int)($globalStats['size'] ?? 0);
            $stats['trash_count'] = (int)$imageModel->countTrash();
            
            $users = $userModel->getAll(1000, 0);
            $groupedImageStats = $imageModel->getStorageStatsGroupedByUser();
            $userStatsList = [];
            foreach ($users as $user) {
                if (User::isAdmin($user)) continue;
                $userId = (int)$user['id'];
                $s = $groupedImageStats[$userId] ?? ['count' => 0, 'size' => 0];
                $userStatsList[] = [
                    'username' => $user['username'],
                    'count' => (int)($s['count'] ?? 0),
                    'size' => (int)($s['size'] ?? 0)
                ];
            }
            $stats['user_stats'] = $userStatsList;

            $cacheStats = $this->getCacheStats();
            $stats['temp_size_bytes'] = $cacheStats['size'];
            $stats['temp_count'] = $cacheStats['count'];
            $stats['cache_size_bytes'] = $cacheStats['size'];
            $stats['cache_count'] = $cacheStats['count'];
            $stats['cache_paths'] = $cacheStats['paths'];

            $stats['queue'] = (new QueueInspector())->getStats();
        }
        
        return $this->json($stats);
    }

    private function getCacheStats(): array
    {
        $paths = [
            'preview' => dirname(__DIR__, 3) . '/public/temp',
            'runtime' => dirname(__DIR__, 3) . '/storage/cache',
        ];

        $total = ['count' => 0, 'size' => 0, 'paths' => []];
        foreach ($paths as $name => $path) {
            $pathStats = $this->scanCachePath($path);
            $total['count'] += $pathStats['count'];
            $total['size'] += $pathStats['size'];
            $total['paths'][$name] = $pathStats;
        }

        return $total;
    }

    private function scanCachePath(string $path): array
    {
        $stats = ['count' => 0, 'size' => 0];
        if (!is_dir($path)) {
            return $stats;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $name = $file->getFilename();
                if ($name === '' || $name[0] === '.') {
                    continue;
                }

                $stats['count']++;
                $stats['size'] += (int)$file->getSize();
            }
        } catch (\Throwable $e) {
            Logger::warning('缓存统计失败: ' . $path . ', ' . $e->getMessage());
        }

        return $stats;
    }

    public function healthCheck(): void
    {
        try {
            $checker = new \App\Services\HealthChecker();
            $report = $checker->runAll();
            $this->json($report);
        } catch (\Throwable $e) {
            Logger::error('健康检查失败: ' . $e->getMessage());
            $this->json([
                'status' => 'critical',
                'error' => 'Health check failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getAccessStats(): void
    {
        $period = $_GET['period'] ?? 'today';
        $validPeriods = ['today', 'yesterday', 'week', 'month', 'all'];
        if (!in_array($period, $validPeriods, true)) {
            $period = 'today';
        }

        $userId = null;
        if (!User::isSessionAdmin()) {
            $userId = User::sessionUserId();
        } elseif (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
            $userId = (int)$_GET['user_id'];
        }

        try {
            $log = new \App\Models\ApiAccessLog();
            $summary = $log->getSummary($userId, $period);
            $byEndpoint = $log->getByEndpoint($userId, $period);
            $trend = $log->getDailyTrend($userId);
            $topIPs = $log->getTopIPs($userId, $period);
            $topBrowsers = $log->getTopBrowsers($userId, $period);
            $deviceStats = $log->getDeviceStats($userId, $period);
            $topReferers = $log->getTopReferers($userId, $period);

            $this->json([
                'summary' => $summary,
                'by_endpoint' => $byEndpoint,
                'trend' => $trend,
                'top_ips' => $topIPs,
                'top_browsers' => $topBrowsers,
                'device_stats' => $deviceStats,
                'top_referers' => $topReferers,
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取访问统计', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function getAccessLogs(): void
    {
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 50;
        $offset = ($page - 1) * $limit;
        $period = $_GET['period'] ?? 'today';

        $validPeriods = ['today', 'yesterday', 'week', 'month', 'all'];
        if (!in_array($period, $validPeriods, true)) {
            $period = 'today';
        }

        $userId = null;
        if (!User::isSessionAdmin()) {
            $userId = User::sessionUserId();
        } elseif (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
            $userId = (int)$_GET['user_id'];
        }

        try {
            $log = new \App\Models\ApiAccessLog();
            $logs = $log->getList($limit, $offset, $userId, $period);
            $total = $log->countList($userId, $period);

            $this->json([
                'logs' => $logs,
                'total' => $total,
                'page' => $page,
                'pages' => $total > 0 ? (int)ceil($total / $limit) : 0,
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取访问日志', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function cleanupAccessLogs(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $days = isset($data['days']) ? max(1, (int)$data['days']) : 30;

        try {
            $log = new \App\Models\ApiAccessLog();
            $deleted = $log->cleanup($days);
            $this->json(['success' => true, 'deleted' => $deleted]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '清理访问日志', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function generateOperationToken(): void
    {
        try {
            if (!User::isSessionAdmin()) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }

            if (!$this->requireSecurityToken(true, null, false)) {
                return;
            }

            $data = json_decode(\App\Core\Request::getRawBody(), true);
            $operation = $data['operation'] ?? '';
            if (empty($operation)) {
                $this->json(['error' => '缺少操作类型'], 400);
                return;
            }

            $userId = (int)$_SESSION['user_id'];
            $service = \App\Services\OperationToken::getInstance();
            $result = $service->generate($userId, $operation);

            if ($result['success']) {
                $this->json([
                    'success' => true,
                    'token_id' => $result['token_id'],
                    'public_key' => $result['public_key'],
                    'expires_at' => $result['expires_at'],
                ]);
            } else {
                $this->json(['error' => $result['error'] ?? '令牌生成失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error('生成操作令牌失败: ' . $e->getMessage());
            $this->json(['error' => '操作令牌生成失败'], 500);
        }
    }

    public function getCleanupStats()
    {
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $cleanupService = \App\Services\TokenCleanupService::getInstance();
        $stats = $cleanupService->getCleanupStats();
        
        return $this->json([
            'success' => true,
            'stats' => $stats
        ]);
    }

    public function triggerCleanup()
    {
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $cleanupService = \App\Services\TokenCleanupService::getInstance();
        $result = $cleanupService->forceCleanup();
        
        return $this->json($result);
    }
}
