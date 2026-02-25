# Implementation Plan

- [x] 1. Write bug condition exploration test
  - **Property 1: Fault Condition** - 表缺失时端点返回 500/Fatal Error 且泄露数据库信息
  - **CRITICAL**: This test MUST FAIL on unfixed code - failure confirms the bug exists
  - **DO NOT attempt to fix the test or the code when it fails**
  - **NOTE**: This test encodes the expected behavior - it will validate the fix when it passes after implementation
  - **GOAL**: Surface counterexamples that demonstrate the bug exists across all three table groups
  - **Scoped PBT Approach**: Scope the property to concrete failing cases for each table group:
    - 配额表缺失: 模拟 `PDOException` SQLSTATE 42S02，调用 `getPlans()` 等端点的 catch 逻辑，断言返回 HTTP 503 + 迁移提示 + 不泄露 SQLSTATE/表名
    - 访问日志表缺失: 调用 `getAccessStats()`/`getAccessLogs()`/`cleanupAccessLogs()`，断言不产生 Fatal Error 且返回 HTTP 503
    - 分类表缺失: 调用 `getCategories()` 等管理员分类端点，断言不产生 Fatal Error 且返回 HTTP 503
    - `checkUploadQuota()` 表缺失: 断言记录了 warning 日志且不是裸 `return true`（无日志记录）
  - Test assertions should match Expected Behavior Properties from design:
    - `response.status === 503`
    - Admin endpoints: response contains migration name hint (e.g., "create_quota_system_tables")
    - User endpoints: response contains "系统功能未初始化，请联系管理员"
    - Response does NOT contain `SQLSTATE` or raw table names
    - `checkUploadQuota()`: returns `true` but with `Logger::warning()` call for table-not-found
  - Run test on UNFIXED code
  - **EXPECTED OUTCOME**: Test FAILS (this is correct - it proves the bug exists)
  - Document counterexamples found:
    - 配额端点响应包含 `SQLSTATE[42S02]` 和数据库表名
    - 访问日志端点产生未捕获 PDOException (Fatal Error)
    - 管理员分类端点产生未捕获 PDOException (Fatal Error)
    - `checkUploadQuota()` 在表缺失时静默 `return true` 无任何日志
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.10, 1.12_

- [x] 2. Write preservation property tests (BEFORE implementing fix)
  - **Property 2: Preservation** - 正常数据库状态下端点行为不变
  - **IMPORTANT**: Follow observation-first methodology
  - Observe behavior on UNFIXED code for non-buggy inputs (all tables exist, DB connection normal):
    - Observe: `getPlans()` 返回 HTTP 200 + 套餐列表数据
    - Observe: `getAccessStats()` 返回 HTTP 200 + 访问统计数据
    - Observe: `getCategories()` 返回 HTTP 200 + 分类列表数据
    - Observe: `checkUploadQuota()` 在表存在时正确检查配额并返回布尔值
    - Observe: 业务逻辑错误（如无效参数）仍返回 HTTP 400/404
  - Write property-based tests capturing observed behavior patterns from Preservation Requirements:
    - For all endpoints with tables present: response status === 200 and response body matches expected business data structure
    - For `checkUploadQuota()` with tables present: returns boolean based on actual quota check logic
    - For auth failures: response status === 401 or 403 (unchanged)
    - For business errors: response status === 400 or 404 with business error message (unchanged)
  - Verify tests PASS on UNFIXED code
  - **EXPECTED OUTCOME**: Tests PASS (this confirms baseline behavior to preserve)
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7_

- [ ] 3. Fix: 创建 DatabaseErrorHandler 并修复 28 个端点的数据库异常处理

  - [-] 3.1 Create `app/Core/DatabaseErrorHandler.php` utility class
    - 创建 `DatabaseErrorHandler` 类，包含以下静态方法和常量：
    - `TABLE_MIGRATION_MAP` 常量: plans/redeem_codes/subscriptions/usage_daily → create_quota_system_tables, api_access_logs → create_access_logs_table, categories → create_categories_table
    - `isTableNotFound(\Throwable $e): bool` — 检测 SQLSTATE 42S02（同时检查 `$e->getCode()` 和异常消息中的 SQLSTATE 模式）
    - `isConnectionError(\Throwable $e): bool` — 检测连接失败（SQLSTATE HY000, 2002, 2006 等）
    - `extractTableName(\Throwable $e): ?string` — 从异常消息中提取表名（正则匹配 `Table '*.tablename'`）
    - `getMigrationHint(string $tableName): ?string` — 通过 TABLE_MIGRATION_MAP 查找迁移名
    - `handleException(\Throwable $e, string $context, bool $isAdmin = true): array` — 统一错误处理入口，返回 `['message' => string, 'statusCode' => int]`
      - 表不存在 + isAdmin=true: 返回 503 + "{context}失败，{table}表未创建，请前往系统设置执行 {migration_name} 迁移"
      - 表不存在 + isAdmin=false: 返回 503 + "系统功能未初始化，请联系管理员"
      - 连接失败: 返回 503 + "数据库连接失败，请检查数据库服务"
      - 其他异常: 返回 500 + "{context}失败"（不泄露数据库结构）
    - 所有方法内部通过 `Logger::error()` 记录完整异常到服务端日志
    - _Bug_Condition: isBugCondition(input) where PDOException.SQLSTATE = 42S02_
    - _Expected_Behavior: handleException returns {statusCode: 503, message: migration_hint} for table-not-found_
    - _Preservation: Non-42S02 exceptions and normal DB operations unaffected_
    - _Requirements: 2.10, 2.11, 2.12_

  - [~] 3.2 Fix AdminApiController.php - Add try/catch to 8 unprotected methods
    - 为以下 8 个完全没有 try/catch 的方法添加 try/catch + DatabaseErrorHandler:
      - 访问日志: `getAccessStats()`, `getAccessLogs()`, `cleanupAccessLogs()` (3 个)
      - 管理员分类: `getCategories()`, `createCategory()`, `updateCategory()`, `deleteCategory()`, `updateCategorySort()` (5 个)
    - catch 块统一调用 `DatabaseErrorHandler::handleException($e, $context, true)` 获取安全的错误响应
    - 返回 `$this->json(['error' => $result['message']], $result['statusCode'])`
    - _Bug_Condition: These 8 methods have NO try/catch, PDOException causes PHP Fatal Error_
    - _Expected_Behavior: Return HTTP 503 + migration hint for table-not-found, HTTP 503 + connection error for connection failure_
    - _Preservation: Normal DB operations return same 200 responses as before_
    - _Requirements: 2.6, 2.7, 2.8, 2.9_

  - [~] 3.3 Fix AdminApiController.php - Replace catch blocks in 9 quota endpoints
    - 替换以下 9 个配额端点的 catch 块，改用 DatabaseErrorHandler:
      - `getPlans()`, `createPlan()`, `updatePlan()`, `deletePlan()`
      - `generateRedeemCodes()`, `getRedeemCodes()`, `disableRedeemCode()`
      - `getRedeemStats()`, `getUsageStats()`
    - 将 `catch (\Exception $e) { $this->json(['error' => '...失败: ' . $e->getMessage()], 500) }` 替换为:
      ```php
      catch (\Throwable $e) {
          $result = DatabaseErrorHandler::handleException($e, $context, true);
          return $this->json(['error' => $result['message']], $result['statusCode']);
      }
      ```
    - 不再将 `$e->getMessage()` 拼接到响应中，消除数据库信息泄露
    - _Bug_Condition: Existing catch blocks leak SQLSTATE codes and table names via $e->getMessage()_
    - _Expected_Behavior: Return HTTP 503 + migration hint for 42S02, generic error for others, no DB info leakage_
    - _Preservation: Business logic errors (400/404) still handled by existing business logic checks before DB operations_
    - _Requirements: 2.1, 2.2, 2.3, 2.11_

  - [~] 3.4 Fix UserApiController.php - Replace catch blocks in 10 quota and category endpoints
    - 替换以下用户端点的 catch 块，改用 DatabaseErrorHandler (isAdmin: false):
      - 配额端点: `redeemCode()`, `getQuotaInfo()`, `getUsageHistory()`, `getRedeemHistory()` (4 个)
      - 分类端点: `getCategories()`, `createCategory()`, `updateCategory()`, `deleteCategory()`, `toggleCategory()`, `sortCategories()` (6 个)
    - catch 块调用 `DatabaseErrorHandler::handleException($e, $context, false)` 返回用户友好提示
    - 返回 `$this->json(['error' => $result['message']], $result['statusCode'])`
    - _Bug_Condition: User endpoints return generic 500 with no distinction between table-missing and other errors_
    - _Expected_Behavior: Return HTTP 503 + "系统功能未初始化，请联系管理员" for table-not-found_
    - _Preservation: Normal user operations return same responses as before_
    - _Requirements: 2.4, 2.9, 2.11_

  - [~] 3.5 Fix UserApiController.php - Fix checkUploadQuota() silent exception swallowing
    - 修改 `checkUploadQuota()` 的 catch 块:
      - 使用 `DatabaseErrorHandler::isTableNotFound($e)` 区分异常类型
      - 表不存在 (42S02): `Logger::warning('配额系统表未创建，配额检查已跳过: ' . $e->getMessage())` + `return true`（降级放行，保持核心上传功能不中断）
      - 连接失败: `Logger::error('数据库连接失败，配额检查已跳过: ' . $e->getMessage())` + `return true`（降级放行）
      - 其他异常: `Logger::error('配额检查异常: ' . $e->getMessage())` + `return true`（降级放行）
    - 保持 `return true` 降级策略以避免因配额系统故障阻断核心上传功能
    - 关键改进：从无日志的静默放行 → 有明确日志记录的降级放行，管理员可通过日志发现问题
    - _Bug_Condition: catch block does `return true` silently with no logging, bypassing quota check invisibly_
    - _Expected_Behavior: Still return true (graceful degradation) but with Logger::warning/error recording the reason_
    - _Preservation: When tables exist, checkUploadQuota() returns same boolean result based on actual quota logic_
    - _Requirements: 2.5_

  - [~] 3.6 Verify bug condition exploration test now passes
    - **Property 1: Expected Behavior** - 表缺失时端点返回 503 + 迁移提示
    - **IMPORTANT**: Re-run the SAME test from task 1 - do NOT write a new test
    - The test from task 1 encodes the expected behavior
    - When this test passes, it confirms the expected behavior is satisfied:
      - All endpoints return HTTP 503 for table-not-found
      - Admin endpoints include migration name in response
      - User endpoints include "系统功能未初始化，请联系管理员"
      - No SQLSTATE codes or table names leaked in responses
      - `checkUploadQuota()` logs warning instead of silent bypass
    - Run bug condition exploration test from step 1
    - **EXPECTED OUTCOME**: Test PASSES (confirms bug is fixed)
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9, 2.10, 2.11, 2.12_

  - [~] 3.7 Verify preservation tests still pass
    - **Property 2: Preservation** - 正常数据库状态下端点行为不变
    - **IMPORTANT**: Re-run the SAME tests from task 2 - do NOT write new tests
    - Run preservation property tests from step 2
    - **EXPECTED OUTCOME**: Tests PASS (confirms no regressions)
    - Confirm all tests still pass after fix (no regressions)

- [~] 4. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.
  - Run full test suite to confirm no regressions across the codebase.
