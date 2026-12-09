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
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<LocalTypeAliasesRule>
 */
class LocalTypeAliasesRuleTest extends RuleTestCase
{

	private bool $reportTemplateInImportedTypeAlias = false;

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();

		$container = self::getContainer();
		return new LocalTypeAliasesRule(
			new LocalTypeAliasesCheck(
				['GlobalTypeAlias' => 'int|string', 'GlobalGenericTypeAlias<T>' => 'list<T>'],
				self::createReflectionProvider(),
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
				$this->reportTemplateInImportedTypeAlias,
			),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/local-type-aliases.php'], [
			[
				'Type alias ExistingClassAlias already exists as a class in scope of LocalTypeAliases\Bar.',
				23,
			],
			[
				'Type alias GlobalTypeAlias already exists as a global type alias.',
				23,
			],
			[
				'Type alias has an invalid name: int.',
				23,
			],
			[
				'Circular definition detected in type alias CircularTypeAlias1.',
				23,
			],
			[
				'Circular definition detected in type alias CircularTypeAlias2.',
				23,
			],
			[
				'Cannot import type alias ImportedAliasFromNonClass: class LocalTypeAliases\int does not exist.',
				39,
			],
			[
				'Cannot import type alias ImportedAliasFromUnknownClass: class LocalTypeAliases\UnknownClass does not exist.',
				39,
			],
			[
				'Cannot import type alias ImportedUnknownAlias: type alias does not exist in LocalTypeAliases\Foo.',
				39,
			],
			[
				'Type alias ExistingClassAlias already exists as a class in scope of LocalTypeAliases\Baz.',
				39,
			],
			[
				'Type alias GlobalTypeAlias already exists as a global type alias.',
				39,
			],
			[
				'Imported type alias ExportedTypeAlias has an invalid name: int.',
				39,
			],
			[
				'Type alias OverwrittenTypeAlias overwrites an imported type alias of the same name.',
				39,
			],
			[
				'Circular definition detected in type alias CircularTypeAliasImport2.',
				39,
			],
			[
				'Circular definition detected in type alias CircularTypeAliasImport1.',
				47,
			],
			[
				'Invalid type definition detected in type alias InvalidTypeAlias.',
				62,
			],
			[
				'Class LocalTypeAliases\MissingTypehints has type alias NoIterableValue with no value type specified in iterable type array.',
				77,
				'See: https://phpstan.org/blog/solving-phpstan-no-value-type-specified-in-iterable-type',
			],
			[
				'Class LocalTypeAliases\MissingTypehints has type alias NoGenerics with generic class LocalTypeAliases\Generic but does not specify its types: T',
				77,
			],
			[
				'Class LocalTypeAliases\MissingTypehints has type alias NoCallable with no signature specified for callable.',
				77,
			],
			[
				'Type alias A contains unknown class LocalTypeAliases\Nonexistent.',
				87,
				'Learn more at https://phpstan.org/user-guide/discovering-symbols',
			],
			[
				'Type alias B contains invalid type LocalTypeTraitAliases\Foo.',
				87,
			],
			[
				'Class LocalTypeAliases\Foo referenced with incorrect case: LocalTypeAliases\fOO.',
				87,
			],
			[
				'Type alias A contains unresolvable type.',
				95,
			],
			[
				'Type alias A contains generic type Exception<int> but class Exception is not generic.',
				103,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnums(): void
	{
		$this->analyse([__DIR__ . '/data/local-type-aliases-enums.php'], [
			[
				'Cannot import type alias Test: class LocalTypeAliasesEnums\NonexistentClass does not exist.',
				8,
			],
		]);
	}

	public function testImportedTemplateType(): void
	{
		$this->reportTemplateInImportedTypeAlias = true;
		$this->analyse([__DIR__ . '/data/imported-type-alias-template.php'], [
			[
				'Imported type alias TList refers to template type T of ImportedTypeAliasTemplate\\Coll, which resolves to its bound object in ImportedTypeAliasTemplate\\Importer.',
				19,
			],
			[
				'Imported type alias Renamed refers to template type T of ImportedTypeAliasTemplate\\Coll, which resolves to its bound object in ImportedTypeAliasTemplate\\Importer.',
				19,
			],
		]);
	}

	public function testImportedTemplateTypeWithoutToggle(): void
	{
		$this->analyse([__DIR__ . '/data/imported-type-alias-template.php'], []);
	}

	public function testRecursiveTypeAliases(): void
	{
		$this->analyse([__DIR__ . '/data/recursive-type-aliases.php'], [
			[
				'Circular definition detected in type alias ItselfOrInt.',
				18,
			],
			[
				'Circular definition detected in type alias Ping.',
				18,
			],
			[
				'Circular definition detected in type alias Pong.',
				18,
			],
			[
				'Circular definition detected in type alias ThroughUnion.',
				18,
			],
			[
				'Circular definition detected in type alias ThroughUnion2.',
				18,
			],
			[
				'Class RecursiveTypeAliasesRule\\Foo has type alias IntOrListOfArrays with no value type specified in iterable type array.',
				18,
				'See: https://phpstan.org/blog/solving-phpstan-no-value-type-specified-in-iterable-type',
			],
		]);
	}

	public function testGenericTypeAliasRecursion(): void
	{
		$this->analyse([__DIR__ . '/data/generic-type-alias-recursion.php'], [
			[
				'Invalid type definition detected in type alias Growing.',
				18,
				'Type alias Growing<T> refers to Growing<T> with a type argument that contains a parameter of Growing<T>, so its expansion would never end.',
			],
			[
				'Circular definition detected in type alias Circular.',
				18,
			],
			[
				'Invalid type definition detected in type alias GrowingThroughFixed.',
				18,
				'Type alias GrowingThroughFixed<T> refers to GrowingThroughFixed<T> with a type argument that contains a parameter of GrowingThroughFixed<T>, so its expansion would never end.',
			],
			[
				'Invalid type definition detected in type alias Link.',
				18,
				'Type alias Node<T> refers to Link<T> with a type argument that contains a parameter of Node<T>, so its expansion would never end.',
			],
			[
				'Invalid type definition detected in type alias Node.',
				18,
				'Type alias Node<T> refers to Link<T> with a type argument that contains a parameter of Node<T>, so its expansion would never end.',
			],
		]);
	}

	public function testGenericTypeAliasShadowTemplate(): void
	{
		$this->analyse([__DIR__ . '/data/generic-type-alias-shadow-template.php'], [
			[
				'PHPDoc tag @phpstan-type Shadows<T> template T shadows @template T for class GenericTypeAliasShadowTemplate\\Foo.',
				13,
			],
			[
				'PHPDoc tag @phpstan-type ShadowsBounded<V, U> template U shadows @template U of int for class GenericTypeAliasShadowTemplate\\Foo.',
				13,
			],
		]);
	}

	public function testGenericGlobalTypeAliasDuplicate(): void
	{
		$this->analyse([__DIR__ . '/data/generic-global-type-alias-duplicate.php'], [
			[
				'Type alias GlobalGenericTypeAlias already exists as a global type alias.',
				16,
			],
			[
				'Type alias GlobalGenericTypeAlias already exists as a global type alias.',
				24,
			],
		]);
	}

}
