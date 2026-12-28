<?php declare(strict_types = 1);

namespace PHPStan\Type\Enum;

use PHPStan\Fixture\FinalClass;
use PHPStan\Php\PhpVersion;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function sprintf;

class EnumCaseObjectTypeTest extends PHPStanTestCase
{

	public static function dataIsSuperTypeOf(): iterable
	{
		yield [
			new ObjectType('PHPStan\Fixture\TestEnum'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			TrinaryLogic::createYes(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			TrinaryLogic::createYes(),
		];

		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnum'),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('stdClass'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType(FinalClass::class),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('Stringable'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\TestEnum')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\TestEnumInterface')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnumInterface', new ObjectType('PHPStan\Fixture\TestEnum')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\AnotherTestEnum')),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new UnionType([
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			]),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new UnionType([
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'THREE'),
			]),
			TrinaryLogic::createNo(),
		];
	}

	#[RequiresPhp('>= 8.1.0')]
	#[DataProvider('dataIsSuperTypeOf')]
	public function testIsSuperTypeOf(Type $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isSuperTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataAccepts(): iterable
	{
		yield [
			new ObjectType('PHPStan\Fixture\TestEnum'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			TrinaryLogic::createYes(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			TrinaryLogic::createYes(),
		];

		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnum'),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnumInterface'),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('stdClass'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType(FinalClass::class),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('Stringable'),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\TestEnum')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\TestEnumInterface')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectType('PHPStan\Fixture\TestEnumInterface', new ObjectType('PHPStan\Fixture\TestEnum')),
			TrinaryLogic::createNo(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new ObjectWithoutClassType(new ObjectType('PHPStan\Fixture\AnotherTestEnum')),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new UnionType([
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			]),
			TrinaryLogic::createMaybe(),
		];
		yield [
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			new UnionType([
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'THREE'),
			]),
			TrinaryLogic::createNo(),
		];
	}

	#[RequiresPhp('>= 8.1.0')]
	#[DataProvider('dataAccepts')]
	public function testAccepts(
		Type $type,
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

	#[RequiresPhp('>= 8.1.0')]
	public function testBooleanAndEnumCaseOrdering(): void
	{
		$case = new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE');
		foreach ([80100, 80200, 80300, 80400, 80500, 80600] as $versionId) {
			$version = new PhpVersion($versionId);
			$general = new BooleanType();
			$booleanUnion = new UnionType([
				new ConstantBooleanType(true),
				new ConstantBooleanType(false),
			]);
			$enumType = new ObjectType('PHPStan\Fixture\TestEnum');
			$anotherEnumType = new ObjectType('PHPStan\Fixture\AnotherTestEnum');
			$generalObjectType = new ObjectType('stdClass');
			$this->assertSame(TrinaryLogic::createMaybe(), $general->isSmallerThan(new MixedType(), $version));
			$this->assertSame(TrinaryLogic::createNo(), $general->isSmallerThan(new NullType(), $version));
			$this->assertSame(TrinaryLogic::createMaybe(), (new MixedType())->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createMaybe(), (new MixedType(false, new NullType()))->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createMaybe(), (new MixedType(false, new BooleanType()))->isSmallerThan($case, $version));
			$maybeSince85 = $versionId >= 80500 ? TrinaryLogic::createMaybe() : TrinaryLogic::createNo();
			$this->assertSame($maybeSince85, $case->isSmallerThan($general, $version));
			$this->assertSame($maybeSince85, $case->isSmallerThan($booleanUnion, $version));
			$this->assertSame($maybeSince85, $case->isSmallerThanOrEqual($general, $version));
			$this->assertSame($maybeSince85, $general->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500), $general->isSmallerThanOrEqual($case, $version));
			$this->assertSame($maybeSince85, $case->isGreaterThan($general, $version));
			$this->assertSame($maybeSince85, $case->isGreaterThan($booleanUnion, $version));
			$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500), $case->isGreaterThanOrEqual($general, $version));
			$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500), $case->isGreaterThanOrEqual($booleanUnion, $version));
			$this->assertSame(TrinaryLogic::createNo(), $case->isSmallerThan($enumType, $version));
			$this->assertSame(TrinaryLogic::createNo(), $enumType->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createNo(), $anotherEnumType->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createNo(), $generalObjectType->isSmallerThan($case, $version));
			$this->assertSame(TrinaryLogic::createNo(), $case->isGreaterThan($enumType, $version));
			$this->assertSame(TrinaryLogic::createMaybe(), $case->isGreaterThanOrEqual($enumType, $version));
			$this->assertSame(TrinaryLogic::createYes(), $case->isGreaterThanOrEqual($case, $version));
			$this->assertSame(TrinaryLogic::createNo(), $case->isGreaterThan(new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'), $version));
			$this->assertSame(TrinaryLogic::createNo(), $case->isGreaterThanOrEqual(new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'), $version));

			foreach ([false, true] as $value) {
				$bool = new ConstantBooleanType($value);
				$this->assertSame(TrinaryLogic::createNo(), $case->isSmallerThan($bool, $version));
				$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500 && $value), $case->isSmallerThanOrEqual($bool, $version));
				$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500 && !$value), $bool->isSmallerThan($case, $version));
				$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500), $bool->isSmallerThanOrEqual($case, $version));
				$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500 && $value === false), $case->isGreaterThan($bool, $version));
				$this->assertSame(TrinaryLogic::createFromBoolean($versionId >= 80500), $case->isGreaterThanOrEqual($bool, $version));
			}
		}
	}

	public static function dataIsSmallerThanOrEqual(): iterable
	{
		$enumCase = new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE');

		yield 'same enum case' => [
			$enumCase,
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
			80200,
			TrinaryLogic::createYes(),
		];
		yield 'different enum case' => [
			$enumCase,
			new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			80200,
			TrinaryLogic::createNo(),
		];
		yield 'enum type' => [
			$enumCase,
			new ObjectType('PHPStan\Fixture\TestEnum'),
			80200,
			TrinaryLogic::createMaybe(),
		];
		yield 'true before PHP 8.5' => [
			$enumCase,
			new ConstantBooleanType(true),
			80200,
			TrinaryLogic::createNo(),
		];
		yield 'true since PHP 8.5' => [
			$enumCase,
			new ConstantBooleanType(true),
			80500,
			TrinaryLogic::createYes(),
		];
		yield 'false before PHP 8.5' => [
			$enumCase,
			new ConstantBooleanType(false),
			80200,
			TrinaryLogic::createNo(),
		];
		yield 'false since PHP 8.5' => [
			$enumCase,
			new ConstantBooleanType(false),
			80500,
			TrinaryLogic::createNo(),
		];
		yield 'bool before PHP 8.5' => [
			$enumCase,
			new BooleanType(),
			80200,
			TrinaryLogic::createNo(),
		];
		yield 'bool since PHP 8.5' => [
			$enumCase,
			new BooleanType(),
			80500,
			TrinaryLogic::createMaybe(),
		];
		yield 'null' => [
			$enumCase,
			new NullType(),
			80500,
			TrinaryLogic::createNo(),
		];
		yield 'mixed before PHP 8.5' => [
			$enumCase,
			new MixedType(),
			80400,
			TrinaryLogic::createMaybe(),
		];
		yield 'mixed' => [
			$enumCase,
			new MixedType(),
			80500,
			TrinaryLogic::createMaybe(),
		];
		yield 'union with the same case' => [
			$enumCase,
			new UnionType([
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'ONE'),
				new EnumCaseObjectType('PHPStan\Fixture\TestEnum', 'TWO'),
			]),
			80500,
			TrinaryLogic::createMaybe(),
		];
	}

	#[RequiresPhp('>= 8.1.0')]
	#[DataProvider('dataIsSmallerThanOrEqual')]
	public function testIsSmallerThanOrEqual(
		EnumCaseObjectType $type,
		Type $otherType,
		int $phpVersionId,
		TrinaryLogic $expectedResult,
	): void
	{
		$this->assertSame(
			$expectedResult->describe(),
			$type->isSmallerThanOrEqual($otherType, new PhpVersion($phpVersionId))->describe(),
			sprintf('%s -> isSmallerThanOrEqual(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

}
