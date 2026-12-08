<?php declare(strict_types = 1);

namespace PHPStan\Rules\Operators;

use PHPStan\Rules\Rule as TRule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<PipeOperatorRule>
 */
class PipeOperatorRuleTest extends RuleTestCase
{

	protected function getRule(): TRule
	{
		return new PipeOperatorRule(
			new RuleLevelHelper(
				self::createReflectionProvider(),
				checkNullables: true,
				checkThisOnly: false,
				checkUnionTypes: true,
				checkExplicitMixed: true,
				checkImplicitMixed: true,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
		);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/pipe-operator.php'], [
			[
				'Parameter #1 of callable on the right side of pipe operator is passed by reference.',
				14,
			],
			[
				'Parameter #1 $s of callable on the right side of pipe operator is passed by reference.',
				16,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testBug14150(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14150-pipe.php'], [
			[
				'Parameter #1 $s of callable on the right side of pipe operator is passed by reference.',
				17,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testPartialFunctionApplication(): void
	{
		$errors = [];
		if (PHP_VERSION_ID < 80600) {
			$errors = [
				[
					'Partial function application is supported only on PHP 8.6 and later.',
					7,
				],
				[
					'Partial function application is supported only on PHP 8.6 and later.',
					8,
				],
			];
		}

		$this->analyse([__DIR__ . '/data/pipe-operator-partial-function-application.php'], $errors);
	}

}
