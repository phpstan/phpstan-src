<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<Rule<InArrowFunctionNode>>
 */
class ArrowFunctionGeneratorTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new /** @implements Rule<InArrowFunctionNode> */ class implements Rule {

			public function getNodeType(): string
			{
				return InArrowFunctionNode::class;
			}

			public function processNode(Node $node, Scope $scope): array
			{
				return [
					RuleErrorBuilder::message($node->isGenerator() ? 'generator' : 'not a generator')->identifier('test.generator')->build(),
				];
			}

		};
	}

	public function testGeneratorDetection(): void
	{
		$this->analyse([__DIR__ . '/data/arrow-function-generators.php'], [
			['not a generator', 12],
			['generator', 13],
			['generator', 14],
			['not a generator', 14],
			['not a generator', 15],
			['not a generator', 18],
			['generator', 23],
			['generator', 24],
			['generator', 25],
			['generator', 26],
			['generator', 27],
			['generator', 28],
		]);
	}

}
