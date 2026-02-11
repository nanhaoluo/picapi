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
 * Requirements: 5.1, 6.1, 6.3, 7.1, 7.2, 7.4, 7.7, 7.8, 8.1, 9.1, 10.1, 10.2, 10.4, 10.5, 11.8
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
$csp_nonce = '';
if (method_exists('App\Core\SecurityMiddleware', 'generateCspNonce')) {
	$csp_nonce = SecurityMiddleware::generateCspNonce();
	SecurityMiddleware::applySecurityHeadersV2();
} else {
	$csp_nonce = base64_encode(random_bytes(16));
	SecurityMiddleware::applySecurityHeaders();
}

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
			<div class="nav-item active" onclick="PicAPI.ViewManager.switchView('dashboard')">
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

			<div class="nav-item" onclick="PicAPI.ViewManager.switchView('users')">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
					</svg>
				</div>
				<span class="nav-label">分类管理</span>
			</div>

			<div class="nav-item" onclick="PicAPI.ViewManager.switchView('images')">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
						<circle cx="8.5" cy="8.5" r="1.5"></circle>
						<polyline points="21 15 16 10 5 21"></polyline>
					</svg>
				</div>
				<span class="nav-label">图片管理</span>
			</div>

			<div class="nav-item" onclick="PicAPI.ViewManager.switchView('stats')">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<line x1="18" y1="20" x2="18" y2="10"></line>
						<line x1="12" y1="20" x2="12" y2="4"></line>
						<line x1="6" y1="20" x2="6" y2="14"></line>
					</svg>
				</div>
				<span class="nav-label">访问统计</span>
			</div>

			<div class="nav-item" onclick="PicAPI.ViewManager.switchView('access-control')">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
					</svg>
				</div>
				<span class="nav-label">访问控制</span>
			</div>
		</nav>

		<div class="sidebar-footer">
			<button class="btn btn-text" id="theme-toggle-btn" title="切换主题">深色模式</button>
			<button class="btn btn-text" id="power-save-btn">省资源：关</button>
			<div class="nav-item" onclick="location.href='/imgadmin/logout'" style="color: var(--danger-color);">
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
	<div class="sidebar-overlay" id="sidebar-overlay" onclick="PicAPI.ViewManager.closeSidebarIfOpen()"></div>

	<!-- Main Content -->
	<div class="main-content">

		<!-- Dashboard View -->
		<div id="dashboard-view" class="view-section active">
			<div class="view-header">
				<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
					<span class="hamburger"><span></span><span></span><span></span></span>
				</button>
				<h2>API 总览</h2>
				<div class="view-header-actions">
					<button class="btn" onclick="PicAPI.Stats && PicAPI.Stats.load(true)">刷新统计</button>
				</div>
			</div>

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
				<div class="glass-card stat-card stat-card-clickable" onclick="PicAPI.Queue.openDetails()">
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

			<!-- API Preview Cards -->
			<div class="section-card-header" style="margin-bottom:16px;">
				<div class="section-card-title">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
					<h3>API 预览</h3>
				</div>
			</div>
			<div class="api-filter-bar">
				<input type="text" id="api-search" class="md-input" placeholder="搜索分类..." oninput="PicAPI.UserManager.applyApiFilter()">
				<select id="api-type-filter" class="md-select" onchange="PicAPI.UserManager.applyApiFilter()">
					<option value="all">全部类型</option>
					<option value="pc">PC</option>
					<option value="mobile">Mobile</option>
				</select>
				<button class="btn btn-sm" onclick="PicAPI.UserManager.refreshApiOverview()">刷新预览</button>
			</div>
			<div class="api-grid" id="api-grid">
				<div style="grid-column: 1/-1; text-align: center; padding: 40px;">
					<div class="skeleton" style="width:200px;height:20px;margin:0 auto;border-radius:var(--radius-sm);"></div>
				</div>
			</div>
		</div>

		<!-- Category Management View -->
		<div id="users-view" class="view-section">
			<div class="view-header">
				<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
					<span class="hamburger"><span></span><span></span><span></span></span>
				</button>
				<h2>分类管理</h2>
				<div class="view-header-actions">
					<button class="btn btn-primary" onclick="PicAPI.UI.showModal('userModal')">新增分类</button>
				</div>
			</div>

			<div class="glass-card">
				<div class="search-box">
					<svg class="search-box-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
					<input type="text" id="user-search" class="md-input search-box-input" placeholder="搜索分类..." onkeyup="PicAPI.UserManager.loadUsers(1)">
				</div>
				<div class="table-container">
					<table id="users-table">
						<thead>
							<tr><th>ID</th><th>分类名称</th><th>账号状态</th><th>自适应</th><th>安全模式</th><th class="mobile-hide">创建时间</th><th>操作</th></tr>
						</thead>
						<tbody>
							<tr><td colspan="7" style="text-align:center;padding:40px;">
								<div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div>
							</td></tr>
						</tbody>
					</table>
				</div>
				<div class="pagination" id="users-pagination"></div>
			</div>
		</div>

		<!-- Image Management View -->
		<div id="images-view" class="view-section">
			<div class="view-header" id="images-view-header">
				<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
					<span class="hamburger"><span></span><span></span><span></span></span>
				</button>
				<h2>图片管理</h2>
				<div class="header-actions">
					<button class="btn btn-primary" onclick="PicAPI.UI.showModal('uploadModal')">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
						上传
					</button>
					<div class="header-actions-group">
						<select id="image-user-filter" class="md-select" onchange="PicAPI.Images.loadImages(1)">
							<option value="">选择分类</option>
						</select>
						<select id="image-type-filter" class="md-select" onchange="PicAPI.Images.loadImages(1)">
							<option value="all">所有类型</option>
							<option value="pc">PC 端</option>
							<option value="mobile">移动端</option>
						</select>
						<select id="image-page-size" class="md-select" onchange="PicAPI.Images.loadImages(1)">
							<option value="20">每页 20</option>
							<option value="50">每页 50</option>
							<option value="100">每页 100</option>
						</select>
					</div>
					<div class="header-actions-group">
						<button class="btn" onclick="PicAPI.Images.toggleViewMode()" id="view-mode-btn" title="切换视图">网格</button>
						<button class="btn" onclick="PicAPI.Images.toggleTrashMode()" id="trash-btn" title="回收站">回收站</button>
						<button class="btn" onclick="PicAPI.Images.toggleSelectMode()" id="select-btn" title="多选">多选</button>
						<button class="btn" onclick="PicAPI.Images.refreshImages()" id="refresh-btn" title="刷新">刷新</button>
					</div>
					<div class="header-actions-group">
						<button class="btn btn-danger" onclick="PicAPI.Images.clearTrash()" id="delete-all-trash-btn" style="display:none;">清空回收站</button>
						<button class="btn btn-danger" onclick="PicAPI.Images.batchDeleteSelected()" id="delete-selected-btn" style="display:none;">删除选中</button>
					</div>
				</div>
			</div>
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
			<div class="view-header">
				<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
					<span class="hamburger"><span></span><span></span><span></span></span>
				</button>
				<h2>访问控制</h2>
				<div class="view-header-actions" style="position:relative;">
					<span id="token-status-indicator" style="font-size:12px;color:var(--md-on-surface-variant);cursor:pointer;"
						onmouseenter="if(PicAPI.TokenDetail)PicAPI.TokenDetail.showPanel()"
						onmouseleave="if(PicAPI.TokenDetail)PicAPI.TokenDetail.hidePanel()">
						🔒 令牌
					</span>
					<div id="token-detail-panel" style="display:none;position:absolute;top:100%;right:0;margin-top:8px;background:var(--glass-bg);backdrop-filter:var(--glass-blur);border-radius:8px;box-shadow:0 4px 20px rgba(0,0,0,0.15);padding:12px;min-width:300px;max-width:95vw;width:380px;z-index:100;font-size:11px;user-select:none;border:var(--glass-border);"
						onmouseenter="if(PicAPI.TokenDetail)PicAPI.TokenDetail.showPanel()"
						onmouseleave="if(PicAPI.TokenDetail)PicAPI.TokenDetail.hidePanel()">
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
					<button class="btn btn-sm" onclick="PicAPI.Security.showBanIPModal()">手动封禁</button>
					<button class="btn btn-sm btn-primary" onclick="PicAPI.UI.showModal('adminUserModal')">新增管理员</button>
				</div>
			</div>
			<div style="padding:0 24px 24px;">
				<div id="access-control-content">
					<div class="glass-card" style="text-align:center;padding:40px;">
						<div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div>
					</div>
				</div>
				<!-- Admin Management Section -->
				<div class="glass-card section-card" style="margin-top:16px;">
					<div class="section-card-header">
						<div class="section-card-title">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
							<h3>管理员管理</h3>
						</div>
					</div>
					<div class="table-container" id="admin-table-container">
						<div style="text-align:center;padding:20px;color:var(--on-surface-variant);">加载中...</div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Image Preview Modal -->
	<div class="modal" id="previewModal" onclick="if(event.target===this)PicAPI.Images.closePreview()">
		<div class="preview-close" onclick="PicAPI.Images.closePreview()">&times;</div>
		<div class="preview-meta" id="previewMeta"></div>
		<div id="previewContainer" style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;pointer-events:none;"></div>
	</div>

	<!-- Context Menu -->
	<div class="context-menu" id="imageContextMenu">
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('view')">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
			<span>查看</span>
		</div>
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('download')">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
			<span>下载</span>
		</div>
		<div class="context-menu-divider"></div>
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('enhance')">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
			<span>图片锐化</span>
		</div>
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('changeType')">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
			<span>更改分类</span>
		</div>
		<div class="context-menu-divider"></div>
		<div class="context-menu-item context-menu-item-danger" onclick="PicAPI.Images.contextMenuAction('delete')">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
			<span>删除</span>
		</div>
	</div>

	<!-- Create Category Modal -->
	<div class="modal" id="userModal" onclick="if(event.target===this)PicAPI.UI.closeModal('userModal')">
		<div class="modal-content">
			<h3>新增分类</h3>
			<div class="modal-form">
				<input type="text" id="new-username" class="md-input" placeholder="分类名称">
				<label style="display:flex;align-items:center;cursor:pointer;">
					<input type="checkbox" id="new-is-account" checked style="margin-right:8px;">
					<span>作为账号（支持登录）</span>
				</label>
				<input type="password" id="new-password" class="md-input" placeholder="输入密码（为空则随机生成）">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('userModal')">取消</button>
					<button class="btn btn-primary" onclick="PicAPI.UserManager.createUser()">保存</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Edit Category Modal -->
	<div class="modal" id="editUserModal" onclick="if(event.target===this)PicAPI.UI.closeModal('editUserModal')">
		<div class="modal-content">
			<h3>重命名分类</h3>
			<input type="hidden" id="edit-user-id">
			<div class="modal-form">
				<input type="text" id="edit-username" class="md-input" placeholder="新分类名称">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('editUserModal')">取消</button>
					<button class="btn btn-primary" onclick="PicAPI.UserManager.saveEdit()">保存</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Upload Modal -->
	<div class="modal" id="uploadModal" onclick="if(event.target===this)PicAPI.UI.closeModal('uploadModal')">
		<div class="modal-content" style="max-width:560px;">
			<div class="modal-header-row">
				<h3>上传图片</h3>
				<button class="btn btn-sm" onclick="PicAPI.Upload.minimizeUpload()" title="最小化">—</button>
			</div>
			<div class="upload-tabs">
				<button class="btn btn-sm upload-tab active" data-tab="file" onclick="PicAPI.Upload.setUploadTab('file')">文件上传</button>
				<button class="btn btn-sm upload-tab" data-tab="url" onclick="PicAPI.Upload.setUploadTab('url')">URL 上传</button>
				<button class="btn btn-sm upload-tab" data-tab="301" onclick="PicAPI.Upload.setUploadTab('301')">301 跳转</button>
			</div>
			<div id="upload-file-area" class="upload-tab-content">
				<div class="upload-area" id="drop-zone" onclick="document.getElementById('file-input').click()">
					<p>点击或拖拽文件到此处</p>
					<p class="upload-hint">支持图片和ZIP批量导入</p>
					<input type="file" id="file-input" hidden accept="image/*,.zip" multiple>
				</div>
				<div id="upload-file-list"></div>
			</div>
			<div id="upload-url-area" class="upload-tab-content" style="display:none;">
				<textarea id="upload-url-input" class="md-input" placeholder="输入图片 URL，每行一个" rows="5" style="width:100%;resize:vertical;"></textarea>
			</div>
			<div id="upload-301-area" class="upload-tab-content" style="display:none;">
				<p class="upload-hint" style="margin-bottom:8px;">301 跳转模式：不下载图片，仅保存跳转地址。访问时自动 302 跳转到目标 URL。</p>
				<textarea id="upload-301-input" class="md-input" placeholder="输入跳转目标 URL，每行一个" rows="5" style="width:100%;resize:vertical;"></textarea>
			</div>
			<div class="upload-options">
				<div class="upload-option-item">
					<label class="upload-option-label">类型</label>
					<select id="upload-type" class="md-select" style="width:100%;">
						<option value="">自动检测</option>
						<option value="pc">PC</option>
						<option value="mobile">Mobile</option>
					</select>
				</div>
				<div class="upload-option-item">
					<label class="upload-option-label">所属分类</label>
					<select id="upload-user-id" class="md-select" style="width:100%;">
						<option value="">-- 请选择 --</option>
					</select>
				</div>
			</div>
			<div class="progress-container" id="total-progress-container">
				<div class="progress-track">
					<div class="progress-bar" id="total-progress-bar"></div>
				</div>
			</div>
			<div class="modal-actions" style="margin-top:20px;">
				<button class="btn" onclick="PicAPI.UI.closeModal('uploadModal')">取消</button>
				<button class="btn btn-primary" onclick="PicAPI.Upload.startBatchUpload()">开始上传</button>
			</div>
		</div>
	</div>

	<!-- Background Upload Floating Indicator -->
	<div id="upload-mini-indicator" onclick="PicAPI.Upload.restoreUpload()">
		<div class="spinner"></div>
		<span id="upload-mini-text">上传中...</span>
	</div>

	<!-- Ban IP Modal -->
	<div class="modal" id="banIPModal" onclick="if(event.target===this)PicAPI.UI.closeModal('banIPModal')">
		<div class="modal-content" style="max-width:420px;">
			<h3>手动封禁 IP</h3>
			<div class="modal-form">
				<input type="text" id="ban-modal-ip" class="md-input" placeholder="IP 地址 (IPv4/IPv6)">
				<input type="number" id="ban-modal-duration" class="md-input" placeholder="封禁时长（秒）" value="3600" min="1" max="2592000">
				<input type="text" id="ban-modal-reason" class="md-input" placeholder="封禁原因（可选）">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('banIPModal')">取消</button>
					<button class="btn btn-danger" onclick="PicAPI.Security.confirmBanIP()">确认封禁</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Admin User Create Modal -->
	<div class="modal" id="adminUserModal" onclick="if(event.target===this)PicAPI.UI.closeModal('adminUserModal')">
		<div class="modal-content" style="max-width:420px;">
			<h3>新增管理员</h3>
			<div class="modal-form">
				<input type="text" id="admin-new-username" class="md-input" placeholder="用户名">
				<input type="password" id="admin-new-password" class="md-input" placeholder="密码" oninput="PicAPI.Security.onPasswordInput('admin-new-password','admin-pwd-strength')">
				<div id="admin-pwd-strength" class="pwd-strength-bar"><div class="pwd-strength-fill"></div></div>
				<input type="password" id="admin-new-password-confirm" class="md-input" placeholder="确认密码">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('adminUserModal')">取消</button>
					<button class="btn btn-primary" onclick="PicAPI.Security.createAdminUser()">创建</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Admin Password Reset Modal -->
	<div class="modal" id="resetAdminPwdModal" onclick="if(event.target===this)PicAPI.UI.closeModal('resetAdminPwdModal')">
		<div class="modal-content" style="max-width:420px;">
			<h3>重置管理员密码</h3>
			<input type="hidden" id="reset-admin-id">
			<div class="modal-form">
				<input type="password" id="reset-admin-password" class="md-input" placeholder="新密码" oninput="PicAPI.Security.onPasswordInput('reset-admin-password','reset-pwd-strength')">
				<div id="reset-pwd-strength" class="pwd-strength-bar"><div class="pwd-strength-fill"></div></div>
				<input type="password" id="reset-admin-password-confirm" class="md-input" placeholder="确认新密码">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('resetAdminPwdModal')">取消</button>
					<button class="btn btn-primary" onclick="PicAPI.Security.submitResetAdminPassword()">确认重置</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Admin Delete Confirm Modal -->
	<div class="modal" id="deleteAdminModal" onclick="if(event.target===this)PicAPI.UI.closeModal('deleteAdminModal')">
		<div class="modal-content" style="max-width:400px;">
			<h3 style="color:var(--md-error);">删除管理员</h3>
			<input type="hidden" id="delete-admin-id">
			<div class="modal-form">
				<p id="delete-admin-name-display" style="margin:0;"></p>
				<input type="password" id="delete-admin-current-pwd" class="md-input" placeholder="输入当前账号密码确认">
				<div class="modal-actions">
					<button class="btn" onclick="PicAPI.UI.closeModal('deleteAdminModal')">取消</button>
					<button class="btn btn-danger" onclick="PicAPI.Security.confirmDeleteAdmin()">确认删除</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Image Enhance (Sharpen) Modal -->
	<div class="modal" id="enhanceModal" onclick="if(event.target===this)PicAPI.UI.closeModal('enhanceModal')">
		<div class="modal-content" style="max-width:900px;max-height:90vh;display:flex;flex-direction:column;">
			<h3 style="margin-bottom:16px;">图片锐化</h3>
			<div class="enhance-layout">
				<div class="enhance-left">
					<div class="enhance-thumb-wrap" style="position:relative;">
						<canvas id="enhance-thumb-canvas" style="width:100%;height:100%;object-fit:contain;"></canvas>
						<div id="enhanceViewfinder" style="position:absolute;border:2px solid var(--md-primary);background:rgba(0,150,136,0.15);pointer-events:none;display:none;box-sizing:border-box;"></div>
					</div>
					<div class="enhance-slider-group">
						<label>锐化强度: <span id="enhance-value-display">0</span></label>
						<input type="range" id="enhance-slider" min="0" max="100" value="0" oninput="PicAPI.Images.updateEnhancePreview()">
					</div>
					<div class="enhance-info-row" style="display:flex;gap:12px;font-size:12px;color:var(--md-on-surface-variant);margin-bottom:8px;">
						<span>缩放: <span id="enhance-zoom-display">100%</span></span>
						<span>尺寸: <span id="enhance-dim-display">--</span></span>
						<button class="btn btn-sm" onclick="PicAPI.Images.resetEnhanceZoom()" style="font-size:11px;padding:2px 8px;">重置缩放</button>
					</div>
					<div class="enhance-actions">
						<button class="btn" onclick="PicAPI.Images.resetEnhanceSettings()">重置</button>
						<button class="btn" onclick="PicAPI.UI.closeModal('enhanceModal')">取消</button>
						<button class="btn btn-primary" onclick="PicAPI.Images.applyEnhancement()">应用</button>
					</div>
				</div>
				<div class="enhance-right">
					<canvas id="enhance-preview-canvas"></canvas>
					<div id="enhance-processing" class="enhance-overlay">
						<div class="spinner" style="width:32px;height:32px;border-width:3px;"></div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Invalid Files Modal -->
	<div class="modal" id="invalidsModal" onclick="if(event.target===this)PicAPI.UI.closeModal('invalidsModal')">
		<div class="modal-content" style="max-width:560px;max-height:80vh;display:flex;flex-direction:column;">
			<div class="modal-header-row">
				<h3>无效文件管理</h3>
				<button class="btn btn-sm" onclick="PicAPI.UI.closeModal('invalidsModal')">关闭</button>
			</div>
			<div style="margin:12px 0;">
				<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;">
					<input type="checkbox" id="invalids-select-all" onchange="PicAPI.Images.selectAllInvalids(this)">
					<span>全选</span>
				</label>
			</div>
			<div id="invalids-list" style="flex:1;overflow-y:auto;margin-bottom:16px;"></div>
			<div class="modal-actions">
				<button class="btn" onclick="PicAPI.Images.archiveSelectedInvalids()">归档下载</button>
				<button class="btn btn-danger" onclick="PicAPI.Images.deleteSelectedInvalids()">删除选中</button>
			</div>
		</div>
	</div>

	<!-- Mobile FAB (Floating Action Button) -->
	<button class="fab fab-extended" id="mainFab" onclick="PicAPI.ViewManager.handleFabClick()">
		<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
			<line x1="12" y1="5" x2="12" y2="19"></line>
			<line x1="5" y1="12" x2="19" y2="12"></line>
		</svg>
		<span class="fab-text">上传</span>
	</button>

	<!-- Queue Details Modal -->
	<div class="modal" id="queueModal" onclick="if(event.target===this)PicAPI.UI.closeModal('queueModal')">
		<div class="modal-content" style="max-width:640px;max-height:80vh;display:flex;flex-direction:column;">
			<div class="modal-header-row">
				<h3>任务队列详情</h3>
				<div style="display:flex;gap:8px;">
					<button class="btn btn-sm" onclick="PicAPI.Queue.refresh()">刷新</button>
					<button class="btn btn-sm" onclick="PicAPI.UI.closeModal('queueModal')">关闭</button>
				</div>
			</div>
			<div id="queue-summary" class="queue-summary"></div>
			<div id="queue-list" style="flex:1;overflow-y:auto;"></div>
		</div>
	</div>

	<!-- Modular JavaScript -->
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/core.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/api.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/theme.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/crypto.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/security-hardening.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/animations.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/ui.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/users.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/images.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/image-compress.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/upload.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/security.js"></script>
	<script nonce="<?= $csp_nonce ?>" src="/assets/js/admin/stats.js"></script>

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
		var fileInput = document.getElementById('file-input');
		if (fileInput) {
			fileInput.onchange = function(e) {
				if (e.target.files.length > 0 && PicAPI.Upload) {
					PicAPI.Upload.addFiles(e.target.files);
				}
			};
		}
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
