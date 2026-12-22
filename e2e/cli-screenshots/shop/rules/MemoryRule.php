<?php declare(strict_types = 1);

namespace Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

final class MemoryRule implements Rule
{

	public function getNodeType(): string
	{
		return Node\Stmt\Class_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$hog = [];
		for ($i = 0; $i < 400; $i++) {
			$hog[] = str_repeat('x', 10 * 1024 * 1024) . $i;
		}
		return [];
	}

}
