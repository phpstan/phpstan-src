<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\Type\UnionTypeClassConstantReflection;
use PHPStan\Reflection\Type\UnionTypeMethodReflection;
use PHPStan\Reflection\Type\UnionTypePropertyReflection;

/**
 * The member of a union the scope cannot access, to name in the error:
 * the union's own visibility and declaring class come from its most
 * restrictive member, which is not always the one the scope is denied.
 */
final class InaccessibleClassMemberFinder
{

	public static function findMethod(Scope $scope, ExtendedMethodReflection $methodReflection): ExtendedMethodReflection
	{
		if (!$methodReflection instanceof UnionTypeMethodReflection) {
			return $methodReflection;
		}

		foreach ($methodReflection->getMethods() as $memberMethodReflection) {
			if (!$scope->canCallMethod($memberMethodReflection)) {
				return self::findMethod($scope, $memberMethodReflection);
			}
		}

		return $methodReflection;
	}

	public static function findProperty(Scope $scope, ExtendedPropertyReflection $propertyReflection, bool $write): ExtendedPropertyReflection
	{
		if (!$propertyReflection instanceof UnionTypePropertyReflection) {
			return $propertyReflection;
		}

		foreach ($propertyReflection->getProperties() as $memberPropertyReflection) {
			$canAccess = $write ? $scope->canWriteProperty($memberPropertyReflection) : $scope->canReadProperty($memberPropertyReflection);
			if (!$canAccess) {
				return self::findProperty($scope, $memberPropertyReflection, $write);
			}
		}

		return $propertyReflection;
	}

	public static function findConstant(Scope $scope, ClassConstantReflection $constantReflection): ClassConstantReflection
	{
		if (!$constantReflection instanceof UnionTypeClassConstantReflection) {
			return $constantReflection;
		}

		foreach ($constantReflection->getConstants() as $memberConstantReflection) {
			if (!$scope->canAccessConstant($memberConstantReflection)) {
				return self::findConstant($scope, $memberConstantReflection);
			}
		}

		return $constantReflection;
	}

}
