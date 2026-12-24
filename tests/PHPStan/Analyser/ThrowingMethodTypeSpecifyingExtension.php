<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\MethodTypeSpecifyingExtension;

final class ThrowingMethodTypeSpecifyingExtension implements MethodTypeSpecifyingExtension
{

	public function getClass(): string
	{
		return ThrowingExtensionTarget::class;
	}

	public function isMethodSupported(MethodReflection $methodReflection, MethodCall $node, TypeSpecifierContext $context): bool
	{
		return $methodReflection->getName() === 'narrow';
	}

	public function specifyTypes(MethodReflection $methodReflection, MethodCall $node, Scope&DependencyTracker $scope, TypeSpecifierContext $context): SpecifiedTypes
	{
		throw ThrowingExtensionTest::createException($methodReflection->getName(), $node, $scope);
	}

}
