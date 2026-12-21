<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use PHPStan\Type\ConditionalType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use function array_key_exists;
use function array_keys;
use function array_values;
use function count;

/**
 * Infers template types from parameters with conditional types only after the conditions
 * are decided, so the branch that is not taken does not take part in the inference:
 * `@param ($wrap is true ? list<T> : T) $value` called with `false` infers T from `T` alone.
 *
 * A condition on a parameter is decided by its argument. A condition on a template type,
 * like `(T is int ? U : list<U>)`, is decided by what the other parameters inferred for
 * T, so the parameters are inferred in dependency order: the ones T is inferred from
 * first. A template type inferred only from the condition on itself stays undecided,
 * and both branches take part, as before.
 */
final class ConditionalParameterTypeInference
{

	/** @var array<string, list<string>> template types each parameter's conditions depend on, inferred from other parameters */
	private array $conditionTemplateTypes = [];

	/** @var list<ParameterReflection> */
	private array $order;

	/**
	 * @param array<string, ParameterReflection> $parametersWithArgs parameters that have an argument or a default value, by name
	 */
	public function __construct(array $parametersWithArgs, TemplateTypeMap $templateTypeMap)
	{
		$templateNames = $templateTypeMap->getTypes();

		/** @var array<string, array<string, true>> $mentioned */
		$mentioned = [];
		/** @var array<string, array<string, true>> $inConditions */
		$inConditions = [];
		foreach ($parametersWithArgs as $paramName => $param) {
			$mentioned[$paramName] = self::findTemplateNames($param->getType(), $templateNames, false);
			$inConditions[$paramName] = self::findTemplateNames($param->getType(), $templateNames, true);
		}

		/** @var array<string, array<string, true>> $dependencies */
		$dependencies = [];
		foreach ($inConditions as $paramName => $names) {
			$dependencies[$paramName] = [];
			$this->conditionTemplateTypes[$paramName] = [];
			foreach (array_keys($names) as $name) {
				$inferredElsewhere = false;
				foreach ($mentioned as $otherName => $otherNames) {
					if ($otherName === $paramName || !array_key_exists($name, $otherNames)) {
						continue;
					}

					$dependencies[$paramName][$otherName] = true;
					$inferredElsewhere = true;
				}

				if (!$inferredElsewhere) {
					continue;
				}

				$this->conditionTemplateTypes[$paramName][] = $name;
			}
		}

		$this->order = [];
		foreach (self::sort($dependencies) as $paramName) {
			$this->order[] = $parametersWithArgs[$paramName];
		}
	}

	/**
	 * Whether deciding the conditions in the type can change what is inferred from it:
	 * it has a conditional type, and a template type to infer. The `$column` of Eloquent's
	 * `where()`, `(Closure(($operator is null ? Builder<User> : QueryBuilder)): mixed)|string`,
	 * has no template type left in it, so nothing is inferred from either branch.
	 */
	public static function infersFromConditionalType(Type $type): bool
	{
		if (!$type->hasTemplateOrLateResolvableType()) {
			return false;
		}

		$hasConditionalType = false;
		$hasTemplateType = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$hasConditionalType, &$hasTemplateType): Type {
			if ($hasConditionalType && $hasTemplateType) {
				return $type;
			}

			if ($type instanceof TemplateType) {
				$hasTemplateType = true;
			} elseif ($type instanceof ConditionalType || $type instanceof ConditionalTypeForParameter) {
				$hasConditionalType = true;
			}

			// the template types of a conditional type are in its branches, and a template type has a bound
			return $traverse($type);
		});

		return $hasConditionalType && $hasTemplateType;
	}

	/**
	 * The parameter names, each after the parameters its conditions depend on, otherwise in
	 * declaration order. Parameters whose conditions depend on each other stay in
	 * declaration order.
	 *
	 * @return list<ParameterReflection>
	 */
	public function order(): array
	{
		return $this->order;
	}

	/**
	 * Decides the conditions in $paramType that can be decided now.
	 *
	 * @param array<string, Type> $passedArgs
	 */
	public function resolve(string $paramName, Type $paramType, array $passedArgs, TemplateTypeMap $typeMap): Type
	{
		if (!self::infersFromConditionalType($paramType)) {
			return $paramType;
		}

		// only the conditions the arguments decide; an undecided one stays, so each of its
		// branches infers on its own (see inferTemplateTypes())
		$type = TypeTraverser::map($paramType, static function (Type $type, callable $traverse) use ($passedArgs): Type {
			if (!$type instanceof ConditionalTypeForParameter || !array_key_exists($type->getParameterName(), $passedArgs)) {
				return $traverse($type);
			}

			$isSuperType = $type->getTarget()->isSuperTypeOf($passedArgs[$type->getParameterName()]);
			if ($isSuperType->maybe()) {
				return $traverse($type);
			}

			return $traverse($isSuperType->yes() !== $type->isNegated() ? $type->getIf() : $type->getElse());
		});

		$known = [];
		foreach ($this->conditionTemplateTypes[$paramName] ?? [] as $name) {
			$inferred = $typeMap->getType($name);
			if ($inferred === null || $inferred instanceof ErrorType || $inferred instanceof NeverType) {
				continue;
			}

			$known[$name] = $inferred;
		}
		$knownMap = new TemplateTypeMap($known);

		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($knownMap): Type {
			if (!$type instanceof ConditionalType) {
				return $traverse($type);
			}

			// only the condition is decided, so the branches still infer their template types
			if (!$knownMap->isEmpty()) {
				$type = new ConditionalType(
					self::resolveKnown($type->getSubject(), $knownMap),
					self::resolveKnown($type->getTarget(), $knownMap),
					$type->getIf(),
					$type->getElse(),
					$type->isNegated(),
				);
			}

			if (!$type->isResolvable()) {
				return $traverse($type);
			}

			return $traverse($type->resolve());
		});
	}

	/**
	 * Infers from the decided type. A template type the decided branch does not mention,
	 * like T when an argument for `($mode is 'one' ? T : never)` takes the never branch,
	 * keeps what the undecided type inferred, so the argument is reported against it
	 * instead of the template type becoming unresolvable. A template type it mentions
	 * is inferred from it alone, even when the argument does not match, so
	 * `callable(T, K=)` given `Closure(int, bool)` does not take K from `callable(K)`
	 * in another branch.
	 */
	public static function inferFromDecided(Type $decidedType, Type $argType, TemplateTypeMap $undecidedMap): TemplateTypeMap
	{
		$keptMap = $undecidedMap;
		foreach ($decidedType->getReferencedTemplateTypes(TemplateTypeVariance::createContravariant()) as $reference) {
			$keptMap = $keptMap->unsetType($reference->getType()->getName());
		}

		return self::inferTemplateTypes($decidedType, $argType)->union($keptMap);
	}

	/**
	 * Infers from a parameter type whose top-level conditions may be undecided. An undecided
	 * condition is either branch, so the templates are what the branches the argument may be
	 * infer: `($mode is 'list' ? list<T> : T)` given `array{1}` is T = `1|array{1}`, where
	 * the union of the branches would let `list<T>` take the whole argument. A branch without
	 * templates that takes the argument tells nothing about the other one, as for `T|null`.
	 */
	public static function inferTemplateTypes(Type $type, Type $argType): TemplateTypeMap
	{
		if ($type instanceof ConditionalType && $type->isResolvable()) {
			return self::inferTemplateTypes($type->resolve(), $argType);
		}
		if (!$type instanceof ConditionalType && !$type instanceof ConditionalTypeForParameter) {
			return $type->inferTemplateTypes($argType);
		}

		$branches = [$type->getIf(), $type->getElse()];
		foreach ($branches as $branch) {
			if (!$branch->hasTemplateOrLateResolvableType() && $branch->isSuperTypeOf($argType)->yes()) {
				return TemplateTypeMap::createEmpty();
			}
		}

		$map = null;
		foreach ($branches as $i => $branch) {
			if ($branch->isSuperTypeOf($argType)->no()) {
				continue;
			}

			$branchMap = self::inferTemplateTypes($branch, $argType);
			// what a branch infers must take that branch: `(T is int ? list<T> : T)` given
			// `array{'a'}` does not make T `'a'`, which is no int
			if ($type instanceof ConditionalType && !self::takesBranch($type, $i === 0, $branchMap)) {
				continue;
			}

			$map = $map === null ? $branchMap : $map->union($branchMap);
		}

		// the argument is no branch, so it is reported against what the union of them infers
		return $map ?? $type->inferTemplateTypes($argType);
	}

	private static function takesBranch(ConditionalType $type, bool $if, TemplateTypeMap $branchMap): bool
	{
		$isSuperType = $type->getTarget()->isSuperTypeOf(self::resolveKnown($type->getSubject(), $branchMap));
		$conditionHolds = $if !== $type->isNegated();

		return $conditionHolds ? !$isSuperType->no() : !$isSuperType->yes();
	}

	private static function resolveKnown(Type $type, TemplateTypeMap $known): Type
	{
		return TemplateTypeHelper::resolveTemplateTypes(
			$type,
			$known,
			TemplateTypeVarianceMap::createEmpty(),
			TemplateTypeVariance::createInvariant(),
			true,
		);
	}

	/**
	 * @param array<string, Type> $templateNames
	 * @return array<string, true>
	 */
	private static function findTemplateNames(Type $type, array $templateNames, bool $inConditionsOnly): array
	{
		if (!$type->hasTemplateOrLateResolvableType()) {
			return [];
		}

		$names = [];
		$collect = static function (Type $type, callable $traverse) use ($templateNames, &$names): Type {
			if ($type instanceof TemplateType && array_key_exists($type->getName(), $templateNames)) {
				$names[$type->getName()] = true;
			}

			// a template type traverses into its bound, so `class-string<TFormType>` with
			// `TFormType of FormTypeInterface<TData>` mentions TData too
			return $traverse($type);
		};

		if (!$inConditionsOnly) {
			TypeTraverser::map($type, $collect);
			return $names;
		}

		TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($collect): Type {
			if ($type instanceof ConditionalType) {
				TypeTraverser::map($type->getSubject(), $collect);
				TypeTraverser::map($type->getTarget(), $collect);
			} elseif ($type instanceof ConditionalTypeForParameter) {
				TypeTraverser::map($type->getTarget(), $collect);
			}

			return $traverse($type);
		});

		return $names;
	}

	/**
	 * @param array<string, array<string, true>> $dependencies
	 * @return list<string>
	 */
	private static function sort(array $dependencies): array
	{
		$order = [];
		$emitted = [];
		$remaining = array_keys($dependencies);
		while (count($remaining) > 0) {
			$next = null;
			foreach ($remaining as $i => $paramName) {
				foreach (array_keys($dependencies[$paramName]) as $dependency) {
					if (!array_key_exists($dependency, $emitted)) {
						continue 2;
					}
				}

				$next = $i;
				break;
			}

			// parameters whose conditions depend on each other
			$next ??= 0;

			$order[] = $remaining[$next];
			$emitted[$remaining[$next]] = true;
			unset($remaining[$next]);
			$remaining = array_values($remaining);
		}

		return $order;
	}

}
