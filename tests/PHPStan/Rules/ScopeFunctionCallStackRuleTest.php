<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<ScopeFunctionCallStackRule>
 */
class ScopeFunctionCallStackRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ScopeFunctionCallStackRule();
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/scope-function-call-stack.php'], [
			[
				"var_dump\nprint_r\nsleep",
				7,
			],
			[
				"var_dump\nprint_r\nsleep",
				13,
			],
			[
				"var_dump\nprint_r\nsleep",
				19,
			],
			[
				'ScopeFunctionCallStack\NamedArgumentTest::testMethod',
				37,
			],
			[
				'ScopeFunctionCallStack\NamedArgumentTest::testMethod',
				48,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15377(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15377.php'], [
			[
				'Bug15377\inTransaction',
				13,
			],
			[
				'Bug15377\inTransaction',
				17,
			],
			[
				'Bug15377\inTransaction',
				27,
			],
			[
				'Bug15377\inTransaction',
				28,
			],
			[
				'Bug15377\inTransaction',
				29,
			],
			[
				'Bug15377\inTransaction',
				43,
			],
			[
				"Bug15377\\inTransaction\nBug15377\\takesTwo",
				44,
			],
			[
				'Bug15377\inTransaction',
				52,
			],
			[
				'Bug15377\inTransaction',
				62,
			],
			[
				'Bug15377\inTransaction',
				63,
			],
			[
				'Bug15377\inTransaction',
				64,
			],
			[
				'Bug15377\inTransaction',
				65,
			],
			[
				"Bug15377\\inTransaction\nBug15377\\takesTwo",
				66,
			],
			[
				'Bug15377\inTransaction',
				67,
			],
			[
				'Bug15377\inTransaction',
				68,
			],
			[
				'Bug15377\inTransaction',
				69,
			],
			[
				'Bug15377\inTransaction',
				70,
			],
			[
				'Bug15377\inTransaction',
				71,
			],
			[
				'Bug15377\inTransaction',
				72,
			],
			[
				'Bug15377\inTransaction',
				80,
			],
		]);
	}

}
