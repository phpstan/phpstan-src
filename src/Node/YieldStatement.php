<?php declare(strict_types = 1);

namespace PHPStan\Node;

use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PHPStan\Analyser\Scope;
use PHPStan\Turbo\ReferencedByTurboExtension;

/**
 * A yield in the body of a function or a method, with the scope it is in.
 *
 * @api
 */
#[ReferencedByTurboExtension(key: 'yieldStatement')]
final class YieldStatement
{

	public function __construct(private Scope $scope, private Yield_|YieldFrom $yieldNode)
	{
	}

	public function getScope(): Scope
	{
		return $this->scope;
	}

	public function getYieldNode(): Yield_|YieldFrom
	{
		return $this->yieldNode;
	}

}
