<?php declare(strict_types = 1);

namespace Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

final class LarastanRule implements Rule
{

	public function getNodeType(): string
	{
		return Node\Stmt\Class_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		require_once __DIR__ . '/../vendor/larastan/larastan/src/boot.php';
		return [];
	}

}
