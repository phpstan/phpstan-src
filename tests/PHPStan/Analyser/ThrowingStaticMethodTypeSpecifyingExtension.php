<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\StaticMethodTypeSpecifyingExtension;

final class ThrowingStaticMethodTypeSpecifyingExtension implements StaticMethodTypeSpecifyingExtension
{

	public function getClass(): string
	{
		return ThrowingExtensionTarget::class;
	}

	public function isStaticMethodSupported(MethodReflection $staticMethodReflection, StaticCall $node, TypeSpecifierContext $context): bool
	{
		return $staticMethodReflection->getName() === 'narrowStatic';
	}

	public function specifyTypes(MethodReflection $staticMethodReflection, StaticCall $node, Scope&DependencyTracker $scope, TypeSpecifierContext $context): SpecifiedTypes
	{
		throw ThrowingExtensionTest::createException($staticMethodReflection->getName(), $node, $scope);
	}

}
