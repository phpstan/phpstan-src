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
use PHPStan\Type\FileTypeMapper;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<PropertyAssertRule>
 */
class PropertyAssertRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();
		return new PropertyAssertRule(new AssertRuleHelper(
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
		), $container->getByType(FileTypeMapper::class));
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/property-assert.php'], [
			[
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$nonBool requires type bool, string given.',
				23,
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$nullableBool requires type bool, bool|null given.',
				31,
			],
			[
				'PHPDoc tag @phpstan-assert-if-false above property PropertyAssert\\Foo::$nullableBool requires type bool, bool|null given.',
				31,
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$plain is supported only on properties with a get hook.',
				36,
			],
			[
				'Assert references unknown $this->unknown.',
				39,
			],
			[
				'Assert references unknown parameter $name.',
				44,
			],
			[
				'Asserted type string|null for $this->name with type string|null does not narrow down the type.',
				49,
			],
			[
				'Asserted type int for $this->name with type string|null can never happen.',
				53,
			],
		]);
	}

}
