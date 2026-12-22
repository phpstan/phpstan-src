<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Lexer;
use PhpParser\Node;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser\Php7;
use PHPStan\Analyser\Generics\TemplateArgumentObserver;
use PHPStan\Analyser\Ignore\IgnoredErrorHelper;
use PHPStan\Analyser\Ignore\IgnoreErrorsConfigFixer;
use PHPStan\Analyser\Ignore\IgnoreLexer;
use PHPStan\Analyser\Ignore\LineIgnoreFixer;
use PHPStan\Analyser\Ignore\UnmatchedIgnoreFixer;
use PHPStan\Collectors\Collector;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\File\FileReader;
use PHPStan\Fixable\FixCollectedFuncCallRule;
use PHPStan\Fixable\FooFuncCallCollector;
use PHPStan\Fixable\Patcher;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Parser\RichParser;
use PHPStan\Rules\AlwaysFailRule;
use PHPStan\Rules\DirectRegistry as DirectRuleRegistry;
use PHPStan\Rules\Rule;
use PHPStan\Rules\Traits\TraitDeclarationCollector;
use PHPStan\Rules\Traits\UsedTraitFilesCollector;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_filter;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function is_string;
use function sprintf;
use function str_replace;
use function strtoupper;
use function substr;
use const DIRECTORY_SEPARATOR;
use const PHP_OS;

class AnalyserTest extends PHPStanTestCase
{

	public function testReturnErrorIfIgnoredMessagesDoesNotOccur(): void
	{
		$result = $this->runAnalyser(['#Unknown error#'], true, __DIR__ . '/data/empty/empty.php', false);
		$this->assertSame([
			'Ignored error pattern #Unknown error# was not matched in reported errors.',
		], $result);
	}

	public function testDoNotReturnErrorIfIgnoredMessagesDoesNotOccurWithReportUnmatchedIgnoredErrorsOff(): void
	{
		$result = $this->runAnalyser(['#Unknown error#'], false, __DIR__ . '/data/empty/empty.php', false);
		$this->assertCount(0, $result);
	}

	public function testDoNotReturnErrorIfIgnoredMessagesDoNotOccurWhileAnalysingIndividualFiles(): void
	{
		$result = $this->runAnalyser(['#Unknown error#'], true, __DIR__ . '/data/empty/empty.php', true);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredError(): void
	{
		$result = $this->runAnalyser(['#Fail\.#'], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorMessage(): void
	{
		$result = $this->runAnalyser([['message' => '#Fail\.#']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorRawMessage(): void
	{
		$result = $this->runAnalyser([['rawMessage' => 'Fail.']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorMessageAndWrongIdentifier(): void
	{
		$result = $this->runAnalyser([['message' => '#Fail\.#', 'identifier' => 'wrong.identifier']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(2, $result);
		assert($result[0] instanceof Error);
		$this->assertSame('Fail.', $result[0]->getMessage());
		assert(is_string($result[1]));
		$this->assertSame('Ignored error pattern #Fail\.# (wrong.identifier) was not matched in reported errors.', $result[1]);
	}

	public function testFileWithAnIgnoredErrorRawMessageAndWrongIdentifier(): void
	{
		$result = $this->runAnalyser([['rawMessage' => 'Fail.', 'identifier' => 'wrong.identifier']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(2, $result);
		assert($result[0] instanceof Error);
		$this->assertSame('Fail.', $result[0]->getMessage());
		assert(is_string($result[1]));
		$this->assertSame('Ignored error "Fail." (wrong.identifier) was not matched in reported errors.', $result[1]);
	}

	public function testFileWithAnIgnoredWrongIdentifier(): void
	{
		$result = $this->runAnalyser([['identifier' => 'wrong.identifier']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(2, $result);
		assert($result[0] instanceof Error);
		$this->assertSame('Fail.', $result[0]->getMessage());
		assert(is_string($result[1]));
		$this->assertSame('Ignored error pattern wrong.identifier was not matched in reported errors.', $result[1]);
	}

	public function testFileWithAnIgnoredErrorMessageAndCorrectIdentifier(): void
	{
		$result = $this->runAnalyser([['message' => '#Fail\.#', 'identifier' => 'tests.alwaysFail']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorRawMessageAndCorrectIdentifier(): void
	{
		$result = $this->runAnalyser([['rawMessage' => 'Fail.', 'identifier' => 'tests.alwaysFail']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorIdentifier(): void
	{
		$result = $this->runAnalyser([['identifier' => 'tests.alwaysFail']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(0, $result);
	}

	public function testFileWithAnIgnoredErrorMessages(): void
	{
		$result = $this->runAnalyser([['messages' => ['#Fail\.#']]], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertEquals([], $result);
	}

	public function testFileWithAnIgnoredErrorRawMessages(): void
	{
		$result = $this->runAnalyser([['rawMessages' => ['Fail.']]], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertEquals([], $result);
	}

	public function testFileWithAnIgnoredErrorIdentifiers(): void
	{
		$result = $this->runAnalyser([['identifiers' => ['tests.alwaysFail']]], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testFileWithAnIgnoredErrorIdentifiersWithPath(): void
	{
		$result = $this->runAnalyser([['identifiers' => ['tests.alwaysFail'], 'path' => __DIR__ . '/data/bootstrap-error.php']], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testFileWithAnIgnoredErrorIdentifiersWithWrongIdentifier(): void
	{
		$result = $this->runAnalyser([['identifiers' => ['wrong.identifier']]], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(2, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertSame('Fail.', $result[0]->getMessage());
		assert(is_string($result[1]));
		$this->assertSame('Ignored error pattern wrong.identifier was not matched in reported errors.', $result[1]);
	}

	public function testFileWithAnIgnoredErrorIdentifierAndPathWithWrongIdentifier(): void
	{
		$result = $this->runAnalyser([[
			'identifier' => 'wrong.identifier',
			'path' => __DIR__ . '/data/bootstrap-error.php',
		]], true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(2, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertSame('Fail.', $result[0]->getMessage());
		$this->assertInstanceOf(Error::class, $result[1]);
		$expectedPath = str_replace('/', DIRECTORY_SEPARATOR, __DIR__ . '/data/bootstrap-error.php');
		$this->assertSame('Ignored error pattern wrong.identifier in path ' . $expectedPath . ' was not matched in reported errors.', $result[1]->getMessage());
	}

	public function testIgnoreErrorByPath(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/bootstrap-error.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorMultiByPath(): void
	{
		$ignoreErrors = [
			[
				'messages' => [
					'#First fail#',
					'#Second fail#',
				],
				'path' => __DIR__ . '/data/two-different-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-different-fails.php', false);
		$this->assertNoErrors($result);
	}

	public static function dataIgnoreErrorByPathAndCount(): iterable
	{
		yield [
			[
				[
					'message' => '#Fail\.#',
					'count' => 3,
					'path' => __DIR__ . '/data/two-fails.php',
				],
			],
		];

		yield [
			[
				[
					'message' => '#Fail\.#',
					'count' => 2,
					'path' => __DIR__ . '/data/two-fails.php',
				],
				[
					'message' => '#Fail\.#',
					'count' => 1,
					'path' => __DIR__ . '/data/two-fails.php',
				],
			],
		];

		yield [
			[
				[
					'message' => '#Fail\.#',
					'count' => 2,
					'path' => __DIR__ . '/data/two-fails.php',
				],
				[
					'message' => '#Fail\.#',
					'path' => __DIR__ . '/data/two-fails.php',
				],
			],
		];

		yield [
			[
				[
					'rawMessage' => 'Fail.',
					'count' => 3,
					'path' => __DIR__ . '/data/two-fails.php',
				],
			],
		];

		yield [
			[
				[
					'rawMessage' => 'Fail.',
					'count' => 2,
					'path' => __DIR__ . '/data/two-fails.php',
				],
				[
					'rawMessage' => 'Fail.',
					'count' => 1,
					'path' => __DIR__ . '/data/two-fails.php',
				],
			],
		];
	}

	/**
	 * @param mixed[] $ignoreErrors
	 */
	#[DataProvider('dataIgnoreErrorByPathAndCount')]
	public function testIgnoreErrorByPathAndCount(array $ignoreErrors): void
	{
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-fails.php', false);
		$this->assertNoErrors($result);
	}

	public static function dataTrueAndFalse(): array
	{
		return [
			[true],
			[false],
		];
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testIgnoreErrorByPathAndIdentifierCountsCorrectly(bool $onlyFiles): void
	{
		$ignoreErrors = [
			[
				'identifier' => 'tests.alwaysFail',
				'count' => 3,
				'path' => __DIR__ . '/data/two-fails.php',
			],
			[
				'identifier' => 'tests.alwaysFail',
				'count' => 2,
				'path' => __DIR__ . '/data/two-different-fails.php',
			],
		];

		$filesToAnalyze = [
			__DIR__ . '/data/two-fails.php',
			__DIR__ . '/data/two-different-fails.php',
		];
		$result = $this->runAnalyser($ignoreErrors, true, $filesToAnalyze, $onlyFiles);
		$this->assertNoErrors($result);
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testIgnoreErrorByPathAndCountMoreThanExpected(bool $onlyFiles): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'count' => 1,
				'path' => __DIR__ . '/data/two-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-fails.php', $onlyFiles);
		$this->assertCount(3, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertSame('Fail.', $result[0]->getMessage());
		$this->assertSame(6, $result[0]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[0]->getFile());

		$this->assertInstanceOf(Error::class, $result[1]);
		$this->assertSame('Fail.', $result[1]->getMessage());
		$this->assertSame(7, $result[1]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[1]->getFile());

		$this->assertInstanceOf(Error::class, $result[2]);
		$this->assertStringContainsString('Ignored error pattern #Fail\.#', $result[2]->getMessage());
		$this->assertStringContainsString('is expected to occur 1 time, but occurred 3 times.', $result[2]->getMessage());
		$this->assertSame(5, $result[2]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[2]->getFile());
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testIgnoreErrorByPathAndCountLessThanExpected(bool $onlyFiles): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'count' => 4,
				'path' => __DIR__ . '/data/two-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-fails.php', $onlyFiles);
		$this->assertCount(1, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertStringContainsString('Ignored error pattern #Fail\.#', $result[0]->getMessage());
		$this->assertStringContainsString('is expected to occur 4 times, but occurred only 3 times.', $result[0]->getMessage());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[0]->getFile());
		$this->assertSame(5, $result[0]->getLine());
	}

	public function testIgnoreErrorByPathAndCountMissing(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Some custom error\.#',
				'count' => 2,
				'path' => __DIR__ . '/data/two-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-fails.php', false);
		$this->assertCount(4, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertSame('Fail.', $result[0]->getMessage());
		$this->assertSame(5, $result[0]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[0]->getFile());

		$this->assertInstanceOf(Error::class, $result[1]);
		$this->assertSame('Fail.', $result[1]->getMessage());
		$this->assertSame(6, $result[1]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[1]->getFile());

		$this->assertInstanceOf(Error::class, $result[2]);
		$this->assertSame('Fail.', $result[2]->getMessage());
		$this->assertSame(7, $result[2]->getLine());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[2]->getFile());

		$this->assertInstanceOf(Error::class, $result[3]);
		$this->assertStringContainsString('Ignored error pattern #Some custom error\.# in path', $result[3]->getMessage());
		$this->assertStringContainsString('was not matched in reported errors.', $result[3]->getMessage());
		$this->assertSamePaths(__DIR__ . '/data/two-fails.php', $result[2]->getFile());
	}

	public function testIgnoreErrorByPathAndCountInOrderOfEntries(): void
	{
		// each occurrence goes to the first entry that still has room for it, whether
		// the entry matches only this message or any message with "Fail" in it
		$ignoreErrors = [
			[
				'message' => '#^Fail\.$#',
				'count' => 1,
				'path' => __DIR__ . '/data/two-fails.php',
			],
			[
				'message' => '#^Other fail\.$#',
				'count' => 1,
				'path' => __DIR__ . '/data/two-fails.php',
			],
			[
				'message' => '#Fail#',
				'count' => 1,
				'path' => __DIR__ . '/data/two-fails.php',
			],
			[
				'rawMessage' => 'Fail.',
				'count' => 5,
				'path' => __DIR__ . '/data/two-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-fails.php', false);
		$this->assertCount(4, $result);

		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertStringContainsString('Ignored error pattern #^Fail\.$# in path', $result[0]->getMessage());
		$this->assertStringContainsString('is expected to occur 1 time, but occurred 3 times.', $result[0]->getMessage());

		$this->assertInstanceOf(Error::class, $result[1]);
		$this->assertStringContainsString('Ignored error pattern #Fail# in path', $result[1]->getMessage());
		$this->assertStringContainsString('is expected to occur 1 time, but occurred 2 times.', $result[1]->getMessage());

		$this->assertInstanceOf(Error::class, $result[2]);
		$this->assertStringContainsString('Ignored error pattern #^Other fail\.$# in path', $result[2]->getMessage());
		$this->assertStringContainsString('was not matched in reported errors.', $result[2]->getMessage());

		$this->assertInstanceOf(Error::class, $result[3]);
		$this->assertStringContainsString('Ignored error "Fail." in path', $result[3]->getMessage());
		$this->assertStringContainsString('is expected to occur 5 times, but occurred only 1 time.', $result[3]->getMessage());
	}

	public function testIgnoreErrorByPaths(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'paths' => [__DIR__ . '/data/bootstrap-error.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorRawByPaths(): void
	{
		$ignoreErrors = [
			[
				'rawMessage' => 'Fail.',
				'paths' => [__DIR__ . '/data/bootstrap-error.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorByMessageIdentifierAndSecondPath(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'identifier' => 'tests.alwaysFail',
				'paths' => [
					__DIR__ . '/data/another-path.php',
					__DIR__ . '/data/bootstrap-error.php',
				],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorByPathsRequiresMatchingIdentifier(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'identifier' => 'wrong.identifier',
				'paths' => [__DIR__ . '/data/bootstrap-error.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(1, $result);
		$this->assertInstanceOf(Error::class, $result[0]);
		$this->assertSame('Fail.', $result[0]->getMessage());
	}

	public function testIgnoreErrorMultiByPaths(): void
	{
		$ignoreErrors = [
			[
				'messages' => [
					'#First fail#',
					'#Second fail#',
				],
				'paths' => [__DIR__ . '/data/two-different-fails.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/two-different-fails.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorByPathsMultipleUnmatched(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'paths' => [__DIR__ . '/data/bootstrap-error.php', __DIR__ . '/data/another-path.php', '/data/yet-another-path.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(1, $result);
		$this->assertIsString($result[0]);
		$this->assertStringContainsString('Ignored error pattern #Fail\.# in paths: ', $result[0]);
		$this->assertStringContainsString('was not matched in reported errors', $result[0]);
	}

	public function testIgnoreErrorByPathsUnmatched(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'paths' => [__DIR__ . '/data/bootstrap-error.php', __DIR__ . '/data/another-path.php'],
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(1, $result);
		$this->assertIsString($result[0]);
		$this->assertStringContainsString('Ignored error pattern #Fail\.# in path ', $result[0]);
		$this->assertStringContainsString('was not matched in reported errors', $result[0]);
	}

	public function testIgnoreErrorByPathsUnmatchedExplicitReportUnmatched(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'paths' => [__DIR__ . '/data/bootstrap-error.php', __DIR__ . '/data/another-path.php'],
				'reportUnmatched' => true,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap-error.php', false);
		$this->assertCount(1, $result);
		$this->assertIsString($result[0]);
		$this->assertStringContainsString('Ignored error pattern #Fail\.# in path ', $result[0]);
		$this->assertStringContainsString('was not matched in reported errors', $result[0]);
	}

	public function testIgnoreErrorNotFoundInPath(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/not-existent-path.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/empty/empty.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error pattern #Fail\.# in path ' . __DIR__ . '/data/not-existent-path.php was not matched in reported errors.', $result[0]);
	}

	public function testIgnoreErrorNotFoundInPathExplicitReportUnmatched(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/not-existent-path.php',
				'reportUnmatched' => true,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/empty/empty.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error pattern #Fail\.# in path ' . __DIR__ . '/data/not-existent-path.php was not matched in reported errors.', $result[0]);
	}

	public static function dataIgnoreErrorInTraitUsingClassFilePath(): array
	{
		return [
			[
				__DIR__ . '/data/traits-ignore/Foo.php',
			],
			[
				__DIR__ . '/data/traits-ignore/FooTrait.php',
			],
		];
	}

	#[DataProvider('dataIgnoreErrorInTraitUsingClassFilePath')]
	public function testIgnoreErrorInTraitUsingClassFilePath(string $pathToIgnore): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => $pathToIgnore,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, [
			__DIR__ . '/data/traits-ignore/Foo.php',
			__DIR__ . '/data/traits-ignore/FooTrait.php',
		], true);
		$this->assertNoErrors($result);
	}

	#[DataProvider('dataIgnoreErrorInTraitUsingClassFilePath')]
	public function testIgnoreErrorInTraitUsingClassFilePathWithPartialAnalysis(string $pathToIgnore): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => $pathToIgnore,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, [
			__DIR__ . '/data/traits-ignore/Foo.php',
		], true);
		$this->assertNoErrors($result);
	}

	public function testIgnoredErrorMissingMessage(): void
	{
		$ignoreErrors = [
			[
				'path' => __DIR__ . '/data/empty/empty.php',
			],
		];

		$expectedPath = __DIR__;

		if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
			$expectedPath = str_replace('\\', '\\\\', $expectedPath);
		}

		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/empty/empty.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error {"path":"' . $expectedPath . '/data/empty/empty.php"} is missing a message or an identifier.', $result[0]);
	}

	public function testReportMultipleParserErrorsAtOnce(): void
	{
		$result = $this->runAnalyser([], false, __DIR__ . '/data/multipleParseErrors.php', false);
		$this->assertCount(2, $result);

		/** @var Error $errorOne */
		$errorOne = $result[0];
		$this->assertSame('Syntax error, unexpected T_IS_EQUAL, expecting T_VARIABLE on line 3', $errorOne->getMessage());
		$this->assertSame(3, $errorOne->getLine());

		/** @var Error $errorTwo */
		$errorTwo = $result[1];
		$this->assertSame('Syntax error, unexpected EOF on line 10', $errorTwo->getMessage());
		$this->assertSame(10, $errorTwo->getLine());
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testDoNotReportUnmatchedIgnoredErrorsFromPathIfPathWasNotAnalysed(bool $onlyFiles): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/bootstrap-error.php',
			],
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/two-fails.php',
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, [
			__DIR__ . '/data/two-fails.php',
		], $onlyFiles);
		$this->assertNoErrors($result);
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testDoNotReportUnmatchedIgnoredErrorsFromPathWithCountIfPathWasNotAnalysed(bool $onlyFiles): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/bootstrap-error.php',
				'count' => 2,
			],
			[
				'message' => '#Fail\.#',
				'path' => __DIR__ . '/data/two-fails.php',
				'count' => 3,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, [
			__DIR__ . '/data/two-fails.php',
		], $onlyFiles);
		$this->assertNoErrors($result);
	}

	public function testIgnoreNextLine(): void
	{
		$result = $this->runAnalyser([], false, [
			__DIR__ . '/data/ignore-next-line.php',
		], true);
		$this->assertCount(5, $result);
		foreach ([10, 20, 24, 31, 50] as $i => $line) {
			$this->assertArrayHasKey($i, $result);
			$this->assertInstanceOf(Error::class, $result[$i]);
			$this->assertSame('Fail.', $result[$i]->getMessage());
			$this->assertSame($line, $result[$i]->getLine());
		}
	}

	public function testIgnoreNextLineUnmatched(): void
	{
		$result = $this->runAnalyser([], true, [
			__DIR__ . '/data/ignore-next-line-unmatched.php',
		], true);
		$this->assertCount(2, $result);
		foreach ([11, 15] as $i => $line) {
			$this->assertArrayHasKey($i, $result);
			$this->assertInstanceOf(Error::class, $result[$i]);
			$this->assertStringContainsString('No error to ignore is reported on line', $result[$i]->getMessage());
			$this->assertSame($line, $result[$i]->getLine());
		}

		$file = $result[0]->getFilePath();
		$contents = FileReader::read($file);
		$patched = (new Patcher())->apply([$file => $contents], [$result[0]->getFixedErrorDiffs(), $result[1]->getFixedErrorDiffs()]);
		$this->assertSame(2, $patched['appliedCount']);
		$this->assertSame(
			str_replace(["\t\t/** @phpstan-ignore-next-line */\n", "\t\t * @phpstan-ignore-next-line\n"], '', $contents),
			$patched['contents'][$file],
		);
	}

	public function testFixIgnoresOfAllLineErrors(): void
	{
		$result = $this->runAnalyser([], false, [
			__DIR__ . '/data/ignore-next-line.php',
		], true, true);
		$allLineErrors = array_values(array_filter($result, static fn ($error) => $error instanceof Error && $error->getIdentifier() === 'ignore.allLineErrors'));
		$this->assertSame([13, 16, 19, 23, 30, 37, 44, 48], array_map(static fn (Error $error) => $error->getLine(), $allLineErrors));

		// the next-line tag that is not the last tag of its PHPDoc ignores a line without errors
		$this->assertSame([], $allLineErrors[7]->getFixedErrorDiffs());

		$file = $allLineErrors[0]->getFilePath();
		$contents = FileReader::read($file);
		$patched = (new Patcher())->apply([$file => $contents], array_map(static fn (Error $error) => $error->getFixedErrorDiffs(), array_slice($allLineErrors, 0, 7)));
		$this->assertSame(7, $patched['appliedCount']);
		$this->assertSame(
			str_replace(
				[
					'@phpstan-ignore-next-line */',
					"// @phpstan-ignore-next-line\n",
					"\t * @phpstan-ignore-next-line\n\t\t */",
					"@phpstan-ignore-next-line Some very loooooooooooooooooooooooooooooooooooooooooooon\n\t\t *                           coooooooooooooooooooooooooooooooooooooooooooooooooomment\n\t\t *                           on many lines.",
				],
				[
					'@phpstan-ignore tests.alwaysFail */',
					"// @phpstan-ignore tests.alwaysFail\n",
					"\t * @phpstan-ignore tests.alwaysFail\n\t\t */",
					'@phpstan-ignore tests.alwaysFail (Some very loooooooooooooooooooooooooooooooooooooooooooon coooooooooooooooooooooooooooooooooooooooooooooooooomment on many lines.)',
				],
				$contents,
			),
			$patched['contents'][$file],
		);
	}

	public function testFixIgnoreOfAllLineErrorsWithCollectedDataRuleError(): void
	{
		$result = $this->runAnalyser([], false, [
			__DIR__ . '/data/ignore-all-line-errors-collected.php',
		], true, true, [new FooFuncCallCollector()], [new FixCollectedFuncCallRule(self::getContainer()->getService('currentPhpVersionRichParser'))]);
		$allLineErrors = array_values(array_filter($result, static fn ($error) => $error instanceof Error && $error->getIdentifier() === 'ignore.allLineErrors'));
		$this->assertCount(1, $allLineErrors);

		$file = $allLineErrors[0]->getFilePath();
		$contents = FileReader::read($file);
		$patched = (new Patcher())->apply([$file => $contents], [$allLineErrors[0]->getFixedErrorDiffs()]);
		$this->assertSame(1, $patched['appliedCount']);
		$this->assertSame(
			str_replace('@phpstan-ignore-next-line', '@phpstan-ignore tests.alwaysFail, tests.renameFoo', $contents),
			$patched['contents'][$file],
		);
	}

	#[DataProvider('dataTrueAndFalse')]
	public function testIgnoreLine(bool $reportUnmatchedIgnoredErrors): void
	{
		$result = $this->runAnalyser([], $reportUnmatchedIgnoredErrors, [
			__DIR__ . '/data/ignore-line.php',
		], true);
		$this->assertCount($reportUnmatchedIgnoredErrors ? 4 : 3, $result);
		foreach ([10, 19, 22] as $i => $line) {
			$this->assertArrayHasKey($i, $result);
			$this->assertInstanceOf(Error::class, $result[$i]);
			$this->assertSame('Fail.', $result[$i]->getMessage());
			$this->assertSame($line, $result[$i]->getLine());
		}

		if (!$reportUnmatchedIgnoredErrors) {
			return;
		}

		$this->assertArrayHasKey(3, $result);
		$this->assertInstanceOf(Error::class, $result[3]);
		$this->assertSame('No error to ignore is reported on line 26.', $result[3]->getMessage());
		$this->assertSame(26, $result[3]->getLine());
	}

	public function testIgnoreErrorExplicitReportUnmatchedDisable(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail#',
				'reportUnmatched' => false,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorExplicitReportUnmatchedDisableRaw(): void
	{
		$ignoreErrors = [
			[
				'rawMessage' => 'Fail.',
				'reportUnmatched' => false,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorExplicitReportUnmatchedDisableMulti(): void
	{
		$ignoreErrors = [
			[
				'message' => ['#Fail#'],
				'reportUnmatched' => false,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, true, __DIR__ . '/data/bootstrap.php', false);
		$this->assertNoErrors($result);
	}

	public function testIgnoreErrorExplicitReportUnmatchedEnable(): void
	{
		$ignoreErrors = [
			[
				'message' => '#Fail#',
				'reportUnmatched' => true,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error pattern #Fail# was not matched in reported errors.', $result[0]);
	}

	public function testIgnoreErrorExplicitReportUnmatchedEnableRaw(): void
	{
		$ignoreErrors = [
			[
				'rawMessage' => 'Fail.',
				'reportUnmatched' => true,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error "Fail." was not matched in reported errors.', $result[0]);
	}

	public function testIgnoreErrorExplicitReportUnmatchedEnableMulti(): void
	{
		$ignoreErrors = [
			[
				'messages' => ['#Fail#'],
				'reportUnmatched' => true,
			],
		];
		$result = $this->runAnalyser($ignoreErrors, false, __DIR__ . '/data/bootstrap.php', false);
		$this->assertCount(1, $result);
		$this->assertSame('Ignored error pattern #Fail# was not matched in reported errors.', $result[0]);
	}

	/**
	 * @param mixed[] $ignoreErrors
	 * @param string|string[] $filePaths
	 * @param list<Collector<Node, mixed>> $collectors
	 * @param list<Rule<CollectedDataNode>> $collectedDataRules
	 * @return string[]|Error[]
	 */
	private function runAnalyser(
		array $ignoreErrors,
		bool $reportUnmatchedIgnoredErrors,
		$filePaths,
		bool $onlyFiles,
		bool $reportIgnoresWithoutComments = false,
		array $collectors = [],
		array $collectedDataRules = [],
	): array
	{
		$analyser = $this->createAnalyser($reportIgnoresWithoutComments, $collectors);

		if (is_string($filePaths)) {
			$filePaths = [$filePaths];
		}

		$ignoredErrorHelper = new IgnoredErrorHelper(
			$this->getFileHelper(),
			self::getContainer()->getByType(IgnoreErrorsConfigFixer::class),
			self::getContainer()->getService('fileExcluderAnalyse'),
			$ignoreErrors,
			$reportUnmatchedIgnoredErrors,
			$filePaths,
			[],
		);
		$ignoredErrorHelperResult = $ignoredErrorHelper->initialize();
		if (count($ignoredErrorHelperResult->getErrors()) > 0) {
			return $ignoredErrorHelperResult->getErrors();
		}

		$normalizedFilePaths = array_map(fn (string $path): string => $this->getFileHelper()->normalizePath($path), $filePaths);

		$analyserResult = $analyser->analyse($normalizedFilePaths);

		$finalizer = new AnalyserResultFinalizer(
			new DirectRuleRegistry($collectedDataRules),
			new DirectExtensionsCollection([]),
			new DirectExtensionsCollection([]),
			self::getContainer()->getByType(RuleErrorTransformer::class),
			$this->createScopeFactory(
				self::createReflectionProvider(),
				self::getContainer()->getService('typeSpecifier'),
			),
			new LocalIgnoresProcessor(),
			self::getContainer()->getByType(UnmatchedIgnoreFixer::class),
			self::getContainer()->getByType(LineIgnoreFixer::class),
			$reportUnmatchedIgnoredErrors,
			self::getContainer()->getByType(ValueDependencyCollector::class),
			false,
		);
		$analyserResult = $finalizer->finalize($analyserResult, $onlyFiles, false)->getAnalyserResult();

		$ignoredErrorHelperProcessedResult = $ignoredErrorHelperResult->process($analyserResult->getErrors(), $onlyFiles, $normalizedFilePaths, $analyserResult->hasReachedInternalErrorsCountLimit(), false, $analyserResult->getLazyCollectedData());
		$errors = $ignoredErrorHelperProcessedResult->getNotIgnoredErrors();
		$errors = array_merge($errors, $ignoredErrorHelperProcessedResult->getOtherIgnoreMessages());
		if ($analyserResult->hasReachedInternalErrorsCountLimit()) {
			$errors[] = sprintf('Reached internal errors count limit of %d, exiting...', 50);
		}

		return array_merge(
			$errors,
			array_map(static fn (InternalError $internalError) => $internalError->getMessage(), $analyserResult->getInternalErrors()),
		);
	}

	/**
	 * @param list<Collector<Node, mixed>> $collectors
	 */
	private function createAnalyser(bool $reportIgnoresWithoutComments, array $collectors): Analyser
	{
		$ruleRegistry = new DirectRuleRegistry([
			new AlwaysFailRule(),
		]);
		// registered on every level, they tell which files are analysed together with their traits
		$collectorRegistry = new CollectorRegistry([...$collectors, new TraitDeclarationCollector(), new UsedTraitFilesCollector()]);

		$reflectionProvider = self::createReflectionProvider();
		$fileHelper = $this->getFileHelper();

		$container = self::getContainer();
		$typeSpecifier = $container->getService('typeSpecifier');

		$nodeScopeResolver = new NodeScopeResolver(
			$container,
			$container->getByType(TemplateArgumentObserver::class),
			$fileHelper,
			$container->getExtensionsCollection(PerFileAnalysisResettable::class),
			$container->getByType(ExpressionResultFactory::class),
			$container->getByType(StatementsHandler::class),
		);
		$lexer = new Lexer();
		$fileAnalyser = new FileAnalyser(
			self::createScopeFactory($reflectionProvider, $typeSpecifier),
			$nodeScopeResolver,
			new RichParser(
				new Php7($lexer),
				new NameResolver(),
				$container->getExtensionsCollection(NodeVisitor::class),
				new IgnoreLexer(),
			),
			new DirectExtensionsCollection([]),
			new DirectExtensionsCollection([]),
			$container->getByType(RuleErrorTransformer::class),
			new LocalIgnoresProcessor(),
			$reportIgnoresWithoutComments,
			$container->getByType(ValueDependencyCollector::class),
			$container->getByType(DependencyResolver::class),
		);

		return new Analyser(
			$fileAnalyser,
			$ruleRegistry,
			$collectorRegistry,
			$nodeScopeResolver,
			50,
		);
	}

}
