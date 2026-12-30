<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PHPStan\Analyser\ScopeContext;
use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Rules\Constants\AlwaysUsedClassConstantsExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class UnusedPrivateConstantInTraitRuleTest extends RuleTestCase
{

	private const TIP = 'See: https://phpstan.org/developing-extensions/always-used-class-constants';

	/** @var 'open'|'closed' */
	private string $projectType = 'closed';

	protected function getRule(): Rule
	{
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
				$this->projectType,
			),
			new UnusedPrivateConstantInTraitRule(),
		]);
	}

	protected function getCollectors(): array
	{
		return [
			new PrivateConstantInTraitCollector($this->projectType),
		];
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testClosedProject(): void
	{
		$this->analyse([__DIR__ . '/data/unused-private-constant-in-trait.php'], [
			['Constant UnusedPrivateConstantInTrait\UsedByNoClass::SECOND is unused.', 10, self::TIP],
			['Constant UnusedPrivateConstantInTrait\Inner::INNER_UNUSED is unused.', 57, self::TIP],
			['Constant UnusedPrivateConstantInTrait\Outer::OUTER_UNUSED is unused.', 68, self::TIP],
			['Constant UnusedPrivateConstantInTrait\UsedByEnum::NOT_IN_ENUM is unused.', 108, self::TIP],
			['Constant UnusedPrivateConstantInTrait\UsedThroughParent::PARENT_ONLY is unused.', 187, self::TIP],
		]);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testOpenProject(): void
	{
		$this->projectType = 'open';
		$this->analyse([__DIR__ . '/data/unused-private-constant-in-trait.php'], []);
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
				PrivateConstantInTraitCollector::class => [
					['trait' => 'FooTrait', 'file' => __FILE__, 'class' => 'Foo', 'constants' => ['BAR' => 1]],
				],
			],
		];
		$rule = new UnusedPrivateConstantInTraitRule();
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
			['Constant Bug12201Constant\AnotherKernel::UNUSED is unused.', 23, self::TIP],
			['Constant Bug12201Constant\NeverFetchedTrait::NEVER_FETCHED is unused.', 30, self::TIP],
			['Constant Bug12201Constant\ChildKernel::ALLOWED_ENVS is unused.', 52, self::TIP],
			['Constant Bug12201Constant\RedeclaredTrait::REDECLARED is unused.', 59, self::TIP],
			['Constant Bug12201Constant\RedeclaresAnalysedTrait::REDECLARED is unused.', 69, self::TIP],
		]);
	}

}
