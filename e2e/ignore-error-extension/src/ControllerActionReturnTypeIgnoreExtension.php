<?php

declare(strict_types=1);

namespace App;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Node\MethodReturnStatementsNode;

// This extension will ignore "missingType.iterableValue" errors for public Action methods inside Controller classes.
final class ControllerActionReturnTypeIgnoreExtension implements IgnoreErrorExtension
{
	public function shouldIgnore(Error $error, Node $node, Scope $scope) : bool
	{
		if ($error->getIdentifier() !== 'missingType.iterableValue') {
			return false;
		}

		// Methods with a body report missing return types on MethodReturnStatementsNode,
		// abstract methods and methods in interfaces on InClassMethodNode.
		// @phpstan-ignore phpstanApi.instanceofAssumption, phpstanApi.instanceofAssumption
		if (! $node instanceof InClassMethodNode && ! $node instanceof MethodReturnStatementsNode) {
			return false;
		}

		if (! str_ends_with($node->getClassReflection()->getName(), 'Controller')) {
			return false;
		}

		if (! str_ends_with($node->getMethodReflection()->getName(), 'Action')) {
			return false;
		}

		if (! $node->getMethodReflection()->isPublic()) {
			return false;
		}

		return true;
	}
}
