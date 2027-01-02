<?php declare(strict_types = 1);

namespace PHPStan\Rules\Pure;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<PureMethodRule>
 */
class PureMethodRuleTest extends RuleTestCase
{

	private bool $treatPhpDocTypesAsCertain;

	public function getRule(): Rule
	{
		return new PureMethodRule(new FunctionPurityCheck($this->createReflectionProvider()));
	}

	protected function shouldTreatPhpDocTypesAsCertain(): bool
	{
		return $this->treatPhpDocTypesAsCertain;
	}

	public function testRule(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-method.php'], [
			[
				'Method PureMethod\Foo::doFoo() is marked as pure but parameter $p is passed by reference.',
				11,
			],
			[
				'Impure echo in pure method PureMethod\Foo::doFoo().',
				13,
			],
			[
				'Method PureMethod\Foo::doFoo2() is marked as pure but returns void.',
				19,
			],
			[
				'Impure die in pure method PureMethod\Foo::doFoo2().',
				21,
			],
			[
				'Impure property assignment in pure method PureMethod\Foo::doFoo3().',
				29,
			],
			[
				'Impure call to method PureMethod\Foo::voidMethod() in pure method PureMethod\Foo::doFoo4().',
				71,
			],
			[
				'Impure call to method PureMethod\Foo::impureVoidMethod() in pure method PureMethod\Foo::doFoo4().',
				72,
			],
			[
				'Possibly impure call to method PureMethod\Foo::returningMethod() in pure method PureMethod\Foo::doFoo4().',
				73,
			],
			[
				'Impure call to method PureMethod\Foo::impureReturningMethod() in pure method PureMethod\Foo::doFoo4().',
				75,
			],
			[
				'Possibly impure call to unknown method in pure method PureMethod\Foo::doFoo4().',
				76,
			],
			[
				'Impure call to method PureMethod\Foo::voidMethod() in pure method PureMethod\Foo::doFoo5().',
				84,
			],
			[
				'Impure call to method PureMethod\Foo::impureVoidMethod() in pure method PureMethod\Foo::doFoo5().',
				85,
			],
			[
				'Possibly impure call to method PureMethod\Foo::returningMethod() in pure method PureMethod\Foo::doFoo5().',
				86,
			],
			[
				'Impure call to method PureMethod\Foo::impureReturningMethod() in pure method PureMethod\Foo::doFoo5().',
				88,
			],
			[
				'Possibly impure call to unknown method in pure method PureMethod\Foo::doFoo5().',
				89,
			],
			[
				'Impure instantiation of class PureMethod\ImpureConstructor in pure method PureMethod\TestConstructors::doFoo().',
				140,
			],
			[
				'Possibly impure instantiation of class PureMethod\PossiblyImpureConstructor in pure method PureMethod\TestConstructors::doFoo().',
				141,
			],
			[
				'Possibly impure instantiation of unknown class in pure method PureMethod\TestConstructors::doFoo().',
				142,
			],
			[
				'Method PureMethod\ActuallyPure::doFoo() is marked as impure but does not have any side effects.',
				153,
			],
			[
				'Impure echo in pure method PureMethod\ExtendingClass::pure().',
				183,
			],
			[
				'Method PureMethod\ExtendingClass::impure() is marked as impure but does not have any side effects.',
				187,
			],
			[
				'Method PureMethod\ClassWithVoidMethods::privateEmptyVoidFunction() returns void but does not have any side effects.',
				214,
			],
			[
				'Impure assign to superglobal variable in pure method PureMethod\ClassWithVoidMethods::purePostGetAssign().',
				230,
			],
			[
				'Impure assign to superglobal variable in pure method PureMethod\ClassWithVoidMethods::purePostGetAssign().',
				231,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doFoo().',
				295,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doFoo().',
				296,
			],
			[
				'Impure echo in pure method PureMethod\TestMagicMethods::doEcho().',
				309,
			],
			[
				'Impure echo in pure method PureMethod\TestMagicMethods::doEcho().',
				310,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doEcho().',
				311,
			],
			[
				'Impure echo in pure method PureMethod\TestMagicMethods::doEcho().',
				311,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doEcho().',
				312,
			],
			[
				'Impure echo in pure method PureMethod\TestMagicMethods::doEcho().',
				312,
			],
			[
				'Impure print in pure method PureMethod\TestMagicMethods::doPrint().',
				324,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doPrint().',
				325,
			],
			[
				'Impure print in pure method PureMethod\TestMagicMethods::doPrint().',
				325,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doPrint().',
				326,
			],
			[
				'Impure print in pure method PureMethod\TestMagicMethods::doPrint().',
				326,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doConcat().',
				339,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doConcat().',
				340,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doConcatAssign().',
				355,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doConcatAssign().',
				357,
			],
			[
				'Possibly impure call to method PureMethod\MaybePureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doInterpolation().',
				370,
			],
			[
				'Impure call to method PureMethod\ImpureMagicMethods::__toString() in pure method PureMethod\TestMagicMethods::doInterpolation().',
				371,
			],
			[
				'Possibly impure call to a callable in pure method PureMethod\MaybeCallableFromUnion::doFoo().',
				405,
			],
			[
				'Possibly impure call to a callable in pure method PureMethod\MaybeCallableFromUnion::doFoo().',
				405,
			],
			[
				'Impure static property access in pure method PureMethod\StaticMethodAccessingStaticProperty::getA().',
				463,
			],
			[
				'Impure property assignment in pure method PureMethod\StaticMethodAssigningStaticProperty::getA().',
				484,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testPureConstructor(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-constructor.php'], [
			[
				'Impure static property access in pure method PureConstructor\Foo::__construct().',
				19,
			],
			[
				'Impure property assignment in pure method PureConstructor\Foo::__construct().',
				19,
			],
			[
				'Method PureConstructor\Bar::__construct() is marked as impure but does not have any side effects.',
				30,
			],
			[
				'Impure property assignment in pure method PureConstructor\AssignOtherThanThis::__construct().',
				49,
			],
			[
				'Impure call to function next() in pure method PureConstructor\WriteThroughArguments::__construct().',
				74,
			],
		]);
	}

	public function testImpureAssignRef(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/impure-assign-ref.php'], [
			[
				'Possibly impure property assignment by reference in pure method ImpureAssignRef\HelloWorld::bar6().',
				49,
			],
		]);
	}

	#[DataProvider('dataBug11207')]
	public function testBug11207(bool $treatPhpDocTypesAsCertain): void
	{
		$this->treatPhpDocTypesAsCertain = $treatPhpDocTypesAsCertain;
		$this->analyse([__DIR__ . '/data/bug-11207.php'], []);
	}

	public static function dataBug11207(): array
	{
		return [
			[true],
			[false],
		];
	}

	public function testBug12048(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-12048.php'], []);
	}

	public function testBug12224(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-12224.php'], [
			['Method PHPStan\Rules\Pure\data\A::pureWithThrowsVoid() is marked as pure but returns void.', 47],
		]);
	}

	public function testAllMethodsArePure(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/all-methods-are-pure.php'], [
			[
				'Method AllMethodsArePure\Foo::pureVoid() is marked as pure but returns void.',
				30,
			],
			[
				'Method AllMethodsArePure\Foo::impure() is marked as impure but does not have any side effects.',
				37,
			],
			[
				'Method AllMethodsArePure\Foo::impureVoid() is marked as impure but does not have any side effects.',
				45,
			],
			[
				'Method AllMethodsArePure\Bar::test() is marked as impure but does not have any side effects.',
				55,
			],
			[
				'Method AllMethodsArePure\Bar::testVoid() is marked as impure but does not have any side effects.',
				60,
			],
			[
				'Method AllMethodsArePure\Bar::pureVoid() is marked as pure but returns void.',
				75,
			],
			[
				'Method AllMethodsArePure\Bar::impure() is marked as impure but does not have any side effects.',
				82,
			],
			[
				'Method AllMethodsArePure\Bar::impureVoid() is marked as impure but does not have any side effects.',
				90,
			],
			[
				'Impure call to method AllMethodsArePure\Test::impure() in pure method AllMethodsArePure\SideEffectPure::nothingWithImpure().',
				120,
			],
			[
				'Method AllMethodsArePure\SideEffectPure::impureWithPure() is marked as impure but does not have any side effects.',
				130,
			],
			[
				'Method AllMethodsArePure\SideEffectImpure::nothingWithPure() is marked as impure but does not have any side effects.',
				143,
			],
			[
				'Impure call to method AllMethodsArePure\Test::impure() in pure method AllMethodsArePure\SideEffectImpure::pureWithImpure().',
				148,
			],
			[
				'Impure call to method AllMethodsArePure\FooWithMixed::impureMethod() in pure method AllMethodsArePure\FooWithMixed::testMixed().',
				163,
			],
			[
				'Impure call to method AllMethodsArePure\FooWithMixed::impureMethod() in pure method AllMethodsArePure\FooWithMixed::testMixed2().',
				171,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14138Pure(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-14138-pure.php'], []);
	}

	public function testBug12382(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-12382.php'], [
			[
				'Method Bug12382\FinalHelloWorld1::dummy() is marked as impure but does not have any side effects.',
				25,
			],
			[
				'Method Bug12382\FinalHelloWorld2::dummy() is marked as impure but does not have any side effects.',
				33,
			],
			[
				'Method Bug12382\FinalHelloWorld3::dummy() is marked as impure but does not have any side effects.',
				42,
			],
			[
				'Method Bug12382\FinalHelloWorld4::dummy() is marked as impure but does not have any side effects.',
				53,
			],
		]);
	}

	public function testBug14504(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-14504-method.php'], []);
	}

	public function testBug11100(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-11100.php'], []);
	}

	public function testBug14511(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-14511-method.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHookImpurePoint(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/property-hook-impure-point.php'], [
			[
				'Impure call to get hook of property PropertyHookImpurePoint\Foo::$impureGet in pure method PropertyHookImpurePoint\Foo::readOwnImpureGet().',
				42,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug14557(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-14557.php'], [
			[
				'Impure call to method Bug14557\SomeClass::impureStaticMethod() in pure method Bug14557\Foo::impureViaClassString().',
				93,
			],
		]);
	}

	public function testPureUnlessParameterPassed(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-unless-parameter-passed-method.php'], [
			[
				'Method PureUnlessParameterPassedMethod\Replacer::replace() is marked @pure-unless-parameter-passed for parameter $count, but $count is not optional.',
				12,
			],
			[
				'Method PureUnlessParameterPassedMethod\Replacer::replaceByValue() is marked @pure-unless-parameter-passed for parameter $flag, but $flag is not passed by reference.',
				33,
			],
			[
				'Impure echo in pure method PureUnlessParameterPassedMethod\Replacer::replaceWithSideEffect().',
				44,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug15322(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-15322.php'], [
			[
				'Impure call to method Bug15322\\Impure::magicImpure() in pure method Bug15322\\Bar::magicImpure().',
				59,
			],
		]);
	}

	#[RequiresPhp('>= 8.6.0')]
	public function testClamp(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/clamp.php'], []);
	}

	public function testBug15835(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15835.php'], [
			[
				'Impure call to function settype() in pure method Bug15835\C::changeType().',
				17,
			],
			[
				'Impure call to function next() in pure method Bug15835\C::movePointer().',
				24,
			],
			[
				'Impure call to function end() in pure method Bug15835\C::movePointerToEnd().',
				31,
			],
			[
				'Impure call to function array_multisort() in pure method Bug15835\C::multisort().',
				38,
			],
			[
				'Impure property assignment in pure method Bug15835\C::sortForComparison().',
				45,
			],
		]);
	}

	public function testByRefPropertyWrites(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-by-ref-property-writes.php'], [
			[
				'Impure call to function next() in pure method PureByRefPropertyWrites\\Writes::wither().',
				29,
			],
			[
				'Impure call to function next() in pure method PureByRefPropertyWrites\\Writes::newStatic().',
				38,
			],
			[
				'Impure call to function next() in pure method PureByRefPropertyWrites\\Writes::inStaticMethod().',
				46,
			],
			[
				'Impure property assignment in pure method PureByRefPropertyWrites\\Writes::sortOffset().',
				54,
			],
			[
				'Impure property assignment in pure method PureByRefPropertyWrites\\Writes::outParameter().',
				62,
			],
			[
				'Impure call to function prev() in pure method PureByRefPropertyWrites\\Writes::previous().',
				70,
			],
			[
				'Impure call to function array_walk() in pure method PureByRefPropertyWrites\\Writes::walkByValue().',
				78,
			],
			[
				'Impure property assignment in pure method PureByRefPropertyWrites\\Writes::walkByReference().',
				87,
			],
			[
				'Impure call to function array_walk_recursive() in pure method PureByRefPropertyWrites\\Writes::walkRecursive().',
				97,
			],
			[
				'Impure call to function mb_convert_variables() in pure method PureByRefPropertyWrites\\Writes::convertEncoding().',
				106,
			],
			[
				'Impure call to function next() in pure method PureByRefPropertyWrites\\Constructor::__construct().',
				128,
			],
			[
				'Impure call to function reset() in pure method PureByRefPropertyWrites\\Constructor::__construct().',
				130,
			],
			[
				'Impure call to function call_user_func() in pure method PureByRefPropertyWrites\\Constructor::__construct().',
				134,
			],
			[
				'Impure call to function end() in pure method PureByRefPropertyWrites\\Constructor::__construct().',
				134,
			],
			[
				'Impure call to method PureByRefPropertyWrites\\Filler::fill() in pure method PureByRefPropertyWrites\\ThroughMethods::viaMethod().',
				179,
			],
			[
				'Impure property assignment in pure method PureByRefPropertyWrites\\ThroughMethods::viaMethod().',
				179,
			],
			[
				'Impure call to method PureByRefPropertyWrites\\Filler::fillStatically() in pure method PureByRefPropertyWrites\\ThroughMethods::viaStaticMethod().',
				185,
			],
			[
				'Impure property assignment in pure method PureByRefPropertyWrites\\ThroughMethods::viaStaticMethod().',
				185,
			],
			[
				'Impure global variable in pure method PureByRefPropertyWrites\\ThroughGlobal::movePointer().',
				201,
			],
			[
				'Impure call to function next() in pure method PureByRefPropertyWrites\\ThroughGlobal::movePointer().',
				206,
			],
		]);
	}

	public function testPureUnlessImpureOverride(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-unless-impure-override.php'], [
			[
				'Method PureUnlessImpureOverride\ImpureReplacerWithoutSideEffects::replace() is marked as impure but does not have any side effects.',
				58,
			],
			[
				'Method PureUnlessImpureOverride\ImpureReplacerWithoutSideEffects::map() is marked as impure but does not have any side effects.',
				66,
			],
			[
				'Impure echo in pure method PureUnlessImpureOverride\InheritingReplacer::replace().',
				78,
			],
			[
				'Impure echo in pure method PureUnlessImpureOverride\InheritingReplacer::map().',
				86,
			],
			[
				'Method PureUnlessImpureOverride\PureReplacer::replace() is marked as pure but parameter $count is passed by reference.',
				102,
			],
			[
				'Possibly impure call to a callable in pure method PureUnlessImpureOverride\PureReplacer::map().',
				115,
			],
		]);
	}

	public function testPureUnlessAllMethodsPure(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-all-methods-pure.php'], [
			[
				'Impure echo in pure method PureUnlessAllMethodsPure\ImpureClassInheritingReplacer::replace().',
				78,
			],
			[
				'Impure echo in pure method PureUnlessAllMethodsPure\ImpureClassInheritingReplacer::map().',
				86,
			],
		]);
	}

	public function testPureUnlessNonCallable(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/pure-unless-non-callable.php'], []);
	}

}
