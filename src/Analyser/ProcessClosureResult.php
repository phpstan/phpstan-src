<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Dependency\Dependencies;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use function is_string;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ProcessClosureResult.cpp')]
final class ProcessClosureResult
{

	/**
	 * @param InternalThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param list<array{Return_, Scope}> $gatheredReturnStatements
	 * @param list<array{Yield_|YieldFrom, Scope}> $gatheredYieldStatements
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param ImpurePoint[] $closureTypeImpurePoints already merged in getClosureType() order (property-assign impure points first, then statement result impure points)
	 * @param ClosureUse[] $byRefUses
	 * @param MutatingScope|null $byRefClosureExitScope the closure's own scope after one walk of its body entered at $byRefClosureResultScope
	 */
	public function __construct(
		private MutatingScope $scope,
		private array $throwPoints,
		private array $impurePoints,
		private array $invalidateExpressions,
		private array $gatheredReturnStatements,
		private array $gatheredYieldStatements,
		private array $executionEnds,
		private array $closureTypeImpurePoints,
		private ?MutatingScope $byRefClosureResultScope = null,
		private array $byRefUses = [],
		private ?Dependencies $dependencies = null,
		private ?MutatingScope $byRefClosureExitScope = null,
	)
	{
	}

	/**
	 * What the parameters and the body of the closure depend on.
	 */
	public function getDependencies(): ?Dependencies
	{
		return $this->dependencies;
	}

	public function getScope(): MutatingScope
	{
		return $this->scope;
	}

	public function applyByRefUseScope(MutatingScope $scope): MutatingScope
	{
		if ($this->byRefClosureResultScope === null) {
			return $scope;
		}

		return $scope->processClosureScope($this->byRefClosureResultScope, null, $this->byRefUses);
	}

	/**
	 * The by-ref variables as an invocation of the closure leaves them, from
	 * any state the closure keeps them in.
	 *
	 * @return array<string, Type>
	 */
	public function getByRefUseExitTypes(): array
	{
		if ($this->byRefClosureExitScope === null) {
			return [];
		}

		$types = [];
		foreach ($this->byRefUses as $use) {
			if (!is_string($use->var->name)) {
				continue;
			}
			$name = $use->var->name;
			$types[$name] = $this->byRefClosureExitScope->hasVariableType($name)->yes() ? $this->byRefClosureExitScope->getVariableType($name) : new NullType();
		}

		return $types;
	}

	/**
	 * @return InternalThrowPoint[]
	 */
	public function getThrowPoints(): array
	{
		return $this->throwPoints;
	}

	/**
	 * @return ImpurePoint[]
	 */
	public function getImpurePoints(): array
	{
		return $this->impurePoints;
	}

	/**
	 * @return InvalidateExprNode[]
	 */
	public function getInvalidateExpressions(): array
	{
		return $this->invalidateExpressions;
	}

	/**
	 * @return list<array{Return_, Scope}>
	 */
	public function getGatheredReturnStatements(): array
	{
		return $this->gatheredReturnStatements;
	}

	/**
	 * @return list<array{Yield_|YieldFrom, Scope}>
	 */
	public function getGatheredYieldStatements(): array
	{
		return $this->gatheredYieldStatements;
	}

	/**
	 * @return list<ExecutionEndNode>
	 */
	public function getExecutionEnds(): array
	{
		return $this->executionEnds;
	}

	/**
	 * The closure body's impure points already merged in getClosureType() order
	 * (property-assign impure points first, then statement result impure points),
	 * ready to feed ClosureTypeResolver::buildClosureTypeForClosure().
	 *
	 * @return ImpurePoint[]
	 */
	public function getClosureTypeImpurePoints(): array
	{
		return $this->closureTypeImpurePoints;
	}

}
