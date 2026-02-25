# Requirements Document

## Introduction

PicAPI 图床系统代码质量优化，涵盖架构改进、性能优化和代码质量提升三大方面。目标是消除技术债务，提升系统的可维护性、性能和可靠性，使代码达到车规级质量标准。

## Glossary

- **User_Model**: `app/Models/User.php`，用户数据模型，负责用户和分类的数据操作
- **Database_Class**: `app/Core/Database.php`，数据库连接管理类
- **Migration_System**: `app/Core/Migration.php`，数据库迁移系统，负责表结构变更
- **ImageController**: `app/Controllers/ImageController.php`，图片控制器，处理图片展示、随机图片、上传等请求
- **ImageUploader**: `app/Services/ImageUploader.php`，图片上传服务，处理文件上传、格式转换、存储
- **SecurityMiddleware**: `app/Core/SecurityMiddleware.php`，安全中间件，处理安全头、CSRF、限流等
- **FirewallCleanupService**: `app/Services/FirewallCleanupService.php`，防火墙清理服务
- **Firewall**: `app/Core/Firewall.php`，防火墙核心类，基于 SQLite 的 IP 限流和封禁
- **StorageInterface**: 存储接口，定义 `put()`、`putStream()` 等方法
- **AdminApiController**: `app/Controllers/AdminApiController.php`，管理后台 API 控制器
- **Logger**: `app/Core/Logger.php`，日志记录器
- **Frontend_Code**: `public/assets/js/` 目录下的前端 JavaScript 代码

## Requirements

### Requirement 1: User Model 职责封装

**User Story:** 作为开发者，我希望 User Model 将"真实用户"和"仅分类"的判断逻辑封装为 Model 方法，以消除代码中散落的条件检查。

#### Acceptance Criteria

1. THE User_Model SHALL 提供 `isAccount()` 静态方法，接受用户数组参数，返回布尔值表示该记录是否为真实账户
2. THE User_Model SHALL 提供 `isAdmin()` 静态方法，接受用户数组参数，返回布尔值表示该用户是否为管理员
3. THE User_Model SHALL 提供 `isCategory()` 静态方法，接受用户数组参数，返回布尔值表示该记录是否为仅分类记录
4. WHEN 调用方需要判断用户类型时，THE 调用方 SHALL 使用 User_Model 的静态方法，而非直接检查 `is_account` 或 `role` 字段
5. IF `isAccount()` 接收到 null 参数，THEN THE User_Model SHALL 返回 false 而非抛出异常

### Requirement 2: 统一数据库迁移机制

**User Story:** 作为开发者，我希望数据库结构变更统一通过 Migration 系统管理，消除 Database 类中的 DDL 逻辑重复。

#### Acceptance Criteria

1. THE Migration_System SHALL 作为项目中唯一的数据库表结构变更机制
2. THE Database_Class SHALL 仅负责数据库连接管理，不包含 `ensureTables()`、`ensureColumns()`、`ensureAccessLogsTable()` 等 DDL 方法
3. WHEN 需要新增或修改数据库表结构时，THE 开发者 SHALL 通过 Migration_System 创建迁移文件
4. THE Migration_System SHALL 维护迁移执行历史，防止重复执行已完成的迁移

### Requirement 3: 移除 Session 依赖的公共 API 限流

**User Story:** 作为系统运维，我希望公共随机图片 API 不依赖 session 进行限流，以避免 session 文件锁导致并发请求串行化。

#### Acceptance Criteria

1. WHEN 随机图片 API 收到请求时，THE ImageController SHALL 使用 Firewall 的 SQLite 限流机制进行频率控制
2. THE ImageController 的 `adaptive()` 方法 SHALL 不调用 `session_start()`
3. WHILE 使用 SQLite 限流时，THE Firewall SHALL 基于客户端 IP 地址进行限流判断
4. IF 客户端请求频率超过限制，THEN THE ImageController SHALL 返回 429 状态码

### Requirement 4: 合并同步数据库写入

**User Story:** 作为系统运维，我希望访问记录的数据库写入操作被合并，减少每次请求的数据库写入次数。

#### Acceptance Criteria

1. WHEN 记录图片访问时，THE ImageController 的 `recordAccess()` SHALL 将带宽更新和 API 调用次数更新合并为单次数据库写入
2. THE UsageDaily 模型 SHALL 提供 `incrementBandwidthAndApiCalls()` 方法，在单条 SQL 语句中同时更新带宽和 API 调用计数
3. WHEN 合并写入失败时，THE ImageController SHALL 记录错误日志并继续处理请求，不中断用户访问

### Requirement 5: 流式文件上传

**User Story:** 作为系统运维，我希望大文件上传使用流式处理而非全量读入内存，以适配低内存服务器环境。

#### Acceptance Criteria

1. WHEN 上传文件到远程存储时，THE ImageUploader SHALL 使用 `putStream()` 方法进行流式上传，而非 `file_get_contents()` 全量读取
2. THE StorageInterface 的 `putStream()` 方法 SHALL 接受文件路径参数，以流方式读取并上传文件
3. IF 流式上传过程中发生错误，THEN THE ImageUploader SHALL 记录错误日志并返回上传失败结果
4. THE ImageUploader SHALL 在流式上传完成后正确释放文件句柄资源

### Requirement 6: 降低防火墙清理检查频率

**User Story:** 作为系统运维，我希望防火墙清理检查不在每个请求中执行，以减少不必要的服务实例化开销。

#### Acceptance Criteria

1. WHEN SecurityMiddleware 执行安全头设置时，THE SecurityMiddleware SHALL 以概率方式触发防火墙清理检查，而非每次请求都执行
2. THE SecurityMiddleware SHALL 使用静态标志防止同一请求内重复触发清理检查
3. IF 防火墙清理过程中发生异常，THEN THE SecurityMiddleware SHALL 捕获异常并记录错误日志，不影响正常请求处理

### Requirement 7: 消除 WebP 转换重复代码

**User Story:** 作为开发者，我希望 WebP 格式转换逻辑只存在一处，消除 ImageController 和 ImageUploader 之间的代码重复。

#### Acceptance Criteria

1. THE ImageUploader SHALL 作为 `convertToWebP()` 方法的唯一实现位置
2. WHEN ImageController 需要进行 WebP 转换时，THE ImageController SHALL 委托调用 `ImageUploader::convertToWebP()`
3. THE `convertToWebP()` 方法 SHALL 接受源文件路径、目标文件路径和 MIME 类型参数，返回转换结果

### Requirement 8: 提取随机图片公共方法

**User Story:** 作为开发者，我希望 `random()`、`adaptive()`、`internalPreview()`、`previewRandom()` 四个方法的公共逻辑被提取为共享方法，消除大量重复代码。

#### Acceptance Criteria

1. THE ImageController SHALL 提供 `findAdaptiveRandomImage()` 私有方法，封装"查询用户→查询图片"的公共逻辑
2. THE ImageController SHALL 提供 `serveRandomResult()` 私有方法，封装"响应图片或重定向"的公共逻辑
3. WHEN `random()`、`adaptive()`、`internalPreview()`、`previewRandom()` 需要查询和响应随机图片时，THE 各方法 SHALL 调用公共方法，仅处理各自的差异逻辑
4. THE 公共方法 SHALL 保持与原有方法相同的功能行为，包括错误处理和日志记录

### Requirement 9: 统一日志语言

**User Story:** 作为系统运维，我希望系统日志使用统一的语言风格，方便搜索和排查问题。

#### Acceptance Criteria

1. THE Logger 的所有调用方 SHALL 使用中文编写日志消息
2. WHILE 编写日志消息时，THE 调用方 SHALL 保留技术术语的英文原文（如 GD、Imagick、WebP、CSRF、RSA、SQL、HTTP 等）
3. THE 日志消息 SHALL 包含足够的上下文信息（如用户名、文件名、错误码），便于问题定位

### Requirement 10: 移除 Composer 中 Imagick Stub 的无条件加载

**User Story:** 作为开发者，我希望 Imagick stub 文件不在每个请求中被加载，避免已安装 Imagick 扩展时的不必要开销。

#### Acceptance Criteria

1. THE `composer.json` 的 `files` autoload 配置 SHALL 不包含 `stubs/Imagick.php`
2. IF 项目需要 Imagick stub 用于开发环境类型提示，THEN THE `composer.json` SHALL 将其配置在 `require-dev` 或通过条件加载方式引入

### Requirement 11: 移除 AdminApiController 的 Autoload 兜底代码

**User Story:** 作为开发者，我希望 AdminApiController 不包含手动 `require_once autoload.php` 的兜底代码，确保 autoload 机制可靠运行。

#### Acceptance Criteria

1. THE AdminApiController SHALL 不包含 `require_once` 加载 `autoload.php` 的兜底代码
2. THE 项目入口文件 SHALL 确保 Composer autoload 在所有控制器实例化之前被正确加载

### Requirement 12: 上传流程事务保护

**User Story:** 作为系统运维，我希望图片上传流程中的文件写入、数据库插入和配额更新操作被事务保护，防止部分失败导致数据不一致。

#### Acceptance Criteria

1. WHEN 处理图片上传时，THE ImageUploader SHALL 将数据库插入和配额更新操作包裹在 `beginTransaction/commit` 中
2. IF 事务中任一操作失败，THEN THE ImageUploader SHALL 执行 `rollback` 并清理已写入的存储文件
3. IF 事务回滚后存储文件清理失败，THEN THE ImageUploader SHALL 记录错误日志，包含文件路径信息以便人工清理
4. THE 事务保护 SHALL 覆盖 `processImageFile()` 和 `processZipEntry()` 两个核心上传方法

### Requirement 13: 前端代码质量同步优化

**User Story:** 作为开发者，我希望前端 JavaScript 代码在后端重构过程中保持同步更新，确保 API 调用和功能交互不受影响。

#### Acceptance Criteria

1. WHEN 后端 API 接口发生变更时，THE Frontend_Code SHALL 同步更新对应的 API 调用路径和参数
2. THE Frontend_Code SHALL 对所有 API 响应进行错误检查，使用 `try/catch` 或 `.catch()` 处理异常
3. THE Frontend_Code SHALL 使用 `const` 和 `let` 声明变量，不使用 `var`
4. THE Frontend_Code SHALL 使用严格相等运算符 `===` 和 `!==` 进行比较
5. IF API 请求失败，THEN THE Frontend_Code SHALL 向用户展示友好的错误提示信息
