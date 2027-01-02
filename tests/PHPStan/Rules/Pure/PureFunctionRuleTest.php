<?php declare(strict_types = 1);

namespace PHPStan\Rules\Pure;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<PureFunctionRule>
 */
class PureFunctionRuleTest extends RuleTestCase
{

	public function getRule(): Rule
	{
		return new PureFunctionRule(new FunctionPurityCheck($this->createReflectionProvider()));
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/pure-function.php'], [
			[
				'Function PureFunction\doFoo() is marked as pure but parameter $p is passed by reference.',
				8,
			],
			[
				'Impure echo in pure function PureFunction\doFoo().',
				10,
			],
			[
				'Function PureFunction\doFoo2() is marked as pure but returns void.',
				16,
			],
			[
				'Impure exit in pure function PureFunction\doFoo2().',
				18,
			],
			[
				'Impure property assignment in pure function PureFunction\doFoo3().',
				26,
			],
			[
				'Possibly impure call to a callable in pure function PureFunction\testThese().',
				60,
			],
			[
				'Possibly impure call to a callable in pure function PureFunction\testThese().',
				61,
			],
			[
				'Impure call to function PureFunction\impureFunction() in pure function PureFunction\testThese().',
				63,
			],
			[
				'Impure call to function PureFunction\voidFunction() in pure function PureFunction\testThese().',
				64,
			],
			[
				'Possibly impure call to function PureFunction\possiblyImpureFunction() in pure function PureFunction\testThese().',
				65,
			],
			[
				'Possibly impure call to unknown function in pure function PureFunction\testThese().',
				66,
			],
			[
				'Function PureFunction\actuallyPure() is marked as impure but does not have any side effects.',
				72,
			],
			[
				'Function PureFunction\emptyVoidFunction() returns void but does not have any side effects.',
				84,
			],
			[
				'Impure access to superglobal variable in pure function PureFunction\pureButAccessSuperGlobal().',
				102,
			],
			[
				'Impure access to superglobal variable in pure function PureFunction\pureButAccessSuperGlobal().',
				103,
			],
			[
				'Impure access to superglobal variable in pure function PureFunction\pureButAccessSuperGlobal().',
				105,
			],
			[
				'Impure global variable in pure function PureFunction\functionWithGlobal().',
				118,
			],
			[
				'Impure static variable in pure function PureFunction\functionWithStaticVariable().',
				128,
			],
			[
				'Possibly impure call to a Closure in pure function PureFunction\callsClosures().',
				139,
			],
			[
				'Possibly impure call to a Closure in pure function PureFunction\callsClosures().',
				140,
			],
			[
				'Impure output between PHP opening and closing tags in pure function PureFunction\justContainsInlineHtml().',
				160,
			],
			[
				'Impure exit in pure function PureFunction\bug13288b().',
				200,
			],
			[
				'Impure exit in pure function PureFunction\bug13288c().',
				217,
			],
			[
				'Impure exit in pure function PureFunction\bug13288d().',
				230,
			],
			[
				'Impure shell execution in pure function PureFunction\shellExec().',
				255,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPartialFunctionApplication(): void
	{
		$this->analyse([__DIR__ . '/data/partial-function-application-pure.php'], [
			[
				'Impure call to function rand() in pure function PartialFunctionApplicationPure\pure().',
				35,
			],
			[
				'Impure call to function rand() in pure function PartialFunctionApplicationPure\pure().',
				36,
			],
			[
				'Impure call to function rand() in pure function PartialFunctionApplicationPure\pure().',
				37,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/first-class-callable-pure-function.php'], [
			[
				'Impure call to method FirstClassCallablePureFunction\Foo::impureFunction() in pure function FirstClassCallablePureFunction\testThese().',
				61,
			],
			[
				'Impure call to method FirstClassCallablePureFunction\Foo::voidFunction() in pure function FirstClassCallablePureFunction\testThese().',
				64,
			],
			[
				'Impure call to function FirstClassCallablePureFunction\impureFunction() in pure function FirstClassCallablePureFunction\testThese().',
				70,
			],
			[
				'Impure call to function FirstClassCallablePureFunction\voidFunction() in pure function FirstClassCallablePureFunction\testThese().',
				73,
			],
			[
				'Impure call to function FirstClassCallablePureFunction\voidFunction() in pure function FirstClassCallablePureFunction\testThese().',
				75,
			],
			[
				'Impure call to function FirstClassCallablePureFunction\impureFunction() in pure function FirstClassCallablePureFunction\testThese().',
				81,
			],
			[
				'Impure call to function FirstClassCallablePureFunction\voidFunction() in pure function FirstClassCallablePureFunction\testThese().',
				84,
			],
			[
				'Impure call to method FirstClassCallablePureFunction\Foo::impureFunction() in pure function FirstClassCallablePureFunction\testThese().',
				90,
			],
			[
				'Impure call to method FirstClassCallablePureFunction\Foo::voidFunction() in pure function FirstClassCallablePureFunction\testThese().',
				93,
			],
			[
				'Possibly impure call to a callable in pure function FirstClassCallablePureFunction\callCallbackImmediately().',
				102,
			],
		]);
	}

	public function testBug11361(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11361-pure.php'], [
			[
				'Impure call to a Closure with by-ref parameter in pure function Bug11361Pure\foo().',
				14,
			],
		]);
	}

	public function testBug12224(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12224.php'], [
			[
				'Function PHPStan\Rules\Pure\data\pureWithThrowsVoid() is marked as pure but returns void.',
				18,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug13201(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13201.php'], []);
	}

	public function testBug12119(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12119.php'], []);
	}

	public function testBug14504(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14504.php'], []);
	}

	public function testBug14511(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14511.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug14557(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14557-function.php'], []);
	}

	public function testBug6574(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6574.php'], []);
	}

	public function testPureUnlessCallableIsImpureMultiVariant(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-callable-is-impure-multi-variant.php'], [
			[
				'Impure call to function array_udiff() in pure function PureUnlessCallableIsImpureMultiVariant\\impureCallbackAfterFiveArrays().',
				37,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureMultiVariant\\impureCallbackAfterFiveArrays().',
				38,
			],
		]);
	}

	public function testPureUnlessCallableIsImpure(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-callable-is-impure.php'], [
			[
				'Impure call to function array_map() in pure function PureUnlessCallableIsImpureFunction\pureWithImpureCallback().',
				22,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunction\pureWithImpureCallback().',
				23,
			],
			[
				'Possibly impure call to a callable in pure function PureUnlessCallableIsImpureFunction\pureWithOpaqueCallback().',
				36,
			],
			[
				'Possibly impure call to function array_map() in pure function PureUnlessCallableIsImpureFunction\pureWithOpaqueCallback().',
				36,
			],
			[
				'Impure call to method PureUnlessCallableIsImpureFunction\Mapper::map() in pure function PureUnlessCallableIsImpureFunction\pureCallingMethodWithImpureCallback().',
				129,
			],
			[
				'Possibly impure call to method PureUnlessCallableIsImpureFunction\Mapper::map() in pure function PureUnlessCallableIsImpureFunction\pureCallingMethodWithOpaqueCallback().',
				143,
			],
			[
				'Possibly impure call to function array_map() in pure function PureUnlessCallableIsImpureFunction\pureWithMaybeNullCallback().',
				155,
			],
			[
				'Possibly impure call to function array_map() in pure function PureUnlessCallableIsImpureFunction\pureWithMaybeCallablePureCallback().',
				167,
			],
			[
				'Impure instantiation of class PureUnlessCallableIsImpureFunction\Baz in pure function PureUnlessCallableIsImpureFunction\pureInstantiatingWithImpureCallback().',
				200,
			],
			[
				'Possibly impure instantiation of class PureUnlessCallableIsImpureFunction\Baz in pure function PureUnlessCallableIsImpureFunction\pureInstantiatingWithOpaqueCallback().',
				213,
			],
			[
				'Possibly impure instantiation of class PureUnlessCallableIsImpureFunction\Baz in pure function PureUnlessCallableIsImpureFunction\pureInstantiatingWithUnionCallback().',
				238,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunction\pureUnlessCallableWithImpureStatementOutsideCallback().',
				253,
			],
			[
				'Function PureUnlessCallableIsImpureFunction\redundantPureUnlessCallableWithPureCallable() is marked @pure-unless-callable-is-impure for parameter $f, but $f is already a pure callable, so function PureUnlessCallableIsImpureFunction\redundantPureUnlessCallableWithPureCallable() can be marked @phpstan-pure instead.',
				268,
			],
			[
				'Possibly impure call to method PureUnlessCallableIsImpureFunction\InheritedMapperChild::map() in pure function PureUnlessCallableIsImpureFunction\pureCallingInheritedMethodWithOpaqueCallback().',
				374,
			],
			[
				'Possibly impure call to method PureUnlessCallableIsImpureFunction\InheritedMapperRenamedChild::map() in pure function PureUnlessCallableIsImpureFunction\pureCallingRenamedInheritedMethodWithOpaqueCallback().',
				399,
			],
			[
				'Impure call to function call_user_func() in pure function PureUnlessCallableIsImpureFunction\pureCallUserFuncWithImpureCallback().',
				423,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunction\pureCallUserFuncWithImpureCallback().',
				424,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPureUnlessCallableIsImpureFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-callable-is-impure-first-class-callable.php'], [
			[
				'Impure call to function array_map() in pure function PureUnlessCallableIsImpureFirstClassCallable\pureCallingFirstClassCallableWithImpureCallback().',
				27,
			],
			[
				'Possibly impure call to function array_map() in pure function PureUnlessCallableIsImpureFirstClassCallable\pureCallingFirstClassCallableWithOpaqueCallback().',
				45,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testPureUnlessCallableIsImpureNamedArgs(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-callable-is-impure-named-arg.php'], [
			[
				'Impure call to function PureUnlessCallableIsImpureNamedArg\myMap() in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithImpureCallbackByName().',
				61,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithImpureCallbackByName().',
				62,
			],
			[
				'Possibly impure call to a callable in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithOpaqueCallbackByName().',
				75,
			],
			[
				'Possibly impure call to function PureUnlessCallableIsImpureNamedArg\myMap() in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithOpaqueCallbackByName().',
				75,
			],
			[
				'Impure call to function array_map() in pure function PureUnlessCallableIsImpureNamedArg\pureWithImpureCallbackByName().',
				85,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureNamedArg\pureWithImpureCallbackByName().',
				86,
			],
			[
				'Possibly impure call to a callable in pure function PureUnlessCallableIsImpureNamedArg\pureWithOpaqueCallbackByName().',
				99,
			],
			[
				'Possibly impure call to function array_map() in pure function PureUnlessCallableIsImpureNamedArg\pureWithOpaqueCallbackByName().',
				99,
			],
			[
				'Impure call to function PureUnlessCallableIsImpureNamedArg\myMap() in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithImpureCallbackShuffled().',
				121,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureNamedArg\pureCallingUserlandWithImpureCallbackShuffled().',
				122,
			],
			[
				'Impure call to method PureUnlessCallableIsImpureNamedArg\Mapper::map() in pure function PureUnlessCallableIsImpureNamedArg\pureCallingMethodWithImpureCallbackByName().',
				134,
			],
			[
				'Impure call to function PureUnlessCallableIsImpureNamedArg\\myMapTwice() in pure function PureUnlessCallableIsImpureNamedArg\\forwardingByNameNextToImpure().',
				172,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureNamedArg\\forwardingByNameNextToImpure().',
				173,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPureUnlessCallableIsImpurePhp84(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-callable-is-impure-php84.php'], [
			[
				'Impure call to function array_any() in pure function PureUnlessCallableIsImpureFunctionPhp84\anyWithImpureCallback().',
				29,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunctionPhp84\anyWithImpureCallback().',
				30,
			],
			[
				'Impure call to function array_find() in pure function PureUnlessCallableIsImpureFunctionPhp84\findWithImpureCallback().',
				59,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunctionPhp84\findWithImpureCallback().',
				60,
			],
			[
				'Impure call to function array_find_key() in pure function PureUnlessCallableIsImpureFunctionPhp84\findKeyWithImpureCallback().',
				71,
			],
			[
				'Impure echo in pure function PureUnlessCallableIsImpureFunctionPhp84\findKeyWithImpureCallback().',
				72,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHookImpurePoint(): void
	{
		$this->analyse([__DIR__ . '/data/property-hook-impure-point.php'], [
			[
				'Impure call to get hook of property PropertyHookImpurePoint\\Foo::$impureGet in pure function PropertyHookImpurePoint\\readImpureGet().',
				56,
			],
			[
				'Impure call to get hook of property PropertyHookImpurePoint\\Foo::$impureGet in pure function PropertyHookImpurePoint\\readImpureGetNullsafe().',
				62,
			],
			[
				'Impure call to get hook of property PropertyHookImpurePoint\\Foo::$impureGet in pure function PropertyHookImpurePoint\\readImpureGetInCompoundAssign().',
				69,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPureUnlessParameterPassed(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-parameter-passed.php'], [
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplace() in pure function PureUnlessParameterPassedFunction\purePassingByRef().',
				44,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplacePhpstanAlias() in pure function PureUnlessParameterPassedFunction\purePassingByRefAlias().',
				62,
			],
			[
				'Possibly impure call to function PureUnlessParameterPassedFunction\myReplace() in pure function PureUnlessParameterPassedFunction\pureUnpackingArgs().',
				72,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplace() in pure function PureUnlessParameterPassedFunction\pureNamedArgForFlaggedParameter().',
				91,
			],
			[
				'Impure instantiation of class PureUnlessParameterPassedFunction\MyReplacerConstructor in pure function PureUnlessParameterPassedFunction\pureConstructorPassingByRef().',
				127,
			],
			[
				'Possibly impure call to method PureUnlessParameterPassedFunction\PureUnlessParameterPassedA::m() in pure function PureUnlessParameterPassedFunction\pureUnionMethodPassingCount().',
				167,
			],
			[
				'Impure call to method PureUnlessParameterPassedFunction\PureUnlessParameterPassedIntersectionA::m() in pure function PureUnlessParameterPassedFunction\pureIntersectionMethodPassingCount().',
				206,
			],
			[
				'Impure call to method PureUnlessParameterPassedFunction\Replacer::replace() in pure function PureUnlessParameterPassedFunction\pureCallingMethodPassingByRef().',
				241,
			],
			[
				'Impure call to method PureUnlessParameterPassedFunction\InheritedReplacerChild::replace() in pure function PureUnlessParameterPassedFunction\pureCallingInheritedMethodPassingByRef().',
				297,
			],
			[
				'Impure call to method PureUnlessParameterPassedFunction\InheritedReplacerRenamedChild::replace() in pure function PureUnlessParameterPassedFunction\pureCallingRenamedInheritedMethodPassingByRef().',
				318,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplace() in pure function PureUnlessParameterPassedFunction\pureCallingFirstClassCallablePassingCount().',
				341,
			],
			[
				'Function PureUnlessParameterPassedFunction\nonOptionalUnlessParameterPassed() is marked @pure-unless-parameter-passed for parameter $count, but $count is not optional.',
				348,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplaceVariadic() in pure function PureUnlessParameterPassedFunction\pureVariadicPassingCount().',
				385,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplaceVariadic() in pure function PureUnlessParameterPassedFunction\pureVariadicPassingCountWithExtra().',
				396,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myVariadicOut() in pure function PureUnlessParameterPassedFunction\pureVariadicOutPositional().',
				428,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myVariadicOut() in pure function PureUnlessParameterPassedFunction\pureVariadicOutNamed().',
				439,
			],
			[
				'Function PureUnlessParameterPassedFunction\byValueUnlessParameterPassed() is marked @pure-unless-parameter-passed for parameter $flag, but $flag is not passed by reference.',
				455,
			],
			[
				'Impure echo in pure function PureUnlessParameterPassedFunction\sideEffectUnlessParameterPassed().',
				470,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplaceCallback() in pure function PureUnlessParameterPassedFunction\pureBothPureCallbackPassingCount().',
				505,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplaceCallback() in pure function PureUnlessParameterPassedFunction\pureBothImpureCallbackOmittingCount().',
				514,
			],
			[
				'Impure echo in pure function PureUnlessParameterPassedFunction\pureBothImpureCallbackOmittingCount().',
				515,
			],
			[
				'Possibly impure call to a callable in pure function PureUnlessParameterPassedFunction\pureBothOpaqueCallbackOmittingCount().',
				528,
			],
			[
				'Possibly impure call to function PureUnlessParameterPassedFunction\myReplaceCallback() in pure function PureUnlessParameterPassedFunction\pureBothOpaqueCallbackOmittingCount().',
				528,
			],
			[
				'Impure call to function PureUnlessParameterPassedFunction\myReplaceCallback() in pure function PureUnlessParameterPassedFunction\pureBothOpaqueCallbackPassingCount().',
				539,
			],
			[
				'Possibly impure call to a callable in pure function PureUnlessParameterPassedFunction\pureBothOpaqueCallbackPassingCount().',
				539,
			],
		]);
	}

	public function testPureBuiltins(): void
	{
		$this->analyse([__DIR__ . '/data/pure-builtins.php'], []);
	}

	public function testPureUnlessParameterPassedBuiltin(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-parameter-passed-builtin.php'], [
			[
				'Impure property assignment in pure function PureUnlessParameterPassedBuiltin\pureStrReplaceWithCountProperty().',
				86,
			],
		]);
	}

	public function testBug15075(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15075.php'], [
			[
				'Impure call to function Bug15075\\haveTwoFuns() in pure function Bug15075\\forwardsNextToImpure().',
				37,
			],
			[
				'Impure echo in pure function Bug15075\\forwardsNextToImpure().',
				38,
			],
			[
				'Impure call to function Bug15075\\impureHaveFun() in pure function Bug15075\\forwardsToImpure().',
				63,
			],
			[
				'Impure call to function Bug15075\\haveFun() in pure function Bug15075\\pureCaller().',
				70,
			],
			[
				'Impure echo in pure function Bug15075\\pureCaller().',
				71,
			],
			[
				'Possibly impure call to function Bug15075\\haveFun() in pure function Bug15075\\forwardsUnpacked().',
				92,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug15224(): void
	{
		// a call without an encoding reads the default one from global state
		$this->analyse([__DIR__ . '/data/bug-15224.php'], [
			[
				'Impure call to function mb_trim() in pure function Bug15224\\test1().',
				12,
			],
			[
				'Impure call to function mb_strcut() in pure function Bug15224\\test1().',
				14,
			],
			[
				'Impure call to function mb_ucfirst() in pure function Bug15224\\test1().',
				16,
			],
			[
				'Impure call to function mb_str_pad() in pure function Bug15224\\test1().',
				18,
			],
			[
				'Impure call to function mb_strpos() in pure function Bug15224\\test2a().',
				28,
			],
			[
				'Impure call to function mb_str_split() in pure function Bug15224\\test3a().',
				45,
			],
			[
				'Impure call to function mb_strlen() in pure function Bug15224\\nullableEncoding().',
				62,
			],
			[
				'Impure call to function iconv_strlen() in pure function Bug15224\\iconvEncoding().',
				70,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15355(): void
	{
		$this->analyse([__DIR__ . '/../Functions/data/bug-15355.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testErrorState(): void
	{
		$this->analyse([__DIR__ . '/data/pure-function-error-state.php'], [
			[
				'Possibly impure call to function json_encode() in pure function PureFunctionErrorState\\encodes().',
				21,
			],
			[
				'Impure call to function var_dump() in pure function PureFunctionErrorState\\prints().',
				27,
			],
			[
				'Impure call to function headers_list() in pure function PureFunctionErrorState\\readsGlobalState().',
				36,
			],
			[
				'Impure call to function ini_get() in pure function PureFunctionErrorState\\readsGlobalState().',
				36,
			],
			[
				'Impure call to function is_file() in pure function PureFunctionErrorState\\readsGlobalState().',
				36,
			],
			[
				'Impure call to function json_last_error_msg() in pure function PureFunctionErrorState\\readsGlobalState().',
				36,
			],
		]);
	}

	public function testWeakPurity(): void
	{
		$this->analyse([__DIR__ . '/data/weak-purity.php'], [
			[
				'Impure echo in pure function WeakPurity\\sortsWithImpureCallback().',
				52,
			],
			[
				'Impure property assignment in pure function WeakPurity\\sortsProperty().',
				64,
			],
			[
				'Impure property assignment in pure function WeakPurity\\sortsStaticProperty().',
				74,
			],
			[
				'Impure static property access in pure function WeakPurity\\sortsStaticProperty().',
				74,
			],
			[
				'Impure access to superglobal variable in pure function WeakPurity\\sortsSuperglobal().',
				84,
			],
			[
				'Impure call to function shuffle() in pure function WeakPurity\shufflesLocalCopy().',
				95,
			],
			[
				'Impure call to function gethostbyname() in pure function WeakPurity\\asksTheOutsideWorld().',
				119,
			],
			[
				'Impure call to function hash_file() in pure function WeakPurity\\asksTheOutsideWorld().',
				119,
			],
			[
				'Impure call to function iterator_count() in pure function WeakPurity\\runsGenerator().',
				128,
			],
			[
				'Impure call to function next() in pure function WeakPurity\\movesPointerOfProperty().',
				136,
			],
			[
				'Impure call to function end() in pure function WeakPurity\\movesPointerOfProperty().',
				137,
			],
			[
				'Impure call to function settype() in pure function WeakPurity\\writesThroughPropertyOffsets().',
				148,
			],
			[
				'Impure call to function reset() in pure function WeakPurity\\writesThroughPropertyOffsets().',
				149,
			],
			[
				'Impure call to function array_multisort() in pure function WeakPurity\\multisortsProperty().',
				160,
			],
			[
				'Impure call to function array_multisort() in pure function WeakPurity\\multisortsProperty().',
				161,
			],
			[
				'Impure call to function array_multisort() in pure function WeakPurity\\multisortsMaybeArrayProperty().',
				200,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testWeakPurityObjects(): void
	{
		$this->analyse([__DIR__ . '/data/weak-purity-objects.php'], [
			[
				'Impure call to method ReflectionProperty::setRawValue() in pure function WeakPurityObjects\\writesObjectParameter().',
				15,
			],
		]);
	}

	public function testRandom(): void
	{
		$this->analyse([__DIR__ . '/data/pure-random.php'], [
			[
				'Impure call to function mt_rand() in pure function PureRandom\\seededRandom().',
				8,
			],
			[
				'Impure call to function lcg_value() in pure function PureRandom\\unseededRandom().',
				14,
			],
		]);
	}

	public function testPureUnlessAllMethodsPure(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-all-methods-pure.php'], [
			[
				'Impure call to method PureUnlessAllMethodsPure\InheritingReplacer::replace() in pure function PureUnlessAllMethodsPure\passingCount().',
				111,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\Replacer::replace() in pure function PureUnlessAllMethodsPure\passingCount().',
				111,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\InheritingReplacer::map() in pure function PureUnlessAllMethodsPure\impureCallback().',
				135,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\Replacer::map() in pure function PureUnlessAllMethodsPure\impureCallback().',
				135,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\ImpureClassInheritingReplacer::replace() in pure function PureUnlessAllMethodsPure\passingCountInImpureClass().',
				184,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\ImpureClassReplacer::replace() in pure function PureUnlessAllMethodsPure\passingCountInImpureClass().',
				184,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\ImpureClassInheritingReplacer::map() in pure function PureUnlessAllMethodsPure\impureCallbackInImpureClass().',
				206,
			],
			[
				'Impure call to method PureUnlessAllMethodsPure\ImpureClassReplacer::map() in pure function PureUnlessAllMethodsPure\impureCallbackInImpureClass().',
				206,
			],
		]);
	}

	public function testAssignTargetWalkImpure(): void
	{
		$this->analyse([__DIR__ . '/data/assign-target-walk-impure.php'], [
			[
				'Impure call to function AssignTargetWalkImpure\\impureName() in pure function AssignTargetWalkImpure\\variableName().',
				16,
			],
			[
				'Impure call to function AssignTargetWalkImpure\\impureName() in pure function AssignTargetWalkImpure\\arrayDimension().',
				27,
			],
			[
				'Impure call to function AssignTargetWalkImpure\\impureName() in pure function AssignTargetWalkImpure\\arrayDimensionAssignOp().',
				38,
			],
			[
				'Impure call to function AssignTargetWalkImpure\\impureName() in pure function AssignTargetWalkImpure\\foreachTarget().',
				49,
			],
		]);
	}

	public function testPureUnlessNonCallable(): void
	{
		$this->analyse([__DIR__ . '/data/pure-unless-non-callable.php'], [
			[
				'Function PureUnlessNonCallable\\maybeCallable() is marked @pure-unless-callable-is-impure for parameter $n, but $n is already a pure callable, so function PureUnlessNonCallable\\maybeCallable() can be marked @phpstan-pure instead.',
				53,
			],
		]);
	}

}
