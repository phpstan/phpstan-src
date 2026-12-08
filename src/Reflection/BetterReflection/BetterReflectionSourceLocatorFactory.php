<?php declare(strict_types = 1);

namespace PHPStan\Reflection\BetterReflection;

use Phar;
use PhpParser\Parser;
use PHPStan\BetterReflection\SourceLocator\Ast\Locator;
use PHPStan\BetterReflection\SourceLocator\SourceStubber\PhpStormStubsSourceStubber;
use PHPStan\BetterReflection\SourceLocator\SourceStubber\ReflectionSourceStubber;
use PHPStan\BetterReflection\SourceLocator\Type\AggregateSourceLocator;
use PHPStan\BetterReflection\SourceLocator\Type\Composer\Psr\Psr4Mapping;
use PHPStan\BetterReflection\SourceLocator\Type\EvaledCodeSourceLocator;
use PHPStan\BetterReflection\SourceLocator\Type\PhpInternalSourceLocator;
use PHPStan\BetterReflection\SourceLocator\Type\SourceLocator;
use PHPStan\Cache\Cache;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileHelper;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\BetterReflection\SourceLocator\AutoloadFunctionsSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\AutoloadSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\BootstrapAutoloaderExceptionReporter;
use PHPStan\Reflection\BetterReflection\SourceLocator\CachedPhpInternalSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\ComposerJsonAndInstalledJsonSourceLocatorMaker;
use PHPStan\Reflection\BetterReflection\SourceLocator\FileNodesFetcher;
use PHPStan\Reflection\BetterReflection\SourceLocator\LazySourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedDirectorySourceLocatorFactory;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedDirectorySourceLocatorGroup;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedDirectorySourceLocatorRepository;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedPsrAutoloaderLocatorFactory;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedSingleFileSourceLocatorRepository;
use PHPStan\Reflection\BetterReflection\SourceLocator\PhpVersionBlacklistSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\ReflectionClassSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\RewriteClassAliasSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\SkipBundledPolyfillSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\SkipClassAliasSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\SkipPolyfillSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\UnconditionalBuiltinSourceLocator;
use PHPStan\Reflection\SignatureMap\UnconditionalBuiltinProvider;
use function array_merge;
use function array_unique;
use function count;
use function extension_loaded;
use function is_dir;
use function is_file;
use const PHP_VERSION_ID;

#[AutowiredService]
final class BetterReflectionSourceLocatorFactory
{

	/**
	 * @param string[] $scanFiles
	 * @param string[] $scanDirectories
	 * @param string[] $analysedPaths
	 * @param string[] $composerAutoloaderProjectPaths
	 * @param string[] $analysedPathsFromConfig
	 */
	public function __construct(
		#[AutowiredParameter(ref: '@phpParserDecorator')]
		private Parser $parser,
		#[AutowiredParameter(ref: '@php8PhpParser')]
		private Parser $php8Parser,
		private Cache $cache,
		private FileHelper $fileHelper,
		private PhpVersion $phpVersion,
		private PhpStormStubsSourceStubber $phpstormStubsSourceStubber,
		private SourceStubber\ExtensionVersionProvider $extensionVersionProvider,
		private ReflectionSourceStubber $reflectionSourceStubber,
		private OptimizedSingleFileSourceLocatorRepository $optimizedSingleFileSourceLocatorRepository,
		private OptimizedDirectorySourceLocatorRepository $optimizedDirectorySourceLocatorRepository,
		private OptimizedDirectorySourceLocatorFactory $optimizedDirectorySourceLocatorFactory,
		private ComposerJsonAndInstalledJsonSourceLocatorMaker $composerJsonAndInstalledJsonSourceLocatorMaker,
		private OptimizedPsrAutoloaderLocatorFactory $optimizedPsrAutoloaderLocatorFactory,
		private FileNodesFetcher $fileNodesFetcher,
		private BootstrapAutoloaderExceptionReporter $bootstrapAutoloaderExceptionReporter,
		private UnconditionalBuiltinProvider $unconditionalBuiltinProvider,
		#[AutowiredParameter]
		private array $scanFiles,
		#[AutowiredParameter]
		private array $scanDirectories,
		#[AutowiredParameter]
		private array $analysedPaths,
		#[AutowiredParameter]
		private array $composerAutoloaderProjectPaths,
		#[AutowiredParameter]
		private array $analysedPathsFromConfig,
		#[AutowiredParameter(ref: '%sourceLocatorPlaygroundMode%')]
		private bool $playgroundMode, // makes all PHPStan classes in the PHAR discoverable with PSR-4
		#[AutowiredParameter]
		private ?string $singleReflectionFile,
	)
	{
	}

	public function create(): SourceLocator
	{
		$initializer = function () {
			$locators = [
				$this->optimizedSingleFileSourceLocatorRepository->getOrCreate(
					PHP_VERSION_ID < 80500
						? __DIR__ . '/../../../stubs/runtime/Attribute84.php'
						: __DIR__ . '/../../../stubs/runtime/Attribute85.php',
				),
			];

			if ($this->singleReflectionFile !== null) {
				$locators[] = $this->optimizedSingleFileSourceLocatorRepository->getOrCreate($this->singleReflectionFile);
			}

			$astLocator = new Locator($this->parser);
			$astPhp8Locator = new Locator($this->php8Parser);
			$phpInternalSourceLocator = new SkipClassAliasSourceLocator(new CachedPhpInternalSourceLocator(
				new PhpInternalSourceLocator($astPhp8Locator, $this->phpstormStubsSourceStubber),
				$this->cache,
				$this->phpVersion,
				$this->phpstormStubsSourceStubber,
				$this->extensionVersionProvider,
			));
			$locators[] = new UnconditionalBuiltinSourceLocator($phpInternalSourceLocator, $this->unconditionalBuiltinProvider, $this->phpVersion);
			$locators[] = $this->skipBundledPolyfills(new AutoloadFunctionsSourceLocator(
				new AutoloadSourceLocator($this->fileNodesFetcher, false),
				new ReflectionClassSourceLocator(
					$astLocator,
					$this->reflectionSourceStubber,
				),
				$this->bootstrapAutoloaderExceptionReporter,
			));

			$analysedDirectories = [];
			$analysedFiles = [];

			foreach (array_merge($this->analysedPaths, $this->analysedPathsFromConfig) as $analysedPath) {
				if (is_file($analysedPath)) {
					$analysedFiles[] = $analysedPath;
					continue;
				}

				if (!is_dir($analysedPath)) {
					continue;
				}

				$analysedDirectories[] = $analysedPath;
			}

			$fileLocators = [];
			$analysedFiles = array_unique(array_merge($analysedFiles, $this->scanFiles));
			foreach ($analysedFiles as $analysedFile) {
				$fileLocators[] = $this->optimizedSingleFileSourceLocatorRepository->getOrCreate($analysedFile);
			}

			// The directory locators - the analysed and scanned directories here, the Composer classmap
			// paths below - are scanned together once they are all known, the way
			// PreForkDirectorySymbolScanner does it before forking: a file two of them reach is looked
			// at once.
			$batch = $this->optimizedDirectorySourceLocatorFactory->createBatch();
			try {
				$directories = array_unique(array_merge($analysedDirectories, $this->scanDirectories));
				$directoryLocators = [];
				foreach ($directories as $directory) {
					$directoryLocators[] = $this->optimizedDirectorySourceLocatorRepository->getOrCreate($directory, $batch);
				}
				if ($directoryLocators !== []) {
					$fileLocators[] = OptimizedDirectorySourceLocatorGroup::create($directoryLocators);
				}

				$composerLocators = [];

				foreach ($this->composerAutoloaderProjectPaths as $composerAutoloaderProjectPath) {
					$locator = $this->composerJsonAndInstalledJsonSourceLocatorMaker->create($composerAutoloaderProjectPath, $batch);
					if ($locator === null) {
						continue;
					}
					$composerLocators[] = $locator;
				}
			} finally {
				$batch->scan();
			}

			if (count($composerLocators) > 0) {
				$fileLocators[] = new SkipPolyfillSourceLocator(new AggregateSourceLocator($composerLocators), $this->phpVersion);
			}

			if (extension_loaded('phar')) {
				$pharProtocolPath = Phar::running();
				if ($pharProtocolPath !== '') {
					$mappings = [
						'PHPStan\\BetterReflection\\' => [$pharProtocolPath . '/vendor/ondrejmirtes/better-reflection/src/'],
					];
					if ($this->playgroundMode) {
						$mappings['PHPStan\\'] = [$pharProtocolPath . '/src/'];
					} else {
						$mappings['PHPStan\\Testing\\'] = [$pharProtocolPath . '/src/Testing/'];
					}
					$fileLocators[] = $this->optimizedPsrAutoloaderLocatorFactory->create(
						Psr4Mapping::fromArrayMappings($mappings),
					);
				}
			}

			$locators[] = new RewriteClassAliasSourceLocator(new AggregateSourceLocator($fileLocators));
			$locators[] = $phpInternalSourceLocator;

			$locators[] = $this->skipBundledPolyfills(new AutoloadSourceLocator($this->fileNodesFetcher, true));
			$locators[] = new PhpVersionBlacklistSourceLocator(new PhpInternalSourceLocator($astLocator, $this->reflectionSourceStubber), $this->phpstormStubsSourceStubber);
			$locators[] = new PhpVersionBlacklistSourceLocator(new EvaledCodeSourceLocator($astLocator, $this->reflectionSourceStubber), $this->phpstormStubsSourceStubber);

			return new AggregateSourceLocator($locators);
		};

		// no MemoizingSourceLocator here - located reflections are already memoized
		// by MemoizingReflector, a second cache layer would only pin them in memory twice
		return new LazySourceLocator($initializer);
	}

	/**
	 * Symbols of the polyfills bundled with PHPStan are declared in the PHPStan process,
	 * but they aren't part of the analysed project.
	 */
	private function skipBundledPolyfills(SourceLocator $sourceLocator): SourceLocator
	{
		$phpstanDirectories = [__DIR__ . '/../../..'];
		if (extension_loaded('phar')) {
			$pharProtocolPath = Phar::running();
			if ($pharProtocolPath !== '') {
				$phpstanDirectories[] = $pharProtocolPath;
			}
		}

		return new SkipBundledPolyfillSourceLocator($sourceLocator, $this->fileHelper, $phpstanDirectories);
	}

}
