<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use Override;
use PHPStan\Rules\FunctionReturnTypeCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ReturnTypeRule>
 */
class ReturnTypeRuleNoBleedingEdgeTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ReturnTypeRule(new FunctionReturnTypeCheck(
			new RuleLevelHelper(
				self::createReflectionProvider(),
				checkNullables: true,
				checkThisOnly: false,
				checkUnionTypes: true,
				checkExplicitMixed: false,
				checkImplicitMixed: false,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
		));
	}

	#[Override]
	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

	public function testBug15908(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15908.php'], [
			[
				'Function Bug15908\\differentValueType() should return Bug15908\\Box<array{a: int, t: int}> but returns Bug15908\\Box<array{t: string, a: int}>.',
				28,
			],
		]);
	}

}
