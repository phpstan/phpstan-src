<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<ClassConstantRule>
 */
class ClassConstantRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		$ruleLevelHelper = new RuleLevelHelper(
			$reflectionProvider,
			checkNullables: true,
			checkThisOnly: false,
			checkUnionTypes: true,
			checkExplicitMixed: true,
			checkImplicitMixed: true,
			checkBenevolentUnionTypes: false,
			discoveringSymbolsTip: true,
		);
		return new ClassConstantRule(
			$reflectionProvider,
			$ruleLevelHelper,
			new ClassNameCheck(
				new ClassCaseSensitivityCheck($reflectionProvider, checkInternalClassCaseSensitivity: true, checkImportedClassNameCase: false),
				new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
				$reflectionProvider,
				$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
			),
			new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
			checkStaticAccessThroughStrings: false,
			checkUnionReceiverMembers: false,
		);
	}

	public function testClassNameString(): void
	{
		$this->analyse([__DIR__ . '/data/class-constant-class-name-string.php'], []);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testBug12387(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12387.php'], []);
	}

	public function testUnionMemberVisibility(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility.php'], []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
