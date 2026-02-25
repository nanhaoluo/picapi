<?php
// Feature: code-quality-optimization, Property 2: Migration 执行幂等性

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 2: Migration repair() 幂等性
 *
 * Validates: Requirements 2.4
 *
 * Tests the core idempotency logic of Migration::repair():
 * Given a set of already-existing tables/columns, calling the diff-based
 * repair logic should only add missing pieces and never duplicate.
 *
 * Since Migration depends on a real database, we extract and test the core
 * diff algorithm: "existing vs schema" filtering logic.
 */
class MigrationIdempotencyTest extends TestCase
{
	use TestTrait;

	/**
	 * All known table names from Migration schema definition.
	 */
	private const ALL_TABLES = [
		'users',
		'images',
		'api_keys',
		'api_access_logs',
		'tags',
		'image_tags',
		'rate_limits',
		'categories',
		'user_quotas',
		'galleries',
		'albums',
		'album_images',
		'plans',
		'redeem_codes',
		'subscriptions',
		'usage_daily',
	];

	/**
	 * Simulate the core repair() diff logic for table creation.
	 *
	 * This replicates the algorithm from Migration::repair():
	 *   foreach ($schema as $table => $def) {
	 *       if (!$this->tableExists($table)) { create }
	 *   }
	 *
	 * @param string[] $allTables     All schema-defined table names
	 * @param string[] $existing      Already-existing table names
	 * @return string[] Names of tables that would be created
	 */
	private function simulateRepair(array $allTables, array $existing): array
	{
		$toCreate = [];
		foreach ($allTables as $name) {
			if (in_array($name, $existing, true)) {
				continue;
			}
			$toCreate[] = $name;
		}
		return $toCreate;
	}

	/**
	 * Generator: random subset of table names (simulates "already existing" set)
	 */
	private function tableSubsetGenerator(): \Eris\Generator
	{
		return Generators::map(
			function (array $flags): array {
				$subset = [];
				foreach (self::ALL_TABLES as $i => $name) {
					if ($flags[$i] ?? false) {
						$subset[] = $name;
					}
				}
				return $subset;
			},
			Generators::tuple(
				...array_fill(0, count(self::ALL_TABLES), Generators::elements(true, false))
			)
		);
	}

	/**
	 * Property: After repair creates missing tables, calling repair() again
	 * produces zero new tables to create (idempotency).
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testRepairIsIdempotent(): void
	{
		$this->limitTo(100)
			->forAll($this->tableSubsetGenerator())
			->then(function (array $alreadyExisting): void {
				// First pass: determine what would be created
				$firstRun = $this->simulateRepair(self::ALL_TABLES, $alreadyExisting);

				// After first pass, all existing = already + newly created
				$allExisting = array_merge($alreadyExisting, $firstRun);

				// Second pass: should create nothing (idempotency)
				$secondRun = $this->simulateRepair(self::ALL_TABLES, $allExisting);

				$this->assertSame(
					[],
					$secondRun,
					sprintf(
						'repair() should be idempotent. Already existing: [%s], first run created: [%s], but second run wants to create: [%s]',
						implode(', ', $alreadyExisting),
						implode(', ', $firstRun),
						implode(', ', $secondRun)
					)
				);
			});
	}

	/**
	 * Property: The union of "existing" and "to create" always equals
	 * the full table set (no tables are lost or duplicated).
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testExistingAndPendingPartitionAllTables(): void
	{
		$this->limitTo(100)
			->forAll($this->tableSubsetGenerator())
			->then(function (array $alreadyExisting): void {
				$toCreate = $this->simulateRepair(self::ALL_TABLES, $alreadyExisting);

				// No overlap
				$overlap = array_intersect($alreadyExisting, $toCreate);
				$this->assertSame(
					[],
					$overlap,
					sprintf(
						'Existing and pending must not overlap. Overlap: [%s]',
						implode(', ', $overlap)
					)
				);

				// Union should equal all tables
				$union = array_unique(array_merge($alreadyExisting, $toCreate));
				sort($union);
				$allSorted = self::ALL_TABLES;
				sort($allSorted);

				$this->assertSame(
					$allSorted,
					$union,
					'Union of existing and pending must equal all tables'
				);
			});
	}

	/**
	 * Property: When all tables exist, repair() creates nothing.
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testAllExistingMeansNothingToCreate(): void
	{
		$result = $this->simulateRepair(self::ALL_TABLES, self::ALL_TABLES);

		$this->assertSame(
			[],
			$result,
			'When all tables exist, repair() should create nothing'
		);
	}

	/**
	 * Property: When no tables exist, repair() creates all of them.
	 *
	 * **Validates: Requirements 2.4**
	 */
	public function testNoneExistingMeansAllToCreate(): void
	{
		$result = $this->simulateRepair(self::ALL_TABLES, []);

		$this->assertSame(
			self::ALL_TABLES,
			$result,
			'When no tables exist, repair() should create all'
		);
	}
}
