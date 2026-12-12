<?php declare(strict_types = 1);

namespace PHPStan\Rules\Comparison;

use PHPStan\Analyser\RicherScopeGetTypeHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;

/**
 * Without bleeding edge, this rule reports what it reported in 2.4.0.
 *
 * @extends RuleTestCase<CompositeRule>
 */
class StrictComparisonOfDifferentTypesRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		// @phpstan-ignore argument.type
		return new CompositeRule([
			new StrictComparisonOfDifferentTypesRule(
				self::getContainer()->getByType(RicherScopeGetTypeHelper::class),
				self::getContainer()->getByType(ConstantConditionInTraitHelper::class),
				true,
				false,
				true,
			),
			new ConstantConditionInTraitRule(),
		]);
	}

	public function testBug16018(): void
	{
		$tipText = 'Because the type is coming from a PHPDoc, you can turn off this check by setting <fg=cyan>treatPhpDocTypesAsCertain: false</> in your <fg=cyan>%configurationFile%</>.';
		$this->analyse([__DIR__ . '/data/bug-16018.php'], [
			[
				'Strict comparison using === between string and false will always evaluate to false.',
				9,
				$tipText,
			],
			[
				'Strict comparison using === between int and false will always evaluate to false.',
				20,
				$tipText,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
