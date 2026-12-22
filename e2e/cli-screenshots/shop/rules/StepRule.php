<?php declare(strict_types = 1);

namespace Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

final class StepRule implements Rule
{

	public function getNodeType(): string
	{
		return FuncCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$node->name instanceof Node\Name || preg_match('~^step([1-3])$~', $node->name->toString(), $matches) !== 1) {
			return [];
		}

		$next = 'step' . ((int) $matches[1] + 1);

		return [
			RuleErrorBuilder::message(sprintf('Call %s() instead.', $next))
				->identifier('fixE2E.step')
				->fixNode($node, static function (FuncCall $node) use ($next): FuncCall {
					$node->name = new Node\Name($next);
					return $node;
				})
				->build(),
		];
	}

}
