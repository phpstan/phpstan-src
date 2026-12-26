<?php declare(strict_types = 1);

namespace PHPStan\Rules\Namespaces;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ExistingNamesInGroupUseRule>
 */
class ExistingNamesInGroupUseRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new ExistingNamesInGroupUseRule(
			$reflectionProvider,
			new ClassNameCheck(
				new ClassCaseSensitivityCheck($reflectionProvider, true, true),
				new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
				$reflectionProvider,
				$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
			),
			true,
			true,
		);
	}

	public function testRule(): void
	{
		require_once __DIR__ . '/data/uses-defined.php';
		$this->analyse([__DIR__ . '/data/group-uses.php'], [
			[
				'Function Uses\foo used with incorrect case: Uses\Foo.',
				6,
			],
			[
				'Used function Uses\baz not found.',
				7,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Interface Uses\Lorem referenced with incorrect case: Uses\LOREM.',
				11,
			],
			[
				'Function Uses\foo used with incorrect case: Uses\Foo.',
				13,
			],
			[
				'Used constant Uses\OTHER_CONSTANT not found.',
				15,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
		]);
	}

	public function testBug14617UseFunctionGroupAlias(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14617-use-function-group-alias.php'], []);
	}

	public function testFixFunctionNameCase(): void
	{
		require_once __DIR__ . '/data/uses-defined.php';
		$this->fix(__DIR__ . '/data/fix-group-use-function-name-case.php', __DIR__ . '/data/fix-group-use-function-name-case.php.fixed');
	}

}
