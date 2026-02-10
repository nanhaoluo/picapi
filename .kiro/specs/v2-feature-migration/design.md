# Design Document: V2 Feature Migration

## Overview

将 V1 的所有缺失功能迁移到 V2，遵循 V2 现有的模块化架构（PicAPI 命名空间、模块化 CSS/JS）。所有新增功能使用 V2 的 Flutter/Material Design 3 设计语言、glass-card 风格、teal/amber/coral 暖色调。V1 页面保持不变。

迁移范围：访问统计视图、任务队列详情、无效文件管理、图片锐化、图片预览模态框、右键菜单完善、上传功能完善、API 总览搜索筛选、分类统计表格、管理员管理、手动封禁 IP、排版优化、分片上传（断点续传）、锐化编辑器取景框和缩放增强、锐化客户端应用、安全水印遮罩、令牌详情面板、访问控制加密存储、图片预览样式优化。

## Architecture

### 文件变更概览

```
修改文件：
├── app/Views/admin/dashboard_v2.php    # 添加新视图、模态框 HTML
├── app/Controllers/AdminApiController.php  # 分片上传 API 端点
├── public/assets/js/admin/core.js      # ViewManager 支持 stats 视图
├── public/assets/js/admin/stats.js     # 添加访问统计功能
├── public/assets/js/admin/images.js    # 图片预览、锐化、右键菜单完善
├── public/assets/js/admin/upload.js    # URL/301 上传、分片上传、后台上传指示器
├── public/assets/js/admin/users.js     # 分类统计表格
├── public/assets/js/admin/security.js  # 管理员管理、封禁 IP、水印、令牌详情、加密存储
├── public/assets/js/admin/crypto.js    # 加密存储模块（AES-256-GCM + XOR fallback）
├── public/assets/css/admin/layout.css  # view-header 统一布局
├── public/assets/css/admin/components.css  # 新组件样式、预览样式优化
└── public/assets/css/admin/responsive.css  # 新视图响应式
```

### 模块依赖关系

```
PicAPI.ViewManager  ──→  PicAPI.AccessStats (新增)
                    ──→  PicAPI.Stats (增强)
                    ──→  PicAPI.Images (增强)
                    ──→  PicAPI.Upload (增强)
                    ──→  PicAPI.Security (增强)

PicAPI.Images       ──→  PicAPI.UI (模态框)
                    ──→  PicAPI.Animations (动画)

PicAPI.Upload       ──→  PicAPI.ResumableUploader (新增，分片上传)

PicAPI.Security     ──→  PicAPI.EncryptedStorage (新增，加密存储)
                    ──→  PicAPI.SecurityWatermark (新增，安全水印)
                    ──→  PicAPI.TokenDetail (新增，令牌详情)

PicAPI.AccessStats  ──→  PicAPI.UI (Toast/模态框)
                    ──→  PicAPI.Utils (工具函数)
```

## Components and Interfaces

### 1. 访问统计模块 - PicAPI.AccessStats

在 `stats.js` 中扩展，添加访问统计功能。V1 使用动态生成 HTML 的方式（`generateStatsHTML()`），V2 沿用此模式以避免在页面源码中暴露统计页面结构。

```javascript
// 在 stats.js 中新增
PicAPI.AccessStats = {
    initialized: false,
    logsPage: 1,
    LOGS_LIMIT: 50,

    init(),                          // 动态注入 HTML 并加载数据
    destroy(),                       // 销毁 HTML，释放资源
    generateHTML(),                   // 生成统计页面 HTML
    async loadStats(),               // 加载统计数据
    async loadAccessLogs(page),      // 加载访问日志
    renderStats(data),               // 渲染统计数据
    renderEndpoints(endpoints),      // 渲染端点分布
    renderTrend(trend),              // 渲染每日趋势
    renderTopIPs(ips),               // 渲染热门 IP
    renderBrowserStats(browsers),    // 渲染浏览器统计
    renderDeviceStats(devices),      // 渲染设备统计
    renderRefererStats(referers),    // 渲染来源统计
    async cleanupLogs(),             // 清理过期日志
    async loadHealthCheck()          // 加载健康检查
};
```

### 2. 图片预览增强 - PicAPI.Images

替换当前的 `window.open()` 为完整的模态框预览。

```javascript
// 在 images.js 中修改/新增
PicAPI.Images = {
    // 现有属性...
    currentPreviewId: 0,
    currentPreviewResolution: '',
    previewState: { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 },

    openImagePreview(img),           // 打开模态框预览（替换 window.open）
    closePreview(),                  // 关闭预览（带动画）
    setupPreviewInteractions(el),    // 设置缩放/拖拽交互
    applyPreviewTransform(el),       // 应用变换矩阵
    async refreshPreviewMeta(event), // 刷新元数据
    detectBlur(imgEl, hash),         // 模糊检测
    onThumbLoad(imgEl, hash),        // 缩略图加载完成处理

    // 锐化功能
    openEnhanceModal(hash),          // 打开锐化模态框
    updateEnhancePreview(),          // 更新锐化预览
    resetEnhanceSettings(),          // 重置锐化设置
    async applyEnhancement(),        // 应用锐化

    // 无效文件
    openInvalidsModal(items),        // 打开无效文件模态框
    async deleteSelectedInvalids(),  // 删除选中无效文件
    async archiveSelectedInvalids(), // 归档选中无效文件

    // 右键菜单增强
    contextMenuAction(action),       // 增加 enhance、changeType 选项
};
```

### 3. 上传模块增强 - PicAPI.Upload

```javascript
// 在 upload.js 中新增
PicAPI.Upload = {
    // 现有属性...
    currentTab: 'file',
    isMinimized: false,

    setUploadTab(tab),               // 切换上传标签（file/url/301）
    async uploadByUrl(),             // URL 上传
    async uploadBy301(),             // 301 跳转上传
    minimizeUpload(),                // 最小化上传窗口
    restoreUpload(),                 // 恢复上传窗口
    updateMiniIndicator(text),       // 更新浮动指示器文本
};
```

### 4. 任务队列详情

在 `stats.js` 中添加队列详情功能。

```javascript
PicAPI.Queue = {
    async openDetails(),             // 打开队列详情模态框
    async refresh(),                 // 刷新队列数据
    renderList(items),               // 渲染任务列表
    formatStatus(status),            // 格式化状态文本
    formatType(type),                // 格式化任务类型
    formatPayload(payload),          // 格式化载荷信息
};
```

### 5. 管理员管理 - PicAPI.Security 增强

```javascript
// 在 security.js 中新增
PicAPI.Security = {
    // 现有属性...
    async loadAdmins(),              // 加载管理员列表
    async createAdmin(),             // 创建管理员
    async deleteAdmin(id),           // 删除管理员
    async resetAdminPassword(id),    // 重置管理员密码
    showBanIPModal(),                // 显示封禁 IP 模态框
    async confirmBanIP(),            // 确认封禁 IP
    checkPasswordStrength(pwd),      // 密码强度检测
};
```

### 6. API 总览搜索筛选

在 `stats.js` 中增强 API 总览渲染。

```javascript
PicAPI.Stats = {
    // 现有属性...
    apiUsers: [],

    renderApiOverview(forceRefresh), // 渲染 API 卡片（带搜索/筛选）
    applyApiFilter(),                // 应用搜索/类型筛选
    refreshApiOverview(),            // 强制刷新预览
};
```

### HTML 结构变更 (dashboard_v2.php)

#### 新增导航项
```html
<!-- Nav Rail 中添加访问统计 -->
<div class="nav-item" onclick="PicAPI.ViewManager.switchView('stats')">
    <div class="nav-icon"><!-- SVG --></div>
    <span class="nav-label">访问统计</span>
</div>
```

#### 新增视图
```html
<!-- 访问统计视图（初始为空，动态生成） -->
<div id="stats-view" class="view-section"></div>
```

#### 新增模态框
- `queueModal` - 任务队列详情
- `invalidsModal` - 无效文件管理
- `enhanceModal` - 图片锐化编辑器
- `banIPModal` - 手动封禁 IP
- `adminUserModal` - 新增管理员
- `resetAdminPwdModal` - 重置管理员密码
- `deleteAdminModal` - 删除管理员确认

#### 仪表盘增强
- API 总览区域添加搜索框和类型筛选下拉框
- 统计卡片区域下方添加分类统计表格容器
- 任务队列统计卡片添加点击事件

#### 上传模态框增强
- 添加标签切换（文件/URL/301）
- 添加最小化按钮
- 添加 URL 输入区域和 301 输入区域

#### 右键菜单增强
```html
<div class="context-menu" id="imageContextMenu">
    <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('view')">查看</div>
    <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('download')">下载</div>
    <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('enhance')">图片锐化</div>
    <div class="context-menu-divider"></div>
    <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('changeType')">更改分类</div>
    <div class="context-menu-item" onclick="PicAPI.Images.contextMenuAction('delete')" style="color:var(--danger-color);">删除</div>
</div>
```

#### 后台上传浮动指示器
```html
<div id="upload-mini-indicator" style="display:none;">
    <!-- 浮动上传进度指示器 -->
</div>
```

### 7. 模糊图片检测 - PicAPI.Images 增强

在 `images.js` 的 `onThumbLoad` 中添加模糊检测和方向分类逻辑，移植 V1 的 `detectBlur()` 算法。

```javascript
// 在 images.js 中修改
PicAPI.Images = {
    // 现有属性...
    BLUR_THRESHOLD: 100,

    onThumbLoad(imgEl, hash) {
        this.detectBlur(imgEl, hash);
        this.classifyOrientation(imgEl);
    },

    detectBlur(imgEl, hash) {
        // 使用 canvas 绘制缩略图（最大 200x200）
        // 计算灰度图的拉普拉斯方差
        // 方差 < BLUR_THRESHOLD 时添加 blur-badge
        // try-catch 包裹，失败时静默忽略
    },

    classifyOrientation(imgEl) {
        // 根据 naturalWidth/naturalHeight 计算宽高比
        // ratio > 1.2 → landscape
        // ratio < 0.8 → portrait
        // 其他 → square
    },
};
```

### 8. 缩略图自动重新生成 - PicAPI.Images 增强

修改 `onThumbError` 以调用服务器 API 重新生成缩略图，而非简单回退到原图。

```javascript
PicAPI.Images = {
    onThumbError(imgEl, hash) {
        imgEl.onerror = null;
        // 调用 /api/admin/images/regenerate-thumb API
        // 成功后用 cache-busting 参数重新加载缩略图
        // 失败时静默处理
    },
};
```

### 9. 缩略图手动重新生成 - PicAPI.Images 增强

```javascript
PicAPI.Images = {
    async regenerateThumb(hash) {
        // 1. 调用 /api/admin/thumbs/enqueue 入队
        // 2. 轮询 /api/admin/thumbs/status 检查状态
        // 3. 每次轮询前调用 /api/admin/thumbs/tick 触发处理
        // 4. 完成后用 cache-busting 参数刷新缩略图
        // 5. 失败时显示错误信息
    },
};
```

### 10. 移动端 FAB - dashboard_v2.php + core.js

#### HTML (dashboard_v2.php)
```html
<button class="fab fab-extended" id="mainFab" style="display:none;">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <line x1="12" y1="5" x2="12" y2="19"></line>
        <line x1="5" y1="12" x2="19" y2="12"></line>
    </svg>
    <span class="fab-text">上传</span>
</button>
```

#### JS (core.js)
```javascript
PicAPI.ViewManager = {
    // 现有方法...
    updateFabState(view) {
        const fab = document.getElementById('mainFab');
        if (!fab) return;
        if (view === 'images') {
            fab.classList.add('show');
        } else {
            fab.classList.remove('show');
        }
    },
};
```

#### CSS (components.css)
```css
/* FAB 样式 - 复用 V1 的 FAB 设计 */
.fab {
    position: fixed;
    bottom: 24px;
    right: 24px;
    width: 56px;
    height: 56px;
    border-radius: 16px;
    background: var(--md-primary);
    color: var(--md-on-primary);
    border: none;
    box-shadow: 0 4px 8px rgba(0,0,0,0.15);
    cursor: pointer;
    display: none !important;
    align-items: center;
    justify-content: center;
    z-index: 1000;
}
@media (min-width: 769px) { .fab { display: none !important; } }
@media (max-width: 768px) { .fab.show { display: flex !important; } }
```

### 11. 分片上传模块 - PicAPI.ResumableUploader

在 `upload.js` 中新增分片上传模块，移植 V1 的 `uploadResumableFile()` 逻辑。当文件超过 2MB 时自动启用分片上传，支持并发上传和断点续传。

```javascript
// 在 upload.js 中新增
PicAPI.ResumableUploader = {
    CHUNK_SIZE: 2 * 1024 * 1024,     // 2MB per chunk
    CONCURRENCY: 3,                   // 并发分片数
    MAX_RETRIES: 3,                   // 每个分片最大重试次数

    async upload(file, userId, manualType, onProgress),  // 主入口：判断是否需要分片
    async initUpload(file, userId, manualType),           // POST /api/admin/upload/init 初始化
    async uploadChunk(uploadId, chunkIndex, chunk, retries), // POST /api/admin/upload/chunk
    async completeUpload(uploadId),                       // POST /api/admin/upload/complete
    async queryProgress(uploadId),                        // GET /api/admin/upload/progress 查询已上传分片
    calculateSpeed(startTime, uploadedBytes),              // 计算上传速度 (KB/s 或 MB/s)
    calculateETA(speed, remainingBytes),                   // 计算剩余时间
};
```

#### 分片上传流程
```
1. file.size > CHUNK_SIZE → 启用分片上传
2. POST /api/admin/upload/init → 获取 upload_id
3. GET /api/admin/upload/progress → 获取已上传分片列表（断点续传）
4. 并发上传未完成分片（最多 CONCURRENCY 个同时）
5. 每个分片失败时重试（最多 MAX_RETRIES 次，递增延迟）
6. 所有分片完成 → POST /api/admin/upload/complete
7. 初始化失败 → 降级为简单 XHR 上传
```

#### ZIP 文件处理
- ZIP 文件使用相同的分片上传流程，不再显示"开发中"
- 服务端在 complete 阶段解压 ZIP 并处理其中的图片

### 12. 锐化编辑器取景框和缩放增强 - PicAPI.Images

增强现有锐化模态框，添加 V1 的交互式取景框、拖拽平移和滚轮缩放功能。

```javascript
// 在 images.js 中增强 enhance 相关方法
PicAPI.Images = {
    // 新增锐化状态
    enhanceZoom: 1,
    enhanceViewOffset: { x: 0, y: 0 },
    enhanceDragging: false,
    currentEnhanceImage: null,

    setupEnhanceInteractions(),       // 设置预览区域的拖拽和缩放事件
    updateViewfinder(),               // 更新缩略图上的取景框位置和大小
    updateEnhanceCanvasTransform(),   // 应用缩放和偏移到预览 canvas
    updateZoomDisplay(),              // 更新缩放百分比显示
    resetEnhanceZoom(),               // 重置缩放到默认级别
};
```

#### 取景框交互逻辑
- 缩略图 canvas 上叠加半透明取景框 (`#enhanceViewfinder`)
- 取景框大小 = 预览区域尺寸 / 当前缩放比例
- 取景框位置 = 当前偏移量 / 缩放比例 × 缩略图缩放系数
- 鼠标滚轮缩放：最小缩放 = max(预览宽/图宽, 预览高/图高)，最大缩放 = 4x
- 鼠标拖拽平移：更新偏移量并 clamp 到有效范围

### 13. 锐化客户端应用 - PicAPI.Images

增强 `applyEnhancement()` 方法，在客户端渲染全分辨率锐化图片并上传替换原图。

```javascript
PicAPI.Images = {
    async applyEnhancement() {
        // 1. 在全分辨率 canvas 上绘制原图
        // 2. 应用卷积锐化核（与预览相同的 applySharpen 算法）
        // 3. canvas.toBlob('image/webp', 0.92) 导出 WebP
        // 4. 构建 FormData: image blob + hash + username + type
        // 5. POST /api/admin/images/replace
        // 6. 成功后关闭模态框并刷新图片列表
    },

    applySharpen(imageData, amount) {
        // 3x3 卷积核: [0, -a, 0, -a, 1+4a, -a, 0, -a, 0]
        // 逐像素应用，边缘像素直接复制
        // 输出值 clamp 到 [0, 255]
    },
};
```

### 14. 安全水印遮罩 - PicAPI.SecurityWatermark

在 `security.js` 中新增安全水印模块，移植 V1 的 `generateSecurityWatermark()` 和 `protectWatermark()` 逻辑。

```javascript
// 在 security.js 中新增
PicAPI.SecurityWatermark = {
    updating: false,
    resizeTimer: null,
    tamperCount: 0,
    tamperHandling: false,
    observer: null,
    bodyObserver: null,
    checkInterval: null,

    generate(tokenId),                // 生成全屏对角线重复水印
    show(),                           // 显示水印容器
    hide(),                           // 隐藏水印容器
    protect(),                        // 启动 MutationObserver 和定期完整性检查
    stopProtection(),                 // 停止保护（清理 observer 和 interval）
    onTampered(reason),               // 篡改处理：清空页面、显示警告、吊销令牌
    showTamperWarning(reason, count), // 显示 Material 3 风格的篡改警告界面
    setupResize(),                    // 窗口 resize 时防抖重新生成水印
};
```

#### 水印布局
- 全屏 fixed 定位，`pointer-events: none`，`z-index: 99999`
- 水印文本：`{tokenId} · {date}`，对角线 -35° 旋转
- 间距：350px × 120px 网格，确保覆盖整个屏幕
- 颜色：`rgba(0,0,0,0.04)` 低透明度，不影响阅读

#### 篡改检测
- MutationObserver 监听水印容器的 childList 和 attributes 变化
- MutationObserver 监听 body 的 childList 变化（检测容器被删除）
- 定期检查（每 3 秒）：水印容器是否存在、子元素数量是否低于预期的 80%
- 检测到篡改时：吊销令牌、清空页面、显示警告

#### HTML (dashboard_v2.php)
```html
<!-- 全局安全水印遮罩 -->
<div id="security-watermark" style="position:fixed;inset:0;pointer-events:none;z-index:99999;overflow:hidden;user-select:none;display:none;"></div>
```

### 15. 令牌详情面板 - PicAPI.TokenDetail

在 `security.js` 中新增令牌详情面板模块。

```javascript
// 在 security.js 中新增
PicAPI.TokenDetail = {
    update(),                         // 更新面板内容（令牌信息 + 指纹 + 加密 + 证书）
    setupHover(),                     // 设置 hover 显示/隐藏事件
    getHTTPSCertificateInfo(),        // 获取 HTTPS 证书信息（协议、密钥交换等）
};
```

#### 面板内容
- 令牌信息：ID、签发时间、过期时间、剩余有效期
- 客户端指纹：浏览器、屏幕分辨率、语言
- 加密详情：算法（AES-256-GCM）、密钥交换方式
- HTTPS 证书（如可用）：颁发者、有效期、协议版本
- 防复制保护：`user-select: none`，使用 `data-text` 属性覆盖显示

#### HTML (dashboard_v2.php)
```html
<!-- 在 token-info-wrapper 内添加 -->
<div id="token-detail-panel" style="display:none;position:absolute;top:100%;right:0;margin-top:8px;
    background:#fff;border-radius:8px;box-shadow:0 4px 20px rgba(0,0,0,0.15);
    padding:12px;min-width:300px;max-width:95vw;width:380px;z-index:100;font-size:11px;
    user-select:none;">
    <!-- 动态填充：SSL证书详情、令牌信息、客户端指纹、加密详情 -->
</div>
```

### 16. 访问控制加密存储 - PicAPI.EncryptedStorage

在 `crypto.js` 中实现加密存储模块，移植 V1 的 AES-256-GCM 加密和 XOR fallback。

```javascript
// 在 crypto.js 中新增
PicAPI.EncryptedStorage = {
    VERSION_PREFIX: 'v2_',
    cryptoKey: null,

    async init(),                     // 生成浏览器指纹派生密钥
    async generateKey(),              // 从浏览器指纹生成 AES-256-GCM 密钥
    getBrowserFingerprint(),          // 收集浏览器特征（UA + 语言 + 屏幕 + 时区等）

    async setItem(key, value),        // 加密后存入 sessionStorage
    async getItem(key),               // 从 sessionStorage 读取并解密
    removeItem(key),                  // 删除条目

    async aesEncrypt(plaintext),      // AES-256-GCM 加密
    async aesDecrypt(ciphertext),     // AES-256-GCM 解密
    xorEncrypt(text, seed),           // XOR 混淆 fallback（非 HTTPS 环境）
    xorDecrypt(text, seed),           // XOR 解混淆
};
```

#### 加密流程
1. 收集浏览器指纹（UA + 语言 + 屏幕分辨率 + 时区 + 平台）
2. SHA-256 哈希指纹 → 32 字节密钥
3. `crypto.subtle.importKey('raw', keyBuffer, 'AES-GCM')` 导入密钥
4. 加密：生成 12 字节随机 IV → `crypto.subtle.encrypt({name:'AES-GCM', iv})` → Base64 编码 `{iv}:{ciphertext}`
5. 存储：`sessionStorage.setItem(key, VERSION_PREFIX + encrypted)`
6. 解密：检查 `v2_` 前缀 → 分离 IV 和密文 → `crypto.subtle.decrypt` → 返回明文
7. Fallback：`crypto.subtle` 不可用时使用 XOR 混淆（`v2_xor_` 前缀）

### 17. 图片预览样式优化

修改 `components.css` 和 `images.js` 中的预览相关样式和逻辑，对齐 V1 的预览体验。

#### CSS 变更 (components.css)
```css
/* 预览容器入场/退场动画 */
#previewContainer {
    transform: translate3d(0, 0, 0) scale(0.95);
    opacity: 0;
    transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s cubic-bezier(0.2, 0, 0, 1);
    will-change: transform, opacity;
    pointer-events: none;
}
#previewContainer.active {
    transform: translate3d(0, 0, 0) scale(1);
    opacity: 1;
}

/* 元数据移至左上角，多行显示 */
#previewModal .preview-meta {
    position: fixed;
    top: 4px;
    left: 4px;
    background: rgba(0, 0, 0, 0.7);
    color: #fff;
    padding: 6px 10px;
    border-radius: 0;
    font-size: 12px;
    line-height: 1.5;
    z-index: 2000;
}

/* 关闭按钮改为圆形设计 */
#previewModal .preview-close {
    position: absolute;
    top: 48px;
    right: 48px;
    font-size: 16px;
    line-height: 16px;
    color: #fff;
    background: rgba(0, 0, 0, 0.65);
    padding: 10px;
    border-radius: 50%;
    width: 36px;
    height: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 6px 16px rgba(0, 0, 0, 0.25);
    z-index: 10000;
    cursor: pointer;
}
#previewModal .preview-close:hover {
    background: rgba(0, 0, 0, 0.8);
}

/* 预览图片尺寸和交互 */
.preview-img {
    max-width: 95vw;
    max-height: 85vh;
    user-select: none;
    will-change: transform;
    cursor: grab;
    pointer-events: auto;
}

/* 退出动画 */
@keyframes popOut {
    from { transform: scale(1); opacity: 1; }
    to { transform: scale(0.9); opacity: 0; }
}
```

#### JS 变更 (images.js)
- `openImagePreview()`: 元数据使用 `innerHTML` 多行格式（文件名/大小/分辨率/分类各占一行 + 刷新按钮）
- `closePreview()`: 先播放 popOut 动画，延迟后清空容器
- `refreshPreviewMeta()`: HEAD 请求获取真实文件大小，与数据库值不同时调用 API 同步

### CSS 变更

#### layout.css - 统一 view-header
```css
.view-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px 24px;
    flex-shrink: 0;
}
.view-header h2 {
    font-size: 20px;
    font-weight: 600;
    flex: 1;
}
.view-header-actions {
    display: flex;
    gap: 8px;
    align-items: center;
}
```

#### components.css - 新增组件
- 锐化模态框布局（左侧缩略图+控制，右侧预览）
- 队列任务项样式
- 后台上传浮动指示器样式
- 上传标签切换样式
- 密码强度指示器样式
- 统计卡片网格（访问统计专用）
- 预览模态框样式优化（入场/退场动画、元数据左上角、圆形关闭按钮、pointer-events）
- 分片上传进度条样式（速度/ETA 显示）
- 安全水印遮罩样式
- 令牌详情面板样式（防复制保护）

#### responsive.css - 新视图适配
- 访问统计视图移动端布局
- 锐化模态框移动端堆叠布局
- 统计表格移动端隐藏次要列

## Data Models

### 访问统计 API 响应
```json
{
    "summary": {
        "total_requests": 1234,
        "unique_ips": 56,
        "unique_images": 78
    },
    "by_endpoint": [{"endpoint": "/user/pc", "cnt": 100}],
    "trend": [{"date": "2026-02-10", "cnt": 50}],
    "top_ips": [{"ip": "1.2.3.4", "cnt": 30, "user_agent": "..."}],
    "top_browsers": [{"browser": "Chrome", "cnt": 200}],
    "device_stats": [{"device": "Desktop", "cnt": 300}],
    "top_referers": [{"referer": "example.com", "cnt": 50}]
}
```

### 任务队列 API 响应
```json
{
    "items": [{
        "id": "task_001",
        "type": "compress",
        "status": "queued",
        "payload": {"source_path": "...", "size": "800x600"},
        "created_at": 1707580800,
        "updated_at": 1707580800,
        "attempts": 0,
        "error": null
    }]
}
```

### 图片锐化请求
```json
{
    "hash": "abc123",
    "sharpen": 50
}
```

### 分片上传初始化请求
```json
{
    "original_name": "photo.jpg",
    "total_size": 10485760,
    "chunk_size": 2097152,
    "total_chunks": 5,
    "user_id": "admin",
    "manual_type": "pc"
}
```

### 分片上传初始化响应
```json
{
    "success": true,
    "upload_id": "upload_abc123",
    "chunk_size": 2097152,
    "total_chunks": 5
}
```

### 分片上传进度查询响应
```json
{
    "success": true,
    "upload_id": "upload_abc123",
    "received_chunks": [0, 1, 3],
    "total_chunks": 5
}
```

### 图片替换请求 (FormData)
```
image: <WebP blob>
hash: "abc123"
username: "admin"
type: "pc"
```

### 加密存储格式
```
sessionStorage key → "v2_{base64(iv)}:{base64(ciphertext)}"
fallback key → "v2_xor_{xor_encoded_text}"
```



## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system -- essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Stats view init/destroy round-trip
*For any* stats view container, calling init() should populate the container with non-empty HTML, and calling destroy() should return the container to empty state. Calling init() then destroy() then init() should produce the same result as a single init().
**Validates: Requirements 1.2, 1.8**

### Property 2: Queue summary counts match task list
*For any* list of queue tasks with various statuses (queued, processing, done, failed), the rendered summary line counts should exactly match the count of tasks in each status category, and the total should equal the list length.
**Validates: Requirements 2.2**

### Property 3: Queue task rendering completeness
*For any* queue task object with type, status, payload, timestamps, and attempts, the rendered task HTML should contain all of these fields' formatted values.
**Validates: Requirements 2.3**

### Property 4: Invalid files list rendering
*For any* list of invalid file paths, the rendered invalids modal should contain exactly one checkbox per file, and the total checkbox count should equal the input list length.
**Validates: Requirements 3.2**

### Property 5: Sharpen slider value clamping
*For any* numeric input value, the sharpen slider should clamp the value to the range [0, 100]. Values below 0 should become 0, values above 100 should become 100.
**Validates: Requirements 4.3**

### Property 6: Upload tab switching exclusivity
*For any* tab name from the set {file, url, 301}, after switching to that tab, exactly one upload area should be visible and the other two should be hidden.
**Validates: Requirements 6.1**

### Property 7: Upload minimize/restore round-trip
*For any* upload state, minimizing the upload should hide the modal and show the floating indicator, and restoring should show the modal and hide the indicator. Minimize then restore should return to the original modal-visible state.
**Validates: Requirements 6.5, 6.6**

### Property 8: API overview search filter correctness
*For any* list of categories and any search keyword, the filtered results should only contain categories whose name includes the keyword (case-insensitive), and no matching category should be excluded.
**Validates: Requirements 7.1**

### Property 9: API overview type filter correctness
*For any* type filter value from {all, pc, mobile}, the rendered API cards should only contain cards matching the selected type (or all types if "all" is selected).
**Validates: Requirements 7.2**

### Property 10: Category statistics table rendering
*For any* list of category statistics objects (with username, count, size), the rendered table should contain exactly one row per category, and each row should display the category name, image count, and formatted storage size.
**Validates: Requirements 8.2, 8.3**

### Property 11: Password strength validation consistency
*For any* password string, the password strength checker should return a deterministic score and level. The score should increase monotonically as more complexity criteria are met (length, digits, mixed case, special characters).
**Validates: Requirements 9.3, 9.5**

### Property 12: Preview zoom clamping
*For any* sequence of zoom operations (wheel events), the preview scale should always remain within [0.5, 10]. No sequence of zoom-in or zoom-out operations should cause the scale to exceed these bounds.
**Validates: Requirements 11.3**

### Property 13: Preview metadata rendering completeness
*For any* image object with hash, size, username, and type fields, the rendered preview metadata should contain the filename (hash.webp), formatted file size, and category/type information.
**Validates: Requirements 11.2**

### Property 14: Preview close cleanup
*For any* opened preview, after closing, the preview container innerHTML should be empty and the modal should not have the "active" class. No image elements should remain in the container.
**Validates: Requirements 11.7**

### Property 15: Blur detection threshold correctness
*For any* Laplacian variance value computed from image pixel data, the blur detection should classify the image as blurry if and only if the variance is below the threshold (100). The variance computation should be deterministic for the same input pixel data.
**Validates: Requirements 13.1, 13.2**

### Property 16: Aspect ratio classification correctness
*For any* pair of positive integers (width, height), the orientation classification should assign exactly one class: "landscape" if width/height > 1.2, "portrait" if width/height < 0.8, or "square" otherwise. No image should have zero or more than one orientation class.
**Validates: Requirements 15.2, 15.3, 15.4**

### Property 17: FAB visibility determined by view
*For any* view name string, the FAB should be visible (have "show" class) if and only if the view is "images". For all other view names, the FAB should not have the "show" class.
**Validates: Requirements 16.2, 16.4**

### Property 18: Chunk splitting correctness
*For any* file size greater than the chunk size threshold (2MB), the calculated chunk count should equal `Math.ceil(fileSize / chunkSize)`, and given a set of already-received chunk indices, the remaining chunks to upload should be exactly the set difference of all chunk indices minus received indices.
**Validates: Requirements 18.1, 18.4**

### Property 19: Upload speed and ETA calculation
*For any* positive elapsed time (seconds) and positive uploaded byte count, the calculated speed should equal `uploadedBytes / elapsedTime`, and for any positive remaining byte count, the ETA should equal `remainingBytes / speed`. Speed should be formatted as KB/s when < 1MB/s, otherwise MB/s.
**Validates: Requirements 18.5**

### Property 20: Enhance minimum zoom calculation
*For any* pair of positive container dimensions (containerWidth, containerHeight) and positive image dimensions (imageWidth, imageHeight), the minimum zoom should equal `Math.max(containerWidth/imageWidth, containerHeight/imageHeight)`, ensuring the image always covers the preview container without black borders.
**Validates: Requirements 19.3**

### Property 21: Viewfinder position and size calculation
*For any* positive image dimensions, positive thumbnail display dimensions, positive preview container dimensions, valid zoom level, and valid view offset, the viewfinder width should equal `(containerWidth / zoom) * (thumbDisplayWidth / imageWidth)` and the viewfinder position should be proportionally mapped from the view offset to thumbnail coordinates.
**Validates: Requirements 19.1**

### Property 22: Sharpen identity property
*For any* valid ImageData (pixel array), applying the sharpen convolution with amount=0 should produce pixel values identical to the input for all non-edge pixels. The sharpen function should be deterministic for the same input.
**Validates: Requirements 20.1**

### Property 23: Watermark generation completeness
*For any* non-empty token ID string and valid viewport dimensions (width > 0, height > 0), the generated watermark should contain at least `Math.ceil(width/350) * Math.ceil(height/120)` watermark elements, and each element's text content should contain the token ID.
**Validates: Requirements 21.1, 21.2**

### Property 24: Token detail panel rendering completeness
*For any* token data object containing tokenId, issuedTime, expirationTime, and fingerprint fields, the rendered panel HTML should contain the token ID, formatted issued time, formatted expiration time, and all fingerprint fields. When certificate info is provided, the panel should additionally contain the certificate issuer and protocol version.
**Validates: Requirements 22.2, 22.3, 22.4, 22.5**

### Property 25: AES-256-GCM encryption round-trip
*For any* non-empty string value, encrypting with AES-256-GCM then decrypting with the same key should produce the original string. The encrypted output should start with the version prefix "v2_".
**Validates: Requirements 23.1, 23.2, 23.4**

### Property 26: XOR encryption round-trip
*For any* non-empty string value and any seed string, `xorDecrypt(xorEncrypt(value, seed), seed)` should produce the original value.
**Validates: Requirements 23.3**

## Error Handling

### 前端错误处理
- 访问统计加载失败：显示 Toast 错误提示，统计区域显示"加载失败"占位
- 任务队列加载失败：在队列列表区域显示错误信息和重试按钮
- 图片锐化处理失败：显示 Toast 错误提示，恢复原始图片状态
- 图片预览加载失败：显示"加载图片失败"文本，不阻塞其他操作
- 301 跳转图片预览失败：降级显示 URL 文本和"在新窗口打开"按钮
- URL 上传失败：显示具体错误信息，保留输入内容供重试
- 管理员操作失败：显示服务器返回的错误信息
- 封禁 IP 失败：显示错误提示，保留输入内容
- 分片上传初始化失败：降级为简单 XHR 上传
- 分片上传单个分片失败：重试最多 3 次，递增延迟（1s, 2s, 4s）
- 锐化客户端应用失败：显示 Toast 错误，恢复按钮状态
- 安全水印篡改检测：吊销令牌、清空页面、显示安全违规警告
- 加密存储解密失败：返回 null，清除损坏条目
- 令牌详情面板加载失败：静默处理，面板显示"信息不可用"

### 降级策略
- Canvas 锐化预览不可用时：提示用户浏览器不支持，禁用锐化功能
- 模糊检测失败时：静默忽略，不显示模糊角标
- HEAD 请求获取文件大小失败时：使用数据库中的大小值
- 缩略图重新生成失败时：静默处理，保留当前显示状态
- 缩略图手动重新生成轮询超时时：显示错误信息，恢复按钮状态
- Web Crypto API 不可用时：加密存储降级为 XOR 混淆
- HTTPS 证书信息不可用时：令牌详情面板隐藏证书区域

## Testing Strategy

### 测试框架
- JavaScript 前端：Vitest + fast-check（属性测试库）

### 单元测试
- 队列状态格式化函数
- 文件大小格式化函数
- 密码强度检测函数
- HTML 转义函数
- 上传标签切换逻辑
- 搜索过滤逻辑
- 模糊检测拉普拉斯方差计算
- 方向分类逻辑
- FAB 可见性逻辑
- 分片计算逻辑（chunk count、remaining chunks）
- 上传速度/ETA 计算
- 最小缩放计算
- 取景框位置/大小计算
- 锐化卷积核应用
- 水印生成（元素数量、文本内容）
- 令牌详情面板渲染
- XOR 加密/解密
- AES-256-GCM 加密/解密（需 Web Crypto API 环境）

### 属性测试 (Property-Based Testing)
- 使用 fast-check 库
- 每个属性测试最少运行 100 次迭代
- 每个正确性属性对应一个独立的属性测试
- 测试标注格式：**Feature: v2-feature-migration, Property {number}: {property_text}**

### 双重测试策略
- 单元测试：验证具体示例、边界条件、错误处理
- 属性测试：验证跨所有输入的通用属性
- 两者互补，共同提供全面覆盖
