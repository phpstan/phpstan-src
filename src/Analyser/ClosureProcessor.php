<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ExprHandler\ArrowFunctionHandler;
use PHPStan\Analyser\ExprHandler\Helper\ClosureParameterResolver;
use PHPStan\Analyser\ExprHandler\Helper\ClosureTypeResolver;
use PHPStan\Analyser\ExprHandler\Helper\ClosureWalkTemplateTypes;
use PHPStan\Analyser\ExprHandler\Helper\ContextualClosureParameterResolver;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\Generics\TemplateArgumentStats;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\Node\InClosureNode;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Node\PropertyAssignNode;
use PHPStan\Node\ReturnAfterFinallyNode;
use PHPStan\Node\ReturnStatement;
use PHPStan\Parser\ArrowFunctionArgVisitor;
use PHPStan\Parser\ClosureArgVisitor;
use PHPStan\Parser\ImmediatelyInvokedClosureVisitor;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\Php\DummyParameter;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ClosureType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function array_merge;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;

/**
 * Walks closure and arrow function bodies for NodeScopeResolver and builds
 * the closure types from what the walk gathered (return statements, yields,
 * impure points, by-ref use convergence).
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ClosureProcessor.cpp')]
final class ClosureProcessor
{

	public function __construct(
		private Container $container,
		private ExpressionResultFactory $expressionResultFactory,
		private ClosureParameterResolver $closureParameterResolver,
		private ClosureTypeResolver $closureTypeResolver,
		private ContextualClosureParameterResolver $contextualClosureParameterResolver,
		private ClosureSignatureInference $closureSignatureInference,
	)
	{
	}

	/**
	 * Looked up instead of injected: parameters walk their attributes, attribute
	 * arguments are call arguments walked by ArgumentsHandler, and those walk
	 * closure arguments through this class - a closure in an attribute argument
	 * recurses back here, which constructor injection cannot express.
	 */
	private function getParametersProcessor(): ParametersProcessor
	{
		return $this->container->getByType(ParametersProcessor::class);
	}

	/**
	 * Looked up instead of injected for the same reason as getParametersProcessor().
	 */
	private function getAttributesHandler(): AttributesHandler
	{
		return $this->container->getByType(AttributesHandler::class);
	}

	/**
	 * Returns what the attributes and the parameters of the closure or arrow function depend on.
	 *
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	private function processAttributeGroupsAndParams(
		NodeScopeResolver $nodeScopeResolver,
		Node\Stmt $stmt,
		Expr\Closure|Expr\ArrowFunction $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
	): ?Dependencies
	{
		return Dependencies::merge(
			$this->getAttributesHandler()->processAttributeGroups($nodeScopeResolver, $stmt, $expr->attrGroups, $scope, $storage, $nodeCallback),
			$this->getParametersProcessor()->processParams($nodeScopeResolver, $stmt, $expr->params, $scope, $storage, $nodeCallback),
		);
	}

	/**
	 * Set by ArgumentsHandler on a closure or arrow function written as a call
	 * argument: whether the parameter calls it during the call - decided like
	 * ArgumentsHandler::callCallbackImmediately(), so an untagged method
	 * parameter needs @param-immediately-invoked-callable.
	 */
	private const INVOKED_DURING_CALL_ATTRIBUTE = 'phpstanInvokedDuringCall';

	public static function markCallbackArgument(Expr\Closure|Expr\ArrowFunction $expr, bool $invokedDuringCall): void
	{
		$expr->setAttribute(self::INVOKED_DURING_CALL_ATTRIBUTE, $invokedDuringCall);
	}

	/**
	 * The function's scope as it runs. It sees the objects it captures by
	 * handle, so a property narrowed where it is created can be reassigned
	 * before it runs - unless it runs right where it is written: invoked
	 * immediately, or passed to a parameter that calls it during the call.
	 * Every walk of the body enters through here.
	 */
	private static function enterWhereInvoked(MutatingScope $functionScope, Expr\Closure|Expr\ArrowFunction $expr): MutatingScope
	{
		if (
			$expr->getAttribute(ImmediatelyInvokedClosureVisitor::ATTRIBUTE_NAME) === true
			|| $expr->getAttribute(self::INVOKED_DURING_CALL_ATTRIBUTE) === true
		) {
			return $functionScope;
		}

		return $functionScope->forgetMutablePropertyFetches();
	}

	/**
	 * The scope the function is created in, with the `$this` and the class
	 * scope it runs with where it is bound (see
	 * ClosureSignatureInference::getBodyThis()).
	 */
	private function enterBoundThis(MutatingScope $scope, Expr\Closure|Expr\ArrowFunction $expr): MutatingScope
	{
		$bodyThis = $this->closureSignatureInference->getBodyThis($scope, $expr);
		if ($bodyThis === null) {
			return $scope;
		}

		return $scope->assignVariable('this', $bodyThis[0], new ObjectWithoutClassType(), TrinaryLogic::createYes())
			->withClosureBindScopeClasses($bodyThis[1]);
	}

	/**
	 * Guards the walks of getClosureType(): a closure whose body asks for its
	 * own type (use (&$self)) is answered with its signature from the second
	 * nested walk on.
	 */
	private static int $closureTypeWalkDepth = 0;

	/**
	 * Counts the closure types the depth guard answered without a walk. A
	 * walk that sees it change stored the types of nested closures it could
	 * not walk, so its return types are priced again on the scope once the
	 * guard is lower. The scopes they are priced on first forget the types
	 * the walk memoized on them, which hold the same declared return types.
	 * That pricing walks every closure it asks, so the walk then restores the
	 * count: the walks around it keep what they stored instead of pricing
	 * their returns again and walking it once more.
	 */
	private static int $cappedClosureTypeWalks = 0;

	/**
	 * The type of a closure or arrow function whose expression result is not
	 * stored: asked before its own walk stored it (its body asks for it, a
	 * callable parameter is derived from it while it is processed), priced
	 * for a call argument walked on demand, or typed for other parameter or
	 * by-ref use types than the ones it is written with. The body is walked
	 * here, without reporting anything - this is the only body walk besides
	 * processClosureNode()/processArrowFunctionNode(), so a closure is always
	 * entered the same way.
	 *
	 * $passedToType types the parameters like a callable parameter the closure
	 * is passed to does - FuncCallHandler passes the arguments of an invocation.
	 * $byRefUseTypes types variables the closure uses by reference, which the
	 * walk otherwise enters as mixed - resolveAssignedClosureType().
	 *
	 * @param array<string, Type> $byRefUseTypes
	 */
	public function getClosureType(
		MutatingScope $scope,
		Expr\Closure|Expr\ArrowFunction $expr,
		?ExpressionResultStorage $storage = null,
		?Type $passedToType = null,
		array $byRefUseTypes = [],
	): ClosureType
	{
		$templateSuffix = '@' . spl_object_id($expr);
		[$passedToType, $nativePassedToType] = $this->closureTypeResolver->getWalkPassedToTypes($scope, $passedToType, $templateSuffix);
		$cached = $this->closureTypeResolver->findCachedClosureType($scope, $expr, $storage, $passedToType, $nativePassedToType, $byRefUseTypes, $templateSuffix);
		if ($cached !== null) {
			return $cached;
		}
		if (self::$closureTypeWalkDepth >= 2) {
			self::$cappedClosureTypeWalks++;
			return $this->closureTypeResolver->getShallowClosureType($scope, $expr, $storage, $passedToType);
		}
		if (TemplateArgumentStats::$enabled) {
			TemplateArgumentStats::increment('closureTypeBodyWalks');
		}

		$nodeScopeResolver = $this->container->getByType(NodeScopeResolver::class);
		$parameterTypes = $this->contextualClosureParameterResolver->resolve($scope, $expr, $storage, $passedToType, $nativePassedToType);
		$invalidateExpressions = [];
		$impurePoints = [];
		self::$closureTypeWalkDepth++;
		$cappedBefore = self::$cappedClosureTypeWalks;
		$walkStorage = new ExpressionResultStorage();
		if ($expr instanceof Expr\ArrowFunction) {
			$arrowScope = self::enterWhereInvoked($this->enterBoundThis($scope, $expr)->enterArrowFunctionWithoutReflection($expr, $parameterTypes->parameters, $parameterTypes->nativeParameters), $expr);
			$arrowScope->pushExpressionResultStorage($walkStorage);
			try {
				$exprResult = $nodeScopeResolver->processExprNode(
					new Node\Stmt\Expression($expr->expr),
					$expr->expr,
					$arrowScope,
					$walkStorage,
					self::createClosureTypeGatherer($arrowScope, $impurePoints, $invalidateExpressions),
					ExpressionContext::createDeep(),
				);
			} finally {
				$arrowScope->popExpressionResultStorage();
				self::$closureTypeWalkDepth--;
			}

			$capped = self::$cappedClosureTypeWalks !== $cappedBefore;
			if ($capped) {
				$arrowScope->resolvedTypes = [];
			}
			$type = ClosureWalkTemplateTypes::restore($this->closureTypeResolver->buildClosureTypeForArrowFunction(
				$scope,
				$expr,
				$arrowScope,
				array_map(static fn (InternalThrowPoint $throwPoint) => $throwPoint->toPublic(), $exprResult->getThrowPoints()),
				array_merge($impurePoints, $exprResult->getImpurePoints()),
				$invalidateExpressions,
				false,
				$capped ? null : $walkStorage,
				$passedToType,
				$nativePassedToType,
				$byRefUseTypes,
			), $templateSuffix);
			self::$cappedClosureTypeWalks = $cappedBefore;

			return $type;
		}

		$closureScope = self::enterWhereInvoked($this->enterBoundThis($scope, $expr)->enterAnonymousFunctionWithoutReflection($expr, $parameterTypes->parameters, $parameterTypes->nativeParameters), $expr);
		foreach ($byRefUseTypes as $name => $byRefUseType) {
			$closureScope = $closureScope->assignVariable($name, $byRefUseType, $byRefUseType, TrinaryLogic::createYes());
		}
		$returnStatements = [];
		$yieldStatements = [];
		$executionEnds = [];
		$closureScope->pushExpressionResultStorage($walkStorage);
		try {
			$statementResult = $nodeScopeResolver->processStmtNodesInternal(
				$expr,
				$expr->stmts,
				$closureScope,
				$walkStorage,
				self::createClosureTypeGatherer($closureScope, $impurePoints, $invalidateExpressions, $returnStatements, $yieldStatements, $executionEnds),
				// while the enclosing body observes, the body's template arguments
				// stay unresolved in the closure type, like those of an arrow
				// function: where the returned value goes decides them
				StatementContext::createTopLevel($scope->getCurrentTemplateArgumentFrame()?->isObservingClosures() !== true),
			);
		} finally {
			$closureScope->popExpressionResultStorage();
			self::$closureTypeWalkDepth--;
		}

		$capped = self::$cappedClosureTypeWalks !== $cappedBefore;
		if ($capped) {
			foreach ([...$returnStatements, ...$yieldStatements] as [, $readScope]) {
				$readScope->toWalkScope()->resolvedTypes = [];
			}
		}
		$type = ClosureWalkTemplateTypes::restore($this->closureTypeResolver->buildClosureTypeForClosure(
			$scope,
			$expr,
			$returnStatements,
			$yieldStatements,
			$executionEnds,
			$statementResult->getThrowPoints(),
			array_merge($impurePoints, $statementResult->getImpurePoints()),
			$invalidateExpressions,
			false,
			$capped ? null : $walkStorage,
			$passedToType,
			$nativePassedToType,
			$byRefUseTypes,
		), $templateSuffix);
		self::$cappedClosureTypeWalks = $cappedBefore;

		return $type;
	}

	/**
	 * The node callback of a getClosureType() walk: gathers what the closure
	 * type is built from, for nodes of the walked function only.
	 *
	 * @param ImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param list<array{Return_, Scope}> $returnStatements
	 * @param list<array{Expr\Yield_|Expr\YieldFrom, Scope}> $yieldStatements
	 * @param list<ExecutionEndNode> $executionEnds
	 * @return callable(Node, Scope): void
	 */
	private static function createClosureTypeGatherer(MutatingScope $functionScope, array &$impurePoints, array &$invalidateExpressions, array &$returnStatements = [], array &$yieldStatements = [], array &$executionEnds = []): callable
	{
		return static function (Node $node, Scope $scope) use ($functionScope, &$impurePoints, &$invalidateExpressions, &$returnStatements, &$yieldStatements, &$executionEnds): void {
			if ($scope->getAnonymousFunctionReflection() !== $functionScope->getAnonymousFunctionReflection()) {
				return;
			}
			if ($node instanceof InvalidateExprNode) {
				$invalidateExpressions[] = $node;
				return;
			}
			if ($node instanceof PropertyAssignNode) {
				$impurePoints[] = new ImpurePoint($scope, $node, 'propertyAssign', 'property assignment', true);
				$invalidateExpressions[] = new InvalidateExprNode($node->getPropertyFetch());
				return;
			}
			if ($node instanceof ExecutionEndNode) {
				$executionEnds[] = $node;
				return;
			}
			if ($node instanceof Return_) {
				$returnStatements[] = [$node, $scope];
				return;
			}
			if (!$node instanceof Expr\Yield_ && !$node instanceof Expr\YieldFrom) {
				return;
			}

			$yieldStatements[] = [$node, $scope];
		};
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function processClosureNode(
		NodeScopeResolver $nodeScopeResolver,
		Node\Stmt $stmt,
		Expr\Closure $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		ExpressionContext $context,
		?Type $passedToType,
		?Type $nativePassedToType = null,
	): ProcessClosureResult
	{
		return $this->processClosureNodeInternal($nodeScopeResolver, $stmt, $expr, $scope, $storage, $nodeCallback, $context, $passedToType, $nativePassedToType);
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	private function processClosureNodeInternal(
		NodeScopeResolver $nodeScopeResolver,
		Node\Stmt $stmt,
		Expr\Closure $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		ExpressionContext $context,
		?Type $passedToType,
		?Type $nativePassedToType = null,
	): ProcessClosureResult
	{
		$parametersDependencies = $this->processAttributeGroupsAndParams($nodeScopeResolver, $stmt, $expr, $scope, $storage, $nodeCallback);

		$byRefUses = [];

		$closureCallArgs = $expr->getAttribute(ClosureArgVisitor::ATTRIBUTE_NAME);
		$parameterTypes = $this->closureParameterResolver->resolve($scope, $expr, $storage, $closureCallArgs, $passedToType, $nativePassedToType);
		$callableParameters = $parameterTypes->parameters;
		$nativeCallableParameters = $parameterTypes->nativeParameters;
		[$expectedReturnType, $nativeExpectedReturnType] = $this->contextualClosureParameterResolver->resolveExpectedReturnTypes($scope, $expr, $passedToType, $nativePassedToType);
		// the closure's own body may invoke it (use (&$self)): its sites must
		// exist before the body is observed
		if ($this->closureSignatureInference->isObserving($scope)) {
			$scope = $scope->addTemplateArgumentConstraints($this->closureSignatureInference->collectSites($scope, $this->closureTypeResolver->getShallowClosureType($scope, $expr, $storage)));
		}

		$useScope = $scope;
		foreach ($expr->uses as $use) {
			if ($use->byRef) {
				$byRefUses[] = $use;
				$useScope = $useScope->enterExpressionAssign($use->var);

				$inAssignRightSideVariableName = $context->getInAssignRightSideVariableName();
				$inAssignRightSideExpr = $context->getInAssignRightSideExpr();
				if (
					$inAssignRightSideVariableName === $use->var->name
					&& $inAssignRightSideExpr !== null
				) {
					// a call's type is carried by the context (see
					// ExpressionContext::enterAssignRightSideCallArgs()); a closure
					// right side resolves through the closure type resolver
					$inAssignRightSideType = $context->getInAssignRightSideType() ?? $this->resolveAssignedClosureType($inAssignRightSideExpr, $expr, $scope, $inAssignRightSideVariableName);
					if ($inAssignRightSideType instanceof ClosureType) {
						$variableType = $inAssignRightSideType;
					} else {
						$alreadyHasVariableType = $scope->hasVariableType($inAssignRightSideVariableName);
						if ($alreadyHasVariableType->no()) {
							$variableType = TypeCombinator::union(new NullType(), $inAssignRightSideType);
						} else {
							$variableType = TypeCombinator::union($scope->getVariableType($inAssignRightSideVariableName), $inAssignRightSideType);
						}
					}
					$inAssignRightSideNativeType = $context->getInAssignRightSideNativeType() ?? $this->resolveAssignedClosureType($inAssignRightSideExpr, $expr, $scope->doNotTreatPhpDocTypesAsCertain(), $inAssignRightSideVariableName);
					if ($inAssignRightSideNativeType instanceof ClosureType) {
						$variableNativeType = $inAssignRightSideNativeType;
					} else {
						$alreadyHasVariableType = $scope->hasVariableType($inAssignRightSideVariableName);
						if ($alreadyHasVariableType->no()) {
							$variableNativeType = TypeCombinator::union(new NullType(), $inAssignRightSideNativeType);
						} else {
							$variableNativeType = TypeCombinator::union($scope->getVariableType($inAssignRightSideVariableName), $inAssignRightSideNativeType);
						}
					}
					$scope = $scope->assignVariable($inAssignRightSideVariableName, $variableType, $variableNativeType, TrinaryLogic::createYes());
				}
			}
			$nodeScopeResolver->processExprNode($stmt, $use->var, $useScope, $storage, $nodeCallback, $context->withoutValueFlow());
			if (is_string($use->var->name) && $scope->hasVariableType($use->var->name)->yes() && $this->closureSignatureInference->isObserving($scope)) {
				$scope = $scope->addTemplateArgumentConstraints(ClosureSignatureInference::collectCaptureEscapes($scope->getVariableType($use->var->name)));
			}
			if (!$use->byRef) {
				continue;
			}

			$useScope = $useScope->exitExpressionAssign($use->var);
		}

		if ($expr->returnType !== null) {
			$nodeScopeResolver->callNodeCallback($nodeCallback, $expr->returnType, $scope, $storage);
		}

		// the second pass of a body whose observation followed the closure: every
		// invocation seen (local) - the effects apply where it runs and the body
		// is analysed once all of them are known (see
		// processDeferredByRefClosureBody()); escaped - the fixpoint starts from
		// the states it was created in and invoked from. Both enter with the
		// creation state joined with the invocations' ones
		$byRefMode = count($byRefUses) > 0 ? $this->closureSignatureInference->getByRefSiteMode($scope, $expr) : null;
		$byRefEntrySource = $scope;
		if ($byRefMode !== null) {
			foreach ($byRefUses as $use) {
				if (!is_string($use->var->name)) {
					continue;
				}
				$seed = $this->closureSignatureInference->getByRefSeed($scope, $expr, $use->var->name);
				if ($seed === null) {
					continue;
				}
				$byRefEntrySource = $byRefEntrySource->assignVariable($use->var->name, $seed, $seed, TrinaryLogic::createYes());
			}
		}
		$bodyNodeCallback = $byRefMode === 'local' ? new NoopNodeCallback() : $nodeCallback;

		$closureScope = self::enterWhereInvoked($this->enterBoundThis($scope, $expr)->enterAnonymousFunction($expr, $callableParameters, $nativeCallableParameters), $expr);
		$closureScope = $closureScope->processClosureScope($byRefEntrySource, null, $byRefUses);
		$closureType = $closureScope->getAnonymousFunctionReflection();
		if (!$closureType instanceof ClosureType) {
			throw new ShouldNotHappenException();
		}

		$nodeScopeResolver->callNodeCallback($bodyNodeCallback, new InClosureNode($closureType, $expr), $closureScope, $storage);

		$executionEnds = [];
		$gatheredReturnStatements = [];
		$gatheredReturnStatementsAfterFinally = [];
		$gatheredReturnStatementsWithScope = [];
		$gatheredYieldStatements = [];
		$gatheredYieldStatementsWithScope = [];
		$closureImpurePoints = [];
		$invalidateExpressions = [];
		$closureStmtsGatherer = static function (Node $node, Scope $scope) use (&$executionEnds, &$gatheredReturnStatements, &$gatheredReturnStatementsAfterFinally, &$gatheredReturnStatementsWithScope, &$gatheredYieldStatements, &$gatheredYieldStatementsWithScope, &$closureScope, &$closureImpurePoints, &$invalidateExpressions): void {
			if ($scope->getAnonymousFunctionReflection() !== $closureScope->getAnonymousFunctionReflection()) {
				return;
			}
			if ($node instanceof PropertyAssignNode) {
				$closureImpurePoints[] = new ImpurePoint(
					$scope,
					$node,
					'propertyAssign',
					'property assignment',
					true,
				);
				$invalidateExpressions[] = new InvalidateExprNode($node->getPropertyFetch());
				return;
			}
			if ($node instanceof ExecutionEndNode) {
				$executionEnds[] = $node;
				return;
			}
			if ($node instanceof ReturnAfterFinallyNode) {
				$gatheredReturnStatementsAfterFinally[] = new ReturnStatement($scope, $node->getReturnNode());
				return;
			}
			if ($node instanceof InvalidateExprNode) {
				$invalidateExpressions[] = $node;
				return;
			}
			if ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
				$gatheredYieldStatements[] = $node;
				$gatheredYieldStatementsWithScope[] = [$node, $scope];
			}
			if (!$node instanceof Return_) {
				return;
			}

			$gatheredReturnStatements[] = new ReturnStatement($scope, $node);
			$gatheredReturnStatementsWithScope[] = [$node, $scope];
		};

		if (count($byRefUses) === 0) {
			$nodeScopeResolver->pushNodeGatherer($closureStmtsGatherer);
			try {
				$statementResult = $nodeScopeResolver->processStmtNodesInternal($expr, $expr->stmts, $closureScope, $storage, $nodeCallback, StatementContext::createTopLevel($context->shouldResolveTemplateArguments())->withExpectedReturnType($expectedReturnType, $nativeExpectedReturnType));
			} finally {
				$nodeScopeResolver->popNodeGatherer();
			}
			$publicStatementResult = $statementResult->toPublic();
			$closureReturnStatementsNodeScope = $this->refineClosureNodeScope($closureScope, $scope, $expr, $gatheredReturnStatementsWithScope, $gatheredYieldStatementsWithScope, $executionEnds, $statementResult->getThrowPoints(), array_merge($closureImpurePoints, $statementResult->getImpurePoints()), $invalidateExpressions, $storage);
			$nodeScopeResolver->callNodeCallback($nodeCallback, new ClosureReturnStatementsNode(
				$expr,
				$gatheredReturnStatements,
				$gatheredReturnStatementsAfterFinally,
				$gatheredYieldStatements,
				$publicStatementResult,
				$executionEnds,
				array_merge($publicStatementResult->getImpurePoints(), $closureImpurePoints),
			), $closureReturnStatementsNodeScope, $storage);
			$nodeScopeResolver->callNodeCallback($nodeCallback, VariableLivenessResolver::resolve($expr, $statementResult->getVariableFlow()), $closureReturnStatementsNodeScope, $storage);

			return new ProcessClosureResult(
				$scope->addTemplateArgumentConstraints($statementResult->getScope()->getTemplateArgumentConstraints()),
				$statementResult->getThrowPoints(),
				$statementResult->getImpurePoints(),
				$invalidateExpressions,
				$gatheredReturnStatementsWithScope,
				$gatheredYieldStatementsWithScope,
				$executionEnds,
				array_merge($closureImpurePoints, $statementResult->getImpurePoints()),
				dependencies: Dependencies::merge($parametersDependencies, $statementResult->getDependencies()),
			);
		}

		$originalStorage = $storage;

		$count = 0;
		$closureResultScope = null;
		$replayBodyRecording = null;
		$replayPassStorage = null;
		$replayPassResult = null;
		$replayEntryScope = null;
		$bodyIsReplayable = $nodeScopeResolver->isReplayableConvergenceBody($expr, $expr->stmts);
		$byRefUseNames = self::getByRefUseNames($byRefUses);
		$closureEntryScope = $closureScope;
		// a local site's entry already holds every invocation's state: one walk
		// for the closure's own results (the rules and the inference of what is
		// inside run in the deferred one)
		while ($byRefMode !== 'local' && $count < NodeScopeResolver::LOOP_SCOPE_ITERATIONS) {
			$prevScope = $closureScope;

			$storage = $originalStorage->duplicate();
			$bodyRecording = $bodyIsReplayable ? new RecordingNodeCallback() : new NoopNodeCallback();
			// deep context, like the loop handlers' own convergence passes: inner
			// loops walk single-pass here and only the final walk below (top-level)
			// runs their full convergence - otherwise every closure-convergence
			// pass would re-converge every inner loop from scratch
			$intermediaryClosureScopeResult = $nodeScopeResolver->processStmtNodesInternal($expr, $expr->stmts, $closureScope, $storage, $bodyRecording, StatementContext::createDeep(resolveTemplateArguments: false)->withExpectedReturnType($expectedReturnType, $nativeExpectedReturnType));
			// the candidate to replace the final walk when this pass's entry
			// turns out to be the fixpoint
			if ($bodyRecording instanceof RecordingNodeCallback) {
				$replayBodyRecording = $bodyRecording;
				$replayPassStorage = $storage;
				$replayPassResult = $intermediaryClosureScopeResult;
				$replayEntryScope = $prevScope;
			}
			$intermediaryClosureScope = $intermediaryClosureScopeResult->getScope();
			foreach ($intermediaryClosureScopeResult->getExitPoints() as $exitPoint) {
				$intermediaryClosureScope = $intermediaryClosureScope->mergeWith($exitPoint->getScope());
			}

			if ($expr->getAttribute(ImmediatelyInvokedClosureVisitor::ATTRIBUTE_NAME) === true) {
				$closureResultScope = $intermediaryClosureScope;
				break;
			}

			$closureScope = self::enterWhereInvoked($scope->enterAnonymousFunction($expr, $callableParameters, $nativeCallableParameters), $expr);
			$closureScope = $closureScope->processClosureScope($intermediaryClosureScope, $prevScope, $byRefUses);

			if ($closureScope->equals($prevScope)) {
				break;
			}
			if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
				$closureScope = $prevScope->generalizeWith($closureScope, $byRefUseNames, $closureEntryScope);
			}
			$count++;
		}
		if ($count >= NodeScopeResolver::LOOP_SCOPE_ITERATIONS) {
			// the limit is only a safety net - by-ref variables still changing
			// after it did not converge, so they keep no type
			$closureScope = $closureScope->forgetLoopWrittenVariables($byRefUseNames);
		}

		$closureResultScope ??= $closureScope;

		$storage = $originalStorage;
		$nodeScopeResolver->pushNodeGatherer($closureStmtsGatherer);
		try {
			if (
				$replayBodyRecording !== null
				&& $closureScope->equals($replayEntryScope)
			) {
				// the final walk would repeat the recorded fixpoint pass exactly
				// (same entry scope, deterministic walk) - adopt the pass's result
				// and replay its emissions through the real callback instead.
				// The pass's own entry scope takes over: the recorded pairs carry
				// its anonymous-function reflection, which the gatherer's filter
				// compares by identity (the state is equals-identical anyway).
				$closureScope = $replayEntryScope;
				$originalStorage->mergeResults($replayPassStorage);
				$nodeScopeResolver->replayRecording($replayBodyRecording, $bodyNodeCallback, $originalStorage, $closureScope);
				$statementResult = $replayPassResult;
			} else {
				$statementResult = $nodeScopeResolver->processStmtNodesInternal($expr, $expr->stmts, $closureScope, $storage, $bodyNodeCallback, StatementContext::createTopLevel($context->shouldResolveTemplateArguments())->withExpectedReturnType($expectedReturnType, $nativeExpectedReturnType));
			}
		} finally {
			$nodeScopeResolver->popNodeGatherer();
		}
		$publicStatementResult = $statementResult->toPublic();
		$closureReturnStatementsNodeScope = $this->refineClosureNodeScope($closureScope, $scope, $expr, $gatheredReturnStatementsWithScope, $gatheredYieldStatementsWithScope, $executionEnds, $statementResult->getThrowPoints(), array_merge($closureImpurePoints, $statementResult->getImpurePoints()), $invalidateExpressions, $storage);
		$nodeScopeResolver->callNodeCallback($bodyNodeCallback, new ClosureReturnStatementsNode(
			$expr,
			$gatheredReturnStatements,
			$gatheredReturnStatementsAfterFinally,
			$gatheredYieldStatements,
			$publicStatementResult,
			$executionEnds,
			array_merge($publicStatementResult->getImpurePoints(), $closureImpurePoints),
		), $closureReturnStatementsNodeScope, $storage);
		$nodeScopeResolver->callNodeCallback($bodyNodeCallback, VariableLivenessResolver::resolve($expr, $statementResult->getVariableFlow()), $closureReturnStatementsNodeScope, $storage);

		$exitScope = $statementResult->getScope();
		foreach ($statementResult->getExitPoints() as $exitPoint) {
			$exitScope = $exitScope->mergeWith($exitPoint->getScope());
		}

		return new ProcessClosureResult(
			$scope->addTemplateArgumentConstraints($statementResult->getScope()->getTemplateArgumentConstraints()),
			$statementResult->getThrowPoints(),
			$statementResult->getImpurePoints(),
			$invalidateExpressions,
			$gatheredReturnStatementsWithScope,
			$gatheredYieldStatementsWithScope,
			$executionEnds,
			array_merge($closureImpurePoints, $statementResult->getImpurePoints()),
			// nothing runs at creation - an undefined by-ref variable is defined as null
			$byRefMode === 'local' ? $scope : $closureResultScope,
			$byRefUses,
			// a local site's body is walked for its rules in the deferred walk, see processDeferredByRefClosureBody()
			Dependencies::merge($parametersDependencies, $byRefMode === 'local' ? null : $statementResult->getDependencies()),
			$exitScope,
		);
	}

	/**
	 * An invocation of a closure whose by-ref effects apply where it runs: its
	 * body is walked from the invocation's state - the by-ref variables as they
	 * are here, the other uses as they were captured at the closure's creation,
	 * the parameters as the arguments - once, or until the by-ref variables
	 * converge when the invocation may repeat unseen (the closure escaped, or
	 * the observation pass, which must contain every narrower second pass). The
	 * by-ref variables leave with the body's exit types.
	 *
	 * @param array<int, Type> $argumentTypes by position
	 * @return array{MutatingScope, list<InternalThrowPoint>}
	 */
	public function processByRefInvocation(
		NodeScopeResolver $nodeScopeResolver,
		Expr\Closure $expr,
		Expr $call,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		array $argumentTypes,
		MutatingScope $creationScope,
		bool $untilFixpoint,
	): array
	{
		$byRefUses = [];
		foreach ($expr->uses as $use) {
			if (!$use->byRef) {
				continue;
			}
			$byRefUses[] = $use;
		}
		$callableParameters = [];
		foreach ($expr->params as $i => $param) {
			if ($param->variadic || !$param->var instanceof Variable || !is_string($param->var->name)) {
				break;
			}
			$callableParameters[] = new DummyParameter($param->var->name, $argumentTypes[$i] ?? new MixedType(), false, null, false, null);
		}
		$enter = fn (MutatingScope $byRefSource): MutatingScope => $this->enterWithCapturedUses($scope, $expr, $callableParameters, $creationScope)->processClosureScope($byRefSource, null, $byRefUses);

		$entryScope = $enter($scope);
		$frame = $scope->getCurrentTemplateArgumentFrame();
		$walk = null;
		// the body entered in a state it was already walked from, in the same
		// pass: a closure invoked many times mostly re-enters one of a few states
		foreach ($storage->findByRefInvocationWalks($expr) as $storedWalk) {
			[$walkFrame, $walkUntilFixpoint, $walkNativeTypesPromoted, $walkEntryScope] = $storedWalk;
			if (
				$walkFrame !== $frame
				|| $walkUntilFixpoint !== $untilFixpoint
				|| $walkNativeTypesPromoted !== $scope->nativeTypesPromoted
				|| !$walkEntryScope->equals($entryScope)
			) {
				continue;
			}
			$walk = $storedWalk;
			break;
		}
		if ($walk === null) {
			[$exitScope, $bodyThrowPoints] = $this->walkByRefInvocation($nodeScopeResolver, $expr, $scope, $storage, $entryScope, $enter, $byRefUses, $untilFixpoint);
			$walk = [$frame, $untilFixpoint, $scope->nativeTypesPromoted, $entryScope, $exitScope, $bodyThrowPoints];
			$storage->storeByRefInvocationWalk($expr, $walk);
		}
		[, , , , $exitScope, $bodyThrowPoints] = $walk;

		$throwPoints = [];
		foreach ($bodyThrowPoints as $throwPoint) {
			$throwScope = $this->assignByRefUses($scope, $throwPoint->getScope(), $byRefUses);
			$throwPoints[] = $throwPoint->isExplicit()
				? InternalThrowPoint::createExplicit($throwScope, $throwPoint->getType(), $call, $throwPoint->canContainAnyThrowable())
				: InternalThrowPoint::createImplicit($throwScope, $call);
		}

		return [$this->assignByRefUses($scope, $exitScope, $byRefUses), $throwPoints];
	}

	/**
	 * The walks of processByRefInvocation() from the entry scope: the body's
	 * exit scope and throw points, in the closure's own scope.
	 *
	 * @param callable(MutatingScope): MutatingScope $enter
	 * @param Node\ClosureUse[] $byRefUses
	 * @return array{MutatingScope, list<InternalThrowPoint>}
	 */
	private function walkByRefInvocation(
		NodeScopeResolver $nodeScopeResolver,
		Expr\Closure $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		MutatingScope $entryScope,
		callable $enter,
		array $byRefUses,
		bool $untilFixpoint,
	): array
	{
		$exitScope = null;
		$throwPoints = [];
		$byRefUseNames = self::getByRefUseNames($byRefUses);
		$invocationEntryScope = $entryScope;
		$count = 0;
		do {
			$result = $nodeScopeResolver->processStmtNodesInternal($expr, $expr->stmts, $entryScope, $storage->duplicate(), new NoopNodeCallback(), StatementContext::createTopLevel(false));
			$passExitScope = $result->getScope();
			foreach ($result->getExitPoints() as $exitPoint) {
				$passExitScope = $passExitScope->mergeWith($exitPoint->getScope());
			}
			$exitScope = $exitScope === null ? $passExitScope : $exitScope->mergeWith($passExitScope);
			foreach ($result->getThrowPoints() as $throwPoint) {
				$throwPoints[] = $throwPoint;
			}
			if (!$untilFixpoint) {
				break;
			}

			// the next run starts from any state a run may have left
			$nextEntryScope = $enter($this->assignByRefUses($scope, $entryScope, $byRefUses)->mergeWith($this->assignByRefUses($scope, $passExitScope, $byRefUses)));
			if ($nextEntryScope->equals($entryScope)) {
				break;
			}
			if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
				$nextEntryScope = $entryScope->generalizeWith($nextEntryScope, $byRefUseNames, $invocationEntryScope);
			}
			$entryScope = $nextEntryScope;
			$count++;
		} while ($count < NodeScopeResolver::LOOP_SCOPE_ITERATIONS);

		if ($untilFixpoint) {
			// zero or more runs: the state before them joins the ones after
			$exitScope = $exitScope->mergeWith($entryScope);
			if ($count >= NodeScopeResolver::LOOP_SCOPE_ITERATIONS) {
				// the limit is only a safety net - by-ref variables still
				// changing after it did not converge, so they keep no type
				$exitScope = $exitScope->forgetLoopWrittenVariables($byRefUseNames);
			}
		}

		return [$exitScope, $throwPoints];
	}

	/**
	 * The one walk of the body of a closure whose every invocation was seen,
	 * after the enclosing body's second pass, entered from the scope it was
	 * created in: the by-ref variables as the union of their types at the
	 * invocations (as at the creation when there was none). The rules inside
	 * the body are reported here. Returns what the body depends on.
	 *
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 * @param array<string, Type> $byRefEntryTypes
	 */
	public function processDeferredByRefClosureBody(
		NodeScopeResolver $nodeScopeResolver,
		Expr\Closure $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		array $byRefEntryTypes,
	): ?Dependencies
	{
		$parameterTypes = $this->closureParameterResolver->resolve($scope, $expr, $storage, $expr->getAttribute(ClosureArgVisitor::ATTRIBUTE_NAME), null, null);
		[$expectedReturnType, $nativeExpectedReturnType] = $this->contextualClosureParameterResolver->resolveExpectedReturnTypes($scope, $expr, null, null);
		$byRefUses = [];
		$byRefSource = $scope;
		foreach ($expr->uses as $use) {
			if (!$use->byRef || !is_string($use->var->name)) {
				continue;
			}
			$byRefUses[] = $use;
			if (!isset($byRefEntryTypes[$use->var->name])) {
				continue;
			}
			$type = $byRefEntryTypes[$use->var->name];
			$byRefSource = $byRefSource->assignVariable($use->var->name, $type, $type, TrinaryLogic::createYes());
		}
		$closureScope = self::enterWhereInvoked($scope->enterAnonymousFunction($expr, $parameterTypes->parameters, $parameterTypes->nativeParameters), $expr)->processClosureScope($byRefSource, null, $byRefUses);
		$closureType = $closureScope->getAnonymousFunctionReflection();
		if (!$closureType instanceof ClosureType) {
			throw new ShouldNotHappenException();
		}
		$nodeScopeResolver->callNodeCallback($nodeCallback, new InClosureNode($closureType, $expr), $closureScope, $storage);

		$executionEnds = [];
		$gatheredReturnStatements = [];
		$gatheredReturnStatementsAfterFinally = [];
		$gatheredReturnStatementsWithScope = [];
		$gatheredYieldStatements = [];
		$gatheredYieldStatementsWithScope = [];
		$closureImpurePoints = [];
		$invalidateExpressions = [];
		$closureStmtsGatherer = static function (Node $node, Scope $nodeScope) use (&$executionEnds, &$gatheredReturnStatements, &$gatheredReturnStatementsAfterFinally, &$gatheredReturnStatementsWithScope, &$gatheredYieldStatements, &$gatheredYieldStatementsWithScope, &$closureScope, &$closureImpurePoints, &$invalidateExpressions): void {
			if ($nodeScope->getAnonymousFunctionReflection() !== $closureScope->getAnonymousFunctionReflection()) {
				return;
			}
			if ($node instanceof PropertyAssignNode) {
				$closureImpurePoints[] = new ImpurePoint($nodeScope, $node, 'propertyAssign', 'property assignment', true);
				$invalidateExpressions[] = new InvalidateExprNode($node->getPropertyFetch());
				return;
			}
			if ($node instanceof ExecutionEndNode) {
				$executionEnds[] = $node;
				return;
			}
			if ($node instanceof ReturnAfterFinallyNode) {
				$gatheredReturnStatementsAfterFinally[] = new ReturnStatement($nodeScope, $node->getReturnNode());
				return;
			}
			if ($node instanceof InvalidateExprNode) {
				$invalidateExpressions[] = $node;
				return;
			}
			if ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
				$gatheredYieldStatements[] = $node;
				$gatheredYieldStatementsWithScope[] = [$node, $nodeScope];
			}
			if (!$node instanceof Return_) {
				return;
			}

			$gatheredReturnStatements[] = new ReturnStatement($nodeScope, $node);
			$gatheredReturnStatementsWithScope[] = [$node, $nodeScope];
		};

		$nodeScopeResolver->pushNodeGatherer($closureStmtsGatherer);
		try {
			$statementResult = $nodeScopeResolver->processStmtNodesInternal($expr, $expr->stmts, $closureScope, $storage, $nodeCallback, StatementContext::createTopLevel(true)->withExpectedReturnType($expectedReturnType, $nativeExpectedReturnType));
		} finally {
			$nodeScopeResolver->popNodeGatherer();
		}
		$publicStatementResult = $statementResult->toPublic();
		$closureReturnStatementsNodeScope = $this->refineClosureNodeScope($closureScope, $scope, $expr, $gatheredReturnStatementsWithScope, $gatheredYieldStatementsWithScope, $executionEnds, $statementResult->getThrowPoints(), array_merge($closureImpurePoints, $statementResult->getImpurePoints()), $invalidateExpressions, $storage);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new ClosureReturnStatementsNode(
			$expr,
			$gatheredReturnStatements,
			$gatheredReturnStatementsAfterFinally,
			$gatheredYieldStatements,
			$publicStatementResult,
			$executionEnds,
			array_merge($publicStatementResult->getImpurePoints(), $closureImpurePoints),
		), $closureReturnStatementsNodeScope, $storage);
		$nodeScopeResolver->callNodeCallback($nodeCallback, VariableLivenessResolver::resolve($expr, $statementResult->getVariableFlow()), $closureReturnStatementsNodeScope, $storage);

		return $statementResult->getDependencies();
	}

	/**
	 * The closure entered from $scope with its by-value uses as they were
	 * captured at its creation.
	 *
	 * @param ParameterReflection[] $callableParameters
	 */
	private function enterWithCapturedUses(MutatingScope $scope, Expr\Closure $expr, array $callableParameters, MutatingScope $creationScope): MutatingScope
	{
		$closureScope = $scope->enterAnonymousFunction($expr, $callableParameters, $callableParameters);
		foreach ($expr->uses as $use) {
			if ($use->byRef || !is_string($use->var->name)) {
				continue;
			}
			$type = $creationScope->hasVariableType($use->var->name)->yes() ? $creationScope->getVariableType($use->var->name) : new NullType();
			$closureScope = $closureScope->assignVariable($use->var->name, $type, $type, TrinaryLogic::createYes());
		}

		return $closureScope;
	}

	/**
	 * The type of the right side of an assignment that a closure captures by
	 * reference. When the right side is the closure itself, as in
	 * `$f = function () use (&$f)`, its body calls the very closure being
	 * typed: without a declared return type, the variable starts as the
	 * closure returning never, each round types the body with the previous
	 * round's closure and joins its return, and the rounds repeat until the
	 * return stops growing, generalized as a loop generalizes the variables
	 * it writes - the least fixed point, where starting from the enclosing
	 * scope's variable settles on whatever its calls already returned.
	 * Without a fixed point within as many rounds as a loop takes, the type
	 * the enclosing scope resolves stays.
	 */
	private function resolveAssignedClosureType(Expr $rightSideExpr, Expr\Closure $expr, MutatingScope $scope, string $variableName): Type
	{
		$type = $this->closureParameterResolver->resolveCallableTypeForScope($rightSideExpr, $scope);
		if ($rightSideExpr !== $expr || $expr->returnType !== null || !$type instanceof ClosureType) {
			return $type;
		}

		$returnType = new NeverType();
		for ($iteration = 0; $iteration < NodeScopeResolver::LOOP_SCOPE_ITERATIONS; $iteration++) {
			$seed = new ClosureType($type->getParameters(), $returnType, $type->isVariadic());
			$iterationType = $this->getClosureType($scope, $expr, $scope->getCurrentExpressionResultStorage(), null, [$variableName => $seed]);
			$nextReturnType = TypeCombinator::union($returnType, $iterationType->getReturnType());
			if ($nextReturnType->equals($returnType)) {
				return $iterationType;
			}
			if ($iteration >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
				$nextReturnType = $scope->generalizeIteratedType($returnType, $nextReturnType);
			}
			$returnType = $nextReturnType;
		}

		return $type;
	}

	/**
	 * @param Node\ClosureUse[] $byRefUses
	 * @return array<string, true>
	 */
	private static function getByRefUseNames(array $byRefUses): array
	{
		$names = [];
		foreach ($byRefUses as $use) {
			if (!is_string($use->var->name)) {
				continue;
			}
			$names[$use->var->name] = true;
		}

		return $names;
	}

	/**
	 * $scope with the by-ref variables as $source has them (null where it does
	 * not define them), invalidating what was known about their contents.
	 *
	 * @param Node\ClosureUse[] $byRefUses
	 */
	private function assignByRefUses(MutatingScope $scope, MutatingScope $source, array $byRefUses): MutatingScope
	{
		foreach ($byRefUses as $use) {
			if (!is_string($use->var->name)) {
				continue;
			}
			$type = $source->hasVariableType($use->var->name)->yes() ? $source->getVariableType($use->var->name) : new NullType();
			$scope = $scope->assignVariable($use->var->name, $type, $type, TrinaryLogic::createYes());
		}

		return $scope;
	}

	/**
	 * The closure scope was entered with a shallow reflection (parameters +
	 * declared return, no body walk - see ClosureTypeResolver::getShallowClosureType()
	 * with $shallow). Now that the single body walk has gathered the returns,
	 * build the refined ClosureType from them (no second walk) and swap it onto
	 * the scope the ClosureReturnStatementsNode fires with, so the return-type
	 * rules see the refined expected return (e.g. Bar&Foo, not just Foo).
	 *
	 * @param list<array{Return_, Scope}> $gatheredReturnStatementsWithScope
	 * @param list<array{Expr\Yield_|Expr\YieldFrom, Scope}> $gatheredYieldStatementsWithScope
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param InternalThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 */
	private function refineClosureNodeScope(
		MutatingScope $closureScope,
		MutatingScope $scope,
		Expr\Closure $expr,
		array $gatheredReturnStatementsWithScope,
		array $gatheredYieldStatementsWithScope,
		array $executionEnds,
		array $throwPoints,
		array $impurePoints,
		array $invalidateExpressions,
		ExpressionResultStorage $storage,
	): MutatingScope
	{
		$refinedClosureType = $this->closureTypeResolver->buildClosureTypeForClosure(
			$scope,
			$expr,
			$gatheredReturnStatementsWithScope,
			$gatheredYieldStatementsWithScope,
			$executionEnds,
			$throwPoints,
			$impurePoints,
			$invalidateExpressions,
			false,
			$storage,
		);

		return $closureScope->withAnonymousFunctionReflection($refinedClosureType);
	}

	/**
	 * @param InvalidateExprNode[] $invalidatedExpressions
	 * @param string[] $uses
	 */
	public function processImmediatelyCalledCallable(MutatingScope $scope, array $invalidatedExpressions, array $uses): MutatingScope
	{
		if ($scope->isInClass()) {
			$uses[] = 'this';
		}

		$finder = new NodeFinder();
		foreach ($invalidatedExpressions as $invalidateExpression) {
			$result = $finder->findFirst([$invalidateExpression->getExpr()], static fn ($node) => $node instanceof Variable && in_array($node->name, $uses, true));
			if ($result === null) {
				continue;
			}

			$requireMoreCharacters = $invalidateExpression->getExpr() instanceof Variable;
			$scope = $scope->invalidateExpression($invalidateExpression->getExpr(), $requireMoreCharacters);
		}

		return $scope;
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function processArrowFunctionNode(
		NodeScopeResolver $nodeScopeResolver,
		Node\Stmt $stmt,
		Expr\ArrowFunction $expr,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		?Type $passedToType,
		?Type $nativePassedToType = null,
		?ExpressionContext $context = null,
	): ProcessArrowFunctionResult
	{
		$context ??= ExpressionContext::createTopLevel();
		$parametersDependencies = $this->processAttributeGroupsAndParams($nodeScopeResolver, $stmt, $expr, $scope, $storage, $nodeCallback);
		if ($this->closureSignatureInference->isObserving($scope)) {
			foreach (ClosureSignatureInference::getArrowFunctionOuterVariables($expr) as $name) {
				if (!$scope->hasVariableType($name)->yes()) {
					continue;
				}
				$scope = $scope->addTemplateArgumentConstraints(ClosureSignatureInference::collectCaptureEscapes($scope->getVariableType($name)));
			}
		}
		if ($expr->returnType !== null) {
			$nodeScopeResolver->callNodeCallback($nodeCallback, $expr->returnType, $scope, $storage);
		}

		$arrowFunctionCallArgs = $expr->getAttribute(ArrowFunctionArgVisitor::ATTRIBUTE_NAME);
		$parameterTypes = $this->closureParameterResolver->resolve($scope, $expr, $storage, $arrowFunctionCallArgs, $passedToType, $nativePassedToType);
		$callableParameters = $parameterTypes->parameters;
		$nativeCallableParameters = $parameterTypes->nativeParameters;
		[$expectedReturnType, $nativeExpectedReturnType] = $this->contextualClosureParameterResolver->resolveExpectedReturnTypes($scope, $expr, $passedToType, $nativePassedToType);
		$arrowFunctionScope = self::enterWhereInvoked($this->enterBoundThis($scope, $expr)->enterArrowFunction($expr, $callableParameters, $nativeCallableParameters), $expr);
		if ($arrowFunctionScope->getAnonymousFunctionReflection() === null) {
			throw new ShouldNotHappenException();
		}

		// Gather the property-assign impure points and invalidate expressions the
		// arrow function type needs (mirroring getClosureType()),
		// on top of the regular rule node callback, so the single body walk here
		// feeds ClosureTypeResolver::buildClosureTypeForArrowFunction().
		$arrowFunctionImpurePoints = [];
		$invalidateExpressions = [];
		$isGenerator = false;
		$arrowFunctionStmtsGatherer = static function (Node $node, Scope $innerScope) use ($arrowFunctionScope, &$arrowFunctionImpurePoints, &$invalidateExpressions, &$isGenerator): void {
			if ($innerScope->getAnonymousFunctionReflection() !== $arrowFunctionScope->getAnonymousFunctionReflection()) {
				return;
			}

			if ($node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom) {
				$isGenerator = true;
				return;
			}

			if ($node instanceof InvalidateExprNode) {
				$invalidateExpressions[] = $node;
				return;
			}

			if (!$node instanceof PropertyAssignNode) {
				return;
			}

			$arrowFunctionImpurePoints[] = new ImpurePoint(
				$innerScope,
				$node,
				'propertyAssign',
				'property assignment',
				true,
			);
			$invalidateExpressions[] = new InvalidateExprNode($node->getPropertyFetch());
		};

		$nodeScopeResolver->pushNodeGatherer($arrowFunctionStmtsGatherer);
		try {
			$exprResult = $nodeScopeResolver->processExprNode($stmt, $expr->expr, $arrowFunctionScope, $storage, $nodeCallback, ExpressionContext::createTopLevel($context->shouldResolveTemplateArguments())->enterPassedToType($expectedReturnType, $nativeExpectedReturnType));
		} finally {
			$nodeScopeResolver->popNodeGatherer();
		}
		$scope = $scope->addTemplateArgumentConstraints($exprResult->getScope()->getTemplateArgumentConstraints());
		$scope = $scope->addTemplateArgumentConstraints($nodeScopeResolver->collectReturnSend($arrowFunctionScope, $exprResult));

		$closureTypeThrowPoints = array_map(static fn (InternalThrowPoint $throwPoint) => $throwPoint->toPublic(), $exprResult->getThrowPoints());
		$closureTypeImpurePoints = array_merge($arrowFunctionImpurePoints, $exprResult->getImpurePoints());

		// The arrow scope was entered with a shallow reflection (parameters +
		// declared return, no body walk). Now that the single body walk above has
		// run, build the refined arrow function type from the body expression's
		// stored type (no second walk) and fire InArrowFunctionNode with it, so the
		// node and the return-type rules see the refined expected return.
		$refinedArrowFunctionType = $this->closureTypeResolver->buildClosureTypeForArrowFunction(
			$scope,
			$expr,
			$arrowFunctionScope,
			$closureTypeThrowPoints,
			$closureTypeImpurePoints,
			$invalidateExpressions,
			false,
			$storage,
		);
		$refinedArrowFunctionScope = $arrowFunctionScope->withAnonymousFunctionReflection($refinedArrowFunctionType);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new InArrowFunctionNode($refinedArrowFunctionType, $expr, $isGenerator), $refinedArrowFunctionScope, $storage);

		return new ProcessArrowFunctionResult(
			$this->expressionResultFactory->create(
				$scope,
				beforeScope: $scope,
				expr: $expr,
				hasYield: false,
				isAlwaysTerminating: $exprResult->isAlwaysTerminating(),
				variableFlow: ArrowFunctionHandler::getVariableFlow($expr, $exprResult),
				throwPoints: $exprResult->getThrowPoints(),
				impurePoints: $exprResult->getImpurePoints(),
				typeCallback: static fn () => new MixedType(),
				specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
				dependencies: Dependencies::merge($parametersDependencies, $exprResult->getDependencies()),
			),
			$arrowFunctionScope,
			$closureTypeThrowPoints,
			$closureTypeImpurePoints,
			$invalidateExpressions,
		);
	}

}
