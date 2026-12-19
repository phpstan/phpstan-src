<?php declare(strict_types = 1);

namespace PHPStan\Type\Combinator;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CallableType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;

class OversizedArrayWideningTest extends PHPStanTestCase
{

	public function testWidenUnionWithPossiblyEmptyGeneralArray(): void
	{
		$union = new UnionType([
			new ConstantArrayType([new ConstantStringType('key')], [new IntegerType()]),
			new ArrayType(new IntegerType(), new IntegerType()),
		]);

		$members = (new OversizedArrayWidening())->apply([$union]);
		$this->assertTrue(TypeCombinator::union(...$members)->isSuperTypeOf(new ConstantArrayType([], []))->yes());
	}

	public function testWidenAllOptionalShapesPreservesEmptyPossibilityAndListness(): void
	{
		$optionalLists = [];
		foreach ([6, 7, 8] as $s => $length) {
			$keys = [];
			$values = [];
			$optionalKeys = [];
			for ($i = 0; $i < $length; $i++) {
				$keys[] = new ConstantIntegerType($i);
				$values[] = new ConstantStringType('v' . $s);
				$optionalKeys[] = $i;
			}
			$optionalLists[] = new ConstantArrayType($keys, $values, [$length], $optionalKeys, TrinaryLogic::createYes());
		}

		$widenedList = TypeCombinator::widen(TypeCombinator::union(...$optionalLists));
		$this->assertSame(
			"array{}|(non-empty-list<'v0'|'v1'|'v2'>&oversized-array)",
			$widenedList->describe(VerbosityLevel::precise()),
		);

		$optionalNonLists = [];
		$nonEmptyOptionalNonLists = [];
		$hasOffsetOptionalNonLists = [];
		for ($length = 1; $length <= 17; $length++) {
			$keys = [];
			$values = [];
			$optionalKeys = [];
			for ($i = 0; $i < $length; $i++) {
				$keys[] = new ConstantIntegerType($i);
				$values[] = new ConstantStringType('v' . $length);
				$optionalKeys[] = $i;
			}
			$nonListShape = new ConstantArrayType($keys, $values, [$length], $optionalKeys, TrinaryLogic::createMaybe());
			$optionalNonLists[] = $nonListShape;
			$nonEmptyOptionalNonLists[] = TypeCombinator::intersect($nonListShape, new NonEmptyArrayType());
			$hasOffsetOptionalNonLists[] = TypeCombinator::intersect($nonListShape, new HasOffsetType(new ConstantIntegerType(0)));
		}

		$widenedNonList = TypeCombinator::widen(TypeCombinator::union(...$optionalNonLists));
		$this->assertSame(
			"array{}|(non-empty-array<0|1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16, 'v1'|'v10'|'v11'|'v12'|'v13'|'v14'|'v15'|'v16'|'v17'|'v2'|'v3'|'v4'|'v5'|'v6'|'v7'|'v8'|'v9'>&oversized-array)",
			$widenedNonList->describe(VerbosityLevel::precise()),
		);

		$widenedNonEmpty = TypeCombinator::widen(TypeCombinator::union(...$nonEmptyOptionalNonLists));
		$this->assertSame(
			"non-empty-array<0|1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16, 'v1'|'v10'|'v11'|'v12'|'v13'|'v14'|'v15'|'v16'|'v17'|'v2'|'v3'|'v4'|'v5'|'v6'|'v7'|'v8'|'v9'>&oversized-array",
			$widenedNonEmpty->describe(VerbosityLevel::precise()),
		);

		$widenedHasOffset = TypeCombinator::widen(TypeCombinator::union(...$hasOffsetOptionalNonLists));
		$this->assertTrue($widenedHasOffset->isIterableAtLeastOnce()->yes());
		$this->assertTrue($widenedHasOffset->isSuperTypeOf(new ConstantArrayType([], []))->no());

		$mixedNonEmptyAndOptional = $nonEmptyOptionalNonLists;
		$mixedNonEmptyAndOptional[0] = $optionalNonLists[0];
		$widenedMixed = TypeCombinator::widen(TypeCombinator::union(...$mixedNonEmptyAndOptional));
		$this->assertTrue($widenedMixed->isSuperTypeOf(new ConstantArrayType([], []))->yes());
	}

	public function testWidenAllOptionalShapesWithNonDegradingMemberAndTemplates(): void
	{
		$emptyArray = new ConstantArrayType([], []);

		$optionalShapes = [];
		$requiredShapes = [];
		for ($i = 0; $i < 17; $i++) {
			$optionalShapes[] = new ConstantArrayType(
				[new ConstantStringType('k' . $i)],
				[new IntegerType()],
				[0],
				[0],
			);
			$requiredShapes[] = new ConstantArrayType(
				[new ConstantStringType('r' . $i)],
				[new IntegerType()],
			);
		}

		// $eachIsOversized === false with an oversized member: must keep array{} without array{}&oversized-array
		$callableArray = new IntersectionType([new ArrayType(new MixedType(), new MixedType()), new CallableType()]);
		$oversizedShape = new IntersectionType([
			new ConstantArrayType([new ConstantStringType('x')], [new IntegerType()]),
			new OversizedArrayType(),
		]);
		foreach ([false, true] as $bleedingEdge) {
			$widenedWithCallable = BleedingEdgeToggle::withBleedingEdge($bleedingEdge, static function () use ($callableArray, $oversizedShape, $optionalShapes): Type {
				TypeCombinator::clearCache();
				try {
					return TypeCombinator::widen(
						TypeCombinator::union($callableArray, $oversizedShape, ...$optionalShapes),
					);
				} finally {
					TypeCombinator::clearCache();
				}
			});
			$this->assertTrue($widenedWithCallable->isSuperTypeOf($emptyArray)->yes());
			$this->assertStringNotContainsString('array{}&oversized-array', $widenedWithCallable->describe(VerbosityLevel::precise()));
		}

		// TemplateUnionType `T of (array{}|array{a: int})` widened with >16 non-empty shapes must keep array{}
		$scope = TemplateTypeScope::createWithFunction('testWidenTemplates');
		$templateUnion = TemplateTypeFactory::create(
			$scope,
			'T',
			new UnionType([$emptyArray, new ConstantArrayType([new ConstantStringType('a')], [new IntegerType()])]),
			TemplateTypeVariance::createInvariant(),
		);
		$widenedWithTemplateUnion = TypeCombinator::widen(
			TypeCombinator::union($templateUnion, ...$requiredShapes),
		);
		$this->assertTrue($widenedWithTemplateUnion->isSuperTypeOf($emptyArray)->yes());

		// TemplateType wrapping an all-optional shape merged as general array value alongside >16 required shapes must keep array{}
		$templateOptional = TemplateTypeFactory::create(
			$scope,
			'U',
			new ConstantArrayType([new ConstantStringType('opt')], [new IntegerType()], [0], [0]),
			TemplateTypeVariance::createInvariant(),
		);
		$outerArrays = [new ArrayType(new IntegerType(), $templateOptional)];
		foreach ($requiredShapes as $shape) {
			$outerArrays[] = new ArrayType(new IntegerType(), $shape);
		}
		$mergedOuter = TypeCombinator::union(...$outerArrays);
		$this->assertTrue($mergedOuter->getIterableValueType()->isSuperTypeOf($emptyArray)->yes());
	}

}
