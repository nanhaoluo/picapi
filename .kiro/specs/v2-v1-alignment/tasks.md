# Implementation Plan: V2-V1 Alignment

## Overview

按模块逐步实现 V2 与 V1 的功能对齐，先完成核心功能（防火墙配置、分类表格、图片管理），再优化视觉样式。每个任务粒度控制在单个方法或单个 UI 区块级别。

## Tasks

- [x] 1. 防火墙完整配置面板 — 渲染层
  - [x] 1.1 在 `security.js` 中新增 `_renderConfigPanel(config)` 方法，生成四个配置分组的 HTML
    - 生成"速率限制"分组：guest_rate_limit、user_rate_limit、heavy_rate_limit、upload_rate_limit 四个 number input
    - 生成"登录保护"分组：login_max_attempts、login_lockout_time 两个 number input
    - 生成"自动封禁"分组：auto_ban_threshold、auto_ban_duration、suspicious_threshold、suspicious_window 四个 number input
    - 生成"功能开关"分组：enabled、rate_limit_enabled、auto_ban_enabled、suspicious_detection_enabled 四个 toggle checkbox
    - 生成 token_validity_minutes 单独 input
    - 每个 input 设置 id 属性（如 `fw-cfg-guest-rate-limit`）、min/max 属性、当前值从 config 参数填充
    - 底部生成"保存配置"和"恢复默认"两个按钮
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.10_

  - [x] 1.2 修改 `_renderAccessControl()` 方法，替换现有的简单"速率限制配置"卡片为完整配置面板
    - 删除现有的 `rate-limit-inline` 区块和 `save-rate-limit-btn` 按钮
    - 在"封禁 IP 管理"卡片之后插入新的"防火墙配置"section-card，内部调用 `_renderConfigPanel(config)`
    - 保留"防火墙状态"和"封禁 IP 管理"卡片不变
    - 在最后添加"管理员管理"section-card，包含 `admin-table-container` div
    - _Requirements: 8.1, 8.4, 8.5_

  - [x] 1.3 优化封禁 IP 表格，增加封禁原因和剩余时长列
    - 表头改为：IP 地址、封禁原因、封禁时间、剩余时长、操作
    - 每行渲染 `r.reason || '-'` 和计算剩余时长（基于 `r.duration` 和 `r.banned_at`）
    - _Requirements: 8.3_

- [x] 2. 防火墙完整配置面板 — 交互层
  - [x] 2.1 实现 `saveFirewallConfig()` 方法
    - 从 DOM 读取所有 16 个配置字段值（number input 用 `parseInt`，checkbox 用 `.checked`）
    - 对每个数值字段做 `isNaN` 检查和 min/max 范围验证，无效时 showToast 并 return
    - 组装完整 config 对象
    - 通过 `PicAPI.API.post('/api/admin/firewall/config', config)` 发送（安全令牌自动附加）
    - 成功后 showToast + `location.reload()`
    - 失败时 showToast 错误信息
    - _Requirements: 1.6, 1.7_

  - [x] 2.2 实现保存前令牌有效期检查
    - 在 `saveFirewallConfig()` 开头检查 `PicAPI.TokenDetail` 中的 `expirationTime`
    - 若 `expirationTime - Date.now() < 30000`（不足 30 秒），先调用 `this.initAccessControl()` 刷新令牌
    - 刷新完成后再执行保存逻辑
    - _Requirements: 1.11_

  - [x] 2.3 实现 `resetFirewallConfig()` 方法
    - 弹出 confirm 确认对话框
    - 通过 `PicAPI.API.post('/api/admin/firewall/config/reset', {})` 发送重置请求
    - 成功后用返回的 config 数据重新调用 `_renderConfigPanel()` 更新表单
    - 同时重新加载封禁 IP 列表（调用 `_loadFirewallConfig`）
    - _Requirements: 1.8, 1.9_

  - [x] 2.4 绑定配置面板按钮事件
    - 在 `_renderAccessControl()` 末尾，用 `addEventListener` 绑定保存按钮到 `saveFirewallConfig()`
    - 绑定重置按钮到 `resetFirewallConfig()`
    - 删除旧的 `save-rate-limit-btn` 事件绑定和 `updateRateLimit()` 方法调用
    - _Requirements: 1.6, 1.8_

- [ ] 3. Checkpoint — 防火墙配置面板
  - 在浏览器中验证：配置面板加载、字段填充、保存、重置、令牌刷新
  - 确认 `PicAPI.API.post` 调用携带安全令牌
  - 确认所有输入验证正常工作

- [ ] 4. 分类管理表格增强 — 列和渲染
  - [ ] 4.1 修改 `dashboard_v2.php` 中 `#users-table` 的 `<thead>` 列头
    - 从 `<th>ID</th><th>分类名称</th><th class="mobile-hide">创建时间</th><th>操作</th>` (4列)
    - 改为 `<th>ID</th><th>分类名称</th><th>账号状态</th><th>自适应</th><th>安全模式</th><th class="mobile-hide">创建时间</th><th>操作</th>` (7列)
    - 同步更新 skeleton loading 的 `colspan` 从 4 改为 7
    - _Requirements: 6.1_

  - [ ] 4.2 重写 `users.js` 中 `renderUsers()` 的行渲染逻辑
    - 每行 7 列：ID、分类名称（含临时密码）、账号状态 badge、自适应 toggle、安全模式 toggle、创建时间、操作按钮
    - 账号状态列：`u.is_account` 为 true 时渲染 `<span class="badge-account">账号</span>`，否则 `<span class="badge-category-only">仅分类</span>`
    - 分类名称列：保留现有的 `first_login_reset_required` + `temp_password` 临时密码显示逻辑
    - _Requirements: 6.1, 6.2, 6.5_

  - [ ] 4.3 在每行渲染自适应模式 toggle switch
    - 使用 `<label class="toggle-switch">` 包裹 `<input type="checkbox" data-toggle="adaptive" data-user-id="${u.id}">`
    - checked 状态由 `u.adaptive_enabled == 1` 决定
    - 绑定 `onchange` 事件调用 `PicAPI.UserManager.toggleAdaptive(u.id, this.checked)`
    - _Requirements: 2.1_

  - [ ] 4.4 在每行渲染安全模式 toggle switch
    - 使用 `<label class="toggle-switch">` 包裹 `<input type="checkbox" data-toggle="secure-mode" data-user-id="${u.id}">`
    - checked 状态由 `u.secure_mode == 1` 决定
    - 绑定 `onchange` 事件调用 `PicAPI.UserManager.toggleSecureMode(u.id, this.checked)`
    - _Requirements: 2.5_

  - [ ] 4.5 在操作列增加密码重置按钮
    - 仅当 `u.is_account` 为 true 时显示"重置密码"按钮
    - 按钮调用 `PicAPI.UserManager.resetUserPassword(u.id)`
    - 保留现有的"重命名"和"删除"按钮
    - _Requirements: 6.3_

- [ ] 5. 分类管理表格增强 — 交互方法
  - [ ] 5.1 实现 `toggleAdaptive(userId, enabled)` 方法
    - 使用标准 fetch + CSRF token 调用 `POST /api/admin/users/adaptive`
    - body: `{ id: userId, adaptive_enabled: enabled ? 1 : 0 }`
    - 成功：showToast('自适应模式已更新') + `this.loadUsers(this.currentPage)`
    - 失败：showToast 错误 + 找到对应 checkbox 恢复 `.checked` 到 `!enabled`
    - _Requirements: 2.2, 2.3, 2.4_

  - [ ] 5.2 实现 `toggleSecureMode(userId, enabled)` 方法
    - 使用标准 fetch + CSRF token 调用 `POST /api/admin/users/secure-mode`
    - body: `{ id: userId, secure_mode: enabled ? 1 : 0 }`
    - 成功：showToast('安全模式已更新') + `this.loadUsers(this.currentPage)`
    - 失败：showToast 错误 + 找到对应 checkbox 恢复 `.checked` 到 `!enabled`
    - _Requirements: 2.6, 2.7, 2.8_

  - [ ] 5.3 实现 `resetUserPassword(userId)` 方法
    - 弹出 confirm('确定要重置该分类的密码吗？')
    - 使用标准 fetch + CSRF token 调用 `POST /api/admin/users/reset-password`
    - body: `{ id: userId }`
    - 成功：showToast 显示新密码或成功消息 + `this.loadUsers(this.currentPage)`
    - 失败：showToast 错误信息
    - _Requirements: 6.4_

- [ ] 6. Checkpoint — 分类表格增强
  - 验证 7 列表头正确渲染
  - 验证 toggle 切换调用正确 API 端点
  - 验证切换失败时 toggle 回滚
  - 验证账号状态 badge 和临时密码显示

- [ ] 7. 图片管理增强 — 低分辨率右键菜单
  - [ ] 7.1 在 `showContextMenu()` 中根据图片 `is_low_res` 状态添加菜单项
    - 在 `showContextMenu()` 方法中，将当前图片的完整数据存入 `contextMenuData`（增加 `isLowRes` 和 `lowResAllowed` 字段）
    - 当 `is_low_res === true` 且未被允许时，在菜单末尾追加"允许展示"选项
    - 当 `is_low_res === true` 且已被允许时，在菜单末尾追加"取消允许"选项
    - _Requirements: 3.2, 3.3_

  - [ ] 7.2 实现 `allowLowRes(hash)` 方法
    - 使用标准 fetch + CSRF token 调用 `POST /api/admin/images/lowres/allow`
    - body: `{ hash: hash }`
    - 成功：showToast('已允许展示') + `this.loadImages(1)`
    - 失败：showToast 错误
    - _Requirements: 3.4_

  - [ ] 7.3 实现 `disallowLowRes(hash)` 方法
    - 使用标准 fetch + CSRF token 调用 `POST /api/admin/images/lowres/disallow`
    - body: `{ hash: hash }`
    - 成功：showToast('已取消允许') + `this.loadImages(1)`
    - 失败：showToast 错误
    - _Requirements: 3.5_

  - [ ] 7.4 在 `contextMenuAction()` 的 switch 中添加 `allowLowRes` 和 `disallowLowRes` case
    - _Requirements: 3.4, 3.5_

- [ ] 8. 图片管理增强 — 回收站右键菜单验证
  - [ ] 8.1 审查并修复 `showTrashContextMenu()` 中的 CSRF token 和错误处理
    - 确认 `restoreImage()` 和 `destroyImage()` 的 fetch 调用包含 `Content-Type` 和 `X-CSRF-Token` header
    - 确认 `destroyImage()` 有 confirm 确认对话框
    - 确认菜单关闭后恢复原始 HTML 内容
    - 添加 try/catch 错误处理和 showToast 反馈
    - _Requirements: 4.1, 4.2, 4.3, 4.4_

  - [ ] 8.2 修复 `restoreImage()` 和 `destroyImage()` 的 fetch 调用
    - 添加 `headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': PicAPI.State?.csrfToken || '' }`
    - 添加 `if (!res.ok)` 检查
    - 成功后同时刷新统计数据 `PicAPI.Stats.load(true)`
    - _Requirements: 4.2, 4.3_

- [ ] 9. 访问统计日志清理优化
  - [ ] 9.1 修改 `cleanupLogs()` 的确认对话框文案
    - 将 `confirm('确定要清理过期访问日志吗？')` 改为 `confirm('确定清理30天前的访问日志？')`
    - 确认 fetch 调用包含 `Content-Type: application/json` header
    - _Requirements: 5.2_

  - [ ] 9.2 优化 `cleanupLogs()` 成功后的 toast 消息格式
    - 确认显示 `'已清理 ' + (data.deleted || 0) + ' 条过期日志'` 格式
    - 确认成功后调用 `this.loadStats()` 刷新统计数据
    - _Requirements: 5.3, 5.4_

- [ ] 10. Checkpoint — 图片管理和日志清理
  - 验证低分辨率图片右键菜单显示正确选项
  - 验证回收站右键菜单仅显示"恢复"和"彻底删除"
  - 验证日志清理确认对话框和成功提示

- [ ] 11. CSS 主题变量优化
  - [ ] 11.1 在 `theme.css` 中优化阴影和圆角变量
    - 更新 `--shadow-sm`、`--shadow-md`、`--shadow-lg` 为多层阴影（layered elevation）
    - 确认 `--radius-md: 16px`、`--radius-sm: 8px` 一致
    - 添加 `--spacing-card: 16px`、`--spacing-section: 24px` 间距变量
    - _Requirements: 7.2, 7.9_

  - [ ] 11.2 在 `theme.css` 中添加渐变和过渡变量
    - 添加 stat card 渐变背景变量（如 `--gradient-stat-1` 到 `--gradient-stat-4`）
    - 添加 `--transition-fast: 0.15s ease`、`--transition-normal: 0.25s ease` 过渡变量
    - _Requirements: 7.1_

- [ ] 12. CSS 组件样式优化 — 卡片和表格
  - [ ] 12.1 优化 `.glass-card` 样式
    - 统一 `border-radius: 16px`、`padding: 20px`
    - 使用多层 box-shadow 实现 layered elevation 效果
    - _Requirements: 7.2_

  - [ ] 12.2 优化表格样式
    - 添加 `tbody tr:nth-child(even)` 交替行背景色
    - 添加 `tbody tr:hover` 悬停高亮效果
    - _Requirements: 7.3_

  - [ ] 12.3 优化 section header 样式
    - `.section-card-header` 添加 `border-bottom` 分隔线
    - `.section-card-title` 统一 icon + title 排版，icon 和文字垂直居中
    - _Requirements: 7.10_

- [ ] 13. CSS 组件样式优化 — 按钮、输入框、模态框
  - [ ] 13.1 优化按钮样式
    - `.btn` 统一 `border-radius: 8px`，优化 padding
    - 添加 `hover` 和 `active` 状态的 `transform` 和 `box-shadow` 过渡
    - _Requirements: 7.6_

  - [ ] 13.2 优化表单输入框样式
    - `.md-input` 统一边框样式
    - 添加 `:focus` 状态的 primary color ring 和平滑过渡
    - _Requirements: 7.8_

  - [ ] 13.3 优化模态框样式
    - `.modal-content` 统一 `padding: 24px`、`backdrop-filter: blur(20px)`
    - 模态框 header 添加 `border-bottom` 分隔线
    - _Requirements: 7.5_

  - [ ] 13.4 优化导航栏 active 指示器
    - Nav_Rail 的 `.nav-item.active` 使用 pill-shaped 背景高亮
    - 添加 `opacity` 和 `border-radius` 过渡动画
    - _Requirements: 7.4_

- [ ] 14. CSS 组件样式优化 — 统计图表和间距
  - [ ] 14.1 优化 stat card 渐变背景
    - 仪表板 stat card 使用 subtle gradient 背景替代纯色
    - icon 容器使用 refined 样式（圆角、半透明背景）
    - _Requirements: 7.1_

  - [ ] 14.2 优化访问统计柱状图样式
    - 趋势图 bar 使用 `linear-gradient` 填充
    - bar 添加 `border-radius: 4px` 圆角
    - _Requirements: 7.7_

  - [ ] 14.3 统一全局间距
    - 确认 `.glass-card + .glass-card` 间距为 16px
    - 确认 section 之间间距为 24px
    - 检查并修复不一致的 margin/padding
    - _Requirements: 7.9_

- [ ] 15. 添加 toggle switch 组件 CSS
  - [ ] 15.1 在 `components.css` 中添加 `.toggle-switch` 样式
    - 实现 iOS 风格的滑动开关：track + thumb
    - 包含 checked/unchecked 状态的颜色和位移过渡
    - 包含 disabled 状态样式
    - 添加 `.badge-account` 和 `.badge-category-only` 的 badge 样式
    - _Requirements: 2.1, 2.5, 6.2_

- [ ] 16. Final Checkpoint
  - 确认所有防火墙配置功能正常（加载、编辑、保存、重置）
  - 确认分类表格 7 列完整渲染，toggle 切换和回滚正常
  - 确认低分辨率右键菜单和回收站右键菜单正常
  - 确认日志清理功能正常
  - 确认视觉样式优化效果（卡片、表格、按钮、输入框、模态框、导航栏）
  - 确认所有 API 调用使用正确的传输方式（防火墙用 PicAPI.API，其他用 fetch+CSRF）
  - 确认 V1 页面未被修改
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- 防火墙配置 API 必须通过 `PicAPI.API` 模块调用（自动附加安全令牌），其他 V1 已有 API 使用标准 fetch + CSRF token
- V1 页面 (`dashboard_v1.php`) 不做任何修改
- 所有新增 JS 代码在 `PicAPI` 命名空间下
- 所有新增 CSS 遵循现有模块化结构（theme.css / components.css）
- toggle switch 组件需要同时在 CSS 和 JS 中实现
- 每个 checkpoint 用于验证阶段性成果，确保增量正确
