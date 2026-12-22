<?php declare(strict_types = 1);

namespace Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

final class ThrowingRule implements Rule
{

	public function getNodeType(): string
	{
		return Node\Stmt\Class_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		throw new \LogicException('Undefined array key "name"');
		return [];
	}

}
