<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use DateInterval;
use DateTimeInterface;
use Generator;
use PhpParser\Node\Name;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\Php\DummyParameter;
use PHPStan\Reflection\Php\ExtendedDummyParameter;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CallableType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\FloatType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ResourceType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPStan\Type\VoidType;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_map;
use function count;

class ParametersAcceptorSelectorTest extends PHPStanTestCase
{

	/**
	 * @return Generator<int,array{Type[], ParametersAcceptor[], bool, ParametersAcceptor}>
	 */
	public static function dataSelectFromTypes(): Generator
	{
		$reflectionProvider = self::createReflectionProvider();

		$arrayRandVariants = $reflectionProvider->getFunction(new Name('array_rand'), null)->getVariants();
		yield [
			[
				new ArrayType(new MixedType(), new MixedType()),
				new IntegerType(),
			],
			$arrayRandVariants,
			false,
			$arrayRandVariants[0],
		];

		yield [
			[
				new ArrayType(new MixedType(), new MixedType()),
			],
			$arrayRandVariants,
			false,
			$arrayRandVariants[1],
		];

		$datePeriodConstructorVariants = $reflectionProvider->getClass('DatePeriod')->getNativeMethod('__construct')->getVariants();
		yield [
			[
				new ObjectType(DateTimeInterface::class),
				new ObjectType(DateInterval::class),
				new IntegerType(),
				new IntegerType(),
			],
			$datePeriodConstructorVariants,
			false,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				TemplateTypeMap::createEmpty(),
				array_map(static fn ($parameter) => new ExtendedDummyParameter(
					$parameter->getName(),
					TemplateTypeHelper::resolveToBounds($parameter->getType()),
					$parameter->isOptional(),
					$parameter->passedByReference(),
					$parameter->isVariadic(),
					$parameter->getDefaultValue(),
					$parameter->getNativeType(),
					$parameter->getPhpDocType(),
					$parameter->getOutType(),
					$parameter->isImmediatelyInvokedCallable(),
					$parameter->getClosureThisType(),
					$parameter->getAttributes(),
					$parameter->getAllowedConstants(),
					$parameter->isPureUnlessCallableIsImpureParameter(),
					$parameter->isPureUnlessParameterPassedParameter(),
				), $datePeriodConstructorVariants[0]->getParameters()),
				false,
				new VoidType(),
				TemplateTypeVarianceMap::createEmpty(),
			),
		];
		yield [
			[
				new ObjectType(DateTimeInterface::class),
				new ObjectType(DateInterval::class),
				new ObjectType(DateTimeInterface::class),
				new IntegerType(),
			],
			$datePeriodConstructorVariants,
			false,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				TemplateTypeMap::createEmpty(),
				array_map(static fn ($parameter) => new ExtendedDummyParameter(
					$parameter->getName(),
					TemplateTypeHelper::resolveToBounds($parameter->getType()),
					$parameter->isOptional(),
					$parameter->passedByReference(),
					$parameter->isVariadic(),
					$parameter->getDefaultValue(),
					$parameter->getNativeType(),
					$parameter->getPhpDocType(),
					$parameter->getOutType(),
					$parameter->isImmediatelyInvokedCallable(),
					$parameter->getClosureThisType(),
					$parameter->getAttributes(),
					$parameter->getAllowedConstants(),
					$parameter->isPureUnlessCallableIsImpureParameter(),
					$parameter->isPureUnlessParameterPassedParameter(),
				), $datePeriodConstructorVariants[1]->getParameters()),
				false,
				new VoidType(),
				TemplateTypeVarianceMap::createEmpty(),
			),
		];
		yield [
			[
				new StringType(),
				new IntegerType(),
			],
			$datePeriodConstructorVariants,
			false,
			$datePeriodConstructorVariants[2],
		];

		$ibaseWaitEventVariants = $reflectionProvider->getFunction(new Name('ibase_wait_event'), null)->getVariants();
		yield [
			[
				new ResourceType(),
			],
			$ibaseWaitEventVariants,
			false,
			$ibaseWaitEventVariants[0],
		];
		yield [
			[
				new StringType(),
			],
			$ibaseWaitEventVariants,
			false,
			$ibaseWaitEventVariants[1],
		];
		yield [
			[
				new StringType(),
				new StringType(),
				new StringType(),
				new StringType(),
				new StringType(),
			],
			$ibaseWaitEventVariants,
			false,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new NativeParameterReflection(
						'link_identifier|event',
						false,
						new MixedType(),
						PassedByReference::createNo(),
						false,
						null,
					),
					new NativeParameterReflection(
						'event|args',
						true,
						new MixedType(),
						PassedByReference::createNo(),
						true,
						new NullType(),
					),
				],
				true,
				new StringType(),
			),
		];

		$strtokVariants = $reflectionProvider->getFunction(new Name('strtok'), null)->getVariants();
		yield [
			[],
			$strtokVariants,
			false,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new NativeParameterReflection(
						'str|token',
						false,
						new StringType(),
						PassedByReference::createNo(),
						false,
						null,
					),
					new NativeParameterReflection(
						'token',
						true,
						new StringType(),
						PassedByReference::createNo(),
						false,
						new NullType(),
					),
				],
				false,
				new UnionType([new IntersectionType([new StringType(), new AccessoryNonEmptyStringType()]), new ConstantBooleanType(false)]),
			),
		];
		yield [
			[
				new StringType(),
			],
			$strtokVariants,
			true,
			ParametersAcceptorSelector::combineAcceptors($strtokVariants),
		];

		$variadicVariants = [
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new NativeParameterReflection(
						'int',
						false,
						new IntegerType(),
						PassedByReference::createNo(),
						false,
						null,
					),
					new NativeParameterReflection(
						'intVariadic',
						true,
						new IntegerType(),
						PassedByReference::createNo(),
						true,
						null,
					),
				],
				true,
				new IntegerType(),
			),
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new NativeParameterReflection(
						'int',
						false,
						new IntegerType(),
						PassedByReference::createNo(),
						false,
						null,
					),
					new NativeParameterReflection(
						'floatVariadic',
						true,
						new FloatType(),
						PassedByReference::createNo(),
						true,
						null,
					),
				],
				true,
				new IntegerType(),
			),
		];

		yield [
			[
				new IntegerType(),
			],
			$variadicVariants,
			true,
			$variadicVariants[0],
		];

		yield [
			[
				new IntegerType(),
			],
			$variadicVariants,
			false,
			ParametersAcceptorSelector::combineAcceptors($variadicVariants),
		];

		$defaultValuesVariants1 = [
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						new ConstantIntegerType(1),
					),
				],
				false,
				new NullType(),
			),
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						new ConstantIntegerType(2),
					),
				],
				false,
				new NullType(),
			),
		];

		yield [
			[
				new IntegerType(),
			],
			$defaultValuesVariants1,
			true,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						new UnionType([
							new ConstantIntegerType(1),
							new ConstantIntegerType(2),
						]),
					),
				],
				false,
				new NullType(),
			),
		];

		$defaultValuesVariants2 = [
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						new ConstantIntegerType(1),
					),
				],
				false,
				new NullType(),
			),
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						null,
					),
				],
				false,
				new NullType(),
			),
		];

		yield [
			[
				new IntegerType(),
			],
			$defaultValuesVariants2,
			true,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new MixedType(),
						false,
						PassedByReference::createNo(),
						false,
						null,
					),
				],
				false,
				new NullType(),
			),
		];

		$genericVariants = [
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						TemplateTypeFactory::create(
							TemplateTypeScope::createWithFunction('a'),
							'T',
							null,
							TemplateTypeVariance::createInvariant(),
						),
						false,
						PassedByReference::createNo(),
						false,
						null,
					),
				],
				false,
				new NullType(),
			),
		];

		yield [
			[
				new IntegerType(),
			],
			$genericVariants,
			true,
			new FunctionVariant(
				TemplateTypeMap::createEmpty(),
				null,
				[
					new DummyParameter(
						'a',
						new IntegerType(),
						false,
						PassedByReference::createNo(),
						false,
						null,
					),
				],
				false,
				new NullType(),
			),
		];
	}

	/**
	 * @param Type[] $types
	 * @param ParametersAcceptor[] $variants
	 */
	#[DataProvider('dataSelectFromTypes')]
	public function testSelectFromTypes(
		array $types,
		array $variants,
		bool $unpack,
		ParametersAcceptor $expected,
	): void
	{
		$selectedAcceptor = ParametersAcceptorSelector::selectFromTypes($types, $variants, $unpack);
		$this->assertCount(count($expected->getParameters()), $selectedAcceptor->getParameters());
		foreach ($selectedAcceptor->getParameters() as $i => $parameter) {
			$expectedParameter = $expected->getParameters()[$i];
			$this->assertSame(
				$expectedParameter->getName(),
				$parameter->getName(),
			);
			$this->assertSame(
				$expectedParameter->isOptional(),
				$parameter->isOptional(),
			);
			$this->assertSame(
				$expectedParameter->getType()->describe(VerbosityLevel::precise()),
				$parameter->getType()->describe(VerbosityLevel::precise()),
			);
			$this->assertTrue(
				$expectedParameter->passedByReference()->equals($parameter->passedByReference()),
			);
			$this->assertSame(
				$expectedParameter->isVariadic(),
				$parameter->isVariadic(),
			);
			if ($expectedParameter->getDefaultValue() === null) {
				$this->assertNull($parameter->getDefaultValue());
			} else {
				$this->assertSame(
					$expectedParameter->getDefaultValue()->describe(VerbosityLevel::precise()),
					$parameter->getDefaultValue() !== null ? $parameter->getDefaultValue()->describe(VerbosityLevel::precise()) : null,
				);
			}
		}

		$this->assertSame(
			$expected->getReturnType()->describe(VerbosityLevel::precise()),
			$selectedAcceptor->getReturnType()->describe(VerbosityLevel::precise()),
		);
		$this->assertSame($expected->isVariadic(), $selectedAcceptor->isVariadic());
	}

	public function testCompatibleNullableCallablesKeepTheirIntersection(): void
	{
		BleedingEdgeToggle::withBleedingEdge(true, static function (): void {
			$specific = TypeCombinator::addNull(new CallableType([], new IntegerType(), false));
			$acceptors = [];
			foreach ([TypeCombinator::addNull(new CallableType()), $specific] as $type) {
				$parameter = new NativeParameterReflection('cb', false, $type, PassedByReference::createNo(), false, null);
				$acceptors[] = new FunctionVariant(TemplateTypeMap::createEmpty(), null, [$parameter], false, new VoidType());
			}

			$combined = ParametersAcceptorSelector::combineUnionMemberAcceptors($acceptors);
			self::assertTrue($specific->equals($combined->getParameters()[0]->getType()));
		});
	}

}
