<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use PHPStan\Analyser\OutOfClassScope;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\Reflection\Callables\CallableParametersAcceptor;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\Php\ExtendedDummyParameter;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\CallableAssertionsHelper;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NarrowedSubjectType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use function array_diff_key;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function count;
use function is_int;

#[ReferencedByTurboExtension(key: 'genericParametersAcceptorResolver')]
final class GenericParametersAcceptorResolver
{

	/**
	 * The parameter with the templates that the sibling argument types
	 * determine resolved, for typing a closure passed to it before its own
	 * type is known. A template that also occurs in a non-covariant position
	 * of the parameter (the T in callable(T): T, an accumulator) is fed by
	 * the closure's own return, so it stays unresolved unless
	 * $accumulatorTypes holds a round of its fixed point
	 * (see resolveAccumulatorTemplateTypes()).
	 *
	 * @param array<int|string, Type> $siblingTypes
	 * @param array<string, Type> $accumulatorTypes
	 */
	public static function resolveParameterFromSiblings(array $siblingTypes, ParametersAcceptor $parametersAcceptor, ParameterReflection $parameter, array $accumulatorTypes = []): ParameterReflection
	{
		$parameterType = $parameter->getType();
		if (!$parameterType->hasTemplateOrLateResolvableType()) {
			return $parameter;
		}

		$siblingTemplateTypes = [];
		foreach (self::resolve($siblingTypes, $parametersAcceptor)->getResolvedTemplateTypeMap()->getTypes() as $name => $type) {
			if ($type instanceof ErrorType) {
				continue;
			}
			$siblingTemplateTypes[$name] = $type;
		}
		foreach ($parameterType->getReferencedTemplateTypes(TemplateTypeVariance::createContravariant()) as $reference) {
			if ($reference->getPositionVariance()->covariant()) {
				continue;
			}
			unset($siblingTemplateTypes[$reference->getType()->getName()]);
		}
		$siblingTemplateTypes = array_merge($siblingTemplateTypes, $accumulatorTypes);
		if ($siblingTemplateTypes === []) {
			return $parameter;
		}

		$parameterType = TemplateTypeHelper::resolveTemplateTypes($parameterType, new TemplateTypeMap($siblingTemplateTypes), TemplateTypeVarianceMap::createEmpty(), TemplateTypeVariance::createContravariant());

		return new ExtendedDummyParameter(
			$parameter->getName(),
			$parameterType,
			$parameter->isOptional(),
			$parameter->passedByReference(),
			$parameter->isVariadic(),
			$parameter->getDefaultValue(),
			$parameter instanceof ExtendedParameterReflection ? $parameter->getNativeType() : new MixedType(),
			$parameterType,
			null,
			TrinaryLogic::createMaybe(),
			null,
			[],
			null,
			TrinaryLogic::createNo(),
			TrinaryLogic::createNo(),
		);
	}

	/**
	 * The templates a callable parameter passes to the closure given for it
	 * (the T in callable(T): U) and the templates it receives back from it
	 * (the U), as two sets of template names.
	 *
	 * @return array{array<string, true>, array<string, true>}
	 */
	public static function getCallableTemplateFlow(ParameterReflection $parameter): array
	{
		$parameterType = $parameter->getType();
		if (!$parameterType->hasTemplateOrLateResolvableType()) {
			return [[], []];
		}

		$passed = [];
		$returned = [];
		foreach ($parameterType->getReferencedTemplateTypes(TemplateTypeVariance::createContravariant()) as $reference) {
			$name = $reference->getType()->getName();
			if ($reference->getPositionVariance()->covariant()) {
				$passed[$name] = true;
			} else {
				$returned[$name] = true;
			}
		}

		return [$passed, $returned];
	}

	/**
	 * The accumulators - templates that callable parameters pass to their
	 * closures and receive back from them, as the TCarry in
	 * callable(TCarry, T): TCarry, or the T and U of callable(T): U and
	 * callable(U): T together (see getCallableTemplateFlow()) - each with the
	 * type the argument types determine. Without the closures among $argTypes
	 * this is the seed of the accumulators' fixed point, with the closures
	 * typed by the previous round it is the next round. An accumulator the
	 * arguments do not determine is left out.
	 *
	 * @param array<int|string, Type> $argTypes
	 * @param array<string, true> $accumulators
	 * @return array<string, Type>
	 */
	public static function resolveAccumulatorTemplateTypes(array $argTypes, ParametersAcceptor $parametersAcceptor, array $accumulators): array
	{
		if ($accumulators === []) {
			return [];
		}

		$resolvedTemplateTypeMap = self::resolve($argTypes, $parametersAcceptor)->getResolvedTemplateTypeMap();
		$types = [];
		foreach (array_keys($accumulators) as $name) {
			$type = $resolvedTemplateTypeMap->getType($name);
			if ($type === null || $type instanceof ErrorType) {
				continue;
			}
			$types[$name] = self::isUnresolvableAccumulatorType($type, $parametersAcceptor->getTemplateTypeMap()) ? new MixedType() : $type;
		}

		return $types;
	}

	/**
	 * An accumulator type with an error type, from a closure body that does
	 * not type with the accumulator, or with a template of the called
	 * function itself, which a closure parameter the arguments leave
	 * unresolved returns, cannot be resolved further: it widens to mixed.
	 */
	private static function isUnresolvableAccumulatorType(Type $type, TemplateTypeMap $calleeTemplateTypeMap): bool
	{
		$unresolvable = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($calleeTemplateTypeMap, &$unresolvable): Type {
			if ($type instanceof ErrorType) {
				$unresolvable = true;
			} elseif ($type instanceof TemplateType) {
				$calleeTemplateType = $calleeTemplateTypeMap->getType($type->getName());
				if ($calleeTemplateType instanceof TemplateType && $calleeTemplateType->getScope()->equals($type->getScope())) {
					$unresolvable = true;
				}
			}

			return $unresolvable ? $type : $traverse($type);
		});

		return $unresolvable;
	}

	/**
	 * @api
	 * @param array<int|string, Type> $argTypes
	 */
	public static function resolve(array $argTypes, ParametersAcceptor $parametersAcceptor): ExtendedParametersAcceptor
	{
		if ($parametersAcceptor instanceof ExtendedParametersAcceptor && !$parametersAcceptor instanceof CallableParametersAcceptor) {
			$parametersAcceptor = self::captureUnionArguments($argTypes, $parametersAcceptor) ?? $parametersAcceptor;
		}

		$typeMap = TemplateTypeMap::createEmpty();
		$passedArgs = [];

		$parameters = $parametersAcceptor->getParameters();
		$namedArgTypes = [];
		foreach ($argTypes as $i => $argType) {
			if (is_int($i)) {
				if (isset($parameters[$i])) {
					if ($parameters[$i]->getName() === '') {
						$parameters = self::nameParameters($parameters);
					}
					$namedArgTypes[$parameters[$i]->getName()] = $argType;
					continue;
				}
				if (count($parameters) > 0) {
					$lastParameter = array_last($parameters);
					if ($lastParameter->isVariadic()) {
						$parameterName = $lastParameter->getName();
						if (array_key_exists($parameterName, $namedArgTypes)) {
							$namedArgTypes[$parameterName] = TypeCombinator::union($namedArgTypes[$parameterName], $argType);
							continue;
						}
						$namedArgTypes[$parameterName] = $argType;
					}
				}
				continue;
			}

			$namedArgTypes[$i] = $argType;
		}

		// type predicates of passed callables determine their template types exactly,
		// so they are inferred first and substituted into the parameter types —
		// the remaining template types are then inferred from what is left over,
		// e.g. in partition(iterable<T0|T1> $values, callable(T0|T1): ($value is T0 ? true : false) $predicate)
		// called with iterable<int|string> and is_int(...), T0 becomes int and T1 string
		// null when no passed callable has a type predicate, which is almost always
		$predicateTypeMap = null;
		$callableParameters = [];
		foreach ($parameters as $param) {
			$paramName = $param->getName();
			if (!isset($namedArgTypes[$paramName])) {
				continue;
			}

			$paramType = $param->getType();
			$argType = $namedArgTypes[$paramName];
			// a bare template like the T of T $x, the common case, is no callable with parameters
			if (!$paramType instanceof TemplateType && !$argType->isCallable()->no()) {
				$callableParameters[] = $param;
			}

			$paramPredicateTypeMap = self::inferPredicateTemplateTypes($paramType, $argType);
			if ($paramPredicateTypeMap === null || $paramPredicateTypeMap->isEmpty()) {
				continue;
			}

			$predicateTypeMap = $predicateTypeMap === null ? $paramPredicateTypeMap : $predicateTypeMap->union($paramPredicateTypeMap);
		}

		// null when no generic callable like identity(...) is passed for a callable parameter, which is almost always
		$genericCallables = $callableParameters === [] ? null : self::instantiateGenericCallables($callableParameters, $namedArgTypes, $parametersAcceptor);
		$genericCallableTypeMaps = $genericCallables === null ? [] : $genericCallables[0];

		// null when no parameter has a conditional type, which is almost always
		$conditionalInference = self::createConditionalInference($parameters, $namedArgTypes, $parametersAcceptor->getTemplateTypeMap());
		if ($conditionalInference !== null) {
			// conditions on later parameters are decided by their arguments, so all of them are known up front
			foreach ($parameters as $param) {
				$argType = self::getArgType($param, $namedArgTypes);
				if ($argType === null) {
					continue;
				}

				$passedArgs['$' . $param->getName()] = $argType;
			}
		}

		/** @var array<string, list<Type>> $pinnedTypes */
		$pinnedTypes = [];
		foreach ($conditionalInference === null ? $parameters : $conditionalInference->order() as $param) {
			$argType = self::getArgType($param, $namedArgTypes);
			if ($argType === null) {
				continue;
			}

			$paramName = $param->getName();
			$passedArgs['$' . $paramName] = $argType;
			$paramType = $predicateTypeMap === null ? $param->getType() : self::resolvePredicateTemplateTypes($param->getType(), $predicateTypeMap);
			$paramTypeMap = $genericCallableTypeMaps[$paramName] ?? ($conditionalInference === null ? $paramType->inferTemplateTypes($argType) : ConditionalParameterTypeInference::inferTemplateTypes($paramType, $argType));
			if ($conditionalInference !== null) {
				$decidedParamType = $conditionalInference->resolve($paramName, $paramType, $passedArgs, $typeMap);
				if ($decidedParamType !== $paramType) {
					$paramTypeMap = ConditionalParameterTypeInference::inferFromDecided($decidedParamType, $argType, $paramTypeMap);
					$paramType = $decidedParamType;
				}
			}
			$typeMap = $typeMap->union($paramTypeMap);
			// a bare template refers only to itself, in the parameter's contravariant position, so it never pins
			if (!$paramType instanceof TemplateType) {
				$pinnedTypes = self::collectPinnedTemplateTypes($paramType, $paramTypeMap, $pinnedTypes);
			}
			// otherwise the last map stays alive until the end of resolve() and raises its peak memory
			unset($paramTypeMap);
		}

		if ($predicateTypeMap !== null) {
			$typeMap = $typeMap->union($predicateTypeMap);
		}

		$returnType = $parametersAcceptor->getReturnType();
		if (
			$returnType instanceof ConditionalTypeForParameter
			&& !$returnType->isNegated()
			&& array_key_exists($returnType->getParameterName(), $passedArgs)
		) {
			$paramType = $predicateTypeMap === null ? $returnType->getTarget() : self::resolvePredicateTemplateTypes($returnType->getTarget(), $predicateTypeMap);
			$argType = $passedArgs[$returnType->getParameterName()];
			// the condition binds only the templates the parameters say nothing about, as T in
			// `($id is class-string<T> ? T : mixed)`; T inferred from `T $t` is not widened by
			// what the argument for the condition is, or `($x is T ? …)` would always hold
			$conditionTypeMap = $paramType->inferTemplateTypes($argType);
			foreach (array_keys($typeMap->getTypes()) as $name) {
				$conditionTypeMap = $conditionTypeMap->unsetType($name);
			}
			$typeMap = $typeMap->union($conditionTypeMap);
		}

		$resolvedTemplateTypeMap = new TemplateTypeMap(array_merge(
			$parametersAcceptor->getTemplateTypeMap()->map(static fn (string $name, Type $type): Type => new ErrorType())->getTypes(),
			$typeMap->getTypes(),
			$pinnedTypes === [] ? [] : self::resolvePinnedTemplateTypes($pinnedTypes),
			self::resolveContravariantReturnTemplateTypes($returnType, $typeMap->getUpperBoundTypes()),
		));

		$originalParametersAcceptor = $parametersAcceptor;

		if (!$parametersAcceptor instanceof ExtendedParametersAcceptor) {
			$parametersAcceptor = new ExtendedFunctionVariant(
				$parametersAcceptor->getTemplateTypeMap(),
				$parametersAcceptor->getResolvedTemplateTypeMap(),
				array_map(static fn (ParameterReflection $parameter): ExtendedParameterReflection => new ExtendedDummyParameter(
					$parameter->getName(),
					$parameter->getType(),
					$parameter->isOptional(),
					$parameter->passedByReference(),
					$parameter->isVariadic(),
					$parameter->getDefaultValue(),
					new MixedType(),
					$parameter->getType(),
					null,
					TrinaryLogic::createMaybe(),
					null,
					[],
					null,
					TrinaryLogic::createNo(),
					TrinaryLogic::createNo(),
				), $parametersAcceptor->getParameters()),
				$parametersAcceptor->isVariadic(),
				$returnType,
				$returnType,
				new MixedType(),
				TemplateTypeVarianceMap::createEmpty(),
			);
		}

		if ($genericCallables !== null && $genericCallables[1] !== []) {
			[$parametersAcceptor, $resolvedTemplateTypeMap] = self::bindFreeTemplateTypes($parametersAcceptor, $resolvedTemplateTypeMap, $genericCallables[1]);
		}

		$result = new ResolvedFunctionVariantWithOriginal(
			$parametersAcceptor,
			$resolvedTemplateTypeMap,
			$parametersAcceptor->getCallSiteVarianceMap(),
			$passedArgs,
		);
		if ($originalParametersAcceptor instanceof CallableParametersAcceptor) {
			return new ResolvedFunctionVariantWithCallable(
				$result,
				$originalParametersAcceptor->getThrowPoints(),
				$originalParametersAcceptor->isPure(),
				$originalParametersAcceptor->getImpurePoints(),
				$originalParametersAcceptor->getInvalidateExpressions(),
				$originalParametersAcceptor->getUsedVariables(),
				$originalParametersAcceptor->acceptsNamedArguments(),
				$originalParametersAcceptor->mustUseReturnValue(),
				$originalParametersAcceptor->getAsserts(),
				$originalParametersAcceptor->isStaticClosure(),
			);
		}

		return $result;
	}

	/**
	 * Box<A>|Box<B> passed to an invariant Box<T> has no single T: inferring A|B
	 * gives Box<A|B>, which accepts neither member. Like Kotlin, the template is
	 * captured instead - it stands for one of A and B, not known which - and
	 * approximated by the variance of each place it occurs in:
	 *
	 * - in the parameter the union is passed to and in the return type, an
	 *   invariant argument of a generic object becomes a covariant projection:
	 *   Box<covariant A|B>, which accepts both members and lets the result be
	 *   read but not written,
	 * - a position the call reads from, like the return type T, takes A|B,
	 * - any other position, like a parameter T $value or another Box<T>, takes
	 *   never, as no value is known to be of the captured type.
	 *
	 * A template captured from two arguments, like sameType($boxes, $boxes),
	 * stands for two possibly different types and is not captured.
	 *
	 * @param array<int|string, Type> $argTypes
	 */
	private static function captureUnionArguments(array $argTypes, ExtendedParametersAcceptor $parametersAcceptor): ?ExtendedParametersAcceptor
	{
		$templateTypeMap = $parametersAcceptor->getTemplateTypeMap();
		if ($templateTypeMap->isEmpty()) {
			return null;
		}

		$parameters = $parametersAcceptor->getParameters();
		/** @var array<string, array<int, Type>> $candidates the captured type by the position of each parameter a template could be captured from */
		$candidates = [];
		foreach ($argTypes as $key => $argType) {
			if (!$argType instanceof UnionType || $argType instanceof BenevolentUnionType || $argType instanceof TemplateType) {
				continue;
			}

			$position = self::findParameterPosition($parameters, $key);
			if ($position === null) {
				continue;
			}

			$parameterType = $parameters[$position]->getType();
			if (!$parameterType->hasTemplateOrLateResolvableType()) {
				continue;
			}

			foreach (self::getTemplatesInInvariantSlots($parameterType) as $name => $genericObjects) {
				if (!$templateTypeMap->hasType($name)) {
					continue;
				}

				// only the members that are such an object, not the ones another part of the parameter takes
				$memberTypes = [];
				foreach ($argType->getTypes() as $member) {
					foreach ($genericObjects as $genericObject) {
						$memberType = $genericObject->inferTemplateTypes($member)->getType($name);
						if ($memberType === null) {
							continue;
						}

						$memberTypes[] = $memberType;
					}
				}

				if (!self::disagree($memberTypes)) {
					continue;
				}

				$candidates[$name][$position] = TypeCombinator::union(...$memberTypes);
			}
		}

		/** @var array<string, Type> $capturedTypes */
		$capturedTypes = [];
		/** @var array<int, array<string, true>> $sources the templates captured from the parameter at each position */
		$sources = [];
		foreach ($candidates as $name => $byPosition) {
			if (count($byPosition) !== 1) {
				continue;
			}

			foreach ($byPosition as $position => $capturedType) {
				$capturedTypes[$name] = $capturedType;
				$sources[$position][$name] = true;
			}
		}

		if ($capturedTypes === []) {
			return null;
		}

		$contravariant = TemplateTypeVariance::createContravariant();
		$covariant = TemplateTypeVariance::createCovariant();
		$capturedParameters = [];
		foreach ($parameters as $position => $parameter) {
			$capturedType = self::captureTemplateTypes($parameter->getType(), $contravariant, $capturedTypes, $sources[$position] ?? []);
			$outType = $parameter->getOutType();
			$capturedParameters[] = new ExtendedDummyParameter(
				$parameter->getName(),
				$capturedType,
				$parameter->isOptional(),
				$parameter->passedByReference(),
				$parameter->isVariadic(),
				$parameter->getDefaultValue(),
				$parameter->getNativeType(),
				self::captureTemplateTypes($parameter->getPhpDocType(), $contravariant, $capturedTypes, $sources[$position] ?? []),
				$outType === null ? null : self::captureTemplateTypes($outType, $covariant, $capturedTypes, $capturedTypes),
				$parameter->isImmediatelyInvokedCallable(),
				$parameter->getClosureThisType(),
				$parameter->getAttributes(),
				$parameter->getAllowedConstants(),
				$parameter->isPureUnlessCallableIsImpureParameter(),
				$parameter->isPureUnlessParameterPassedParameter(),
			);
		}

		return new ExtendedFunctionVariant(
			$templateTypeMap,
			$parametersAcceptor->getResolvedTemplateTypeMap(),
			$capturedParameters,
			$parametersAcceptor->isVariadic(),
			self::captureTemplateTypes($parametersAcceptor->getReturnType(), $covariant, $capturedTypes, $capturedTypes),
			self::captureTemplateTypes($parametersAcceptor->getPhpDocReturnType(), $covariant, $capturedTypes, $capturedTypes),
			$parametersAcceptor->getNativeReturnType(),
			$parametersAcceptor->getCallSiteVarianceMap(),
		);
	}

	/**
	 * @param list<ExtendedParameterReflection> $parameters
	 */
	private static function findParameterPosition(array $parameters, int|string $key): ?int
	{
		if (is_int($key)) {
			return isset($parameters[$key]) && !$parameters[$key]->isVariadic() ? $key : null;
		}

		foreach ($parameters as $position => $parameter) {
			if ($parameter->getName() === $key) {
				return $parameter->isVariadic() ? null : $position;
			}
		}

		return null;
	}

	/**
	 * @param array<string, Type> $capturedTypes
	 * @phpstan-assert-if-true TemplateType $type
	 */
	private static function isCapturedTemplate(Type $type, array $capturedTypes): bool
	{
		return $type instanceof TemplateType
			&& !$type instanceof NarrowedSubjectType
			&& !$type->isArgument()
			&& $type->getScope()->getFunctionName() !== null
			&& isset($capturedTypes[$type->getName()]);
	}

	/**
	 * The function templates that are an argument of a generic object in an
	 * invariant slot, like T of Box<T> when Box declares T invariant, with those objects.
	 *
	 * @return array<string, list<GenericObjectType>>
	 */
	private static function getTemplatesInInvariantSlots(Type $type): array
	{
		$names = [];
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$names): Type {
			if ($type instanceof GenericObjectType && !$type instanceof TemplateType) {
				$classReflection = $type->getClassReflection();
				$templateTypes = $classReflection === null ? [] : $classReflection->typeMapToList($classReflection->getTemplateTypeMap());
				$variances = $type->getVariances();
				foreach ($type->getTypes() as $i => $argument) {
					if (
						!$argument instanceof TemplateType
						|| $argument->isArgument()
						|| $argument->getScope()->getFunctionName() === null
						|| !($variances[$i] ?? TemplateTypeVariance::createInvariant())->invariant()
						|| !isset($templateTypes[$i])
						|| !$templateTypes[$i] instanceof TemplateType
						|| !$templateTypes[$i]->getVariance()->invariant()
					) {
						continue;
					}

					$names[$argument->getName()][] = $type;
				}
			}

			return $traverse($type);
		});

		return $names;
	}

	/**
	 * @param list<Type> $types
	 */
	private static function disagree(array $types): bool
	{
		foreach ($types as $type) {
			if (!$type->equals($types[0])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, Type> $capturedTypes
	 * @param array<string, mixed> $projected the captured templates whose invariant arguments of a generic object become covariant projections
	 */
	private static function captureTemplateTypes(Type $type, TemplateTypeVariance $positionVariance, array $capturedTypes, array $projected): Type
	{
		if (!$type->hasTemplateOrLateResolvableType()) {
			return $type;
		}

		// one template object can stand for all its occurrences in a PHPDoc type,
		// each gets its own so that their variances can be told apart by identity
		$type = TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($capturedTypes): Type {
			if (self::isCapturedTemplate($type, $capturedTypes)) {
				return TemplateTypeFactory::create($type->getScope(), $type->getName(), $type->getBound(), $type->getVariance(), $type->getStrategy(), $type->getDefault());
			}

			return $traverse($type);
		});

		// a parameter is read by the call where it is covariant, the return type where it is not contravariant
		$isInput = $positionVariance->contravariant();
		$references = $type->getReferencedTemplateTypes($positionVariance);
		$varianceOf = static function (Type $type) use ($references): TemplateTypeVariance {
			foreach ($references as $reference) {
				if ($reference->getType() === $type) {
					return $reference->getPositionVariance();
				}
			}

			return TemplateTypeVariance::createInvariant();
		};

		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($capturedTypes, $projected, $varianceOf, $isInput): Type {
			if ($type instanceof GenericObjectType && !$type instanceof TemplateType) {
				$arguments = $type->getTypes();
				$variances = $type->getVariances();
				$projectedAny = false;
				foreach ($arguments as $i => $argument) {
					if (!self::isCapturedTemplate($argument, $capturedTypes) || !isset($projected[$argument->getName()]) || !$varianceOf($argument)->invariant()) {
						continue;
					}

					$arguments[$i] = $capturedTypes[$argument->getName()];
					$variances[$i] = TemplateTypeVariance::createCovariant();
					$projectedAny = true;
				}

				if ($projectedAny) {
					foreach (array_keys($arguments) as $i) {
						$variances[$i] ??= TemplateTypeVariance::createInvariant();
					}
					$type = (new GenericObjectType($type->getClassName(), $arguments, $type->getSubtractedType()))->changeVariances($variances);
				}

				return $traverse($type);
			}

			if (self::isCapturedTemplate($type, $capturedTypes)) {
				$variance = $varianceOf($type);
				if ($isInput ? !$variance->covariant() : $variance->contravariant()) {
					return new NonAcceptingNeverType();
				}

				return $capturedTypes[$type->getName()];
			}

			return $traverse($type);
		});
	}

	/**
	 * A generic callable like identity(...) passed for a callable parameter that
	 * mentions the called function's templates, like callable(A): B, is
	 * instantiated in the context of the parameter, not with the templates
	 * themselves (that would leak A out of the call): its templates take the
	 * types the parameter's parameters (and return type) get from the other
	 * arguments, and those the arguments say nothing about stay its own, free
	 * for the result to bind - compose(toList(...), box(...)) is
	 * Closure<T>(T): array{boxed: list<T>}. TypeScript calls this higher order
	 * function type inference.
	 *
	 * Returns what each such argument infers by parameter name and the free
	 * templates by name, renamed apart from the called function's templates
	 * and from the ones the arguments mention.
	 *
	 * @param list<ParameterReflection> $callableParameters the parameters given a callable argument
	 * @param array<string, Type> $namedArgTypes
	 * @return array{array<string, TemplateTypeMap>, array<string, TemplateType>}|null null when no such argument is passed
	 */
	private static function instantiateGenericCallables(array $callableParameters, array $namedArgTypes, ParametersAcceptor $parametersAcceptor): ?array
	{
		$calleeTemplateTypeMap = $parametersAcceptor->getTemplateTypeMap();
		if ($calleeTemplateTypeMap->isEmpty()) {
			return null;
		}

		$genericCallables = [];
		foreach ($callableParameters as $param) {
			$paramName = $param->getName();
			$paramType = $param->getType();
			if (!$paramType->hasTemplateOrLateResolvableType() || $paramType->isCallable()->no()) {
				continue;
			}

			$argAcceptors = $namedArgTypes[$paramName]->getCallableParametersAcceptors(new OutOfClassScope());
			if (
				count($argAcceptors) !== 1
				|| $argAcceptors[0]->getTemplateTypeMap()->isEmpty()
				|| !$argAcceptors[0]->getResolvedTemplateTypeMap()->isEmpty()
			) {
				continue;
			}

			$paramAcceptors = $paramType->getCallableParametersAcceptors(new OutOfClassScope());
			if (count($paramAcceptors) !== 1) {
				continue;
			}

			$genericCallables[$paramName] = [$paramType, $paramAcceptors[0], $argAcceptors[0]];
		}

		if ($genericCallables === []) {
			return null;
		}

		$scope = new OutOfClassScope();
		$usedNames = [];
		foreach (array_keys($calleeTemplateTypeMap->getTypes()) as $name) {
			$usedNames[$name] = true;
		}
		foreach ($namedArgTypes as $paramName => $argType) {
			$ownTemplateTypeMap = isset($genericCallables[$paramName]) ? $genericCallables[$paramName][2]->getTemplateTypeMap() : TemplateTypeMap::createEmpty();
			foreach ($argType->getReferencedTemplateTypes(TemplateTypeVariance::createCovariant()) as $reference) {
				if (self::isTemplateTypeOf($reference->getType(), $ownTemplateTypeMap)) {
					continue;
				}

				$usedNames[$reference->getType()->getName()] = true;
			}
		}

		$contextTypes = [];
		$siblingArgTypes = array_diff_key($namedArgTypes, $genericCallables);
		if ($siblingArgTypes !== []) {
			foreach (self::resolve($siblingArgTypes, $parametersAcceptor)->getResolvedTemplateTypeMap()->getTypes() as $name => $type) {
				if ($type instanceof ErrorType) {
					continue;
				}

				$contextTypes[$name] = $type;
			}
		}

		$typeMaps = [];
		$freeTemplateTypes = [];
		foreach ($genericCallables as $paramName => [$paramType, $paramAcceptor, $argAcceptor]) {
			$contextAcceptor = TemplateTypeHelper::resolveTemplateTypes(
				$paramType,
				new TemplateTypeMap($contextTypes),
				TemplateTypeVarianceMap::createEmpty(),
				TemplateTypeVariance::createContravariant(),
			)->getCallableParametersAcceptors($scope)[0];

			$contextParameterTypes = [];
			foreach ($contextAcceptor->getParameters() as $i => $contextParameter) {
				if (self::referencesTemplateTypeOf($contextParameter->getType(), $calleeTemplateTypeMap)) {
					continue;
				}

				$contextParameterTypes[$i] = $contextParameter->getType();
			}

			$ownTypes = [];
			foreach (self::resolve($contextParameterTypes, $argAcceptor)->getResolvedTemplateTypeMap()->getTypes() as $name => $type) {
				if ($type instanceof ErrorType) {
					continue;
				}

				$ownTypes[$name] = $type;
			}

			// a template the parameters leave open takes what the result is expected to be,
			// as T of identity(...) passed for callable(A): B with B known to be int,
			// but only when that is something the other arguments determine, not the void of callable(A): void
			$contextReturnType = $contextAcceptor->getReturnType();
			if (
				$paramAcceptor->getReturnType()->hasTemplateOrLateResolvableType()
				&& !self::referencesTemplateTypeOf($contextReturnType, $calleeTemplateTypeMap)
			) {
				foreach ($argAcceptor->getReturnType()->inferTemplateTypes($contextReturnType)->getTypes() as $name => $type) {
					if (isset($ownTypes[$name]) || !$argAcceptor->getTemplateTypeMap()->hasType($name)) {
						continue;
					}

					$ownTypes[$name] = $type;
				}
			}

			foreach ($argAcceptor->getTemplateTypeMap()->getTypes() as $name => $templateType) {
				if (isset($ownTypes[$name]) || !$templateType instanceof TemplateType) {
					continue;
				}

				$freeName = $templateType->getName();
				for ($i = 2; isset($usedNames[$freeName]); $i++) {
					$freeName = $templateType->getName() . $i;
				}
				if ($freeName !== $name) {
					$templateType = TemplateTypeFactory::create(
						$templateType->getScope(),
						$freeName,
						$templateType->getBound(),
						$templateType->getVariance(),
						$templateType->getStrategy(),
						$templateType->getDefault(),
					);
				}

				$usedNames[$freeName] = true;
				$freeTemplateTypes[$freeName] = $templateType;
				$ownTypes[$name] = $templateType;
			}

			// resolved like a call with these types, so its conditional return type is decided too
			$ownTypeMap = new TemplateTypeMap($ownTypes);
			$instantiationArgTypes = $contextParameterTypes;
			foreach ($argAcceptor->getParameters() as $i => $parameter) {
				$instantiationArgTypes[$i] ??= TemplateTypeHelper::resolveTemplateTypes($parameter->getType(), $ownTypeMap, TemplateTypeVarianceMap::createEmpty(), TemplateTypeVariance::createContravariant());
			}
			$typeMap = self::inferTemplateTypesFromInstantiatedCallable($paramAcceptor, self::resolve($instantiationArgTypes, $argAcceptor));
			foreach ($typeMap->getTypes() as $name => $type) {
				$contextTypes[$name] ??= $type;
			}
			$typeMaps[$paramName] = $typeMap;
		}

		return [$typeMaps, $freeTemplateTypes];
	}

	/**
	 * What CallableType::inferTemplateTypes() infers from a callable, without
	 * first instantiating it with the parameter's own types - the instantiated
	 * callable's free templates would take the called function's templates.
	 */
	private static function inferTemplateTypesFromInstantiatedCallable(ParametersAcceptor $parameterAcceptor, ParametersAcceptor $instantiatedAcceptor): TemplateTypeMap
	{
		$instantiatedParameters = $instantiatedAcceptor->getParameters();
		$lastInstantiatedParameter = array_last($instantiatedParameters);
		$typeMap = TemplateTypeMap::createEmpty();
		foreach ($parameterAcceptor->getParameters() as $i => $parameter) {
			$parameterType = $parameter->getType();
			if (isset($instantiatedParameters[$i])) {
				$argType = $instantiatedParameters[$i]->getType();
			} elseif ($lastInstantiatedParameter !== null && $lastInstantiatedParameter->isVariadic()) {
				$argType = $lastInstantiatedParameter->getType();
			} elseif ($parameterType instanceof TemplateType) {
				$argType = TemplateTypeHelper::resolveToBounds($parameterType);
			} else {
				$argType = new NeverType();
			}

			$typeMap = $typeMap->union($parameterType->inferTemplateTypes($argType)->swapBounds());
		}

		return $typeMap->union($parameterAcceptor->getReturnType()->inferTemplateTypes($instantiatedAcceptor->getReturnType()));
	}

	/**
	 * The free templates of generic callables passed to the call (see
	 * instantiateGenericCallables()) that the parameters of a returned
	 * callable mention become its templates: compose(identity(...), identity(...))
	 * is Closure<T>(T): T. The rest resolve to their bounds - no type outside
	 * the callable they came from can bind them.
	 *
	 * @param array<string, TemplateType> $freeTemplateTypes
	 * @return array{ExtendedParametersAcceptor, TemplateTypeMap}
	 */
	private static function bindFreeTemplateTypes(ExtendedParametersAcceptor $parametersAcceptor, TemplateTypeMap $resolvedTemplateTypeMap, array $freeTemplateTypes): array
	{
		$freeTemplateTypeMap = new TemplateTypeMap($freeTemplateTypes);
		$returnType = $parametersAcceptor->getReturnType();
		$boundTemplateTypes = [];
		if (($returnType instanceof ClosureType || $returnType instanceof CallableType) && !$returnType->isCommonCallable()) {
			foreach ($returnType->getParameters() as $parameter) {
				$parameterType = TemplateTypeHelper::resolveTemplateTypes($parameter->getType(), $resolvedTemplateTypeMap, TemplateTypeVarianceMap::createEmpty(), TemplateTypeVariance::createContravariant());
				foreach ($parameterType->getReferencedTemplateTypes(TemplateTypeVariance::createContravariant()) as $reference) {
					$templateType = $reference->getType();
					if (!self::isTemplateTypeOf($templateType, $freeTemplateTypeMap)) {
						continue;
					}

					$boundTemplateTypes[$templateType->getName()] = true;
				}
			}
		}

		// in the order the callables declare them, not the order the parameters mention them
		$boundTemplateTypes = array_intersect_key($freeTemplateTypes, $boundTemplateTypes);
		$unboundTemplateTypeMap = new TemplateTypeMap(array_diff_key($freeTemplateTypes, $boundTemplateTypes));
		if (!$unboundTemplateTypeMap->isEmpty()) {
			$resolvedTemplateTypeMap = $resolvedTemplateTypeMap->map(static fn (string $name, Type $type): Type => TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($unboundTemplateTypeMap): Type {
				if (self::isTemplateTypeOf($type, $unboundTemplateTypeMap)) {
					return TemplateTypeHelper::resolveToBounds($type);
				}

				return $traverse($type);
			}));
		}

		if ($boundTemplateTypes === []) {
			return [$parametersAcceptor, $resolvedTemplateTypeMap];
		}

		$phpDocReturnType = $parametersAcceptor->getPhpDocReturnType();

		return [
			new ExtendedFunctionVariant(
				$parametersAcceptor->getTemplateTypeMap(),
				$parametersAcceptor->getResolvedTemplateTypeMap(),
				$parametersAcceptor->getParameters(),
				$parametersAcceptor->isVariadic(),
				self::withTemplateTypes($returnType, $boundTemplateTypes),
				self::withTemplateTypes($phpDocReturnType, $boundTemplateTypes),
				$parametersAcceptor->getNativeReturnType(),
				$parametersAcceptor->getCallSiteVarianceMap(),
			),
			$resolvedTemplateTypeMap,
		];
	}

	/**
	 * @param array<string, TemplateType> $templateTypes
	 */
	private static function withTemplateTypes(Type $type, array $templateTypes): Type
	{
		$templateTags = [];
		foreach ($templateTypes as $templateType) {
			$templateTags[$templateType->getName()] = new TemplateTag($templateType->getName(), $templateType->getBound(), $templateType->getDefault(), $templateType->getVariance());
		}

		if ($type instanceof CallableType && !$type->isCommonCallable()) {
			return new CallableType(
				$type->getParameters(),
				$type->getReturnType(),
				$type->isVariadic(),
				new TemplateTypeMap(array_merge($type->getTemplateTypeMap()->getTypes(), $templateTypes)),
				$type->getResolvedTemplateTypeMap(),
				array_merge($type->getTemplateTags(), $templateTags),
				$type->isPure(),
				$type->getAsserts(),
			);
		}

		if ($type instanceof ClosureType && !$type->isCommonCallable()) {
			return new ClosureType(
				$type->getParameters(),
				$type->getReturnType(),
				$type->isVariadic(),
				new TemplateTypeMap(array_merge($type->getTemplateTypeMap()->getTypes(), $templateTypes)),
				$type->getResolvedTemplateTypeMap(),
				$type->getCallSiteVarianceMap(),
				array_merge($type->getTemplateTags(), $templateTags),
				$type->getThrowPoints(),
				$type->getImpurePoints(),
				$type->getInvalidateExpressions(),
				$type->getUsedVariables(),
				$type->acceptsNamedArguments(),
				$type->mustUseReturnValue(),
				$type->getAsserts(),
				$type->isStaticClosure(),
				$type->getByRefUseTypes(),
				$type->getOrigin(),
				$type->getThisMarker(),
			);
		}

		return $type;
	}

	private static function referencesTemplateTypeOf(Type $type, TemplateTypeMap $templateTypeMap): bool
	{
		if (!$type->hasTemplateOrLateResolvableType()) {
			return false;
		}

		foreach ($type->getReferencedTemplateTypes(TemplateTypeVariance::createCovariant()) as $reference) {
			if (self::isTemplateTypeOf($reference->getType(), $templateTypeMap)) {
				return true;
			}
		}

		return false;
	}

	private static function isTemplateTypeOf(Type $type, TemplateTypeMap $templateTypeMap): bool
	{
		if (!$type instanceof TemplateType) {
			return false;
		}

		$templateType = $templateTypeMap->getType($type->getName());

		return $templateType instanceof TemplateType && $templateType->getScope()->equals($type->getScope());
	}

	/**
	 * The parameters of a callable type like callable(list<B>, list<A>) have no
	 * names, but each takes its own argument, so they are inferred from under
	 * names of their own.
	 *
	 * @param list<ParameterReflection> $parameters
	 * @return list<ParameterReflection>
	 */
	private static function nameParameters(array $parameters): array
	{
		$namedParameters = [];
		foreach ($parameters as $i => $parameter) {
			$namedParameters[] = $parameter->getName() !== '' ? $parameter : new NativeParameterReflection(
				'#' . $i,
				$parameter->isOptional(),
				$parameter->getType(),
				$parameter->passedByReference(),
				$parameter->isVariadic(),
				$parameter->getDefaultValue(),
			);
		}

		return $namedParameters;
	}

	/**
	 * @param array<string, Type> $namedArgTypes
	 */
	private static function getArgType(ParameterReflection $param, array $namedArgTypes): ?Type
	{
		if (isset($namedArgTypes[$param->getName()])) {
			return $namedArgTypes[$param->getName()];
		}
		if ($param->getDefaultValue() !== null) {
			return $param->getDefaultValue();
		}
		if ($param->isVariadic()) {
			return new NeverType(true);
		}

		return null;
	}

	/**
	 * @param list<ParameterReflection> $parameters
	 * @param array<string, Type> $namedArgTypes
	 */
	private static function createConditionalInference(array $parameters, array $namedArgTypes, TemplateTypeMap $templateTypeMap): ?ConditionalParameterTypeInference
	{
		foreach ($parameters as $param) {
			$type = $param->getType();
			// a bare template type is the common case and has no conditional type in it
			if ($type instanceof TemplateType || !ConditionalParameterTypeInference::hasConditionalType($type)) {
				continue;
			}

			$parametersWithArgs = [];
			foreach ($parameters as $parameter) {
				if (self::getArgType($parameter, $namedArgTypes) === null) {
					continue;
				}

				$parametersWithArgs[$parameter->getName()] = $parameter;
			}

			return new ConditionalParameterTypeInference($parametersWithArgs, $templateTypeMap);
		}

		return null;
	}

	/**
	 * An argument for a parameter that mentions a template only in invariant positions,
	 * like Inv<int> for Inv<T>, determines the template exactly: other arguments can only
	 * be checked against it, not widen it. So put(Inv<int>, 'a') blames 'a', not the box.
	 *
	 * @param array<string, list<Type>> $pinnedTypes
	 * @return array<string, list<Type>>
	 */
	private static function collectPinnedTemplateTypes(Type $paramType, TemplateTypeMap $paramTypeMap, array $pinnedTypes): array
	{
		if (!$paramType->hasTemplateOrLateResolvableType()) {
			return $pinnedTypes;
		}

		$onlyInvariant = [];
		foreach ($paramType->getReferencedTemplateTypes(TemplateTypeVariance::createContravariant()) as $reference) {
			$name = $reference->getType()->getName();
			$onlyInvariant[$name] = ($onlyInvariant[$name] ?? true) && $reference->getPositionVariance()->invariant();
		}

		foreach ($onlyInvariant as $name => $isOnlyInvariant) {
			if (!$isOnlyInvariant) {
				continue;
			}

			$type = $paramTypeMap->getType($name);
			if ($type === null || $type instanceof ErrorType || $type instanceof NeverType || $type->hasUnresolvedTemplateArgumentType()) {
				continue;
			}

			$pinnedTypes[$name][] = $type;
		}

		return $pinnedTypes;
	}

	/**
	 * The pinned type of each template whose pins agree. Pins that disagree, like
	 * both(Inv<int>, Inv<string>), keep the union, so both arguments are reported.
	 *
	 * @param array<string, list<Type>> $pinnedTypes
	 * @return array<string, Type>
	 */
	private static function resolvePinnedTemplateTypes(array $pinnedTypes): array
	{
		$resolved = [];
		foreach ($pinnedTypes as $name => $types) {
			foreach ($types as $type) {
				if (!$type->equals($types[0])) {
					continue 2;
				}
			}

			$resolved[$name] = $types[0];
		}

		return $resolved;
	}

	/**
	 * A template that occurs in the return type only in contravariant positions, such as
	 * the T in callable(T): void, makes the return type more precise the larger it is, so it
	 * resolves to its upper bound rather than to the lower bound getTypes() prefers.
	 *
	 * @param array<string, Type> $upperBoundTypes
	 * @return array<string, Type>
	 */
	private static function resolveContravariantReturnTemplateTypes(Type $returnType, array $upperBoundTypes): array
	{
		if ($upperBoundTypes === []) {
			return [];
		}

		$contravariantOnly = [];
		foreach ($returnType->getReferencedTemplateTypes(TemplateTypeVariance::createCovariant()) as $reference) {
			$name = $reference->getType()->getName();
			if (!array_key_exists($name, $upperBoundTypes)) {
				continue;
			}

			$contravariantOnly[$name] = ($contravariantOnly[$name] ?? true) && $reference->getPositionVariance()->contravariant();
		}

		$resolved = [];
		foreach ($contravariantOnly as $name => $isContravariantOnly) {
			if (!$isContravariantOnly) {
				continue;
			}

			$resolved[$name] = $upperBoundTypes[$name];
		}

		return $resolved;
	}

	/**
	 * @return TemplateTypeMap|null null when the parameter type is no callable with a type predicate
	 */
	private static function inferPredicateTemplateTypes(Type $paramType, Type $argType): ?TemplateTypeMap
	{
		$typeMap = null;
		foreach ($paramType instanceof UnionType ? $paramType->getTypes() : [$paramType] as $innerType) {
			if (!$innerType instanceof CallableParametersAcceptor) {
				continue;
			}
			if ($innerType->getAsserts()->getAll() === []) {
				continue;
			}

			// asked only for parameters with asserts - it reflects the class named by
			// a callable-like argument
			$typeMap ??= TemplateTypeMap::createEmpty();
			if (!$argType->isCallable()->yes()) {
				return $typeMap;
			}

			foreach ($argType->getCallableParametersAcceptors(new OutOfClassScope()) as $receivedAcceptor) {
				$typeMap = $typeMap->union(CallableAssertionsHelper::inferTemplateTypesOnAsserts($innerType, $receivedAcceptor));
			}
		}

		return $typeMap;
	}

	private static function resolvePredicateTemplateTypes(Type $type, TemplateTypeMap $predicateTypeMap): Type
	{
		return TemplateTypeHelper::resolveTemplateTypes(
			$type,
			$predicateTypeMap,
			TemplateTypeVarianceMap::createEmpty(),
			TemplateTypeVariance::createInvariant(),
		);
	}

}
