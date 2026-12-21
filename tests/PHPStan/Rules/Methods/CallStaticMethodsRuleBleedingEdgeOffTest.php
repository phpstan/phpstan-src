<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\NullsafeCheck;
use PHPStan\Rules\ParameterClosureTypeHelper;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<CallStaticMethodsRule>
 */
class CallStaticMethodsRuleBleedingEdgeOffTest extends RuleTestCase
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
		$container = self::getContainer();
		return new CallStaticMethodsRule(
			new StaticMethodCallCheck(
				$reflectionProvider,
				$ruleLevelHelper,
				new ClassNameCheck(
					new ClassCaseSensitivityCheck(
						$reflectionProvider,
						checkInternalClassCaseSensitivity: true,
						checkImportedClassNameCase: true,
					),
					new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
					$reflectionProvider,
					$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
				),
				checkFunctionNameCase: true,
				discoveringSymbolsTip: true,
				reportMagicMethods: true,
				checkStaticAccessThroughStrings: false,
				checkUnionReceiverMembers: false,
			),
			new FunctionCallParametersCheck(
				$ruleLevelHelper,
				new NullsafeCheck(),
				new UnresolvableTypeHelper(),
				new PropertyReflectionFinder(checkUnionReceiverMembers: false, checkStaticAccessThroughStrings: false),
				$reflectionProvider,
				self::getContainer()->getByType(ParameterClosureTypeHelper::class),
				checkArgumentTypes: true,
				checkArgumentsPassedByReference: true,
				checkExtraArguments: true,
				checkMissingTypehints: true,
			),
			new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
			checkUnionReceiverMembers: false,
		);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testUnionReceiverMembers(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-members-off.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug11353(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11353.php'], []);
	}

	public function testBug11353Variants(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11353-variants.php'], []);
	}

	public function testBug14684(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14684.php', __DIR__ . '/data/bug-14684-final.php'], []);
	}

	public function testMethodExists(): void
	{
		$this->analyse([__DIR__ . '/data/static-call-method-exists.php'], [
			[
				'Static call to instance method stdClass::methodPost().',
				39,
			],
			[
				'Static call to instance method StaticCallMethodExists\\WithInit::init().',
				47,
			],
			[
				'Static call to instance method StaticCallMethodExists\\WithInstanceInit::init().',
				55,
			],
		]);
	}

	public function testMethodExistsOnUnion(): void
	{
		$this->analyse([__DIR__ . '/data/static-call-method-exists-union.php'], []);
	}

	public function testUnionMemberVisibility(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility.php'], [
			[
				'Call to private static method s() of class UnionMemberVisibilityMethods\\A.',
				62,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
