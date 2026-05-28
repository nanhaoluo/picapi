<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Core\FileDatabase;
use PHPUnit\Framework\TestCase;

class FileDatabaseSecurityTest extends TestCase
{
    public function testInitializationDoesNotCreateDefaultAdminCredentials(): void
    {
        $db = FileDatabase::getInstance();
        $stmt = $db->prepare('SELECT * FROM users');
        $users = $stmt->execute()->fetchAll();

        self::assertSame([], $users);
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/storage/.initial_admin_password');
    }
}
