# Admin Quota API 500 修复 Bugfix Design

## Overview

当数据库迁移表（`plans`、`redeem_codes`、`subscriptions`、`usage_daily`、`api_access_logs`、`categories`）未创建时，`AdminApiController` 和 `UserApiController` 中共 28 个端点返回 HTTP 500 或直接 PHP Fatal Error。修复策略是创建统一的 `DatabaseErrorHandler` 工具类（`app/Core/DatabaseErrorHandler.php`），通过检测 PDO 异常的 SQLSTATE 代码区分"表不存在"（42S02）与"连接失败"等错误，返回 HTTP 503 并附带可操作的迁移提示，同时消除错误响应中的数据库结构信息泄露。

## Glossary

- **Bug_Condition (C)**: 数据库迁移表缺失时，API 端点抛出 SQLSTATE 42S02（表不存在）异常，导致 HTTP 500 / Fatal Error / 信息泄露 / 静默绕过
- **Property (P)**: 表缺失时端点应返回 HTTP 503 并附带明确的迁移提示信息，不泄露数据库结构
- **Preservation**: 迁移已执行且数据库正常时，所有端点的业务逻辑、响应格式、HTTP 状态码保持不变
- **DatabaseErrorHandler**: 新建的工具类（`app/Core/DatabaseErrorHandler.php`），负责检测 PDO 异常类型、映射表名到迁移名、生成安全的错误响应
- **SQLSTATE 42S02**: PDO 异常代码，表示 "Base table or view not found"（MySQL error 1146）
- **迁移映射**: 表名到迁移名称的映射关系，用于生成可操作的修复提示（如 `plans` → `create_quota_system_tables`）
- **AdminApiController**: `app/Controllers/AdminApiController.php`，管理员 API 控制器，包含配额管理、访问日志、分类管理等端点
- **UserApiController**: `app/Controllers/UserApiController.php`，用户 API 控制器，包含配额查询、分类操作、上传配额检查等端点

## Bug Details

### Fault Condition

当依赖的数据库表未通过迁移创建时，端点执行 SQL 查询触发 `PDOException`（SQLSTATE 42S02）。代码中存在三种缺陷模式：

1. **有 try/catch 但泄露原始异常信息**（AdminApiController 配额 9 端点）：catch 块直接拼接 `$e->getMessage()` 到响应，如 `'获取套餐失败: ' . $e->getMessage()`，泄露 SQLSTATE 代码、数据库名、表名
2. **完全没有 try/catch 保护**（AdminApiController 访问日志 3 端点 + 分类 5 端点）：PDOException 未被捕获，直接导致 PHP Fatal Error，返回空白响应或 PHP 错误页面
3. **catch 后静默放行**（UserApiController `checkUploadQuota()`）：catch 块中 `return true` 导致配额检查被绕过，用户可无限上传

此外，UserApiController 中有 try/catch 的端点（配额 4 端点 + 分类 6 端点）虽不泄露原始异常，但返回通用 HTTP 500，不区分"表不存在"与"连接失败"，管理员无法获得有效排障信息。

**Formal Specification:**
```
FUNCTION isBugCondition(input)
  INPUT: input of type { endpoint: string, dbState: DatabaseState }
  OUTPUT: boolean

  // 获取该端点依赖的表列表
  LET requiredTables = getRequiredTables(input.endpoint)

  // 检查是否有任一依赖表不存在
  FOR EACH table IN requiredTables DO
    IF NOT tableExists(table, input.dbState) THEN
      RETURN true
    END IF
  END FOR

  RETURN false
END FUNCTION

FUNCTION getRequiredTables(endpoint)
  // 配额系统端点（Admin 9 + User 5 = 14）
  IF endpoint IN [
    'admin/getPlans', 'admin/createPlan', 'admin/updatePlan', 'admin/deletePlan',
    'admin/generateRedeemCodes', 'admin/getRedeemCodes', 'admin/disableRedeemCode',
    'admin/getRedeemStats', 'admin/getUsageStats',
    'user/redeemCode', 'user/getQuotaInfo', 'user/getUsageHistory',
    'user/getRedeemHistory', 'user/checkUploadQuota'
  ] THEN
    RETURN ['plans', 'redeem_codes', 'subscriptions', 'usage_daily']
  END IF

  // 访问日志端点（Admin 3）
  IF endpoint IN [
    'admin/getAccessStats', 'admin/getAccessLogs', 'admin/cleanupAccessLogs'
  ] THEN
    RETURN ['api_access_logs']
  END IF

  // 分类端点（Admin 5 + User 6 = 11）
  IF endpoint IN [
    'admin/getCategories', 'admin/createCategory', 'admin/updateCategory',
    'admin/deleteCategory', 'admin/updateCategorySort',
    'user/getCategories', 'user/createCategory', 'user/updateCategory',
    'user/deleteCategory', 'user/toggleCategory', 'user/sortCategories'
  ] THEN
    RETURN ['categories']
  END IF
END FUNCTION
```

### Examples

- 管理员访问 `GET /api/admin/plans`，`plans` 表不存在 → 当前返回 HTTP 500 + `"获取套餐失败: SQLSTATE[42S02]: Base table or view not found: 1146 Table 'db.plans' doesn't exist"` → 泄露数据库名和表名
- 管理员访问 `GET /api/admin/access/stats`，`api_access_logs` 表不存在 → 当前 PHP Fatal Error（`getAccessStats()` 无 try/catch），返回空白响应或 PHP 错误页面
- 管理员访问 `GET /api/admin/categories`，`categories` 表不存在 → 当前 PHP Fatal Error（`getCategories()` 无 try/catch），返回空白响应
- 管理员执行 `POST /api/admin/categories/create`，`categories` 表不存在 → 当前 PHP Fatal Error（`createCategory()` 无 try/catch）
- 用户上传图片，`subscriptions` 表不存在 → `checkUploadQuota()` catch 后 `return true`，配额检查被绕过，用户可无限上传
- 用户访问 `GET /api/user/quota`，配额表不存在 → 当前返回 HTTP 500 + `"获取失败"`，无法区分表缺失与其他错误
- 数据库连接失败 → 所有端点返回的错误信息与表缺失时完全相同，管理员无法区分故障类型

## Expected Behavior

### Preservation Requirements

**Unchanged Behaviors:**
- 所有迁移已执行且数据库正常时，28 个端点的业务逻辑、响应格式、HTTP 状态码完全不变
- `checkUploadQuota()` 在表存在时的配额检查逻辑（存储空间限制、每日上传次数限制）不变
- 非管理员访问管理 API 时的 HTTP 401/403 鉴权拒绝行为不变
- 业务逻辑错误（如删除默认套餐、无效参数、slug 已存在等）的 HTTP 400/404/409 响应不变
- 数据库连接正常时的所有 CRUD 操作行为不变
- CSRF 验证失败时的 403 响应不变

**Scope:**
所有不涉及"表不存在"异常的请求路径完全不受影响。包括：
- 数据库正常时的所有 API 调用
- 非数据库相关的错误（参数校验、鉴权失败、CSRF 验证等）
- 其他非 42S02 类型的数据库错误（如唯一约束冲突 23000、死锁 40001 等）

## Hypothesized Root Cause

基于代码分析，问题根因有四类：

1. **缺失 try/catch 保护**：AdminApiController 中 8 个方法完全没有 try/catch
   - 访问日志：`getAccessStats()`（L3925）、`getAccessLogs()`（L3963）、`cleanupAccessLogs()`（L3997）
   - 分类管理：`getCategories()`（L4423）、`createCategory()`（L4434）、`updateCategory()`（L4468）、`deleteCategory()`（L4493）、`updateCategorySort()`（L4514）
   - PDOException 直接导致 PHP Fatal Error，返回空白响应

2. **错误响应泄露数据库信息**：AdminApiController 配额端点的 catch 块直接拼接 `$e->getMessage()`
   - 示例：`$this->json(['error' => '获取套餐失败: ' . $e->getMessage()], 500)` — `getPlans()` L4601
   - 示例：`$this->json(['error' => '创建失败: ' . $e->getMessage()], 500)` — `createPlan()` L4625
   - 示例：`$this->json(['error' => '生成失败: ' . $e->getMessage()], 500)` — `generateRedeemCodes()` L4691
   - PDO 异常消息包含 SQLSTATE 代码、数据库名、表名等敏感信息

3. **`checkUploadQuota()` 静默放行**：L92 的 catch 块中 `return true`（L136）导致配额检查被绕过
   - 应区分"表不存在"（可降级但需记录警告并标识原因）与"其他异常"（应阻止上传或安全降级）

4. **缺乏错误类型区分**：所有端点对数据库异常一律返回 HTTP 500
   - 不区分"表不存在"（SQLSTATE 42S02，可通过执行迁移修复）与"连接失败"（SQLSTATE HY000/2002/2006，基础设施问题）
   - 管理员无法从错误响应中获得有效排障信息

## Correctness Properties

Property 1: Fault Condition - 表缺失时返回 503 + 迁移提示

_For any_ API 请求，当端点依赖的数据库表不存在（PDOException SQLSTATE 42S02）时，修复后的端点 SHALL 返回 HTTP 503，管理员端点附带迁移名称提示（如"请执行 create_quota_system_tables 迁移"），用户端点附带"系统功能未初始化，请联系管理员"提示，且响应中不包含原始 PDO 异常信息（SQLSTATE 代码、数据库名、表名）。

**Validates: Requirements 2.1, 2.2, 2.3, 2.4, 2.6, 2.7, 2.8, 2.9, 2.11, 2.12**

Property 2: Preservation - 正常数据库状态下行为不变

_For any_ API 请求，当所有迁移已执行且数据库连接正常时，修复后的端点 SHALL 产生与修复前完全相同的响应（相同的 HTTP 状态码、响应体结构和业务数据），保持所有现有功能不变。

**Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7**

Property 3: Fault Condition - checkUploadQuota 表缺失时安全降级

_For any_ 上传请求，当配额系统表不存在时，`checkUploadQuota()` SHALL 记录警告日志并返回明确的降级标识数组（包含 `code` 字段标识跳过原因），而非静默 `return true`。

**Validates: Requirements 2.5**

Property 4: Fault Condition - 数据库连接失败与表缺失区分

_For any_ API 请求，当数据库连接失败时，修复后的端点 SHALL 返回 HTTP 503 + "数据库连接失败"提示，与表缺失错误的迁移提示明确区分。

**Validates: Requirements 2.10**

## Fix Implementation

### Changes Required

Assuming our root cause analysis is correct:

**File**: `app/Core/DatabaseErrorHandler.php`（新建）

**Class**: `DatabaseErrorHandler`

**Specific Changes**:
1. **创建 DatabaseErrorHandler 工具类**：
   - 常量 `TABLE_MIGRATION_MAP` — 表名到迁移名的映射数组
   - 静态方法 `isTableNotFound(\Throwable $e): bool` — 检测 SQLSTATE 42S02（同时检查 `$e->getCode()` 和异常消息中的 SQLSTATE 模式）
   - 静态方法 `isConnectionError(\Throwable $e): bool` — 检测连接失败（SQLSTATE HY000、2002、2006 等）
   - 静态方法 `extractTableName(\Throwable $e): ?string` — 从异常消息中提取表名（正则匹配 `Table '*.tablename'`）
   - 静态方法 `getMigrationHint(string $tableName): ?string` — 通过 TABLE_MIGRATION_MAP 查找迁移名
   - 静态方法 `handleException(\Throwable $e, string $context, bool $isAdmin): array` — 统一错误处理入口，返回 `['message' => string, 'statusCode' => int]`，内部调用 `Logger::error()` 记录完整异常

2. **表名到迁移名映射**：
   ```
   plans           → create_quota_system_tables
   redeem_codes    → create_quota_system_tables
   subscriptions   → create_quota_system_tables
   usage_daily     → create_quota_system_tables
   api_access_logs → create_access_logs_table
   categories      → create_categories_table
   ```

**File**: `app/Controllers/AdminApiController.php`

**Function**: 17 个端点方法

**Specific Changes**:
3. **为无 try/catch 的 8 个端点添加保护**：
   - 访问日志：`getAccessStats()`、`getAccessLogs()`、`cleanupAccessLogs()` — 包裹整个数据库操作部分
   - 分类管理：`getCategories()`、`createCategory()`、`updateCategory()`、`deleteCategory()`、`updateCategorySort()` — 包裹 `Category` 模型操作部分
   - catch 块统一调用 `DatabaseErrorHandler::handleException($e, $context, true)`

4. **替换现有 9 个配额端点的 catch 块**：
   - `getPlans()`、`createPlan()`、`updatePlan()`、`deletePlan()`、`generateRedeemCodes()`、`getRedeemCodes()`、`disableRedeemCode()`、`getRedeemStats()`、`getUsageStats()`
   - 将 `$this->json(['error' => '...失败: ' . $e->getMessage()], 500)` 替换为 `DatabaseErrorHandler::handleException()` 调用
   - 不再拼接 `$e->getMessage()` 到响应

**File**: `app/Controllers/UserApiController.php`

**Function**: 11 个端点方法

**Specific Changes**:
5. **替换用户端点的 catch 块**：
   - 配额端点：`redeemCode()`、`getQuotaInfo()`、`getUsageHistory()`、`getRedeemHistory()` — catch 块改用 `DatabaseErrorHandler::handleException($e, $context, false)`
   - 分类端点：`getCategories()`、`createCategory()`、`updateCategory()`、`deleteCategory()`、`toggleCategory()`、`sortCategories()` — catch 块改用 `DatabaseErrorHandler::handleException($e, $context, false)`
   - 传入 `isAdmin: false` 以返回用户友好提示而非迁移名称

6. **修复 `checkUploadQuota()` 静默放行**：
   - catch 块中使用 `DatabaseErrorHandler::isTableNotFound($e)` 区分异常类型
   - 表不存在时：`Logger::warning()` 记录 + 返回 `true`（降级放行）但附带日志标识
   - 其他异常时：`Logger::error()` 记录 + 返回 `true`（降级放行）但附带日志标识
   - 注：保持 `return true` 降级策略以避免因配额系统故障阻断核心上传功能，但通过日志区分原因

## Testing Strategy

### Validation Approach

测试策略分两阶段：先在未修复代码上验证 bug 存在（探索性测试），再验证修复后的正确性和行为保持。

### Exploratory Fault Condition Checking

**Goal**: 在未修复代码上复现 bug，确认根因分析。如果反驳了根因假设，需要重新分析。

**Test Plan**: 模拟数据库表缺失场景（构造 SQLSTATE 42S02 的 PDOException），调用受影响端点的错误处理逻辑，观察异常行为。在 UNFIXED 代码上运行以观察失败。

**Test Cases**:
1. **配额端点泄露测试**: 模拟 `getPlans()` 的 catch 块处理 PDOException，断言响应不包含 SQLSTATE 或表名（未修复代码会失败 — 因为直接拼接 `$e->getMessage()`）
2. **访问日志 Fatal Error 测试**: 调用 `getAccessStats()` 相关逻辑，断言有 try/catch 保护且返回 HTTP 503（未修复代码会失败 — 因为无 try/catch）
3. **管理员分类 Fatal Error 测试**: 调用 `getCategories()` 相关逻辑，断言有 try/catch 保护且返回 HTTP 503（未修复代码会失败 — 因为无 try/catch）
4. **checkUploadQuota 绕过测试**: 表缺失时调用 `checkUploadQuota()`，断言不返回裸 `true`（未修复代码会失败 — 因为 catch 中 `return true`）

**Expected Counterexamples**:
- 配额端点响应中包含 `SQLSTATE[42S02]` 和数据库表名
- 访问日志端点产生未捕获的 PDOException（Fatal Error）
- 管理员分类端点产生未捕获的 PDOException（Fatal Error）
- `checkUploadQuota()` 在表缺失时返回裸 `true`

### Fix Checking

**Goal**: 验证表缺失时所有端点返回正确的 503 响应和迁移提示。

**Pseudocode:**
```
FOR ALL endpoint WHERE isBugCondition(endpoint) DO
  response := callEndpoint_fixed(endpoint)
  ASSERT response.statusCode = 503
  IF endpoint.isAdmin THEN
    ASSERT response.body CONTAINS migrationName
  ELSE
    ASSERT response.body CONTAINS '系统功能未初始化'
  END IF
  ASSERT response.body NOT CONTAINS 'SQLSTATE'
  ASSERT response.body NOT CONTAINS rawTableName
END FOR
```

### Preservation Checking

**Goal**: 验证数据库正常时所有端点行为不变。

**Pseudocode:**
```
FOR ALL endpoint WHERE NOT isBugCondition(endpoint) DO
  ASSERT callEndpoint_original(endpoint) = callEndpoint_fixed(endpoint)
END FOR
```

**Testing Approach**: 属性测试推荐用于保持性检查，因为它能自动生成大量测试用例覆盖正常数据库状态下的各种输入组合，捕获手动单元测试可能遗漏的边界情况。

**Test Plan**: 先在未修复代码上观察正常数据库状态下的端点行为，再编写测试确保修复后行为一致。

**Test Cases**:
1. **配额端点正常响应保持**: 验证表存在时 `getPlans()` 等端点返回 HTTP 200 + 正确业务数据结构
2. **访问日志端点正常响应保持**: 验证表存在时 `getAccessStats()` 等端点返回正确统计数据
3. **分类端点正常响应保持**: 验证表存在时分类 CRUD 操作正常工作
4. **checkUploadQuota 正常逻辑保持**: 验证表存在时配额检查逻辑（存储空间、每日上传次数）不变
5. **鉴权行为保持**: 验证非管理员访问管理 API 仍返回 401/403
6. **业务错误保持**: 验证无效参数等业务错误仍返回 400/404/409

### Unit Tests

- 测试 `DatabaseErrorHandler::isTableNotFound()` 对各种 PDOException 的识别准确性（42S02 返回 true，其他 SQLSTATE 返回 false）
- 测试 `DatabaseErrorHandler::isConnectionError()` 对连接失败异常的识别（HY000、2002、2006 返回 true）
- 测试 `DatabaseErrorHandler::extractTableName()` 从异常消息中正确提取表名
- 测试 `DatabaseErrorHandler::getMigrationHint()` 的表名到迁移名映射正确性（6 个已知表 + 未知表返回 null）
- 测试 `DatabaseErrorHandler::handleException()` 对管理员/用户的不同响应格式
- 测试 `checkUploadQuota()` 在表缺失时的降级行为和日志记录

### Property-Based Tests

- 生成随机 SQLSTATE 代码，验证 `isTableNotFound()` 仅对 42S02 返回 true
- 生成随机表名，验证 `getMigrationHint()` 对已知表返回正确迁移名，对未知表返回 null
- 生成随机数据库异常，验证 `handleException()` 的响应永远不包含 SQLSTATE 代码或原始表名

### Integration Tests

- 端到端测试：模拟表缺失 → 调用 API → 验证 503 响应 + 迁移提示
- 端到端测试：正常数据库 → 调用 API → 验证 200 响应 + 业务数据
- 端到端测试：模拟连接失败 → 调用 API → 验证 503 响应 + 连接失败提示
