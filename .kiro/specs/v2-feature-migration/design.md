# Design Document: V2 Feature Migration

## Overview

将 V1 的所有缺失功能迁移到 V2，遵循 V2 现有的模块化架构（PicAPI 命名空间、模块化 CSS/JS）。所有新增功能使用 V2 的 Flutter/Material Design 3 设计语言、glass-card 风格、teal/amber/coral 暖色调。V1 页面保持不变。

迁移范围：访问统计视图、任务队列详情、无效文件管理、图片锐化、图片预览模态框、右键菜单完善、上传功能完善、API 总览搜索筛选、分类统计表格、管理员管理、手动封禁 IP、排版优化。

## Architecture

### 文件变更概览

```
修改文件：
├── app/Views/admin/dashboard_v2.php    # 添加新视图、模态框 HTML
├── public/assets/js/admin/core.js      # ViewManager 支持 stats 视图
├── public/assets/js/admin/stats.js     # 添加访问统计功能
├── public/assets/js/admin/images.js    # 图片预览、锐化、右键菜单完善
├── public/assets/js/admin/upload.js    # URL/301 上传、后台上传指示器
├── public/assets/js/admin/users.js     # 分类统计表格
├── public/assets/js/admin/security.js  # 管理员管理、封禁 IP
├── public/assets/css/admin/layout.css  # view-header 统一布局
├── public/assets/css/admin/components.css  # 新组件样式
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

### 降级策略
- Canvas 锐化预览不可用时：提示用户浏览器不支持，禁用锐化功能
- 模糊检测失败时：静默忽略，不显示模糊角标
- HEAD 请求获取文件大小失败时：使用数据库中的大小值
- 缩略图重新生成失败时：静默处理，保留当前显示状态
- 缩略图手动重新生成轮询超时时：显示错误信息，恢复按钮状态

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

### 属性测试 (Property-Based Testing)
- 使用 fast-check 库
- 每个属性测试最少运行 100 次迭代
- 每个正确性属性对应一个独立的属性测试
- 测试标注格式：**Feature: v2-feature-migration, Property {number}: {property_text}**

### 双重测试策略
- 单元测试：验证具体示例、边界条件、错误处理
- 属性测试：验证跨所有输入的通用属性
- 两者互补，共同提供全面覆盖
