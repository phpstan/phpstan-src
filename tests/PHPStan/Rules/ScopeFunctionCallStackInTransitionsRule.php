<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\ShouldNotHappenException;
use function count;
use function implode;
use function sprintf;

/** @implements Rule<Node\Expr> */
class ScopeFunctionCallStackInTransitionsRule implements Rule
{

	public function getNodeType(): string
	{
		return Node\Expr::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$node instanceof MethodCall && !$node instanceof PropertyFetch) {
			return [];
		}
		if (!$node->name instanceof Node\Identifier) {
			throw new ShouldNotHappenException();
		}

		$stack = [];
		foreach ($scope->getFunctionCallStackWithParameters() as [$reflection, $parameter]) {
			if ($parameter === null) {
				throw new ShouldNotHappenException();
			}
			if ($reflection instanceof FunctionReflection) {
				$stack[] = sprintf('%s ($%s)', $reflection->getName(), $parameter->getName());
				continue;
			}

			$stack[] = sprintf('%s::%s ($%s)', $reflection->getDeclaringClass()->getDisplayName(), $reflection->getName(), $parameter->getName());
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'%s: %s',
				$node->name->name,
				count($stack) === 0 ? 'empty' : implode(', ', $stack),
			))->identifier('dummy')->build(),
		];
	}

}
