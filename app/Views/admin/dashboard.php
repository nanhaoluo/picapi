<?php
/**
 * PicAPI 管理后台 - 版本路由
 * 
 * 路由规则：
 * - /imgadmin → V1版本 (dashboard_v1.php) [当前默认]
 */

if (isset($_GET['v2'])) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/dashboard_v1.php';
