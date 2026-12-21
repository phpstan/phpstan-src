<?php declare(strict_types = 1);

namespace PHPStan\Node\Expr;

use Override;
use PhpParser\Node\Expr;
use PHPStan\Node\VirtualNode;
use PHPStan\Turbo\ReferencedByTurboExtension;

/**
 * Tracked while the variable is the one a closure created in this scope binds
 * by reference, where the closure's invocations are not analysed: a call of
 * the closure widens only such a variable (see ClosureHandler). It hides the
 * variable from invalidation, so an assignment keeps it; unset() drops it.
 */
#[ReferencedByTurboExtension(key: 'closureByRefUseExpr')]
final class ClosureByRefUseExpr extends Expr implements VirtualNode
{

	public function __construct(private string $variableName)
	{
		parent::__construct([]);
	}

	public function getVariableName(): string
	{
		return $this->variableName;
	}

	#[Override]
	public function getType(): string
	{
		return 'PHPStan_Node_ClosureByRefUseExpr';
	}

	/**
	 * @return string[]
	 */
	#[Override]
	public function getSubNodeNames(): array
	{
		return [];
	}

}
