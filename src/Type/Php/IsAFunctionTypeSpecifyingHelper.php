<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Type\Type;

#[AutowiredService]
final class IsAFunctionTypeSpecifyingHelper
{

	public function determineType(
		Type $objectOrClassType,
		Type $classType,
		bool $allowString,
		bool $allowSameClass,
	): ?Type
	{
		$result = $classType->toObjectTypeForIsACheck($objectOrClassType, $allowString, $allowSameClass);

		if ($result->type->isSuperTypeOf($objectOrClassType)->yes()) {
			// `getConstantStrings() === []` propagates uncertainty from
			// the input as a whole — preserved from the original
			// `$isUncertain` initial state to keep the false-positive
			// suppression below identical.
			$isUncertain = $result->uncertainty || $classType->getConstantStrings() === [];
			// prevent false-positives
			if ($isUncertain) {
				return null;
			}

			// Foo<*> and raw Foo hold the same objects, but intersecting them keeps raw Foo;
			// a subject that holds fewer, like a PHPDoc subtype, still narrows to the class,
			// because the narrowed type applies to the native type too
			if ($objectOrClassType->isSuperTypeOf($result->type)->yes()) {
				return $objectOrClassType;
			}
		}

		return $result->type;
	}

}
