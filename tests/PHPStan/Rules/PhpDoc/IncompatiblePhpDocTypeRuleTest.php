<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\Classes\ForbiddenClassNameExtension;
use PHPStan\Rules\ClassCaseSensitivityCheck;
use PHPStan\Rules\ClassForbiddenNameCheck;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\Generics\TemplateTypeCheck;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\FileTypeMapper;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_merge;
use function array_unique;
use function array_values;
use function in_array;
use function preg_match;
use function str_contains;

/**
 * @extends RuleTestCase<IncompatiblePhpDocTypeRule>
 */
class IncompatiblePhpDocTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$typeAliasResolver = $this->createTypeAliasResolver(['TypeAlias' => 'int'], $reflectionProvider);

		$container = self::getContainer();
		return new IncompatiblePhpDocTypeRule(
			$container->getByType(FileTypeMapper::class),
			new IncompatiblePhpDocTypeCheck(
				new GenericObjectTypeCheck(),
				new UnresolvableTypeHelper(),
				new NestedTemplateTypeRuleHelper(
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
				),
				true,
			),
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/incompatible-types.php'], [
			[
				'PHPDoc tag @param references unknown parameter: $unknown',
				12,
			],
			[
				'PHPDoc tag @param for parameter $b with type array is incompatible with native type string.',
				12,
			],
			[
				'PHPDoc tag @param for parameter $d with type float|int is not subtype of native type int.',
				12,
			],
			[
				'PHPDoc tag @return with type string is incompatible with native type int.',
				66,
			],
			[
				'PHPDoc tag @return with type int|string is not subtype of native type int.',
				75,
			],
			[
				'PHPDoc tag @param for parameter $strings with type array<int> is incompatible with native type string.',
				91,
			],
			[
				'PHPDoc tag @param for parameter $numbers with type string is incompatible with native type int.',
				99,
			],
			[
				'PHPDoc tag @param for parameter $arr contains unresolvable type.',
				117,
			],
			[
				'PHPDoc tag @param references unknown parameter: $arrX',
				117,
			],
			[
				'PHPDoc tag @param for parameter $foo contains unresolvable type.',
				126,
			],
			[
				'PHPDoc tag @return contains unresolvable type.',
				126,
			],
			[
				'PHPDoc tag @param for parameter $a with type T is not subtype of native type int.',
				154,
				'Write @template T of int to fix this.',
			],
			[
				'PHPDoc tag @param for parameter $b with type U of DateTimeInterface is not subtype of native type DateTime.',
				154,
				'Write @template U of DateTime to fix this.',
			],
			[
				'PHPDoc tag @return with type U of DateTimeInterface is not subtype of native type DateTime.',
				154,
				'Write @template U of DateTime to fix this.',
			],
			[
				'PHPDoc tag @param for parameter $foo contains generic type InvalidPhpDocDefinitions\Foo<stdClass> but class InvalidPhpDocDefinitions\Foo is not generic.',
				185,
			],
			[
				'Generic type InvalidPhpDocDefinitions\FooGeneric<int> in PHPDoc tag @param for parameter $baz does not specify all template types of class InvalidPhpDocDefinitions\FooGeneric: T, U',
				185,
			],
			[
				'Generic type InvalidPhpDocDefinitions\FooGeneric<int, InvalidArgumentException, string> in PHPDoc tag @param for parameter $lorem specifies 3 template types, but class InvalidPhpDocDefinitions\FooGeneric supports only 2: T, U',
				185,
			],
			[
				'Type Throwable in generic type InvalidPhpDocDefinitions\FooGeneric<int, Throwable> in PHPDoc tag @param for parameter $ipsum is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				185,
			],
			[
				'Type stdClass in generic type InvalidPhpDocDefinitions\FooGeneric<int, stdClass> in PHPDoc tag @param for parameter $dolor is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				185,
			],
			[
				'PHPDoc tag @return contains generic type InvalidPhpDocDefinitions\Foo<stdClass> but class InvalidPhpDocDefinitions\Foo is not generic.',
				185,
			],
			[
				'Generic type InvalidPhpDocDefinitions\FooGeneric<int> in PHPDoc tag @return does not specify all template types of class InvalidPhpDocDefinitions\FooGeneric: T, U',
				201,
			],
			[
				'Generic type InvalidPhpDocDefinitions\FooGeneric<int, InvalidArgumentException, string> in PHPDoc tag @return specifies 3 template types, but class InvalidPhpDocDefinitions\FooGeneric supports only 2: T, U',
				209,
			],
			[
				'Type Throwable in generic type InvalidPhpDocDefinitions\FooGeneric<int, Throwable> in PHPDoc tag @return is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				217,
			],
			[
				'Type stdClass in generic type InvalidPhpDocDefinitions\FooGeneric<int, stdClass> in PHPDoc tag @return is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				225,
			],
			[
				'Type mixed in generic type InvalidPhpDocDefinitions\FooGeneric<int, mixed> in PHPDoc tag @param for parameter $t is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				242,
			],
			[
				'Type Throwable in generic type InvalidPhpDocDefinitions\FooGeneric<int, Throwable> in PHPDoc tag @param for parameter $v is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				242,
			],
			[
				'Type stdClass in generic type InvalidPhpDocDefinitions\FooGeneric<int, stdClass> in PHPDoc tag @param for parameter $x is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				242,
			],
			[
				'Type stdClass in generic type InvalidPhpDocDefinitions\FooGeneric<int, stdClass> in PHPDoc tag @return is not subtype of template type U of Exception of class InvalidPhpDocDefinitions\FooGeneric.',
				250,
			],
			[
				'Generic type InvalidPhpDocDefinitions\FooGeneric<int> in PHPDoc tag @return does not specify all template types of class InvalidPhpDocDefinitions\FooGeneric: T, U',
				266,
			],
			[
				'PHPDoc tag @return contains generic type InvalidPhpDocDefinitions\Foo<int, Exception> but class InvalidPhpDocDefinitions\Foo is not generic.',
				274,
			],
			[
				'PHPDoc tag @param for parameter $i with type TFoo is not subtype of native type int.',
				283,
				'Write @template TFoo of int to fix this.',
			],
			[
				'Call-site variance of covariant int in generic type InvalidPhpDocDefinitions\FooCovariantGeneric<covariant int> in PHPDoc tag @param for parameter $foo is redundant, template type T of class InvalidPhpDocDefinitions\FooCovariantGeneric has the same variance.',
				301,
				'You can safely remove the call-site variance annotation.',
			],
			[
				'Call-site variance of covariant int in generic type InvalidPhpDocDefinitions\FooCovariantGeneric<covariant int> in PHPDoc tag @return is redundant, template type T of class InvalidPhpDocDefinitions\FooCovariantGeneric has the same variance.',
				301,
				'You can safely remove the call-site variance annotation.',
			],
			[
				'Call-site variance of contravariant int in generic type InvalidPhpDocDefinitions\FooCovariantGeneric<contravariant int> in PHPDoc tag @param for parameter $foo is in conflict with covariant template type T of class InvalidPhpDocDefinitions\FooCovariantGeneric.',
				319,
			],
			[
				'Call-site variance of contravariant int in generic type InvalidPhpDocDefinitions\FooCovariantGeneric<contravariant int> in PHPDoc tag @return is in conflict with covariant template type T of class InvalidPhpDocDefinitions\FooCovariantGeneric.',
				319,
			],
			[
				'PHPDoc tag @param for parameter $cb contains unresolvable type.',
				328,
			],
			[
				'PHPDoc tag @param for parameter $cl contains unresolvable type.',
				328,
			],
		]);
	}

	public function testBug4643(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4643.php'], []);
	}

	public function testBug3753(): void
	{
		$this->analyse([__DIR__ . '/data/bug-3753.php'], [
			[
				'PHPDoc tag @param for parameter $foo contains unresolvable type.',
				20,
			],
		]);
	}

	public function testTemplateTypeNativeTypeObject(): void
	{
		$this->analyse([__DIR__ . '/data/template-type-native-type-object.php'], [
			[
				'PHPDoc tag @return with type T is not subtype of native type object.',
				23,
				'Write @template T of object to fix this.',
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnums(): void
	{
		$this->analyse([__DIR__ . '/data/generic-enum-param.php'], [
			[
				'PHPDoc tag @param for parameter $e contains generic type GenericEnumParam\FooEnum<int> but enum GenericEnumParam\FooEnum is not generic.',
				16,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testValueOfEnum(): void
	{
		$this->analyse([__DIR__ . '/data/value-of-enum.php'], [
			[
				'PHPDoc tag @param for parameter $shouldError with type string is incompatible with native type int.',
				29,
			],
			[
				'PHPDoc tag @param for parameter $shouldError with type int is incompatible with native type string.',
				36,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testConditionalReturnType(): void
	{
		$this->analyse([__DIR__ . '/data/incompatible-conditional-return-type.php'], [
			[
				'PHPDoc tag @return with type ($p is int ? int : string) is not subtype of native type int.',
				25,
			],
		]);
	}

	public function testParamOut(): void
	{
		$this->analyse([__DIR__ . '/data/param-out.php'], [
			[
				'PHPDoc tag @param-out references unknown parameter: $z',
				23,
			],
			[
				'Parameter $i for PHPDoc tag @param-out is not passed by reference.',
				37,
			],
			[
				'PHPDoc tag @param-out for parameter $i contains generic type Exception<int, float> but class Exception is not generic.',
				51,
			],
			[
				'Generic type ParamOutPhpDocRule\FooBar<mixed> in PHPDoc tag @param-out for parameter $i does not specify all template types of class ParamOutPhpDocRule\FooBar: T, TT',
				58,
			],
			[
				'Type mixed in generic type ParamOutPhpDocRule\FooBar<mixed> in PHPDoc tag @param-out for parameter $i is not subtype of template type T of int of class ParamOutPhpDocRule\FooBar.',
				58,
			],
			[
				'Generic type ParamOutPhpDocRule\FooBar<int> in PHPDoc tag @param-out for parameter $i does not specify all template types of class ParamOutPhpDocRule\FooBar: T, TT',
				65,
			],

		]);
	}

	public function testBug10097(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10097.php'], []);
	}

	public function testGenericCallables(): void
	{
		$this->analyse([__DIR__ . '/data/generic-callables-incompatible.php'], [
			[
				'PHPDoc tag @param for parameter $existingClass template of Closure<stdClass of mixed>(stdClass): stdClass cannot have existing class stdClass as its name.',
				11,
			],
			[
				'PHPDoc tag @param for parameter $existingTypeAlias template of Closure<TypeAlias of mixed>(TypeAlias): TypeAlias cannot have existing type alias TypeAlias as its name.',
				18,
			],
			[
				'PHPDoc tag @param for parameter $invalidBoundType template T of Closure<T of GenericCallablesIncompatible\Invalid>(T): T has invalid bound type GenericCallablesIncompatible\Invalid.',
				25,
			],
			[
				'PHPDoc tag @param for parameter $shadows template T of Closure<T of mixed>(T): T shadows @template T for function GenericCallablesIncompatible\testShadowFunction.',
				40,
			],
			[
				'PHPDoc tag @param-out for parameter $existingClass template of Closure<stdClass of mixed>(stdClass): stdClass cannot have existing class stdClass as its name.',
				47,
			],
			[
				'PHPDoc tag @param for parameter $shadows template T of Closure<T of mixed, U of mixed>(T): T shadows @template T for method GenericCallablesIncompatible\Test::testShadowMethod.',
				60,
			],
			[
				'PHPDoc tag @param for parameter $shadows template U of Closure<T of mixed, U of mixed>(T): T shadows @template U for class GenericCallablesIncompatible\Test.',
				60,
			],
			[
				'PHPDoc tag @return template T of Closure<T of mixed, U of mixed>(T): T shadows @template T for method GenericCallablesIncompatible\Test::testShadowMethodReturn.',
				68,
			],
			[
				'PHPDoc tag @return template U of Closure<T of mixed, U of mixed>(T): T shadows @template U for class GenericCallablesIncompatible\Test.',
				68,
			],
			[
				'PHPDoc tag @return template of Closure<stdClass of mixed>(stdClass): stdClass cannot have existing class stdClass as its name.',
				76,
			],
			[
				'PHPDoc tag @return template of Closure<TypeAlias of mixed>(TypeAlias): TypeAlias cannot have existing type alias TypeAlias as its name.',
				83,
			],
			[
				'PHPDoc tag @return template T of Closure<T of GenericCallablesIncompatible\Invalid>(T): T has invalid bound type GenericCallablesIncompatible\Invalid.',
				90,
			],
			[
				'PHPDoc tag @return template T of Closure<T of mixed>(T): T shadows @template T for function GenericCallablesIncompatible\testShadowFunctionReturn.',
				105,
			],
			[
				'PHPDoc tag @param for parameter $existingClass template of Closure<stdClass of mixed>(stdClass): stdClass cannot have existing class stdClass as its name.',
				117,
			],
			[
				'PHPDoc tag @param for parameter $existingTypeAlias template of Closure<TypeAlias of mixed>(TypeAlias): TypeAlias cannot have existing type alias TypeAlias as its name.',
				124,
			],
			[
				'PHPDoc tag @param for parameter $invalidBoundType template T of Closure<T of GenericCallablesIncompatible\Invalid>(T): T has invalid bound type GenericCallablesIncompatible\Invalid.',
				131,
			],
			[
				'PHPDoc tag @return template of Closure<stdClass of mixed>(stdClass): stdClass cannot have existing class stdClass as its name.',
				145,
			],
			[
				'PHPDoc tag @return template of Closure<TypeAlias of mixed>(TypeAlias): TypeAlias cannot have existing type alias TypeAlias as its name.',
				152,
			],
			[
				'PHPDoc tag @return template T of Closure<T of GenericCallablesIncompatible\Invalid>(T): T has invalid bound type GenericCallablesIncompatible\Invalid.',
				159,
			],
			[
				'PHPDoc tag @param-out for parameter $existingClass template T of Closure<T of mixed>(T): T shadows @template T for function GenericCallablesIncompatible\shadowsParamOut.',
				175,
			],
			[
				'PHPDoc tag @param-out for parameter $existingClasses template T of Closure<T of mixed>(T): T shadows @template T for function GenericCallablesIncompatible\shadowsParamOutArray.',
				183,
			],
			[
				'PHPDoc tag @return template T of Closure<T of mixed>(T): T shadows @template T for function GenericCallablesIncompatible\shadowsReturnArray.',
				191,
			],
			[
				'PHPDoc tag @param for parameter $shadows template T of Closure<T of mixed>(T): T shadows @template T for class GenericCallablesIncompatible\Test3.',
				203,
			],
			[
				'PHPDoc tag @param for parameter $shadowsEnclosing template T of Closure<T of int>(T): T shadows template T of Closure<T of mixed>(Closure<T of int>(T): T, T): T.',
				210,
			],
			[
				'PHPDoc tag @param for parameter $callableShadowsKey template J of Closure<J of mixed>(J): void shadows template J of array<J of \'a\', Closure<J of mixed>(J): void>.',
				229,
			],
			[
				'PHPDoc tag @param for parameter $shadowsCallable template V of array<V of \'a\', V> shadows template V of Closure<V of mixed>(array<V of \'a\', V>): void.',
				229,
			],
			[
				'PHPDoc tag @param for parameter $shadowsMethod template K of array<K of \'a\'|\'b\', list<K>> shadows @template K for method GenericCallablesIncompatible\\ArrayKeyTemplates::doFoo.',
				229,
			],
			[
				'PHPDoc tag @param for parameter $shadowsMethodInShape template K of array{a: int, ...<K of string, list<K>>} shadows @template K for method GenericCallablesIncompatible\\ArrayKeyTemplates::doFoo.',
				229,
			],
			[
				'PHPDoc tag @return template K of array<K of \'a\'|\'b\', K> shadows @template K for method GenericCallablesIncompatible\\ArrayKeyTemplates::doFoo.',
				229,
			],
			[
				'PHPDoc tag @param for parameter $boundNotArrayKey contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $boundNotObject contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $inGenericObject contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $inIterable contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $inList contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $inValue contains unresolvable type.',
				253,
			],
			[
				'PHPDoc tag @param for parameter $withoutValue contains unresolvable type.',
				253,
			],
		]);
	}

	public function testShadowTemplateIdentifiers(): void
	{
		// a template declared by an array key is told apart from one declared by a callable
		$identifiers = [];
		foreach ($this->gatherAnalyserErrors([__DIR__ . '/data/generic-callables-incompatible.php']) as $error) {
			if (!str_contains($error->getMessage(), ' shadows ')) {
				continue;
			}

			// the type declaring the shadowing template, as array<K of 'a', list<K>> or Closure<T of mixed>(T): T
			preg_match('~ template \\w+ of ([\\w-]+)~', $error->getMessage(), $matches);
			$identifiers[in_array($matches[1] ?? null, ['array', 'class-string-map'], true) ? 'array key' : 'callable'][] = $error->getIdentifier();
		}

		$this->assertSame(['arrayKey.shadowTemplate'], array_values(array_unique($identifiers['array key'] ?? [])));
		$this->assertSame(['callable.shadowTemplate'], array_values(array_unique($identifiers['callable'] ?? [])));
	}

	public function testBug10622(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10622.php'], []);
	}

	public function testBug10622B(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10622b.php'], []);
	}

	public function testParamClosureThis(): void
	{
		$this->analyse([__DIR__ . '/data/param-closure-this.php'], [
			[
				'PHPDoc tag @param-closure-this references unknown parameter: $b',
				20,
			],
			[
				'PHPDoc tag @param-closure-this for parameter $i contains unresolvable type.',
				27,
			],
			[
				'PHPDoc tag @param-closure-this for parameter $i contains unresolvable type.',
				34,
			],
			[
				'PHPDoc tag @param-closure-this is for parameter $i with non-Closure type string.',
				41,
			],
			[
				'PHPDoc tag @param-closure-this for parameter $i contains generic type Exception<int, float> but class Exception is not generic.',
				48,
			],
			[
				'Generic type ParamClosureThisPhpDocRule\FooBar<mixed> in PHPDoc tag @param-closure-this for parameter $i does not specify all template types of class ParamClosureThisPhpDocRule\FooBar: T, TT',
				55,
			],
			[
				'Type mixed in generic type ParamClosureThisPhpDocRule\FooBar<mixed> in PHPDoc tag @param-closure-this for parameter $i is not subtype of template type T of int of class ParamClosureThisPhpDocRule\FooBar.',
				55,
			],
			[
				'Generic type ParamClosureThisPhpDocRule\FooBar<int> in PHPDoc tag @param-closure-this for parameter $i does not specify all template types of class ParamClosureThisPhpDocRule\FooBar: T, TT',
				62,
			],
		]);
	}

	public function testGenericStatic(): void
	{
		$this->analyse([__DIR__ . '/data/incompatible-phpdoc-generic-static.php'], [
			[
				'Generic type static(IncompatiblePhpDocGenericStatic\Foo<int, string>) in PHPDoc tag @return specifies 2 template types, but class IncompatiblePhpDocGenericStatic\Foo supports only 1: T',
				14,
			],
		]);
	}

	public function testBug13452(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13452.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13652(): void
	{
		$this->analyse([__DIR__ . '/data/bug-13652.php'], [
			[
				'PHPDoc tag @return with type array{a: string, b: bool, c: int, d: float}[TKey] is not subtype of native type bool|int|string.',
				28,
			],
			[
				'PHPDoc tag @param for parameter $value with type array{a: string, b: bool, c: int, d: float}[TKey] is not subtype of native type bool|int|string.',
				48,
			],
		]);
	}

	public function testBug9708(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9708.php'], []);
	}

	public function testBug11463(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11463.php'], []);
	}

	public function testBug11463b(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11463b.php'], []);
	}

	public function testObjectShapeTemplateKey(): void
	{
		$this->analyse([__DIR__ . '/data/object-shape-template-key.php'], []);
	}

	public function testArrayShapeTemplateKey(): void
	{
		$this->analyse([__DIR__ . '/data/array-shape-template-key.php'], [
			[
				// stdClass can never be an array key, so there are no extra keys left
				'PHPDoc tag @return contains unresolvable type.',
				33,
			],
		]);
	}

	public function testExplainUnresolvable(): void
	{
		$this->analyse([__DIR__ . '/data/explain-unresolvable-method-parameter.php'], [
			[
				'PHPDoc tag @param for parameter $a contains unresolvable type.',
				11,
				'Sealed array shapes array{bar: string} and array{foo: int} cannot be intersected. Unseal at least one of them with ... syntax. Learn more: https://phpstan.org/blog/phpstan-2-2-unsealed-array-shapes-safer-array-keys',
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testClassConstantWildcardUnresolvable(): void
	{
		// static and a template can stand for a class declaring the constants - only a final class
		// is known not to
		$this->analyse([__DIR__ . '/data/class-constant-wildcard-unresolvable.php'], [
			[
				'PHPDoc tag @param for parameter $type contains unresolvable type.',
				40,
			],
			[
				'PHPDoc tag @param for parameter $type contains unresolvable type.',
				65,
			],
		]);
	}

	public function testBug4548(): void
	{
		$this->analyse([__DIR__ . '/data/bug-4548.php'], []);
	}

	public function testBug11510(): void
	{
		$this->analyse([__DIR__ . '/data/bug-11510.php'], []);
	}

	public function testGenericObjectTypeInTemplateDefault(): void
	{
		$this->analyse([__DIR__ . '/data/generic-object-type-template-default.php'], [
			[
				'Generic type GenericObjectTypeTemplateDefault\Box<int, string, bool> in PHPDoc tag @param for parameter $value specifies 3 template types, but class GenericObjectTypeTemplateDefault\Box supports only 2: TKey, TValue',
				23,
			],
			[
				'Generic type GenericObjectTypeTemplateDefault\Box<int, string, bool> in PHPDoc tag @return specifies 3 template types, but class GenericObjectTypeTemplateDefault\Box supports only 2: TKey, TValue',
				23,
			],
			[
				'Generic type GenericObjectTypeTemplateDefault\Box<int, string, bool> in PHPDoc tag @param for parameter $value specifies 3 template types, but class GenericObjectTypeTemplateDefault\Box supports only 2: TKey, TValue',
				31,
			],
		]);
	}

	public function testCallableTemplateCircularBound(): void
	{
		$this->analyse([__DIR__ . '/data/callable-template-circular-bound.php'], [
			[
				'PHPDoc tag @param for parameter $cb template A of callable<A of mixed, B of mixed>(A): B has a circular bound: A → B → A.',
				9,
			],
			[
				'PHPDoc tag @param for parameter $cb template B of callable<A of mixed, B of mixed>(A): B has a circular bound: B → A → B.',
				9,
			],
		]);
	}

	public function testFBound(): void
	{
		$this->analyse([__DIR__ . '/../Generics/data/template-f-bound.php'], [
			[
				'Type TemplateFBoundRules\\Imposter in generic type TemplateFBoundRules\\Sorted<TemplateFBoundRules\\Imposter> in PHPDoc tag @param for parameter $imposters is not subtype of template type T of TemplateFBoundRules\\Comparable<T> of class TemplateFBoundRules\\Sorted.',
				69,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug10231(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10231.php'], []);
	}

	public function testInvalidRecursiveTypes(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-recursive-types.php'], [
			[
				'PHPDoc tag @param for parameter $outside contains unresolvable type.',
				12,
			],
			[
				'PHPDoc tag @param for parameter $unguarded contains unresolvable type.',
				12,
			],
			[
				'PHPDoc tag @param for parameter $twoTypes contains unresolvable type.',
				12,
			],
		]);
	}

	public function testGenericGlobalTypeAliasArguments(): void
	{
		$this->analyse([__DIR__ . '/data/generic-global-type-alias-arguments.php'], [
			[
				'PHPDoc tag @param for parameter $tooMany contains unresolvable type.',
				17,
				'Type alias GlobalSingle<T> takes 1 type argument, 2 given.',
			],
			[
				'PHPDoc tag @param for parameter $bare contains unresolvable type.',
				17,
				'Type alias GlobalSingle<T> takes 1 type argument, 0 given.',
			],
			[
				'PHPDoc tag @param for parameter $outsideBound contains unresolvable type.',
				17,
				'Type string in type alias GlobalNumbers<N> is not subtype of the bound float|int of its parameter N.',
			],
			[
				'PHPDoc tag @param for parameter $growing contains unresolvable type.',
				17,
				'Type alias GlobalGrowing<T> refers to GlobalGrowing<T> with a type argument that contains a parameter of GlobalGrowing<T>, so its expansion would never end.',
			],
			[
				'PHPDoc tag @param for parameter $templateOutsideBound contains unresolvable type.',
				25,
				'Type T of string in type alias GlobalNumbers<N> is not subtype of the bound float|int of its parameter N.',
			],
		]);
	}

	public function testGenericTypeAliasArguments(): void
	{
		$this->analyse([__DIR__ . '/data/generic-type-alias-arguments.php'], [
			[
				'PHPDoc tag @param for parameter $tooMany contains unresolvable type.',
				31,
				'Type alias Single<T> takes 1 type argument, 2 given.',
			],
			[
				'PHPDoc tag @param for parameter $tooFew contains unresolvable type.',
				31,
				'Type alias KeyVal<TKey, TValue> takes 2 type arguments, 1 given.',
			],
			[
				'PHPDoc tag @param for parameter $outsideBound contains unresolvable type.',
				31,
				'Type string in type alias Numbers<N> is not subtype of the bound float|int of its parameter N.',
			],
			[
				'PHPDoc tag @param for parameter $outsideDependentBound contains unresolvable type.',
				31,
				'Type string in type alias Bounded<A, B> is not subtype of the bound int of its parameter B.',
			],
			[
				'PHPDoc tag @param for parameter $bare contains unresolvable type.',
				31,
				'Type alias Single<T> takes 1 type argument, 0 given.',
			],
			[
				'PHPDoc tag @param for parameter $bareWithRequired contains unresolvable type.',
				31,
				'Type alias PairWithDefault<A, B> takes 1 to 2 type arguments, 0 given.',
			],
			[
				'PHPDoc tag @param for parameter $templateOutsideBound contains unresolvable type.',
				41,
				'Type T in type alias Numbers<N> is not subtype of the bound float|int of its parameter N.',
			],
			[
				'PHPDoc tag @return contains unresolvable type.',
				48,
				'Type alias Single<T> takes 1 type argument, 2 given.',
			],
			[
				'PHPDoc tag @param for parameter $notAT contains unresolvable type.',
				66,
				'Type 1 in type alias WithClassBound<U> is not subtype of the bound T of int|string of its parameter U.',
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnumCaseArrayShapeKey(): void
	{
		$this->analyse([__DIR__ . '/data/enum-case-array-shape-key.php'], [
			[
				'PHPDoc tag @param for parameter $a contains unresolvable type.',
				24,
				'Type EnumCaseArrayShapeKey\Suit::Hearts cannot be used as an array shape key.',
			],
			[
				'PHPDoc tag @param for parameter $a contains unresolvable type.',
				29,
				'Type EnumCaseArrayShapeKey\BackedSuit::Hearts cannot be used as an array shape key.',
			],
			[
				'PHPDoc tag @param for parameter $a contains unresolvable type.',
				34,
				'Type EnumCaseArrayShapeKey\Suit::Hearts cannot be used as an array shape key.',
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_merge(parent::getAdditionalConfigFiles(), [
			__DIR__ . '/generic-global-type-aliases.neon',
		]);
	}

	public function testUnknownPureUnlessParameter(): void
	{
		$this->analyse([__DIR__ . '/data/unknown-pure-unless-parameter.php'], [
			[
				'PHPDoc tag @pure-unless-callable-is-impure references unknown parameter: $callback',
				9,
			],
			[
				'PHPDoc tag @pure-unless-parameter-passed references unknown parameter: $counter',
				18,
			],
			[
				'PHPDoc tag @pure-unless-callable-is-impure references unknown parameter: $callback',
				41,
			],
			[
				'PHPDoc tag @pure-unless-parameter-passed references unknown parameter: $counter',
				41,
			],
			[
				'PHPDoc tag @pure-unless-callable-is-impure references unknown parameter: $callback',
				49,
			],
		]);
	}

}
