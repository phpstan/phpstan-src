<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FloatType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StrictMixedType;
use PHPStan\Type\StringType;
use PHPStan\Type\SubtractableType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use PHPStan\Type\VoidType;
use function count;
use function get_class;
use function sprintf;

#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/RuleLevelHelper.cpp')]
final class RuleLevelHelper
{

	/** Types without inner types that are neither mixed nor callable: accepts() compares them as they are. */
	private const LEAF_TYPES = [
		BooleanType::class => true,
		ConstantBooleanType::class => true,
		ConstantFloatType::class => true,
		ConstantIntegerType::class => true,
		ConstantStringType::class => true,
		FloatType::class => true,
		IntegerRangeType::class => true,
		IntegerType::class => true,
		NullType::class => true,
		StringType::class => true,
		VoidType::class => true,
	];

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		#[AutowiredParameter]
		private bool $checkNullables,
		#[AutowiredParameter]
		private bool $checkThisOnly,
		#[AutowiredParameter]
		private bool $checkUnionTypes,
		#[AutowiredParameter]
		private bool $checkExplicitMixed,
		#[AutowiredParameter]
		private bool $checkImplicitMixed,
		#[AutowiredParameter]
		private bool $checkBenevolentUnionTypes,
		#[AutowiredParameter(ref: '%tips.discoveringSymbols%')]
		private bool $discoveringSymbolsTip,
		#[AutowiredParameter(ref: '%featureToggles.checkMixedWitnessTypes%')]
		private bool $checkMixedWitnessTypes = false,
	)
	{
	}

	/**
	 * @param callable(Type): Type $traverse
	 */
	private function traverseWithoutMapping(Type $type, ?Type $acceptingType, callable $traverse): Type
	{
		if ($type instanceof GenericObjectType && $acceptingType !== null) {
			$objectType = new ObjectType($type->getClassName());
			$acceptingType = $this->findSoleAcceptingMember($acceptingType, static fn (Type $member): bool => !$member->isSuperTypeOf($objectType)->no());
			return $type->traverseSimultaneously($acceptingType, function (Type $type, Type $acceptingType) use ($traverse): Type {
				if (
					!$this->checkNullables
					&& !$type instanceof BenevolentUnionType
					&& TypeCombinator::containsNull($type)
					&& !TypeCombinator::containsNull($acceptingType)
				) {
					return $traverse(TypeCombinator::removeNull($type));
				}

				return $type;
			});
		}

		return $traverse($type);
	}

	/**
	 * The nullability an accepted type keeps below level 8 is read from the accepting type,
	 * so in a union it is read from the one member that can take the accepted type, like the
	 * callable in (callable(): Foo<int|null>)|null. Without exactly one, the union is returned.
	 *
	 * @param callable(Type): bool $canTake
	 */
	private function findSoleAcceptingMember(Type $acceptingType, callable $canTake): Type
	{
		if (!$acceptingType instanceof UnionType) {
			return $acceptingType;
		}

		$soleMember = null;
		foreach ($acceptingType->getTypes() as $member) {
			if (!$canTake($member)) {
				continue;
			}
			if ($soleMember !== null) {
				return $acceptingType;
			}

			$soleMember = $member;
		}

		return $soleMember ?? $acceptingType;
	}

	private function getAcceptingReturnType(Type $acceptingType): ?Type
	{
		$acceptingType = $this->findSoleAcceptingMember($acceptingType, static fn (Type $member): bool => $member instanceof ParametersAcceptor);

		return $acceptingType instanceof ParametersAcceptor ? $acceptingType->getReturnType() : null;
	}

	/** @api */
	public function isThis(Expr $expression): bool
	{
		return $expression instanceof Expr\Variable && $expression->name === 'this';
	}

	private function transformCommonType(Type $type): Type
	{
		if ((!$this->checkExplicitMixed && !$this->checkImplicitMixed) || self::isLeafType($type)) {
			return $type;
		}

		return TypeTraverser::map($type, function (Type $type, callable $traverse): Type {
			if ($type instanceof GenericObjectType && !$type instanceof TemplateType) {
				return $this->transformGenericObjectTypeArguments($type, $traverse);
			}

			return $this->transformMixedType($type) ?? $traverse($type);
		});
	}

	private static function isLeafType(Type $type): bool
	{
		$class = get_class($type);

		return isset(self::LEAF_TYPES[$class])
			|| ($class === ObjectType::class && $type instanceof SubtractableType && $type->getSubtractedType() === null);
	}

	private function transformMixedType(Type $type): ?Type
	{
		if ($type instanceof TemplateMixedType) {
			if ($this->checkExplicitMixed) {
				return $type->toStrictMixedType();
			}
		}
		if (
			$type instanceof MixedType
			&& (
				($type->isExplicitMixed() && $this->checkExplicitMixed)
				|| (!$type->isExplicitMixed() && $this->checkImplicitMixed)
			)
		) {
			return new StrictMixedType();
		}

		return null;
	}

	/**
	 * Invariant type arguments are compared with equals(), so mapping mixed nested in them
	 * only changes the outcome when one side is mapped and the other is not - like the
	 * type arguments an accepted object type inherits through @extends, which a traversal
	 * does not reach. A top-level mixed is still mapped, as variance checks treat it leniently.
	 *
	 * @param callable(Type): Type $traverse
	 */
	private function transformGenericObjectTypeArguments(GenericObjectType $type, callable $traverse): Type
	{
		$classReflection = $type->getClassReflection();
		if ($classReflection === null) {
			return $traverse($type);
		}

		$templateTypes = $classReflection->typeMapToList($classReflection->getTemplateTypeMap());
		$variances = $type->getVariances();
		$typesChanged = false;
		$types = [];
		foreach ($type->getTypes() as $i => $argument) {
			$templateType = $templateTypes[$i] ?? null;
			if (
				($variances[$i] ?? TemplateTypeVariance::createInvariant())->invariant()
				&& $templateType instanceof TemplateType
				&& $templateType->getVariance()->invariant()
			) {
				$newArgument = $this->transformMixedType($argument) ?? $argument;
			} else {
				$newArgument = $traverse($argument);
			}

			$types[] = $newArgument;
			if ($newArgument === $argument) {
				continue;
			}

			$typesChanged = true;
		}

		$subtractedType = $type->getSubtractedType();
		$newSubtractedType = $subtractedType !== null ? $traverse($subtractedType) : null;
		if (!$typesChanged && $newSubtractedType === $subtractedType) {
			return $type;
		}

		return new GenericObjectType($type->getClassName(), $types, $newSubtractedType, variances: $variances);
	}

	/**
	 * @return array{Type, bool}
	 */
	private function transformAcceptedType(Type $acceptingType, Type $acceptedType): array
	{
		$checkForUnion = $this->checkUnionTypes;
		if (self::isLeafType($acceptedType)) {
			return [$acceptedType, $checkForUnion];
		}

		$acceptedType = TypeTraverser::mapMemoized($acceptedType, function (Type $acceptedType, callable $traverse) use ($acceptingType, &$checkForUnion): Type {
			if ($acceptedType instanceof CallableType) {
				if ($acceptedType->isCommonCallable()) {
					return $acceptedType;
				}

				$acceptingReturnType = $this->getAcceptingReturnType($acceptingType);
				return new CallableType(
					$acceptedType->getParameters(),
					$this->traverseWithoutMapping($acceptedType->getReturnType(), $acceptingReturnType, $traverse),
					$acceptedType->isVariadic(),
					$acceptedType->getTemplateTypeMap(),
					$acceptedType->getResolvedTemplateTypeMap(),
					$acceptedType->getTemplateTags(),
					$acceptedType->isPure(),
				);
			}

			if ($acceptedType instanceof ClosureType) {
				if ($acceptedType->isCommonCallable()) {
					return $acceptedType;
				}

				$acceptingReturnType = $this->getAcceptingReturnType($acceptingType);
				return new ClosureType(
					$acceptedType->getParameters(),
					$this->traverseWithoutMapping($acceptedType->getReturnType(), $acceptingReturnType, $traverse),
					$acceptedType->isVariadic(),
					$acceptedType->getTemplateTypeMap(),
					$acceptedType->getResolvedTemplateTypeMap(),
					$acceptedType->getCallSiteVarianceMap(),
					$acceptedType->getTemplateTags(),
					$acceptedType->getThrowPoints(),
					$acceptedType->getImpurePoints(),
					$acceptedType->getInvalidateExpressions(),
					$acceptedType->getUsedVariables(),
					$acceptedType->acceptsNamedArguments(),
					$acceptedType->mustUseReturnValue(),
					isStatic: $acceptedType->isStaticClosure(),
					origin: $acceptedType->getOrigin(),
				);
			}

			if ($acceptedType instanceof GenericObjectType) {
				return $this->traverseWithoutMapping($acceptedType, $acceptingType, $traverse);
			}

			if (
				!$this->checkNullables
				&& !$acceptingType instanceof NullType
				&& !$acceptedType instanceof NullType
				&& !$acceptedType instanceof BenevolentUnionType
			) {
				return $traverse(TypeCombinator::removeNull($acceptedType));
			}

			if ($this->checkBenevolentUnionTypes) {
				if ($acceptedType instanceof BenevolentUnionType) {
					$checkForUnion = true;
					return $traverse(TypeUtils::toStrictUnion($acceptedType));
				}
			}

			return $traverse($acceptedType);
		});

		return [$this->transformCommonType($acceptedType), $checkForUnion];
	}

	/** @api */
	public function accepts(Type $acceptingType, Type $acceptedType, bool $strictTypes): RuleLevelHelperAcceptsResult
	{
		[$transformedAcceptedType, $checkForUnion] = $this->transformAcceptedType($acceptingType, $acceptedType);
		$transformedAcceptingType = $this->transformCommonType($acceptingType);

		$accepts = $transformedAcceptingType->accepts($transformedAcceptedType, $strictTypes);
		$result = $checkForUnion ? $accepts->yes() : !$accepts->no();
		if (!$result) {
			return new RuleLevelHelperAcceptsResult(false, $accepts->reasons);
		}

		return $this->acceptsWitnessType($acceptingType, $acceptedType, $strictTypes)
			?? new RuleLevelHelperAcceptsResult(true, $accepts->reasons);
	}

	/**
	 * A mixed that absorbed other types is accepted like mixed, but what some
	 * path is known to produce is checked like any member of a union.
	 */
	private function acceptsWitnessType(Type $acceptingType, Type $acceptedType, bool $strictTypes): ?RuleLevelHelperAcceptsResult
	{
		if (!$this->checkMixedWitnessTypes || !$this->checkUnionTypes || !$acceptedType instanceof MixedType) {
			return null;
		}

		$witnessType = $acceptedType->getWitnessType();
		if ($witnessType === null) {
			return null;
		}

		$checkedWitnessType = $witnessType;
		if (!$this->checkNullables && !TypeCombinator::containsNull($acceptingType)) {
			$checkedWitnessType = TypeCombinator::removeNull($witnessType);
			if ($checkedWitnessType instanceof NeverType) {
				return null;
			}
		}

		$accepts = $this->accepts($acceptingType, $checkedWitnessType, $strictTypes);
		if ($accepts->result) {
			return null;
		}

		return new RuleLevelHelperAcceptsResult(false, $accepts->reasons, $witnessType);
	}

	/**
	 * @api
	 * @param callable(Type $type): bool $unionTypeCriteriaCallback
	 */
	public function findTypeToCheck(
		Scope $scope,
		Expr $var,
		string $unknownClassErrorPattern,
		callable $unionTypeCriteriaCallback,
	): FoundTypeResult
	{
		if ($this->checkThisOnly && !$this->isThis($var)) {
			return new FoundTypeResult(new ErrorType(), [], [], null);
		}
		$type = $scope->getType($var);

		return $this->findTypeToCheckImplementation($scope, $var, $type, $unknownClassErrorPattern, $unionTypeCriteriaCallback, true);
	}

	/** @param callable(Type $type): bool $unionTypeCriteriaCallback */
	private function findTypeToCheckImplementation(
		Scope $scope,
		Expr $var,
		Type $type,
		string $unknownClassErrorPattern,
		callable $unionTypeCriteriaCallback,
		bool $isTopLevel = false,
	): FoundTypeResult
	{
		if (
			!$this->checkNullables
			&& !$type->isNull()->yes()
			&& !$unionTypeCriteriaCallback(new NullType())
		) {
			$type = TypeCombinator::removeNull($type);
		}

		if (
			($this->checkExplicitMixed || $this->checkImplicitMixed)
			&& $type instanceof MixedType
			&& ($type->isExplicitMixed() ? $this->checkExplicitMixed : $this->checkImplicitMixed)
		) {
			return new FoundTypeResult(
				$type instanceof TemplateMixedType
					? $type->toStrictMixedType()
					: new StrictMixedType(),
				[],
				[],
				null,
			);
		}

		if ($type instanceof MixedType || $type instanceof NeverType) {
			return new FoundTypeResult(new ErrorType(), [], [], null);
		}

		$errors = [];
		$hasClassExistsClass = false;
		$directClassNames = [];

		if ($isTopLevel) {
			$directClassNames = $type->getObjectClassNames();
			foreach ($directClassNames as $referencedClass) {
				if ($this->reflectionProvider->hasClass($referencedClass)) {
					$classReflection = $this->reflectionProvider->getClass($referencedClass);
					if (!$classReflection->isTrait()) {
						continue;
					}
				}

				if ($scope->isInClassExists($referencedClass)) {
					$hasClassExistsClass = true;
					continue;
				}

				$errorBuilder = RuleErrorBuilder::message(sprintf($unknownClassErrorPattern, $referencedClass))
					->line($var->getStartLine())
					->identifier('class.notFound');

				if ($this->discoveringSymbolsTip) {
					$errorBuilder->discoveringSymbolsTip();
				}

				$errors[] = $errorBuilder->build();
			}
		}

		if (count($errors) > 0 || $hasClassExistsClass) {
			return new FoundTypeResult(new ErrorType(), [], $errors, null);
		}

		if (!$this->checkUnionTypes && $type->isObject()->yes() && count($type->getObjectClassNames()) === 0) {
			return new FoundTypeResult(new ErrorType(), [], [], null);
		}

		if ($type instanceof UnionType) {
			$shouldFilterUnion = (
				!$this->checkUnionTypes
				&& !$type instanceof BenevolentUnionType
			) || (
				!$this->checkBenevolentUnionTypes
				&& $type instanceof BenevolentUnionType
			);

			$newTypes = [];

			foreach ($type->getTypes() as $innerType) {
				if ($shouldFilterUnion && !$unionTypeCriteriaCallback($innerType)) {
					continue;
				}

				$newTypes[] = $this->findTypeToCheckImplementation(
					$scope,
					$var,
					$innerType,
					$unknownClassErrorPattern,
					$unionTypeCriteriaCallback,
				)->getType();
			}

			if (count($newTypes) > 0) {
				$newUnion = TypeCombinator::union(...$newTypes);
				if (
					!$this->checkBenevolentUnionTypes
					&& $type instanceof BenevolentUnionType
				) {
					$newUnion = TypeUtils::toBenevolentUnion($newUnion);
				}

				return new FoundTypeResult($newUnion, $directClassNames, [], null);
			}
		}

		if ($type instanceof IntersectionType) {
			$newTypes = [];

			$changed = false;
			foreach ($type->getTypes() as $innerType) {
				if ($innerType instanceof TemplateMixedType) {
					$changed = true;
					$newTypes[] = $this->findTypeToCheckImplementation(
						$scope,
						$var,
						$innerType->toStrictMixedType(),
						$unknownClassErrorPattern,
						$unionTypeCriteriaCallback,
					)->getType();
					continue;
				}
				$newTypes[] = $innerType;
			}

			if ($changed) {
				return new FoundTypeResult(TypeCombinator::intersect(...$newTypes), $directClassNames, [], null);
			}
		}

		$tip = null;
		if (
			$type instanceof UnionType
			&& count($type->getTypes()) === 2
			&& $type->isObject()->yes()
			&& $type->getTypes()[0]->getObjectClassNames() === ['PhpParser\\Node\\Arg']
			&& $type->getTypes()[1]->getObjectClassNames() === ['PhpParser\\Node\\VariadicPlaceholder']
			&& !$unionTypeCriteriaCallback($type)
		) {
			$tip = 'Use <fg=cyan>->getArgs()</> instead of <fg=cyan>->args</>.';
		}

		return new FoundTypeResult($type, $directClassNames, [], $tip);
	}

}
