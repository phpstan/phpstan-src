<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<FunctionAssertRule>
 */
class FunctionAssertRuleTest extends RuleTestCase
{

	private bool $checkAssertTagsCompatibility = false;

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new FunctionAssertRule(new AssertRuleHelper(
			$reflectionProvider,
			new UnresolvableTypeHelper(),
			new ClassNameCheck(
				new ClassCaseSensitivityCheck($reflectionProvider, true, true),
				new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
				$reflectionProvider,
				$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
			),
			new MissingTypehintCheck(true, [], true),
			new GenericObjectTypeCheck(),
			true,
			true,
		), $this->checkAssertTagsCompatibility);
	}

	public function testRule(): void
	{
		require_once __DIR__ . '/data/function-assert.php';
		$this->analyse([__DIR__ . '/data/function-assert.php'], [
			[
				'Asserted type int for $i with type int does not narrow down the type.',
				8,
			],
			[
				'Asserted type int for $i with type int does not narrow down the type.',
				17,
			],
			[
				'Asserted type int for $i with type int does not narrow down the type.',
				26,
			],
			[
				'Asserted type int|string for $i with type int does not narrow down the type.',
				42,
			],
			[
				'Asserted type string for $i with type int can never happen.',
				49,
			],
			[
				'Assert references unknown parameter $j.',
				56,
			],
			[
				'Asserted negated type int for $i with type int can never happen.',
				63,
			],
			[
				'Asserted negated type string for $i with type int does not narrow down the type.',
				70,
			],
			[
				'PHPDoc tag @phpstan-assert for $array has no value type specified in iterable type list.',
				88,
				'See: https://phpstan.org/blog/solving-phpstan-no-value-type-specified-in-iterable-type',
			],
		]);
	}

	public function testBug12801(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12801.php'], [
			[
				'Asserted type int for $data with type int does not narrow down the type.',
				39,
			],
			[
				'Asserted type int for $data with type string can never happen.',
				51,
			],
			[
				'Asserted type int for $data with type int does not narrow down the type.',
				61,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBoolReturnType(): void
	{
		$this->checkAssertTagsCompatibility = true;
		$this->analyse([__DIR__ . '/data/function-assert-bool-return.php'], [
			[
				'PHPDoc tag @phpstan-assert-if-true above function FunctionAssertBoolReturn\\returnsInt() requires return type bool, int given.',
				12,
			],
		]);
	}

}
