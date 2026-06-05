<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Core\Migration;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class MigrationSchemaSqlTest extends TestCase
{
	public function testCreateStatementCommentsHaveBalancedQuotes(): void
	{
		$migration = new Migration(new PDO('sqlite::memory:'));

		foreach ($migration->getCreateStatements() as $sql) {
			foreach (preg_split('/\R/', $sql) ?: [] as $line) {
				if (!str_contains($line, "COMMENT '")) {
					continue;
				}

				$this->assertSqlFragmentHasBalancedSingleQuotes($line);
				$this->assertMatchesRegularExpression("/COMMENT '[^']*'/", $line);
			}
		}
	}

	public function testColumnDefinitionCommentsHaveBalancedQuotes(): void
	{
		$migration = new Migration(new PDO('sqlite::memory:'));

		foreach ($this->getSchema($migration) as $table => $definition) {
			foreach (($definition['columns'] ?? []) as $column => $sql) {
				if (!str_contains($sql, "COMMENT '")) {
					continue;
				}

				$this->assertSqlFragmentHasBalancedSingleQuotes(
					$sql,
					sprintf('Broken COMMENT quoting in %s.%s', $table, $column)
				);
				$this->assertMatchesRegularExpression(
					"/COMMENT '[^']*'/",
					$sql,
					sprintf('Missing closed COMMENT clause in %s.%s', $table, $column)
				);
			}
		}
	}

	/**
	 * @return array<string, array>
	 */
	private function getSchema(Migration $migration): array
	{
		$reflection = new ReflectionClass($migration);
		$property = $reflection->getProperty('schema');

		return $property->getValue($migration);
	}

	private function assertSqlFragmentHasBalancedSingleQuotes(string $sql, string $message = ''): void
	{
		$count = substr_count($sql, "'");

		$this->assertSame(
			0,
			$count % 2,
			$message !== '' ? $message : 'SQL fragment has unbalanced single quotes: ' . trim($sql)
		);
	}
}
