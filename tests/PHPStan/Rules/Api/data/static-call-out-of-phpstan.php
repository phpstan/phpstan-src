<?php declare(strict_types = 1);

namespace App\StaticCall;

use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Command\CommandHelper;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\ObjectType;

class Foo
{

	public function doFoo(): void
	{
		CommandHelper::begin();
	}

	public function doBar(FunctionReflection $f): void
	{
		ParametersAcceptorSelector::selectFromArgs($f->getVariants()); // @api above class
		ScopeContext::create(__DIR__ . '/test.php'); // @api above method
	}

}

class Bar extends InClassNode
{

	public function __construct()
	{
		parent::__construct(); // not reported - extending the class is what gets checked
	}

}

class Baz extends ObjectType
{

	public function __construct()
	{
		parent::__construct();
	}

}

abstract class Lorem extends VariableFlow
{

}

function doFoo(): void
{
	Lorem::sequence();
}
