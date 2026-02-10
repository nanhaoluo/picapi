# Implementation Plan: Dashboard V2 Redesign

## Overview

基于 Flutter 设计语言重构 PicAPI 管理后台 V2，实现模块化 CSS/JS 架构、深色/浅色主题切换、炫技 UI 动画、双层端到端加密和前端安全加固。实现顺序：主题系统 -> 布局组件 -> 动画 -> 安全加固 -> 视图功能 -> 集成。

## Tasks

- [x] 1. 搭建 CSS 模块化架构和主题系统
  - [x] 1.1 创建 `public/assets/css/admin/theme.css`，定义浅色和深色模式的 CSS 自定义属性（teal/amber/coral 暖色调，禁止大蓝大紫），包含 `:root` 和 `[data-theme="dark"]` 两套变量
    - 定义 --md-primary, --md-on-primary, --md-primary-container, --md-secondary, --md-surface, --md-surface-variant, --md-on-surface, --md-on-surface-variant, --md-outline, --md-outline-variant, --md-error, --md-success 等变量
    - 定义动画相关变量 --anim-duration, --anim-easing, --anim-spring
    - _Requirements: 1.1, 1.2, 2.5, 2.6_
  - [x] 1.2 创建 `public/assets/css/admin/layout.css`，实现 sidebar、main-content、view-section 的 Flex 布局，Nav Rail 样式（SVG 图标 + 文字标签、pill 形状高亮、state-layer hover）
    - _Requirements: 5.1, 5.3, 5.4, 5.5_
  - [x] 1.3 创建 `public/assets/css/admin/components.css`，实现 Glass Card、按钮（含涟漪伪元素）、模态框、表格、输入框、Toast、上传区域、进度条、分页、右键菜单、骨架屏等组件样式
    - _Requirements: 1.3, 6.4, 7.1, 7.7, 8.1_
  - [x] 1.4 创建 `public/assets/css/admin/animations.css`，定义 @keyframes 动画（viewFadeIn、toastIn、menuFadeIn、shimmer、spin、ripple、countUp）和 power-save 模式下的动画禁用规则
    - _Requirements: 3.2, 3.5, 3.6, 3.7, 3.9, 3.10, 3.13_
  - [x] 1.5 创建 `public/assets/css/admin/responsive.css`，实现 992px 和 768px 断点的响应式规则，移动端 sidebar drawer、FAB 按钮、紧凑布局
    - _Requirements: 5.3_
  - [x] 1.6 重写 `public/assets/css/admin/styles.css` 为入口文件，使用 @import 引入所有子模块
    - _Requirements: 4.1, 4.4_

- [ ]* 1.7 编写属性测试：配色方案不含蓝紫色
    - **Property 21: Color palette avoids blue and purple**
    - **Validates: Requirements 1.1**

- [x] 2. 实现主题引擎和核心 JS 模块
  - [x] 2.1 创建 `public/assets/js/admin/theme.js`，实现 PicAPI.Theme 模块：init()（读取 localStorage / 系统偏好）、toggle()、apply(theme)、onSystemChange()，通过设置 document.documentElement 的 data-theme 属性切换主题
    - _Requirements: 2.1, 2.2, 2.3, 2.4_
  - [x] 2.2 更新 `public/assets/js/admin/core.js`，集成 Theme 模块初始化，更新 PicAPI.init() 调用 Theme.init()
    - _Requirements: 4.2, 4.3_

- [ ]* 2.3 编写属性测试：主题持久化往返
    - **Property 1: Theme persistence round-trip**
    - **Validates: Requirements 2.2, 2.3**

- [ ]* 2.4 编写属性测试：主题切换
    - **Property 2: Theme toggle switches mode**
    - **Validates: Requirements 2.1**

- [ ]* 2.5 编写属性测试：省电模式切换
    - **Property 4: Power-save mode toggle**
    - **Validates: Requirements 3.13, 10.3**

- [x] 3. 实现炫技动画模块
  - [x] 3.1 创建 `public/assets/js/admin/animations.js`，实现 PicAPI.Animations 模块：
    - initParticles(canvas)：Canvas 粒子网络背景，稀疏节点 + 渐变连线 + 缓慢漂移
    - applyTiltEffect(card)：3D 鼠标跟随倾斜（CSS perspective transform）
    - countUp(element, target, duration)：数字计数器缓动动画
    - staggerFadeIn(container)：子元素交错淡入
    - shimmerLoader(element)：骨架屏 shimmer 占位
    - inkRipple(event)：Material 墨水涟漪（从点击点扩散）
    - observeScrollFadeIn(grid)：IntersectionObserver 滚动淡入
    - destroy()：销毁所有动画，释放 Canvas 资源
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.7, 3.8, 3.11_

- [ ]* 3.2 编写属性测试：计数器最终值正确
    - **Property 3: Count-up produces correct final value**
    - **Validates: Requirements 3.3, 6.2**

- [x] 4. Checkpoint - 确保主题、动画、布局基础模块正常工作
  - 确保所有测试通过，如有问题请询问用户。

- [x] 5. 实现后端加密服务
  - [x] 5.1 创建 `app/Services/CryptoService.php`，实现：
    - generateKeyPair()：生成 RSA-2048 密钥对，存储到 storage/crypto/
    - getPublicKey()：返回 RSA 公钥 PEM
    - decryptSessionKey(encrypted)：RSA-OAEP 解密客户端发送的 AES 密钥
    - encryptResponse(data, aesKey)：AES-256-GCM 加密响应数据
    - decryptRequest(payload, aesKey)：AES-256-GCM 解密请求载荷
    - rotateKeys()：密钥轮换
    - _Requirements: 12.2, 12.3, 12.4_
  - [x] 5.2 创建 `app/Services/SecurityLogger.php`，实现结构化安全事件日志：
    - log(event, context)：写入 JSON 格式日志到 log/security.log
    - getRecentEvents(limit)：读取最近的安全事件
    - 日志字段：timestamp, event, ip, user_agent, details
    - _Requirements: 12.6_
  - [x] 5.3 更新 `app/Core/SecurityMiddleware.php`，增加：
    - validateHmacSignature()：验证请求 HMAC 签名
    - validateTimestamp()：验证请求时间戳（±300s）
    - validateSessionFingerprint()：验证会话指纹
    - validateRequestBodySize()：请求体大小验证
    - generateCspNonce()：生成 CSP nonce
    - 所有安全违规返回通用错误消息
    - _Requirements: 12.1, 12.5, 12.7, 12.8, 11.2, 11.8_

- [ ]* 5.4 编写属性测试：RSA 密钥对往返
    - **Property 16: RSA key pair generation round-trip**
    - **Validates: Requirements 12.4**

- [ ]* 5.5 编写属性测试：安全日志条目完整性
    - **Property 18: Security log entry completeness**
    - **Validates: Requirements 12.6**

- [ ]* 5.6 编写属性测试：请求体大小拒绝
    - **Property 19: Request body size rejection**
    - **Validates: Requirements 12.7**

- [ ]* 5.7 编写属性测试：通用错误消息
    - **Property 20: Generic error messages**
    - **Validates: Requirements 12.8**

- [ ]* 5.8 编写属性测试：时间戳过期拒绝
    - **Property 13: Timestamp expiry rejection**
    - **Validates: Requirements 11.2**

- [ ]* 5.9 编写属性测试：CSRF 双重提交验证
    - **Property 17: CSRF double-submit validation**
    - **Validates: Requirements 12.5**

- [x] 6. 实现前端加密和安全加固模块
  - [x] 6.1 创建 `public/assets/js/admin/crypto.js`，实现 PicAPI.Crypto 模块：
    - init()：执行密钥交换（请求 RSA 公钥 + 生成 AES 会话密钥 + RSA-OAEP 包裹发送）
    - encrypt(data)：AES-256-GCM 加密
    - decrypt(payload)：AES-256-GCM 解密
    - sign(url, timestamp, body)：HMAC-SHA256 签名
    - getFingerprint()：浏览器指纹 SHA-256 哈希
    - _Requirements: 11.1, 11.3, 11.4, 11.5, 11.6, 11.10_
  - [x] 6.2 创建 `public/assets/js/admin/security-hardening.js`，实现 PicAPI.SecurityHardening 模块：
    - initDOMIntegrity()：MutationObserver 监控 script 注入
    - initClipboardProtection()：阻止敏感数据复制
    - initIdleTimeout(seconds)：空闲超时 + 60s 倒计时警告
    - initAntiAutomation()：>10 req/s 冷却检测
    - sanitizeHTML(html)：白名单 HTML 消毒
    - _Requirements: 11.7, 11.8, 11.9, 11.11, 11.12, 11.13, 11.14_
  - [x] 6.3 更新 `public/assets/js/admin/api.js`，集成加密层：
    - request() 方法中加入 HMAC 签名头部
    - 敏感请求自动 AES-256-GCM 加密
    - 加密响应自动解密
    - 添加 X-Session-Fingerprint 头部
    - _Requirements: 11.1, 11.5, 11.6, 11.10_

- [ ]* 6.4 编写属性测试：HMAC 签名验证往返
    - **Property 11: HMAC sign-then-verify round-trip**
    - **Validates: Requirements 11.1, 12.1**

- [ ]* 6.5 编写属性测试：加密往返
    - **Property 12: Encryption round-trip**
    - **Validates: Requirements 11.3, 11.5, 11.6, 12.2, 12.3**

- [ ]* 6.6 编写属性测试：会话指纹确定性
    - **Property 14: Session fingerprint determinism**
    - **Validates: Requirements 11.10**

- [ ]* 6.7 编写属性测试：HTML 消毒器
    - **Property 15: HTML sanitizer strips non-whitelisted tags**
    - **Validates: Requirements 11.13**

- [x] 7. Checkpoint - 确保加密和安全模块正常工作
  - 确保所有测试通过，如有问题请询问用户。

- [x] 8. 重写 Dashboard V2 PHP 模板和视图功能
  - [x] 8.1 重写 `app/Views/admin/dashboard_v2.php`，实现完整的 V2 HTML 结构：
    - Flutter 风格 Nav Rail（SVG 图标 + 文字标签）
    - 主题切换按钮
    - 仪表盘视图（统计卡片网格 + API 预览卡片网格 + 粒子 Canvas 背景）
    - 分类管理视图（搜索 + 表格 + 新增/编辑模态框）
    - 图片管理视图（筛选栏 + 图片网格 + 上传模态框 + 预览模态框 + 右键菜单）
    - 访问控制视图
    - 强制密码重置模态框
    - CSP nonce 注入到所有 inline script
    - 空闲超时倒计时 UI
    - _Requirements: 5.1, 6.1, 6.3, 7.1, 7.2, 7.4, 7.7, 7.8, 8.1, 9.1, 10.1, 10.2, 10.4, 10.5, 11.8_
  - [x] 8.2 更新 `app/Views/admin/dashboard.php` 路由，启用 V2 版本作为默认或通过参数切换
    - _Requirements: 10.1_

- [ ]* 8.3 编写属性测试：视图切换激活正确视图
    - **Property 6: View switch activates correct view**
    - **Validates: Requirements 5.2**

- [ ]* 8.4 编写属性测试：模块注册
    - **Property 5: Module registration on PicAPI namespace**
    - **Validates: Requirements 4.3**

- [x] 9. 实现视图功能模块更新
  - [x] 9.1 更新 `public/assets/js/admin/stats.js`，集成计数器动画（countUp）、交错淡入、骨架屏加载
    - _Requirements: 3.2, 3.3, 3.7, 6.1, 6.2, 6.5_
  - [x] 9.2 更新 `public/assets/js/admin/images.js`，集成 IntersectionObserver 滚动淡入、3D 卡片倾斜、视图模式切换、多选模式、回收站模式
    - _Requirements: 3.4, 3.11, 7.1, 7.3, 7.5, 7.6_
  - [x] 9.3 更新 `public/assets/js/admin/users.js`，集成骨架屏加载、搜索过滤
    - _Requirements: 8.2, 8.3, 8.4_
  - [x] 9.4 更新 `public/assets/js/admin/upload.js`，确保上传功能与加密层兼容，支持 ZIP 批量导入
    - _Requirements: 7.8, 10.1_
  - [x] 9.5 更新 `public/assets/js/admin/ui.js`，集成弹簧物理模态框动画、墨水涟漪按钮、Toast 弹跳动画
    - _Requirements: 3.5, 3.6, 3.8, 3.9_
  - [x] 9.6 更新 `public/assets/js/admin/security.js`，确保访问控制视图与加密层兼容
    - _Requirements: 9.1, 9.2, 9.3_

- [ ]* 9.7 编写属性测试：图片视图模式切换
    - **Property 7: Image view mode toggle**
    - **Validates: Requirements 7.3**

- [ ]* 9.8 编写属性测试：图片多选更新选择集
    - **Property 8: Image multi-select updates selection set**
    - **Validates: Requirements 7.5**

- [ ]* 9.9 编写属性测试：回收站模式切换
    - **Property 9: Trash mode toggle**
    - **Validates: Requirements 7.6**

- [ ]* 9.10 编写属性测试：分类搜索过滤
    - **Property 10: Category search filters correctly**
    - **Validates: Requirements 8.3**

- [x] 10. Final Checkpoint - 全面集成测试
  - 所有文件诊断检查通过，零错误零警告
  - 深色/浅色模式通过 Theme 模块和 CSS 变量系统支持所有视图
  - 加密通信通过 Crypto 模块 + SecurityMiddleware 端到端实现
  - 省电模式通过 power-save class 和 CSS prefers-reduced-motion 禁用动画

 ## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties
- Unit tests validate specific examples and edge cases
- CSS 使用 @import 模块化，无需构建工具
- JS 保持 PicAPI 全局命名空间模式，无需打包工具
