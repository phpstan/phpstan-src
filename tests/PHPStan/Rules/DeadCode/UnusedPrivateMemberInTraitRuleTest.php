<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PHPStan\Analyser\ScopeContext;
use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Constants\AlwaysUsedClassConstantsExtension;
use PHPStan\Rules\Methods\AlwaysUsedMethodExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class UnusedPrivateMemberInTraitRuleTest extends RuleTestCase
{

	private const CONSTANT_TIP = 'See: https://phpstan.org/developing-extensions/always-used-class-constants';
	private const PROPERTY_TIP = 'See: https://phpstan.org/developing-extensions/always-read-written-properties';

	/** @var 'open'|'closed' */
	private string $projectType = 'closed';

	private bool $checkUninitializedProperties = false;

	protected function getRule(): Rule
	{
		$helper = new PrivateMemberInTraitHelper($this->projectType);

		// @phpstan-ignore argument.type
		return new CompositeRule([
			new UnusedPrivateConstantRule(
				new DirectExtensionsCollection([
					new class() implements AlwaysUsedClassConstantsExtension {

						public function isAlwaysUsed(ClassConstantReflection $constant): bool
						{
							return $constant->getName() === 'ALWAYS_USED';
						}

					},
				]),
				$helper,
			),
			new UnusedPrivateMethodRule(
				new DirectExtensionsCollection([
					new class() implements AlwaysUsedMethodExtension {

						public function isAlwaysUsed(MethodReflection $methodReflection): bool
						{
							return $methodReflection->getName() === 'alwaysUsed';
						}

					},
				]),
				$helper,
			),
			new UnusedPrivatePropertyRule(
				new DirectExtensionsCollection([]),
				['@set'],
				['@get'],
				$this->checkUninitializedProperties,
				$helper,
			),
			new UnusedPrivateMemberInTraitRule(),
		]);
	}

	protected function getCollectors(): array
	{
		return [
			new PrivateMemberInTraitCollector(new PrivateMemberInTraitHelper($this->projectType)),
		];
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testConstants(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-constant-in-trait.php'], [
			['Constant UnusedPrivateConstantInTrait\UsedByNoClass::SECOND is unused.', 10, self::CONSTANT_TIP],
			['Constant UnusedPrivateConstantInTrait\Inner::INNER_UNUSED is unused.', 57, self::CONSTANT_TIP],
			['Constant UnusedPrivateConstantInTrait\Outer::OUTER_UNUSED is unused.', 68, self::CONSTANT_TIP],
			['Constant UnusedPrivateConstantInTrait\UsedByEnum::NOT_IN_ENUM is unused.', 108, self::CONSTANT_TIP],
			['Constant UnusedPrivateConstantInTrait\UsedThroughParent::PARENT_ONLY is unused.', 187, self::CONSTANT_TIP],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testMethods(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-method-in-trait.php'], [
			['Method UnusedPrivateMethodInTrait\Methods::usedByNoClass() is unused.', 15],
			['Static method UnusedPrivateMethodInTrait\Methods::staticUsedByNoClass() is unused.', 20],
			['Method UnusedPrivateMethodInTrait\Methods::callsItself() is unused.', 25],
			['Method UnusedPrivateMethodInTrait\Adapted::notAdapted() is unused.', 105],
			['Method UnusedPrivateMethodInTrait\InnerMethods::innerUnused() is unused.', 193],
			['Method UnusedPrivateMethodInTrait\UsedInEnum::notInEnum() is unused.', 241],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testAdaptedMethods(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-method-in-trait-adaptations.php'], [
			['Method UnusedPrivateMethodInTraitAdaptations\Inner::notAdapted() is unused.', 25],
			['Method UnusedPrivateMethodInTraitAdaptations\ImplementsAbstractMethod::dependency() is unused.', 150],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testProperties(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-property-in-trait.php'], [
			['Property UnusedPrivatePropertyInTrait\Properties::$unused is unused.', 12, self::PROPERTY_TIP],
			['Static property UnusedPrivatePropertyInTrait\Properties::$staticUnused is unused.', 14, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Properties::$onlyWrittenByAll is never read, only written.', 16, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Properties::$onlyReadByAll is never written, only read.', 19, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Properties::$first is never read, only written.', 23, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Properties::$second is never read, only written.', 24, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Promoted::$promotedNeverRead is never read, only written.', 68, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Redeclared::$redeclaredUnused is never read, only written.', 137, self::PROPERTY_TIP],
			['Property UnusedPrivatePropertyInTrait\Redeclares::$redeclaredUnused is never read, only written.', 148, self::PROPERTY_TIP],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testPromotedPropertyOutsideOfConstructor(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-property-in-trait-invalid-promoted.php'], [
			['Property UnusedPrivatePropertyInTraitInvalidPromoted\PromotesOutsideOfConstructor::$unused is unused.', 10, self::PROPERTY_TIP],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testUninitializedProperties(): void
	{
		// without a native type, a property is initialized with null
		$this->checkUninitializedProperties = true;
		$this->analyse([__DIR__ . '/data/unused-private-property-in-trait-uninitialized.php'], [
			['Property UnusedPrivatePropertyInTraitUninitialized\Uninitialized::$withoutType is never written, only read.', 13, self::PROPERTY_TIP],
		]);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testHookedProperties(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-property-in-trait-hooks.php'], [
			['Readable property UnusedPrivatePropertyInTraitHooks\Hooked::$onlyReadable is never read.', 10],
			['Writable property UnusedPrivatePropertyInTraitHooks\Hooked::$onlyWritable is never written.', 18],
		]);
	}

	public static function dataOpenProject(): iterable
	{
		yield [__DIR__ . '/data/unused-private-constant-in-trait.php', []];
		yield [__DIR__ . '/data/unused-private-method-in-trait.php', []];
		yield [
			__DIR__ . '/data/unused-private-property-in-trait.php',
			[
				['Property UnusedPrivatePropertyInTrait\Redeclares::$redeclaredUnused is never read, only written.', 148, self::PROPERTY_TIP],
			],
		];
		yield [__DIR__ . '/data/unused-private-property-in-trait-hooks.php', []];
	}

	/**
	 * @param list<array{0: string, 1: int, 2?: string|null}> $expectedErrors
	 */
	#[RequiresPhp('>= 8.4.0')]
	#[DataProvider('dataOpenProject')]
	public function testOpenProject(string $file, array $expectedErrors): void
	{
		$this->projectType = 'open';
		$this->analyse([$file], $expectedErrors);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testErrorIsReportedInTraitFile(): void
	{
		$traitFile = __DIR__ . '/data/unused-private-constant-in-trait-separate-file-trait.php';
		$errors = $this->gatherAnalyserErrors([
			__DIR__ . '/data/unused-private-constant-in-trait-separate-file-class.php',
			$traitFile,
		]);
		$this->assertCount(1, $errors);
		$this->assertSame('Constant UnusedPrivateConstantInTraitSeparateFile\SeparateFileTrait::SEPARATE is unused.', $errors[0]->getMessage());
		$this->assertSame(self::getFileHelper()->normalizePath($traitFile), self::getFileHelper()->normalizePath($errors[0]->getFile()));
		$this->assertSame(18, $errors[0]->getLine());
	}

	public function testOnlyFilesAnalysis(): void
	{
		$collectedData = [
			__FILE__ => [
				PrivateMemberInTraitCollector::class => [
					[
						'trait' => 'FooTrait',
						'file' => __FILE__,
						'class' => 'Foo',
						'members' => [
							['kind' => PrivateMemberInTraitHelper::KIND_CONSTANT, 'name' => 'BAR', 'description' => 'Constant FooTrait::BAR', 'line' => 1, 'readable' => true, 'writable' => true],
						],
					],
				],
				PrivateMemberInTraitUsageCollector::class => [
					[
						'class' => 'Foo',
						'kind' => PrivateMemberInTraitHelper::KIND_CONSTANT,
						'members' => ['BAR' => ['read' => false, 'written' => false, 'uninitialized' => false]],
					],
				],
			],
		];
		$rule = new UnusedPrivateMemberInTraitRule();
		$scope = self::createScopeFactory(self::createReflectionProvider(), self::getContainer()->getService('typeSpecifier'))
			->create(ScopeContext::create(__FILE__));
		$this->assertCount(1, $rule->processNode(new CollectedDataNode($collectedData, false), $scope));
		$this->assertCount(0, $rule->processNode(new CollectedDataNode($collectedData, true), $scope));
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug10690(): void
	{
		$this->analyse([__DIR__ . '/data/bug-10690.php'], []);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug12201(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12201-constant.php'], [
			['Constant Bug12201Constant\AnotherKernel::UNUSED is unused.', 23, self::CONSTANT_TIP],
			['Constant Bug12201Constant\NeverFetchedTrait::NEVER_FETCHED is unused.', 30, self::CONSTANT_TIP],
			['Constant Bug12201Constant\ChildKernel::ALLOWED_ENVS is unused.', 52, self::CONSTANT_TIP],
			['Constant Bug12201Constant\RedeclaredTrait::REDECLARED is unused.', 59, self::CONSTANT_TIP],
			['Constant Bug12201Constant\RedeclaresAnalysedTrait::REDECLARED is unused.', 69, self::CONSTANT_TIP],
		]);
	}

}
