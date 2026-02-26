<?php
// User Dashboard
$current_username = $current_username ?? 'User';
$quota_total = $quota ?? 0;
$quota_used = $stats['size'] ?? 0;
$quota_percent = ($quota_total > 0) ? min(100, round(($quota_used / $quota_total) * 100)) : 0;
$quota_text = ($quota_total > 0) ? formatBytes($quota_used) . ' / ' . formatBytes($quota_total) : formatBytes($quota_used) . ' / 无限制';

function formatBytes($bytes, $precision = 2) {
	$units = ['B', 'KB', 'MB', 'GB', 'TB'];
	$bytes = max($bytes, 0);
	$pow = floor(($bytes ? log($bytes) : 0) / log(1024));
	$pow = min($pow, count($units) - 1);
	$bytes /= pow(1024, $pow);
	return round($bytes, $precision) . ' ' . $units[$pow];
}
$nonce = \App\Core\SecurityMiddleware::getCspNonce();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>用户中心 - PicAPI</title>
	<link rel="stylesheet" href="/assets/css/admin/styles.css">
	<style nonce="<?= $nonce ?>">
		.quota-card {
			background: linear-gradient(135deg, #6750A4, #9c27b0);
			color: white;
			padding: 24px;
			border-radius: 16px;
			margin-bottom: 24px;
		}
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
			background: var(--surface-container);
			padding: 16px;
			border-radius: 12px;
			margin-bottom: 12px;
			display: flex;
			justify-content: space-between;
			align-items: center;
		}
		.api-key-value {
			font-family: monospace;
			background: var(--surface-variant);
			padding: 4px 8px;
			border-radius: 4px;
			margin-left: 8px;
		}
		.view-section { display: none; }
		.view-section.active { display: block; animation: fadeIn 0.3s ease; }
		@keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
		.impersonate-banner {
			position: fixed;
			top: 0;
			left: 0;
			right: 0;
			z-index: 9999;
			background: #d32f2f;
			color: #fff;
			padding: 10px 24px;
			display: flex;
			align-items: center;
			justify-content: space-between;
			font-size: 14px;
		}
		.impersonate-banner button {
			background: #fff;
			color: #d32f2f;
			border: none;
			padding: 6px 16px;
			border-radius: 6px;
			cursor: pointer;
			font-weight: 600;
		}
	</style>
</head>
<body>
	<?php if (!empty($is_impersonating)): ?>
	<div class="impersonate-banner" id="impersonate-banner">
		<span>⚠ 当前正在以 <strong><?= htmlspecialchars($current_username ?? '', ENT_QUOTES, 'UTF-8') ?></strong> 身份模拟登录（管理员: <?= htmlspecialchars($admin_username ?? '', ENT_QUOTES, 'UTF-8') ?>）</span>
		<button id="btn-stop-impersonate">退出模拟</button>
	</div>
	<?php endif; ?>
	<div class="sidebar">
		<div class="logo">
			<div class="logo-icon">P</div>
			<span>PicAPI</span>
		</div>
		<nav class="nav-rail">
			<div class="nav-item active" data-view="dashboard">
				<span class="nav-label">概览</span>
			</div>
			<div class="nav-item" data-view="images">
				<span class="nav-label">图片管理</span>
			</div>
			<div class="nav-item" data-view="apikeys">
				<span class="nav-label">API 密钥</span>
			</div>
			<div class="nav-item" data-view="categories">
				<span class="nav-label">分类管理</span>
			</div>
			<div class="nav-item" data-view="settings">
				<span class="nav-label">个人设置</span>
			</div>
		</nav>
		<div class="sidebar-footer">
			<div class="nav-item" id="btn-logout" style="color: #B3261E;">
				<span class="nav-label">退出登录</span>
			</div>
		</div>
	</div>

	<div class="main-content">
		<div class="view-header">
			<h2>欢迎回来, <?= htmlspecialchars($current_username) ?></h2>
		</div>

		<div id="view-dashboard" class="view-section active">
			<div class="quota-card">
				<h3>存储空间</h3>
				<div class="quota-bar">
					<div class="quota-progress" style="width: <?= $quota_percent ?>%;"></div>
				</div>
				<div style="display:flex; justify-content:space-between; margin-top:8px; font-size:14px;">
					<span>已用: <?= $quota_percent ?>%</span>
					<span><?= $quota_text ?></span>
				</div>
			</div>
			<div class="grid-layout" style="grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap:16px;">
				<div class="card"><h3>图片总数</h3><div class="stat-value"><?= $stats['count'] ?? 0 ?></div></div>
				<div class="card"><h3>存储占用</h3><div class="stat-value"><?= formatBytes($stats['size'] ?? 0) ?></div></div>
				<div class="card"><h3>分类数</h3><div class="stat-value"><?= $category_count ?? 0 ?></div></div>
				<div class="card"><h3>个人主页</h3><div style="margin-top:8px;"><a href="/u/<?= htmlspecialchars($current_username) ?>" style="color:#6750A4;">/u/<?= htmlspecialchars($current_username) ?></a></div></div>
			</div>
		</div>

		<div id="view-images" class="view-section">
			<div class="card">
				<div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
					<h3>我的图片</h3>
					<div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
						<select id="filter-category" style="padding:8px 12px; border-radius:8px; border:1px solid var(--outline-variant, #ccc); background:var(--surface-container, #fff); font-size:14px;">
							<option value="">全部分类</option>
						</select>
						<select id="upload-category" style="padding:8px 12px; border-radius:8px; border:1px solid var(--outline-variant, #ccc); background:var(--surface-container, #fff); font-size:14px;">
							<option value="">上传到: 未分类</option>
						</select>
						<input type="file" id="image-upload-input" accept="image/*" style="display:none">
						<button class="btn btn-primary" id="btn-upload">上传图片</button>
					</div>
				</div>
				<div id="image-list" class="grid-layout" style="grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 16px; margin-top: 16px;">
					<div class="loading-spinner">加载中...</div>
				</div>
			</div>
		</div>

		<div id="view-apikeys" class="view-section">
			<div class="card">
				<div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
					<h3>API 密钥管理</h3>
					<button class="btn btn-primary" id="btn-create-key">新建密钥</button>
				</div>
				<div id="apikey-list" style="margin-top: 16px;">
					<div class="loading-spinner">加载中...</div>
				</div>
			</div>
		</div>

		<div id="view-categories" class="view-section">
			<div class="card">
				<div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
					<h3>分类管理</h3>
					<button class="btn btn-primary" id="btn-show-create-cat">新建分类</button>
				</div>
				<div id="cat-create-form" style="display:none; margin-top:16px; padding:16px; background:var(--surface-container,#f5f5f5); border-radius:12px;">
					<div style="display:grid; gap:12px;">
						<input type="text" id="cat-name" placeholder="分类名称" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
						<input type="text" id="cat-slug" placeholder="标识 (英文, 如 wallpaper)" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
						<input type="text" id="cat-desc" placeholder="描述 (可选)" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
						<label style="font-size:14px;"><input type="checkbox" id="cat-public" checked> 公开</label>
						<div style="display:flex; gap:8px;">
							<button class="btn btn-primary" id="btn-do-create-cat">创建</button>
							<button class="btn btn-tonal" id="btn-cancel-create-cat">取消</button>
						</div>
					</div>
				</div>
				<div id="cat-list" style="margin-top:16px;">
					<div class="loading-spinner">加载中...</div>
				</div>
			</div>
		</div>

		<div id="view-settings" class="view-section">
			<div class="card">
				<h3>修改密码</h3>
				<div style="max-width:400px; margin-top:16px;">
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:13px;color:#666;margin-bottom:4px;">当前密码</label>
						<input type="password" id="set-old-pass" style="width:100%;padding:10px;border:1px solid #ccc;border-radius:8px;" autocomplete="current-password">
					</div>
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:13px;color:#666;margin-bottom:4px;">新密码</label>
						<input type="password" id="set-new-pass" style="width:100%;padding:10px;border:1px solid #ccc;border-radius:8px;" autocomplete="new-password">
						<div style="font-size:12px;color:#888;margin-top:4px;">至少8位，需包含数字和特殊字符</div>
					</div>
					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:13px;color:#666;margin-bottom:4px;">确认新密码</label>
						<input type="password" id="set-confirm-pass" style="width:100%;padding:10px;border:1px solid #ccc;border-radius:8px;" autocomplete="new-password">
					</div>
					<div id="settings-msg" style="display:none;padding:10px;border-radius:8px;margin-bottom:12px;font-size:14px;"></div>
					<button class="btn btn-primary" id="btn-change-pass">修改密码</button>
				</div>
			</div>
			<?php if (empty($is_impersonating)): ?>
			<div class="card" style="margin-top:24px;">
				<h3 style="color:#B3261E;">危险操作</h3>
				<p style="font-size:14px;color:#666;margin:12px 0;">注销账号后，所有数据将被永久删除且无法恢复。</p>
				<button class="btn" id="btn-delete-account" style="background:#B3261E;color:#fff;">注销账号</button>
			</div>
			<?php endif; ?>
		</div>
	</div>

	<script nonce="<?= $nonce ?>">
	(function() {
		'use strict';
		const csrfToken = '<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>';
		const isImpersonating = <?= !empty($is_impersonating) ? 'true' : 'false' ?>;

		// Adjust body padding for impersonation banner
		if (isImpersonating) {
			document.body.style.paddingTop = '44px';
		}

		function esc(s) {
			const d = document.createElement('div');
			d.textContent = s;
			return d.innerHTML;
		}

		// View Switcher
		function switchView(viewName) {
			document.querySelectorAll('.view-section').forEach(function(el) {
				el.classList.remove('active');
			});
			const target = document.getElementById('view-' + viewName);
			if (target) {
				target.classList.add('active');
			}
			document.querySelectorAll('.nav-rail .nav-item').forEach(function(el) {
				el.classList.remove('active');
			});
			const views = ['dashboard', 'images', 'apikeys', 'categories', 'settings'];
			const idx = views.indexOf(viewName);
			const navItems = document.querySelectorAll('.nav-rail .nav-item');
			if (idx >= 0 && idx < navItems.length) {
				navItems[idx].classList.add('active');
			}
			if (viewName === 'images') { loadCategories(); loadImages(); }
			if (viewName === 'apikeys') { loadApiKeys(); }
			if (viewName === 'categories') { loadCatList(); }
		}

		// Nav click handlers
		document.querySelectorAll('.nav-item[data-view]').forEach(function(el) {
			el.addEventListener('click', function() {
				const view = this.getAttribute('data-view');
				if (view) { switchView(view); }
			});
		});

		// Logout
		const btnLogout = document.getElementById('btn-logout');
		if (btnLogout) {
			btnLogout.addEventListener('click', function() {
				window.location.href = '/logout';
			});
		}

		// Stop impersonate
		const btnStopImp = document.getElementById('btn-stop-impersonate');
		if (btnStopImp) {
			btnStopImp.addEventListener('click', function() {
				fetch('/api/admin/users/stop-impersonate', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
					credentials: 'same-origin'
				})
				.then(function(res) { return res.json(); })
				.then(function(data) {
					if (data.success) {
						window.location.href = '/imgadmin?view=users';
					} else {
						console.error('退出模拟失败:', data.error || 'unknown');
						alert('退出模拟失败: ' + (data.error || '未知错误'));
					}
				})
				.catch(function(err) {
					console.error('退出模拟请求失败:', err);
					alert('网络错误，请重试');
				});
			});
		}

		// Upload button
		const btnUpload = document.getElementById('btn-upload');
		const uploadInput = document.getElementById('image-upload-input');
		if (btnUpload && uploadInput) {
			btnUpload.addEventListener('click', function() { uploadInput.click(); });
			uploadInput.addEventListener('change', function() { handleUpload(this); });
		}

		// Filter category change
		const filterCat = document.getElementById('filter-category');
		if (filterCat) {
			filterCat.addEventListener('change', function() { loadImages(); });
		}

		// API key create
		const btnCreateKey = document.getElementById('btn-create-key');
		if (btnCreateKey) {
			btnCreateKey.addEventListener('click', createApiKey);
		}

		// Category buttons
		const btnShowCat = document.getElementById('btn-show-create-cat');
		if (btnShowCat) {
			btnShowCat.addEventListener('click', showCreateCategory);
		}
		const btnDoCat = document.getElementById('btn-do-create-cat');
		if (btnDoCat) {
			btnDoCat.addEventListener('click', doCreateCategory);
		}
		const btnCancelCat = document.getElementById('btn-cancel-create-cat');
		if (btnCancelCat) {
			btnCancelCat.addEventListener('click', function() {
				document.getElementById('cat-create-form').style.display = 'none';
			});
		}

		// API Key Functions
		async function loadApiKeys() {
			const container = document.getElementById('apikey-list');
			if (!container) { return; }
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				const res = await fetch('/api/user/keys');
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) {
						container.innerHTML = '<div class="empty-state">暂无 API 密钥</div>';
						return;
					}
					container.innerHTML = data.data.map(function(key) {
						return '<div class="api-key-item"><div><strong>' + esc(key.name) + '</strong>'
							+ '<div style="font-size:12px;color:#666;">创建于: ' + esc(key.created_at) + '</div>'
							+ '<div class="api-key-value">' + esc(key.api_key) + '</div></div>'
							+ '<button class="btn btn-text" style="color:#B3261E;" data-revoke-id="' + key.id + '">撤销</button></div>';
					}).join('');
					container.querySelectorAll('[data-revoke-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { revokeKey(this.getAttribute('data-revoke-id')); });
					});
				} else {
					container.innerHTML = '<div class="error">加载失败</div>';
				}
			} catch (e) {
				console.error('loadApiKeys failed:', e);
				container.innerHTML = '<div class="error">网络错误</div>';
			}
		}

		async function createApiKey() {
			const name = prompt('请输入密钥名称 (如: My App)');
			if (!name) { return; }
			try {
				const formData = new FormData();
				formData.append('name', name);
				formData.append('csrf_token', csrfToken);
				const res = await fetch('/api/user/keys', {
					method: 'POST',
					headers: { 'X-CSRF-Token': csrfToken },
					body: formData
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					prompt('创建成功！请立即复制您的 API 密钥，它将不再显示：', data.data?.key ?? '');
					loadApiKeys();
				} else {
					alert('创建失败: ' + (data.message || '未知错误'));
				}
			} catch (e) {
				console.error('createApiKey failed:', e);
				alert('网络错误');
			}
		}

		async function revokeKey(id) {
			if (!confirm('确定要撤销此密钥吗？此操作不可恢复。')) { return; }
			try {
				const res = await fetch('/api/user/keys/' + id, {
					method: 'DELETE',
					headers: { 'X-CSRF-Token': csrfToken }
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') { loadApiKeys(); }
				else { alert('撤销失败'); }
			} catch (e) {
				console.error('revokeKey failed:', e);
				alert('网络错误');
			}
		}

		// Image Functions
		async function loadImages() {
			const container = document.getElementById('image-list');
			if (!container) { return; }
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				const catEl = document.getElementById('filter-category');
				const catFilter = catEl ? catEl.value : '';
				const url = '/api/user/images?limit=50' + (catFilter ? '&category_id=' + catFilter : '');
				const res = await fetch(url);
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) {
						container.innerHTML = '<div class="empty-state">暂无图片</div>';
						return;
					}
					container.innerHTML = data.data.map(function(img) {
						return '<div class="image-card" style="border:1px solid #eee;border-radius:8px;overflow:hidden;">'
							+ '<div style="height:150px;background:#f5f5f5;display:flex;align-items:center;justify-content:center;">'
							+ '<img src="/uploads/' + esc(img.path || '') + '" style="max-width:100%;max-height:100%;object-fit:contain;" loading="lazy" alt="' + esc(img.original_name || '') + '">'
							+ '</div><div style="padding:8px;">'
							+ '<div style="font-size:12px;">' + esc(img.original_name || '') + '</div>'
							+ '<button class="btn btn-text btn-sm" style="color:#B3261E;width:100%;" data-delete-hash="' + esc(img.hash || '') + '">删除</button>'
							+ '</div></div>';
					}).join('');
					container.querySelectorAll('[data-delete-hash]').forEach(function(btn) {
						btn.addEventListener('click', function() {
							deleteImage(this.getAttribute('data-delete-hash'));
						});
					});
				} else {
					container.innerHTML = '<div class="error">加载失败</div>';
				}
			} catch (e) {
				console.error('loadImages failed:', e);
				container.innerHTML = '<div class="error">网络错误</div>';
			}
		}

		async function deleteImage(hash) {
			if (!hash || !confirm('确定要删除此图片吗？')) { return; }
			try {
				const res = await fetch('/api/user/images/' + hash, {
					method: 'DELETE',
					headers: { 'X-CSRF-Token': csrfToken }
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					loadImages();
				} else {
					alert('删除失败: ' + (data.message || '未知错误'));
				}
			} catch (e) {
				console.error('deleteImage failed:', e);
				alert('网络错误');
			}
		}

		async function loadCategories() {
			try {
				const res = await fetch('/api/user/categories');
				if (!res.ok) { return; }
				const data = await res.json();
				if (data.status === 'success' && Array.isArray(data.data)) {
					const opts = data.data.map(function(c) {
						return '<option value="' + c.id + '">' + esc(c.name || '') + '</option>';
					}).join('');
					const uploadEl = document.getElementById('upload-category');
					const filterEl = document.getElementById('filter-category');
					if (uploadEl) { uploadEl.innerHTML = '<option value="">上传到: 未分类</option>' + opts; }
					if (filterEl) { filterEl.innerHTML = '<option value="">全部分类</option>' + opts; }
				}
			} catch (e) {
				console.error('loadCategories failed:', e);
			}
		}

		// Category Management
		async function loadCatList() {
			const container = document.getElementById('cat-list');
			if (!container) { return; }
			container.innerHTML = '<div class="loading">加载中...</div>';
			try {
				const res = await fetch('/api/user/categories');
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					if (!data.data || data.data.length === 0) {
						container.innerHTML = '<div class="empty-state">暂无分类</div>';
						return;
					}
					container.innerHTML = data.data.map(function(c) {
						return '<div class="api-key-item"><div>'
							+ '<strong>' + esc(c.name || '') + '</strong>'
							+ '<span style="font-size:12px;color:#888;margin-left:8px;">/' + esc(c.slug || '') + '</span>'
							+ '<div style="font-size:12px;color:#666;">' + esc(c.description || '') + ' · ' + (c.image_count || 0) + ' 张 · ' + (c.is_public == 1 ? '公开' : '私有') + '</div>'
							+ '</div><div style="display:flex;gap:8px;">'
							+ '<button class="btn btn-text" data-toggle-id="' + c.id + '">' + (c.is_public == 1 ? '设为私有' : '设为公开') + '</button>'
							+ '<button class="btn btn-text" style="color:#B3261E;" data-del-cat-id="' + c.id + '">删除</button>'
							+ '</div></div>';
					}).join('');
					container.querySelectorAll('[data-toggle-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { toggleCat(this.getAttribute('data-toggle-id')); });
					});
					container.querySelectorAll('[data-del-cat-id]').forEach(function(btn) {
						btn.addEventListener('click', function() { deleteCat(this.getAttribute('data-del-cat-id')); });
					});
				}
			} catch (e) {
				console.error('loadCatList failed:', e);
				container.innerHTML = '<div class="error">加载失败</div>';
			}
		}

		function showCreateCategory() {
			const form = document.getElementById('cat-create-form');
			if (!form) { return; }
			form.style.display = 'block';
			const nameEl = document.getElementById('cat-name');
			const slugEl = document.getElementById('cat-slug');
			const descEl = document.getElementById('cat-desc');
			if (nameEl) { nameEl.value = ''; }
			if (slugEl) { slugEl.value = ''; }
			if (descEl) { descEl.value = ''; }
		}

		async function doCreateCategory() {
			const nameEl = document.getElementById('cat-name');
			const slugEl = document.getElementById('cat-slug');
			const descEl = document.getElementById('cat-desc');
			const pubEl = document.getElementById('cat-public');
			const name = nameEl ? nameEl.value.trim() : '';
			const slug = slugEl ? slugEl.value.trim() : '';
			const desc = descEl ? descEl.value.trim() : '';
			const isPublic = pubEl ? pubEl.checked : true;
			if (!name || !slug) { alert('名称和标识不能为空'); return; }
			try {
				const res = await fetch('/api/user/categories', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
					body: JSON.stringify({ name: name, slug: slug, description: desc, is_public: isPublic })
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					document.getElementById('cat-create-form').style.display = 'none';
					loadCatList();
				} else {
					alert(data.message || '创建失败');
				}
			} catch (e) {
				console.error('doCreateCategory failed:', e);
				alert('网络错误');
			}
		}

		async function toggleCat(id) {
			if (!id) { return; }
			try {
				const res = await fetch('/api/user/categories/' + id + '/toggle', {
					method: 'POST',
					headers: { 'X-CSRF-Token': csrfToken }
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') { loadCatList(); }
			} catch (e) {
				console.error('toggleCat failed:', e);
				alert('操作失败');
			}
		}

		async function deleteCat(id) {
			if (!id || !confirm('删除分类后，其中的图片将变为未分类。确定？')) { return; }
			try {
				const res = await fetch('/api/user/categories/' + id, {
					method: 'DELETE',
					headers: { 'X-CSRF-Token': csrfToken }
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') { loadCatList(); }
				else { alert(data.message || '删除失败'); }
			} catch (e) {
				console.error('deleteCat failed:', e);
				alert('网络错误');
			}
		}

		async function handleUpload(input) {
			if (!input || !input.files || !input.files[0]) { return; }
			const file = input.files[0];
			const formData = new FormData();
			formData.append('image', file);
			const catEl = document.getElementById('upload-category');
			const catId = catEl ? catEl.value : '';
			if (catId) { formData.append('category_id', catId); }
			const btn = document.getElementById('btn-upload');
			let originalText = '';
			if (btn) {
				originalText = btn.textContent;
				btn.textContent = '上传中...';
				btn.disabled = true;
			}
			try {
				const res = await fetch('/api/user/images', {
					method: 'POST',
					headers: { 'X-CSRF-Token': csrfToken },
					body: formData
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					loadImages();
				} else {
					alert('上传失败: ' + (data.message || '未知错误'));
				}
			} catch (e) {
				console.error('handleUpload failed:', e);
				alert('上传出错');
			} finally {
				if (btn) {
					btn.textContent = originalText;
					btn.disabled = false;
				}
				input.value = '';
			}
		}

		// Settings: Change Password
		const btnChangePass = document.getElementById('btn-change-pass');
		if (btnChangePass) {
			btnChangePass.addEventListener('click', changePassword);
		}

		function showSettingsMsg(text, isError) {
			const el = document.getElementById('settings-msg');
			if (!el) { return; }
			el.style.display = 'block';
			el.style.background = isError ? '#F9DEDC' : '#D7F5E3';
			el.style.color = isError ? '#B3261E' : '#1B5E20';
			el.textContent = text;
		}

		async function changePassword() {
			const oldPass = document.getElementById('set-old-pass');
			const newPass = document.getElementById('set-new-pass');
			const confirmPass = document.getElementById('set-confirm-pass');
			if (!oldPass || !newPass || !confirmPass) { return; }

			const oldVal = oldPass.value;
			const newVal = newPass.value;
			const confirmVal = confirmPass.value;

			if (!oldVal || !newVal || !confirmVal) {
				showSettingsMsg('请填写所有密码字段', true);
				return;
			}
			if (newVal.length < 8) {
				showSettingsMsg('新密码至少8位', true);
				return;
			}
			if (newVal !== confirmVal) {
				showSettingsMsg('两次新密码不一致', true);
				return;
			}

			try {
				const res = await fetch('/api/user/password', {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-CSRF-Token': csrfToken
					},
					body: JSON.stringify({
						old_password: oldVal,
						new_password: newVal
					})
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					showSettingsMsg('密码修改成功', false);
					oldPass.value = '';
					newPass.value = '';
					confirmPass.value = '';
				} else {
					showSettingsMsg(data.message || '修改失败', true);
				}
			} catch (e) {
				console.error('changePassword failed:', e);
				showSettingsMsg('网络错误', true);
			}
		}

		// Settings: Delete Account
		const btnDeleteAccount = document.getElementById('btn-delete-account');
		if (btnDeleteAccount) {
			btnDeleteAccount.addEventListener('click', deleteAccount);
		}

		async function deleteAccount() {
			const password = prompt('请输入密码确认注销账号（此操作不可恢复）：');
			if (!password) { return; }
			if (!confirm('最后确认：注销后所有数据将永久删除，确定继续？')) { return; }

			try {
				const res = await fetch('/api/user/account/delete', {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-CSRF-Token': csrfToken
					},
					body: JSON.stringify({ password: password })
				});
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				const data = await res.json();
				if (data.status === 'success') {
					alert('账号已注销');
					window.location.href = '/login';
				} else {
					alert(data.message || '注销失败');
				}
			} catch (e) {
				console.error('deleteAccount failed:', e);
				alert('网络错误');
			}
		}
	})();
	</script>
</body>
</html>
