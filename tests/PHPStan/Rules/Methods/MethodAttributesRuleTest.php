<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\Api\ApiRuleHelper;
use PHPStan\Rules\AttributesCheck;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NullsafeCheck;
use PHPStan\Rules\ParameterClosureTypeHelper;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @extends RuleTestCase<MethodAttributesRule>
 */
class MethodAttributesRuleTest extends RuleTestCase
{

	private bool $checkImportedClassNameCase = false;

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new MethodAttributesRule(
			new AttributesCheck(
				$reflectionProvider,
				new FunctionCallParametersCheck(
					new RuleLevelHelper(
						$reflectionProvider,
						checkNullables: true,
						checkThisOnly: false,
						checkUnionTypes: true,
						checkExplicitMixed: false,
						checkImplicitMixed: false,
						checkBenevolentUnionTypes: false,
						discoveringSymbolsTip: true,
					),
					new NullsafeCheck(),
					new UnresolvableTypeHelper(),
					new PropertyReflectionFinder(checkUnionReceiverMembers: true, checkStaticAccessThroughStrings: true),
					$reflectionProvider,
					self::getContainer()->getByType(ParameterClosureTypeHelper::class),
					checkArgumentTypes: true,
					checkArgumentsPassedByReference: true,
					checkExtraArguments: true,
					checkMissingTypehints: true,
				),
				new ClassNameCheck(
					new ClassCaseSensitivityCheck(
						$reflectionProvider,
						checkInternalClassCaseSensitivity: false,
						checkImportedClassNameCase: $this->checkImportedClassNameCase,
					),
					new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
					$reflectionProvider,
					$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
				),
				new ApiRuleHelper(),
				deprecationRulesInstalled: true,
			),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/method-attributes.php'], [
			[
				'Attribute class MethodAttributes\Foo does not have the method target.',
				26,
			],
		]);
	}

	public function testBug5898(): void
	{
		$this->analyse([__DIR__ . '/data/bug-5898.php'], []);
	}

	public function testDeprecatedAttribute(): void
	{
		$this->analyse([__DIR__ . '/data/deprecated-attribute.php'], []);
	}

	public static function dataBug12827(): array
	{
		return [
			[true],
			[false],
		];
	}

	#[DataProvider('dataBug12827')]
	public function testBug12827(bool $checkImportedClassNameCase): void
	{
		$this->checkImportedClassNameCase = $checkImportedClassNameCase;

		$expectedErrors = [];
		if ($checkImportedClassNameCase) {
			$expectedErrors[] = [
				'Class Bug12827\Post referenced with incorrect case: Bug12827\POST.',
				12,
			];
		}

		$this->analyse([__DIR__ . '/data/bug-12827.php'], $expectedErrors);
	}

}
