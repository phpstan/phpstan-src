<?php declare(strict_types = 1);

namespace PHPStan\Testing;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;

/**
 * @extends RuleTestCase<Rule<String_>>
 */
final class RuleTestCaseRulePerCallTest extends RuleTestCase
{

	private string $prefix = 'first';

	protected function getRule(): Rule
	{
		$prefix = $this->prefix;

		return new /** @implements Rule<String_> */class ($prefix) implements Rule {

			public function __construct(private string $prefix)
			{
			}

			public function getNodeType(): string
			{
				return String_::class;
			}

			/**
			 * @param String_ $node
			 */
			public function processNode(Node $node, Scope $scope): array
			{
				return [
					RuleErrorBuilder::message(sprintf('%s: %s', $this->prefix, $node->value))->identifier('test.rulePerCall')->build(),
				];
			}

		};
	}

	public function testEachCallUsesTheRuleFromGetRule(): void
	{
		$this->analyse([__DIR__ . '/data/rule-test-case-rule-per-call.php'], [
			[
				'first: foo',
				5,
			],
		]);

		$this->prefix = 'second';
		$this->analyse([__DIR__ . '/data/rule-test-case-rule-per-call.php'], [
			[
				'second: foo',
				5,
			],
		]);
	}

}
