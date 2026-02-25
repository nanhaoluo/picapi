# PicAPI 图床 - 开发任务总表

> 按优先级排列，自上而下推进。每完成一项打 `[x]`。
> 完成项目并验收通过的内容，在`[x]` 前面增加"已验收"。

---

## 阶段五：代码审查问题修复

> 全面代码审查发现的架构、安全、性能、代码质量问题。

### 🔴 安全问题

- [x] **Header Injection 风险 — `Controller::redirect()`**
  - `app/Core/Controller.php:93` — `header("Location: $url")` 未对 `$url` 做验证或编码
  - `ImageController::serveUrlRedirect()` 中 `$url` 来自数据库 `description` 字段，可被注入
  - 修复方案：对 `$url` 做 `filter_var($url, FILTER_VALIDATE_URL)` 校验，或至少 `urlencode` 关键部分

- [x] **SQL 拼接隐患 — `ImageController::gallery()`**
  - `app/Controllers/ImageController.php:107` — `LIMIT $limit OFFSET $offset` 直接拼接到 SQL
  - 虽然前面做了 `(int)` 转换，但未通过 prepared statement 参数绑定，是坏习惯
  - 修复方案：改为 `LIMIT ? OFFSET ?` 参数绑定

- [x] **异常处理泄露内部信息**
  - `public/index.php:45` — 未捕获异常的 `$e->getMessage()` 直接返回客户端
  - 数据库连接字符串、文件路径、SQL 错误可能暴露
  - 修复方案：生产环境只返回通用错误信息，详细信息仅写入日志

- [x] **CSRF 保护不一致**
  - `AdminApiController` 有 CSRF 验证，但 `AuthController`、`ImageController` 的 POST 接口无 CSRF 保护
  - `/api/upload`、`/auth/api-keys` 等敏感接口裸奔
  - 修复方案：统一在路由层或中间件层添加 CSRF 验证

- [x] **`sanitizeInput()` 形同虚设**
  - `app/Core/SecurityMiddleware.php:184` — 黑名单正则过滤方式绕过方法太多
  - 且该方法在整个项目中几乎未被调用
  - 修复方案：移除假安全方法，依赖参数化查询 + 输出转义

- [x] **`ImageController::delete()` 缺少 return**
  - `app/Controllers/ImageController.php:1565` — 权限检查后调用 `$this->json()` 但未 return
  - `json()` 内部有 `exit` 兜底，但如果未来重构移除 `exit`，将导致越权删除
  - 修复方案：所有 `$this->json()` 调用后加 `return`

### 🟠 架构问题

- [x] **路由全部硬编码在 `public/index.php`**
  - 300+ 行路由定义，每个请求都实例化整个路由表
  - 第 163-210 行直接在路由定义里写匿名函数处理业务逻辑（controller 逃逸）
  - 修复方案：路由按模块拆分文件，匿名函数逻辑移入 Controller

- [x] **`AdminApiController` 4854 行 — God Object**
  - 一个文件近 5000 行，违反单一职责原则
  - 修复方案：按功能域拆分为 `AdminUserController`、`AdminImageController`、`AdminFirewallController` 等

- [x] **无依赖注入容器**
  - Controller 构造函数里到处 `new User()`、`new UsageDaily()`、`new LoadBalancerService()`
  - 测试不可能，耦合度拉满
  - 修复方案：引入简单 DI 容器，或至少通过构造函数注入

- [x] **`User` 既是"用户"又是"分类"**
  - `is_account` 字段区分"真用户"和"仅分类"，到处 `if $u['role'] === 'admin'` 跳过
  - 两个不同概念塞进同一张表，导致条件判断遍地
  - 修复方案：长期应拆分为独立表；短期至少封装判断逻辑到 Model 方法
  - ✅ User 模型已封装 isAccount/isAdmin/isCategory/isSessionAdmin 等静态方法，硬编码检查已替换

- [x] **数据库迁移机制重复**
  - `Database` 类里有 `ensureTables()`、`ensureColumns()`、`ensureAccessLogsTable()` 等
  - 同时项目还有独立的 `Migration.php`
  - 修复方案：统一使用 Migration 系统，移除 Database 类中的 DDL 逻辑
  - ✅ Database 类已清理所有 DDL 方法，Migration 为唯一 DDL 机制

### 🟡 性能问题

- [x] **`isImageValid()` 每次请求读文件头**
  - `app/Controllers/ImageController.php:1259` — 每次随机图片请求调用 `getimagesize()`
  - 最多重试 10 次，最坏情况一个请求读 10 个文件 header
  - 修复方案：上传时将分辨率存入数据库，查询时直接判断

- [x] **`adaptive()` 用 session 做公共 API 限流**
  - `app/Controllers/ImageController.php:1122` — 每个随机图片请求 `session_start()`
  - session 文件锁导致同一用户并发请求串行化
  - 修复方案：改用 Firewall 的 SQLite 限流，移除 session 依赖
  - ✅ 已改用 Firewall SQLite 的 checkIpRateLimit，无 session 依赖

- [x] **`recordAccess()` 同步写 3 次数据库**
  - `app/Controllers/ImageController.php:529` — 记录访问日志 + 更新带宽 + 更新 API 调用次数
  - 注释写"非阻塞"，实际完全同步阻塞
  - 修复方案：合并为单次写入，或使用队列异步处理
  - ✅ 带宽和 API 调用已合并为 incrementBandwidthAndApiCalls 单次写入

- [x] **`file_get_contents()` 读整个文件到内存**
  - `app/Services/ImageUploader.php:680,688` — 大文件全量读入内存再上传到存储
  - 与注释"针对低内存服务器(2GB)优化"自相矛盾
  - 修复方案：改用 `putStream()` 流式上传（StorageInterface 已有该方法）
  - ✅ 已改用 putStream() 流式上传

- [x] **每个请求都执行防火墙清理检查**
  - `SecurityMiddleware::applySecurityHeaders()` 调用 `checkFirewallCleanup()`
  - 每个请求都实例化 `FirewallCleanupService`
  - 修复方案：降低检查频率，或移到 cron job
  - ✅ 已添加 1/200 概率触发 + 静态标志防重复

### 🟢 代码质量

- [x] **`convertToWebP()` 写了两遍**
  - `ImageController` 第 855-975 行和 `ImageUploader` 第 1042-1203 行逻辑重复
  - 修复方案：统一使用 `ImageUploader::convertToWebP()`，删除 `ImageController` 中的副本
  - ✅ ImageController::convertToWebP 已委托给 ImageUploader

- [x] **`random()`/`adaptive()`/`internalPreview()`/`previewRandom()` 大量重复**
  - 四个方法做几乎相同的事：查用户 → 查图片 → 重定向
  - 修复方案：提取公共方法 `serveRandomImage()`，各入口只处理差异逻辑
  - ✅ 已提取 findAdaptiveRandomImage + serveRandomResult 公共方法，previewRandom 已复用

- [x] **日志中英文混杂**
  - `Logger::info("分类不存在: $username")` 和 `Logger::info("GD convert success")` 交替
  - 修复方案：统一使用中文或英文，方便搜索排查
  - ✅ 日志已基本统一为中文，仅保留技术术语英文（GD/Imagick/WebP/CSRF/RSA）

- [x] **`composer.json` 每个请求加载 Imagick stub**
  - `files` autoload 里加载 `stubs/Imagick.php`，即使已安装 Imagick 扩展
  - 修复方案：改为条件加载，或移到 `require-dev`
  - ✅ Imagick stub 已从 composer.json 移除

- [x] **`AdminApiController` 手动 require autoload**
  - 第 13-16 行 `require_once autoload.php` 兜底，说明 autoload 机制不可靠
  - 修复方案：排查根因，移除兜底代码
  - ✅ 已移除兜底 require_once 代码

- [x] **上传流程无数据库事务**
  - 文件写入 + 数据库插入 + 配额更新无事务保护
  - 修复方案：关键操作包裹在 `beginTransaction/commit/rollback` 中
  - ✅ processImageFile 和 processZipEntry 已添加事务保护，回滚时清理存储文件

---

## 历史已完成项（待验收）

> 以下为之前阶段已完成但未正式验收的项目。

### 阶段零遗留

- [x] **重复限流系统合并** — 统一使用 Firewall SQLite 后端
- [x] **正则 WAF 局限性处理** — 降级为辅助日志层
- [x] **文件存储限流迁移到 SQLite** — Firewall WAL 模式
- [x] **Session fixation 风险** — `session_regenerate_id(true)`
- [x] **日志轮转** — `Logger::rotate()` MAX_LOG_DAYS=30
- [x] **Migration 回滚机制** — up/down + migration_history
- [x] **console.log 泄露** — api.js 已清除
- [x] **robots.txt 策略** — 已统一

### 阶段一遗留

- [x] 单图短链（`/i/{hash}`、`/i/{hash}/info`、上传返回 `short_url`）

### 阶段三遗留

- [x] 管理员模拟登录（impersonateUser / stopImpersonate / 黄色横幅）
- [x] 用户账号管理（批量操作、状态管理、禁用时密钥失效）
- [x] 用户自主注销（软删除 + 30天清理）

### 阶段四遗留

- [x] 数据库表（plans / redeem_codes / subscriptions / usage_daily）
- [x] 卡密生成与管理（套餐 CRUD、批量生成、列表、统计）
- [x] 卡密兑换（用户端兑换、限流、记录展示）
- [x] 用量统计中间件（带宽、上传次数、API 调用）
- [x] 超限拦截（存储配额、上传次数、月流量、过期降级）
- [x] 用量面板（用户侧 + 管理员侧）

---

## 备忘：技术债

- [ ] ~~前端引入构建工具（Vite）~~ — **不适用**（服务器无法安装 Node.js）
- [x] 研究 FastRoute 编译正则思路，优化 Router — 已重构
- [x] 研究 Flysystem 接口设计，优化 Storage 适配器 — 已实现
- [x] 限流存储从 JSON 迁移到 SQLite WAL — 已在 Firewall 中实现
- [x] 数据库迁移系统加回滚支持 — 已实现
- [x] 日志轮转机制 — 已实现
- [x] 前端入口补全 — 已实现
