<?php
/**
 * PicAPI 管理后台 - 版本路由
 * 
 * 路由规则：
 * - /imgadmin?v1 → V1版本 (dashboard_v1.php)
 * - /imgadmin → V2版本 (dashboard_v2.php) [默认]
 */

if (isset($_GET['v1'])) {
	require __DIR__ . '/dashboard_v1.php';
} else {
	require __DIR__ . '/dashboard_v2.php';
}
