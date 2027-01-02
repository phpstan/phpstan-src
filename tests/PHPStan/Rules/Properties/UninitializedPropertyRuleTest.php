<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PHPStan\Reflection\AdditionalConstructorsExtension;
use PHPStan\Reflection\ConstructorsHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_merge;

/**
 * @extends RuleTestCase<UninitializedPropertyRule>
 */
class UninitializedPropertyRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new UninitializedPropertyRule(
			new ConstructorsHelper(
				self::getContainer()->getExtensionsCollection(AdditionalConstructorsExtension::class),
				[
					'UninitializedProperty\\TestCase::setUp',
					'Bug9619\\AdminPresenter::startup',
					'Bug9619\\AdminPresenter2::startup',
					'Bug9619\\AdminPresenter3::startup',
					'Bug9619\\AdminPresenter3::startup2',
					'ConstructorCallMethodCase\\AdditionalConstructorSameCaseNested::setUp',
					'ConstructorCallMethodCase\\AdditionalConstructorOtherCaseNested::setup',
					'ConstructorCallMethodCase\\AdditionalConstructorOtherCaseReadsFirst::SETUP',
				],
			),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_merge(
			parent::getAdditionalConfigFiles(),
			[
				__DIR__ . '/uninitialized-property-rule.neon',
			],
		);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/uninitialized-property.php'], [
			[
				'Class UninitializedProperty\Foo has an uninitialized property $bar. Give it default value or assign it in the constructor.',
				10,
			],
			[
				'Class UninitializedProperty\Foo has an uninitialized property $baz. Give it default value or assign it in the constructor.',
				12,
			],
			[
				'Access to an uninitialized property UninitializedProperty\Bar::$foo.',
				33,
			],
			[
				'Class UninitializedProperty\Lorem has an uninitialized property $baz. Give it default value or assign it in the constructor.',
				59,
			],
			[
				'Class UninitializedProperty\TestExtension has an uninitialized property $uninited. Give it default value or assign it in the constructor.',
				122,
			],
			[
				'Class UninitializedProperty\FooTraitClass has an uninitialized property $bar. Give it default value or assign it in the constructor.',
				157,
			],
			[
				'Class UninitializedProperty\FooTraitClass has an uninitialized property $baz. Give it default value or assign it in the constructor.',
				159,
			],
			/*[
				'Access to an uninitialized property UninitializedProperty\InitializedInPublicSetterNonFinalClass::$foo.',
				278,
			],*/
			[
				'Class UninitializedProperty\SometimesInitializedInPrivateSetter has an uninitialized property $foo. Give it default value or assign it in the constructor.',
				286,
			],
			[
				'Access to an uninitialized property UninitializedProperty\SometimesInitializedInPrivateSetter::$foo.',
				303,
			],
			[
				'Class UninitializedProperty\EarlyReturn has an uninitialized property $foo. Give it default value or assign it in the constructor.',
				372,
			],
		]);
	}

	public function testPromotedProperties(): void
	{
		$this->analyse([__DIR__ . '/data/uninitialized-property-promoted.php'], []);
	}

	public function testReadOnly(): void
	{
		// reported by a different rule
		$this->analyse([__DIR__ . '/data/uninitialized-property-readonly.php'], []);
	}

	public function testReadOnlyPhpDoc(): void
	{
		// reported by a different rule
		$this->analyse([__DIR__ . '/data/uninitialized-property-readonly-phpdoc.php'], []);
	}

	public function testBug7219(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7219.php'], [
			[
				'Class Bug7219\Foo has an uninitialized property $email. Give it default value or assign it in the constructor.',
				15,
			],
			[
				'Class Bug7219\Foo has an uninitialized property $id. Give it default value or assign it in the constructor.',
				8,
			],
		]);
	}

	public function testAdditionalConstructorsExtension(): void
	{
		$this->analyse([__DIR__ . '/data/uninitialized-property-additional-constructors.php'], [
			[
				'Class TestInitializedProperty\TestAdditionalConstructor has an uninitialized property $three. Give it default value or assign it in the constructor.',
				11,
			],
			[
				'Class TestInitializedProperty\TestAdditionalConstructor has an uninitialized property $one. Give it default value or assign it in the constructor.',
				07,
			],
		]);
	}

	public function testEfabricaLatteBug(): void
	{
		$this->analyse([__DIR__ . '/data/efabrica-latte-bug.php'], []);
	}

	public function testBug9619(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9619.php'], [
			[
				'Access to an uninitialized property Bug9619\AdminPresenter3::$user.',
				55,
			],
		]);
	}

	public function testBug9831(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9831.php'], [
			[
				'Access to an uninitialized property Bug9831\Foo::$bar.',
				12,
			],
		]);
	}

	public function testRedeclareReadonlyProperties(): void
	{
		$this->analyse([__DIR__ . '/data/redeclare-readonly-property.php'], [
			[
				'Class RedeclareReadonlyProperty\B19 has an uninitialized property $prop2. Give it default value or assign it in the constructor.',
				249,
			],
			[
				'Access to an uninitialized property RedeclareReadonlyProperty\B19::$prop2.',
				260,
			],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug12336(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12336.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug12547(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12547.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug14507(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14507.php'], [
			[
				'Class Bug14507\\DirectRead has an uninitialized property $expensive. Give it default value or assign it in the constructor.',
				30,
			],
			[
				'Class Bug14507\\ConditionalInitialization has an uninitialized property $expensive. Give it default value or assign it in the constructor.',
				37,
			],
			[
				'Class Bug14507\\SelfReadingInitializer has an uninitialized property $expensive. Give it default value or assign it in the constructor.',
				50,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14983(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14983-uninitialized.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15886(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15886-uninitialized.php'], []);
	}

	public function testConstructorCallMethodCase(): void
	{
		$this->analyse([__DIR__ . '/data/constructor-call-method-case.php'], [
			[
				'Access to an uninitialized property ConstructorCallMethodCase\SameCase::$x.',
				18,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\OtherCase::$x.',
				36,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\OtherCaseNested::$x.',
				59,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\UpperCaseConstructor::$x.',
				100,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\StaticCallOtherCase::$x.',
				119,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\AdditionalConstructorOtherCaseReadsFirst::$x.',
				177,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\ParentCallChildWrites::$x.',
				257,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\ParentCallChildWritesOtherCase::$x.',
				276,
			],
			[
				'Access to an uninitialized property ConstructorCallMethodCase\ParentCallParentOnlyOtherCase::$x.',
				369,
			],
		]);
	}

}
