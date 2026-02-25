<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Database error handler utility class
 *
 * Detects PDO exception types (table not found, connection failure, etc.)
 * and returns safe, actionable error responses without leaking DB structure.
 */
class DatabaseErrorHandler
{
	/**
	 * Table name to migration name mapping
	 */
	const TABLE_MIGRATION_MAP = [
		'plans'           => 'create_quota_system_tables',
		'redeem_codes'    => 'create_quota_system_tables',
		'subscriptions'   => 'create_quota_system_tables',
		'usage_daily'     => 'create_quota_system_tables',
		'api_access_logs' => 'create_access_logs_table',
		'categories'      => 'create_categories_table',
	];

	/**
	 * SQLSTATE codes indicating connection failure
	 */
	const CONNECTION_ERROR_CODES = ['HY000', '2002', '2006'];

	/**
	 * SQLSTATE code for "table or view not found"
	 */
	const TABLE_NOT_FOUND_CODE = '42S02';

	/**
	 * Detect if exception is a "table not found" error (SQLSTATE 42S02)
	 *
	 * Checks both $e->getCode() and SQLSTATE pattern in exception message
	 * to handle cases where PDO wraps the original exception.
	 */
	public static function isTableNotFound(\Throwable $e): bool
	{
		$code = (string) $e->getCode();
		if ($code === self::TABLE_NOT_FOUND_CODE) {
			return true;
		}

		$message = $e->getMessage();
		if (preg_match('/SQLSTATE\[' . self::TABLE_NOT_FOUND_CODE . '\]/', $message) === 1) {
			return true;
		}

		return false;
	}

	/**
	 * Detect if exception is a database connection failure
	 *
	 * Checks for SQLSTATE HY000, 2002, 2006 and connection-related keywords.
	 */
	public static function isConnectionError(\Throwable $e): bool
	{
		$code = (string) $e->getCode();
		if (in_array($code, self::CONNECTION_ERROR_CODES, true)) {
			return true;
		}

		$message = $e->getMessage();
		foreach (self::CONNECTION_ERROR_CODES as $sqlstate) {
			if (preg_match('/SQLSTATE\[' . preg_quote($sqlstate, '/') . '\]/', $message) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract table name from PDO exception message
	 *
	 * Matches patterns like: Table 'dbname.tablename' doesn't exist
	 *
	 * @return string|null The extracted table name, or null if not found
	 */
	public static function extractTableName(\Throwable $e): ?string
	{
		$message = $e->getMessage();
		if (preg_match("/Table '[^']*\\.([^']+)'/", $message, $matches) === 1) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Look up migration name for a given table
	 *
	 * @return string|null The migration name, or null if table is unknown
	 */
	public static function getMigrationHint(string $tableName): ?string
	{
		return self::TABLE_MIGRATION_MAP[$tableName] ?? null;
	}

	/**
	 * Unified error handling entry point
	 *
	 * Returns a safe error response array without leaking DB structure.
	 * Logs the full exception server-side via Logger::error().
	 *
	 * @param \Throwable $e       The caught exception
	 * @param string     $context Operation context description (e.g. "获取套餐")
	 * @param bool       $isAdmin Whether the caller is an admin endpoint
	 * @return array{message: string, statusCode: int}
	 */
	public static function handleException(\Throwable $e, string $context, bool $isAdmin = true): array
	{
		Logger::error($context . '异常: ' . $e->getMessage(), [
			'code' => $e->getCode(),
			'file' => $e->getFile(),
			'line' => $e->getLine(),
		]);

		if (self::isTableNotFound($e)) {
			return self::buildTableNotFoundResponse($e, $context, $isAdmin);
		}

		if (self::isConnectionError($e)) {
			return [
				'message'    => '数据库连接失败，请检查数据库服务',
				'statusCode' => 503,
			];
		}

		return [
			'message'    => $context . '失败',
			'statusCode' => 500,
		];
	}

	/**
	 * Build response for table-not-found errors
	 */
	private static function buildTableNotFoundResponse(
		\Throwable $e,
		string $context,
		bool $isAdmin
	): array {
		if (!$isAdmin) {
			return [
				'message'    => '系统功能未初始化，请联系管理员',
				'statusCode' => 503,
			];
		}

		$tableName = self::extractTableName($e);
		$migration = $tableName !== null ? self::getMigrationHint($tableName) : null;

		if ($tableName !== null && $migration !== null) {
			$message = $context . '失败，' . $tableName . '表未创建，请前往系统设置执行 ' . $migration . ' 迁移';
		} elseif ($tableName !== null) {
			$message = $context . '失败，' . $tableName . '表未创建，请检查数据库迁移';
		} else {
			$message = $context . '失败，数据库表未创建，请检查数据库迁移';
		}

		return [
			'message'    => $message,
			'statusCode' => 503,
		];
	}
}
