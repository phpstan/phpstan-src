<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use IteratorAggregate;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ConditionalExpressionHolder;
use PHPStan\Analyser\ConvergedLoopHeads;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExpressionTypeHolder;
use PHPStan\Analyser\ExprHandler\AssignHandler;
use PHPStan\Analyser\ExprHandler\Helper\ForeachEmptyOrObjectNarrowingHelper;
use PHPStan\Analyser\ExprHandler\Helper\IdenticalNarrowingHelper;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\LoopWrittenVariableNames;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\RecordingNodeCallback;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VarAnnotationProcessor;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\Expr\ForeachValueByRefExpr;
use PHPStan\Node\Expr\NativeTypeExpr;
use PHPStan\Node\InForeachNode;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\Variable\VariableWrite;
use PHPStan\Node\VariableAssignNode;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use Traversable;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function array_values;
use function count;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @implements StmtHandler<Foreach_>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ForeachHandler.cpp')]
final class ForeachHandler implements StmtHandler
{

	private const FOREACH_UNROLL_LIMIT = 16;
	private const FOREACH_UNROLL_NESTED_LIMIT = 8;

	/** The most members of an iteratee union the key, the value and the iteratee are tied by. */
	private const ITERATEE_MEMBERS_LIMIT = 8;

	public function __construct(
		private Container $container,
		#[AutowiredParameter(ref: '%exceptions.implicitThrows%')]
		private bool $implicitThrows,
		private VarAnnotationProcessor $varAnnotationProcessor,
		private AssignHandler $assignHandler,
		#[AutowiredParameter]
		private bool $polluteScopeWithAlwaysIterableForeach,
	)
	{
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof Foreach_;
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
		$entryScope = $scope;
		if ($stmt->expr instanceof Variable && is_string($stmt->expr->name)) {
			$scope = $this->varAnnotationProcessor->processVarAnnotation($scope, [$stmt->expr->name], $stmt);
		}
		$condResult = $nodeScopeResolver->processExprNode($stmt, $stmt->expr, $scope, $storage, $nodeCallback, ExpressionContext::createDeep($context->shouldResolveTemplateArguments()));
		$nodeScopeResolver->callNodeCallback($nodeCallback, $stmt, $entryScope, $storage);
		$throwPoints = $condResult->getThrowPoints();
		$impurePoints = $condResult->getImpurePoints();
		$scope = $condResult->getScope();
		$arrayComparisonExpr = new BinaryOp\NotIdentical(
			$stmt->expr,
			new Array_([]),
		);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new InForeachNode($stmt), $scope, $storage);
		$originalScope = $scope;
		$bodyScope = $scope;

		$foreachIterateeType = $condResult->getType();
		$foreachNativeIterateeType = $condResult->getNativeType();

		if ($stmt->keyVar instanceof Variable) {
			$keyTypeExpr = new NativeTypeExpr(
				$originalScope->getIterableKeyType($foreachIterateeType),
				$originalScope->getIterableKeyType($foreachNativeIterateeType),
			);
			$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($stmt->keyVar, $keyTypeExpr), $originalScope, $storage);
		}

		if ($stmt->valueVar instanceof Variable) {
			$valueTypeExpr = new NativeTypeExpr(
				$originalScope->getIterableValueType($foreachIterateeType),
				$originalScope->getIterableValueType($foreachNativeIterateeType),
			);
			$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($stmt->valueVar, $valueTypeExpr), $stmt->byRef ? $originalScope->breakReference($stmt->valueVar) : $originalScope, $storage);
		} elseif ($stmt->valueVar instanceof List_) {
			$virtualAssign = new Assign($stmt->valueVar, new NativeTypeExpr(
				$originalScope->getIterableValueType($foreachIterateeType),
				$originalScope->getIterableValueType($foreachNativeIterateeType),
			));
			$valueVarAttributes = $stmt->valueVar->getAttributes();
			unset($valueVarAttributes[ExprPrinter::ATTRIBUTE_CACHE_KEY]);
			$virtualAssign->setAttributes($valueVarAttributes);
			$nodeScopeResolver->callNodeCallback($nodeCallback, $virtualAssign, $scope, $storage);
		}

		// the "iteratee !== []" narrowing every loop pass merges in - composed
		// once from the iteratee's result (the same sentinel comparison the
		// walked synthetic would delegate to); the walk is the composition's
		// miss seam
		$nonEmptyIterateeScope = $scope;
		if ($this->polluteScopeWithAlwaysIterableForeach) {
			$identicalNarrowingHelper = $this->container->getByType(IdenticalNarrowingHelper::class);
			$emptyArrayType = new ConstantArrayType([], []);
			$nonEmptyTypes = $identicalNarrowingHelper->specifyIdenticalAgainstType(
				$stmt->expr,
				$condResult,
				$arrayComparisonExpr->right,
				$emptyArrayType,
				TypeSpecifierContext::createFalse(),
				$scope,
				$identicalNarrowingHelper->captureFirstArgResult($stmt->expr, $storage),
				static function () use ($condResult, $emptyArrayType): Type {
					$iterateeType = $condResult->getType();
					if ($iterateeType->equals($emptyArrayType)) {
						return new ConstantBooleanType(true);
					}
					if ($emptyArrayType->isSuperTypeOf($iterateeType)->no()) {
						return new ConstantBooleanType(false);
					}

					return new BooleanType();
				},
			);
			$nonEmptyIterateeScope = $nonEmptyTypes !== null
				? $scope->applySpecifiedTypes($nonEmptyTypes)
				: $nodeScopeResolver->narrowScopeWithCondition($scope, $arrayComparisonExpr, TypeSpecifierContext::createTruthy());
		}

		$originalStorage = $storage;
		$previousPass = null;
		$previousPassStorage = null;
		$replayBodyRecording = null;
		$replayPassStorage = null;
		$replayPassResult = null;
		$replayEntryScope = null;
		$unrolledEndScope = null;
		$unrolledTotalKeys = null;
		$loopHeads = null;
		$entryConverged = false;
		$iterationLimitReached = false;
		// the loop's entry joined with the head it converged to when walked before
		$loopEntryScope = $nonEmptyIterateeScope;
		if ($context->shouldConvergeLoops()) {
			$loopHeads = $context->getLoopHeads() ?? new ConvergedLoopHeads();
			$storage = $originalStorage->duplicate();

			$originalScope = $nonEmptyIterateeScope;
			// $originalScope may narrow the iteratee to a non-empty array - a genuinely
			// different scope than its own. The narrowing is tracked by the scope
			// (getTypeOnScope's authoritative read), so the iteratee only needs
			// reprocessing there when the scope neither owns nor matches its state.
			if ($condResult->answersOnScope($originalScope, false) && $condResult->answersOnScope($originalScope, true)) {
				$foreachIterateeType = $condResult->getTypeOnScope($originalScope, false);
				$foreachNativeIterateeType = $condResult->getTypeOnScope($originalScope, true);
			} else {
				// the duplicate lets subresults whose state matches answer from
				// the already-processed iteratee instead of being re-priced
				$iterateeResult = $nodeScopeResolver->processExprOnDemand($stmt->expr, $originalScope, $originalStorage->duplicate());
				$foreachIterateeType = $iterateeResult->getType();
				$foreachNativeIterateeType = $iterateeResult->getNativeType();
			}
			$unrolledResult = $this->tryProcessUnrolledConstantArrayForeach($nodeScopeResolver, $stmt, $originalScope, $originalStorage, $context, $condResult->getVariableFlow(), $foreachIterateeType, $foreachNativeIterateeType);
			if ($unrolledResult !== null) {
				$bodyScope = $unrolledResult['bodyScope'];
				$unrolledEndScope = $unrolledResult['endScope'];
				$unrolledTotalKeys = $unrolledResult['totalKeys'];
			} else {
				$scope->pushExpressionResultStorage($storage);
				try {
					// the passes walk without reporting - only the final walk below enters with the real callback
					[$bodyScope] = $this->enterForeach($nodeScopeResolver, $originalScope, $storage, $originalScope, $stmt, $condResult->getVariableFlow(), $foreachIterateeType, $foreachNativeIterateeType, new NoopNodeCallback());
				} finally {
					$scope->popExpressionResultStorage();
				}
				// heads come from pass walks - a top-level walk converges from its own entry
				if (!$context->isTopLevel()) {
					$loopEntryScope = $loopHeads->warmStart($stmt, $nonEmptyIterateeScope);
					if ($loopEntryScope !== $nonEmptyIterateeScope) {
						$bodyScope = $loopEntryScope;
					}
				}
				$writtenVariableNames = null;
				$count = 0;
				$prevEntryScope = null;
				// each pass after the first re-walks only the statements whose
				// entry state differs from the previous pass's (StatementsHandler::processLoopPassStmtNodes())
				$bodyIsReplayable = !$context->isTopLevel() || $nodeScopeResolver->isReplayableConvergenceBody($stmt, $stmt->stmts);
				do {
					$prevScope = $bodyScope;
					// a warm start begins at the loop's entry already
					$bodyScope = $bodyScope === $loopEntryScope ? $bodyScope : $bodyScope->mergeWith($loopEntryScope, true, true, $entryScope);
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
					$bodyRecording = new RecordingNodeCallback();
					$scope->pushExpressionResultStorage($storage);
					try {
						[$bodyScope] = $this->enterForeach($nodeScopeResolver, $bodyScope, $storage, $originalScope, $stmt, $condResult->getVariableFlow(), $foreachIterateeType, $foreachNativeIterateeType, new NoopNodeCallback());
						$passRecord = null;
						$bodyScopeResult = $nodeScopeResolver->processLoopPassStmtNodes($stmt, $stmt->stmts, $bodyScope, $storage, $bodyRecording, $context->enterLoopPass($loopHeads), $previousPass, $passRecord)->filterOutLoopExitPoints();
						$previousPass = $passRecord;
						$previousPassStorage = $storage;
						$backEdgeScope = $bodyScopeResult->getLoopBackEdgeScope();
						if ($backEdgeScope === null) {
							$bodyScope = $prevScope;
							break;
						}
						$bodyScope = $backEdgeScope;
					} finally {
						$scope->popExpressionResultStorage();
					}
					// the candidate to replace the final walk when this pass's
					// entry turns out to be the fixpoint
					if ($bodyIsReplayable) {
						$replayBodyRecording = $bodyRecording;
						$replayPassStorage = $storage;
						$replayPassResult = $bodyScopeResult;
						$replayEntryScope = $prevEntryScope;
					}
					if ($bodyScope->equals($prevScope)) {
						break;
					}

					if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
						$writtenVariableNames = LoopWrittenVariableNames::collect($stmt, $bodyScopeResult->getVariableFlow());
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
		}

		if (!$entryConverged) {
			// a body state that did not converge may still reach the guards
			// a vacuous conditional excludes, so only a fixpoint keeps them
			$bodyScope = $bodyScope->mergeWith($loopEntryScope, !$iterationLimitReached, true, $entryScope);
		}
		$finalEntryScope = $bodyScope;
		// an unrolled loop walks each key from its own entry, without a head
		if (!$context->isTopLevel() && $unrolledTotalKeys === null) {
			$loopHeads?->record($stmt, $finalEntryScope);
		}
		$storage = $originalStorage;
		[$bodyScope, $targetResults] = $this->enterForeach($nodeScopeResolver, $bodyScope, $storage, $originalScope, $stmt, $condResult->getVariableFlow(), $foreachIterateeType, $foreachNativeIterateeType, $nodeCallback);
		if (
			$replayBodyRecording !== null
			&& $finalEntryScope->equals($replayEntryScope)
		) {
			// the final walk would repeat the recorded fixpoint pass exactly
			// (same entry scope, deterministic walk) - adopt the pass's results
			// and replay its emissions through the real callback instead
			$originalStorage->mergeResults($replayPassStorage);
			$nodeScopeResolver->replayRecording($replayBodyRecording, $nodeCallback, $originalStorage, $scope);
			$finalScopeResult = $replayPassResult;
		} elseif ($previousPass !== null && $previousPass[1] !== null) {
			// the last pass stands in for the statements whose state it walked
			// with - they replay through the real callback
			$originalStorage->mergeResults($previousPassStorage);
			$finalScopeResult = $nodeScopeResolver->processLoopFinalStmtNodes($stmt, $stmt->stmts, $bodyScope, $storage, $nodeCallback, $context->withLoopHeads($loopHeads), $previousPass)->filterOutLoopExitPoints();
		} else {
			$finalPassContext = $unrolledTotalKeys !== null ? $context->enterUnrolledForeach($unrolledTotalKeys) : $context;
			$finalScopeResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $bodyScope, $storage, $nodeCallback, $finalPassContext->withLoopHeads($loopHeads))->filterOutLoopExitPoints();
		}
		$finalScope = $finalScopeResult->isEndReachable() ? $finalScopeResult->getScope() : null;
		$scopesWithIterableValueType = [];

		$keyVarExpr = null;
		$keyVarName = null;
		if ($stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)) {
			$keyVarExpr = $stmt->keyVar;
			$keyVarName = $stmt->keyVar->name;
		}
		$valueVarName = $stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name) ? $stmt->valueVar->name : null;
		$foreachValueId = ExpressionTypeHolder::createForeachValueId($stmt, false);

		// With a key variable, each iteration is tracked through the key and the
		// narrowed element is projected onto the array dim fetch. Without one
		// (`foreach ($a as $v)`) we instead track the value and rewrite the array
		// value type directly from the value var. The body reassigned the tracked
		// variable when it no longer has the ID enterForeach() gave it.
		$trackedVarName = $keyVarName ?? $valueVarName;
		$trackedValueId = $keyVarName !== null ? ExpressionTypeHolder::createForeachValueId($stmt, true) : $foreachValueId;

		$continueExitPointHasUnoriginalKeyType = false;
		if ($trackedVarName !== null && $finalScope !== null) {
			if ($finalScope->getVariableValueId($trackedVarName) === $trackedValueId) {
				$scopesWithIterableValueType[] = $finalScope;
			} else {
				$continueExitPointHasUnoriginalKeyType = true;
			}
		}

		foreach ($finalScopeResult->getExitPointsByType(Continue_::class) as $continueExitPoint) {
			$continueScope = $continueExitPoint->getScope();
			$finalScope = $finalScope === null ? $continueScope : $continueScope->mergeWith($finalScope, true, false, $entryScope);
			if ($trackedVarName === null || $continueScope->getVariableValueId($trackedVarName) !== $trackedValueId) {
				$continueExitPointHasUnoriginalKeyType = true;
				continue;
			}
			$scopesWithIterableValueType[] = $continueScope;
		}
		$breakExitPoints = $finalScopeResult->getExitPointsByType(Break_::class);
		foreach ($breakExitPoints as $breakExitPoint) {
			$finalScope = $finalScope === null ? $breakExitPoint->getScope() : $breakExitPoint->getScope()->mergeWith($finalScope, true, false, $entryScope);
		}
		$finalScope ??= $finalScopeResult->getScope();

		if ($unrolledEndScope !== null) {
			$finalScope = $unrolledEndScope;
		}

		// $scope is the post-loop scope; the body may have modified the iteratee
		// (e.g. $arr[] = ...). A tracked iteratee reads the modified type off the
		// scope (getTypeOnScope's authoritative read); only an untracked one whose
		// inputs the body changed needs reprocessing there to observe it.
		if ($condResult->answersOnScope($scope, false) && $condResult->answersOnScope($scope, true)) {
			$exprType = $condResult->getTypeOnScope($scope, false);
			$exprNativeType = $condResult->getTypeOnScope($scope, true);
		} else {
			$postLoopIterateeResult = $nodeScopeResolver->processExprOnDemand($stmt->expr, $scope, new ExpressionResultStorage());
			$exprType = $postLoopIterateeResult->getType();
			$exprNativeType = $postLoopIterateeResult->getNativeType();
		}
		$hasExpr = $scope->hasExpressionType($stmt->expr);
		if (
			count($breakExitPoints) === 0
			&& count($scopesWithIterableValueType) > 0
			&& !$continueExitPointHasUnoriginalKeyType
			&& $trackedVarName !== null
			&& (!$hasExpr->no() || !$stmt->expr instanceof Variable)
			&& $exprType->isArray()->yes()
			&& $exprType->isConstantArray()->no()
		) {
			$arrayDimFetchLoopTypes = [];
			$arrayDimFetchLoopNativeTypes = [];
			$keyLoopTypes = [];
			$keyLoopNativeTypes = [];
			foreach ($scopesWithIterableValueType as $scopeWithIterableValueType) {
				if ($keyVarExpr !== null) {
					$arrayExprDimFetch = new ArrayDimFetch($stmt->expr, $keyVarExpr);
					// enterForeach tracks this exact dim fetch - the tracked-holder
					// fast path answers without pricing the synthetic node
					$dimFetchType = $nodeScopeResolver->readScopeStateOrSyntheticType($arrayExprDimFetch, $scopeWithIterableValueType);
					$dimFetchNativeType = $nodeScopeResolver->readScopeStateOrSyntheticType($arrayExprDimFetch, $scopeWithIterableValueType->doNotTreatPhpDocTypesAsCertain());
					// Condition-based narrowings like `is_string($type)` apply to the value
					// variable but not automatically to the array dim fetch, even though the
					// two describe the same element for a given iteration. If the value var
					// hasn't been reassigned (it still has the foreach's value ID) we use
					// the narrowed value-var type in place of the broader dim fetch type so
					// the loop's final array rewrite below picks up the sharper element type.
					if ($valueVarName !== null && $scopeWithIterableValueType->getVariableValueId($valueVarName) === $foreachValueId) {
						// read the loop value variable's narrowed type directly by name -
						// it is an assigned (not processExprNode-processed) variable, so
						// getVariableType() consumes its tracked type without pricing the
						// unprocessed node on demand.
						$valueVarType = $scopeWithIterableValueType->getVariableType($valueVarName);
						if ($dimFetchType->isSuperTypeOf($valueVarType)->yes()) {
							$dimFetchType = $valueVarType;
						}
						$valueVarNativeType = $scopeWithIterableValueType->doNotTreatPhpDocTypesAsCertain()->getVariableType($valueVarName);
						if ($dimFetchNativeType->isSuperTypeOf($valueVarNativeType)->yes()) {
							$dimFetchNativeType = $valueVarNativeType;
						}
					}
					$keyLoopTypes[] = $nodeScopeResolver->readScopeStateOrSyntheticType($keyVarExpr, $scopeWithIterableValueType);
					$keyLoopNativeTypes[] = $nodeScopeResolver->readScopeStateOrSyntheticType($keyVarExpr, $scopeWithIterableValueType->doNotTreatPhpDocTypesAsCertain());
				} else {
					// No key variable: the narrowed value var is the array element type
					// directly. Read it by name (assigned, not processExprNode-processed).
					$dimFetchType = $scopeWithIterableValueType->getVariableType($trackedVarName);
					$dimFetchNativeType = $scopeWithIterableValueType->doNotTreatPhpDocTypesAsCertain()->getVariableType($trackedVarName);
				}
				$arrayDimFetchLoopTypes[] = $dimFetchType;
				$arrayDimFetchLoopNativeTypes[] = $dimFetchNativeType;
			}

			$arrayDimFetchLoopType = TypeCombinator::union(...$arrayDimFetchLoopTypes);
			$arrayDimFetchLoopNativeType = TypeCombinator::union(...$arrayDimFetchLoopNativeTypes);

			$valueTypeChanged = !$arrayDimFetchLoopType->equals($exprType->getIterableValueType());
			$keyTypeChanged = false;
			$keyLoopType = $exprType->getIterableKeyType();
			$keyLoopNativeType = $exprNativeType->getIterableKeyType();
			if ($keyVarExpr !== null) {
				$keyLoopType = TypeCombinator::union(...$keyLoopTypes);
				$keyLoopNativeType = TypeCombinator::union(...$keyLoopNativeTypes);
				$keyTypeChanged = !$keyLoopType->equals($exprType->getIterableKeyType());
			}

			if ($valueTypeChanged || $keyTypeChanged) {
				$newExprType = $exprType;
				if ($valueTypeChanged) {
					$newExprType = $newExprType->mapValueType(static fn (Type $type): Type => $arrayDimFetchLoopType);
				}
				if ($keyTypeChanged) {
					$newExprType = $newExprType->mapKeyType(static fn (Type $type): Type => $keyLoopType);
				}

				$nativeExprType = $exprNativeType;
				$newExprNativeType = $nativeExprType;
				if ($valueTypeChanged) {
					$newExprNativeType = $newExprNativeType->mapValueType(static fn (Type $type): Type => $arrayDimFetchLoopNativeType);
				}
				if ($keyTypeChanged) {
					$newExprNativeType = $newExprNativeType->mapKeyType(static fn (Type $type): Type => $keyLoopNativeType);
				}

				if ($stmt->expr instanceof Variable && is_string($stmt->expr->name)) {
					$finalScope = $finalScope->assignVariable(
						$stmt->expr->name,
						$newExprType,
						$newExprNativeType,
						$hasExpr,
					);
				} else {
					$finalScope = $finalScope->assignExpression(
						$stmt->expr,
						$newExprType,
						$newExprNativeType,
					);
				}
			}
		}

		$hasYield = $condResult->hasYield() || $finalScopeResult->hasYield();
		$isIterationAlwaysTerminating = $finalScopeResult->isAlwaysTerminating();
		$iterationThrowPoints = [];
		$iterationImpurePoints = [];
		foreach ($targetResults as $targetResult) {
			$hasYield = $hasYield || $targetResult->hasYield();
			$isIterationAlwaysTerminating = $isIterationAlwaysTerminating || $targetResult->isAlwaysTerminating();
			$iterationThrowPoints = array_merge($iterationThrowPoints, $targetResult->getThrowPoints());
			$iterationImpurePoints = array_merge($iterationImpurePoints, $targetResult->getImpurePoints());
		}

		$isIterableAtLeastOnce = $exprType->isIterableAtLeastOnce();
		if ($isIterableAtLeastOnce->maybe() || $exprType->isIterable()->no()) {
			$finalScope = $finalScope->mergeWith(
				$this->container->getByType(ForeachEmptyOrObjectNarrowingHelper::class)->narrowToEmptyOrObject($nodeScopeResolver, $scope, $stmt->expr, $condResult, $storage),
				true,
				false,
				$entryScope,
			);
		} elseif ($isIterableAtLeastOnce->no() || $isIterationAlwaysTerminating) {
			$finalScope = $scope;
		} elseif (!$this->polluteScopeWithAlwaysIterableForeach) {
			$finalScope = $scope->processAlwaysIterableForeachScopeWithoutPollute($finalScope);
			// get types from finalScope, but don't create new variables
		}

		if (!$isIterableAtLeastOnce->no()) {
			$throwPoints = array_merge($throwPoints, $iterationThrowPoints, $finalScopeResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $iterationImpurePoints, $finalScopeResult->getImpurePoints());
		}
		$traversableThrowPoint = $this->getTraversableForeachThrowPoint($scope, $stmt->expr, $exprType);
		if ($traversableThrowPoint !== null) {
			$throwPoints[] = $traversableThrowPoint;
		}
		if ($context->isTopLevel() && $stmt->byRef) {
			$finalScope = $finalScope->assignExpression(new ForeachValueByRefExpr($stmt->valueVar), new MixedType(), new MixedType());
		}
		$finalScope = $this->processByIterateeMember($nodeScopeResolver, $stmt, $entryScope, $originalStorage, $context, $condResult->getType(), $condResult->getNativeType()) ?? $finalScope;

		$bindingFlow = VariableFlow::sequence(
			$stmt->keyVar !== null ? VariableFlowBuilder::targetRead($stmt->keyVar, $storage, false) : null,
			$stmt->keyVar !== null ? VariableFlowBuilder::targetWrite($stmt->keyVar, VariableWrite::KIND_FOREACH_KEY, $finalScope, $storage) : null,
			VariableFlowBuilder::targetRead($stmt->valueVar, $storage, false),
			VariableFlowBuilder::targetWrite($stmt->valueVar, $stmt->keyVar !== null ? VariableWrite::KIND_FOREACH_VALUE_WITH_KEY : VariableWrite::KIND_FOREACH_VALUE, $finalScope, $storage),
			$stmt->byRef && $stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name) ? VariableFlow::escape($stmt->valueVar->name) : null,
		);
		// the body may run or not whatever the iterated type says: a write in it
		// does not make an earlier write dead, and a read in it counts even
		// when the iterated value is inferred empty
		$iterationFlow = $exprType->isObject()->no() ? null : VariableFlow::all(VariableFlow::READ_PROPERTIES);
		if ($traversableThrowPoint !== null) {
			$iterationFlow = VariableFlow::throwing($traversableThrowPoint->getType(), true);
		}
		$loopFlow = VariableFlow::loop($iterationFlow, VariableFlow::sequence($bindingFlow, $finalScopeResult->getVariableFlow()), null, false, true);
		$bindingWrites = VariableFlowBuilder::writes($bindingFlow);
		$bindings = [];
		foreach ($bindingWrites as $write) {
			if ($write->isOffsetWrite()) {
				continue;
			}
			$bindings[] = $write;
		}
		$loopFlow = VariableFlow::loopStatement($stmt, $loopFlow, $bindings, $bindingWrites);
		return new InternalStatementResult(
			$finalScope->addTemplateArgumentConstraints($finalScopeResult->getScope()->getTemplateArgumentConstraints()),
			hasYield: $hasYield,
			isAlwaysTerminating: $isIterableAtLeastOnce->yes() && $isIterationAlwaysTerminating,
			exitPoints: $finalScopeResult->getExitPointsForOuterLoop(),
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			variableFlow: VariableFlow::sequence($condResult->getVariableFlow(), $loopFlow),
			dependencies: Dependencies::merge(
				$condResult->getDependencies(),
				$finalScopeResult->getDependencies(),
				// the classes in the types of the keys and the values iterated over
				Dependencies::create($entryScope->getFile(), [$stmt->keyVar !== null ? $entryScope->getIterableKeyType($foreachIterateeType) : null, $entryScope->getIterableValueType($foreachIterateeType)]),
			),
		);
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 * @return array{MutatingScope, list<ExpressionResult>} the scope the body starts with and the walks of the value and key targets
	 */
	private function enterForeach(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, MutatingScope $originalScope, Foreach_ $stmt, ?VariableFlow $iterateeFlow, Type $iterateeType, Type $nativeIterateeType, callable $nodeCallback): array
	{
		$targetResults = [];
		if ($stmt->expr instanceof Variable && is_string($stmt->expr->name)) {
			$scope = $this->varAnnotationProcessor->processVarAnnotation($scope, [$stmt->expr->name], $stmt);
		}

		if ($stmt->byRef) {
			$scope = $scope->breakReference($stmt->valueVar);
		}

		if (
			($stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name))
			&& ($stmt->keyVar === null || ($stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)))
		) {
			$keyVarName = $stmt->keyVar instanceof Variable ? $stmt->keyVar->name : null;
			$scope = $scope->enterForeach(
				$originalScope,
				$stmt->expr,
				$iterateeType,
				$nativeIterateeType,
				$stmt->valueVar->name,
				$keyVarName,
				$stmt->byRef,
			)->assignForeachValueId($stmt->valueVar->name, ExpressionTypeHolder::createForeachValueId($stmt, false));
			$vars = [$stmt->valueVar->name];
			if ($keyVarName !== null) {
				$scope = $scope->assignForeachValueId($keyVarName, ExpressionTypeHolder::createForeachValueId($stmt, true));
				$vars[] = $keyVarName;
			}
			$pickerMemberHolders = $this->assignHandler->createPickerMemberConditionalExpressionHolders(
				$nodeScopeResolver,
				$originalScope,
				$scope,
				$stmt->valueVar->name,
				$vars,
				$stmt->expr,
				$iterateeFlow,
				$iterateeType,
				true,
			);
			if ($pickerMemberHolders !== []) {
				$scope = $scope->addConditionalExpressions('$' . $stmt->valueVar->name, $pickerMemberHolders);
			}
		} else {
			$valueResult = $this->assignHandler->processVirtualAssign(
				$nodeScopeResolver,
				$scope,
				$storage,
				$stmt,
				$stmt->valueVar,
				new NativeTypeExpr(
					$originalScope->getIterableValueType($iterateeType),
					$originalScope->getIterableValueType($nativeIterateeType),
				),
				$nodeCallback,
				null,
			);
			$targetResults[] = $valueResult;
			$scope = $valueResult->getScope();
			$vars = $nodeScopeResolver->getAssignedVariables($stmt->valueVar);
			if (
				$stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)
			) {
				$scope = $scope->enterForeachKey($originalScope, $stmt->expr, $iterateeType, $nativeIterateeType, $stmt->keyVar->name)
					->assignForeachValueId($stmt->keyVar->name, ExpressionTypeHolder::createForeachValueId($stmt, true));
				$vars[] = $stmt->keyVar->name;
			} elseif ($stmt->keyVar !== null) {
				$keyResult = $this->assignHandler->processVirtualAssign(
					$nodeScopeResolver,
					$scope,
					$storage,
					$stmt,
					$stmt->keyVar,
					new NativeTypeExpr(
						$originalScope->getIterableKeyType($iterateeType),
						$originalScope->getIterableKeyType($nativeIterateeType),
					),
					$nodeCallback,
					null,
				);
				$targetResults[] = $keyResult;
				$scope = $keyResult->getScope();
				$vars = array_merge($vars, $nodeScopeResolver->getAssignedVariables($stmt->keyVar));
			}

			if ($stmt->valueVar instanceof List_) {
				$scope = $this->addDestructureTaggedUnionConditionalHolders(
					$scope,
					$originalScope->getIterableValueType($iterateeType),
					$stmt->valueVar,
				);
			}
		}

		if (
			$stmt->getDocComment() === null
			&& $iterateeType->isConstantArray()->yes()
			&& $stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name)
			&& $stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)
		) {
			$constantArrays = $iterateeType->getConstantArrays();
			if (count($constantArrays) === 1) {
				$valueConditionalHolders = [];
				$arrayDimFetchConditionalHolders = [];
				foreach ($constantArrays[0]->getKeyTypes() as $i => $keyType) {
					$valueType = $constantArrays[0]->getValueTypes()[$i];
					$keyExpressionTypeHolder = ExpressionTypeHolder::createYes(new Variable($stmt->keyVar->name), $keyType);

					$holder = new ConditionalExpressionHolder([
						'$' . $stmt->keyVar->name => $keyExpressionTypeHolder,
					], ExpressionTypeHolder::createYes($stmt->valueVar, $valueType));
					$valueConditionalHolders[$holder->getKey()] = $holder;
					$arrayDimFetchHolder = new ConditionalExpressionHolder([
						'$' . $stmt->keyVar->name => $keyExpressionTypeHolder,
					], ExpressionTypeHolder::createYes(new ArrayDimFetch($stmt->expr, $stmt->keyVar), $valueType));
					$arrayDimFetchConditionalHolders[$arrayDimFetchHolder->getKey()] = $arrayDimFetchHolder;
				}

				$scope = $scope->addConditionalExpressions(
					'$' . $stmt->valueVar->name,
					$valueConditionalHolders,
				);
				if ($stmt->expr instanceof Variable && is_string($stmt->expr->name)) {
					$scope = $scope->addConditionalExpressions(
						sprintf('$%s[$%s]', $stmt->expr->name, $stmt->keyVar->name),
						$arrayDimFetchConditionalHolders,
					);
				}
			}
		}

		if (
			$stmt->getDocComment() === null
			&& $stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name)
			&& $stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)
			&& !$stmt->byRef
		) {
			$scope = $this->addIterateeMemberConditionalHolders($scope, $stmt->expr, $iterateeType, $stmt->keyVar->name, $stmt->valueVar->name);
		}

		if (
			$stmt->getDocComment() === null
			&& $stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name)
			&& !$stmt->byRef
		) {
			$scope = $this->addIterateeConditionalValueHolders($scope, $originalScope, $stmt, $stmt->valueVar->name, $iterateeType);
		}

		if (
			$stmt->expr instanceof FuncCall
			&& $stmt->expr->name instanceof Name
			&& !$stmt->expr->isPartialFunctionApplication()
			&& $stmt->expr->name->toLowerString() === 'array_keys'
			&& $stmt->valueVar instanceof Variable
		) {
			$args = $stmt->expr->getArgs();
			if (count($args) >= 1) {
				$arrayArg = $args[0]->value;
				$scope = $scope->assignExpression(
					new ArrayDimFetch($arrayArg, $stmt->valueVar),
					$nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($scope, false)->getIterableValueType(),
					$nodeScopeResolver->readStoredResult($arrayArg, $storage)->getTypeOnScope($scope, true)->getIterableValueType(),
				);
			}
		}

		return [$this->varAnnotationProcessor->processVarAnnotation($scope, $vars, $stmt), $targetResults];
	}

	/**
	 * The values of an iteratee that conditional expressions describe, as
	 * `if $fnName = 'strtolower' then $parameters is list<array{string}>`, are
	 * what they are under the same conditions: `$parameter` is `array{string}`.
	 */
	private function addIterateeConditionalValueHolders(MutatingScope $scope, MutatingScope $originalScope, Foreach_ $stmt, string $valueVarName, Type $iterateeType): MutatingScope
	{
		$iterateeHolders = $originalScope->getConditionalExpressions()[$originalScope->getNodeKey($stmt->expr)] ?? [];
		if (count($iterateeHolders) === 0) {
			return $scope;
		}

		// a condition the loop can change - on its own key or value, or on a
		// variable the body assigns - no longer holds in the scope it enters the body with
		$entryHolders = $scope->getConditionalExpressions()[$originalScope->getNodeKey($stmt->expr)] ?? [];
		$valueType = $originalScope->getIterableValueType($iterateeType);
		$valueHolders = [];
		foreach ($iterateeHolders as $holderKey => $holder) {
			if (!isset($entryHolders[$holderKey])) {
				continue;
			}
			$consequent = $holder->getTypeHolder();
			// an iteratee that might not be defined has its values in the loop body
			if ($consequent->getCertainty()->no()) {
				continue;
			}
			$conditions = $holder->getConditionExpressionTypeHolders();
			$conditionalValueType = $originalScope->getIterableValueType($consequent->getType());
			if ($conditionalValueType->equals($valueType)) {
				continue;
			}
			$valueHolder = new ConditionalExpressionHolder($conditions, ExpressionTypeHolder::createYes(new Variable($valueVarName), $conditionalValueType));
			$valueHolders[$valueHolder->getKey()] = $valueHolder;
		}
		if ($valueHolders === []) {
			return $scope;
		}

		return $scope->addConditionalExpressions('$' . $valueVarName, $valueHolders);
	}

	/**
	 * One loop walks one array, so all of its keys come from the same member of
	 * a union like `array<int, A>|array<string, B>`. Ties the key, the value
	 * and the iteratee together by the member: `is_int($key)` narrows `$value`
	 * to `A` and the iteratee to `array<int, A>`, and narrowing the iteratee to
	 * a member narrows the key and the value.
	 */
	private function addIterateeMemberConditionalHolders(MutatingScope $scope, Expr $iteratee, Type $iterateeType, string $keyVarName, string $valueVarName): MutatingScope
	{
		$members = self::getIterateeMembers($scope, $iteratee, $iterateeType);
		if ($members === null) {
			return $scope;
		}
		$keyTypes = [];
		foreach ($members as $member) {
			$keyTypes[] = $member->getIterableKeyType();
		}

		$iterateeExprString = $scope->getNodeKey($iteratee);
		$keyExprString = '$' . $keyVarName;
		$valueExprString = '$' . $valueVarName;
		$keyVar = new Variable($keyVarName);
		$valueVar = new Variable($valueVarName);
		$holders = [];
		foreach ($members as $i => $member) {
			$byMember = [$iterateeExprString => ExpressionTypeHolder::createYes($iteratee, $member)];
			$byKey = [$keyExprString => ExpressionTypeHolder::createYes($keyVar, $keyTypes[$i])];
			$valueHolder = ExpressionTypeHolder::createYes($valueVar, $member->getIterableValueType());
			foreach ([
				[$keyExprString, new ConditionalExpressionHolder($byMember, ExpressionTypeHolder::createYes($keyVar, $keyTypes[$i]))],
				[$valueExprString, new ConditionalExpressionHolder($byMember, $valueHolder)],
				[$iterateeExprString, new ConditionalExpressionHolder($byKey, ExpressionTypeHolder::createYes($iteratee, $member))],
				[$valueExprString, new ConditionalExpressionHolder($byKey, $valueHolder)],
			] as [$target, $holder]) {
				$holders[$target][$holder->getKey()] = $holder;
			}
		}
		foreach ($holders as $target => $targetHolders) {
			$scope = $scope->addConditionalExpressions($target, $targetHolders);
		}

		return $scope;
	}

	/**
	 * Whether the body writes an offset whose key mentions the loop's key or
	 * value variable, as `$a[$value] = ...` or `$a[$x][$key][] = ...`.
	 */
	private static function writesOffsetWithLoopVariable(Foreach_ $stmt): bool
	{
		$names = [];
		foreach ([$stmt->keyVar, $stmt->valueVar] as $var) {
			if (!$var instanceof Variable || !is_string($var->name)) {
				continue;
			}
			$names[$var->name] = true;
		}

		return (new NodeFinder())->findFirst($stmt->stmts, static function (Node $node) use ($names): bool {
			if (!$node instanceof Assign && !$node instanceof AssignRef && !$node instanceof AssignOp) {
				return false;
			}
			for ($target = $node->var; $target instanceof ArrayDimFetch; $target = $target->var) {
				if ($target->dim === null) {
					continue;
				}
				$mentions = (new NodeFinder())->findFirst([$target->dim], static fn (Node $dimNode): bool => $dimNode instanceof Variable && is_string($dimNode->name) && isset($names[$dimNode->name]));
				if ($mentions !== null) {
					return true;
				}
			}

			return false;
		}) !== null;
	}

	/**
	 * The scope after the loop joined from walking it over each member of the
	 * iteratee: what the body builds from the keys and the values of one
	 * member, like `$copy[$key] = $value` over `array<int, A>|array<string, B>`,
	 * stays `array<int, A>|array<string, B>` instead of mixing the members.
	 */
	private function processByIterateeMember(NodeScopeResolver $nodeScopeResolver, Foreach_ $stmt, MutatingScope $entryScope, ExpressionResultStorage $storage, StatementContext $context, Type $iterateeType, Type $iterateeNativeType): ?MutatingScope
	{
		if (
			!$context->shouldConvergeLoops()
			|| $stmt->getDocComment() !== null
			|| !$stmt->valueVar instanceof Variable || !is_string($stmt->valueVar->name)
			|| !$stmt->keyVar instanceof Variable || !is_string($stmt->keyVar->name)
			|| $stmt->byRef
		) {
			return null;
		}
		$members = self::getIterateeMembers($entryScope, $stmt->expr, $iterateeType);
		if ($members === null) {
			return null;
		}

		$endScope = null;
		foreach ($members as $member) {
			// each walk converges with heads of its own, as its entry differs from the other walks'
			$memberEndScope = $this->processStmt(
				$nodeScopeResolver,
				$stmt,
				$entryScope->specifyExpressionType($stmt->expr, $member, $iterateeNativeType, TrinaryLogic::createYes()),
				$storage->duplicate(),
				new NoopNodeCallback(),
				$context->enterLoopPass(new ConvergedLoopHeads()),
			)->getScope();
			$endScope = $endScope === null ? $memberEndScope : $endScope->mergeWith($memberEndScope);
		}

		return $endScope;
	}

	/**
	 * The members of an iteratee union of general arrays whose keys share no
	 * value, so that the key tells the member.
	 *
	 * @return list<Type>|null
	 */
	private static function getIterateeMembers(MutatingScope $scope, Expr $iteratee, Type $iterateeType): ?array
	{
		if (!$iterateeType instanceof UnionType || $iterateeType instanceof BenevolentUnionType || $iterateeType instanceof TemplateType) {
			return null;
		}
		$members = $iterateeType->getTypes();
		if (count($members) > self::ITERATEE_MEMBERS_LIMIT || !$scope->hasExpressionType($iteratee)->yes()) {
			return null;
		}
		$keyTypes = [];
		foreach ($members as $member) {
			if (!$member->isArray()->yes() || $member->isConstantArray()->yes()) {
				return null;
			}
			$keyType = $member->getIterableKeyType();
			foreach ($keyTypes as $otherKeyType) {
				if (!$otherKeyType->isSuperTypeOf($keyType)->no()) {
					return null;
				}
			}
			$keyTypes[] = $keyType;
		}

		return $members;
	}

	/**
	 * @return array{bodyScope: MutatingScope, endScope: MutatingScope|null, totalKeys: int}|null
	 */
	private function tryProcessUnrolledConstantArrayForeach(
		NodeScopeResolver $nodeScopeResolver,
		Foreach_ $stmt,
		MutatingScope $originalScope,
		ExpressionResultStorage $originalStorage,
		StatementContext $context,
		?VariableFlow $iterateeFlow,
		Type $iterateeType,
		Type $nativeIterateeType,
	): ?array
	{
		if ($stmt->byRef) {
			return null;
		}
		if (!($stmt->valueVar instanceof Variable && is_string($stmt->valueVar->name))) {
			return null;
		}
		if ($stmt->keyVar !== null && !($stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name))) {
			return null;
		}

		if (!$iterateeType->isConstantArray()->yes()) {
			return null;
		}
		$constantArrays = $iterateeType->getConstantArrays();
		if (count($constantArrays) === 0) {
			return null;
		}

		$totalKeys = 0;
		$hasUnsealed = false;
		foreach ($constantArrays as $constantArray) {
			$totalKeys += count($constantArray->getKeyTypes());
			if (!$constantArray->isUnsealed()->yes()) {
				continue;
			}
			$hasUnsealed = true;
		}
		if ($totalKeys === 0 || $totalKeys > self::FOREACH_UNROLL_LIMIT) {
			return null;
		}
		// in an enclosing loop's passes, unrolling is worth its cost only to keep
		// the offsets the body writes with the key or the value required
		if (!$context->isTopLevel() && !self::writesOffsetWithLoopVariable($stmt)) {
			return null;
		}
		$foreachUnrollFactor = $context->getForeachUnrollFactor();
		if ($foreachUnrollFactor > 1 && $foreachUnrollFactor * $totalKeys > self::FOREACH_UNROLL_NESTED_LIMIT) {
			return null;
		}

		$nativeConstantArrays = $nativeIterateeType->getConstantArrays();
		$matchedNativeArrays = count($nativeConstantArrays) === count($constantArrays) ? $nativeConstantArrays : null;
		// the native fallback must not be the PHPDoc key/value type - the shape the
		// unrolling is driven by can be PHPDoc-only, in which case natively we only
		// know what the native iteratee type says about its keys and values
		$nativeIterateeKeyType = $originalScope->getIterableKeyType($nativeIterateeType);
		$nativeIterateeValueType = $originalScope->getIterableValueType($nativeIterateeType);

		$valueVarName = $stmt->valueVar->name;
		$keyVarName = $stmt->keyVar instanceof Variable ? $stmt->keyVar->name : null;

		$allBodyScopes = [];
		$allChainScopes = [];
		$allBreakScopes = [];
		$terminatedEndScopes = [];

		$bodyContext = $context->enterUnrolledForeach($totalKeys);

		foreach ($constantArrays as $arrayIndex => $constantArray) {
			$keyTypes = $constantArray->getKeyTypes();
			$valueTypes = $constantArray->getValueTypes();
			if (count($keyTypes) === 0) {
				continue;
			}

			$nativeConstantArray = $matchedNativeArrays !== null ? $matchedNativeArrays[$arrayIndex] : null;
			$optionalKeys = array_fill_keys($constantArray->getOptionalKeys(), true);

			$chainScope = $originalScope;
			$entryScopes = [];

			foreach ($keyTypes as $i => $keyType) {
				$valueType = $valueTypes[$i];
				$isOptional = isset($optionalKeys[$i]);

				$nativeKeyType = $nativeConstantArray !== null && isset($nativeConstantArray->getKeyTypes()[$i])
					? $nativeConstantArray->getKeyTypes()[$i]
					: $nativeIterateeKeyType;
				$nativeValueType = $nativeConstantArray !== null && isset($nativeConstantArray->getValueTypes()[$i])
					? $nativeConstantArray->getValueTypes()[$i]
					: $nativeIterateeValueType;

				$iterScope = $chainScope->assignVariable(
					$valueVarName,
					$valueType,
					$nativeValueType,
					TrinaryLogic::createYes(),
					[],
				);
				$iterScope = $iterScope->assignForeachValueId($valueVarName, ExpressionTypeHolder::createForeachValueId($stmt, false));
				if ($keyVarName !== null) {
					$iterScope = $iterScope->assignVariable(
						$keyVarName,
						$keyType,
						$nativeKeyType,
						TrinaryLogic::createYes(),
						[],
					);
					$iterScope = $iterScope->assignForeachValueId($keyVarName, ExpressionTypeHolder::createForeachValueId($stmt, true));
					$iterScope = $iterScope->assignExpression(
						new ArrayDimFetch($stmt->expr, $stmt->keyVar),
						$valueType,
						$nativeValueType,
					);
				}

				$entryScopes[] = $iterScope;

				$iterStorage = $originalStorage->duplicate();
				$bodyResult = $nodeScopeResolver->processStmtNodesInternal(
					$stmt,
					$stmt->stmts,
					$iterScope,
					$iterStorage,
					new NoopNodeCallback(),
					$bodyContext,
				)->filterOutLoopExitPoints();

				$iterEndScope = $bodyResult->getLoopBackEdgeScope();
				foreach ($bodyResult->getExitPointsByType(Break_::class) as $breakExitPoint) {
					$allBreakScopes[] = $breakExitPoint->getScope();
				}

				if ($iterEndScope === null) {
					if ($isOptional) {
						// the key may be missing, the next iteration then starts from the previous one
						continue;
					}

					// no later iteration runs, the loop is left only through its break statements
					$terminatedEndScopes[] = $bodyResult->getScope();
					$chainScope = null;
					break;
				}

				if ($isOptional) {
					$chainScope = $iterEndScope->mergeWith($chainScope, true);
				} else {
					$chainScope = $iterEndScope;
				}
			}

			// the entries of the unrolled iterations are not loop heads: the plain
			// join keeps their correlations without carrying every holder of
			// every key into the joined body scope
			$arrayBodyScope = $entryScopes[0];
			for ($i = 1, $c = count($entryScopes); $i < $c; $i++) {
				$arrayBodyScope = $arrayBodyScope->mergeWith($entryScopes[$i]);
			}
			if (count($entryScopes) === 1 && $chainScope !== null) {
				$arrayBodyScope = $arrayBodyScope->mergeWith($chainScope);
			}

			$allBodyScopes[] = $arrayBodyScope;
			if ($chainScope === null) {
				continue;
			}

			$allChainScopes[] = $chainScope;
		}

		if ($allBodyScopes === []) {
			return null;
		}

		$bodyScope = $allBodyScopes[0];
		for ($i = 1, $c = count($allBodyScopes); $i < $c; $i++) {
			$bodyScope = $bodyScope->mergeWith($allBodyScopes[$i]);
		}

		$chainEndScope = null;
		foreach ($allChainScopes as $chainScope) {
			$chainEndScope = $chainEndScope === null ? $chainScope : $chainEndScope->mergeWith($chainScope, true);
		}

		$endScope = $chainEndScope;
		foreach ($allBreakScopes as $breakScope) {
			$endScope = $endScope === null ? $breakScope : $endScope->mergeWith($breakScope, true);
		}

		if ($endScope === null) {
			// the code after the loop is unreachable, keep the narrowings that made the last iteration terminate
			foreach ($terminatedEndScopes as $terminatedEndScope) {
				$endScope = $endScope === null ? $terminatedEndScope : $endScope->mergeWith($terminatedEndScope);
			}
		}

		// Unsealed shapes describe zero-or-more additional entries beyond the
		// explicit keys. Run the scope-generalizing loop on top of the
		// unrolled explicit iterations so body-scope variables (e.g. counters)
		// account for the extra iterations while keeping the lower bound
		// established by the non-optional explicit keys.
		if ($hasUnsealed && $chainEndScope !== null) {
			$loopScope = $endScope;
			$count = 0;
			do {
				$prevLoopScope = $loopScope;
				$iterStorage = $originalStorage->duplicate();
				$iterBodyScope = $loopScope->mergeWith($endScope, true, true);
				[$iterBodyScope] = $this->enterForeach($nodeScopeResolver, $iterBodyScope, $iterStorage, $originalScope, $stmt, $iterateeFlow, $iterateeType, $nativeIterateeType, new NoopNodeCallback());
				$iterBodyScopeResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $iterBodyScope, $iterStorage, new NoopNodeCallback(), $context->enterDeep()->withoutTemplateArgumentResolution())->filterOutLoopExitPoints();
				$backEdgeScope = $iterBodyScopeResult->getLoopBackEdgeScope();
				foreach ($iterBodyScopeResult->getExitPointsByType(Break_::class) as $breakExitPoint) {
					$endScope = $endScope->mergeWith($breakExitPoint->getScope(), true);
				}
				if ($backEdgeScope === null) {
					$loopScope = $prevLoopScope;
					break;
				}
				$loopScope = $backEdgeScope;
				$bodyScope = $bodyScope->mergeWith($loopScope, true, true);
				if ($loopScope->equals($prevLoopScope)) {
					break;
				}
				if ($count >= NodeScopeResolver::GENERALIZE_AFTER_ITERATION) {
					$loopScope = $prevLoopScope->generalizeWith($loopScope, LoopWrittenVariableNames::collect($stmt, $iterBodyScopeResult->getVariableFlow()));
				}
				$count++;
			} while ($count < NodeScopeResolver::LOOP_SCOPE_ITERATIONS);

			$endScope = $endScope->mergeWith($loopScope, true);
		}

		return ['bodyScope' => $bodyScope, 'endScope' => $endScope, 'totalKeys' => $totalKeys];
	}

	private function getTraversableForeachThrowPoint(MutatingScope $scope, Expr $iteratee, Type $exprType): ?InternalThrowPoint
	{
		$traversableType = new ObjectType(Traversable::class);

		if ($traversableType->isSuperTypeOf($exprType)->no()) {
			return null;
		}

		$traversablePart = TypeCombinator::intersect($exprType, $traversableType);
		$iteratorAggregateType = new ObjectType(IteratorAggregate::class);

		if ($iteratorAggregateType->isSuperTypeOf($traversablePart)->yes()
			&& $traversablePart->hasMethod('getIterator')->yes()) {
			$method = $traversablePart->getMethod('getIterator', $scope);
			$throwType = $method->getThrowType();
			if ($throwType !== null) {
				if ($throwType->isVoid()->yes()) {
					return null;
				}
				return InternalThrowPoint::createExplicit($scope, $throwType, $iteratee, true);
			}

			if (!$this->implicitThrows) {
				return null;
			}
		}

		return InternalThrowPoint::createImplicit($scope, $iteratee);
	}

	/**
	 * When destructuring an iterable whose value type is a tagged union of
	 * constant arrays — e.g. `array<array{null, int}|array{int, null}>` — the
	 * variants describe a relationship between the destructured variables that
	 * a per-variable narrowing would normally lose: knowing `$x === null` should
	 * imply `$y === int`, but `foreach ($a as [$x, $y])` assigns `$x` and `$y`
	 * independently, so each ends up as the union (`int|null`) and the link is
	 * dropped.
	 *
	 * Recover the link by storing conditional-expression holders on each
	 * destructured variable: for every variant, "when this variable matches the
	 * variant's value at its position, the other variables match the variant's
	 * values at their positions". A later `if ($x === null)` then fires the
	 * matching holder and narrows `$y` accordingly.
	 *
	 * Only handles flat positional / keyed destructure patterns (List_) where
	 * each item's target is a plain Variable; nested destructure is left for
	 * the regular per-variable type tracking.
	 */
	private function addDestructureTaggedUnionConditionalHolders(
		MutatingScope $scope,
		Type $iterableValueType,
		List_ $list,
	): MutatingScope
	{
		$constantArrays = $iterableValueType->getConstantArrays();
		if (count($constantArrays) < 2) {
			return $scope;
		}

		// Collect each list item's array-key value and target variable.
		$items = [];
		foreach ($list->items as $position => $item) {
			if ($item === null) {
				continue;
			}
			if (!$item->value instanceof Variable || !is_string($item->value->name)) {
				return $scope;
			}
			if ($item->key === null) {
				$keyValue = $position;
			} elseif ($item->key instanceof Node\Scalar\String_) {
				$keyValue = $item->key->value;
			} elseif ($item->key instanceof Node\Scalar\Int_) {
				$keyValue = $item->key->value;
			} else {
				return $scope;
			}
			$items[] = ['key' => $keyValue, 'name' => $item->value->name];
		}

		if (count($items) < 2) {
			return $scope;
		}

		// For every variant, every item must have a matching key with a single
		// value type at it; otherwise the variants don't all describe the same
		// destructure shape and we can't form a sound holder set.
		$variantValuesByItem = [];
		foreach ($items as $itemIdx => $itemInfo) {
			$variantValuesByItem[$itemIdx] = [];
			foreach ($constantArrays as $variantIdx => $variant) {
				$keyType = is_int($itemInfo['key']) ? new ConstantIntegerType($itemInfo['key']) : new ConstantStringType($itemInfo['key']);
				if (!$variant->hasOffsetValueType($keyType)->yes()) {
					return $scope;
				}
				$variantValuesByItem[$itemIdx][$variantIdx] = $variant->getOffsetValueType($keyType);
			}
		}

		// For each item × variant, build a holder: "when item is variant's value
		// at this position, the *other* items are the values at their positions
		// of the variants whose value at this position can be that value" -
		// those of the variant itself, and of every other variant that does
		// not rule it out. Skip the variant if the condition value is too wide
		// to be a useful discriminator (i.e. equal to the union of all the
		// variant values at this position — narrowing it back wouldn't pick a
		// variant).
		foreach ($items as $itemIdx => $itemInfo) {
			$exprString = '$' . $itemInfo['name'];
			$variantConditionTypes = $variantValuesByItem[$itemIdx];
			$itemUnionType = TypeCombinator::union(...array_values($variantConditionTypes));
			$holders = [];
			foreach (array_keys($constantArrays) as $variantIdx) {
				$conditionType = $variantConditionTypes[$variantIdx];
				if ($conditionType->equals($itemUnionType)) {
					continue;
				}
				$matchingVariantIdxs = [];
				foreach ($variantConditionTypes as $otherVariantIdx => $otherConditionType) {
					if ($otherVariantIdx !== $variantIdx && $otherConditionType->isSuperTypeOf($conditionType)->no()) {
						continue;
					}
					$matchingVariantIdxs[] = $otherVariantIdx;
				}
				$conditions = [
					$exprString => ExpressionTypeHolder::createYes(new Variable($itemInfo['name']), $conditionType),
				];
				foreach ($items as $otherIdx => $otherInfo) {
					if ($otherIdx === $itemIdx) {
						continue;
					}
					$otherTypes = [];
					foreach ($matchingVariantIdxs as $matchingVariantIdx) {
						$otherTypes[] = $variantValuesByItem[$otherIdx][$matchingVariantIdx];
					}
					$otherType = TypeCombinator::union(...$otherTypes);
					$holder = new ConditionalExpressionHolder(
						$conditions,
						ExpressionTypeHolder::createYes(new Variable($otherInfo['name']), $otherType),
					);
					$holders['$' . $otherInfo['name']][$holder->getKey()] = $holder;
				}
			}

			foreach ($holders as $targetExprString => $targetHolders) {
				$scope = $scope->addConditionalExpressions($targetExprString, $targetHolders);
			}
		}

		return $scope;
	}

}
