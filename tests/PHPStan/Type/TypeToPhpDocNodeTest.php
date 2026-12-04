<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\FullyQualifiedNameNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NameNode;
use PHPStan\PhpDocParser\Ast\Type\RelativeNameNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryDecimalIntegerStringType;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use function sprintf;
use const INF;
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

class TypeToPhpDocNodeTest extends PHPStanTestCase
{

	public static function dataToPhpDocNode(): iterable
	{
		yield [
			new ArrayType(new MixedType(), new MixedType()),
			'array',
		];

		yield [
			new ArrayType(new MixedType(), new IntegerType()),
			'array<int>',
		];

		yield [
			new ArrayType(new IntegerType(), new IntegerType()),
			'array<int, int>',
		];

		yield [
			new MixedType(),
			'mixed',
		];

		yield [
			new ObjectType(stdClass::class),
			'\\stdClass',
		];

		yield [
			new ConstantArrayType([
				new ConstantStringType('foo'),
				new ConstantStringType('bar'),
				new ConstantStringType('baz'),
				new ConstantStringType('$ref'),
			], [
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
				new ConstantIntegerType(3),
				new ConstantIntegerType(4),
			], optionalKeys: [2]),
			'array{foo: 1, bar: 2, baz?: 3, \'$ref\': 4}',
		];

		yield [
			new ConstantArrayType([
				new ConstantStringType('1100-RB'),
			], [
				new ConstantIntegerType(1),
			], [0]),
			"array{'1100-RB': 1}",
		];

		yield [
			new ConstantArrayType([
				new ConstantStringType('Karlovy Vary'),
			], [
				new ConstantIntegerType(1),
			], [0]),
			"array{'Karlovy Vary': 1}",
		];

		yield [
			new ObjectShapeType([
				'1100-RB' => new ConstantIntegerType(1),
			], []),
			"object{'1100-RB': 1}",
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
				new ConstantIntegerType(3),
			], [
				new ConstantStringType('foo'),
				new ConstantStringType('bar'),
				new ConstantStringType('baz'),
			], optionalKeys: [2]),
			'array{1: \'foo\', 2: \'bar\', 3?: \'baz\'}',
		];

		yield [
			new ConstantIntegerType(42),
			'42',
		];

		yield [
			new ConstantFloatType(2.5),
			'2.5',
		];

		yield [
			new ConstantBooleanType(true),
			'true',
		];

		yield [
			new ConstantBooleanType(false),
			'false',
		];

		yield [
			new ConstantStringType('foo'),
			"'foo'",
		];

		yield [
			new GenericClassStringType(new ObjectType('stdClass')),
			'class-string<\\stdClass>',
		];

		yield [
			new GenericObjectType('stdClass', [
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
			]),
			'\\stdClass<1, 2>',
		];

		yield [
			new GenericObjectType('stdClass', [
				new StringType(),
				new IntegerType(),
				new MixedType(),
			], variances: [
				TemplateTypeVariance::createInvariant(),
				TemplateTypeVariance::createContravariant(),
				TemplateTypeVariance::createBivariant(),
			]),
			'\\stdClass<string, contravariant int, *>',
		];

		yield [
			new IterableType(new MixedType(), new MixedType()),
			'iterable',
		];

		yield [
			new IterableType(new MixedType(), new IntegerType()),
			'iterable<int>',
		];

		yield [
			new IterableType(new IntegerType(), new IntegerType()),
			'iterable<int, int>',
		];

		yield [
			new UnionType([new StringType(), new IntegerType()]),
			'(int | string)',
		];

		yield [
			new UnionType([new IntegerType(), new StringType()]),
			'(int | string)',
		];

		yield [
			new ObjectShapeType([
				'foo' => new ConstantIntegerType(1),
				'bar' => new StringType(),
				'baz' => new ConstantIntegerType(2),
			], ['baz']),
			'object{foo: 1, bar: string, baz?: 2}',
		];

		yield [
			new ConditionalType(
				new ObjectWithoutClassType(),
				new ObjectType('stdClass'),
				new IntegerType(),
				new StringType(),
				false,
			),
			'(object is \\stdClass ? int : string)',
		];

		yield [
			new ConditionalType(
				new ObjectWithoutClassType(),
				new ObjectType('stdClass'),
				new IntegerType(),
				new StringType(),
				true,
			),
			'(object is not \\stdClass ? int : string)',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryLiteralStringType()]),
			'literal-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]),
			'lowercase-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]),
			'uppercase-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
			'non-empty-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryNumericStringType()]),
			'numeric-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryLiteralStringType(), new AccessoryNonEmptyStringType()]),
			'(literal-string & non-empty-string)',
		];

		yield [
			new IntersectionType([new ArrayType(new IntegerType(), new StringType()), new NonEmptyArrayType()]),
			'non-empty-array<int, string>',
		];

		yield [
			new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()), new AccessoryArrayListType()]),
			'list<string>',
		];

		yield [
			new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()), new NonEmptyArrayType(), new AccessoryArrayListType()]),
			'non-empty-list<string>',
		];

		yield [
			new IntersectionType([new ClassStringType(), new AccessoryLiteralStringType()]),
			'(class-string & literal-string)',
		];

		yield [
			new IntersectionType([new GenericClassStringType(new ObjectType('Foo')), new AccessoryLiteralStringType()]),
			'(class-string<\\Foo> & literal-string)',
		];

		yield [
			new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()), new AccessoryArrayListType()]),
			'list',
		];

		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()),
				new NonEmptyArrayType(),
				new AccessoryArrayListType(),
			]),
			'non-empty-list',
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('foo'),
				new ConstantStringType('bar'),
			], isList: TrinaryLogic::createYes()),
			"array{'foo', 'bar'}",
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(2),
			], [
				new ConstantStringType('foo'),
				new ConstantStringType('bar'),
			]),
			"array{0: 'foo', 2: 'bar'}",
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('foo'),
				new ConstantStringType('bar'),
			], [2], [1], TrinaryLogic::createYes()),
			"list{0: 'foo', 1?: 'bar'}",
		];

		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new IntegerType()),
				new AccessoryArrayListType(),
			]),
			'list<int>',
		];
		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()),
				new AccessoryArrayListType(),
			]),
			'list',
		];
		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType(true)),
				new AccessoryArrayListType(),
			]),
			'list<mixed>',
		];
		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()),
				new AccessoryArrayListType(),
				new NonEmptyArrayType(),
			]),
			'non-empty-list',
		];
		yield [
			new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType(true)),
				new AccessoryArrayListType(),
				new NonEmptyArrayType(),
			]),
			'non-empty-list<mixed>',
		];
		yield [
			new IntersectionType([
				new ArrayType(new MixedType(), new MixedType()),
				new NonEmptyArrayType(),
			]),
			'non-empty-array',
		];
		yield [
			new IntersectionType([
				new ArrayType(new MixedType(), new MixedType(true)),
				new NonEmptyArrayType(),
			]),
			'non-empty-array<mixed>',
		];

		$listWithOptionalKeys = new ConstantArrayType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
			new ConstantIntegerType(2),
			new ConstantIntegerType(3),
		], [
			new StringType(),
			new StringType(),
			new StringType(),
			new StringType(),
		], [3], [2, 3], TrinaryLogic::createYes());

		yield [
			$listWithOptionalKeys,
			'list{0: string, 1: string, 2?: string, 3?: string}',
		];

		$listArrayWithAllOptionalKeys = new ConstantArrayType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
			new ConstantIntegerType(2),
			new ConstantIntegerType(3),
		], [
			new StringType(),
			new StringType(),
			new StringType(),
			new StringType(),
		], [3], [0, 1, 2, 3], TrinaryLogic::createYes());

		yield [
			$listArrayWithAllOptionalKeys,
			'list{0?: string, 1?: string, 2?: string, 3?: string}',
		];

		$constantArrayWithAllOptionalKeys = new ConstantArrayType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
			new ConstantIntegerType(2),
			new ConstantIntegerType(3),
		], [
			new StringType(),
			new StringType(),
			new StringType(),
			new StringType(),
		], [3], [0, 1, 2, 3], TrinaryLogic::createMaybe());

		yield [
			new IntersectionType([
				$constantArrayWithAllOptionalKeys,
				new NonEmptyArrayType(),
			]),
			'non-empty-array{0?: string, 1?: string, 2?: string, 3?: string}',
		];

		yield [
			new ClosureType(isStatic: TrinaryLogic::createYes()),
			'static-Closure',
		];

		yield [
			new ClosureType(impurePoints: [], isStatic: TrinaryLogic::createYes()),
			'static-pure-Closure',
		];

		yield [
			ClosureType::createPure(),
			'pure-Closure',
		];

		yield [
			FloatRangeType::fromInterval(1.0, 2.0),
			'float<1.0, 2.0>',
		];

		yield [
			FloatRangeType::fromInterval(-INF, 0.0),
			'float<min, 0.0>',
		];

		yield [
			FloatRangeType::fromInterval(-1.5, INF),
			'float<-1.5, max>',
		];

		yield [
			TypeCombinator::union(FloatRangeType::fromInterval(0.0, 1.0), new ConstantFloatType(NAN)),
			'(NAN | float<0.0, 1.0>)',
		];

		yield [
			new ConstantFloatType(-INF),
			'float<min, min>',
		];

		yield [
			new ConstantFloatType(INF),
			'INF',
		];

		yield [
			TypeCombinator::union(new ConstantFloatType(-INF), new NullType()),
			'(float<min, min> | null)',
		];

		yield [
			new ConstantStringType("foo\nbar\nbaz"),
			'"foo\nbar\nbaz"',
		];

		yield [
			new ConstantStringType("foo\rbar"),
			'"foo\rbar"',
		];

		yield [
			new ConstantStringType('foo */ bar'),
			'"foo *\x2f bar"',
		];

		yield [
			new ConstantStringType("\"\\\t\f\v\e\0\x7F\$a'*\n/"),
			'"\\"\\\\\\t\\f\\v\\e\\x00\\x7f$a\'*\\n/"',
		];

		yield [
			new ConstantStringType("\"\\\t\$a'"),
			"'\"\\\\\t\$a\\''",
		];

		yield [
			new ConstantArrayType([
				new ConstantStringType('a'),
				new ConstantStringType("foo\nbar"),
				new ConstantStringType("foo\rbar"),
				new ConstantStringType('*/'),
			], [
				new IntegerType(),
				new StringType(),
				new StringType(),
				new StringType(),
			]),
			'array{a: int, "foo\nbar": string, "foo\rbar": string, "*\x2f": string}',
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(2),
			], [
				new ConstantArrayType([new ConstantStringType('max')], [new ConstantFloatType(-INF)]),
				new StringType(),
			]),
			'array{0: array{max: float<min, min>}, 2: string}',
		];

		yield [
			new ObjectShapeType(['a' => new IntegerType(), "foo\nbar" => new StringType(), "foo\rbar" => new StringType()], []),
			'object{a: int, "foo\nbar": string, "foo\rbar": string}',
		];
	}

	#[DataProvider('dataToPhpDocNode')]
	public function testToPhpDocNode(Type $type, string $expected): void
	{
		$phpDocNode = $type->toPhpDocNode();

		$typeString = (string) $phpDocNode;
		$this->assertSame($expected, $typeString);

		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$parsedType = $typeStringResolver->resolve($typeString);

		// an array shape in PHPDoc names its keys without saying in which order they come
		$type = TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof ConstantArrayType) {
				$type = $type->forgetKeyOrder();
			}

			return $traverse($type);
		});
		$this->assertTrue($type->equals($parsedType), sprintf('%s->equals(%s)', $type->describe(VerbosityLevel::precise()), $parsedType->describe(VerbosityLevel::precise())));
	}

	public static function dataToPhpDocNodeWithoutCheckingEquals(): iterable
	{
		yield [
			new IntersectionType([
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
			]),
			'non-empty-list{0?: string, 1?: string, 2?: string, 3?: string}',
		];

		yield [
			new ConstantIntegerType(PHP_INT_MIN),
			(string) PHP_INT_MIN,
		];

		yield [
			new ConstantIntegerType(PHP_INT_MAX),
			(string) PHP_INT_MAX,
		];

		yield [
			new ConstantFloatType(9223372036854775807),
			'9.223372036854776E+18',
		];

		yield [
			new ConstantFloatType(-9223372036854775808),
			'-9.223372036854776E+18',
		];

		yield [
			new ConstantFloatType(2.35),
			'2.35',
		];

		yield [
			new ConstantFloatType(100),
			'100.0',
		];

		yield [
			new ConstantFloatType(8.202343767574732),
			'8.202343767574732',
		];

		yield [
			new ConstantFloatType(1e80),
			'1.0E+80',
		];

		yield [
			new ConstantFloatType(-5e-80),
			'-5.0E-80',
		];

		yield [
			new ConstantFloatType(0.0),
			'0.0',
		];

		yield [
			new ConstantFloatType(-0.0),
			'-0.0',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryDecimalIntegerStringType()]),
			'decimal-int-string',
		];

		yield [
			new IntersectionType([new StringType(), new AccessoryDecimalIntegerStringType(inverse: true)]),
			'non-decimal-int-string',
		];

		yield [
			new ClosureType(),
			'\\Closure',
		];
	}

	#[DataProvider('dataToPhpDocNodeWithoutCheckingEquals')]
	public function testToPhpDocNodeWithoutCheckingEquals(Type $type, string $expected): void
	{
		$phpDocNode = $type->toPhpDocNode();

		$typeString = (string) $phpDocNode;
		$this->assertSame($expected, $typeString);

		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$typeStringResolver->resolve($typeString);
	}

	public static function dataFromTypeStringToPhpDocNode(): iterable
	{
		foreach (self::dataToPhpDocNode() as [, $typeString]) {
			yield [$typeString];
		}

		yield ['callable'];
		yield ['callable(\\Foo): \\Bar'];
		yield ['callable(\\Foo=, \\Bar=): \\Bar'];
		yield ['\\Closure(\\Foo=, \\Bar=): \\Bar'];

		yield ['callable(\\Foo $foo): \\Bar'];
		yield ['callable(\\Foo $foo=, \\Bar $bar=): \\Bar'];
		yield ['\\Closure(\\Foo $foo=, \\Bar $bar=): \\Bar'];
		yield ['\\Closure(\\Foo $foo=, \\Bar $bar=): (\\Closure(\\Foo): \\Bar)'];

		yield ['array{a: int}'];
		yield ['array{a: int, ...}'];
		yield ['array{a: int, ...<\\Foo>}'];
		yield ['array{a: int, ...<int, \\Foo>}'];
		yield ['array{int, int, int, ...}'];
		yield ['array{int, int, int, ...<\\Foo>}'];
		yield ['array{int, int, int, ...<int, \\Foo>}'];

		yield ['list{0?: int, 1?: int, 2?: int, ...}'];
		yield ['list{0?: int, 1?: int, 2?: int, ...<\\Foo>}'];

		yield ['class-string-map<T of \\Foo, T>'];
		yield ['class-string-map<T of \\Foo, list<T>>'];
		yield ["array<K of 'a', list<K>>"];
	}

	#[DataProvider('dataFromTypeStringToPhpDocNode')]
	public function testFromTypeStringToPhpDocNode(string $typeString): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve($typeString);
		$this->assertSame($typeString, (string) $type->toPhpDocNode());

		$typeAgain = $typeStringResolver->resolve((string) $type->toPhpDocNode());
		$this->assertTrue($type->equals($typeAgain));
	}

	/**
	 * @return iterable<array{string, string}>
	 */
	public static function dataRecursiveTypeToPhpDocNode(): iterable
	{
		yield ['__recursive<array<string, string|__recursion>>', '__recursive<array<string, (__recursion | string)>>'];
		yield ['__recursive<array{value: int, next: __recursion|null}>', '__recursive<array{value: int, next: (__recursion | null)}>'];
		yield ['__recursive<array{value: int, children: list<__recursion>}>', '__recursive<array{value: int, children: list<__recursion>}>'];
		yield ['__recursive<non-empty-array<int, __recursion|null>>', '__recursive<non-empty-array<int, (__recursion | null)>>'];
		yield ['__recursive<list<__recursion|int>>', '__recursive<list<(__recursion | int)>>'];
		yield ['__recursive<iterable<__recursion|int>>', '__recursive<iterable<(__recursion | int)>>'];
		yield ['__recursive<object{next: __recursion|null}>', '__recursive<object{next: (__recursion | null)}>'];
		yield ['__recursive<callable(__recursion): __recursion>', '__recursive<callable(__recursion): __recursion>'];
		yield ['__recursive<\\Closure(__recursion): __recursion>', '__recursive<\\Closure(__recursion): __recursion>'];
		yield ['__recursive<\\ArrayObject<int, __recursion|int>>', '__recursive<\\ArrayObject<int, (__recursion | int)>>'];
		yield ['__recursive<array<string, __recursion|string>>|false', '(__recursive<array<string, (__recursion | string)>> | false)'];
		yield ['__recursive<array<string, __recursion|string>>&non-empty-array', '(__recursive<array<string, (__recursion | string)>> & non-empty-array)'];
		yield ['__recursive<list<__recursion|int>>&non-empty-array', '(__recursive<list<(__recursion | int)>> & non-empty-array)'];
		yield ['list<__recursive<array<string, __recursion|string>>>', 'list<__recursive<array<string, (__recursion | string)>>>'];
		yield ['array{a: __recursive<array<string, __recursion|string>>, b: __recursive<array<string, __recursion|string>>}', 'array{a: __recursive<array<string, (__recursion | string)>>, b: __recursive<array<string, (__recursion | string)>>}'];
		yield ['__recursive<array{inner: __recursive<array{value: int, next: __recursion|null}>, next: __recursion|null}>', '__recursive<array{inner: __recursive<array{value: int, next: (__recursion | null)}>, next: (__recursion | null)}>'];
		// `n: int` keeps the outer type from being a value of the inner one, which the union would absorb
		yield ['__recursive<array{a: __recursive<array<string, __recursion|__recursion<2>>>, n: int}>', '__recursive<array{a: __recursive<array<string, (__recursion | __recursion<2>)>>, n: int}>'];
		yield [
			'__recursive<array{a: __recursive<array{b: __recursive<array{c: __recursion|__recursion<2>|__recursion<3>|int}>}>}>',
			'__recursive<array{a: __recursive<array{b: __recursive<array{c: (__recursion | __recursion<2> | __recursion<3> | int)}>}>}>',
		];
		yield [
			'__recursive<array{a: __recursive<array{b: __recursive<array{c: __recursion<3>|int}>|__recursion}>}>',
			'__recursive<array{a: __recursive<array{b: (__recursion | array{c: (__recursion<2> | int)})}>}>',
		];
	}

	/**
	 * A recursive type prints in the stub notation, `__recursion<2>` for a reference to the one
	 * around the innermost one, and resolves from it to the same type.
	 */
	#[DataProvider('dataRecursiveTypeToPhpDocNode')]
	public function testRecursiveTypeToPhpDocNode(string $typeString, string $expected): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve($typeString);
		$this->assertSame($expected, (string) $type->toPhpDocNode());

		$typeAgain = $typeStringResolver->resolve($expected);
		$this->assertTrue($type->equals($typeAgain));
		$this->assertSame($expected, (string) $typeAgain->toPhpDocNode());
	}

	public function testRecursiveTypeUnfoldedToPhpDocNode(): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve('__recursive<array{a: __recursive<array<string, __recursion|__recursion<2>>>, n: int}>');

		// taken out of the type around it, the inner type holds that type itself, not a reference to it
		$inner = $type->getOffsetValueType(new ConstantStringType('a'));
		$this->assertSame('__recursive<array<string, (__recursion | __recursive<array{a: __recursive<array<string, (__recursion | __recursion<2>)>>, n: int}>)>>', (string) $inner->toPhpDocNode());
		$this->assertTrue($inner->isSuperTypeOf($typeStringResolver->resolve((string) $inner->toPhpDocNode()))->yes());
	}

	public function testCreatedRecursiveTypeToPhpDocNode(): void
	{
		$type = RecursiveType::create(static fn (Type $self): Type => new ArrayType(new StringType(), TypeCombinator::union(new StringType(), $self)));
		$this->assertSame('__recursive<array<string, (__recursion | string)>>', (string) $type->toPhpDocNode());

		// built elsewhere, it is the same type, but not with the same id
		$typeAgain = self::getContainer()->getByType(TypeStringResolver::class)->resolve((string) $type->toPhpDocNode());
		$this->assertTrue($type->isSuperTypeOf($typeAgain)->yes());
		$this->assertTrue($typeAgain->isSuperTypeOf($type)->yes());
	}

	/**
	 * @return iterable<array{string, string}>
	 */
	public static function dataNonDecimalIntegerLiteralToPhpDocNode(): iterable
	{
		yield ['0x1F', '31'];
		yield ['0X1f', '31'];
		yield ['0b101', '5'];
		yield ['0o17', '15'];
		yield ['017', '15'];
		yield ['-0x10', '-16'];
		yield ['1_000', '1000'];
		yield ['0x7FFF_FFFF_FFFF_FFFF', '9223372036854775807'];
		yield ['int<0, 0xFF>', 'int<0, 255>'];
		yield ['int<-0x80, 0x7F>', 'int<-128, 127>'];
		yield ['int<0o10, max>', 'int<8, max>'];
		yield ['array{0x10: int, 0b11: string}', 'array{16: int, 3: string}'];
		yield ['list{0x0: int, 0b1: string}', 'array{int, string}'];
	}

	#[DataProvider('dataNonDecimalIntegerLiteralToPhpDocNode')]
	public function testNonDecimalIntegerLiteralToPhpDocNode(string $typeString, string $expected): void
	{
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve($typeString);
		$this->assertSame($expected, (string) $type->toPhpDocNode());

		$typeAgain = $typeStringResolver->resolve($expected);
		$this->assertTrue($type->equals($typeAgain), sprintf('%s->equals(%s)', $type->describe(VerbosityLevel::precise()), $typeAgain->describe(VerbosityLevel::precise())));
	}

	/**
	 * @return iterable<array{string}>
	 */
	public static function dataLateResolvableArrayShapeToPhpDocNode(): iterable
	{
		yield ['array{TKey: int}'];
		yield ['array{TKey?: int}'];
		yield ['array{a: int, TKey: bool}'];
		yield ['array{int, TKey: bool}'];
		yield ['array{\'0 foo\': int, TKey: bool}'];
		yield ['non-empty-array{TKey: int}'];
		yield ['list{TKey: int}'];
		yield ['array{TKey: array{TKey: int}}'];
		yield ['array{TKey: int, ...}'];
		yield ['array{TKey: int, ...<bool>}'];
		yield ['array{TKey: int, ...<string, bool>}'];
		yield ['array{a: int, ...<TKey, bool>}'];
	}

	#[DataProvider('dataLateResolvableArrayShapeToPhpDocNode')]
	public function testLateResolvableArrayShapeToPhpDocNode(string $typeString): void
	{
		$nameScope = new NameScope(null, [], null, 'doFoo', new TemplateTypeMap([
			'TKey' => TemplateTypeFactory::create(
				TemplateTypeScope::createWithFunction('doFoo'),
				'TKey',
				new StringType(),
				TemplateTypeVariance::createInvariant(),
			),
		]));

		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve($typeString, $nameScope);
		$this->assertInstanceOf(LateResolvableArrayShapeType::class, $type);
		$this->assertSame($typeString, (string) $type->toPhpDocNode());

		$typeAgain = $typeStringResolver->resolve((string) $type->toPhpDocNode(), $nameScope);
		$this->assertTrue($type->equals($typeAgain));
	}

	/**
	 * @return iterable<array{string}>
	 */
	public static function dataLateResolvableObjectShapeToPhpDocNode(): iterable
	{
		yield ['object{TKey: int}'];
		yield ['object{TKey?: int}'];
		yield ['object{a: int, TKey: bool}'];
		yield ['object{\'0 foo\': int, TKey: bool}'];
		yield ['object{TKey: object{TKey: int}}'];
		yield ['array{TKey: object{TKey: int}}'];
	}

	#[DataProvider('dataLateResolvableObjectShapeToPhpDocNode')]
	public function testLateResolvableObjectShapeToPhpDocNode(string $typeString): void
	{
		$nameScope = new NameScope(null, [], null, 'doFoo', new TemplateTypeMap([
			'TKey' => TemplateTypeFactory::create(
				TemplateTypeScope::createWithFunction('doFoo'),
				'TKey',
				new StringType(),
				TemplateTypeVariance::createInvariant(),
			),
		]));

		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $typeStringResolver->resolve($typeString, $nameScope);
		$this->assertInstanceOf(LateResolvableType::class, $type);
		$this->assertSame($typeString, (string) $type->toPhpDocNode());

		$typeAgain = $typeStringResolver->resolve((string) $type->toPhpDocNode(), $nameScope);
		$this->assertTrue($type->equals($typeAgain));
	}

	/**
	 * @return iterable<array{Type}>
	 */
	public static function dataNamesResolveInNamespace(): iterable
	{
		yield [new ObjectType('Foo\\Bar')];
		yield [TypeCombinator::addNull(new ObjectType('Foo\\Bar'))];
		yield [new GenericObjectType('Foo\\Bar', [new ObjectType('Foo\\Baz')])];
		yield [new GenericClassStringType(new ObjectType('Foo\\Bar'))];
	}

	#[DataProvider('dataNamesResolveInNamespace')]
	public function testNamesResolveInNamespace(Type $type): void
	{
		// a use or namespace that would capture the name if it were printed relative
		$nameScope = new NameScope('Other', ['foo' => 'Some\\Foo', 'closure' => 'Some\\Closure']);

		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
		$typeAgain = $typeStringResolver->resolve((string) $type->toPhpDocNode(), $nameScope);
		$this->assertTrue($type->equals($typeAgain), sprintf('%s->equals(%s)', $type->describe(VerbosityLevel::precise()), $typeAgain->describe(VerbosityLevel::precise())));
	}

	public function testClosureResolvesInNamespaceWithClosureUse(): void
	{
		$nameScope = new NameScope('Other', ['closure' => 'Some\\Closure']);
		$typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);

		$this->assertSame(['Closure'], $typeStringResolver->resolve((string) (new ClosureType())->toPhpDocNode(), $nameScope)->getObjectClassNames());
	}

	public function testNameNodes(): void
	{
		$this->assertInstanceOf(FullyQualifiedNameNode::class, (new ObjectType('Foo\\Bar'))->toPhpDocNode());
		$this->assertInstanceOf(FullyQualifiedNameNode::class, (new ClosureType())->toPhpDocNode());

		$generic = (new GenericObjectType('Foo\\Bar', [new IntegerType()]))->toPhpDocNode();
		$this->assertInstanceOf(GenericTypeNode::class, $generic);
		$this->assertInstanceOf(FullyQualifiedNameNode::class, $generic->type);
		$this->assertNotInstanceOf(NameNode::class, $generic->genericTypes[0]);

		$closure = self::getContainer()->getByType(TypeStringResolver::class)->resolve('\\Closure(int): void')->toPhpDocNode();
		$this->assertInstanceOf(CallableTypeNode::class, $closure);
		$this->assertInstanceOf(FullyQualifiedNameNode::class, $closure->identifier);

		// keywords stay plain identifiers
		foreach ([
			new IntegerType(),
			new MixedType(true),
			new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
			new CallableType(),
			ClosureType::createPure(),
			TemplateTypeFactory::create(TemplateTypeScope::createWithFunction('foo'), 'T', null, TemplateTypeVariance::createInvariant()),
		] as $keywordType) {
			$this->assertNotInstanceOf(NameNode::class, $keywordType->toPhpDocNode(), $keywordType->describe(VerbosityLevel::precise()));
		}
	}

	/**
	 * @return iterable<array{TypeNode, string}>
	 */
	public static function dataResolveNameNodes(): iterable
	{
		// a NameNode is always a class, even when it is named like a keyword or a template type
		yield [new RelativeNameNode('Int'), 'App\\Int'];
		yield [new RelativeNameNode('T'), 'App\\T'];
		yield [new RelativeNameNode('Bar'), 'Vendor\\Bar'];
		yield [new FullyQualifiedNameNode('Int'), 'Int'];
		yield [new GenericTypeNode(new RelativeNameNode('List'), [new IdentifierTypeNode('int')]), 'App\\List<int>'];
		yield [new GenericTypeNode(new FullyQualifiedNameNode('Bar'), [new RelativeNameNode('T')]), 'Bar<App\\T>'];

		// plain identifiers keep resolving keywords and template types first
		yield [new IdentifierTypeNode('Int'), 'int'];
		yield [new IdentifierTypeNode('T'), 'T (function doFoo(), parameter)'];
		yield [new GenericTypeNode(new IdentifierTypeNode('List'), [new IdentifierTypeNode('T')]), 'list<T (function doFoo(), parameter)>'];
	}

	#[DataProvider('dataResolveNameNodes')]
	public function testResolveNameNodes(TypeNode $typeNode, string $expected): void
	{
		$nameScope = new NameScope('App', ['bar' => 'Vendor\\Bar'], null, 'doFoo', new TemplateTypeMap([
			'T' => TemplateTypeFactory::create(
				TemplateTypeScope::createWithFunction('doFoo'),
				'T',
				null,
				TemplateTypeVariance::createInvariant(),
			),
		]));

		$type = self::getContainer()->getByType(TypeNodeResolver::class)->resolve($typeNode, $nameScope);
		$this->assertSame($expected, $type->describe(VerbosityLevel::precise()));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/../../../conf/bleedingEdge.neon',
		];
	}

}
