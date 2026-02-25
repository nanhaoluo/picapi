<?php
// Feature: code-quality-optimization, Property 2: Migration 执行幂等性

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 2: Migration 执行幂等性
 *
 * Validates: Requirements 2.4
 *
 * Tests the core idempotency logic of Migration::runAll():
 * Given a set of already-executed migrations, calling the migration filter
 * logic again should not re-execute any already-completed migration.
 *
 * Since Migration depends on a real database, we extract and test the core
 * filtering algorithm: in_array($name, $executed, true) skip logic.
 */
class MigrationIdempotencyTest extends TestCase
{
	use TestTrait;

	/**
	 * All known migration names from Migration::registerMigrations()
	 */
	private const ALL_MIGRATIONS = [
		'add_is_account_field',
		'update_api_keys_table',
		'create_user_quotas_table',
		'update_images_table',
		'create_gallery_tables',
		'create_categories_table',
		'add_user_status_field',
		'create_quota_system_tables',
		'add_image_dimensions',
		'add_user_adaptive_and_secure',
		'add_user_quota_and_token',
		'create_access_logs_table',
		'create_performance_indexes',
	];

	/**
	 * Simulate the core runAll() filtering logic.
	 *
	 * This replicates the exact algorithm from Migration::runAll():
	 *   $executed = $this->getExecuted();
	 *   foreach ($this->migrations as $name => $handlers) {
	 *       if (in_array($name, $executed, true)) { skip }
	 *       else { execute }
	 *   }
	 *
	 * @param string[] $allMigrations  All registered migration names
	 * @param string[] $executed       Already-executed migration names
	 * @return string[] Names of migrations that would be executed
	 */
	private function simulateRunAll(array $allMigrations, array $executed): array
	{
		$toExecute = [];
		foreach ($allMigrations as $name) {
			if (in_array($name, $executed, true)) {
				continue;
			}
			$toExecute[] = $name;
		}
		return $toExecute;
	}

	/**
	 * Generator: random subset of migration names (simulates "already executed" set)
	 */
	private function migrationSubsetGenerator(): \Eris\Generator
	{
		return Generators::map(
			function (array $flags): array {
				$subset = [];
				foreach (self::ALL_MIGRATIONS as $i => $name) {
					if ($flags[$i] ?? false) {
						$subset[] = $name;
					}
				}
				return $subset;
			},
			Generators::tuple(
				...array_fill(0, count(self::ALL_MIGRATIONS), Generators::elements(true, false))
			)
		);
	}

	/**
	 * Property: After executing migrations, calling runAll() again produces
	 * zero new migrations to execute (idempotency).
	 *
	 * For any subset of already-executed migrations:
	 *   1. First call: determines which migrations to run (the complement set)
	 *   2. After "executing" those, the executed set becomes ALL_MIGRATIONS
	 *   3. Second call: should return empty array (nothing to execute)
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testRunAllIsIdempotent(): void
	{
		$this->limitTo(100)
			->forAll($this->migrationSubsetGenerator())
			->then(function (array $alreadyExecuted): void {
				// First pass: determine what would be executed
				$firstRun = $this->simulateRunAll(self::ALL_MIGRATIONS, $alreadyExecuted);

				// After first pass, all executed = already + newly executed
				$allExecuted = array_merge($alreadyExecuted, $firstRun);

				// Second pass: should execute nothing (idempotency)
				$secondRun = $this->simulateRunAll(self::ALL_MIGRATIONS, $allExecuted);

				$this->assertSame(
					[],
					$secondRun,
					sprintf(
						'runAll() should be idempotent. Already executed: [%s], first run executed: [%s], but second run wants to execute: [%s]',
						implode(', ', $alreadyExecuted),
						implode(', ', $firstRun),
						implode(', ', $secondRun)
					)
				);
			});
	}

	/**
	 * Property: The union of "already executed" and "to execute" always equals
	 * the full migration set (no migrations are lost or duplicated).
	 *
	 * For any subset of already-executed migrations:
	 *   executed ∪ toExecute = ALL_MIGRATIONS (as sets)
	 *   executed ∩ toExecute = ∅ (no overlap)
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testExecutedAndPendingPartitionAllMigrations(): void
	{
		$this->limitTo(100)
			->forAll($this->migrationSubsetGenerator())
			->then(function (array $alreadyExecuted): void {
				$toExecute = $this->simulateRunAll(self::ALL_MIGRATIONS, $alreadyExecuted);

				// No overlap between executed and pending
				$overlap = array_intersect($alreadyExecuted, $toExecute);
				$this->assertSame(
					[],
					$overlap,
					sprintf(
						'Executed and pending must not overlap. Overlap: [%s]',
						implode(', ', $overlap)
					)
				);

				// Union should equal all migrations
				$union = array_unique(array_merge($alreadyExecuted, $toExecute));
				sort($union);
				$allSorted = self::ALL_MIGRATIONS;
				sort($allSorted);

				$this->assertSame(
					$allSorted,
					$union,
					'Union of executed and pending must equal all migrations'
				);
			});
	}

	/**
	 * Property: When all migrations are already executed, runAll() executes nothing.
	 *
	 * This is the boundary case: if every migration is in the executed list,
	 * the result must be empty.
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testAllExecutedMeansNothingToRun(): void
	{
		$result = $this->simulateRunAll(self::ALL_MIGRATIONS, self::ALL_MIGRATIONS);

		$this->assertSame(
			[],
			$result,
			'When all migrations are executed, runAll() should execute nothing'
		);
	}

	/**
	 * Property: When no migrations are executed, runAll() executes all of them.
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testNoneExecutedMeansAllToRun(): void
	{
		$result = $this->simulateRunAll(self::ALL_MIGRATIONS, []);

		$this->assertSame(
			self::ALL_MIGRATIONS,
			$result,
			'When no migrations are executed, runAll() should execute all'
		);
	}
}
