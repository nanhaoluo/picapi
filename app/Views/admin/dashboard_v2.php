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
		<div class="logo">PicAPI</div>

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
					<div class="stat-label">总图片数</div>
					<div class="stat-value" id="stat-count" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-label">占用空间</div>
					<div class="stat-value" id="stat-size">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-label">回收站</div>
					<div class="stat-value" id="stat-trash" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-label">缓存数量</div>
					<div class="stat-value" id="stat-temp-count" data-target="0">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-label">缓存空间</div>
					<div class="stat-value" id="stat-temp-size">-</div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-label">任务队列</div>
					<div class="stat-value" id="stat-queue" data-target="0">-</div>
				</div>
			</div>

			<!-- API Preview Cards -->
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
				<div style="margin-bottom: 16px;">
					<input type="text" id="user-search" class="md-input" placeholder="搜索分类..." onkeyup="PicAPI.UserManager.loadUsers(1)">
				</div>
				<div class="table-container">
					<table id="users-table">
						<thead>
							<tr><th>ID</th><th>分类名称</th><th class="mobile-hide">创建时间</th><th>操作</th></tr>
						</thead>
						<tbody>
							<tr><td colspan="4" style="text-align:center;padding:40px;">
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
					<button class="btn btn-primary" onclick="PicAPI.UI.showModal('uploadModal')">上传</button>
					<button class="btn" onclick="PicAPI.Images.toggleViewMode()" id="view-mode-btn">网格</button>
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
					<button class="btn" onclick="PicAPI.Images.toggleTrashMode()" id="trash-btn">回收站</button>
					<button class="btn" onclick="PicAPI.Images.toggleSelectMode()" id="select-btn">多选</button>
					<button class="btn btn-danger" onclick="PicAPI.Images.clearTrash()" id="delete-all-trash-btn" style="display:none;">清空回收站</button>
					<button class="btn btn-danger" onclick="PicAPI.Images.batchDeleteSelected()" id="delete-selected-btn" style="display:none;">删除选中</button>
					<button class="btn" onclick="PicAPI.Images.refreshImages()" id="refresh-btn">刷新</button>
				</div>
			</div>
			<div class="images-scroll-container">
				<div class="image-grid" id="images-grid">
					<div style="grid-column: 1/-1; text-align: center; padding: 40px;">
						<p style="color: var(--on-surface-variant);">请选择分类</p>
					</div>
				</div>
				<div class="pagination" id="images-pagination"></div>
			</div>
		</div>

		<!-- Access Control View -->
		<div id="access-control-view" class="view-section">
			<div class="view-header">
				<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
					<span class="hamburger"><span></span><span></span><span></span></span>
				</button>
				<h2>访问控制</h2>
			</div>
			<div id="access-control-content">
				<div class="glass-card" style="text-align:center;padding:40px;">
					<div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div>
				</div>
			</div>
		</div>
	</div>

	<!-- Image Preview Modal -->
	<div class="modal" id="previewModal" onclick="if(event.target===this)PicAPI.Images.closePreview()">
		<div class="preview-close" onclick="PicAPI.Images.closePreview()">&times;</div>
		<div class="preview-meta" id="previewMeta"></div>
		<div id="previewContainer" style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;"></div>
	</div>

	<!-- Context Menu -->
	<div class="context-menu" id="imageContextMenu">
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('view')">查看</div>
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('download')">下载</div>
		<div class="context-menu-divider"></div>
		<div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('delete')" style="color:var(--danger-color);">删除</div>
	</div>

	<!-- Create Category Modal -->
	<div class="modal" id="userModal" onclick="if(event.target===this)PicAPI.UI.closeModal('userModal')">
		<div class="modal-content">
			<h3>新增分类</h3>
			<div style="margin-top: 20px;">
				<input type="text" id="new-username" class="md-input" placeholder="分类名称" style="width:100%;margin-bottom:10px;">
				<label style="display:flex;align-items:center;margin-bottom:10px;cursor:pointer;">
					<input type="checkbox" id="new-is-account" checked style="margin-right:8px;">
					<span>作为账号（支持登录）</span>
				</label>
				<input type="password" id="new-password" class="md-input" placeholder="输入密码（为空则随机生成）" style="width:100%;margin-bottom:10px;">
				<div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px;">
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
			<div style="margin-top: 20px;">
				<input type="text" id="edit-username" class="md-input" placeholder="新分类名称" style="width:100%;">
				<div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px;">
					<button class="btn" onclick="PicAPI.UI.closeModal('editUserModal')">取消</button>
					<button class="btn btn-primary" onclick="PicAPI.UserManager.saveEdit()">保存</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Upload Modal -->
	<div class="modal" id="uploadModal" onclick="if(event.target===this)PicAPI.UI.closeModal('uploadModal')">
		<div class="modal-content" style="max-width:560px;">
			<h3>上传图片</h3>
			<div id="upload-file-area" style="margin-top:20px;">
				<div class="upload-area" id="drop-zone" onclick="document.getElementById('file-input').click()">
					<p>点击或拖拽文件到此处</p>
					<p style="font-size:12px;color:var(--on-surface-variant);margin-top:8px;">支持图片和ZIP批量导入</p>
					<input type="file" id="file-input" hidden accept="image/*,.zip" multiple>
				</div>
				<div id="upload-file-list"></div>
			</div>
			<div style="margin-top:20px;display:flex;gap:16px;">
				<div style="flex:1;">
					<label style="font-size:13px;color:var(--on-surface-variant);">类型</label>
					<select id="upload-type" class="md-select" style="width:100%;margin-top:4px;">
						<option value="">自动检测</option>
						<option value="pc">PC</option>
						<option value="mobile">Mobile</option>
					</select>
				</div>
				<div style="flex:1;">
					<label style="font-size:13px;color:var(--on-surface-variant);">所属分类</label>
					<select id="upload-user-id" class="md-select" style="width:100%;margin-top:4px;">
						<option value="">-- 请选择 --</option>
					</select>
				</div>
			</div>
			<div class="progress-container" id="total-progress-container">
				<div class="progress-track">
					<div class="progress-bar" id="total-progress-bar"></div>
				</div>
			</div>
			<div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px;">
				<button class="btn" onclick="PicAPI.UI.closeModal('uploadModal')">取消</button>
				<button class="btn btn-primary" onclick="PicAPI.Upload.startBatchUpload()">开始上传</button>
			</div>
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
				<input type="password" name="new_password" class="md-input" placeholder="新密码" required style="width:100%;margin-top:10px;">
				<div style="display:flex;justify-content:flex-end;margin-top:20px;">
					<button type="submit" class="btn btn-primary">确认修改</button>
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
</body>
</html>
