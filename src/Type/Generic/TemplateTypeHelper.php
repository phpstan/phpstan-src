<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\HasMethodType;
use PHPStan\Type\Accessory\HasPropertyType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NarrowedSubjectType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_keys;
use function count;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TemplateTypeHelper.cpp')]
final class TemplateTypeHelper
{

	/**
	 * Replaces template types with standin types
	 */
	public static function resolveTemplateTypes(
		Type $type,
		TemplateTypeMap $standins,
		TemplateTypeVarianceMap $callSiteVariances,
		TemplateTypeVariance $positionVariance,
		bool $keepErrorTypes = false,
	): Type
	{
		if (!$type->hasTemplateOrLateResolvableType()) {
			return $type;
		}

		return TypeTraverser::map($type, self::createResolveTemplateTypesCallback(
			$standins,
			$type->getReferencedTemplateTypes($positionVariance),
			$callSiteVariances,
			$keepErrorTypes,
		));
	}

	/**
	 * @param list<TemplateTypeReference> $references
	 * @return callable(Type, callable(Type): Type): Type
	 */
	private static function createResolveTemplateTypesCallback(
		TemplateTypeMap $standins,
		array $references,
		TemplateTypeVarianceMap $callSiteVariances,
		bool $keepErrorTypes,
	): callable
	{
		$callback = static function (Type $type, callable $traverse) use ($standins, $references, $callSiteVariances, $keepErrorTypes, &$callback): Type {
			// a generic callable like Closure<T>(T): T declares its own templates, which
			// shadow the ones being resolved: identity(identity(...)) resolves identity's T
			// to the closure, but the T the closure declares stays its own
			if ($type instanceof ParametersAcceptor) {
				$innerStandins = $standins;
				foreach (array_keys($type->getTemplateTypeMap()->getTypes()) as $name) {
					$innerStandins = $innerStandins->unsetType($name);
				}
				if ($innerStandins !== $standins) {
					return TypeTraverser::map($type, self::createResolveTemplateTypesCallback($innerStandins, $references, $callSiteVariances, $keepErrorTypes));
				}
			}

			// the template an array key declares stands only for what the keys of that array are,
			// whatever other template shares its name - see ArrayKeyTemplateHelper
			if ($type instanceof TemplateType && !$type instanceof NarrowedSubjectType && !$type->isArgument() && !$type->getScope()->isArrayKey()) {
				$newType = $standins->getType($type->getName());

				$variance = TemplateTypeVariance::createInvariant();
				foreach ($references as $reference) {
					// this uses identity to distinguish between different occurrences of the same template type
					// see https://github.com/phpstan/phpstan-src/pull/2485#discussion_r1328555397 for details
					if ($reference->getType() === $type) {
						$variance = $reference->getPositionVariance();
						break;
					}
				}

				if ($newType === null) {
					return $traverse($type);
				}

				// the template type standing in for itself, e.g. in the class that declares it,
				// keeps the bound narrowed at this occurrence, like `int|string` of a `K of int|string|object`
				// in the key of `array<K, V>`
				if (
					$newType instanceof TemplateType
					&& $newType->getName() === $type->getName()
					&& $newType->getScope()->equals($type->getScope())
				) {
					return $traverse($newType->isArgument() ? $type->toArgument() : $type);
				}

				if ($newType instanceof ErrorType && !$keepErrorTypes) {
					// the templates in the fallback resolve too, so V of T falls back
					// to what T resolves to, not to T itself
					return TypeTraverser::map($type->getDefault() ?? $type->getBound(), $callback);
				}

				if ($variance->covariant()) {
					// a bare unresolved argument read out of the object (Foo<T>::get(): T)
					// is a derived value - see UnresolvedTemplateArgumentType::unwrapBare()
					$newType = UnresolvedTemplateArgumentType::unwrapBare($newType);
				}

				$callSiteVariance = $callSiteVariances->getVariance($type->getName());
				if ($callSiteVariance === null || $callSiteVariance->invariant()) {
					return $newType;
				}

				if (!$callSiteVariance->covariant() && $variance->covariant()) {
					return $traverse($type->getBound());
				}

				if (!$callSiteVariance->contravariant() && $variance->contravariant()) {
					return new NonAcceptingNeverType();
				}

				return $newType;
			}

			return $traverse($type);
		};

		return $callback;
	}

	public static function resolveToDefaults(Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			while ($type instanceof TemplateType) {
				// the bound of `T of Comparable<T>` contains T again
				if ($type instanceof TemplateSelfReferenceType) {
					return $type;
				}
				$type = $type->getDefault() ?? $type->getBound();
			}

			return $traverse($type);
		});
	}

	public static function resolveToBounds(Type $type): Type
	{
		return TypeTraverser::mapMemoized($type, static function (Type $type, callable $traverse): Type {
			while ($type instanceof TemplateType) {
				// the bound of `T of Comparable<T>` contains T again
				if ($type instanceof TemplateSelfReferenceType) {
					return $type;
				}
				$type = $type->getBound();
			}

			return $traverse($type);
		});
	}

	/**
	 * @template T of Type
	 * @param T $type
	 * @return T
	 */
	public static function toArgument(Type $type): Type
	{
		$ownedTemplates = [];

		/** @var T */
		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$ownedTemplates): Type {
			if ($type instanceof ParametersAcceptor) {
				$templateTypeMap = $type->getTemplateTypeMap();

				foreach ($type->getParameters() as $parameter) {
					$parameterType = $parameter->getType();
					if (!($parameterType instanceof TemplateType) || !$templateTypeMap->hasType($parameterType->getName())) {
						continue;
					}

					$ownedTemplates[] = $parameterType;
				}

				$returnType = $type->getReturnType();

				if ($returnType instanceof TemplateType && $templateTypeMap->hasType($returnType->getName())) {
					$ownedTemplates[] = $returnType;
				}
			}

			foreach ($ownedTemplates as $ownedTemplate) {
				if ($ownedTemplate === $type) {
					return $traverse($type);
				}
			}

			if ($type instanceof TemplateType) {
				// templates declared by a callable<T>(...)/Closure<T>(...) type in the signature
				// belong to the callable value, not to the entered function
				if ($type->getScope()->getClassName() === null && $type->getScope()->getFunctionName() === null) {
					return $traverse($type);
				}

				return $traverse($type->toArgument());
			}

			return $traverse($type);
		});
	}

	/**
	 * Drops the "exactly this class" flavour of `new Foo()` from every object type inside $type.
	 *
	 * An inferred template argument is substituted into written PHPDoc types and compared
	 * against them. No written type can carry the flavour, so an argument that kept it would
	 * never match one - https://github.com/phpstan/phpstan/issues/15166.
	 */
	public static function removeFinalByKeywordOverrides(Type $type): Type
	{
		// holds no object type, and the traversal would return it as it is
		if ($type->isConstantScalarValue()->yes()) {
			return $type;
		}

		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof ObjectType) {
				$type = $type->withoutFinalByKeywordOverride();
			}

			return $traverse($type);
		});
	}

	/**
	 * Drops what property_exists() and method_exists() found (`Foo&hasProperty(bar)`) from every
	 * intersection inside $type.
	 *
	 * No written type can say that a property or a method is present, so a type argument
	 * that kept it would never match an invariant one that is written.
	 */
	public static function removeMemberPresence(Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof IntersectionType && !$type instanceof TemplateType) {
				$kept = [];
				foreach ($type->getTypes() as $innerType) {
					if ($innerType instanceof HasPropertyType || $innerType instanceof HasMethodType) {
						continue;
					}

					$kept[] = $innerType;
				}

				if ($kept === []) {
					return new MixedType();
				}

				if (count($kept) < count($type->getTypes())) {
					return $traverse(TypeCombinator::intersect(...$kept));
				}
			}

			return $traverse($type);
		});
	}

	public static function generalizeInferredTemplateType(TemplateType $templateType, Type $type): Type
	{
		if (!$templateType->getVariance()->covariant()) {
			$isArrayKey = $templateType->getBound()->describe(VerbosityLevel::precise()) === '(int|string)';
			if ($type->isScalar()->yes() && $isArrayKey) {
				$type = $type->generalize(GeneralizePrecision::templateArgument());
			} elseif ($type->isConstantValue()->yes() && (!$templateType->getBound()->isScalar()->yes() || $isArrayKey)) {
				$type = $type->generalize(GeneralizePrecision::templateArgument());
			}

			// the order of the keys of an array written in code is as specific as its values
			$type = TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
				if ($type instanceof ConstantArrayType && !$type instanceof TemplateType) {
					$type = $type->forgetKeyOrder();
				}

				return $traverse($type);
			});
		}

		return $type;
	}

}
