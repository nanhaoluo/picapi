# Design Document: Dashboard V2 Redesign

## Overview

Dashboard V2 是 PicAPI 管理后台的全面重构版本，采用 Flutter/Material Design 3 设计语言，实现深色/浅色模式切换、炫技 UI 动画、双层端到端加密、前端安全加固等特性。整体架构保持与 V1 兼容的 PicAPI 命名空间，但将 CSS 和 JS 进一步模块化，并引入加密通信层。

配色方案避免大蓝大紫，采用 teal/amber/coral 暖色调。不使用 emoji。

## Architecture

### 整体架构

```
┌─────────────────────────────────────────────────┐
│                  dashboard_v2.php                │
│              (PHP 模板入口文件)                    │
├─────────────────────────────────────────────────┤
│  CSS Layer (模块化)          JS Layer (模块化)     │
│  ┌──────────────────┐      ┌──────────────────┐  │
│  │ styles.css       │      │ PicAPI namespace  │  │
│  │  @import theme   │      │  ├─ core.js       │  │
│  │  @import layout  │      │  ├─ api.js        │  │
│  │  @import cards   │      │  ├─ crypto.js     │  │
│  │  @import anim    │      │  ├─ security.js   │  │
│  │  @import resp    │      │  ├─ theme.js      │  │
│  └──────────────────┘      │  ├─ animations.js │  │
│                            │  ├─ ui.js         │  │
│                            │  ├─ images.js     │  │
│                            │  ├─ users.js      │  │
│                            │  ├─ upload.js     │  │
│                            │  ├─ stats.js      │  │
│                            │  └─ image-comp.js │  │
│                            └──────────────────┘  │
├─────────────────────────────────────────────────┤
│              Backend (PHP)                       │
│  ┌──────────────────────────────────────────┐   │
│  │ SecurityMiddleware (增强)                  │   │
│  │  ├─ HMAC 签名验证                         │   │
│  │  ├─ 双层加密/解密                          │   │
│  │  ├─ 会话指纹验证                           │   │
│  │  └─ CSP nonce 注入                        │   │
│  ├──────────────────────────────────────────┤   │
│  │ CryptoService (新增)                      │   │
│  │  ├─ RSA 密钥对管理                         │   │
│  │  ├─ AES-256-GCM 加解密                    │   │
│  │  └─ 密钥交换端点                           │   │
│  ├──────────────────────────────────────────┤   │
│  │ SecurityLogger (新增)                     │   │
│  │  └─ 结构化安全事件日志                      │   │
│  └──────────────────────────────────────────┘   │
└─────────────────────────────────────────────────┘
```

### 加密通信流程

```mermaid
sequenceDiagram
    participant C as Client (Browser)
    participant S as Server (PHP)
    
    Note over C,S: 会话建立 - 密钥交换
    C->>S: POST /api/admin/crypto/handshake
    S->>S: 生成/加载 RSA 密钥对
    S-->>C: { publicKey: RSA-OAEP PEM }
    C->>C: 生成 AES-256 会话密钥
    C->>C: RSA-OAEP 加密 AES 密钥
    C->>S: POST /api/admin/crypto/session { encryptedKey }
    S->>S: RSA 私钥解密 AES 密钥
    S->>S: 存储 AES 密钥到 session
    S-->>C: { status: ok }
    
    Note over C,S: 加密通信
    C->>C: AES-256-GCM 加密请求体
    C->>C: HMAC 签名 (URL + timestamp + body)
    C->>S: POST /api/admin/... { iv, ciphertext, tag }
    S->>S: 验证 HMAC 签名
    S->>S: 验证时间戳 (±300s)
    S->>S: AES-256-GCM 解密请求体
    S->>S: 处理业务逻辑
    S->>S: AES-256-GCM 加密响应
    S-->>C: { iv, ciphertext, tag }
    C->>C: AES-256-GCM 解密响应
```

## Components and Interfaces

### CSS 模块结构

```
public/assets/css/admin/
├── styles.css          # 入口文件，@import 所有子模块
├── theme.css           # 主题变量（浅色/深色）、配色方案
├── layout.css          # 布局：sidebar、main-content、grid
├── components.css      # 组件：card、btn、modal、table、input、toast
├── animations.css      # 动画：粒子、3D倾斜、涟漪、骨架屏、过渡
└── responsive.css      # 响应式断点、移动端适配
```

### JS 模块接口

#### PicAPI.Theme (theme.js) - 新增
```javascript
PicAPI.Theme = {
    current: 'light',           // 'light' | 'dark'
    init(),                     // 初始化，读取 localStorage / 系统偏好
    toggle(),                   // 切换主题
    apply(theme),               // 应用指定主题
    onSystemChange(callback)    // 监听系统主题变化
};
```

#### PicAPI.Crypto (crypto.js) - 新增
```javascript
PicAPI.Crypto = {
    sessionKey: null,           // AES-256 CryptoKey
    serverPublicKey: null,      // RSA-OAEP CryptoKey
    
    async init(),               // 执行密钥交换
    async encrypt(data),        // AES-256-GCM 加密
    async decrypt(payload),     // AES-256-GCM 解密
    async wrapKey(aesKey),      // RSA-OAEP 包裹 AES 密钥
    sign(url, timestamp, body), // HMAC-SHA256 签名
    getFingerprint()            // 浏览器指纹哈希
};
```

#### PicAPI.Animations (animations.js) - 新增
```javascript
PicAPI.Animations = {
    particleCanvas: null,
    animationFrameId: null,
    
    init(),                         // 初始化粒子背景
    destroy(),                      // 销毁动画，释放资源
    initParticles(canvas),          // Canvas 粒子网络
    applyTiltEffect(card),          // 3D 鼠标跟随倾斜
    countUp(element, target, dur),  // 数字计数器动画
    staggerFadeIn(container),       // 交错淡入
    shimmerLoader(element),         // 骨架屏 shimmer
    inkRipple(event),               // 墨水涟漪
    observeScrollFadeIn(grid)       // 滚动视口淡入
};
```

#### PicAPI.SecurityHardening (security-hardening.js) - 新增
```javascript
PicAPI.SecurityHardening = {
    init(),                         // 初始化所有安全模块
    initDOMIntegrity(),             // MutationObserver DOM 监控
    initClipboardProtection(),      // 剪贴板保护
    initIdleTimeout(seconds),       // 空闲超时
    initAntiAutomation(),           // 反自动化检测
    sanitizeHTML(html)              // HTML 白名单消毒
};
```

### 后端新增组件

#### CryptoService (app/Services/CryptoService.php) - 新增
```php
class CryptoService {
    public static function getPublicKey(): string;
    public static function decryptSessionKey(string $encrypted): string;
    public static function encryptResponse(string $data, string $aesKey): array;
    public static function decryptRequest(array $payload, string $aesKey): string;
    public static function generateKeyPair(): void;
    public static function rotateKeys(): void;
}
```

#### SecurityLogger (app/Services/SecurityLogger.php) - 新增
```php
class SecurityLogger {
    public static function log(string $event, array $context = []): void;
    public static function getRecentEvents(int $limit = 50): array;
}
```

### 主题配色方案

#### 浅色模式
```css
:root {
    --md-primary: #00897B;          /* Teal 600 */
    --md-on-primary: #FFFFFF;
    --md-primary-container: #B2DFDB; /* Teal 100 */
    --md-secondary: #FF8A65;         /* Deep Orange 300 */
    --md-surface: #FAFAFA;
    --md-surface-variant: #F0EDEB;
    --md-on-surface: #1C1B1F;
    --md-on-surface-variant: #49454F;
    --md-outline: #79747E;
    --md-outline-variant: #CAC4D0;
    --md-error: #C62828;
    --md-success: #2E7D32;
}
```

#### 深色模式
```css
[data-theme="dark"] {
    --md-primary: #4DB6AC;          /* Teal 300 */
    --md-on-primary: #003731;
    --md-primary-container: #00695C; /* Teal 800 */
    --md-secondary: #FFAB91;         /* Deep Orange 200 */
    --md-surface: #1E1E1E;
    --md-surface-variant: #2D2D2D;
    --md-on-surface: #E6E1E5;
    --md-on-surface-variant: #CAC4D0;
    --md-outline: #938F99;
    --md-outline-variant: #49454F;
    --md-error: #EF5350;
    --md-success: #66BB6A;
}
```

## Data Models

### 加密请求格式
```json
{
    "encrypted": true,
    "iv": "<base64 encoded 12-byte IV>",
    "ciphertext": "<base64 encoded AES-256-GCM ciphertext>",
    "tag": "<base64 encoded 16-byte auth tag>"
}
```

### 加密响应格式
```json
{
    "encrypted": true,
    "iv": "<base64>",
    "ciphertext": "<base64>",
    "tag": "<base64>"
}
```

### HMAC 签名头部
```
X-Request-Signature: <HMAC-SHA256 hex>
X-Request-Timestamp: <unix timestamp>
X-Session-Fingerprint: <SHA-256 hex of browser properties>
```

### 安全事件日志格式
```json
{
    "timestamp": "2026-02-10T12:00:00+08:00",
    "event": "hmac_mismatch",
    "ip": "192.168.1.100",
    "user_agent": "Mozilla/5.0...",
    "details": { "endpoint": "/api/admin/images", "method": "POST" }
}
```

### 主题持久化
```
localStorage key: "picapi_theme"
value: "light" | "dark"
```


## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Theme persistence round-trip
*For any* theme value ("light" or "dark"), applying the theme and then reloading (calling init) should restore the same theme value from localStorage.
**Validates: Requirements 2.2, 2.3**

### Property 2: Theme toggle switches mode
*For any* current theme state, calling toggle() should switch to the opposite theme and update the data-theme attribute on the document element accordingly.
**Validates: Requirements 2.1**

### Property 3: Count-up produces correct final value
*For any* non-negative integer target value, after the countUp animation completes, the element's displayed text content should equal the formatted target value.
**Validates: Requirements 3.3, 6.2**

### Property 4: Power-save mode toggle
*For any* current power-save state, toggling power-save should flip the body class and persist the new state. Toggling twice should return to the original state (involution).
**Validates: Requirements 3.13, 10.3**

### Property 5: Module registration on PicAPI namespace
*For any* module in the defined module list, after initialization, PicAPI[moduleName] should be a non-null object with the expected public API methods.
**Validates: Requirements 4.3**

### Property 6: View switch activates correct view
*For any* valid view name from the set {dashboard, users, images, access-control}, calling switchView(name) should result in exactly one view-section having the "active" class, and that section's ID should match the requested view.
**Validates: Requirements 5.2**

### Property 7: Image view mode toggle
*For any* current view mode (grid or list), calling toggleViewMode() should switch to the opposite mode and update the grid CSS class accordingly.
**Validates: Requirements 7.3**

### Property 8: Image multi-select updates selection set
*For any* set of image hashes, selecting each one in select mode should result in the selectedImages set containing exactly those hashes, and the set size should equal the number of selected images.
**Validates: Requirements 7.5**

### Property 9: Trash mode toggle
*For any* current trash mode state, calling toggleTrashMode() should flip the isTrashMode flag and update the UI to show/hide trash-specific controls accordingly.
**Validates: Requirements 7.6**

### Property 10: Category search filters correctly
*For any* list of categories and any search term, the filtered results should only contain categories whose name includes the search term (case-insensitive).
**Validates: Requirements 8.3**

### Property 11: HMAC sign-then-verify round-trip
*For any* request URL, timestamp, and body string, computing the HMAC signature on the client and verifying it on the server with the same shared key should always succeed. Modifying any component after signing should cause verification to fail.
**Validates: Requirements 11.1, 12.1**

### Property 12: Encryption round-trip
*For any* valid plaintext string, encrypting with AES-256-GCM using the session key and then decrypting with the same key should produce the original plaintext. The full pipeline (client encrypt -> server decrypt -> server encrypt -> client decrypt) should be an identity operation on the data.
**Validates: Requirements 11.3, 11.5, 11.6, 12.2, 12.3**

### Property 13: Timestamp expiry rejection
*For any* request with a timestamp that differs from the current server time by more than 300 seconds, the server should reject the request. For any request with a timestamp within 300 seconds, the timestamp check should pass.
**Validates: Requirements 11.2**

### Property 14: Session fingerprint determinism
*For any* fixed set of browser properties (screen resolution, timezone, language, platform), computing the fingerprint hash multiple times should always produce the same result.
**Validates: Requirements 11.10**

### Property 15: HTML sanitizer strips non-whitelisted tags
*For any* HTML string containing tags outside the whitelist, the sanitized output should not contain those tags. For any HTML string containing only whitelisted tags, the content should be preserved.
**Validates: Requirements 11.13**

### Property 16: RSA key pair generation round-trip
*For any* generated RSA key pair, encrypting a random payload with the public key and decrypting with the private key should return the original payload.
**Validates: Requirements 12.4**

### Property 17: CSRF double-submit validation
*For any* request, the CSRF token in the X-CSRF-Token header must match the token stored in the session. Requests with mismatched tokens should be rejected.
**Validates: Requirements 12.5**

### Property 18: Security log entry completeness
*For any* security event logged, the log entry should contain all required fields: timestamp (ISO 8601), event type, client IP, and user agent.
**Validates: Requirements 12.6**

### Property 19: Request body size rejection
*For any* request body exceeding the configured maximum size, the server should reject the request with a 413 status code before processing the payload.
**Validates: Requirements 12.7**

### Property 20: Generic error messages
*For any* security violation response, the error message should not contain file paths, stack traces, class names, or internal system identifiers.
**Validates: Requirements 12.8**

### Property 21: Color palette avoids blue and purple
*For any* CSS custom property defined in the theme configuration, the color value's hue should not fall in the blue range (210-260) or purple range (260-310) when the saturation exceeds 40%.
**Validates: Requirements 1.1**

## Error Handling

### 前端错误处理
- 加密失败：降级为明文传输并记录警告，通知用户加密不可用
- 密钥交换失败：重试 3 次，失败后提示用户刷新页面
- API 请求失败：统一通过 Toast 显示错误信息，不暴露技术细节
- Canvas 动画异常：捕获错误，降级为静态背景，不影响功能使用
- 主题切换失败：回退到浅色模式默认值
- localStorage 不可用：使用内存存储作为降级方案

### 后端错误处理
- HMAC 验证失败：返回 403，记录安全日志，不透露具体原因
- 解密失败：返回 400，记录安全日志
- RSA 密钥加载失败：自动重新生成密钥对，记录错误日志
- 会话指纹不匹配：销毁会话，返回 401，记录安全日志
- 请求体过大：返回 413，不处理请求体

## Testing Strategy

### 测试框架
- PHP 后端：PHPUnit（单元测试）
- JavaScript 前端：Vitest + fast-check（属性测试库）

### 单元测试
- 主题切换逻辑
- 加密/解密函数
- HMAC 签名/验证
- HTML 消毒器
- 会话指纹生成
- 安全日志格式化
- 请求体大小验证

### 属性测试 (Property-Based Testing)
- 使用 fast-check 库
- 每个属性测试最少运行 100 次迭代
- 每个正确性属性对应一个独立的属性测试
- 测试标注格式：**Feature: dashboard-v2-redesign, Property {number}: {property_text}**

### 双重测试策略
- 单元测试：验证具体示例、边界条件、错误处理
- 属性测试：验证跨所有输入的通用属性
- 两者互补，共同提供全面覆盖
