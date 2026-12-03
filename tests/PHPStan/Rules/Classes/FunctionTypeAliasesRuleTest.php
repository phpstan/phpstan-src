<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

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
use PHPStan\Type\FileTypeMapper;

/**
 * @extends RuleTestCase<FunctionTypeAliasesRule>
 */
class FunctionTypeAliasesRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$container = self::getContainer();

		return new FunctionTypeAliasesRule(
			$container->getByType(FileTypeMapper::class),
			new LocalTypeAliasesCheck(
				['GlobalTypeAlias' => 'int|string'],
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
				true,
			),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/function-type-aliases.php'], [
			[
				'Cannot import type alias ClassAlias: class FunctionTypeAliasesRule\\Nowhere does not exist.',
				32,
			],
			[
				'Cannot import type alias Nope: type alias does not exist in FunctionTypeAliasesRule\\Src.',
				32,
			],
			[
				'Circular definition detected in type alias Circ.',
				32,
			],
			[
				'Method FunctionTypeAliasesRule\\Foo::doFoo() has type alias Missing with no value type specified in iterable type array.',
				32,
				MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
			],
			[
				'PHPDoc tag @phpstan-type Gen<T> template T shadows @template T for method FunctionTypeAliasesRule\\Foo::doFoo().',
				32,
			],
			[
				'Type alias Bad contains unknown class FunctionTypeAliasesRule\\Unknown.',
				32,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Type alias GlobalTypeAlias already exists as a global type alias.',
				32,
			],
			[
				'Type alias Over overwrites an imported type alias of the same name.',
				32,
			],
			[
				'Type alias Src already exists as a class in scope of method FunctionTypeAliasesRule\\Foo::doFoo().',
				32,
			],
			[
				'Type alias T of method FunctionTypeAliasesRule\\Foo::doFoo() shadows @template T of class FunctionTypeAliasesRule\\Foo.',
				32,
			],
			[
				'Type alias U of method FunctionTypeAliasesRule\\Foo::doFoo() shadows @template U of method FunctionTypeAliasesRule\\Foo::doFoo().',
				32,
			],
			[
				'Invalid type definition detected in type alias OutsideBound.',
				42,
				'Type \'x\' in type alias Bounded<B> is not subtype of the bound int of its parameter B.',
			],
			[
				'Invalid type definition detected in type alias TooFewArguments.',
				42,
				'Type alias Pair<A, B> takes 2 type arguments, 1 given.',
			],
			[
				'Type alias V of function FunctionTypeAliasesRule\\shadowedByImport() shadows @template V of function FunctionTypeAliasesRule\\shadowedByImport().',
				61,
			],
		]);
	}

}
