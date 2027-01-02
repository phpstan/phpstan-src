<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Switch_;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler\BinaryOpHandler;
use PHPStan\Analyser\ExprHandler\Helper\IdenticalNarrowingHelper;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\SwitchConditionArm;
use PHPStan\Node\SwitchConditionNode;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\NeverType;
use function array_merge;

/**
 * @implements StmtHandler<Switch_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/SwitchHandler.cpp')]
final class SwitchHandler implements StmtHandler
{

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof Switch_;
	}

	public function __construct(
		private Container $container,
		private InitializerExprTypeResolver $initializerExprTypeResolver,
	)
	{
	}

	public function processStmt(
		NodeScopeResolver $nodeScopeResolver,
		Stmt $stmt,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		StatementContext $context,
	): InternalStatementResult
	{
		$dependencies = [];
		$entryScope = $scope;
		$caseFlows = [];
		$condResult = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $scope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
		$dependencies[] = $condResult->getDependencies();
		$scope = $condResult->getScope();
		$scopeForBranches = $scope;
		$finalScope = null;
		$prevScope = null;
		$prevCasesHaveNoStatements = false;
		$hasDefaultCase = false;
		$alwaysTerminating = true;
		$hasYield = $condResult->hasYield();
		$exitPointsForOuterLoop = [];
		$throwPoints = $condResult->getThrowPoints();
		$impurePoints = $condResult->getImpurePoints();
		$switchConditionArms = [];
		$alwaysMatchingCaseFound = false;
		$lastNonDefaultCaseKey = null;
		foreach ($stmt->cases as $caseKey => $caseNode) {
			if ($caseNode->cond === null) {
				continue;
			}

			$lastNonDefaultCaseKey = $caseKey;
		}
		foreach ($stmt->cases as $caseKey => $caseNode) {
			if ($caseNode->cond !== null) {
				$condExpr = new BinaryOp\Equal($stmt->cond, $caseNode->cond);
				// PHP compares a case only when none of the cases above it
				// matched, also when the case above falls through into it
				$caseResult = $nodeScopeResolver->processExprNode($stmt, $caseNode->cond, $scopeForBranches, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
				$dependencies[] = $caseResult->getDependencies();
				$caseScope = $caseResult->getScope();
				$hasYield = $hasYield || $caseResult->hasYield();
				$throwPoints = array_merge($throwPoints, $caseResult->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $caseResult->getImpurePoints());
				$switchConditionArms[] = new SwitchConditionArm(
					$caseNode->cond,
					$caseScope,
					$caseNode->cond->getStartLine(),
					$caseKey === $lastNonDefaultCaseKey,
				);
				if (!$alwaysMatchingCaseFound) {
					// a case that always matches leaves no value for the
					// cases below it, like an always-true elseif; the ==
					// verdict composed from the subject's narrowed state and
					// the case's result
					$alwaysMatchingCaseFound = $this->initializerExprTypeResolver->resolveEqualType(
						$condResult->getTypeOnScope($caseScope, false),
						$caseResult->getTypeOnScope($caseScope, false),
						$caseScope->getPhpVersion(),
					)->type->toBoolean()->isTrue()->yes();
				}
				// a case only cases without statements fall through into, like
				// `case 'a': case 'b':`, is narrowed on the scope merged with
				// them: the same values as its own path once merged below, but
				// the subject keeps its type whole, like a benevolent union,
				// instead of losing to the merge what the falsey narrowing of
				// the cases above split off; below a case with statements, the
				// merge would lose what ties their variables together
				$caseNarrowingScope = $prevScope !== null && $prevCasesHaveNoStatements ? $caseScope->mergeWith($prevScope) : $caseScope;
				// the == narrowing composed from the subject's and the case's
				// results (what the walked synthetic delegates to); the walk is
				// the composition's miss seam
				$caseEqualTypes = $this->container->getByType(IdenticalNarrowingHelper::class)->specifyEqual(
					$nodeScopeResolver,
					$stmt->cond,
					$caseNode->cond,
					$condResult,
					$caseResult,
					TypeSpecifierContext::createTruthy(),
					$caseNarrowingScope,
					null,
					null,
				);
				$branchScope = $caseEqualTypes !== null
					? $caseNarrowingScope->applySpecifiedTypes($caseEqualTypes->setRootExpr($condExpr))
					: $nodeScopeResolver->narrowScopeWithCondition($caseNarrowingScope, $condExpr, TypeSpecifierContext::createTruthy());
				$otherCasesTypes = $caseScope->specifyTypesOfNewWorldHandlerNode($condExpr, TypeSpecifierContext::createFalsey());
				if (BinaryOpHandler::getRelatableReads($caseNode->cond) === []) {
					// nothing compares the subject with the constant of a case again
					$otherCasesTypes = $otherCasesTypes->removeExpr($caseScope->getNodeKey($condExpr));
				}
				$scopeForBranches = $caseScope->applySpecifiedTypes($otherCasesTypes);
			} else {
				$hasDefaultCase = true;
				$branchScope = $scopeForBranches;
			}

			$branchScope = $branchScope->mergeWith($prevScope);
			$branchScopeResult = $nodeScopeResolver->processStmtNodesInternal($caseNode, $caseNode->stmts, $branchScope, $storage, $nodeCallback, $context);
			$dependencies[] = $branchScopeResult->getDependencies();
			$caseFlows[] = [VariableFlowBuilder::child($caseNode->cond, $storage), $branchScopeResult->getVariableFlow(), $caseNode->cond === null];
			$branchScope = $branchScopeResult->getScope();
			$branchFinalScopeResult = $branchScopeResult->filterOutLoopExitPoints();
			$hasYield = $hasYield || $branchFinalScopeResult->hasYield();
			foreach ($branchScopeResult->getExitPointsByType(Break_::class) as $breakExitPoint) {
				$alwaysTerminating = false;
				$finalScope = $breakExitPoint->getScope()->mergeWith($finalScope);
			}
			foreach ($branchScopeResult->getExitPointsByType(Continue_::class) as $continueExitPoint) {
				$finalScope = $continueExitPoint->getScope()->mergeWith($finalScope);
			}
			$exitPointsForOuterLoop = array_merge($exitPointsForOuterLoop, $branchFinalScopeResult->getExitPointsForOuterLoop());
			$throwPoints = array_merge($throwPoints, $branchFinalScopeResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $branchFinalScopeResult->getImpurePoints());
			if ($branchScopeResult->isAlwaysTerminating()) {
				$alwaysTerminating = $alwaysTerminating && $branchFinalScopeResult->isAlwaysTerminating();
				$prevScope = null;
				if (!$branchFinalScopeResult->isAlwaysTerminating()) {
					$finalScope = $branchScope->mergeWith($finalScope);
				}
			} else {
				$prevCasesHaveNoStatements = $caseNode->stmts === [] && ($prevScope === null || $prevCasesHaveNoStatements);
				$prevScope = $branchScope;
			}
		}

		// the Switch_ callback is deferred from processStmtNode(): it fires
		// after every case condition's walk stored its result, with the entry
		// scope, so rules pricing the case conditions answer from the storage
		$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt, $entryScope, $storage);

		if ($switchConditionArms !== []) {
			$nodeScopeResolver->callNodeCallback($nodeCallback, new SwitchConditionNode($stmt->cond, $switchConditionArms, $stmt), $scope, $storage);
		}

		// $scopeForBranches is the subject narrowed by "none of the cases
		// matched". The narrowing is tracked by the scope (getTypeOnScope's
		// authoritative read); only an untracked subject needs reprocessing there.
		$remainingCaseType = $condResult->answersOnScope($scopeForBranches, false)
			? $condResult->getTypeOnScope($scopeForBranches, false)
			: $nodeScopeResolver->processExprOnDemand($stmt->cond, $scopeForBranches, new ExpressionResultStorage())->getType();
		$exhaustive = $alwaysMatchingCaseFound || $remainingCaseType instanceof NeverType;

		if (!$hasDefaultCase && !$exhaustive) {
			$alwaysTerminating = false;
		}

		if ($prevScope !== null) {
			$finalScope = $prevScope->mergeWith($finalScope);
			$alwaysTerminating = $alwaysTerminating && $branchFinalScopeResult->isAlwaysTerminating();
		}

		if ((!$hasDefaultCase && !$exhaustive) || $finalScope === null) {
			$finalScope = $scopeForBranches->mergeWith($finalScope);
		}

		return new InternalStatementResult($finalScope, hasYield: $hasYield, isAlwaysTerminating: $alwaysTerminating, exitPoints: $exitPointsForOuterLoop, throwPoints: $throwPoints, impurePoints: $impurePoints, variableFlow: VariableFlow::switch($condResult->getVariableFlow(), $caseFlows, $hasDefaultCase), dependencies: Dependencies::merge(...$dependencies));
	}

}
