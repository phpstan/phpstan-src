<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PHPStan\Node\BooleanAndNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * Asks the type of the left operand in the scope of the node and in the scope
 * where the right operand is true.
 *
 * @implements Rule<BooleanAndNode>
 */
class ScopeDependentExpressionTypeRule implements Rule
{

	public function getNodeType(): string
	{
		return BooleanAndNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$original = $node->getOriginalNode();
		$filteredScope = $scope->filterByTruthyValue($original->right);

		return [
			RuleErrorBuilder::message(sprintf(
				'%s / %s',
				$scope->getType($original->left)->describe(VerbosityLevel::precise()),
				$filteredScope->getType($original->left)->describe(VerbosityLevel::precise()),
			))
				->identifier('tests.scopeDependentExpressionType')
				->build(),
		];
	}

}
