<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ResultCache;

use Override;
use PHPStan\Analyser\AnalyserResult;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\FinalizerResult;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Command\Output;
use PHPStan\Command\Symfony\SymfonyOutput;
use PHPStan\Command\Symfony\SymfonyStyle;
use PHPStan\Dependency\ExportedNodeFetcher;
use PHPStan\Dependency\PackageDependencyResolver;
use PHPStan\File\FileHelper;
use PHPStan\File\FileStatSignatures;
use PHPStan\Php\ComposerPhpVersionFactory;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDoc\StubFilesProvider;
use PHPStan\Reflection\BetterReflection\SourceLocator\ComposerJsonAndInstalledJsonSourceLocatorMaker;
use PHPStan\Reflection\BetterReflection\SourceLocator\SymbolFinderInFiles;
use PHPStan\Reflection\BetterReflection\SourceStubber\ExtensionVersionProvider;
use PHPStan\Testing\PHPStanTestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle as SymfonyConsoleStyle;
use function array_keys;
use function file_put_contents;
use function is_file;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class ResultCacheManagerStubFilesTest extends PHPStanTestCase
{

	private string $directory;

	private string $a;

	private string $b;

	private string $stub;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$fileHelper = self::getContainer()->getByType(FileHelper::class);
		$this->directory = $fileHelper->normalizePath(sys_get_temp_dir() . '/phpstan-stub-files-' . uniqid());
		mkdir($this->directory . '/src', 0777, true);
		mkdir($this->directory . '/stubs', 0777, true);
		$this->a = $fileHelper->normalizePath($this->directory . '/src/a.php');
		$this->b = $fileHelper->normalizePath($this->directory . '/src/b.php');
		$this->stub = $fileHelper->normalizePath($this->directory . '/stubs/a.stub');
		file_put_contents($this->a, "<?php class StubCachea { public function m() {} }\n");
		file_put_contents($this->b, "<?php class StubCacheb {}\n");
		file_put_contents($this->stub, "<?php class StubCachea { /** @return int */ public function m() {} }\n");
	}

	#[Override]
	protected function tearDown(): void
	{
		foreach ([$this->a, $this->b, $this->stub, $this->directory . '/resultCache.php'] as $file) {
			if (!is_file($file)) {
				continue;
			}

			unlink($file);
		}
		@rmdir($this->directory . '/src');
		@rmdir($this->directory . '/stubs');
		@rmdir($this->directory);
	}

	public function testRestoredCacheHasNoStubFileErrorsAfterStubFileEdit(): void
	{
		$manager = $this->createManager();
		$resultCache = $manager->restore([$this->a, $this->b], false, false, null, $this->nullOutput());
		$this->assertTrue($resultCache->isFullAnalysis());
		$processed = $manager->process($this->analyserResult(), $resultCache, $this->nullOutput(), false, true);
		$this->assertTrue($processed->save(new FinalizerResult($processed->getAnalyserResult(), [], [])));

		$resultCache = $this->createManager()->restore([$this->a, $this->b], false, false, null, $this->nullOutput());
		$this->assertFalse($resultCache->isFullAnalysis());
		$this->assertFalse($resultCache->hasChangedStubFiles());
		$this->assertSame([], $resultCache->getFilesToAnalyse());
		$this->assertSame([$this->stub, $this->b], array_keys($resultCache->getErrors()));

		file_put_contents($this->stub, "<?php class StubCachea { /** @return string */ public function m() {} }\n");
		$resultCache = $this->createManager()->restore([$this->a, $this->b], false, false, null, $this->nullOutput());
		$this->assertFalse($resultCache->isFullAnalysis());
		$this->assertTrue($resultCache->hasChangedStubFiles());
		$this->assertSame([$this->a], $resultCache->getFilesToAnalyse());
		// A caller that does not validate the stub files again, like PHPStan Pro, reports what the
		// restored cache has. The errors of the stub files are from before the edit.
		$this->assertSame([$this->b], array_keys($resultCache->getErrors()));
	}

	private function analyserResult(): AnalyserResult
	{
		$exportedNodeFetcher = self::getContainer()->getByType(ExportedNodeFetcher::class);
		$exportedNodes = [];
		foreach ([$this->a, $this->b, $this->stub] as $file) {
			$exportedNodes[$file] = $exportedNodeFetcher->fetchNodes($file);
		}

		return new AnalyserResult(
			unorderedErrors: [
				new Error('An error of the stub file.', $this->stub, 1),
				new Error('An error.', $this->b, 1),
			],
			filteredPhpErrors: [],
			allPhpErrors: [],
			locallyIgnoredErrors: [],
			linesToIgnore: [],
			unmatchedLineIgnores: [],
			internalErrors: [],
			collectedData: LazyCollectedData::fromArray([]),
			dependencies: [
				$this->a => [$this->stub],
				$this->b => [],
			],
			usedTraitDependencies: [],
			valueDependencies: ['values' => [], 'dependents' => []],
			packageDependencies: [],
			exportedNodes: $exportedNodes,
			reachedInternalErrorsCountLimit: false,
			peakMemoryUsageBytes: 0,
			processedFiles: [$this->a, $this->b],
		);
	}

	private function createManager(): ResultCacheManager
	{
		$container = self::getContainer();
		$stubFile = $this->stub;
		$stubFilesProvider = new class ($stubFile) implements StubFilesProvider {

			public function __construct(private string $stubFile)
			{
			}

			#[Override]
			public function getStubFiles(): array
			{
				return [$this->stubFile];
			}

			#[Override]
			public function getProjectStubFiles(): array
			{
				return [$this->stubFile];
			}

		};

		return new ResultCacheManager(
			resultCacheMetaExtensions: $container->getExtensionsCollection(ResultCacheMetaExtension::class), // @phpstan-ignore classConstant.deprecatedInterface
			exportedNodeFetcher: $container->getByType(ExportedNodeFetcher::class),
			scanFileFinder: $container->getService('fileFinderScan'),
			stubFilesProvider: $stubFilesProvider,
			packageDependencyResolver: $container->getByType(PackageDependencyResolver::class),
			extensionVersionProvider: $container->getByType(ExtensionVersionProvider::class),
			cacheFilePath: $this->directory . '/resultCache.php',
			analysedPaths: [$this->directory . '/src'],
			analysedPathsFromConfig: [],
			composerAutoloaderProjectPaths: [],
			attributeServicesDirectories: [],
			attributeServicesClasses: [],
			usedLevel: '8',
			cliAutoloadFile: null,
			bootstrapFiles: [],
			scanFiles: [],
			scanDirectories: [],
			configStubFiles: [],
			fileReplacements: [],
			checkDependenciesOfProjectExtensionFiles: false,
			parametersNotInvalidatingCache: [],
			skipResultCacheIfOlderThanDays: 7,
			anchorDirectory: $this->directory,
			phpVersion: $container->getByType(PhpVersion::class),
			composerPhpVersionFactory: $container->getByType(ComposerPhpVersionFactory::class),
			fileStatSignatures: $container->getByType(FileStatSignatures::class),
			valueDependencyCollector: $container->getByType(ValueDependencyCollector::class),
			symbolFinderInFiles: $container->getByType(SymbolFinderInFiles::class),
			composerSourceLocatorMaker: $container->getByType(ComposerJsonAndInstalledJsonSourceLocatorMaker::class),
			tmpDir: $this->directory . '/tmp',
		);
	}

	private function nullOutput(): Output
	{
		$symfonyOutput = new NullOutput();

		return new SymfonyOutput($symfonyOutput, new SymfonyStyle(new SymfonyConsoleStyle(new StringInput(''), $symfonyOutput)));
	}

}
