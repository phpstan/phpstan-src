<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use ArrayAccess;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Node\VarLikeIdentifier;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\ExprHandler\Helper\MethodCallReturnTypeHelper;
use PHPStan\Analyser\ExprHandler\Helper\MethodThrowPointHelper;
use PHPStan\Analyser\Generics\TemplateArgumentFrame;
use PHPStan\Analyser\IssetabilityDescriptor;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Analyser\VariableWriteOffset;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_merge;
use function is_string;

/**
 * @implements ExprHandler<ArrayDimFetch>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ArrayDimFetchHandler.cpp')]
final class ArrayDimFetchHandler implements ExprHandler
{

	public function __construct(
		private ExpressionResultFactory $expressionResultFactory,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		private MethodThrowPointHelper $methodThrowPointHelper,
		private MethodCallReturnTypeHelper $methodCallReturnTypeHelper,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof ArrayDimFetch;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		if ($expr->dim === null) {
			$varResult = $nodeScopeResolver->processExprNode($stmt, $expr->var, $scope, $storage, $nodeCallback, $context->enterDeepKeepingValueFlow()->enterArrayDimFetchRoot());

			return $this->composeResult($nodeScopeResolver, $stmt, $expr, null, $varResult, $storage, $context, $beforeScope, $varResult->getScope(), $beforeScope);
		}

		if (self::isReadAfterOffset($expr->var)) {
			$dimResult = $nodeScopeResolver->processExprNode($stmt, $expr->dim, $scope, $storage, $nodeCallback, $context->enterDeepKeepingValueFlow());
			$varScope = $dimResult->getScope();
			if ($scope->isUndefinedExpressionAllowed($expr->var)) {
				// a scope merged inside the offset no longer allows it
				$varScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($varScope, $expr->var);
			}
			$varResult = $nodeScopeResolver->processExprNode($stmt, $expr->var, $varScope, $storage, $nodeCallback, $context->enterDeepKeepingValueFlow()->enterArrayDimFetchRoot());

			return $this->composeResult($nodeScopeResolver, $stmt, $expr, $dimResult, $varResult, $storage, $context, $beforeScope, $varResult->getScope(), $beforeScope);
		}

		$varResult = $nodeScopeResolver->processExprNode($stmt, $expr->var, $scope, $storage, $nodeCallback, $context->enterDeepKeepingValueFlow()->enterArrayDimFetchRoot());
		$dimResult = $nodeScopeResolver->processExprNode($stmt, $expr->dim, $varResult->getScope(), $storage, $nodeCallback, $context->enterDeepKeepingValueFlow());

		return $this->composeResult($nodeScopeResolver, $stmt, $expr, $dimResult, $varResult, $storage, $context, $beforeScope, $dimResult->getScope(), $varResult->getScope());
	}

	/**
	 * PHP evaluates the calls and the offsets of a chain from the inside out and
	 * reads the variables and the properties in it only after the last of them:
	 * in `$a[$i++][$i++]` the inner offset runs first, but `$a[array_shift($a)]`
	 * reads the shifted array.
	 */
	private static function isReadAfterOffset(Expr $expr): bool
	{
		if ($expr instanceof Expr\Variable) {
			return is_string($expr->name);
		}
		if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) {
			return $expr->name instanceof Identifier && self::isReadAfterOffset($expr->var);
		}
		if ($expr instanceof Expr\StaticPropertyFetch) {
			return $expr->class instanceof Name && $expr->name instanceof VarLikeIdentifier;
		}

		return $expr instanceof ArrayDimFetch
			&& ($expr->dim === null || $expr->dim instanceof Scalar || ($expr->dim instanceof Expr\Variable && is_string($expr->dim->name)))
			&& self::isReadAfterOffset($expr->var);
	}

	/**
	 * Builds the offset read's ExpressionResult from the already-walked
	 * dimension and receiver results - the chain is not re-walked (only the
	 * ArrayAccess offsetGet simulation runs, over synthetic nodes).
	 * processExpr() routes through this; AssignHandler::prepareTarget() calls it
	 * to price a read-modify-write target from the write walk's child results.
	 * $scope is the one after both of them, $shortCircuitScope the one a nullsafe
	 * receiver that is null leaves without evaluating the dimension.
	 */
	public function composeResult(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, ArrayDimFetch $expr, ?ExpressionResult $dimResult, ExpressionResult $varResult, ExpressionResultStorage $storage, ExpressionContext $context, MutatingScope $beforeScope, MutatingScope $scope, MutatingScope $shortCircuitScope): ExpressionResult
	{
		if ($expr->dim === null || $dimResult === null) {
			return $this->expressionResultFactory->create(
				$scope,
				beforeScope: $beforeScope,
				expr: $expr,
				variableFlow: VariableFlow::sequence($varResult->getVariableFlow(), self::offsetRead($expr, null, $context)),
				hasYield: $varResult->hasYield(),
				isAlwaysTerminating: $varResult->isAlwaysTerminating(),
				throwPoints: $varResult->getThrowPoints(),
				impurePoints: $varResult->getImpurePoints(),
				containsNullsafe: $varResult->containsNullsafe(),
				// `$arr[]` only appears as an assignment target; reading it is a NeverType
				typeCallback: static fn (): Type => new NeverType(),
				specifyTypesCallback: fn (TypeSpecifierContext $context, bool $nativeTypesPromoted): SpecifiedTypes => $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $context),
				dependencies: $varResult->getDependencies(),
			);
		}

		$throwPoints = array_merge($dimResult->getThrowPoints(), $varResult->getThrowPoints());
		$impurePoints = array_merge($dimResult->getImpurePoints(), $varResult->getImpurePoints());

		$varType = $varResult->getType();
		// an offset read that is a link in a nullsafe chain may never run - see
		// MethodCallHandler::processExpr().
		$mayShortCircuit = $varResult->containsNullsafe() && TypeCombinator::containsNull($varType);
		if ($mayShortCircuit) {
			$scope = $scope->mergeWith($shortCircuitScope);
		}
		$offsetGetCall = null;
		if (!$varType->isArray()->yes() && !(new ObjectType(ArrayAccess::class))->isSuperTypeOf($varType)->no()) {
			$throwPoints = array_merge($throwPoints, $this->methodThrowPointHelper->getThrowPointsForCallOnType(
				$scope,
				$context,
				$varType,
				new MethodCall(new TypeExpr($varType), 'offsetGet'),
			));
			// the offsetGet return type resolves directly in the typeCallback (per
			// flavour); the fabricated node is only the payload dynamic return
			// type extensions receive - nothing walks it. Gated by the same
			// maybe-ArrayAccess condition, so plain arrays never reach it.
			$offsetGetCall = new MethodCall($expr->var, new Identifier('offsetGet'), [new Arg($expr->dim)], [TemplateArgumentFrame::SYNTHETIC_SITE_ATTRIBUTE => true]);
		}

		$result = $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			variableFlow: VariableFlow::sequence(
				$varResult->getVariableFlow(),
				// the dimension was not evaluated in the short-circuited world
				$mayShortCircuit
					? VariableFlow::choice($dimResult->getVariableFlow(), null)
					: $dimResult->getVariableFlow(),
				self::offsetRead($expr, $dimResult, $context),
				VariableFlowBuilder::effects($expr, $throwPoints, $offsetGetCall !== null, $scope),
			),
			hasYield: $dimResult->hasYield() || $varResult->hasYield(),
			isAlwaysTerminating: (!$mayShortCircuit && $dimResult->isAlwaysTerminating()) || $varResult->isAlwaysTerminating(),
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			containsNullsafe: $varResult->containsNullsafe(),
			issetabilityDescriptor: IssetabilityDescriptor::offset($varResult, $dimResult),
			typeCallback: function (bool $nativeTypesPromoted) use ($varResult, $dimResult, $offsetGetCall, $scope): Type {
				$offsetAccessibleType = ($nativeTypesPromoted ? $varResult->getNativeType() : $varResult->getType());
				$shortCircuit = static fn (Type $type): Type => $varResult->containsNullsafe() && TypeCombinator::containsNull($offsetAccessibleType)
					? TypeCombinator::addNull($type)
					: $type;

				if (
					$offsetGetCall !== null
					&& !$offsetAccessibleType->isArray()->yes()
					&& (new ObjectType(ArrayAccess::class))->isSuperTypeOf($offsetAccessibleType)->yes()
				) {
					if ($nativeTypesPromoted) {
						$methodReflection = $scope->getMethodReflection($offsetAccessibleType, 'offsetGet');
						if ($methodReflection === null) {
							return $shortCircuit(new ErrorType());
						}

						return $shortCircuit(ParametersAcceptorSelector::combineAcceptors($methodReflection->getVariants())->getNativeReturnType());
					}

					return $shortCircuit($this->methodCallReturnTypeHelper->methodCallReturnType($scope, $offsetAccessibleType, 'offsetGet', $offsetGetCall) ?? new ErrorType());
				}

				return $shortCircuit($offsetAccessibleType->getOffsetValueType(($nativeTypesPromoted ? $dimResult->getNativeType() : $dimResult->getType())));
			},
			specifyTypesCallback: fn (TypeSpecifierContext $context, bool $nativeTypesPromoted): SpecifiedTypes => $this->defaultNarrowingHelper->specifyDefaultTypesWithNullsafeFan($expr, $context, $beforeScope, $nativeTypesPromoted),
		);

		// the classes in the type of the value at the offset
		return $result->withDependencies(Dependencies::merge(
			$varResult->getDependencies(),
			$dimResult->getDependencies(),
			Dependencies::create($beforeScope->getFile(), [$result->getType()]),
		));
	}

	private static function offsetRead(ArrayDimFetch $expr, ?ExpressionResult $dimResult, ExpressionContext $context): ?VariableFlow
	{
		if ($context->isUnsetTarget() || !$expr->var instanceof Expr\Variable || !is_string($expr->var->name)) {
			return null;
		}
		$target = $context->getValueFlowTarget();
		return VariableFlow::read($expr->var->name, $target?->getId(), offset: $dimResult !== null ? VariableWriteOffset::fromType($dimResult->getType()) : null);
	}

}
