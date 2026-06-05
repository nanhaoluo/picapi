<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Core\InstallAdminProvisioner;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class InstallAdminProvisionerTest extends TestCase
{
	public function testCreatesAdminWhenUsernameIsUnused(): void
	{
		$pdo = $this->createUsersDatabase();

		$status = InstallAdminProvisioner::ensure($pdo, 'admin', 'Passw0rd!');

		self::assertSame(InstallAdminProvisioner::CREATED, $status);
		$row = $pdo->query("SELECT username, role, is_account, password FROM users WHERE username = 'admin'")
			->fetch(PDO::FETCH_ASSOC);

		self::assertSame('admin', $row['username']);
		self::assertSame('admin', $row['role']);
		self::assertSame(1, (int)$row['is_account']);
		self::assertTrue(password_verify('Passw0rd!', $row['password']));
	}

	public function testRecoversExistingAdminWithMatchingPassword(): void
	{
		$pdo = $this->createUsersDatabase();
		$hash = password_hash('Passw0rd!', PASSWORD_DEFAULT);
		$stmt = $pdo->prepare('INSERT INTO users (username, password, role, is_account) VALUES (?, ?, ?, 1)');
		$stmt->execute(['admin', $hash, 'admin']);

		$status = InstallAdminProvisioner::ensure($pdo, 'admin', 'Passw0rd!');

		self::assertSame(InstallAdminProvisioner::RECOVERED, $status);
		self::assertSame(
			1,
			(int)$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'admin'")->fetchColumn()
		);
	}

	public function testRejectsExistingAdminWithDifferentPassword(): void
	{
		$pdo = $this->createUsersDatabase();
		$hash = password_hash('Passw0rd!', PASSWORD_DEFAULT);
		$stmt = $pdo->prepare('INSERT INTO users (username, password, role, is_account) VALUES (?, ?, ?, 1)');
		$stmt->execute(['admin', $hash, 'admin']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('同名管理员已存在');

		InstallAdminProvisioner::ensure($pdo, 'admin', 'OtherPass1!');
	}

	public function testRejectsExistingNonAdminUsername(): void
	{
		$pdo = $this->createUsersDatabase();
		$hash = password_hash('Passw0rd!', PASSWORD_DEFAULT);
		$stmt = $pdo->prepare('INSERT INTO users (username, password, role, is_account) VALUES (?, ?, ?, 1)');
		$stmt->execute(['admin', $hash, 'user']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('用户名已存在');

		InstallAdminProvisioner::ensure($pdo, 'admin', 'Passw0rd!');
	}

	private function createUsersDatabase(): PDO
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec(
			'CREATE TABLE users (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				username VARCHAR(64) NOT NULL UNIQUE,
				password VARCHAR(255) NOT NULL,
				role VARCHAR(16) NOT NULL DEFAULT "user",
				is_account INTEGER NOT NULL DEFAULT 1
			)'
		);

		return $pdo;
	}
}
