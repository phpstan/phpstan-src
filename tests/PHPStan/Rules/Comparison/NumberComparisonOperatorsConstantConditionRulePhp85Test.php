<?php declare(strict_types = 1);

namespace PHPStan\Rules\Comparison;

use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_merge;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class NumberComparisonOperatorsConstantConditionRulePhp85Test extends RuleTestCase
{

	protected function getRule(): Rule
	{
		// @phpstan-ignore argument.type
		return new CompositeRule([
			new NumberComparisonOperatorsConstantConditionRule(
				self::getContainer()->getByType(ConstantConditionInTraitHelper::class),
				true,
				true,
			),
			new ConstantConditionInTraitRule(),
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15905(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15905-php85.php'], [
			[
				'Comparison operation "<=" between Bug15905Php85\\Suit::Hearts and Bug15905Php85\\Suit::Hearts is always true.',
				15,
			],
			[
				'Comparison operation ">=" between Bug15905Php85\\Suit::Hearts and Bug15905Php85\\Suit::Hearts is always true.',
				16,
			],
			[
				'Comparison operation "<=" between Bug15905Php85\\Suit::Hearts and true is always true.',
				17,
			],
			[
				'Comparison operation "<=" between Bug15905Php85\\Suit::Hearts and Bug15905Php85\\Suit::Hearts is always true.',
				19,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_merge(
			parent::getAdditionalConfigFiles(),
			[
				__DIR__ . '/data/bug-15905-php85.neon',
			],
		);
	}

}
