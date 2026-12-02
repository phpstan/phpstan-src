<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\IssetabilityDescriptor;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\PropertyHookThrowPointsResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Rules\Properties\FoundPropertyReflection;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function array_merge;
use function count;

/**
 * @implements ExprHandler<PropertyFetch>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/PropertyFetchHandler.cpp')]
final class PropertyFetchHandler implements ExprHandler
{

	public function __construct(
		private PropertyReflectionFinder $propertyReflectionFinder,
		private ExpressionResultFactory $expressionResultFactory,
		private PropertyHookThrowPointsResolver $propertyHookThrowPointsResolver,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		#[AutowiredParameter(ref: '%featureToggles.checkWholePhpVersionRange%')]
		private bool $checkWholePhpVersionRange,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof PropertyFetch;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		$scopeBeforeVar = $scope;
		$varResult = $nodeScopeResolver->processExprNode($stmt, $expr->var, $scope, $storage, $nodeCallback, $context->enterDeep());
		$nameResult = null;
		if (!$expr->name instanceof Identifier) {
			$nameResult = $nodeScopeResolver->processExprNode($stmt, $expr->name, $varResult->getScope(), $storage, $nodeCallback, $context->enterDeep());
		}

		return $this->composeResult($nodeScopeResolver, $expr, $varResult, $nameResult, $scopeBeforeVar, $beforeScope);
	}

	/**
	 * Builds the property read's ExpressionResult from the already-walked
	 * receiver and name results - the fetch is not re-walked. processExpr()
	 * routes through this; AssignHandler::prepareTarget() calls it to price a
	 * read-modify-write target from the write walk's child results.
	 */
	public function composeResult(NodeScopeResolver $nodeScopeResolver, PropertyFetch $expr, ExpressionResult $varResult, ?ExpressionResult $nameResult, MutatingScope $scopeBeforeVar, MutatingScope $beforeScope): ExpressionResult
	{
		$hasYield = $varResult->hasYield();
		$throwPoints = $varResult->getThrowPoints();
		$impurePoints = $varResult->getImpurePoints();
		$isAlwaysTerminating = $varResult->isAlwaysTerminating();
		$scope = $varResult->getScope();
		$mayShortCircuit = false;
		$getHook = null;
		if ($expr->name instanceof Identifier) {
			$supportsPropertyHooks = $scopeBeforeVar->getPhpVersion()->supportsPropertyHooks();
			if ($this->checkWholePhpVersionRange ? !$supportsPropertyHooks->no() : $supportsPropertyHooks->yes()) {
				$propertyName = $expr->name->toString();
				$propertyHolderType = $varResult->getType();
				$propertyReflection = $scopeBeforeVar->getInstancePropertyReflection($propertyHolderType, $propertyName);
				if ($propertyReflection !== null) {
					if ($propertyReflection->hasHook('get')) {
						$getHook = $propertyReflection->getHook('get');
					}
					$propertyDeclaringClass = $propertyReflection->getDeclaringClass();
					if ($propertyDeclaringClass->hasNativeProperty($propertyName)) {
						$nativeProperty = $propertyDeclaringClass->getNativeProperty($propertyName);
						$throwPoints = array_merge($throwPoints, $this->propertyHookThrowPointsResolver->getThrowPointsFromPropertyHook($scopeBeforeVar, $expr, $nativeProperty, 'get'));
						$impurePoints = array_merge($impurePoints, $nodeScopeResolver->getImpurePointsFromPropertyHook($scopeBeforeVar, $expr, $nativeProperty, 'get'));
					}
				}
			}
		} elseif ($nameResult !== null) {
			// a fetch that is a link in a nullsafe chain may never run - see
			// MethodCallHandler::processExpr(). Only the dynamic name is skipped
			// with it, so an Identifier name never has to resolve the receiver type.
			$mayShortCircuit = $varResult->containsNullsafe() && TypeCombinator::containsNull($varResult->getType());
			$hasYield = $hasYield || $nameResult->hasYield();
			$throwPoints = array_merge($throwPoints, $nameResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $nameResult->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || (!$mayShortCircuit && $nameResult->isAlwaysTerminating());
			$scope = $nameResult->getScope();
			if ($mayShortCircuit) {
				// the dynamic name expression was not evaluated in the
				// short-circuited world
				$scope = $scope->mergeWith($varResult->getScope());
			}
			$supportsPropertyHooks = $scope->getPhpVersion()->supportsPropertyHooks();
			if ($this->checkWholePhpVersionRange ? !$supportsPropertyHooks->no() : $supportsPropertyHooks->yes()) {
				$throwPoints[] = InternalThrowPoint::createImplicit($scope, $expr);
			}
		}

		$result = $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			variableFlow: VariableFlow::sequence(
				$varResult->getVariableFlow(),
				$nameResult !== null && $mayShortCircuit
					? VariableFlow::choice($nameResult->getVariableFlow(), null)
					: $nameResult?->getVariableFlow(),
				VariableFlowBuilder::throws($expr, $throwPoints),
			),
			hasYield: $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			containsNullsafe: $varResult->containsNullsafe(),
			issetabilityDescriptor: IssetabilityDescriptor::property($varResult, fn (MutatingScope $s): ?FoundPropertyReflection => $this->propertyReflectionFinder->findPropertyReflectionFromNode($expr, $s), $expr),
			typeCallback: function (bool $nativeTypesPromoted) use ($expr, $varResult, $nameResult, $beforeScope): Type {
				// a fetch on a nullsafe chain whose receiver is currently nullable
				// short-circuits to null - the receiver result carries whether the
				// chain contains a ?-> (a plain nullable receiver does not propagate)
				$receiverType = $nativeTypesPromoted ? $varResult->getNativeType() : $varResult->getType();
				$shortCircuit = static fn (Type $type): Type => $varResult->containsNullsafe() && TypeCombinator::containsNull($receiverType)
					? TypeCombinator::addNull($type)
					: $type;

				// the property's class/visibility/assign context is lexical, so it
				// comes from beforeScope; the scope-dependent receiver type is read
				// from the operand result above.
				$reflectionScope = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
				$resolveProperty = function (string $propertyName) use ($nativeTypesPromoted, $reflectionScope, $receiverType, $expr, $varResult): Type {
					if ($nativeTypesPromoted) {
						// every member of the native receiver must have the property:
						// on null or on a class without it the fetch fails at runtime.
						// A nullsafe chain is the exception: it short-circuits on null,
						// and $shortCircuit adds the null back, so the null is left out.
						$propertyHolderType = $varResult->containsNullsafe() ? TypeCombinator::removeNull($receiverType) : $receiverType;
						if (!$propertyHolderType->hasInstanceProperty($propertyName)->yes()) {
							return new ErrorType();
						}

						$propertyReflection = $reflectionScope->getInstancePropertyReflection($propertyHolderType, $propertyName);
						if ($propertyReflection === null) {
							return new ErrorType();
						}

						if (!$propertyReflection->hasNativeType()) {
							return new MixedType();
						}

						return $propertyReflection->getNativeType();
					}

					return $this->propertyFetchType($reflectionScope, $receiverType, $propertyName, $expr) ?? new ErrorType();
				};

				if ($expr->name instanceof Identifier) {
					return $shortCircuit($resolveProperty($expr->name->toString()));
				}

				// dynamic property fetch $obj->$name: resolve each possible name
				// from beforeScope. The asking scope is not narrowed per name, so
				// $obj->{'foo'}-style fetches can be less precise. Every caller
				// walks a non-Identifier name and passes its result.
				if ($nameResult === null) {
					throw new ShouldNotHappenException();
				}
				$nameType = $nativeTypesPromoted ? $nameResult->getNativeType() : $nameResult->getType();
				if (count($nameType->getConstantStrings()) > 0) {
					return TypeCombinator::union(
						...array_map(static function ($constantString) use ($resolveProperty): Type {
							if ($constantString->getValue() === '') {
								return new ErrorType();
							}

							return $resolveProperty($constantString->getValue());
						}, $nameType->getConstantStrings()),
					);
				}

				return new MixedType();
			},
			specifyTypesCallback: fn (TypeSpecifierContext $context, bool $nativeTypesPromoted): SpecifiedTypes => $this->specifyTypes($expr, $varResult, $getHook, $context, $beforeScope, $nativeTypesPromoted),
		);
		return $result->withDependencies(Dependencies::merge(
			$varResult->getDependencies(),
			$nameResult?->getDependencies(),
			$this->getDependencies($scopeBeforeVar, $expr, $varResult, $result),
		));
	}

	/**
	 * The default narrowing of the fetch, plus the @phpstan-assert tags of the
	 * property's get hook (written above the property), with $this standing
	 * for the fetch's receiver - like the asserts of a method call.
	 */
	private function specifyTypes(PropertyFetch $expr, ExpressionResult $varResult, ?ExtendedMethodReflection $getHook, TypeSpecifierContext $context, MutatingScope $beforeScope, bool $nativeTypesPromoted): SpecifiedTypes
	{
		$defaultTypes = $this->defaultNarrowingHelper->specifyDefaultTypesWithNullsafeFan($expr, $context, $beforeScope, $nativeTypesPromoted);
		if ($getHook === null || $getHook->getAsserts()->getAll() === []) {
			return $defaultTypes;
		}

		$scope = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
		if ($this->defaultNarrowingHelper->callMayHaveBeenSkipped($varResult, $varResult->getTypeOnScope($scope, $nativeTypesPromoted), $context)) {
			return $defaultTypes;
		}

		$assertTypes = $this->defaultNarrowingHelper->specifyTypesFromAsserts($context, $expr, $getHook->getAsserts(), $getHook->getOnlyVariant(), $scope);
		if ($assertTypes === null) {
			return $defaultTypes;
		}

		return $assertTypes->unionWith($defaultTypes)->setRootExpr($assertTypes->getRootExpr());
	}

	/**
	 * The classes of the object the property is fetched from, the class declaring it, and the classes
	 * in its type.
	 */
	private function getDependencies(MutatingScope $scope, PropertyFetch $expr, ExpressionResult $varResult, ExpressionResult $result): ?Dependencies
	{
		$fetchedOnType = $varResult->getType();
		$classNames = [];
		if ($expr->name instanceof Identifier) {
			$propertyReflection = $scope->getInstancePropertyReflection($fetchedOnType, $expr->name->toString());
			if ($propertyReflection !== null) {
				$classNames[] = $propertyReflection->getDeclaringClass()->getName();
			}
		}

		return Dependencies::create($scope->getFile(), [$fetchedOnType, $result->getType()], $classNames);
	}

	private function propertyFetchType(MutatingScope $scope, Type $fetchedOnType, string $propertyName, PropertyFetch $propertyFetch): ?Type
	{
		$propertyReflection = $scope->getInstancePropertyReflection($fetchedOnType, $propertyName);
		if ($propertyReflection === null) {
			return null;
		}

		if ($scope->isInWriteExpressionAssign($propertyFetch)) {
			return $propertyReflection->getWritableType();
		}

		return $propertyReflection->getReadableType();
	}

}
