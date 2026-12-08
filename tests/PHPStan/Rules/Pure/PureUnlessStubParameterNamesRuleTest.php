<?php declare(strict_types = 1);

namespace PHPStan\Rules\Pure;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<PureFunctionRule>
 */
class PureUnlessStubParameterNamesRuleTest extends RuleTestCase
{

	public function getRule(): Rule
	{
		return new PureFunctionRule(new FunctionPurityCheck($this->createReflectionProvider()));
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-stub-parameter-names.php'], [
			[
				'Impure call to function PureUnlessStubParameterNames\apply() in pure function PureUnlessStubParameterNames\impureCalls().',
				46,
			],
			[
				'Impure echo in pure function PureUnlessStubParameterNames\impureCalls().',
				46,
			],
			[
				'Impure call to method PureUnlessStubParameterNames\Mapper::map() in pure function PureUnlessStubParameterNames\impureCalls().',
				47,
			],
			[
				'Impure call to function PureUnlessStubParameterNames\replace() in pure function PureUnlessStubParameterNames\impureCalls().',
				49,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/pure-unless-stub-parameter-names.neon',
		];
	}

}
