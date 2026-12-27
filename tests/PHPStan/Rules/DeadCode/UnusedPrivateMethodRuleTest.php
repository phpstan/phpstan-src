<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Methods\AlwaysUsedMethodExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<UnusedPrivateMethodRule>
 */
class UnusedPrivateMethodRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new UnusedPrivateMethodRule(
			new DirectExtensionsCollection([
				new class() implements AlwaysUsedMethodExtension {

					public function isAlwaysUsed(MethodReflection $methodReflection): bool
					{
						return $methodReflection->getDeclaringClass()->is('UnusedPrivateMethod\IgnoredByExtension')
							&& $methodReflection->getName() === 'foo';
					}

				},
			]),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-method.php'], [
			[
				'Method UnusedPrivateMethod\Foo::doFoo() is unused.',
				8,
			],
			[
				'Method UnusedPrivateMethod\Foo::doBar() is unused.',
				13,
			],
			[
				'Static method UnusedPrivateMethod\Foo::unusedStaticMethod() is unused.',
				44,
			],
			[
				'Method UnusedPrivateMethod\Bar::doBaz() is unused.',
				59,
			],
			[
				'Method UnusedPrivateMethod\Lorem::doBaz() is unused.',
				99,
			],
			[
				'Method UnusedPrivateMethod\IgnoredByExtension::bar() is unused.',
				181,
			],
		]);
	}

	public function testBug3630(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3630.php'], []);
	}

	public function testNullsafe(): void
	{
		$this->analyse([__DIR__ . '/data/nullsafe-unused-private-method.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/callable-unused-private-method.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnums(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-method-enum.php'], [
			[
				'Method UnusedPrivateMethodEnunm\Foo::doBaz() is unused.',
				18,
			],
		]);
	}

	public function testBug7389(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7389.php'], [
			[
				'Method Bug7389\HelloWorld::getTest() is unused.',
				11,
			],
			[
				'Method Bug7389\HelloWorld::getTest1() is unused.',
				23,
			],
		]);
	}

	public function testBug8346(): void
	{
		$this->analyse([__DIR__ . '/data/bug-8346.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testFalsePositiveWithTraitUse(): void
	{
		$this->analyse([__DIR__ . '/data/unused-method-false-positive-with-trait.php'], []);
	}

	public function testBug6039(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6039.php'], []);
	}

	public function testBug9765(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9765.php'], []);
	}

	public function testBug11802(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11802b.php'], [
			[
				'Method Bug11802b\HelloWorld::doBar() is unused.',
				10,
			],
		]);
	}

	public function testBug12201(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12201.php'], [
			[
				'Method Bug12201\AnotherKernel::doNothing() is unused.',
				24,
			],
		]);
	}

	public function testBug14880(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14880.php'], []);
	}

	public function testBug15881ArrayCallable(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15881-array-callable.php'], [
			[
				'Static method Bug15881\UnusedMethod::handle() is unused.',
				20,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testBug15881(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15881.php'], []);
	}

	public function testUsedInSwitchImplicitDefault(): void
	{
		$this->analyse([__DIR__ . '/data/private-method-used-in-switch-implicit-default.php'], []);
	}

}
