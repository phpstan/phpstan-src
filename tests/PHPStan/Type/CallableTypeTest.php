<?php declare(strict_types = 1);

namespace PHPStan\Type;

use Closure;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\HasMethodType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_map;
use function sprintf;

class CallableTypeTest extends PHPStanTestCase
{

	public static function dataIsSuperTypeOf(): array
	{
		return [
			[
				new CallableType(),
				new ClosureType([], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new HasMethodType('format'),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new HasMethodType('__invoke'),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([new NativeParameterReflection('foo', false, new MixedType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType([new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new MixedType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([
					new NativeParameterReflection('foo', false, new StringType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', false, new StringType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new StringType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createMaybe(),
			],
		];
	}

	#[DataProvider('dataIsSuperTypeOf')]
	public function testIsSuperTypeOf(CallableType $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isSuperTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataIsSubTypeOf(): array
	{
		return [
			[
				new CallableType(),
				new CallableType(),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new StringType(),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new IntegerType(),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType(),
				new UnionType([new CallableType(), new NullType()]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new UnionType([new StringType(), new NullType()]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new UnionType([new IntegerType(), new NullType()]),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType(),
				new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new IntegerType(),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType(),
				new IntersectionType([new CallableType(), new StringType()]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new IntersectionType([new CallableType(), new ObjectType('Unknown')]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new HasMethodType('foo'),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new HasMethodType('__invoke'),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new UnionType([
					new ArrayType(new MixedType(), new MixedType()),
					new ObjectWithoutClassType(),
					new StringType(),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new UnionType([
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[
							new UnionType([new ClassStringType(), new ObjectWithoutClassType()]),
							new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
						],
						[2],
						isList: TrinaryLogic::createYes(),
					),
					new ObjectWithoutClassType(),
					new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new UnionType([
					new IntersectionType([
						new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new UnionType([new ObjectWithoutClassType(), new StringType()])),
						new AccessoryArrayListType(),
					]),
					new ObjectWithoutClassType(),
					new StringType(),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([new NativeParameterReflection('x', false, new StringType(), PassedByReference::createNo(), false, null)], new VoidType(), false),
				new UnionType([
					new IntersectionType([
						new StringType(),
						new CallableType([new NativeParameterReflection('x', false, new StringType(), PassedByReference::createNo(), false, null)], new VoidType(), false),
					]),
					new ObjectWithoutClassType(),
					new ArrayType(new MixedType(), new MixedType()),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new UnionType([
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new UnionType([new GenericClassStringType(new ObjectType(Closure::class)), new ObjectWithoutClassType()]), new StringType()],
						[2],
						isList: TrinaryLogic::createYes(),
					),
					new ObjectWithoutClassType(),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new UnionType([
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new UnionType([new ClassStringType(), new ObjectType(Closure::class)]), new StringType()],
						[2],
						isList: TrinaryLogic::createYes(),
					),
					new ObjectWithoutClassType(),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new UnionType([
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new UnionType([new ClassStringType(), new ObjectWithoutClassType()]), new StringType()],
						[2],
						isList: TrinaryLogic::createYes(),
					),
					new ObjectType(Closure::class),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
			[
				new CallableType(),
				new UnionType([
					new ConstantArrayType(
						[new ConstantIntegerType(0), new ConstantIntegerType(1)],
						[new UnionType([new ClassStringType(), new ObjectWithoutClassType()]), new StringType()],
						[2],
						isList: TrinaryLogic::createYes(),
					),
					new ObjectWithoutClassType(),
					new ClassStringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
		];
	}

	#[DataProvider('dataIsSubTypeOf')]
	public function testIsSubTypeOf(CallableType $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isSubTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSubTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	#[DataProvider('dataIsSubTypeOf')]
	public function testIsSubTypeOfInversed(CallableType $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $otherType->isSuperTypeOf($type);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $otherType->describe(VerbosityLevel::precise()), $type->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataInferTemplateTypes(): array
	{
		$param = static fn (Type $type): NativeParameterReflection => new NativeParameterReflection(
			'',
			false,
			$type,
			PassedByReference::createNo(),
			false,
			null,
		);

		$templateType = static fn ($name): Type => TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('a'),
			$name,
			new MixedType(),
			TemplateTypeVariance::createInvariant(),
		);

		return [
			'template param' => [
				new CallableType(
					[
						$param(new StringType()),
					],
					new IntegerType(),
				),
				new CallableType(
					[
						$param($templateType('T')),
					],
					new IntegerType(),
				),
				['T' => 'string'],
			],
			'template return' => [
				new CallableType(
					[
						$param(new StringType()),
					],
					new IntegerType(),
				),
				new CallableType(
					[
						$param(new StringType()),
					],
					$templateType('T'),
				),
				['T' => 'int'],
			],
			'multiple templates' => [
				new CallableType(
					[
						$param(new StringType()),
						$param(new ObjectType('DateTime')),
					],
					new IntegerType(),
				),
				new CallableType(
					[
						$param(new StringType()),
						$param($templateType('A')),
					],
					$templateType('B'),
				),
				['B' => 'int', 'A' => 'DateTime'],
			],
			'receive union' => [
				new UnionType([
					new NullType(),
					new CallableType(
						[
							$param(new StringType()),
							$param(new ObjectType('DateTime')),
						],
						new IntegerType(),
					),
				]),
				new CallableType(
					[
						$param(new StringType()),
						$param($templateType('A')),
					],
					$templateType('B'),
				),
				['B' => 'int', 'A' => 'DateTime'],
			],
			'receive non-accepted' => [
				new NullType(),
				new CallableType(
					[
						$param(new StringType()),
						$param($templateType('A')),
					],
					$templateType('B'),
				),
				[],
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

	public static function dataAccepts(): array
	{
		return [
			[
				new CallableType([new NativeParameterReflection('foo', false, new MixedType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new MixedType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([
					new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				new CallableType([
					new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', true, new IntegerType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', true, new IntegerType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([
					new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', false, new StringType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				new CallableType([
					new NativeParameterReflection('foo', false, new IntegerType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', true, new IntegerType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType([], new MixedType(), false),
				new CallableType([], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new IntegerType(), false),
				new CallableType([], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new MixedType(), false),
				new CallableType([], new IntegerType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				TypeCombinator::intersect(new ArrayType(new MixedType(), new MixedType()), new CallableType()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(),
				new ConstantArrayType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				], [
					new GenericClassStringType(new ObjectType(Closure::class)),
					new ConstantStringType('bind'),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([
					new NativeParameterReflection('foo', false, new StringType(), PassedByReference::createNo(), false, null),
					new NativeParameterReflection('bar', false, new StringType(), PassedByReference::createNo(), false, null),
				], new MixedType(), false),
				new CallableType([new NativeParameterReflection('foo', false, new StringType(), PassedByReference::createNo(), false, null)], new MixedType(), false),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(isPure: TrinaryLogic::createNo()),
				new CallableType(isPure: TrinaryLogic::createNo()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(isPure: TrinaryLogic::createNo()),
				new CallableType(isPure: TrinaryLogic::createYes()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				new CallableType(isPure: TrinaryLogic::createYes()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType(isPure: TrinaryLogic::createYes()),
				new CallableType(isPure: TrinaryLogic::createNo()),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createNo()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createNo()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createNo()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createYes()),
				TrinaryLogic::createNo(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createMaybe()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createYes()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createMaybe()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createNo()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createMaybe()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createMaybe()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createYes()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createYes()),
				TrinaryLogic::createYes(),
			],
			[
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createYes()),
				new CallableType([], new VoidType(), false, isPure: TrinaryLogic::createNo()),
				TrinaryLogic::createNo(),
			],
		];
	}

	#[DataProvider('dataAccepts')]
	public function testAccepts(
		CallableType $type,
		Type $acceptedType,
		TrinaryLogic $expectedResult,
	): void
	{
		$this->assertSame(
			$expectedResult->describe(),
			$type->accepts($acceptedType, true)->result->describe(),
			sprintf('%s -> accepts(%s)', $type->describe(VerbosityLevel::precise()), $acceptedType->describe(VerbosityLevel::precise())),
		);
	}

	public function testIsSuperTypeOfKeepsLazyReasonsOfMaybeParameter(): void
	{
		$sealed = [new NeverType(true), new NeverType(true)];
		$acceptingParameterType = new ConstantArrayType([new ConstantStringType('a'), new ConstantStringType('b')], [new IntegerType(), new IntegerType()], optionalKeys: [1], unsealed: $sealed);
		$passedParameterType = new UnionType([
			new ConstantArrayType([new ConstantStringType('a')], [new IntegerType()], unsealed: $sealed),
			new ConstantArrayType([new ConstantStringType('b')], [new IntegerType()], unsealed: $sealed),
		]);
		$accepting = new CallableType([new NativeParameterReflection('x', false, $acceptingParameterType, PassedByReference::createNo(), false, null)], new VoidType());
		$passed = new CallableType([new NativeParameterReflection('x', false, $passedParameterType, PassedByReference::createNo(), false, null)], new VoidType());

		// the passed parameter's isSuperTypeOf() is maybe, with a lazy reason from its array{b: int} member
		$parameterResult = $passedParameterType->isSuperTypeOf($acceptingParameterType);
		$this->assertTrue($parameterResult->maybe());
		$this->assertNotSame([], $parameterResult->lazyReasons);

		$result = $accepting->isSuperTypeOf($passed);
		$this->assertTrue($result->maybe());
		$reasons = $result->getReasons();
		$this->assertCount(2, $reasons);
		$this->assertSame('Type array{a: int}|array{b: int} of parameter #1 $x of passed callable needs to be same or wider than parameter type array{a: int, b?: int} of accepting callable.', $reasons[0]);
		$this->assertStringStartsWith('Sealed array shapes array{b: int} and array{a: int, b?: int} cannot be intersected.', $reasons[1]);
	}

}
