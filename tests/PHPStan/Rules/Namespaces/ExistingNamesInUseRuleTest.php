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
 * @extends RuleTestCase<ExistingNamesInUseRule>
 */
class ExistingNamesInUseRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new ExistingNamesInUseRule(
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
		$this->analyse([__DIR__ . '/data/uses.php'], [
			[
				'Used function Uses\bar not found.',
				7,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Used constant Uses\OTHER_CONSTANT not found.',
				8,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Function Uses\foo used with incorrect case: Uses\Foo.',
				9,
			],
			[
				'Interface Uses\Lorem referenced with incorrect case: Uses\LOREM.',
				10,
			],
			[
				'Class DateTime referenced with incorrect case: DATETIME.',
				11,
			],
		]);
	}

	public function testBug14617UseFunctionAlias(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14617-use-function-alias.php'], []);
	}

	public function testPhpstanInternalClass(): void
	{
		$tip = 'This is most likely unintentional. Did you mean to type \PrefixedRuntimeException?';

		$this->analyse([__DIR__ . '/../Classes/data/phpstan-internal-class.php'], [
			[
				'Referencing prefixed PHPStan class: _PHPStan_156ee64ba\PrefixedRuntimeException.',
				14,
				$tip,
			],
		]);
	}

	public function testFixFunctionNameCase(): void
	{
		require_once __DIR__ . '/data/uses-defined.php';
		$this->fix(__DIR__ . '/data/fix-use-function-name-case.php', __DIR__ . '/data/fix-use-function-name-case.php.fixed');
	}

}
