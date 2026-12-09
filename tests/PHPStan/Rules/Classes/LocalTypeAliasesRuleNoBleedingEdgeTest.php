<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use Override;
use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Unions of general arrays merge into one without bleeding edge.
 *
 * @extends RuleTestCase<LocalTypeAliasesRule>
 */
class LocalTypeAliasesRuleNoBleedingEdgeTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();

		$container = self::getContainer();
		return new LocalTypeAliasesRule(
			new LocalTypeAliasesCheck(
				[],
				$reflectionProvider,
				$container->getByType(TypeNodeResolver::class),
				new MissingTypehintCheck(true, [], true),
				new ClassNameCheck(
					new ClassCaseSensitivityCheck($reflectionProvider, true, true),
					new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
					$reflectionProvider,
					$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
				),
				new UnresolvableTypeHelper(),
				new GenericObjectTypeCheck(),
				true,
				true,
				true,
				false,
			),
		);
	}

	#[Override]
	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

	public function testBug15983(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15983.php'], []);
	}

	public function testBug15987(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15987.php'], []);
	}

}
