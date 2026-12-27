<?php declare(strict_types = 1);

namespace PHPStan\Rules\Variables;

use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Comparison\ConstantConditionInTraitRule;
use PHPStan\Rules\IssetCheck;
use PHPStan\Rules\Properties\PropertyDescriptor;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class EmptyRuleTest extends RuleTestCase
{

	private bool $treatPhpDocTypesAsCertain;

	protected function getRule(): Rule
	{
		// @phpstan-ignore argument.type
		return new CompositeRule([
			new EmptyRule(
				new IssetCheck(
					new PropertyDescriptor(),
					true,
					$this->treatPhpDocTypesAsCertain,
				),
				self::getContainer()->getByType(ConstantConditionInTraitHelper::class),
			),
			new ConstantConditionInTraitRule(),
		]);
	}

	protected function shouldTreatPhpDocTypesAsCertain(): bool
	{
		return $this->treatPhpDocTypesAsCertain;
	}

	public function testRule(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/empty-rule.php'], [
			[
				'Offset \'nonexistent\' on array{2: bool, 3: false, 4: true}|array{bool, false, bool, false, true} in empty() does not exist.',
				22,
			],
			[
				'Offset 3 on array{2: bool, 3: false, 4: true}|array{bool, false, bool, false, true} in empty() always exists and is always falsy.',
				24,
			],
			[
				'Offset 4 on array{2: bool, 3: false, 4: true}|array{bool, false, bool, false, true} in empty() always exists and is not falsy.',
				25,
			],
			[
				'Offset 0 on array{\'\', \'0\', \'foo\', \'\'|\'foo\'} in empty() always exists and is always falsy.',
				36,
			],
			[
				'Offset 1 on array{\'\', \'0\', \'foo\', \'\'|\'foo\'} in empty() always exists and is always falsy.',
				37,
			],
			[
				'Offset 2 on array{\'\', \'0\', \'foo\', \'\'|\'foo\'} in empty() always exists and is not falsy.',
				38,
			],
			[
				'Variable $a in empty() is never defined.',
				44,
			],
			[
				'Variable $b in empty() always exists and is not falsy.',
				47,
			],
		]);
	}

	public function testBug970(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-970.php'], [
			[
				'Variable $ar in empty() is never defined.',
				9,
			],
		]);
	}

	public function testBug6974(): void
	{
		$this->treatPhpDocTypesAsCertain = false;
		$this->analyse([__DIR__ . '/data/bug-6974.php'], [
			[
				'Variable $a in empty() always exists and is always falsy.',
				12,
			],
		]);
	}

	public function testBug6974TreatPhpDocTypesAsCertain(): void
	{
		$this->treatPhpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/data/bug-6974.php'], [
			[
				'Variable $a in empty() always exists and is always falsy.',
				12,
			],
			[
				'Variable $a in empty() always exists and is not falsy.',
				30,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug7109(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/../Properties/data/bug-7109.php'], [
			[
				'Using nullsafe property access "?->aaa" in empty() is unnecessary. Use -> instead.',
				19,
			],
			[
				'Using nullsafe property access "?->aaa" in empty() is unnecessary. Use -> instead.',
				30,
			],
			[
				'Using nullsafe property access "?->aaa" in empty() is unnecessary. Use -> instead.',
				42,
			],
			[
				'Using nullsafe property access "?->notFalsy" in empty() is unnecessary. Use -> instead.',
				54,
			],
			[
				'Expression in empty() is not falsy.',
				59,
			],
			[
				'Using nullsafe property access "?->aaa" in empty() is unnecessary. Use -> instead.',
				68,
			],
			[
				'Using nullsafe property access "?->(Expression)" in empty() is unnecessary. Use -> instead.',
				75,
			],
		]);
	}

	public function testBug7318(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/../Properties/data/bug-7318.php'], []);
	}

	public function testBug7424(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-7424.php'], []);
	}

	public function testBug7724(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-7724.php'], []);
	}

	public function testBug7199(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-7199.php'], []);
	}

	public function testBug9126(): void
	{
		$this->treatPhpDocTypesAsCertain = false;

		$this->analyse([__DIR__ . '/data/bug-9126.php'], []);
	}

	public static function dataBug9403(): iterable
	{
		yield [true];
		yield [false];
	}

	#[DataProvider('dataBug9403')]
	public function testBug9403(bool $treatPhpDocTypesAsCertain): void
	{
		$this->treatPhpDocTypesAsCertain = $treatPhpDocTypesAsCertain;

		$this->analyse([__DIR__ . '/data/bug-9403.php'], []);
	}

	public function testBug12658(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-12658.php'], []);
	}

	public function testBug10367(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-10367.php'], []);
	}

	public function testBug11284(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-11284.php'], []);
	}

	public function testBug7806(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-7806.php'], []);
	}

	public function testBug14393(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-14393.php'], [
			[
				'Variable $undefinedVar in empty() is never defined.',
				166,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testIssetAfterRememberedConstructor(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/isset-after-remembered-constructor.php'], [
			[
				'Property IssetOrCoalesceOnNonNullableInitializedProperty\MoreEmptyCases::$false in empty() is always falsy and initialized.',
				93,
			],
			[
				'Property IssetOrCoalesceOnNonNullableInitializedProperty\MoreEmptyCases::$true in empty() is not falsy nor uninitialized.',
				95,
			],
		]);
	}

	public function testNullCoalesceAssignRightSideScope(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/null-coalesce-assign-right-side-scope.php'], []);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testPropertyInitializationCustomSerialization(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/property-initialization-custom-serialization.php'], [
			[
				'Property PropertyInitializationCustomSerialization\NoSerialization::$true in empty() is not falsy nor uninitialized.',
				23,
			],
			[
				'Property PropertyInitializationCustomSerialization\OnlyWakeup::$true in empty() is not falsy nor uninitialized.',
				44,
			],
		]);
	}

	public function testInTrait(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/isset-in-trait.php'], [
			[
				'Property IssetInTrait\FirstNonNullableProperty::$k (int<1, max>) in empty() is not falsy.',
				84,
			],
			[
				'Property IssetInTrait\SecondNonNullableProperty::$k (int<1, max>) in empty() is not falsy.',
				84,
			],
			[
				'Variable $s in empty() always exists and is not falsy.',
				121,
			],
		]);
	}

	public function testBug10783(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/bug-10783.php'], []);
	}

	public function testBug10666(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-10666.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testOffsetReadAsNull(): void
	{
		$this->treatPhpDocTypesAsCertain = true;

		$this->analyse([__DIR__ . '/data/offset-read-as-null.php'], [
			[
				"Offset 'a' on non-empty-array<string, non-falsy-string> in empty() always exists and is not falsy.",
				86,
			],
			[
				'Offset string on non-empty-array<string, non-falsy-string> in empty() always exists and is not falsy.',
				100,
			],
		]);
	}

}
