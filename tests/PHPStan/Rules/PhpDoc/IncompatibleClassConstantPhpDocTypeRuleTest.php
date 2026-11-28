<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\Rules\Generics\CallableCircularTemplateCheck;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<IncompatibleClassConstantPhpDocTypeRule>
 */
class IncompatibleClassConstantPhpDocTypeRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new IncompatibleClassConstantPhpDocTypeRule(new GenericObjectTypeCheck(), new UnresolvableTypeHelper(), new CallableCircularTemplateCheck());
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/incompatible-class-constant-phpdoc.php'], [
			[
				'PHPDoc tag @var for constant IncompatibleClassConstantPhpDoc\Foo::FOO contains unresolvable type.',
				9,
			],
			[
				'PHPDoc tag @var for constant IncompatibleClassConstantPhpDoc\Foo::DOLOR contains generic type IncompatibleClassConstantPhpDoc\Foo<int> but class IncompatibleClassConstantPhpDoc\Foo is not generic.',
				12,
			],
		]);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testNativeType(): void
	{
		$this->analyse([__DIR__ . '/data/incompatible-class-constant-phpdoc-native-type.php'], [
			[
				'PHPDoc tag @var for constant IncompatibleClassConstantPhpDocNativeType\Foo::BAZ with type string is incompatible with native type int.',
				14,
			],
			[
				'PHPDoc tag @var for constant IncompatibleClassConstantPhpDocNativeType\Foo::LOREM with type int|string is not subtype of native type int.',
				17,
			],
		]);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testBug10911(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10911.php'], []);
	}

	public function testCallableTemplateCircularDefault(): void
	{
		$this->analyse([__DIR__ . '/data/callable-template-circular-bound-sites.php'], [
			[
				'PHPDoc tag @var for constant CallableTemplateCircularBoundSites\\Host::C template T of callable<T of mixed, U of mixed>(T): U has a circular default: T → U → T.',
				14,
			],
			[
				'PHPDoc tag @var for constant CallableTemplateCircularBoundSites\\Host::C template U of callable<T of mixed, U of mixed>(T): U has a circular default: U → T → U.',
				14,
			],
		]);
	}

}
