# Design Document: V2-V1 Alignment

## Overview

本设计将 V1 管理后台中缺失的功能对齐到 V2，同时优化 V2 的视觉样式。核心改动集中在前端 JavaScript 模块和 CSS 样式文件，不涉及后端 API 变更（V1 和 V2 共用同一套后端）。

改动范围：
- `public/assets/js/admin/security.js` — 防火墙完整配置面板、访问控制布局优化
- `public/assets/js/admin/users.js` — 分类表格增强（自适应/安全模式切换、账号状态、密码重置）
- `public/assets/js/admin/images.js` — 低分辨率标记、回收站右键菜单增强
- `public/assets/js/admin/stats.js` — 访问统计日志清理按钮
- `public/assets/css/admin/components.css` — 视觉样式优化
- `public/assets/css/admin/theme.css` — 配色和主题变量优化
- `app/Views/admin/dashboard_v2.php` — 分类表格列头更新

## Architecture

```mermaid
graph TD
    subgraph "V2 Frontend Modules"
        SEC[security.js<br/>防火墙配置面板]
        USR[users.js<br/>分类表格增强]
        IMG[images.js<br/>低分辨率/回收站]
        STS[stats.js<br/>日志清理]
    end

    subgraph "V2 Security Layer"
        API[PicAPI.API<br/>统一请求模块]
        CRYPTO[PicAPI.Crypto<br/>加密/签名]
    end

    subgraph "Shared Backend API"
        FW[/api/admin/firewall/*<br/>防火墙配置]
        USER[/api/admin/users/*<br/>分类/用户管理]
        IMAGE[/api/admin/images/*<br/>图片管理]
        STATS[/api/admin/access-stats/*<br/>访问统计]
    end

    SEC -->|secure token| API --> FW
    USR -->|fetch + CSRF| USER
    IMG -->|fetch + CSRF| IMAGE
    STS -->|fetch + CSRF| STATS
    API --> CRYPTO
```

API 调用策略：
- 防火墙配置 API（`/api/admin/firewall/config`、`/api/admin/firewall/config/reset`）：通过 `PicAPI.API` 模块调用，自动附加安全令牌
- 其他 V1 已有 API（用户管理、图片管理、统计）：使用标准 fetch + CSRF token，保持 V1 兼容

## Components and Interfaces

### 1. Firewall Config Panel (security.js)

扩展 `PicAPI.Security._renderAccessControl()` 方法，将当前简单的速率限制输入替换为完整的配置面板。

```javascript
// 新增方法
PicAPI.Security.saveFirewallConfig()    // 保存完整防火墙配置
PicAPI.Security.resetFirewallConfig()   // 重置为默认配置
PicAPI.Security._renderConfigPanel(config)  // 渲染配置表单

// 配置对象结构（与 V1 一致）
const config = {
    // Rate limiting
    guest_rate_limit: number,
    user_rate_limit: number,
    heavy_rate_limit: number,
    upload_rate_limit: number,
    // Login protection
    login_max_attempts: number,
    login_lockout_time: number,
    // Auto ban
    auto_ban_threshold: number,
    auto_ban_duration: number,
    suspicious_threshold: number,
    suspicious_window: number,
    // Feature switches
    enabled: boolean,
    rate_limit_enabled: boolean,
    auto_ban_enabled: boolean,
    suspicious_detection_enabled: boolean,
    // Token
    token_validity_minutes: number
};
```

### 2. Category Table Enhancement (users.js)

扩展 `PicAPI.UserManager.renderUsers()` 方法，增加列和交互。

```javascript
// 新增方法
PicAPI.UserManager.toggleAdaptive(userId, enabled)   // 切换自适应模式
PicAPI.UserManager.toggleSecureMode(userId, enabled)  // 切换安全模式
PicAPI.UserManager.resetUserPassword(userId)          // 重置分类密码

// 表格列：ID | 分类名称 | 账号状态 | 自适应 | 安全模式 | 创建时间 | 操作
```

### 3. Low-Res Badge & Context Menu (images.js)

扩展 `PicAPI.Images.renderImageItem()` 和 `PicAPI.Images.showContextMenu()` 方法。

```javascript
// 修改 renderImageItem：添加低分辨率 badge
// 修改 showContextMenu：根据 is_low_res 状态添加允许/取消允许选项
// 修改 showTrashContextMenu：确保恢复和彻底删除选项正确工作
```

### 4. Access Stats Cleanup (stats.js)

在 `PicAPI.AccessStats.generateHTML()` 中添加清理按钮，实现 `cleanupLogs()` 方法。

```javascript
// 新增方法
PicAPI.AccessStats.cleanupLogs()  // 清理过期日志
```

### 5. Visual Style Optimization (CSS)

修改文件：
- `theme.css` — 优化 CSS 变量（阴影、渐变、间距）
- `components.css` — 优化卡片、表格、按钮、模态框、输入框样式

## Data Models

### Firewall Configuration Object

```
FirewallConfig {
    guest_rate_limit: integer (default: 30)
    user_rate_limit: integer (default: 120)
    heavy_rate_limit: integer (default: 10)
    upload_rate_limit: integer (default: 20)
    login_max_attempts: integer (default: 5)
    login_lockout_time: integer (default: 300, seconds)
    auto_ban_threshold: integer (default: 200)
    auto_ban_duration: integer (default: 3600, seconds)
    suspicious_threshold: integer (default: 20)
    suspicious_window: integer (default: 300, seconds)
    enabled: boolean (default: true)
    rate_limit_enabled: boolean (default: true)
    auto_ban_enabled: boolean (default: true)
    suspicious_detection_enabled: boolean (default: true)
    token_validity_minutes: integer (default: 30)
    ip_whitelist: string[] (default: [])
    ip_blacklist: string[] (default: [])
}
```

### User/Category Object (extended fields)

```
User {
    id: integer
    username: string
    role: string ("admin" | "user")
    is_account: boolean
    adaptive_enabled: integer (0 | 1)
    secure_mode: integer (0 | 1)
    first_login_reset_required: integer (0 | 1)
    temp_password: string | null
    created_at: string (datetime)
}
```

### Image Object (extended fields)

```
Image {
    hash: string
    username: string
    type: string ("pc" | "mobile")
    mime_type: string
    is_redirect: boolean
    is_low_res: boolean
    is_deleted: boolean
}
```


## Correctness Properties

以下属性用于验证实现的正确性，可通过单元测试或集成测试进行验证。

### Property 1: 防火墙配置表单往返一致性

给定一个 `FirewallConfig` 对象 `C`，当 `_renderConfigPanel(C)` 渲染表单后，从表单中读取所有输入值并组装为新对象 `C'`，则 `C'` 的每个字段值应与 `C` 对应字段值相等。

验证方式：构造包含各种边界值的配置对象，调用渲染方法后，逐一读取 DOM 中 input/checkbox 的值并与原始对象比较。

```
forAll config in FirewallConfig:
    renderConfigPanel(config)
    readConfig = readFormValues()
    assert readConfig.guest_rate_limit === config.guest_rate_limit
    assert readConfig.user_rate_limit === config.user_rate_limit
    assert readConfig.enabled === config.enabled
    // ... 所有字段
```

### Property 2: 分类表格切换控件存在性

对于 `renderUsers(users)` 渲染的每一行，当 `users[i]` 包含 `adaptive_enabled` 和 `secure_mode` 字段时，该行必须包含两个 toggle switch 元素，分别对应自适应模式和安全模式。

验证方式：构造包含 N 个用户的数组，渲染后检查每行 `<tr>` 中是否存在 `data-toggle="adaptive"` 和 `data-toggle="secure-mode"` 的元素。

```
forAll users where users.length > 0:
    renderUsers(users)
    rows = document.querySelectorAll('#users-table tbody tr')
    assert rows.length === users.length
    forAll row in rows:
        assert row.querySelector('[data-toggle="adaptive"]') !== null
        assert row.querySelector('[data-toggle="secure-mode"]') !== null
```

### Property 3: 低分辨率标记渲染

对于 `_createImageItem(img)` 方法，当 `img.is_low_res === true` 且 `img.is_redirect !== true` 时，返回的 DOM 元素必须包含一个 class 为 `image-badge-lowres` 的子元素。当 `img.is_low_res` 为 false 或 undefined 时，不应包含该元素。

验证方式：分别构造 `is_low_res=true` 和 `is_low_res=false` 的图片对象，检查返回 DOM。

```
forAll img where img.is_low_res === true AND img.is_redirect !== true:
    el = _createImageItem(img)
    assert el.querySelector('.image-badge-lowres') !== null
    assert el.querySelector('.image-badge-lowres').textContent === '低分辨率'

forAll img where img.is_low_res !== true:
    el = _createImageItem(img)
    assert el.querySelector('.image-badge-lowres') === null
```

### Property 4: 回收站右键菜单内容

当 `isTrashMode === true` 时，`showTrashContextMenu(event, hash)` 渲染的菜单必须仅包含"恢复"和"彻底删除"两个选项，不包含普通模式的"查看"、"下载"、"增强"等选项。

验证方式：模拟右键事件，检查菜单 DOM 中 `.context-menu-item` 的数量和文本内容。

```
forAll hash in validHashes:
    showTrashContextMenu(mockEvent, hash)
    items = menu.querySelectorAll('.context-menu-item')
    assert items.length === 2
    assert items[0].textContent.includes('恢复')
    assert items[1].textContent.includes('彻底删除')
```

### Property 5: 分类表格结构完整性

`renderUsers(users)` 渲染的表格必须包含以下列头：ID、分类名称、账号状态、自适应、安全模式、创建时间、操作。列数为 7。

验证方式：渲染后检查 `<thead>` 中 `<th>` 元素的数量和文本。

```
renderUsers(anyUsers)
headers = document.querySelectorAll('#users-table thead th')
assert headers.length === 7
expectedTexts = ['ID', '分类名称', '账号状态', '自适应', '安全模式', '创建时间', '操作']
forAll i in 0..6:
    assert headers[i].textContent.includes(expectedTexts[i])
```

### Property 6: 分类表格条件渲染

当 `user.is_account === true` 时，账号状态列显示"账号"标记（primary 色）；当 `user.is_account === false` 时，显示"仅分类"标记（muted 色）。当 `user.first_login_reset_required === 1` 且 `user.temp_password` 非空时，分类名称旁显示临时密码。

```
forAll user where user.is_account === true:
    row = renderUserRow(user)
    badge = row.querySelector('.badge-account')
    assert badge !== null
    assert badge.textContent === '账号'

forAll user where user.is_account === false:
    row = renderUserRow(user)
    badge = row.querySelector('.badge-category-only')
    assert badge !== null
    assert badge.textContent === '仅分类'

forAll user where user.first_login_reset_required === 1 AND user.temp_password:
    row = renderUserRow(user)
    assert row.textContent.includes(user.temp_password)
```

## Error Handling

### API 调用错误处理

所有 API 调用必须遵循以下错误处理模式：

1. 网络错误（fetch 抛出异常）：捕获异常，显示 "网络错误" toast，记录 `console.error`
2. HTTP 错误（非 2xx 响应）：检查 `res.ok`，解析错误信息，显示具体错误 toast
3. 业务错误（`success: false`）：显示 `data.error` 或默认错误消息

```javascript
// 标准错误处理模板（V1 兼容 API）
try {
    const res = await fetch(url, options);
    if (!res.ok) {
        throw new Error('HTTP ' + res.status);
    }
    const data = await res.json();
    if (!data.success) {
        PicAPI.UI.showToast(data.error || '操作失败', 'error');
        return;
    }
    // 成功处理
} catch (error) {
    console.error('操作名称 failed:', error);
    PicAPI.UI.showToast('网络错误', 'error');
}
```

### Toggle 操作回滚

分类表格中的 adaptive/secure mode toggle 切换失败时，必须将 toggle 恢复到操作前的状态：

1. 记录切换前的状态值
2. 乐观更新 UI（立即切换）
3. 发送 API 请求
4. 失败时恢复 toggle 到原始状态并显示错误 toast

### 防火墙配置保存前令牌检查

保存防火墙配置前，检查安全令牌剩余有效期。若剩余时间不足 30 秒，先重新初始化访问控制视图获取新令牌，再执行保存操作。

### 表单输入验证

所有数值输入在提交前必须验证：
- 非空检查
- 数值范围检查（min/max）
- 类型检查（`isNaN` 防护）
- 无效输入时显示具体错误提示，不发送 API 请求

### DOM 元素空值防护

所有 `document.getElementById` / `document.querySelector` 调用后必须检查返回值是否为 null，避免在元素不存在时抛出异常。

## Testing Strategy

### 测试方法

由于本项目为纯前端 JavaScript 模块（无构建工具、无模块打包），采用以下测试策略：

1. 手动集成测试：在浏览器中验证完整功能流程
2. 代码审查验证：基于 Correctness Properties 逐项检查实现代码
3. DOM 结构验证：通过浏览器开发者工具检查渲染结果

### 测试场景

| 场景 | 验证内容 | 对应属性 |
|------|---------|---------|
| 防火墙配置加载 | 表单字段正确填充服务器返回值 | Property 1 |
| 防火墙配置保存 | 完整配置对象发送到服务器 | Property 1 |
| 防火墙配置重置 | 表单恢复默认值 | Property 1 |
| 分类表格渲染 | 7 列表头，每行有 toggle | Property 2, 5 |
| 自适应模式切换 | API 调用正确，失败回滚 | Property 2 |
| 安全模式切换 | API 调用正确，失败回滚 | Property 2 |
| 低分辨率图片显示 | badge 正确显示/隐藏 | Property 3 |
| 回收站右键菜单 | 仅显示恢复和彻底删除 | Property 4 |
| 账号状态标记 | 正确区分"账号"和"仅分类" | Property 6 |
| 临时密码显示 | 满足条件时显示密码 | Property 6 |
| 日志清理 | 确认对话框 + 成功提示 | Req 5 |
| 令牌过期处理 | 自动刷新令牌后重试 | Error Handling |
