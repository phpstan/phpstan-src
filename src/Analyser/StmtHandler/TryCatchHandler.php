<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use Error;
use Exception;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\TryCatch;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementExitPoint;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\CatchTypeNode;
use PHPStan\Node\CatchWithUnthrownExceptionNode;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Node\FinallyExitPointsNode;
use PHPStan\Node\ReturnAfterFinallyNode;
use PHPStan\Node\Variable\VariableWrite;
use PHPStan\Node\VariableAssignNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;
use Throwable;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function count;
use function is_string;

/**
 * @implements StmtHandler<TryCatch>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TryCatchHandler.cpp')]
final class TryCatchHandler implements StmtHandler
{

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof TryCatch;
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
		$catchFlows = [];
		$finallyFlow = null;
		$branchScopeResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $stmt->stmts, $scope, $storage, $nodeCallback, $context);
		$dependencies[] = $branchScopeResult->getDependencies();
		$branchScope = $branchScopeResult->getScope();
		$finalScope = $branchScopeResult->isAlwaysTerminating() ? null : $branchScope;
		// what the template argument observation collected in every block,
		// including the ones that end by leaving the try-catch
		$blockScopes = [$branchScope];

		$exitPoints = [];
		$finallyExitPoints = [];
		$alwaysTerminating = $branchScopeResult->isAlwaysTerminating();
		$hasYield = $branchScopeResult->hasYield();

		if ($stmt->finally !== null) {
			$finallyScope = $branchScope;
		} else {
			$finallyScope = null;
		}
		foreach ($branchScopeResult->getExitPoints() as $exitPoint) {
			$finallyExitPoints[] = $exitPoint->toPublic();
			if ($exitPoint->getStatement() instanceof Node\Stmt\Expression && $exitPoint->getStatement()->expr instanceof Expr\Throw_) {
				continue;
			}
			if ($finallyScope !== null) {
				$finallyScope = $finallyScope->mergeWith($exitPoint->getScope());
			}
			$exitPoints[] = $exitPoint;
		}

		$throwPoints = $branchScopeResult->getThrowPoints();
		$impurePoints = $branchScopeResult->getImpurePoints();
		$throwPointsForLater = [];
		$pastCatchTypes = new NeverType();

		foreach ($stmt->catches as $catchNode) {
			$nodeScopeResolver->callNodeCallback($nodeCallback, $catchNode, $scope, $storage);
			$caughtClassNames = [];
			foreach ($catchNode->types as $catchNodeType) {
				$caughtClassNames[] = $scope->resolveName($catchNodeType);
			}
			$dependencies[] = Dependencies::create($scope->getFile(), classNames: $caughtClassNames);

			$catchTypeNodes = [];
			$originalCatchTypes = [];
			$catchTypes = [];
			foreach ($catchNode->types as $catchNodeType) {
				$catchTypeNodes[] = $catchNodeType;
				$catchType = new ObjectType($catchNodeType->toString());
				$originalCatchTypes[] = $catchType;
				$catchTypes[] = TypeCombinator::remove($catchType, $pastCatchTypes);
			}

			$originalCatchType = TypeCombinator::union(...$originalCatchTypes);
			$catchType = TypeCombinator::union(...$catchTypes);
			$pastCatchTypes = TypeCombinator::union($pastCatchTypes, $originalCatchType);

			$matchingThrowPoints = [];
			$matchingCatchTypes = array_fill_keys(array_keys($originalCatchTypes), false);

			// throwable matches all
			foreach ($originalCatchTypes as $catchTypeIndex => $catchTypeItem) {
				if (!$catchTypeItem->isSuperTypeOf(new ObjectType(Throwable::class))->yes()) {
					continue;
				}

				foreach ($throwPoints as $throwPointIndex => $throwPoint) {
					$matchingThrowPoints[$throwPointIndex] = $throwPoint;
					$matchingCatchTypes[$catchTypeIndex] = true;
				}
			}

			// explicit only
			$onlyExplicitIsThrow = true;
			if (count($matchingThrowPoints) === 0) {
				foreach ($throwPoints as $throwPointIndex => $throwPoint) {
					if ($throwPoint->getType() instanceof NeverType) {
						continue;
					}
					foreach ($catchTypes as $catchTypeIndex => $catchTypeItem) {
						if ($catchTypeItem->isSuperTypeOf($throwPoint->getType())->no()) {
							continue;
						}

						$matchingCatchTypes[$catchTypeIndex] = true;
						if (!$throwPoint->isExplicit()) {
							continue;
						}
						$throwNode = $throwPoint->getNode();
						if (
							!$throwNode instanceof Expr\Throw_
							&& !($throwNode instanceof Node\Stmt\Expression && $throwNode->expr instanceof Expr\Throw_)
						) {
							$onlyExplicitIsThrow = false;
						}

						$matchingThrowPoints[$throwPointIndex] = $throwPoint;
					}
				}
			}

			// implicit only
			// Broad catches also cover undocumented exceptions when a documented throw matches.
			if (
				count($matchingThrowPoints) === 0
				|| $onlyExplicitIsThrow
				|| $originalCatchType->isSuperTypeOf(new ObjectType(Exception::class))->yes() // phpcs:ignore SlevomatCodingStandard.Exceptions.ReferenceThrowableOnly.ReferencedGeneralException
				|| $originalCatchType->isSuperTypeOf(new ObjectType(Error::class))->yes()
			) {
				foreach ($throwPoints as $throwPointIndex => $throwPoint) {
					if ($throwPoint->isExplicit() || $throwPoint->getType() instanceof NeverType) {
						continue;
					}

					foreach ($catchTypes as $catchTypeItem) {
						if ($catchTypeItem->isSuperTypeOf($throwPoint->getType())->no()) {
							continue;
						}

						$matchingThrowPoints[$throwPointIndex] = $throwPoint;
					}
				}
			}

			// include previously removed throw points
			if (count($matchingThrowPoints) === 0) {
				if ($originalCatchType->isSuperTypeOf(new ObjectType(Throwable::class))->yes()) {
					foreach ($branchScopeResult->getThrowPoints() as $originalThrowPoint) {
						if (!$originalThrowPoint->canContainAnyThrowable()) {
							continue;
						}

						$matchingThrowPoints[] = $originalThrowPoint;
						$matchingCatchTypes = array_fill_keys(array_keys($originalCatchTypes), true);
					}
				}
			}

			// emit error
			foreach ($matchingCatchTypes as $catchTypeIndex => $matched) {
				$nodeScopeResolver->callNodeCallback($nodeCallback, new CatchTypeNode($catchNode, $catchTypeNodes[$catchTypeIndex], $catchTypes[$catchTypeIndex], $originalCatchTypes[$catchTypeIndex], $matched), $scope, $storage);
				if ($matched) {
					continue;
				}
				$nodeScopeResolver->callNodeCallback($nodeCallback, new CatchWithUnthrownExceptionNode($catchNode, $catchTypes[$catchTypeIndex], $originalCatchTypes[$catchTypeIndex]), $scope, $storage);
			}

			if (count($matchingThrowPoints) === 0) {
				// the catch block is not reachable, but rules still need to see its statements;
				// it is entered from where the try block can throw anything; its usages count
				// for template arguments and variables, its scope does not flow anywhere
				$deadCatchScope = null;
				foreach ($branchScopeResult->getThrowPoints() as $throwPoint) {
					$throwPointScope = $throwPoint->getScope()->withFunctionCallStackOf($scope);
					$deadCatchScope = $deadCatchScope === null ? $throwPointScope : $deadCatchScope->mergeWith($throwPointScope);
				}
				$deadCatchScope = ($deadCatchScope ?? $scope->mergeWith($branchScope))->enterCatchType($catchType instanceof NeverType ? $originalCatchType : $catchType, $catchNode->var !== null && is_string($catchNode->var->name) ? $catchNode->var->name : null);
				$deadCatchResult = $nodeScopeResolver->processStmtNodesInternal($catchNode, $catchNode->stmts, $deadCatchScope, $storage, $nodeCallback, $context);
				$dependencies[] = $deadCatchResult->getDependencies();
				$blockScopes[] = $deadCatchResult->getScope();
				$catchFlows[] = [null, VariableFlow::sequence($catchNode->var !== null ? VariableFlowBuilder::targetWrite($catchNode->var, VariableWrite::KIND_CATCH, $deadCatchResult->getScope(), $storage) : null, $deadCatchResult->getVariableFlow())];
				continue;
			}

			// recompute throw points
			$newThrowPoints = [];
			foreach ($throwPoints as $throwPoint) {
				$newThrowPoint = $throwPoint->subtractCatchType($originalCatchType);

				if ($newThrowPoint->getType() instanceof NeverType) {
					if (!$throwPoint->canContainAnyThrowable() || $originalCatchType->isSuperTypeOf(new ObjectType(Throwable::class))->yes()) {
						continue;
					}
					// Keep the fallback Throwable path for enclosing try blocks without
					// introducing any other exception types after the documented ones were caught.
					$newThrowPoint = InternalThrowPoint::createImplicit($throwPoint->getScope(), $throwPoint->getNode(), $newThrowPoint->getType());
				}

				$newThrowPoints[] = $newThrowPoint;
			}
			$throwPoints = $newThrowPoints;

			$catchScope = null;
			foreach ($matchingThrowPoints as $matchingThrowPoint) {
				$throwPointScope = $matchingThrowPoint->getScope()->withFunctionCallStackOf($scope);
				if ($catchScope === null) {
					$catchScope = $throwPointScope;
				} else {
					$catchScope = $catchScope->mergeWith($throwPointScope);
				}
			}

			$variableName = null;
			if ($catchNode->var !== null) {
				if (!is_string($catchNode->var->name)) {
					throw new ShouldNotHappenException();
				}

				$variableName = $catchNode->var->name;
				$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($catchNode->var, new TypeExpr($catchType)), $scope, $storage);
			}

			$catchScopeResult = $nodeScopeResolver->processStmtNodesInternal($catchNode, $catchNode->stmts, $catchScope->enterCatchType($catchType, $variableName), $storage, $nodeCallback, $context);
			$dependencies[] = $catchScopeResult->getDependencies();
			$catchScopeForFinally = $catchScopeResult->getScope();
			$blockScopes[] = $catchScopeForFinally;
			$catchFlows[] = [$originalCatchType, VariableFlow::sequence($catchNode->var !== null ? VariableFlowBuilder::targetWrite($catchNode->var, VariableWrite::KIND_CATCH, $catchScopeForFinally, $storage) : null, $catchScopeResult->getVariableFlow())];

			$finalScope = $catchScopeResult->isAlwaysTerminating() ? $finalScope : $catchScopeResult->getScope()->mergeWith($finalScope);
			$alwaysTerminating = $alwaysTerminating && $catchScopeResult->isAlwaysTerminating();
			$hasYield = $hasYield || $catchScopeResult->hasYield();
			$catchThrowPoints = $catchScopeResult->getThrowPoints();
			$impurePoints = array_merge($impurePoints, $catchScopeResult->getImpurePoints());
			$throwPointsForLater = array_merge($throwPointsForLater, $catchThrowPoints);

			if ($finallyScope !== null) {
				$finallyScope = $finallyScope->mergeWith($catchScopeForFinally);
			}
			foreach ($catchScopeResult->getExitPoints() as $exitPoint) {
				$finallyExitPoints[] = $exitPoint->toPublic();
				if ($exitPoint->getStatement() instanceof Node\Stmt\Expression && $exitPoint->getStatement()->expr instanceof Expr\Throw_) {
					continue;
				}
				if ($finallyScope !== null) {
					$finallyScope = $finallyScope->mergeWith($exitPoint->getScope());
				}
				$exitPoints[] = $exitPoint;
			}

			foreach ($catchThrowPoints as $catchThrowPoint) {
				if ($finallyScope === null) {
					continue;
				}
				$finallyScope = $finallyScope->mergeWith($catchThrowPoint->getScope()->withFunctionCallStackOf($scope));
			}
		}

		if ($finalScope === null) {
			$finalScope = $scope;
		}

		foreach ($throwPoints as $throwPoint) {
			if ($finallyScope === null) {
				continue;
			}
			$finallyScope = $finallyScope->mergeWith($throwPoint->getScope()->withFunctionCallStackOf($scope));
		}

		if ($finallyScope !== null) {
			$normalCompletionTerminates = $alwaysTerminating;
			$originalFinallyScope = $finallyScope;
			$finallyResult = $nodeScopeResolver->processStmtNodesInternal($stmt->finally, $stmt->finally->stmts, $finallyScope, $storage, $nodeCallback, $context);
			$dependencies[] = $finallyResult->getDependencies();
			$finallyFlow = $finallyResult->getVariableFlow();
			$alwaysTerminating = $alwaysTerminating || $finallyResult->isAlwaysTerminating();
			$hasYield = $hasYield || $finallyResult->hasYield();
			$throwPointsForLater = array_merge($throwPointsForLater, $finallyResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $finallyResult->getImpurePoints());
			$finallyScope = $finallyResult->getScope();
			$blockScopes[] = $finallyScope;
			if (!$finallyResult->isAlwaysTerminating()) {
				$normalCompletionResult = null;
				if (!$normalCompletionTerminates && !$finalScope->equals($originalFinallyScope)) {
					// the finally block walked above starts from every way into
					// it; the statement after the try-catch is reached only
					// through the normal completion, so it continues from the
					// finally block walked from that state alone
					$normalCompletionResult = $nodeScopeResolver->processStmtNodesInternal($stmt->finally, $stmt->finally->stmts, $finalScope, $storage->duplicate(), new NoopNodeCallback(), $context->withoutTemplateArgumentResolution());
				}
				$finalScope = $normalCompletionResult !== null && !$normalCompletionResult->isAlwaysTerminating()
					? $normalCompletionResult->getScope()
					: $finalScope->processFinallyScope($finallyScope, $originalFinallyScope);

				// the finally block runs after the exit point, so its changes are
				// part of the state the exit point leaves the try-catch with
				$exitPointsAfterFinally = [];
				foreach ($exitPoints as $exitPoint) {
					$exitStatement = $exitPoint->getStatement();
					$exitPointScope = $exitPoint->getScope()->processFinallyScope($finallyScope, $originalFinallyScope);
					$exitPointsAfterFinally[] = new InternalStatementExitPoint($exitStatement, $exitPointScope);

					if (!$exitStatement instanceof Node\Stmt\Return_ || $exitStatement->expr === null) {
						continue;
					}

					$nodeScopeResolver->callNodeCallback(
						$nodeCallback,
						new ReturnAfterFinallyNode($exitStatement),
						$exitPointScope,
						$storage,
					);
				}
				$exitPoints = $exitPointsAfterFinally;
			}
			if (count($finallyResult->getExitPoints()) > 0 && $finallyResult->isAlwaysTerminating()) {
				$nodeScopeResolver->callNodeCallback($nodeCallback, new FinallyExitPointsNode(
					$finallyResult->toPublic()->getExitPoints(),
					$finallyExitPoints,
				), $scope, $storage);
			}
			$exitPoints = array_merge($exitPoints, $finallyResult->getExitPoints());
		}

		foreach ($blockScopes as $blockScope) {
			$finalScope = $finalScope->addTemplateArgumentConstraints($blockScope->getTemplateArgumentConstraints());
		}

		return new InternalStatementResult($finalScope, hasYield: $hasYield, isAlwaysTerminating: $alwaysTerminating, exitPoints: $exitPoints, throwPoints: array_merge($throwPoints, $throwPointsForLater), impurePoints: $impurePoints, variableFlow: VariableFlow::tryCatch($branchScopeResult->getVariableFlow(), $catchFlows, $finallyFlow), dependencies: Dependencies::merge(...$dependencies));
	}

}
