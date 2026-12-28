<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use DateTime;
use DateTimeInterface;
use Exception;
use Iterator;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\HasMethodType;
use PHPStan\Type\Accessory\HasPropertyType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectShapeType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\Test\A;
use PHPStan\Type\Test\B;
use PHPStan\Type\Test\C;
use PHPStan\Type\Test\D;
use PHPStan\Type\Test\E;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use stdClass;
use Traversable;
use function array_map;
use function sprintf;
use const PHP_VERSION_ID;

class GenericObjectTypeTest extends PHPStanTestCase
{

	public static function dataIsSuperTypeOf(): array
	{
		return [
			'equal type' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'sub-class with static @extends with same type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new ObjectType(A\AOfDateTime::class),
				TrinaryLogic::createYes(),
			],
			'sub-class with @extends with same type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\SubA::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'same class, different type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			// https://github.com/phpstan/phpstan/issues/11935 - `mixed` as a type
			// argument stays compatible with any other one in the accepts context,
			// but isSuperTypeOf() has to be a one-way relation, otherwise
			// TypeCombinator would discard one of the two based on their order.
			'same class, mixed type arg on the super side' => [
				new GenericObjectType(A\A::class, [new MixedType(true)]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'same class, mixed type arg on the sub side' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new MixedType(true)]),
				TrinaryLogic::createMaybe(),
			],
			// https://github.com/phpstan/phpstan/issues/16006 - a star projection may stand for exactly `mixed`
			'mixed type arg of an invariant template on the super side, star projection on the sub side' => [
				new GenericObjectType(E\Foo::class, [new MixedType(true)]),
				new GenericObjectType(E\Foo::class, [new MixedType(true)], variances: [TemplateTypeVariance::createBivariant()]),
				TrinaryLogic::createMaybe(),
			],
			'same class, one naked' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTimeInterface')]),
				new ObjectType(A\A::class),
				TrinaryLogic::createMaybe(),
			],
			'implementation with @extends with same type args' => [
				new GenericObjectType(B\I::class, [new ObjectType('DateTime')]),
				new GenericObjectType(B\IImpl::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'implementation with @extends with different type args' => [
				new GenericObjectType(B\I::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(B\IImpl::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			'invariant with equals types' => [
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'invariant with sub type' => [
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			'invariant with super type' => [
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')]),
				TrinaryLogic::createNo(),
			],
			'covariant with equals types' => [
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'covariant with sub type' => [
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'covariant with super type' => [
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Covariant::class, [new ObjectType('DateTimeInterface')]),
				TrinaryLogic::createMaybe(),
			],
			'contravariant with equal types' => [
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'contravariant with sub type' => [
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createMaybe(),
			],
			'contravariant with super type' => [
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTime')]),
				new GenericObjectType(C\Contravariant::class, [new ObjectType('DateTimeInterface')]),
				TrinaryLogic::createYes(),
			],
			[
				new ObjectType(ReflectionClass::class),
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(stdClass::class),
				]),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(stdClass::class),
				]),
				new ObjectType(ReflectionClass::class),
				TrinaryLogic::createMaybe(),
			],
			[
				new GenericObjectType(ReflectionClass::class, [
					new ObjectWithoutClassType(),
				]),
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(stdClass::class),
				]),
				PHP_VERSION_ID >= 80400 ? TrinaryLogic::createNo() : TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(stdClass::class),
				]),
				new GenericObjectType(ReflectionClass::class, [
					new ObjectWithoutClassType(),
				]),
				PHP_VERSION_ID >= 80400 ? TrinaryLogic::createNo() : TrinaryLogic::createMaybe(),
			],
			[
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(Exception::class),
				]),
				new GenericObjectType(ReflectionClass::class, [
					new ObjectType(stdClass::class),
				]),
				TrinaryLogic::createNo(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createInvariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createCovariant()]),
				TrinaryLogic::createNo(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createInvariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createContravariant()]),
				TrinaryLogic::createNo(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createCovariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createInvariant()]),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createCovariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createCovariant()]),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createCovariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createContravariant()]),
				TrinaryLogic::createNo(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createContravariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createInvariant()]),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createContravariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createInvariant()]),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTime')], variances: [TemplateTypeVariance::createContravariant()]),
				new GenericObjectType(C\Invariant::class, [new ObjectType('DateTimeInterface')], variances: [TemplateTypeVariance::createCovariant()]),
				TrinaryLogic::createNo(),
			],
		];
	}

	public static function dataTypeProjections(): array
	{
		$invariantA = new GenericObjectType(E\Foo::class, [new ObjectType(E\A::class)], variances: [TemplateTypeVariance::createInvariant()]);
		$invariantB = new GenericObjectType(E\Foo::class, [new ObjectType(E\B::class)], variances: [TemplateTypeVariance::createInvariant()]);
		$invariantC = new GenericObjectType(E\Foo::class, [new ObjectType(E\C::class)], variances: [TemplateTypeVariance::createInvariant()]);

		$covariantA = new GenericObjectType(E\Foo::class, [new ObjectType(E\A::class)], variances: [TemplateTypeVariance::createCovariant()]);
		$covariantB = new GenericObjectType(E\Foo::class, [new ObjectType(E\B::class)], variances: [TemplateTypeVariance::createCovariant()]);
		$covariantC = new GenericObjectType(E\Foo::class, [new ObjectType(E\C::class)], variances: [TemplateTypeVariance::createCovariant()]);

		$contravariantA = new GenericObjectType(E\Foo::class, [new ObjectType(E\A::class)], variances: [TemplateTypeVariance::createContravariant()]);
		$contravariantB = new GenericObjectType(E\Foo::class, [new ObjectType(E\B::class)], variances: [TemplateTypeVariance::createContravariant()]);
		$contravariantC = new GenericObjectType(E\Foo::class, [new ObjectType(E\C::class)], variances: [TemplateTypeVariance::createContravariant()]);

		$bivariant = new GenericObjectType(E\Foo::class, [new MixedType(true)], variances: [TemplateTypeVariance::createBivariant()]);

		return [
			[$invariantB, $invariantA, TrinaryLogic::createNo()],
			[$invariantB, $invariantB, TrinaryLogic::createYes()],
			[$invariantB, $invariantC, TrinaryLogic::createNo()],
			[$invariantB, $covariantA, TrinaryLogic::createNo()],
			[$invariantB, $covariantB, TrinaryLogic::createNo()],
			[$invariantB, $covariantC, TrinaryLogic::createNo()],
			[$invariantB, $contravariantA, TrinaryLogic::createNo()],
			[$invariantB, $contravariantB, TrinaryLogic::createNo()],
			[$invariantB, $contravariantC, TrinaryLogic::createNo()],
			[$invariantB, $bivariant, TrinaryLogic::createNo()],

			[$covariantB, $invariantA, TrinaryLogic::createMaybe()],
			[$covariantB, $invariantB, TrinaryLogic::createYes()],
			[$covariantB, $invariantC, TrinaryLogic::createYes()],
			[$covariantB, $covariantA, TrinaryLogic::createMaybe()],
			[$covariantB, $covariantB, TrinaryLogic::createYes()],
			[$covariantB, $covariantC, TrinaryLogic::createYes()],
			[$covariantB, $contravariantA, TrinaryLogic::createNo()],
			[$covariantB, $contravariantB, TrinaryLogic::createNo()],
			[$covariantB, $contravariantC, TrinaryLogic::createNo()],
			[$covariantB, $bivariant, TrinaryLogic::createNo()],

			[$contravariantB, $invariantA, TrinaryLogic::createYes()],
			[$contravariantB, $invariantB, TrinaryLogic::createYes()],
			[$contravariantB, $invariantC, TrinaryLogic::createMaybe()],
			[$contravariantB, $covariantA, TrinaryLogic::createNo()],
			[$contravariantB, $covariantB, TrinaryLogic::createNo()],
			[$contravariantB, $covariantC, TrinaryLogic::createNo()],
			[$contravariantB, $contravariantA, TrinaryLogic::createYes()],
			[$contravariantB, $contravariantB, TrinaryLogic::createYes()],
			[$contravariantB, $contravariantC, TrinaryLogic::createMaybe()],
			[$contravariantB, $bivariant, TrinaryLogic::createNo()],

			[$bivariant, $invariantA, TrinaryLogic::createYes()],
			[$bivariant, $invariantB, TrinaryLogic::createYes()],
			[$bivariant, $invariantC, TrinaryLogic::createYes()],
			[$bivariant, $covariantA, TrinaryLogic::createYes()],
			[$bivariant, $covariantB, TrinaryLogic::createYes()],
			[$bivariant, $covariantC, TrinaryLogic::createYes()],
			[$bivariant, $contravariantA, TrinaryLogic::createYes()],
			[$bivariant, $contravariantB, TrinaryLogic::createYes()],
			[$bivariant, $contravariantC, TrinaryLogic::createYes()],
			[$bivariant, $bivariant, TrinaryLogic::createYes()],
		];
	}

	#[DataProvider('dataIsSuperTypeOf')]
	#[DataProvider('dataTypeProjections')]
	public function testIsSuperTypeOf(Type $type, Type $otherType, TrinaryLogic $expectedResult): void
	{
		$actualResult = $type->isSuperTypeOf($otherType);
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> isSuperTypeOf(%s)', $type->describe(VerbosityLevel::precise()), $otherType->describe(VerbosityLevel::precise())),
		);
	}

	public static function dataAccepts(): array
	{
		return [
			'equal type' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'sub-class with static @extends with same type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new ObjectType(A\AOfDateTime::class),
				TrinaryLogic::createYes(),
			],
			'sub-class with @extends with same type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\SubA::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'same class, different type args' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			// https://github.com/phpstan/phpstan/issues/11935
			'same class, mixed type arg on the accepting side' => [
				new GenericObjectType(A\A::class, [new MixedType(true)]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'same class, mixed type arg on the accepted side' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new MixedType(true)]),
				TrinaryLogic::createYes(),
			],
			'same class, one naked' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTimeInterface')]),
				new ObjectType(A\A::class),
				TrinaryLogic::createYes(),
			],
			'same class, type arg known to have a property' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				TrinaryLogic::createYes(),
			],
			'same class, type arg known to have a method' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasMethodType('foo')])]),
				TrinaryLogic::createYes(),
			],
			'same class, type arg known to have more properties' => [
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo'), new HasPropertyType('bar')])]),
				TrinaryLogic::createYes(),
			],
			'same class, type arg known to have the property of a shape' => [
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new ObjectShapeType(['foo' => new MixedType()], [])])]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				TrinaryLogic::createYes(),
			],
			'same class, type arg not known to have a property' => [
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				new GenericObjectType(A\A::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			'same class, type arg known to have another property' => [
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('bar')])]),
				TrinaryLogic::createNo(),
			],
			'same class, different type arg known to have a property' => [
				new GenericObjectType(A\A::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(A\A::class, [new IntersectionType([new ObjectType('DateTime'), new HasPropertyType('foo')])]),
				TrinaryLogic::createNo(),
			],
			'implementation with @extends with same type args' => [
				new GenericObjectType(B\I::class, [new ObjectType('DateTime')]),
				new GenericObjectType(B\IImpl::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createYes(),
			],
			'implementation with @extends with different type args' => [
				new GenericObjectType(B\I::class, [new ObjectType('DateTimeInterface')]),
				new GenericObjectType(B\IImpl::class, [new ObjectType('DateTime')]),
				TrinaryLogic::createNo(),
			],
			'generic object accepts normal object of same type' => [
				new GenericObjectType(Traversable::class, [new MixedType(true), new ObjectType('DateTimeInterface')]),
				new ObjectType(Traversable::class),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(Iterator::class, [new MixedType(true), new MixedType(true)]),
				new ObjectType(Iterator::class),
				TrinaryLogic::createYes(),
			],
			[
				new GenericObjectType(Iterator::class, [new MixedType(true), new MixedType(true)]),
				new IntersectionType([new ObjectType(Iterator::class), new ObjectType(DateTimeInterface::class)]),
				TrinaryLogic::createYes(),
			],
		];
	}

	#[DataProvider('dataAccepts')]
	#[DataProvider('dataTypeProjections')]
	public function testAccepts(
		Type $acceptingType,
		Type $acceptedType,
		TrinaryLogic $expectedResult,
	): void
	{
		$actualResult = $acceptingType->accepts($acceptedType, true)->result;
		$this->assertSame(
			$expectedResult->describe(),
			$actualResult->describe(),
			sprintf('%s -> accepts(%s)', $acceptingType->describe(VerbosityLevel::precise()), $acceptedType->describe(VerbosityLevel::precise())),
		);
	}

	/** @return array<string,array{Type,Type,array<string,string>}> */
	public static function dataInferTemplateTypes(): array
	{
		$templateType = static fn ($name, ?Type $bound = null): Type => TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('a'),
			$name,
			$bound ?? new MixedType(),
			TemplateTypeVariance::createInvariant(),
		);

		return [
			'simple' => [
				new GenericObjectType(A\A::class, [
					new ObjectType(DateTime::class),
				]),
				new GenericObjectType(A\A::class, [
					$templateType('T'),
				]),
				['T' => 'DateTime'],
			],
			'two types' => [
				new GenericObjectType(A\A2::class, [
					new ObjectType(DateTime::class),
					new IntegerType(),
				]),
				new GenericObjectType(A\A2::class, [
					$templateType('K'),
					$templateType('V'),
				]),
				['K' => 'DateTime', 'V' => 'int'],
			],
			'union' => [
				new UnionType([
					new GenericObjectType(A\A2::class, [
						new ObjectType(DateTime::class),
						new IntegerType(),
					]),
					new GenericObjectType(A\A2::class, [
						new IntegerType(),
						new ObjectType(DateTime::class),
					]),
				]),
				new GenericObjectType(A\A2::class, [
					$templateType('K'),
					$templateType('V'),
				]),
				['K' => 'DateTime|int', 'V' => 'DateTime|int'],
			],
			'nested' => [
				new GenericObjectType(A\A::class, [
					new GenericObjectType(A\A2::class, [
						new ObjectType(DateTime::class),
						new IntegerType(),
					]),
				]),
				new GenericObjectType(A\A::class, [
					new GenericObjectType(A\A2::class, [
						$templateType('K'),
						$templateType('V'),
					]),
				]),
				['K' => 'DateTime', 'V' => 'int'],
			],
			'missing type' => [
				new GenericObjectType(A\A2::class, [
					new ObjectType(DateTime::class),
				]),
				new GenericObjectType(A\A2::class, [
					$templateType('K', new ObjectType(DateTimeInterface::class)),
					$templateType('V', new ObjectType(DateTimeInterface::class)),
				]),
				['K' => 'DateTime'],
			],
			'wrong class' => [
				new GenericObjectType(B\I::class, [
					new ObjectType(DateTime::class),
				]),
				new GenericObjectType(A\A::class, [
					$templateType('T', new ObjectType(DateTimeInterface::class)),
				]),
				[],
			],
			'wrong type' => [
				new IntegerType(),
				new GenericObjectType(A\A::class, [
					$templateType('T', new ObjectType(DateTimeInterface::class)),
				]),
				[],
			],
			'sub type' => [
				new ObjectType(A\AOfDateTime::class),
				new GenericObjectType(A\A::class, [
					$templateType('T'),
				]),
				['T' => 'DateTime'],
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

	/** @return array<array{TemplateTypeVariance,Type,array<TemplateTypeReference>}> */
	public static function dataGetReferencedTypeArguments(): array
	{
		$templateType = static fn ($name, ?Type $bound = null): Type => TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('a'),
			$name,
			$bound ?? new MixedType(),
			TemplateTypeVariance::createInvariant(),
		);

		return [
			'param: Invariant<T>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: Out<T>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: Out<Out<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: Out<Out<Out<T>>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Out::class, [
						new GenericObjectType(D\Out::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: In<T>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'param: In<In<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: In<In<In<T>>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\In::class, [
						new GenericObjectType(D\In::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'param: In<Out<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'param: Out<In<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: Invariant<T>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: Out<T>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: Out<Out<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: Out<Out<Out<T>>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Out::class, [
						new GenericObjectType(D\Out::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: In<T>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					$templateType('T'),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'return: In<In<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: In<In<In<T>>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\In::class, [
						new GenericObjectType(D\In::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'return: In<Out<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'return: Out<In<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: Out<Invariant<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Invariant::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: In<Invariant<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Invariant::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: Invariant<Out<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Invariant::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: Invariant<In<T>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Invariant::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: In<Invariant<Out<T>>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Invariant::class, [
						new GenericObjectType(D\Out::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: Out<Invariant<In<T>>>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Invariant::class, [
						new GenericObjectType(D\In::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'param: Invariant<covariant T>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				], variances: [
					TemplateTypeVariance::createCovariant(),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
			'param: Invariant<contravariant T>' => [
				TemplateTypeVariance::createContravariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				], variances: [
					TemplateTypeVariance::createContravariant(),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: Out<Invariant<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Invariant::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: In<Invariant<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Invariant::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: Invariant<Out<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Invariant::class, [
					new GenericObjectType(D\Out::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: Invariant<In<T>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Invariant::class, [
					new GenericObjectType(D\In::class, [
						$templateType('T'),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: In<Invariant<Out<T>>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\In::class, [
					new GenericObjectType(D\Invariant::class, [
						new GenericObjectType(D\Out::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: Out<Invariant<In<T>>>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Out::class, [
					new GenericObjectType(D\Invariant::class, [
						new GenericObjectType(D\In::class, [
							$templateType('T'),
						]),
					]),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createInvariant(),
					),
				],
			],
			'return: Invariant<covariant T>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				], variances: [
					TemplateTypeVariance::createCovariant(),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createCovariant(),
					),
				],
			],
			'return: Invariant<contravariant T>' => [
				TemplateTypeVariance::createCovariant(),
				new GenericObjectType(D\Invariant::class, [
					$templateType('T'),
				], variances: [
					TemplateTypeVariance::createContravariant(),
				]),
				[
					new TemplateTypeReference(
						$templateType('T'),
						TemplateTypeVariance::createContravariant(),
					),
				],
			],
		];
	}

	/**
	 * @param array<TemplateTypeReference> $expectedReferences
	 */
	#[DataProvider('dataGetReferencedTypeArguments')]
	public function testGetReferencedTypeArguments(TemplateTypeVariance $positionVariance, Type $type, array $expectedReferences): void
	{
		$result = [];
		foreach ($type->getReferencedTemplateTypes($positionVariance) as $r) {
			$result[] = $r;
		}

		$comparableResult = array_map(static fn (TemplateTypeReference $ref): array => [
			'type' => $ref->getType()->describe(VerbosityLevel::typeOnly()),
			'positionVariance' => $ref->getPositionVariance()->describe(),
		], $result);

		$comparableExpect = array_map(static fn (TemplateTypeReference $ref): array => [
			'type' => $ref->getType()->describe(VerbosityLevel::typeOnly()),
			'positionVariance' => $ref->getPositionVariance()->describe(),
		], $expectedReferences);

		$this->assertSame($comparableExpect, $comparableResult);
	}

}
