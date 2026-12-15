<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyTypes;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NonexistentParentClassType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use Traversable;
use function array_key_exists;
use function array_merge;
use function strtolower;

/**
 * @implements ExprHandler<Instanceof_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/InstanceofHandler.cpp')]
final class InstanceofHandler implements ExprHandler
{

	public function __construct(
		private ExpressionResultFactory $expressionResultFactory,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		#[AutowiredParameter(ref: '%featureToggles.instanceofStarProjections%')]
		private bool $instanceofStarProjections,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof Instanceof_;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		$exprResult = $nodeScopeResolver->processExprNode($stmt, $expr->expr, $scope, $storage, $nodeCallback, $context->enterDeep());
		$hasYield = $exprResult->hasYield();
		$throwPoints = $exprResult->getThrowPoints();
		$impurePoints = $exprResult->getImpurePoints();
		$isAlwaysTerminating = $exprResult->isAlwaysTerminating();
		$scope = $exprResult->getScope();
		$classResult = null;
		if (!$expr->class instanceof Name) {
			$classResult = $nodeScopeResolver->processExprNode($stmt, $expr->class, $scope, $storage, $nodeCallback, $context->enterDeep());
			$dependencies = Dependencies::merge(
				$exprResult->getDependencies(),
				$classResult->getDependencies(),
				Dependencies::create($beforeScope->getFile(), classNames: DependencyTypes::classNamesOfClassString($classResult->getType())),
			);
			$scope = $classResult->getScope();
			$hasYield = $hasYield || $classResult->hasYield();
			$throwPoints = array_merge($throwPoints, $classResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $classResult->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $classResult->isAlwaysTerminating();
		} else {
			$dependencies = Dependencies::merge($exprResult->getDependencies(), Dependencies::create($beforeScope->getFile(), classNames: [$beforeScope->resolveName($expr->class)]));
		}

		// When the class side is written as a Name (self / static / parent / a
		// resolved class name) it is lexical - it does not vary with the scope the
		// callbacks are later invoked on - so resolve the boolean-result class type
		// and the narrowing type once here. $isInTrait is likewise lexical.
		$isInTrait = $beforeScope->isInTrait();
		$nameClassType = null;
		$nameNarrowType = null;
		$nameGenericClassReflection = null;
		// a type argument that nothing determines: a star projection, or the default or bound as for the class alone
		$uninferredVariance = $this->instanceofStarProjections ? TemplateTypeVariance::createBivariant() : TemplateTypeVariance::createInvariant();
		if ($expr->class instanceof Name) {
			if (strtolower($expr->class->toString()) === 'static' && $beforeScope->isInClass()) {
				$nameClassType = new StaticType($beforeScope->getClassReflection());
			} else {
				$nameClassType = new ObjectType($beforeScope->resolveName($expr->class));
			}

			$className = (string) $expr->class;
			$lowercasedClassName = strtolower($className);
			if ($lowercasedClassName === 'self' && $beforeScope->isInClass()) {
				$nameNarrowType = new ObjectType($beforeScope->getClassReflection()->getName());
			} elseif ($lowercasedClassName === 'static' && $beforeScope->isInClass()) {
				$nameNarrowType = new StaticType($beforeScope->getClassReflection());
			} elseif ($lowercasedClassName === 'parent') {
				if (
					$beforeScope->isInClass()
					&& $beforeScope->getClassReflection()->getParentClass() !== null
				) {
					$nameNarrowType = new ObjectType($beforeScope->getClassReflection()->getParentClass()->getName());
				} else {
					$nameNarrowType = new NonexistentParentClassType();
				}
			} else {
				$nameNarrowType = new ObjectType($className);
				$classReflection = $nameNarrowType->getClassReflection();
				if ($classReflection !== null && $classReflection->isGeneric()) {
					$nameGenericClassReflection = $classReflection;
				}
			}
		}

		return $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			variableFlow: VariableFlow::sequence($exprResult->getVariableFlow(), $classResult?->getVariableFlow()),
			hasYield: $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			typeCallback: static function (bool $nativeTypesPromoted) use ($expr, $exprResult, $classResult, $isInTrait, $nameClassType): Type {
				$expressionType = $nativeTypesPromoted ? $exprResult->getNativeType() : $exprResult->getType();
				if (
					$isInTrait
					&& TypeUtils::findThisType($expressionType) !== null
				) {
					return new BooleanType();
				}
				if ($expressionType instanceof NeverType) {
					return new ConstantBooleanType(false);
				}

				$uncertainty = false;

				if ($expr->class instanceof Name) {
					if ($nameClassType === null) {
						throw new ShouldNotHappenException();
					}
					$classType = $nameClassType;
				} else {
					// this branch is only reached when $expr->class is an Expr,
					// which is exactly when $classResult was set in processExpr
					if ($classResult === null) {
						throw new ShouldNotHappenException();
					}
					$classNameType = $nativeTypesPromoted ? $classResult->getNativeType() : $classResult->getType();
					$result = $classNameType->toObjectTypeForInstanceofCheck();
					$classType = $result->type;
					$uncertainty = $result->uncertainty;
				}

				if ($classType->isSuperTypeOf(new MixedType())->yes()) {
					return new BooleanType();
				}

				$isSuperType = $classType->isSuperTypeOf($expressionType);

				if ($isSuperType->no()) {
					return new ConstantBooleanType(false);
				} elseif ($isSuperType->yes() && !$uncertainty) {
					return new ConstantBooleanType(true);
				}

				return new BooleanType();
			},
			specifyTypesCallback: function (TypeSpecifierContext $context, bool $nativeTypesPromoted) use ($expr, $exprResult, $classResult, $nameNarrowType, $beforeScope, $nameGenericClassReflection, $uninferredVariance): SpecifiedTypes {
				$s = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
				$exprNode = $expr->expr;
				if ($expr->class instanceof Name) {
					if ($nameNarrowType === null) {
						throw new ShouldNotHappenException();
					}
					// a failed check rules out every object of the class, whatever its type arguments
					$narrowType = $context->true() && $nameGenericClassReflection !== null
						? self::inferTypeArguments($nameGenericClassReflection, $uninferredVariance, $exprResult->getTypeOnScope($s, $nativeTypesPromoted))
						: $nameNarrowType;
					return $this->defaultNarrowingHelper->createSubjectTypes($s, $exprNode, $exprResult, $narrowType, $context)->setRootExpr($expr);
				}

				// this branch is only reached when $expr->class is an Expr,
				// which is exactly when $classResult was set in processExpr
				if ($classResult === null) {
					throw new ShouldNotHappenException();
				}
				$classNameType = $classResult->getTypeOnScope($s, $nativeTypesPromoted);
				$result = $classNameType->toObjectTypeForInstanceofCheck();
				$type = $result->type;
				$uncertainty = $result->uncertainty;

				if (!$type->isSuperTypeOf(new MixedType())->yes()) {
					$exprType = $exprResult->getTypeOnScope($s, $nativeTypesPromoted);
					if ($context->true()) {
						$type = TypeCombinator::intersect(
							$type,
							new ObjectWithoutClassType(),
						);
						// Foo<*> and raw Foo hold the same objects, but intersecting them keeps raw Foo;
						// a subject that holds fewer, like a PHPDoc subtype, still narrows to the class,
						// because the narrowed type applies to the native type too
						if ($type->isSuperTypeOf($exprType)->yes() && $exprType->isSuperTypeOf($type)->yes()) {
							$type = $exprType;
						}
						return $this->defaultNarrowingHelper->createSubjectTypes($s, $exprNode, $exprResult, $type, $context)->setRootExpr($expr);
					} elseif ($context->false() && !$uncertainty) {
						if (!$type->isSuperTypeOf($exprType)->yes()) {
							return $this->defaultNarrowingHelper->createSubjectTypes($s, $exprNode, $exprResult, $type, $context)->setRootExpr($expr);
						}
					}
				}
				if ($context->true()) {
					return $this->defaultNarrowingHelper->createSubjectTypes($s, $exprNode, $exprResult, new ObjectWithoutClassType(), $context)->setRootExpr($exprNode);
				}

				return (new SpecifiedTypes([], []))->setRootExpr($expr);
			},
			dependencies: $dependencies,
		);
	}

	/**
	 * The generic class with the type arguments that the subject's known supertypes
	 * determine, like CacheableQuery<T> from Query<T>, with their call-site variance,
	 * like CacheableQuery<covariant T> from Query<covariant T>. The rest have $uninferredVariance:
	 * bivariant makes them star projections, invariant leaves what the class alone
	 * stands for, its defaults or bounds. Each member of a union subject is narrowed
	 * on its own, so that Query<A>|Query<B> gives CacheableQuery<A>|CacheableQuery<B>.
	 * A member that is already an object of the class stays as it is: the check tells
	 * nothing about its type arguments, which it has, even when written without them.
	 */
	private static function inferTypeArguments(ClassReflection $classReflection, TemplateTypeVariance $uninferredVariance, Type $subjectType): Type
	{
		$defaultTypes = $classReflection->getTemplateTypeMap()->resolveToBounds()->getTypes();
		$classType = new ObjectType($classReflection->getName());
		$narrowedTypes = [];
		foreach ($subjectType instanceof UnionType ? $subjectType->getTypes() : [$subjectType] as $memberType) {
			if ($memberType->isObject()->no()) {
				continue;
			}
			if ($classType->isSuperTypeOf($memberType)->yes()) {
				$narrowedTypes[] = $memberType;
				continue;
			}

			$knownClassReflections = $memberType->getObjectClassReflections();
			if ($knownClassReflections === [] && $memberType->isIterable()->yes()) {
				// the objects among iterable<K, V> are Traversable<K, V>
				$knownClassReflections = (new GenericObjectType(Traversable::class, [$memberType->getIterableKeyType(), $memberType->getIterableValueType()]))->getObjectClassReflections();
			}

			$typeMap = [];
			$varianceMap = [];
			foreach ($knownClassReflections as $knownClassReflection) {
				[$inferredTypes, $inferredVariances] = $classReflection->inferTemplateTypesFromAncestor($knownClassReflection);
				foreach ($inferredTypes as $name => $type) {
					if (!array_key_exists($name, $typeMap)) {
						$typeMap[$name] = $type;
						$varianceMap[$name] = $inferredVariances[$name];
						continue;
					}

					$typeMap[$name] = TypeCombinator::union($typeMap[$name], $type);
					if ($varianceMap[$name]->equals($inferredVariances[$name])) {
						continue;
					}

					$varianceMap[$name] = TemplateTypeVariance::createInvariant();
				}
			}

			if ($typeMap === [] && $uninferredVariance->invariant()) {
				$narrowedTypes[] = new ObjectType($classReflection->getName());
				continue;
			}

			$types = [];
			$variances = [];
			foreach ($defaultTypes as $name => $defaultType) {
				if (array_key_exists($name, $typeMap)) {
					$types[] = $typeMap[$name];
					$variances[] = $varianceMap[$name];
					continue;
				}

				if ($uninferredVariance->invariant() && !$defaultType instanceof MixedType) {
					// raw Foo is accepted as any Foo<X>, and so is a mixed type argument,
					// but any other default or bound is checked like an argument the subject gave
					$narrowedTypes[] = new ObjectType($classReflection->getName());
					continue 2;
				}

				$types[] = $defaultType;
				$variances[] = $uninferredVariance;
			}

			$narrowedTypes[] = new GenericObjectType($classReflection->getName(), $types, variances: $variances);
		}

		if ($narrowedTypes === []) {
			return new ObjectType($classReflection->getName());
		}

		return TypeCombinator::union(...$narrowedTypes);
	}

}
