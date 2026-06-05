<?php

declare(strict_types=1);

namespace Tests\Property;

use PHPUnit\Framework\TestCase;

class InstallWizardStateTest extends TestCase
{
	public function testFormatDbTargetShowsSessionDatabaseTarget(): void
	{
		$this->loadInstallFunctions();

		self::assertSame(
			'127.0.0.1:3306/picapi_new（用户：root）',
			\formatDbTarget([
				'host' => '127.0.0.1',
				'port' => '3306',
				'name' => 'picapi_new',
				'user' => 'root',
			])
		);
	}

	private function loadInstallFunctions(): void
	{
		if (function_exists('\formatDbTarget')) {
			return;
		}

		$source = file_get_contents(dirname(__DIR__, 2) . '/public/install.php');
		self::assertIsString($source);

		$start = strpos($source, 'function formatDbTarget');
		self::assertIsInt($start);

		$end = strpos($source, '// ============================================================', $start);
		self::assertIsInt($end);

		eval(substr($source, $start, $end - $start));
	}
}
