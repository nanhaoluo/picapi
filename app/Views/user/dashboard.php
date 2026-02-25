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
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>用户中心 - PicAPI</title>
    <link rel="stylesheet" href="/assets/css/admin/styles.css">
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        /* Custom overrides for user dashboard */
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
    </style>
</head>
<body>
    <?php if (!empty($is_impersonating)): ?>
    <div id="impersonate-banner" style="position:fixed;top:0;left:0;right:0;z-index:9999;background:#d32f2f;color:#fff;padding:10px 24px;display:flex;align-items:center;justify-content:space-between;font-size:14px;">
        <span>⚠ 当前正在以 <strong><?= htmlspecialchars($current_username ?? '', ENT_QUOTES, 'UTF-8') ?></strong> 身份模拟登录（管理员: <?= htmlspecialchars($admin_username ?? '', ENT_QUOTES, 'UTF-8') ?>）</span>
        <button onclick="stopImpersonate()" style="background:#fff;color:#d32f2f;border:none;padding:6px 16px;border-radius:6px;cursor:pointer;font-weight:600;">退出模拟</button>
    </div>
    <script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
    function stopImpersonate() {
        fetch('/api/admin/users/stop-impersonate', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': '<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>'
            },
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
    }
    document.body.style.paddingTop = '44px';
    </script>
    <?php endif; ?>
    <div class="sidebar">
        <div class="logo">
            <div class="logo-icon">P</div>
            <span>PicAPI</span>
        </div>
        <nav class="nav-rail">
            <div class="nav-item active" onclick="switchView('dashboard')">
                <span class="nav-label">概览</span>
            </div>
            <div class="nav-item" onclick="switchView('images')">
                <span class="nav-label">图片管理</span>
            </div>
            <div class="nav-item" onclick="switchView('apikeys')">
                <span class="nav-label">API 密钥</span>
            </div>
            <div class="nav-item" onclick="switchView('categories')">
                <span class="nav-label">分类管理</span>
            </div>
        </nav>
        <div class="sidebar-footer">
            <div class="nav-item" onclick="location.href='/logout'" style="color: #B3261E;">
                <span class="nav-label">退出登录</span>
            </div>
        </div>
    </div>

    <div class="main-content">
        <div class="view-header">
            <h2>欢迎回来, <?= htmlspecialchars($current_username) ?></h2>
        </div>

        <!-- Dashboard View -->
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
                <div class="card">
                    <h3>图片总数</h3>
                    <div class="stat-value"><?= $stats['count'] ?? 0 ?></div>
                </div>
                <div class="card">
                    <h3>存储占用</h3>
                    <div class="stat-value"><?= formatBytes($stats['size'] ?? 0) ?></div>
                </div>
                <div class="card">
                    <h3>分类数</h3>
                    <div class="stat-value"><?= $category_count ?? 0 ?></div>
                </div>
                <div class="card">
                    <h3>个人主页</h3>
                    <div style="margin-top:8px;"><a href="/u/<?= htmlspecialchars($current_username) ?>" style="color:#6750A4;">/u/<?= htmlspecialchars($current_username) ?></a></div>
                </div>
            </div>
        </div>

        <!-- Images View -->
        <div id="view-images" class="view-section">
            <div class="card">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                    <h3>我的图片</h3>
                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        <select id="filter-category" onchange="loadImages()" style="padding:8px 12px; border-radius:8px; border:1px solid var(--outline-variant, #ccc); background:var(--surface-container, #fff); font-size:14px;">
                            <option value="">全部分类</option>
                        </select>
                        <select id="upload-category" style="padding:8px 12px; border-radius:8px; border:1px solid var(--outline-variant, #ccc); background:var(--surface-container, #fff); font-size:14px;">
                            <option value="">上传到: 未分类</option>
                        </select>
                        <input type="file" id="image-upload-input" accept="image/*" style="display:none" onchange="handleUpload(this)">
                        <button class="btn btn-primary" onclick="document.getElementById('image-upload-input').click()">上传图片</button>
                    </div>
                </div>
                <div id="image-list" class="grid-layout" style="grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 16px; margin-top: 16px;">
                    <!-- Images loaded via JS -->
                    <div class="loading-spinner">加载中...</div>
                </div>
            </div>
        </div>

        <!-- API Keys View -->
        <div id="view-apikeys" class="view-section">
            <div class="card">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
                    <h3>API 密钥管理</h3>
                    <button class="btn btn-primary" onclick="createApiKey()">新建密钥</button>
                </div>
                <div id="apikey-list" style="margin-top: 16px;">
                    <!-- Keys loaded via JS -->
                    <div class="loading-spinner">加载中...</div>
                </div>
            </div>
        </div>

        <!-- Categories View -->
        <div id="view-categories" class="view-section">
            <div class="card">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
                    <h3>分类管理</h3>
                    <button class="btn btn-primary" onclick="showCreateCategory()">新建分类</button>
                </div>
                <div id="cat-create-form" style="display:none; margin-top:16px; padding:16px; background:var(--surface-container,#f5f5f5); border-radius:12px;">
                    <div style="display:grid; gap:12px;">
                        <input type="text" id="cat-name" placeholder="分类名称" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
                        <input type="text" id="cat-slug" placeholder="标识 (英文, 如 wallpaper)" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
                        <input type="text" id="cat-desc" placeholder="描述 (可选)" style="padding:10px; border:1px solid #ccc; border-radius:8px;">
                        <label style="font-size:14px;"><input type="checkbox" id="cat-public" checked> 公开</label>
                        <div style="display:flex; gap:8px;">
                            <button class="btn btn-primary" onclick="doCreateCategory()">创建</button>
                            <button class="btn btn-tonal" onclick="document.getElementById('cat-create-form').style.display='none'">取消</button>
                        </div>
                    </div>
                </div>
                <div id="cat-list" style="margin-top:16px;">
                    <div class="loading-spinner">加载中...</div>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Simple View Switcher
        function switchView(viewName) {
            document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
            document.getElementById('view-' + viewName).classList.add('active');
            
            document.querySelectorAll('.nav-item').forEach(el => el.classList.remove('active'));
            // Highlight current nav item (simple implementation)
            const navIndex = ['dashboard', 'images', 'apikeys', 'categories'].indexOf(viewName);
            if(navIndex >= 0) document.querySelectorAll('.nav-rail .nav-item')[navIndex].classList.add('active');

            if(viewName === 'images') { loadCategories(); loadImages(); }
            if(viewName === 'apikeys') loadApiKeys();
            if(viewName === 'categories') loadCatList();
        }

        // API Key Functions
        async function loadApiKeys() {
            const container = document.getElementById('apikey-list');
            container.innerHTML = '<div class="loading">加载中...</div>';
            
            try {
                const res = await fetch('/api/user/keys');
                const data = await res.json();
                
                if(data.status === 'success') {
                    if(data.data.length === 0) {
                        container.innerHTML = '<div class="empty-state">暂无 API 密钥</div>';
                        return;
                    }
                    
                    container.innerHTML = data.data.map(key => `
                        <div class="api-key-item">
                            <div>
                                <strong>${key.name}</strong>
                                <div style="font-size:12px; color:#666;">创建于: ${key.created_at}</div>
                                <div class="api-key-value">${key.api_key}</div>
                            </div>
                            <button class="btn btn-text" style="color: #B3261E;" onclick="revokeKey(${key.id})">撤销</button>
                        </div>
                    `).join('');
                } else {
                    container.innerHTML = '<div class="error">加载失败</div>';
                }
            } catch(e) {
                container.innerHTML = '<div class="error">网络错误</div>';
            }
        }

        async function createApiKey() {
            const name = prompt("请输入密钥名称 (如: My App)");
            if(!name) return;
            
            try {
                const formData = new FormData();
                formData.append('name', name);
                
                const res = await fetch('/api/user/keys', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();
                
                if(data.status === 'success') {
                    // Show the raw key to the user
                    prompt("创建成功！请立即复制您的 API 密钥，它将不再显示：", data.data.key);
                    loadApiKeys();
                } else {
                    alert('创建失败: ' + (data.message || '未知错误'));
                }
            } catch(e) {
                alert('网络错误');
            }
        }

        async function revokeKey(id) {
            if(!confirm('确定要撤销此密钥吗？此操作不可恢复。')) return;
            
            try {
                const res = await fetch('/api/user/keys/' + id, { method: 'DELETE' });
                const data = await res.json();
                
                if(data.status === 'success') {
                    loadApiKeys();
                } else {
                    alert('撤销失败');
                }
            } catch(e) {
                alert('网络错误');
            }
        }

        // Image Functions
        async function loadImages() {
            const container = document.getElementById('image-list');
            container.innerHTML = '<div class="loading">加载中...</div>';
            
            try {
                const catFilter = document.getElementById('filter-category').value;
                const url = '/api/user/images?limit=50' + (catFilter ? '&category_id=' + catFilter : '');
                const res = await fetch(url);
                const data = await res.json();
                
                if(data.status === 'success') {
                    if(data.data.length === 0) {
                        container.innerHTML = '<div class="empty-state">暂无图片</div>';
                        return;
                    }
                    
                    container.innerHTML = data.data.map(img => `
                        <div class="image-card" style="border:1px solid #eee; border-radius:8px; overflow:hidden;">
                            <div style="height:150px; background:#f5f5f5; display:flex; align-items:center; justify-content:center;">
                                <img src="/uploads/${img.path}" style="max-width:100%; max-height:100%; object-fit:contain;" loading="lazy">
                            </div>
                            <div style="padding:8px;">
                                <div style="font-size:12px; truncate">${img.original_name}</div>
                                <button class="btn btn-text btn-sm" style="color: #B3261E; width:100%;" onclick="deleteImage('${img.hash}')">删除</button>
                            </div>
                        </div>
                    `).join('');
                } else {
                    container.innerHTML = '<div class="error">加载失败</div>';
                }
            } catch(e) {
                container.innerHTML = '<div class="error">网络错误</div>';
            }
        }

        async function deleteImage(hash) {
            if(!confirm('确定要删除此图片吗？')) return;
            
            try {
                const res = await fetch('/api/user/images/' + hash, { method: 'DELETE' });
                const data = await res.json();
                
                if(data.status === 'success') {
                    loadImages();
                    // Refresh quota
                    location.reload(); 
                } else {
                    alert('删除失败');
                }
            } catch(e) {
                alert('网络错误');
            }
        }

        async function loadCategories() {
            try {
                const res = await fetch('/api/user/categories');
                const data = await res.json();
                if(data.status === 'success') {
                    const opts = data.data.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
                    document.getElementById('upload-category').innerHTML = '<option value="">上传到: 未分类</option>' + opts;
                    document.getElementById('filter-category').innerHTML = '<option value="">全部分类</option>' + opts;
                }
            } catch(e) {}
        }

        // Category Management
        async function loadCatList() {
            const container = document.getElementById('cat-list');
            container.innerHTML = '<div class="loading">加载中...</div>';
            try {
                const res = await fetch('/api/user/categories');
                const data = await res.json();
                if(data.status === 'success') {
                    if(data.data.length === 0) {
                        container.innerHTML = '<div class="empty-state">暂无分类</div>';
                        return;
                    }
                    container.innerHTML = data.data.map(c => `
                        <div class="api-key-item">
                            <div>
                                <strong>${esc(c.name)}</strong>
                                <span style="font-size:12px;color:#888;margin-left:8px;">/${esc(c.slug)}</span>
                                <div style="font-size:12px;color:#666;">${esc(c.description||'')} · ${c.image_count||0} 张 · ${c.is_public==1?'公开':'私有'}</div>
                            </div>
                            <div style="display:flex;gap:8px;">
                                <button class="btn btn-text" onclick="toggleCat(${c.id})">${c.is_public==1?'设为私有':'设为公开'}</button>
                                <button class="btn btn-text" style="color:#B3261E;" onclick="deleteCat(${c.id})">删除</button>
                            </div>
                        </div>
                    `).join('');
                }
            } catch(e) { container.innerHTML = '<div class="error">加载失败</div>'; }
        }

        function esc(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

        function showCreateCategory() {
            document.getElementById('cat-create-form').style.display = 'block';
            document.getElementById('cat-name').value = '';
            document.getElementById('cat-slug').value = '';
            document.getElementById('cat-desc').value = '';
        }

        async function doCreateCategory() {
            const name = document.getElementById('cat-name').value.trim();
            const slug = document.getElementById('cat-slug').value.trim();
            const desc = document.getElementById('cat-desc').value.trim();
            const isPublic = document.getElementById('cat-public').checked;
            if(!name || !slug) { alert('名称和标识不能为空'); return; }
            try {
                const res = await fetch('/api/user/categories', {
                    method: 'POST',
                    headers: {'Content-Type':'application/json'},
                    body: JSON.stringify({name, slug, description: desc, is_public: isPublic})
                });
                const data = await res.json();
                if(data.status === 'success') {
                    document.getElementById('cat-create-form').style.display = 'none';
                    loadCatList();
                } else { alert(data.message || '创建失败'); }
            } catch(e) { alert('网络错误'); }
        }

        async function toggleCat(id) {
            try {
                const res = await fetch('/api/user/categories/'+id+'/toggle', {method:'POST'});
                const data = await res.json();
                if(data.status === 'success') loadCatList();
            } catch(e) { alert('操作失败'); }
        }

        async function deleteCat(id) {
            if(!confirm('删除分类后，其中的图片将变为未分类。确定？')) return;
            try {
                const res = await fetch('/api/user/categories/'+id, {method:'DELETE'});
                const data = await res.json();
                if(data.status === 'success') loadCatList();
                else alert(data.message || '删除失败');
            } catch(e) { alert('网络错误'); }
        }

        async function handleUpload(input) {
            if(input.files && input.files[0]) {
                const file = input.files[0];
                const formData = new FormData();
                formData.append('image', file);
                const catId = document.getElementById('upload-category').value;
                if(catId) formData.append('category_id', catId);
                
                const btn = document.querySelector('button[onclick*="image-upload-input"]');
                const originalText = btn.textContent;
                btn.textContent = '上传中...';
                btn.disabled = true;

                try {
                    const res = await fetch('/api/user/images', {
                        method: 'POST',
                        body: formData
                    });
                    const data = await res.json();
                    
                    if(data.status === 'success') {
                        // alert('上传成功');
                        loadImages();
                        // Reload to update quota
                        setTimeout(() => location.reload(), 1000);
                    } else {
                        alert('上传失败: ' + (data.message || '未知错误'));
                    }
                } catch(e) {
                    alert('上传出错');
                } finally {
                    btn.textContent = originalText;
                    btn.disabled = false;
                    input.value = ''; // Reset input
                }
            }
        }
    </script>
</body>
</html>
