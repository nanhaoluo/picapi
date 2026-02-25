<?php
/**
 * PicAPI 管理后台 V2 - Flutter Design Language
 * 
 * Features:
 * - Flutter/Material Design 3 Nav Rail
 * - Dark/Light theme toggle
 * - Canvas particle background
 * - CSP nonce injection
 * - Double-layer encryption
 * - Security hardening
 * - Idle session timeout
 * 
 */

use App\Core\SecurityMiddleware;

// Generate CSRF token
$csrf_token = '';
if (class_exists('App\Core\SecurityMiddleware')) {
	$csrf_token = SecurityMiddleware::generateCsrfToken();
} elseif (!empty($_SESSION['csrf_token'])) {
	$csrf_token = $_SESSION['csrf_token'];
} else {
	$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	$csrf_token = $_SESSION['csrf_token'];
}

// Generate CSP nonce
$csp_nonce = \App\Core\SecurityMiddleware::getCspNonce();
\App\Core\SecurityMiddleware::applySecurityHeaders();

$current_user_id = $_SESSION['user_id'] ?? 0;
$current_username = $_SESSION['username'] ?? '';
$force_reset = $_SESSION['force_reset'] ?? false;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>PicAPI 管理后台</title>
	<link rel="icon" href="/favicon.svg" type="image/svg+xml">
	<link rel="stylesheet" href="/assets/css/admin/styles.css">
</head>
<body>
	<!-- Particle Canvas Background -->
	<canvas id="particle-canvas" style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:0;pointer-events:none;"></canvas>

	<!-- Toast Container -->
	<div class="toast-container" id="toastContainer"></div>

	<!-- Idle Warning Overlay -->
	<div id="idle-warning" class="idle-warning-overlay" style="display:none;"></div>

	<!-- Nav Rail Sidebar -->
	<div class="sidebar" id="sidebar">
		<div class="logo">
			<svg class="logo-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
				<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>
			</svg>
			<span>PicAPI</span>
		</div>

		<nav class="nav-rail">
			<div class="nav-item active" data-view="dashboard">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<rect x="3" y="3" width="7" height="7"></rect>
						<rect x="14" y="3" width="7" height="7"></rect>
						<rect x="14" y="14" width="7" height="7"></rect>
						<rect x="3" y="14" width="7" height="7"></rect>
					</svg>
				</div>
				<span class="nav-label">仪表盘</span>
			</div>

			<div class="nav-item" data-view="users">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
					</svg>
				</div>
				<span class="nav-label">分类管理</span>
			</div>

			<div class="nav-item" data-view="images">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
						<circle cx="8.5" cy="8.5" r="1.5"></circle>
						<polyline points="21 15 16 10 5 21"></polyline>
					</svg>
				</div>
				<span class="nav-label">图片管理</span>
			</div>

			<div class="nav-item" data-view="stats">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<line x1="18" y1="20" x2="18" y2="10"></line>
						<line x1="12" y1="20" x2="12" y2="4"></line>
						<line x1="6" y1="20" x2="6" y2="14"></line>
					</svg>
				</div>
				<span class="nav-label">访问统计</span>
			</div>

			<div class="nav-item" data-view="access-control">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
					</svg>
				</div>
				<span class="nav-label">访问控制</span>
			</div>
	
			<div class="nav-item" data-view="quota">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
						<line x1="1" y1="10" x2="23" y2="10"></line>
					</svg>
				</div>
				<span class="nav-label">套餐卡密</span>
			</div>
		</nav>

		<div class="sidebar-footer">
			<button class="btn btn-text" id="theme-toggle-btn" title="切换主题">深色模式</button>
			<button class="btn btn-text" id="power-save-btn">省资源：关</button>
			<div class="nav-item" id="logout-btn" style="color: var(--danger-color);">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
						<polyline points="16 17 21 12 16 7"></polyline>
						<line x1="21" y1="12" x2="9" y2="12"></line>
					</svg>
				</div>
				<span class="nav-label">退出登录</span>
			</div>
		</div>
	</div>

	<!-- Mobile Sidebar Overlay -->
	<div class="sidebar-overlay" id="sidebar-overlay"></div>

	<!-- Main Content -->
	<div class="main-content">

		<!-- Global Header -->
		<div class="view-header" id="global-header">
			<button class="btn menu-toggle" id="sidebar-toggle-btn">
				<span class="hamburger"><span></span><span></span><span></span></span>
			</button>
			<h2 id="global-header-title">PicAPI</h2>
			
			<!-- Actions: Dashboard -->
			<div class="view-header-actions" id="header-actions-dashboard" style="display:none">
				<button class="btn" id="refresh-stats-btn">刷新统计</button>
			</div>

			<!-- Actions: Users -->
			<div class="view-header-actions" id="header-actions-users" style="display:none">
				<button class="btn btn-primary" id="new-category-btn">新增分类</button>
			</div>

			<!-- Actions: Images -->
			<div class="view-header-actions header-actions" id="header-actions-images" style="display:none">
				<button class="btn btn-primary" id="upload-modal-btn">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
					上传
				</button>
				<div class="header-actions-group">
					<select id="image-user-filter" class="md-select">
						<option value="">选择分类</option>
					</select>
					<select id="image-type-filter" class="md-select">
						<option value="all">所有类型</option>
						<option value="pc">PC 端</option>
						<option value="mobile">移动端</option>
					</select>
					<select id="image-page-size" class="md-select">
						<option value="20">每页 20</option>
						<option value="50">每页 50</option>
						<option value="100">每页 100</option>
					</select>
					<button class="btn" id="refresh-btn" title="刷新">刷新</button>
				</div>
				<div class="header-actions-group">
					<button class="btn" id="view-mode-btn" title="切换视图">网格</button>
					<button class="btn" id="trash-btn" title="回收站">回收站</button>
					<button class="btn" id="select-btn" title="多选">多选</button>
				</div>
				<div class="header-actions-group">
					<button class="btn btn-danger" id="delete-all-trash-btn" style="display:none;">清空回收站</button>
					<button class="btn btn-danger" id="delete-selected-btn" style="display:none;">删除选中</button>
				</div>
			</div>

			<!-- Actions: Access Control -->
			<div class="view-header-actions" id="header-actions-access-control" style="display:none;position:relative;">
				<span id="token-status-indicator" style="font-size:12px;color:var(--md-on-surface-variant);cursor:pointer;">
					令牌: 未获取
				</span>
				<div id="token-detail-panel" style="display:none;position:absolute;top:100%;right:0;margin-top:8px;background:var(--glass-bg);backdrop-filter:var(--glass-blur);border-radius:8px;box-shadow:0 4px 20px rgba(0,0,0,0.15);padding:12px;min-width:300px;max-width:95vw;width:380px;z-index:100;font-size:11px;user-select:none;border:var(--glass-border);">
					<div id="token-detail-ssl" style="margin-bottom:8px;display:none;">
						<div style="font-weight:600;margin-bottom:4px;color:var(--md-primary);">SSL 证书</div>
						<div id="token-detail-ssl-content" style="line-height:1.6;"></div>
					</div>
					<div style="margin-bottom:8px;">
						<div style="font-weight:600;margin-bottom:4px;color:var(--md-primary);">令牌信息</div>
						<div id="token-detail-info" style="line-height:1.6;"></div>
					</div>
					<div style="margin-bottom:8px;">
						<div style="font-weight:600;margin-bottom:4px;color:var(--md-primary);">客户端指纹</div>
						<div id="token-detail-fingerprint" style="line-height:1.6;"></div>
					</div>
					<div>
						<div style="font-weight:600;margin-bottom:4px;color:var(--md-primary);">加密详情</div>
						<div id="token-detail-crypto" style="line-height:1.6;"></div>
					</div>
				</div>
				<button class="btn btn-sm" id="ban-ip-btn">手动封禁</button>
				<button class="btn btn-sm btn-primary" id="add-admin-btn">新增管理员</button>
			</div>

			<!-- Actions: Access Stats -->
			<div class="view-header-actions" id="header-actions-stats" style="display:none">
				<select id="stats-period" class="md-select">
					<option value="today">今天</option>
					<option value="yesterday">昨天</option>
					<option value="week" selected>本周</option>
					<option value="month">本月</option>
					<option value="all">全部</option>
				</select>
				<select id="stats-category" class="md-select">
					<option value="">全部分类</option>
				</select>
				<button class="btn btn-sm btn-primary" id="refresh-access-stats-btn">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
					刷新
				</button>
				<button class="btn btn-sm btn-danger" id="cleanup-logs-btn">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
					清理
				</button>
			</div>

			<!-- Actions: Quota -->
			<div class="view-header-actions" id="header-actions-quota" style="display:none">
				<button class="btn btn-sm btn-primary" id="refresh-quota-btn">刷新</button>
			</div>
		</div>

		<!-- Dashboard View -->
		<div id="dashboard-view" class="view-section active">
			<!-- Statistics Cards Grid -->
			<div class="stats-grid" id="stats-grid">
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-primary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
						</div>
						<div class="stat-label">总图片数</div>
					</div>
					<div class="stat-value" id="stat-count" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-secondary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
						</div>
						<div class="stat-label">占用空间</div>
					</div>
					<div class="stat-value" id="stat-size">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-danger">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
						</div>
						<div class="stat-label">回收站</div>
					</div>
					<div class="stat-value" id="stat-trash" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-tertiary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><polyline points="13 2 13 9 20 9"/></svg>
						</div>
						<div class="stat-label">缓存数量</div>
					</div>
					<div class="stat-value" id="stat-temp-count" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-tertiary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
						</div>
						<div class="stat-label">缓存空间</div>
					</div>
					<div class="stat-value" id="stat-temp-size">-</div>
				</div>
				<div class="glass-card stat-card stat-card-clickable" id="queue-stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-primary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
						</div>
						<div class="stat-label">任务队列</div>
					</div>
					<div class="stat-value" id="stat-queue" data-target="0">-</div>
				</div>
			</div>

			<!-- Category Statistics Table -->
			<div class="glass-card section-card" id="category-stats-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
						<h3>分类统计</h3>
					</div>
				</div>
				<div class="table-container">
					<table>
						<thead>
							<tr><th>分类名称</th><th>图片数量</th><th>占用空间</th></tr>
						</thead>
						<tbody id="category-stats-tbody">
							<tr><td colspan="3" style="text-align:center;padding:20px;color:var(--on-surface-variant);">加载中...</td></tr>
						</tbody>
					</table>
				</div>
			</div>

			<!-- Migration Management -->
			<div class="glass-card section-card" id="migration-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v4m0 12v4M4.93 4.93l2.83 2.83m8.48 8.48l2.83 2.83M2 12h4m12 0h4M4.93 19.07l2.83-2.83m8.48-8.48l2.83-2.83"/></svg>
						<h3>数据库迁移</h3>
					</div>
					<div style="display:flex;gap:8px;">
						<button class="btn btn-sm" id="migration-refresh-btn">刷新</button>
						<button class="btn btn-sm btn-primary" id="migration-run-btn">执行迁移</button>
						<button class="btn btn-sm btn-danger" id="migration-rollback-btn">回滚上批</button>
					</div>
				</div>
				<div class="table-container">
					<table>
						<thead>
							<tr><th>迁移名称</th><th>状态</th><th>批次</th><th>执行时间</th><th>操作</th></tr>
						</thead>
						<tbody id="migration-tbody">
							<tr><td colspan="5" style="text-align:center;padding:20px;color:var(--on-surface-variant);">加载中...</td></tr>
						</tbody>
					</table>
				</div>
			</div>

			<!-- API Preview Cards -->
			<div class="section-card-header" style="margin-bottom:16px;">
				<div class="section-card-title">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
					<h3>API 预览</h3>
				</div>
			</div>
			<div class="api-filter-bar">
				<input type="text" id="api-search" class="md-input" placeholder="搜索分类...">
				<select id="api-type-filter" class="md-select">
					<option value="all">全部类型</option>
					<option value="pc">PC</option>
					<option value="mobile">Mobile</option>
				</select>
				<button class="btn btn-sm" id="refresh-api-preview-btn">刷新预览</button>
			</div>
			<div class="api-grid" id="api-grid">
				<div style="grid-column: 1/-1; text-align: center; padding: 40px;">
					<div class="skeleton" style="width:200px;height:20px;margin:0 auto;border-radius:var(--radius-sm);"></div>
				</div>
			</div>
		</div>

		<!-- Category Management View -->
		<div id="users-view" class="view-section">
			<div class="glass-card">
				<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
					<div class="search-box" style="flex:1;min-width:200px;">
						<svg class="search-box-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
						<input type="text" id="user-search" class="md-input search-box-input" placeholder="搜索分类...">
					</div>
					<button class="md-btn md-btn-outline" style="font-size:12px;padding:6px 12px;white-space:nowrap;" onclick="PicAPI.UserManager.cleanupDeletedUsers()">🗑️ 清理已注销用户</button>
					</div>
					<div id="batch-toolbar" style="display:none;padding:8px 12px;background:var(--md-primary-container,#e8def8);border-radius:8px;margin:8px 0;align-items:center;gap:8px;flex-wrap:wrap;">
						<span id="batch-count" style="font-size:13px;font-weight:600;">已选 0 项</span>
						<button class="md-btn md-btn-outline" style="font-size:12px;padding:4px 10px;" onclick="PicAPI.UserManager.batchAction('suspend')">批量禁用</button>
						<button class="md-btn md-btn-outline" style="font-size:12px;padding:4px 10px;" onclick="PicAPI.UserManager.batchAction('activate')">批量启用</button>
					</div>
					<div class="table-container">
						<table id="users-table">
							<thead>
								<tr><th style="width:32px;"><input type="checkbox" id="batch-select-all" onchange="PicAPI.UserManager.toggleSelectAll(this)"></th><th>ID</th><th>分类名称</th><th>账号状态</th><th>自适应</th><th>安全模式</th><th class="mobile-hide">创建时间</th><th>操作</th></tr>
							</thead>
						<tbody>
							<tr><td colspan="8" style="text-align:center;padding:40px;">
								<div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div>
							</td></tr>
						</tbody>
					</table>
				</div>
				<div class="pagination" id="users-pagination"></div>
			</div>

			<!-- Sub-category Management Panel -->
			<div class="glass-card" id="category-panel" style="display:none;margin-top:16px;">
				<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
					<h3 style="margin:0;font-size:16px;" id="category-panel-title">子分类管理</h3>
					<button class="btn btn-sm btn-primary" id="new-subcategory-btn">新增子分类</button>
				</div>
				<div class="table-container">
					<table id="category-table">
						<thead>
							<tr><th>ID</th><th>名称</th><th>Slug</th><th>公开</th><th>图片数</th><th>操作</th></tr>
						</thead>
						<tbody>
							<tr><td colspan="6" style="text-align:center;padding:20px;color:var(--on-surface-variant);">点击上方分类名称查看子分类</td></tr>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<!-- Image Management View -->
		<div id="images-view" class="view-section">
			<div class="images-scroll-container">
				<div class="image-grid" id="images-grid">
					<div class="empty-state">
						<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
							<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>
						</svg>
						<p>请选择分类</p>
					</div>
				</div>
				<div class="pagination" id="images-pagination"></div>
			</div>
		</div>

		<!-- Access Stats View (dynamically generated) -->
		<div id="stats-view" class="view-section view-scroll"></div>

		<!-- Access Control View -->
		<div id="access-control-view" class="view-section view-scroll-no-pad">
			<div style="padding:24px;">
				<div id="access-control-content">
					<div class="glass-card" style="text-align:center;padding:40px;">
						<div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div>
					</div>
				</div>
			</div>
		</div>

		<!-- Quota & Redeem Code Management View -->
		<div id="quota-view" class="view-section view-scroll">
			<div style="padding:24px;">
				<!-- Plans Section -->
				<div class="glass-card section-card" style="margin-bottom:24px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
							<h3>套餐管理</h3>
						</div>
						<button class="btn btn-sm btn-primary" id="create-plan-btn">新增套餐</button>
					</div>
					<div class="table-container">
						<table>
							<thead>
								<tr><th>名称</th><th>标识</th><th>存储</th><th>带宽/月</th><th>上传/日</th><th>API/日</th><th>天数</th><th>默认</th><th>操作</th></tr>
							</thead>
							<tbody id="plans-tbody">
								<tr><td colspan="9" style="text-align:center;padding:20px;">加载中...</td></tr>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Redeem Code Generation -->
				<div class="glass-card section-card" style="margin-bottom:24px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 4H3a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h18a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2z"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
							<h3>生成卡密</h3>
						</div>
					</div>
					<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;padding:16px 0;">
						<div>
							<label style="font-size:12px;display:block;margin-bottom:4px;">套餐</label>
							<select id="redeem-plan-select" class="md-select" style="min-width:140px;"></select>
						</div>
						<div>
							<label style="font-size:12px;display:block;margin-bottom:4px;">数量</label>
							<input type="number" id="redeem-count" class="md-input" value="10" min="1" max="100" style="width:80px;">
						</div>
						<div>
							<label style="font-size:12px;display:block;margin-bottom:4px;">有效期(天,0=永久)</label>
							<input type="number" id="redeem-expire-days" class="md-input" value="0" min="0" style="width:100px;">
						</div>
						<button class="btn btn-primary" id="generate-codes-btn">批量生成</button>
					</div>
					<div id="generated-codes-area" style="display:none;margin-top:12px;">
						<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
							<span style="font-size:13px;font-weight:600;">生成结果</span>
							<button class="btn btn-sm" id="copy-codes-btn">复制全部</button>
						</div>
						<textarea id="generated-codes-text" readonly style="width:100%;height:120px;font-family:monospace;font-size:12px;padding:8px;border-radius:8px;border:1px solid var(--outline-variant,#ccc);background:var(--surface-container,#f5f5f5);resize:vertical;"></textarea>
					</div>
				</div>

				<!-- Redeem Code List -->
				<div class="glass-card section-card" style="margin-bottom:24px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
							<h3>卡密列表</h3>
						</div>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="redeem-status-filter" class="md-select" style="font-size:12px;">
								<option value="">全部状态</option>
								<option value="unused">未使用</option>
								<option value="used">已使用</option>
								<option value="disabled">已禁用</option>
								<option value="expired">已过期</option>
							</select>
							<input type="text" id="redeem-search" class="md-input" placeholder="搜索卡密..." style="width:160px;font-size:12px;">
						</div>
					</div>
					<div class="table-container">
						<table>
							<thead>
								<tr><th>卡密</th><th>套餐</th><th>状态</th><th>使用者</th><th>创建时间</th><th>操作</th></tr>
							</thead>
							<tbody id="redeem-codes-tbody">
								<tr><td colspan="6" style="text-align:center;padding:20px;">加载中...</td></tr>
							</tbody>
						</table>
					</div>
					<div class="pagination" id="redeem-codes-pagination"></div>
				</div>

				<!-- Redeem Stats -->
				<div class="glass-card section-card" style="margin-bottom:24px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
							<h3>卡密统计</h3>
						</div>
					</div>
					<div id="redeem-stats-content" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:16px;padding:16px 0;">
						<div style="text-align:center;"><div style="font-size:24px;font-weight:700;" id="stat-codes-total">-</div><div style="font-size:12px;color:var(--on-surface-variant);">总计</div></div>
						<div style="text-align:center;"><div style="font-size:24px;font-weight:700;color:#4CAF50;" id="stat-codes-unused">-</div><div style="font-size:12px;color:var(--on-surface-variant);">未使用</div></div>
						<div style="text-align:center;"><div style="font-size:24px;font-weight:700;color:#2196F3;" id="stat-codes-used">-</div><div style="font-size:12px;color:var(--on-surface-variant);">已使用</div></div>
						<div style="text-align:center;"><div style="font-size:24px;font-weight:700;color:#FF9800;" id="stat-codes-expired">-</div><div style="font-size:12px;color:var(--on-surface-variant);">已过期</div></div>
						<div style="text-align:center;"><div style="font-size:24px;font-weight:700;color:#f44336;" id="stat-codes-disabled">-</div><div style="font-size:12px;color:var(--on-surface-variant);">已禁用</div></div>
					</div>
				</div>

				<!-- Usage Stats: Bandwidth Chart -->
				<div class="glass-card section-card" style="margin-bottom:24px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
							<h3>全站带宽趋势（近14天）</h3>
						</div>
					</div>
					<div id="usage-chart-container" style="padding:8px 0;">
						<div style="text-align:center;padding:20px;color:var(--on-surface-variant);">加载中...</div>
					</div>
				</div>

				<!-- Usage Stats: Top Users -->
				<div class="glass-card section-card">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
							<h3>本月用量排行</h3>
						</div>
					</div>
					<div class="table-container">
						<table>
							<thead>
								<tr><th>#</th><th>用户</th><th>上传次数</th><th>带宽消耗</th><th>API调用</th></tr>
							</thead>
							<tbody id="usage-top-users-tbody">
								<tr><td colspan="5" style="text-align:center;padding:16px;">加载中...</td></tr>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		</div>
	</div>



	<!-- Background Upload Floating Indicator -->
	<div id="upload-mini-indicator">
		<div class="spinner"></div>
		<span id="upload-mini-text">上传中...</span>
	</div>


	<!-- Mobile FAB (Floating Action Button) -->
	<button class="fab fab-extended" id="mainFab">
		<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
			<line x1="12" y1="5" x2="12" y2="19"></line>
			<line x1="5" y1="12" x2="19" y2="12"></line>
		</svg>
		<span class="fab-text">上传</span>
	</button>


	<!-- Category Modal -->
	<div class="modal" id="categoryModal">
		<div class="modal-content" style="max-width:400px;">
			<h3 id="categoryModalTitle">新增子分类</h3>
			<input type="hidden" id="cat-edit-id" value="">
			<input type="hidden" id="cat-user-id" value="">
			<div class="form-group" style="margin-bottom:12px;">
				<label>名称</label>
				<input type="text" id="cat-name" class="md-input" placeholder="分类名称">
			</div>
			<div class="form-group" style="margin-bottom:12px;" id="cat-slug-group">
				<label>Slug（URL标识）</label>
				<input type="text" id="cat-slug" class="md-input" placeholder="英文标识，如 landscape">
			</div>
			<div class="form-group" style="margin-bottom:12px;">
				<label>描述</label>
				<input type="text" id="cat-desc" class="md-input" placeholder="可选描述">
			</div>
			<div class="form-group" style="margin-bottom:16px;">
				<label class="toggle-switch" style="display:inline-flex;align-items:center;gap:8px;">
					<input type="checkbox" id="cat-public" checked>
					<span class="toggle-slider"></span>
					<span>公开</span>
				</label>
			</div>
			<div style="display:flex;gap:8px;justify-content:flex-end;">
				<button class="btn" id="category-modal-cancel">取消</button>
				<button class="btn btn-primary" id="category-modal-save">保存</button>
			</div>
		</div>
	</div>

	<!-- Modular JavaScript -->
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/appearance.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/core.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/icons.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/modals.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/api.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/theme.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/crypto.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/security-hardening.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/animations.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/ui.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/users.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/categories.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/images.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/image-compress.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/upload.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/security.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin-security.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/stats.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/quota.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/particles.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/events.js"></script>

	<!-- Initialization -->
	<script nonce="<?= $csp_nonce ?>">
	document.addEventListener('DOMContentLoaded', function() {
		// Initialize PicAPI core (includes Theme.init)
		PicAPI.init({
			csrfToken: '<?= $csrf_token ?>',
			currentUserId: <?= (int)$current_user_id ?>
		});

		// Initialize animations
		if (PicAPI.Animations) {
			PicAPI.Animations.init();
		}

		// Initialize crypto (key exchange)
		if (PicAPI.Crypto && PicAPI.Crypto.init) {
			PicAPI.Crypto.init().catch(function(err) {
				console.warn('Crypto initialization failed:', err);
			});
		}

		// Initialize security hardening
		if (PicAPI.SecurityHardening) {
			PicAPI.SecurityHardening.init();
			PicAPI.SecurityHardening.initIdleTimeout(<?= (int)\App\Config\Security::SESSION_TIMEOUT ?>);
		}

		// Initialize upload
		if (PicAPI.Upload) {
			PicAPI.Upload.init();
		}

		// Initialize image controls
		if (PicAPI.Images) {
			PicAPI.Images.initImageControls();
		}

		// Load category list
		if (PicAPI.UserManager) {
			PicAPI.UserManager.loadUsers(1);
		}

		// File input handler
		// Moved to events.js

	});
	</script>

	<?php if ($force_reset): ?>
	<div class="modal active" id="forceResetModal" style="z-index:9999;display:flex;">
		<div class="modal-content" style="max-width:400px;">
			<h3 style="color:var(--md-error);">需要修改密码</h3>
			<p style="margin:10px 0;">这是您的首次登录，系统要求您必须修改密码才能继续使用。</p>
			<form action="/imgadmin/password" method="POST">
				<input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
				<div class="modal-form">
					<input type="password" name="new_password" class="md-input" placeholder="新密码" required>
					<div class="modal-actions">
						<button type="submit" class="btn btn-primary">确认修改</button>
					</div>
				</div>
			</form>
		</div>
	</div>
	<script nonce="<?= $csp_nonce ?>">
	document.addEventListener('keydown', function(e) {
		if (e.key === 'Escape') e.preventDefault();
	});
	</script>
	<?php endif; ?>
	<!-- Security Watermark Overlay -->
	<div id="security-watermark" style="position:fixed;inset:0;pointer-events:none;z-index:99999;overflow:hidden;user-select:none;display:none;"></div>
</body>
</html>
