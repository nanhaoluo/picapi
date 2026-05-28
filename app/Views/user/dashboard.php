<?php
// User Dashboard - Reusing Admin Design System
$current_username = $current_username ?? 'User';
$quota_total = $quota ?? 0;
$quota_used = $stats['size'] ?? 0;
$quota_percent = ($quota_total > 0) ? min(100, round(($quota_used / $quota_total) * 100)) : 0;

if (!function_exists('formatBytes')) {
	function formatBytes($bytes, $precision = 2) {
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$bytes = max($bytes, 0);
		$pow = floor(($bytes ? log($bytes) : 0) / log(1024));
		$pow = min($pow, count($units) - 1);
		$bytes /= pow(1024, $pow);
		return round($bytes, $precision) . ' ' . $units[$pow];
	}
}

$quota_text = ($quota_total > 0) ? formatBytes($quota_used) . ' / ' . formatBytes($quota_total) : formatBytes($quota_used) . ' / 无限制';
$nonce = \App\Core\SecurityMiddleware::getCspNonce();
\App\Core\SecurityMiddleware::applySecurityHeaders();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>用户中心 - PicAPI</title>
	<link rel="icon" href="/favicon.svg" type="image/svg+xml">
	<link rel="stylesheet" href="/assets/css/admin/styles.css">
	<style nonce="<?= $nonce ?>">
		.quota-card {
			background: linear-gradient(135deg, #6750A4, #9c27b0);
			color: white;
			padding: 24px;
			border-radius: 16px;
			margin-bottom: 24px;
			border: none;
		}
		.quota-card:hover { background: linear-gradient(135deg, #6750A4, #9c27b0); }
		.quota-bar {
			background: rgba(255,255,255,0.2);
			height: 8px;
			border-radius: 4px;
			margin-top: 12px;
			overflow: hidden;
		}
		.quota-progress {
			background: white;
			height: 100%;
			border-radius: 4px;
			transition: width 0.3s ease;
		}
		.api-key-item {
			background: var(--glass-bg, rgba(255,255,255,0.5));
			backdrop-filter: blur(12px);
			-webkit-backdrop-filter: blur(12px);
			padding: 16px;
			border-radius: 12px;
			margin-bottom: 12px;
			display: flex;
			justify-content: space-between;
			align-items: center;
			border: 1px solid rgba(255,255,255,0.3);
		}
		[data-theme="dark"] .api-key-item {
			background: rgba(30,30,30,0.5);
			border: 1px solid rgba(255,255,255,0.08);
		}
		.api-key-value {
			font-family: monospace;
			background: var(--md-surface-variant, #e7e0ec);
			padding: 4px 8px;
			border-radius: 4px;
			margin-left: 8px;
			font-size: 13px;
		}
		.view-section { display: none; }
		.view-section.active { display: flex; flex-direction: column; }
		.view-section.entering { animation: viewFadeIn 0.4s cubic-bezier(0.2, 0.0, 0.0, 1) forwards; }
		@keyframes viewFadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
		.impersonate-banner {
			position: fixed; top: 0; left: 0; right: 0; z-index: 9999;
			background: #d32f2f; color: #fff; padding: 10px 24px;
			display: flex; align-items: center; justify-content: space-between; font-size: 14px;
		}
		.impersonate-banner button {
			background: #fff; color: #d32f2f; border: none;
			padding: 6px 16px; border-radius: 6px; cursor: pointer; font-weight: 600;
		}
		.image-card-user {
			border: 1px solid var(--md-outline-variant, #cac4d0);
			border-radius: 12px;
			overflow: hidden;
			transition: box-shadow 0.2s, transform 0.2s;
		}
		.image-card-user:hover {
			box-shadow: 0 4px 12px rgba(0,0,0,0.1);
			transform: translateY(-2px);
		}
		.empty-state {
			text-align: center; padding: 40px; color: var(--md-on-surface-variant, #49454f);
		}
		.loading { text-align: center; padding: 20px; color: var(--md-on-surface-variant, #49454f); }
	</style>
</head>
<body>
	<!-- Particle Canvas Background -->
	<canvas id="particle-canvas" style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:0;pointer-events:none;"></canvas>

	<?php if (!empty($is_impersonating)): ?>
	<div class="impersonate-banner" id="impersonate-banner">
		<span>⚠ 当前正在以 <strong><?= htmlspecialchars($current_username ?? '', ENT_QUOTES, 'UTF-8') ?></strong> 身份模拟登录（管理员: <?= htmlspecialchars($admin_username ?? '', ENT_QUOTES, 'UTF-8') ?>）</span>
		<button id="btn-stop-impersonate">退出模拟</button>
	</div>
	<?php endif; ?>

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
						<rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect>
						<rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect>
					</svg>
				</div>
				<span class="nav-label">概览</span>
			</div>
			<div class="nav-item" data-view="images">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
						<circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline>
					</svg>
				</div>
				<span class="nav-label">图片管理</span>
			</div>
			<div class="nav-item" data-view="apikeys">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path>
					</svg>
				</div>
				<span class="nav-label">API 密钥</span>
			</div>
			<div class="nav-item" data-view="categories">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
					</svg>
				</div>
				<span class="nav-label">分类管理</span>
			</div>
			<div class="nav-item" data-view="settings">
				<div class="nav-icon">
					<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<circle cx="12" cy="12" r="3"></circle>
						<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
					</svg>
				</div>
				<span class="nav-label">个人设置</span>
			</div>
		</nav>
		<div class="sidebar-footer">
			<button class="btn btn-text" id="theme-toggle-btn" title="切换主题">深色模式</button>
			<div class="nav-item" id="btn-logout" style="color: var(--danger-color, #B3261E);">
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
			<h2 id="global-header-title">欢迎回来, <?= htmlspecialchars($current_username) ?></h2>
		</div>

		<!-- Dashboard Overview -->
		<div id="view-dashboard" class="view-section active" style="padding:0 24px 24px;overflow-y:auto;">
			<div class="quota-card">
				<h3 style="margin:0 0 4px;">存储空间</h3>
				<div class="quota-bar">
					<div class="quota-progress" style="width: <?= $quota_percent ?>%;"></div>
				</div>
				<div style="display:flex; justify-content:space-between; margin-top:8px; font-size:14px;">
					<span>已用: <?= $quota_percent ?>%</span>
					<span><?= $quota_text ?></span>
				</div>
			</div>
			<div class="stats-grid">
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-primary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
						</div>
						<div class="stat-label">图片总数</div>
					</div>
					<div class="stat-value"><?= $stats['count'] ?? 0 ?></div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-secondary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
						</div>
						<div class="stat-label">存储占用</div>
					</div>
					<div class="stat-value"><?= formatBytes($stats['size'] ?? 0) ?></div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-tertiary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
						</div>
						<div class="stat-label">分类数</div>
					</div>
					<div class="stat-value"><?= $category_count ?? 0 ?></div>
				</div>
				<div class="glass-card stat-card">
					<div class="stat-card-header">
						<div class="stat-icon stat-icon-primary">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
						</div>
						<div class="stat-label">个人主页</div>
					</div>
					<div style="margin-top:8px;"><a href="/u/<?= htmlspecialchars($current_username) ?>" style="color:var(--md-primary,#6750A4);font-size:14px;">/u/<?= htmlspecialchars($current_username) ?></a></div>
				</div>
			</div>
		</div>

		<!-- Images View -->
		<div id="view-images" class="view-section" style="padding:0 24px 24px;overflow-y:auto;">
			<div class="glass-card">
				<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:16px;">
					<h3 style="margin:0;">我的图片</h3>
					<div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
						<select id="filter-category" class="md-select" style="padding:8px 12px; border-radius:8px; font-size:14px;">
							<option value="">全部分类</option>
						</select>
						<select id="upload-category" class="md-select" style="padding:8px 12px; border-radius:8px; font-size:14px;">
							<option value="">上传到: 未分类</option>
						</select>
						<input type="file" id="image-upload-input" accept="image/*" style="display:none">
						<button class="btn btn-primary" id="btn-upload">上传图片</button>
					</div>
				</div>
				<div id="image-list" class="image-grid" style="grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px;">
					<div class="loading">加载中...</div>
				</div>
			</div>
		</div>

		<!-- API Keys View -->
		<div id="view-apikeys" class="view-section" style="padding:0 24px 24px;overflow-y:auto;">
			<div class="glass-card">
				<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
					<h3 style="margin:0;">API 密钥管理</h3>
					<button class="btn btn-primary" id="btn-create-key">新建密钥</button>
				</div>
				<div id="apikey-list">
					<div class="loading">加载中...</div>
				</div>
			</div>
		</div>

		<!-- Categories View -->
		<div id="view-categories" class="view-section" style="padding:0 24px 24px;overflow-y:auto;">
			<div class="glass-card">
				<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
					<h3 style="margin:0;">分类管理</h3>
					<button class="btn btn-primary" id="btn-show-create-cat">新建分类</button>
				</div>
				<div id="cat-create-form" style="display:none; margin-bottom:16px; padding:16px; background:var(--glass-bg, rgba(255,255,255,0.4)); backdrop-filter:blur(12px); border-radius:12px; border:1px solid rgba(255,255,255,0.3);">
					<div style="display:grid; gap:12px;">
						<input type="text" id="cat-name" class="md-input" placeholder="分类名称" style="padding:10px; border-radius:8px;">
						<input type="text" id="cat-slug" class="md-input" placeholder="标识 (英文, 如 wallpaper)" style="padding:10px; border-radius:8px;">
						<input type="text" id="cat-desc" class="md-input" placeholder="描述 (可选)" style="padding:10px; border-radius:8px;">
						<label style="font-size:14px;display:flex;align-items:center;gap:6px;"><input type="checkbox" id="cat-public" checked> 公开</label>
						<div style="display:flex; gap:8px;">
							<button class="btn btn-primary" id="btn-do-create-cat">创建</button>
							<button class="btn" id="btn-cancel-create-cat">取消</button>
						</div>
					</div>
				</div>
				<div id="cat-list">
					<div class="loading">加载中...</div>
				</div>
			</div>
		</div>

		<!-- Settings View -->
		<div id="view-settings" class="view-section" style="padding:0 24px 24px;overflow-y:auto;">
			<div class="glass-card" style="margin-bottom:24px;">
				<h3 style="margin:0 0 16px;">修改密码</h3>
				<div style="max-width:400px;">
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:12px;font-weight:600;color:var(--md-on-surface-variant,#666);margin-bottom:6px;text-transform:uppercase;letter-spacing:0.5px;">当前密码</label>
						<input type="password" id="set-old-pass" class="md-input" style="width:100%;padding:12px;border-radius:8px;" autocomplete="current-password">
					</div>
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:12px;font-weight:600;color:var(--md-on-surface-variant,#666);margin-bottom:6px;text-transform:uppercase;letter-spacing:0.5px;">新密码</label>
						<input type="password" id="set-new-pass" class="md-input" style="width:100%;padding:12px;border-radius:8px;" autocomplete="new-password">
						<div style="font-size:11px;color:var(--md-on-surface-variant,#888);margin-top:4px;">至少8位，需包含数字和特殊字符</div>
					</div>
					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:12px;font-weight:600;color:var(--md-on-surface-variant,#666);margin-bottom:6px;text-transform:uppercase;letter-spacing:0.5px;">确认新密码</label>
						<input type="password" id="set-confirm-pass" class="md-input" style="width:100%;padding:12px;border-radius:8px;" autocomplete="new-password">
					</div>
					<div id="settings-msg" style="display:none;padding:10px;border-radius:8px;margin-bottom:12px;font-size:14px;"></div>
					<button class="btn btn-primary" id="btn-change-pass">修改密码</button>
				</div>
			</div>
			<?php if (empty($is_impersonating)): ?>
			<div class="glass-card">
				<h3 style="margin:0 0 12px;color:var(--danger-color,#B3261E);">危险操作</h3>
				<p style="font-size:14px;color:var(--md-on-surface-variant,#666);margin-bottom:16px;">注销账号后，所有数据将被永久删除且无法恢复。</p>
				<button class="btn" id="btn-delete-account" style="background:var(--danger-color,#B3261E);color:#fff;">注销账号</button>
			</div>
			<?php endif; ?>
		</div>

	</div>

	<script nonce="<?= $nonce ?>">
	(function() {
		'use strict';
		var csrfToken = '<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>';
		var isImpersonating = <?= !empty($is_impersonating) ? 'true' : 'false' ?>;
		var viewNames = ['dashboard', 'images', 'apikeys', 'categories', 'settings'];
		var headerTitles = {
			dashboard: '欢迎回来, <?= htmlspecialchars($current_username, ENT_QUOTES, 'UTF-8') ?>',
			images: '图片管理',
			apikeys: 'API 密钥',
			categories: '分类管理',
			settings: '个人设置'
		};

		if (isImpersonating) { document.body.style.paddingTop = '44px'; }

		function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

		// === Theme Toggle ===
		var themeBtn = document.getElementById('theme-toggle-btn');
		function applyTheme(dark) {
			document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
			if (themeBtn) themeBtn.textContent = dark ? '浅色模式' : '深色模式';
			try { localStorage.setItem('picapi-theme', dark ? 'dark' : 'light'); } catch(e) {}
		}
		(function() {
			var saved = null;
			try { saved = localStorage.getItem('picapi-theme'); } catch(e) {}
			applyTheme(saved === 'dark');
		})();
		if (themeBtn) themeBtn.addEventListener('click', function() {
			var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
			applyTheme(!isDark);
		});

		// === Sidebar Toggle (Mobile) ===
		var sidebar = document.getElementById('sidebar');
		var overlay = document.getElementById('sidebar-overlay');
		var toggleBtn = document.getElementById('sidebar-toggle-btn');
		function closeSidebar() { if (sidebar) sidebar.classList.remove('open'); }
		if (toggleBtn) toggleBtn.addEventListener('click', function() { if (sidebar) sidebar.classList.toggle('open'); });
		if (overlay) overlay.addEventListener('click', closeSidebar);

		// === View Switcher ===
		function switchView(name) {
			document.querySelectorAll('.view-section').forEach(function(el) { el.classList.remove('active', 'entering'); });
			var target = document.getElementById('view-' + name);
			if (target) { target.classList.add('active', 'entering'); }
			document.querySelectorAll('.nav-rail .nav-item').forEach(function(el) { el.classList.remove('active'); });
			var idx = viewNames.indexOf(name);
			var navItems = document.querySelectorAll('.nav-rail .nav-item');
			if (idx >= 0 && idx < navItems.length) navItems[idx].classList.add('active');
			var titleEl = document.getElementById('global-header-title');
			if (titleEl) titleEl.textContent = headerTitles[name] || 'PicAPI';
			closeSidebar();
			if (name === 'images') { loadCategories(); loadImages(); }
			if (name === 'apikeys') { loadApiKeys(); }
			if (name === 'categories') { loadCatList(); }
		}
		document.querySelectorAll('.nav-item[data-view]').forEach(function(el) {
			el.addEventListener('click', function() { var v = this.getAttribute('data-view'); if (v) switchView(v); });
		});

		// === Logout ===
		var btnLogout = document.getElementById('btn-logout');
		if (btnLogout) btnLogout.addEventListener('click', function() { window.location.href = '/logout'; });

		// === Stop Impersonate ===
		var btnStopImp = document.getElementById('btn-stop-impersonate');
		if (btnStopImp) btnStopImp.addEventListener('click', function() {
			fetch('/api/admin/users/stop-impersonate', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken}, credentials:'same-origin' })
			.then(function(r){return r.json();}).then(function(d){ if(d.success) window.location.href='/imgadmin?view=users'; else alert('退出模拟失败: '+(d.error||'未知错误')); })
			.catch(function(){alert('网络错误，请重试');});
		});

		// === Upload ===
		var btnUpload = document.getElementById('btn-upload');
		var uploadInput = document.getElementById('image-upload-input');
		if (btnUpload && uploadInput) {
			btnUpload.addEventListener('click', function() { uploadInput.click(); });
			uploadInput.addEventListener('change', function() { handleUpload(this); });
		}
		var filterCat = document.getElementById('filter-category');
		if (filterCat) filterCat.addEventListener('change', function() { loadImages(); });

		// === API Key Buttons ===
		var btnCreateKey = document.getElementById('btn-create-key');
		if (btnCreateKey) btnCreateKey.addEventListener('click', createApiKey);

		// === Category Buttons ===
		var btnShowCat = document.getElementById('btn-show-create-cat');
		if (btnShowCat) btnShowCat.addEventListener('click', function() {
			var f = document.getElementById('cat-create-form'); if(f) { f.style.display='block'; }
			var n=document.getElementById('cat-name'),s=document.getElementById('cat-slug'),d=document.getElementById('cat-desc');
			if(n)n.value='';if(s)s.value='';if(d)d.value='';
		});
		var btnDoCat = document.getElementById('btn-do-create-cat');
		if (btnDoCat) btnDoCat.addEventListener('click', doCreateCategory);
		var btnCancelCat = document.getElementById('btn-cancel-create-cat');
		if (btnCancelCat) btnCancelCat.addEventListener('click', function() { document.getElementById('cat-create-form').style.display='none'; });

		// === Settings Buttons ===
		var btnChangePass = document.getElementById('btn-change-pass');
		if (btnChangePass) btnChangePass.addEventListener('click', changePassword);
		var btnDeleteAccount = document.getElementById('btn-delete-account');
		if (btnDeleteAccount) btnDeleteAccount.addEventListener('click', deleteAccount);

		// === API Key Functions ===
		async function loadApiKeys() {
			var container = document.getElementById('apikey-list'); if (!container) return;
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				var res = await fetch('/api/user/keys');
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) { container.innerHTML = '<div class="empty-state">暂无 API 密钥</div>'; return; }
					container.innerHTML = data.data.map(function(key) {
						return '<div class="api-key-item"><div><strong>' + esc(key.name) + '</strong>'
							+ '<div style="font-size:12px;color:var(--md-on-surface-variant,#666);">创建于: ' + esc(key.created_at) + '</div>'
							+ '<div class="api-key-value">' + esc(key.api_key) + '</div></div>'
							+ '<button class="btn" style="color:var(--danger-color,#B3261E);background:none;border:none;" data-revoke-id="' + key.id + '">撤销</button></div>';
					}).join('');
					container.querySelectorAll('[data-revoke-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { revokeKey(this.getAttribute('data-revoke-id')); });
					});
				} else { container.innerHTML = '<div class="empty-state">加载失败</div>'; }
			} catch (e) { container.innerHTML = '<div class="empty-state">网络错误</div>'; }
		}

		async function createApiKey() {
			var name = prompt('请输入密钥名称 (如: My App)'); if (!name) return;
			try {
				var fd = new FormData(); fd.append('name', name); fd.append('csrf_token', csrfToken);
				var res = await fetch('/api/user/keys', { method:'POST', headers:{'X-CSRF-Token':csrfToken}, body:fd });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') { prompt('创建成功！请立即复制您的 API 密钥：', data.data?.key ?? ''); loadApiKeys(); }
				else alert('创建失败: ' + (data.message || '未知错误'));
			} catch (e) { alert('网络错误'); }
		}

		async function revokeKey(id) {
			if (!confirm('确定要撤销此密钥吗？此操作不可恢复。')) return;
			try {
				var res = await fetch('/api/user/keys/' + id, { method:'DELETE', headers:{'X-CSRF-Token':csrfToken} });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') loadApiKeys(); else alert('撤销失败');
			} catch (e) { alert('网络错误'); }
		}

		// === Image Functions ===
		async function loadImages() {
			var container = document.getElementById('image-list'); if (!container) return;
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				var catEl = document.getElementById('filter-category');
				var catFilter = catEl ? catEl.value : '';
				var url = '/api/user/images?limit=50' + (catFilter ? '&category_id=' + catFilter : '');
				var res = await fetch(url);
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) { container.innerHTML = '<div class="empty-state">暂无图片</div>'; return; }
					container.innerHTML = data.data.map(function(img) {
						return '<div class="image-card-user">'
							+ '<div style="height:150px;background:var(--md-surface-variant,#f5f5f5);display:flex;align-items:center;justify-content:center;">'
							+ '<img src="/uploads/' + esc(img.path || '') + '" style="max-width:100%;max-height:100%;object-fit:contain;" loading="lazy" alt="' + esc(img.original_name || '') + '">'
							+ '</div><div style="padding:8px;">'
							+ '<div style="font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(img.original_name || '') + '</div>'
							+ '<button class="btn" style="color:var(--danger-color,#B3261E);background:none;border:none;width:100%;font-size:13px;padding:4px;" data-delete-hash="' + esc(img.hash || '') + '">删除</button>'
							+ '</div></div>';
					}).join('');
					container.querySelectorAll('[data-delete-hash]').forEach(function(btn) {
						btn.addEventListener('click', function() { deleteImage(this.getAttribute('data-delete-hash')); });
					});
				} else { container.innerHTML = '<div class="empty-state">加载失败</div>'; }
			} catch (e) { container.innerHTML = '<div class="empty-state">网络错误</div>'; }
		}

		async function deleteImage(hash) {
			if (!hash || !confirm('确定要删除此图片吗？')) return;
			try {
				var res = await fetch('/api/user/images/' + hash, { method:'DELETE', headers:{'X-CSRF-Token':csrfToken} });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') loadImages(); else alert('删除失败: ' + (data.message || '未知错误'));
			} catch (e) { alert('网络错误'); }
		}

		async function loadCategories() {
			try {
				var res = await fetch('/api/user/categories'); if (!res.ok) return;
				var data = await res.json();
				if (data.status === 'success' && Array.isArray(data.data)) {
					var opts = data.data.map(function(c) { return '<option value="' + c.id + '">' + esc(c.name || '') + '</option>'; }).join('');
					var uploadEl = document.getElementById('upload-category');
					var filterEl = document.getElementById('filter-category');
					if (uploadEl) uploadEl.innerHTML = '<option value="">上传到: 未分类</option>' + opts;
					if (filterEl) filterEl.innerHTML = '<option value="">全部分类</option>' + opts;
				}
			} catch (e) {}
		}

		async function handleUpload(input) {
			if (!input || !input.files || !input.files[0]) return;
			var file = input.files[0]; var fd = new FormData(); fd.append('image', file);
			var catEl = document.getElementById('upload-category'); var catId = catEl ? catEl.value : '';
			if (catId) fd.append('category_id', catId);
			var btn = document.getElementById('btn-upload'); var origText = '';
			if (btn) { origText = btn.textContent; btn.textContent = '上传中...'; btn.disabled = true; }
			try {
				var res = await fetch('/api/user/images', { method:'POST', headers:{'X-CSRF-Token':csrfToken}, body:fd });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') loadImages(); else alert('上传失败: ' + (data.message || '未知错误'));
			} catch (e) { alert('上传出错'); }
			finally { if (btn) { btn.textContent = origText; btn.disabled = false; } input.value = ''; }
		}

		// === Category Functions ===
		async function loadCatList() {
			var container = document.getElementById('cat-list'); if (!container) return;
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				var res = await fetch('/api/user/categories');
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) { container.innerHTML = '<div class="empty-state">暂无分类</div>'; return; }
					container.innerHTML = data.data.map(function(c) {
						return '<div class="api-key-item"><div>'
							+ '<strong>' + esc(c.name || '') + '</strong>'
							+ '<span style="font-size:12px;color:var(--md-on-surface-variant,#888);margin-left:8px;">/' + esc(c.slug || '') + '</span>'
							+ '<div style="font-size:12px;color:var(--md-on-surface-variant,#666);">' + esc(c.description || '') + ' · ' + (c.image_count || 0) + ' 张 · ' + (c.is_public == 1 ? '公开' : '私有') + '</div>'
							+ '</div><div style="display:flex;gap:8px;">'
							+ '<button class="btn" style="background:none;border:none;font-size:13px;" data-toggle-id="' + c.id + '">' + (c.is_public == 1 ? '设为私有' : '设为公开') + '</button>'
							+ '<button class="btn" style="background:none;border:none;color:var(--danger-color,#B3261E);font-size:13px;" data-del-cat-id="' + c.id + '">删除</button>'
							+ '</div></div>';
					}).join('');
					container.querySelectorAll('[data-toggle-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { toggleCat(this.getAttribute('data-toggle-id')); });
					});
					container.querySelectorAll('[data-del-cat-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { deleteCat(this.getAttribute('data-del-cat-id')); });
					});
				}
			} catch (e) { container.innerHTML = '<div class="empty-state">加载失败</div>'; }
		}

		async function doCreateCategory() {
			var n=document.getElementById('cat-name'),s=document.getElementById('cat-slug'),d=document.getElementById('cat-desc'),p=document.getElementById('cat-public');
			var name=n?n.value.trim():'',slug=s?s.value.trim():'',desc=d?d.value.trim():'',isPublic=p?p.checked:true;
			if (!name||!slug) { alert('名称和标识不能为空'); return; }
			try {
				var res = await fetch('/api/user/categories', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken}, body:JSON.stringify({name:name,slug:slug,description:desc,is_public:isPublic}) });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') { document.getElementById('cat-create-form').style.display='none'; loadCatList(); }
				else alert(data.message || '创建失败');
			} catch (e) { alert('网络错误'); }
		}

		async function toggleCat(id) {
			if (!id) return;
			try {
				var res = await fetch('/api/user/categories/' + id + '/toggle', { method:'POST', headers:{'X-CSRF-Token':csrfToken} });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') loadCatList();
			} catch (e) { alert('操作失败'); }
		}

		async function deleteCat(id) {
			if (!id || !confirm('删除分类后，其中的图片将变为未分类。确定？')) return;
			try {
				var res = await fetch('/api/user/categories/' + id, { method:'DELETE', headers:{'X-CSRF-Token':csrfToken} });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') loadCatList(); else alert(data.message || '删除失败');
			} catch (e) { alert('网络错误'); }
		}

		// === Settings Functions ===
		function showSettingsMsg(text, isError) {
			var el = document.getElementById('settings-msg'); if (!el) return;
			el.style.display = 'block';
			el.style.background = isError ? 'rgba(255,77,79,0.1)' : 'rgba(27,94,32,0.1)';
			el.style.color = isError ? 'var(--danger-color,#B3261E)' : '#1B5E20';
			el.textContent = text;
		}

		async function changePassword() {
			var oldP=document.getElementById('set-old-pass'),newP=document.getElementById('set-new-pass'),confP=document.getElementById('set-confirm-pass');
			if(!oldP||!newP||!confP)return;
			var o=oldP.value,n=newP.value,c=confP.value;
			if(!o||!n||!c){showSettingsMsg('请填写所有密码字段',true);return;}
			if(n.length<8){showSettingsMsg('新密码至少8位',true);return;}
			if(n!==c){showSettingsMsg('两次新密码不一致',true);return;}
			try {
				var res = await fetch('/api/user/password', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken}, body:JSON.stringify({old_password:o,new_password:n}) });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') { showSettingsMsg('密码修改成功',false); oldP.value='';newP.value='';confP.value=''; }
				else showSettingsMsg(data.message || '修改失败', true);
			} catch (e) { showSettingsMsg('网络错误', true); }
		}

		async function deleteAccount() {
			var password = prompt('请输入密码确认注销账号（此操作不可恢复）：'); if (!password) return;
			if (!confirm('最后确认：注销后所有数据将永久删除，确定继续？')) return;
			try {
				var res = await fetch('/api/user/account/delete', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken}, body:JSON.stringify({password:password}) });
				if (!res.ok) throw new Error('HTTP ' + res.status);
				var data = await res.json();
				if (data.status === 'success') { alert('账号已注销'); window.location.href = '/login'; }
				else alert(data.message || '注销失败');
			} catch (e) { alert('网络错误'); }
		}
	})();
	</script>

	<!-- Particle Background -->
	<script nonce="<?= $nonce ?>">
	(function(){
		var c=document.getElementById('particle-canvas');if(!c)return;
		var ctx=c.getContext('2d');if(!ctx)return;
		var particles=[];var maxP=30;
		function resize(){c.width=window.innerWidth;c.height=window.innerHeight;}
		resize();window.addEventListener('resize',resize);
		function Particle(){this.x=Math.random()*c.width;this.y=Math.random()*c.height;this.vx=(Math.random()-0.5)*0.3;this.vy=(Math.random()-0.5)*0.3;this.r=Math.random()*2+1;this.o=Math.random()*0.3+0.1;}
		for(var i=0;i<maxP;i++)particles.push(new Particle());
		function draw(){ctx.clearRect(0,0,c.width,c.height);
			var isDark=document.documentElement.getAttribute('data-theme')==='dark';
			var color=isDark?'255,255,255':'103,80,164';
			particles.forEach(function(p){ctx.beginPath();ctx.arc(p.x,p.y,p.r,0,Math.PI*2);ctx.fillStyle='rgba('+color+','+p.o+')';ctx.fill();p.x+=p.vx;p.y+=p.vy;if(p.x<0||p.x>c.width)p.vx*=-1;if(p.y<0||p.y>c.height)p.vy*=-1;});
			requestAnimationFrame(draw);
		}
		draw();
	})();
	</script>
</body>
</html>
