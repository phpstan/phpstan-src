<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\FileTypeMapper;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<SeeTagTargetRule>
 */
class SeeTagTargetRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new SeeTagTargetRule(
			self::getContainer()->getByType(FileTypeMapper::class),
			$this->createReflectionProvider(),
			true,
		);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testRule(): void
	{
		$tip = 'Learn more at https://phpstan.org/user-guide/discovering-symbols';
		$this->analyse([
			__DIR__ . '/data/see-tag-target.php',
			__DIR__ . '/data/see-tag-target-imported.php',
			__DIR__ . '/data/see-tag-target-global.php',
		], [
			[
				'PHPDoc tag @see references unknown class SeeTagTargetGlobalMissing.',
				10,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown function missingFunction().',
				22,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missing().',
				24,
			],
			[
				'PHPDoc tag @see references unknown class Missing\\Fully\\Qualified.',
				112,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Sub\\Imported\\Nested.',
				113,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missing().',
				114,
			],
			[
				'PHPDoc tag @see references unknown property SeeTagTarget\\Foo::$missing.',
				115,
			],
			[
				'PHPDoc tag @see references unknown constant, method or property SeeTagTarget\\Foo::MISSING.',
				116,
			],
			[
				'PHPDoc tag @see references unknown constant, method or property SeeTagTarget\\Foo::nothing.',
				117,
			],
			[
				'PHPDoc tag @see references unknown constant, method or property SeeTagTarget\\Suit::Spades.',
				118,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Invalid::missing().',
				119,
			],
			[
				'PHPDoc tag @see references unknown function or method missingMethod().',
				120,
			],
			[
				'PHPDoc tag @see references unknown symbol missingSymbol.',
				121,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Missing.',
				122,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\MissingClass.',
				123,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Sub\\Unknown.',
				124,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Missing.',
				125,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingMultiline().',
				127,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\DateTimeImmutable.',
				128,
				'Did you mean \\DateTimeImmutable? A name without a leading backslash resolves against the current namespace.',
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\SeeTagTarget\\Foo.',
				129,
				'Did you mean \\SeeTagTarget\\Foo? A name without a leading backslash resolves against the current namespace.',
			],
			[
				'PHPDoc tag @see references unknown symbol MISSING_CONST.',
				130,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Sub\\NotThere.',
				131,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown function SeeTagTarget\\Sub\\missingFunction().',
				132,
			],
			[
				'PHPDoc tag @see references unknown class SeeTagTarget\\Integration\\Missing.',
				133,
				$tip,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Invalid::nothere().',
				139,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Invalid::nothere().',
				145,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Invalid::nothere().',
				151,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::nope().',
				154,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Invalid::nothere().',
				161,
			],
			[
				'PHPDoc tag @see references unknown symbol getSomething.',
				163,
			],
			[
				'PHPDoc tag @see references unknown constant, method or property SeeTagTarget\\Suit::Clubs.',
				193,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\SomeTrait::missingInTrait().',
				201,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\UsesTrait::missingInTraitMethod().',
				208,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\UsesTraitToo::missingInTraitMethod().',
				208,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingParent().',
				225,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInGlobalConst().',
				232,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInStatement().',
				237,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInClosure().',
				241,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInArrowFunction().',
				244,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInArgument().',
				246,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInIf().',
				248,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInForeach().',
				252,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingInReturn().',
				256,
			],
			[
				'PHPDoc tag @see references unknown method SeeTagTarget\\Foo::missingBeforeUnclosedFence().',
				268,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHook(): void
	{
		$this->analyse([__DIR__ . '/data/see-tag-target-property-hook.php'], [
			[
				'PHPDoc tag @see references unknown method SeeTagTargetPropertyHook\\Foo::missingInHook().',
				11,
			],
		]);
	}

}
