<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<ScopeFunctionCallStackInTransitionsRule>
 */
class ScopeFunctionCallStackInTransitionsRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ScopeFunctionCallStackInTransitionsRule();
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/scope-function-call-stack-transitions.php'], [
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				30,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				31,
			],
			[
				'p: ScopeFunctionCallStackTransitions\foo ($cb)',
				32,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				33,
			],
			[
				'x: ScopeFunctionCallStackTransitions\foo ($cb)',
				33,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				34,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				35,
			],
			[
				'p: ScopeFunctionCallStackTransitions\foo ($cb)',
				35,
			],
			[
				'p: ScopeFunctionCallStackTransitions\foo ($cb)',
				36,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb), trim ($string), ScopeFunctionCallStackTransitions\bar ($cb)',
				37,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				43,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				46,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				50,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				56,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				64,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				68,
			],
			[
				'm: ScopeFunctionCallStackTransitions\foo ($cb)',
				70,
			],
			[
				'm: trim ($string), ScopeFunctionCallStackTransitions\foo ($cb)',
				73,
			],
			[
				'm: empty',
				79,
			],
			[
				'm: empty',
				80,
			],
			[
				'p: empty',
				81,
			],
			[
				'm: empty',
				82,
			],
			[
				'm: empty',
				83,
			],
			[
				'p: empty',
				83,
			],
		]);
	}

}
