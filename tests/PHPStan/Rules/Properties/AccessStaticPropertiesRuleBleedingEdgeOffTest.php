<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Php\PhpVersion;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use const PHP_VERSION_ID;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<AccessStaticPropertiesRule>
 */
class AccessStaticPropertiesRuleBleedingEdgeOffTest extends RuleTestCase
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
		return new AccessStaticPropertiesRule(
			new AccessStaticPropertiesCheck(
				$reflectionProvider,
				$ruleLevelHelper,
				new ClassNameCheck(
					new ClassCaseSensitivityCheck($reflectionProvider, true, true),
					new ClassForbiddenNameCheck(self::getContainer()->getExtensionsCollection(ForbiddenClassNameExtension::class)),
					$reflectionProvider,
					self::getContainer()->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
				),
				new PhpVersion(PHP_VERSION_ID),
				new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
				discoveringSymbolsTip: true,
				checkStaticAccessThroughStrings: false,
				checkUnionReceiverMembers: false,
			),
		);
	}

	public function testBug15787(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15787.php'], [
			[
				'Access to an undefined static property Bug15787\\Foo::$missing.',
				25,
			],
		]);
	}

	public function testUnionMemberVisibility(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility.php'], [
			[
				'Access to protected property $sp of class UnionMemberVisibilityProperties\\A.',
				53,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
