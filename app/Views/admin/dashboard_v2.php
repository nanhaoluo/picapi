<?php
/**
 * PicAPI 管理后台 V2 - 模块化版本
 * 
 * 重构说明：
 * - CSS提取到独立文件: /assets/css/admin/styles.css
 * - JavaScript模块化架构
 * - HTML结构保持与V1兼容
 * 
 * 依赖模块：
 * - core.js - 核心功能、状态管理
 * - api.js - API封装
 * - ui.js - UI组件（模态框、Toast等）
 * - users.js - 用户/分类管理
 * - images.js - 图片管理
 * - upload.js - 上传功能
 * - image-compress.js - 客户端图片压缩
 * - security.js - 访问控制
 * - stats.js - 统计面板
 */

use App\Core\SecurityMiddleware;

// 生成CSRF令牌
$csrf_token = '';
if (class_exists('App\Core\SecurityMiddleware')) {
    $csrf_token = SecurityMiddleware::generateCsrfToken();
} elseif (!empty($_SESSION['csrf_token'])) {
    $csrf_token = $_SESSION['csrf_token'];
} else {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $csrf_token = $_SESSION['csrf_token'];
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
    <title>PicAPI 管理后台 V2</title>
    <link rel="stylesheet" href="/assets/css/admin/styles.css">
</head>
<body>
    <!-- Toast容器 -->
    <div class="toast-container" id="toastContainer"></div>

    <!-- 侧边栏 -->
    <div class="sidebar" id="sidebar">
        <div class="logo">PicAPI后台</div>
        <div class="nav-item active" onclick="PicAPI.ViewManager.switchView('dashboard')">仪表盘</div>
        <div class="nav-item" onclick="PicAPI.ViewManager.switchView('users')">分类管理</div>
        <div class="nav-item" onclick="PicAPI.ViewManager.switchView('images')">图片管理</div>
        <div class="nav-item" onclick="PicAPI.ViewManager.switchView('access-control')">访问控制</div>
        <div class="nav-item" onclick="location.href='/imgadmin/logout'" style="margin-top: auto; color: var(--danger-color);">退出登录</div>
    </div>

    <!-- 主内容区 -->
    <div class="main-content">
        <!-- 仪表盘视图 -->
        <div id="dashboard-view" class="view-section active">
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:20px; flex-wrap: wrap;">
                <button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
                    <span class="hamburger"><span></span><span></span><span></span></span>
                </button>
                <h2>API总览</h2>
                <div style="margin-left:auto; display:flex; gap:8px; flex-wrap: wrap;">
                    <button class="btn" id="power-save-btn">省资源：关</button>
                    <button class="btn" onclick="PicAPI.Stats && PicAPI.Stats.load(true)">刷新统计</button>
                </div>
            </div>
            
            <div class="api-grid" id="api-grid">
                <div style="grid-column: 1/-1; text-align: center; padding: 40px;">
                    <div class="spinner" style="margin: 0 auto;"></div>
                    <p style="margin-top: 16px; color: #888;">加载中...</p>
                </div>
            </div>

            <div class="card" style="margin-top: 30px;">
                <h3>系统统计</h3>
                <div style="display: flex; gap: 40px; margin-top: 20px; flex-wrap: wrap;">
                    <div>
                        <div style="font-size: 14px; color: #888;">总图片数</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-count">-</div>
                    </div>
                    <div>
                        <div style="font-size: 14px; color: #888;">占用空间</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-size">-</div>
                    </div>
                    <div>
                        <div style="font-size: 14px; color: #888;">回收站</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-trash">-</div>
                    </div>
                    <div>
                        <div style="font-size: 14px; color: #888;">缓存数量</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-temp-count">-</div>
                    </div>
                    <div>
                        <div style="font-size: 14px; color: #888;">缓存空间</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-temp-size">-</div>
                    </div>
                    <div>
                        <div style="font-size: 14px; color: #888;">任务队列</div>
                        <div style="font-size: 24px; font-weight: bold;" id="stat-queue">-</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 分类管理视图 -->
        <div id="users-view" class="view-section">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
                <div style="display:flex; align-items:center; gap:8px;">
                    <button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
                        <span class="hamburger"><span></span><span></span><span></span></span>
                    </button>
                    <h2>分类管理</h2>
                </div>
                <button class="btn btn-primary" onclick="PicAPI.UI.showModal('userModal')">新增分类</button>
            </div>
            
            <div class="card">
                <div style="margin-bottom: 20px;">
                    <input type="text" id="user-search" placeholder="搜索分类..." 
                           style="width: 200px;" onkeyup="PicAPI.UserManager.loadUsers(1)">
                </div>
                <div class="table-container">
                    <table id="users-table">
                        <thead>
                            <tr><th>ID</th><th>分类名称</th><th class="mobile-hide">创建时间</th><th>操作</th></tr>
                        </thead>
                        <tbody>
                            <tr><td colspan="4" style="text-align: center; padding: 40px;">
                                <div class="spinner" style="margin: 0 auto;"></div>
                            </td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="pagination" id="users-pagination"></div>
            </div>
        </div>

        <!-- 图片管理视图 -->
        <div id="images-view" class="view-section">
            <div id="images-view-header">
                <div style="display:flex; align-items:center; gap:8px;">
                    <button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
                        <span class="hamburger"><span></span><span></span><span></span></span>
                    </button>
                    <h2>图片管理</h2>
                </div>
                <div class="header-actions">
                    <button class="btn btn-primary" onclick="PicAPI.UI.showModal('uploadModal')">上传</button>
                    <button class="btn" onclick="PicAPI.Images.toggleViewMode()" id="view-mode-btn">网格</button>
                    <select id="image-user-filter" onchange="PicAPI.Images.loadImages(1)">
                        <option value="">选择分类</option>
                    </select>
                    <select id="image-type-filter" onchange="PicAPI.Images.loadImages(1)">
                        <option value="all">所有类型</option>
                        <option value="pc">PC 端</option>
                        <option value="mobile">移动端</option>
                    </select>
                    <select id="image-page-size" onchange="PicAPI.Images.loadImages(1)">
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
                        <p style="color: #888;">请选择分类</p>
                    </div>
                </div>
                <div class="pagination" id="images-pagination"></div>
            </div>
        </div>

        <!-- 访问控制视图 -->
        <div id="access-control-view" class="view-section">
            <div style="padding: 24px;">
                <div style="display:flex; align-items:center; gap:8px; margin-bottom:20px;">
                    <button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">
                        <span class="hamburger"><span></span><span></span><span></span></span>
                    </button>
                    <h2>访问控制</h2>
                </div>
                <div id="access-control-content">
                    <div class="card" style="text-align: center; padding: 40px;">
                        <div class="spinner" style="margin: 0 auto 16px;"></div>
                        <p>初始化中...</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 图片预览模态框 -->
    <div class="modal" id="previewModal" onclick="if(event.target===this)PicAPI.Images.closePreview()">
        <div class="preview-close" onclick="PicAPI.Images.closePreview()">×</div>
        <div class="preview-meta" id="previewMeta"></div>
        <div id="previewContainer" style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;"></div>
    </div>

    <!-- 右键菜单 -->
    <div class="context-menu" id="imageContextMenu">
        <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('view')">查看</div>
        <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('download')">下载</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('delete')" style="color: #d32f2f;">删除</div>
    </div>

    <!-- 新增分类模态框 -->
    <div class="modal" id="userModal" onclick="if(event.target===this)PicAPI.UI.closeModal('userModal')">
        <div class="modal-content">
            <h3>新增分类</h3>
            <div style="margin-top: 20px;">
                <input type="text" id="new-username" placeholder="分类名称" style="width: 100%; margin-bottom: 10px;">
                <label style="display: flex; align-items: center; margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" id="new-is-account" checked style="margin-right: 8px;">
                    <span>作为账号（支持登录）</span>
                </label>
                <input type="password" id="new-password" placeholder="输入密码（为空则随机生成）" style="width: 100%; margin-bottom: 10px;">
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                    <button class="btn" onclick="PicAPI.UI.closeModal('userModal')">取消</button>
                    <button class="btn btn-primary" onclick="PicAPI.UserManager.createUser()">保存</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 编辑分类模态框 -->
    <div class="modal" id="editUserModal" onclick="if(event.target===this)PicAPI.UI.closeModal('editUserModal')">
        <div class="modal-content">
            <h3>重命名分类</h3>
            <input type="hidden" id="edit-user-id">
            <div style="margin-top: 20px;">
                <input type="text" id="edit-username" placeholder="新分类名称" style="width: 100%;">
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                    <button class="btn" onclick="PicAPI.UI.closeModal('editUserModal')">取消</button>
                    <button class="btn btn-primary" onclick="PicAPI.UserManager.saveEdit()">保存</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 上传模态框 -->
    <div class="modal" id="uploadModal" onclick="if(event.target===this)PicAPI.UI.closeModal('uploadModal')">
        <div class="modal-content" style="max-width: 560px;">
            <h3>上传图片</h3>
            
            <div id="upload-file-area" style="margin-top: 20px;">
                <div class="upload-area" id="drop-zone" onclick="document.getElementById('file-input').click()">
                    <p>点击或拖拽文件到此处</p>
                    <p style="font-size: 12px; color: #888; margin-top: 8px;">支持图片和ZIP批量导入</p>
                    <input type="file" id="file-input" hidden accept="image/*,.zip" multiple>
                </div>
                <div id="upload-file-list"></div>
            </div>

            <div style="margin-top: 20px; display: flex; gap: 16px;">
                <div style="flex: 1;">
                    <label style="font-size: 13px; color: #666;">类型</label>
                    <select id="upload-type" style="width: 100%; margin-top: 4px;">
                        <option value="">自动检测</option>
                        <option value="pc">PC</option>
                        <option value="mobile">Mobile</option>
                    </select>
                </div>
                <div style="flex: 1;">
                    <label style="font-size: 13px; color: #666;">所属分类</label>
                    <select id="upload-user-id" style="width: 100%; margin-top: 4px;">
                        <option value="">-- 请选择 --</option>
                    </select>
                </div>
            </div>

            <div class="progress-container" id="total-progress-container">
                <div class="progress-track">
                    <div class="progress-bar" id="total-progress-bar"></div>
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                <button class="btn" onclick="PicAPI.UI.closeModal('uploadModal')">取消</button>
                <button class="btn btn-primary" onclick="PicAPI.Upload.startBatchUpload()">开始上传</button>
            </div>
        </div>
    </div>

    <!-- 模块化JavaScript -->
    <script src="/assets/js/admin/core.js"></script>
    <script src="/assets/js/admin/api.js"></script>
    <script src="/assets/js/admin/ui.js"></script>
    <script src="/assets/js/admin/users.js"></script>
    <script src="/assets/js/admin/images.js"></script>
    <script src="/assets/js/admin/image-compress.js"></script>
    <script src="/assets/js/admin/upload.js"></script>
    <script src="/assets/js/admin/security.js"></script>
    <script src="/assets/js/admin/stats.js"></script>
    
    <!-- 初始化 -->
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        // 初始化PicAPI核心
        PicAPI.init({
            csrfToken: '<?= $csrf_token ?>',
            currentUserId: <?= (int)$current_user_id ?>
        });
        
        // 初始化上传功能
        if (PicAPI.Upload) {
            PicAPI.Upload.init();
        }
        
        // 初始化图片管理控件
        if (PicAPI.Images) {
            PicAPI.Images.initImageControls();
        }
        
        // 加载用户列表（用于填充筛选下拉框）
        if (PicAPI.UserManager) {
            PicAPI.UserManager.loadUsers(1);
        }
        
        // 文件选择器事件
        const fileInput = document.getElementById('file-input');
        if (fileInput) {
            fileInput.onchange = (e) => {
                if (e.target.files.length > 0 && PicAPI.Upload) {
                    PicAPI.Upload.addFiles(e.target.files);
                }
            };
        }
        
        console.log('PicAPI Admin V2 已加载');
    });
    </script>
    
    <?php if ($force_reset): ?>
    <div class="modal active" id="forceResetModal" style="z-index: 9999; display: flex;">
        <div class="modal-content" style="max-width: 400px;">
            <h3 style="color: var(--md-error);">需要修改密码</h3>
            <p style="margin: 10px 0;">这是您的首次登录，系统要求您必须修改密码才能继续使用。</p>
            <form action="/imgadmin/password" method="POST">
                 <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                 <input type="password" name="new_password" placeholder="新密码" required style="width: 100%; margin-top: 10px; padding: 8px; border: 1px solid var(--md-outline); border-radius: 4px;">
                 <div style="display: flex; justify-content: flex-end; margin-top: 20px;">
                     <button type="submit" class="btn btn-primary">确认修改</button>
                 </div>
            </form>
        </div>
    </div>
    <script>
        // Prevent closing
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') e.preventDefault();
        });
        // Remove close handlers from background click
        document.getElementById('forceResetModal').onclick = null;
    </script>
    <?php endif; ?>
</body>
</html>
