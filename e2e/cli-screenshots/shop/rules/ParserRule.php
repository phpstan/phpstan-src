<?php declare(strict_types = 1);

namespace Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

final class ParserRule implements Rule
{

	public function __construct(private \PHPStan\Parser\Parser $parser)
	{
	}

	public function getNodeType(): string
	{
		return Node\Stmt\Class_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		return [];
	}

}
