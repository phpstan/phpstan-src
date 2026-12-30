<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function in_array;

/**
 * @extends RuleTestCase<UnusedPrivatePropertyRule>
 */
class UnusedPrivatePropertyRuleTest extends RuleTestCase
{

	/** @var string[] */
	private array $alwaysWrittenTags;

	/** @var string[] */
	private array $alwaysReadTags;

	private bool $checkUninitializedProperties = false;

	protected function getRule(): Rule
	{
		return new UnusedPrivatePropertyRule(
			new DirectExtensionsCollection([
				new class() implements ReadWritePropertiesExtension {

					public function isAlwaysRead(PropertyReflection $property, string $propertyName): bool
					{
						return $property->getDeclaringClass()->getName() === 'UnusedPrivateProperty\\TestExtension'
							&& in_array($propertyName, [
								'read',
								'used',
							], true);
					}

					public function isAlwaysWritten(PropertyReflection $property, string $propertyName): bool
					{
						return $property->getDeclaringClass()->getName() === 'UnusedPrivateProperty\\TestExtension'
							&& in_array($propertyName, [
								'written',
								'used',
							], true);
					}

					public function isInitialized(PropertyReflection $property, string $propertyName): bool
					{
						return false;
					}

				},
			]),
			$this->alwaysWrittenTags,
			$this->alwaysReadTags,
			$this->checkUninitializedProperties,
			new PrivateMemberInTraitHelper('open'),
		);
	}

	public function testRule(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->checkUninitializedProperties = true;

		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';

		$this->analyse([__DIR__ . '/data/unused-private-property.php'], [
			[
				'Property UnusedPrivateProperty\Foo::$bar is never read, only written.',
				10,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\Foo::$baz is unused.',
				12,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\Foo::$lorem is never written, only read.',
				14,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\Bar::$baz is never written, only read.',
				57,
				$tip,
			],
			[
				'Static property UnusedPrivateProperty\Baz::$bar is never read, only written.',
				86,
				$tip,
			],
			[
				'Static property UnusedPrivateProperty\Baz::$baz is unused.',
				88,
				$tip,
			],
			[
				'Static property UnusedPrivateProperty\Baz::$lorem is never written, only read.',
				90,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\Lorem::$baz is never read, only written.',
				117,
				$tip,
			],
			[
				'Property class@anonymous/tests/PHPStan/Rules/DeadCode/data/unused-private-property.php:152::$bar is unused.',
				153,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\DolorWithAnonymous::$foo is unused.',
				148,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\ArrayAssign::$foo is never read, only written.',
				162,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\ListAssign::$foo is never read, only written.',
				191,
				$tip,
			],
		]);
		$this->analyse([__DIR__ . '/data/TestExtension.php'], [
			[
				'Property UnusedPrivateProperty\TestExtension::$unused is unused.',
				8,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\TestExtension::$read is never written, only read.',
				10,
				$tip,
			],
			[
				'Property UnusedPrivateProperty\TestExtension::$written is never read, only written.',
				12,
				$tip,
			],
		]);
	}

	public function testAlwaysUsedTags(): void
	{
		$this->alwaysWrittenTags = ['@ORM\Column'];
		$this->alwaysReadTags = ['@get'];
		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';
		$this->analyse([__DIR__ . '/data/private-property-with-tags.php'], [
			[
				'Property PrivatePropertyWithTags\Foo::$title is never read, only written.',
				13,
				$tip,
			],
			[
				'Property PrivatePropertyWithTags\Foo::$text is never written, only read.',
				18,
				$tip,
			],
		]);
	}

	public function testTrait(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/private-property-trait.php'], []);
	}

	public function testBug3636(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';
		$this->analyse([__DIR__ . '/data/bug-3636.php'], [
			[
				'Property Bug3636\Bar::$date is never written, only read.',
				22,
				$tip,
			],
		]);
	}

	public function testPromotedProperties(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = ['@get'];
		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';
		$this->analyse([__DIR__ . '/data/unused-private-promoted-property.php'], [
			[
				'Property UnusedPrivatePromotedProperty\Foo::$lorem is never read, only written.',
				12,
				$tip,
			],
		]);
	}

	public function testNullsafe(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/nullsafe-unused-private-property.php'], []);
	}

	public function testBug3654(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-3654.php'], []);
	}

	public function testBug5935(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-5935.php'], []);
	}

	public function testBug5337(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->checkUninitializedProperties = true;
		$this->analyse([__DIR__ . '/data/bug-5337.php'], []);
	}

	public function testBug5971(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-5971.php'], []);
	}

	public function testBug6107(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-6107.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug8204(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-8204.php'], []);
	}

	public function testBug8850(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-8850.php'], []);
	}

	public function testBug9409(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-9409.php'], []);
	}

	public function testBug9765(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-9765.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10059(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-10059.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug10628(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-10628.php'], []);
	}

	public function testBug8781(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-8781.php'], []);
	}

	public function testBug9361(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-9361.php'], []);
	}

	public function testBug7251(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-7251.php'], []);
	}

	public function testBug11802(): void
	{
		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';

		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];
		$this->analyse([__DIR__ . '/data/bug-11802.php'], [
			[
				'Property Bug11802\HelloWorld::$isFinal is never read, only written.',
				8,
				$tip,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHooks(): void
	{
		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';

		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/property-hooks-unused-property.php'], [
			[
				'Property PropertyHooksUnusedProperty\FooUnused::$a is unused.',
				32,
				$tip,
			],
			[
				'Property PropertyHooksUnusedProperty\FooOnlyRead::$a is never written, only read.',
				46,
				$tip,
			],
			[
				'Property PropertyHooksUnusedProperty\FooOnlyWritten::$a is never read, only written.',
				65,
				$tip,
			],
			[
				'Property PropertyHooksUnusedProperty\ReadInAnotherPropertyHook2::$bar is never written, only read.',
				95,
				$tip,
			],
			[
				'Property PropertyHooksUnusedProperty\WrittenInAnotherPropertyHook::$bar is never read, only written.',
				105,
				$tip,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug12621(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-12621.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug12702(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-12702.php'], [
			[
				'Readable property Bug12702\Foo2::$i is never read.',
				43,
			],
			[
				'Writable property Bug12702\Bar2::$i is never written.',
				54,
			],
		]);
	}

	public function testBug9213(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-9213.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug6777(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-6777.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14573(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$tip = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';

		$this->analyse([__DIR__ . '/data/bug-14573.php'], [
			[
				'Property Bug14573\Foo::$test is never read, only written.',
				8,
				$tip,
			],
			[
				'Property Bug14573\Bar::$b is never read, only written.',
				22,
				$tip,
			],
			[
				'Property Bug14573\Baz::$a is never read, only written.',
				41,
				$tip,
			],
			[
				'Property Bug14573\Baz::$b is never read, only written.',
				41,
				$tip,
			],
			[
				'Property Bug14573\WithNewStatic::$test is never read, only written.',
				88,
				$tip,
			],
			[
				'Property Bug14573\WithNewClassName::$test is never read, only written.',
				102,
				$tip,
			],
			[
				'Property Bug14573\WithNamedArgument::$a is never read, only written.',
				135,
				$tip,
			],
			[
				'Property Bug14573\WithNamedArgument::$b is never read, only written.',
				135,
				$tip,
			],
			[
				'Property Bug14573\MultipleReadsOnlySelfWrite::$test is never read, only written.',
				177,
				$tip,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug14703(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-14703.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15520(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15520.php'], []);
	}

	public function testBug14880(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-14880-property.php'], []);
	}

	public function testBug12201(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-12201-property.php'], [
			[
				'Property Bug12201Property\\AnotherKernel::$unused is never read, only written.',
				22,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Property Bug12201Property\\ChildKernel::$allowedEnvs is never read, only written.',
				48,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Property Bug12201Property\\RedeclaresAnalysedTrait::$redeclared is never read, only written.',
				82,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

	public function testBug15886(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886.php'], [
			[
				'Property Bug15886\OnlyWritten::$log is never read, only written.',
				54,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15886Promoted(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886-promoted.php'], []);
	}

	public function testBug15886Static(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886-static.php'], []);
	}

	public function testBug15886Local(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886-local.php'], [
			[
				'Property Bug15886Local\ThrowawayLocal::$cache is never read, only written.',
				9,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Property Bug15886Local\ByValueParameter::$cache is never read, only written.',
				28,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Static property Bug15886Local\StaticPropertyThrowawayLocal::$cache is never read, only written.',
				173,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

	public function testBug15886ArrayOffset(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886-array-offset.php'], [
			[
				'Property Bug15886ArrayOffset\ArrayOffsetThrowawayLocal::$counters is never read, only written.',
				56,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15886Review(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-15886-review.php'], [
			[
				'Property Bug15886Review\TwoBindingsOfThrowawayLocal::$first is never read, only written.',
				77,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Property Bug15886Review\TwoBindingsOfThrowawayLocal::$second is never read, only written.',
				80,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
			[
				'Property Bug15886Review\PromotedByValueNeverRead::$spy is never read, only written.',
				101,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug10068(): void
	{
		$this->alwaysWrittenTags = [];
		$this->alwaysReadTags = [];

		$this->analyse([__DIR__ . '/data/bug-10068.php'], [
			[
				'Property Bug10068\Bar::$spy is never read, only written.',
				23,
				'See: https://phpstan.org/developing-extensions/always-read-written-properties',
			],
		]);
	}

}
