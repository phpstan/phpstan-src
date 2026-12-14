<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use Traversable;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function count;

/**
 * Intersection of an object type with a type that determines the type arguments
 * of its generic class, like CacheableQuery & Query<string> being
 * CacheableQuery<string> when CacheableQuery<T> implements Query<T>: the
 * tryIntersect() of ObjectType.
 *
 * @internal
 */
#[ReferencedByTurboExtension(key: 'objectAlgebra')]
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
			$positionVariances = self::getPositionVariances($classReflection, $knownClassReflection);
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

				// read through a covariant position, like Foo<covariant X> or the X of
				// Traversable<int, X>, the argument only bounds the template, which takes
				// that variance at the call site unless it already has it
				$determinedVariance = $positionVariances[$name] ?? TemplateTypeVariance::createInvariant();
				$templateType = $templateTypes[$name] ?? null;
				if ($templateType instanceof TemplateType && $templateType->getVariance()->equals($determinedVariance)) {
					$determinedVariance = TemplateTypeVariance::createInvariant();
				}
				if ($fromIterable && !$determinedVariance->invariant()) {
					// Foo<X> in a PHPDoc stands for Foo&iterable<X>, which stays as it is
					// for SplObjectStorage<TObject>, whose methods take a TObject
					continue;
				}

				$typeMap[$name] = array_key_exists($name, $typeMap) ? TypeCombinator::union($typeMap[$name], $determinedType) : $determinedType;
				// a position that determines the argument exactly wins
				if (array_key_exists($name, $determinedVariances) && $determinedVariances[$name]->invariant()) {
					continue;
				}
				$determinedVariances[$name] = $determinedVariance;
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

	/**
	 * The variance of each position in which the class passes one of its templates
	 * to the ancestor, keyed by the template: the ancestor's call-site variance
	 * there, else the variance of the ancestor's template. A template passed in
	 * an invariant position is invariant.
	 *
	 * @return array<string, TemplateTypeVariance>
	 */
	private static function getPositionVariances(ClassReflection $classReflection, ClassReflection $ancestorClassReflection): array
	{
		$ancestorType = (new GenericObjectType($classReflection->getName(), $classReflection->typeMapToList($classReflection->getTemplateTypeMap())))->getAncestorWithClassName($ancestorClassReflection->getName());
		if ($ancestorType === null) {
			return [];
		}
		$ancestorTypeClassReflections = $ancestorType->getObjectClassReflections();
		if (count($ancestorTypeClassReflections) !== 1) {
			return [];
		}

		$ancestorTemplateTypes = $ancestorClassReflection->getTemplateTypeMap()->getTypes();
		$callSiteVariances = $ancestorClassReflection->getCallSiteVarianceMap()->getVariances();
		$positionVariances = [];
		foreach ($ancestorTypeClassReflections[0]->getActiveTemplateTypeMap()->getTypes() as $ancestorName => $passedType) {
			if (!$passedType instanceof TemplateType) {
				continue;
			}

			$positionVariance = $callSiteVariances[$ancestorName] ?? TemplateTypeVariance::createInvariant();
			$ancestorTemplateType = $ancestorTemplateTypes[$ancestorName] ?? null;
			if ($positionVariance->invariant() && $ancestorTemplateType instanceof TemplateType) {
				$positionVariance = $ancestorTemplateType->getVariance();
			}

			$name = $passedType->getName();
			if (array_key_exists($name, $positionVariances) && $positionVariances[$name]->invariant()) {
				continue;
			}
			$positionVariances[$name] = $positionVariance;
		}

		return $positionVariances;
	}

}
