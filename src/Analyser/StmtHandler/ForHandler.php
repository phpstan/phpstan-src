<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\For_;
use PHPStan\Analyser\ConvergedLoopHeads;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\LoopWrittenVariableNames;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use function array_last;
use function array_merge;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;

/**
 * @implements StmtHandler<For_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ForHandler.cpp')]
final class ForHandler implements StmtHandler
{

	public function __construct(
		#[AutowiredParameter]
		private bool $polluteScopeWithLoopInitialAssignments,
		#[AutowiredParameter]
		private bool $treatPhpDocTypesAsCertain,
	)
	{
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof For_;
	}

	private function inferForLoopExpressions(NodeScopeResolver $nodeScopeResolver, For_ $stmt, Expr $lastCondExpr, MutatingScope $bodyScope, ExpressionResultStorage $storage): MutatingScope
	{
		// infer $items[$i] type from for ($i = 0; $i < count($items); $i++) {...}

		if (
			// $i = 0
			count($stmt->init) === 1
			&& $stmt->init[0] instanceof Assign
			&& $stmt->init[0]->var instanceof Variable
			&& $stmt->init[0]->expr instanceof Node\Scalar\Int_
			&& $stmt->init[0]->expr->value === 0
			// $i++ or ++$i
			&& count($stmt->loop) === 1
			&& ($stmt->loop[0] instanceof Expr\PreInc || $stmt->loop[0] instanceof Expr\PostInc)
			&& $stmt->loop[0]->var instanceof Variable
		) {
			// $i < count($items)
			if (
				$lastCondExpr instanceof BinaryOp\Smaller
				&& $lastCondExpr->left instanceof Variable
				&& $lastCondExpr->right instanceof FuncCall
				&& $lastCondExpr->right->name instanceof Name
				&& !$lastCondExpr->right->isPartialFunctionApplication()
				&& in_array($lastCondExpr->right->name->toLowerString(), ['count', 'sizeof'], true)
				&& count($lastCondExpr->right->getArgs()) > 0
				&& $lastCondExpr->right->getArgs()[0]->value instanceof Variable
				&& is_string($stmt->init[0]->var->name)
				&& $stmt->init[0]->var->name === $stmt->loop[0]->var->name
				&& $stmt->init[0]->var->name === $lastCondExpr->left->name
			) {
				$arrayArg = $lastCondExpr->right->getArgs()[0]->value;
				$arrayType = $nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($bodyScope, false);
				if ($arrayType->isList()->yes()) {
					$bodyScope = $bodyScope->assignExpression(
						new ArrayDimFetch($lastCondExpr->right->getArgs()[0]->value, $lastCondExpr->left),
						$arrayType->getIterableValueType(),
						$nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($bodyScope, true)->getIterableValueType(),
					);
				}
			}

			// count($items) > $i
			if (
				$lastCondExpr instanceof BinaryOp\Greater
				&& $lastCondExpr->right instanceof Variable
				&& $lastCondExpr->left instanceof FuncCall
				&& $lastCondExpr->left->name instanceof Name
				&& !$lastCondExpr->left->isPartialFunctionApplication()
				&& in_array($lastCondExpr->left->name->toLowerString(), ['count', 'sizeof'], true)
				&& count($lastCondExpr->left->getArgs()) > 0
				&& $lastCondExpr->left->getArgs()[0]->value instanceof Variable
				&& is_string($stmt->init[0]->var->name)
				&& $stmt->init[0]->var->name === $stmt->loop[0]->var->name
				&& $stmt->init[0]->var->name === $lastCondExpr->right->name
			) {
				$arrayArg = $lastCondExpr->left->getArgs()[0]->value;
				$arrayType = $nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($bodyScope, false);
				if ($arrayType->isList()->yes()) {
					$bodyScope = $bodyScope->assignExpression(
						new ArrayDimFetch($lastCondExpr->left->getArgs()[0]->value, $lastCondExpr->right),
						$arrayType->getIterableValueType(),
						$nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($bodyScope, true)->getIterableValueType(),
					);
				}
			}
		}

		return $bodyScope;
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
		$initScope = $scope;
		$hasYield = false;
		$throwPoints = [];
		$impurePoints = [];
		$initFlow = [];
		$conditionFlow = [];
		$dependencies = [];
		foreach ($stmt->init as $initExpr) {
			$initResult = $nodeScopeResolver->processExprNode($stmt, $initExpr, $initScope, $storage, $nodeCallback, ExpressionContext::createTopLevel($context->shouldResolveTemplateArguments()));
			$dependencies[] = $initResult->getDependencies();
			$initScope = $initResult->getScope();
			$initFlow[] = $initResult->getVariableFlow();
			$hasYield = $hasYield || $initResult->hasYield();
			$throwPoints = array_merge($throwPoints, $initResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $initResult->getImpurePoints());
		}
		$initTargets = [];
		foreach ($stmt->init as $initExpr) {
			if (!$initExpr instanceof Assign) {
				continue;
			}
			foreach (self::targetVariables($initExpr->var) as $variable) {
				$initTargets[spl_object_id($variable)] = true;
			}
		}

		$originalStorage = $storage;

		$bodyScope = $initScope;
		$isIterableAtLeastOnce = TrinaryLogic::createYes();
		// a loop without a condition is iterable at least once and never reads this
		$firstCondFalseyScope = $initScope;
		$lastCondExpr = array_last($stmt->cond);
		if (count($stmt->cond) > 0) {
			$storage = $originalStorage->duplicate();
			$scope->pushExpressionResultStorage($storage);
			try {
				foreach ($stmt->cond as $condIndex => $condExpr) {
					$condResult = $nodeScopeResolver->processExprNode($stmt, $condExpr, $bodyScope, $storage, new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false));
					$initScope = $condResult->getScope();
					$conditionFlow[$condIndex] = $condResult->getVariableFlow();

					// only the last condition expression is relevant whether the loop continues
					// see https://www.php.net/manual/en/control-structures.for.php
					if ($condExpr === $lastCondExpr) {
						$condTruthiness = ($this->treatPhpDocTypesAsCertain ? $condResult->getType() : $condResult->getNativeType())->toBoolean();
						$isIterableAtLeastOnce = $isIterableAtLeastOnce->and($condTruthiness->isTrue());
						$firstCondFalseyScope = $condResult->getFalseyScope();
					}

					$hasYield = $hasYield || $condResult->hasYield();
					$throwPoints = array_merge($throwPoints, $condResult->getThrowPoints());
					$impurePoints = array_merge($impurePoints, $condResult->getImpurePoints());
					$bodyScope = $condResult->getTruthyScope();
				}
			} finally {
				$scope->popExpressionResultStorage();
			}
		}

		$loopHeads = null;
		$entryConverged = false;
		$iterationLimitReached = false;
		// the loop's entry joined with the head it converged to when walked before
		$loopEntryScope = $initScope;
		$prevEntryScope = null;
		$previousPassStorage = null;
		$lastPassBodyEntry = null;
		$lastPassBodyResult = null;
		if ($context->shouldConvergeLoops()) {
			$loopHeads = $context->getLoopHeads() ?? new ConvergedLoopHeads();
			// heads come from pass walks - a top-level walk converges from its own entry
			if (!$context->isTopLevel()) {
				$loopEntryScope = $loopHeads->warmStart($stmt, $initScope);
				if ($loopEntryScope !== $initScope) {
					$bodyScope = $loopEntryScope;
				}
			}
			$writtenVariableNames = null;
			$count = 0;
			// each pass after the first re-walks only the statements whose
			// entry state differs from the previous pass's (StatementsHandler::processLoopPassStmtNodes())
			$previousPass = null;
			do {
				$prevScope = $bodyScope;
				$storage = $originalStorage->duplicate();
				// a warm start begins at the loop's entry already
				$bodyScope = $bodyScope === $loopEntryScope ? $bodyScope : $bodyScope->mergeWith($loopEntryScope, true, true);
				if ($prevEntryScope !== null && $bodyScope->equals($prevEntryScope)) {
					// walking is deterministic in the entry scope - an unchanged entry
					// reproduces the previous pass's exit, so the verification walk is skipped
					$bodyScope = $prevEntryScope;
					$entryConverged = true;
					break;
				}
				$prevEntryScope = $bodyScope;
				if ($previousPassStorage !== null) {
					// the statements this pass replays answer from the results the previous pass stored
					$storage->mergeResults($previousPassStorage);
				}
				$scope->pushExpressionResultStorage($storage);
				try {
					$passFlows = [];
					if ($lastCondExpr !== null) {
						$passCondResult = $nodeScopeResolver->processExprNode($stmt, $lastCondExpr, $bodyScope, $storage, new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false));
						$bodyScope = $passCondResult->getTruthyScope();
						$passFlows[] = $passCondResult->getVariableFlow();
					}
					$passRecord = null;
					$lastPassBodyEntry = $bodyScope;
					$bodyScopeResult = $nodeScopeResolver->processLoopPassStmtNodes($stmt, $stmt->stmts, $bodyScope, $storage, new NoopNodeCallback(), $context->enterLoopPass($loopHeads), $previousPass, $passRecord)->filterOutLoopExitPoints();
					$lastPassBodyResult = $bodyScopeResult;
					$previousPass = $passRecord;
					$previousPassStorage = $storage;
					$passFlows[] = $bodyScopeResult->getVariableFlow();
					$backEdgeScope = $bodyScopeResult->getLoopBackEdgeScope();
					if ($backEdgeScope === null) {
						$bodyScope = $prevScope;
						break;
					}
					$bodyScope = $backEdgeScope;

					foreach ($stmt->loop as $loopExpr) {
						$exprResult = $nodeScopeResolver->processExprNode($stmt, $loopExpr, $bodyScope, $storage, new NoopNodeCallback(), ExpressionContext::createTopLevel(resolveTemplateArguments: false));
						$bodyScope = $exprResult->getScope();
						$passFlows[] = $exprResult->getVariableFlow();
						$hasYield = $hasYield || $exprResult->hasYield();
						$throwPoints = array_merge($throwPoints, $exprResult->getThrowPoints());
						$impurePoints = array_merge($impurePoints, $exprResult->getImpurePoints());
					}
				} finally {
					$scope->popExpressionResultStorage();
				}

				if ($bodyScope->equals($prevScope)) {
					break;
				}

				if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
					$writtenVariableNames = LoopWrittenVariableNames::collect($stmt, VariableFlow::sequence(...$passFlows));
					$bodyScope = $prevScope->generalizeWith($bodyScope, $writtenVariableNames, $loopEntryScope);
				}
				$count++;
				if ($count < NodeScopeResolver::LOOP_SCOPE_ITERATIONS) {
					continue;
				}
				// the limit is only a safety net - the variables still changing
				// are forgotten while the loop iterates on
				$forgottenScope = $count < NodeScopeResolver::LOOP_SCOPE_ITERATIONS + NodeScopeResolver::LOOP_SCOPE_FORGETTING_ITERATIONS_LIMIT
					? $bodyScope->forgetChangedLoopVariables($prevScope, $writtenVariableNames)
					: null;
				if ($forgottenScope === null) {
					// what still changes is not a variable, so nothing the loop writes keeps a type
					$iterationLimitReached = true;
					$bodyScope = $bodyScope->forgetLoopWrittenVariables($writtenVariableNames);
					break;
				}
				$bodyScope = $forgottenScope;
			} while (true);
		}

		$storage = $originalStorage;
		if (!$entryConverged) {
			// a body state that did not converge may still reach the guards
			// a vacuous conditional excludes, so only a fixpoint keeps them
			$bodyScope = $bodyScope->mergeWith($loopEntryScope, !$iterationLimitReached, true);
		}
		if (!$context->isTopLevel()) {
			$loopHeads?->record($stmt, $bodyScope);
		}
		$headScope = $bodyScope;

		$alwaysIterates = TrinaryLogic::createFromBoolean($context->isTopLevel());
		if ($lastCondExpr !== null) {
			// process the condition once and read the always-iterates check off
			// its result - the previous scope-based read was a guaranteed
			// storage miss (the condition was only stored into discarded
			// convergence duplicates) that re-priced it on demand
			$condResult = $nodeScopeResolver->processExprNode($stmt, $lastCondExpr, $bodyScope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
			$dependencies[] = $condResult->getDependencies();
			$alwaysIterates = $alwaysIterates->and($condResult->getType()->toBoolean()->isTrue());
			$conditionFlow[count($stmt->cond) - 1] = $condResult->getVariableFlow();
			$bodyScope = $condResult->getTruthyScope();
			$bodyScope = $this->inferForLoopExpressions($nodeScopeResolver, $stmt, $lastCondExpr, $bodyScope, $storage);
		}

		if (
			!$context->isTopLevel()
			&& $lastPassBodyResult !== null
			&& $headScope->equals($prevEntryScope)
			&& $bodyScope->equals($lastPassBodyEntry)
		) {
			// in a pass context the final walk would repeat the last pass exactly
			$originalStorage->mergeResults($previousPassStorage);
			$finalScopeResult = $lastPassBodyResult;
		} else {
			$finalScopeResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $bodyScope, $storage, $nodeCallback, $context->withLoopHeads($loopHeads))->filterOutLoopExitPoints();
		}
		$dependencies[] = $finalScopeResult->getDependencies();
		$backEdgeScope = $finalScopeResult->getLoopBackEdgeScope();
		$backEdgeDead = $backEdgeScope === null;
		$finalScope = $backEdgeScope ?? $finalScopeResult->getScope();

		$loopScope = $finalScope;
		foreach ($stmt->loop as $loopExpr) {
			$loopResult = $nodeScopeResolver->processExprNode($stmt, $loopExpr, $loopScope, $storage, $nodeCallback, ExpressionContext::createTopLevel($context->shouldResolveTemplateArguments()));
			$dependencies[] = $loopResult->getDependencies();
			$loopScope = $loopResult->getScope();
		}
		$finalScope = $loopScope;

		if ($lastCondExpr !== null) {
			// the loop exits when the condition, evaluated again after the loop
			// expressions ran, is falsey - walk it on $finalScope and take its
			// falsey scope, so the assignments and side effects it makes
			// (`$row = fetch()`, `$i++ < 10`) apply instead of the body's stale
			// values being narrowed by them. The duplicate keeps this walk's
			// results out of the final walk's storage. Same as WhileHandler.
			$exitCondStorage = $storage->duplicate();
			$scope->pushExpressionResultStorage($exitCondStorage);
			try {
				$finalScope = $nodeScopeResolver->processExprNode($stmt, $lastCondExpr, $finalScope, $exitCondStorage, new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false))->getFalseyScope();
			} finally {
				$scope->popExpressionResultStorage();
			}
		}

		$breakExitPoints = $finalScopeResult->getExitPointsByType(Break_::class);
		if (count($breakExitPoints) > 0) {
			$breakScope = $alwaysIterates->yes() || $backEdgeDead ? null : $finalScope;
			foreach ($breakExitPoints as $breakExitPoint) {
				$breakScope = $breakScope === null ? $breakExitPoint->getScope() : $breakScope->mergeWith($breakExitPoint->getScope(), true);
			}
			$finalScope = $breakScope;
		}

		if ($isIterableAtLeastOnce->no() || $finalScopeResult->isAlwaysTerminating() || ($backEdgeDead && count($breakExitPoints) === 0)) {
			if ($this->polluteScopeWithLoopInitialAssignments) {
				$finalScope = $initScope;
			} else {
				$finalScope = $scope;
			}

		} elseif ($isIterableAtLeastOnce->maybe()) {
			if ($this->polluteScopeWithLoopInitialAssignments) {
				$finalScope = $finalScope->mergeWith($initScope, true);
			} else {
				// the loop may exit on its first condition, with the values
				// the initial assignments wrote - they are only possibly defined
				$finalScope = $finalScope->mergeWith($firstCondFalseyScope->mergeWith($scope, true), true);
			}
		} else {
			if (!$this->polluteScopeWithLoopInitialAssignments) {
				$finalScope = $finalScope->mergeWith($scope, true);
			}
		}

		if ($alwaysIterates->yes()) {
			$isAlwaysTerminating = count($finalScopeResult->getExitPointsByType(Break_::class)) === 0;
		} elseif ($isIterableAtLeastOnce->yes()) {
			$isAlwaysTerminating = $finalScopeResult->isAlwaysTerminating();
		} else {
			$isAlwaysTerminating = false;
		}

		$updateFlow = [];
		foreach ($stmt->loop as $loopExpr) {
			$updateFlow[] = VariableFlowBuilder::child($loopExpr, $storage);
		}
		$condition = VariableFlow::sequence(...$conditionFlow);
		$update = VariableFlow::sequence(...$updateFlow);
		// the body may run or not whatever the condition says: a write in it
		// does not make an earlier write dead, and a usage in it counts; so
		// does a usage in an update a body that never reaches its end skips
		$loop = VariableFlow::loop($condition, $backEdgeDead ? VariableFlow::choice($finalScopeResult->getVariableFlow(), null) : $finalScopeResult->getVariableFlow(), $update, false, true);
		$initWrites = VariableFlowBuilder::writes(VariableFlow::sequence(...$initFlow));
		$bindings = [];
		foreach ($initWrites as $write) {
			if ($write->isOffsetWrite() || !isset($initTargets[$write->getId()])) {
				continue;
			}
			$bindings[] = $write;
		}
		$variableFlow = VariableFlow::loopStatement($stmt, VariableFlow::sequence(...[...$initFlow, $loop]), $bindings, [...$initWrites, ...VariableFlowBuilder::writes($update)]);
		return new InternalStatementResult(
			$finalScope->addTemplateArgumentConstraints($loopScope->getTemplateArgumentConstraints()),
			hasYield: $finalScopeResult->hasYield() || $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			exitPoints: $finalScopeResult->getExitPointsForOuterLoop(),
			throwPoints: array_merge($throwPoints, $finalScopeResult->getThrowPoints()),
			impurePoints: array_merge($impurePoints, $finalScopeResult->getImpurePoints()),
			variableFlow: $variableFlow,
			dependencies: Dependencies::merge(...$dependencies),
		);
	}

	/**
	 * The variables an assignment target binds - the variable itself, or the
	 * variables of a destructuring list's items.
	 *
	 * @return list<Variable>
	 */
	private static function targetVariables(Expr $target): array
	{
		if ($target instanceof Variable) {
			return [$target];
		}
		if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
			return [];
		}
		$variables = [];
		foreach ($target->items as $item) {
			if ($item === null) {
				continue;
			}
			foreach (self::targetVariables($item->value) as $variable) {
				$variables[] = $variable;
			}
		}

		return $variables;
	}

}
