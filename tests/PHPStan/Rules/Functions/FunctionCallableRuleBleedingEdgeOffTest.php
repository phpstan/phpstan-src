<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<FunctionCallableRule>
 */
class FunctionCallableRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();

		return new FunctionCallableRule(
			$reflectionProvider,
			new RuleLevelHelper(
				$reflectionProvider,
				checkNullables: true,
				checkThisOnly: false,
				checkUnionTypes: true,
				checkExplicitMixed: false,
				checkImplicitMixed: false,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
			self::getContainer()->getByType(FunctionCallParametersCheck::class),
			checkFunctionNameCase: true,
			reportMaybes: true,
			checkUnionReceiverMembers: false,
		);
	}

	#[RequiresPhp('>= 8.6.0')]
	public function testUnionOfCallablesPartialApplication(): void
	{
		$this->analyse([__DIR__ . '/data/union-of-callables-partial-application.php'], [
			[
				'Parameter #1 of closure expects UnionOfCallablesPartialApplication\\A, UnionOfCallablesPartialApplication\\B given.',
				23,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
