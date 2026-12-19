<?php declare(strict_types = 1);

namespace PHPStan\Type\Constant;

use Closure;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IterableType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use function array_map;
use function is_string;
use function sprintf;

class ConstantArrayTypeTest extends PHPStanTestCase
{

	public static function dataAcceptsWithoutBleedingEdge(): array
	{
		// Build the unsealed shapes under an explicit toggle and return one array (no `yield`),
		// so the toggle is never held across a suspension point and cannot leak into other tests.
		return BleedingEdgeToggle::withBleedingEdge(false, static fn (): array => [
			[
				new ConstantArrayType([], []),
				new ConstantArrayType([], []),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([], []),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(7)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(7)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new IntegerType(), new IntegerType()),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new StringType(), new StringType()),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new MixedType(), new MixedType()),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new IterableType(new MixedType(), new IntegerType()),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantStringType('foo')], [new CallableType()]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantStringType('foo')], [new StringType()]),
				new ConstantArrayType([new ConstantStringType('foo'), new ConstantStringType('bar')], [new StringType(), new StringType()]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantStringType('foo')], [new StringType()]),
				new ConstantArrayType([new ConstantStringType('bar')], [new StringType()]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantStringType('foo')], [new StringType()]),
				new ConstantArrayType([new ConstantStringType('foo')], [new ConstantStringType('bar')]),
				TrinaryLogic::createYes(),
			],

			[
				TypeCombinator::union(
					new ConstantArrayType([
						new ConstantStringType('name'),
					], [
						new StringType(),
					]),
					new ConstantArrayType([
						new ConstantStringType('name'),
						new ConstantStringType('color'),
					], [
						new StringType(),
						new StringType(),
					]),
				),
				new ConstantArrayType([
					new ConstantStringType('name'),
					new ConstantStringType('color'),
					new ConstantStringType('year'),
				], [
					new StringType(),
					new StringType(),
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('name'),
					new ConstantStringType('color'),
					new ConstantStringType('year'),
				], [
					new StringType(),
					new StringType(),
					new IntegerType(),
				]),
				new MixedType(),
				TrinaryLogic::createYes(),
			],

			[
				TypeCombinator::union(
					new ConstantArrayType([], []),
					new ConstantArrayType([
						new ConstantStringType('name'),
						new ConstantStringType('color'),
					], [
						new StringType(),
						new StringType(),
					]),
				),
				new ConstantArrayType([
					new ConstantStringType('surname'),
				], [
					new StringType(),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new StringType(),
					new IntegerType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('test'),
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new StringType(),
					new IntegerType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('test'),
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new StringType(),
					new IntegerType(),
				], optionalKeys: [1]),
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('test'),
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('limit'),
				], [
					new IntegerType(),
				], optionalKeys: [0]),
				new ConstantArrayType([
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('limit'),
				], [
					new IntegerType(),
				], [0]),
				new ConstantArrayType([
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new StringType(),
					new StringType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('test'),
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('name'),
					new ConstantStringType('color'),
				], [
					new StringType(),
					new StringType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('color'),
				], [
					new ConstantStringType('test'),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('name'),
					new ConstantStringType('color'),
				], [
					new StringType(),
					new StringType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('sound'),
				], [
					new ConstantStringType('test'),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new StringType(),
					new StringType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new ConstantStringType('s'),
					new ConstantStringType('m'),
				], optionalKeys: [0, 1]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new StringType(),
					new IntegerType(),
				], optionalKeys: [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('sorton'),
					new ConstantStringType('limit'),
				], [
					new ConstantStringType('test'),
					new ConstantStringType('true'),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([], []),
				new NeverType(),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new NeverType(),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantStringType('test')], [new MixedType()]),
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetType(new ConstantStringType('test')),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantStringType('test')], [new StringType()]),
				new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetValueType(new ConstantStringType('test'), new StringType()),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantStringType('test')], [new MixedType()]),
				new UnionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetType(new ConstantStringType('test')),
				]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([new ConstantStringType('test')], [new StringType()]),
				new UnionType([
					new ArrayType(new MixedType(), new MixedType()),
					new HasOffsetValueType(new ConstantStringType('test'), new StringType()),
				]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([new ConstantStringType('test')], [new MixedType()]),
				new IntersectionType([
					new UnionType([new ArrayType(new MixedType(), new MixedType()), new IterableType(new MixedType(), new MixedType())]),
					new HasOffsetType(new ConstantStringType('test')),
				]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([], []),
				new ConstantArrayType([], []),
				TrinaryLogic::createYes(),
			],

			// empty array (with unknown sealedness) does not accept extra keys
			[
				new ConstantArrayType([], []),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				TrinaryLogic::createNo(),
				[],
			],

			// non-empty array (with unknown sealedness) accepts extra keys
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
				[],
			],
		]);
	}

	public static function dataAcceptsWithBleedingEdge(): array
	{
		// Build the sealed shapes under the bleeding-edge toggle, same no-`yield` rationale as above.
		return BleedingEdgeToggle::withBleedingEdge(true, static fn (): array => [
			// empty array (sealed) does not accept extra keys
			[
				new ConstantArrayType([], []),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				TrinaryLogic::createNo(),
				[],
			],

			// non-empty array (sealed) does not accept extra keys
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new IntegerType(),
				]),
				TrinaryLogic::createNo(),
				['Sealed array shape does not accept array with extra key \'b\'.'],
			],

			// sealed array does not accept general array
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ArrayType(new StringType(), new StringType()),
				TrinaryLogic::createNo(),
				['Sealed array shape can only accept a constant array. Extra keys are not allowed.'],
			],

			// sealed array does not accept unsealed array
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new ObjectType(stdClass::class)]),
				TrinaryLogic::createNo(),
				['Sealed array shape does not accept unsealed array shape.'],
			],

			// unsealed array accepts compatible general array
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				new IntersectionType([
					new ArrayType(new StringType(), new StringType()),
					new HasOffsetValueType(new ConstantStringType('a'), new StringType()),
				]),
				TrinaryLogic::createYes(),
				[],
			],

			// unsealed array does not accept incompatible general array (the error is in the keys already)
			[
				new ConstantArrayType([new ConstantStringType('a')], [new IntegerType()], unsealed: [new StringType(), new StringType()]),
				new IntersectionType([
					new ArrayType(new StringType(), new StringType()),
					new HasOffsetValueType(new ConstantStringType('a'), new StringType()),
				]),
				TrinaryLogic::createNo(),
				[],
			],

			// unsealed array does not accept incompatible general array (integer vs. string unsealed values)
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new IntegerType()]),
				new IntersectionType([
					new ArrayType(new StringType(), new StringType()),
					new HasOffsetValueType(new ConstantStringType('a'), new StringType()),
				]),
				TrinaryLogic::createNo(),
				[],
			],

			// unsealed array must check extra keys against its own unsealed types
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new StringType(),
				]),
				TrinaryLogic::createYes(),
				[],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new IntegerType(), new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantIntegerType(10),
				], [
					new StringType(),
					new StringType(),
				]),
				TrinaryLogic::createYes(),
				[],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new IntegerType(), new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new StringType(),
				]),
				TrinaryLogic::createNo(),
				[
					'Unsealed array key type int does not accept extra key type \'b\'.',
				],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new IntegerType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new StringType(),
				]),
				TrinaryLogic::createNo(),
				[
					'Unsealed array value type int does not accept extra offset \'b\' with value type string.',
				],
			],

			// unsealed array must check the other array unsealed types
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				TrinaryLogic::createYes(),
				[],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new IntegerType(), new StringType()]),
				TrinaryLogic::createNo(),
				[
					'Unsealed array key type string does not accept unsealed array key type int.',
				],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new StringType()]),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new StringType(), new IntegerType()]),
				TrinaryLogic::createNo(),
				[
					'Unsealed array value type string does not accept unsealed array value type int.',
				],
			],

			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new UnionType([
					new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
				[],
			],
		]);
	}

	/**
	 * @param array<string>|null $reasons
	 */
	#[DataProvider('dataAcceptsWithoutBleedingEdge')]
	#[DataProvider('dataAcceptsWithBleedingEdge')]
	public function testAccepts(Type $type, Type $otherType, TrinaryLogic $expectedResult, ?array $reasons = null): void
	{
		$actualResult = $type->accepts($otherType, true);
		$testDescription = sprintf('%s -> accepts(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise()));
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->result->describe(),
			$testDescription,
		);
		if ($reasons === null) {
			return;
		}

		$this->assertSame($reasons, $actualResult->reasons, $testDescription);
	}

	public function testKeyOrder(): void
	{
		$a = new ConstantStringType('a');
		$b = new ConstantStringType('b');
		$int = new IntegerType();
		$abOrdered = new ConstantArrayType([$a, $b], [$int, $int]);
		$baOrdered = new ConstantArrayType([$b, $a], [$int, $int]);
		$abUnordered = $abOrdered->forgetKeyOrder();
		$baUnordered = $baOrdered->forgetKeyOrder();

		// a shape that does not know its key order covers every order of its keys
		$this->assertTrue($abUnordered->isSuperTypeOf($baOrdered)->yes());
		$this->assertTrue($abUnordered->isSuperTypeOf($abOrdered)->yes());
		$this->assertTrue($baOrdered->isSuperTypeOf($abUnordered)->maybe());
		$this->assertTrue($abUnordered->accepts($baOrdered, true)->yes());
		$this->assertTrue($abUnordered->equals($baUnordered));
		$this->assertFalse($abUnordered->equals($abOrdered));
		$this->assertFalse($abOrdered->equals($baOrdered));

		$this->assertSame('array{a: int, b: int}(unordered)', TypeCombinator::union($abUnordered, $baOrdered)->describe(VerbosityLevel::cache()));
		$this->assertSame('array{a: int, b: int}(unordered)', TypeCombinator::union($baOrdered, $abUnordered)->describe(VerbosityLevel::cache()));
		$this->assertSame('array{b: int, a: int}', TypeCombinator::intersect($abUnordered, $baOrdered)->describe(VerbosityLevel::cache()));
		$this->assertSame('array{b: int, a: int}', TypeCombinator::intersect($baOrdered, $abUnordered)->describe(VerbosityLevel::cache()));
		$this->assertSame('array{a: int, b: int}(unordered)', TypeCombinator::remove($abUnordered, $baOrdered)->describe(VerbosityLevel::cache()));
		$this->assertInstanceOf(NeverType::class, TypeCombinator::remove($baOrdered, $abUnordered));

		// a shape that might be a list might also hold 0 and 1 in the other order
		$zero = new ConstantIntegerType(0);
		$one = new ConstantIntegerType(1);
		$maybeList = TrinaryLogic::createMaybe();
		$zeroOneOrdered = new ConstantArrayType([$zero, $one], [$int, $int], [2], isList: $maybeList);
		$oneZeroUnordered = new ConstantArrayType([$one, $zero], [$int, $int], [2], isList: $maybeList, keyOrderKnown: false);
		$this->assertTrue($zeroOneOrdered->isKeyOrderKnown());
		$this->assertFalse($oneZeroUnordered->isKeyOrderKnown());
		$this->assertTrue($zeroOneOrdered->isSuperTypeOf($oneZeroUnordered)->maybe());
		$this->assertTrue($zeroOneOrdered->accepts($oneZeroUnordered, true)->maybe());

		// a list holds its keys in their order whether its shape is ordered or not
		$list = new ConstantArrayType([$zero, $one], [$int, $int], [2], isList: TrinaryLogic::createYes(), keyOrderKnown: false);
		$this->assertTrue($list->isKeyOrderKnown());
	}

	public static function dataIsSuperTypeOfWithoutBleedingEdge(): array
	{
		// Build the unsealed shapes under an explicit toggle and return one array (no `yield`),
		// so the toggle is never held across a suspension point and cannot leak into other tests.
		return BleedingEdgeToggle::withBleedingEdge(false, static fn (): array => [
			[
				new ConstantArrayType([], []),
				new ConstantArrayType([], []),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([], []),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(7)], [new ConstantIntegerType(2)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(7)]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new IntegerType(), new IntegerType()),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new StringType(), new StringType()),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([new ConstantIntegerType(1)], [new ConstantIntegerType(2)]),
				new ArrayType(new MixedType(), new MixedType()),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([], []),
				new IterableType(new MixedType(false), new MixedType(true)),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0]),
				new ConstantArrayType([], []),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				new ConstantArrayType([], []),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				], [1], [0]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new StringType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new StringType(),
				]),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([], []),
				new ConstantArrayType([
					new ConstantStringType('foo'),
					new ConstantStringType('bar'),
				], [
					new IntegerType(),
					new IntegerType(),
				], [2], [0, 1]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				], [1], [0]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				]),
				new ConstantArrayType([
					new ConstantStringType('foo'),
				], [
					new IntegerType(),
				], [1], [0]),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new IntegerType(),
					new UnionType([new IntegerType(), new NullType()]),
				]),
				new ArrayType(new StringType(), new MixedType()),
				TrinaryLogic::createMaybe(),
			],

			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new IntegerType(),
					new UnionType([new IntegerType(), new NullType()]),
				]),
				new ArrayType(new StringType(), new StringType()),
				TrinaryLogic::createNo(),
			],

			[
				new ConstantArrayType([
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				], [
					new IntegerType(),
					new UnionType([new IntegerType(), new NullType()]),
				]),
				new ArrayType(new StringType(), new MixedType()),
				TrinaryLogic::createNo(),
			],

			// empty array (with unknown sealedness) does not accept extra keys
			[
				new ConstantArrayType([], []),
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				TrinaryLogic::createNo(),
			],

			// non-empty array (with unknown sealedness) accepts extra keys
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
			],
			// the same with the other shape sealed: its extra required key does not decide anything
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new IntegerType(),
				], unsealed: [new NeverType(true), new NeverType(true)]),
				TrinaryLogic::createYes(),
			],
			// a sealed shape against one with unknown sealedness and an extra required key
			[
				new ConstantArrayType([new ConstantStringType('a')], [new StringType()], unsealed: [new NeverType(true), new NeverType(true)]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new StringType(),
					new IntegerType(),
				]),
				TrinaryLogic::createYes(),
			],
		]);
	}

	public static function dataIsSuperTypeOfWithBleedingEdge(): array
	{
		// definite sealedness tests (bleeding edge), passed as type strings resolved under an
		// explicit toggle in the test method, so they carry no toggle-dependent objects here.
		return [
			// both sealed, same keys, compatible values
			['array{a: int, b: string}', 'array{a: int, b: string}', TrinaryLogic::createYes()],

			// both sealed, bigger vs smaller (subset) — sealed requires exact keys
			['array{a: int, b: string}', 'array{a: int}', TrinaryLogic::createNo()],
			['array{a: int}', 'array{a: int, b: string}', TrinaryLogic::createNo()],

			// both sealed, narrower value
			['array{a: int}', 'array{a: int<0, max>}', TrinaryLogic::createYes()],
			['array{a: int<0, max>}', 'array{a: int}', TrinaryLogic::createMaybe()],

			// both sealed, optional key in left only
			['array{a: int, b?: string}', 'array{a: int}', TrinaryLogic::createYes()],
			['array{a: int, b?: string}', 'array{a: int, b: string}', TrinaryLogic::createYes()],

			// both unsealed, compatible known keys + compatible unsealed
			['array{a: int, ...}', 'array{a: int<0, max>, ...}', TrinaryLogic::createYes()],
			['array{a: int<0, max>, ...}', 'array{a: int, ...}', TrinaryLogic::createMaybe()],

			// both unsealed, bigger known on right (right's extra fits left's unsealed extras)
			['array{a: int, ...}', 'array{a: int, b: string, ...}', TrinaryLogic::createYes()],

			// both unsealed, right has known key left doesn't require; left's unsealed must cover
			['array{a: int, ...<string, string>}', 'array{a: int, b: int, ...<string, string>}', TrinaryLogic::createNo()],
			['array{a: int, ...<string, string>}', 'array{a: int, b: non-empty-string, ...<string, string>}', TrinaryLogic::createYes()],

			// both unsealed, narrower unsealed value on right
			['array{a: int, ...<string, string>}', 'array{a: int, ...<string, non-empty-string>}', TrinaryLogic::createYes()],
			['array{a: int, ...<string, non-empty-string>}', 'array{a: int, ...<string, string>}', TrinaryLogic::createMaybe()],

			// both unsealed, narrower unsealed key on right (array-key ⊃ string)
			['array{a: int, ...<array-key, string>}', 'array{a: int, ...<string, string>}', TrinaryLogic::createYes()],
			['array{a: int, ...<string, string>}', 'array{a: int, ...<array-key, string>}', TrinaryLogic::createMaybe()],

			// both unsealed, incompatible unsealed key types
			['array{...<int, string>}', 'array{...<string, string>}', TrinaryLogic::createNo()],

			// both unsealed, incompatible unsealed value types
			['array{...<int, string>}', 'array{...<int, int>}', TrinaryLogic::createNo()],

			// unsealed vs sealed — sealed's extras must fit unsealed's unsealed
			['array{a: int, ...}', 'array{a: int, b: string}', TrinaryLogic::createYes()],
			['array{a: int, ...<string, int>}', 'array{a: int, b: string}', TrinaryLogic::createNo()],

			// sealed vs unsealed — unsealed might have extras sealed doesn't allow
			['array{a: int}', 'array{a: int, ...}', TrinaryLogic::createMaybe()],
			['array{a: int, b: string}', 'array{a: int<0, max>, ...}', TrinaryLogic::createMaybe()],

			// sealed vs unsealed where sealed's keys can't be in unsealed's extras
			['array{a: int}', 'array{...<int, int>}', TrinaryLogic::createNo()],

			// sealed vs unsealed where sealed fits unsealed's extras
			['array{a: int}', 'array{...<string, int>}', TrinaryLogic::createMaybe()],
		];
	}

	/**
	 * @param ConstantArrayType|string $type
	 * @param Type|string $otherType
	 */
	#[DataProvider('dataIsSuperTypeOfWithoutBleedingEdge')]
	#[DataProvider('dataIsSuperTypeOfWithBleedingEdge')]
	public function testIsSuperTypeOf($type, $otherType, TrinaryLogic $expectedResult): void
	{
		// Fetch the resolver - and thereby build the container - *before* entering the
		// bleeding-edge window. Building a container resets the global BleedingEdgeToggle to
		// the container's config value (ContainerFactory), which would otherwise clobber the
		// toggle set below and make the type strings resolve to legacy (non-sealed) shapes.
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);

		[$type, $otherType] = BleedingEdgeToggle::withBleedingEdge(true, static function () use ($resolver, $type, $otherType): array {
			if (is_string($type)) {
				$type = $resolver->resolve($type, null);
			}
			if (is_string($otherType)) {
				$otherType = $resolver->resolve($otherType, null);
			}

			return [$type, $otherType];
		});

		$actualResult = $type->isSuperTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public function testSealedArrayShapesCannotBeIntersectedReasonIsLazy(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);

		[$type, $otherType] = BleedingEdgeToggle::withBleedingEdge(true, static fn (): array => [
			$resolver->resolve('array{foo: int}', null),
			$resolver->resolve('array{bar: string}', null),
		]);

		$result = $type->isSuperTypeOf($otherType);
		$this->assertTrue($result->no());

		// The expensive describe()-based reason must not be built eagerly during the
		// isSuperTypeOf() hot path - it is only materialized on demand via getReasons().
		$this->assertSame([], $result->reasons);
		$this->assertSame([
			'Sealed array shapes array{foo: int} and array{bar: string} cannot be intersected. Unseal at least one of them with ... syntax. Learn more: https://phpstan.org/blog/phpstan-2-2-unsealed-array-shapes-safer-array-keys',
		], $result->getReasons());
	}

	public static function dataInferTemplateTypes(): array
	{
		$templateType = static fn ($name): Type => TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('a'),
			$name,
			new MixedType(),
			TemplateTypeVariance::createInvariant(),
		);

		return [
			'receive constant array' => [
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					],
					[
						new StringType(),
						new IntegerType(),
					],
				),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					],
					[
						$templateType('T'),
						$templateType('U'),
					],
				),
				['T' => 'string', 'U' => 'int'],
			],
			'receive constant array int' => [
				new ConstantArrayType(
					[
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
					],
					[
						new StringType(),
						new IntegerType(),
					],
				),
				new ConstantArrayType(
					[
						new ConstantIntegerType(0),
						new ConstantIntegerType(1),
					],
					[
						$templateType('T'),
						$templateType('U'),
					],
				),
				['T' => 'string', 'U' => 'int'],
			],
			'receive incompatible constant array' => [
				new ConstantArrayType(
					[
						new ConstantStringType('c'),
					],
					[
						new StringType(),
					],
				),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					],
					[
						$templateType('T'),
						$templateType('U'),
					],
				),
				[],
			],
			'receive mixed' => [
				new MixedType(),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
					],
					[
						$templateType('T'),
					],
				),
				[],
			],
			'receive array' => [
				new ArrayType(new MixedType(), new StringType()),
				new ConstantArrayType(
					[
						new ConstantStringType('a'),
					],
					[
						$templateType('T'),
					],
				),
				['T' => 'string'],
			],
		];
	}

	/**
	 * @param array<string,string> $expectedTypes
	 */
	#[DataProvider('dataInferTemplateTypes')]
	public function testResolveTemplateTypes(Type $received, Type $template, array $expectedTypes): void
	{
		$result = $template->inferTemplateTypes($received);

		$this->assertSame(
			$expectedTypes,
			array_map(static fn (Type $type): string => $type->describe(VerbosityLevel::precise()), $result->getTypes()),
		);
	}

	#[DataProvider('dataIsCallable')]
	public function testIsCallable(ConstantArrayType $type, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isCallable();
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isCallable()', $type->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataIsCallable(): iterable
	{
		yield 'zero items' => [
			new ConstantArrayType([], []),
			TrinaryLogic::createNo(),
		];

		yield 'function name' => [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ConstantStringType('strlen'),
			]),
			TrinaryLogic::createNo(),
		];

		yield 'existing static method' => [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType(Closure::class, true),
				new ConstantStringType('bind'),
			]),
			TrinaryLogic::createYes(),
		];

		yield 'non-existing static method' => [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType(Closure::class, true),
				new ConstantStringType('foobar'),
			]),
			TrinaryLogic::createNo(),
		];

		yield 'existing static method but not a class string' => [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('Closure'),
				new ConstantStringType('bind'),
			]),
			TrinaryLogic::createYes(),
		];

		yield 'existing static method but with string keys' => [
			new ConstantArrayType([
				new ConstantStringType('a'),
				new ConstantStringType('b'),
			], [
				new ConstantStringType(Closure::class, true),
				new ConstantStringType('bind'),
			]),
			TrinaryLogic::createNo(),
		];

		yield 'class-string' => [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new GenericClassStringType(new ObjectType(Closure::class)),
				new ConstantStringType('bind'),
			]),
			TrinaryLogic::createYes(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ClassStringType(),
				new StringType(),
			]),
			TrinaryLogic::createMaybe(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ObjectWithoutClassType(),
				new StringType(),
			]),
			TrinaryLogic::createMaybe(),
		];

		$never = new NeverType(true);
		$sealed = [$never, $never];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ObjectWithoutClassType(),
				new StringType(),
			], unsealed: $sealed),
			TrinaryLogic::createMaybe(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ObjectWithoutClassType(),
				new StringType(),
			], unsealed: [new IntegerType(), new StringType()]),
			TrinaryLogic::createMaybe(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new GenericClassStringType(new ObjectType(Closure::class)),
				new ConstantStringType('bind'),
			], unsealed: [new IntegerType(), new StringType()]),
			TrinaryLogic::createMaybe(), // extra keys would void the callable-ness
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ObjectWithoutClassType(),
			], unsealed: [new IntegerType(), new StringType()]),
			TrinaryLogic::createMaybe(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ObjectWithoutClassType(),
			], unsealed: $sealed),
			TrinaryLogic::createNo(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ObjectWithoutClassType(),
			], unsealed: [IntegerRangeType::createAllGreaterThanOrEqualTo(2), new StringType()]),
			TrinaryLogic::createNo(),
		];

		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ObjectWithoutClassType(),
			], unsealed: [new StringType(), new StringType()]),
			TrinaryLogic::createNo(),
		];

		// Only key 0 explicit, value at key 1 from unsealed can never be
		// a non-falsy-string (int → not a string at all).
		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
			], [
				new ObjectWithoutClassType(),
			], unsealed: [new IntegerType(), new IntegerType()]),
			TrinaryLogic::createNo(),
		];

		// Only key 1 explicit, value at key 0 from unsealed must be
		// object|class-string; int can never be that.
		yield [
			new ConstantArrayType([
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('bind'),
			], unsealed: [new IntegerType(), new IntegerType()]),
			TrinaryLogic::createNo(),
		];

		// Only key 1 explicit, value at key 0 from unsealed is a plain
		// string — `string ∩ (object|class-string) = class-string`, so
		// it could line up.
		yield [
			new ConstantArrayType([
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('bind'),
			], unsealed: [new IntegerType(), new StringType()]),
			TrinaryLogic::createMaybe(),
		];

		// Sealed three-element array is never a callable (callable
		// shape has exactly two slots).
		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
			], [
				new GenericClassStringType(new ObjectType(Closure::class)),
				new ConstantStringType('bind'),
				new ConstantStringType('extra'),
			]),
			TrinaryLogic::createNo(),
		];

		// Sealed two-element array with a stray non-callable key
		// position is never a callable.
		yield [
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(5),
			], [
				new GenericClassStringType(new ObjectType(Closure::class)),
				new ConstantStringType('bind'),
			]),
			TrinaryLogic::createNo(),
		];

		// Fully open `array{...<mixed, mixed>}`: callable iff actual
		// extras happen to land on `[0 => object|class-string,
		// 1 => non-falsy-string]` — uncertain by construction.
		yield [
			new ConstantArrayType([], [], unsealed: [new MixedType(), new MixedType()]),
			TrinaryLogic::createMaybe(),
		];

		// Empty value, no explicit keys, sealed → empty array → No.
		// (Already covered by the 'zero items' case above; included here
		// as a foil for the open-shape variant.)
	}

	public static function dataValuesArray(): iterable
	{
		yield 'empty' => [
			new ConstantArrayType([], []),
			new ConstantArrayType([], []),
		];

		yield 'non-optional' => [
			new ConstantArrayType([
				new ConstantIntegerType(10),
				new ConstantIntegerType(11),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
			], [20], isList: TrinaryLogic::createNo()),
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
			], [2], isList: TrinaryLogic::createYes()),
		];

		yield 'optional-1' => [
			new ConstantArrayType([
				new ConstantIntegerType(10),
				new ConstantIntegerType(11),
				new ConstantIntegerType(12),
				new ConstantIntegerType(13),
				new ConstantIntegerType(14),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				new ConstantStringType('c'),
				new ConstantStringType('d'),
				new ConstantStringType('e'),
			], [15], [1, 3], TrinaryLogic::createNo()),
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
				new ConstantIntegerType(3),
				new ConstantIntegerType(4),
			], [
				new ConstantStringType('a'),
				new UnionType([new ConstantStringType('b'), new ConstantStringType('c')]),
				new UnionType([new ConstantStringType('c'), new ConstantStringType('d'), new ConstantStringType('e')]),
				new UnionType([new ConstantStringType('d'), new ConstantStringType('e')]),
				new ConstantStringType('e'),
			], [3, 4, 5], [3, 4], TrinaryLogic::createYes()),
		];

		yield 'optional-2' => [
			new ConstantArrayType([
				new ConstantIntegerType(10),
				new ConstantIntegerType(11),
				new ConstantIntegerType(12),
				new ConstantIntegerType(13),
				new ConstantIntegerType(14),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				new ConstantStringType('c'),
				new ConstantStringType('d'),
				new ConstantStringType('e'),
			], [15], [0, 2, 4], TrinaryLogic::createNo()),
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
				new ConstantIntegerType(3),
				new ConstantIntegerType(4),
			], [
				new UnionType([new ConstantStringType('a'), new ConstantStringType('b')]),
				new UnionType([new ConstantStringType('b'), new ConstantStringType('c'), new ConstantStringType('d')]),
				new UnionType([new ConstantStringType('c'), new ConstantStringType('d'), new ConstantStringType('e')]),
				new UnionType([new ConstantStringType('d'), new ConstantStringType('e')]),
				new ConstantStringType('e'),
			], [2, 3, 4, 5], [2, 3, 4], TrinaryLogic::createYes()),
		];

		yield 'optional-at-end-and-list' => [
			new ConstantArrayType([
				new ConstantIntegerType(10),
				new ConstantIntegerType(11),
				new ConstantIntegerType(12),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				new ConstantStringType('c'),
			], [11, 12, 13], [1, 2], TrinaryLogic::createYes()),
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				new ConstantStringType('c'),
			], [1, 2, 3], [1, 2], TrinaryLogic::createYes()),
		];

		yield 'optional-at-end-but-not-list' => [
			new ConstantArrayType([
				new ConstantIntegerType(10),
				new ConstantIntegerType(11),
				new ConstantIntegerType(12),
			], [
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				new ConstantStringType('c'),
			], [11, 12, 13], [1, 2], TrinaryLogic::createNo()),
			new ConstantArrayType([
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				new ConstantIntegerType(2),
			], [
				new ConstantStringType('a'),
				new UnionType([new ConstantStringType('b'), new ConstantStringType('c')]),
				new ConstantStringType('c'),
			], [1, 2, 3], [1, 2], TrinaryLogic::createYes()),
		];
	}

	#[DataProvider('dataValuesArray')]
	public function testValuesArray(ConstantArrayType $type, ConstantArrayType $expectedType): void
	{
		$actualType = $type->getValuesArray();
		$message = sprintf(
			'Values array of %s is %s, but should be %s',
			$type->describe(VerbosityLevel::precise()),
			$actualType->describe(VerbosityLevel::precise()),
			$expectedType->describe(VerbosityLevel::precise()),
		);
		$this->assertTrue($expectedType->equals($actualType), $message);
		$this->assertSame($expectedType->isList(), $actualType->isList());
		$this->assertSame($expectedType->getNextAutoIndexes(), $actualType->getNextAutoIndexes());
	}

	public static function dataHasOffsetValueType(): array
	{
		return [
			[
				new ConstantArrayType([new ConstantIntegerType(0)], [new ConstantStringType('a')]),
				new ConstantArrayType([new ConstantIntegerType(0)], [new ConstantStringType('a')]),
				TrinaryLogic::createNo(),
			],
		];
	}

	#[DataProvider('dataHasOffsetValueType')]
	public function testHasOffsetValueType(
		ConstantArrayType $type,
		Type $offsetType,
		TrinaryLogic $expectedResult,
	): void
	{
		$actualResult = $type->hasOffsetValueType($offsetType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> hasOffsetValueType(%s)', $type->describe(VerbosityLevel::precise()), $offsetType->describe(VerbosityLevel::precise())),
		);
	}

	public function testEqualsTreatsLegacyNullAndSealedMarkerAsEqual(): void
	{
		$bleedingEdgeBackup = BleedingEdgeToggle::isBleedingEdge();

		try {
			// Pre-bleeding-edge construction leaves the unsealed slot null
			// (`isUnsealed()` answers `Maybe`).
			BleedingEdgeToggle::setBleedingEdge(false);
			$legacyNull = new ConstantArrayType([new ConstantStringType('a')], [new IntegerType()]);

			// Bleeding-edge construction seeds the `[NeverType, NeverType]`
			// sealed marker (`isUnsealed()` answers `No`).
			BleedingEdgeToggle::setBleedingEdge(true);
			$sealedMarker = new ConstantArrayType([new ConstantStringType('a')], [new IntegerType()]);

			// Both represent the same sealed shape, so they must compare
			// equal in both directions — this mismatch is what made the
			// `TypeToPhpDocNode` round-trip fail under old PHPUnit (data
			// providers run before the container enables bleeding edge).
			$this->assertTrue($legacyNull->equals($sealedMarker), 'legacy-null should equal sealed-marker');
			$this->assertTrue($sealedMarker->equals($legacyNull), 'sealed-marker should equal legacy-null');
		} finally {
			BleedingEdgeToggle::setBleedingEdge($bleedingEdgeBackup);
		}
	}

	public function testSealedness(): void
	{
		BleedingEdgeToggle::withBleedingEdge(false, function () {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			$array = $builder->getArray();
			$this->assertInstanceOf(ConstantArrayType::class, $array);
			$this->assertSame(TrinaryLogic::createMaybe()->describe(), $array->isSealed()->describe());
			$this->assertSame(TrinaryLogic::createMaybe()->describe(), $array->isUnsealed()->describe());
		});

		BleedingEdgeToggle::withBleedingEdge(true, function () {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			$array = $builder->getArray();
			$this->assertInstanceOf(ConstantArrayType::class, $array);
			$this->assertSame(TrinaryLogic::createYes()->describe(), $array->isSealed()->describe());
			$this->assertSame(TrinaryLogic::createNo()->describe(), $array->isUnsealed()->describe());

			$builder = ConstantArrayTypeBuilder::createEmpty();
			$builder->makeUnsealed(new IntegerType(), new StringType());
			$array = $builder->getArray();
			// No known keys + real unsealed extras now collapses to a general ArrayType
			// (see ConstantArrayTypeBuilder::getArray).
			$this->assertInstanceOf(ArrayType::class, $array);
			$this->assertSame('array<int, string>', $array->describe(VerbosityLevel::precise()));
		});
	}

	/**
	 * @param list<array{int|string, Type, bool}> $items
	 */
	private function buildShape(array $items): ConstantArrayType
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		$builder->makeKeyOrderKnown();
		foreach ($items as [$key, $valueType, $optional]) {
			$keyType = is_string($key) ? new ConstantStringType($key) : new ConstantIntegerType($key);
			$builder->setOffsetValueType($keyType, $valueType, $optional);
		}
		$array = $builder->getArray();
		$this->assertInstanceOf(ConstantArrayType::class, $array);

		return $array;
	}

	/**
	 * @return iterable<string, array{bool, string}>
	 */
	public static function dataMakeListProjectsSealedShapeButKeepsUnsealedKeys(): iterable
	{
		// Sealed (bleeding edge): key 2 can never appear in a list, so makeList()
		// drops it and projects to the prefix.
		yield 'sealed shape drops the gap key' => [true, 'array{int}'];

		// Unsealed: extras may fill the gap, so key 2 is reachable and every key
		// is kept.
		yield 'unsealed shape keeps the gap key' => [false, 'array{0: int, 2?: string}'];
	}

	#[DataProvider('dataMakeListProjectsSealedShapeButKeepsUnsealedKeys')]
	public function testMakeListProjectsSealedShapeButKeepsUnsealedKeys(bool $bleedingEdge, string $expectedList): void
	{
		// A shape with an optional key past the gap at 1 (2? here).
		BleedingEdgeToggle::withBleedingEdge($bleedingEdge, function () use ($expectedList): void {
			$array = $this->buildShape([[0, new IntegerType(), false], [2, new StringType(), true]]);
			$this->assertSame(TrinaryLogic::createMaybe()->describe(), $array->isList()->describe());
			$this->assertSame($expectedList, $array->makeList()->describe(VerbosityLevel::precise()));
		});
	}

	/**
	 * @return iterable<string, array{bool, list<array{int|string, Type, bool}>, list<array{int|string, Type, bool}>, TrinaryLogic}>
	 */
	public static function dataMergeWithRecomputesListnessOfSealedShape(): iterable
	{
		// Bleeding edge (shapes carry real unsealed markers) exercises the main
		// mergeWith() path; without it (unsealed === null) legacyMergeWith() runs,
		// which recomputes over $this's keys only.

		// Two pure lists merge into a list, even though the merged shape read with
		// independent optional keys would over-approximate to maybe.
		yield 'two lists merge into a list' => [
			true,
			[[0, new IntegerType(), false], [1, new StringType(), true]],
			[[0, new IntegerType(), false], [1, new StringType(), false], [2, new IntegerType(), true]],
			TrinaryLogic::createYes(),
		];

		// A mandatory non-list key that becomes optional through merging turns the
		// naive `no` into `maybe` (the merged shape now admits list realizations).
		yield 'mandatory string key going optional lifts no to maybe' => [
			true,
			[[0, new IntegerType(), false], ['a', new StringType(), false]],
			[[0, new IntegerType(), false]],
			TrinaryLogic::createMaybe(),
		];

		yield 'legacy: keys widened to a trailing optional stay a list' => [
			false,
			[[0, new IntegerType(), false], [1, new StringType(), false], [2, new StringType(), false]],
			[[0, new IntegerType(), false]],
			TrinaryLogic::createYes(),
		];

		yield 'legacy: mandatory string key going optional lifts no to maybe' => [
			false,
			[[0, new IntegerType(), false], ['a', new StringType(), false]],
			[[0, new IntegerType(), false]],
			TrinaryLogic::createMaybe(),
		];

		// Legacy merge keeps only $this's keys, so a naive `maybe` (the other side
		// alone is `maybe` — it has a gap key at 5) sharpens back to `yes`: the
		// surviving keys form a list once the key absent from the other side is
		// widened to a trailing optional.
		yield 'legacy: naive maybe sharpens back to yes' => [
			false,
			[[0, new IntegerType(), false], [1, new StringType(), false]],
			[[0, new IntegerType(), false], [5, new StringType(), true]],
			TrinaryLogic::createYes(),
		];
	}

	/**
	 * @param list<array{int|string, Type, bool}> $left
	 * @param list<array{int|string, Type, bool}> $right
	 */
	#[DataProvider('dataMergeWithRecomputesListnessOfSealedShape')]
	public function testMergeWithRecomputesListnessOfSealedShape(bool $bleedingEdge, array $left, array $right, TrinaryLogic $expectedIsList): void
	{
		BleedingEdgeToggle::withBleedingEdge($bleedingEdge, function () use ($left, $right, $expectedIsList): void {
			$merged = $this->buildShape($left)->mergeWith($this->buildShape($right));
			$this->assertSame($expectedIsList->describe(), $merged->isList()->describe());
		});
	}

	/**
	 * @return iterable<string, array{bool}>
	 */
	public static function dataMergeWithTreatsNumericStringKeyAsIntWhenRecomputingListness(): iterable
	{
		yield 'mergeWith (bleeding edge)' => [true];
		yield 'legacyMergeWith' => [false];
	}

	#[DataProvider('dataMergeWithTreatsNumericStringKeyAsIntWhenRecomputingListness')]
	public function testMergeWithTreatsNumericStringKeyAsIntWhenRecomputingListness(bool $bleedingEdge): void
	{
		BleedingEdgeToggle::withBleedingEdge($bleedingEdge, function () use ($bleedingEdge): void {
			$never = new NeverType(true);
			// array{0: string, '1'?: string} built directly with an un-normalized "1"
			// string key. PHP stores "1" as the integer key 1, so the merged shape is
			// a list — inferIsListFromShape() must normalize the key via toArrayKey().
			// With bleeding edge the shape is sealed by an explicit-never unsealed
			// marker and merges through mergeWith(); without it, unsealed === null
			// routes through legacyMergeWith() — the recompute's other call site.
			$x = new ConstantArrayType(
				[new ConstantIntegerType(0), new ConstantStringType('1')],
				[new StringType(), new StringType()],
				[2],
				[1],
				unsealed: $bleedingEdge ? [$never, $never] : null,
			);
			$y = $this->buildShape([[0, new StringType(), false]]);
			$this->assertSame(TrinaryLogic::createYes()->describe(), $x->mergeWith($y)->isList()->describe());
		});
	}

	/**
	 * @return iterable<string, array{bool, Closure(): Type, list<array{int, Type}>, string}>
	 */
	public static function dataSetExistingOffsetValueTypeKeepsKeys(): iterable
	{
		$zero = new ConstantIntegerType(0);

		// without bleeding edge the shape may be unsealed, but its reads treat it as sealed
		yield 'legacy shape' => [
			false,
			static fn (): Type => new IntegerType(),
			[[0, $zero], [1, $zero]],
			'array{int, int}',
		];

		// T can be 0 or 1, not 5, though 5 is a maybe-supertype of T
		yield 'template offset' => [
			true,
			static fn (): Type => TemplateTypeFactory::create(
				TemplateTypeScope::createWithFunction('a'),
				'T',
				IntegerRangeType::fromInterval(0, 1),
				TemplateTypeVariance::createInvariant(),
			),
			[[0, $zero], [1, $zero], [5, $zero]],
			'array{0: int, 1: int, 5: 0}',
		];

		// T of int may be each key but none certainly, and has no finite values to write one by one
		yield 'template offset of int' => [
			true,
			static fn (): Type => TemplateTypeFactory::create(
				TemplateTypeScope::createWithFunction('a'),
				'T',
				new IntegerType(),
				TemplateTypeVariance::createInvariant(),
			),
			[[0, $zero], [1, $zero]],
			'array{int, int}',
		];
	}

	/**
	 * @param Closure(): Type $offsetType
	 * @param list<array{int, Type}> $items
	 */
	#[DataProvider('dataSetExistingOffsetValueTypeKeepsKeys')]
	public function testSetExistingOffsetValueTypeKeepsKeys(bool $bleedingEdge, Closure $offsetType, array $items, string $expected): void
	{
		BleedingEdgeToggle::withBleedingEdge($bleedingEdge, function () use ($offsetType, $items, $expected): void {
			$array = $this->buildShape(array_map(static fn (array $item): array => [$item[0], $item[1], false], $items));
			$this->assertSame($expected, $array->setExistingOffsetValueType($offsetType(), new IntegerType())->describe(VerbosityLevel::precise()));
		});
	}

	public function testUnsetOffsetTreatsNumericStringKeyAsIntWhenRecomputingListness(): void
	{
		// list{'0': string, 1?: int} built directly with an un-normalized "0" string
		// key. Unsetting the optional tail leaves list{'0': string}, still a list, so
		// isListAfterUnset() must normalize the key via toArrayKey().
		$type = new ConstantArrayType(
			[new ConstantStringType('0'), new ConstantIntegerType(1)],
			[new StringType(), new IntegerType()],
			[2],
			[1],
			TrinaryLogic::createYes(),
		);

		$unset = $type->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertInstanceOf(ConstantArrayType::class, $unset);
		$this->assertSame(TrinaryLogic::createYes()->describe(), $unset->isList()->describe());
	}

	public function testUnsetOffsetWithPreserveListCertaintyTruncatesTrailingOptionalKeys(): void
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		$builder->setOffsetValueType(new ConstantIntegerType(0), new StringType());
		$builder->setOffsetValueType(new ConstantIntegerType(1), new StringType(), true);
		$builder->setOffsetValueType(new ConstantIntegerType(2), new ConstantStringType('x'), true);
		$list = TypeCombinator::intersect($builder->getArray(), new AccessoryArrayListType());
		$this->assertInstanceOf(ConstantArrayType::class, $list);

		// Narrowing !isset($list[1]) (preserveListCertainty: true) drops impossible trailing key 2
		$narrowed = $list->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertInstanceOf(ConstantArrayType::class, $narrowed);
		$this->assertSame('array{string}', $narrowed->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createYes()->describe(), $narrowed->isList()->describe());
		$this->assertSame($list->getNextAutoIndexes(), $narrowed->getNextAutoIndexes());

		// Writing key 1 after narrowing preserves ascending list order [0, 1] and merges cleanly
		$written = $narrowed->setOffsetValueType(new ConstantIntegerType(1), new ConstantBooleanType(false));
		$this->assertSame('array{string, false}', $written->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createYes()->describe(), $written->isList()->describe());

		$merged = TypeCombinator::union($written, $list);
		$this->assertSame("array{string, false}|list{0: string, 1?: string, 2?: 'x'}", $merged->describe(VerbosityLevel::precise()));

		// Runtime unset($list[1]) (preserveListCertainty: false) still keeps optional key 2 with isList=Maybe
		$runtimeUnset = $list->unsetOffset(new ConstantIntegerType(1), false);
		$this->assertSame("array{0: string, 2?: 'x'}", $runtimeUnset->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createMaybe()->describe(), $runtimeUnset->isList()->describe());

		// Non-list array{0: string, 1?: string, 2?: 'x'} keeps optional key 2 when narrowing !isset($a[1])
		$nonList = $builder->getArray();
		$this->assertInstanceOf(ConstantArrayType::class, $nonList);
		$narrowedNonList = $nonList->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertSame("array{0: string, 2?: 'x'}", $narrowedNonList->describe(VerbosityLevel::precise()));
	}

	public function testNarrowingOptionalKeyPreservesImplicitSealing(): void
	{
		$list = new ConstantArrayType(
			[new ConstantIntegerType(0), new ConstantIntegerType(1)],
			[new StringType(), new IntegerType()],
			[1, 2],
			[1],
			TrinaryLogic::createYes(),
		);
		$narrowed = $list->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertInstanceOf(ConstantArrayType::class, $narrowed);
		$this->assertTrue($narrowed->isUnsealed()->maybe());
	}

	public function testUnsetOffsetWithPreserveListCertaintyTruncatesAllOptionalListAndUnsealedList(): void
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		$builder->setOffsetValueType(new ConstantIntegerType(0), new StringType(), true);
		$builder->setOffsetValueType(new ConstantIntegerType(1), new StringType(), true);
		$builder->setOffsetValueType(new ConstantIntegerType(2), new ConstantStringType('x'), true);
		$allOptionalList = TypeCombinator::intersect($builder->getArray(), new AccessoryArrayListType());
		$this->assertInstanceOf(ConstantArrayType::class, $allOptionalList);

		$withoutOne = $allOptionalList->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertInstanceOf(ConstantArrayType::class, $withoutOne);
		$this->assertSame('array{0?: string}', $withoutOne->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createYes()->describe(), $withoutOne->isList()->describe());
		$this->assertSame($allOptionalList->getNextAutoIndexes(), $withoutOne->getNextAutoIndexes());

		$withoutZero = $allOptionalList->unsetOffset(new ConstantIntegerType(0), true);
		$this->assertInstanceOf(ConstantArrayType::class, $withoutZero);
		$this->assertSame('array{}', $withoutZero->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createYes()->describe(), $withoutZero->isList()->describe());
		$this->assertSame($allOptionalList->getNextAutoIndexes(), $withoutZero->getNextAutoIndexes());

		// Unsealed list: lacking key 1 seals the list at key 0
		$unsealedBuilder = ConstantArrayTypeBuilder::createEmpty();
		$unsealedBuilder->setOffsetValueType(new ConstantIntegerType(0), new StringType());
		$unsealedBuilder->setOffsetValueType(new ConstantIntegerType(1), new StringType(), true);
		$unsealedBuilder->makeUnsealed(IntegerRangeType::fromInterval(2, null), new IntegerType());
		$unsealedList = TypeCombinator::intersect($unsealedBuilder->getArray(), new AccessoryArrayListType());
		$this->assertInstanceOf(ConstantArrayType::class, $unsealedList);

		$removedFromUnsealed = TypeCombinator::remove($unsealedList, new HasOffsetType(new ConstantIntegerType(1)));
		$this->assertInstanceOf(ConstantArrayType::class, $removedFromUnsealed);
		$this->assertSame('array{string}', $removedFromUnsealed->describe(VerbosityLevel::precise()));
		$this->assertSame(TrinaryLogic::createYes()->describe(), $removedFromUnsealed->isList()->describe());
		$this->assertSame(TrinaryLogic::createNo()->describe(), $removedFromUnsealed->isUnsealed()->describe());
		$this->assertSame($unsealedList->getNextAutoIndexes(), $removedFromUnsealed->getNextAutoIndexes());
	}

	public function testUnsetOffsetWithPreserveListCertaintyPreservesNextAutoIndexes(): void
	{
		// PHP unset() never decrements nNextFreeElement even when the remaining array is still a list
		$afterConditionalUnset = new ConstantArrayType(
			[new ConstantIntegerType(0), new ConstantIntegerType(1)],
			[new ConstantStringType('a'), new ConstantStringType('b')],
			[2],
			[1],
			TrinaryLogic::createYes(),
		);
		$narrowed = $afterConditionalUnset->unsetOffset(new ConstantIntegerType(1), true);
		$this->assertInstanceOf(ConstantArrayType::class, $narrowed);
		$this->assertSame([2], $narrowed->getNextAutoIndexes());
		$appended = $narrowed->setOffsetValueType(null, new ConstantStringType('c'));
		$this->assertSame("array{0: 'a', 2: 'c'}", $appended->describe(VerbosityLevel::precise()));

		// Out-of-order list keys with nextAutoIndexes [1, 3] must not drop 3 and collide with key 1
		$outOfOrderList = new ConstantArrayType(
			[new ConstantIntegerType(0), new ConstantIntegerType(1), new ConstantIntegerType(2)],
			[new StringType(), new StringType(), new IntegerType()],
			[1, 3],
			[1, 2],
			TrinaryLogic::createYes(),
		);
		$withoutTwo = $outOfOrderList->unsetOffset(new ConstantIntegerType(2), true);
		$this->assertInstanceOf(ConstantArrayType::class, $withoutTwo);
		$this->assertSame('array{0: string, 1?: string}', $withoutTwo->describe(VerbosityLevel::precise()));
		$this->assertSame([1, 3], $withoutTwo->getNextAutoIndexes());
		$appendedOutOfOrder = $withoutTwo->setOffsetValueType(null, new ConstantStringType('x'));
		$this->assertInstanceOf(ConstantArrayType::class, $appendedOutOfOrder);
		$this->assertCount(3, $appendedOutOfOrder->getKeyTypes());
		$this->assertSame("array{0: string, 1: string, 3?: 'x'}", $appendedOutOfOrder->describe(VerbosityLevel::precise()));
	}

	public function testTryUnionConstantArrayTerminatesWhenListsDisagreeOnKeyOrder(): void
	{
		// Defense-in-depth: even if two isList=Yes shapes somehow have disagreeing key orders,
		// tryUnionConstantArray() must not infinitely recurse on forgetKeyOrder().
		$a = new ConstantArrayType(
			[new ConstantIntegerType(0), new ConstantIntegerType(2), new ConstantIntegerType(1)],
			[new StringType(), new ConstantStringType('x'), new ConstantBooleanType(false)],
			[3],
			[1],
			TrinaryLogic::createYes(),
		);
		$b = new ConstantArrayType(
			[new ConstantIntegerType(0), new ConstantIntegerType(1), new ConstantIntegerType(2)],
			[new StringType(), new StringType(), new ConstantStringType('x')],
			[2, 3],
			[2],
			TrinaryLogic::createYes(),
		);

		$union = TypeCombinator::union($a, $b);
		$this->assertInstanceOf(UnionType::class, $union);
		$this->assertSame("array{0: string, 1: string, 2?: 'x'}|list{0: string, 2?: 'x', 1: false}", $union->describe(VerbosityLevel::precise()));
	}

	public static function dataGetArraySize(): iterable
	{
		$cases = [];
		foreach ([false, true] as $bleedingEdge) {
			BleedingEdgeToggle::withBleedingEdge($bleedingEdge, static function () use (&$cases) {
				$cases[] = [
					new ConstantArrayType([], []),
					new ConstantIntegerType(0),
				];

				$builder = ConstantArrayTypeBuilder::createEmpty();
				$cases[] = [
					$builder->getArray(),
					new ConstantIntegerType(0),
				];

				$builder->makeUnsealed(new IntegerType(), new ObjectType(stdClass::class));
				$cases[] = [
					$builder->getArray(),
					IntegerRangeType::createAllGreaterThanOrEqualTo(0),
				];

				$builder->setOffsetValueType(new ConstantIntegerType(0), new ObjectType(stdClass::class));
				$cases[] = [
					$builder->getArray(),
					IntegerRangeType::createAllGreaterThanOrEqualTo(1),
				];

				$builder->setOffsetValueType(new ConstantIntegerType(1), new ObjectType(stdClass::class), true);
				$cases[] = [
					$builder->getArray(),
					IntegerRangeType::createAllGreaterThanOrEqualTo(1),
				];
			});
		}

		BleedingEdgeToggle::withBleedingEdge(true, static function () use (&$cases) {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			$builder->makeUnsealed(new IntegerType(), new ObjectType(stdClass::class));
			$cases[] = [
				$builder->getArray(),
				IntegerRangeType::createAllGreaterThanOrEqualTo(0),
			];
			$builder->setOffsetValueType(new ConstantIntegerType(0), new ObjectType(stdClass::class));
			$cases[] = [
				$builder->getArray(),
				IntegerRangeType::createAllGreaterThanOrEqualTo(1),
			];

			$builder->setOffsetValueType(new ConstantIntegerType(1), new ObjectType(stdClass::class), true);
			$cases[] = [
				$builder->getArray(),
				IntegerRangeType::createAllGreaterThanOrEqualTo(1),
			];
		});

		return $cases;
	}

	#[DataProvider('dataGetArraySize')]
	public function testGetArraySize(Type $constantArray, Type $expectedSize): void
	{
		$this->assertSame($expectedSize->describe(VerbosityLevel::precise()), $constantArray->getArraySize()->describe(VerbosityLevel::precise()));
	}

	public static function dataGetFiniteTypes(): iterable
	{
		yield 'empty array' => [
			new ConstantArrayType([], []),
			['array{}'],
		];

		yield 'single key with single finite value' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantStringType('foo')],
			),
			["array{a: 'foo'}"],
		];

		yield 'multiple finite-only values' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				],
			),
			["array{a: 1, b: 'foo'}"],
		];

		yield 'union value expands to cartesian product' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new UnionType([
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				])],
			),
			['array{a: 1}', 'array{a: 2}'],
		];

		yield 'two union values expand to full cartesian product' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new UnionType([
						new ConstantIntegerType(1),
						new ConstantIntegerType(2),
					]),
					new UnionType([
						new ConstantStringType('x'),
						new ConstantStringType('y'),
					]),
				],
			),
			[
				"array{a: 1, b: 'x'}",
				"array{a: 1, b: 'y'}",
				"array{a: 2, b: 'x'}",
				"array{a: 2, b: 'y'}",
			],
		];

		yield 'bool value expands to true/false' => [
			new ConstantArrayType(
				[new ConstantStringType('flag')],
				[new BooleanType()],
			),
			['array{flag: true}', 'array{flag: false}'],
		];

		yield 'non-finite value yields no finite types' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new IntegerType()],
			),
			[],
		];

		yield 'mixed finite and non-finite values yield no finite types' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new ConstantIntegerType(1),
					new IntegerType(),
				],
			),
			[],
		];

		yield 'optional key forks with-without' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				],
				[0],
				[0],
			),
			[
				"array{b: 'foo'}",
				"array{a: 1, b: 'foo'}",
			],
		];

		yield 'all optional keys' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				],
				[0],
				[0, 1],
			),
			[
				'array{}',
				"array{b: 'foo'}",
				'array{a: 1}',
				"array{a: 1, b: 'foo'}",
			],
		];

		yield 'optional key combined with union value' => [
			new ConstantArrayType(
				[
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				],
				[
					new UnionType([
						new ConstantIntegerType(1),
						new ConstantIntegerType(2),
					]),
					new ConstantStringType('foo'),
				],
				[2],
				[0],
			),
			[
				"array{b: 'foo'}",
				"array{a: 1, b: 'foo'}",
				"array{a: 2, b: 'foo'}",
			],
		];

		yield 'exceeding CALCULATE_SCALARS_LIMIT bails out' => [
			(static function (): ConstantArrayType {
				$keyTypes = [];
				$valueTypes = [];
				// 8 keys × 2 = 256 combinations, well above the 128 limit.
				for ($i = 0; $i < 8; $i++) {
					$keyTypes[] = new ConstantIntegerType($i);
					$valueTypes[] = new UnionType([
						new ConstantStringType('a'),
						new ConstantStringType('b'),
					]);
				}
				return new ConstantArrayType($keyTypes, $valueTypes);
			})(),
			[],
		];

		$never = new NeverType(true);
		$sealed = [$never, $never];

		yield 'sealed is finite' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantStringType('foo')],
				unsealed: $sealed,
			),
			["array{a: 'foo'}"],
		];

		yield 'unsealed is finite' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantStringType('foo')],
				unsealed: [new IntegerType(), new StringType()],
			),
			[],
		];
	}

	/**
	 * @param list<string> $expectedDescriptions
	 */
	#[DataProvider('dataGetFiniteTypes')]
	public function testGetFiniteTypes(ConstantArrayType $type, array $expectedDescriptions): void
	{
		$actual = array_map(
			static fn (Type $finite): string => $finite->describe(VerbosityLevel::precise()),
			$type->getFiniteTypes(),
		);

		$this->assertSame(
			$expectedDescriptions,
			$actual,
			sprintf('%s -> getFiniteTypes()', $type->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataGeneralize(): iterable
	{
		$never = new NeverType(true);
		$sealedMarker = [$never, $never];

		yield 'sealed empty (legacy null unsealed)' => [
			new ConstantArrayType([], []),
			GeneralizePrecision::lessSpecific(),
			'array{}',
		];

		yield 'sealed empty (bleeding-edge NeverType marker)' => [
			new ConstantArrayType([], [], unsealed: $sealedMarker),
			GeneralizePrecision::lessSpecific(),
			'array{}',
		];

		yield 'sealed single explicit key' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				unsealed: $sealedMarker,
			),
			GeneralizePrecision::lessSpecific(),
			'non-empty-array<string, int>',
		];

		yield 'sealed two explicit keys, lessSpecific' => [
			new ConstantArrayType(
				[new ConstantStringType('a'), new ConstantStringType('b')],
				[new ConstantIntegerType(1), new ConstantStringType('x')],
				unsealed: $sealedMarker,
			),
			GeneralizePrecision::lessSpecific(),
			'non-empty-array<string, int|string>',
		];

		yield 'sealed two explicit keys, moreSpecific' => [
			new ConstantArrayType(
				[new ConstantStringType('a'), new ConstantStringType('b')],
				[new ConstantIntegerType(1), new ConstantStringType('x')],
				unsealed: $sealedMarker,
			),
			GeneralizePrecision::moreSpecific(),
			"non-empty-array<literal-string&lowercase-string&non-falsy-string, int|(literal-string&lowercase-string&non-falsy-string)>&hasOffsetValue('a', int)&hasOffsetValue('b', literal-string&lowercase-string&non-falsy-string)",
		];

		yield 'sealed list, lessSpecific' => [
			new ConstantArrayType(
				[new ConstantIntegerType(0), new ConstantIntegerType(1)],
				[new ConstantIntegerType(1), new ConstantIntegerType(2)],
				unsealed: $sealedMarker,
				isList: TrinaryLogic::createYes(),
			),
			GeneralizePrecision::lessSpecific(),
			'non-empty-list<int>',
		];

		yield 'sealed only-optional keys' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				optionalKeys: [0],
				unsealed: $sealedMarker,
			),
			GeneralizePrecision::lessSpecific(),
			'array<string, int>',
		];

		yield 'unsealed only, lessSpecific' => [
			new ConstantArrayType([], [], unsealed: [new IntegerType(), new ConstantStringType('foo')]),
			GeneralizePrecision::lessSpecific(),
			// No explicit keys but real unsealed extras — generalize
			// has to broaden the unsealed value (`'foo'` → `string`)
			// and degrade to a plain `ArrayType`. The size is uncertain
			// (zero-or-more extras), so no `NonEmptyArrayType`.
			'array<int, string>',
		];

		yield 'unsealed only with non-falsy-string key, moreSpecific' => [
			new ConstantArrayType([], [], unsealed: [new IntegerType(), new ConstantStringType('foo')]),
			GeneralizePrecision::moreSpecific(),
			'array<int, literal-string&lowercase-string&non-falsy-string>',
		];

		yield 'unsealed with explicit key, lessSpecific' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				unsealed: [new IntegerType(), new StringType()],
			),
			GeneralizePrecision::lessSpecific(),
			'non-empty-array<int|string, int|string>',
		];

		yield 'unsealed with explicit key, moreSpecific' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				unsealed: [new IntegerType(), new StringType()],
			),
			GeneralizePrecision::moreSpecific(),
			"non-empty-array<int|(literal-string&lowercase-string&non-falsy-string), int|string>&hasOffsetValue('a', int)",
		];

		yield 'unsealed with optional explicit key' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				optionalKeys: [0],
				unsealed: [new IntegerType(), new StringType()],
			),
			GeneralizePrecision::lessSpecific(),
			'array<int|string, int|string>',
		];

		yield 'templateArgument routes through traverse' => [
			new ConstantArrayType(
				[new ConstantStringType('a')],
				[new ConstantIntegerType(1)],
				unsealed: [new IntegerType(), new ConstantStringType('foo')],
			),
			GeneralizePrecision::templateArgument(),
			// `traverse` recurses into both explicit and unsealed values
			// (see commit history c. unsealed-aware traverse): `1` →
			// `int`, `'foo'` → `string`.
			'array{a: int, ...<int, string>}',
		];
	}

	#[DataProvider('dataGeneralize')]
	public function testGeneralize(ConstantArrayType $type, GeneralizePrecision $precision, string $expectedDescription): void
	{
		$this->assertSame(
			$expectedDescription,
			$type->generalize($precision)->describe(VerbosityLevel::precise()),
		);
	}

	public function testGeneralizeValuesAlsoBroadensUnsealedValue(): void
	{
		$type = new ConstantArrayType(
			[new ConstantStringType('a')],
			[new ConstantIntegerType(1)],
			unsealed: [new IntegerType(), new ConstantStringType('foo')],
		);

		$this->assertSame(
			'array{a: int, ...<int, string>}',
			$type->generalizeValues()->describe(VerbosityLevel::precise()),
		);
	}

	public function testTraverseVisitsUnsealedKeyAndValue(): void
	{
		$type = new ConstantArrayType(
			[new ConstantStringType('a')],
			[new IntegerType()],
			unsealed: [new StringType(), new BooleanType()],
		);

		$visited = [];
		$result = $type->traverse(static function (Type $type) use (&$visited): Type {
			$visited[] = $type->describe(VerbosityLevel::precise());

			return new MixedType();
		});

		$this->assertSame(
			['int', 'string', 'bool'],
			$visited,
		);

		$this->assertSame(
			'array{a: mixed, ...}',
			$result->describe(VerbosityLevel::precise()),
		);
	}

	public function testTraverseSimultaneouslyVisitsUnsealedKeyAndValue(): void
	{
		$left = new ConstantArrayType(
			[new ConstantStringType('a')],
			[new IntegerType()],
			unsealed: [new IntegerType(), new IntegerType()],
		);
		$right = new ConstantArrayType(
			[new ConstantStringType('a')],
			[new StringType()],
			unsealed: [new IntegerType(), new StringType()],
		);

		$visited = [];
		$result = $left->traverseSimultaneously($right, static function (Type $l, Type $r) use (&$visited): Type {
			$visited[] = [
				$l->describe(VerbosityLevel::precise()),
				$r->describe(VerbosityLevel::precise()),
			];
			return new MixedType();
		});

		$this->assertSame(
			[
				['int', 'string'],
				['int', '\'a\'|int'],
				['int', 'string'],
			],
			$visited,
		);

		$this->assertSame(
			'array{a: mixed, ...}',
			$result->describe(VerbosityLevel::precise()),
		);
	}

}
