<?php declare(strict_types = 1);

namespace PHPStan\Rules\Arrays;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<DeadForeachRule>
 */
class DeadForeachRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new DeadForeachRule();
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/dead-foreach.php'], [
			[
				'Empty array passed to foreach.',
				16,
			],
			[
				'Empty array passed to foreach.',
				30,
			],
		]);
	}

	public function testBug7913(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7913.php'], []);
	}

	public function testBug14888(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14888.php'], []);
	}

	public function testBug8292(): void
	{
		$this->analyse([__DIR__ . '/data/bug-8292.php'], []);
	}

	public function testBug13248(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13248.php'], []);
	}

	public function testBug2560(): void
	{
		$this->analyse([__DIR__ . '/data/bug-2560.php'], []);
	}

	public function testBug2457(): void
	{
		$this->analyse([__DIR__ . '/data/bug-2457.php'], []);
	}

	public function testBug8056(): void
	{
		$this->analyse([__DIR__ . '/data/bug-8056.php'], []);
	}

	public function testBug10345(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10345.php'], []);
		$this->analyse([__DIR__ . '/data/bug-10345b.php'], []);
	}

	public function testBug15147(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15147.php'], []);
	}

}
