<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<CallToFunctionStatementWithoutSideEffectsRule>
 */
class CallToFunctionStatementWithoutSideEffectsRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new CallToFunctionStatementWithoutSideEffectsRule(self::createReflectionProvider());
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-statement-no-side-effects.php'], [
			[
				'Call to function sprintf() on a separate line has no effect.',
				13,
			],
			[
				'Call to function var_export() on a separate line has no effect.',
				24,
			],
			[
				'Call to function print_r() on a separate line has no effect.',
				26,
			],
		]);

		if (PHP_VERSION_ID < 80000) {
			return;
		}

		$this->analyse([__DIR__ . '/data/function-call-statement-no-side-effects-8.0.php'], [
			[
				'Call to function var_export() on a separate line has no effect.',
				19,
			],
			[
				'Call to function print_r() on a separate line has no effect.',
				20,
			],
			[
				'Call to function highlight_string() on a separate line has no effect.',
				21,
			],
		]);
	}

	public function testPhpDoc(): void
	{
		require_once __DIR__ . '/data/function-call-statement-no-side-effects-phpdoc-definition.php';
		$this->analyse([__DIR__ . '/data/function-call-statement-no-side-effects-phpdoc.php'], [
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pure1() on a separate line has no effect.',
				8,
			],
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pure2() on a separate line has no effect.',
				9,
			],
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pure3() on a separate line has no effect.',
				10,
			],
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pure4() on a separate line has no effect.',
				11,
			],
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pure5() on a separate line has no effect.',
				12,
			],
			[
				'Call to function FunctionCallStatementNoSideEffectsPhpDoc\pureAndThrowsVoid() on a separate line has no effect.',
				13,
			],
		]);
	}

	public function testBug12224(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12224.php'], []);
	}

	public function testBug11101(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11101.php'], [
			[
				'Call to function array_filter() on a separate line has no effect.',
				12,
			],
			[
				'Call to function array_map() on a separate line has no effect.',
				13,
			],
			[
				'Call to function array_reduce() on a separate line has no effect.',
				14,
			],
			[
				'Call to function array_filter() on a separate line has no effect.',
				15,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testErrorThrows(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-statement-no-side-effects-error-throws.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testThrowExprInCallbackArgument(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-statement-no-side-effects-throw-expr.php'], [
			[
				'Call to function array_map() on a separate line has no effect.',
				21,
			],
		]);
	}

	public function testBug4455(): void
	{
		require_once __DIR__ . '/data/bug-4455.php';
		$this->analyse([__DIR__ . '/data/bug-4455.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPartialFunctionApplication(): void
	{
		$this->analyse([__DIR__ . '/data/partial-function-application-bound-args.php'], [
			[
				'Call to function PartialFunctionApplicationBoundArgsCalls\f() on a separate line has no effect.',
				31,
			],
		]);
	}

	public function testFirstClassCallables(): void
	{
		$this->analyse([__DIR__ . '/data/first-class-callable-function-without-side-effect.php'], [
			[
				'Call to function mkdir() on a separate line has no effect.',
				12,
			],
			[
				'Call to function strlen() on a separate line has no effect.',
				24,
			],
			[
				'Call to function FirstClassCallableFunctionWithoutSideEffect\foo() on a separate line has no effect.',
				36,
			],
			[
				'Call to function FirstClassCallableFunctionWithoutSideEffect\bar() on a separate line has no effect.',
				49,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testPipeOperator(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-without-side-effect-pipe.php'], [
			[
				'Call to function FunctionCallWithoutSideEffectPipe\pureFunc() on a separate line has no effect.',
				28,
			],
		]);
	}

	public function testCallsReadingState(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-reading-state.php'], [
			[
				'Call to function time() on a separate line has no effect.',
				7,
			],
			[
				'Call to function getenv() on a separate line has no effect.',
				8,
			],
			[
				'Call to function date() on a separate line has no effect.',
				9,
			],
			[
				'Call to function call_user_func() on a separate line has no effect.',
				27,
			],
		]);
	}

	public function testAdvancingHandles(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-advancing-handles.php'], [
			[
				'Call to function curl_multi_getcontent() on a separate line has no effect.',
				11,
			],
		]);
	}

	public function testCallbackAfterArrays(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-callback-after-arrays.php'], [
			[
				'Call to function array_udiff() on a separate line has no effect.',
				13,
			],
		]);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testMbstring(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-mbstring.php'], [
			[
				'Call to function mb_strlen() on a separate line has no effect.',
				10,
			],
			[
				'Call to function mb_str_pad() on a separate line has no effect.',
				11,
			],
			[
				'Call to function mb_str_pad() on a separate line has no effect.',
				12,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15355(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15355.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testWarns(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-warns.php'], [
			[
				'Call to function preg_match() on a separate line has no effect.',
				15,
			],
			[
				'Call to function print_r() on a separate line has no effect.',
				22,
			],
			[
				'Call to function var_export() on a separate line has no effect.',
				23,
			],
			[
				'Call to function var_export() on a separate line has no effect.',
				24,
			],
			[
				'Call to function highlight_string() on a separate line has no effect.',
				25,
			],
			[
				'Call to function preg_replace() on a separate line has no effect.',
				29,
			],
			[
				'Call to function preg_filter() on a separate line has no effect.',
				30,
			],
		]);
	}

	public function testSeededRandom(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-seeded-random.php'], [
			[
				'Call to function lcg_value() on a separate line has no effect.',
				26,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testRandomKeys(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-random-keys.php'], [
			[
				'Call to function sodium_crypto_core_ristretto255_random() on a separate line has no effect.',
				8,
			],
			[
				'Call to function sodium_crypto_core_ristretto255_scalar_random() on a separate line has no effect.',
				9,
			],
			[
				'Call to function sodium_crypto_stream_xchacha20_keygen() on a separate line has no effect.',
				10,
			],
		]);
	}

	public function testIntlByReferenceWrites(): void
	{
		$this->analyse([__DIR__ . '/data/function-call-intl-by-ref.php'], [
			[
				'Call to function numfmt_parse() on a separate line has no effect.',
				14,
			],
			[
				'Call to function intltz_get_canonical_id() on a separate line has no effect.',
				16,
			],
		]);
	}

}
