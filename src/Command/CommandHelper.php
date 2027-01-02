<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Composer\Semver\Semver;
use Nette\DI\Helpers;
use Nette\DI\InvalidConfigurationException;
use Nette\DI\ServiceCreationException;
use Nette\FileNotFoundException;
use Nette\InvalidStateException;
use Nette\Schema\ValidationException;
use Nette\Utils\AssertionException;
use Nette\Utils\Strings;
use PHPStan\Cache\FileCacheStorage;
use PHPStan\Command\Symfony\SymfonyOutput;
use PHPStan\Command\Symfony\SymfonyStyle;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\DependencyInjection\DuplicateIncludedFilesException;
use PHPStan\DependencyInjection\InvalidExcludePathsException;
use PHPStan\DependencyInjection\InvalidIgnoredErrorPatternsException;
use PHPStan\DependencyInjection\LoaderFactory;
use PHPStan\DependencyInjection\MissingImplementedInterfaceInServiceWithTagException;
use PHPStan\ExtensionInstaller\GeneratedConfig;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileFinder;
use PHPStan\File\FileHelper;
use PHPStan\File\ParentDirectoryRelativePathHelper;
use PHPStan\File\SimpleRelativePathHelper;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Internal\DirectoryCreator;
use PHPStan\Internal\DirectoryCreatorException;
use PHPStan\Process\ForkedChildCrashReporter;
use PHPStan\Process\Restart\RestartExtensionRegistry;
use PHPStan\Process\Restart\RestartManager;
use PHPStan\ShouldNotHappenException;
use ReflectionClass;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function class_exists;
use function count;
use function dirname;
use function error_get_last;
use function get_class;
use function getcwd;
use function gettype;
use function implode;
use function ini_get;
use function ini_set;
use function is_dir;
use function is_file;
use function is_readable;
use function is_string;
use function register_shutdown_function;
use function spl_autoload_functions;
use function sprintf;
use function str_contains;
use function str_repeat;
use function sys_get_temp_dir;
use const DIRECTORY_SEPARATOR;
use const E_ERROR;
use const PHP_VERSION_ID;

final class CommandHelper
{

	public const DEFAULT_LEVEL = '0';

	public const MEMORY_LIMIT_CRASH_MESSAGE = 'PHPStan process crashed because it reached configured PHP memory limit';

	private static ?string $reservedMemory = null;

	/**
	 * @param string[] $paths
	 * @param string[] $composerAutoloaderProjectPaths
	 *
	 * @throws InceptionNotSuccessfulException
	 */
	public static function begin(
		InputInterface $input,
		OutputInterface $output,
		array $paths,
		?string $memoryLimit,
		?string $autoloadFile,
		array $composerAutoloaderProjectPaths,
		?string $projectConfigFile,
		?string $generateBaselineFile,
		?string $level,
		bool $allowXdebug,
		bool $debugEnabled,
		?string $singleReflectionFile,
		?string $singleReflectionInsteadOfFile,
		bool $cleanupContainerCache,
		bool $deferBootstrapFiles = false,
	): InceptionResult
	{
		$stdOutputStyle = new ErrorsConsoleStyle($input, $output);
		$stdOutput = new SymfonyOutput($output, new SymfonyStyle($stdOutputStyle));
		$symfonyErrorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$errorOutput = new SymfonyOutput($symfonyErrorOutput, new SymfonyStyle(new ErrorsConsoleStyle($input, $symfonyErrorOutput, $stdOutputStyle)));

		if ($allowXdebug) {
			if (!RestartExtensionRegistry::isXdebugActive()) {
				$errorOutput->getStyle()->note('You are running with "--xdebug" enabled, but the Xdebug PHP extension is not active. The process will not halt at breakpoints.');
			} else {
				$errorOutput->getStyle()->note("You are running with \"--xdebug\" enabled, and the Xdebug PHP extension is active.\nThe process will halt at breakpoints, but PHPStan will run much slower.\nUse this only if you are debugging PHPStan itself or your custom extensions.");
			}
		} elseif (RestartExtensionRegistry::isXdebugActive()) {
			$errorOutput->getStyle()->note('The Xdebug PHP extension is active, but "--xdebug" is not used. This may slow down performance and the process will not halt at breakpoints.');
		} elseif ($debugEnabled && RestartManager::wasRestartedFor('xdebug')) {
			$errorOutput->getStyle()->note(
				"The Xdebug PHP extension is active, but \"--xdebug\" is not used.\n" .
				"The process was restarted and it will not halt at breakpoints.\n" .
				'Use "--xdebug" if you want to halt at breakpoints.',
			);
		}

		if ($memoryLimit !== null) {
			if (Strings::match($memoryLimit, '#^-?\d+[kMG]?$#i') === null) {
				$errorOutput->getStyle()->message(
					Message::error(sprintf('Invalid memory limit format "%s".', $memoryLimit))
						->withHint('Pass a number with a unit like <fg=cyan>512M</> or <fg=cyan>2G</>, or <fg=cyan>-1</> for no limit.'),
				);
				throw new InceptionNotSuccessfulException();
			}
			if (@ini_set('memory_limit', $memoryLimit) === false) {
				$errorOutput->getStyle()->message(
					Message::error(sprintf('Memory limit "%s" cannot be set.', $memoryLimit))
						->withDetails(error_get_last()['message'] ?? 'Unknown cause'),
				);
				throw new InceptionNotSuccessfulException();
			}
		}

		self::$reservedMemory = str_repeat('PHPStan', 1463); // reserve 10 kB of space
		register_shutdown_function(static function () use ($errorOutput): void {
			self::$reservedMemory = null;
			if (ForkedChildCrashReporter::isActive()) {
				// in a forked worker the crash reporter's own shutdown
				// function writes the message into the parent-readable
				// capture file; $errorOutput here is the fork-inherited
				// parent output whose fd bypasses it, and the formatted
				// write below allocates enough to die again under OOM,
				// aborting the shutdown-function queue before the crash
				// reporter's one runs
				return;
			}
			$error = error_get_last();
			if ($error === null) {
				return;
			}
			if ($error['type'] !== E_ERROR) {
				return;
			}

			if (!str_contains($error['message'], 'Allowed memory size')) {
				return;
			}

			$memoryLimit = ini_get('memory_limit');
			// the reserved memory is not enough to print the message
			ini_set('memory_limit', '-1');
			$errorOutput->getStyle()->message(
				Message::error(sprintf('%s: %s', self::MEMORY_LIMIT_CRASH_MESSAGE, $memoryLimit))
					->withHint('Increase your memory limit in php.ini or run PHPStan with <fg=cyan>--memory-limit</> CLI option.'),
			);
		});

		$currentWorkingDirectory = getcwd();
		if ($currentWorkingDirectory === false) {
			throw new ShouldNotHappenException();
		}
		$currentWorkingDirectoryFileHelper = new FileHelper($currentWorkingDirectory);
		$currentWorkingDirectory = $currentWorkingDirectoryFileHelper->getWorkingDirectory();

		/** @var list<callable(string): void>|false $autoloadFunctionsBefore */
		$autoloadFunctionsBefore = spl_autoload_functions();

		if ($autoloadFile !== null) {
			$autoloadFile = $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($autoloadFile));
			if (!is_file($autoloadFile)) {
				$errorOutput->getStyle()->message(Message::error('Autoload file does not exist.')->withDetails($autoloadFile));
				throw new InceptionNotSuccessfulException();
			}

			(static function (string $file): void {
				require_once $file;
			})($autoloadFile);
		}
		if ($projectConfigFile === null) {
			$projectConfigFile = self::findDiscoverableConfigFile($currentWorkingDirectory);
			if ($projectConfigFile !== null) {
				$errorOutput->writeLineFormatted(sprintf('<fg=gray>Note: Using configuration file %s.</>', $projectConfigFile));
			}
		} else {
			$projectConfigFile = $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($projectConfigFile));
		}

		if ($generateBaselineFile !== null) {
			$generateBaselineFile = $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($generateBaselineFile));
		}

		if ($singleReflectionFile !== null) {
			$singleReflectionFile = $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($singleReflectionFile));
			if (!is_file($singleReflectionFile)) {
				$errorOutput->getStyle()->message(Message::error('File passed to --tmp-file option does not exist.')->withDetails($singleReflectionFile));
				throw new InceptionNotSuccessfulException();
			}

			if ($singleReflectionInsteadOfFile === null) {
				$errorOutput->getStyle()->message(Message::error('Editor mode needs both --tmp-file and --instead-of options.'));
				throw new InceptionNotSuccessfulException();
			}
		}

		if ($singleReflectionInsteadOfFile !== null) {
			$singleReflectionInsteadOfFile = $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($singleReflectionInsteadOfFile));
			if (!is_file($singleReflectionInsteadOfFile)) {
				$errorOutput->getStyle()->message(Message::error('File passed to --instead-of option does not exist.')->withDetails($singleReflectionInsteadOfFile));
				throw new InceptionNotSuccessfulException();
			}

			if ($singleReflectionFile === null) {
				$errorOutput->getStyle()->message(Message::error('Editor mode needs both --tmp-file and --instead-of options.'));
				throw new InceptionNotSuccessfulException();
			}
		}

		$defaultLevelUsed = false;
		if ($projectConfigFile === null && $level === null) {
			$level = self::DEFAULT_LEVEL;
			$defaultLevelUsed = true;
		}

		$paths = array_map(static fn (string $path): string => $currentWorkingDirectoryFileHelper->normalizePath($currentWorkingDirectoryFileHelper->absolutizePath($path)), $paths);

		$analysedPathsFromConfig = [];
		$containerFactory = new ContainerFactory($currentWorkingDirectory);
		if ($cleanupContainerCache) {
			$containerFactory->setJournalContainer();
		}
		$projectConfig = null;
		if ($projectConfigFile !== null) {
			if (!is_file($projectConfigFile)) {
				$errorOutput->getStyle()->message(Message::error('Configuration file does not exist.')->withDetails($projectConfigFile));
				throw new InceptionNotSuccessfulException();
			}

			$loader = (new LoaderFactory(
				$currentWorkingDirectoryFileHelper,
				$containerFactory->getRootDirectory(),
				$containerFactory->getCurrentWorkingDirectory(),
				$generateBaselineFile,
				[
					'[parameters][paths][]',
					'[parameters][tmpDir]',
				],
			))->createLoader();

			try {
				$projectConfig = $loader->load($projectConfigFile, null);
			} catch (InvalidStateException | FileNotFoundException $e) {
				$errorOutput->getStyle()->message(Message::error('Configuration file cannot be loaded.')->withDetails($e->getMessage()));
				throw new InceptionNotSuccessfulException();
			}
			$defaultParameters = [
				'rootDir' => $containerFactory->getRootDirectory(),
				'currentWorkingDirectory' => $containerFactory->getCurrentWorkingDirectory(),
				'env' => Environment::getCleanedArray(),
			];

			if (isset($projectConfig['parameters']['tmpDir'])) {
				$tmpDir = Helpers::expand($projectConfig['parameters']['tmpDir'], $defaultParameters);
			}
			if ($level === null && isset($projectConfig['parameters']['level'])) {
				$level = (string) $projectConfig['parameters']['level'];
			}
			if (isset($projectConfig['parameters']['paths'])) {
				$analysedPathsFromConfig = Helpers::expand($projectConfig['parameters']['paths'], $defaultParameters);
			}
			if (count($paths) === 0) {
				$paths = $analysedPathsFromConfig;
			}
		}

		$additionalConfigFiles = [];
		if ($level !== null) {
			$levelConfigFile = sprintf('%s/config.level%s.neon', $containerFactory->getConfigDirectory(), $level);
			if (!is_file($levelConfigFile)) {
				$errorOutput->getStyle()->message(
					Message::error(sprintf('Rule level %s does not exist.', $level))
						->withHint('Pick a level from <fg=cyan>0</> to <fg=cyan>10</>, or <fg=cyan>max</> for the highest one.'),
				);
				throw new InceptionNotSuccessfulException();
			}

			$additionalConfigFiles[] = $levelConfigFile;
		}

		if (class_exists('PHPStan\ExtensionInstaller\GeneratedConfig')) {
			$generatedConfigReflection = new ReflectionClass('PHPStan\ExtensionInstaller\GeneratedConfig');
			$generatedConfigFileName = $generatedConfigReflection->getFileName();
			if ($generatedConfigFileName === false) {
				throw new ShouldNotHappenException('PHPStan\ExtensionInstaller\GeneratedConfig is not defined in a file.');
			}
			$generatedConfigDirectory = dirname($generatedConfigFileName);
			foreach (GeneratedConfig::EXTENSIONS as $name => $extensionConfig) {
				foreach ($extensionConfig['extra']['includes'] ?? [] as $includedFile) {
					if (!is_string($includedFile)) {
						$errorOutput->getStyle()->message(
							Message::error(sprintf('Cannot include configuration of extension %s.', $name))
								->withDetails(sprintf('Expected a file path in extra.phpstan.includes of its composer.json, got %s.', gettype($includedFile))),
						);
						throw new InceptionNotSuccessfulException();
					}
					$includedFilePath = null;
					if (isset($extensionConfig['relative_install_path'])) {
						$includedFilePath = sprintf('%s/%s/%s', $generatedConfigDirectory, $extensionConfig['relative_install_path'], $includedFile);
						if (!is_file($includedFilePath) || !is_readable($includedFilePath)) {
							$includedFilePath = null;
						}
					}

					$includedFilePath ??= sprintf('%s/%s', $extensionConfig['install_path'], $includedFile);
					if (!is_file($includedFilePath) || !is_readable($includedFilePath)) {
						$errorOutput->getStyle()->message(
							Message::error(sprintf('Configuration file of extension %s does not exist or is not readable.', $name))
								->withDetails($includedFilePath),
						);
						throw new InceptionNotSuccessfulException();
					}
					$additionalConfigFiles[] = $includedFilePath;
				}
			}

			if (
				count($additionalConfigFiles) > 0
				&& $generatedConfigReflection->hasConstant('PHPSTAN_VERSION_CONSTRAINT')
			) {
				$generatedConfigPhpStanVersionConstraint = $generatedConfigReflection->getConstant('PHPSTAN_VERSION_CONSTRAINT');
				if ($generatedConfigPhpStanVersionConstraint !== null) {
					$phpstanSemverVersion = ComposerHelper::getPhpStanVersion();
					if (
						$phpstanSemverVersion !== ComposerHelper::UNKNOWN_VERSION
						&& !str_contains($phpstanSemverVersion, '@')
						&& !Semver::satisfies($phpstanSemverVersion, $generatedConfigPhpStanVersionConstraint)
					) {
						$versions = [
							sprintf('PHPStan version:          %s', $phpstanSemverVersion),
							sprintf('Extensions support:       %s', $generatedConfigPhpStanVersionConstraint),
						];
						if (isset($_SERVER['argv'][0]) && is_file($_SERVER['argv'][0])) {
							$versions[] = sprintf('PHPStan is running from:  %s', $currentWorkingDirectoryFileHelper->absolutizePath(dirname($_SERVER['argv'][0])));
						}
						$versions[] = sprintf('Extensions installed in:  %s', dirname($generatedConfigDirectory, 3));

						$simpleRelativePathHelper = new SimpleRelativePathHelper($currentWorkingDirectory);
						$errorOutput->getStyle()->message(
							Message::error('Running PHPStan with incompatible extensions')
								->withDetails(
									'You\'re running PHPStan from a different Composer project than the one where you installed extensions.',
									implode("\n", $versions),
								)
								->withHint(sprintf('Run PHPStan with <fg=cyan>%s</> to fix this problem.', $simpleRelativePathHelper->getRelativePath(dirname($generatedConfigDirectory, 3) . '/bin/phpstan'))),
						);

						throw new InceptionNotSuccessfulException();
					}
				}
			}
		}

		if (
			$projectConfigFile !== null
			&& $currentWorkingDirectoryFileHelper->normalizePath($projectConfigFile, '/') !== $currentWorkingDirectoryFileHelper->normalizePath(__DIR__ . '/../../conf/config.stubFiles.neon', '/')
		) {
			$additionalConfigFiles[] = $projectConfigFile;
		}

		if (!isset($tmpDir)) {
			$tmpDir = sys_get_temp_dir() . '/phpstan';
			$createDir = static function (string $path) use ($errorOutput): void {
				try {
					DirectoryCreator::ensureDirectoryExists($path, 0777);
				} catch (DirectoryCreatorException $e) {
					$errorOutput->getStyle()->error($e->getMessage());
					throw new InceptionNotSuccessfulException();
				}
			};
			$createDir($tmpDir);
		}

		try {
			$container = $containerFactory->create($tmpDir, $additionalConfigFiles, $paths, $composerAutoloaderProjectPaths, $analysedPathsFromConfig, $level ?? self::DEFAULT_LEVEL, $generateBaselineFile, $autoloadFile, $singleReflectionFile, $singleReflectionInsteadOfFile);
		} catch (InvalidConfigurationException | AssertionException $e) {
			$errorOutput->getStyle()->message(Message::error('Invalid configuration')->withDetails($e->getMessage()));
			throw new InceptionNotSuccessfulException();
		} catch (InvalidIgnoredErrorPatternsException $e) {
			$errorOutput->getStyle()->message(
				Message::error(sprintf('Invalid %s in ignoreErrors', count($e->getErrors()) === 1 ? 'entry' : 'entries'))
					->withList($e->getErrors())
					->withHint('To ignore non-existent paths in ignoreErrors, set <fg=cyan>reportUnmatchedIgnoredErrors: false</> in your configuration file.'),
			);

			throw new InceptionNotSuccessfulException();
		} catch (MissingImplementedInterfaceInServiceWithTagException $e) {
			$errorOutput->getStyle()->message(Message::error('Invalid service')->withDetails($e->getMessage()));

			throw new InceptionNotSuccessfulException();
		} catch (InvalidExcludePathsException $e) {
			$message = Message::error(sprintf('Invalid %s in excludePaths', count($e->getErrors()) === 1 ? 'entry' : 'entries'))
				->withList($e->getErrors());

			$suggestOptional = $e->getSuggestOptional();
			if (count($suggestOptional) > 0) {
				$baselinePathHelper = null;
				if ($projectConfigFile !== null) {
					$baselinePathHelper = new ParentDirectoryRelativePathHelper(dirname($projectConfigFile));
				}
				$example = ['parameters:', "\texcludePaths:"];
				foreach ($suggestOptional as $key => $suggestOptionalPaths) {
					$example[] = sprintf("\t\t%s:", $key);
					foreach ($suggestOptionalPaths as $suggestOptionalPath) {
						$example[] = sprintf("\t\t\t- %s (?)", $baselinePathHelper === null ? $suggestOptionalPath : $baselinePathHelper->getRelativePath($suggestOptionalPath));
					}
				}
				$message = $message
					->withHint('If the excluded path can sometimes exist, append <fg=cyan>(?)</> to its config entry to mark it as optional:')
					->withExample(implode("\n", $example));
			}
			$errorOutput->getStyle()->message($message);

			throw new InceptionNotSuccessfulException();
		} catch (ValidationException $e) {
			$errorOutput->getStyle()->message(Message::error('Invalid configuration')->withList($e->getMessages()));
			throw new InceptionNotSuccessfulException();
		} catch (ServiceCreationException $e) {
			$matches = Strings::match($e->getMessage(), '#Service of type (?<serviceType>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*[a-zA-Z0-9_\x7f-\xff]): Service of type (?<parserServiceType>[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*[a-zA-Z0-9_\x7f-\xff]) required by \$(?<parameterName>[a-zA-Z_\x7f-\xff][a-zA-Z_0-9\x7f-\xff]*) in (?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*::)?(?<methodName>[a-zA-Z_\x7f-\xff][a-zA-Z_0-9\x7f-\xff]*)\(\)#');
			if ($matches === null) {
				throw $e;
			}

			if ($matches['parserServiceType'] !== 'PHPStan\\Parser\\Parser') {
				throw $e;
			}

			if ($matches['methodName'] !== '__construct') {
				throw $e;
			}

			$errorOutput->getStyle()->message(
				Message::error(sprintf('Service of type %s is no longer autowired.', $matches['parserServiceType']))
					->withDetails(
						sprintf('Choose one of these services for the $%s argument of your service %s:', $matches['parameterName'], $matches['serviceType']),
						"defaultAnalysisParser                if you're parsing files from analysed paths\ncurrentPhpVersionSimpleDirectParser  in most other situations",
					)
					->withHint('After fixing this problem, your configuration will look something like this:')
					->withExample(sprintf("-\n\tclass: %s\n\targuments:\n\t\t%s: @defaultAnalysisParser", $matches['serviceType'], $matches['parameterName'])),
			);

			throw new InceptionNotSuccessfulException();
		} catch (DuplicateIncludedFilesException $e) {
			$message = Message::error(count($e->getFiles()) === 1 ? 'This file is included multiple times' : 'These files are included multiple times')
				->withList($e->getFiles());

			if (class_exists('PHPStan\ExtensionInstaller\GeneratedConfig')) {
				$message = $message->withHint('It can lead to unexpected results. If you\'re using phpstan/extension-installer, make sure you have removed corresponding neon files from your project config file.');
			}
			$errorOutput->getStyle()->message($message);

			throw new InceptionNotSuccessfulException();
		}

		if ($cleanupContainerCache) {
			$cacheStorage = $container->getService('cacheStorage');
			if ($cacheStorage instanceof FileCacheStorage) {
				$cacheStorage->clearUnusedFiles();
			}
		}

		/** @var bool|null $customRulesetUsed */
		$customRulesetUsed = $container->getParameter('customRulesetUsed');
		if ($customRulesetUsed === null) {
			$errorOutput->getStyle()->message(
				Message::error('No rules detected')
					->withHint('Set your rule level with the <fg=cyan>--level</> option or the <fg=cyan>level</> parameter - the higher the stricter.')
					->withHint(sprintf('Or create a custom ruleset by copying service definitions from the level files in %s and set <fg=cyan>customRulesetUsed: true</> in your configuration file.', $currentWorkingDirectoryFileHelper->normalizePath(__DIR__ . '/../../conf'))),
			);
			throw new InceptionNotSuccessfulException();
		} elseif ($customRulesetUsed) {
			$defaultLevelUsed = false;
		}

		// merges autoloaders registered since the top of begin() - the
		// --autoload-file require, anything container creation pulled in. This
		// cannot wait for the bootstrapFiles run: when that run is deferred,
		// the parent analyses long before it happens, and the source locators
		// must see these autoloaders throughout. It also cannot fold into
		// BootstrapFilesRunner::run() - by the time run() snapshots its own
		// before-list these are already registered, so its diff would exclude
		// them. run() brackets only the bootstrap files themselves, in
		// whichever process executes them.
		BootstrapFilesRunner::mergeNewAutoloadFunctions($autoloadFunctionsBefore);

		// the analyse flow defers bootstrapFiles to the exact places that need
		// them: the main thread right before an in-process analysis, every
		// worker (spawned or forked - WorkerRunner), and the main thread after
		// the workers of a parallel analysis (AnalyserRunner) - resources the
		// files open (database connections!) must not be inherited by forked
		// children. Every other command runs them here.
		if (!$deferBootstrapFiles) {
			$container->getByType(BootstrapFilesRunner::class)->run($errorOutput, $debugEnabled);
		}

		if (PHP_VERSION_ID >= 80000) {
			require_once __DIR__ . '/../../stubs/runtime/Enum/UnitEnum.php';
			require_once __DIR__ . '/../../stubs/runtime/Enum/BackedEnum.php';
			require_once __DIR__ . '/../../stubs/runtime/Enum/ReflectionEnum.php';
			require_once __DIR__ . '/../../stubs/runtime/Enum/ReflectionEnumUnitCase.php';
			require_once __DIR__ . '/../../stubs/runtime/Enum/ReflectionEnumBackedCase.php';
		}

		// the result cache hashes them long before they run
		foreach ($container->getParameter('bootstrapFiles') as $bootstrapFile) {
			if (is_file($bootstrapFile)) {
				continue;
			}

			$errorOutput->getStyle()->message(Message::error('Bootstrap file does not exist.')->withDetails($bootstrapFile));

			throw new InceptionNotSuccessfulException();
		}

		foreach ($container->getParameter('scanFiles') as $scannedFile) {
			if (is_file($scannedFile)) {
				continue;
			}

			$errorOutput->getStyle()->message(Message::error('Scanned file does not exist.')->withDetails($scannedFile));

			throw new InceptionNotSuccessfulException();
		}

		foreach ($container->getParameter('scanDirectories') as $scannedDirectory) {
			if (is_dir($scannedDirectory)) {
				continue;
			}

			$errorOutput->getStyle()->message(Message::error('Scanned directory does not exist.')->withDetails($scannedDirectory));

			throw new InceptionNotSuccessfulException();
		}

		$alreadyAddedStubFiles = [];
		foreach ($container->getParameter('stubFiles') as $stubFile) {
			if (array_key_exists($stubFile, $alreadyAddedStubFiles)) {
				$errorOutput->getStyle()->message(Message::error('Stub file is added multiple times.')->withDetails($stubFile));

				throw new InceptionNotSuccessfulException();
			}

			$alreadyAddedStubFiles[$stubFile] = true;

			if (is_file($stubFile)) {
				continue;
			}

			$errorOutput->getStyle()->message(Message::error('Stub file does not exist.')->withDetails($stubFile));

			throw new InceptionNotSuccessfulException();
		}

		/** @var FileFinder $fileFinder */
		$fileFinder = $container->getService('fileFinderAnalyse');

		$pathRoutingParser = $container->getService('pathRoutingParser');

		/** @var string[] $configStubFiles */
		$configStubFiles = $container->getParameter('stubFiles');

		$filesCallback = static function () use ($currentWorkingDirectoryFileHelper, $configStubFiles, $fileFinder, $pathRoutingParser, $paths, $errorOutput): array {
			if (count($paths) === 0) {
				$errorOutput->getStyle()->message(
					Message::error('At least one path must be specified to analyse.')
						->withHint('Pass it as an argument, or set <fg=cyan>paths</> in your configuration file.'),
				);
				throw new InceptionNotSuccessfulException();
			}
			$fileFinderResult = $fileFinder->findFilesCached($paths);
			$files = $fileFinderResult->getFiles();

			$pathRoutingParser->setAnalysedFiles($files);

			// only the statically configured stub files can be excluded here - asking
			// the StubFilesExtensions is not possible before the bootstrapFiles have run
			$stubFilesExcluder = new FileExcluder($currentWorkingDirectoryFileHelper, $configStubFiles);

			$files = array_values(array_filter($files, static fn (string $file) => !$stubFilesExcluder->isExcludedFromAnalysing($file)));

			return [$files, $fileFinderResult->isOnlyFiles()];
		};

		return new InceptionResult(
			$filesCallback,
			$stdOutput,
			$errorOutput,
			$container,
			$defaultLevelUsed,
			$projectConfigFile,
			$projectConfig,
			$generateBaselineFile,
			$singleReflectionFile,
			$singleReflectionInsteadOfFile,
		);
	}

	/**
	 * @throws InceptionNotSuccessfulException
	 */
	public static function executeBootstrapFile(
		string $file,
		Container $container,
		Output $errorOutput,
		bool $debugEnabled,
	): void
	{
		if (!is_file($file)) {
			$errorOutput->getStyle()->message(Message::error('Bootstrap file does not exist.')->withDetails($file));
			throw new InceptionNotSuccessfulException();
		}
		try {
			(static function (string $file) use ($container): void {
				require_once $file;
			})($file);
		} catch (Throwable $e) {
			$message = Message::error(sprintf('%s thrown while loading bootstrap file.', get_class($e)))
				->withDetails(sprintf("%s\n%s:%d", $e->getMessage(), $e->getFile(), $e->getLine()));
			if ($debugEnabled) {
				$message = $message->withDetails($e->getTraceAsString());
			}
			$errorOutput->getStyle()->message($message);

			throw new InceptionNotSuccessfulException();
		}
	}

	public static function findDiscoverableConfigFile(string $currentWorkingDirectory): ?string
	{
		$discoverableConfigNames = [
			'.phpstan.neon',
			'phpstan.neon',
			'.phpstan.neon.dist',
			'phpstan.neon.dist',
			'.phpstan.dist.neon',
			'phpstan.dist.neon',
		];
		foreach ($discoverableConfigNames as $discoverableConfigName) {
			$discoverableConfigFile = $currentWorkingDirectory . DIRECTORY_SEPARATOR . $discoverableConfigName;
			if (is_file($discoverableConfigFile)) {
				return $discoverableConfigFile;
			}
		}

		return null;
	}

}
