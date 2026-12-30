<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use function array_key_exists;
use function array_keys;

/**
 * Whether a private member of a trait is unused depends on all the classes using the trait.
 * PrivateMemberInTraitCollector collects the members and the rules for unused private members emit how each class
 * uses them with emitUsage(). UnusedPrivateMemberInTraitRule reports the members no class uses.
 *
 * In an open project, a class PHPStan does not see can use the trait. Nothing is collected and reported there.
 *
 * @phpstan-type MemberUsage array{read: bool, written: bool, uninitialized: bool}
 */
#[AutowiredService]
final class PrivateMemberInTraitHelper
{

	public const KIND_CONSTANT = 'constant';
	public const KIND_METHOD = 'method';
	public const KIND_PROPERTY = 'property';

	/**
	 * @param 'open'|'closed' $projectType
	 */
	public function __construct(
		#[AutowiredParameter]
		private string $projectType,
	)
	{
	}

	public function isClosedProject(): bool
	{
		return $this->projectType === 'closed';
	}

	/**
	 * A member of the trait without emitted usage counts as used.
	 *
	 * @param self::KIND_* $kind
	 * @param array<string, MemberUsage> $members usages by member name, lowercase for methods
	 */
	public function emitUsage(CollectedDataEmitter $scope, ClassReflection $classReflection, string $kind, array $members): void
	{
		if (!$this->isClosedProject() || $members === []) {
			return;
		}

		$scope->emitCollectedData(PrivateMemberInTraitUsageCollector::class, [
			'class' => $classReflection->getName(),
			'kind' => $kind,
			'members' => $members,
		]);
	}

	/**
	 * emitUsage() for constants and methods, which are either used or not.
	 *
	 * @param self::KIND_CONSTANT|self::KIND_METHOD $kind
	 * @param array<string, mixed> $members
	 * @param array<string, mixed> $unusedMembers
	 */
	public function emitUsed(CollectedDataEmitter $scope, ClassReflection $classReflection, string $kind, array $members, array $unusedMembers): void
	{
		$usages = [];
		foreach (array_keys($members) as $name) {
			$used = !array_key_exists($name, $unusedMembers);
			$usages[$name] = ['read' => $used, 'written' => $used, 'uninitialized' => false];
		}

		$this->emitUsage($scope, $classReflection, $kind, $usages);
	}

}
