<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use ArrayObject;
use Attribute;
use Attributes\IsAttribute;
use Attributes\IsAttribute2;
use Attributes\IsAttribute3;
use Attributes\IsNotAttribute;
use ClassConstantReflectionTest\ClassWithConstants;
use GenericInheritance\C;
use HasTraitUse\Bar;
use HasTraitUse\Baz;
use HasTraitUse\Foo;
use HasTraitUse\FooTrait;
use HierarchyDistances\ExtendedIpsumInterface;
use HierarchyDistances\FirstIpsumInterface;
use HierarchyDistances\FirstLoremInterface;
use HierarchyDistances\Ipsum;
use HierarchyDistances\Lorem;
use HierarchyDistances\SecondIpsumInterface;
use HierarchyDistances\SecondLoremInterface;
use HierarchyDistances\ThirdIpsumInterface;
use HierarchyDistances\TraitOne;
use HierarchyDistances\TraitThree;
use HierarchyDistances\TraitTwo;
use NestedTraits\BarTrait;
use NestedTraits\BazChild;
use NestedTraits\BazTrait;
use NestedTraits\NoTrait;
use PHPStan\Php\PhpVersion;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\IntegerType;
use PHPStan\Type\StringType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WeakReference;
use WrongClassConstantFile\SecuredRouter;
use function array_key_first;
use function array_map;
use function array_values;
use function gc_disable;
use function gc_enable;
use function gc_enabled;

class ClassReflectionTest extends PHPStanTestCase
{

	public static function dataHasTraitUse(): array
	{
		return [
			[Foo::class, true],
			[Bar::class, true],
			[Baz::class, false],
		];
	}

	/**
	 * @param class-string $className
	 */
	#[DataProvider('dataHasTraitUse')]
	public function testHasTraitUse(string $className, bool $has): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass($className);
		$this->assertSame($has, $classReflection->hasTraitUse(FooTrait::class));
	}

	public static function dataClassHierarchyDistances(): array
	{
		return [
			[
				Lorem::class,
				[
					Lorem::class => 0,
					TraitTwo::class => 1,
					TraitThree::class => 2,
					FirstLoremInterface::class => 3,
					SecondLoremInterface::class => 4,
				],
			],
			[
				Ipsum::class,
				[
					Ipsum::class => 0,
					TraitOne::class => 1,
					Lorem::class => 2,
					TraitTwo::class => 3,
					TraitThree::class => 4,
					FirstLoremInterface::class => 5,
					SecondLoremInterface::class => 6,
					FirstIpsumInterface::class => 7,
					ExtendedIpsumInterface::class => 8,
					SecondIpsumInterface::class => 9,
					ThirdIpsumInterface::class => 10,
				],
			],
		];
	}

	/**
	 * @param class-string $class
	 * @param int[] $expectedDistances
	 */
	#[DataProvider('dataClassHierarchyDistances')]
	public function testClassHierarchyDistances(
		string $class,
		array $expectedDistances,
	): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass($class);
		$this->assertSame(
			$expectedDistances,
			$classReflection->getClassHierarchyDistances(),
		);
	}

	public function testPrivatePropertyAttribute(): void
	{
		// the phar build makes the properties its inlined getters read public
		// and records the source visibility in an attribute
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass(\PrivatePropertyAttribute\Foo::class);

		$madePublic = $classReflection->getNativeProperty('madePublic');
		$this->assertTrue($madePublic->isPrivate());
		$this->assertFalse($madePublic->isPublic());

		$madePublicFromProtected = $classReflection->getNativeProperty('madePublicFromProtected');
		$this->assertFalse($madePublicFromProtected->isPrivate());
		$this->assertFalse($madePublicFromProtected->isPublic());

		$promoted = $classReflection->getNativeProperty('promoted');
		$this->assertTrue($promoted->isPrivate());
		$this->assertFalse($promoted->isPublic());

		$reallyPublic = $classReflection->getNativeProperty('reallyPublic');
		$this->assertFalse($reallyPublic->isPrivate());
		$this->assertTrue($reallyPublic->isPublic());

		$reallyPrivate = $classReflection->getNativeProperty('reallyPrivate');
		$this->assertTrue($reallyPrivate->isPrivate());
		$this->assertFalse($reallyPrivate->isPublic());
	}

	public function testVariadicTraitMethod(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$fooReflection = $reflectionProvider->getClass(Foo::class);
		$variadicMethod = $fooReflection->getNativeMethod('variadicMethod');
		$methodVariant = $variadicMethod->getOnlyVariant();
		$this->assertTrue($methodVariant->isVariadic());
	}

	public function testGenericInheritance(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$reflection = $reflectionProvider->getClass(C::class);

		$this->assertSame('GenericInheritance\\C', $reflection->getDisplayName());

		$parent = $reflection->getParentClass();
		$this->assertNotNull($parent);

		$this->assertSame('GenericInheritance\\C0<DateTime>', $parent->getDisplayName());

		$this->assertSame([
			'GenericInheritance\\I<DateTime>',
			'GenericInheritance\\I0<DateTime>',
			'GenericInheritance\\I1<int>',
		], array_map(static fn (ClassReflection $r): string => $r->getDisplayName(), array_values($reflection->getInterfaces())));
	}

	public function testIsGenericWithStubPhpDoc(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$reflection = $reflectionProvider->getClass(ReflectionClass::class);
		$this->assertTrue($reflection->isGeneric());
	}

	public static function dataIsAttributeClass(): array
	{
		return [
			[
				IsNotAttribute::class,
				false,
			],
			[
				IsAttribute::class,
				true,
			],
			[
				IsAttribute2::class,
				true,
				Attribute::IS_REPEATABLE,
			],
			[
				IsAttribute3::class,
				true,
				Attribute::IS_REPEATABLE | Attribute::TARGET_PROPERTY,
			],
		];
	}

	#[RequiresPhp('>= 8.0.0')]
	#[DataProvider('dataIsAttributeClass')]
	public function testIsAttributeClass(string $className, bool $expected, int $expectedFlags = Attribute::TARGET_ALL): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$reflection = $reflectionProvider->getClass($className);
		$this->assertSame($expected, $reflection->isAttributeClass());
		if (!$expected) {
			return;
		}
		$this->assertSame($expectedFlags, $reflection->getAttributeClassFlags());
	}

	public function testDeprecatedConstantFromAnotherFile(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$reflection = $reflectionProvider->getClass(SecuredRouter::class);
		$constant = $reflection->getConstant('SECURED');
		$this->assertTrue($constant->isDeprecated()->yes());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testFinalConstant(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$reflection = $reflectionProvider->getClass(ClassWithConstants::class);
		$constant = $reflection->getConstant('FINAL_FROM_DOCBLOCK');
		$this->assertTrue($constant->isFinal());
		$this->assertFalse($constant->isFinalByKeyword());

		$constant = $reflection->getConstant('NATIVE_FINAL');
		$this->assertTrue($constant->isFinal());
		$this->assertTrue($constant->isFinalByKeyword());
	}

	/**
	 * @param class-string $className
	 * @param array<class-string, class-string> $expected
	 */
	#[DataProvider('dataNestedRecursiveTraits')]
	public function testGetTraits(string $className, array $expected, bool $recursive): void
	{
		$reflectionProvider = self::createReflectionProvider();

		$this->assertSame(
			array_map(
				static fn (ClassReflection $classReflection): string => $classReflection->getNativeReflection()->getName(),
				$reflectionProvider->getClass($className)->getTraits($recursive),
			),
			$expected,
		);
	}

	public static function dataNestedRecursiveTraits(): array
	{
		return [
			[
				NoTrait::class,
				[],
				false,
			],
			[
				NoTrait::class,
				[],
				true,
			],
			[
				\NestedTraits\Foo::class,
				[
					\NestedTraits\FooTrait::class => \NestedTraits\FooTrait::class,
				],
				false,
			],
			[
				\NestedTraits\Foo::class,
				[
					\NestedTraits\FooTrait::class => \NestedTraits\FooTrait::class,
				],
				true,
			],
			[
				\NestedTraits\Bar::class,
				[
					BarTrait::class => BarTrait::class,
				],
				false,
			],
			[
				\NestedTraits\Bar::class,
				[
					BarTrait::class => BarTrait::class,
					\NestedTraits\FooTrait::class => \NestedTraits\FooTrait::class,
				],
				true,
			],
			[
				\NestedTraits\Baz::class,
				[
					BazTrait::class => BazTrait::class,
				],
				false,
			],
			[
				\NestedTraits\Baz::class,
				[
					BazTrait::class => BazTrait::class,
					BarTrait::class => BarTrait::class,
					\NestedTraits\FooTrait::class => \NestedTraits\FooTrait::class,
				],
				true,
			],
			[
				BazChild::class,
				[],
				false,
			],
			[
				BazChild::class,
				[
					BazTrait::class => BazTrait::class,
					BarTrait::class => BarTrait::class,
					\NestedTraits\FooTrait::class => \NestedTraits\FooTrait::class,
				],
				true,
			],
		];
	}

	public function testEnumIsFinal(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$enum = $reflectionProvider->getClass('PHPStan\Fixture\TestEnum');
		$this->assertTrue($enum->isEnum());

		if (PHP_VERSION_ID >= 80100) {
			$this->assertInstanceOf('PHPStan\BetterReflection\Reflection\Adapter\ReflectionEnum', $enum->getNativeReflection());
		} else {
			$this->assertInstanceOf('PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass', $enum->getNativeReflection());
		}
		$this->assertTrue($enum->isFinal());
		$this->assertTrue($enum->isFinalByKeyword());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBackedEnumType(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$enum = $reflectionProvider->getClass('PHPStan\Fixture\TestEnum');
		$this->assertInstanceOf(IntegerType::class, $enum->getBackedEnumType());
	}

	public static function dataBackedEnumFromMethodFromTrait(): iterable
	{
		yield ['from'];
		yield ['tryFrom'];
	}

	#[RequiresPhp('>= 8.1.0')]
	#[DataProvider('dataBackedEnumFromMethodFromTrait')]
	public function testBackedEnumFromMethodFromTrait(string $methodName): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$enum = $reflectionProvider->getClass('BackedEnumFromTrait\Foo');

		// the engine-provided method wins over the one from the used trait
		$nativeMethod = $enum->getNativeReflection()->getMethod($methodName);
		$this->assertSame('BackedEnumFromTrait\Foo', $nativeMethod->getDeclaringClass()->getName());
		$nativeParameter = $nativeMethod->getParameters()[0];
		$this->assertSame('value', $nativeParameter->getName());
		$this->assertSame('string|int', (string) $nativeParameter->getType());

		$method = $enum->getNativeMethod($methodName);
		$this->assertSame('BackedEnumFromTrait\Foo', $method->getDeclaringClass()->getName());
		$this->assertSame('BackedEnum', $method->getPrototype()->getDeclaringClass()->getName());
		$this->assertSame('value', $method->getOnlyVariant()->getParameters()[0]->getName());
	}

	public function testIs(): void
	{
		$className = static::class;

		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass($className);

		$this->assertTrue($classReflection->is($className));
		$this->assertTrue($classReflection->is(PHPStanTestCase::class));
		$this->assertTrue($classReflection->is(TestCase::class));
		$this->assertFalse($classReflection->is(RuleTestCase::class));
	}

	public static function dataDeprecatedAttribute(): iterable
	{
		yield ['DeprecatedAttrOnClass\Foo', false];
		yield ['DeprecatedAttributeOnTrait\DeprTrait', true];
	}

	#[DataProvider('dataDeprecatedAttribute')]
	public function testDeprecatedAttribute(string $className, bool $expected): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass($className);
		$this->assertSame($expected, $classReflection->isDeprecated());
	}

	public static function dataBuiltinMethodIsDeprecated(): iterable
	{
		// #[\Deprecated] in php-8-stubs since 8.4, phpstorm-stubs do not deprecate them
		yield ['mysqli', 'init', 80400];
		yield ['mysqli', 'get_client_info', 80400];
		// #[\Deprecated] on two version variants in php-8-stubs (8.4 until 8.5, 8.5+)
		yield ['SplFileInfo', '_bad_state_ex', 80400];

		// deprecated in phpstorm-stubs since 8.0, #[\Deprecated] in php-8-stubs since 8.4
		yield ['ReflectionParameter', 'getClass', 80000];
		yield ['SplFixedArray', '__wakeup', 80400];

		yield ['DateTime', 'format', null];
	}

	#[DataProvider('dataBuiltinMethodIsDeprecated')]
	public function testBuiltinMethodIsDeprecated(string $className, string $methodName, ?int $deprecatedSincePhpVersionId): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$methodReflection = $reflectionProvider->getClass($className)->getNativeMethod($methodName);
		$phpVersionId = self::getContainer()->getByType(PhpVersion::class)->getVersionId();

		$this->assertSame(
			$deprecatedSincePhpVersionId !== null && $phpVersionId >= $deprecatedSincePhpVersionId,
			$methodReflection->isDeprecated()->yes(),
		);
	}

	public static function dataHasInstancePropertyDoesNotChangeHasProperty(): iterable
	{
		yield ['HasInstancePropertyCache\\Foo', 'staticProp'];
		yield ['HasInstancePropertyCache\\RequiresBar', 'staticProp'];
	}

	#[DataProvider('dataHasInstancePropertyDoesNotChangeHasProperty')]
	public function testHasInstancePropertyDoesNotChangeHasProperty(string $className, string $propertyName): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass($className);

		$this->assertFalse($classReflection->hasInstanceProperty($propertyName));
		// @phpstan-ignore method.deprecated
		$this->assertTrue($classReflection->hasProperty($propertyName));
		$this->assertTrue($classReflection->hasStaticProperty($propertyName));
		$this->assertFalse($classReflection->hasInstanceProperty($propertyName));
	}

	public function testAncestorsDoNotKeepClassReflectionAlive(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$classReflection = $reflectionProvider->getClass(ArrayObject::class)->withTypes([new IntegerType(), new StringType()]);

		$ancestors = $classReflection->getAncestors();
		$this->assertSame(ArrayObject::class, array_key_first($ancestors));
		$this->assertSame($classReflection, $ancestors[ArrayObject::class]);
		$this->assertSame($ancestors, $classReflection->getAncestors());
		unset($ancestors);

		// PHPStan runs with gc_disable(), so a reference cycle would keep it alive
		$gcEnabled = gc_enabled();
		gc_disable();
		try {
			$weakReference = WeakReference::create($classReflection);
			unset($classReflection);
			$this->assertNull($weakReference->get());
		} finally {
			if ($gcEnabled) {
				gc_enable();
			}
		}
	}

}
