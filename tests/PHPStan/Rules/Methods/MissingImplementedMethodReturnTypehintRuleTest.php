<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Rules\MissingReturnTypeFixer;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<MissingImplementedMethodReturnTypehintRule>
 */
class MissingImplementedMethodReturnTypehintRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new MissingImplementedMethodReturnTypehintRule(
			new MissingTypehintCheck(true, [], true),
			self::getContainer()->getByType(MissingReturnTypeFixer::class),
			new OverridableMemberHelper('open'),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/missing-method-return-typehint.php'], [
			[
				'Method MissingMethodReturnTypehint\FooParent::getBar() has no return type specified.',
				15,
			],
			[
				'Method MissingMethodReturnTypehint\Foo::getFoo() has no return type specified.',
				25,
			],
			[
				'Method MissingMethodReturnTypehint\Foo::getBar() has no return type specified.',
				33,
			],
			[
				'Method MissingMethodReturnTypehint\Foo::unionTypeWithUnknownArrayValueTypehint() return type has no value type specified in iterable type array.',
				46,
				MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
			],
			[
				'Method MissingMethodReturnTypehint\IterableIntersection::doFoo() return type has no value type specified in iterable type Traversable.',
				110,
				MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
			],
		]);
	}

	public function testIndirectInheritanceBug2740(): void
	{
		$this->analyse([__DIR__ . '/data/bug2740.php'], []);
	}

	public function testArrayTypehintWithoutNullInPhpDoc(): void
	{
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/array-typehint-without-null-in-phpdoc.php'], []);
	}

	public function testBug4415(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4415.php'], []);
	}

	public function testBug5089(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5089.php'], []);
	}

	public function testBug5436(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5436.php'], []);
	}

	public function testBug4758(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4758.php'], []);
	}

	public function testBug9571(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9571.php'], []);
	}

	public function testBug9571PhpDocs(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9571-phpdocs.php'], []);
	}

	public function testGenericStatic(): void
	{
		$this->analyse([__DIR__ . '/data/missing-return-type-generic-static.php'], [
			[
				'Method MissingReturnTypeGenericStatic\Foo::doFoo() return type has no value type specified in iterable type array.',
				12,
				MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug9657(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9657.php'], []);
	}

	public function testInheritPhpDocReturnTypeWithNarrowerNativeReturnType(): void
	{
		$this->analyse([__DIR__ . '/data/inherit-phpdoc-return-type-with-narrower-native-return-type.php'], []);
	}

}
