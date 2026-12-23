<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<TypesAssignedToPropertiesRule>
 */
class TypesAssignedToPropertiesRuleTest extends RuleTestCase
{

	private bool $checkNullables = true;

	private bool $checkUnionTypes = true;

	private bool $checkExplicitMixed = false;

	private bool $checkImplicitMixed = false;

	protected function getRule(): Rule
	{
		return new TypesAssignedToPropertiesRule(
			new RuleLevelHelper(
				self::createReflectionProvider(),
				checkNullables: $this->checkNullables,
				checkThisOnly: false,
				checkUnionTypes: $this->checkUnionTypes,
				checkExplicitMixed: $this->checkExplicitMixed,
				checkImplicitMixed: $this->checkImplicitMixed,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
			new PropertyReflectionFinder(checkUnionReceiverMembers: true, checkStaticAccessThroughStrings: true),
		);
	}

	public function testTypesAssignedToProperties(): void
	{
		$this->analyse([__DIR__ . '/data/properties-assigned-types.php'], [
			[
				'Property PropertiesAssignedTypes\Foo::$stringProperty (string) does not accept int.',
				29,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$intProperty (int) does not accept string.',
				31,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$fooProperty (PropertiesAssignedTypes\Foo) does not accept PropertiesAssignedTypes\Bar.',
				33,
			],
			[
				'Static property PropertiesAssignedTypes\Foo::$staticStringProperty (string) does not accept int.',
				35,
			],
			[
				'Static property PropertiesAssignedTypes\Foo::$staticStringProperty (string) does not accept int.',
				37,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$unionPropertySelf (array<PropertiesAssignedTypes\Foo>|(iterable<PropertiesAssignedTypes\Foo>&PropertiesAssignedTypes\Collection)) does not accept PropertiesAssignedTypes\Foo.',
				44,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$unionPropertySelf (array<PropertiesAssignedTypes\Foo>|(iterable<PropertiesAssignedTypes\Foo>&PropertiesAssignedTypes\Collection)) does not accept array<int, PropertiesAssignedTypes\Bar>.',
				45,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$unionPropertySelf (array<PropertiesAssignedTypes\Foo>|(iterable<PropertiesAssignedTypes\Foo>&PropertiesAssignedTypes\Collection)) does not accept PropertiesAssignedTypes\Bar.',
				46,
			],
			[
				'Property PropertiesAssignedTypes\Ipsum::$parentStringProperty (string) does not accept int.',
				48,
			],
			[
				'Static property PropertiesAssignedTypes\Ipsum::$parentStaticStringProperty (string) does not accept int.',
				50,
			],
			[
				'Property PropertiesAssignedTypes\Foo::$intProperty (int) does not accept string.',
				60,
			],
			[
				'Property PropertiesAssignedTypes\Ipsum::$foo (PropertiesAssignedTypes\Ipsum) does not accept PropertiesAssignedTypes\Bar.',
				143,
			],
			[
				'Static property PropertiesAssignedTypes\Ipsum::$fooStatic (PropertiesAssignedTypes\Ipsum) does not accept PropertiesAssignedTypes\Bar.',
				144,
			],
			[
				'Property PropertiesAssignedTypes\AssignRefFoo::$stringProperty (string) does not accept int.',
				312,
			],
			[
				'Property PropertiesAssignedTypes\PostInc::$foo (int<min, 3>) does not accept int<min, 4>.',
				334,
			],
			[
				'Property PropertiesAssignedTypes\PostInc::$bar (int<3, max>) does not accept int<2, max>.',
				335,
			],
			[
				'Property PropertiesAssignedTypes\PostInc::$foo (int<min, 3>) does not accept int<min, 4>.',
				346,
			],
			[
				'Property PropertiesAssignedTypes\PostInc::$bar (int<3, max>) does not accept int<2, max>.',
				347,
			],
			[
				'Property PropertiesAssignedTypes\ListAssign::$foo (string) does not accept int.',
				360,
			],
			[
				'Property PropertiesAssignedTypes\AppendToArrayAccess::$collection2 (ArrayAccess<int, string>&Countable) does not accept Countable.',
				376,
			],
			[
				'Property PropertiesAssignedTypes\ParamOutAssign::$foo (list<string>) does not accept string.',
				400,
				'string is not a list.',
			],
			[
				'Property PropertiesAssignedTypes\ParamOutAssign::$foo2 (list<list<string>>) does not accept string.',
				410,
				'string is not a list.',
			],
			[
				'Property PropertiesAssignedTypes\ParamOutAssign::$foo2 (list<list<string>>) does not accept non-empty-list<list<string>|string>.',
				415,
				'list<string>|string might not be a list.',
			],
		]);
	}

	public function testBug1216(): void
	{
		$this->analyse([__DIR__ . '/data/bug-1216.php'], [
			[
				'Property Bug1216PropertyTest\Baz::$untypedBar (string) does not accept int.',
				38,
			],
			[
				'Property Bug1216PropertyTest\Baz::$untypedBar (string) does not accept int.',
				46,
			],
			[
				'Property Bug1216PropertyTest\Dummy::$foo (Exception) does not accept stdClass.',
				68,
			],
		]);
	}

	public function testTypesAssignedToPropertiesExpressionNames(): void
	{
		$this->analyse([__DIR__ . '/data/properties-from-array-into-object.php'], [
			[
				'Property PropertiesFromArrayIntoObject\Foo::$lall (int) does not accept string.',
				42,
			],
			[
				'Property PropertiesFromArrayIntoObject\Foo::$lall (int) does not accept string.',
				54,
			],
			[
				'Property PropertiesFromArrayIntoObject\Foo::$test (int|null) does not accept stdClass.',
				66,
			],
			[
				'Property PropertiesFromArrayIntoObject\Foo::$lall (int) does not accept string.',
				69,
			],
			[
				'Property PropertiesFromArrayIntoObject\Foo::$foo (string) does not accept float|int|string.',
				97,
			],
			[
				'Property PropertiesFromArrayIntoObject\Foo::$lall (int) does not accept string.',
				110,
			],
			[
				'Property PropertiesFromArrayIntoObject\FooBar::$foo (string) does not accept float.',
				147,
			],
		]);
	}

	public function testTypesAssignedToStaticPropertiesExpressionNames(): void
	{
		$this->analyse([__DIR__ . '/data/properties-from-array-into-static-object.php'], [
			[
				'Static property PropertiesFromArrayIntoStaticObject\Foo::$lall (stdClass|null) does not accept string.',
				29,
			],
			[
				'Static property PropertiesFromArrayIntoStaticObject\Foo::$foo (string) does not accept float.',
				36,
			],
			[
				'Static property PropertiesFromArrayIntoStaticObject\FooBar::$foo (string) does not accept float.',
				72,
			],
		]);
	}

	public function testBug3777(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3777.php'], [
			[
				'Property Bug3777\Bar::$foo (Bug3777\Foo<stdClass>) does not accept Bug3777\Fooo<object>.',
				58,
			],
			[
				'Property Bug3777\Ipsum::$ipsum (Bug3777\Lorem<stdClass, Exception>) does not accept Bug3777\Lorem<Exception, stdClass>.',
				95,
			],
			[
				'Property Bug3777\Ipsum2::$ipsum2 (Bug3777\Lorem2<stdClass, Exception>) does not accept Bug3777\Lorem2<Exception, Exception>.',
				131,
			],
			[
				'Property Bug3777\Ipsum3::$ipsum3 (Bug3777\Lorem3<stdClass, Exception>) does not accept Bug3777\Lorem3<Exception, stdClass>.',
				168,
			],
		]);

		$this->analyse([__DIR__ . '/data/bug-3777-static.php'], [
			[
				'Static property Bug3777Static\Bar::$foo (Bug3777Static\Foo<stdClass>) does not accept Bug3777Static\Fooo<object>.',
				58,
			],
			[
				'Static property Bug3777Static\Ipsum::$ipsum (Bug3777Static\Lorem<stdClass, Exception>) does not accept Bug3777Static\Lorem<Exception, stdClass>.',
				95,
			],
			[
				'Static property Bug3777Static\Ipsum2::$ipsum2 (Bug3777Static\Lorem2<stdClass, Exception>) does not accept Bug3777Static\Lorem2<Exception, Exception>.',
				131,
			],
			[
				'Static property Bug3777Static\Ipsum3::$ipsum3 (Bug3777Static\Lorem3<stdClass, Exception>) does not accept Bug3777Static\Lorem3<Exception, stdClass>.',
				168,
			],
		]);
	}

	public function testAppendendArrayKey(): void
	{
		$this->analyse([__DIR__ . '/../Arrays/data/appended-array-key.php'], [
			[
				'Property AppendedArrayKey\Foo::$intArray (array<int, mixed>) does not accept array<int|string, mixed>.',
				28,
			],
			[
				'Property AppendedArrayKey\Foo::$intArray (array<int, mixed>) does not accept array<int|string, mixed>.',
				30,
			],
			[
				'Property AppendedArrayKey\Foo::$stringArray (array<string, mixed>) does not accept array<int|string, mixed>.',
				31,
			],
			[
				'Property AppendedArrayKey\Foo::$stringArray (array<string, mixed>) does not accept array<int|string, mixed>.',
				33,
			],
			[
				'Property AppendedArrayKey\Foo::$stringArray (array<string, mixed>) does not accept array<int|string, mixed>.',
				38,
			],
			[
				'Property AppendedArrayKey\Foo::$stringArray (array<string, mixed>) does not accept array<int|string, mixed>.',
				46,
			],
			[
				'Property AppendedArrayKey\MorePreciseKey::$test (array<1|2|3, string>) does not accept non-empty-array<int, string>.',
				80,
			],
			[
				'Property AppendedArrayKey\MorePreciseKey::$test (array<1|2|3, string>) does not accept non-empty-array<1|2|3|4, string>.',
				85,
			],
		]);
	}

	public function testBug5372Two(): void
	{
		$this->analyse([__DIR__ . '/../Arrays/data/bug-5372_2.php'], []);
	}

	public function testBug5447(): void
	{
		$this->analyse([__DIR__ . '/../Arrays/data/bug-5447.php'], []);
	}

	public function testAppendedArrayItemType(): void
	{
		$this->analyse(
			[__DIR__ . '/../Arrays/data/appended-array-item.php'],
			[
				[
					'Property AppendedArrayItem\Foo::$integers (array<int>) does not accept array<int|string>.',
					18,
				],
				[
					'Property AppendedArrayItem\Foo::$callables (array<callable(): mixed>) does not accept non-empty-array<array{1, 2, 3}|(callable(): mixed)>.',
					20,
				],
				[
					'Property AppendedArrayItem\Foo::$callables (array<callable(): mixed>) does not accept non-empty-array<array{\'AppendedArrayItem\\\\Foo\', \'classMethod\'}|(callable(): mixed)>.',
					23,
				],
				[
					'Property AppendedArrayItem\Foo::$callables (array<callable(): mixed>) does not accept non-empty-array<array{\'Foo\', \'Hello world\'}|(callable(): mixed)>.',
					25,
				],
				[
					'Property AppendedArrayItem\Foo::$integers (array<int>) does not accept array<int|string>.',
					27,
				],
				[
					'Property AppendedArrayItem\Foo::$integers (array<int>) does not accept array<int|string>.',
					32,
				],
				[
					'Property AppendedArrayItem\Bar::$stringCallables (array<callable(): string>) does not accept non-empty-array<(callable(): string)|(Closure(): 1)>.',
					45,
				],
				[
					'Property AppendedArrayItem\Baz::$staticProperty (array<AppendedArrayItem\Lorem>) does not accept array<AppendedArrayItem\Baz|AppendedArrayItem\Lorem>.',
					79,
				],
			],
		);
	}

	public function testBug5804(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5804.php'], [
			[
				'Property Bug5804\Blah::$value (array<int>|null) does not accept array<int|string>.',
				12,
			],
			[
				'Property Bug5804\Blah::$value (array<int>|null) does not accept array<Bug5804\Blah|int>.',
				17,
			],
		]);
	}

	public function testBug6286(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6286.php'], [
			[
				'Property Bug6286\HelloWorld::$details (array{name: string, age: int}) does not accept array{name: string, age: \'Forty-two\'}.',
				19,
				"Offset 'age' (int) does not accept type string.",
			],
			[
				"Property Bug6286\HelloWorld::\$nestedDetails (array<array{name: string, age: int}>) does not accept non-empty-array<array{name: 'Bilbo Baggins', age: 'Eleventy-one'}|array{name: string, age: int}>.",
				22,
				"Offset 'age' (int) does not accept type string.",
			],
		]);
	}

	public function testBug4906(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4906.php'], []);
	}

	public function testBug4910(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4910.php'], []);
	}

	public function testBug3703(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3703.php'], [
			[
				'Property Bug3703\Foo::$bar (array<string, array<string, array<int>>>) does not accept array<string, array<string, array<int|string>>>.',
				15,
			],
			[
				'Property Bug3703\Foo::$bar (array<string, array<string, array<int>>>) does not accept array<string, array<string, array<int|string>|int>>.',
				18,
			],
			[
				'Property Bug3703\Foo::$bar (array<string, array<string, array<int>>>) does not accept array<string, array<string, array<int>>|string>.',
				21,
			],
		]);
	}

	public function testBug6333(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6333.php'], []);
	}

	public function testBug3339(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3339.php'], []);
	}

	public function testBug5336(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5336.php'], []);
	}

	public function testBug6117(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6117.php'], []);
	}

	public function testGenericObjectWithUnspecifiedTemplateTypes(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/generic-object-unspecified-template-types.php'], [
			[
				'Property GenericObjectUnspecifiedTemplateTypes\Bar::$ints (GenericObjectUnspecifiedTemplateTypes\ArrayCollection<int, int>) does not accept GenericObjectUnspecifiedTemplateTypes\ArrayCollection<int, \'bar\'|\'foo\'>.',
				67,
			],
		]);
	}

	public function testGenericObjectWithUnspecifiedTemplateTypesLevel8(): void
	{
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/generic-object-unspecified-template-types.php'], [
			[
				'Property GenericObjectUnspecifiedTemplateTypes\Bar::$ints (GenericObjectUnspecifiedTemplateTypes\ArrayCollection<int, int>) does not accept GenericObjectUnspecifiedTemplateTypes\ArrayCollection<int, \'bar\'|\'foo\'>.',
				67,
			],
		]);
	}

	public function testBug5382(): void
	{
		$this->checkExplicitMixed = false;
		$this->analyse([__DIR__ . '/data/bug-5382.php'], []);
	}

	public function testBug6757(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-6757.php'], []);
	}

	public function testBug4526(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-4526.php'], []);
	}

	public function testBug7200(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7200.php'], []);
	}

	public function testBug4680(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-4680.php'], []);
	}

	public function testBug3383(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-3383.php'], []);
	}

	public function testBug6356(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-6356.php'], []);
	}

	public function testBug6356b(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-6356b.php'], [
			[
				'Property Bug6356b\HelloWorld2::$details (array{name: string, age: int}) does not accept array{name: string, age: \'Forty-two\'}.',
				19,
				"Offset 'age' (int) does not accept type string.",
			],
			[
				'Property Bug6356b\HelloWorld2::$nestedDetails (array<array{name: string, age: int}>) does not accept non-empty-array<array{name: \'Bilbo Baggins\', age: \'Eleventy-one\'}|array{name: string, age: int}>.',
				21,
				"Offset 'age' (int) does not accept type string.",
			],
			[
				'Property Bug6356b\HelloWorld2::$nestedDetails (array<array{name: string, age: int}>) does not accept non-empty-array<array{name: string, age: \'Twelve\'|int}>.',
				26,
				"Offset 'age' (int) does not accept type int|string.",
			],
			[
				'Property Bug6356b\HelloWorld2::$nestedDetails (array<array{name: string, age: int}>) does not accept non-empty-array<array{age: \'Eleventy-one\'|\'Five\'|\'Twelve\'|int, name: \'nothing\'}|array{name: string, age: int}>.',
				29,
				"Offset 'age' (int) does not accept type int|string.",
			],
		]);
	}

	public function testIntegerRangesAndConstants(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/int-ranges-and-constants.php'], [
			[
				'Property IntegerRangesAndConstants\HelloWorld::$i (0|1|3) does not accept int<0, 3>.',
				17,
			],
			[
				'Property IntegerRangesAndConstants\HelloWorld::$x (int<0, 3>) does not accept 0|1|2|3|string.',
				42,
			],
			[
				'Property IntegerRangesAndConstants\HelloWorld::$x (int<0, 3>) does not accept 0|1|2|3|bool.',
				43,
			],
			[
				'Property IntegerRangesAndConstants\HelloWorld::$x (int<0, 3>) does not accept 0|1|3|bool.',
				44,
			],
			[
				'Property IntegerRangesAndConstants\HelloWorld::$x (int<0, 3>) does not accept 0|1|3|4.',
				45,
			],
		]);
	}

	public function testBug3311b(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-3311b.php'], [
			[
				'Property Bug3311b\Foo::$bar (list<string>) does not accept non-empty-array<int<0, max>, string>.',
				16,
				'non-empty-array<int<0, max>, string> might not be a list.',
			],
		]);
	}

	public function testBug7789(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7789.php'], []);
	}

	public function testBug9131(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-9131.php'], []);
	}

	public function testBug8222(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8222.php'], []);
	}

	public function testWritingReadonlyProperty(): void
	{
		$this->analyse([__DIR__ . '/data/writing-to-read-only-properties.php'], [
			[
				'Property WritingToReadOnlyProperties\Foo::$usualProperty (int) does not accept string.',
				24,
			],
			[
				'Property WritingToReadOnlyProperties\Foo::$usualProperty (int) does not accept string.',
				34,
			],
		]);
	}

	public function testBug8190(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8190.php'], []);
	}

	public function testBug8074(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8074.php'], []);
	}

	public function testBug7087(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7087.php'], []);
	}

	public function testUnset(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/property-type-after-unset.php'], [
			[
				'Property PropertyTypeAfterUnset\Foo::$nonEmpty (non-empty-array<int>) does not accept array<int>.',
				19,
				'array<int> might be empty.',
			],
			[
				'Property PropertyTypeAfterUnset\Foo::$listProp (list<int>) does not accept array<int<0, max>, int>.',
				20,
				'array<int<0, max>, int> might not be a list.',
			],
			[
				'Property PropertyTypeAfterUnset\Foo::$nestedListProp (array<list<int>>) does not accept array<array<int<0, max>, int>>.',
				21,
				'array<int<0, max>, int> might not be a list.',
			],
		]);
	}

	public function testGenericsInCallableInConstructor(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/generics-in-callable-in-constructor.php'], []);
	}

	public function testBug10686(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10686.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11275(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11275.php'], [
			[
				'Property Bug11275\D::$b (list<Bug11275\B>) does not accept array<int<0, max>|string, Bug11275\B>.',
				50,
				'array<int<0, max>|string, Bug11275\B> might not be a list.',
			],
		]);
	}

	public function testBug11617(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11617.php'], [
			[
				'Property Bug11617\HelloWorld::$params (array<string, string>) does not accept array<int|string, array<mixed>|string>.',
				14,
			],
			[
				'Property Bug11617\HelloWorld::$params (array<string, string>) does not accept array<int|string, array<mixed>|string>.',
				16,
			],
			[
				'Property Bug11617\HelloWorld::$params (array<string, string>) does not accept array<int|string, array<mixed>|string>.',
				21,
			],
		]);
	}

	public function testBug4174(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-4174.php'], []);
	}

	public function testBug12131(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-12131.php'], [
			[
				'Property Bug12131\Test::$array (non-empty-list<int>) does not accept non-empty-array<int<0, max>, int>.',
				29,
				'non-empty-array<int<0, max>, int> might not be a list.',
			],
		]);
	}

	public function testBug6398(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-6398.php'], []);
	}

	public function testBug6571(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-6571.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug12565(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-12565.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testShortBodySetHook(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/short-set-property-hook-assign.php'], [
			[
				'Property ShortSetPropertyHookAssign\Foo::$i (int) does not accept string.',
				9,
			],
			[
				'Property ShortSetPropertyHookAssign\Foo::$s (non-empty-string) does not accept \'\'.',
				18,
			],
			[
				'Property ShortSetPropertyHookAssign\GenericFoo<T of ShortSetPropertyHookAssign\Foo>::$a (T of ShortSetPropertyHookAssign\Foo) does not accept ShortSetPropertyHookAssign\Foo.',
				36,
				'Type ShortSetPropertyHookAssign\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property ShortSetPropertyHookAssign\GenericFoo<T of ShortSetPropertyHookAssign\Foo>::$b (T of ShortSetPropertyHookAssign\Foo) does not accept ShortSetPropertyHookAssign\Foo.',
				50,
				'Type ShortSetPropertyHookAssign\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property ShortSetPropertyHookAssign\GenericFoo<T of ShortSetPropertyHookAssign\Foo>::$c (T of ShortSetPropertyHookAssign\Foo) does not accept ShortSetPropertyHookAssign\Foo.',
				59,
				'Type ShortSetPropertyHookAssign\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHooks(): void
	{
		$this->analyse([__DIR__ . '/data/assign-hooked-properties.php'], [
			[
				'Property AssignHookedProperties\Foo::$i (int) does not accept array<string>|int.',
				11,
			],
			[
				'Property AssignHookedProperties\Foo::$j (int) does not accept array<string>|int.',
				19,
			],
			[
				'Property AssignHookedProperties\Foo::$i (array<string>|int) does not accept array<int, int>.',
				27,
			],
			[
				'Property AssignHookedProperties\FooGenerics<int>::$a (int) does not accept string.',
				52,
			],
			[
				'Property AssignHookedProperties\FooGenerics<T>::$a (T) does not accept int.',
				61,
				'Type int is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property AssignHookedProperties\FooGenericsParam<T>::$a (array<T>) does not accept array<T>|int.',
				76,
			],
			[
				'Property AssignHookedProperties\FooGenericsParam<int>::$a (array<int>|int) does not accept array<int, string>.',
				91,
			],
		]);
	}

	public function testBug13093c(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13093c.php'], []);
	}

	public function testBug13093d(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13093d.php'], []);
	}

	public function testBug8825(): void
	{
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8825.php'], []);
	}

	public function testBug7844(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7844.php'], []);
	}

	public function testBug7844b(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7844b.php'], []);
	}

	public function testBug12675(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12675.php'], []);
	}

	public function testBug11171(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11171.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug8282(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8282.php'], []);
	}

	public function testBug7824(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7824.php'], []);
	}

	public function testBug13438(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438.php'], [
			[
				'Property Bug13438\Test::$queue (non-empty-list<int>) does not accept list<int>.',
				20,
				'list<int> might be empty.',
			],
			[
				'Property Bug13438\Test::$queue (non-empty-list<int>) does not accept list<int>.',
				26,
				'list<int> might be empty.',
			],
		]);
	}

	public function testBug13438b(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438b.php'], [
			[
				'Property Bug13438b\Test::$queue (non-empty-list<int>) does not accept list<int>.',
				20,
				'list<int> might be empty.',
			],
			[
				'Property Bug13438b\Test::$queue (non-empty-list<int>) does not accept list<int>.',
				26,
				'list<int> might be empty.',
			],

		]);
	}

	public function testBug13438c(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438c.php'], []);
	}

	public function testBug13438d(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438d.php'], [
			[
				'Property Bug13438d\Test::$queue (array{}) does not accept array{1}.',
				18,
			],
		]);
	}

	public function testBug13438e(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438e.php'], [
			[
				'Property Bug13438e\Test::$queue (array{}) does not accept array{1}.',
				18,
			],
		]);
	}

	public function testBug7880(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7880.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug7880b(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7880b.php'], []);
	}

	public function testBug13438f(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13438f.php'], [
			[
				'Property Bug13438f\Test::$queue (array<int, non-empty-list<int>>) does not accept non-empty-array<int, list<int>>.',
				20,
				'list<int> might be empty.',
			],
			[
				'Property Bug13438f\Test::$queue (array<int, non-empty-list<int>>) does not accept non-empty-array<int, list<int>>.',
				25,
				'list<int> might be empty.',
			],
		]);
	}

	public function testBug2888(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-2888.php'], [
			[
				'Property Bug2888\MyClass::$prop (array<int>) does not accept array<int|string>.',
				17,
			],
			[
				'Property Bug2888\MyClass::$prop (array<int>) does not accept array<int|string>.',
				18,
			],
			[
				'Property Bug2888\MyClass::$prop (array<int>) does not accept array<int|string>.',
				26,
			],
		]);
	}

	public function testBug11241b(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11241b.php'], [
			[
				'Property Bug11241b\HelloWorld::$property1 (bool) does not accept string.',
				14,
			],
		]);
	}

	public function testBug11777(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-11777.php'], []);
	}

	public function testBug13035(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13035.php'], []);
	}

	public function testBug7912(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-7912.php'], [
			[
				'Property Bug7912\A::$has (int<0, 1>) does not accept 999.',
				35,
			],
		]);
	}

	public function testBug9384(): void
	{
		$this->checkExplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-9384.php'], [
			[
				'Static property Bug9384\Deprecation::$type (int<0, 3>) does not accept 10|11.',
				21,
			],
		]);
	}

	public function testBug13654(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13654.php'], []);
	}

	public function testBug14150(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-14150.php'], [
			[
				'Property Bug14150Properties\HelloWorld::$x (int) does not accept null.',
				20,
			],
			[
				'Property Bug14150Properties\HelloWorld::$x (int) does not accept null.',
				27,
			],
		]);
	}

	#[RequiresPhp('>= 8.5.0')]
	public function testCloneWith(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/types-assigned-to-property-clone-with.php'], [
			[
				'Property TypesAssignedToPropertyCloneWith\Foo::$i (int) does not accept string.',
				21,
			],
			[
				'Property TypesAssignedToPropertyCloneWith\Foo::$j (string) does not accept int.',
				21,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug12250(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12250.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug12688(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-12688.php'], []);
	}

	public function testBug4525(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4525.php'], []);
	}

	public function testBug5298(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5298.php'], [
			[
				'Property Bug5298\WorldProviderManager::$providers (array<string, Bug5298\WorldProviderManagerEntry<Bug5298\WorldProvider>>) does not accept non-empty-array<string, Bug5298\WorldProviderManagerEntry<Bug5298\WorldProvider>|Bug5298\WorldProviderManagerEntry<T of Bug5298\WorldProvider>>.',
				37,
				'Template type TWorldProvider on class Bug5298\WorldProviderManagerEntry is not covariant. Learn more: <fg=cyan>https://phpstan.org/blog/whats-up-with-template-covariant</>',
			],
		]);
	}

	public function testBug10924(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/bug-10924.php'], []);
	}

	public function testBug10749(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10749.php'], []);
	}

	public function testBug13114(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13114.php'], [
			[
				'Property Bug13114Property\\Holder::$implicit (non-empty-list&callable(): mixed) does not accept array{Bug13114Property\\C, \'h\'}.',
				20,
			],
			[
				'Property Bug13114Property\\Holder::$explicit (non-empty-list<mixed>&callable(): mixed) does not accept array{Bug13114Property\\C, \'h\'}.',
				21,
			],
			[
				'Property Bug13114Property\\Holder::$implicit (non-empty-list&callable(): mixed) does not accept 42.',
				22,
				"\u{2022} 42 is not a list.\n\u{2022} 42 is empty.",
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug8441(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-8441.php'], [
			[
				'Property Bug8441Properties\\TestNonNullableParam::$collection (Bug8441Properties\\CollectionWithNonNullableParam<int>) does not accept Bug8441Properties\\CollectionWithNonNullableParam<null>.',
				44,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15166(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15166.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15235(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15235.php'], []);
	}

	public function testBug6732(): void
	{
		$this->analyse([__DIR__ . '/data/bug-6732.php'], [
			[
				'Property Bug6732\Foo::$strings (Bug6732\ArrayCollection<int, string>) does not accept Bug6732\ArrayCollection<int, int>.',
				37,
			],
		]);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug13431(): void
	{
		$this->checkExplicitMixed = true;
		$this->checkImplicitMixed = true;
		$this->analyse([__DIR__ . '/data/bug-13431.php'], []);
	}

	public function testBug13876(): void
	{
		$this->checkNullables = false;
		$this->analyse([__DIR__ . '/data/bug-13876.php'], []);
	}

	public function testBug9096(): void
	{
		$this->checkNullables = false;
		$this->analyse([__DIR__ . '/data/bug-9096.php'], []);
	}

	public function testIntersectionWithTemplateMixed(): void
	{
		$this->analyse([__DIR__ . '/data/intersection-template-mixed-property.php'], [
			[
				'Property IntersectionTemplateMixedProperty\\Foo::$prop (int) does not accept string.',
				20,
			],
			[
				'Static property IntersectionTemplateMixedProperty\\Foo::$staticProp (int) does not accept string.',
				21,
			],
		]);
	}

	public function testBug15228(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15228.php'], [
			[
				'Property Bug15228\\CoalesceAssignDemo::$a (int|null) does not accept string.',
				20,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$a (int|null) does not accept string.',
				26,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				32,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				38,
			],
			[
				'Static property Bug15228\\StaticCoalesceAssignDemo::$a (int|null) does not accept string.',
				60,
			],
			[
				'Static property Bug15228\\StaticCoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				65,
			],
			[
				'Property Bug15228\\OffsetCoalesceAssignDemo::$a (array<string, int>) does not accept array<string, int|string>.',
				80,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$a (int|null) does not accept string.',
				98,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$a (int|null) does not accept string.',
				103,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$r (int<0, 10>) does not accept int<5, 15>.',
				108,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$r (int<0, 10>) does not accept int<5, 15>.',
				113,
			],
		]);
	}

	public function testBug15228WithoutCheckUnionTypes(): void
	{
		$this->checkUnionTypes = false;
		$this->analyse([__DIR__ . '/data/bug-15228.php'], [
			[
				'Property Bug15228\\CoalesceAssignDemo::$a (int|null) does not accept string.',
				20,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$a (int|null) does not accept string.',
				26,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				32,
			],
			[
				'Property Bug15228\\CoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				38,
			],
			[
				'Static property Bug15228\\StaticCoalesceAssignDemo::$a (int|null) does not accept string.',
				60,
			],
			[
				'Static property Bug15228\\StaticCoalesceAssignDemo::$b (list<int>|null) does not accept list<string>.',
				65,
			],
			[
				'Property Bug15228\\OffsetCoalesceAssignDemo::$a (array<string, int>) does not accept array<string, int|string>.',
				80,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$a (int|null) does not accept string.',
				98,
			],
			[
				'Property Bug15228\\OtherAssignOpsDemo::$a (int|null) does not accept string.',
				103,
			],
		]);
	}

	public function testDependentArrays(): void
	{
		$this->analyse([__DIR__ . '/data/dependent-array-accepts.php'], [
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<class-string<DependentArrayAccepts\\Foo>, DependentArrayAccepts\\Foo>.',
				63,
				'• Offset \'DependentArrayAccepts\\\\Bar\' (DependentArrayAccepts\\Bar) does not accept type DependentArrayAccepts\\Baz.' . "\n" . '• Offset class-string<DependentArrayAccepts\\Foo> (DependentArrayAccepts\\Foo) does not accept type DependentArrayAccepts\\Foo: Type DependentArrayAccepts\\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<class-string<DependentArrayAccepts\\Foo>, DependentArrayAccepts\\Foo>.',
				83,
				'Offset class-string<DependentArrayAccepts\\Foo> (DependentArrayAccepts\\Foo) does not accept type DependentArrayAccepts\\Foo: Type DependentArrayAccepts\\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<class-string<DependentArrayAccepts\\Foo>, DependentArrayAccepts\\Foo>.',
				122,
				'Offset class-string<DependentArrayAccepts\\Foo> (DependentArrayAccepts\\Foo) does not accept type DependentArrayAccepts\\Foo: Type DependentArrayAccepts\\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$lists (class-string-map<T of DependentArrayAccepts\\Foo, list<T>>) does not accept non-empty-array<class-string<DependentArrayAccepts\\Foo>, list<DependentArrayAccepts\\Foo>>.',
				160,
				'• Offset \'DependentArrayAccepts\\\\Bar\' (list<DependentArrayAccepts\\Bar>) does not accept type non-empty-list<DependentArrayAccepts\\Bar|DependentArrayAccepts\\Baz>.' . "\n" . '• Offset class-string<DependentArrayAccepts\\Foo> (list<DependentArrayAccepts\\Foo>) does not accept type list<DependentArrayAccepts\\Foo>: Type DependentArrayAccepts\\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$config (array<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>) does not accept non-empty-array<\'host\'|\'port\'|int, float|int|string>.',
				198,
				'Offset \'host\' (string) does not accept type int.',
			],
			[
				'Property DependentArrayAccepts\\Test::$config (array<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>) does not accept non-empty-array<\'host\'|\'port\'|int, float|int|string>.',
				255,
				'Offset 5 (float) does not accept type string.',
			],
			[
				'Property DependentArrayAccepts\\Test::$config (array<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>) does not accept non-empty-array<int|string, float|int|string>.',
				294,
				'Offset int|string (float) does not accept type float|int|string.',
			],
			[
				'Property DependentArrayAccepts\\Test::$shape (array{a: bool, ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}) does not accept array{a: bool, host: 1, ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}.',
				351,
				'Unsealed array value type string does not accept extra offset \'host\' with value type 1.',
			],
			[
				'Property DependentArrayAccepts\\Test::$shape (array{a: bool, ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}) does not accept array{a: bool, 5: \'x\', ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}.',
				389,
				'Unsealed array value type float does not accept extra offset 5 with value type \'x\'.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<string, DependentArrayAccepts\\Baz>.',
				446,
				'Offset \'DependentArrayAccepts\\\\Bar\' (DependentArrayAccepts\\Bar) does not accept type DependentArrayAccepts\\Baz.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<class-string<DependentArrayAccepts\\Foo>, DependentArrayAccepts\\Foo>.',
				466,
				'Offset class-string<DependentArrayAccepts\\Foo> (DependentArrayAccepts\\Foo) does not accept type DependentArrayAccepts\\Foo: Type DependentArrayAccepts\\Foo is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept array<class-string<DependentArrayAccepts\\Bar>, DependentArrayAccepts\\Bar>.',
				486,
				'Offset class-string<DependentArrayAccepts\\Bar> (DependentArrayAccepts\\Bar) does not accept type DependentArrayAccepts\\Bar: Type DependentArrayAccepts\\Bar is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$map (class-string-map<T of DependentArrayAccepts\\Foo, T>) does not accept class-string-map<U of DependentArrayAccepts\\Foo, DependentArrayAccepts\\Foo>.',
				564,
				'Offset class-string<U> (U) does not accept type DependentArrayAccepts\\Foo: Type DependentArrayAccepts\\Foo is not always the same as U. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$lists (class-string-map<T of DependentArrayAccepts\\Foo, list<T>>) does not accept class-string-map<U of DependentArrayAccepts\\Foo, list<DependentArrayAccepts\\Foo>>.',
				603,
				'Offset class-string<U> (list<U>) does not accept type list<DependentArrayAccepts\\Foo>: Type DependentArrayAccepts\\Foo is not always the same as U. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\Test::$config (array<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>) does not accept array{host: 1}.',
				661,
				'Offset \'host\' (string) does not accept type int.',
			],
			[
				'Property DependentArrayAccepts\\Test::$shape (array{a: bool, ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}) does not accept array{a: true, port: \'x\'}.',
				699,
				'Unsealed array value type int does not accept extra offset \'port\' with value type \'x\'.',
			],
			[
				'Property DependentArrayAccepts\\Test::$shape (array{a: bool, ...<K of \'host\'|\'port\'|int, array{host: string, port: int, ...<int, float>}[K]>}) does not accept array{a: true, zzz: \'x\'}.',
				718,
				'Unsealed array key type \'host\'|\'port\'|int does not accept extra key type \'zzz\'.',
			],
			[
				'Property DependentArrayAccepts\\UnsealedKeyTemplates::$shape (array{a: bool, ...<K of string, list<K>>}) does not accept array{a: bool, ...<K of string, list<string>>}.',
				741,
				'Offset K (list<K>) does not accept type list<string>: Type string is not always the same as K. It breaks the contract for some argument types, typically subtypes.',
			],
			[
				'Property DependentArrayAccepts\\UnsealedKeyTemplates::$arr (array<K of string, list<K>>) does not accept array{a: list<\'a\'>, ...<K of string, list<string>>}.',
				743,
				'Offset K (list<K>) does not accept type list<string>: Type string is not always the same as K. It breaks the contract for some argument types, typically subtypes.',
			],
		]);
	}

	public function testBug11404(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11404.php'], []);
	}

	public function testBug8964(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/bug-8964.php'], [
			[
				'Property Bug8964\\Cl::$prop (Closure<T of Bug8964\\Model>(T): void) does not accept Closure(Bug8964\\ModelCountry): void.',
				31,
			],
		]);
	}

	public function testBug15924(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15924.php'], [
			[
				'Property Bug15924\\T::$webUser (Bug15924\\User|false) does not accept Bug15924\\UserInterface.',
				20,
			],
			[
				'Property Bug15924\\T::$key (string) does not accept int<0, max>.',
				27,
			],
			[
				'Property Bug15924\\T::$webUser (Bug15924\\User|false) does not accept Bug15924\\UserInterface.',
				34,
			],
		]);
	}

	public function testUnionReceiverGenericProperty(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-generic-property.php'], [
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\B>::$value (UnionReceiverGenericProperty\\B) does not accept UnionReceiverGenericProperty\\A.',
				32,
			],
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\A>::$value (UnionReceiverGenericProperty\\A) does not accept UnionReceiverGenericProperty\\B.',
				33,
			],
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\A>::$value (UnionReceiverGenericProperty\\A) does not accept UnionReceiverGenericProperty\\B.',
				36,
			],
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\B>::$value (UnionReceiverGenericProperty\\B) does not accept UnionReceiverGenericProperty\\A.',
				55,
			],
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\A>::$value (UnionReceiverGenericProperty\\A) does not accept UnionReceiverGenericProperty\\B.',
				72,
			],
			[
				'Property UnionReceiverGenericProperty\\Box<UnionReceiverGenericProperty\\B>::$value (UnionReceiverGenericProperty\\B) does not accept UnionReceiverGenericProperty\\A.',
				72,
			],
		]);
	}

	public function testBug15998(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15998.php'], [
			[
				'Property Bug15998\\C::$items (array<int|null>) does not accept array<int|string|null>.',
				25,
			],
		]);
	}

	public function testBug16029(): void
	{
		$this->analyse([__DIR__ . '/data/bug-16029.php'], [
			[
				'Static property UnionStatic\\B::$count (string) does not accept int.',
				15,
			],
			[
				'Static property UnionStatic\\C::$items (list<int>|list<string>) does not accept non-empty-list<int|string>.',
				32,
			],
			[
				'Static property UnionStatic\\A::$count (int) does not accept string.',
				46,
			],
			[
				'Static property UnionStatic\\B::$count (string) does not accept int.',
				52,
			],
			[
				'Static property UnionStatic\\B::$count (string) does not accept int.',
				63,
			],
			[
				'Static property UnionStatic\\B::$count (string) does not accept int.',
				65,
			],
			[
				'Static property UnionStatic\\C::$items (list<int>|list<string>) does not accept non-empty-list<int|string>.',
				75,
			],
			[
				'Static property UnionStatic\\A::$count (int) does not accept string.',
				89,
			],
			[
				'Static property UnionStatic\\B::$count (string) does not accept int.',
				102,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug16027(): void
	{
		$this->analyse([__DIR__ . '/data/bug-16027.php'], [
			[
				'Property Bug16027Properties\\A::$n (int) does not accept int|string.',
				35,
			],
			[
				'Property Bug16027Properties\\B::$n (string) does not accept int|string.',
				35,
			],
			[
				'Property Bug16027Properties\\A::$n (int) does not accept int|string.',
				43,
			],
			[
				'Property Bug16027Properties\\B::$n (string) does not accept int|string.',
				43,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testDomTextContent(): void
	{
		$this->analyse([__DIR__ . '/data/dom-text-content.php'], [
			[
				'Property Dom\\Element::$textContent (string|null) does not accept int.',
				14,
			],
		]);
	}

}
