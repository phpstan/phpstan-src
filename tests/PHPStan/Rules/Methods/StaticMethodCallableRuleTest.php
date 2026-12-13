<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<StaticMethodCallableRule>
 */
class StaticMethodCallableRuleTest extends RuleTestCase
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
		return new StaticMethodCallableRule(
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
			),
			self::getContainer()->getByType(FunctionCallParametersCheck::class),
		);
	}

	#[RequiresPhp('< 8.1.0')]
	public function testNotSupportedOnOlderVersions(): void
	{
		$this->analyse([__DIR__ . '/data/static-method-callable-not-supported.php'], [
			[
				'First-class callables are supported only on PHP 8.1 and later.',
				10,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/static-method-callable.php'], [
			[
				'Call to static method StaticMethodCallable\Foo::doFoo() with incorrect case: dofoo',
				11,
			],
			[
				'Call to static method doFoo() on an unknown class StaticMethodCallable\Nonexistent.',
				12,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Call to an undefined static method StaticMethodCallable\Foo::nonexistent().',
				13,
			],
			[
				'Static call to instance method StaticMethodCallable\Foo::doBar().',
				14,
			],
			[
				'Call to private static method doBar() of class StaticMethodCallable\Bar.',
				15,
			],
			[
				'Cannot call abstract static method StaticMethodCallable\Bar::doBaz().',
				16,
			],
			[
				'Call to static method doFoo() on an unknown class StaticMethodCallable\Nonexistent.',
				21,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Cannot call static method doFoo() on int.',
				22,
			],
			[
				'Cannot call abstract method StaticMethodCallable\\AbstractParent::doFoo().',
				88,
			],
		]);
	}

	public function testBug8752(): void
	{
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-8752.php'], []);
	}

	public function testCallsOnGenericClassString(): void
	{
		$this->analyse([__DIR__ . '/../Comparison/data/impossible-method-exists-on-generic-class-string.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPartialFunctionApplication(): void
	{
		$errors = [];
		if (PHP_VERSION_ID < 80600) {
			$errors = [
				[
					'Partial function application is supported only on PHP 8.6 and later.',
					21,
				],
			];
		}

		$this->analyse([__DIR__ . '/data/method-partial-function-application.php'], $errors);
	}

	#[RequiresPhp('>= 8.6.0')]
	public function testPartialFunctionApplicationArguments(): void
	{
		$this->analyse([__DIR__ . '/data/partial-function-application-method-arguments.php'], [
			[
				'Static method PartialFunctionApplicationMethodArguments\\Foo::doStatic() partially applied with 3 arguments, 1-2 required.',
				31,
			],
			[
				'Missing parameter $a (int) in partial application of static method PartialFunctionApplicationMethodArguments\\Foo::doStatic().',
				32,
			],
			[
				'Argument for parameter $a has already been passed.',
				33,
			],
			[
				'Variadic placeholder must be last.',
				44,
			],
			[
				'Cannot combine partial application and unpacking.',
				45,
			],
			[
				'Cannot use named placeholder for unknown or variadic parameter $y.',
				73,
			],
			[
				'Variadic placeholder may only appear once.',
				79,
			],
		]);
	}

	public function testConditionallyExecutedCode(): void
	{
		$errors = [
			[
				'First-class callables are supported only on PHP 8.1 and later.',
				19,
			],
		];
		if (PHP_VERSION_ID < 80100) {
			$errors[] = [
				'First-class callables are supported only on PHP 8.1 and later.',
				22,
			];
		}

		$this->analyse([__DIR__ . '/data/static-method-callable-php-versions.php'], $errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testCallOnConcreteClass(): void
	{
		$this->analyse([__DIR__ . '/data/call-on-concrete-class.php'], [
			[
				'Call to static method CallOnConcreteClass\\Factory::make() on abstract class CallOnConcreteClass\\Factory.',
				75,
				'The method is tagged @phpstan-call-on-concrete-class. Call it on a concrete subclass.',
			],
			[
				'Call to static method CallOnConcreteClass\\Factory::make() on abstract class CallOnConcreteClass\\Factory.',
				119,
				'The method is tagged @phpstan-call-on-concrete-class. Call it on a concrete subclass.',
			],
		]);
	}

}
