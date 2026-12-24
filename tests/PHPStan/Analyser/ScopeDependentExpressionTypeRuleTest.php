<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ScopeDependentExpressionTypeRule>
 */
class ScopeDependentExpressionTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ScopeDependentExpressionTypeRule();
	}

	public function testExtensionIsAskedAgainOnAnotherScope(): void
	{
		$this->analyse([__DIR__ . '/data/scope-dependent-expression-type.php'], [
			[
				"string / 'flagged'",
				17,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/scope-dependent-expression-type.neon',
		];
	}

}
