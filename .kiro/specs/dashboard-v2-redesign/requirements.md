# Requirements Document

## Introduction

对 PicAPI 管理后台 V2 进行全面升级重构。V2 版本需要具备 V1 的全部功能，同时引入 Flutter 风格设计语言、深色/浅色模式切换、高级安全技术防护与优雅的安全可视化动效，以及完全模块化的组件架构。禁止使用大蓝大紫配色，禁止使用 emoji。

## Glossary

- **Dashboard_V2**: PicAPI 管理后台 V2 版本，基于 Flutter 设计语言的 Web 管理界面
- **Theme_Engine**: 主题引擎，负责深色/浅色模式的切换与持久化
- **Security_Animation**: 安全动画模块，用于展示安全状态、防火墙活动等的可视化动效（已移除，合并到 UI 动画）
- **Animation_Engine**: 动画引擎模块，管理粒子背景、3D 卡片倾斜、骨架屏、涟漪等炫技动画效果
- **Security_Hardening**: 安全加固模块，包含前端安全防护技术（反调试、DOM 防篡改、请求签名等）
- **Component_Module**: 独立的 UI 组件模块，每个模块负责单一功能区域
- **Flutter_Design**: 参考 Flutter/Material Design 3 的设计语言，使用柔和的色调而非大蓝大紫
- **Nav_Rail**: 导航栏组件，Flutter 风格的侧边导航
- **View_Manager**: 视图管理器，负责页面切换和路由
- **Glass_Card**: 毛玻璃卡片组件，带有 backdrop-filter 效果
- **Request_Signer**: 请求签名模块，为 API 请求添加 HMAC 签名防止篡改
- **DOM_Integrity**: DOM 完整性监控模块，检测页面被注入恶意脚本或篡改

## Requirements

### Requirement 1: Flutter 风格主题系统

**User Story:** As a 管理员, I want 一套基于 Flutter 设计语言的主题系统, so that 界面风格统一且现代化。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL use a Flutter-inspired color palette with warm tones (teal, amber, coral) avoiding large-area blue and purple
2. THE Dashboard_V2 SHALL define all colors as CSS custom properties in a centralized theme configuration
3. THE Dashboard_V2 SHALL use rounded corners, elevation shadows, and smooth transitions consistent with Flutter/Material Design 3
4. THE Dashboard_V2 SHALL render text using a system font stack with clear hierarchy (headings, body, captions)

### Requirement 2: 深色/浅色模式切换

**User Story:** As a 管理员, I want 在深色和浅色模式之间切换, so that 我可以在不同环境下舒适地使用后台。

#### Acceptance Criteria

1. WHEN the user clicks the theme toggle button, THE Theme_Engine SHALL switch between light and dark mode with a smooth CSS transition
2. WHEN the theme changes, THE Theme_Engine SHALL persist the preference to localStorage
3. WHEN the page loads, THE Theme_Engine SHALL restore the previously saved theme preference from localStorage
4. IF no saved preference exists, THEN THE Theme_Engine SHALL default to the system preferred color scheme
5. WHILE in dark mode, THE Dashboard_V2 SHALL adjust all component colors, shadows, and backgrounds to dark variants
6. WHILE in light mode, THE Dashboard_V2 SHALL display the default warm-toned Flutter palette

### Requirement 3: 炫技 UI 动画效果

**User Story:** As a 管理员, I want 优雅且炫技的 UI 动画效果, so that 操作体验流畅且视觉上令人印象深刻。

#### Acceptance Criteria

1. WHEN the dashboard loads, THE Dashboard_V2 SHALL render a subtle Canvas particle network background with sparse nodes connected by thin gradient lines that drift slowly
2. WHEN a view section transitions in, THE View_Manager SHALL apply a staggered fade-slide animation to child cards with incremental delay per card
3. WHEN a statistics card value updates, THE Dashboard_V2 SHALL animate the number with a smooth count-up easing effect
4. WHEN hovering over a card, THE Dashboard_V2 SHALL apply a 3D tilt effect using CSS perspective transform that follows the mouse position within the card
5. WHEN a modal opens, THE Dashboard_V2 SHALL apply a scale-up entrance with backdrop blur and a spring-physics overshoot curve
6. WHEN a modal closes, THE Dashboard_V2 SHALL apply a scale-down exit with opacity fade using a deceleration curve
7. THE Dashboard_V2 SHALL apply smooth skeleton loading placeholders with a shimmer gradient animation while data is being fetched
8. WHEN a button is clicked, THE Dashboard_V2 SHALL trigger a Material-style ink ripple animation originating from the click point
9. WHEN a toast notification appears, THE Dashboard_V2 SHALL slide it in from the bottom with a spring bounce and auto-dismiss with a fade-slide-down after the display duration
10. THE Dashboard_V2 SHALL apply smooth page transition animations between views using shared-axis motion (vertical fade-through)
11. WHEN the user scrolls the image grid, THE Dashboard_V2 SHALL apply intersection-observer-based fade-in animations to images entering the viewport
12. THE Dashboard_V2 SHALL use CSS custom properties for all animation durations and easing curves to enable global animation tuning
13. WHILE power-save mode is active, THE Dashboard_V2 SHALL disable all Canvas animations, particle effects, 3D transforms, and reduce all transition durations to zero

### Requirement 4: 模块化组件架构

**User Story:** As a 开发者, I want 每个 UI 组件独立模块化, so that 代码易于维护和扩展。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL organize CSS into separate module files: theme, layout, components, animations, and responsive
2. THE Dashboard_V2 SHALL organize JavaScript into independent modules under the PicAPI namespace
3. WHEN a module initializes, THE Component_Module SHALL register itself with the PicAPI namespace and expose a public API
4. THE Dashboard_V2 SHALL load CSS modules via a single entry-point stylesheet that imports all sub-modules

### Requirement 5: 导航与布局

**User Story:** As a 管理员, I want Flutter 风格的导航和布局, so that 操作流畅且直观。

#### Acceptance Criteria

1. THE Nav_Rail SHALL display navigation items with SVG icons and text labels in a vertical sidebar
2. WHEN a navigation item is clicked, THE View_Manager SHALL switch views with a fade-slide transition animation
3. WHEN the viewport width is below 992px, THE Nav_Rail SHALL collapse into a slide-out drawer with an overlay
4. THE Nav_Rail SHALL highlight the active navigation item with a pill-shaped indicator background
5. WHEN the user hovers over a nav item, THE Nav_Rail SHALL display a subtle state-layer highlight effect

### Requirement 6: 仪表盘视图

**User Story:** As a 管理员, I want 一个信息丰富的仪表盘, so that 我可以快速了解系统状态。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display statistics cards (total images, storage used, trash count, cache count, cache size, task queue) in a responsive grid
2. WHEN statistics data loads, THE Dashboard_V2 SHALL animate the number values with a count-up effect
3. THE Dashboard_V2 SHALL display API preview cards in a grid layout with image thumbnails, titles, API URLs, and action buttons
4. WHEN an API card is hovered, THE Dashboard_V2 SHALL elevate the card with increased shadow and slight upward translation
5. THE Dashboard_V2 SHALL include a refresh button to reload statistics data

### Requirement 7: 图片管理视图

**User Story:** As a 管理员, I want 完整的图片管理功能, so that 我可以浏览、上传、删除和管理图片。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display images in a responsive grid with thumbnail previews
2. WHEN the user clicks an image, THE Dashboard_V2 SHALL open a full-screen preview modal with image metadata
3. THE Dashboard_V2 SHALL support grid and list view toggle for image display
4. THE Dashboard_V2 SHALL provide category filter, type filter (PC/mobile), and page size selector
5. THE Dashboard_V2 SHALL support multi-select mode for batch operations (delete)
6. THE Dashboard_V2 SHALL provide a trash/recycle bin view with restore and permanent delete options
7. WHEN the user right-clicks an image, THE Dashboard_V2 SHALL display a context menu with view, download, and delete options
8. THE Dashboard_V2 SHALL support drag-and-drop and click-to-select file upload with progress indication

### Requirement 8: 分类管理视图

**User Story:** As a 管理员, I want 管理图片分类, so that 图片可以按类别组织。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display categories in a table with ID, name, creation time, and action columns
2. THE Dashboard_V2 SHALL provide create, rename, and delete operations for categories
3. THE Dashboard_V2 SHALL include a search input to filter categories by name
4. WHEN a category is created or modified, THE Dashboard_V2 SHALL refresh the category list and update all category filter dropdowns

### Requirement 9: 访问控制视图

**User Story:** As a 管理员, I want 管理访问控制和防火墙规则, so that 系统安全得到保障。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display the access control panel with firewall status, banned IPs, and rate limiting configuration
2. WHEN the access control view loads, THE Dashboard_V2 SHALL fetch and render the current security configuration
3. THE Dashboard_V2 SHALL provide controls to ban/unban IP addresses and configure rate limits

### Requirement 10: V1 功能完整性

**User Story:** As a 管理员, I want V2 具备 V1 的所有功能, so that 升级后不会丢失任何能力。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL support all upload functionality from V1 including ZIP batch import
2. THE Dashboard_V2 SHALL support the force password reset modal on first login
3. THE Dashboard_V2 SHALL support the power-save mode toggle to disable animations and backdrop-filter effects
4. THE Dashboard_V2 SHALL include CSRF token protection on all forms and API calls
5. THE Dashboard_V2 SHALL support the image blur badge indicator for low-quality images

### Requirement 11: 前端安全加固

**User Story:** As a 管理员, I want 前端具备高级安全防护技术, so that 后台不易被攻击者利用浏览器工具入侵。

#### Acceptance Criteria

1. THE Security_Hardening SHALL implement API request signing by computing an HMAC signature over the request URL, timestamp, and body, and attaching the signature as a custom HTTP header
2. WHEN the timestamp in a signed request differs from the server time by more than 300 seconds, THE Security_Hardening SHALL reject the request as expired
3. THE Security_Hardening SHALL implement double-layer end-to-end encryption for all API communication: the first layer SHALL use AES-256-GCM with a session-derived key to encrypt the request payload, and the second layer SHALL wrap the AES key using RSA-OAEP with the server public key
4. WHEN a new session starts, THE Security_Hardening SHALL perform a key exchange by requesting the server RSA public key and generating a client-side AES session key
5. THE Security_Hardening SHALL encrypt all sensitive API request bodies (login credentials, tokens, configuration changes) using the double-layer encryption before transmission
6. THE Security_Hardening SHALL decrypt all encrypted API responses from the server using the session AES key
7. THE Security_Hardening SHALL implement anti-automation detection by monitoring for rapid sequential API calls exceeding 10 requests per second from the same session and triggering a client-side cooldown warning
8. THE Security_Hardening SHALL implement Content Security Policy nonce injection for all inline scripts to prevent unauthorized script execution
9. THE Security_Hardening SHALL implement DOM integrity monitoring using MutationObserver to detect unauthorized script injection and log violations to the server
10. THE Security_Hardening SHALL implement session fingerprinting by combining browser properties (screen resolution, timezone, language, platform) into a hash and validating the hash on each API request
11. IF the session fingerprint changes during an active session, THEN THE Security_Hardening SHALL invalidate the session and redirect to the login page
12. THE Security_Hardening SHALL implement clipboard protection to prevent copying of sensitive data (API keys, tokens) displayed in the dashboard
13. THE Security_Hardening SHALL sanitize all user-generated content rendered in the DOM using a whitelist-based HTML sanitizer to prevent XSS
14. THE Security_Hardening SHALL implement idle session timeout with a visual countdown warning 60 seconds before automatic logout

### Requirement 12: 后端安全增强

**User Story:** As a 管理员, I want 后端 API 具备更强的安全防护, so that 系统能抵御常见的 Web 攻击。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL validate the HMAC request signature on all admin API endpoints and reject requests with invalid or missing signatures
2. THE Dashboard_V2 SHALL implement server-side double-layer decryption: first unwrap the AES session key using the server RSA private key, then decrypt the request payload using AES-256-GCM
3. THE Dashboard_V2 SHALL encrypt sensitive API response data using the client session AES key before transmission
4. THE Dashboard_V2 SHALL generate and manage RSA key pairs for the encryption handshake, rotating keys on a configurable interval
5. THE Dashboard_V2 SHALL implement double-submit CSRF protection by comparing the CSRF token in the HTTP header with the token in the session cookie
6. THE Dashboard_V2 SHALL log all security events (failed logins, signature mismatches, rate limit triggers, banned IPs, encryption failures) with client IP, timestamp, and user agent to a structured security log
7. THE Dashboard_V2 SHALL implement request body size validation on all API endpoints before processing the request payload
8. WHEN a security violation is detected, THE Dashboard_V2 SHALL return a generic error message without revealing internal system details
