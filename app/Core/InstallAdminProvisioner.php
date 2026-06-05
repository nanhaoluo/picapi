<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;

final class InstallAdminProvisioner
{
	public const CREATED = 'created';
	public const RECOVERED = 'recovered';

	public static function ensure(PDO $pdo, string $username, string $password): string
	{
		$stmt = $pdo->prepare('SELECT id, password, role FROM users WHERE username = ? LIMIT 1');
		$stmt->execute([$username]);
		$existing = $stmt->fetch(PDO::FETCH_ASSOC);

		if ($existing === false) {
			$hash = password_hash($password, PASSWORD_DEFAULT);
			$stmt = $pdo->prepare(
				'INSERT INTO users (username, password, role, is_account) VALUES (?, ?, ?, 1)'
			);
			$stmt->execute([$username, $hash, 'admin']);

			return self::CREATED;
		}

		if (($existing['role'] ?? '') !== 'admin') {
			throw new RuntimeException('用户名已存在');
		}

		if (!password_verify($password, (string)($existing['password'] ?? ''))) {
			throw new RuntimeException('同名管理员已存在，请输入该管理员当前密码继续完成安装');
		}

		$stmt = $pdo->prepare('UPDATE users SET role = ?, is_account = 1 WHERE id = ?');
		$stmt->execute(['admin', (int)$existing['id']]);

		return self::RECOVERED;
	}
}
