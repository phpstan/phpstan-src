<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PHPStan\Analyser\AnalysedFileDependencyCollector;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\TrinaryLogic;
use function sprintf;
use function strtolower;

/**
 * In a closed project, whether a too-wide type of a member that can be overridden is reported
 * depends on the members overriding it, wherever they are. The rules emit the members of the type
 * the member uses itself with emitDeclaration(), and the members of the types of the overridden members
 * an overriding member uses with emitUsage(). TooWideTypeInOverridableMemberRule reports the members
 * of the type nobody uses.
 */
#[AutowiredService]
final class OverridableMemberHelper
{

	public const KIND_RETURN = 'return';
	public const KIND_THROWS = 'throws';
	public const KIND_PARAMETER_OUT = 'paramOut';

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

	public static function getMethodKey(string $methodName): string
	{
		return strtolower($methodName);
	}

	public static function getPropertyHookKey(string $propertyName, string $hookName): string
	{
		return sprintf('$%s::%s', $propertyName, $hookName);
	}

	/**
	 * The methods of the parent classes with a body the method overrides.
	 * Constructors are not overridden, a class calls the constructor of its parent class explicitly.
	 *
	 * @return list<ExtendedMethodReflection>
	 */
	public function findOverriddenMethods(ClassReflection $classReflection, string $methodName): array
	{
		if (strtolower($methodName) === '__construct') {
			return [];
		}

		$methods = [];
		foreach ($classReflection->getParents() as $parentClass) {
			if (!$parentClass->hasNativeMethod($methodName)) {
				continue;
			}

			$method = $parentClass->getNativeMethod($methodName);
			$isAbstract = $method->isAbstract();
			if (
				$method->getDeclaringClass()->getName() !== $parentClass->getName()
				|| $method->isPrivate()
				|| $isAbstract === true
				|| ($isAbstract instanceof TrinaryLogic && $isAbstract->yes())
			) {
				continue;
			}

			$methods[] = $method;
		}

		return $methods;
	}

	/**
	 * The properties of the parent classes with the hook the property hook overrides.
	 *
	 * @param 'get'|'set' $hookName
	 * @return list<ExtendedPropertyReflection>
	 */
	public function findOverriddenPropertyHooks(ClassReflection $classReflection, string $propertyName, string $hookName): array
	{
		$properties = [];
		foreach ($classReflection->getParents() as $parentClass) {
			if (!$parentClass->hasNativeProperty($propertyName)) {
				continue;
			}

			$property = $parentClass->getNativeProperty($propertyName);
			if (
				$property->getDeclaringClass()->getName() !== $parentClass->getName()
				|| $property->isPrivate()
				|| !$property->hasHook($hookName)
			) {
				continue;
			}

			$properties[] = $property;
		}

		return $properties;
	}

	/**
	 * @param self::KIND_* $kind
	 * @param list<int> $usedMembers the members of the type the member uses itself
	 * @param list<array{string, string, string|null}> $memberErrors message, identifier and tip for each member of the type
	 * @param string|null $usedMembersTip tip for the errors with %s for the used members, or void
	 * @param list<string> $memberDescriptions the members of the type in $usedMembersTip
	 */
	public function emitDeclaration(
		Scope&CollectedDataEmitter $scope,
		string $kind,
		string $className,
		string $memberKey,
		int $slot,
		int $line,
		array $usedMembers,
		array $memberErrors,
		?string $usedMembersTip = null,
		array $memberDescriptions = [],
	): void
	{
		$file = null;
		$fileDescription = null;
		if ($scope->isInTrait()) {
			$file = $scope->getTraitReflection()->getFileName();
			$fileDescription = $scope->getFileDescription();
		}

		// whether the member is reported depends on the classes extending it, which can be anywhere
		$scope->emitCollectedData(AnalysedFileDependencyCollector::class, null);
		$scope->emitCollectedData(TooWideTypeInOverridableMemberCollector::class, [
			'kind' => $kind,
			'class' => $className,
			'member' => $memberKey,
			'slot' => $slot,
			'file' => $file,
			'fileDescription' => $fileDescription,
			'line' => $line,
			'used' => $usedMembers,
			'errors' => $memberErrors,
			'usedMembersTip' => $usedMembersTip,
			'memberDescriptions' => $memberDescriptions,
		]);
	}

	/**
	 * @param self::KIND_* $kind
	 * @param list<int> $usedMembers the members of the type of the overridden member the overriding member uses
	 */
	public function emitUsage(
		CollectedDataEmitter $scope,
		string $kind,
		string $overriddenClassName,
		string $overriddenMemberKey,
		int $slot,
		array $usedMembers,
	): void
	{
		$scope->emitCollectedData(TypeUsedInOverridingMemberCollector::class, [
			'kind' => $kind,
			'class' => $overriddenClassName,
			'member' => $overriddenMemberKey,
			'slot' => $slot,
			'used' => $usedMembers,
		]);
	}

}
