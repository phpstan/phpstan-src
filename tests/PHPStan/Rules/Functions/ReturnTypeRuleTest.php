<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\FunctionReturnTypeCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<ReturnTypeRule>
 */
class ReturnTypeRuleTest extends RuleTestCase
{

	private bool $checkNullables;

	private bool $checkExplicitMixed;

	public static function getComposerAutoloaderProjectPaths(): array
	{
		return [__DIR__ . '/../../Analyser/data/ext-ds-v1-platform'];
	}

	protected function getRule(): Rule
	{
		return new ReturnTypeRule(new FunctionReturnTypeCheck(
			new RuleLevelHelper(
				self::createReflectionProvider(),
				checkNullables: $this->checkNullables,
				checkThisOnly: false,
				checkUnionTypes: true,
				checkExplicitMixed: $this->checkExplicitMixed,
				checkImplicitMixed: false,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
		));
	}

	public function testArrayObjectObjectInput(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/array-object-object-input.php'], []);
	}

	public function testGenericStaticSubclassArguments(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/generic-static-subclass-arguments.php'], [
			[
				'Function GenericStaticSubclassArgumentsRules\\mapToString() should return GenericStaticSubclassArgumentsRules\\IntVec but returns GenericStaticSubclassArgumentsRules\\Coll<string>.',
				51,
			],
			[
				'Function GenericStaticSubclassArgumentsRules\\positives() should return GenericStaticSubclassArgumentsRules\\IntVec but returns GenericStaticSubclassArgumentsRules\\Coll<int<1, max>>.',
				57,
			],
		]);
	}

	public function testTemplateBoundedByTemplate(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/template-bound-subtype.php'], [
			[
				'Function TemplateBoundSubtype\\boundWiderThanTarget() should return T but returns U of int|T.',
				55,
			],
		]);
	}

	public function testTemplateBoundedByTemplateExplicitMixed(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/template-bound-subtype.php'], [
			[
				'Function TemplateBoundSubtype\\downcast() should return U of T but returns T.',
				39,
			],
			[
				'Function TemplateBoundSubtype\\boundWiderThanTarget() should return T but returns U of int|T.',
				55,
			],
		]);
	}

	public function testReturnTypeRule(): void
	{
		require_once __DIR__ . '/data/returnTypes.php';
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/returnTypes.php'], [
			[
				'Function ReturnTypes\returnInteger() should return int but returns string.',
				17,
			],
			[
				'Function ReturnTypes\returnObject() should return ReturnTypes\Bar but returns int.',
				27,
			],
			[
				'Function ReturnTypes\returnObject() should return ReturnTypes\Bar but returns ReturnTypes\Foo.',
				31,
			],
			[
				'Function ReturnTypes\returnChild() should return ReturnTypes\Foo but returns ReturnTypes\OtherInterfaceImpl.',
				50,
			],
			[
				'Function ReturnTypes\returnVoid() with return type void returns null but should not return anything.',
				83,
			],
			[
				'Function ReturnTypes\returnVoid() with return type void returns int but should not return anything.',
				87,
			],
			[
				'Function ReturnTypes\returnFromGeneratorString() should return string but empty return statement found.',
				152,
			],
			[
				'Function ReturnTypes\returnFromGeneratorString() should return string but returns int.',
				155,
			],
			[
				'Function ReturnTypes\returnVoidFromGenerator2() with return type void returns int but should not return anything.',
				173,
			],
			[
				'Function ReturnTypes\returnNever() should never return but return statement found.',
				181,
			],
		]);
	}

	public function testReturnTypeRulePhp70(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/returnTypes-7.0.php'], [
			[
				'Function ReturnTypes\Php70\returnInteger() should return int but empty return statement found.',
				7,
			],
		]);
	}

	public function testIsGenerator(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/is-generator.php'], []);
	}

	public function testBug2568(): void
	{
		require_once __DIR__ . '/data/bug-2568.php';
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-2568.php'], []);
	}

	public function testBug2723(): void
	{
		require_once __DIR__ . '/data/bug-2723.php';
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-2723.php'], [
			[
				'Function Bug2723\baz() should return Bug2723\Bar<Bug2723\Foo<T4>> but returns Bug2723\BarOfFoo<\'hello\'>.',
				55,
			],
		]);
	}

	public function testBug5706(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-5706.php'], []);
	}

	public function testBug5844(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-5844.php'], []);
	}

	public function testBug7218(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-7218.php'], []);
	}

	public function testBug5751(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-5751.php'], []);
	}

	public function testBug3931(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-3931.php'], []);
	}

	public function testBug3801(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-3801.php'], [
			[
				'Function Bug3801\do_foo() should return array{bool, null}|array{null, bool} but returns array{false, true}.',
				17,
				'• Type #1 from the union: Offset 1 (null) does not accept type true.
• Type #2 from the union: Offset 0 (null) does not accept type false.',
			],
			[
				'Function Bug3801\do_foo() should return array{bool, null}|array{null, bool} but returns array{false, false}.',
				21,
				'• Type #1 from the union: Offset 1 (null) does not accept type false.
• Type #2 from the union: Offset 0 (null) does not accept type false.',
			],
		]);
	}

	public function testListWithNullablesChecked(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/return-list-nullables.php'], [
			[
				'Function ReturnListNullables\doFoo() should return array<string>|null but returns list<string|null>.',
				16,
			],
		]);
	}

	public function testListWithNullablesUnchecked(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = false;
		$this->analyse([__DIR__ . '/data/return-list-nullables.php'], []);
	}

	public function testBug6787(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-6787.php'], [
			[
				'Function Bug6787\f() should return T of DateTimeInterface but returns DateTime.',
				11,
				'Type DateTime is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	public function testBug6568(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-6568.php'], [
			[
				'Function Bug6568\test() should return T of array but returns array<mixed, mixed>.',
				12,
				'Type array<mixed, mixed> is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	public function testBug7766(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-7766.php'], [
			[
				"Function Bug7766\problem() should return array<array{id: int, created: DateTimeInterface, updated: DateTimeInterface, valid_from: DateTimeInterface, valid_till: DateTimeInterface, string: string, other_string: string, another_string: string, ...}> but returns array{array{id: 1, created: DateTimeImmutable, updated: DateTimeImmutable, valid_from: DateTimeImmutable, valid_till: DateTimeImmutable, string: 'string', other_string: 'string', another_string: 'string', ...}}.",
				20,
				"Offset 'count' (int<0, max>) does not accept type '4'.",
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug8846(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-8846.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10077(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-10077.php'], [
			[
				'Function Bug10077\mergeMediaQueries() should return list<Bug10077\CssMediaQuery>|null but returns list<Bug10077\MediaQueryMergeResult>.',
				56,
			],
		]);
	}

	public function testBug8683(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-8683.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug7984(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-7984.php'], []);
	}

	public function testBug5594(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-5594.php'], []);
	}

	public function testBug5592(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-5592.php'], []);
	}

	public function testBug10732(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-10732.php'], []);
	}

	public function testBug10960(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-10960.php'], []);
	}

	public function testBug11518(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-11518.php'], []);
	}

	public function testBug8881(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-8881.php'], []);
	}

	public function testBug11126(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-11126.php'], []);
	}

	public function testBug11032(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-11032.php'], []);
	}

	public function testBug11549(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-11549.php'], []);
	}

	public function testBug11301(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-11301.php'], [
			[
				'Function Bug11301\cString() should return array<string, string> but returns array<int, string>.',
				35,
			],
		]);
	}

	public function testBug11917(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-11917.php'], []);
	}

	public function testBug12274(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;

		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-12274.php'], [
			[
				'Function Bug12274\getItemsByModifiedIndex() should return non-empty-list<int> but returns non-empty-array<int<0, max>, int>.',
				36,
				'non-empty-array<int<0, max>, int> might not be a list.',
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug13638(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13638.php'], []);
	}

	public function testBug13484(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;

		$this->analyse([__DIR__ . '/data/bug-13484.php'], []);
	}

	public function testBug9401(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkNullables = true;

		$this->analyse([__DIR__ . '/data/bug-9401.php'], [
			[
				'Function Bug9401\foo() should return list<int<1, max>> but returns list<int<0, max>>.',
				17,
			],
		]);
	}

	public function testBug12973(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-12973.php'], []);
	}

	public function testBug3028(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-3028.php'], [
			[
				'Function Bug3028\run() should return Bug3028\Format<Bug3028\Output> but returns Bug3028\Format<O of Bug3028\Output>.',
				50,
				'Template type O on class Bug3028\Format is not covariant. Learn more: <fg=cyan>https://phpstan.org/blog/whats-up-with-template-covariant</>',
			],
		]);
	}

	public function testBug12397(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-12397.php'], []);
	}

	public function testBug13000(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-13000.php'], []);
	}

	public function testBug14428(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-14428.php'], []);
	}

	public function testBug13565(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13565.php'], [
			[
				'Function Bug13565\x() should return array{name: string} but returns array{name: \'string\', email: Bug13565\NotAString}.',
				11,
				'Sealed array shape does not accept array with extra key \'email\'.',
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13190TemplateGeneric(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		// A raw TemplateType value returned as its generic application must not be a false positive.
		$this->analyse([__DIR__ . '/data/bug-13190-template-generic.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13190(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-13190.php'], [
			[
				'Function Bug13190\inbox() should return Bug13190\Box<T> but returns (Bug13190\Box&T)|Bug13190\Box<T>.',
				51,
			],
			[
				'Function Bug13190\inbox_concrete_impl() should return Bug13190\Box<T> but returns (Bug13190\Box<T>&Bug13190\IntBox)|(Bug13190\IntBox&T).',
				79,
			],
			[
				'Function Bug13190\inbox_concrete_impl() should return Bug13190\Box<T> but returns Bug13190\BoxImpl<Bug13190\Box<T>|T of mixed>.',
				81,
			],
		]);
	}

	public function testBug13114(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13114-return.php'], [
			[
				'Function Bug13114Return\\returnsCallableArray() should return non-empty-list<mixed>&callable(): mixed but returns array{Bug13114Return\\C, \'h\'}.',
				14,
			],
		]);
	}

	public function testBug10419(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-10419.php'], []);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug10290(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-10290.php'], []);
	}

	public function testBug5741(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-5741.php'], []);
	}

	public function testBug8031(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8031.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11507(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11507.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11507b(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11507b.php'], []);
	}

	public function testBug6567(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-6567.php'], [
			[
				'Function Bug6567\add() should return T of int but returns int.',
				11,
				'Type int is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Function Bug6567\testBool() should return T of bool but returns false.',
				27,
				'Type false is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Function Bug6567\testFloat() should return T of float but returns float.',
				36,
				'Type float is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	public function testBug15245(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-15245.php'], [
			[
				'Function Bug15245ReturnType\\setInLastRow() should return non-empty-list<list<int>> but returns non-empty-list<array<int, int>>.',
				24,
				'array<int, int> might not be a list.',
			],
			[
				'Function Bug15245ReturnType\\setInExistingRow() should return list<list<int>> but returns list<array<int, int>>.',
				37,
				'array<int, int> might not be a list.',
			],
		]);
	}

	public function testBug15714(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-15714.php'], [
			[
				'Function Bug15714ReturnType\\returnsFloat() should return T of float but returns float.',
				55,
				'Type float is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Function Bug15714ReturnType\\absolute() should return T of float but returns float.',
				69,
			],
			[
				'Function Bug15714ReturnType\\absolute() should return T of float but returns float.',
				72,
				'Type float is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	public function testBug15789(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-15789.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13394(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-13394.php'], []);
	}

	public function testBug4971(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-4971.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug12646(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-12646.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15873(): void
	{
		$this->checkExplicitMixed = false;
		$this->checkNullables = true;
		$this->analyse([__DIR__ . '/data/bug-15873.php'], [
			[
				'Function Bug15873\\tipOnlyForOffsetNotAccepted() should return array{array<string, mixed>|list<mixed>, list<int>} but returns array{array<string, mixed>|list<mixed>, array<int, int>}.',
				90,
				'Offset 1 (list<int>) does not accept type array<int, int>: array<int, int> might not be a list.',
			],
		]);
	}

	public function testFBound(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/template-f-bound.php'], []);
	}

	public function testTemplateTypeApplication(): void
	{
		$this->checkNullables = true;
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/template-type-application.php'], [
			[
				'Function TemplateTypeApplicationRules\\same() should return TColl<string> but returns TemplateTypeApplicationRules\\Coll<string>.',
				33,
			],
			[
				'Function TemplateTypeApplicationRules\\same() should return TColl<string> but returns TColl<int>.',
				36,
			],
			[
				'Function TemplateTypeApplicationRules\\mappedWrongly() should return TMappable<int> but returns TMappable<string>.',
				96,
			],
		]);
	}

}
