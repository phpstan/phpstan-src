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
 * @extends RuleTestCase<PropertyHookAssertRule>
 */
class PropertyHookAssertRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new PropertyHookAssertRule(new AssertRuleHelper(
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
		));
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/property-assert.php'], [
			[
				'PHPDoc tag @phpstan-assert-if-true above get hook of property PropertyAssert\\Foo::$nonBool requires type bool, string given.',
				24,
			],
			[
				'PHPDoc tag @phpstan-assert-if-false above get hook of property PropertyAssert\\Foo::$nullableBool requires type bool, bool|null given.',
				32,
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above get hook of property PropertyAssert\\Foo::$nullableBool requires type bool, bool|null given.',
				32,
			],
			[
				'Assert references unknown $this->unknown.',
				49,
			],
			[
				'Assert references unknown parameter $name.',
				54,
			],
			[
				'Asserted type string|null for $this->name with type string|null does not narrow down the type.',
				59,
			],
			[
				'Asserted type int for $this->name with type string|null can never happen.',
				64,
			],
			[
				'PHPDoc tag @phpstan-assert above set hook of property PropertyAssert\\Foo::$setHook is not supported.',
				73,
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above set hook of property PropertyAssert\\Foo::$setHook is not supported.',
				73,
			],
			[
				'Assert references unknown $this->unknown.',
				92,
			],
		]);
	}

}
