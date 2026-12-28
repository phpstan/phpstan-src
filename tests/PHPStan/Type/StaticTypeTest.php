<?php declare(strict_types = 1);

namespace PHPStan\Type;

use ArrayAccess;
use ArrayObject;
use Countable;
use DateInterval;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use Iterator;
use LogicException;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Generics\FunctionsAssertType\C;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\TurboExtensionEnabler;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use StaticTypeTest\Base;
use StaticTypeTest\Child;
use StaticTypeTest\FinalChild;
use stdClass;
use Traversable;
use UnderflowException;
use function sprintf;

class StaticTypeTest extends PHPStanTestCase
{

	public static function dataIsIterable(): array
	{
		$reflectionProvider = self::createReflectionProvider();

		return [
			[new StaticType($reflectionProvider->getClass('ArrayObject')), TrinaryLogic::createYes()],
			[new StaticType($reflectionProvider->getClass('Traversable')), TrinaryLogic::createYes()],
			[new StaticType($reflectionProvider->getClass('DateTime')), TrinaryLogic::createMaybe()],
		];
	}

	#[DataProvider('dataIsIterable')]
	public function testIsIterable(StaticType $type, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isIterable();
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isIterable()', $type->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataIsCallable(): array
	{
		$reflectionProvider = self::createReflectionProvider();

		return [
			[new StaticType($reflectionProvider->getClass('Closure')), TrinaryLogic::createYes()],
			[new StaticType($reflectionProvider->getClass('DateTime')), TrinaryLogic::createMaybe()],
		];
	}

	#[DataProvider('dataIsCallable')]
	public function testIsCallable(StaticType $type, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isCallable();
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isCallable()', $type->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataIsSuperTypeOf(): array
	{
		$reflectionProvider = self::createReflectionProvider();
		return [
			1 => [
				new StaticType($reflectionProvider->getClass(ArrayAccess::class)),
				new ObjectType(Traversable::class),
				TrinaryLogic::createMaybe(),
			],
			2 => [
				new StaticType($reflectionProvider->getClass(Countable::class)),
				new ObjectType(Countable::class),
				TrinaryLogic::createMaybe(),
			],
			3 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new ObjectType(DateTimeImmutable::class),
				TrinaryLogic::createMaybe(),
			],
			4 => [
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				new ObjectType(ArrayObject::class),
				TrinaryLogic::createMaybe(),
			],
			5 => [
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				new ObjectType(Iterator::class),
				TrinaryLogic::createMaybe(),
			],
			6 => [
				new StaticType($reflectionProvider->getClass(ArrayObject::class)),
				new ObjectType(Traversable::class),
				TrinaryLogic::createMaybe(),
			],
			7 => [
				new StaticType($reflectionProvider->getClass(Iterator::class)),
				new ObjectType(Traversable::class),
				TrinaryLogic::createMaybe(),
			],
			8 => [
				new StaticType($reflectionProvider->getClass(ArrayObject::class)),
				new ObjectType(DateTimeImmutable::class),
				TrinaryLogic::createNo(),
			],
			9 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new UnionType([
					new ObjectType(DateTimeImmutable::class),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
			10 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new UnionType([
					new ObjectType(ArrayObject::class),
					new StringType(),
				]),
				TrinaryLogic::createNo(),
			],
			11 => [
				new StaticType($reflectionProvider->getClass(LogicException::class)),
				new ObjectType(InvalidArgumentException::class),
				TrinaryLogic::createMaybe(),
			],
			12 => [
				new StaticType($reflectionProvider->getClass(InvalidArgumentException::class)),
				new ObjectType(LogicException::class),
				TrinaryLogic::createMaybe(),
			],
			13 => [
				new StaticType($reflectionProvider->getClass(ArrayAccess::class)),
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				TrinaryLogic::createMaybe(),
			],
			14 => [
				new StaticType($reflectionProvider->getClass(Countable::class)),
				new StaticType($reflectionProvider->getClass(Countable::class)),
				TrinaryLogic::createYes(),
			],
			15 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				TrinaryLogic::createYes(),
			],
			16 => [
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				new StaticType($reflectionProvider->getClass(ArrayObject::class)),
				TrinaryLogic::createYes(),
			],
			17 => [
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				new StaticType($reflectionProvider->getClass(Iterator::class)),
				TrinaryLogic::createYes(),
			],
			18 => [
				new StaticType($reflectionProvider->getClass(ArrayObject::class)),
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				TrinaryLogic::createMaybe(),
			],
			19 => [
				new StaticType($reflectionProvider->getClass(Iterator::class)),
				new StaticType($reflectionProvider->getClass(Traversable::class)),
				TrinaryLogic::createMaybe(),
			],
			20 => [
				new StaticType($reflectionProvider->getClass(ArrayObject::class)),
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				TrinaryLogic::createNo(),
			],
			21 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new UnionType([
					new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
					new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				]),
				TrinaryLogic::createYes(),
			],
			22 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new UnionType([
					new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
					new StringType(),
				]),
				TrinaryLogic::createMaybe(),
			],
			23 => [
				new StaticType($reflectionProvider->getClass(DateTimeImmutable::class)),
				new UnionType([
					new StaticType($reflectionProvider->getClass(ArrayObject::class)),
					new StringType(),
				]),
				TrinaryLogic::createNo(),
			],
			24 => [
				new StaticType($reflectionProvider->getClass(LogicException::class)),
				new StaticType($reflectionProvider->getClass(InvalidArgumentException::class)),
				TrinaryLogic::createYes(),
			],
			25 => [
				new StaticType($reflectionProvider->getClass(InvalidArgumentException::class)),
				new StaticType($reflectionProvider->getClass(LogicException::class)),
				TrinaryLogic::createMaybe(),
			],
			26 => [
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				new ObjectWithoutClassType(),
				TrinaryLogic::createMaybe(),
			],
			27 => [
				new ObjectWithoutClassType(),
				new StaticType($reflectionProvider->getClass(stdClass::class)),
				TrinaryLogic::createYes(),
			],
			28 => [
				new ThisType($reflectionProvider->getClass(stdClass::class)),
				new ObjectWithoutClassType(),
				TrinaryLogic::createMaybe(),
			],
			29 => [
				new ObjectWithoutClassType(),
				new ThisType($reflectionProvider->getClass(stdClass::class)),
				TrinaryLogic::createYes(),
			],
			[
				new StaticType($reflectionProvider->getClass(Base::class)),
				new ObjectType(Child::class),
				TrinaryLogic::createMaybe(),
			],
			[
				new StaticType($reflectionProvider->getClass(Base::class)),
				new StaticType($reflectionProvider->getClass(FinalChild::class)),
				TrinaryLogic::createYes(),
			],
			[
				new StaticType($reflectionProvider->getClass(Base::class)),
				new StaticType($reflectionProvider->getClass(Child::class)),
				TrinaryLogic::createYes(),
			],
			[
				new StaticType($reflectionProvider->getClass(Base::class)),
				new ObjectType(FinalChild::class),
				TrinaryLogic::createYes(),
			],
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
				TrinaryLogic::createNo(),
			],
			[
				new GenericStaticType(
					$reflectionProvider->getClass(\MethodSignatureGenericStaticType\Foo::class), // phpcs:ignore
					[new StringType()],
					null,
					[],
				),
				new GenericObjectType(\MethodSignatureGenericStaticType\FinalBar::class, [ // phpcs:ignore
					new IntegerType(),
				]),
				TrinaryLogic::createNo(),
			],
		];
	}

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

	public static function dataEquals(): array
	{
		$reflectionProvider = self::createReflectionProvider();

		return [
			[
				new ThisType($reflectionProvider->getClass(Exception::class)),
				new ThisType($reflectionProvider->getClass(Exception::class)),
				true,
			],
			[
				new ThisType($reflectionProvider->getClass(Exception::class)),
				new ThisType($reflectionProvider->getClass(InvalidArgumentException::class)),
				false,
			],
			[
				new ThisType($reflectionProvider->getClass(Exception::class)),
				new StaticType($reflectionProvider->getClass(Exception::class)),
				false,
			],
			[
				new ThisType($reflectionProvider->getClass(Exception::class)),
				new StaticType($reflectionProvider->getClass(InvalidArgumentException::class)),
				false,
			],
		];
	}

	#[DataProvider('dataEquals')]
	public function testEquals(StaticType $type, StaticType $otherType, bool $expected): void
	{
		$this->assertSame($expected, $type->equals($otherType));
		$this->assertSame($expected, $otherType->equals($type));
	}

	public static function dataAccepts(): iterable
	{
		$reflectionProvider = self::createReflectionProvider();
		$c = $reflectionProvider->getClass(C::class);

		yield [
			new StaticType($c),
			new StaticType($c),
			TrinaryLogic::createYes(),
		];

		yield [
			// static !== static<int>
			new StaticType($c),
			new GenericStaticType($c, [new IntegerType()], null, []),
			TrinaryLogic::createNo(),
		];

		yield [
			// static !== static<covariant int>
			new StaticType($c),
			new GenericStaticType($c, [new IntegerType()], null, [
				TemplateTypeVariance::createCovariant(),
			]),
			TrinaryLogic::createNo(),
		];

		yield [
			// static === static<T>
			new StaticType($c),
			new GenericStaticType($c, [
				TemplateTypeFactory::create(TemplateTypeScope::createWithClass($c->getName()), 'T', null, TemplateTypeVariance::createInvariant()),
			], null, []),
			TrinaryLogic::createYes(),
		];

		yield [
			// static<T> !== static
			new GenericStaticType($c, [
				TemplateTypeFactory::create(TemplateTypeScope::createWithClass($c->getName()), 'T', null, TemplateTypeVariance::createInvariant()),
			], null, []),
			new StaticType($c),
			TrinaryLogic::createNo(), // could be Yes
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new GenericStaticType($c, [new IntegerType()], null, []),
			TrinaryLogic::createYes(),
		];

		yield [
			new GenericStaticType($c, [new UnionType([
				new IntegerType(),
				new StringType(),
			])], null, []),
			new GenericStaticType($c, [new IntegerType()], null, []),
			TrinaryLogic::createNo(),
		];

		yield [
			new GenericStaticType($c, [new UnionType([
				new IntegerType(),
				new StringType(),
			])], null, [TemplateTypeVariance::createCovariant()]),
			new GenericStaticType($c, [new IntegerType()], null, []),
			TrinaryLogic::createYes(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new GenericStaticType($c, [new UnionType([
				new IntegerType(),
				new StringType(),
			])], null, []),
			TrinaryLogic::createNo(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, [
				TemplateTypeVariance::createContravariant(),
			]),
			new GenericStaticType($c, [new UnionType([
				new IntegerType(),
				new StringType(),
			])], null, []),
			TrinaryLogic::createYes(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new ObjectType($c->getName()),
			TrinaryLogic::createNo(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new GenericObjectType($c->getName(), [new IntegerType()], null),
			TrinaryLogic::createNo(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new ObjectWithoutClassType(),
			TrinaryLogic::createNo(),
		];

		yield [
			new GenericStaticType($c, [new IntegerType()], null, []),
			new ObjectWithoutClassType(),
			TrinaryLogic::createNo(),
		];
	}

	#[DataProvider('dataAccepts')]
	public function testAccepts(StaticType $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->accepts($otherType, true);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->result->describe(),
			sprintf('%s -> accepts(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public function testPropertyAskedDuringItsOwnResolutionIsNotRemembered(): void
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('file.php'));
		// ObjectType remembers the property too, no other test may ask for it
		$type = new StaticType(self::createReflectionProvider()->getClass(UnderflowException::class));

		$placeholder = RecursionGuard::run(
			new ObjectType(UnderflowException::class),
			static function () use ($type, $scope): ExtendedPropertyReflection {
				// the first ask resolves the declarations, which changes the context the properties are remembered in
				$type->getInstanceProperty('message', $scope);

				return $type->getInstanceProperty('message', $scope);
			},
		);
		$this->assertInstanceOf(ExtendedPropertyReflection::class, $placeholder);
		$this->assertSame('mixed', $placeholder->getReadableType()->describe(VerbosityLevel::precise()));

		$this->assertSame('string', $type->getInstanceProperty('message', $scope)->getReadableType()->describe(VerbosityLevel::precise()));
	}

	public function testPropertiesAreRememberedPerClassOfTheScope(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$type = new StaticType($reflectionProvider->getClass(DateInterval::class));
		$outOfClass = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('file.php'));
		$inClass = $outOfClass->enterClass($reflectionProvider->getClass(DateInterval::class));
		$inOtherClass = $outOfClass->enterClass($reflectionProvider->getClass(DateTimeImmutable::class));

		$properties = [];
		foreach ([$outOfClass, $inClass, $inOtherClass] as $scope) {
			// the first ask resolves the declarations, which changes the context the properties are remembered in
			$type->getInstanceProperty('y', $scope);

			$property = $type->getInstanceProperty('y', $scope);
			$propertyAgain = $type->getInstanceProperty('y', $scope);
			if (!TurboExtensionEnabler::isActive()) {
				// the native StaticType answers the same without remembering the properties
				$this->assertSame($property, $propertyAgain);
			}
			$this->assertSame('y', $property->getName());
			$this->assertSame('y', $propertyAgain->getName());
			$this->assertSame('int', $propertyAgain->getReadableType()->describe(VerbosityLevel::precise()));

			$otherProperty = $type->getInstanceProperty('f', $scope);
			$this->assertNotSame($property, $otherProperty);
			$this->assertSame('f', $otherProperty->getName());
			$this->assertSame('float', $otherProperty->getReadableType()->describe(VerbosityLevel::precise()));
			$this->assertNotContains($property, $properties);
			$properties[] = $property;
		}
	}

	public function testPropertyOfExtensionTypeIsNotRemembered(): void
	{
		// a type from an extension may read anything from the scope
		$type = new class (self::createReflectionProvider()->getClass(DateInterval::class)) extends StaticType {

			public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
			{
				$known = $scope instanceof Scope && $scope->hasVariableType('a')->yes();

				return parent::getUnresolvedInstancePropertyPrototype($known ? 'y' : 'f', $scope);
			}

		};
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('file.php'));
		$scopeWithVariable = $scope->assignVariable('a', new StringType(), new StringType(), TrinaryLogic::createYes());

		// the first ask resolves the declarations, which changes the context the properties are remembered in
		$type->getInstanceProperty('f', $scope);

		$this->assertSame('float', $type->getInstanceProperty('f', $scope)->getReadableType()->describe(VerbosityLevel::precise()));
		$this->assertSame('int', $type->getInstanceProperty('f', $scopeWithVariable)->getReadableType()->describe(VerbosityLevel::precise()));
	}

}
