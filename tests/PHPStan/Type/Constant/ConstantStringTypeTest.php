<?php declare(strict_types = 1);

namespace PHPStan\Type\Constant;

use ArrayObject;
use Exception;
use InvalidArgumentException;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Throwable;
use Traversable;
use function sprintf;

class ConstantStringTypeTest extends PHPStanTestCase
{

	public static function dataIsSuperTypeOf(): array
	{
		$reflectionProvider = self::createReflectionProvider();
		return [
			0 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(Exception::class)),
				TrinaryLogic::createMaybe(),
			],
			1 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(Throwable::class)),
				TrinaryLogic::createMaybe(),
			],
			2 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(InvalidArgumentException::class)),
				TrinaryLogic::createNo(),
			],
			3 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(stdClass::class)),
				TrinaryLogic::createNo(),
			],
			4 => [
				new ConstantStringType(Exception::class),
				new ConstantStringType(Exception::class),
				TrinaryLogic::createYes(),
			],
			5 => [
				new ConstantStringType(Exception::class),
				new ConstantStringType(InvalidArgumentException::class),
				TrinaryLogic::createNo(),
			],
			6 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(Exception::class)),
				TrinaryLogic::createMaybe(),
			],
			7 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new ObjectType(stdClass::class)),
				TrinaryLogic::createNo(),
			],
			8 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('foo'),
					'T',
					null,
					TemplateTypeVariance::createInvariant(),
				)),
				TrinaryLogic::createMaybe(),
			],
			9 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('foo'),
					'T',
					new ObjectType(Exception::class),
					TemplateTypeVariance::createInvariant(),
				)),
				TrinaryLogic::createMaybe(),
			],
			10 => [
				new ConstantStringType(InvalidArgumentException::class),
				new GenericClassStringType(TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('foo'),
					'T',
					new ObjectType(Exception::class),
					TemplateTypeVariance::createInvariant(),
				)),
				TrinaryLogic::createMaybe(),
			],
			11 => [
				new ConstantStringType(Throwable::class),
				new GenericClassStringType(TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('foo'),
					'T',
					new ObjectType(Exception::class),
					TemplateTypeVariance::createInvariant(),
				)),
				TrinaryLogic::createNo(),
			],
			12 => [
				new ConstantStringType(stdClass::class),
				new GenericClassStringType(TemplateTypeFactory::create(
					TemplateTypeScope::createWithFunction('foo'),
					'T',
					new ObjectType(Exception::class),
					TemplateTypeVariance::createInvariant(),
				)),
				TrinaryLogic::createNo(),
			],
			13 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new StaticType($reflectionProvider->getClass(Exception::class))),
				TrinaryLogic::createMaybe(),
			],
			14 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new StaticType($reflectionProvider->getClass(InvalidArgumentException::class))),
				TrinaryLogic::createNo(),
			],
			15 => [
				new ConstantStringType(Exception::class),
				new GenericClassStringType(new StaticType($reflectionProvider->getClass(Throwable::class))),
				TrinaryLogic::createMaybe(),
			],
			16 => [
				new ConstantStringType(ArrayObject::class),
				new GenericClassStringType(new GenericObjectType(ArrayObject::class, [new IntegerType(), new StringType()])),
				TrinaryLogic::createMaybe(),
			],
			17 => [
				new ConstantStringType(ArrayObject::class),
				new GenericClassStringType(new GenericObjectType(Traversable::class, [new IntegerType(), new StringType()])),
				TrinaryLogic::createMaybe(),
			],
			18 => [
				new ConstantStringType(Traversable::class),
				new GenericClassStringType(new GenericObjectType(ArrayObject::class, [new IntegerType(), new StringType()])),
				TrinaryLogic::createNo(),
			],
			19 => [
				new ConstantStringType('NonexistentClass'),
				new GenericClassStringType(new ObjectWithoutClassType()),
				TrinaryLogic::createMaybe(),
			],
			20 => [
				new ConstantStringType('NonexistentClass'),
				new ClassStringType(),
				TrinaryLogic::createMaybe(),
			],
			21 => [
				new ConstantStringType('not a class'),
				new GenericClassStringType(new ObjectWithoutClassType()),
				TrinaryLogic::createNo(),
			],
			22 => [
				new ConstantStringType('not a class'),
				new ClassStringType(),
				TrinaryLogic::createNo(),
			],
			23 => [
				new ConstantStringType('\\NonexistentClass'),
				new ClassStringType(),
				TrinaryLogic::createMaybe(),
			],
			24 => [
				new ConstantStringType('NonexistentClass\\'),
				new ClassStringType(),
				TrinaryLogic::createNo(),
			],
			25 => [
				new ConstantStringType('Nonexistent\\\\Class'),
				new GenericClassStringType(new ObjectWithoutClassType()),
				TrinaryLogic::createNo(),
			],
			26 => [
				new ConstantStringType('Nonexistent\\1Class'),
				new ClassStringType(),
				TrinaryLogic::createNo(),
			],
		];
	}

	#[DataProvider('dataIsSuperTypeOf')]
	public function testIsSuperTypeOf(ConstantStringType $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isSuperTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public function testGeneralize(): void
	{
		$this->assertSame('literal-string&non-falsy-string', (new ConstantStringType('NonexistentClass'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string', (new ConstantStringType(''))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string', (new ConstantStringType('a'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&non-falsy-string&uppercase-string', (new ConstantStringType('A'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-empty-string&numeric-string&uppercase-string', (new ConstantStringType('0'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string&numeric-string&uppercase-string', (new ConstantStringType('1.123'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string&uppercase-string', (new ConstantStringType('    1       1   '))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string&numeric-string&uppercase-string', (new ConstantStringType('+1'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string&uppercase-string', (new ConstantStringType('+1+1'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string&numeric-string', (new ConstantStringType('1e9'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&lowercase-string&non-falsy-string', (new ConstantStringType('1e91e9'))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('string', (new ConstantStringType(''))->generalize(GeneralizePrecision::lessSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('string', (new ConstantStringType('a'))->generalize(GeneralizePrecision::lessSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('literal-string&non-falsy-string', (new ConstantStringType(stdClass::class))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('class-string', (new ConstantStringType(stdClass::class, true))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
		$this->assertSame('class-string', (new ConstantStringType('NonexistentClass', true))->generalize(GeneralizePrecision::moreSpecific())->describe(VerbosityLevel::precise()));
	}

	public function testTextInvalidEncoding(): void
	{
		$this->assertSame("'\xc3Lorem ipsum dolor s\u{2026}'", (new ConstantStringType("\xc3Lorem ipsum dolor sit"))->describe(VerbosityLevel::value()));
	}

	public function testShortTextInvalidEncoding(): void
	{
		$this->assertSame("'\xc3Lorem ipsum dolor'", (new ConstantStringType("\xc3Lorem ipsum dolor"))->describe(VerbosityLevel::value()));
	}

	public function testSetInvalidValue(): void
	{
		$string = new ConstantStringType('internal:/node/add');
		$result = $string->setOffsetValueType(new ConstantIntegerType(0), new NullType());
		$this->assertInstanceOf(ErrorType::class, $result);
	}

	public static function dataIsDecimalIntegerString(): iterable
	{
		yield [
			'0',
			TrinaryLogic::createYes(),
		];
		yield [
			'1',
			TrinaryLogic::createYes(),
		];
		yield [
			'1234',
			TrinaryLogic::createYes(),
		];
		yield [
			'-1',
			TrinaryLogic::createYes(),
		];
		yield [
			'+1',
			TrinaryLogic::createNo(),
		];
		yield [
			'00',
			TrinaryLogic::createNo(),
		];
		yield [
			'01',
			TrinaryLogic::createNo(),
		];
		yield [
			'18E+3',
			TrinaryLogic::createNo(),
		];
		yield [
			'1.2',
			TrinaryLogic::createNo(),
		];
		yield [
			'1,3',
			TrinaryLogic::createNo(),
		];
		yield [
			'foo',
			TrinaryLogic::createNo(),
		];
		yield [
			'1foo',
			TrinaryLogic::createNo(),
		];
	}

	#[DataProvider('dataIsDecimalIntegerString')]
	public function testIsDecimalIntegerString(string $value, TrinaryLogic $expected): void
	{
		$type = new ConstantStringType($value);
		$this->assertSame($expected->describe(), $type->isDecimalIntegerString()->describe());
	}

	#[DataProvider('dataIsCallable')]
	public function testIsCallable(TrinaryLogic $trinaryLogic, string $constantValue): void
	{
		$this->assertSame(
			$trinaryLogic,
			(new ConstantStringType($constantValue))->isCallable(),
		);
	}

	public static function dataIsCallable(): iterable
	{
		yield [TrinaryLogic::createNo(), ''];
		yield [TrinaryLogic::createNo(), '0'];
		yield [TrinaryLogic::createYes(), 'substr'];
		yield [TrinaryLogic::createYes(), self::class . '::dataIsCallable'];
		yield [TrinaryLogic::createMaybe(), self::class . '::methodDoesNotExist'];
	}

}
