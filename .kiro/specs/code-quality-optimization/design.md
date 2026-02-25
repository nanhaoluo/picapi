# Design Document: PicAPI 代码质量优化

## Overview

本设计文档覆盖 PicAPI 图床系统的 13 项代码质量优化需求，分为三大类：

1. **架构改进**（Req 1-3, 7-8, 10-11）：封装 User Model 职责、统一迁移机制、消除重复代码、清理无用依赖
2. **性能优化**（Req 4-6）：合并数据库写入、流式上传、降低清理频率
3. **可靠性提升**（Req 9, 12-13）：统一日志语言、事务保护、前端代码质量

所有改动遵循车规级编码标准：防御性编程、完整错误处理、资源正确释放、无魔法数字。

## Architecture

### 当前架构问题

```mermaid
graph TD
    A[ImageController] -->|重复 convertToWebP| B[ImageUploader]
    A -->|4个方法重复随机图片逻辑| A
    C[Database] -->|包含 DDL 方法| D[Migration]
    E[SecurityMiddleware] -->|每次请求检查清理| F[FirewallCleanupService]
    G[AdminApiController] -->|可能有 autoload 兜底| H[vendor/autoload.php]
```

### 优化后架构

```mermaid
graph TD
    A[ImageController] -->|委托| B[ImageUploader]
    A -->|findAdaptiveRandomImage + serveRandomResult| A
    A -->|IP 限流| I[Firewall SQLite]
    C[Database] -->|仅连接管理| J[(MySQL)]
    D[Migration] -->|唯一 DDL 入口| J
    E[SecurityMiddleware] -->|1/200 概率触发| F[FirewallCleanupService]
    K[User Model] -->|isAccount/isAdmin/isCategory| L[调用方]
    B -->|putStream 流式上传| M[StorageInterface]
    B -->|事务保护| J
```

### 改动影响范围

| 文件 | 改动类型 | 涉及需求 |
|------|---------|---------|
| `app/Models/User.php` | 已有方法验证 | Req 1 |
| `app/Core/Database.php` | 确认无 DDL 方法 | Req 2 |
| `app/Core/Migration.php` | 确认为唯一 DDL 入口 | Req 2 |
| `app/Controllers/ImageController.php` | 重构随机图片方法、限流、recordAccess | Req 3, 4, 7, 8 |
| `app/Services/ImageUploader.php` | 流式上传、事务保护 | Req 5, 7, 12 |
| `app/Core/SecurityMiddleware.php` | 概率触发清理 | Req 6 |
| `app/Models/UsageDaily.php` | 已有合并方法验证 | Req 4 |
| `app/Controllers/AdminApiController.php` | 移除 autoload 兜底 | Req 11 |
| `composer.json` | 移除 Imagick stub | Req 10 |
| `public/assets/js/**/*.js` | 前端代码质量 | Req 13 |
| 全局日志调用 | 统一中文日志 | Req 9 |

## Components and Interfaces

### 1. User Model 静态方法（Req 1）

当前 `User.php` 已实现 `isAccount()`, `isAdmin()`, `isCategory()` 静态方法。需要：
- 验证所有调用方已使用这些方法而非直接检查字段
- 确保 null 安全（已实现 `?array` 参数类型）

```php
// 已有接口，需确认调用方一致性
public static function isAccount(?array $user): bool;
public static function isAdmin(?array $user): bool;
public static function isCategory(?array $user): bool;
```

### 2. Database 类精简（Req 2）

当前 `Database.php` 已经只包含连接管理逻辑（`getInstance()`, `getConnection()`, `loadConfig()`），无 DDL 方法。此需求已满足，需确认无回归。

### 3. ImageController 限流重构（Req 3）

`adaptive()` 方法已使用 Firewall SQLite 限流，无 `session_start()` 调用。需确认：
- `checkIpRateLimit()` 方法基于 Firewall 实现
- 所有公共 API 端点使用 IP 限流而非 session

```php
// ImageController 中的 IP 限流接口
private function checkIpRateLimit(string $key, int $limit, int $window): bool;
```

### 4. UsageDaily 合并写入（Req 4）

`incrementBandwidthAndApiCalls()` 已实现，`recordAccess()` 已调用。需确认单条 SQL 的原子性。

```php
// UsageDaily 合并写入接口
public function incrementBandwidthAndApiCalls(int $userId, int $bandwidthBytes): void;
```

### 5. 流式上传（Req 5）

`ImageUploader::processImageFile()` 已使用 `putStream()` 进行流式上传。需确认：
- 所有存储适配器（Local, S3, OSS, COS）正确实现 `putStream()`
- 文件句柄在 finally 块中释放

```php
// StorageInterface 流式上传接口
public function putStream(string $path, $stream): string;
```

### 6. 概率触发清理（Req 6）

`SecurityMiddleware::checkFirewallCleanup()` 已实现：
- `mt_rand(1, 200)` 概率触发（1/200）
- `self::$cleanupChecked` 静态标志防重复
- `try/catch` 捕获异常

### 7. WebP 转换统一（Req 7）

`ImageController::convertToWebP()` 已委托给 `ImageUploader::convertToWebP()`。需确认 `AdminApiController` 中的 `convertToWebP()` 也做了同样的委托。

```php
// ImageController 中的委托
private function convertToWebP($source, $destination, $mime) {
    $uploader = new ImageUploader();
    return $uploader->convertToWebP($source, $destination, $mime);
}
```

### 8. 随机图片公共方法（Req 8）

`ImageController` 已提取：
- `findAdaptiveRandomImage()`: 封装查询用户→查询图片逻辑
- `serveRandomResult()`: 封装响应图片或重定向逻辑

需确认 `random()`, `adaptive()`, `internalPreview()`, `previewRandom()` 均调用这些公共方法。

### 9. 统一日志语言（Req 9）

需扫描所有 `Logger::` 调用，将英文日志消息改为中文，保留技术术语英文原文。

### 10. Composer 配置（Req 10）

当前 `composer.json` 的 `autoload.files` 中已无 `stubs/Imagick.php`。需确认 stub 文件仅在开发环境使用。

### 11. AdminApiController 清理（Req 11）

当前 `AdminApiController` 构造函数中无 `require_once autoload.php` 兜底代码。`public/index.php` 入口文件在第一行加载 autoload。

### 12. 上传事务保护（Req 12）

`processImageFile()` 已实现事务保护：
- `beginTransaction()` / `commit()` 包裹 DB 操作
- `rollBack()` + 存储文件清理
- 清理失败记录 warning 日志

需确认 `processZipEntry()` 也有相同的事务保护。

### 13. 前端代码质量（Req 13）

需扫描 `public/assets/js/` 下所有 JS 文件：
- `var` → `const`/`let`
- `==`/`!=` → `===`/`!==`
- 添加 `try/catch` 错误处理
- API 请求失败时展示友好提示

## Data Models

### UsageDaily 表结构

```sql
CREATE TABLE usage_daily (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    date DATE NOT NULL,
    upload_count INT DEFAULT 0,
    upload_bytes BIGINT DEFAULT 0,
    bandwidth_bytes BIGINT DEFAULT 0,
    api_calls INT DEFAULT 0,
    UNIQUE KEY uk_user_date (user_id, date)
);
```

合并写入 SQL（已实现）：
```sql
INSERT INTO usage_daily (user_id, date, bandwidth_bytes, api_calls) 
VALUES (?, ?, ?, 1)
ON DUPLICATE KEY UPDATE 
    bandwidth_bytes = bandwidth_bytes + ?, 
    api_calls = api_calls + 1
```

### Migration 历史表

```sql
CREATE TABLE migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    migration VARCHAR(255) NOT NULL,
    batch INT NOT NULL,
    executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### Firewall SQLite 限流数据

```sql
-- rate_limits 表（SQLite）
CREATE TABLE IF NOT EXISTS rate_limits (
    key TEXT PRIMARY KEY,
    data TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);
```

限流键格式：`api_{ip_address}`，数据为 JSON 格式的请求时间戳数组。


## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system—essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: User 类型判断方法一致性

*For any* 用户数组（包含 `is_account` 和 `role` 字段的任意组合），`User::isAccount()` 和 `User::isCategory()` 应互为逻辑反（当输入非 null 时），且 `User::isAdmin()` 应仅在 `role === 'admin'` 时返回 true。对于 null 输入，三个方法均应返回 false 而不抛出异常。

**Validates: Requirements 1.1, 1.2, 1.3, 1.5**

### Property 2: Migration 执行幂等性

*For any* 已执行过的迁移集合，再次调用 `Migration::runAll()` 不应重复执行任何已完成的迁移，且迁移历史记录数量不变。

**Validates: Requirements 2.4**

### Property 3: IP 限流正确性

*For any* IP 地址和请求序列，当该 IP 在时间窗口内的请求次数超过限制阈值时，`Firewall::checkRateLimit()` 应返回 `allowed: false`；未超过时应返回 `allowed: true`。

**Validates: Requirements 3.3, 3.4**

### Property 4: 带宽与 API 调用合并递增

*For any* 用户 ID 和带宽字节数，调用 `UsageDaily::incrementBandwidthAndApiCalls()` 后，该用户当日的 `bandwidth_bytes` 应增加指定字节数，`api_calls` 应增加 1，且两个字段的更新在同一条 SQL 语句中完成。

**Validates: Requirements 4.2**

### Property 5: 防火墙清理概率触发与去重

*For any* 请求序列，`SecurityMiddleware::checkFirewallCleanup()` 在同一请求内多次调用时，清理逻辑最多执行一次（静态标志去重）。跨请求时，清理以约 1/200 的概率触发。

**Validates: Requirements 6.1, 6.2**

### Property 6: WebP 转换有效性

*For any* 支持的图片文件（JPEG、PNG、GIF），`ImageUploader::convertToWebP()` 应生成一个有效的 WebP 文件（文件大小 > 0 且可被图片库识别为 WebP 格式）。

**Validates: Requirements 7.3**

### Property 7: 随机图片方法行为等价

*For any* 有效的用户名和图片类型组合，重构后的 `random()`、`adaptive()`、`internalPreview()`、`previewRandom()` 方法通过调用 `findAdaptiveRandomImage()` 和 `serveRandomResult()` 公共方法，应产生与重构前相同的功能行为（相同的图片查询逻辑和响应格式）。

**Validates: Requirements 8.4**

### Property 8: 上传事务原子性

*For any* 图片上传操作，如果数据库插入或配额更新失败，事务应回滚且已写入存储的文件应被清理。成功时，数据库记录和存储文件应同时存在。

**Validates: Requirements 12.1, 12.2**

## Error Handling

### PHP 后端错误处理策略

| 场景 | 处理方式 | 日志级别 |
|------|---------|---------|
| User 方法接收 null | 返回 false，不抛异常 | 无 |
| 数据库写入失败 | catch + Logger::error + 返回错误 | ERROR |
| 流式上传失败 | catch + 关闭句柄 + Logger::error | ERROR |
| 事务回滚后文件清理失败 | Logger::warning + 记录文件路径 | WARNING |
| 防火墙清理异常 | catch + Logger::error + 不影响请求 | ERROR |
| WebP 转换失败 | 清理临时文件 + 返回失败 | ERROR |
| 限流触发 | 返回 429 + Retry-After 头 | INFO |

### 前端错误处理策略

```javascript
// 所有 API 调用统一错误处理模式
try {
    const response = await fetch(url, options);
    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }
    const data = await response.json();
    if (data.error) {
        showError(data.error);
        return;
    }
    // 处理成功响应
} catch (error) {
    console.error('API 请求失败:', error);
    showError('操作失败，请稍后重试');
}
```

### 资源释放保证

所有文件句柄操作使用 `try/finally` 模式：

```php
$stream = fopen($path, 'rb');
if (!$stream) {
    Logger::error("无法打开文件: $path");
    return false;
}
try {
    $this->storage->putStream($targetPath, $stream);
} catch (\Throwable $e) {
    Logger::error("流式上传失败: " . $e->getMessage());
    return false;
} finally {
    fclose($stream);
}
```

## Testing Strategy

### 测试框架

- **单元测试**: PHPUnit 10.x（已在 `require-dev` 中）
- **属性测试**: Eris（已在 `require-dev` 中，基于 PHPUnit 的 PHP 属性测试库）
- **前端测试**: 手动验证（项目无 Node.js 构建工具）

### 属性测试配置

每个属性测试最少运行 100 次迭代，使用 Eris 的 `limitTo(100)` 配置。

每个测试必须包含注释标记：
```php
// Feature: code-quality-optimization, Property {N}: {property_text}
```

### 测试分类

#### 属性测试（Property-Based Tests）

| Property | 测试目标 | 生成器 |
|----------|---------|--------|
| P1 | User 类型方法一致性 | 随机 user 数组（is_account: 0/1, role: admin/user/null） |
| P2 | Migration 幂等性 | 随机迁移名称序列 |
| P3 | IP 限流正确性 | 随机 IP + 随机请求次数 |
| P4 | 带宽+API 合并递增 | 随机 userId + 随机 bytes |
| P5 | 清理概率触发去重 | 多次调用序列 |
| P6 | WebP 转换有效性 | 随机尺寸的测试图片 |
| P7 | 随机图片行为等价 | 随机用户名 + 类型 |
| P8 | 上传事务原子性 | 随机图片数据 + 模拟失败 |

#### 单元测试（Unit Tests）

- **边界测试**: User 方法 null 输入、空数组输入
- **集成测试**: recordAccess 合并写入验证
- **错误处理**: 流式上传异常、事务回滚后清理失败
- **配置验证**: composer.json 无 Imagick stub、AdminApiController 无 autoload 兜底

### 测试执行

```bash
# 运行所有测试
vendor/bin/phpunit

# 运行属性测试
vendor/bin/phpunit --filter Property

# 运行单元测试
vendor/bin/phpunit --filter Unit
```
