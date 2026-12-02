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
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$plain is not supported.',
				36,
			],
			[
				'PHPDoc tag @phpstan-assert above property PropertyAssert\\Foo::$aboveProperty is not supported.',
				43,
				'Put it above the get hook instead.',
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$aboveProperty is not supported.',
				43,
				'Put it above the get hook instead.',
			],
			[
				'PHPDoc tag @phpstan-assert-if-true above property PropertyAssert\\Foo::$promoted is not supported.',
				80,
			],
		]);
	}

}
