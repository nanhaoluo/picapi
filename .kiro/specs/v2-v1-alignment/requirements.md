# Requirements Document

## Introduction

以 V1 为基准，对齐 V2 管理后台中缺失的后端接口调用和功能实现，同时优化 V2 的视觉样式使其更加优雅美观。V1 和 V2 共用同一套后端 API。API 调用策略：V1 已有的 API 端点保持兼容，V2 前端使用普通 fetch 调用即可（附带 CSRF token）；仅 V2 新增的、V1 不存在的 API 端点才需要走 V2 高安全传输层（`PicAPI.API` 模块，含请求签名、加密传输、安全令牌）。防火墙配置相关的 API 在 V1 中已通过 `secureApiRequest` 使用安全令牌调用，V2 中同样需要通过安全令牌保护。V1 页面保持不变。

## Glossary

- **Dashboard_V2**: PicAPI 管理后台 V2 版本，基于 Flutter 设计语言的模块化 Web 管理界面
- **PicAPI.API**: V2 统一 API 请求模块，自动附加 CSRF token、安全令牌、会话指纹、请求签名，敏感端点自动加密。仅 V2 新增 API 和防火墙配置类 API 需要使用此模块
- **PicAPI.Crypto**: V2 加密模块，提供 AES-256-GCM 加密、RSA-OAEP 密钥包装、HMAC 签名
- **V1_Compatible_API**: V1 已有的 API 端点，使用普通 fetch 调用并附带 CSRF token 即可，无需加密传输
- **Security_Module**: 访问控制模块（`security.js`），负责防火墙配置、封禁 IP、管理员管理
- **UserManager**: 分类管理模块（`users.js`），负责分类 CRUD 和分类列表渲染
- **Firewall_Config_Panel**: 防火墙完整配置面板，展示速率限制、登录保护、自动封禁、功能开关等全部可编辑配置项
- **Category_Table**: 分类管理表格，展示分类列表及操作按钮
- **Image_Grid**: 图片网格视图，展示图片缩略图列表
- **Access_Stats_View**: 访问统计视图，展示 API 访问数据和日志
- **Glass_Card**: 毛玻璃卡片组件，带有 backdrop-filter 效果
- **Nav_Rail**: Flutter 风格侧边导航栏
- **Secure_Transport**: V2 安全传输层，仅用于防火墙配置类 API 和 V2 新增 API，包括安全令牌验证和加密传输

## Requirements

### Requirement 1: 防火墙完整配置编辑

**User Story:** As a 管理员, I want 在 V2 中编辑完整的防火墙配置, so that 我可以调整速率限制、登录保护、自动封禁等安全策略，与 V1 功能一致。

#### Acceptance Criteria

1. THE Firewall_Config_Panel SHALL display editable input fields for guest rate limit, user rate limit, heavy rate limit, and upload rate limit in a "速率限制" section
2. THE Firewall_Config_Panel SHALL display editable input fields for login max attempts and login lockout time in a "登录保护" section
3. THE Firewall_Config_Panel SHALL display editable input fields for auto ban threshold, auto ban duration, suspicious threshold, and suspicious window in a "自动封禁" section
4. THE Firewall_Config_Panel SHALL display toggle switches for firewall enabled, rate limit enabled, auto ban enabled, and suspicious detection enabled in a "功能开关" section
5. THE Firewall_Config_Panel SHALL display an editable input field for token validity minutes
6. WHEN the user clicks the save button, THE Security_Module SHALL send the complete configuration object to the server via a secure API request to `/api/admin/firewall/config` using the security token (consistent with V1's `secureApiRequest` pattern)
7. WHEN the server returns a successful response, THE Security_Module SHALL display a success toast and reload the page to apply changes
8. THE Firewall_Config_Panel SHALL provide a reset button to restore default configuration via a secure API request to `/api/admin/firewall/config/reset`
9. WHEN the reset completes successfully, THE Security_Module SHALL refresh the configuration form with the returned default values and reload the banned IP list
10. WHEN the configuration form loads, THE Security_Module SHALL populate all input fields with the current server configuration values from the `/api/admin/firewall/config` response
11. IF the security token has less than 30 seconds remaining before saving, THEN THE Security_Module SHALL re-initialize the access control view to obtain a fresh token before proceeding

### Requirement 2: 分类自适应和安全模式切换

**User Story:** As a 管理员, I want 在 V2 的分类管理中切换自适应模式和安全模式, so that 我可以控制每个分类的图片处理策略，与 V1 功能一致。

#### Acceptance Criteria

1. THE Category_Table SHALL display an adaptive mode toggle switch for each category row showing the current `adaptive_enabled` state
2. WHEN the user toggles the adaptive switch, THE UserManager SHALL call `/api/admin/users/adaptive` with the category ID and new state using standard fetch with CSRF token (V1-compatible API)
3. WHEN the server returns a successful response, THE UserManager SHALL display a success toast and refresh the category list
4. IF the server returns an error, THEN THE UserManager SHALL display an error toast and revert the toggle to its previous state
5. THE Category_Table SHALL display a secure mode toggle switch for each category row showing the current `secure_mode` state
6. WHEN the user toggles the secure mode switch, THE UserManager SHALL call `/api/admin/users/secure-mode` with the category ID and new state using standard fetch with CSRF token (V1-compatible API)
7. WHEN the server returns a successful response, THE UserManager SHALL display a success toast and refresh the category list
8. IF the server returns an error, THEN THE UserManager SHALL display an error toast and revert the toggle to its previous state

### Requirement 3: 低分辨率图片标记和管理

**User Story:** As a 管理员, I want 在 V2 中看到低分辨率图片标记并管理其展示状态, so that 我可以控制低质量图片的可见性，与 V1 功能一致。

#### Acceptance Criteria

1. WHEN an image has the `is_low_res` flag set to true, THE Image_Grid SHALL display a "低分辨率" badge at the top-left corner of the image item with a red background
2. WHEN the user right-clicks a low-resolution image that is not currently allowed, THE context menu SHALL include an "允许展示" option
3. WHEN the user right-clicks a low-resolution image that is currently allowed, THE context menu SHALL include an "取消允许" option
4. WHEN the user selects "允许展示", THE Dashboard_V2 SHALL call `/api/admin/images/lowres/allow` with the image hash using standard fetch with CSRF token (V1-compatible API) and refresh the image list on success
5. WHEN the user selects "取消允许", THE Dashboard_V2 SHALL call `/api/admin/images/lowres/disallow` with the image hash using standard fetch with CSRF token (V1-compatible API) and refresh the image list on success

### Requirement 4: 回收站右键菜单增强

**User Story:** As a 管理员, I want 在 V2 回收站模式下右键图片时看到恢复和彻底删除选项, so that 我可以方便地管理回收站中的图片，与 V1 功能一致。

#### Acceptance Criteria

1. WHEN the user right-clicks an image in trash mode, THE Image_Grid SHALL display a simplified context menu containing only "恢复" and "彻底删除" options
2. WHEN the user selects "恢复", THE Dashboard_V2 SHALL call `/api/admin/images/restore` with the image hash using standard fetch with CSRF token (V1-compatible API) and refresh the image list and statistics on success
3. WHEN the user selects "彻底删除", THE Dashboard_V2 SHALL require a confirmation dialog before calling `/api/admin/images/destroy` with the image hash using standard fetch with CSRF token (V1-compatible API)
4. WHEN the trash context menu closes, THE Image_Grid SHALL restore the original context menu content for normal mode

### Requirement 5: 访问统计日志清理

**User Story:** As a 管理员, I want 在 V2 的访问统计视图中清理过期日志, so that 我可以管理日志存储空间，与 V1 功能一致。

#### Acceptance Criteria

1. WHERE the user has admin role, THE Access_Stats_View SHALL display a cleanup button in the filter bar
2. WHEN the user clicks the cleanup button, THE Access_Stats_View SHALL display a confirmation dialog asking "确定清理30天前的访问日志？"
3. WHEN the user confirms, THE Access_Stats_View SHALL call `/api/admin/access-stats/cleanup` using standard fetch with CSRF token (V1-compatible API) to delete expired logs
4. WHEN the cleanup completes successfully, THE Access_Stats_View SHALL display a success toast with the number of deleted records and refresh the statistics data

### Requirement 6: 分类管理表格增强

**User Story:** As a 管理员, I want V2 分类管理表格展示更多信息, so that 我可以一目了然地了解每个分类的状态，与 V1 功能一致。

#### Acceptance Criteria

1. THE Category_Table SHALL display columns for ID, category name, account status, adaptive mode, secure mode, creation time, and actions
2. THE Category_Table SHALL display the account status as a styled badge ("账号" with primary color or "仅分类" with muted color)
3. THE Category_Table action column SHALL include rename, password reset, and delete buttons
4. WHEN the user clicks the password reset button for a category with account status, THE UserManager SHALL call the `/api/admin/users/reset-password` endpoint
5. WHEN a category has `first_login_reset_required` flag and `temp_password`, THE Category_Table SHALL display the temporary password next to the category name with a warning style

### Requirement 7: V2 视觉样式优化

**User Story:** As a 管理员, I want V2 的视觉样式更加优雅美观, so that 使用体验更加舒适专业。

#### Acceptance Criteria

1. THE Dashboard_V2 stat cards SHALL use subtle gradient backgrounds with refined icon containers instead of flat solid colors
2. THE Glass_Card components SHALL use consistent border-radius (16px), padding (20px), and refined box-shadow with layered elevation
3. THE Dashboard_V2 tables SHALL use alternating row backgrounds with subtle hover highlight effects
4. THE Nav_Rail active indicator SHALL use a smooth pill-shaped highlight with gentle opacity transition and rounded corners
5. THE Dashboard_V2 modals SHALL use consistent header styling with bottom border separator, refined padding (24px), and smooth backdrop blur (20px)
6. THE Dashboard_V2 buttons SHALL use refined padding, consistent border-radius (8px), and smooth hover/active state transitions with subtle elevation change
7. THE Access_Stats_View bar charts SHALL use gradient fills with rounded corners instead of flat solid bars
8. THE Dashboard_V2 form inputs SHALL use consistent border styling, clear focus ring with primary color, and smooth transition on focus
9. THE Dashboard_V2 SHALL ensure consistent vertical spacing (16px between cards, 24px between sections) across all views
10. THE Dashboard_V2 section headers SHALL use consistent typography with icon + title pattern and subtle bottom border

### Requirement 8: 访问控制页面布局优化

**User Story:** As a 管理员, I want V2 访问控制页面的布局更加清晰合理, so that 防火墙配置、封禁列表、管理员管理等区域层次分明。

#### Acceptance Criteria

1. THE Security_Module SHALL organize the access control view into clearly separated sections with section headers: "防火墙状态", "防火墙配置", "封禁 IP 管理", and "管理员管理"
2. THE firewall status section SHALL display key metrics (firewall status, active bans count, rate limit value) in a horizontal stat grid with styled cards
3. THE banned IP table SHALL display IP address, ban reason, ban time, remaining duration, and an unban action button
4. THE firewall configuration section SHALL use collapsible card groups with clear section headers for each configuration category (rate limiting, login protection, auto ban, feature switches)
5. WHEN the access control view loads, THE Security_Module SHALL populate the configuration form with current values from the server response
