<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<TypesAssignedToPropertiesRule>
 */
class TypesAssignedToPropertiesRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new TypesAssignedToPropertiesRule(
			new RuleLevelHelper(
				self::createReflectionProvider(),
				checkNullables: true,
				checkThisOnly: false,
				checkUnionTypes: true,
				checkExplicitMixed: false,
				checkImplicitMixed: false,
				checkBenevolentUnionTypes: false,
				discoveringSymbolsTip: true,
			),
			new PropertyReflectionFinder(checkUnionReceiverMembers: false, checkStaticAccessThroughStrings: false),
		);
	}

	public function testUnionReceiverGenericProperty(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-generic-property.php'], []);
	}

	public function testBug15998(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15998.php'], [
			[
				'Property Bug15998\\C::$items (array<int|null>) does not accept array<int|string|null>.',
				25,
			],
		]);
	}

	public function testBug16029(): void
	{
		$this->analyse([__DIR__ . '/data/bug-16029.php'], []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
