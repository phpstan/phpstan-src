<?php declare(strict_types = 1);

namespace PHPStan\Type;

use Bug9006\TestInterface;
use CheckTypeFunctionCall\FinalClassWithMethodExists;
use CheckTypeFunctionCall\FinalClassWithPropertyExists;
use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DynamicProperties\FinalFoo;
use Exception;
use InvalidArgumentException;
use Iterator;
use ObjectShapesAcceptance\ClassWithFooIntProperty;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Fixture\FinalClass;
use PHPStan\Generics\FunctionsAssertType\C;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryDecimalIntegerStringType;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\HasMethodType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\HasPropertyType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateBenevolentUnionType;
use PHPStan\Type\Generic\TemplateBooleanType;
use PHPStan\Type\Generic\TemplateIntersectionType;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateObjectType;
use PHPStan\Type\Generic\TemplateObjectWithoutClassType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursionCallable\Foo;
use SplObjectStorage;
use stdClass;
use Stringable;
use Test\ClassWithNullableProperty;
use Test\ClassWithToString;
use Test\FirstInterface;
use Throwable;
use Traversable;
use function array_map;
use function array_reverse;
use function count;
use function get_class;
use function implode;
use function is_string;
use function sprintf;
use const PHP_VERSION_ID;

class TypeCombinatorTest extends PHPStanTestCase
{

	public static function dataAddNull(): array
	{
		return [
			[
				new MixedType(),
				MixedType::class,
				'mixed',
			],
			[
				new NullType(),
				NullType::class,
				'null',
			],
			[
				new NeverType(),
				NullType::class,
				'null',
			],
			[
				new NeverType(true),
				NullType::class,
				'null',
			],
			[
				new VoidType(),
				UnionType::class,
				'void|null',
			],
			[
				new StringType(),
				UnionType::class,
				'string|null',
			],
			[
				new UnionType([
					new StringType(),
					new IntegerType(),
				]),
				UnionType::class,
				'int|string|null',
			],
			[
				new UnionType([
					new StringType(),
					new IntegerType(),
					new NullType(),
				]),
				UnionType::class,
				'int|string|null',
			],
			[
				new IntersectionType([
					new IterableType(new MixedType(), new StringType()),
					new ObjectType('ArrayObject'),
				]),
				UnionType::class,
				'(ArrayObject&iterable<string>)|null',
			],
			[
				new UnionType([
					new IntersectionType([
						new IterableType(new MixedType(), new StringType()),
						new ObjectType('ArrayObject'),
					]),
					new NullType(),
				]),
				UnionType::class,
				'(ArrayObject&iterable<string>)|null',
			],
		];
	}

	/**
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataAddNull')]
	public function testAddNull(
		Type $type,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$result = TypeCombinator::addNull($type);
		$this->assertSame($expectedTypeDescription, $result->describe(VerbosityLevel::precise()));
		$this->assertInstanceOf($expectedTypeClass, $result);
	}

	/**
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataAddNull')]
	public function testUnionWithNull(
		Type $type,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$result = TypeCombinator::union($type, new NullType());
		$this->assertSame($expectedTypeDescription, $result->describe(VerbosityLevel::precise()));
		$this->assertInstanceOf($expectedTypeClass, $result);
	}

	public static function dataRemoveNull(): array
	{
		$reflectionProvider = self::createReflectionProvider();

		return [
			[
				new MixedType(),
				MixedType::class,
				'mixed',
			],
			[
				new NullType(),
				NeverType::class,
				'*NEVER*',
			],
			[
				new VoidType(),
				VoidType::class,
				'void',
			],
			[
				new StringType(),
				StringType::class,
				'string',
			],
			[
				new UnionType([
					new StringType(),
					new IntegerType(),
					new NullType(),
				]),
				UnionType::class,
				'int|string',
			],
			[
				new UnionType([
					new StringType(),
					new IntegerType(),
				]),
				UnionType::class,
				'int|string',
			],
			[
				new UnionType([
					new IntersectionType([
						new IterableType(new MixedType(), new StringType()),
						new ObjectType('ArrayObject'),
					]),
					new NullType(),
				]),
				IntersectionType::class,
				'ArrayObject&iterable<string>',
			],
			[
				new IntersectionType([
					new IterableType(new MixedType(), new StringType()),
					new ObjectType('ArrayObject'),
				]),
				IntersectionType::class,
				'ArrayObject&iterable<string>',
			],
			[
				new UnionType([
					new ThisType($reflectionProvider->getClass(Exception::class)),
					new NullType(),
				]),
				ThisType::class,
				'$this(Exception)',
			],
			[
				new UnionType([
					new ThisType($reflectionProvider->getClass(Exception::class)),
					new NullType(),
				]),
				ThisType::class,
				'$this(Exception)',
			],
			[
				new UnionType([
					new IterableType(new MixedType(), new StringType()),
					new NullType(),
				]),
				IterableType::class,
				'iterable<string>',
			],
		];
	}

	/**
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataRemoveNull')]
	public function testRemoveNull(
		Type $type,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$result = TypeCombinator::removeNull($type);
		$this->assertSame($expectedTypeDescription, $result->describe(VerbosityLevel::precise()));
		$this->assertInstanceOf($expectedTypeClass, $result);
	}

	public static function dataUnion(): iterable
	{
		yield from [
			[
				[
					new StringType(),
					new NullType(),
				],
				UnionType::class,
				'string|null',
			],
			[
				[
					new MixedType(),
					new IntegerType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new ConstantBooleanType(true),
					new ConstantBooleanType(false),
				],
				BooleanType::class,
				'bool',
			],
			[
				[
					new StringType(),
					new IntegerType(),
				],
				UnionType::class,
				'int|string',
			],
			[
				[
					new UnionType([
						new StringType(),
						new IntegerType(),
					]),
					new StringType(),
				],
				UnionType::class,
				'int|string',
			],
			[
				[
					new UnionType([
						new StringType(),
						new IntegerType(),
					]),
					new ConstantBooleanType(true),
				],
				UnionType::class,
				'int|string|true',
			],
			[
				[
					new UnionType([
						new StringType(),
						new IntegerType(),
					]),
					new NullType(),
				],
				UnionType::class,
				'int|string|null',
			],
			[
				[
					new UnionType([
						new StringType(),
						new IntegerType(),
						new NullType(),
					]),
					new NullType(),
				],
				UnionType::class,
				'int|string|null',
			],
			[
				[
					new UnionType([
						new StringType(),
						new IntegerType(),
					]),
					new StringType(),
				],
				UnionType::class,
				'int|string',
			],
			[
				[
					new IntersectionType([
						new IterableType(new MixedType(), new IntegerType()),
						new ObjectType('ArrayObject'),
					]),
					new StringType(),
				],
				UnionType::class,
				'(ArrayObject&iterable<int>)|string',
			],
			[
				[
					new IntersectionType([
						new IterableType(new MixedType(), new IntegerType()),
						new ObjectType('ArrayObject'),
					]),
					new ArrayType(new MixedType(), new StringType()),
				],
				UnionType::class,
				'array<string>|(ArrayObject&iterable<int>)',
			],
			[
				[
					new UnionType([
						new ConstantBooleanType(true),
						new IntegerType(),
					]),
					new ArrayType(new MixedType(), new StringType()),
				],
				UnionType::class,
				'array<string>|int|true',
			],
			[
				[
					new UnionType([
						new ArrayType(new MixedType(), new ObjectType('Foo')),
						new ArrayType(new MixedType(), new ObjectType('Bar')),
					]),
					new ArrayType(new MixedType(), new MixedType()),
				],
				ArrayType::class,
				'array',
			],
			[
				[
					new IterableType(new MixedType(), new MixedType()),
					new ArrayType(new MixedType(), new StringType()),
				],
				IterableType::class,
				'iterable',
			],
			[
				[
					new IterableType(new MixedType(), new MixedType()),
					new ArrayType(new MixedType(), new MixedType()),
				],
				IterableType::class,
				'iterable',
			],
			[
				[
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<string>',
			],
			[
				[
					new ObjectType('ArrayObject'),
					new ObjectType('ArrayIterator'),
					new ArrayType(new MixedType(), new StringType()),
				],
				UnionType::class,
				'array<string>|ArrayIterator|ArrayObject',
			],
			[
				[
					new ObjectType('ArrayObject'),
					new ObjectType('ArrayIterator'),
					new ArrayType(new MixedType(), new StringType()),
					new ArrayType(new MixedType(), new IntegerType()),
				],
				UnionType::class,
				'array<int|string>|ArrayIterator|ArrayObject',
			],
			[
				[
					new IntersectionType([
						new IterableType(new MixedType(), new IntegerType()),
						new ObjectType('ArrayObject'),
					]),
					new ArrayType(new MixedType(), new IntegerType()),
				],
				UnionType::class,
				'array<int>|(ArrayObject&iterable<int>)',
			],
			[
				[
					new ObjectType('UnknownClass'),
					new ObjectType('UnknownClass'),
				],
				ObjectType::class,
				'UnknownClass',
			],
			[
				[
					new IntersectionType([
						new ObjectType('DateTimeInterface'),
						new ObjectType('Traversable'),
					]),
					new IntersectionType([
						new ObjectType('DateTimeInterface'),
						new ObjectType('Traversable'),
					]),
				],
				IntersectionType::class,
				'DateTimeInterface&Traversable',
			],
			[
				[
					new ObjectType('UnknownClass'),
					new ObjectType('UnknownClass'),
				],
				ObjectType::class,
				'UnknownClass',
			],
			[
				[
					new StringType(),
					new NeverType(),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([
						new ObjectType('ArrayObject'),
						new IterableType(new MixedType(), new StringType()),
					]),
					new NeverType(),
				],
				IntersectionType::class,
				'ArrayObject&iterable<string>',
			],
			[
				[
					new IterableType(new MixedType(), new MixedType()),
					new IterableType(new MixedType(), new StringType()),
				],
				IterableType::class,
				'iterable',
			],
			[
				[
					new IterableType(new MixedType(), new IntegerType()),
					new IterableType(new MixedType(), new StringType()),
				],
				IterableType::class,
				'iterable<int|string>',
			],
			[
				[
					new IterableType(new MixedType(), new IntegerType()),
					new IterableType(new IntegerType(), new StringType()),
				],
				IterableType::class,
				'iterable<int|string>',
			],
			[
				[
					new IterableType(new StringType(), new IntegerType()),
					new IterableType(new IntegerType(), new StringType()),
				],
				IterableType::class,
				'iterable<int|string, int|string>',
			],
			[
				[
					new ArrayType(new MixedType(), new MixedType()),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array',
			],
			[
				[
					new ArrayType(new MixedType(), new IntegerType()),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<int|string>',
			],
			[
				[
					new ArrayType(new MixedType(), new IntegerType()),
					new ArrayType(new IntegerType(), new StringType()),
				],
				ArrayType::class,
				'array<int|string>',
			],
			[
				[
					new ArrayType(new StringType(), new IntegerType()),
					new ArrayType(new IntegerType(), new StringType()),
				],
				ArrayType::class,
				'array<int|string, int|string>',
			],
			[
				[
					new UnionType([
						new StringType(),
						new NullType(),
					]),
					new UnionType([
						new StringType(),
						new NullType(),
					]),
					new UnionType([
						new ObjectType('Unknown'),
						new NullType(),
					]),
				],
				UnionType::class,
				'string|Unknown|null',
			],
			[
				[
					new ObjectType(Foo::class),
					new CallableType(),
				],
				UnionType::class,
				'(callable(): mixed)|RecursionCallable\Foo',
			],
			[
				[
					new IntegerType(),
					new ConstantIntegerType(1),
				],
				IntegerType::class,
				'int',
			],
			[
				[
					new ConstantIntegerType(1),
					new ConstantIntegerType(1),
				],
				ConstantIntegerType::class,
				'1',
			],
			[
				[
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				],
				UnionType::class,
				'1|2',
			],
			[
				[
					new FloatType(),
					new ConstantFloatType(1.0),
				],
				FloatType::class,
				'float',
			],
			[
				[
					new ConstantFloatType(1.0),
					new ConstantFloatType(1.0),
				],
				ConstantFloatType::class,
				'1.0',
			],
			[
				[
					new ConstantFloatType(1.0),
					new ConstantFloatType(2.0),
				],
				UnionType::class,
				'1.0|2.0',
			],
			[
				[
					new StringType(),
					new ConstantStringType('A'),
				],
				StringType::class,
				'string',
			],
			[
				[
					new ConstantStringType('A'),
					new ConstantStringType('A'),
				],
				ConstantStringType::class,
				'\'A\'',
			],
			[
				[
					new ConstantStringType('A'),
					new ConstantStringType('B'),
				],
				UnionType::class,
				'\'A\'|\'B\'',
			],
			[
				[
					new BooleanType(),
					new ConstantBooleanType(true),
				],
				BooleanType::class,
				'bool',
			],
			[
				[
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				],
				ConstantBooleanType::class,
				'true',
			],
			[
				[
					new ConstantBooleanType(false),
					new ConstantBooleanType(false),
				],
				ConstantBooleanType::class,
				'false',
			],
			[
				[
					new ConstantBooleanType(true),
					new ConstantBooleanType(false),
				],
				BooleanType::class,
				'bool',
			],
			[
				[
					new ObjectType(Closure::class),
					new ClosureType([], new MixedType(), false),
				],
				ObjectType::class,
				'Closure',
			],
			[
				[
					new ClosureType([], new MixedType(), false),
					new CallableType(),
				],
				CallableType::class,
				'callable(): mixed',
			],
			[
				// same keys - can remain ConstantArrayType
				[
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
					], [
						new ObjectType(DateTimeImmutable::class),
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
					], [
						new NullType(),
						new StringType(),
					]),
				],
				UnionType::class,
				'array{bar: int, foo: DateTimeImmutable}|array{bar: string, foo: null}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
					], [
						new ObjectType(DateTimeImmutable::class),
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('foo'),
					], [
						new NullType(),
					]),
				],
				UnionType::class,
				'array{bar: int, foo: DateTimeImmutable}|array{foo: null}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
					], [
						new ObjectType(DateTimeImmutable::class),
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
						new ConstantStringType('baz'),
					], [
						new NullType(),
						new StringType(),
						new IntegerType(),
					]),
				],
				UnionType::class,
				'array{bar: int, foo: DateTimeImmutable}|array{bar: string, baz: int, foo: null}',
			],
			[
				[
					new ArrayType(
						new IntegerType(),
						new ObjectType(stdClass::class),
					),
					new ConstantArrayType([
						new ConstantStringType('foo'),
						new ConstantStringType('bar'),
					], [
						new ObjectType(DateTimeImmutable::class),
						new IntegerType(),
					]),
				],
				ArrayType::class,
				'array<\'bar\'|\'foo\'|int, DateTimeImmutable|int|stdClass>',
			],
			[
				[
					new ConstantArrayType([new ConstantIntegerType(0)], [new StringType()]),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<string>',
			],
			[
				[
					new ConstantArrayType([], []),
					new ConstantArrayType([new ConstantIntegerType(0)], [new StringType()]),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<string>',
			],
			[
				[
					new UnionType([new IntegerType(), new StringType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new IntegerType(),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new StringType(),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([IntegerRangeType::fromInterval(null, -1), IntegerRangeType::fromInterval(1, null), new StringType()]),
					new ConstantIntegerType(0),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([IntegerRangeType::fromInterval(1, null), new StringType()]),
					new FloatType(),
				],
				UnionType::class,
				'float|int<1, max>|string',
			],
			[
				[
					new UnionType([new IntegerType(), new StringType(), new FloatType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new UnionType([new StringType(), new FloatType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new UnionType([new IntegerType(), new FloatType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new ConstantStringType('foo'),
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
					new ConstantStringType('baz'),
					new ConstantStringType('lorem'),
				],
				UnionType::class,
				"'bar'|'baz'|'foo'|'lorem'",
			],
			[
				[
					new ConstantStringType('foo'),
					new ConstantStringType('foo'),
					new ConstantStringType('fooo'),
					new ConstantStringType('bar'),
					new ConstantStringType('barr'),
					new ConstantStringType('baz'),
					new ConstantStringType('bazz'),
					new ConstantStringType('lorem'),
					new ConstantStringType('loremm'),
					new ConstantStringType('loremmm'),
				],
				UnionType::class,
				"'bar'|'barr'|'baz'|'bazz'|'foo'|'fooo'|'lorem'|'loremm'|'loremmm'",
			],
			[
				[
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasPropertyType('foo'),
					]),
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasPropertyType('foo'),
					]),
				],
				IntersectionType::class,
				'object&hasProperty(foo)',
			],
			[
				[
					new IntersectionType([
						new ConstantArrayType(
							[
								new ConstantIntegerType(0),
								new ConstantIntegerType(1),
							],
							[
								new ObjectWithoutClassType(),
								new ConstantStringType('foo'),
							],
						),
						new CallableType(),
					]),
					new IntersectionType([
						new ConstantArrayType(
							[
								new ConstantIntegerType(0),
								new ConstantIntegerType(1),
							],
							[
								new ObjectWithoutClassType(),
								new ConstantStringType('foo'),
							],
						),
						new CallableType(),
					]),
				],
				IntersectionType::class,
				'list{object, \'foo\'}&callable(): mixed',
			],
			// Equal-but-distinct array operands must union to the same type as
			// identical ones. Reconstructing the pair through
			// ArrayType::getIterableKeyType() would coerce the subtracted key
			// away and yield plain 'array'.
			[
				[
					new ArrayType(new MixedType(subtractedType: new ConstantStringType('User')), new MixedType()),
					new ArrayType(new MixedType(subtractedType: new ConstantStringType('User')), new MixedType()),
				],
				ArrayType::class,
				'array<mixed~\'User\', mixed>',
			],
			[
				[
					new IntersectionType([new ArrayType(new MixedType(), new MixedType()), new NonEmptyArrayType()]),
					new ConstantArrayType([], []),
				],
				ArrayType::class,
				'array',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
					]),
					new ArrayType(new MixedType(), new MixedType()),
				],
				ArrayType::class,
				'array',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
					]),
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('bar')),
					]),
				],
				IntersectionType::class,
				'non-empty-array',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
					]),
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
						new HasOffsetType(new ConstantStringType('bar')),
					]),
				],
				IntersectionType::class,
				'non-empty-array&hasOffsetValue(\'foo\', mixed)',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
					]),
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetValueType(new ConstantIntegerType(2), new ConstantStringType('foo')),
					]),
				],
				IntersectionType::class,
				'non-empty-array',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new MixedType(subtractedType: new StringType()),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new MixedType(subtractedType: new UnionType([
						new IntegerType(),
						new StringType(),
					])),
				],
				MixedType::class,
				'mixed~int=implicit',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new MixedType(subtractedType: new UnionType([
						new ConstantIntegerType(1),
						new StringType(),
					])),
				],
				MixedType::class,
				'mixed~1=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ConstantIntegerType(2)),
					new MixedType(subtractedType: new UnionType([
						new ConstantIntegerType(1),
						new StringType(),
					])),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new MixedType(subtractedType: new ConstantIntegerType(1)),
				],
				MixedType::class,
				'mixed~1=implicit',
			],
			[
				[
					new MixedType(false),
					new MixedType(subtractedType: new ConstantIntegerType(1)),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new NullType()),
					new UnionType([
						new StringType(),
						new NullType(),
					]),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(),
					new ObjectWithoutClassType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(),
					new ObjectWithoutClassType(new ObjectType('A')),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new ObjectWithoutClassType(new ObjectType('A')),
				],
				MixedType::class,
				'mixed~int=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ObjectType('A')),
					new ObjectWithoutClassType(new ObjectType('A')),
				],
				MixedType::class,
				'mixed~A=implicit',
			],
			[
				[
					new MixedType(subtractedType: new NullType()),
					new NullType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new IntegerType()),
					new IntegerType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ConstantIntegerType(1)),
					new ConstantIntegerType(1),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ObjectType('Exception')),
					new ObjectType('Throwable'),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ObjectType('Exception')),
					new ObjectType('Exception'),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(subtractedType: new ObjectType('Exception')),
					new ObjectType('InvalidArgumentException'),
				],
				MixedType::class,
				'mixed~(Exception~InvalidArgumentException)=implicit',
			],
			[
				[
					new NullType(),
					new MixedType(subtractedType: new NullType()),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(),
					new MixedType(subtractedType: new NullType()),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType('DateTime'),
				],
				UnionType::class,
				'DateTime|T (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType('DateTime'),
				],
				ObjectType::class,
				'DateTime',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
				],
				TemplateType::class,
				'T of DateTime (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'U',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'T of DateTime (function a(), parameter)|U of DateTime (function a(), parameter)',
			],
			'bug6210-1' => [
				[
					new ObjectWithoutClassType(),
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasMethodType('getId'),
					]),
				],
				ObjectWithoutClassType::class,
				'object',
			],
			'bug6210-2' => [
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					new IntersectionType([
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('a'),
							'T',
							null,
							TemplateTypeVariance::createInvariant(),
						),
						new HasMethodType('getId'),
					]),
				],
				TemplateMixedType::class,
				'T (function a(), parameter)=explicit',
			],
			'bug6210-3' => [
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new IntersectionType([
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('a'),
							'T',
							new ObjectWithoutClassType(),
							TemplateTypeVariance::createInvariant(),
						),
						new HasMethodType('getId'),
					]),
				],
				TemplateObjectWithoutClassType::class,
				'T of object (function a(), parameter)',
			],
			'bug6210-4' => [
				[
					new ObjectWithoutClassType(),
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasPropertyType('getId'),
					]),
				],
				ObjectWithoutClassType::class,
				'object',
			],
			'bug6210-5' => [
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					new IntersectionType([
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('a'),
							'T',
							null,
							TemplateTypeVariance::createInvariant(),
						),
						new HasPropertyType('getId'),
					]),
				],
				TemplateMixedType::class,
				'T (function a(), parameter)=explicit',
			],
			'bug6210-6' => [
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new IntersectionType([
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('a'),
							'T',
							new ObjectWithoutClassType(),
							TemplateTypeVariance::createInvariant(),
						),
						new HasPropertyType('getId'),
					]),
				],
				TemplateObjectWithoutClassType::class,
				'T of object (function a(), parameter)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new IntegerType(),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new StringType(),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new IntegerType(),
					new StringType(),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new UnionType([new IntegerType(), new StringType()]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new IntegerType(),
					new StringType(),
					new FloatType(),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new UnionType([new IntegerType(), new StringType(), new FloatType()]),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new UnionType([new ConstantIntegerType(1), new ConstantIntegerType(2)]),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new UnionType([new ConstantIntegerType(1), new ConstantIntegerType(2), new FloatType()]),
				],
				UnionType::class,
				'float|int|string',
			],
			[
				[
					new StringType(),
					new ClassStringType(),
				],
				StringType::class,
				'string',
			],
			[
				[
					new ClassStringType(),
					new ConstantStringType(stdClass::class),
				],
				ClassStringType::class,
				'class-string',
			],
			[
				[
					new ClassStringType(),
					new ConstantStringType('Nonexistent'),
				],
				UnionType::class,
				'\'Nonexistent\'|class-string',
			],
			[
				[
					new ClassStringType(),
					new IntegerType(),
				],
				UnionType::class,
				'class-string|int',
			],
			[
				[
					new ConstantStringType(Exception::class),
					new GenericClassStringType(new ObjectType(Exception::class)),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ClassStringType(),
				],
				ClassStringType::class,
				'class-string',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new StringType(),
				],
				StringType::class,
				'string',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(Exception::class)),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(Throwable::class)),
				],
				GenericClassStringType::class,
				'class-string<Throwable>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(InvalidArgumentException::class)),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(stdClass::class)),
				],
				UnionType::class,
				'class-string<Exception>|class-string<stdClass>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ConstantStringType(Exception::class),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Throwable::class)),
					new ConstantStringType(Exception::class),
				],
				GenericClassStringType::class,
				'class-string<Throwable>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(InvalidArgumentException::class)),
					new ConstantStringType(Exception::class),
				],
				UnionType::class,
				'\'Exception\'|class-string<InvalidArgumentException>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ConstantStringType(stdClass::class),
				],
				UnionType::class,
				'\'stdClass\'|class-string<Exception>',
			],
			[
				[
					new StringType(),
					new IntersectionType([new StringType(), new CallableType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new CallableType()]),
					new ConstantStringType('test_function'),
				],
				UnionType::class,
				'\'test_function\'|callable-string',
			],
			[
				[
					new IntersectionType([new StringType(), new CallableType()]),
					new IntegerType(),
				],
				UnionType::class,
				'callable-string|int',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					IntegerRangeType::fromInterval(2, 5),
				],
				IntegerRangeType::class,
				'int<1, 5>',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 2),
					IntegerRangeType::fromInterval(3, 5),
				],
				IntegerRangeType::class,
				'int<1, 5>',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					IntegerRangeType::fromInterval(7, 9),
				],
				UnionType::class,
				'int<1, 3>|int<7, 9>',
			],
			[
				[
					IntegerRangeType::fromInterval(7, 9),
					IntegerRangeType::fromInterval(1, 3),
				],
				UnionType::class,
				'int<1, 3>|int<7, 9>',
			],
			[
				[
					IntegerRangeType::fromInterval(4, 9),
					IntegerRangeType::fromInterval(16, 81),
					IntegerRangeType::fromInterval(8, 27),
				],
				IntegerRangeType::class,
				'int<4, 81>',
			],
			[
				[
					IntegerRangeType::fromInterval(8, 27),
					IntegerRangeType::fromInterval(4, 6),
					new ConstantIntegerType(7),
					IntegerRangeType::fromInterval(16, 81),
				],
				IntegerRangeType::class,
				'int<4, 81>',
			],
			[
				[
					new IntegerType(),
					IntegerRangeType::fromInterval(null, -1),
					IntegerRangeType::fromInterval(1, null),
				],
				IntegerType::class,
				'int',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new ConstantIntegerType(3),
				],
				IntegerRangeType::class,
				'int<1, 3>',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new ConstantIntegerType(4),
				],
				IntegerRangeType::class,
				'int<1, 4>',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new ConstantIntegerType(5),
				],
				UnionType::class,
				'5|int<1, 3>',
			],
			[
				[
					new UnionType([
						IntegerRangeType::fromInterval(null, 1),
						IntegerRangeType::fromInterval(3, null),
					]),
					new ConstantIntegerType(2),
				],
				IntegerType::class,
				'int',
			],
			[
				[
					new UnionType([
						new ConstantIntegerType(0),
						IntegerRangeType::fromInterval(2, 3),
					]),
					new ConstantIntegerType(1),
				],
				IntegerRangeType::class,
				'int<0, 3>',
			],
			[
				[
					new ConstantIntegerType(1),
					new UnionType([
						new ConstantIntegerType(0),
						IntegerRangeType::fromInterval(2, 3),
					]),
				],
				IntegerRangeType::class,
				'int<0, 3>',
			],
			[
				[
					new UnionType([
						new ConstantIntegerType(0),
						IntegerRangeType::fromInterval(2, 3),
					]),
					new UnionType([
						new ConstantIntegerType(10),
						new ConstantIntegerType(1),
					]),
				],
				UnionType::class,
				'10|int<0, 3>',
			],
			[
				[
					new MixedType(),
					new MixedType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(true),
					new MixedType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(true),
					new MixedType(true),
				],
				MixedType::class,
				'mixed=explicit',
			],
			[
				[
					new GenericObjectType(Variance\Invariant::class, [
						new ObjectType(DateTimeInterface::class),
					]),
					new GenericObjectType(Variance\Invariant::class, [
						new ObjectType(DateTimeInterface::class),
					]),
				],
				GenericObjectType::class,
				'PHPStan\Type\Variance\Invariant<DateTimeInterface>',
			],
			[
				[
					new GenericObjectType(Variance\Invariant::class, [
						new ObjectType(DateTimeInterface::class),
					]),
					new GenericObjectType(Variance\Invariant::class, [
						new ObjectType(DateTime::class),
					]),
				],
				UnionType::class,
				'PHPStan\Type\Variance\Invariant<DateTime>|PHPStan\Type\Variance\Invariant<DateTimeInterface>',
			],
			[
				[
					new GenericObjectType(Variance\Covariant::class, [
						new ObjectType(DateTimeInterface::class),
					]),
					new GenericObjectType(Variance\Covariant::class, [
						new ObjectType(DateTime::class),
					]),
				],
				GenericObjectType::class,
				'PHPStan\Type\Variance\Covariant<DateTimeInterface>',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectWithoutClassType(),
				],
				ObjectWithoutClassType::class,
				'object',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType(stdClass::class),
				],
				UnionType::class,
				'stdClass|T of object (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new MixedType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'K',
						null,
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'K (function a(), parameter)|T (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'K',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'K of object (function a(), parameter)|T of object (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType(Exception::class),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'K',
						new ObjectType(stdClass::class),
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'K of stdClass (function a(), parameter)|T of Exception (function a(), parameter)',
			],
			[
				[
					new ObjectType(DateTimeImmutable::class),
					new ObjectType(DateTimeInterface::class, new ObjectType(DateTimeImmutable::class)),
				],
				ObjectType::class,
				DateTimeInterface::class,
			],
			[
				[
					new StringType(),
					new MixedType(subtractedType: new StringType()),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new ConstantArrayType([], []),
					new ConstantArrayType([
						new ConstantIntegerType(0),
					], [
						new StringType(),
					]),
				],
				UnionType::class,
				'array{}|array{string}',
			],
			[
				[
					new ConstantArrayType([], []),
					new ConstantArrayType([
						new ConstantIntegerType(0),
					], [
						new StringType(),
					], [1], [0]),
				],
				ConstantArrayType::class,
				'array{0?: string}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					], [
						new IntegerType(),
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('c'),
						new ConstantStringType('d'),
					], [
						new IntegerType(),
						new IntegerType(),
					]),
				],
				UnionType::class,
				'array{a: int, b: int}|array{c: int, d: int}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('a'),
					], [
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					], [
						new IntegerType(),
						new IntegerType(),
					]),
				],
				ConstantArrayType::class,
				'array{a: int, b?: int}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					], [
						new IntegerType(),
						new IntegerType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('b'),
						new ConstantStringType('c'),
					], [
						new IntegerType(),
						new IntegerType(),
					]),
				],
				UnionType::class,
				'array{a: int, b: int}|array{b: int, c: int}',
			],
			[
				[
					StaticTypeFactory::falsey(),
					StaticTypeFactory::falsey(),
				],
				UnionType::class,
				'0|0.0|\'\'|\'0\'|array{}|false|null',
			],
			[
				[
					StaticTypeFactory::truthy(),
					StaticTypeFactory::truthy(),
				],
				MixedType::class,
				'mixed~(0|0.0|\'\'|\'0\'|array{}|false|null)=implicit',
			],
			[
				[
					StaticTypeFactory::falsey(),
					StaticTypeFactory::truthy(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					TemplateTypeFactory::create(TemplateTypeScope::createWithFunction('foo'), 'T', new BenevolentUnionType([new IntegerType(), new StringType()]), TemplateTypeVariance::createInvariant()),
				],
				TemplateBenevolentUnionType::class,
				'T of (int|string) (function foo(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(TemplateTypeScope::createWithFunction('foo'), 'T', new BenevolentUnionType([new IntegerType(), new StringType()]), TemplateTypeVariance::createInvariant()),
					new ConstantBooleanType(false),
				],
				UnionType::class,
				'T of (int|string) (function foo(), parameter)|false',
			],
			[
				[
					new ConstantStringType(''),
					new IntersectionType([
						new StringType(),
						new AccessoryNonEmptyStringType(),
					]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new ConstantStringType('0'),
					new IntersectionType([
						new StringType(),
						new AccessoryNonFalsyStringType(),
					]),
				],
				IntersectionType::class,
				'non-empty-string',
			],
			[
				[
					new ConstantStringType(''),
					new IntersectionType([
						new StringType(),
						new AccessoryNonFalsyStringType(),
					]),
				],
				// string would hold '0' too
				UnionType::class,
				"''|non-falsy-string",
			],
			[
				[
					new StringType(),
					new UnionType([
						new ConstantStringType(''),
						new ConstantStringType('0'),
						new ConstantBooleanType(false),
					]),
				],
				UnionType::class,
				'string|false',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
					new UnionType([
						new ConstantStringType(''),
						new ConstantStringType('0'),
						new ConstantBooleanType(false),
					]),
				],
				UnionType::class,
				'string|false',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
					new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
				],
				UnionType::class,
				'literal-string|numeric-string',
			],
			[
				[
					new StringType(),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				UnionType::class,
				'lowercase-string|numeric-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				UnionType::class,
				'literal-string|lowercase-string',
			],
			[
				[
					new StringType(),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				UnionType::class,
				'numeric-string|uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				UnionType::class,
				'literal-string|uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				UnionType::class,
				'lowercase-string|uppercase-string',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('doFoo'),
						'T',
						new UnionType([
							new StringType(),
							new IntegerType(),
							new FloatType(),
							new BooleanType(),
						]),
						TemplateTypeVariance::createInvariant(),
					),
					new NullType(),
				],
				UnionType::class,
				'(T of bool|float|int|string (function doFoo(), parameter))|null',
			],
			[
				[
					new UnionType([
						new ArrayType(new MixedType(), new MixedType()),
						IntegerRangeType::fromInterval(null, -1),
						IntegerRangeType::fromInterval(1, null),
					]),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithClass('Foo'),
						'TCode',
						new UnionType([new ArrayType(new IntegerType(), new IntegerType()), new IntegerType()]),
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'array|int<min, -1>|int<1, max>|(TCode of array<int, int>|int (class Foo, parameter))',
			],
			[
				[
					new UnionType([
						new ArrayType(new MixedType(), new MixedType()),
						new CallableType(),
					]),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithClass('Foo'),
						'TCode',
						new UnionType([new ArrayType(new IntegerType(), new IntegerType()), new IntegerType()]),
						TemplateTypeVariance::createInvariant(),
					),
				],
				UnionType::class,
				'array|(callable(): mixed)|(TCode of array<int, int>|int (class Foo, parameter))',
			],
			[
				[
					new MixedType(),
					new StrictMixedType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new ArrayType(new MixedType(), new StringType()),
					new MixedType(subtractedType: new ArrayType(new MixedType(), new MixedType())),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new StringNeverAcceptingObjectWithToStringType(),
					new StringType(),
				],
				StringType::class,
				'string',
			],
			[
				[
					new StringNeverAcceptingObjectWithToStringType(),
					new StringAlwaysAcceptingObjectWithToStringType(),
				],
				StringAlwaysAcceptingObjectWithToStringType::class,
				'string',
			],
		];

		if (PHP_VERSION_ID < 80100) {
			return;
		}

		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			ObjectType::class,
			'PHPStan\Fixture\TestEnum',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
			],
			UnionType::class,
			'PHPStan\Fixture\AnotherTestEnum::ONE|PHPStan\Fixture\TestEnum',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			],
			UnionType::class,
			'PHPStan\Fixture\TestEnum::ONE|PHPStan\Fixture\TestEnum::TWO',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			],
			ObjectType::class,
			'PHPStan\Fixture\TestEnumInterface',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			ObjectType::class,
			'PHPStan\Fixture\TestEnumInterface',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
			],
			UnionType::class,
			'PHPStan\Fixture\AnotherTestEnum::ONE|PHPStan\Fixture\TestEnumInterface',
		];
		yield [
			[
				new ObjectWithoutClassType(),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			ObjectWithoutClassType::class,
			'object',
		];
		yield [
			[
				new ObjectType('stdClass'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			UnionType::class,
			'PHPStan\Fixture\TestEnum::ONE|stdClass',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
			],
			UnionType::class,
			'PHPStan\Fixture\AnotherTestEnum::ONE|PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new MixedType(subtractedType: IntegerRangeType::fromInterval(17, null)),
				IntegerRangeType::fromInterval(19, null),
			],
			MixedType::class,
			'mixed~int<17, 18>=implicit',
		];

		$reflectionProvider = self::createReflectionProvider();
		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new ThisType($reflectionProvider->getClass(stdClass::class)),
			],
			StaticType::class,
			'static(stdClass)',
		];

		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new ObjectType(stdClass::class),
			],
			ObjectType::class,
			'stdClass',
		];

		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new EnumCaseObjectType(stdClass::class, 'foo'),
			],
			UnionType::class,
			'static(stdClass)|stdClass::foo',
		];

		yield [
			[
				new ThisType($reflectionProvider->getClass(stdClass::class)),
				new EnumCaseObjectType(stdClass::class, 'foo'),
			],
			UnionType::class,
			'$this(stdClass)|stdClass::foo',
		];

		yield [
			[
				new ObjectType('PHPStan\Fixture\ManyCasesTestEnum', new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'B'),
				])),
				new ObjectType('PHPStan\Fixture\ManyCasesTestEnum', new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A')),
			],
			ObjectType::class,
			'PHPStan\Fixture\ManyCasesTestEnum~PHPStan\Fixture\ManyCasesTestEnum::A',
		];

		yield [
			[
				new ObjectType('PHPStan\Fixture\ManyCasesTestEnum', new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'B'),
				])),
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'C'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'D'),
				]),
			],
			ObjectType::class,
			'PHPStan\Fixture\ManyCasesTestEnum~(PHPStan\Fixture\ManyCasesTestEnum::A|PHPStan\Fixture\ManyCasesTestEnum::B)',
		];

		yield [
			[
				new ObjectType('PHPStan\Fixture\ManyCasesTestEnum', new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'B'),
				])),
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'D'),
				]),
			],
			ObjectType::class,
			'PHPStan\Fixture\ManyCasesTestEnum~PHPStan\Fixture\ManyCasesTestEnum::B',
		];

		yield [
			[
				new ThisType(
					$reflectionProvider->getClass(\ThisSubtractable\Foo::class), // phpcs:ignore
					new UnionType([new ObjectType(\ThisSubtractable\Bar::class), new ObjectType(\ThisSubtractable\Baz::class)]), // phpcs:ignore
				),
				new UnionType([
					new IntersectionType([
						new ThisType($reflectionProvider->getClass(\ThisSubtractable\Foo::class)), // phpcs:ignore
						new ObjectType(\ThisSubtractable\Bar::class), // phpcs:ignore
					]),
					new IntersectionType([
						new ThisType($reflectionProvider->getClass(\ThisSubtractable\Foo::class)), // phpcs:ignore
						new ObjectType(\ThisSubtractable\Baz::class), // phpcs:ignore
					]),
				]),
			],
			ThisType::class,
			'$this(ThisSubtractable\Foo)',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonEmptyStringType()),
				TypeCombinator::intersect(new StringType(), new AccessoryNonFalsyStringType()),
			],
			IntersectionType::class,
			'non-empty-string',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonEmptyStringType()),
				new ConstantStringType('0'),
			],
			IntersectionType::class,
			'non-empty-string',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonFalsyStringType()),
				new ConstantStringType('0'),
			],
			IntersectionType::class,
			'non-empty-string',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryLiteralStringType(), new AccessoryNonFalsyStringType()),
				new ConstantStringType('bar'),
				new ConstantStringType('baz'),
				new ConstantStringType('foo'),
			],
			IntersectionType::class,
			'literal-string&non-falsy-string',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryLiteralStringType(), new AccessoryNonEmptyStringType()),
				new ConstantStringType('bar'),
				new ConstantStringType('baz'),
				new ConstantStringType('foo'),
			],
			IntersectionType::class,
			'literal-string&non-empty-string',
		];

		yield [
			[
				new HasOffsetValueType(new ConstantStringType('a'), new ConstantIntegerType(1)),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
			],
			HasOffsetValueType::class,
			'hasOffsetValue(\'a\', int)',
		];

		yield [
			[
				TypeCombinator::intersect(new ArrayType(new MixedType(), new MixedType()), new HasOffsetValueType(new ConstantStringType('a'), new ConstantIntegerType(1))),
				TypeCombinator::intersect(new ArrayType(new MixedType(), new MixedType()), new HasOffsetValueType(new ConstantStringType('a'), new IntegerType())),
			],
			IntersectionType::class,
			'non-empty-array&hasOffsetValue(\'a\', int)',
		];

		yield [
			[
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetValueType(
						new ConstantStringType('a'),
						StaticTypeFactory::falsey(),
					),
				]),
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetValueType(
						new ConstantStringType('a'),
						StaticTypeFactory::truthy(),
					),
				]),
			],
			IntersectionType::class,
			"non-empty-array&hasOffsetValue('a', mixed)",
		];

		yield [
			[
				new IntersectionType([
					new ArrayType(new IntegerType(), new ArrayType(new MixedType(), new MixedType())),
					new HasOffsetValueType(
						new ConstantIntegerType(0),
						new IntersectionType([
							new ArrayType(new MixedType(), new MixedType()),
							new HasOffsetValueType(new ConstantStringType('code'), new ConstantIntegerType(1)),
						]),
					),
				]),
				new IntersectionType([
					new ArrayType(new IntegerType(), new ArrayType(new MixedType(), new MixedType())),
					new HasOffsetValueType(
						new ConstantIntegerType(0),
						new IntersectionType([
							new ArrayType(new MixedType(), new MixedType()),
							new HasOffsetValueType(new ConstantStringType('code'), new MixedType(true, new ConstantIntegerType(1))),
						]),
					),
				]),
			],
			IntersectionType::class,
			"non-empty-array<int, array>&hasOffsetValue(0, non-empty-array&hasOffsetValue('code', mixed))",
		];

		yield [
			[
				new ConstantArrayType(
					[new ConstantStringType('default'), new ConstantStringType('range')],
					[new ObjectType(Foo::class), new ObjectType(Foo::class)],
					optionalKeys: [0, 1],
				),
				new ConstantArrayType(
					[new ConstantStringType('range')],
					[new ObjectType(Foo::class)],
					optionalKeys: [0],
				),
			],
			ConstantArrayType::class,
			'array{default?: RecursionCallable\Foo, range?: RecursionCallable\Foo}',
		];

		yield [
			[
				new IntersectionType([
					new ConstantArrayType(
						[new ConstantStringType('default'), new ConstantStringType('range')],
						[new ObjectType(Foo::class), new ObjectType(Foo::class)],
						optionalKeys: [0, 1],
					),
					new NonEmptyArrayType(),
				]),
				new ConstantArrayType(
					[new ConstantStringType('range')],
					[new ObjectType(Foo::class)],
					optionalKeys: [0],
				),
			],
			ConstantArrayType::class,
			'array{default?: RecursionCallable\Foo, range?: RecursionCallable\Foo}',
		];
		yield [
			[
				new IntersectionType([new ArrayType(new IntegerType(), new StringType()), new OversizedArrayType()]),
				new ArrayType(new IntegerType(), new StringType()),
			],
			IntersectionType::class,
			'array<int, string>&oversized-array',
		];
		yield [
			[
				new ObjectType(TestInterface::class),
				new ClosureType([], new MixedType(), false),
			],
			UnionType::class,
			'Bug9006\TestInterface|(Closure(): mixed)',
		];
		yield [
			[
				new ObjectType(TestInterface::class),
				new ObjectType(Closure::class),
			],
			UnionType::class,
			'Bug9006\TestInterface|Closure',
		];
		yield [
			[
				new ObjectShapeType([], []),
				new ObjectWithoutClassType(),
			],
			ObjectWithoutClassType::class,
			'object',
		];
		yield [
			[
				new ObjectShapeType([], []),
				new ObjectType(stdClass::class),
			],
			UnionType::class,
			'object{}|stdClass',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new IntegerType()], []),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new ConstantIntegerType(1)], []),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new StringType()], []),
			],
			UnionType::class,
			'object{foo: int}|object{foo: string}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['bar' => new StringType()], []),
			],
			UnionType::class,
			'object{bar: string}|object{foo: int}',
		];

		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(Traversable::class),
			],
			UnionType::class,
			'object{foo: int}|Traversable',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(\ObjectShape\Foo::class),
			],
			UnionType::class,
			'ObjectShape\Foo|object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(ClassWithFooIntProperty::class),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(\ObjectShapesAcceptance\FinalClass::class),
			],
			UnionType::class,
			'ObjectShapesAcceptance\FinalClass|object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(Traversable::class),
			],
			UnionType::class,
			'object{foo?: int}|Traversable',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(\ObjectShapesAcceptance\Foo::class),
			],
			UnionType::class,
			'ObjectShapesAcceptance\Foo|object{foo?: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(ClassWithFooIntProperty::class),
			],
			ObjectShapeType::class,
			'object{foo?: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(\ObjectShapesAcceptance\FinalClass::class),
			],
			PHP_VERSION_ID < 80200 ? UnionType::class : ObjectShapeType::class,
			PHP_VERSION_ID < 80200 ? 'ObjectShapesAcceptance\FinalClass|object{foo?: int}' : 'object{foo?: int}',
		];
		yield [
			[
				new NeverType(),
				new NonAcceptingNeverType(),
			],
			NeverType::class,
			'never=explicit',
		];
		yield [
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				], optionalKeys: [0]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('c'),
				], [
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				], optionalKeys: [0, 1]),
			],
			UnionType::class,
			'array{a?: true, b: true}|array{a?: true, c?: true}',
		];

		yield [
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				], optionalKeys: [0]),
				new IntersectionType([
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('c'),
					], [
						new ConstantBooleanType(true),
						new ConstantBooleanType(true),
					], optionalKeys: [0, 1]),
					new NonEmptyArrayType(),
				]),
			],
			UnionType::class,
			'array{a?: true, b: true}|non-empty-array{a?: true, c?: true}',
		];

		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'TWO'),
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			],
			UnionType::class,
			'PHPStan\Fixture\AnotherTestEnum::ONE|PHPStan\Fixture\AnotherTestEnum::TWO|PHPStan\Fixture\TestEnumInterface',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			],
			ObjectType::class,
			'PHPStan\Fixture\TestEnumInterface',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				new ObjectWithoutClassType(),
			],
			ObjectWithoutClassType::class,
			'object',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				new CallableType(),
			],
			CallableType::class,
			'callable(): mixed',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				ClosureType::createPure(),
			],
			CallableType::class,
			'pure-callable(): mixed',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createMaybe()),
				new CallableType(isPure: TrinaryLogic::createYes()),
			],
			CallableType::class,
			'callable(): mixed',
		];
		yield [
			[
				new ClosureType([], new MixedType(), impurePoints: [
					new SimpleImpurePoint('functionCall', 'foo', true),
				]),
				ClosureType::createPure(),
			],
			UnionType::class,
			'(Closure(): mixed)|(pure-Closure)',
		];
		yield [
			[
				new ClosureType([], new MixedType(), impurePoints: [
					new SimpleImpurePoint('functionCall', 'foo', false),
				]),
				ClosureType::createPure(),
			],
			ClosureType::class,
			'Closure(): mixed',
		];
		yield 'union of static and maybe-static closure' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createMaybe()),
			],
			ClosureType::class,
			'Closure(): mixed',
		];
		yield 'union of non-static and maybe-static closure' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createNo()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createMaybe()),
			],
			ClosureType::class,
			'Closure(): mixed',
		];
		yield 'union of two static closures' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
			],
			ClosureType::class,
			'static-Closure(): mixed',
		];
		yield 'union of static common closure and static common closure' => [
			[
				new ClosureType(isStatic: TrinaryLogic::createYes()),
				new ClosureType(isStatic: TrinaryLogic::createYes()),
			],
			ClosureType::class,
			'static-Closure',
		];
		yield [
			[
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new NonEmptyArrayType(),
					new HasOffsetValueType(new ConstantStringType('thing'), new ConstantStringType('bla')),
				]),
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetType(new ConstantStringType('thing')),
				]),
			],
			IntersectionType::class,
			'non-empty-array&hasOffsetValue(\'thing\', mixed)',
		];

		$c = $reflectionProvider->getClass(C::class);

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		yield [
			[
				new GenericStaticType($c, [new StringType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			UnionType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)|static(PHPStan\Generics\FunctionsAssertType\C<covariant string>)',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new UnionType([
					new IntegerType(),
					new StringType(),
				])], null, [TemplateTypeVariance::createCovariant()]),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int|string>)',
		];

		yield [
			[
				new StaticType($c),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			StaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<T (class PHPStan\Generics\FunctionsAssertType\C, argument)>)',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new ObjectWithoutClassType(),
			],
			ObjectWithoutClassType::class,
			'object',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new ObjectType($c->getName()),
			],
			ObjectType::class,
			$c->getName(),
		];

		$nonFinalClass = $reflectionProvider->getClass(\NullCoalesceIsAlwaysFinal\Foo::class);
		$finalClass = $nonFinalClass->asFinal();

		yield [
			[
				new ObjectType($finalClass->getName(), classReflection: $finalClass),
				new ObjectType($nonFinalClass->getName(), classReflection: $nonFinalClass),
			],
			ObjectType::class,
			$nonFinalClass->getDisplayName(),
		];

		$decimalIntString = new IntersectionType([
			new StringType(),
			new AccessoryDecimalIntegerStringType(),
		]);
		$nonDecimalIntString = new IntersectionType([
			new StringType(),
			new AccessoryDecimalIntegerStringType(inverse: true),
		]);

		yield [
			[
				$decimalIntString,
				new StringType(),
			],
			StringType::class,
			'string',
		];
		yield [
			[
				$nonDecimalIntString,
				new StringType(),
			],
			StringType::class,
			'string',
		];
		yield [
			[
				$decimalIntString,
				$nonDecimalIntString,
			],
			StringType::class,
			'string',
		];

		yield [
			[
				$decimalIntString,
				new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
			],
			IntersectionType::class,
			'numeric-string',
		];

		yield [
			[
				$nonDecimalIntString,
				new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
			],
			StringType::class,
			'string',
		];

		yield [
			[
				$decimalIntString,
				new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
			],
			IntersectionType::class,
			'lowercase-string',
		];

		yield [
			[
				$nonDecimalIntString,
				new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
			],
			StringType::class,
			'string',
		];

		yield [
			[
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[new IntegerType(), new UnionType([
						new ConstantStringType('0'),
						new ConstantStringType('foo'),
					])],
				),
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[IntegerRangeType::createAllGreaterThanOrEqualTo(0), new IntersectionType([
						new StringType(),
						new AccessoryNonFalsyStringType(),
					])],
				),
			],
			UnionType::class,
			'array{int, \'0\'|\'foo\'}|array{int<0, max>, non-falsy-string}',
		];

		// current behaviour (unknown sealedness)
		yield [
			[
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					],
					[
						new IntegerType(),
						new StringType(),
					],
				),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
					],
					[
						new IntegerType(),
					],
				),
			],
			ConstantArrayType::class,
			'array{a: int, b?: string}',
		];

		// values that overlap merge the shapes
		yield [
			[
				'array{a: int}',
				'array{a: 1|string}',
			],
			ConstantArrayType::class,
			'array{a: int|string}',
		];

		// a value that meets no value of the other shape keeps the shapes apart in either order
		yield [
			[
				'array{a?: never}',
				'array{a: int|string}',
			],
			UnionType::class,
			'array{a: int|string}|array{a?: never}',
		];

		// new behaviour with definitely sealed arrays
		yield [
			[
				'array{a: int, b: string}',
				'array{a: int}',
			],
			ConstantArrayType::class,
			'array{a: int, b?: string} (unordered)',
		];

		yield [
			[
				'array{a: true, b: string}',
				'array{a: false}',
			],
			UnionType::class,
			'array{a: false}|array{a: true, b: string} (unordered: array{a: true, b: string})',
		];

		yield [
			[
				'array{int, 0|\'foo\'}',
				'array{int<0, max>, non-falsy-string}',
			],
			UnionType::class,
			'array{int, 0|\'foo\'}|array{int<0, max>, non-falsy-string}',
		];

		yield [
			[
				'array{a: int, b: string}',
				'array{a: int<0, max>, ...}',
			],
			ConstantArrayType::class,
			'array{a: int, ...}',
		];

		yield [
			[
				'array{a: int, b: string}',
				'array{a: int<0, max>, ...<int, string>}',
			],
			ConstantArrayType::class,
			'array{a: int, b?: string, ...<int, string>} (unordered)',
		];

		yield [
			[
				'array{a: int, b: string, ...}',
				'array{a: int<0, max>, ...}',
			],
			ConstantArrayType::class,
			'array{a: int, ...}',
		];

		yield [
			[
				'array{a: int, ...}',
				'array{b: string, ...}',
			],
			IntersectionType::class,
			'non-empty-array',
		];

		yield [
			[
				'array{a: int, ...<int, string>}',
				'array{b: string, ...<int, string>}',
			],
			IntersectionType::class,
			'non-empty-array{a?: int, b?: string, ...<int, string>} (unordered)',
		];

		yield [
			[
				'array{a: int, ...<string, string>}',
				'array{b: string, ...<string, string>}',
			],
			IntersectionType::class,
			'non-empty-array{a?: int, ...<string, string>}',
		];

		yield [
			[
				'array{a: string, ...<string, string>}',
				'array{b: string, ...<string, string>}',
			],
			IntersectionType::class,
			'non-empty-array<string, string>',
		];

		yield [
			[
				'array{a: int, ...<string, string>}',
				'array{a: int, ...<string, non-empty-string>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<string, string>}',
		];

		yield [
			[
				'array{a: int, ...<array-key, string>}',
				'array{a: int, ...<string, string>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<string>}',
		];

		yield [
			[
				'array{...<int, int<0, max>>}',
				'array{...<int, int<min, 10>>}',
			],
			ArrayType::class,
			'array<int, int>',
		];

		yield [
			[
				'array{...<int, string>}',
				'array{...<string, string>}',
			],
			ArrayType::class,
			'array<int|string, string>',
		];

		yield [
			[
				'array{...<int, string>}',
				'array{...<int, int>}',
			],
			ArrayType::class,
			'array<int, int|string>',
		];

		yield [
			[
				'array{a: int, ...}',
				'array{...<string, string>}',
			],
			ArrayType::class,
			'array',
		];

		yield [
			[
				'array{a: non-empty-string, ...}',
				'array{...<string, string>}',
			],
			ArrayType::class,
			'array',
		];

		yield [
			[
				'array{a: int, ...}',
				'array{a: string, ...}',
			],
			ConstantArrayType::class,
			'array{a: int|string, ...}',
		];

		yield [
			[
				'array{a: int}',
				'array{...<int, int>}',
			],
			ArrayType::class,
			'array<\'a\'|int, int>',
		];

		yield [
			[
				'array{a: int}',
				'array{...<string, int>}',
			],
			ArrayType::class,
			'array<string, int>',
		];

		// Both unsealed with a shared known key → result preserves the shape as ConstantArrayType
		// (only the "empty known keys + real unsealed extras" combination collapses to ArrayType).
		yield [
			[
				'array{a: int, ...<int, string>}',
				'array{a: int, ...<int, non-empty-string>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<int, string>}',
		];

		// Sealed empty arrays stay as ConstantArrayType — explicit-Never unsealed
		// is NOT "real" extras, so it doesn't trigger the ArrayType collapse.
		yield [
			[
				'array{}',
				'array{}',
			],
			ConstantArrayType::class,
			'array{}',
		];
		// float ranges
		yield [
			[
				'float<1, 2>',
				'float<3, 4>',
			],
			UnionType::class,
			'float<1.0, 2.0>|float<3.0, 4.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float<2, 4>',
			],
			FloatRangeType::class,
			'float<1.0, 4.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float<1.25, 1.5>',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float<2.0000000000000004, 3>',
			],
			FloatRangeType::class,
			'float<1.0, 3.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float',
			],
			FloatType::class,
			'float',
		];
		yield [
			[
				'float<1, 2>',
				'2.0',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'3.0',
			],
			UnionType::class,
			'3.0|float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'NAN',
			],
			UnionType::class,
			'NAN|float<1.0, 2.0>',
		];
		yield [
			[
				'float<min, max>',
				'NAN',
			],
			FloatType::class,
			'float',
		];
		yield [
			[
				'float<min, 0>',
				'float<0, max>',
			],
			FloatRangeType::class,
			'float<min, max>',
		];
		yield [
			[
				'float<min, -0.0>',
				'0.0',
			],
			FloatRangeType::class,
			'float<min, 0.0>',
		];
		yield [
			[
				'float<1, max>',
				'INF',
			],
			FloatRangeType::class,
			'float<1.0, max>',
		];
		yield [
			[
				'float<1, 2>',
				'INF',
			],
			UnionType::class,
			'INF|float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'int<1, 2>',
			],
			UnionType::class,
			'float<1.0, 2.0>|int<1, 2>',
		];
		yield [
			[
				'float<1, 2>',
				'1',
			],
			UnionType::class,
			'1|float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'numeric-string',
			],
			UnionType::class,
			'float<1.0, 2.0>|numeric-string',
		];
		yield [
			[
				'float<1, 2>',
				'1.0|1.5',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<0, max>',
				'float<min, 0>|NAN',
			],
			FloatType::class,
			'float',
		];
		yield [
			[
				'non-empty-string',
				'numeric-string',
			],
			IntersectionType::class,
			'non-empty-string',
		];
		yield [
			[
				'non-empty-string',
				'decimal-int-string',
			],
			IntersectionType::class,
			'non-empty-string',
		];
		yield [
			[
				'non-empty-uppercase-string',
				'numeric-string&uppercase-string',
			],
			IntersectionType::class,
			'non-empty-string&uppercase-string',
		];
		yield [
			[
				'non-empty-lowercase-string',
				'decimal-int-string',
			],
			IntersectionType::class,
			'lowercase-string&non-empty-string',
		];
		yield [
			[
				self::createPropertyNameType('User'),
				self::createPropertyNameType('Account'),
			],
			UnionType::class,
			'property name of Account|property name of User',
		];
		yield [
			[
				self::createPropertyNameType('User'),
				new StringType(),
			],
			StringType::class,
			'string',
		];
		yield [
			[
				self::createIdType('User'),
				self::createIdType('Account'),
			],
			UnionType::class,
			'id of Account|id of User',
		];
		yield [
			[
				self::createWeightType('User'),
				self::createWeightType('Account'),
			],
			UnionType::class,
			'weight of Account|weight of User',
		];
		// legacy shapes, which isSuperTypeOf() lets hold shapes with more keys
		$string = new StringType();
		$emptyOrOne = new UnionType([
			new ConstantArrayType([], []),
			new ConstantArrayType([new ConstantIntegerType(0)], [$string], [1], [], TrinaryLogic::createYes()),
		]);
		$oneOrTwo = new ConstantArrayType([new ConstantIntegerType(0), new ConstantIntegerType(1)], [$string, $string], [1, 2], [1], TrinaryLogic::createYes());
		$l1 = new ConstantStringType('l1');
		$l2 = new ConstantStringType('l2');
		// array{}|array{string} at l1 holds no list of two
		yield [
			[
				new ConstantArrayType([$l1, $l2], [$oneOrTwo, $emptyOrOne]),
				new ConstantArrayType([$l1, $l2], [$emptyOrOne, new UnionType([new ConstantArrayType([], []), $oneOrTwo])]),
			],
			UnionType::class,
			'array{l1: array{0: string, 1?: string}, l2: array{}|array{string}}|array{l1: array{}|array{string}, l2: array{}|array{0: string, 1?: string}}',
		];
		// the list of the lengths of both would also hold list{array{string, string}, int}
		yield [
			[
				new ConstantArrayType([new ConstantIntegerType(0), new ConstantIntegerType(1)], [new ConstantArrayType([new ConstantIntegerType(0)], [$string], [1], [], TrinaryLogic::createYes()), new IntegerType()], [1, 2], [1], TrinaryLogic::createYes()),
				new ConstantArrayType([new ConstantIntegerType(0)], [new ConstantArrayType([new ConstantIntegerType(0), new ConstantIntegerType(1)], [$string, $string], [2], [], TrinaryLogic::createYes())], [1], [], TrinaryLogic::createYes()),
			],
			UnionType::class,
			'array{0: array{string}, 1?: int}|array{array{string, string}}',
		];
		// literal arrays with the same keys in the same order keep it
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 3])],
			ConstantArrayType::class,
			'array{a: 1, b: 2|3}',
		];
		// literal arrays with the same keys in different orders merge into a shape that does not know the order
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1])],
			ConstantArrayType::class,
			'array{a: 1, b: 2} (unordered)',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['b' => 3, 'a' => 1])],
			ConstantArrayType::class,
			'array{a: 1, b: 2|3} (unordered)',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2, 'c' => 3]), ConstantTypeHelper::getTypeFromValue(['c' => 3, 'a' => 1, 'b' => 2])],
			ConstantArrayType::class,
			'array{a: 1, b: 2, c: 3} (unordered)',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue([1 => 'a', 0 => 'b']), ConstantTypeHelper::getTypeFromValue(['b', 'a'])],
			ConstantArrayType::class,
			"array{'b', 'a'} (unordered)",
		];
		// values that differ at two keys keep the arrays apart, each in its own order
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['b' => 3, 'a' => 4])],
			UnionType::class,
			'array{a: 1, b: 2}|array{a: 4, b: 3}',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue([1, 2]), ConstantTypeHelper::getTypeFromValue([2, 1])],
			UnionType::class,
			'array{1, 2}|array{2, 1}',
		];
		// a key only one of them has leaves the shared keys in the order they share
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2, 'c' => 3])],
			ConstantArrayType::class,
			'array{a: 1, b: 2, c?: 3}',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1, 'c' => 3])],
			ConstantArrayType::class,
			'array{a: 1, b: 2, c?: 3} (unordered)',
		];
		yield [
			[ConstantTypeHelper::getTypeFromValue([1, 2]), ConstantTypeHelper::getTypeFromValue([1])],
			ConstantArrayType::class,
			'array{0: 1, 1?: 2}',
		];
		yield [
			[new ConstantArrayType([], []), ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1])],
			UnionType::class,
			'array{}|array{a: 1, b: 2} (unordered: array{a: 1, b: 2})',
		];
		// a shape that holds the other one in another order forgets its own
		yield [
			[
				new ConstantArrayType([new ConstantStringType('a'), new ConstantStringType('b')], [new IntegerType(), new IntegerType()]),
				ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1]),
			],
			ConstantArrayType::class,
			'array{a: int, b: int} (unordered)',
		];
		yield [
			[
				new ConstantArrayType([new ConstantStringType('a'), new ConstantStringType('b')], [new IntegerType(), new IntegerType()]),
				ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]),
			],
			ConstantArrayType::class,
			'array{a: int, b: int}',
		];
		// a PHPDoc shape does not know the order of its keys
		yield [
			[ConstantTypeHelper::getTypeFromValue(['a' => 1, 'b' => 2]), 'array{b: int, a: int}'],
			ConstantArrayType::class,
			'array{a: int, b: int} (unordered)',
		];
		yield [
			['array{a: int, b: string}', 'array{b: string, a: int}'],
			ConstantArrayType::class,
			'array{a: int, b: string} (unordered)',
		];
		yield [
			['array{a: int, b: string}', 'array{b: string, a: int, c: float}'],
			ConstantArrayType::class,
			'array{a: int, b: string, c?: float} (unordered)',
		];
		// a list knows the order of its keys
		yield [
			['list{int, string}', ConstantTypeHelper::getTypeFromValue([1, 'a'])],
			ConstantArrayType::class,
			'array{int, string}',
		];
		// a class written without type arguments and its star projection hold each other,
		// the union keeps the class in either order
		yield [
			['PHPStan\Type\Variance\Invariant', 'PHPStan\Type\Variance\Invariant<*>'],
			ObjectType::class,
			'PHPStan\Type\Variance\Invariant',
		];
		yield [
			['PHPStan\Type\Variance\Invariant<*>|null', 'PHPStan\Type\Variance\Invariant'],
			UnionType::class,
			'PHPStan\Type\Variance\Invariant|null',
		];
		yield [
			['PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant>', 'PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant<*>>'],
			GenericObjectType::class,
			'PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant>',
		];
		// a generic object holding the other without being held by it keeps holding it
		yield [
			['PHPStan\Type\Test\C\Contravariant<DateTime>|null', 'PHPStan\Type\Test\C\Contravariant<DateTimeInterface>'],
			UnionType::class,
			'PHPStan\Type\Test\C\Contravariant<DateTime>|null',
		];
	}

	/** A subclass of StringType holding the names of the properties of a class, as Larastan's model property of X. */
	private static function createPropertyNameType(string $className): StringType
	{
		return new class (new ObjectType($className)) extends StringType {

			public function __construct(private ObjectType $class)
			{
				parent::__construct();
			}

			public function describe(VerbosityLevel $level): string
			{
				return sprintf('property name of %s', $this->class->describe($level));
			}

			public function equals(Type $type): bool
			{
				return $type instanceof self && $this->class->equals($type->class);
			}

			public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
			{
				if ($type instanceof self) {
					return $this->class->isSuperTypeOf($type->class);
				}
				if ($type instanceof CompoundType) {
					return $type->isSubTypeOf($this);
				}

				return IsSuperTypeOfResult::createNo();
			}

		};
	}

	/** The IntegerType counterpart of createPropertyNameType(). */
	private static function createIdType(string $className): IntegerType
	{
		return new class (new ObjectType($className)) extends IntegerType {

			public function __construct(private ObjectType $class)
			{
				parent::__construct();
			}

			public function describe(VerbosityLevel $level): string
			{
				return sprintf('id of %s', $this->class->describe($level));
			}

			public function equals(Type $type): bool
			{
				return $type instanceof self && $this->class->equals($type->class);
			}

			public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
			{
				if ($type instanceof self) {
					return $this->class->isSuperTypeOf($type->class);
				}
				if ($type instanceof CompoundType) {
					return $type->isSubTypeOf($this);
				}

				return IsSuperTypeOfResult::createNo();
			}

		};
	}

	/** The FloatType counterpart of createPropertyNameType(). */
	private static function createWeightType(string $className): FloatType
	{
		return new class (new ObjectType($className)) extends FloatType {

			public function __construct(private ObjectType $class)
			{
				parent::__construct();
			}

			public function describe(VerbosityLevel $level): string
			{
				return sprintf('weight of %s', $this->class->describe($level));
			}

			public function equals(Type $type): bool
			{
				return $type instanceof self && $this->class->equals($type->class);
			}

			public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
			{
				if ($type instanceof self) {
					return $this->class->isSuperTypeOf($type->class);
				}
				if ($type instanceof CompoundType) {
					return $type->isSubTypeOf($this);
				}

				return IsSuperTypeOfResult::createNo();
			}

		};
	}

	/**
	 * @param list<Type|string> $types
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataUnion')]
	public function testUnion(
		array $types,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$types = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($types, $typeStringResolver): array {
			foreach ($types as $i => $type) {
				if (!is_string($type)) {
					continue;
				}

				$types[$i] = $typeStringResolver->resolve($type, null);
			}

			return $types;
		});
		$actualType = TypeCombinator::union(...$types);
		$this->assertSame(
			$expectedTypeDescription,
			self::describeForIntersectTest($actualType),
			sprintf('union(%s)', implode(', ', array_map(
				static fn (Type $type): string => $type->describe(VerbosityLevel::precise()),
				$types,
			))),
		);

		$this->assertInstanceOf($expectedTypeClass, $actualType);

		$hasSubtraction = false;
		foreach ($types as $type) {
			if (!($type instanceof SubtractableType) || $type->getSubtractedType() === null) {
				continue;
			}

			$hasSubtraction = true;
		}

		if ($hasSubtraction) {
			return;
		}
	}

	/**
	 * @return iterable<array{list<string>, class-string<Type>, string}>
	 */
	public static function dataUnionOnBleedingEdge(): iterable
	{
		yield [['array<int>', 'array<string>'], UnionType::class, 'array<int>|array<string>'];
		yield [['array<int>', 'array<int, string>'], UnionType::class, 'array<int, string>|array<int>'];
		yield [['array<string, int>', 'array<int, string>'], UnionType::class, 'array<int, string>|array<string, int>'];
		yield [['array<int, stdClass>', 'array{foo: DateTimeImmutable, bar: int}'], UnionType::class, 'array<int, stdClass>|array{bar: int, foo: DateTimeImmutable} (unordered: array{bar: int, foo: DateTimeImmutable})'];
		yield [['array{...<int, string>}', 'array{...<string, string>}'], UnionType::class, 'array<int, string>|array<string, string>'];
		yield [['array{...<int, string>}', 'array{...<int, int>}'], UnionType::class, 'array<int, int>|array<int, string>'];
		yield [['array{a: int}', 'array{...<int, int>}'], UnionType::class, 'array<int, int>|array{a: int}'];

		// arrays not told apart by the kinds of their keys or values still merge
		yield [['array<int>', 'array<int|string>'], ArrayType::class, 'array<int|string>'];
		yield [['array<string>', 'array{foo: string}'], ArrayType::class, 'array<string>'];

		// the empty array has keys and values of no kind, so it does not connect the arrays told apart
		yield [['list<string>', 'array{text: string}', 'array{}'], UnionType::class, 'array{text: string}|list<string>'];
		yield [['non-empty-list<string>', 'array{text: string}', 'array{}'], UnionType::class, 'array{text: string}|list<string>'];
		yield [['array<int, string>', 'array{a: int}', 'array{}'], UnionType::class, 'array<int, string>|array{a: int}'];
		yield [['list<string>', 'array{text: string}', 'array{other: int}', 'array{}'], UnionType::class, 'array{other: int}|array{text: string}|list<string>'];
		yield [['list<int>', 'array<string, string>', 'array{}'], UnionType::class, 'array<string, string>|list<int>'];
		yield [['array<int, string>', 'array<string, int>', 'array<never, never>'], UnionType::class, 'array<int, string>|array<string, int>'];
		yield [['non-empty-list<string>', 'array{}'], IntersectionType::class, 'list<string>'];
		yield [['non-empty-array<int, string>', 'non-empty-array<string, int>', 'array{}'], UnionType::class, 'array{}|non-empty-array<int, string>|non-empty-array<string, int>'];
		// next to no other general array, the shapes merge with the empty one
		yield [['array<never, never>', 'array{text: string}'], ArrayType::class, 'array<\'text\', string>'];
		yield [['array<never, never>', 'array{}'], ArrayType::class, 'array<never, never>'];
	}

	/**
	 * @param list<string> $types
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataUnionOnBleedingEdge')]
	public function testUnionOnBleedingEdge(array $types, string $expectedTypeClass, string $expectedTypeDescription): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		foreach ([$types, array_reverse($types)] as $typeStrings) {
			// describing the type for the test unions its members again
			[$actualType, $actualDescription] = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($typeStrings, $typeStringResolver): array {
				// the memoized unions of the default container were made without bleeding edge
				TypeCombinator::clearCache();
				try {
					$type = TypeCombinator::union(...array_map(static fn (string $type): Type => $typeStringResolver->resolve($type, null), $typeStrings));

					return [$type, self::describeForIntersectTest($type)];
				} finally {
					TypeCombinator::clearCache();
				}
			});
			$this->assertSame($expectedTypeDescription, $actualDescription, implode(', ', $typeStrings));
			$this->assertInstanceOf($expectedTypeClass, $actualType);
		}
	}

	/**
	 * @param list<Type|string> $types
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataUnion')]
	public function testUnionInversed(
		array $types,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$types = array_reverse($types);
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$types = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($types, $typeStringResolver): array {
			foreach ($types as $i => $type) {
				if (!is_string($type)) {
					continue;
				}

				$types[$i] = $typeStringResolver->resolve($type, null);
			}

			return $types;
		});

		$actualType = TypeCombinator::union(...$types);
		$this->assertSame(
			$expectedTypeDescription,
			self::describeForIntersectTest($actualType),
			sprintf('union(%s)', implode(', ', array_map(
				static fn (Type $type): string => $type->describe(VerbosityLevel::precise()),
				$types,
			))),
		);
		$this->assertInstanceOf($expectedTypeClass, $actualType);
	}

	public function testUnionHoldingOperandKeepsOrderOfItsMembers(): void
	{
		// a member merging with the operand into an equal type, as int<0, max> with
		// another int<0, max>, holds it like before; rebuilding the union would put
		// int<0, max> before float and change the order code generators print them in
		$union = new UnionType([new FloatType(), IntegerRangeType::fromInterval(0, null)], true);
		$this->assertSame($union, TypeCombinator::union($union, IntegerRangeType::fromInterval(0, null)));
		$this->assertSame($union, TypeCombinator::union(IntegerRangeType::fromInterval(0, null), $union));
	}

	public static function dataIntersect(): iterable
	{
		$reflectionProvider = self::createReflectionProvider();

		yield from [
			[
				[
					new IterableType(new MixedType(), new StringType()),
					new ObjectType('ArrayObject'),
				],
				IntersectionType::class,
				'ArrayObject&iterable<string>',
			],
			[
				[
					new IterableType(new MixedType(), new StringType()),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<string>',
			],
			[
				[
					new IterableType(new MixedType(true), new StringType()),
					new ObjectType('Iterator'),
				],
				GenericObjectType::class,
				'Iterator<mixed, string>',
			],
			[
				[
					new IterableType(new MixedType(true), new ObjectType(stdClass::class)),
					new ObjectType(SplObjectStorage::class),
				],
				IntersectionType::class,
				'iterable<stdClass>&SplObjectStorage',
			],
			[
				[
					new ObjectType('Iterator'),
					new IterableType(
						new MixedType(true),
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('_'),
							'T',
							null,
							TemplateTypeVariance::createInvariant(),
						),
					),
				],
				GenericObjectType::class,
				'Iterator<mixed, T (function _(), parameter)>',
			],
			[
				[
					new ObjectType('Foo'),
					new StaticType($reflectionProvider->getClass('Foo')),
				],
				StaticType::class,
				'static(Foo)',
			],
			[
				[
					new VoidType(),
					new MixedType(),
				],
				VoidType::class,
				'void',
			],
			[
				[
					new ObjectType('UnknownClass'),
					new ObjectType('UnknownClass'),
				],
				ObjectType::class,
				'UnknownClass',
			],
			[
				[
					new UnionType([new ObjectType('UnknownClassA'), new ObjectType('UnknownClassB')]),
					new UnionType([new ObjectType('UnknownClassA'), new ObjectType('UnknownClassB')]),
				],
				UnionType::class,
				'UnknownClassA|UnknownClassB',
			],
			[
				[
					new ConstantBooleanType(true),
					new BooleanType(),
				],
				ConstantBooleanType::class,
				'true',
			],
			[
				[
					new ConstantBooleanType(false),
					new BooleanType(),
				],
				ConstantBooleanType::class,
				'false',
			],
			[
				[
					StaticTypeFactory::truthy(),
					new BooleanType(),
				],
				ConstantBooleanType::class,
				'true',
			],
			[
				[
					StaticTypeFactory::falsey(),
					new BooleanType(),
				],
				ConstantBooleanType::class,
				'false',
			],
			[
				[
					StaticTypeFactory::falsey(),
					StaticTypeFactory::truthy(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new StringType(),
					new NeverType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ObjectType('Iterator'),
					new ObjectType('Countable'),
					new ObjectType('Traversable'),
				],
				IntersectionType::class,
				'Countable&Iterator',
			],
			[
				[
					new ObjectType('Iterator'),
					new ObjectType('Traversable'),
					new ObjectType('Countable'),
				],
				IntersectionType::class,
				'Countable&Iterator',
			],
			[
				[
					new ObjectType('Traversable'),
					new ObjectType('Iterator'),
					new ObjectType('Countable'),
				],
				IntersectionType::class,
				'Countable&Iterator',
			],
			[
				[
					new IterableType(new MixedType(), new MixedType()),
					new IterableType(new MixedType(), new StringType()),
				],
				IterableType::class,
				'iterable<string>',
			],
			[
				[
					new ArrayType(new MixedType(), new MixedType()),
					new IterableType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<string>',
			],
			[
				[
					new ArrayType(new IntegerType(), new MixedType()),
					new IterableType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<int, string>',
			],
			[
				[
					new ArrayType(new IntegerType(), new MixedType()),
					new IterableType(new StringType(), new MixedType()),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ArrayType(new MixedType(), new IntegerType()),
					new IterableType(new MixedType(), new StringType()),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ArrayType(new IntegerType(), new MixedType()),
					new ArrayType(new MixedType(), new StringType()),
				],
				ArrayType::class,
				'array<int, string>',
			],
			[
				[
					new IterableType(new IntegerType(), new MixedType()),
					new IterableType(new MixedType(), new StringType()),
				],
				IterableType::class,
				'iterable<int, string>',
			],
			[
				[
					new MixedType(),
					new IterableType(new MixedType(), new MixedType()),
				],
				IterableType::class,
				'iterable',
			],
			[
				[
					new IntegerType(),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				IntegerType::class,
				'int',
			],
			[
				[
					new ConstantIntegerType(1),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				ConstantIntegerType::class,
				'1',
			],
			[
				[
					new ConstantStringType('foo'),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				ConstantStringType::class,
				'\'foo\'',
			],
			[
				[
					new StringType(),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				StringType::class,
				'string',
			],
			[
				[
					new UnionType([new StringType(), new IntegerType()]),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				UnionType::class,
				'(int|string)',
			],
			[
				[
					new ObjectType(\Test\Foo::class),
					new HasMethodType('__toString'),
				],
				IntersectionType::class,
				'Test\Foo&hasMethod(__toString)',
			],
			[
				[
					new ObjectType(ClassWithToString::class),
					new HasMethodType('__toString'),
				],
				ObjectType::class,
				'Test\ClassWithToString',
			],
			[
				[
					new ObjectType(FinalClassWithMethodExists::class),
					new HasMethodType('doBar'),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ObjectWithoutClassType(),
					new HasMethodType('__toString'),
				],
				IntersectionType::class,
				'object&hasMethod(__toString)',
			],
			[
				[
					new IntegerType(),
					new HasMethodType('__toString'),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasMethodType('__toString'),
					]),
					new HasMethodType('__toString'),
				],
				IntersectionType::class,
				'object&hasMethod(__toString)',
			],
			[
				[
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasMethodType('foo'),
					]),
					new HasMethodType('bar'),
				],
				IntersectionType::class,
				'object&hasMethod(bar)&hasMethod(foo)',
			],
			[
				[
					new UnionType([
						new ObjectType(\Test\Foo::class),
						new ObjectType(FirstInterface::class),
					]),
					new HasMethodType('__toString'),
				],
				UnionType::class,
				'(Test\FirstInterface&hasMethod(__toString))|(Test\Foo&hasMethod(__toString))',
			],
			[
				[
					new ObjectType(\Test\Foo::class),
					new HasPropertyType('fooProperty'),
				],
				IntersectionType::class,
				'Test\Foo&hasProperty(fooProperty)',
			],
			[
				[
					new ObjectType(FinalFoo::class),
					new HasPropertyType('fooProperty'),
				],
				PHP_VERSION_ID < 80200 ? IntersectionType::class : NeverType::class,
				PHP_VERSION_ID < 80200 ? 'DynamicProperties\FinalFoo&hasProperty(fooProperty)' : '*NEVER*=implicit',
			],
			[
				[
					new ObjectType(ClassWithNullableProperty::class),
					new HasPropertyType('foo'),
				],
				ObjectType::class,
				'Test\ClassWithNullableProperty',
			],
			[
				[
					new ObjectType(FinalClassWithPropertyExists::class),
					new HasPropertyType('barProperty'),
				],
				IntersectionType::class,
				'CheckTypeFunctionCall\FinalClassWithPropertyExists&hasProperty(barProperty)',
			],
			[
				[
					new ObjectWithoutClassType(),
					new HasPropertyType('fooProperty'),
				],
				IntersectionType::class,
				'object&hasProperty(fooProperty)',
			],
			[
				[
					new IntegerType(),
					new HasPropertyType('fooProperty'),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasPropertyType('fooProperty'),
					]),
					new HasPropertyType('fooProperty'),
				],
				IntersectionType::class,
				'object&hasProperty(fooProperty)',
			],
			[
				[
					new IntersectionType([
						new ObjectWithoutClassType(),
						new HasPropertyType('foo'),
					]),
					new HasPropertyType('bar'),
				],
				IntersectionType::class,
				'object&hasProperty(bar)&hasProperty(foo)',
			],
			[
				[
					new UnionType([
						new ObjectType(\Test\Foo::class),
						new ObjectType(FirstInterface::class),
					]),
					new HasPropertyType('fooProperty'),
				],
				UnionType::class,
				'(Test\FirstInterface&hasProperty(fooProperty))|(Test\Foo&hasProperty(fooProperty))',
			],
			[
				[
					new UnionType([
						new ObjectType(FinalFoo::class),
						new ObjectType(FirstInterface::class),
					]),
					new HasPropertyType('fooProperty'),
				],
				PHP_VERSION_ID < 80200 ? UnionType::class : IntersectionType::class,
				PHP_VERSION_ID < 80200 ? '(DynamicProperties\FinalFoo&hasProperty(fooProperty))|(Test\FirstInterface&hasProperty(fooProperty))' : 'Test\FirstInterface&hasProperty(fooProperty)',
			],
			[
				[
					new ArrayType(new StringType(), new StringType()),
					new HasOffsetType(new ConstantStringType('a')),
				],
				IntersectionType::class,
				'non-empty-array<string, string>&hasOffset(\'a\')',
			],
			[
				[
					new ArrayType(new StringType(), new StringType()),
					new HasOffsetType(new ConstantStringType('a')),
					new HasOffsetType(new ConstantStringType('a')),
				],
				IntersectionType::class,
				'non-empty-array<string, string>&hasOffset(\'a\')',
			],
			[
				[
					new ConstantArrayType(
						[new ConstantStringType('a')],
						[new ConstantStringType('foo')],
					),
					new HasOffsetType(new ConstantStringType('a')),
				],
				ConstantArrayType::class,
				'array{a: \'foo\'}',
			],
			[
				[
					new ConstantArrayType(
						[new ConstantStringType('a')],
						[new ConstantStringType('foo')],
					),
					new HasOffsetType(new ConstantStringType('b')),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ClosureType([], new MixedType(), false),
					new HasOffsetType(new ConstantStringType('a')),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					TypeCombinator::union(
						new ConstantArrayType(
							[new ConstantStringType('a')],
							[new ConstantStringType('foo')],
						),
						new ConstantArrayType(
							[new ConstantStringType('b')],
							[new ConstantStringType('foo')],
						),
					),
					new HasOffsetType(new ConstantStringType('b')),
				],
				ConstantArrayType::class,
				'array{b: \'foo\'}',
			],
			[
				[
					TypeCombinator::union(
						new ConstantArrayType(
							[new ConstantStringType('a')],
							[new ConstantStringType('foo')],
						),
						new ClosureType([], new MixedType(), false),
					),
					new HasOffsetType(new ConstantStringType('a')),
				],
				ConstantArrayType::class,
				'array{a: \'foo\'}',
			],
			[
				[
					new ClosureType([], new MixedType(), false),
					new ObjectType(Closure::class),
				],
				ClosureType::class,
				'Closure(): mixed',
			],
			[
				[
					new ClosureType([], new MixedType(), false),
					new CallableType(),
				],
				ClosureType::class,
				'Closure(): mixed',
			],
			[
				[
					new ClosureType([], new MixedType(), false),
					new ObjectWithoutClassType(),
				],
				ClosureType::class,
				'Closure(): mixed',
			],
			[
				[
					new ArrayType(new MixedType(), new MixedType()),
					new NonEmptyArrayType(),
				],
				IntersectionType::class,
				'non-empty-array',
			],
			[
				[
					new StringType(),
					new NonEmptyArrayType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new NonEmptyArrayType(),
					]),
					new NonEmptyArrayType(),
				],
				IntersectionType::class,
				'non-empty-array',
			],
			[
				[
					TypeCombinator::union(
						new ConstantArrayType([], []),
						new ConstantArrayType([
							new ConstantIntegerType(0),
						], [
							new StringType(),
						]),
					),
					new NonEmptyArrayType(),
				],
				ConstantArrayType::class,
				'array{string}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
					], [
						new StringType(),
						new StringType(),
					], optionalKeys: [0, 1], isList: TrinaryLogic::createYes()),
					new NonEmptyArrayType(),
				],
				ConstantArrayType::class,
				'array{0: string, 1?: string}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
						new ConstantIntegerType(2),
						new ConstantIntegerType(3),
					], [
						new StringType(),
						new StringType(),
						new StringType(),
						new StringType(),
					], nextAutoIndexes: [3], optionalKeys: [0, 1, 2, 3], isList: TrinaryLogic::createYes()),
					new NonEmptyArrayType(),
				],
				ConstantArrayType::class,
				'list{0: string, 1?: string, 2?: string, 3?: string}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
					], [
						new StringType(),
						new StringType(),
					], optionalKeys: [0, 1]),
					new NonEmptyArrayType(),
				],
				IntersectionType::class,
				'non-empty-array{0?: string, 1?: string}',
			],
			[
				[
					new ConstantArrayType([
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
						new ConstantIntegerType(2),
						new ConstantIntegerType(3),
					], [
						new StringType(),
						new StringType(),
						new StringType(),
						new StringType(),
					], [3], [0, 1, 2, 3], TrinaryLogic::createYes()),
					new NonEmptyArrayType(),
				],
				ConstantArrayType::class,
				'list{0: string, 1?: string, 2?: string, 3?: string}',
			],
			[
				[
					new ConstantArrayType([], []),
					new NonEmptyArrayType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('foo')),
					]),
					new IntersectionType([
						new ArrayType(new MixedType(), new MixedType()),
						new HasOffsetType(new ConstantStringType('bar')),
					]),
				],
				IntersectionType::class,
				'non-empty-array&hasOffset(\'bar\')&hasOffset(\'foo\')',
			],
			[
				[
					new StringType(),
					new IntegerType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new MixedType(subtractedType: new StringType()),
					new StringType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new MixedType(subtractedType: new StringType()),
					new ConstantStringType('foo'),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new MixedType(subtractedType: new StringType()),
					new ConstantIntegerType(1),
				],
				ConstantIntegerType::class,
				'1',
			],
			[
				[
					new MixedType(subtractedType: new StringType()),
					new MixedType(subtractedType: new IntegerType()),
				],
				MixedType::class,
				'mixed~(int|string)=implicit',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType('DateTime'),
				],
				IntersectionType::class,
				'DateTime&T (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType('DateTime'),
				],
				TemplateObjectType::class,
				'T of DateTime (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
				],
				TemplateType::class,
				'T of DateTime (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'U',
						new ObjectType('DateTime'),
						TemplateTypeVariance::createInvariant(),
					),
				],
				IntersectionType::class,
				'T of DateTime (function a(), parameter)&U of DateTime (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						null,
						TemplateTypeVariance::createInvariant(),
					),
					new MixedType(),
				],
				TemplateType::class,
				'T (function a(), parameter)=explicit',
			],
			[
				[
					new StringType(),
					new ClassStringType(),
				],
				ClassStringType::class,
				'class-string',
			],
			[
				[
					new ClassStringType(),
					new ConstantStringType(stdClass::class),
				],
				ConstantStringType::class,
				'\'stdClass\'',
			],
			[
				[
					new ClassStringType(),
					new ConstantStringType('Nonexistent'),
				],
				IntersectionType::class,
				'\'Nonexistent\'&class-string',
			],
			[
				[
					new ClassStringType(),
					new IntegerType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ConstantStringType(Exception::class),
					new GenericClassStringType(new ObjectType(Exception::class)),
				],
				ConstantStringType::class,
				'\'Exception\'',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ClassStringType(),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new StringType(),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(Exception::class)),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(Throwable::class)),
				],
				GenericClassStringType::class,
				'class-string<Exception>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(InvalidArgumentException::class)),
				],
				GenericClassStringType::class,
				'class-string<InvalidArgumentException>',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new GenericClassStringType(new ObjectType(stdClass::class)),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ConstantStringType(Exception::class),
				],
				ConstantStringType::class,
				'\'Exception\'',
			],
			[
				[
					new GenericClassStringType(new ObjectType(Throwable::class)),
					new ConstantStringType(Exception::class),
				],
				ConstantStringType::class,
				'\'Exception\'',
			],
			[
				[
					new GenericClassStringType(new ObjectType(InvalidArgumentException::class)),
					new ConstantStringType(Exception::class),
				],
				IntersectionType::class,
				"'Exception'&class-string<InvalidArgumentException>",
			],
			[
				[
					new GenericClassStringType(new ObjectType(Exception::class)),
					new ConstantStringType(stdClass::class),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					IntegerRangeType::fromInterval(2, 5),
				],
				IntegerRangeType::class,
				'int<2, 3>',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					IntegerRangeType::fromInterval(3, 5),
				],
				ConstantIntegerType::class,
				'3',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					IntegerRangeType::fromInterval(7, 9),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new ConstantIntegerType(3),
				],
				ConstantIntegerType::class,
				'3',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new ConstantIntegerType(4),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					IntegerRangeType::fromInterval(1, 3),
					new IntegerType(),
				],
				IntegerRangeType::class,
				'int<1, 3>',
			],
			[
				[
					new ObjectType(Traversable::class),
					new IterableType(new MixedType(), new MixedType()),
				],
				ObjectType::class,
				'Traversable',
			],
			[
				[
					new ObjectType(Traversable::class),
					new IterableType(new MixedType(), new MixedType()),
				],
				ObjectType::class,
				'Traversable',
			],
			[
				[
					new ObjectType(Traversable::class),
					new IterableType(new MixedType(), new MixedType(true)),
				],
				IntersectionType::class,
				'iterable&Traversable',
			],
			[
				[
					new ObjectType(Traversable::class),
					new IterableType(new MixedType(true), new MixedType()),
				],
				IntersectionType::class,
				'iterable&Traversable',
			],
			[
				[
					new ObjectType(Traversable::class),
					new IterableType(new MixedType(true), new MixedType(true)),
				],
				IntersectionType::class,
				'iterable&Traversable',
			],
			[
				[
					new MixedType(),
					new MixedType(),
				],
				MixedType::class,
				'mixed=implicit',
			],
			[
				[
					new MixedType(true),
					new MixedType(),
				],
				MixedType::class,
				'mixed=explicit',
			],
			[
				[
					new MixedType(true),
					new MixedType(true),
				],
				MixedType::class,
				'mixed=explicit',
			],
			[
				[
					new GenericObjectType(Variance\Covariant::class, [
						new ObjectType(DateTimeInterface::class),
					]),
					new GenericObjectType(Variance\Covariant::class, [
						new ObjectType(DateTime::class),
					]),
				],
				GenericObjectType::class,
				'PHPStan\Type\Variance\Covariant<DateTime>',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectWithoutClassType(),
				],
				TemplateObjectWithoutClassType::class,
				'T of object (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new ObjectType(stdClass::class),
				],
				IntersectionType::class,
				'stdClass&T of object (function a(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('a'),
						'T',
						new ObjectWithoutClassType(),
						TemplateTypeVariance::createInvariant(),
					),
					new MixedType(),
				],
				TemplateObjectWithoutClassType::class,
				'T of object (function a(), parameter)',
			],
			[
				[
					new ConstantStringType('NonexistentClass'),
					new ClassStringType(),
				],
				IntersectionType::class,
				'\'NonexistentClass\'&class-string',
			],
			[
				[
					new ConstantStringType(stdClass::class),
					new ClassStringType(),
				],
				ConstantStringType::class,
				'\'stdClass\'',
			],
			[
				[
					new ObjectType(DateTimeInterface::class),
					new ObjectType(Iterator::class),
				],
				IntersectionType::class,
				'DateTimeInterface&Iterator',
			],
			[
				[
					new ObjectType(DateTimeInterface::class),
					new GenericObjectType(Iterator::class, [new MixedType(), new MixedType()]),
				],
				IntersectionType::class,
				'DateTimeInterface&Iterator<mixed, mixed>',
			],
			[
				[
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					], [
						new IntegerType(),
						new IntegerType(),
					], [2], [0]),
					new HasOffsetType(new ConstantStringType('a')),
				],
				ConstantArrayType::class,
				'array{a: int, b: int}',
			],
			[
				[
					new BenevolentUnionType([new IntegerType(), new StringType()]),
					new MixedType(),
				],
				BenevolentUnionType::class,
				'(int|string)',
			],
			[
				[
					new ConstantStringType('abc'),
					new AccessoryNumericStringType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ConstantStringType('123'),
					new AccessoryNumericStringType(),
				],
				ConstantStringType::class,
				'\'123\'',
			],
			[
				[
					new StringType(),
					new AccessoryNumericStringType(),
				],
				IntersectionType::class,
				'numeric-string',
			],
			[
				[
					new IntegerType(),
					new AccessoryNumericStringType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new IntersectionType([
						new ArrayType(new StringType(), new IntegerType()),
						new NonEmptyArrayType(),
					]),
					new NeverType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('my_array_keys'),
						'T',
						new BenevolentUnionType([new IntegerType(), new StringType()]),
						TemplateTypeVariance::createInvariant(),
					),
					new UnionType([new IntegerType(), new StringType()]),
				],
				TemplateBenevolentUnionType::class,
				'T of (int|string) (function my_array_keys(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('my_array_keys'),
						'T',
						new BenevolentUnionType([new IntegerType(), new StringType()]),
						TemplateTypeVariance::createInvariant(),
					),
					new BenevolentUnionType([new IntegerType(), new StringType()]),
				],
				TemplateBenevolentUnionType::class,
				'T of (int|string) (function my_array_keys(), parameter)',
			],
			[
				[
					TemplateTypeFactory::create(
						TemplateTypeScope::createWithFunction('my_array_keys'),
						'T',
						new UnionType([new IntegerType(), new StringType()]),
						TemplateTypeVariance::createInvariant(),
					),
					new UnionType([new IntegerType(), new StringType()]),
				],
				UnionType::class,
				'T of int|string (function my_array_keys(), parameter)',
			],
			[
				[
					new MixedType(),
					new StrictMixedType(),
				],
				StrictMixedType::class,
				'mixed',
			],
			[
				[
					new NeverType(true),
					new IntegerType(),
				],
				NeverType::class,
				'*NEVER*=explicit',
			],
			[
				[
					new NeverType(),
					new IntegerType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new StringType(),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				IntersectionType::class,
				'lowercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				IntersectionType::class,
				'lowercase-string&numeric-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				IntersectionType::class,
				'lowercase-string&non-falsy-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				IntersectionType::class,
				'lowercase-string&non-empty-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
				],
				IntersectionType::class,
				'literal-string&lowercase-string',
			],
			[
				[
					new StringType(),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'numeric-string&uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'non-falsy-string&uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'non-empty-string&uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'literal-string&uppercase-string',
			],
			[
				[
					new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
					new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
				],
				IntersectionType::class,
				'lowercase-string&uppercase-string',
			],
			[
				[
					new ObjectType(DateTime::class),
					new MixedType(subtractedType: new NullType()),
				],
				ObjectType::class,
				'DateTime',
			],
			[
				[
					new ObjectWithoutClassType(),
					new MixedType(subtractedType: new NullType()),
				],
				ObjectWithoutClassType::class,
				'object',
			],
			[
				[
					new MixedType(subtractedType: new ObjectWithoutClassType(new ObjectType('stdClass'))),
					new ObjectWithoutClassType(),
				],
				ObjectType::class,
				'stdClass',
			],
			[
				[
					new StringAlwaysAcceptingObjectWithToStringType(),
					new ObjectType(Stringable::class),
				],
				ObjectType::class,
				'Stringable',
			],
			[
				[
					new StringNeverAcceptingObjectWithToStringType(),
					new ObjectType(Stringable::class),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new StringNeverAcceptingObjectWithToStringType(),
					new StringAlwaysAcceptingObjectWithToStringType(),
				],
				StringNeverAcceptingObjectWithToStringType::class,
				'string',
			],
			[
				[
					new StringNeverAcceptingObjectWithToStringType(),
					new StringType(),
				],
				StringNeverAcceptingObjectWithToStringType::class,
				'string',
			],
			[
				[
					new StringAlwaysAcceptingObjectWithToStringType(),
					new StringType(),
				],
				StringType::class,
				'string',
			],
			[
				[
					new ConstantArrayType(
						[new ConstantStringType('a')],
						[new ConstantStringType('foo')],
					),
					new AccessoryArrayListType(),
				],
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				[
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new ConstantStringType('foo'), new ConstantStringType('bar')],
						[2],
						isList: TrinaryLogic::createMaybe(),
					),
					new AccessoryArrayListType(),
				],
				ConstantArrayType::class,
				'array{\'foo\', \'bar\'}',
			],
			[
				[
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new ConstantStringType('foo'), new ConstantStringType('bar')],
						[2],
						[0, 1],
						TrinaryLogic::createMaybe(),
					),
					new AccessoryArrayListType(),
				],
				ConstantArrayType::class,
				'list{0?: \'foo\', 1?: \'bar\'}',
			],
		];

		if (PHP_VERSION_ID < 80100) {
			return;
		}

		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new EnumCaseObjectType(stdClass::class, 'ONE'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnum'),
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			],
			ObjectType::class,
			'PHPStan\Fixture\TestEnum',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new ObjectType('PHPStan\Fixture\TestEnumInterface'),
				new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectType(FinalClass::class),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectWithoutClassType(),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::ONE',
		];
		yield [
			[
				new ObjectType('stdClass'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new MixedType(subtractedType: IntegerRangeType::fromInterval(17, null)),
				new MixedType(),
			],
			MixedType::class,
			'mixed~int<17, max>=implicit',
		];
		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new ThisType($reflectionProvider->getClass(stdClass::class)),
			],
			ThisType::class,
			'$this(stdClass)',
		];

		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new ObjectType(stdClass::class),
			],
			StaticType::class,
			'static(stdClass)',
		];

		yield [
			[
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new EnumCaseObjectType(stdClass::class, 'foo'),
			],
			IntersectionType::class,
			'static(stdClass)&stdClass::foo',
		];

		yield [
			[
				new ThisType($reflectionProvider->getClass(stdClass::class)),
				new EnumCaseObjectType(stdClass::class, 'foo'),
			],
			IntersectionType::class,
			'$this(stdClass)&stdClass::foo',
		];

		yield [
			[
				new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
				new MixedType(subtractedType: new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A')),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A'),
					new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'B'),
				]),
				new MixedType(subtractedType: new EnumCaseObjectType('PHPStan\Fixture\ManyCasesTestEnum', 'A')),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\ManyCasesTestEnum::B',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonEmptyStringType()),
				TypeCombinator::intersect(new StringType(), new AccessoryNonFalsyStringType()),
			],
			IntersectionType::class,
			'non-falsy-string',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonFalsyStringType()),
				new ConstantStringType('0'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				TypeCombinator::intersect(new StringType(), new AccessoryNonEmptyStringType()),
				new ConstantStringType('0'),
			],
			ConstantStringType::class,
			"'0'",
		];

		yield [
			[
				new HasOffsetValueType(new ConstantStringType('a'), new ConstantIntegerType(1)),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
			],
			HasOffsetValueType::class,
			'hasOffsetValue(\'a\', 1)',
		];

		yield [
			[
				TypeCombinator::intersect(new ArrayType(new MixedType(), new MixedType()), new HasOffsetValueType(new ConstantStringType('a'), new ConstantIntegerType(1))),
				TypeCombinator::intersect(new ArrayType(new MixedType(), new MixedType()), new HasOffsetValueType(new ConstantStringType('a'), new IntegerType())),
			],
			IntersectionType::class,
			'non-empty-array&hasOffsetValue(\'a\', 1)',
		];
		yield [
			[
				new IntersectionType([new ArrayType(new IntegerType(), new StringType()), new OversizedArrayType()]),
				new ArrayType(new IntegerType(), new StringType()),
			],
			IntersectionType::class,
			'array<int, string>&oversized-array',
		];
		yield [
			[
				new ObjectType(TestInterface::class),
				new ClosureType([], new MixedType(), false),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectType(TestInterface::class),
				new ObjectType(Closure::class),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectShapeType([], []),
				new ObjectWithoutClassType(),
			],
			ObjectShapeType::class,
			'object{}',
		];
		yield [
			[
				new ObjectShapeType([], []),
				new ObjectType(stdClass::class),
			],
			IntersectionType::class,
			'object{}&stdClass',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new HasPropertyType('foo'),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new HasPropertyType('foo'),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		// A third member the generic supertype dedup can weigh the HasPropertyType against must
		// not change whether the optional key is resolved - the member order used to decide it.
		yield [
			[
				new ObjectType('stdClass'),
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new HasPropertyType('foo'),
			],
			IntersectionType::class,
			'object{foo: int}&stdClass',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType('Traversable'),
				new HasPropertyType('foo'),
			],
			IntersectionType::class,
			'object{foo: int}&Traversable',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new HasPropertyType('bar'),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new IntegerType()], []),
			],
			ObjectShapeType::class,
			'object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new ConstantIntegerType(1)], []),
			],
			ObjectShapeType::class,
			'object{foo: 1}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['foo' => new StringType()], []),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectShapeType(['bar' => new StringType()], []),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(Traversable::class),
			],
			IntersectionType::class,
			'object{foo: int}&Traversable',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(\ObjectShapesAcceptance\Foo::class),
			],
			IntersectionType::class,
			'ObjectShapesAcceptance\Foo&object{foo: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(ClassWithFooIntProperty::class),
			],
			ObjectType::class,
			'ObjectShapesAcceptance\ClassWithFooIntProperty',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new ObjectType(\ObjectShapesAcceptance\FinalClass::class),
			],
			PHP_VERSION_ID < 80200 ? IntersectionType::class : NeverType::class,
			PHP_VERSION_ID < 80200 ? 'ObjectShapesAcceptance\FinalClass&object{foo: int}' : '*NEVER*=implicit',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(Traversable::class),
			],
			IntersectionType::class,
			'object{foo?: int}&Traversable',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(\ObjectShapesAcceptance\Foo::class),
			],
			IntersectionType::class,
			'ObjectShapesAcceptance\Foo&object{foo?: int}',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(ClassWithFooIntProperty::class),
			],
			ObjectType::class,
			'ObjectShapesAcceptance\ClassWithFooIntProperty',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(\ObjectShapesAcceptance\FinalClass::class),
			],
			PHP_VERSION_ID < 80200 ? IntersectionType::class : ObjectType::class,
			PHP_VERSION_ID < 80200 ? 'ObjectShapesAcceptance\FinalClass&object{foo?: int}' : 'ObjectShapesAcceptance\FinalClass',
		];
		yield [
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new ObjectType(\ObjectShapesAcceptance\Foo::class),
				new HasPropertyType('foo'),
			],
			IntersectionType::class,
			'ObjectShapesAcceptance\Foo&object{foo: int}',
		];
		yield [
			[
				new NeverType(true),
				new NonAcceptingNeverType(),
			],
			NonAcceptingNeverType::class,
			'never=explicit',
		];
		yield [
			[
				new UnionType([
					new ConstantArrayType([], []),
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					], [
						new ConstantBooleanType(true),
						new ConstantBooleanType(true),
					], optionalKeys: [0]),
					new ConstantArrayType([
						new ConstantStringType('a'),
						new ConstantStringType('c'),
					], [
						new ConstantBooleanType(true),
						new ConstantBooleanType(true),
					], optionalKeys: [0, 1]),
				]),
				new NonEmptyArrayType(),
			],
			UnionType::class,
			'array{a?: true, b: true}|non-empty-array{a?: true, c?: true}',
		];
		yield [
			[
				new ConstantArrayType([], []),
				new NonEmptyArrayType(),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				], optionalKeys: [0]),
				new NonEmptyArrayType(),
			],
			ConstantArrayType::class,
			'array{a?: true, b: true}',
		];
		yield [
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('c'),
				], [
					new ConstantBooleanType(true),
					new ConstantBooleanType(true),
				], optionalKeys: [0, 1]),
				new NonEmptyArrayType(),
			],
			IntersectionType::class,
			'non-empty-array{a?: true, c?: true}',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				new CallableType(),
			],
			CallableType::class,
			'pure-callable(): mixed',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				ClosureType::createPure(),
			],
			ClosureType::class,
			'pure-Closure',
		];
		yield [
			[
				new CallableType(isPure: TrinaryLogic::createMaybe()),
				new CallableType(isPure: TrinaryLogic::createYes()),
			],
			CallableType::class,
			'pure-callable(): mixed',
		];
		yield [
			[
				new ClosureType([], new MixedType(), impurePoints: [
					new SimpleImpurePoint('functionCall', 'foo', true),
				]),
				ClosureType::createPure(),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ClosureType([], new MixedType(), impurePoints: [
					new SimpleImpurePoint('functionCall', 'foo', false),
				]),
				ClosureType::createPure(),
			],
			ClosureType::class,
			'pure-Closure',
		];
		yield 'intersect of static and non-static closure' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createNo()),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield 'intersect of static and maybe-static closure' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createMaybe()),
			],
			ClosureType::class,
			'static-Closure(): mixed',
		];
		yield 'intersect of non-static and maybe-static closure' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createNo()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createMaybe()),
			],
			ClosureType::class,
			'Closure(): mixed',
		];
		yield 'intersect of two static closures' => [
			[
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
				new ClosureType([], new MixedType(), false, isStatic: TrinaryLogic::createYes()),
			],
			ClosureType::class,
			'static-Closure(): mixed',
		];

		$xy = new ConstantArrayType([
			new ConstantIntegerType(0),
		], [
			new ConstantStringType('xy'),
		]);
		$abxy = new ConstantArrayType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
		], [
			new ConstantStringType('ab'),
			new ConstantStringType('xy'),
		], [2], [1]);

		yield [
			[
				new UnionType([
					new ConstantArrayType([], []),
					$xy,
					$abxy,
				]),
				new UnionType([
					$xy,
					$abxy,
				]),
			],
			UnionType::class,
			"array{'xy'}|array{0: 'ab', 1?: 'xy'}",
		];

		yield [
			[
				new ConstantArrayType([], []),
				new UnionType([
					$xy,
					$abxy,
				]),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				new ConstantArrayType([], []),
				$abxy,
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				new ConstantStringType('FOO'),
				new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ConstantStringType('foo'),
				new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
			],
			ConstantStringType::class,
			'\'foo\'',
		];

		yield [
			[
				new ConstantStringType('foo'),
				new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				new ConstantStringType('FOO'),
				new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
			],
			ConstantStringType::class,
			'\'FOO\'',
		];

		$c = $reflectionProvider->getClass(C::class);

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		yield [
			[
				new GenericStaticType($c, [new StringType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new GenericStaticType($c, [new UnionType([
					new IntegerType(),
					new StringType(),
				])], null, [TemplateTypeVariance::createCovariant()]),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		yield [
			[
				new StaticType($c),
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new ObjectWithoutClassType(),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		yield [
			[
				new GenericStaticType($c, [new IntegerType()], null, [TemplateTypeVariance::createCovariant()]),
				new ObjectType($c->getName()),
			],
			GenericStaticType::class,
			'static(PHPStan\Generics\FunctionsAssertType\C<covariant int>)',
		];

		$nonFinalClass = $reflectionProvider->getClass(\NullCoalesceIsAlwaysFinal\Foo::class);
		$finalClass = $nonFinalClass->asFinal();

		yield [
			[
				new ObjectType($finalClass->getName(), classReflection: $finalClass),
				new ObjectType($nonFinalClass->getName(), classReflection: $nonFinalClass),
			],
			ObjectType::class,
			$nonFinalClass->getDisplayName() . '=final',
		];

		// https://github.com/phpstan/phpstan/issues/14348
		yield [
			[
				TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('a'),
					'T',
					new IntersectionType([new ObjectType('Iterator'), new ObjectType('Countable')]),
					TemplateTypeVariance::createInvariant(),
				),
				new MixedType(),
			],
			TemplateIntersectionType::class,
			'T of Countable&Iterator (function a(), parameter)',
		];

		yield [
			[
				new StringType(),
				new AccessoryNumericStringType(),
				new AccessoryDecimalIntegerStringType(),
			],
			IntersectionType::class,
			'decimal-int-string',
		];

		yield [
			[
				new StringType(),
				new AccessoryNumericStringType(),
				new AccessoryDecimalIntegerStringType(inverse: true),
			],
			IntersectionType::class,
			'non-decimal-int-string&numeric-string',
		];

		$decimalIntString = new IntersectionType([
			new StringType(),
			new AccessoryDecimalIntegerStringType(),
		]);
		$nonDecimalIntString = new IntersectionType([
			new StringType(),
			new AccessoryDecimalIntegerStringType(inverse: true),
		]);

		yield [
			[
				$decimalIntString,
				$nonDecimalIntString,
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				$decimalIntString,
				new IntersectionType([
					new StringType(),
					new AccessoryLowercaseStringType(),
				]),
			],
			IntersectionType::class,
			'decimal-int-string',
		];
		yield [
			[
				$nonDecimalIntString,
				new IntersectionType([
					new StringType(),
					new AccessoryLowercaseStringType(),
				]),
			],
			IntersectionType::class,
			'lowercase-string&non-decimal-int-string',
		];

		yield [
			[
				'non-empty-string',
				'numeric-string',
			],
			IntersectionType::class,
			'numeric-string',
		];
		yield [
			[
				'non-empty-string',
				'decimal-int-string',
			],
			IntersectionType::class,
			'decimal-int-string',
		];

		yield [
			[
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[
						new UnionType([new ConstantIntegerType(0), new ConstantIntegerType(1), new ConstantIntegerType(2), new ConstantIntegerType(3)]),
						new UnionType([new IntegerType(), new ObjectType('stdClass'), new StringType(), new NullType()]),
					],
				),
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[new IntegerType(), new ObjectType('stdClass')],
				),
			],
			ConstantArrayType::class,
			'array{0|1|2|3, stdClass}',
		];

		yield [
			[
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[new IntegerType(), new UnionType([
						new ConstantStringType('0'),
						new ConstantStringType('foo'),
					])],
				),
				new ConstantArrayType(
					[new ConstantIntegerType(0), new ConstantIntegerType(1)],
					[IntegerRangeType::createAllGreaterThanOrEqualTo(0), new IntersectionType([
						new StringType(),
						new AccessoryNonFalsyStringType(),
					])],
				),
			],
			ConstantArrayType::class,
			"array{int<0, max>, 'foo'}",
		];

		// current flawed behaviour (unknown sealedness)
		yield [
			[
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					],
					[
						new IntegerType(),
						new StringType(),
					],
				),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
					],
					[
						new IntegerType(),
					],
				),
			],
			ConstantArrayType::class,
			'array{a: int, b: string}',
		];

		// new behaviour with definitely sealed arrays
		yield [
			[
				'array{a: int, b: string}',
				'array{a: int}',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				'array{int, 0|\'foo\'}',
				'array{int<0, max>, non-falsy-string}',
			],
			ConstantArrayType::class,
			"array{int<0, max>, 'foo'}",
		];

		yield [
			[
				'array{a: int, b: string}',
				'array{a: int<0, max>, ...}',
			],
			ConstantArrayType::class,
			'array{a: int<0, max>, b: string} (unordered)',
		];

		yield [
			[
				'array{a: int, b: string, ...}',
				'array{a: int<0, max>, ...}',
			],
			ConstantArrayType::class,
			'array{a: int<0, max>, b: string, ...} (unordered)',
		];

		// both unsealed, disjoint known keys, default extras — union of known keys
		yield [
			[
				'array{a: int, ...}',
				'array{b: string, ...}',
			],
			ConstantArrayType::class,
			'array{a: int, b: string, ...} (unordered)',
		];

		// both unsealed, narrower unsealed value on right
		yield [
			[
				'array{a: int, ...<string, string>}',
				'array{a: int, ...<string, non-empty-string>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<string, non-empty-string>}',
		];

		// both unsealed, narrower unsealed key on right (array-key ∩ string = string)
		yield [
			[
				'array{a: int, ...<array-key, string>}',
				'array{a: int, ...<string, string>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<string, string>}',
		];

		// both unsealed, unsealed value types intersect to a narrower common type
		yield [
			[
				'array{...<int, int<0, max>>}',
				'array{...<int, int<min, 10>>}',
			],
			ArrayType::class,
			'array<int, int<0, 10>>',
		];

		yield [
			[
				'array{a: int, ...<int, int<0, max>>}',
				'array{a: int, ...<int, int<min, 10>>}',
			],
			ConstantArrayType::class,
			'array{a: int, ...<int, int<0, 10>>}',
		];

		// both unsealed, unsealed key types incompatible — no valid key overlap
		yield [
			[
				'array{...<int, string>}',
				'array{...<string, string>}',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		// both unsealed, unsealed value types incompatible
		yield [
			[
				'array{...<int, string>}',
				'array{...<int, int>}',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		// both unsealed: one side's known key conflicts with the other side's unsealed value type
		yield [
			[
				'array{a: int, ...}',
				'array{...<string, string>}',
			],
			ConstantArrayType::class,
			'array{a: *NEVER*, ...<string, string>}',
		];

		// both unsealed: known key value is compatible with other side's unsealed value
		yield [
			[
				'array{a: non-empty-string, ...}',
				'array{...<string, string>}',
			],
			ConstantArrayType::class,
			'array{a: non-empty-string, ...<string, string>}',
		];

		// both unsealed with same known key, value types incompatible at that key
		yield [
			[
				'array{a: int, ...}',
				'array{a: string, ...}',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		// sealed + unsealed where sealed's known key value doesn't fit unsealed's key type — incompatible
		yield [
			[
				'array{a: int}',
				'array{...<int, int>}',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		// sealed + unsealed where sealed is compatible with unsealed's unsealed types
		yield [
			[
				'array{a: int}',
				'array{...<string, int>}',
			],
			ConstantArrayType::class,
			'array{a: int}',
		];

		// intersection of two constant-scalar unions (constant-union fast path)
		yield [
			[
				'0|1|2|3',
				'2|3|4|5',
			],
			UnionType::class,
			'2|3',
		];

		yield [
			[
				"'a'|'b'|'c'",
				"'b'|'c'|'d'",
			],
			UnionType::class,
			"'b'|'c'",
		];

		yield [
			[
				'1|2',
				'3|4',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		yield [
			[
				'0|1',
				'1|2',
			],
			ConstantIntegerType::class,
			'1',
		];

		yield [
			[
				"0|1|'a'|'b'|null",
				"1|2|'a'|'c'|null",
			],
			UnionType::class,
			"1|'a'|null",
		];

		// a non-constant member makes the fast path bail to the normal distribution
		yield [
			[
				'0|1|2|non-empty-string',
				'1|2',
			],
			UnionType::class,
			'1|2',
		];

		// finite-union fast path: enum-case unions
		yield [
			[
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
					new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'ONE'),
				]),
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
					new EnumCaseObjectType('PHPStan\Fixture\AnotherTestEnum', 'TWO'),
				]),
			],
			UnionType::class,
			'PHPStan\Fixture\TestEnum::ONE|PHPStan\Fixture\TestEnum::TWO',
		];

		// finite-union fast path: mixed constant scalars + enum cases
		yield [
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				]),
				new UnionType([
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				]),
			],
			UnionType::class,
			'1|PHPStan\Fixture\TestEnum::ONE',
		];

		// a backed enum case (TestEnum::TWO = 2) must not be conflated with the integer 2
		yield [
			[
				new UnionType([
					new ConstantIntegerType(2),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				]),
				new UnionType([
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
					new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				]),
			],
			EnumCaseObjectType::class,
			'PHPStan\Fixture\TestEnum::TWO',
		];

		// a constant string '0'/'1' must not be conflated with the integer 0/1
		yield [
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantStringType('0'),
					new ConstantIntegerType(1),
					new ConstantStringType('1'),
				]),
				new UnionType([
					new ConstantStringType('0'),
					new ConstantIntegerType(1),
				]),
			],
			UnionType::class,
			"1|'0'",
		];

		yield [
			[
				new ArrayType(new MixedType(), new StrictMixedType()),
				new CallableType(),
			],
			IntersectionType::class,
			'non-empty-list<mixed>&callable(): mixed',
		];

		yield [
			[
				new ArrayType(new MixedType(), new IntegerType()),
				new CallableType(),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];

		// float ranges
		yield [
			[
				'float<1, 2>',
				'float<3, 4>',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<1, 2>',
				'float<2, 4>',
			],
			ConstantFloatType::class,
			'2.0',
		];
		yield [
			[
				'float<1, 2>',
				'float<1.5, 4>',
			],
			FloatRangeType::class,
			'float<1.5, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float<1.25, 1.5>',
			],
			FloatRangeType::class,
			'float<1.25, 1.5>',
		];
		yield [
			[
				'float<1, 2>',
				'float',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'2.0',
			],
			ConstantFloatType::class,
			'2.0',
		];
		yield [
			[
				'float<1, 2>',
				'3.0',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<1, 2>',
				'NAN',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<min, 0>',
				'float<0, max>',
			],
			ConstantFloatType::class,
			'0.0',
		];
		yield [
			[
				'float<min, -0.0>',
				'0.0',
			],
			ConstantFloatType::class,
			'0.0',
		];
		yield [
			[
				'float<1, max>',
				'INF',
			],
			ConstantFloatType::class,
			'INF',
		];
		yield [
			[
				'float<1, 2>',
				'int<1, 2>',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<1, 2>',
				'1',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<1, 2>',
				'numeric-string',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<1, 2>',
				'mixed',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'float<1, 2>|null',
			],
			FloatRangeType::class,
			'float<1.0, 2.0>',
		];
		yield [
			[
				'float<1, 2>',
				'1.0|1.5',
			],
			UnionType::class,
			'1.0|1.5',
		];
		yield [
			[
				'float<1, 2>',
				'float<5, 6>|int',
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		yield [
			[
				'float<0, max>',
				'float<min, 0>|NAN',
			],
			ConstantFloatType::class,
			'0.0',
		];
		// shapes that may have keys they do not list keep the keys of both
		yield [
			[
				new ConstantArrayType(
					[new ConstantStringType('label'), new ConstantStringType('column'), new ConstantStringType('reportData'), new ConstantStringType('metadata')],
					[
						new StringType(),
						new StringType(),
						new IntegerType(),
						new ConstantArrayType(
							[new ConstantStringType('metrics'), new ConstantStringType('dimension'), new ConstantStringType('columns')],
							[new ArrayType(new StringType(), new StringType()), new StringType(), new ArrayType(new StringType(), new StringType())],
							[0],
							[2],
						),
					],
					[0],
					[0, 1],
				),
				new ConstantArrayType(
					[new ConstantStringType('column'), new ConstantStringType('metadata')],
					[
						new StringType(),
						new ConstantArrayType(
							[new ConstantStringType('columns')],
							[new ArrayType(new StringType(), new StringType())],
						),
					],
				),
			],
			ConstantArrayType::class,
			'array{column: string, label?: string, metadata: array{columns: array<string, string>, dimension: string, metrics: array<string, string>}, reportData: int}',
		];
		// shapes that list the same keys in different orders hold no array together
		yield [
			[
				new ConstantArrayType([new ConstantStringType('a'), new ConstantStringType('b')], [new IntegerType(), new IntegerType()]),
				ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1]),
			],
			NeverType::class,
			'*NEVER*=implicit',
		];
		// the array that knows its key order keeps it
		yield [
			['array{a: int, b: int}', ConstantTypeHelper::getTypeFromValue(['b' => 2, 'a' => 1])],
			ConstantArrayType::class,
			'array{a: 1, b: 2}',
		];
		yield [
			[
				'array{a: int, b?: int, ...}',
				new ConstantArrayType([new ConstantStringType('b'), new ConstantStringType('a'), new ConstantStringType('c')], [new IntegerType(), new IntegerType(), new IntegerType()]),
			],
			ConstantArrayType::class,
			'array{a: int, b: int, c: int}',
		];
		// keys from shapes that each know their own order only
		yield [
			[
				'array{a: int, ...}',
				new ConstantArrayType([new ConstantStringType('b'), new ConstantStringType('c')], [new IntegerType(), new IntegerType()], [0], [], null, [new StringType(), new IntegerType()]),
			],
			ConstantArrayType::class,
			'array{a: int, b: int, c: int, ...<string, int>} (unordered)',
		];
		// a class written without type arguments and its star projection hold each other,
		// the intersection keeps the star projection in either order
		yield [
			['PHPStan\Type\Variance\Invariant', 'PHPStan\Type\Variance\Invariant<*>'],
			GenericObjectType::class,
			'PHPStan\Type\Variance\Invariant<*>',
		];
		yield [
			['PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant>', 'PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant<*>>'],
			GenericObjectType::class,
			'PHPStan\Type\Variance\Covariant<PHPStan\Type\Variance\Invariant<*>>',
		];
		// a generic object held by the other without holding it is the intersection
		yield [
			['PHPStan\Type\Test\C\Contravariant<DateTime>', 'PHPStan\Type\Test\C\Contravariant<DateTimeInterface>'],
			GenericObjectType::class,
			'PHPStan\Type\Test\C\Contravariant<DateTimeInterface>',
		];
	}

	/**
	 * @param list<Type|string> $types
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataIntersect')]
	public function testIntersect(
		array $types,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$types = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($types, $typeStringResolver): array {
			foreach ($types as $i => $type) {
				if (!is_string($type)) {
					continue;
				}

				$types[$i] = $typeStringResolver->resolve($type, null);
			}

			return $types;
		});

		$actualType = TypeCombinator::intersect(...$types);
		$this->assertSame(
			$expectedTypeDescription,
			self::describeForIntersectTest($actualType),
			sprintf('intersect(%s)', implode(', ', array_map(
				static fn (Type $type): string => $type->describe(VerbosityLevel::precise()),
				$types,
			))),
		);
		$this->assertInstanceOf($expectedTypeClass, $actualType);
	}

	/**
	 * @param list<Type|string> $types
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataIntersect')]
	public function testIntersectInversed(
		array $types,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$types = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($types, $typeStringResolver): array {
			foreach ($types as $i => $type) {
				if (!is_string($type)) {
					continue;
				}

				$types[$i] = $typeStringResolver->resolve($type, null);
			}

			return $types;
		});

		$actualType = TypeCombinator::intersect(...array_reverse($types));
		$this->assertSame(
			$expectedTypeDescription,
			self::describeForIntersectTest($actualType),
			sprintf('union(%s)', implode(', ', array_map(
				static fn (Type $type): string => $type->describe(VerbosityLevel::precise()),
				$types,
			))),
		);
		$this->assertInstanceOf($expectedTypeClass, $actualType);
	}

	private static function describeForIntersectTest(Type $type): string
	{
		$type = TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof ConstantArrayType) {
				return $traverse($type->sortKeys());
			}

			return $traverse($type);
		});
		$description = $type->describe(VerbosityLevel::precise());
		$unorderedShapes = [];
		$members = $type instanceof UnionType ? $type->getTypes() : [$type];
		foreach ($members as $member) {
			$constantArrays = $member->getConstantArrays();
			if (!$member->isConstantArray()->yes() || count($constantArrays) !== 1 || $constantArrays[0]->isKeyOrderKnown()) {
				continue;
			}
			$unorderedShapes[] = $member->describe(VerbosityLevel::precise());
		}
		if (count($members) === 1 && $unorderedShapes !== []) {
			$description .= ' (unordered)';
		} elseif ($unorderedShapes !== []) {
			$description .= sprintf(' (unordered: %s)', implode(', ', $unorderedShapes));
		}
		if ($type instanceof MixedType) {
			$description .= $type->isExplicitMixed() ? '=explicit' : '=implicit';
		}
		if ($type instanceof NeverType) {
			$description .= $type->isExplicit() ? '=explicit' : '=implicit';
		}
		if (get_class($type) === ObjectType::class && $type->isEnum()->no()) {
			$classReflection = $type->getClassReflection();
			if (
				$classReflection !== null
				&& $classReflection->hasFinalByKeywordOverride()
				&& $classReflection->isFinal()
			) {
				$description .= '=final';
			}
		}
		return $description;
	}

	public static function dataRemove(): array
	{
		return [
			[
				new ConstantBooleanType(true),
				new ConstantBooleanType(true),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new UnionType([
					new IntegerType(),
					new ConstantBooleanType(true),
				]),
				new ConstantBooleanType(true),
				IntegerType::class,
				'int',
			],
			[
				new UnionType([
					new ObjectType('Foo'),
					new ObjectType('Bar'),
				]),
				new ObjectType('Foo'),
				ObjectType::class,
				'Bar',
			],
			[
				new UnionType([
					new ObjectType('Foo'),
					new ObjectType('Bar'),
					new ObjectType('Baz'),
				]),
				new ObjectType('Foo'),
				UnionType::class,
				'Bar|Baz',
			],
			[
				new UnionType([
					new ArrayType(new MixedType(), new StringType()),
					new ArrayType(new MixedType(), new IntegerType()),
					new ObjectType('ArrayObject'),
				]),
				new ArrayType(new MixedType(), new IntegerType()),
				UnionType::class,
				'array<string>|ArrayObject',
			],
			[
				new IntersectionType([
					new StringType(),
					new AccessoryNumericStringType(),
				]),
				new IntersectionType([
					new StringType(),
					new AccessoryDecimalIntegerStringType(),
				]),
				IntersectionType::class,
				'numeric-string',
			],
			[
				new IntersectionType([
					new StringType(),
					new AccessoryDecimalIntegerStringType(),
				]),
				new IntersectionType([
					new StringType(),
					new AccessoryNumericStringType(),
				]),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ConstantBooleanType(true),
				new ConstantBooleanType(false),
				ConstantBooleanType::class,
				'true',
			],
			[
				new ConstantBooleanType(false),
				new ConstantBooleanType(true),
				ConstantBooleanType::class,
				'false',
			],
			[
				new ConstantBooleanType(true),
				new BooleanType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ConstantBooleanType(false),
				new BooleanType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new BooleanType(),
				new ConstantBooleanType(true),
				ConstantBooleanType::class,
				'false',
			],
			[
				new BooleanType(),
				new ConstantBooleanType(false),
				ConstantBooleanType::class,
				'true',
			],
			[
				new BooleanType(),
				new BooleanType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				StaticTypeFactory::falsey(),
				StaticTypeFactory::falsey(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				StaticTypeFactory::truthy(),
				StaticTypeFactory::truthy(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				StaticTypeFactory::truthy(),
				StaticTypeFactory::falsey(),
				MixedType::class,
				'mixed~(0|0.0|\'\'|\'0\'|array{}|false|null)',
			],
			[
				StaticTypeFactory::falsey(),
				StaticTypeFactory::truthy(),
				UnionType::class,
				'0|0.0|\'\'|\'0\'|array{}|false|null',
			],
			[
				new BooleanType(),
				StaticTypeFactory::falsey(),
				ConstantBooleanType::class,
				'true',
			],
			[
				new BooleanType(),
				StaticTypeFactory::truthy(),
				ConstantBooleanType::class,
				'false',
			],
			[
				new UnionType([
					new ConstantBooleanType(true),
					new IntegerType(),
				]),
				new BooleanType(),
				IntegerType::class,
				'int',
			],
			[
				new UnionType([
					new ConstantBooleanType(false),
					new IntegerType(),
				]),
				new BooleanType(),
				IntegerType::class,
				'int',
			],
			[
				new UnionType([
					new BooleanType(),
					new IntegerType(),
				]),
				new ConstantBooleanType(true),
				UnionType::class,
				'int|false',
			],
			[
				new UnionType([
					new BooleanType(),
					new IntegerType(),
				]),
				new ConstantBooleanType(false),
				UnionType::class,
				'int|true',
			],
			[
				new UnionType([
					new StringType(),
					new IntegerType(),
					new NullType(),
				]),
				new UnionType([
					new NullType(),
					new StringType(),
				]),
				IntegerType::class,
				'int',
			],
			[
				new IterableType(new MixedType(), new MixedType()),
				new ArrayType(new MixedType(), new MixedType()),
				ObjectType::class,
				'Traversable<mixed, mixed>',
			],
			[
				new IterableType(new MixedType(), new MixedType()),
				new ObjectType(Traversable::class),
				ArrayType::class,
				'array',
			],
			[
				new IterableType(new MixedType(), new MixedType()),
				new ObjectType(Iterator::class),
				IterableType::class,
				'iterable',
			],
			[
				new BenevolentUnionType([new IntegerType(), new StringType()]),
				new StringType(),
				IntegerType::class,
				'int',
			],
			[
				new BenevolentUnionType([new IntegerType(), new StringType()]),
				new IntegerType(),
				StringType::class,
				'string',
			],
			[
				new BenevolentUnionType([new IntegerType(), new StringType()]),
				new ConstantStringType('foo'),
				UnionType::class,
				'(int|string)',
			],
			[
				new BenevolentUnionType([new IntegerType(), new StringType()]),
				new ConstantIntegerType(1),
				UnionType::class,
				'(int<min, 0>|int<2, max>|string)',
			],
			[
				new BenevolentUnionType([new IntegerType(), new StringType()]),
				new UnionType([new IntegerType(), new StringType()]),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ArrayType(new MixedType(), new MixedType()),
				new ConstantArrayType([], []),
				IntersectionType::class,
				'non-empty-array',
			],
			[
				TypeCombinator::union(
					new ConstantArrayType([], []),
					new ConstantArrayType([
						new ConstantIntegerType(0),
					], [
						new StringType(),
					]),
				),
				new ConstantArrayType([], []),
				ConstantArrayType::class,
				'array{string}',
			],
			[
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new NonEmptyArrayType(),
				]),
				new NonEmptyArrayType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ArrayType(new MixedType(), new MixedType()),
				new NonEmptyArrayType(),
				ConstantArrayType::class,
				'array{}',
			],
			[
				new ArrayType(new MixedType(), new MixedType()),
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetType(new ConstantStringType('foo')),
				]),
				ArrayType::class,
				'array',
			],
			[
				new MixedType(),
				new IntegerType(),
				MixedType::class,
				'mixed~int',
			],
			[
				new MixedType(subtractedType: new IntegerType()),
				new IntegerType(),
				MixedType::class,
				'mixed~int',
			],
			[
				new MixedType(subtractedType: new IntegerType()),
				new StringType(),
				MixedType::class,
				'mixed~(int|string)',
			],
			[
				new MixedType(false),
				new MixedType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new MixedType(subtractedType: new StringType()),
				new MixedType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new MixedType(false),
				new MixedType(subtractedType: new StringType()),
				StringType::class,
				'string',
			],
			[
				new MixedType(subtractedType: new StringType()),
				new NeverType(),
				MixedType::class,
				'mixed~string',
			],
			[
				new ObjectType('Exception'),
				new ObjectType('InvalidArgumentException'),
				ObjectType::class,
				'Exception~InvalidArgumentException',
			],
			[
				new ObjectType('Exception', new ObjectType('InvalidArgumentException')),
				new ObjectType('LengthException'),
				ObjectType::class,
				'Exception~(InvalidArgumentException|LengthException)',
			],
			[
				new ObjectType('Exception'),
				new ObjectType('Throwable'),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ObjectType('Exception', new ObjectType('InvalidArgumentException')),
				new ObjectType('InvalidArgumentException'),
				ObjectType::class,
				'Exception~InvalidArgumentException',
			],
			[
				IntegerRangeType::fromInterval(3, 7),
				IntegerRangeType::fromInterval(2, 4),
				IntegerRangeType::class,
				'int<5, 7>',
			],
			[
				IntegerRangeType::fromInterval(3, 7),
				IntegerRangeType::fromInterval(3, 4),
				IntegerRangeType::class,
				'int<5, 7>',
			],
			[
				IntegerRangeType::fromInterval(3, 7),
				IntegerRangeType::fromInterval(5, 7),
				IntegerRangeType::class,
				'int<3, 4>',
			],
			[
				IntegerRangeType::fromInterval(3, 7),
				new ConstantIntegerType(3),
				IntegerRangeType::class,
				'int<4, 7>',
			],
			[
				new IntegerType(),
				IntegerRangeType::fromInterval(null, 7),
				IntegerRangeType::class,
				'int<8, max>',
			],
			[
				IntegerRangeType::fromInterval(0, 2),
				IntegerRangeType::fromInterval(-1, 3),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				IntegerRangeType::fromInterval(0, 2),
				IntegerRangeType::fromInterval(0, 3),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				IntegerRangeType::fromInterval(0, 2),
				IntegerRangeType::fromInterval(-1, 2),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				IntegerRangeType::fromInterval(0, 2),
				new IntegerType(),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				IntegerRangeType::fromInterval(null, 1),
				IntegerRangeType::fromInterval(4, null),
				IntegerRangeType::class,
				'int<min, 1>',
			],
			[
				IntegerRangeType::fromInterval(1, null),
				IntegerRangeType::fromInterval(null, -4),
				IntegerRangeType::class,
				'int<1, max>',
			],
			[
				new UnionType([
					IntegerRangeType::fromInterval(3, null),
					IntegerRangeType::fromInterval(null, 1),
				]),
				IntegerRangeType::fromInterval(4, null),
				UnionType::class,
				'3|int<min, 1>',
			],
			[
				new ConstantArrayType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				], [
					new StringType(),
					new StringType(),
				], [2]),
				new HasOffsetType(new ConstantIntegerType(1)),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ConstantArrayType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				], [
					new StringType(),
					new StringType(),
				], [2], [1]),
				new HasOffsetType(new ConstantIntegerType(1)),
				ConstantArrayType::class,
				'array{string}',
			],
			[
				new ConstantArrayType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				], [
					new StringType(),
					new StringType(),
				], [2], [1]),
				new HasOffsetType(new ConstantIntegerType(0)),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new MixedType(),
				new NeverType(),
				MixedType::class,
				'mixed',
			],
			[
				new ObjectWithoutClassType(),
				new NeverType(),
				ObjectWithoutClassType::class,
				'object',
			],
			[
				new ObjectType(stdClass::class),
				new NeverType(),
				ObjectType::class,
				'stdClass',
			],
			[
				TemplateTypeFactory::create(
					TemplateTypeScope::createWithClass('Foo'),
					'T',
					new BooleanType(),
					TemplateTypeVariance::createInvariant(),
				),
				new ConstantBooleanType(false),
				TemplateBooleanType::class,
				'T of true (class Foo, parameter)',
			],
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new HasPropertyType('foo'),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new HasPropertyType('foo'),
				ObjectShapeType::class,
				'object{}',
			],
			[
				new ObjectShapeType(['foo' => new IntegerType()], []),
				new HasPropertyType('bar'),
				ObjectShapeType::class,
				'object{foo: int}',
			],
			[
				new ObjectShapeType(['foo' => new IntegerType()], ['foo']),
				new HasPropertyType('bar'),
				ObjectShapeType::class,
				'object{foo?: int}',
			],
			[
				new IntersectionType([new ArrayType(new StringType(), new StringType()), new OversizedArrayType()]),
				new ConstantArrayType([], []),
				IntersectionType::class,
				'non-empty-array<string, string>&oversized-array',
			],
			[
				new ArrayType(new UnionType([new ConstantIntegerType(0), new StringType()]), new MixedType()),
				new HasOffsetValueType(new ConstantIntegerType(0), new MixedType()),
				ArrayType::class,
				'array<string, mixed>',
			],
			[
				new ArrayType(new UnionType([new ConstantIntegerType(0), new StringType()]), new IntegerType()),
				new HasOffsetValueType(new ConstantIntegerType(0), new IntegerType()),
				ArrayType::class,
				'array<string, int>',
			],
			[
				new ArrayType(new UnionType([new ConstantIntegerType(0), new StringType()]), new MixedType()),
				new HasOffsetValueType(new ConstantIntegerType(0), new StringType()),
				ArrayType::class,
				'array<0|string, mixed>',
			],
			// HasOffsetValueType with partial value overlap — narrow value, keep key mandatory
			[
				new ConstantArrayType(
					[new ConstantStringType('a')],
					[new UnionType([new StringType(), new IntegerType()])],
				),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				ConstantArrayType::class,
				'array{a: string}',
			],
			// HasOffsetValueType with partial value overlap — narrow value, keep key optional
			[
				new ConstantArrayType(
					[new ConstantStringType('a')],
					[new UnionType([new StringType(), new IntegerType()])],
					[0],
					[0],
				),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				ConstantArrayType::class,
				'array{a?: string}',
			],
			// HasOffsetValueType with full value overlap on optional key — remove key entirely
			[
				new ConstantArrayType(
					[new ConstantStringType('a')],
					[new IntegerType()],
					[0],
					[0],
				),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				ConstantArrayType::class,
				'array{}',
			],
			// HasOffsetValueType with partial value overlap — multi-key array
			[
				new ConstantArrayType(
					[new ConstantStringType('a'), new ConstantStringType('b')],
					[new UnionType([new StringType(), new IntegerType()]), new StringType()],
				),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				ConstantArrayType::class,
				'array{a: string, b: string}',
			],
			// HasOffsetValueType removing another HasOffsetValueType with same offset
			[
				new HasOffsetValueType(new ConstantStringType('a'), new UnionType([new StringType(), new IntegerType()])),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				HasOffsetValueType::class,
				'hasOffsetValue(\'a\', string)',
			],
			// HasOffsetValueType on IntersectionType — narrow value type through intersection
			[
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetValueType(new ConstantStringType('a'), new UnionType([new StringType(), new IntegerType()])),
				]),
				new HasOffsetValueType(new ConstantStringType('a'), new IntegerType()),
				IntersectionType::class,
				'non-empty-array&hasOffsetValue(\'a\', string)',
			],
			[
				new ObjectType('Bug15392Types\\SealedBase'),
				new UnionType([
					new ObjectType('Bug15392Types\\SealedBase'),
					new ObjectType('Bug15392Types\\Other'),
				]),
				NeverType::class,
				'*NEVER*=implicit',
			],
			[
				new ObjectType('Bug15392Types\\SealedBase'),
				new UnionType([
					new ObjectType('Bug15392Types\\SubA'),
					new ObjectType('Bug15392Types\\Other'),
				]),
				ObjectType::class,
				'Bug15392Types\\SubB',
			],
			[
				new ObjectType('PHPStan\\Fixture\\TestEnum'),
				new UnionType([
					new ObjectType('PHPStan\\Fixture\\TestEnum'),
					new ObjectType('stdClass'),
				]),
				NeverType::class,
				'*NEVER*=implicit',
			],
		];
	}

	/**
	 * @param class-string<Type> $expectedTypeClass
	 */
	#[DataProvider('dataRemove')]
	public function testRemove(
		Type $fromType,
		Type $type,
		string $expectedTypeClass,
		string $expectedTypeDescription,
	): void
	{
		$result = TypeCombinator::remove($fromType, $type);
		$actualTypeDescription = $result->describe(VerbosityLevel::precise());
		if ($result instanceof NeverType) {
			if ($result->isExplicit()) {
				$actualTypeDescription .= '=explicit';
			} else {
				$actualTypeDescription .= '=implicit';
			}
		}
		$this->assertSame($expectedTypeDescription, $actualTypeDescription);
		$this->assertInstanceOf($expectedTypeClass, $result);
	}

	public function testSpecificUnionConstantArray(): void
	{
		$arrays = [];
		for ($i = 0; $i < 5; $i++) {
			$array = new ConstantArrayType([], []);
			for ($j = 0; $j < 5; $j++) {
				$arrays[] = $array = $array->setOffsetValueType(new ConstantIntegerType($j), new StringType());
				if ($i !== $j) {
					continue;
				}

				$arrays[] = $array = $array->setOffsetValueType(new ConstantStringType('test'), new StringType());
			}
		}
		$resultType = TypeCombinator::union(...$arrays);
		$this->assertInstanceOf(UnionType::class, $resultType);
		$this->assertSame('array{0: string, 1: string, 2: string, 3: string, 4: string, test?: string}|array{0: string, 1: string, 2: string, 3: string, test: string, 4?: string}|array{0: string, 1: string, 2: string, test?: string}|array{0: string, 1: string, test: string, 2?: string}|array{0: string, test?: string}|list{0: string, 1?: string, 2?: string, 3?: string}', $resultType->describe(VerbosityLevel::precise()));
	}

	#[DataProvider('dataContainsNull')]
	public function testContainsNull(
		Type $type,
		bool $expectedResult,
	): void
	{
		$this->assertSame($expectedResult, TypeCombinator::containsNull($type));
	}

	public static function dataContainsNull(): iterable
	{
		yield [new NullType(), true];
		yield [new UnionType([new IntegerType(), new NullType()]), true];
		yield [new MixedType(), false];
	}

}
