<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\If_;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalEndStatementResult;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Turbo\ShadowedByTurboExtension;
use function array_merge;
use function array_reverse;
use function count;

/**
 * @implements StmtHandler<If_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/IfHandler.cpp')]
final class IfHandler implements StmtHandler
{

	public function __construct(
		#[AutowiredParameter]
		private bool $treatPhpDocTypesAsCertain,
	)
	{
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof If_;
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
		$flowBranches = [];
		$elseFlow = null;
		$condResult = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $scope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
		$dependencies[] = $condResult->getDependencies();
		$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt, $entryScope, $storage);
		$conditionType = ($this->treatPhpDocTypesAsCertain ? $condResult->getType() : $condResult->getNativeType())->toBoolean();
		$ifAlwaysTrue = $conditionType->isTrue()->yes();
		$exitPoints = [];
		$throwPoints = $condResult->getThrowPoints();
		$impurePoints = $condResult->getImpurePoints();
		$endStatements = [];
		$finalScope = null;
		// a branch the condition's type rules out is still walked; what its
		// usages and returns constrain template arguments with counts
		$deadBranchScopes = [];
		$alwaysTerminating = true;
		$hasYield = $condResult->hasYield();
		$branchScopeStatementResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $condResult->getTruthyScope(), $storage, $nodeCallback, $context);
		$dependencies[] = $branchScopeStatementResult->getDependencies();
		$flowBranches[] = [$condResult->getVariableFlow(), $branchScopeStatementResult->getVariableFlow()];
		if (!$conditionType->isTrue()->no()) {
			$exitPoints = $branchScopeStatementResult->getExitPoints();
			$throwPoints = array_merge($throwPoints, $branchScopeStatementResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $branchScopeStatementResult->getImpurePoints());
			$branchScope = $branchScopeStatementResult->getScope();
			$finalScope = $branchScopeStatementResult->isAlwaysTerminating() ? null : $branchScope;
			$alwaysTerminating = $branchScopeStatementResult->isAlwaysTerminating();
			if (count($branchScopeStatementResult->getEndStatements()) > 0) {
				$endStatements = array_merge($endStatements, $branchScopeStatementResult->getEndStatements());
			} elseif (count($stmt->stmts) > 0) {
				$endStatements[] = new InternalEndStatementResult($stmt->stmts[count($stmt->stmts) - 1], $branchScopeStatementResult);
			} else {
				$endStatements[] = new InternalEndStatementResult($stmt, $branchScopeStatementResult);
			}
			$hasYield = $branchScopeStatementResult->hasYield() || $hasYield;
		} else {
			$deadBranchScopes[] = $branchScopeStatementResult->getScope();
		}

		$scope = $condResult->getFalseyScope();
		$lastElseIfConditionIsTrue = false;

		$condScope = $scope;
		foreach ($stmt->elseifs as $elseif) {
			$condResult = $nodeScopeResolver->processExprNode($stmt, $elseif->cond, $condScope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
			$dependencies[] = $condResult->getDependencies();
			$nodeScopeResolver->callNodeCallback($nodeCallback, $elseif, $scope, $storage);
			$elseIfConditionType = ($this->treatPhpDocTypesAsCertain ? $condResult->getType() : $condResult->getNativeType())->toBoolean();
			$throwPoints = array_merge($throwPoints, $condResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $condResult->getImpurePoints());
			$branchScopeStatementResult = $nodeScopeResolver->processStmtNodesInternal($elseif, $elseif->stmts, $condResult->getTruthyScope(), $storage, $nodeCallback, $context);
			$dependencies[] = $branchScopeStatementResult->getDependencies();
			$flowBranches[] = [$condResult->getVariableFlow(), $branchScopeStatementResult->getVariableFlow()];
			if (
				!$ifAlwaysTrue
				&& !$lastElseIfConditionIsTrue
				&& !$elseIfConditionType->isTrue()->no()
			) {
				$exitPoints = array_merge($exitPoints, $branchScopeStatementResult->getExitPoints());
				$throwPoints = array_merge($throwPoints, $branchScopeStatementResult->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $branchScopeStatementResult->getImpurePoints());
				$branchScope = $branchScopeStatementResult->getScope();
				$finalScope = $branchScopeStatementResult->isAlwaysTerminating() ? $finalScope : $branchScope->mergeWith($finalScope, true, false, $entryScope);
				$alwaysTerminating = $alwaysTerminating && $branchScopeStatementResult->isAlwaysTerminating();
				if (count($branchScopeStatementResult->getEndStatements()) > 0) {
					$endStatements = array_merge($endStatements, $branchScopeStatementResult->getEndStatements());
				} elseif (count($elseif->stmts) > 0) {
					$endStatements[] = new InternalEndStatementResult($elseif->stmts[count($elseif->stmts) - 1], $branchScopeStatementResult);
				} else {
					$endStatements[] = new InternalEndStatementResult($elseif, $branchScopeStatementResult);
				}
				$hasYield = $hasYield || $branchScopeStatementResult->hasYield();
			} else {
				$deadBranchScopes[] = $branchScopeStatementResult->getScope();
			}

			if (
				$elseIfConditionType->isTrue()->yes()
			) {
				$lastElseIfConditionIsTrue = true;
			}

			$condScope = $condResult->getFalseyScope();
			$scope = $condScope;
		}

		if ($stmt->else === null) {
			if (!$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
				$finalScope = $scope->mergeWith($finalScope, true, false, $entryScope);
				$alwaysTerminating = false;
			}
		} else {
			$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt->else, $scope, $storage);
			$branchScopeStatementResult = $nodeScopeResolver->processStmtNodesInternal($stmt->else, $stmt->else->stmts, $scope, $storage, $nodeCallback, $context);
			$dependencies[] = $branchScopeStatementResult->getDependencies();
			$elseFlow = $branchScopeStatementResult->getVariableFlow();
			if (!$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
				$exitPoints = array_merge($exitPoints, $branchScopeStatementResult->getExitPoints());
				$throwPoints = array_merge($throwPoints, $branchScopeStatementResult->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $branchScopeStatementResult->getImpurePoints());
				$branchScope = $branchScopeStatementResult->getScope();
				$finalScope = $branchScopeStatementResult->isAlwaysTerminating() ? $finalScope : $branchScope->mergeWith($finalScope, true, false, $entryScope);
				$alwaysTerminating = $alwaysTerminating && $branchScopeStatementResult->isAlwaysTerminating();
				if (count($branchScopeStatementResult->getEndStatements()) > 0) {
					$endStatements = array_merge($endStatements, $branchScopeStatementResult->getEndStatements());
				} elseif (count($stmt->else->stmts) > 0) {
					$endStatements[] = new InternalEndStatementResult($stmt->else->stmts[count($stmt->else->stmts) - 1], $branchScopeStatementResult);
				} else {
					$endStatements[] = new InternalEndStatementResult($stmt->else, $branchScopeStatementResult);
				}
				$hasYield = $hasYield || $branchScopeStatementResult->hasYield();
			} else {
				$deadBranchScopes[] = $branchScopeStatementResult->getScope();
			}
		}

		if ($finalScope === null) {
			$finalScope = $scope;
		}
		foreach ($deadBranchScopes as $deadBranchScope) {
			$finalScope = $finalScope->addTemplateArgumentConstraints($deadBranchScope->getTemplateArgumentConstraints());
		}

		if ($stmt->else === null && !$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
			$endStatements[] = new InternalEndStatementResult($stmt, new InternalStatementResult($finalScope, hasYield: $hasYield, isAlwaysTerminating: $alwaysTerminating, exitPoints: $exitPoints, throwPoints: $throwPoints, impurePoints: $impurePoints));
		}

		// every branch may run in the variable flow, even one the condition's
		// type rules out: a usage in it counts
		foreach (array_reverse($flowBranches) as [$conditionFlow, $branchFlow]) {
			$elseFlow = VariableFlow::conditional($conditionFlow, $branchFlow, $elseFlow);
		}
		return new InternalStatementResult($finalScope, hasYield: $hasYield, isAlwaysTerminating: $alwaysTerminating, exitPoints: $exitPoints, throwPoints: $throwPoints, impurePoints: $impurePoints, endStatements: $endStatements, variableFlow: $elseFlow, dependencies: Dependencies::merge(...$dependencies));
	}

}
