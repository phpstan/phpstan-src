<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NullsafeCheck;
use PHPStan\Rules\ParameterClosureTypeHelper;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<CallCallablesRule>
 */
class CallCallablesRuleTest extends RuleTestCase
{

	private bool $checkExplicitMixed = false;

	private bool $reportMaybes = true;

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$ruleLevelHelper = new RuleLevelHelper(
			$reflectionProvider,
			checkNullables: true,
			checkThisOnly: false,
			checkUnionTypes: true,
			checkExplicitMixed: $this->checkExplicitMixed,
			checkImplicitMixed: false,
			checkBenevolentUnionTypes: false,
			discoveringSymbolsTip: true,
		);
		return new CallCallablesRule(
			new FunctionCallParametersCheck(
				$ruleLevelHelper,
				new NullsafeCheck(),
				new UnresolvableTypeHelper(),
				new PropertyReflectionFinder(checkUnionReceiverMembers: true, checkStaticAccessThroughStrings: true),
				$reflectionProvider,
				self::getContainer()->getByType(ParameterClosureTypeHelper::class),
				checkArgumentTypes: true,
				checkArgumentsPassedByReference: true,
				checkExtraArguments: true,
				checkMissingTypehints: true,
			),
			$ruleLevelHelper,
			$reflectionProvider,
			reportMaybes: $this->reportMaybes,
			checkUnionReceiverMembers: true,
		);
	}

	public function testRule(): void
	{
		$errors = [
			[
				'Trying to invoke string but it might not be a callable.',
				17,
			],
			[
				'Callable \'date\' invoked with 0 parameters, 1-2 required.',
				21,
			],
			[
				'Trying to invoke \'nonexistent\' but it\'s not a callable.',
				25,
			],
			[
				'Parameter #1 $i of callable array{$this(CallCallables\\Foo), \'doBar\'} expects int, string given.',
				33,
			],
			[
				'Callable array{\'CallCallables\\\\Foo\', \'doStaticBaz\'} invoked with 1 parameter, 0 required.',
				39,
			],
			[
				'Callable \'CallCallables\\\\Foo:…\' invoked with 1 parameter, 0 required.',
				41,
			],
			[
				'Call to private method privateFooMethod() of class CallCallables\Foo.',
				52,
			],
			[
				'Closure invoked with 0 parameters, 1-2 required.',
				58,
			],
			[
				'Result of closure (void) is used.',
				59,
			],
			[
				'Closure invoked with 0 parameters, at least 1 required.',
				64,
			],
			[
				'Parameter #1 $i of closure expects int, string given.',
				70,
			],
			[
				'Parameter #1 $str of callable class@anonymous/tests/PHPStan/Rules/Functions/data/callables.php:75 expects string, int given.',
				81,
			],
			[
				'Trying to invoke \'\' but it\'s not a callable.',
				86,
			],
			[
				'Invoking callable on an unknown class CallCallables\Bar.',
				90,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Parameter #1 ...$foo of closure expects CallCallables\Foo, array<CallCallables\Foo> given.',
				106,
			],
			[
				'Trying to invoke CallCallables\Baz but it\'s not a callable.',
				113,
			],
			[
				'Trying to invoke CallCallables\Baz but it might not be a callable.',
				122,
			],
			[
				'Trying to invoke array{object, \'bar\'} but it might not be a callable.',
				140,
			],
			[
				'Closure invoked with 0 parameters, 3 required.',
				155,
			],
			[
				'Closure invoked with 1 parameter, 3 required.',
				156,
			],
			[
				'Closure invoked with 2 parameters, 3 required.',
				157,
			],
			[
				'Trying to invoke array{object, \'yo\'} but it might not be a callable.',
				172,
			],
			[
				'Trying to invoke array{object, \'yo\'} but it might not be a callable.',
				176,
			],
			[
				'Trying to invoke array{\'CallCallables\\\\CallableInForeach\', \'bar\'|\'foo\'} but it might not be a callable.',
				188,
			],
			[
				'Trying to invoke array{\'CallCallables\\\\ConstantArrayUnionCallables\'|\'DateTimeImmutable\', \'doFoo\'} but it might not be a callable.',
				214,
			],
			[
				'Trying to invoke array{\'CallCallables\\\ConstantArrayUnionCallables\', \'doBaz\'|\'doFoo\'} but it might not be a callable.',
				221,
			],
		];

		if (PHP_VERSION_ID >= 80000) {
			$errors[] = [
				'Trying to invoke array{\'CallCallables\\\ConstantArrayUnionCallables\'|\'CallCallables\\\ConstantArrayUnionCallablesTest\', \'doBar\'|\'doFoo\'} but it\'s not a callable.',
				229,
			];
		}

		$this->analyse([__DIR__ . '/data/callables.php'], $errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testNamedArguments(): void
	{
		$this->analyse([__DIR__ . '/data/callables-named-arguments.php'], [
			[
				'Missing parameter $j (int) in call to closure.',
				14,
			],
			[
				'Unknown parameter $i in call to callable callable(int, int): void.',
				23,
			],
			[
				'Missing parameter $ (int) in call to callable callable(int, int): void.',
				23,
			],
			[
				'Missing parameter $j (int) in call to callable callable(int, int): void.',
				24,
			],
			[
				'Unknown parameter $z in call to callable callable(int, int): void.',
				25,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testNamedArgumentsOfMultiVariantFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/callables-named-arguments-multi-variant.php'], [
			[
				'Callable (Closure(): int)|(Closure(int, int): int) invoked with 1 parameter, 2 required.',
				7,
			],
			[
				'Argument #2 ($close) must be passed explicitly, because the default value is not known.',
				11,
			],
			[
				'Callable (Closure<TV of mixed, TK of mixed>(array<(int&TK)|(string&TK), TV>, array<(int&TK)|(string&TK), TV>, array, array|callable(mixed, mixed): int, array|callable(mixed, mixed): int ...): array<(int&TK)|(string&TK), TV>)|(Closure<TV of mixed, TK of mixed>(array<(int&TK)|(string&TK), TV>, array<(int&TK)|(string&TK), TV>, callable(TV, TV): int): array<(int&TK)|(string&TK), TV>) invoked with 1 parameter, at least 3 required.',
				14,
			],
			[
				'Callable (Closure(string): (PDOStatement|false))|(Closure(string, int, int): (PDOStatement|false))|(Closure(string, int, object): (PDOStatement|false))|(Closure(string, int, string, array): (PDOStatement|false)) invoked with 2 parameters, 3 required.',
				23,
			],
			[
				'Callable (Closure(string): (PDOStatement|false))|(Closure(string, int, int): (PDOStatement|false))|(Closure(string, int, object): (PDOStatement|false))|(Closure(string, int, string, array): (PDOStatement|false)) invoked with 2 parameters, 3 required.',
				26,
			],
			[
				'Callable (Closure(string): (PDOStatement|false))|(Closure(string, int, int): (PDOStatement|false))|(Closure(string, int, object): (PDOStatement|false))|(Closure(string, int, string, array): (PDOStatement|false)) invoked with 2 parameters, 3 required.',
				29,
			],
		]);
	}

	public static function dataBug3566(): array
	{
		return [
			[
				true,
				[
					[
						'Parameter #1 of closure expects int, TMemberType given.',
						29,
					],
				],
			],
			[
				false,
				[],
			],
		];
	}

	/**
	 * @param list<array{0: string, 1: int, 2?: string}> $errors
	 */
	#[DataProvider('dataBug3566')]
	public function testBug3566(bool $checkExplicitMixed, array $errors): void
	{
		$this->checkExplicitMixed = $checkExplicitMixed;
		$this->analyse([__DIR__ . '/data/bug-3566.php'], $errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testRuleWithNullsafeVariant(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/callables-nullsafe.php'], [
			[
				'Parameter #1 $val of closure expects int, int|null given.',
				18,
			],
		]);
	}

	public function testBug1849(): void
	{
		$this->analyse([__DIR__ . '/data/bug-1849.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testFirstClassCallables(): void
	{
		$this->analyse([__DIR__ . '/data/call-first-class-callables.php'], [
			[
				'Unable to resolve the template type T in call to closure',
				14,
				'See: https://phpstan.org/blog/solving-phpstan-error-unable-to-resolve-template-type',
			],
			[
				'Unable to resolve the template type T in call to closure',
				17,
				'See: https://phpstan.org/blog/solving-phpstan-error-unable-to-resolve-template-type',
			],
			[
				'Callable (Closure(): int)|(Closure(int, int): int) invoked with 1 parameter, 2 required.',
				41,
			],
			[
				'Callable (Closure(): int)|(Closure(int, int): int) invoked with 3 parameters, 0-2 required.',
				42,
			],
			[
				'Callable (Closure(mixed, array): bool)|(Closure(mixed, string, string, mixed): bool) invoked with 3 parameters, 4 required.',
				47,
			],
			[
				'Callable (Closure(): int)|(Closure(int, int): int) invoked with 0 parameters, 2 required.',
				49,
			],
			[
				'Callable (Closure(): int)|(Closure(int, int): int) invoked with 1 parameter, 2 required.',
				50,
			],
			[
				'Missing parameter $string (string) in call to callable (Closure(string): (non-empty-string|false))|(Closure(string, string): (non-empty-string|false)).',
				54,
			],
			[
				'Unknown parameter $str in call to callable (Closure(string): (non-empty-string|false))|(Closure(string, string): (non-empty-string|false)).',
				54,
			],
			[
				'Missing parameter $b (string) in call to closure.',
				69,
			],
			[
				'Argument for parameter $a has already been passed.',
				70,
			],
			[
				'Parameter $a of closure expects int, string given.',
				72,
			],
			[
				'Parameter $b of closure expects string, int given.',
				72,
			],
			[
				'Parameter #1 $array of closure is passed by reference, so it expects variables only.',
				76,
			],
		]);
	}

	public function testBug6701(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6701.php'], [
			[
				'Parameter #1 $test of closure expects string|null, int given.',
				14,
			],
			[
				'Parameter #1 $test of closure expects string|null, int given.',
				18,
			],
			[
				'Parameter #1 $test of closure expects string|null, int given.',
				24,
			],
		]);
	}

	public function testStaticCallInFunctions(): void
	{
		$this->analyse([__DIR__ . '/data/static-call-in-functions.php'], []);
	}

	public function testBug5867(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5867.php'], []);
	}

	public function testBug6485(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6485.php'], [
			[
				'Parameter #1 of closure expects never, TBlockType of Bug6485\Block given.',
				33,
			],
		]);
	}

	public function testBug6633(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6633.php'], []);
	}

	public function testBug3818b(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3818b.php'], []);
	}

	public function testBug9594(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9594.php'], []);
	}

	public function testBug9614(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9614.php'], []);
	}

	public function testBug3616(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3616.php'], []);
	}

	public function testBug10814(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10814.php'], [
			[
				'Parameter #1 of closure expects DateTime, DateTimeImmutable given.',
				10,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testPipeOperator(): void
	{
		$this->analyse([__DIR__ . '/data/call-callable-pipe.php'], [
			[
				'Callable \'CallCallablePipe…\' invoked with 1 parameter, 2 required.',
				20,
			],
			[
				'Parameter #1 $i of callable \'CallCallablePipe…\' expects int, string given.',
				24,
			],
			[
				'Parameter #1 $i of callable \'CallCallablePipe…\' expects int, void given.',
				26,
			],
			[
				'Callable \'CallCallablePipe…\' invoked with 1 parameter, 2 required.',
				26,
			],
			[
				'Result of callable \'CallCallablePipe…\' (void) is used.',
				26,
			],
			[
				'Result of callable \'CallCallablePipe…\' (void) is used.',
				28,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testConstantParameterCheckCallables(): void
	{
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/constant-parameter-check-callables.php'], [
			[
				'Constant SORT_REGULAR is not allowed for parameter #2 $flags of closure.',
				10,
			],
		]);
	}

	public function testBug4608(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4608-callables.php'], [
			[
				"Trying to invoke array{class@anonymous/tests/PHPStan/Rules/Functions/data/bug-4608-callables.php:5, 'abc'|'not_abc'} but it might not be a callable.",
				11,
			],
		]);
	}

	public function testBug4510(): void
	{
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-4510.php'], [
			[
				'Trying to invoke array{$this(Bug4510\HelloWorld), string} but it might not be a callable.',
				17,
			],
			[
				'Trying to invoke array{Bug4510\HelloWorld, string} but it might not be a callable.',
				28,
			],
			[
				"Trying to invoke array{'Bug4510\\\HelloWorld', string} but it might not be a callable.",
				47,
			],
			[
				'Trying to invoke array{Bug4510\HelloWorld, string} but it might not be a callable.',
				91,
			],
			[
				'Trying to invoke array{Bug4510\HelloWorld, string} but it might not be a callable.',
				119,
			],
			[
				'Trying to invoke array{Bug4510\HelloWorld, string} but it might not be a callable.',
				134,
			],
		]);
	}

	public function testUnionWithMemberThatIsNotCallable(): void
	{
		$this->reportMaybes = false;
		$this->analyse([__DIR__ . '/data/callable-union-not-callable-member.php'], []);
	}

	public function testMaybeNotCallable(): void
	{
		$errors = [];
		if (PHP_VERSION_ID >= 80000) {
			$errors[] = [
				"Trying to invoke array{'MaybeNotCallable\\\Bar'|\$this(MaybeNotCallable\Bar), 'doFoo'} but it might not be a callable.",
				15,
			];
		}

		$this->analyse([__DIR__ . '/data/maybe-not-callable.php'], $errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13810(): void
	{
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-13810.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11935(): void
	{
		// Below level 9 mixed is compatible with every type argument in both
		// directions - that is how gradual typing works.
		$this->analyse([__DIR__ . '/data/bug-11935.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15251(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/bug-15251.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testClosureSignatureFromUsages(): void
	{
		$this->analyse([__DIR__ . '/data/closure-signature-from-usages.php'], []);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug15285(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15285.php'], []);
	}

	public function testBug15442(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15442.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPartialFunctionApplicationClosureCalls(): void
	{
		$this->analyse([__DIR__ . '/data/partial-function-application-closure-calls.php'], [
			[
				'Missing parameter $d0 (bool) in call to closure.',
				24,
			],
			[
				'Missing parameter $d1 (bool) in call to closure.',
				24,
			],
			[
				'Unknown parameter $d in call to closure.',
				24,
			],
			[
				'Parameter $rest0 of closure expects int, string given.',
				29,
			],
			[
				'Closure invoked with 1 parameter, 2 required.',
				33,
			],
			[
				'Parameter #2 $a of closure expects int, float given.',
				39,
			],
			[
				'Argument for parameter $a has already been bound by the partial function application.',
				46,
			],
			[
				'Argument for parameter $c has already been bound by the partial function application.',
				48,
			],
			[
				'Argument for parameter $x has already been bound by the partial function application.',
				52,
			],
			[
				'Unknown parameter $a in call to closure.',
				56,
			],
			[
				'Argument for parameter $a has already been bound by the partial function application.',
				60,
			],
			[
				'Missing parameter $arguments0 (string) in call to closure.',
				93,
			],
			[
				'Unknown parameter $x in call to closure.',
				93,
			],
			[
				'Parameter #1 $a of closure is passed by reference, so it expects variables only.',
				105,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15235(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/bug-15235.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11935WithCheckExplicitMixed(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11935.php'], [
			[
				'Parameter #1 of callable callable(Bug11935\Inv<A>): Bug11935\Inv<A> expects Bug11935\Inv<A>, Bug11935\Inv<mixed> given.',
				34,
			],
			[
				'Parameter #1 of callable callable(Bug11935\Inv<int>): void expects Bug11935\Inv<int>, Bug11935\Inv<mixed> given.',
				43,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUnknownDefaultValue(): void
	{
		$this->analyse([__DIR__ . '/data/unknown-default-value.php'], [
			[
				'Argument #2 ($filter_value) must be passed explicitly, because the default value is not known.',
				27,
			],
			[
				'Argument #1 ($min) must be passed explicitly, because the default value is not known.',
				28,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUnionReceiverFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-first-class-callable.php'], [
			[
				'Parameter #1 $x of closure expects never, UnionReceiverFirstClassCallable\\Foo given.',
				32,
			],
			[
				'Parameter #2 $y of closure expects never, Closure given.',
				32,
			],
		]);
	}

	public function testBug13400(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/bug-13400.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug12038(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-12038.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15889(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-15889.php'], []);
	}

	public function testBug12448(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12448.php'], [
			[
				'Parameter #1 $bi of callable (Closure(Bug12448\\AI): void)|(Closure(Bug12448\\BI): void) expects Bug12448\\BI, Bug12448\\AI@anonymous/tests/PHPStan/Rules/Functions/data/bug-12448.php:22 given.',
				22,
			],
			[
				'Parameter #1 $ai of callable (Closure(Bug12448\\AI): void)|(Closure(Bug12448\\BI): void) expects Bug12448\\AI, Bug12448\\BI@anonymous/tests/PHPStan/Rules/Functions/data/bug-12448.php:25 given.',
				25,
			],
			[
				'Parameter #1 $ai of callable (Closure(Bug12448\\AI): void)|(Closure(Bug12448\\BI): void) expects Bug12448\\AI, Bug12448\\CI@anonymous/tests/PHPStan/Rules/Functions/data/bug-12448.php:28 given.',
				28,
			],
			[
				'Parameter #1 $bi of callable (Closure(Bug12448\\AI): void)|(Closure(Bug12448\\BI): void) expects Bug12448\\BI, Bug12448\\CI@anonymous/tests/PHPStan/Rules/Functions/data/bug-12448.php:28 given.',
				28,
			],
		]);
	}

	public function testUnionOfCallablesParameter(): void
	{
		$this->analyse([__DIR__ . '/data/union-of-callables-parameter.php'], [
			[
				'Parameter #1 of callable (callable(UnionOfCallablesParameter\\A): void)|(callable(UnionOfCallablesParameter\\B): void) expects UnionOfCallablesParameter\\B, UnionOfCallablesParameter\\A given.',
				18,
			],
			[
				'Parameter #1 of callable (callable(UnionOfCallablesParameter\\A): void)|(callable(UnionOfCallablesParameter\\B): void) expects UnionOfCallablesParameter\\A, UnionOfCallablesParameter\\B given.',
				19,
			],
			[
				'Parameter #1 of callable callable(UnionOfCallablesParameter\\A): void expects UnionOfCallablesParameter\\A, UnionOfCallablesParameter\\B given.',
				22,
			],
			[
				'Parameter #1 of callable (Closure(UnionOfCallablesParameter\\A): void)|(Closure(UnionOfCallablesParameter\\B): void) expects UnionOfCallablesParameter\\B, UnionOfCallablesParameter\\A given.',
				24,
			],
			[
				'Parameter #1 of callable (Closure(UnionOfCallablesParameter\\A): void)|(Closure(UnionOfCallablesParameter\\B): void) expects UnionOfCallablesParameter\\A, UnionOfCallablesParameter\\B given.',
				25,
			],
		]);
	}

}
