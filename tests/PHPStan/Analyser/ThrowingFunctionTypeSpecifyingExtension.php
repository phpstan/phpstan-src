<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\FunctionTypeSpecifyingExtension;

final class ThrowingFunctionTypeSpecifyingExtension implements FunctionTypeSpecifyingExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection, FuncCall $node, TypeSpecifierContext $context): bool
	{
		return $functionReflection->getName() === 'similar_text';
	}

	public function specifyTypes(FunctionReflection $functionReflection, FuncCall $node, Scope&DependencyTracker $scope, TypeSpecifierContext $context): SpecifiedTypes
	{
		throw ThrowingExtensionTest::createException($functionReflection->getName(), $node, $scope);
	}

}
