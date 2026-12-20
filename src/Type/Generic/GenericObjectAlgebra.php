<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ObjectAlgebra;
use PHPStan\Type\ObjectType;
use PHPStan\Type\SubtractionAlgebra;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;
use function strtolower;

/**
 * Union and intersection of a generic object and another object of its class
 * when the two hold each other without being equal, as `Foo<*>` and `Foo`
 * written without type arguments: the tryUnion() and tryIntersect() of
 * GenericObjectType. TypeCombinator would keep whichever of the two it meets
 * in a given position, so these pick one regardless of the order: the class
 * written without type arguments in a union and the generic object in an
 * intersection, and of two generic objects, the one with the union or the
 * intersection of each pair of type arguments.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/GenericObjectAlgebra.cpp')]
final class GenericObjectAlgebra
{

	/** @see Type::tryUnion() */
	public static function tryUnion(GenericObjectType $type, Type $otherType): ?Type
	{
		return SubtractionAlgebra::tryUnion($type, $otherType) ?? self::pickEquivalent($type, $otherType, true);
	}

	/** @see Type::tryIntersect() */
	public static function tryIntersect(GenericObjectType $type, Type $otherType): ?Type
	{
		// a star projection takes the type arguments the other side determines first
		return ObjectAlgebra::tryIntersect($type, $otherType) ?? self::pickEquivalent($type, $otherType, false);
	}

	private static function pickEquivalent(GenericObjectType $type, Type $otherType, bool $union): ?Type
	{
		if (
			!$otherType instanceof ObjectType
			|| $type instanceof TemplateType
			|| $otherType instanceof TemplateType
			|| strtolower($otherType->getClassName()) !== strtolower($type->getClassName())
			// equal operands are left to the rules, which keep either
			|| $type->equals($otherType)
			|| !$otherType->isSuperTypeOf($type)->yes()
			|| !$type->isSuperTypeOf($otherType)->yes()
		) {
			return null;
		}

		if (!$otherType instanceof GenericObjectType) {
			return $union ? $otherType : $type;
		}

		$types = $type->getTypes();
		$otherTypes = $otherType->getTypes();
		$variances = $type->getVariances();
		$otherVariances = $otherType->getVariances();
		if (count($types) !== count($otherTypes)) {
			return null;
		}

		$pickedTypes = [];
		$isOwn = true;
		$isOther = true;
		foreach ($types as $i => $argument) {
			if (!isset($otherTypes[$i])) {
				return null;
			}
			$variance = $variances[$i] ?? TemplateTypeVariance::createInvariant();
			if (!$variance->equals($otherVariances[$i] ?? TemplateTypeVariance::createInvariant())) {
				return null;
			}

			$pickedTypes[$i] = $union
				? TypeCombinator::union($argument, $otherTypes[$i])
				: TypeCombinator::intersect($argument, $otherTypes[$i]);
			$isOwn = $isOwn && $pickedTypes[$i] === $argument;
			$isOther = $isOther && $pickedTypes[$i] === $otherTypes[$i];
		}

		if ($isOwn) {
			return $type;
		}
		if ($isOther) {
			return $otherType;
		}

		return new GenericObjectType($type->getClassName(), $pickedTypes, $type->getSubtractedType(), variances: $variances);
	}

}
