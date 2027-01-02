<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Override;
use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_map;
use function array_merge;
use function array_unique;
use function sort;
use function sprintf;
use function usort;

#[CoversNothing]
class AnalyserTraitsIntegrationTest extends PHPStanTestCase
{

	private FileHelper $fileHelper;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->fileHelper = self::getContainer()->getByType(FileHelper::class);
	}

	public function testMethodIsInClassUsingTrait(): void
	{
		$errors = $this->runAnalyse([
			__DIR__ . '/traits/Foo.php',
			__DIR__ . '/traits/FooTrait.php',
		]);
		$this->assertCount(0, $errors);
	}

	public function testMethodDoesNotExist(): void
	{
		$errors = $this->runAnalyse([
			__DIR__ . '/traits/Bar.php',
			__DIR__ . '/traits/FooTrait.php',
		]);
		$this->assertCount(2, $errors);
		$error = $errors[0];
		$this->assertSame('Call to an undefined method AnalyseTraits\Bar::doFoo().', $error->getMessage());
		$this->assertSame(
			sprintf('%s (in context of class AnalyseTraits\Bar)', $this->fileHelper->normalizePath(__DIR__ . '/traits/FooTrait.php')),
			$error->getFile(),
		);
		$this->assertSame(10, $error->getLine());

		$error = $errors[1];
		$this->assertSame('Variable $r is never read.', $error->getMessage());
		$this->assertSame(
			sprintf('%s (in context of class AnalyseTraits\Bar)', $this->fileHelper->normalizePath(__DIR__ . '/traits/FooTrait.php')),
			$error->getFile(),
		);
		$this->assertSame(15, $error->getLine());
	}

	public function testNestedTraits(): void
	{
		$errors = $this->runAnalyse([
			__DIR__ . '/traits/NestedBar.php',
			__DIR__ . '/traits/NestedFooTrait.php',
			__DIR__ . '/traits/FooTrait.php',
		]);
		$this->assertCount(3, $errors);
		$firstError = $errors[0];
		$this->assertSame('Call to an undefined method AnalyseTraits\NestedBar::doFoo().', $firstError->getMessage());
		$this->assertSame(
			sprintf('%s (in context of class AnalyseTraits\NestedBar)', $this->fileHelper->normalizePath(__DIR__ . '/traits/FooTrait.php')),
			$firstError->getFile(),
		);
		$this->assertSame(10, $firstError->getLine());

		$unusedError = $errors[1];
		$this->assertSame('Variable $r is never read.', $unusedError->getMessage());
		$this->assertSame(
			sprintf('%s (in context of class AnalyseTraits\NestedBar)', $this->fileHelper->normalizePath(__DIR__ . '/traits/FooTrait.php')),
			$unusedError->getFile(),
		);
		$this->assertSame(15, $unusedError->getLine());

		$secondError = $errors[2];
		$this->assertSame('Call to an undefined method AnalyseTraits\NestedBar::doNestedFoo().', $secondError->getMessage());
		$this->assertSame(
			sprintf('%s (in context of class AnalyseTraits\NestedBar)', $this->fileHelper->normalizePath(__DIR__ . '/traits/NestedFooTrait.php')),
			$secondError->getFile(),
		);
		$this->assertSame(12, $secondError->getLine());
	}

	public function testTraitsAreNotAnalysedDirectly(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/FooTrait.php']);
		$this->assertCount(0, $errors);
		$errors = $this->runAnalyse([__DIR__ . '/traits/NestedFooTrait.php']);
		$this->assertCount(0, $errors);
	}

	public function testClassAndTraitInTheSameFile(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/classAndTrait.php']);
		$this->assertCount(0, $errors);
	}

	public function testTraitMethodAlias(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/trait-aliases.php']);
		$this->assertCount(0, $errors);
	}

	public function testFindErrorsInTrait(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/trait-error.php']);
		$this->assertCount(3, $errors);
		$this->assertSame('Undefined variable: $undefined', $errors[0]->getMessage());
		$this->assertSame('Call to an undefined method TraitErrors\MyClass::undefined().', $errors[1]->getMessage());
		$this->assertSame('Undefined variable: $undefined', $errors[2]->getMessage());
	}

	public function testTraitInAnonymousClass(): void
	{
		$errors = $this->runAnalyse(
			[
				__DIR__ . '/traits/AnonymousClassUsingTrait.php',
				__DIR__ . '/traits/TraitWithTypeSpecification.php',
			],
		);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('Access to an undefined property', $errors[0]->getMessage());
		$this->assertSame(18, $errors[0]->getLine());
	}

	public function testDuplicateMethodDefinition(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/duplicateMethod/Lesson.php']);
		$this->assertNoErrors($errors);
	}

	public function testWrongPropertyType(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/wrongProperty/Foo.php']);
		$this->assertCount(2, $errors);
		$this->assertSame(15, $errors[0]->getLine());
		$this->assertSame(
			$this->fileHelper->normalizePath(__DIR__ . '/traits/wrongProperty/Foo.php'),
			$errors[0]->getFile(),
		);
		$this->assertSame('Property TraitsWrongProperty\Foo::$id (int) does not accept string.', $errors[0]->getMessage());

		$this->assertSame(17, $errors[1]->getLine());
		$this->assertSame(
			$this->fileHelper->normalizePath(__DIR__ . '/traits/wrongProperty/Foo.php'),
			$errors[1]->getFile(),
		);
		$this->assertSame('Property TraitsWrongProperty\Foo::$bar (Ipsum) does not accept int.', $errors[1]->getMessage());
	}

	public function testReturnThis(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/returnThis/Bar.php']);
		$this->assertCount(2, $errors);
		$this->assertSame(10, $errors[0]->getLine());
		$this->assertSame('Call to an undefined method TraitsReturnThis\Foo::doFoo().', $errors[0]->getMessage());
		$this->assertSame(11, $errors[1]->getLine());
		$this->assertSame('Call to an undefined method TraitsReturnThis\Foo::doFoo().', $errors[1]->getMessage());
	}

	public function testTraitInEval(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/TraitInEvalUse.php']);
		$this->assertNoErrors($errors);
	}

	public function testParameterNotFoundCrash(): void
	{
		$errors = $this->runAnalyse([__DIR__ . '/traits/parameter-not-found.php']);
		$this->assertNoErrors($errors);
	}

	public function testMissingReturnInAbstractTraitMethod(): void
	{
		$errors = $this->runAnalyse([
			__DIR__ . '/traits/TraitWithAbstractMethod.php',
			__DIR__ . '/traits/ClassImplementingTraitWithAbstractMethod.php',
		]);
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUnititializedReadonlyPropertyAccessedInTrait(): void
	{
		$errors = $this->runAnalyse([
			__DIR__ . '/traits/uninitializedProperty/FooClass.php',
			__DIR__ . '/traits/uninitializedProperty/FooTrait.php',
		]);
		$this->assertCount(3, $errors);
		usort($errors, static fn (Error $a, Error $b) => $a->getLine() <=> $b->getLine());
		$expectedFile = sprintf('%s (in context of class TraitsUnititializedProperty\FooClass)', $this->fileHelper->normalizePath(__DIR__ . '/traits/uninitializedProperty/FooTrait.php'));

		$error = $errors[0];
		$this->assertSame('Access to an uninitialized readonly property TraitsUnititializedProperty\FooClass::$x.', $error->getMessage());
		$this->assertSame(15, $error->getLine());
		$this->assertSame($expectedFile, $error->getFile());

		$error = $errors[1];
		$this->assertSame('Access to an uninitialized @readonly property TraitsUnititializedProperty\FooClass::$y.', $error->getMessage());
		$this->assertSame(16, $error->getLine());
		$this->assertSame($expectedFile, $error->getFile());

		$error = $errors[2];
		$this->assertSame('Access to an uninitialized property TraitsUnititializedProperty\FooClass::$z.', $error->getMessage());
		$this->assertSame(17, $error->getLine());
		$this->assertSame($expectedFile, $error->getFile());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUninitializedPropertyDeclaredInTrait(): void
	{
		$directory = __DIR__ . '/traits/uninitializedPropertyDeclaration';
		$errors = $this->runAnalyse([
			$directory . '/FirstClass.php',
			$directory . '/SecondClass.php',
			$directory . '/FooTrait.php',
		]);

		$actual = [];
		foreach ($errors as $error) {
			$actual[] = [$error->getFile(), $error->getLine(), $error->getMessage()];
		}

		$expected = [];
		foreach (['FirstClass', 'SecondClass'] as $class) {
			$className = 'TraitsUninitializedPropertyDeclaration\\' . $class;
			$file = sprintf('%s (in context of class %s)', $this->fileHelper->normalizePath($directory . '/FooTrait.php'), $className);
			$expected[] = [$file, 10, sprintf('Class %s has an uninitialized readonly property $native. Assign it in the constructor.', $className)];
			$expected[] = [$file, 13, sprintf('Class %s has an uninitialized @readonly property $phpDoc. Assign it in the constructor.', $className)];
			$expected[] = [$file, 15, sprintf('Class %s has an uninitialized property $plain. Give it default value or assign it in the constructor.', $className)];
			$expected[] = [$file, 25, sprintf('Readonly property %s::$assignedTwice is already assigned.', $className)];
			$expected[] = [$file, 27, sprintf('@readonly property %s::$phpDocAssignedTwice is already assigned.', $className)];
		}

		sort($actual);
		sort($expected);
		$this->assertSame($expected, $actual);
	}

	/**
	 * @param string[] $files
	 * @return Error[]
	 */
	private function runAnalyse(array $files): array
	{
		$files = array_map(fn (string $file): string => $this->getFileHelper()->normalizePath($file), $files);
		/** @var Analyser $analyser */
		$analyser = self::getContainer()->getByType(Analyser::class);

		return $analyser->analyse($files)->getErrors();
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_unique(
			array_merge(
				parent::getAdditionalConfigFiles(),
				[
					__DIR__ . '/../../../conf/bleedingEdge.neon',
					__DIR__ . '/traits-integration.neon',
				],
			),
		);
	}

}
