<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Reflection\AdditionalConstructorsExtension;
use PHPStan\Reflection\ConstructorsHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_merge;

/**
 * @extends RuleTestCase<MissingReadOnlyByPhpDocPropertyAssignRule>
 */
class MissingReadOnlyByPhpDocPropertyAssignRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new MissingReadOnlyByPhpDocPropertyAssignRule(
			new ConstructorsHelper(
				self::getContainer()->getExtensionsCollection(AdditionalConstructorsExtension::class),
				[
					'MissingReadOnlyPropertyAssignPhpDoc\\TestCase::setUp',
				],
			),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_merge(
			parent::getAdditionalConfigFiles(),
			[
				__DIR__ . '/missing-readonly-by-phpdoc-property-assign-rule.neon',
			],
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/missing-readonly-property-assign-phpdoc.php'], [
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\Foo has an uninitialized @readonly property $unassigned. Assign it in the constructor.',
				16,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\Foo has an uninitialized @readonly property $unassigned2. Assign it in the constructor.',
				19,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\Foo::$readBeforeAssigned.',
				36,
			],
			[
				'@readonly property MissingReadOnlyPropertyAssignPhpDoc\Foo::$doubleAssigned is already assigned.',
				40,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\BarDoubleAssignInSetter has an uninitialized @readonly property $foo. Assign it in the constructor.',
				57,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\AssignOp has an uninitialized @readonly property $foo. Assign it in the constructor.',
				85,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\AssignOp::$foo.',
				92,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\AssignOp::$bar.',
				94,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\Immutable has an uninitialized @readonly property $unassigned. Assign it in the constructor.',
				119,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\Immutable has an uninitialized @readonly property $unassigned2. Assign it in the constructor.',
				121,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\Immutable::$readBeforeAssigned.',
				131,
			],
			[
				'@readonly property MissingReadOnlyPropertyAssignPhpDoc\Immutable::$doubleAssigned is already assigned.',
				135,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\FooTraitClass has an uninitialized @readonly property $unassigned. Assign it in the constructor.',
				156,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\FooTraitClass has an uninitialized @readonly property $unassigned2. Assign it in the constructor.',
				159,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\FooTraitClass::$readBeforeAssigned.',
				188,
			],
			[
				'@readonly property MissingReadOnlyPropertyAssignPhpDoc\FooTraitClass::$doubleAssigned is already assigned.',
				192,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\A has an uninitialized @readonly property $a. Assign it in the constructor.',
				233,
			],
			[
				'Class MissingReadOnlyPropertyAssignPhpDoc\B has an uninitialized @readonly property $b. Assign it in the constructor.',
				240,
			],
			[
				'Access to an uninitialized @readonly property MissingReadOnlyPropertyAssignPhpDoc\B::$b.',
				244,
			],
			[
				'@readonly property MissingReadOnlyPropertyAssignPhpDoc\C::$c is already assigned.',
				257,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testRuleIgnoresNativeReadonly(): void
	{
		$this->analyse([__DIR__ . '/data/missing-readonly-property-assign-phpdoc-and-native.php'], []);
	}

	public function testBug13856(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13856-phpdoc.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14983(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14983-phpdoc.php'], [
			[
				'Class Bug14983PhpDoc\UninitializedFromTrait has an uninitialized @readonly property $property. Assign it in the constructor.',
				9,
			],
		]);
	}

	public function testBug15886(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15886-readonly-phpdoc.php'], []);
	}

}
