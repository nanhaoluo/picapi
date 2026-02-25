<?php
// Feature: code-quality-optimization, Property 1: User 类型判断方法一致性

declare(strict_types=1);

namespace Tests\Property;

use App\Models\User;
use Eris\TestTrait;
use Eris\Generators;
use PHPUnit\Framework\TestCase;

/**
 * Property 1: User 类型判断方法一致性
 *
 * Validates: Requirements 1.1, 1.2, 1.3, 1.5
 */
class UserTypeConsistencyTest extends TestCase
{
	use TestTrait;

	/**
	 * Generator: random user array with is_account (0/1) and role (admin/user/null)
	 */
	private function userArrayGenerator(): \Eris\Generator
	{
		return Generators::map(
			function (array $tuple): array {
				[$isAccount, $role] = $tuple;
				$user = ['is_account' => $isAccount];
				if ($role !== null) {
					$user['role'] = $role;
				}
				return $user;
			},
			Generators::tuple(
				Generators::elements(0, 1),
				Generators::elements('admin', 'user', null)
			)
		);
	}

	/**
	 * Property: isAccount() and isCategory() are logical inverses for non-null input.
	 *
	 * For any non-null user array:
	 *   isAccount($user) === !isCategory($user)
	 *
	 * **Validates: Requirements 1.1, 1.3**
	 */
	public function testIsAccountAndIsCategoryAreLogicalInverses(): void
	{
		$this->limitTo(100)
			->forAll($this->userArrayGenerator())
			->then(function (array $user): void {
				$isAccount = User::isAccount($user);
				$isCategory = User::isCategory($user);

				$this->assertNotSame(
					$isAccount,
					$isCategory,
					sprintf(
						'isAccount(%s) and isCategory() must be logical inverses. Got isAccount=%s, isCategory=%s',
						json_encode($user),
						$isAccount ? 'true' : 'false',
						$isCategory ? 'true' : 'false'
					)
				);
			});
	}

	/**
	 * Property: isAdmin() returns true only when role === 'admin'.
	 *
	 * For any non-null user array:
	 *   isAdmin($user) === true  iff  $user['role'] === 'admin'
	 *
	 * **Validates: Requirements 1.2**
	 */
	public function testIsAdminOnlyTrueWhenRoleIsAdmin(): void
	{
		$this->limitTo(100)
			->forAll($this->userArrayGenerator())
			->then(function (array $user): void {
				$isAdmin = User::isAdmin($user);
				$expectedAdmin = ($user['role'] ?? '') === 'admin';

				$this->assertSame(
					$expectedAdmin,
					$isAdmin,
					sprintf(
						'isAdmin(%s) should be %s but got %s',
						json_encode($user),
						$expectedAdmin ? 'true' : 'false',
						$isAdmin ? 'true' : 'false'
					)
				);
			});
	}

	/**
	 * Property: All three methods return false for null input.
	 *
	 * isAccount(null) === false
	 * isAdmin(null) === false
	 * isCategory(null) === false
	 *
	 * **Validates: Requirements 1.5**
	 */
	public function testNullInputReturnsFalse(): void
	{
		$this->assertFalse(
			User::isAccount(null),
			'isAccount(null) must return false'
		);
		$this->assertFalse(
			User::isAdmin(null),
			'isAdmin(null) must return false'
		);
		$this->assertFalse(
			User::isCategory(null),
			'isCategory(null) must return false'
		);
	}
}
