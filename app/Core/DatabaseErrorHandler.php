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
	 * SQLSTATE code for integrity constraint violation (duplicate key, FK, etc.)
	 */
	const INTEGRITY_VIOLATION_CODE = '23000';

	/**
	 * Known SQLSTATE codes with user-friendly descriptions
	 */
	const KNOWN_SQLSTATE_MAP = [
		'23000' => '数据完整性冲突（可能存在重复值或外键约束）',
		'22001' => '数据长度超出字段限制',
		'22003' => '数值超出允许范围',
		'42000' => 'SQL语法错误或权限不足',
		'42S22' => '字段不存在，请检查数据库迁移',
		'HY093' => '参数绑定错误',
	];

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
     * @param string     $context Operation context description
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

		// For admin endpoints, provide actionable diagnostic info
		if ($isAdmin) {
			$sqlstate = self::extractSqlState($e);
			$hint = $sqlstate !== null ? (self::KNOWN_SQLSTATE_MAP[$sqlstate] ?? null) : null;
			$message = $context . '失败';
			if ($hint !== null) {
				$message .= '：' . $hint;
			} else {
				// Provide sanitized error detail (strip DB name / credentials)
				$detail = self::sanitizeMessage($e->getMessage());
				if ($detail !== '') {
					$message .= '：' . $detail;
				}
			}
			return [
				'message'    => $message,
				'statusCode' => 500,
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

	/**
	 * Extract SQLSTATE code from exception
	 *
	 * Checks $e->getCode() and SQLSTATE pattern in message.
	 *
	 * @return string|null 5-char SQLSTATE code or null
	 */
	private static function extractSqlState(\Throwable $e): ?string
	{
		$code = (string) $e->getCode();
		if (preg_match('/^[A-Z0-9]{5}$/', $code) === 1) {
			return $code;
		}

		$message = $e->getMessage();
		if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/', $message, $m) === 1) {
			return $m[1];
		}

		return null;
	}

	/**
	 * Sanitize exception message for admin display
	 *
	 * Strips database names, credentials, and file paths while
	 * keeping the actionable portion of the error.
	 *
	 * @return string Sanitized message (may be empty)
	 */
	private static function sanitizeMessage(string $raw): string
	{
		// Remove SQLSTATE prefix (already handled)
		$msg = preg_replace('/SQLSTATE\[[^\]]+\]:\s*/', '', $raw) ?? $raw;
		// Strip database-qualified names like 'dbname.table'
		$msg = preg_replace("/'[^']*\\.[^']*'/", "'***'", $msg) ?? $msg;
		// Strip file paths
		$msg = preg_replace('#[A-Z]:\\\\[^\s:]+|/[^\s:]+\.php#i', '[file]', $msg) ?? $msg;
		// Truncate to reasonable length
		$msg = mb_substr(trim($msg), 0, 200);
		return $msg;
	}
}
