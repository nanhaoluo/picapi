# Implementation Plan: V2 Feature Migration

## Overview

将 V1 所有缺失功能逐步迁移到 V2，每个任务聚焦单一功能点，确保增量可验证。遵循 V2 现有的 PicAPI 命名空间和模块化 CSS/JS 架构。

## 安全与代码风格要求（所有任务通用）

- **安全性**：所有用户输入必须验证和转义（XSS 防护），API 调用必须包含 CSRF token，敏感操作需二次确认
- **代码风格**：JS 使用 Tab 缩进、单引号、const 优先、严格相等 `===`、语句末尾分号；PHP 使用 Tab 缩进、单引号、短数组语法
- **防御性编程**：所有可能为空的变量必须检查，所有错误必须捕获并记录，资源必须正确释放
- **命名空间**：所有新增 JS 代码必须挂载到 `PicAPI` 命名空间下
- **CSS 模块化**：新增样式按职责分配到对应 CSS 文件（layout/components/responsive/animations/theme）

## Tasks

- [x] 1. 图片预览模态框 - 替换 window.open 为模态框预览
  - [x] 1.1 在 `images.js` 中实现 `openImagePreview(img)` 方法，替换当前的 `window.open()` 逻辑
    - 打开 previewModal，显示加载动画
    - 加载图片到 previewContainer
    - 处理 301 跳转图片的降级显示
    - 更新 `openImagePreviewByHash` 调用 `openImagePreview`
    - 安全：图片 URL 必须验证协议（仅 http/https），使用 `textContent` 而非 `innerHTML` 显示文件名
    - _Requirements: 11.1, 11.4, 11.6_
  - [x] 1.2 在 `images.js` 中实现预览元数据显示
    - 在 previewMeta 区域显示文件名、大小、分辨率、分类信息
    - 使用 HEAD 请求获取真实文件大小
    - 添加刷新元数据按钮 (`refreshPreviewMeta`)
    - 安全：元数据值使用 `textContent` 渲染，防止 XSS
    - _Requirements: 11.2, 11.5_
  - [x] 1.3 在 `images.js` 中实现预览缩放和拖拽交互
    - `setupPreviewInteractions(el)`: 鼠标滚轮缩放 (0.5x-10x)
    - `applyPreviewTransform(el)`: 应用 translate + scale
    - 全局 mousemove/mouseup 事件处理拖拽
    - 安全：缩放值必须 clamp 到有效范围，防止极端值导致渲染异常
    - _Requirements: 11.3_
  - [x] 1.4 在 `images.js` 中实现 `closePreview()` 方法
    - 增加 currentPreviewId 防止并发加载冲突
    - 移除 active 类触发退出动画
    - 延迟清空容器内容（等待动画完成）
    - 安全：关闭时必须清除所有事件监听器和 Object URL，防止内存泄漏
    - _Requirements: 11.7, 11.8_

- [ ]* 1.5 编写属性测试：预览缩放范围限制
    - **Property 12: Preview zoom clamping**
    - **Validates: Requirements 11.3**

- [ ]* 1.6 编写属性测试：预览关闭清理
    - **Property 14: Preview close cleanup**
    - **Validates: Requirements 11.7**

- [ ]* 1.7 编写属性测试：预览元数据渲染完整性
    - **Property 13: Preview metadata rendering completeness**
    - **Validates: Requirements 11.2**

- [x] 2. Checkpoint - 确保图片预览功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 3. 右键菜单完善
  - [x] 3.1 在 `dashboard_v2.php` 中更新右键菜单 HTML，添加"图片锐化"和"更改分类"选项
    - 在 download 和 delete 之间添加 enhance 和 changeType 菜单项
    - 添加分隔线
    - _Requirements: 5.1_
  - [x] 3.2 在 `images.js` 的 `contextMenuAction` 中添加 enhance 和 changeType 处理
    - enhance: 调用 `openEnhanceModal(hash)`（暂时显示 Toast 提示）
    - changeType: 弹出分类选择 prompt 并调用 API
    - 安全：分类值必须验证为合法选项，API 调用必须携带 CSRF token
    - _Requirements: 5.2, 5.3_

- [x] 4. 上传功能完善 - URL/301 上传和后台上传
  - [x] 4.1 在 `dashboard_v2.php` 的上传模态框中添加标签切换 UI
    - 添加文件上传/URL上传/301跳转三个标签按钮
    - 添加 URL 输入区域 (`upload-url-area`)
    - 添加 301 输入区域 (`upload-301-area`)
    - 添加最小化按钮
    - _Requirements: 6.1, 6.2, 6.3, 6.4_
  - [x] 4.2 在 `dashboard_v2.php` 中添加后台上传浮动指示器 HTML
    - 固定定位在左下角
    - 显示旋转图标和上传进度文本
    - 点击恢复上传模态框
    - _Requirements: 6.5, 6.6_
  - [x] 4.3 在 `upload.js` 中实现标签切换逻辑 (`setUploadTab`)
    - 切换 file/url/301 三个区域的显示/隐藏
    - 更新标签按钮的 active 状态
    - _Requirements: 6.1_
  - [x] 4.4 在 `upload.js` 中实现 URL 上传和 301 跳转上传
    - `uploadByUrl()`: 读取 URL 输入，发送到服务器
    - `uploadBy301()`: 读取 301 URL 输入，发送到服务器
    - 更新 `startBatchUpload` 根据当前标签调用对应方法
    - 安全：URL 必须验证格式和协议（仅 http/https），防止 SSRF；输入值必须 trim 和转义
    - _Requirements: 6.2, 6.3_
  - [x] 4.5 在 `upload.js` 中实现最小化/恢复上传功能
    - `minimizeUpload()`: 关闭模态框，显示浮动指示器
    - `restoreUpload()`: 隐藏浮动指示器，打开模态框
    - `updateMiniIndicator(text)`: 更新浮动指示器文本
    - 安全：进度文本使用 `textContent` 更新
    - _Requirements: 6.4, 6.5, 6.6_

- [ ]* 4.6 编写属性测试：上传标签切换互斥性
    - **Property 6: Upload tab switching exclusivity**
    - **Validates: Requirements 6.1**

- [ ]* 4.7 编写属性测试：上传最小化/恢复往返
    - **Property 7: Upload minimize/restore round-trip**
    - **Validates: Requirements 6.5, 6.6**

- [x] 5. Checkpoint - 确保右键菜单和上传功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 6. API 总览搜索筛选
  - [x] 6.1 在 `dashboard_v2.php` 的仪表盘视图中添加搜索框和筛选控件
    - 在 API 预览卡片网格上方添加搜索输入框 (`api-search`)
    - 添加类型筛选下拉框 (`api-type-filter`: 全部/PC/Mobile)
    - 添加刷新预览按钮
    - _Requirements: 7.1, 7.2, 7.3_
  - [x] 6.2 在 `stats.js` 中实现 API 总览渲染和筛选逻辑
    - `renderApiOverview(forceRefresh)`: 根据搜索词和类型筛选渲染 API 卡片
    - `applyApiFilter()`: 读取搜索框和筛选值，重新渲染
    - `refreshApiOverview()`: 强制刷新所有预览图片
    - 从用户列表数据生成 API 卡片（复制 V1 的 renderApiOverview 逻辑）
    - 安全：搜索词必须转义后再用于 DOM 操作，筛选值必须验证为合法选项
    - _Requirements: 7.1, 7.2, 7.3, 7.4_

- [ ]* 6.3 编写属性测试：API 搜索过滤正确性
    - **Property 8: API overview search filter correctness**
    - **Validates: Requirements 7.1**

- [ ]* 6.4 编写属性测试：API 类型过滤正确性
    - **Property 9: API overview type filter correctness**
    - **Validates: Requirements 7.2**

- [x] 7. 分类统计表格
  - [x] 7.1 在 `dashboard_v2.php` 的仪表盘视图中添加分类统计表格容器
    - 在统计卡片网格和 API 预览之间添加 glass-card 容器
    - 包含标题"分类统计"和表格（分类名称、图片数量、占用空间）
    - _Requirements: 8.1, 8.2_
  - [x] 7.2 在 `stats.js` 的 `render(data)` 方法中添加分类统计渲染逻辑
    - 从 `data.user_stats` 数组读取数据
    - 渲染每行：分类名称、图片数量、格式化的存储大小
    - 安全：分类名称使用 `textContent` 渲染，数值必须验证为数字类型
    - _Requirements: 8.3_

- [ ]* 7.3 编写属性测试：分类统计表格渲染
    - **Property 10: Category statistics table rendering**
    - **Validates: Requirements 8.2, 8.3**

- [x] 8. 任务队列详情模态框
  - [x] 8.1 在 `dashboard_v2.php` 中添加任务队列模态框 HTML (`queueModal`)
    - 包含标题、刷新按钮、摘要行、可滚动任务列表、关闭按钮
    - _Requirements: 2.1, 2.5_
  - [x] 8.2 在 `dashboard_v2.php` 中为任务队列统计卡片添加点击事件
    - `stat-queue` 元素添加 `onclick` 打开队列模态框
    - _Requirements: 2.1_
  - [x] 8.3 在 `stats.js` 中实现 PicAPI.Queue 模块
    - `openDetails()`: 打开模态框并加载数据
    - `refresh()`: 调用 `/api/admin/queue/tasks` 获取任务列表
    - `renderList(items)`: 渲染任务列表（类型、状态、载荷、时间、尝试次数、错误信息）
    - 状态/类型/载荷/时间格式化辅助函数
    - 安全：任务载荷和错误信息使用 `textContent` 渲染，API 响应必须验证结构
    - _Requirements: 2.2, 2.3, 2.4, 2.5_

- [ ]* 8.4 编写属性测试：队列摘要计数
    - **Property 2: Queue summary counts match task list**
    - **Validates: Requirements 2.2**

- [ ]* 8.5 编写属性测试：队列任务渲染完整性
    - **Property 3: Queue task rendering completeness**
    - **Validates: Requirements 2.3**

- [x] 9. Checkpoint - 确保 API 总览、分类统计、任务队列功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 10. 访问统计视图
  - [x] 10.1 在 `dashboard_v2.php` 中添加访问统计导航项和视图容器
    - Nav Rail 中添加"访问统计"导航项（带图表 SVG 图标）
    - 添加空的 `stats-view` 视图容器
    - _Requirements: 1.1_
  - [x] 10.2 在 `core.js` 的 ViewManager 中注册 stats 视图
    - `switchView` 支持 'stats' 视图名
    - `loadViewData` 中添加 stats 视图的初始化调用
    - 离开 stats 视图时调用 destroy
    - _Requirements: 1.2, 1.8_
  - [x] 10.3 在 `stats.js` 中实现 `PicAPI.AccessStats.generateHTML()` 方法
    - 生成完整的统计页面 HTML（view-header + 筛选栏 + 摘要卡片 + 分布卡片 + 表格）
    - 包含时间段筛选、分类筛选（管理员可见）、刷新按钮
    - 管理员可见的清理按钮和健康检查区域
    - 安全：所有动态内容使用 `textContent`，筛选值必须验证
    - _Requirements: 1.3, 1.4, 1.5, 1.6, 1.7, 1.9, 1.10_
  - [x] 10.4 在 `stats.js` 中实现 `PicAPI.AccessStats.init()` 和 `destroy()` 方法
    - init: 注入 HTML 到 stats-view 容器，调用 loadStats
    - destroy: 清空容器 HTML，重置 initialized 标志
    - 安全：destroy 必须清除所有定时器和事件监听器，防止内存泄漏
    - _Requirements: 1.2, 1.8_
  - [x] 10.5 在 `stats.js` 中实现访问统计数据加载和渲染
    - `loadStats()`: 调用 `/api/admin/access-stats` 获取数据
    - `renderStats(data)`: 渲染摘要数字
    - `renderEndpoints(endpoints)`: 渲染端点分布
    - `renderTrend(trend)`: 渲染每日趋势
    - `renderTopIPs(ips)`: 渲染热门 IP 表格
    - `renderBrowserStats(browsers)`: 渲染浏览器统计
    - `renderDeviceStats(devices)`: 渲染设备统计
    - `renderRefererStats(referers)`: 渲染来源统计
    - 安全：所有 API 响应数据必须验证结构，IP 地址和 User-Agent 使用 `textContent` 渲染
    - _Requirements: 1.3, 1.4, 1.5_
  - [x] 10.6 在 `stats.js` 中实现访问日志分页加载
    - `loadAccessLogs(page)`: 调用 API 获取分页日志
    - 渲染日志表格（时间、分类、端点、类型、IP、客户端、来源）
    - 渲染分页控件
    - 安全：页码参数必须验证为正整数，日志内容使用 `textContent` 渲染
    - _Requirements: 1.6_
  - [x] 10.7 在 `stats.js` 中实现日志清理和健康检查（管理员功能）
    - `cleanupLogs()`: 调用清理 API
    - `loadHealthCheck()`: 加载并渲染健康检查数据
    - 安全：清理操作必须二次确认，API 调用携带 CSRF token
    - _Requirements: 1.9, 1.10_

- [ ]* 10.8 编写属性测试：统计视图初始化/销毁往返
    - **Property 1: Stats view init/destroy round-trip**
    - **Validates: Requirements 1.2, 1.8**

- [x] 11. Checkpoint - 确保访问统计视图功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 12. 无效文件管理模态框
  - [x] 12.1 在 `dashboard_v2.php` 中添加无效文件模态框 HTML (`invalidsModal`)
    - 包含标题、全选复选框、文件列表容器、关闭/归档下载/删除按钮
    - _Requirements: 3.1, 3.2, 3.3, 3.4_
  - [x] 12.2 在 `images.js` 中实现无效文件管理功能
    - `openInvalidsModal(items)`: 渲染无效文件列表到模态框并打开
    - `selectAllInvalids(chk)`: 全选/取消全选
    - `deleteSelectedInvalids()`: 删除选中的无效文件
    - `archiveSelectedInvalids()`: 归档下载选中的无效文件
    - 安全：文件名使用 `textContent` 渲染，删除操作必须二次确认，API 调用携带 CSRF token
    - _Requirements: 3.1, 3.2, 3.3, 3.4_

- [ ]* 12.3 编写属性测试：无效文件列表渲染
    - **Property 4: Invalid files list rendering**
    - **Validates: Requirements 3.2**

- [x] 13. 图片锐化功能
  - [x] 13.1 在 `dashboard_v2.php` 中添加图片锐化模态框 HTML (`enhanceModal`)
    - 左侧：缩略图 canvas + 取景框 + 锐化强度滑块 (0-100) + 重置/取消/应用按钮
    - 右侧：1:1 像素预览 canvas + 处理中遮罩
    - _Requirements: 4.1, 4.2, 4.3, 4.5_
  - [x] 13.2 在 `images.js` 中实现锐化模态框打开和图片加载
    - `openEnhanceModal(hash)`: 加载原图到缩略图 canvas，初始化取景框
    - 设置预览 canvas 的拖拽和缩放交互
    - 安全：图片 hash 必须验证格式（仅允许十六进制字符），canvas 操作需 try-catch 防止跨域错误
    - _Requirements: 4.1, 4.2_
  - [x] 13.3 在 `images.js` 中实现锐化预览和应用
    - `updateEnhancePreview()`: 读取滑块值，在预览 canvas 上应用卷积锐化
    - `resetEnhanceSettings()`: 重置滑块为 0，恢复原始预览
    - `applyEnhancement()`: 发送锐化参数到服务器 API
    - 安全：滑块值必须 clamp 到 0-100 范围，API 调用携带 CSRF token，应用前二次确认
    - _Requirements: 4.3, 4.4, 4.5, 4.6_

- [ ]* 13.4 编写属性测试：锐化滑块值范围限制
    - **Property 5: Sharpen slider value clamping**
    - **Validates: Requirements 4.3**

- [x] 14. Checkpoint - 确保无效文件管理和图片锐化功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 15. 管理员管理功能
  - [x] 15.1 在 `dashboard_v2.php` 中添加管理员管理相关模态框 HTML
    - `adminUserModal`: 新增管理员（用户名、密码、确认密码、密码强度指示器）
    - `resetAdminPwdModal`: 重置管理员密码（新密码、确认密码、密码强度指示器）
    - `deleteAdminModal`: 删除管理员确认（显示管理员名称、输入当前密码确认）
    - _Requirements: 9.2, 9.3, 9.4, 9.5_
  - [x] 15.2 在 `security.js` 中实现管理员列表加载和渲染
    - `loadAdmins()`: 调用 `/api/admin/users?role=admin` 获取管理员列表
    - 渲染管理员表格（ID、用户名、创建时间、状态、操作按钮）
    - 当前登录用户显示"当前登录"标签
    - 安全：用户名使用 `textContent` 渲染，操作按钮根据权限动态显示
    - _Requirements: 9.1_
  - [x] 15.3 在 `security.js` 中实现创建管理员功能
    - `createAdminUser()`: 验证输入、密码强度检查、双层加密、调用 API
    - `checkPasswordStrength(pwd)`: 密码强度检测（长度、数字、大小写、特殊字符）
    - 安全：密码必须客户端加密后传输，用户名必须验证长度和字符范围，API 调用携带 CSRF token
    - _Requirements: 9.2, 9.3_
  - [x] 15.4 在 `security.js` 中实现删除管理员和重置密码功能
    - `confirmDeleteAdmin()`: 验证密码、双层加密、调用删除 API
    - `submitResetAdminPassword()`: 验证密码匹配和强度、双层加密、调用重置 API
    - 安全：删除操作必须输入当前密码确认，密码重置必须验证两次输入一致，所有密码传输前加密
    - _Requirements: 9.4, 9.5_

- [ ]* 15.5 编写属性测试：密码强度验证一致性
    - **Property 11: Password strength validation consistency**
    - **Validates: Requirements 9.3, 9.5**

- [x] 16. 手动封禁 IP 模态框
  - [x] 16.1 在 `dashboard_v2.php` 中添加封禁 IP 模态框 HTML (`banIPModal`)
    - IP 地址输入框、封禁时长输入框（默认 3600）、封禁原因输入框
    - 取消和确认封禁按钮
    - _Requirements: 10.1, 10.3_
  - [x] 16.2 在 `security.js` 中实现封禁 IP 功能
    - `showBanIPModal()`: 打开模态框
    - `confirmBanIP()`: 读取输入、验证、调用封禁 API
    - 安全：IP 地址必须验证格式（IPv4/IPv6），封禁时长必须为正整数且有上限，原因文本必须转义，API 调用携带 CSRF token
    - _Requirements: 10.2_

- [x] 17. V2 排版优化
  - [x] 17.1 在 `layout.css` 中添加统一的 view-header 样式
    - `.view-header`: flex 布局，对齐 hamburger + 标题 + 操作按钮
    - `.view-header h2`: 统一字号和字重
    - `.view-header-actions`: 操作按钮容器
    - _Requirements: 12.1_
  - [x] 17.2 在 `components.css` 中添加新增组件的样式
    - 锐化模态框布局（左右分栏）
    - 队列任务项样式
    - 后台上传浮动指示器样式
    - 上传标签切换按钮样式
    - 密码强度指示器样式
    - 预览模态框增强样式（加载动画、降级显示）
    - _Requirements: 12.2, 12.3_
  - [x] 17.3 在 `responsive.css` 中添加新视图和模态框的响应式规则
    - 访问统计视图移动端：统计卡片单列、表格隐藏次要列
    - 锐化模态框移动端：左右分栏改为上下堆叠
    - 队列模态框移动端：适配小屏幕
    - _Requirements: 12.4_

- [x] 18. Final Checkpoint - 全面验证
  - 确保所有功能正常工作，所有测试通过，如有问题请询问用户。

- [x] 19. 模糊图片检测 - 移植 V1 的 detectBlur 算法
  - [x] 19.1 在 `images.js` 中实现 `detectBlur(imgEl, hash)` 方法
    - 创建临时 canvas，将缩略图绘制到 canvas（最大 200x200）
    - 获取像素数据，计算灰度值（R*0.299 + G*0.587 + B*0.114）
    - 对每个非边缘像素计算拉普拉斯算子值（4*center - top - bottom - left - right）
    - 计算拉普拉斯值的方差
    - 方差 < 100 时，在 `.image-item` 上添加 `.blur-badge` 元素，文本为"模糊"
    - 整个函数用 try-catch 包裹，失败时静默忽略（防止跨域 canvas 错误）
    - _Requirements: 13.1, 13.2, 13.3_

  - [x] 19.2 在 `images.js` 的 `onThumbLoad(imgEl, hash)` 中调用 `detectBlur`
    - 替换当前空函数体，添加 `this.detectBlur(imgEl, hash);` 调用
    - _Requirements: 13.1_

- [ ]* 19.3 编写属性测试：模糊检测阈值正确性
    - **Property 15: Blur detection threshold correctness**
    - **Validates: Requirements 13.1, 13.2**

- [x] 20. 缩略图方向分类 - 移植 V1 的方向检测逻辑
  - [x] 20.1 在 `images.js` 中实现 `classifyOrientation(imgEl)` 方法
    - 获取 `imgEl.closest('.image-item')` 元素
    - 计算 `ratio = imgEl.naturalWidth / imgEl.naturalHeight`
    - 移除已有的 `landscape`、`portrait`、`square` class
    - ratio > 1.2 → 添加 `landscape` class
    - ratio < 0.8 → 添加 `portrait` class
    - 其他 → 添加 `square` class
    - _Requirements: 15.1, 15.2, 15.3, 15.4_

  - [x] 20.2 在 `images.js` 的 `onThumbLoad(imgEl, hash)` 中调用 `classifyOrientation`
    - 在 `detectBlur` 调用之后添加 `this.classifyOrientation(imgEl);`
    - _Requirements: 15.1_

- [ ]* 20.3 编写属性测试：宽高比分类正确性
    - **Property 16: Aspect ratio classification correctness**
    - **Validates: Requirements 15.2, 15.3, 15.4**

- [x] 21. Checkpoint - 确保模糊检测和方向分类正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 22. 缩略图加载失败自动重新生成 - 增强 onThumbError
  - [x] 22.1 修改 `images.js` 中的 `onThumbError(imgEl, hash)` 方法
    - 保留 `imgEl.onerror = null;` 防止循环
    - 调用 `fetch('/api/admin/images/regenerate-thumb', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ hash }) })`
    - 成功响应后：设置 `imgEl.src = '/temp/' + hash + '.webp?t=' + Date.now();`
    - 失败时：回退到原图路径 `/uploads/${username}/${type}/${hash}.webp`（保留现有逻辑作为兜底）
    - 整个 fetch 用 `.catch(() => {})` 静默处理网络错误
    - _Requirements: 14.1, 14.2, 14.3_

- [x] 23. 缩略图手动重新生成 - 实现 regenerateThumb
  - [x] 23.1 在 `images.js` 中实现 `regenerateThumb(hash, btnEl)` 方法
    - 保存 `btnEl` 的原始文本
    - 设置按钮文本为"排队中..."
    - 调用 `/api/admin/thumbs/enqueue` POST 请求，body 为 `{ hash }`
    - 失败时显示 Toast 错误，恢复按钮文本，return
    - 成功后获取 `job_id`，设置按钮文本为"生成中..."
    - 启动轮询函数 `poll()`：
      - 先调用 `/api/admin/thumbs/tick` POST 触发处理
      - 再调用 `/api/admin/thumbs/status?job_id=xxx` GET 查询状态
      - status === 'done'：Toast 成功，恢复按钮，刷新缩略图 `imgEl.src = src + '?t=' + Date.now()`
      - status === 'failed'：Toast 错误信息，恢复按钮
      - 其他状态：`setTimeout(poll, 1000)` 继续轮询
    - 整个方法用 try-catch 包裹
    - _Requirements: 17.1, 17.2, 17.3, 17.4_

  - [x] 23.2 导出 `regenerateThumb` 到全局作用域
    - 在 images.js 底部添加 `window.regenerateThumb = (hash) => window.PicAPI.Images.regenerateThumb(hash, event?.target);`
    - _Requirements: 17.1_

- [x] 24. Checkpoint - 确保缩略图重新生成功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [x] 25. 移动端 FAB 浮动操作按钮
  - [x] 25.1 在 `dashboard_v2.php` 中添加 FAB HTML
    - 在 `</body>` 前添加 FAB 按钮元素
    - 包含 SVG 加号图标和"上传"文本
    - 初始 `style="display:none;"` 隐藏
    - 添加 `onclick` 调用 `PicAPI.ViewManager.handleFabClick()`
    - _Requirements: 16.1, 16.2_

  - [x] 25.2 在 `components.css` 中添加 FAB 样式
    - `.fab`: 固定定位右下角，56x56，圆角 16px，主色背景
    - `.fab-extended`: 自动宽度，padding 0 20px，gap 12px
    - `.fab-text`: 14px 字号
    - 桌面端 `@media (min-width: 769px)` 强制 `display: none !important`
    - 移动端 `@media (max-width: 768px)` `.fab.show` 显示为 `display: flex !important`
    - hover/active 状态效果
    - _Requirements: 16.1_

  - [x] 25.3 在 `core.js` 的 ViewManager 中实现 FAB 控制逻辑
    - 添加 `updateFabState(view)` 方法：view === 'images' 时添加 `.show` class，否则移除
    - 添加 `handleFabClick()` 方法：当前视图为 images 时打开上传模态框
    - 在 `switchView()` 方法中调用 `updateFabState(view)`
    - _Requirements: 16.2, 16.3, 16.4_

- [ ]* 25.4 编写属性测试：FAB 可见性由视图决定
    - **Property 17: FAB visibility determined by view**
    - **Validates: Requirements 16.2, 16.4**

- [x] 26. Final Checkpoint - 全面验证所有新增功能
  - 确保所有功能正常工作，所有测试通过，如有问题请询问用户。

- [-] 27. 图片预览样式优化 - 对齐 V1 预览体验
  - [x] 27.1 在 `components.css` 中更新预览模态框样式
    - 预览容器添加入场动画：`transform: scale(0.95); opacity: 0` → `scale(1); opacity: 1`，使用 `cubic-bezier(0.16, 1, 0.3, 1)` 缓动
    - 元数据移至左上角：`position: fixed; top: 4px; left: 4px; background: rgba(0,0,0,0.7)`
    - 关闭按钮改为圆形：`width: 36px; height: 36px; border-radius: 50%; background: rgba(0,0,0,0.65); top: 48px; right: 48px`
    - 预览图片尺寸：`max-width: 95vw; max-height: 85vh`
    - 容器 `pointer-events: none`，图片和关闭按钮 `pointer-events: auto`
    - 添加退出动画 `@keyframes popOut`
    - _Requirements: 24.1, 24.2, 24.3, 24.4, 24.5_
  - [x] 27.2 在 `images.js` 中更新预览元数据为多行格式
    - 元数据使用多行 HTML：文件名、大小、分辨率、分类各占一行（`<br>` 分隔）
    - 添加刷新按钮到元数据末尾
    - _Requirements: 24.1_
  - [x] 27.3 在 `images.js` 中更新 `openImagePreview` 添加入场动画
    - 图片加载完成后给 `previewContainer` 添加 `active` class 触发动画
    - _Requirements: 24.3_
  - [x] 27.4 在 `images.js` 中更新 `closePreview` 添加退出动画
    - 关闭时先播放 popOut 动画（scale 1→0.9 + opacity fade-out）
    - 动画完成后（约 200ms）再清空容器内容
    - _Requirements: 24.6_
  - [x] 27.5 在 `images.js` 中更新 `refreshPreviewMeta` 添加 HEAD 请求获取真实文件大小
    - HEAD 请求获取 Content-Length
    - 与数据库值不同时调用 API 同步更新
    - 失败时使用数据库中的大小值
    - _Requirements: 24.7_

- [ ] 28. Checkpoint - 确保预览样式优化正常
  - 确保预览入场/退场动画流畅，元数据显示正确，如有问题请询问用户。

- [ ] 29. 分片上传（断点续传）
  - [ ] 29.1 在 `upload.js` 中实现 `PicAPI.ResumableUploader` 模块
    - 常量定义：`CHUNK_SIZE = 2MB`、`CONCURRENCY = 3`、`MAX_RETRIES = 3`
    - `upload(file, userId, manualType, onProgress)`: 判断文件大小，超过阈值走分片流程
    - `initUpload()`: POST `/api/admin/upload/init` 获取 upload_id
    - `uploadChunk()`: POST `/api/admin/upload/chunk` 上传单个分片，带重试（递增延迟 1s/2s/4s）
    - `completeUpload()`: POST `/api/admin/upload/complete` 完成上传
    - `queryProgress()`: GET `/api/admin/upload/progress` 查询已上传分片（断点续传）
    - 并发控制：最多 CONCURRENCY 个分片同时上传
    - 安全：upload_id 必须验证格式，分片索引必须在有效范围内
    - _Requirements: 18.1, 18.2, 18.3, 18.4, 18.7_
  - [ ] 29.2 在 `upload.js` 中实现上传速度和 ETA 计算
    - `calculateSpeed(startTime, uploadedBytes)`: 返回格式化的速度字符串（KB/s 或 MB/s）
    - `calculateETA(speed, remainingBytes)`: 返回格式化的剩余时间字符串
    - 在上传进度回调中更新速度和 ETA 显示
    - _Requirements: 18.5_
  - [ ] 29.3 在 `upload.js` 中修改 ZIP 上传逻辑
    - 移除 ZIP 上传的"开发中"提示
    - ZIP 文件使用相同的分片上传流程
    - _Requirements: 18.6_
  - [ ] 29.4 在 `upload.js` 中集成分片上传到现有上传流程
    - 修改 `startBatchUpload` 或 `uploadSingleFile`，文件大小 > 2MB 时调用 `ResumableUploader.upload()`
    - 初始化失败时降级为简单 XHR 上传
    - _Requirements: 18.1, 18.7_

- [ ]* 29.5 编写属性测试：分片计算正确性
    - **Property 18: Chunk splitting correctness**
    - **Validates: Requirements 18.1, 18.4**

- [ ]* 29.6 编写属性测试：上传速度和 ETA 计算
    - **Property 19: Upload speed and ETA calculation**
    - **Validates: Requirements 18.5**

- [ ] 30. 锐化编辑器取景框和缩放增强
  - [ ] 30.1 在 `images.js` 中增强锐化模态框的取景框功能
    - 添加 `enhanceZoom`、`enhanceViewOffset`、`enhanceDragging` 状态变量
    - 实现 `setupEnhanceInteractions()`: 预览区域的鼠标拖拽和滚轮缩放事件
    - 实现 `updateViewfinder()`: 根据缩放和偏移计算取景框在缩略图上的位置和大小
    - 实现 `updateEnhanceCanvasTransform()`: 应用缩放和偏移到预览 canvas
    - 实现 `updateZoomDisplay()`: 更新缩放百分比文本
    - 实现 `resetEnhanceZoom()`: 重置缩放到默认级别
    - 最小缩放 = max(容器宽/图宽, 容器高/图高)，最大缩放 = 4x
    - 安全：缩放值和偏移量必须 clamp 到有效范围
    - _Requirements: 19.1, 19.2, 19.3, 19.4, 19.5, 19.6_
  - [ ] 30.2 在 `dashboard_v2.php` 中更新锐化模态框 HTML
    - 添加取景框元素 `#enhanceViewfinder`（半透明叠加在缩略图 canvas 上）
    - 添加缩放百分比显示和图片尺寸显示
    - 添加重置缩放按钮
    - _Requirements: 19.1, 19.5, 19.6_

- [ ]* 30.3 编写属性测试：最小缩放计算
    - **Property 20: Enhance minimum zoom calculation**
    - **Validates: Requirements 19.3**

- [ ]* 30.4 编写属性测试：取景框位置和大小计算
    - **Property 21: Viewfinder position and size calculation**
    - **Validates: Requirements 19.1**

- [ ] 31. 锐化客户端应用
  - [ ] 31.1 在 `images.js` 中增强 `applyEnhancement()` 方法
    - 在全分辨率 canvas 上绘制原图并应用卷积锐化
    - `canvas.toBlob('image/webp', 0.92)` 导出 WebP blob
    - 构建 FormData（image blob + hash + username + type）
    - POST `/api/admin/images/replace` 上传替换
    - 上传中禁用按钮并显示 spinner + "上传中"
    - 成功后关闭模态框并刷新图片列表
    - 安全：hash 必须验证格式，API 调用携带 CSRF token
    - _Requirements: 20.1, 20.2, 20.3, 20.4, 20.5_
  - [ ] 31.2 在 `images.js` 中实现 `applySharpen(imageData, amount)` 纯函数
    - 3x3 卷积核：`[0, -a, 0, -a, 1+4a, -a, 0, -a, 0]`
    - 逐像素应用，边缘像素直接复制
    - 输出值 clamp 到 [0, 255]
    - _Requirements: 20.1_

- [ ]* 31.3 编写属性测试：锐化恒等性
    - **Property 22: Sharpen identity property**
    - **Validates: Requirements 20.1**

- [ ] 32. Checkpoint - 确保分片上传和锐化增强功能正常
  - 确保所有测试通过，如有问题请询问用户。

- [ ] 33. 安全水印遮罩
  - [ ] 33.1 在 `dashboard_v2.php` 中添加安全水印容器 HTML
    - 在 body 内添加 `#security-watermark` 元素
    - `position: fixed; inset: 0; pointer-events: none; z-index: 99999; display: none`
    - _Requirements: 21.1, 21.3_
  - [ ] 33.2 在 `security.js` 中实现 `PicAPI.SecurityWatermark` 模块
    - `generate(tokenId)`: 计算网格（350px × 120px 间距），生成对角线旋转水印元素
    - `show()` / `hide()`: 显示/隐藏水印容器
    - `protect()`: 启动 MutationObserver 监听容器和 body 变化 + 定期完整性检查（每 3 秒）
    - `stopProtection()`: 清理 observer 和 interval
    - `onTampered(reason)`: 吊销令牌、清空页面、显示警告
    - `showTamperWarning(reason, count)`: Material 3 风格的安全违规警告界面
    - `setupResize()`: 窗口 resize 防抖重新生成水印
    - 安全：水印更新时设置 `updating` 标志避免误触发篡改检测
    - _Requirements: 21.1, 21.2, 21.3, 21.4, 21.5, 21.6_

- [ ]* 33.3 编写属性测试：水印生成完整性
    - **Property 23: Watermark generation completeness**
    - **Validates: Requirements 21.1, 21.2**

- [ ] 34. 令牌详情面板
  - [ ] 34.1 在 `dashboard_v2.php` 中添加令牌详情面板 HTML
    - 在 `token-info-wrapper` 内添加 `#token-detail-panel` 元素
    - 包含 SSL 证书详情、令牌信息、客户端指纹、加密详情区域
    - 使用 `user-select: none` 和 `data-text` 属性防复制
    - _Requirements: 22.1, 22.6_
  - [ ] 34.2 在 `security.js` 中实现 `PicAPI.TokenDetail` 模块
    - `update()`: 填充令牌 ID、签发/过期时间、剩余有效期、客户端指纹、加密详情
    - `setupHover()`: mouseenter 显示面板、mouseleave 隐藏面板
    - `getHTTPSCertificateInfo()`: 获取协议、密钥交换等信息
    - 有 HTTPS 证书信息时显示证书区域，否则隐藏
    - 安全：所有动态内容使用 `textContent` 或 `data-text` 属性渲染
    - _Requirements: 22.2, 22.3, 22.4, 22.5, 22.6_

- [ ]* 34.3 编写属性测试：令牌详情面板渲染完整性
    - **Property 24: Token detail panel rendering completeness**
    - **Validates: Requirements 22.2, 22.3, 22.4, 22.5**

- [ ] 35. 访问控制加密存储
  - [ ] 35.1 在 `crypto.js` 中实现 `PicAPI.EncryptedStorage` 模块
    - `init()`: 生成浏览器指纹派生密钥
    - `generateKey()`: SHA-256 哈希浏览器指纹 → 导入为 AES-256-GCM 密钥
    - `getBrowserFingerprint()`: 收集 UA + 语言 + 屏幕分辨率 + 时区 + 平台
    - `setItem(key, value)`: AES-256-GCM 加密 → `v2_{iv}:{ciphertext}` 存入 sessionStorage
    - `getItem(key)`: 读取 → 检查 `v2_` 前缀 → 解密 → 返回明文
    - `removeItem(key)`: 删除条目
    - 安全：解密失败时返回 null 并清除损坏条目，密钥不可导出
    - _Requirements: 23.1, 23.2, 23.4, 23.5_
  - [ ] 35.2 在 `crypto.js` 中实现 XOR fallback
    - `xorEncrypt(text, seed)`: XOR 混淆编码
    - `xorDecrypt(text, seed)`: XOR 解混淆
    - 当 `crypto.subtle` 不可用时（非 HTTPS）自动使用 XOR fallback
    - 存储格式：`v2_xor_{encoded}`
    - _Requirements: 23.3_
  - [ ] 35.3 在 `security.js` 中集成加密存储到访问控制流程
    - 令牌获取后使用 `EncryptedStorage.setItem()` 存储
    - 令牌读取使用 `EncryptedStorage.getItem()`
    - 令牌吊销/过期时使用 `EncryptedStorage.removeItem()` 清除
    - _Requirements: 23.1, 23.2_

- [ ]* 35.4 编写属性测试：AES-256-GCM 加密往返
    - **Property 25: AES-256-GCM encryption round-trip**
    - **Validates: Requirements 23.1, 23.2, 23.4**

- [ ]* 35.5 编写属性测试：XOR 加密往返
    - **Property 26: XOR encryption round-trip**
    - **Validates: Requirements 23.3**

- [ ] 36. Final Checkpoint - 全面验证所有 R18-R24 新增功能
  - 确保所有功能正常工作，所有测试通过，如有问题请询问用户。

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties
- Unit tests validate specific examples and edge cases
- 所有新增 JS 代码遵循 PicAPI 命名空间模式
- 所有新增 CSS 遵循现有模块化结构
- V1 页面 (dashboard_v1.php) 不做任何修改
- 每个任务完成后必须 git commit
