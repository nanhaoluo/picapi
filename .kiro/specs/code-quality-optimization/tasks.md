# Implementation Plan: PicAPI 代码质量优化

## Overview

按照依赖顺序实施：先架构改进（Model/Database/Controller 层），再性能优化（合并写入/流式上传/概率清理），再可靠性提升（事务保护/日志统一/前端质量）。每个任务引用具体需求条款，属性测试作为可选子任务紧跟实现步骤。

## Tasks

- [x] 1. User Model 职责封装与调用方统一
  - [x] 1.1 验证 `app/Models/User.php` 的 `isAccount()`, `isAdmin()`, `isCategory()` 静态方法实现
    - 确认方法签名接受 `?array` 参数，null 输入返回 false
    - 确认 `isAccount()` 和 `isCategory()` 互为逻辑反
    - _Requirements: 1.1, 1.2, 1.3, 1.5_
  - [x] 1.2 扫描并替换所有直接检查 `is_account` 或 `role` 字段的调用方
    - 搜索所有 `['is_account']`、`['role']`、`$user['is_account']`、`$user['role']` 的直接比较
    - 替换为 `User::isAccount()`、`User::isAdmin()`、`User::isCategory()` 调用
    - _Requirements: 1.4_
  - [x] 1.3 编写 Property 1 属性测试：User 类型判断方法一致性
    - **Property 1: User 类型判断方法一致性**
    - 使用 Eris 生成随机 user 数组（is_account: 0/1, role: admin/user/null）
    - 验证 isAccount 和 isCategory 互为逻辑反，isAdmin 仅在 role==='admin' 时为 true，null 输入返回 false
    - **Validates: Requirements 1.1, 1.2, 1.3, 1.5**

- [x] 2. 数据库迁移机制与合并写入验证
  - [x] 2.1 验证 `app/Core/Database.php` 不包含 DDL 方法
    - 确认无 `ensureTables()`、`ensureColumns()`、`ensureAccessLogsTable()` 等方法
    - 确认 Database 类仅包含连接管理逻辑
    - _Requirements: 2.1, 2.2_
  - [x] 2.2 验证 `app/Core/Migration.php` 为唯一 DDL 入口且具备幂等性
    - 确认 migrations 表记录执行历史
    - 确认 `runAll()` 跳过已执行的迁移
    - _Requirements: 2.3, 2.4_
  - [x] 2.3 验证 `app/Models/UsageDaily.php` 的 `incrementBandwidthAndApiCalls()` 合并写入
    - 确认单条 SQL 同时更新 bandwidth_bytes 和 api_calls
    - 确认 `ImageController::recordAccess()` 调用此合并方法
    - _Requirements: 4.2, 4.1_
  - [x] 2.4 编写 Property 2 属性测试：Migration 执行幂等性
    - **Property 2: Migration 执行幂等性**
    - 验证重复调用 runAll() 不会重复执行已完成的迁移
    - **Validates: Requirements 2.4**
  - [x] 2.5 编写 Property 4 属性测试：带宽与 API 调用合并递增
    - **Property 4: 带宽与 API 调用合并递增**
    - 验证 incrementBandwidthAndApiCalls() 正确递增 bandwidth_bytes 和 api_calls
    - **Validates: Requirements 4.2**

- [x] 3. Checkpoint - 确保架构基础验证通过
  - Ensure all tests pass, ask the user if questions arise.

- [x] 4. ImageController 重构：限流、随机图片公共方法、WebP 委托
  - [x] 4.1 验证 `adaptive()` 方法使用 Firewall SQLite 限流，无 session_start()
    - 确认 `checkIpRateLimit()` 基于 Firewall 实现
    - 确认返回 429 状态码当请求超限
    - _Requirements: 3.1, 3.2, 3.3, 3.4_
  - [x] 4.2 验证 `findAdaptiveRandomImage()` 和 `serveRandomResult()` 公共方法
    - 确认 `random()`, `adaptive()`, `internalPreview()`, `previewRandom()` 均调用公共方法
    - 确认公共方法保持原有功能行为和错误处理
    - _Requirements: 8.1, 8.2, 8.3, 8.4_
  - [x] 4.3 验证 ImageController 的 `convertToWebP()` 委托给 `ImageUploader::convertToWebP()`
    - 确认 ImageController 不包含独立的 WebP 转换逻辑
    - 确认 AdminApiController 的 convertToWebP() 也委托给 ImageUploader
    - _Requirements: 7.1, 7.2, 7.3_
  - [x] 4.4 编写 Property 3 属性测试：IP 限流正确性
    - **Property 3: IP 限流正确性**
    - 验证超过阈值时返回 allowed: false，未超过时返回 allowed: true
    - **Validates: Requirements 3.3, 3.4**
  - [x] 4.5 编写 Property 7 属性测试：随机图片方法行为等价
    - **Property 7: 随机图片方法行为等价**
    - 验证重构后的方法通过公共方法产生与重构前相同的功能行为
    - **Validates: Requirements 8.4**

- [x] 5. 流式上传与事务保护
  - [x] 5.1 验证 `ImageUploader::processImageFile()` 使用 `putStream()` 流式上传
    - 确认使用 fopen/fclose 而非 file_get_contents
    - 确认 finally 块中释放文件句柄
    - _Requirements: 5.1, 5.2, 5.3, 5.4_
  - [x] 5.2 验证 `processImageFile()` 的事务保护（beginTransaction/commit/rollback）
    - 确认数据库操作包裹在事务中
    - 确认失败时 rollback 并清理存储文件
    - 确认清理失败时记录 warning 日志含文件路径
    - _Requirements: 12.1, 12.2, 12.3_
  - [x] 5.3 验证 `processZipEntry()` 也具备相同的事务保护
    - 确认 processZipEntry 有 beginTransaction/commit/rollback
    - 如缺失则补充事务保护逻辑
    - _Requirements: 12.4_
  - [x] 5.4 编写 Property 8 属性测试：上传事务原子性
    - **Property 8: 上传事务原子性**
    - 模拟数据库失败，验证事务回滚且存储文件被清理
    - **Validates: Requirements 12.1, 12.2**
  - [x] 5.5 编写 Property 6 属性测试：WebP 转换有效性
    - **Property 6: WebP 转换有效性**
    - 验证支持的图片格式转换后生成有效 WebP 文件
    - **Validates: Requirements 7.3**

- [ ] 6. SecurityMiddleware 概率清理与依赖清理
  - [x] 6.1 验证 `SecurityMiddleware::checkFirewallCleanup()` 概率触发与去重
    - 确认 mt_rand(1, 200) 概率触发
    - 确认 self::$cleanupChecked 静态标志防重复
    - 确认 try/catch 捕获异常不影响请求
    - _Requirements: 6.1, 6.2, 6.3_
  - [x] 6.2 验证 `composer.json` 的 autoload.files 不包含 `stubs/Imagick.php`
    - 如存在则移除
    - _Requirements: 10.1, 10.2_
  - [x] 6.3 验证 `AdminApiController` 无 `require_once autoload.php` 兜底代码
    - 如存在则移除
    - 确认 public/index.php 入口文件正确加载 autoload
    - _Requirements: 11.1, 11.2_
  - [-] 6.4 编写 Property 5 属性测试：防火墙清理概率触发与去重
    - **Property 5: 防火墙清理概率触发与去重**
    - 验证同一请求内多次调用最多执行一次清理
    - **Validates: Requirements 6.1, 6.2**

- [ ] 7. Checkpoint - 确保后端核心改动通过
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 8. 统一日志语言为中文
  - [~] 8.1 扫描所有 `Logger::` 调用，将英文日志消息改为中文
    - 保留技术术语英文原文（GD、Imagick、WebP、CSRF、RSA、SQL、HTTP 等）
    - 确保日志包含足够上下文信息（用户名、文件名、错误码）
    - 涉及文件：app/Controllers/、app/Services/、app/Core/ 下所有 PHP 文件
    - _Requirements: 9.1, 9.2, 9.3_

- [ ] 9. 前端代码质量优化
  - [~] 9.1 修复 `public/assets/js/admin-security.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.2 修复 `public/assets/js/client-image-processor.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.3 修复 `public/assets/js/optimized-uploader.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.4 修复 `public/assets/js/upload-ui-integration.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.5 修复 `public/assets/js/admin/api.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查，try/catch
    - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5_
  - [~] 9.6 修复 `public/assets/js/admin/core.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.7 修复 `public/assets/js/admin/categories.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查
    - _Requirements: 13.2, 13.3, 13.4, 13.5_
  - [~] 9.8 修复 `public/assets/js/admin/images.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查
    - _Requirements: 13.2, 13.3, 13.4, 13.5_
  - [~] 9.9 修复 `public/assets/js/admin/upload.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查
    - _Requirements: 13.2, 13.3, 13.4, 13.5_
  - [~] 9.10 修复 `public/assets/js/admin/users.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查
    - _Requirements: 13.2, 13.3, 13.4, 13.5_
  - [~] 9.11 修复 `public/assets/js/admin/security.js` 和 `security-hardening.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.12 修复 `public/assets/js/admin/modals.js`、`events.js`、`ui.js` 代码质量
    - var → const/let，== → ===，添加 try/catch 错误处理
    - _Requirements: 13.2, 13.3, 13.4_
  - [~] 9.13 修复 `public/assets/js/admin/quota.js`、`stats.js`、`image-compress.js` 代码质量
    - var → const/let，== → ===，API 响应错误检查
    - _Requirements: 13.2, 13.3, 13.4, 13.5_
  - [~] 9.14 修复 `public/assets/js/admin/theme.js`、`animations.js`、`particles.js`、`icons.js`、`appearance.js`、`crypto.js` 代码质量
    - var → const/let，== → ===
    - _Requirements: 13.3, 13.4_

- [ ] 10. Final Checkpoint - 全部测试通过，代码质量验证
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- 标记 `*` 的子任务为可选属性测试，可跳过以加速 MVP
- 每个任务引用具体需求条款，确保可追溯性
- 前端 21 个 JS 文件按功能分组处理，确保无遗漏
- 属性测试使用 Eris + PHPUnit，每个属性至少 100 次迭代
- 所有代码遵循车规级标准：防御性编程、完整错误处理、资源释放
