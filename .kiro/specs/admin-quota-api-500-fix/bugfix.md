# Bugfix Requirements Document

## Introduction

多个 API 端点在依赖的数据库表未通过迁移创建时，返回 HTTP 500 或直接抛出未捕获异常导致崩溃。问题涉及三组迁移创建的表，影响 `AdminApiController` 和 `UserApiController` 中共计 28 个端点。

受影响的迁移及对应表：

1. **`create_quota_system_tables`** — 创建 `plans`、`redeem_codes`、`subscriptions`、`usage_daily` 四张表
   - AdminApiController: 9 个端点（getPlans, createPlan, updatePlan, deletePlan, generateRedeemCodes, getRedeemCodes, disableRedeemCode, getRedeemStats, getUsageStats）
   - UserApiController: 5 个方法（redeemCode, getQuotaInfo, getUsageHistory, getRedeemHistory, checkUploadQuota）

2. **`create_access_logs_table`** — 创建 `api_access_logs` 表
   - AdminApiController: 3 个端点（getAccessStats, getAccessLogs, cleanupAccessLogs）— **完全没有 try/catch，异常直接导致 PHP Fatal Error**

3. **`create_categories_table`** — 创建 `categories` 表
   - AdminApiController: 5 个端点（getCategories, createCategory, updateCategory, deleteCategory, updateCategorySort）— **部分没有 try/catch**
   - UserApiController: 6 个端点（getCategories, createCategory, updateCategory, deleteCategory, toggleCategory, sortCategories）

共性问题：
- 有 try/catch 的端点仅返回通用 500 错误，不区分"表不存在"与"连接失败"等不同数据库错误
- 部分端点完全没有 try/catch 保护，PDO 异常直接导致 PHP Fatal Error 和空白响应
- 所有端点都没有提供可操作的修复指引（如提示执行迁移）

## Bug Analysis

### Current Behavior (Defect)

**配额系统表缺失（plans, redeem_codes, subscriptions, usage_daily）：**

1.1 WHEN `create_quota_system_tables` 迁移未执行且管理员访问配额管理页面 THEN `GET /api/admin/plans`、`GET /api/admin/redeem/list`、`GET /api/admin/redeem/stats`、`GET /api/admin/usage/stats` 四个端点均返回 HTTP 500，错误信息为通用的 "SQLSTATE[42S02]..." 格式，前端配额页面完全不可用

1.2 WHEN `create_quota_system_tables` 迁移未执行且管理员执行套餐增删改操作 THEN `POST /api/admin/plans/create`、`POST /api/admin/plans/update`、`POST /api/admin/plans/delete` 返回 HTTP 500，错误信息包含原始 SQL 异常堆栈，泄露数据库结构信息

1.3 WHEN `create_quota_system_tables` 迁移未执行且管理员执行卡密操作 THEN `POST /api/admin/redeem/generate`、`POST /api/admin/redeem/disable` 返回 HTTP 500，错误信息包含原始 SQL 异常

1.4 WHEN `create_quota_system_tables` 迁移未执行且普通用户访问配额相关功能 THEN `GET /api/user/quota`、`GET /api/user/usage-history`、`GET /api/user/redeem-history`、`POST /api/user/redeem` 返回 HTTP 500，用户配额面板和兑换功能完全不可用

1.5 WHEN `create_quota_system_tables` 迁移未执行且普通用户上传图片 THEN `checkUploadQuota()` 内部异常被静默吞掉（catch 后 return true），配额检查被绕过，用户可无限上传

**访问日志表缺失（api_access_logs）：**

1.6 WHEN `create_access_logs_table` 迁移未执行且管理员访问访问统计页面 THEN `GET /api/admin/access/stats` 和 `GET /api/admin/access/logs` 因完全没有 try/catch 保护，PDO 异常直接导致 PHP Fatal Error，返回空白响应或 PHP 错误页面（取决于 display_errors 配置）

1.7 WHEN `create_access_logs_table` 迁移未执行且管理员执行日志清理 THEN `POST /api/admin/access/cleanup` 因没有 try/catch 保护，PDO 异常直接导致 PHP Fatal Error

**分类表缺失（categories）：**

1.8 WHEN `create_categories_table` 迁移未执行且管理员访问分类管理 THEN `GET /api/admin/categories` 因没有 try/catch 保护，PDO 异常直接导致 PHP Fatal Error，返回空白响应

1.9 WHEN `create_categories_table` 迁移未执行且管理员执行分类增删改操作 THEN `POST /api/admin/categories/create`、`POST /api/admin/categories/update`、`POST /api/admin/categories/delete`、`POST /api/admin/categories/sort` 因没有 try/catch 保护，PDO 异常直接导致 PHP Fatal Error

1.10 WHEN `create_categories_table` 迁移未执行且普通用户访问分类功能 THEN UserApiController 中的分类相关端点返回 HTTP 500，错误信息为通用的"获取分类列表失败"等，无法区分表缺失与其他错误

**通用问题：**

1.11 WHEN 数据库连接失败（如 MySQL 服务未启动）且用户访问任何依赖数据库的 API 端点 THEN 所有端点返回的错误信息与表缺失时完全相同，管理员无法区分是表缺失、连接失败还是其他数据库错误，无法获得有效的排障信息

1.12 WHEN 任一端点因数据库异常返回 500 错误 THEN 错误信息中包含原始 PDO 异常消息（含 SQLSTATE 代码、表名等），向客户端泄露数据库结构信息

### Expected Behavior (Correct)

**配额系统表缺失：**

2.1 WHEN `create_quota_system_tables` 迁移未执行且管理员访问配额管理页面 THEN 四个查询端点 SHALL 返回 HTTP 503 并附带明确提示"配额系统表未创建，请前往系统设置执行 create_quota_system_tables 迁移"，而非通用 500 错误

2.2 WHEN `create_quota_system_tables` 迁移未执行且管理员执行套餐增删改操作 THEN 相关端点 SHALL 返回 HTTP 503 并附带明确的迁移提示，不泄露原始 SQL 异常信息

2.3 WHEN `create_quota_system_tables` 迁移未执行且管理员执行卡密操作 THEN 相关端点 SHALL 返回 HTTP 503 并附带明确的迁移提示，不泄露原始 SQL 异常信息

2.4 WHEN `create_quota_system_tables` 迁移未执行且普通用户访问配额相关功能 THEN 相关端点 SHALL 返回 HTTP 503 并附带用户友好的提示"系统功能未初始化，请联系管理员"，而非通用 500 错误

2.5 WHEN `create_quota_system_tables` 迁移未执行且普通用户上传图片 THEN `checkUploadQuota()` SHALL 记录警告日志并返回明确的配额检查跳过原因，而非静默吞掉异常

**访问日志表缺失：**

2.6 WHEN `create_access_logs_table` 迁移未执行且管理员访问访问统计页面 THEN `getAccessStats` 和 `getAccessLogs` SHALL 有 try/catch 保护，返回 HTTP 503 并附带明确提示"访问日志表未创建，请执行 create_access_logs_table 迁移"

2.7 WHEN `create_access_logs_table` 迁移未执行且管理员执行日志清理 THEN `cleanupAccessLogs` SHALL 有 try/catch 保护，返回 HTTP 503 并附带明确的迁移提示

**分类表缺失：**

2.8 WHEN `create_categories_table` 迁移未执行且管理员访问分类管理 THEN AdminApiController 中的分类端点 SHALL 有 try/catch 保护，返回 HTTP 503 并附带明确提示"分类表未创建，请执行 create_categories_table 迁移"

2.9 WHEN `create_categories_table` 迁移未执行且普通用户访问分类功能 THEN UserApiController 中的分类端点 SHALL 返回 HTTP 503 并附带用户友好的提示"系统功能未初始化，请联系管理员"

**通用要求：**

2.10 WHEN 数据库连接失败且用户访问任何 API 端点 THEN 端点 SHALL 返回 HTTP 503 并附带"数据库连接失败"提示，与表缺失错误明确区分

2.11 WHEN 任一端点因数据库异常返回错误 THEN 错误响应 SHALL 不包含原始 PDO 异常消息、SQLSTATE 代码或表名等数据库结构信息，仅在服务端日志中记录完整异常

2.12 WHEN 任一端点检测到表不存在错误（SQLSTATE 42S02）THEN 端点 SHALL 通过解析 PDO 异常的 SQLSTATE 代码识别"表不存在"场景，返回对应的迁移名称提示

### Unchanged Behavior (Regression Prevention)

3.1 WHEN 所有迁移已执行且数据库正常连接 THEN AdminApiController 中的配额管理端点（getPlans, createPlan, updatePlan, deletePlan, generateRedeemCodes, getRedeemCodes, disableRedeemCode, getRedeemStats, getUsageStats）SHALL CONTINUE TO 返回正确的业务数据和 HTTP 200 响应

3.2 WHEN 所有迁移已执行且数据库正常连接 THEN UserApiController 中的配额端点（getQuotaInfo, getUsageHistory, getRedeemHistory, redeemCode）SHALL CONTINUE TO 返回正确的用户配额和用量数据

3.3 WHEN 所有迁移已执行且数据库正常连接 THEN AdminApiController 中的访问日志端点（getAccessStats, getAccessLogs, cleanupAccessLogs）SHALL CONTINUE TO 返回正确的访问统计和日志数据

3.4 WHEN 所有迁移已执行且数据库正常连接 THEN AdminApiController 和 UserApiController 中的分类端点 SHALL CONTINUE TO 返回正确的分类数据并支持增删改查排序操作

3.5 WHEN 所有迁移已执行且用户上传图片 THEN `checkUploadQuota()` SHALL CONTINUE TO 正确检查存储空间和每日上传次数限制

3.6 WHEN 非管理员用户尝试访问管理 API THEN 系统 SHALL CONTINUE TO 返回 HTTP 401 或 403 拒绝访问

3.7 WHEN 业务逻辑错误发生（如删除默认套餐、无效参数等）THEN 端点 SHALL CONTINUE TO 返回对应的 HTTP 400/404 错误和业务错误信息
