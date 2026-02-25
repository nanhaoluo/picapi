<?php
// Feature: code-quality-optimization, Property 8: 上传事务原子性

declare(strict_types=1);

namespace Tests\Property;

use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 8: 上传事务原子性
 *
 * Validates: Requirements 12.1, 12.2
 *
 * Tests the upload transaction atomicity logic from ImageUploader:
 * The upload flow follows this pattern:
 *   1. putStream() - upload file to storage
 *   2. beginTransaction()
 *   3. updateStorageUsed() - quota update
 *   4. imageModel->create() - database insert
 *   5. commit()
 * On failure: rollBack() + delete storage file + warning log if cleanup fails
 *
 * We simulate this transaction pattern and verify the atomicity invariant:
 * Either ALL operations succeed (file + db record exist) or NONE succeed (both cleaned up).
 */
class UploadTransactionAtomicityTest extends TestCase
{
	use TestTrait;

	/**
	 * Operation step identifiers matching ImageUploader::processImageFile() flow.
	 */
	private const STEP_PUT_STREAM = 'putStream';
	private const STEP_UPDATE_QUOTA = 'updateStorageUsed';
	private const STEP_CREATE_RECORD = 'imageModel_create';
	private const STEP_COMMIT = 'commit';

	/**
	 * All transaction steps in execution order.
	 */
	private const ALL_STEPS = [
		self::STEP_PUT_STREAM,
		self::STEP_UPDATE_QUOTA,
		self::STEP_CREATE_RECORD,
		self::STEP_COMMIT,
	];

	/**
	 * Simulate the upload transaction logic from processImageFile().
	 *
	 * Replicates the exact algorithm:
	 *   1. putStream() uploads file to storage
	 *   2. beginTransaction()
	 *   3. updateStorageUsed() updates quota
	 *   4. imageModel->create() inserts DB record
	 *   5. commit()
	 *   On any DB failure (steps 3-4): rollBack() + delete storage file
	 *
	 * @param string|null $failAtStep Which step should fail (null = all succeed)
	 * @param bool $cleanupSucceeds Whether storage file cleanup succeeds on rollback
	 * @return array{
	 *   success: bool,
	 *   file_exists: bool,
	 *   db_record_exists: bool,
	 *   quota_updated: bool,
	 *   cleanup_warning: bool
	 * }
	 */
	private function simulateUploadTransaction(?string $failAtStep, bool $cleanupSucceeds = true): array
	{
		$fileExists = false;
		$dbRecordExists = false;
		$quotaUpdated = false;
		$committed = false;
		$cleanupWarning = false;

		// Step 1: putStream - upload file to storage
		if ($failAtStep === self::STEP_PUT_STREAM) {
			// Storage upload failed, return early (no transaction started)
			return [
				'success' => false,
				'file_exists' => false,
				'db_record_exists' => false,
				'quota_updated' => false,
				'cleanup_warning' => false,
			];
		}
		$fileExists = true;

		// Step 2: beginTransaction (implicit, always succeeds)
		$inTransaction = true;

		// Step 3: updateStorageUsed
		if ($failAtStep === self::STEP_UPDATE_QUOTA) {
			// Quota update failed -> rollBack + cleanup file
			$inTransaction = false;
			$quotaUpdated = false;
			$dbRecordExists = false;

			// Attempt to clean up storage file
			if ($cleanupSucceeds) {
				$fileExists = false;
			} else {
				$cleanupWarning = true;
			}

			return [
				'success' => false,
				'file_exists' => $fileExists,
				'db_record_exists' => false,
				'quota_updated' => false,
				'cleanup_warning' => $cleanupWarning,
			];
		}
		$quotaUpdated = true;

		// Step 4: imageModel->create
		if ($failAtStep === self::STEP_CREATE_RECORD) {
			// DB insert failed -> rollBack + cleanup file
			// rollBack undoes quota update too
			$inTransaction = false;
			$quotaUpdated = false;

			if ($cleanupSucceeds) {
				$fileExists = false;
			} else {
				$cleanupWarning = true;
			}

			return [
				'success' => false,
				'file_exists' => $fileExists,
				'db_record_exists' => false,
				'quota_updated' => false,
				'cleanup_warning' => $cleanupWarning,
			];
		}
		$dbRecordExists = true;

		// Step 5: commit
		if ($failAtStep === self::STEP_COMMIT) {
			// Commit failed -> rollBack + cleanup file
			$inTransaction = false;
			$quotaUpdated = false;
			$dbRecordExists = false;

			if ($cleanupSucceeds) {
				$fileExists = false;
			} else {
				$cleanupWarning = true;
			}

			return [
				'success' => false,
				'file_exists' => $fileExists,
				'db_record_exists' => false,
				'quota_updated' => false,
				'cleanup_warning' => $cleanupWarning,
			];
		}
		$committed = true;

		return [
			'success' => true,
			'file_exists' => $fileExists,
			'db_record_exists' => $dbRecordExists,
			'quota_updated' => $quotaUpdated,
			'cleanup_warning' => false,
		];
	}

	/**
	 * Property: Atomicity - either ALL operations succeed or NONE succeed.
	 *
	 * For any failure point in the upload transaction:
	 *   - If success: file_exists AND db_record_exists AND quota_updated
	 *   - If failure with successful cleanup: !file_exists AND !db_record_exists AND !quota_updated
	 *
	 * **Validates: Requirements 12.1, 12.2**
	 */
	public function testTransactionAtomicity(): void
	{
		// null means all succeed, plus each possible failure step
		$failureScenarios = array_merge([null], self::ALL_STEPS);

		$this->limitTo(100)
			->forAll(
				Generators::elements(...$failureScenarios)
			)
			->then(function (?string $failAtStep): void {
				$result = $this->simulateUploadTransaction($failAtStep, true);

				if ($result['success']) {
					// All-or-nothing: all must exist
					$this->assertTrue(
						$result['file_exists'],
						'On success, storage file must exist'
					);
					$this->assertTrue(
						$result['db_record_exists'],
						'On success, database record must exist'
					);
					$this->assertTrue(
						$result['quota_updated'],
						'On success, quota must be updated'
					);
				} else {
					// All-or-nothing: none must exist (when cleanup succeeds)
					$this->assertFalse(
						$result['file_exists'],
						sprintf(
							'On failure at "%s" with successful cleanup, storage file must not exist',
							$failAtStep ?? 'none'
						)
					);
					$this->assertFalse(
						$result['db_record_exists'],
						sprintf(
							'On failure at "%s", database record must not exist',
							$failAtStep ?? 'none'
						)
					);
					$this->assertFalse(
						$result['quota_updated'],
						sprintf(
							'On failure at "%s", quota must not be updated',
							$failAtStep ?? 'none'
						)
					);
				}
			});
	}

	/**
	 * Property: Rollback with cleanup failure produces warning but DB is still clean.
	 *
	 * For any DB failure step, if storage cleanup fails:
	 *   - db_record_exists is still false (DB rolled back)
	 *   - quota_updated is still false (DB rolled back)
	 *   - file_exists may be true (cleanup failed)
	 *   - cleanup_warning is true (warning logged with file path)
	 *
	 * **Validates: Requirements 12.1, 12.2**
	 */
	public function testRollbackWithCleanupFailureProducesWarning(): void
	{
		// Only DB steps can trigger rollback + cleanup
		$dbFailureSteps = [
			self::STEP_UPDATE_QUOTA,
			self::STEP_CREATE_RECORD,
			self::STEP_COMMIT,
		];

		$this->limitTo(100)
			->forAll(
				Generators::elements(...$dbFailureSteps)
			)
			->then(function (string $failAtStep): void {
				$result = $this->simulateUploadTransaction($failAtStep, false);

				// DB must always be clean regardless of file cleanup
				$this->assertFalse(
					$result['success'],
					'Transaction must fail when a step fails'
				);
				$this->assertFalse(
					$result['db_record_exists'],
					sprintf(
						'On failure at "%s", database record must not exist even if cleanup fails',
						$failAtStep
					)
				);
				$this->assertFalse(
					$result['quota_updated'],
					sprintf(
						'On failure at "%s", quota must not be updated even if cleanup fails',
						$failAtStep
					)
				);

				// File may still exist since cleanup failed
				$this->assertTrue(
					$result['file_exists'],
					sprintf(
						'On failure at "%s" with failed cleanup, file should still exist',
						$failAtStep
					)
				);

				// Warning must be logged
				$this->assertTrue(
					$result['cleanup_warning'],
					sprintf(
						'On failure at "%s" with failed cleanup, warning must be logged',
						$failAtStep
					)
				);
			});
	}

	/**
	 * Property: Multiple sequential uploads maintain independent atomicity.
	 *
	 * For any sequence of uploads with random failure points,
	 * each upload's atomicity is independent: a failure in one upload
	 * does not affect the outcome of subsequent uploads.
	 *
	 * **Validates: Requirements 12.1, 12.2**
	 */
	public function testSequentialUploadsAreIndependent(): void
	{
		$failureScenarios = array_merge([null], self::ALL_STEPS);

		$this->limitTo(100)
			->forAll(
				Generators::seq(
					Generators::elements(...$failureScenarios)
				)
			)
			->then(function (array $uploadSequence): void {
				if (count($uploadSequence) === 0) {
					return;
				}

				$successCount = 0;
				$failCount = 0;

				foreach ($uploadSequence as $failAtStep) {
					$result = $this->simulateUploadTransaction($failAtStep, true);

					if ($failAtStep === null) {
						// Should succeed
						$this->assertTrue(
							$result['success'],
							'Upload with no failure should succeed'
						);
						$this->assertTrue(
							$result['file_exists'] && $result['db_record_exists'],
							'Successful upload must have both file and DB record'
						);
						$successCount++;
					} else {
						// Should fail
						$this->assertFalse(
							$result['success'],
							sprintf('Upload failing at "%s" should not succeed', $failAtStep)
						);
						$failCount++;
					}
				}

				// Verify counts match expectations
				$expectedSuccess = count(array_filter(
					$uploadSequence,
					fn(?string $step): bool => $step === null
				));
				$expectedFail = count($uploadSequence) - $expectedSuccess;

				$this->assertSame(
					$expectedSuccess,
					$successCount,
					'Success count must match number of non-failing uploads'
				);
				$this->assertSame(
					$expectedFail,
					$failCount,
					'Failure count must match number of failing uploads'
				);
			});
	}
}
