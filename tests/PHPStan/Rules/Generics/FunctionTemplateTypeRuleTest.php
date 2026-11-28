<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\FileTypeMapper;

/**
 * @extends RuleTestCase<FunctionTemplateTypeRule>
 */
class FunctionTemplateTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$typeAliasResolver = $this->createTypeAliasResolver(['TypeAlias' => 'int'], $reflectionProvider);

		$container = self::getContainer();
		return new FunctionTemplateTypeRule(
			$container->getByType(FileTypeMapper::class),
			new TemplateTypeCheck(
				$reflectionProvider,
				new ClassNameCheck(
					new ClassCaseSensitivityCheck($reflectionProvider, true, true),
					new ClassForbiddenNameCheck($container->getExtensionsCollection(ForbiddenClassNameExtension::class)),
					$reflectionProvider,
					$container->getExtensionsCollection(RestrictedClassNameUsageExtension::class),
				),
				new GenericObjectTypeCheck(),
				$typeAliasResolver,
				true,
			),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/function-template.php'], [
			[
				'PHPDoc tag @template for function FunctionTemplateType\foo() cannot have existing class stdClass as its name.',
				8,
			],
			[
				'PHPDoc tag @template T for function FunctionTemplateType\bar() has invalid bound type FunctionTemplateType\Zazzzu.',
				16,
			],
			[
				'PHPDoc tag @template for function FunctionTemplateType\lorem() cannot have existing type alias TypeAlias as its name.',
				32,
			],
			[
				'PHPDoc tag @template T for function FunctionTemplateType\resourceBound() with bound type resource is not supported.',
				50,
			],
			[
				'Call-site variance of covariant int in generic type FunctionTemplateType\GenericCovariant<covariant int> in PHPDoc tag @template U is redundant, template type T of class FunctionTemplateType\GenericCovariant has the same variance.',
				94,
				'You can safely remove the call-site variance annotation.',
			],
			[
				'Call-site variance of contravariant int in generic type FunctionTemplateType\GenericCovariant<contravariant int> in PHPDoc tag @template W is in conflict with covariant template type T of class FunctionTemplateType\GenericCovariant.',
				94,
			],
			[
				'PHPDoc tag @template T for function FunctionTemplateType\invalidDefault() has invalid default type FunctionTemplateType\Zazzzu.',
				102,
			],
			[
				'Default type bool in PHPDoc tag @template T for function FunctionTemplateType\outOfBoundsDefault() is not subtype of bound type object.',
				110,
			],
			[
				'PHPDoc tag @template V for function FunctionTemplateType\requiredAfterOptional() does not have a default type but follows an optional @template U.',
				120,
			],
		]);
	}

	public function testBug3769(): void
	{
		require_once __DIR__ . '/data/bug-3769.php';
		$this->analyse([__DIR__ . '/data/bug-3769.php'], []);
	}

	public function testCircularBound(): void
	{
		$this->analyse([__DIR__ . '/data/template-circular-bound.php'], [
			[
				'PHPDoc tag @template T for function TemplateCircularBound\\selfCycle() has a circular bound: T → T.',
				9,
			],
			[
				'PHPDoc tag @template A for function TemplateCircularBound\\twoCycle() has a circular bound: A → B → A.',
				17,
			],
			[
				'PHPDoc tag @template B for function TemplateCircularBound\\twoCycle() has a circular bound: B → A → B.',
				17,
			],
			[
				'PHPDoc tag @template A for function TemplateCircularBound\\threeCycle() has a circular bound: A → B → C → A.',
				27,
			],
			[
				'PHPDoc tag @template B for function TemplateCircularBound\\threeCycle() has a circular bound: B → C → A → B.',
				27,
			],
			[
				'PHPDoc tag @template C for function TemplateCircularBound\\threeCycle() has a circular bound: C → A → B → C.',
				27,
			],
			[
				'PHPDoc tag @template A for function TemplateCircularBound\\unionCycle() has a circular bound: A → B → A.',
				35,
			],
			[
				'PHPDoc tag @template B for function TemplateCircularBound\\unionCycle() has a circular bound: B → A → B.',
				35,
			],
			[
				'PHPDoc tag @template A for function TemplateCircularBound\\intersectionAndNullableCycle() has a circular bound: A → B → A.',
				43,
			],
			[
				'PHPDoc tag @template B for function TemplateCircularBound\\intersectionAndNullableCycle() has a circular bound: B → A → B.',
				43,
			],
			[
				'PHPDoc tag @template C for function TemplateCircularBound\\onlySomeOnCycle() has a circular bound: C → D → C.',
				54,
			],
			[
				'PHPDoc tag @template D for function TemplateCircularBound\\onlySomeOnCycle() has a circular bound: D → C → D.',
				54,
			],
			[
				'PHPDoc tag @template T for function TemplateCircularBound\\defaultCycle() has a circular default: T → U → T.',
				62,
			],
			[
				'PHPDoc tag @template U for function TemplateCircularBound\\defaultCycle() has a circular default: U → T → U.',
				62,
			],
		]);
	}

	public function testFBound(): void
	{
		$this->analyse([__DIR__ . '/data/template-f-bound.php'], []);
	}

	public function testDefaultForwardReference(): void
	{
		// a default may refer to a template declared after it, only circular defaults are reported
		$this->analyse([__DIR__ . '/data/template-default-forward-reference.php'], []);
	}

}
