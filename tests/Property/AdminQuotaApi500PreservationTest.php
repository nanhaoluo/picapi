<?php
// Bugfix: admin-quota-api-500-fix, Property 2: Preservation
// 正常数据库状态下端点行为不变

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 2: Preservation - 正常数据库状态下端点行为不变
 *
 * **Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7**
 *
 * 此测试在未修复代码上运行时预期通过，确认基线行为。
 * 修复后运行时也应通过，确认无回归。
 *
 * 测试策略：
 * - 通过反射和代码分析验证端点的正常路径行为模式
 * - 验证 try/catch 结构、响应格式、鉴权检查、业务错误处理保持不变
 * - 不依赖真实数据库连接或 HTTP 环境
 */
class AdminQuotaApi500PreservationTest extends TestCase
{
	use TestTrait;

	// 管理员配额端点 — 正常路径返回 success + 业务数据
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

	// 访问日志端点
	private const ADMIN_ACCESS_LOG_ENDPOINTS = [
		'getAccessStats',
		'getAccessLogs',
		'cleanupAccessLogs',
	];

	// 管理员分类端点
	private const ADMIN_CATEGORY_ENDPOINTS = [
		'getCategories',
		'createCategory',
		'updateCategory',
		'deleteCategory',
		'updateCategorySort',
	];

	// 用户配额端点
	private const USER_QUOTA_ENDPOINTS = [
		'redeemCode',
		'getQuotaInfo',
		'getUsageHistory',
		'getRedeemHistory',
	];

	// 用户分类端点
	private const USER_CATEGORY_ENDPOINTS = [
		'getCategories',
		'createCategory',
		'updateCategory',
		'deleteCategory',
		'toggleCategory',
		'sortCategories',
	];

	// 管理员配额端点正常路径的 json 响应关键字段
	// 这些端点在正常路径下返回 success=true 或包含业务数据
	private const ADMIN_QUOTA_SUCCESS_PATTERNS = [
		'getPlans' => ['success', 'plans'],
		'createPlan' => ['success'],
		'updatePlan' => ['success'],
		'deletePlan' => ['success'],
		'generateRedeemCodes' => ['success', 'codes', 'batch_no'],
		'getRedeemCodes' => ['success', 'codes', 'total'],
		'disableRedeemCode' => ['success'],
		'getRedeemStats' => ['success', 'stats'],
		'getUsageStats' => ['success', 'top_users', 'global_daily'],
	];

	// 访问日志端点正常路径的响应关键字段
	private const ACCESS_LOG_SUCCESS_PATTERNS = [
		'getAccessStats' => ['summary', 'by_endpoint', 'trend'],
		'getAccessLogs' => ['logs', 'total', 'page', 'pages'],
		'cleanupAccessLogs' => ['success', 'deleted'],
	];

	// 管理员分类端点正常路径的响应关键字段
	private const ADMIN_CATEGORY_SUCCESS_PATTERNS = [
		'getCategories' => ['categories'],
		'createCategory' => ['success'],
		'updateCategory' => ['success'],
		'deleteCategory' => ['success'],
		'updateCategorySort' => ['success'],
	];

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
	 * 检查方法是否有 try/catch 保护
	 */
	private function methodHasTryCatch(string $className, string $methodName): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		return preg_match('/\btry\s*\{/', $source) === 1
			&& preg_match('/\bcatch\s*\(/', $source) === 1;
	}

	/**
	 * 检查方法源代码中是否包含指定的 json 响应字段
	 */
	private function methodHasJsonResponseField(string $className, string $methodName, string $field): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		// 检查 json 响应中是否包含该字段名（作为数组 key）
		return strpos($source, "'" . $field . "'") !== false
			|| strpos($source, '"' . $field . '"') !== false;
	}

	/**
	 * 检查方法是否包含鉴权检查
	 */
	private function methodHasAuthCheck(string $className, string $methodName): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		return strpos($source, 'checkAuth') !== false
			|| strpos($source, 'isSessionAdmin') !== false;
	}

	/**
	 * 检查方法是否包含参数验证（返回 400 错误）
	 */
	private function methodHasParamValidation(string $className, string $methodName): bool
	{
		$source = $this->getMethodSource($className, $methodName);
		return strpos($source, '400') !== false;
	}

	// ========================================================================
	// Test Group 1: 管理员配额端点正常路径保持
	// ========================================================================

	/**
	 * Property: 管理员配额端点在正常路径下返回正确的业务数据结构
	 *
	 * 对于任意管理员配额端点：
	 * - 方法有 try/catch 保护（正常路径在 try 块内）
	 * - 正常路径的 json 响应包含预期的业务数据字段
	 * - catch 块不影响正常路径的响应格式
	 *
	 * **Validates: Requirements 3.1**
	 */
	public function testAdminQuotaEndpointsPreserveNormalResponseStructure(): void
	{
		$this->limitTo(50)
			->forAll(
				Generators::elements(...self::ADMIN_QUOTA_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				// 验证: 方法有 try/catch 保护（正常路径在 try 块内执行）
				$hasTryCatch = $this->methodHasTryCatch(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);
				$this->assertTrue(
					$hasTryCatch,
					"AdminApiController::{$endpoint}() 应有 try/catch 保护正常路径"
				);

				// 验证: 正常路径的 json 响应包含预期的业务数据字段
				$expectedFields = self::ADMIN_QUOTA_SUCCESS_PATTERNS[$endpoint] ?? [];
				foreach ($expectedFields as $field) {
					$hasField = $this->methodHasJsonResponseField(
						\App\Controllers\AdminApiController::class,
						$endpoint,
						$field
					);
					$this->assertTrue(
						$hasField,
						"AdminApiController::{$endpoint}() 正常路径应返回包含 '{$field}' 字段的响应"
					);
				}
			});
	}

	// ========================================================================
	// Test Group 2: 访问日志端点正常路径保持
	// ========================================================================

	/**
	 * Property: 访问日志端点在正常路径下返回正确的数据结构
	 *
	 * 对于任意访问日志端点：
	 * - 正常路径的 json 响应包含预期的统计/日志数据字段
	 * - 方法存在且可通过反射访问
	 *
	 * **Validates: Requirements 3.3**
	 */
	public function testAccessLogEndpointsPreserveNormalResponseStructure(): void
	{
		$this->limitTo(20)
			->forAll(
				Generators::elements(...self::ADMIN_ACCESS_LOG_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				// 验证: 方法存在
				$this->assertTrue(
					method_exists(\App\Controllers\AdminApiController::class, $endpoint),
					"AdminApiController::{$endpoint}() 方法应存在"
				);

				// 验证: 正常路径的 json 响应包含预期的数据字段
				$expectedFields = self::ACCESS_LOG_SUCCESS_PATTERNS[$endpoint] ?? [];
				foreach ($expectedFields as $field) {
					$hasField = $this->methodHasJsonResponseField(
						\App\Controllers\AdminApiController::class,
						$endpoint,
						$field
					);
					$this->assertTrue(
						$hasField,
						"AdminApiController::{$endpoint}() 正常路径应返回包含 '{$field}' 字段的响应"
					);
				}
			});
	}

	// ========================================================================
	// Test Group 3: 分类端点正常路径保持
	// ========================================================================

	/**
	 * Property: 管理员分类端点在正常路径下返回正确的数据结构
	 *
	 * 对于任意管理员分类端点：
	 * - 正常路径的 json 响应包含预期的分类数据字段
	 * - 方法存在且可通过反射访问
	 *
	 * **Validates: Requirements 3.4**
	 */
	public function testAdminCategoryEndpointsPreserveNormalResponseStructure(): void
	{
		$this->limitTo(20)
			->forAll(
				Generators::elements(...self::ADMIN_CATEGORY_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				// 验证: 方法存在
				$this->assertTrue(
					method_exists(\App\Controllers\AdminApiController::class, $endpoint),
					"AdminApiController::{$endpoint}() 方法应存在"
				);

				// 验证: 正常路径的 json 响应包含预期的数据字段
				$expectedFields = self::ADMIN_CATEGORY_SUCCESS_PATTERNS[$endpoint] ?? [];
				foreach ($expectedFields as $field) {
					$hasField = $this->methodHasJsonResponseField(
						\App\Controllers\AdminApiController::class,
						$endpoint,
						$field
					);
					$this->assertTrue(
						$hasField,
						"AdminApiController::{$endpoint}() 正常路径应返回包含 '{$field}' 字段的响应"
					);
				}
			});
	}

	// ========================================================================
	// Test Group 4: checkUploadQuota 正常逻辑保持
	// ========================================================================

	/**
	 * Property: checkUploadQuota() 在正常路径下保持配额检查逻辑
	 *
	 * 验证 checkUploadQuota() 的正常路径行为：
	 * - 方法有 try/catch 保护
	 * - 正常路径检查存储空间限制（STORAGE_EXCEEDED）
	 * - 正常路径检查每日上传次数限制（UPLOAD_LIMIT_EXCEEDED）
	 * - 正常路径通过时返回 true
	 * - catch 块返回 true（降级放行，保持核心上传功能）
	 *
	 * **Validates: Requirements 3.5**
	 */
	public function testCheckUploadQuotaPreservesNormalLogic(): void
	{
		$source = $this->getMethodSource(
			\App\Controllers\UserApiController::class,
			'checkUploadQuota'
		);

		// 验证: 方法有 try/catch 保护
		$hasTryCatch = $this->methodHasTryCatch(
			\App\Controllers\UserApiController::class,
			'checkUploadQuota'
		);
		$this->assertTrue(
			$hasTryCatch,
			'checkUploadQuota() 应有 try/catch 保护'
		);

		// 验证: 正常路径检查存储空间限制
		$this->assertStringContainsString(
			'STORAGE_EXCEEDED',
			$source,
			'checkUploadQuota() 应检查存储空间限制（STORAGE_EXCEEDED）'
		);

		// 验证: 正常路径检查每日上传次数限制
		$this->assertStringContainsString(
			'UPLOAD_LIMIT_EXCEEDED',
			$source,
			'checkUploadQuota() 应检查每日上传次数限制（UPLOAD_LIMIT_EXCEEDED）'
		);

		// 验证: 正常路径通过时返回 true
		$this->assertStringContainsString(
			'return true',
			$source,
			'checkUploadQuota() 正常路径通过时应返回 true'
		);

		// 验证: 使用 Subscription 模型获取用户限制
		$this->assertStringContainsString(
			'getUserLimits',
			$source,
			'checkUploadQuota() 应使用 Subscription::getUserLimits() 获取用户配额限制'
		);

		// 验证: 使用 UsageDaily 模型获取今日用量
		$this->assertStringContainsString(
			'getToday',
			$source,
			'checkUploadQuota() 应使用 UsageDaily::getToday() 获取今日用量'
		);

		// 验证: 检查 storage_limit
		$this->assertStringContainsString(
			'storage_limit',
			$source,
			'checkUploadQuota() 应检查 storage_limit 配额'
		);

		// 验证: 检查 upload_limit
		$this->assertStringContainsString(
			'upload_limit',
			$source,
			'checkUploadQuota() 应检查 upload_limit 配额'
		);
	}

	// ========================================================================
	// Test Group 5: 鉴权行为保持
	// ========================================================================

	/**
	 * Property: 管理员端点保持鉴权检查
	 *
	 * 对于任意需要鉴权的管理员端点：
	 * - 方法包含 checkAuth() 或 isSessionAdmin() 调用
	 * - 非管理员访问时返回 401 或 403
	 *
	 * **Validates: Requirements 3.6**
	 */
	public function testAdminEndpointsPreserveAuthChecks(): void
	{
		// 需要管理员权限检查的端点
		$adminOnlyEndpoints = [
			'createCategory',
			'updateCategory',
			'deleteCategory',
			'updateCategorySort',
			'cleanupAccessLogs',
		];

		$this->limitTo(30)
			->forAll(
				Generators::elements(...$adminOnlyEndpoints)
			)
			->then(function (string $endpoint): void {
				$source = $this->getMethodSource(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);

				// 验证: 方法包含管理员权限检查
				$hasAdminCheck = strpos($source, 'isSessionAdmin') !== false;
				$this->assertTrue(
					$hasAdminCheck,
					"AdminApiController::{$endpoint}() 应包含 isSessionAdmin() 权限检查"
				);

				// 验证: 权限不足时返回 403
				$this->assertStringContainsString(
					'403',
					$source,
					"AdminApiController::{$endpoint}() 权限不足时应返回 HTTP 403"
				);
			});
	}

	/**
	 * Property: 用户端点保持鉴权检查
	 *
	 * 对于任意用户端点：
	 * - 方法包含 checkAuth() 调用
	 * - 未登录时返回 401
	 *
	 * **Validates: Requirements 3.6**
	 */
	public function testUserEndpointsPreserveAuthChecks(): void
	{
		$allUserEndpoints = array_merge(
			self::USER_QUOTA_ENDPOINTS,
			self::USER_CATEGORY_ENDPOINTS
		);

		$this->limitTo(50)
			->forAll(
				Generators::elements(...$allUserEndpoints)
			)
			->then(function (string $endpoint): void {
				$hasAuth = $this->methodHasAuthCheck(
					\App\Controllers\UserApiController::class,
					$endpoint
				);
				$this->assertTrue(
					$hasAuth,
					"UserApiController::{$endpoint}() 应包含 checkAuth() 鉴权检查"
				);
			});
	}

	// ========================================================================
	// Test Group 6: 业务错误处理保持
	// ========================================================================

	/**
	 * Property: 管理员配额端点保持业务错误处理（400/404）
	 *
	 * 对于有参数验证的管理员配额端点：
	 * - 无效参数时返回 HTTP 400
	 * - 资源不存在时返回 HTTP 404
	 * - 业务错误处理在 try 块之前或内部，不受 catch 块修改影响
	 *
	 * **Validates: Requirements 3.7**
	 */
	public function testAdminQuotaEndpointsPreserveBusinessErrors(): void
	{
		// 有参数验证的端点
		$endpointsWithValidation = [
			'createPlan',
			'updatePlan',
			'deletePlan',
			'generateRedeemCodes',
			'disableRedeemCode',
		];

		$this->limitTo(30)
			->forAll(
				Generators::elements(...$endpointsWithValidation)
			)
			->then(function (string $endpoint): void {
				$hasValidation = $this->methodHasParamValidation(
					\App\Controllers\AdminApiController::class,
					$endpoint
				);
				$this->assertTrue(
					$hasValidation,
					"AdminApiController::{$endpoint}() 应保持参数验证逻辑（返回 HTTP 400）"
				);
			});
	}

	/**
	 * Property: 用户分类端点保持业务错误处理（400/404）
	 *
	 * 对于有业务错误处理的用户分类端点：
	 * - 分类不存在时返回 HTTP 404
	 * - 参数无效时返回 HTTP 400
	 *
	 * **Validates: Requirements 3.7**
	 */
	public function testUserCategoryEndpointsPreserveBusinessErrors(): void
	{
		// 有 404 处理的端点（分类不存在）
		$endpointsWith404 = [
			'updateCategory',
			'deleteCategory',
			'toggleCategory',
		];

		$this->limitTo(20)
			->forAll(
				Generators::elements(...$endpointsWith404)
			)
			->then(function (string $endpoint): void {
				$source = $this->getMethodSource(
					\App\Controllers\UserApiController::class,
					$endpoint
				);

				// 验证: 分类不存在时返回 404
				$this->assertStringContainsString(
					'404',
					$source,
					"UserApiController::{$endpoint}() 应保持分类不存在时返回 HTTP 404"
				);

				// 验证: 包含分类不存在的错误消息
				$this->assertStringContainsString(
					'分类不存在',
					$source,
					"UserApiController::{$endpoint}() 应保持 '分类不存在' 错误消息"
				);
			});
	}

	/**
	 * Property: 用户配额端点保持 try/catch 结构
	 *
	 * 对于任意用户配额端点：
	 * - 方法有 try/catch 保护
	 * - catch 块返回 HTTP 500 错误（正常的错误处理）
	 *
	 * **Validates: Requirements 3.2**
	 */
	public function testUserQuotaEndpointsPreserveTryCatchStructure(): void
	{
		$this->limitTo(30)
			->forAll(
				Generators::elements(...self::USER_QUOTA_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				$hasTryCatch = $this->methodHasTryCatch(
					\App\Controllers\UserApiController::class,
					$endpoint
				);
				$this->assertTrue(
					$hasTryCatch,
					"UserApiController::{$endpoint}() 应有 try/catch 保护"
				);
			});
	}

	/**
	 * Property: 用户分类端点保持 try/catch 结构
	 *
	 * 对于任意用户分类端点：
	 * - 方法有 try/catch 保护
	 *
	 * **Validates: Requirements 3.4**
	 */
	public function testUserCategoryEndpointsPreserveTryCatchStructure(): void
	{
		$this->limitTo(30)
			->forAll(
				Generators::elements(...self::USER_CATEGORY_ENDPOINTS)
			)
			->then(function (string $endpoint): void {
				$hasTryCatch = $this->methodHasTryCatch(
					\App\Controllers\UserApiController::class,
					$endpoint
				);
				$this->assertTrue(
					$hasTryCatch,
					"UserApiController::{$endpoint}() 应有 try/catch 保护"
				);
			});
	}
}
