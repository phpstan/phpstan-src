<?php declare(strict_types = 1);

namespace FixManyFilesE2E;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Renames step1() to step2() and step2() to step3(), so every file changed in the first round is changed in the second one too.
 *
 * @implements Rule<FuncCall>
 */
final class StepRule implements Rule
{

	public function getNodeType(): string
	{
		return FuncCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$node->name instanceof Node\Name || preg_match('~^step([1-2])$~', $node->name->toString(), $matches) !== 1) {
			return [];
		}

		$next = 'step' . ((int) $matches[1] + 1);

		return [
			RuleErrorBuilder::message(sprintf('Call %s() instead.', $next))
				->identifier('fixManyFilesE2E.step')
				->fixNode($node, static function (FuncCall $node) use ($next): FuncCall {
					$node->name = new Node\Name($next);
					return $node;
				})
				->build(),
		];
	}

}
