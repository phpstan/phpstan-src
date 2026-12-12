<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Nette\Utils\Json;
use Nette\Utils\JsonException;
use OndraM\CiDetector\CiDetector;
use Override;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\InternalError;
use PHPStan\Command\ErrorFormatter\BaselineNeonErrorFormatter;
use PHPStan\Command\ErrorFormatter\BaselinePhpErrorFormatter;
use PHPStan\Command\ErrorFormatter\ErrorFormatter;
use PHPStan\Command\Symfony\SymfonyOutput;
use PHPStan\Command\Symfony\SymfonyStyle;
use PHPStan\DependencyInjection\Container;
use PHPStan\Diagnose\DiagnoseExtension;
use PHPStan\Diagnose\PHPStanDiagnoseExtension;
use PHPStan\File\CouldNotWriteFileException;
use PHPStan\File\FileHelper;
use PHPStan\File\FileReader;
use PHPStan\File\FileWriter;
use PHPStan\File\ParentDirectoryRelativePathHelper;
use PHPStan\File\PathNotFoundException;
use PHPStan\File\RelativePathHelper;
use PHPStan\Fixable\ErrorFixer;
use PHPStan\Fixable\FixResult;
use PHPStan\Internal\AgentDetector;
use PHPStan\Internal\BytesHelper;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Internal\DirectoryCreator;
use PHPStan\Internal\DirectoryCreatorException;
use PHPStan\Process\ProcessHelper;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\TurboExtensionEnabler;
use PHPStan\Turbo\TurboExtensionSelector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;
use Throwable;
use function array_fill_keys;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_values;
use function count;
use function dirname;
use function escapeshellarg;
use function explode;
use function filesize;
use function fopen;
use function get_class;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_string;
use function microtime;
use function pathinfo;
use function preg_match;
use function rewind;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function trim;
use function uniqid;
use function unlink;
use const PATHINFO_BASENAME;
use const PATHINFO_EXTENSION;

/**
 * @phpstan-import-type Trace from InternalError as InternalErrorTrace
 */
final class AnalyseCommand extends Command
{

	private const NAME = 'analyse';

	public const OPTION_LEVEL = 'level';

	public const DEFAULT_LEVEL = CommandHelper::DEFAULT_LEVEL;

	/**
	 * The result cache CI notification is only shown when the analysis took
	 * longer than this many seconds. Faster runs do not benefit enough from
	 * a persisted result cache to be worth nagging about.
	 */
	private const RESULT_CACHE_CI_NOTIFICATION_ELAPSED_LIMIT = 60.0;

	/** Fixes can lead to new fixable errors, or to new fixes forever. */
	private const FIX_ROUNDS_LIMIT = 10;

	private const OPTION_FIX_ROUND = 'fix-round';

	private const OPTION_FIXED_FILES = 'fixed-files';

	/**
	 * @param string[] $composerAutoloaderProjectPaths
	 */
	public function __construct(
		private array $composerAutoloaderProjectPaths,
		private float $analysisStartTime,
	)
	{
		parent::__construct();
	}

	#[Override]
	protected function configure(): void
	{
		$this->setName(self::NAME)
			->setDescription('Analyses source code')
			->setDefinition([
				new InputArgument('paths', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Paths with source code to run analysis on'),
				new InputOption('configuration', 'c', InputOption::VALUE_REQUIRED, 'Path to project configuration file'),
				new InputOption(self::OPTION_LEVEL, 'l', InputOption::VALUE_REQUIRED, 'Level of rule options - the higher the stricter'),
				new InputOption(ErrorsConsoleStyle::OPTION_NO_PROGRESS, mode: InputOption::VALUE_NONE, description: 'Do not show progress bar, only results'),
				new InputOption('debug', mode: InputOption::VALUE_NONE, description: 'Show debug information - which file is analysed, do not catch internal errors'),
				new InputOption('autoload-file', 'a', InputOption::VALUE_REQUIRED, 'Project\'s additional autoload file path'),
				new InputOption('error-format', mode: InputOption::VALUE_REQUIRED, description: 'Format in which to print the result of the analysis'),
				new InputOption('generate-baseline', 'b', InputOption::VALUE_OPTIONAL, 'Path to a file where the baseline should be saved', false),
				new InputOption('allow-empty-baseline', mode: InputOption::VALUE_NONE, description: 'Do not error out when the generated baseline is empty'),
				new InputOption('memory-limit', mode: InputOption::VALUE_REQUIRED, description: 'Memory limit for analysis'),
				new InputOption('xdebug', mode: InputOption::VALUE_NONE, description: 'Allow running with Xdebug for debugging purposes (pcov and uopz are still turned off)'),
				new InputOption('tmp-file', mode: InputOption::VALUE_REQUIRED, description: '(Editor mode) Edited file used in place of --instead-of file'),
				new InputOption('instead-of', mode: InputOption::VALUE_REQUIRED, description: '(Editor mode) File being replaced by --tmp-file'),
				new InputOption('fix', mode: InputOption::VALUE_NONE, description: 'Fix auto-fixable errors (experimental)'),
				new InputOption('fix-ignored', mode: InputOption::VALUE_NONE, description: 'Fix auto-fixable ignored errors, can be combined with --fix (experimental)'),
				new InputOption(self::OPTION_FIX_ROUND, mode: InputOption::VALUE_NONE, description: '(Internal) Run one round of --fix and print its counts as JSON'),
				new InputOption(self::OPTION_FIXED_FILES, mode: InputOption::VALUE_REQUIRED, description: '(Internal) JSON file with the list of the files changed by the previous rounds of --fix'),
				new InputOption('watch', mode: InputOption::VALUE_NONE, description: 'Launch PHPStan Pro'),
				new InputOption('pro', mode: InputOption::VALUE_NONE, description: 'Launch PHPStan Pro'),
				new InputOption('fail-without-result-cache', mode: InputOption::VALUE_NONE, description: 'Return non-zero exit code when result cache is not used'),
			]);
	}

	/**
	 * @return string[]
	 */
	#[Override]
	public function getAliases(): array
	{
		return ['analyze'];
	}

	#[Override]
	protected function initialize(InputInterface $input, OutputInterface $output): void
	{
		if ((bool) $input->getOption('debug')) {
			$application = $this->getApplication();
			if ($application === null) {
				return;
			}
			$application->setCatchExceptions(false);
			return;
		}
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$paths = $input->getArgument('paths');
		$memoryLimit = $input->getOption('memory-limit');
		$autoloadFile = $input->getOption('autoload-file');
		$configuration = $input->getOption('configuration');
		$level = $input->getOption(self::OPTION_LEVEL);
		$allowXdebug = $input->getOption('xdebug');
		$debugEnabled = (bool) $input->getOption('debug');
		$pro = (bool) $input->getOption('watch') || (bool) $input->getOption('pro');
		$fixReported = (bool) $input->getOption('fix');
		$fixIgnored = (bool) $input->getOption('fix-ignored');
		$fix = $fixReported || $fixIgnored;
		$fixRound = (bool) $input->getOption(self::OPTION_FIX_ROUND);
		$failWithoutResultCache = (bool) $input->getOption('fail-without-result-cache');

		/** @var string|false|null $generateBaselineFile */
		$generateBaselineFile = $input->getOption('generate-baseline');
		if ($generateBaselineFile === false) {
			$generateBaselineFile = null;
		} elseif ($generateBaselineFile === null) {
			$generateBaselineFile = 'phpstan-baseline.neon';
		}

		$allowEmptyBaseline = (bool) $input->getOption('allow-empty-baseline');

		$tmpFile = $input->getOption('tmp-file');
		$insteadOfFile = $input->getOption('instead-of');

		if (
			!is_array($paths)
			|| (!is_string($memoryLimit) && $memoryLimit !== null)
			|| (!is_string($autoloadFile) && $autoloadFile !== null)
			|| (!is_string($configuration) && $configuration !== null)
			|| (!is_string($level) && $level !== null)
			|| (!is_string($tmpFile) && $tmpFile !== null)
			|| (!is_string($insteadOfFile) && $insteadOfFile !== null)
			|| (!is_bool($allowXdebug))
		) {
			throw new ShouldNotHappenException();
		}

		try {
			$inceptionResult = CommandHelper::begin(
				$input,
				$output,
				$paths,
				$memoryLimit,
				$autoloadFile,
				$this->composerAutoloaderProjectPaths,
				$configuration,
				$generateBaselineFile,
				$level,
				$allowXdebug,
				$debugEnabled,
				$tmpFile,
				$insteadOfFile,
				true,
				deferBootstrapFiles: true,
			);
		} catch (InceptionNotSuccessfulException) {
			return 1;
		}

		if ($generateBaselineFile === null && $allowEmptyBaseline) {
			$inceptionResult->getStdOutput()->getStyle()->error('You must pass the --generate-baseline option alongside --allow-empty-baseline.');
			return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
		}

		if ($inceptionResult->getEditorModeTmpFile() !== null) {
			if ($generateBaselineFile !== null) {
				$inceptionResult->getStdOutput()->getStyle()->error('Editor mode options --tmp-file and --instead-of cannot be used when generating the baseline.');
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
			if ($pro) {
				$inceptionResult->getStdOutput()->getStyle()->error('Editor mode options --tmp-file and --instead-of cannot be used with PHPStan Pro.');
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
			if ($fix) {
				$inceptionResult->getStdOutput()->getStyle()->error('Editor mode options --tmp-file and --instead-of cannot be used with --fix and --fix-ignored.');
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
		}

		if ($fix) {
			if ($generateBaselineFile !== null) {
				$inceptionResult->getStdOutput()->getStyle()->error('Errors cannot be fixed when generating the baseline.');
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}

		}

		$errorOutput = $inceptionResult->getErrorOutput();
		$errorFormat = $input->getOption('error-format');

		if (!is_string($errorFormat) && $errorFormat !== null) {
			throw new ShouldNotHappenException();
		}

		if ($errorFormat === null) {
			$errorFormat = $inceptionResult->getContainer()->getParameter('errorFormat');
		}

		if ($errorFormat === null) {
			$errorFormat = 'table';
		}

		$container = $inceptionResult->getContainer();
		$errorFormatterServiceName = sprintf('errorFormatter.%s', $errorFormat);
		if (!$container->hasService($errorFormatterServiceName)) {
			$errorOutput->writeLineFormatted(sprintf(
				'Error formatter "%s" not found. Available error formatters are: %s',
				$errorFormat,
				implode(', ', array_map(static fn (string $name): string => substr($name, strlen('errorFormatter.')), $container->findServiceNamesByType(ErrorFormatter::class))),
			));
			return 1;
		}

		$generateBaselineFile = $inceptionResult->getGenerateBaselineFile();
		if ($generateBaselineFile !== null) {
			$baselineExtension = pathinfo($generateBaselineFile, PATHINFO_EXTENSION);
			if ($baselineExtension === '') {
				$inceptionResult->getStdOutput()->getStyle()->error(sprintf('Baseline filename must have an extension, %s provided instead.', pathinfo($generateBaselineFile, PATHINFO_BASENAME)));
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}

			if (!in_array($baselineExtension, ['neon', 'php'], true)) {
				$inceptionResult->getStdOutput()->getStyle()->error(sprintf('Baseline filename extension must be .neon or .php, .%s was used instead.', $baselineExtension));

				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
		}

		try {
			[$files, $onlyFiles] = $inceptionResult->getFiles();
		} catch (PathNotFoundException $e) {
			$this->runDiagnoseExtensions($container, $inceptionResult->getErrorOutput());
			$inceptionResult->getErrorOutput()->writeLineFormatted(sprintf('<error>%s</error>', $e->getMessage()));
			return 1;
		} catch (InceptionNotSuccessfulException) {
			$this->runDiagnoseExtensions($container, $inceptionResult->getErrorOutput());
			return 1;
		}

		if (count($files) === 0) {
			$this->runDiagnoseExtensions($container, $inceptionResult->getErrorOutput());

			$inceptionResult->getErrorOutput()->getStyle()->error('No files found to analyse.');

			return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
		}

		if ($inceptionResult->getEditorModeInsteadOfFile() !== null) {
			if (!in_array($inceptionResult->getEditorModeInsteadOfFile(), $files, true)) {
				$inceptionResult->getStdOutput()->getStyle()->error(sprintf('File %s passed to --instead-of is not in analysed project files.', $inceptionResult->getEditorModeInsteadOfFile()));
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
		}

		if ($inceptionResult->getEditorModeTmpFile() !== null) {
			if (in_array($inceptionResult->getEditorModeTmpFile(), $files, true)) {
				$inceptionResult->getStdOutput()->getStyle()->error(sprintf('File %s passed to --tmp-file is already in analysed project files.', $inceptionResult->getEditorModeInsteadOfFile()));
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}
		}

		$analysedConfigFiles = array_intersect($files, $container->getParameter('allConfigFiles'));
		/** @var RelativePathHelper $relativePathHelper */
		$relativePathHelper = $container->getService('relativePathHelper');
		foreach ($analysedConfigFiles as $analysedConfigFile) {
			$fileSize = @filesize($analysedConfigFile);
			if ($fileSize === false) {
				continue;
			}

			if ($fileSize <= 512 * 1024) {
				continue;
			}

			$inceptionResult->getErrorOutput()->getStyle()->warning(sprintf(
				'Configuration file %s (%s) is too big and might slow down PHPStan. Consider adding it to excludePaths.',
				$relativePathHelper->getRelativePath($analysedConfigFile),
				BytesHelper::bytes($fileSize),
			));
		}

		$incompatibleTurboVersion = TurboExtensionEnabler::getIncompatibleLoadedVersion();
		if ($incompatibleTurboVersion !== null) {
			$phpstanVersion = ComposerHelper::getPhpStanVersion();
			$errorOutput->getStyle()->note(sprintf(
				'Incompatible version of the phpstan_turbo extension.' . "\n"
				. 'The loaded extension is version %s but this PHPStan version expects %s.' . "\n"
				. 'The extension stays inactive and PHPStan runs slower than necessary.' . "\n"
				. 'Update the extension to the version appropriate for %s.',
				$incompatibleTurboVersion,
				TurboExtensionEnabler::getExpectedVersion() ?? 'unknown',
				$phpstanVersion === ComposerHelper::UNKNOWN_VERSION ? 'your PHPStan version' : sprintf('PHPStan %s', $phpstanVersion),
			));
		} elseif (TurboExtensionSelector::isMissingNextToPhar()) {
			$phpstanVersion = ComposerHelper::getPhpStanVersion();
			$errorOutput->getStyle()->note(sprintf(
				'PHPStan runs without PHPStan Turbo.' . "\n"
				. 'With PHPStan Turbo, analysis is up to 60%% faster.' . "\n"
				. 'Install PHPStan with Composer: composer require --dev phpstan/phpstan' . "\n"
				. 'Or install PHPStan Turbo with PIE: pie install %s',
				preg_match('/^\d+\.\d+\.\d+$/', $phpstanVersion) === 1 ? sprintf('phpstan/turbo:%s', $phpstanVersion) : 'phpstan/turbo',
			));
		}

		if ($pro) {
			if ($generateBaselineFile !== null) {
				$inceptionResult->getStdOutput()->getStyle()->error('You cannot pass the --generate-baseline option when running PHPStan Pro.');
				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}

			return $this->runFixer($inceptionResult, $container, $input, $output, $files);
		}

		/** @var AnalyseApplication $application */
		$application = $container->getByType(AnalyseApplication::class);

		$debug = $input->getOption('debug');
		if (!is_bool($debug)) {
			throw new ShouldNotHappenException();
		}

		if ($fix && !$fixRound) {
			$inceptionResult->getErrorOutput()->writeLineFormatted('Analysing files...');
		}

		try {
			$analysisResult = $application->analyse(
				$files,
				$onlyFiles,
				$inceptionResult->getStdOutput(),
				$inceptionResult->getErrorOutput(),
				$inceptionResult->isDefaultLevelUsed(),
				$debug,
				$inceptionResult->getProjectConfigFile(),
				$inceptionResult->getProjectConfigArray(),
				$inceptionResult->getEditorModeTmpFile(),
				$inceptionResult->getEditorModeInsteadOfFile(),
				$input,
			);
		} catch (Throwable $t) {
			if ($debug) {
				$stdOutput = $inceptionResult->getStdOutput();
				$stdOutput->writeRaw(sprintf(
					'Uncaught %s: %s in %s:%d',
					get_class($t),
					$t->getMessage(),
					$t->getFile(),
					$t->getLine(),
				));
				$stdOutput->writeLineFormatted('');
				$stdOutput->writeRaw($t->getTraceAsString());
				$stdOutput->writeLineFormatted('');

				$previous = $t->getPrevious();
				while ($previous !== null) {
					$stdOutput->writeLineFormatted('');
					$stdOutput->writeLineFormatted('Caused by:');
					$stdOutput->writeRaw(sprintf(
						'Uncaught %s: %s in %s:%d',
						get_class($previous),
						$previous->getMessage(),
						$previous->getFile(),
						$previous->getLine(),
					));
					$stdOutput->writeRaw($previous->getTraceAsString());
					$stdOutput->writeLineFormatted('');
					$previous = $previous->getPrevious();
				}

				return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
			}

			throw $t;
		}

		/**
		 * Variable $internalErrorsTuples contains both "internal errors"
		 * and "errors with non-ignorable exception" as InternalError objects.
		 */
		$internalErrorsTuples = [];
		$internalFileSpecificErrors = [];
		foreach ($analysisResult->getInternalErrorObjects() as $internalError) {
			$internalErrorsTuples[$internalError->getMessage()] = [new InternalError(
				$internalError->getTraceAsString() !== null ? sprintf('Internal error: %s', $internalError->getMessage()) : $internalError->getMessage(),
				$internalError->getContextDescription(),
				$internalError->getTrace(),
				$internalError->getTraceAsString(),
				shouldReportBug: $internalError->shouldReportBug(),
			), false];
		}
		foreach ($analysisResult->getFileSpecificErrors() as $fileSpecificError) {
			if (!$fileSpecificError->hasNonIgnorableException()) {
				continue;
			}

			$message = $fileSpecificError->getMessage();
			$metadata = $fileSpecificError->getMetadata();
			$hasStackTrace = false;
			if (
				$fileSpecificError->getIdentifier() === 'phpstan.internal'
				&& array_key_exists(InternalError::STACK_TRACE_AS_STRING_METADATA_KEY, $metadata)
			) {
				$message = sprintf('Internal error: %s', $message);
				$hasStackTrace = true;
			}

			if (!$hasStackTrace) {
				if (!array_key_exists($fileSpecificError->getMessage(), $internalFileSpecificErrors)) {
					$internalFileSpecificErrors[$fileSpecificError->getMessage()] = $fileSpecificError;
				}
			}

			$internalErrorsTuples[$fileSpecificError->getMessage()] = [new InternalError(
				$message,
				sprintf('analysing file %s', $fileSpecificError->getTraitFilePath() ?? $fileSpecificError->getFilePath()),
				$metadata[InternalError::STACK_TRACE_METADATA_KEY] ?? [],
				$metadata[InternalError::STACK_TRACE_AS_STRING_METADATA_KEY] ?? null,
				shouldReportBug: $metadata[InternalError::SHOULD_REPORT_BUG_METADATA_KEY] ?? true,
			), !$hasStackTrace];
		}

		$internalErrorsTuples = array_values($internalErrorsTuples);

		$fileHelper = $container->getByType(FileHelper::class);

		/**
		 * Variable $internalErrors only contains non-file-specific "internal errors".
		 */
		$internalErrors = [];
		foreach ($internalErrorsTuples as [$internalError, $isInFileSpecificErrors]) {
			if ($isInFileSpecificErrors) {
				continue;
			}

			$internalErrors[] = new InternalError(
				$this->getMessageFromInternalError($fileHelper, $internalError, $output->getVerbosity()),
				$internalError->getContextDescription(),
				$internalError->getTrace(),
				$internalError->getTraceAsString(),
				shouldReportBug: $internalError->shouldReportBug(),
			);
		}

		// CI runners read stdout and stderr through separate pipes and interleave them
		// non-deterministically, so the output following human-readable stdout output goes to stdout too
		$summaryOutput = ($generateBaselineFile !== null || $errorFormat === 'table') && (new CiDetector())->isCiDetected()
			? $inceptionResult->getStdOutput()
			: $errorOutput;

		if ($generateBaselineFile !== null) {
			$this->runDiagnoseExtensions($container, $inceptionResult->getErrorOutput(), $analysisResult->getProcessedFiles());
			if (count($internalErrorsTuples) > 0) {
				foreach ($internalErrorsTuples as [$internalError]) {
					$inceptionResult->getStdOutput()->writeLineFormatted($internalError->getMessage());
					$inceptionResult->getStdOutput()->writeLineFormatted('');
				}

				$inceptionResult->getStdOutput()->getStyle()->error(sprintf(
					'%s occurred. Baseline could not be generated.',
					count($internalErrors) === 1 ? 'An internal error' : 'Internal errors',
				));

				return $inceptionResult->handleReturn(1, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount(), $summaryOutput);
			}

			return $this->generateBaseline($generateBaselineFile, $inceptionResult, $analysisResult, $output, $allowEmptyBaseline, $baselineExtension, $failWithoutResultCache, $summaryOutput);
		}

		/** @var ErrorFormatter $errorFormatter */
		$errorFormatter = $container->getService($errorFormatterServiceName);

		if (count($internalErrorsTuples) > 0) {
			$analysisResult = new AnalysisResult(
				array_values($internalFileSpecificErrors),
				array_map(static fn (InternalError $internalError) => $internalError->getMessage(), $internalErrors),
				[],
				[],
				[],
				$analysisResult->isDefaultLevelUsed(),
				$analysisResult->getProjectConfigFile(),
				$analysisResult->isResultCacheSaved(),
				$analysisResult->getPeakMemoryUsageBytes(),
				$analysisResult->isResultCacheUsed(),
				$analysisResult->getProcessedFiles(),
				$analysisResult->resultCacheExisted(),
			);

			$exitCode = $errorFormatter->formatErrors($analysisResult, $inceptionResult->getStdOutput());

			$this->runDiagnoseExtensions($container, $summaryOutput, $analysisResult->getProcessedFiles());

			$summaryOutput->writeLineFormatted('⚠️  Result is incomplete because of severe errors. ⚠️');
			$summaryOutput->writeLineFormatted('   Fix these errors first and then re-run PHPStan');
			$summaryOutput->writeLineFormatted('   to get all reported errors.');
			$summaryOutput->writeLineFormatted('');

			return $inceptionResult->handleReturn(
				$exitCode,
				$analysisResult->getPeakMemoryUsageBytes(),
				$this->analysisStartTime,
				$analysisResult->getWorkerCount(),
				$summaryOutput,
			);
		}

		if ($fix) {
			$fixableErrors = [];
			if ($fixReported) {
				foreach ($analysisResult->getFileSpecificErrors() as $fileSpecificError) {
					if (!$fileSpecificError->isFixable()) {
						continue;
					}

					$fixableErrors[] = $fileSpecificError;
				}
			}
			if ($fixIgnored) {
				foreach ($analysisResult->getFixableIgnoredErrors() as $fixableIgnoredError) {
					$fixableErrors[] = $fixableIgnoredError;
				}
				if (!$fixReported) {
					// a fixed ignored error leaves behind the ignore that matched it, like an unmatched baseline entry
					// or a count that is too high, those are reported in the files the previous rounds changed
					$fixedFilesFile = $input->getOption(self::OPTION_FIXED_FILES);
					/** @var list<string> $fixedFiles */
					$fixedFiles = is_string($fixedFilesFile) ? Json::decode(FileReader::read($fixedFilesFile), Json::FORCE_ARRAY) : [];
					$fixedIgnoredIn = array_fill_keys($fixedFiles, true);
					foreach ($analysisResult->getFileSpecificErrors() as $fileSpecificError) {
						if (
							!$fileSpecificError->isFixable()
							|| !str_starts_with($fileSpecificError->getIdentifier() ?? '', 'ignore.')
							|| !isset($fixedIgnoredIn[$fileSpecificError->getFilePath()])
						) {
							continue;
						}

						$fixableErrors[] = $fileSpecificError;
					}
				}
			}

			$errorFixer = $container->getByType(ErrorFixer::class);
			$fixableErrorsCount = count($fixableErrors);
			if ($fixRound) {
				$fixResult = $errorFixer->fix($fixableErrors);
				$inceptionResult->getStdOutput()->writeRaw(Json::encode([
					'fixable' => $fixableErrorsCount,
					'applied' => count($fixResult->getFixedErrors()),
					'changedFiles' => $fixResult->getChangedFiles(),
				]));

				return $inceptionResult->handleReturn(0, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount());
			}

			if ($fixableErrorsCount === 0) {
				$inceptionResult->getStdOutput()->getStyle()->error('No fixable errors found');
				$exitCode = 1;
			} else {
				$exitCode = $this->fixInRounds(
					$inceptionResult,
					$input,
					$fixableErrorsCount,
					$errorFixer->fix($fixableErrors),
				);
			}
		} else {
			if (AgentDetector::isRunningInAgent() && count($analysisResult->getFileSpecificErrors()) > 0) {
				$errorOutput->writeLineFormatted('Instructions for interpreting errors');
				$errorOutput->writeLineFormatted('---------');
				$errorOutput->writeLineFormatted('');
				$errorOutput->writeLineFormatted('Each error has an associated identifier, like `argument.type`');
				$errorOutput->writeLineFormatted('or `return.missing`.');
				$errorOutput->writeLineFormatted('');
				$errorOutput->writeLineFormatted('Each error identifier has documentation at URL https://phpstan.org/error-identifiers/<identifier>');
				$errorOutput->writeLineFormatted('This page contains code example, explanation why is this an error');
				$errorOutput->writeLineFormatted('and instruction how to fix it.');
				$errorOutput->writeLineFormatted('Before fixing the error, fetch the documentation page for its identifier.');
				$errorOutput->writeLineFormatted('');
				$errorOutput->writeLineFormatted('The error usually indicates a real bug or incorrect type in the code. Fix the underlying cause, do not just make the error go away.');
				$errorOutput->writeLineFormatted('Do not add `@phpstan-ignore` comments, `@phpstan-ignore-next-line` comments, or baseline entries to suppress the error.');
				$errorOutput->writeLineFormatted('Do not use assert() or inline @var PHPDoc tag to override PHPStan\'s inferred type.');
				$errorOutput->writeLineFormatted('Do not add type casts just to silence errors.');
				$errorOutput->writeLineFormatted('Do not widen parameter or return types just to make the error go away.');

				$fixableErrorsCount = count(array_filter($analysisResult->getFileSpecificErrors(), static fn (Error $error): bool => $error->isFixable()));
				if ($fixableErrorsCount > 0) {
					$errorOutput->writeLineFormatted('');
					$errorOutput->writeLineFormatted(sprintf(
						'%d of the errors can be fixed automatically. Run PHPStan again with --fix to fix them first, then fix the rest.',
						$fixableErrorsCount,
					));
				}
			}
			$exitCode = $errorFormatter->formatErrors($analysisResult, $inceptionResult->getStdOutput());
		}

		if ($exitCode === 0 && $failWithoutResultCache && !$analysisResult->isResultCacheUsed()) {
			$exitCode = 2;
		}

		$this->reportMissingResultCacheInCi($summaryOutput, $analysisResult, $onlyFiles);

		$this->runDiagnoseExtensions($container, $summaryOutput, $analysisResult->getProcessedFiles());

		return $inceptionResult->handleReturn(
			$exitCode,
			$analysisResult->getPeakMemoryUsageBytes(),
			$this->analysisStartTime,
			$analysisResult->getWorkerCount(),
			$summaryOutput,
		);
	}

	/**
	 * After the fixes of the first round are written, every next round analyses the changed code
	 * in a new process, which also saves the result cache, and fixes what is still fixable.
	 * This applies fixes skipped because of a conflict and fixes of errors the previous round caused.
	 */
	private function fixInRounds(
		InceptionResult $inceptionResult,
		InputInterface $input,
		int $fixableCount,
		FixResult $fixResult,
	): int
	{
		$errorOutput = $inceptionResult->getErrorOutput();
		$stdOutput = $inceptionResult->getStdOutput();
		$tmpDir = $inceptionResult->getContainer()->getParameter('tmpDir');
		$appliedCount = count($fixResult->getFixedErrors());
		$roundChangedFiles = $fixResult->getChangedFiles();
		$fixedCount = 0;
		$changedFiles = [];
		$round = 1;
		while (true) {
			$fixedCount += $appliedCount;
			foreach ($roundChangedFiles as $changedFile) {
				$changedFiles[$changedFile] = true;
			}
			if ($appliedCount > 0) {
				$errorOutput->writeLineFormatted(sprintf(
					'🔧 Round %d: fixed %d %s in %d %s',
					$round,
					$appliedCount,
					$appliedCount === 1 ? 'error' : 'errors',
					count($roundChangedFiles),
					count($roundChangedFiles) === 1 ? 'file' : 'files',
				));
			}

			if ($appliedCount === 0 || $round === self::FIX_ROUNDS_LIMIT) {
				break;
			}

			$round++;
			$errorOutput->writeLineFormatted('');
			$errorOutput->writeLineFormatted(sprintf('Analysing fixed code (round %d)...', $round));
			// thousands of changed files do not fit on the command line
			$fixedFilesFile = sprintf('%s/%s.json', $tmpDir, uniqid('fixed-files-', true));
			FileWriter::write($fixedFilesFile, Json::encode(array_keys($changedFiles)));
			$command = ProcessHelper::getWorkerCommand(
				$_SERVER['argv'][0],
				self::NAME,
				$inceptionResult->getProjectConfigFile(),
				array_merge(
					['--' . self::OPTION_FIX_ROUND, $errorOutput->isDecorated() ? '--ansi' : '--no-ansi'],
					(bool) $input->getOption(ErrorsConsoleStyle::OPTION_NO_PROGRESS) ? ['--' . ErrorsConsoleStyle::OPTION_NO_PROGRESS] : [],
					(bool) $input->getOption('fix') ? ['--fix'] : [],
					(bool) $input->getOption('fix-ignored') ? ['--fix-ignored'] : [],
					['--' . self::OPTION_FIXED_FILES . '=' . escapeshellarg($fixedFilesFile)],
				),
				$input,
			);
			$process = Process::fromShellCommandline($command, timeout: null);
			try {
				// the progress bar of the analysis is on stderr, the result of the round on stdout
				$process->run(static function (string $type, string $buffer) use ($errorOutput): void {
					if ($type !== Process::ERR) {
						return;
					}

					$errorOutput->writeRaw($buffer);
				});
			} finally {
				@unlink($fixedFilesFile);
			}
			try {
				/** @var array{fixable: int, applied: int, changedFiles: list<string>} $roundResult */
				$roundResult = Json::decode($process->getOutput(), Json::FORCE_ARRAY);
			} catch (JsonException) {
				$stdOutput->getStyle()->error(sprintf(
					"%d %s fixed, but analysing the fixed code failed:\n%s",
					$fixedCount,
					$fixedCount === 1 ? 'error' : 'errors',
					trim($process->getOutput()),
				));

				return 1;
			}

			$fixableCount = $roundResult['fixable'];
			$appliedCount = $roundResult['applied'];
			$roundChangedFiles = $roundResult['changedFiles'];
		}

		$summary = sprintf(
			'%d %s fixed in %d %s',
			$fixedCount,
			$fixedCount === 1 ? 'error' : 'errors',
			count($changedFiles),
			count($changedFiles) === 1 ? 'file' : 'files',
		);
		if ($appliedCount > 0) {
			$stdOutput->getStyle()->warning(sprintf('%s. Fixing stopped after %d rounds, run PHPStan again to see what is left.', $summary, $round));
		} elseif ($fixableCount > 0) {
			$stdOutput->getStyle()->warning(sprintf(
				'%s, %d %s could not be fixed because of conflicting fixes',
				$summary,
				$fixableCount,
				$fixableCount === 1 ? 'error' : 'errors',
			));
		} else {
			$stdOutput->getStyle()->success($summary);

			return 0;
		}

		// some fixable errors are left, like errors left after the analysis
		return 1;
	}

	private function reportMissingResultCacheInCi(Output $errorOutput, AnalysisResult $analysisResult, bool $onlyFiles): void
	{
		if (
			$onlyFiles
			|| $analysisResult->isResultCacheUsed()
			|| $analysisResult->resultCacheExisted()
		) {
			return;
		}

		if (microtime(true) - $this->analysisStartTime < self::RESULT_CACHE_CI_NOTIFICATION_ELAPSED_LIMIT) {
			return;
		}

		if (!(new CiDetector())->isCiDetected()) {
			return;
		}

		$errorOutput->writeLineFormatted('<comment>Tip: This CI run was slow because it analysed your whole project from scratch - there was no result cache.</comment>');
		$errorOutput->writeLineFormatted('Persist PHPStan\'s result cache directory between CI runs to make your pipeline dramatically faster.');
		$errorOutput->writeLineFormatted('Only changed files and their dependencies are re-analysed, so most runs finish in a fraction of the time.');
		$errorOutput->writeLineFormatted('Learn how to set it up: https://phpstan.org/user-guide/result-cache');
		$errorOutput->writeLineFormatted('');
	}

	private function createStreamOutput(): StreamOutput
	{
		$resource = fopen('php://memory', 'w', false);
		if ($resource === false) {
			throw new ShouldNotHappenException();
		}
		return new StreamOutput($resource);
	}

	private function getMessageFromInternalError(FileHelper $fileHelper, InternalError $internalError, int $verbosity): string
	{
		// the context belongs to the first line of a message of several
		$messageLines = explode("\n", $internalError->getMessage(), 2);
		$message = sprintf('%s while %s', $messageLines[0], $internalError->getContextDescription());
		if (isset($messageLines[1])) {
			$message .= "\n" . $messageLines[1];
		}
		$hasLarastan = false;
		$isLaravelLast = false;

		foreach (array_reverse($internalError->getTrace()) as $traceItem) {
			if ($traceItem['file'] === null) {
				continue;
			}

			$file = $fileHelper->normalizePath($traceItem['file'], '/');

			if (str_contains($file, '/larastan/')) {
				$hasLarastan = true;
				$isLaravelLast = false;
				continue;
			}

			if (!str_contains($file, '/laravel/framework/')) {
				continue;
			}

			$isLaravelLast = true;
		}
		if ($hasLarastan) {
			if ($isLaravelLast) {
				$message .= "\n";
				$message .= "\n" . 'This message is coming from Laravel Framework itself.';
				$message .= "\n" . 'Larastan boots up your application in order to provide';
				$message .= "\n" . 'smarter static analysis of your codebase.';
				$message .= "\n";
				$message .= "\n" . 'In order to do that, the environment you run PHPStan in';
				$message .= "\n" . 'must match the environment you run your application in.';
				$message .= "\n";
				$message .= "\n" . 'Make sure you\'ve set your environment variables';
				$message .= "\n" . 'or the .env file correctly.';

				return $message;
			}

			$bugReportUrl = 'https://github.com/larastan/larastan/issues/new?template=bug-report.md';
		} else {
			$bugReportUrl = 'https://github.com/phpstan/phpstan/issues/new?template=Bug_report.yaml';
		}
		if ($internalError->getTraceAsString() !== null) {
			if (OutputInterface::VERBOSITY_VERBOSE <= $verbosity) {
				$firstTraceItem = $internalError->getTrace()[0] ?? null;
				$trace = '';
				if ($firstTraceItem !== null && $firstTraceItem['file'] !== null && $firstTraceItem['line'] !== null) {
					$trace = sprintf('## %s(%d)%s', $firstTraceItem['file'], $firstTraceItem['line'], "\n");
				}
				$trace .= $internalError->getTraceAsString();

				if ($internalError->shouldReportBug()) {
					$message .= sprintf('%sPost the following stack trace to %s: %s%s', "\n", $bugReportUrl, "\n", $trace);
				} else {
					$message .= sprintf('%s%s', "\n\n", $trace);
				}
			} else {
				if ($internalError->shouldReportBug()) {
					$message .= sprintf('%sRun PHPStan with -v option and post the stack trace to:%s%s%s', "\n\n", "\n", $bugReportUrl, "\n");
				} else {
					$message .= sprintf('%sRun PHPStan with -v option to see the stack trace', "\n");
				}
			}
		}

		return $message;
	}

	private function generateBaseline(string $generateBaselineFile, InceptionResult $inceptionResult, AnalysisResult $analysisResult, OutputInterface $output, bool $allowEmptyBaseline, string $baselineExtension, bool $failWithoutResultCache, Output $summaryOutput): int
	{
		if (!$allowEmptyBaseline && !$analysisResult->hasErrors()) {
			$inceptionResult->getStdOutput()->getStyle()->error('No errors were found during the analysis. Baseline could not be generated.');
			$inceptionResult->getStdOutput()->writeLineFormatted('To allow generating empty baselines, pass <fg=cyan>--allow-empty-baseline</> option.');

			return $inceptionResult->handleReturn(1, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount(), $summaryOutput);
		}

		$streamOutput = $this->createStreamOutput();
		$errorConsoleStyle = new ErrorsConsoleStyle(new StringInput(''), $streamOutput);
		$baselineOutput = new SymfonyOutput($streamOutput, new SymfonyStyle($errorConsoleStyle));
		$baselineFileDirectory = dirname($generateBaselineFile);
		$baselinePathHelper = new ParentDirectoryRelativePathHelper($baselineFileDirectory);
		$rawMessageInBaseline = $inceptionResult->getContainer()->getParameter('featureToggles')['rawMessageInBaseline'];

		if ($baselineExtension === 'php') {
			$baselineErrorFormatter = new BaselinePhpErrorFormatter($baselinePathHelper, $rawMessageInBaseline);
			$baselineErrorFormatter->formatErrors($analysisResult, $baselineOutput);
		} else {
			$baselineErrorFormatter = new BaselineNeonErrorFormatter($baselinePathHelper, $rawMessageInBaseline);
			$existingBaselineContent = is_file($generateBaselineFile) ? FileReader::read($generateBaselineFile) : '';
			$baselineErrorFormatter->formatErrors($analysisResult, $baselineOutput, $existingBaselineContent);
		}

		$stream = $streamOutput->getStream();
		rewind($stream);
		$baselineContents = stream_get_contents($stream);

		try {
			DirectoryCreator::ensureDirectoryExists($baselineFileDirectory, 0644);
		} catch (DirectoryCreatorException $e) {
			$inceptionResult->getStdOutput()->writeLineFormatted($e->getMessage());

			return $inceptionResult->handleReturn(1, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount(), $summaryOutput);
		}

		try {
			FileWriter::write($generateBaselineFile, $baselineContents);
		} catch (CouldNotWriteFileException $e) {
			$inceptionResult->getStdOutput()->writeLineFormatted($e->getMessage());

			return $inceptionResult->handleReturn(1, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount(), $summaryOutput);
		}

		$errorsCount = 0;
		$unignorableCount = 0;
		foreach ($analysisResult->getFileSpecificErrors() as $fileSpecificError) {
			if (!$fileSpecificError->canBeIgnored()) {
				$unignorableCount++;
				if ($output->isVeryVerbose()) {
					$inceptionResult->getStdOutput()->writeLineFormatted('<error>Unignorable errors could not be added to the baseline:</error>');
					$inceptionResult->getStdOutput()->writeLineFormatted($fileSpecificError->getMessage());
					$inceptionResult->getStdOutput()->writeLineFormatted($fileSpecificError->getFile());
					$inceptionResult->getStdOutput()->writeLineFormatted('');
				}
				continue;
			}

			$errorsCount++;
		}

		$message = sprintf('Baseline generated with %d %s.', $errorsCount, $errorsCount === 1 ? 'error' : 'errors');

		if (
			$unignorableCount === 0
			&& count($analysisResult->getNotFileSpecificErrors()) === 0
		) {
			$inceptionResult->getStdOutput()->getStyle()->success($message);
		} else {
			if ($output->isVeryVerbose()) {
				$inceptionResult->getStdOutput()->getStyle()->warning($message . "\nSome errors could not be put into baseline.");
			} else {
				$inceptionResult->getStdOutput()->getStyle()->warning($message . "\nSome errors could not be put into baseline. Re-run PHPStan with \"-vv\" and fix them.");
			}
		}

		$exitCode = 0;
		if ($failWithoutResultCache && !$analysisResult->isResultCacheUsed()) {
			$exitCode = 2;
		}

		return $inceptionResult->handleReturn($exitCode, $analysisResult->getPeakMemoryUsageBytes(), $this->analysisStartTime, $analysisResult->getWorkerCount(), $summaryOutput);
	}

	/**
	 * @param string[] $files
	 */
	private function runFixer(InceptionResult $inceptionResult, Container $container, InputInterface $input, OutputInterface $output, array $files): int
	{
		$ciDetector = new CiDetector();
		if ($ciDetector->isCiDetected()) {
			$inceptionResult->getStdOutput()->writeLineFormatted('PHPStan Pro can\'t run in CI environment yet. Stay tuned!');

			return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
		}

		// this process defers bootstrapFiles like the rest of the analyse flow but never
		// reaches the points that run them - and FixerApplication asks the
		// StubFilesExtensions (file monitor), which may rely on bootstrapFiles. Its
		// workers are spawned, never forked, so no child inherits resources the files open
		// and the eager run is safe.
		try {
			$container->getByType(BootstrapFilesRunner::class)->run($inceptionResult->getErrorOutput(), (bool) $input->getOption('debug'));
		} catch (InceptionNotSuccessfulException) {
			return $inceptionResult->handleReturn(1, null, $this->analysisStartTime);
		}

		/** @var FixerApplication $fixerApplication */
		$fixerApplication = $container->getByType(FixerApplication::class);

		return $fixerApplication->run(
			$inceptionResult,
			$input,
			$output,
			count($files),
			$_SERVER['argv'][0],
		);
	}

	/**
	 * @param list<string> $processedFiles
	 */
	private function runDiagnoseExtensions(Container $container, Output $errorOutput, array $processedFiles = []): void
	{
		if (!$errorOutput->isDebug()) {
			return;
		}

		/** @var PHPStanDiagnoseExtension $phpstanDiagnoseExtension */
		$phpstanDiagnoseExtension = $container->getService('phpstanDiagnoseExtension');

		// not using tag for this extension to make sure it's always first
		$phpstanDiagnoseExtension->print($errorOutput, $processedFiles);

		foreach ($container->getExtensionsCollection(DiagnoseExtension::class)->getAll() as $extension) {
			$extension->print($errorOutput);
		}
	}

}
