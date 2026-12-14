<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Php\PhpVersion;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use const PHP_VERSION_ID;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<AccessPropertiesInAssignRule>
 */
class AccessPropertiesInAssignRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$ruleLevelHelper = new RuleLevelHelper(
			$reflectionProvider,
			checkNullables: true,
			checkThisOnly: false,
			checkUnionTypes: true,
			checkExplicitMixed: false,
			checkImplicitMixed: false,
			checkBenevolentUnionTypes: false,
			discoveringSymbolsTip: true,
		);
		return new AccessPropertiesInAssignRule(
			new AccessPropertiesCheck(
				$reflectionProvider,
				$ruleLevelHelper,
				new PhpVersion(PHP_VERSION_ID),
				new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
				reportMagicProperties: true,
				checkDynamicProperties: true,
				checkUnionReceiverMembers: false,
			),
		);
	}

	public function testUnionMemberVisibility(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility.php'], [
			[
				'Access to protected property UnionMemberVisibilityProperties\\A|UnionMemberVisibilityProperties\\Z::$p.',
				52,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testUnionMemberVisibilitySet(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility-set.php'], []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
