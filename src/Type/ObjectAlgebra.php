<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use Traversable;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;

/**
 * Intersection of an object type with a type that determines the type arguments
 * of its generic class, like CacheableQuery & Query<string> being
 * CacheableQuery<string> when CacheableQuery<T> implements Query<T>: the
 * tryIntersect() of ObjectType.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ObjectAlgebra.cpp')]
final class ObjectAlgebra
{

	/** @see Type::tryIntersect() */
	public static function tryIntersect(ObjectType $type, Type $otherType): ?Type
	{
		// either side can be the generic class, and it takes its type arguments
		// before a subtraction of the other side is applied to it
		$determinedType = self::withDeterminedTypeArguments($type, $otherType);
		if ($determinedType !== null) {
			return TypeCombinator::intersect($determinedType, $otherType);
		}

		if ($otherType instanceof ObjectType) { // @phpstan-ignore phpstanApi.instanceofType
			$determinedOtherType = self::withDeterminedTypeArguments($otherType, $type);
			if ($determinedOtherType !== null) {
				return TypeCombinator::intersect($type, $determinedOtherType);
			}
		}

		return SubtractionAlgebra::tryIntersect($type, $otherType);
	}

	/**
	 * $type with the type arguments that $ancestorType determines in place of
	 * the ones it leaves open: its star projections, or every argument of the
	 * class written alone. An argument of the class alone that stays open is
	 * its bound when that is mixed, which the class alone is accepted as too;
	 * any other bound keeps the class alone. Null when nothing is determined.
	 */
	private static function withDeterminedTypeArguments(ObjectType $type, Type $ancestorType): ?Type
	{
		if ($type instanceof TemplateType || $ancestorType instanceof UnionType) {
			return null;
		}

		$classReflection = $type->getClassReflection();
		if ($classReflection === null || !$classReflection->isGeneric()) {
			return null;
		}

		$typeArguments = $type instanceof GenericObjectType ? $type->getTypes() : null; // @phpstan-ignore phpstanApi.instanceofType
		$variances = $type instanceof GenericObjectType ? $type->getVariances() : []; // @phpstan-ignore phpstanApi.instanceofType
		if ($typeArguments !== null) {
			$hasStarProjection = false;
			foreach ($variances as $variance) {
				if (!$variance->bivariant()) {
					continue;
				}

				$hasStarProjection = true;
				break;
			}
			if (!$hasStarProjection) {
				return null;
			}
		}

		$knownClassReflections = $ancestorType->getObjectClassReflections();
		$fromIterable = false;
		if ($knownClassReflections === [] && $ancestorType->isIterable()->yes() && !$ancestorType->isObject()->no()) {
			// the objects among iterable<K, V> are Traversable<K, V>
			$knownClassReflections = (new GenericObjectType(Traversable::class, [$ancestorType->getIterableKeyType(), $ancestorType->getIterableValueType()]))->getObjectClassReflections();
			$fromIterable = true;
		}

		$templateTypes = $classReflection->getTemplateTypeMap()->getTypes();
		$typeMap = [];
		$determinedVariances = [];
		$starTypes = [];
		foreach ($knownClassReflections as $knownClassReflection) {
			[$determinedTypes, $callSiteVariances] = $classReflection->inferTemplateTypesFromAncestor($knownClassReflection);
			foreach ($determinedTypes as $name => $determinedType) {
				if ($callSiteVariances[$name]->bivariant()) {
					// a star projection leaves an open argument as it is, and makes the class alone a star projection
					if ($typeArguments === null) {
						$starTypes[$name] = $determinedType;
					}
					continue;
				}
				if ($fromIterable && $typeArguments === null && $determinedType instanceof MixedType && !$determinedType instanceof TemplateType) {
					// iterable<mixed, mixed> holds every Traversable, so its mixed tells
					// the class alone nothing it does not stand for already
					continue;
				}

				$templateType = $templateTypes[$name] ?? null;
				if ($fromIterable && (!$templateType instanceof TemplateType || !$templateType->getVariance()->covariant())) {
					// iterable<Foo> holds SplObjectStorage<Bar> for every Bar that is a Foo,
					// and Foo<X> in a PHPDoc stands for Foo&iterable<X>, which stays as it is
					continue;
				}

				// Foo<covariant X> holds every Foo<Y> whose Y is an X, so the argument keeps
				// that call-site variance unless the template already has it
				$determinedVariance = $callSiteVariances[$name];
				if ($templateType instanceof TemplateType && $templateType->getVariance()->equals($determinedVariance)) {
					$determinedVariance = TemplateTypeVariance::createInvariant();
				}

				if (!array_key_exists($name, $typeMap)) {
					$typeMap[$name] = $determinedType;
					$determinedVariances[$name] = $determinedVariance;
					continue;
				}

				// several positions determine the argument exactly unless their variances agree
				$typeMap[$name] = TypeCombinator::union($typeMap[$name], $determinedType);
				if ($determinedVariances[$name]->equals($determinedVariance)) {
					continue;
				}

				$determinedVariances[$name] = TemplateTypeVariance::createInvariant();
			}
		}
		// another position that determines the argument narrows the star projection to it
		$typeMap += $starTypes;
		$determinedVariances += array_fill_keys(array_keys($starTypes), TemplateTypeVariance::createBivariant());
		if ($typeMap === []) {
			return null;
		}

		$types = [];
		$newVariances = [];
		$determinesOpenArgument = false;
		$i = 0;
		foreach ($classReflection->getTemplateTypeMap()->resolveToBounds()->getTypes() as $name => $boundType) {
			$variance = $variances[$i] ?? TemplateTypeVariance::createInvariant();
			$isOpen = $typeArguments === null || $variance->bivariant();
			if ($isOpen && array_key_exists($name, $typeMap)) {
				$types[] = $typeMap[$name];
				$newVariances[] = $determinedVariances[$name];
				$determinesOpenArgument = true;
			} elseif ($typeArguments !== null) {
				$types[] = $typeArguments[$i];
				$newVariances[] = $variance;
			} elseif (!$boundType instanceof MixedType) {
				// raw Foo is accepted as any Foo<X>, and so is a mixed type argument,
				// but any other bound is checked like an argument the type gave
				return null;
			} else {
				$types[] = $boundType;
				$newVariances[] = TemplateTypeVariance::createInvariant();
			}
			$i++;
		}
		if (!$determinesOpenArgument) {
			return null;
		}

		$determinedType = new GenericObjectType($classReflection->getName(), $types, variances: $newVariances);
		$subtractedType = $type->getSubtractedType();
		if ($subtractedType === null) {
			return $determinedType;
		}

		return TypeCombinator::remove($determinedType, $subtractedType);
	}

}
