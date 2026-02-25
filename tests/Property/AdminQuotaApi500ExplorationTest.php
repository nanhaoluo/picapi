<?php
// Bugfix: admin-quota-api-500-fix, Property 1: Fault Condition
// 表缺失时端点返回 500/Fatal Error 且泄露数据库信息

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 1: Fault Condition - 表缺失时端点返回 500/Fatal Error 且泄露数据库信息
 *
 * **Validates: Requirements 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.10, 1.12**
 *
 * 此测试在未修复代码上运行时预期失败，证明 bug 存在。
 * 修复后运行时预期通过，验证修复正确性。
 *
 * 测试策略：
 * - 通过反射和代码分析验证端点的异常处理行为
 * - 模拟 PDOException SQLSTATE 42S02 验证 catch 块行为
 * - 不依赖真实数据库连接或 HTTP 环境
 */
class AdminQuotaApi500ExplorationTest extends TestCase
{
	use TestTrait;

	// 配额端点 — 有 try/catch 但泄露 $e->getMessage()
	private const ADMIN_QUOTA_ENDPOINTS = [
		'getPlans',
		'createPlan',
		'updatePlan',
		'deletePlan',
		'generateRedeemCodes',
		'getRedeemCodes',
		'disableRedeemCode',
		'getRedeemStats',
		'getUsageStats',
	];

	// 访问日志端点 — 完全没有 try/catch
	private const ADMIN_ACCESS_LOG_ENDPOINTS = [
		'getAccessStats',
		'getAccessLogs',
		'cleanupAccessLogs',
	];

	// 管理员分类端点 — 完全没有 try/catch
	private const ADMIN_CATEGORY_ENDPOINTS = [
		'getCategories',
		'createCategory',
		'updateCategory',
		'deleteCategory',
		'updateCategorySort',
	];

	// 表名到迁移名的映射
	private const TABLE_MIGRATION_MAP = [
		'plans' => 'create_quota_system_tables',
		'redeem_codes' => 'create_quota_system_tables',
		'subscriptions' => 'create_quota_system_tables',
		'usage_daily' => 'create_quota_system_tables',
		'api_access_logs' => 'create_access_logs_table',
		'categories' => 'create_categories_table',
	];

	/**
	 * 创建模拟 SQLSTATE 42S02 的 PDOException
	 */
	private function createTableNotFoundPDOException(string $tableName): \PDOException
	{
		$message = "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'imgdb.{$tableName}' doesn't exist";
		$exception = new \PDOException($message, 0);
		// PDOException 的 code 是字符串类型的 SQLSTATE
		$ref = new \ReflectionProperty(\Exception::class, 'code');
		$ref->setAccessible(true);
		$ref->setValue($exception, '42S02');
		return $exception;
	}

	/**
	 * 读取方法源代码
	 */
	private function getMethodSource(string $className, string $methodName): string
	{
		$ref = new \ReflectionMethod($className, $methodName);
		$file = $ref->getFileName();
		if ($file === false) {
			return '';
		}
		$startLine = $ref->getStartLine();
		$endLine = $ref->getEndLine();
		if ($startLine === false || $endLine === false) {
			return '';
		}

		$lines = file($file);
		if ($lines === false) {
			return '';
		}

		return implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
	}

	/**
	 * 模拟 AdminApiController 配额端点的 catch 块行为
	 *
	 * 当前代码模式: catch (\Throwable $e) { $this->json(['error' => '...失败: ' . $e->getMessage()], 500) }
	 * 修复后应使用 DatabaseErrorHandler::handleException() 返回安全响应
	 *
	 * @return array{statusCode: int, body: array<string, mixed>}
	 */
	private function simulateAdminQuotaCatchBlock(string $endpoint, \Throwable $exception): array
	{
		$source = $this->getMethodSource(\App\Controllers\AdminApiController::class, $endpoint);

		// 检查是否使用了 DatabaseErrorHandler（修复后的代码）
		if (strpos($source, 'DatabaseErrorHandler') !== false) {
			$result = \App\Core\DatabaseErrorHandler::handleException($exception, $endpoint, true);
			return [
				'statusCode' => $result['statusCode'],
				'body' => ['error' => $result['message']],
			];
		}

		// 未修复代码：模拟当前 catch 块行为
		// 当前模式: $this->json(['error' => '...失败: ' . $e->getMessage()], 500)
		return [
			'statusCode' => 500,
			'body' => ['error' => $endpoint . '失败: ' . $exception->getMessage()],
		];
	}

	/**
	 * 检查方法是否有 try/catch 保护
	 */
	private function methodHasTryCatch(string $className, string $methodName): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		// 检查是否包含 try { 和 catch 关键字
		return preg_match('/\btry\s*\{/', $source) === 1
			&& preg_match('/\bcatch\s*\(/', $source) === 1;
	}

	/**
	 * 检查方法是否使用了 DatabaseErrorHandler
	 */
	private function methodUsesDatabaseErrorHandler(string $className, string $methodName): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		return strpos($source, 'DatabaseErrorHandler') !== false;
	}

	// ========================================================================
	// Test Group 1: 配额表缺失 — 端点泄露 SQLSTATE/表名
	// ========================================================================

	/**
	 * Property: 配额端点在表缺失时不应泄露 SQLSTATE 代码或数据库表名
	 *
	 * 对于任意配额端点和任意配额系统表名，当 PDOException SQLSTATE 42S02 发生时：
	 * - 响应状态码应为 503（非 500）
	 * - 管理员端点响应应包含迁移名称提示
	 * - 响应不应包含 SQLSTATE 代码
	 * - 响应不应包含原始数据库表名
	 *
	 * **Validates: Requirements 1.1, 1.2, 1.3, 1.12**
	 */
	public function testAdminQuotaEndpointsDoNotLeakDatabaseInfo(): void
	{
		$quotaTables = ['plans', 'redeem_codes', 'subscriptions', 'usage_daily'];

		$this->limitTo(50)
			->forAll(
				Generators::elements(...self::ADMIN_QUOTA_ENDPOINTS),
				Generators::elements(...$quotaTables)
			)
			->then(function (string $endpoint, string $tableName): void {
				$exception = $this->createTableNotFoundPDOException($tableName);
				$response = $this->simulateAdminQuotaCatchBlock($endpoint, $exception);

				// 断言: 状态码应为 503
				$this->assertSame(
					503,
					$response['statusCode'],
					"端点 {$endpoint} 在 {$tableName} 表缺失时应返回 HTTP 503，实际返回 {$response['statusCode']}"
				);

				$responseText = json_encode($response['body'], JSON_UNESCAPED_UNICODE);
				if ($responseText === false) {
					$responseText = '';
				}

				// 断言: 响应应包含迁移名称提示
				$expectedMigration = self::TABLE_MIGRATION_MAP[$tableName] ?? '';
				$this->assertStringContainsString(
					$expectedMigration,
					$responseText,
					"端点 {$endpoint} 在 {$tableName} 表缺失时应包含迁移提示 '{$expectedMigration}'"
				);

				// 断言: 响应不应包含 SQLSTATE 代码
				$this->assertStringNotContainsString(
					'SQLSTATE',
					$responseText,
					"端点 {$endpoint} 响应泄露了 SQLSTATE 代码"
				);

				// 断言: 响应不应包含原始数据库表名
				$this->assertStringNotContainsString(
					"imgdb.{$tableName}",
					$responseText,
					"端点 {$endpoint} 响应泄露了数据库表名 imgdb.{$tableName}"
				);
			});
	}

	// ========================================================================
	// Test Group 2: 访问日志表缺失 — 无 try/catch 导致 Fatal Error
	// ========================================================================

	/**
	 * Property: 访问日志端点应有 try/catch 保护，表缺失时返回 HTTP 503
	 *
	 * 对于任意访问日志端点：
	 * - 方法应有 try/catch 保护（当前没有）
	 * - 表缺失时应返回 HTTP 503 + 迁移提示
	 * - 不应产生 Fatal Error
	 *
	 * **Validates: Requirements 1.6, 1.7**
	 */
	public function testAccessLogEndpointsHaveTryCatchProtection(): void
	{
		$this->limitTo(20)
			->forAll(
				Generators::elements(...self::ADMIN_ACCESS_LOG_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				// 断言: 方法应有 try/catch 保护
				$hasTryCatch = $this->methodHasTryCatch(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);

				$this->assertTrue(
					$hasTryCatch,
					"AdminApiController::{$endpoint}() 没有 try/catch 保护，PDOException 将导致 PHP Fatal Error"
				);

				// 断言: 应使用 DatabaseErrorHandler 进行安全错误处理
				$usesHandler = $this->methodUsesDatabaseErrorHandler(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);

				$this->assertTrue(
					$usesHandler,
					"AdminApiController::{$endpoint}() 应使用 DatabaseErrorHandler 处理数据库异常"
				);
			});
	}

	// ========================================================================
	// Test Group 3: 分类表缺失 — 无 try/catch 导致 Fatal Error
	// ========================================================================

	/**
	 * Property: 管理员分类端点应有 try/catch 保护，表缺失时返回 HTTP 503
	 *
	 * 对于任意管理员分类端点：
	 * - 方法应有 try/catch 保护（当前没有）
	 * - 表缺失时应返回 HTTP 503 + 迁移提示
	 * - 不应产生 Fatal Error
	 *
	 * **Validates: Requirements 1.8, 1.9**
	 */
	public function testAdminCategoryEndpointsHaveTryCatchProtection(): void
	{
		$this->limitTo(20)
			->forAll(
				Generators::elements(...self::ADMIN_CATEGORY_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				// 断言: 方法应有 try/catch 保护
				$hasTryCatch = $this->methodHasTryCatch(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);

				$this->assertTrue(
					$hasTryCatch,
					"AdminApiController::{$endpoint}() 没有 try/catch 保护，PDOException 将导致 PHP Fatal Error"
				);

				// 断言: 应使用 DatabaseErrorHandler 进行安全错误处理
				$usesHandler = $this->methodUsesDatabaseErrorHandler(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);

				$this->assertTrue(
					$usesHandler,
					"AdminApiController::{$endpoint}() 应使用 DatabaseErrorHandler 处理数据库异常"
				);
			});
	}

	// ========================================================================
	// Test Group 4: checkUploadQuota 表缺失 — 静默 return true 无日志
	// ========================================================================

	/**
	 * Property: checkUploadQuota() 在表缺失时应记录 warning 日志，不应裸 return true
	 *
	 * 当前代码在 catch 块中直接 return true，没有区分异常类型，
	 * 也没有记录 warning 级别日志标识配额检查被跳过的原因。
	 *
	 * 修复后应：
	 * - 使用 DatabaseErrorHandler::isTableNotFound() 区分异常类型
	 * - 表不存在时记录 Logger::warning() 而非仅 Logger::error()
	 * - 返回 true（降级放行）但有明确的日志标识
	 *
	 * **Validates: Requirements 1.5**
	 */
	public function testCheckUploadQuotaLogsWarningOnTableNotFound(): void
	{
		$source = $this->getMethodSource(
			\App\Controllers\UserApiController::class,
			'checkUploadQuota'
		);

		// 断言: catch 块应使用 DatabaseErrorHandler 区分异常类型
		$usesHandler = strpos($source, 'DatabaseErrorHandler') !== false
			|| strpos($source, 'isTableNotFound') !== false;

		$this->assertTrue(
			$usesHandler,
			'checkUploadQuota() 的 catch 块应使用 DatabaseErrorHandler::isTableNotFound() 区分异常类型，'
			. '当前代码在 catch 中直接 return true 且仅记录 error 日志，无法区分表缺失与其他异常'
		);

		// 断言: catch 块应包含 Logger::warning 调用（表缺失时的降级日志）
		$hasWarningLog = strpos($source, 'Logger::warning') !== false;

		$this->assertTrue(
			$hasWarningLog,
			'checkUploadQuota() 在表缺失时应记录 Logger::warning() 标识配额检查被跳过，'
			. '当前代码仅有 Logger::error() 且不区分异常类型'
		);
	}

	// ========================================================================
	// Test Group 5: 用户端点表缺失 — 应返回 503 + 用户友好提示
	// ========================================================================

	/**
	 * Property: 用户端点在表缺失时应返回 503 + "系统功能未初始化，请联系管理员"
	 *
	 * 对于任意用户端点，当表缺失时：
	 * - 应使用 DatabaseErrorHandler 处理异常
	 * - 应返回 HTTP 503（非 500）
	 * - 应包含用户友好提示而非技术错误信息
	 *
	 * **Validates: Requirements 1.4, 1.10**
	 */
	public function testUserEndpointsUseDatabaseErrorHandler(): void
	{
		$userEndpoints = [
			'redeemCode',
			'getQuotaInfo',
			'getUsageHistory',
			'getRedeemHistory',
			'getCategories',
			'createCategory',
			'updateCategory',
			'deleteCategory',
			'toggleCategory',
			'sortCategories',
		];

		$this->limitTo(50)
			->forAll(
				Generators::elements(...$userEndpoints)
			)
			->then(function (string $endpoint): void {
				$usesHandler = $this->methodUsesDatabaseErrorHandler(
					\App\Controllers\UserApiController::class,
					$endpoint
				);

				$this->assertTrue(
					$usesHandler,
					"UserApiController::{$endpoint}() 应使用 DatabaseErrorHandler 处理数据库异常，"
					. "当前代码返回通用 HTTP 500 错误，无法区分表缺失与其他数据库错误"
				);
			});
	}
}
