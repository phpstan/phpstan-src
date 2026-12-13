<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\PhpDoc\PhpDocStringResolver;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<InvalidPHPStanDocTagRule>
 */
class InvalidPHPStanDocTagRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new InvalidPHPStanDocTagRule(self::getContainer()->getByType(PhpDocStringResolver::class));
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-phpstan-doc.php'], [
			[
				'Unknown PHPDoc tag: @phpstan-extens',
				6,
			],
			[
				'Unknown PHPDoc tag: @phpstan-pararm',
				11,
			],
			[
				'Unknown PHPDoc tag: @phpstan-varr',
				43,
			],
			[
				'Unknown PHPDoc tag: @phpstan-varr',
				46,
			],
			[
				'Unknown PHPDoc tag: @phpstan-varr',
				56,
			],
		]);
	}

	public function testCallOnConcreteClass(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/call-on-concrete-class.php'], []);
	}

	public function testBug8697(): void
	{
		$this->analyse([__DIR__ . '/data/bug-8697.php'], []);
	}

	public function testAssignOperator(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-phpstan-doc-assign-operator.php'], [
			[
				'Unknown PHPDoc tag: @phpstan-va',
				9,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHooks(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-phpstan-tag-property-hooks.php'], [
			[
				'Unknown PHPDoc tag: @phpstan-what',
				9,
			],
		]);
	}

}
