<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\While_;
use PHPStan\Analyser\ConvergedLoopHeads;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\LoopWrittenVariableNames;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\RecordingNodeCallback;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\BreaklessWhileLoopNode;
use PHPStan\Turbo\ShadowedByTurboExtension;
use function array_merge;
use function count;

/**
 * @implements StmtHandler<While_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/WhileHandler.cpp')]
final class WhileHandler implements StmtHandler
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
		return $stmt instanceof While_;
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
		$originalStorage = $storage;
		$storage = $originalStorage->duplicate();
		// pass-local storages are pushed for the duration of each pass so
		// in-pass asks (applySpecifiedTypes pricing, branch-scope derivation)
		// read the pass's own results instead of re-pricing on demand
		$scope->pushExpressionResultStorage($storage);
		try {
			$condResult = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $scope, $storage, new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false));
			$beforeCondBooleanType = ($this->treatPhpDocTypesAsCertain ? $condResult->getType() : $condResult->getNativeType())->toBoolean();
			$condScope = $condResult->getFalseyScope();
			if (!$context->isTopLevel() && $beforeCondBooleanType->isFalse()->yes()) {
				if (!$this->polluteScopeWithLoopInitialAssignments) {
					$scope = $condScope->mergeWith($scope, true);
				}

				return new InternalStatementResult(
					$scope,
					hasYield: $condResult->hasYield(),
					isAlwaysTerminating: false,
					exitPoints: [],
					throwPoints: $condResult->getThrowPoints(),
					impurePoints: $condResult->getImpurePoints(),
					variableFlow: $condResult->getVariableFlow(),
				);
			}
			$bodyScope = $condResult->getTruthyScope();
		} finally {
			$scope->popExpressionResultStorage();
		}

		$replayCondRecording = null;
		$replayBodyRecording = null;
		$replayCondResult = null;
		$replayPassStorage = null;
		$replayPassResult = null;
		$prevEntryScope = null;
		$previousPass = null;
		$previousPassStorage = null;
		$loopHeads = null;
		$entryConverged = false;
		$iterationLimitReached = false;
		// the loop's entry joined with the head it converged to when walked before
		$loopEntryScope = $scope;
		if ($context->shouldConvergeLoops()) {
			$loopHeads = $context->getLoopHeads() ?? new ConvergedLoopHeads();
			// heads come from pass walks - a top-level walk converges from its own entry
			if (!$context->isTopLevel()) {
				$loopEntryScope = $loopHeads->warmStart($stmt, $scope);
				if ($loopEntryScope !== $scope) {
					$bodyScope = $loopEntryScope;
				}
			}
			$writtenVariableNames = null;
			$count = 0;
			$bodyIsReplayable = !$context->isTopLevel() || $nodeScopeResolver->isReplayableConvergenceBody($stmt, $stmt->stmts);
			do {
				$prevScope = $bodyScope;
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
				$storage = $originalStorage->duplicate();
				if ($previousPassStorage !== null) {
					// the statements this pass replays answer from the results the previous pass stored
					$storage->mergeResults($previousPassStorage);
				}
				$condRecording = $bodyIsReplayable ? new RecordingNodeCallback() : new NoopNodeCallback();
				$bodyRecording = new RecordingNodeCallback();
				$scope->pushExpressionResultStorage($storage);
				try {
					$passCondResult = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $bodyScope, $storage, $condRecording, ExpressionContext::createDeep(resolveTemplateArguments: false));
					$bodyScope = $passCondResult->getTruthyScope();
					$passRecord = null;
					$bodyScopeResult = $nodeScopeResolver->processLoopPassStmtNodes($stmt, $stmt->stmts, $bodyScope, $storage, $bodyRecording, $context->enterLoopPass($loopHeads), $previousPass, $passRecord)->filterOutLoopExitPoints();
					$previousPass = $passRecord;
					$previousPassStorage = $storage;
					$backEdgeScope = $bodyScopeResult->getLoopBackEdgeScope();
				} finally {
					$scope->popExpressionResultStorage();
				}
				if ($backEdgeScope === null) {
					$bodyScope = $prevScope;
					break;
				}
				$bodyScope = $backEdgeScope;
				// the candidate to replace the final walk when this pass's
				// entry turns out to be the fixpoint
				if ($condRecording instanceof RecordingNodeCallback) {
					$replayCondRecording = $condRecording;
					$replayBodyRecording = $bodyRecording;
					$replayPassStorage = $storage;
					$replayPassResult = $bodyScopeResult;
					$replayCondResult = $passCondResult;
				}
				if ($bodyScope->equals($prevScope)) {
					break;
				}

				if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
					$writtenVariableNames = LoopWrittenVariableNames::collect($stmt, VariableFlow::sequence($passCondResult->getVariableFlow(), $bodyScopeResult->getVariableFlow()));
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

		if (!$entryConverged) {
			// a body state that did not converge may still reach the guards
			// a vacuous conditional excludes, so only a fixpoint keeps them
			$bodyScope = $bodyScope->mergeWith($loopEntryScope, !$iterationLimitReached, true);
		}
		if (!$context->isTopLevel()) {
			$loopHeads?->record($stmt, $bodyScope);
		}
		$bodyScopeMaybeRan = $bodyScope;
		$storage = $originalStorage;
		if (
			$replayCondRecording !== null
			&& $bodyScope->equals($prevEntryScope)
		) {
			// the final walk would repeat the recorded fixpoint pass exactly
			// (same entry scope, deterministic walk) - adopt the pass's results
			// and replay its emissions through the real callback instead
			$originalStorage->mergeResults($replayPassStorage);
			$nodeScopeResolver->replayRecording($replayCondRecording, $nodeCallback, $originalStorage, $scope);
			// the While_ callback is deferred from processStmtNode(): it fires
			// after the condition's result is available, with the entry scope
			$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt, $scope, $storage);
			$nodeScopeResolver->replayRecording($replayBodyRecording, $nodeCallback, $originalStorage, $scope);
			$bodyCondResult = $replayCondResult;
			$finalScopeResult = $replayPassResult;
		} else {
			$lastPass = $previousPass !== null && $previousPass[1] !== null ? $previousPass : null;
			if ($lastPass !== null) {
				// before the condition's real walk stores its own results
				$originalStorage->mergeResults($previousPassStorage);
			}
			$bodyCondResult = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $bodyScope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
			// the While_ callback is deferred from processStmtNode(): it fires after
			// the condition's real walk stored its result, with the entry scope
			$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt, $scope, $storage);
			$bodyScope = $bodyCondResult->getTruthyScope();
			if ($lastPass !== null) {
				// the last pass stands in for the statements whose state it walked
				// with - they replay through the real callback
				$finalScopeResult = $nodeScopeResolver->processLoopFinalStmtNodes($stmt, $stmt->stmts, $bodyScope, $storage, $nodeCallback, $context->withLoopHeads($loopHeads), $lastPass)->filterOutLoopExitPoints();
			} else {
				$finalScopeResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $bodyScope, $storage, $nodeCallback, $context->withLoopHeads($loopHeads))->filterOutLoopExitPoints();
			}
		}
		$backEdgeScope = $finalScopeResult->getLoopBackEdgeScope();
		$backEdgeDead = $backEdgeScope === null;
		$finalScope = $backEdgeScope ?? $finalScopeResult->getScope();
		// the loop exits when the condition, evaluated again after the body ran,
		// is falsey - walk it on $finalScope and take its falsey scope, so the
		// assignments it makes (`while ($row = fetch())`) replace the body's
		// values instead of the body's stale values being narrowed by them.
		// The duplicate keeps this walk's results out of the final pass's storage.
		$exitCondStorage = $storage->duplicate();
		$scope->pushExpressionResultStorage($exitCondStorage);
		try {
			$finalScope = $nodeScopeResolver->processExprNode($stmt, $stmt->cond, $finalScope, $exitCondStorage, new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false))->getFalseyScope();
		} finally {
			$scope->popExpressionResultStorage();
		}

		$alwaysIterates = false;
		$neverIterates = false;
		if ($context->isTopLevel()) {
			$condBooleanType = ($this->treatPhpDocTypesAsCertain ? $bodyCondResult->getType() : $bodyCondResult->getNativeType())->toBoolean();
			$alwaysIterates = $condBooleanType->isTrue()->yes();
			$neverIterates = $condBooleanType->isFalse()->yes();
		}
		$breakExitPoints = $finalScopeResult->getExitPointsByType(Break_::class);
		if (count($breakExitPoints) > 0) {
			$breakScope = $alwaysIterates || $backEdgeDead ? null : $finalScope;
			foreach ($breakExitPoints as $breakExitPoint) {
				$breakScope = $breakScope === null ? $breakExitPoint->getScope() : $breakScope->mergeWith($breakExitPoint->getScope(), true);
			}
			$finalScope = $breakScope;
		}

		$isIterableAtLeastOnce = $beforeCondBooleanType->isTrue()->yes();
		$nodeScopeResolver->callNodeCallback($nodeCallback, new BreaklessWhileLoopNode($stmt, $finalScopeResult->toPublic()->getExitPoints(), $finalScopeResult->hasYield()), $bodyScopeMaybeRan, $storage);

		if ($alwaysIterates) {
			$isAlwaysTerminating = count($finalScopeResult->getExitPointsByType(Break_::class)) === 0;
		} elseif ($isIterableAtLeastOnce) {
			$isAlwaysTerminating = $finalScopeResult->isAlwaysTerminating();
		} else {
			$isAlwaysTerminating = false;
		}
		if ($backEdgeDead && count($breakExitPoints) === 0) {
			$finalScope = null;
		}
		if (!$isIterableAtLeastOnce) {
			if (!$this->polluteScopeWithLoopInitialAssignments) {
				$condScope = $condScope->mergeWith($scope, true);
			}
			// the loop either ran or exited on its first condition, so these are
			// alternative paths like an if's branches: keep a conditional that only
			// one path records when the other path makes it vacuously true
			$finalScope = $finalScope === null ? $condScope : $finalScope->mergeWith($condScope, true);
		}
		$finalScope ??= $finalScopeResult->getScope();

		$throwPoints = $condResult->getThrowPoints();
		$impurePoints = $condResult->getImpurePoints();
		if (!$neverIterates) {
			$throwPoints = array_merge($throwPoints, $finalScopeResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $finalScopeResult->getImpurePoints());
		}

		return new InternalStatementResult(
			$finalScope,
			hasYield: $finalScopeResult->hasYield() || $condResult->hasYield(),
			isAlwaysTerminating: $isAlwaysTerminating,
			exitPoints: $finalScopeResult->getExitPointsForOuterLoop(),
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			// the body may run or not whatever the condition says: a write in
			// it does not make an earlier write dead, and a usage in it counts
			variableFlow: VariableFlow::loop($bodyCondResult->getVariableFlow(), $finalScopeResult->getVariableFlow(), null, false, true),
			dependencies: Dependencies::merge($bodyCondResult->getDependencies(), $finalScopeResult->getDependencies()),
		);
	}

}
