<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Closure;
use PHPStan\Analyser\AnalyserResult;
use PHPStan\Analyser\AnalyserResultFinalizer;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\FileAnalyserResult;
use PHPStan\Analyser\Ignore\IgnoredErrorHelper;
use PHPStan\Analyser\ResultCache\LazyCollectedData;
use PHPStan\Analyser\ResultCache\ResultCacheManagerFactory;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Collectors\CollectedData;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\BytesHelper;
use PHPStan\PhpDoc\StubFilesProvider;
use PHPStan\PhpDoc\StubValidator;
use PHPStan\ShouldNotHappenException;
use Symfony\Component\Console\Input\InputInterface;
use function array_merge;
use function array_unique;
use function count;
use function fclose;
use function feof;
use function fgets;
use function fopen;
use function memory_get_peak_usage;
use function microtime;
use function sprintf;

/**
 * @phpstan-import-type CollectorData from CollectedData
 * @phpstan-import-type LinesToIgnore from FileAnalyserResult
 * @phpstan-import-type ValueDependencies from ValueDependencyCollector
 */
#[AutowiredService]
final class AnalyseApplication
{

	public function __construct(
		private BootstrapFilesRunner $bootstrapFilesRunner,
		private AnalyserRunner $analyserRunner,
		private AnalyserResultFinalizer $analyserResultFinalizer,
		private StubValidator $stubValidator,
		private ResultCacheManagerFactory $resultCacheManagerFactory,
		private IgnoredErrorHelper $ignoredErrorHelper,
		private StubFilesProvider $stubFilesProvider,
	)
	{
	}

	/**
	 * @param string[] $files
	 * @param mixed[]|null $projectConfigArray
	 * @throws InceptionNotSuccessfulException
	 */
	public function analyse(
		array $files,
		bool $onlyFiles,
		Output $stdOutput,
		Output $errorOutput,
		bool $defaultLevelUsed,
		bool $debug,
		?string $projectConfigFile,
		?array $projectConfigArray,
		?string $tmpFile,
		?string $insteadOfFile,
		InputInterface $input,
	): AnalysisResult
	{
		$isResultCacheUsed = false;
		$fileReplacements = [];
		if ($tmpFile !== null && $insteadOfFile !== null) {
			$fileReplacements = [$insteadOfFile => $tmpFile];
		}
		$resultCacheManager = $this->resultCacheManagerFactory->create($fileReplacements);
		$resultCacheExisted = $resultCacheManager->resultCacheExists();

		$ignoredErrorHelperResult = $this->ignoredErrorHelper->initialize();
		$fileSpecificErrors = [];
		$fixableIgnoredErrors = [];
		if (count($ignoredErrorHelperResult->getErrors()) > 0) {
			$notFileSpecificErrors = $ignoredErrorHelperResult->getErrors();
			$internalErrors = [];
			$collectedData = LazyCollectedData::fromArray([]);
			$savedResultCache = false;
			$memoryUsageBytes = 0;
			$workerCount = 0;
			$processedFiles = [];
			if ($errorOutput->isVeryVerbose()) {
				$errorOutput->writeLineFormatted('Result cache was not saved because of ignoredErrorHelperResult errors.');
			}
		} else {
			$resultCache = $resultCacheManager->restore($files, $debug, $onlyFiles, $projectConfigArray, $errorOutput);
			$intermediateAnalyserResult = $this->runAnalyser(
				$resultCache->getFilesToAnalyse(),
				$files,
				$debug,
				$projectConfigFile,
				$tmpFile,
				$insteadOfFile,
				$stdOutput,
				$errorOutput,
				$input,
			);

			$projectStubFiles = $this->stubFilesProvider->getProjectStubFiles();

			$forceValidateStubFiles = (bool) ($_SERVER['__PHPSTAN_FORCE_VALIDATE_STUB_FILES'] ?? false);
			if (
				($resultCache->isFullAnalysis() || $resultCache->hasChangedStubFiles())
				&& count($projectStubFiles) !== 0
				&& (!$onlyFiles || $forceValidateStubFiles)
			) {
				$stubErrors = $this->stubValidator->validate($projectStubFiles, $debug);
				$intermediateAnalyserResult = new AnalyserResult(
					unorderedErrors: array_merge($intermediateAnalyserResult->getUnorderedErrors(), $stubErrors),
					filteredPhpErrors: $intermediateAnalyserResult->getFilteredPhpErrors(),
					allPhpErrors: $intermediateAnalyserResult->getAllPhpErrors(),
					locallyIgnoredErrors: $intermediateAnalyserResult->getLocallyIgnoredErrors(),
					linesToIgnore: $intermediateAnalyserResult->getLinesToIgnore(),
					unmatchedLineIgnores: $intermediateAnalyserResult->getUnmatchedLineIgnores(),
					internalErrors: $intermediateAnalyserResult->getInternalErrors(),
					collectedData: $intermediateAnalyserResult->getLazyCollectedData(),
					dependencies: $intermediateAnalyserResult->getDependencies(),
					usedTraitDependencies: $intermediateAnalyserResult->getUsedTraitDependencies(),
					valueDependencies: $intermediateAnalyserResult->getValueDependencies(),
					packageDependencies: $intermediateAnalyserResult->getPackageDependencies(),
					exportedNodes: $intermediateAnalyserResult->getExportedNodes(),
					reachedInternalErrorsCountLimit: $intermediateAnalyserResult->hasReachedInternalErrorsCountLimit(),
					peakMemoryUsageBytes: $intermediateAnalyserResult->getPeakMemoryUsageBytes(),
					processedFiles: $intermediateAnalyserResult->getProcessedFiles(),
					workerCount: $intermediateAnalyserResult->getWorkerCount(),
				);
			}

			$processedFiles = $intermediateAnalyserResult->getProcessedFiles();

			$resultCacheResult = $resultCacheManager->process($intermediateAnalyserResult, $resultCache, $errorOutput, $onlyFiles, true);
			[$preRuleCallback, $postRuleCallback] = $this->createRuleCallbacks($debug, $stdOutput);
			$finalizerResult = $this->analyserResultFinalizer->finalize(
				$this->switchTmpFileInAnalyserResult($resultCacheResult->getAnalyserResult(), $insteadOfFile, $tmpFile),
				$onlyFiles,
				$debug,
				$preRuleCallback,
				$postRuleCallback,
				// with -vvv the diagnose extensions print, and a rule can fill what they print only while it runs
				$errorOutput->isDebug() ? [] : $resultCache->getCollectedDataRuleResults(),
				$resultCache->getAppearedSymbols(),
				$input->hasOption('fix') && ($input->getOption('fix') === true || $input->getOption('fix-ignored') === true),
			);
			if ($finalizerResult->getReusedRulesCount() > 0 && $errorOutput->isVeryVerbose()) {
				$errorOutput->writeLineFormatted(sprintf(
					'Result cache reused the errors of %d of %d rules on collected data.',
					$finalizerResult->getReusedRulesCount(),
					count($finalizerResult->getCollectedDataRuleResults()),
				));
			}
			$savedResultCache = $resultCacheResult->save($finalizerResult);
			$analyserResult = $finalizerResult->getAnalyserResult();
			$internalErrors = $analyserResult->getInternalErrors();
			$errors = array_merge(
				$analyserResult->getErrors(),
				$analyserResult->getFilteredPhpErrors(),
			);
			$hasInternalErrors = count($internalErrors) > 0 || $analyserResult->hasReachedInternalErrorsCountLimit();
			$memoryUsageBytes = $analyserResult->getPeakMemoryUsageBytes();
			$workerCount = $analyserResult->getWorkerCount();
			$isResultCacheUsed = !$resultCache->isFullAnalysis();

			$collectedData = $resultCacheResult->getSavedCollectedData() ?? $analyserResult->getLazyCollectedData();
			$ignoredErrorHelperProcessedResult = $ignoredErrorHelperResult->process(
				$errors,
				$onlyFiles,
				$files,
				$hasInternalErrors,
				$finalizerResult->isCollectedDataRuleSkippedForOnlyFiles(),
				$collectedData,
			);
			$fileSpecificErrors = $ignoredErrorHelperProcessedResult->getNotIgnoredErrors();
			$notFileSpecificErrors = $ignoredErrorHelperProcessedResult->getOtherIgnoreMessages();
			foreach ($ignoredErrorHelperProcessedResult->getIgnoredErrors() as [$ignoredError]) {
				if ($ignoredError->getFixedErrorDiffs() === []) {
					continue;
				}

				$fixableIgnoredErrors[] = $ignoredError;
			}
			foreach ($analyserResult->getLocallyIgnoredErrors() as $locallyIgnoredError) {
				if ($locallyIgnoredError->getFixedErrorDiffs() === []) {
					continue;
				}

				$fixableIgnoredErrors[] = $locallyIgnoredError;
			}
		}

		return new AnalysisResult(
			$fileSpecificErrors,
			$notFileSpecificErrors,
			$internalErrors,
			[],
			fn (): array => $this->mapCollectedData($collectedData->toArray()),
			$defaultLevelUsed,
			$projectConfigFile,
			$savedResultCache,
			$memoryUsageBytes,
			$isResultCacheUsed,
			$processedFiles,
			$resultCacheExisted,
			$workerCount,
			$fixableIgnoredErrors,
		);
	}

	/**
	 * @param CollectorData $collectedData
	 *
	 * @return list<CollectedData>
	 */
	private function mapCollectedData(array $collectedData): array
	{
		$result = [];
		foreach ($collectedData as $file => $dataPerCollector) {
			foreach ($dataPerCollector as $collectorType => $rawData) {
				$result[] = new CollectedData($rawData, $file, $collectorType);
			}
		}
		return $result;
	}

	/**
	 * @param string[] $files
	 * @param string[] $allAnalysedFiles
	 * @throws InceptionNotSuccessfulException
	 */
	private function runAnalyser(
		array $files,
		array $allAnalysedFiles,
		bool $debug,
		?string $projectConfigFile,
		?string $tmpFile,
		?string $insteadOfFile,
		Output $stdOutput,
		Output $errorOutput,
		InputInterface $input,
	): AnalyserResult
	{
		$filesCount = count($files);
		$allAnalysedFilesCount = count($allAnalysedFiles);
		if ($filesCount === 0) {
			// nothing to analyse, but the deferred bootstrapFiles still must
			// run in the main thread: the phases that follow may reflect
			// analysed code (stub validation, collector rules from the result
			// cache)
			$this->bootstrapFilesRunner->run($errorOutput, $debug);
			$errorOutput->getStyle()->progressStart($allAnalysedFilesCount);
			$errorOutput->getStyle()->progressAdvance($allAnalysedFilesCount);
			$errorOutput->getStyle()->progressFinish();
			return new AnalyserResult(
				unorderedErrors: [],
				filteredPhpErrors: [],
				allPhpErrors: [],
				locallyIgnoredErrors: [],
				linesToIgnore: [],
				unmatchedLineIgnores: [],
				internalErrors: [],
				collectedData: LazyCollectedData::fromArray([]),
				dependencies: [],
				usedTraitDependencies: [],
				valueDependencies: ['values' => [], 'dependents' => []],
				packageDependencies: [],
				exportedNodes: [],
				reachedInternalErrorsCountLimit: false,
				peakMemoryUsageBytes: 0,
				processedFiles: [],
			);
		}

		if (!$debug) {
			$preFileCallback = null;
			$postFileCallback = static function (int $step, array $processedFiles = [], ?float $remainingTime = null) use ($errorOutput): void {
				if ($remainingTime !== null) {
					$errorOutput->getStyle()->progressRemainingTime($remainingTime);
				}
				$errorOutput->getStyle()->progressAdvance($step);
			};

			$errorOutput->getStyle()->progressStart($allAnalysedFilesCount);
			$errorOutput->getStyle()->progressAdvance($allAnalysedFilesCount - $filesCount);
		} else {
			$startTime = null;
			$preFileCallback = static function (string $file) use ($stdOutput, &$startTime): void {
				$stdOutput->writeLineFormatted($file);
				$startTime = microtime(true);
			};
			$postFileCallback = null;
			if ($stdOutput->isDebug()) {
				$previousMemory = memory_get_peak_usage(true);
				$postFileCallback = static function (int $step, array $processedFiles = []) use ($stdOutput, &$previousMemory, &$startTime, &$linesOfCode): void {
					if ($startTime === null) {
						throw new ShouldNotHappenException();
					}
					$currentTotalMemory = memory_get_peak_usage(true);
					$elapsedTime = microtime(true) - $startTime;

					$linesOfCode = 0;
					foreach (array_unique($processedFiles) as $processedFile) {
						$handle = @fopen($processedFile, 'r');
						if ($handle === false) {
							continue;
						}

						while (!feof($handle)) {
							fgets($handle);
							$linesOfCode++;
						}
						fclose($handle);
					}

					$stdOutput->writeLineFormatted(sprintf('--- consumed %s, total %s, took %.2f s, %.3f LoC/s', BytesHelper::bytes($currentTotalMemory - $previousMemory), BytesHelper::bytes($currentTotalMemory), $elapsedTime, $linesOfCode / $elapsedTime));
					$previousMemory = $currentTotalMemory;
				};
			}
		}

		$analyserResult = $this->analyserRunner->runAnalyser($files, $allAnalysedFiles, $preFileCallback, $postFileCallback, $debug, true, $projectConfigFile, $tmpFile, $insteadOfFile, $input, $errorOutput);

		if (!$debug) {
			$errorOutput->getStyle()->progressFinish();
		}

		return $analyserResult;
	}

	/**
	 * Prints the rules on CollectedDataNode the way --debug prints the analysed files. They run after
	 * all files and can take longer than the analysis itself.
	 *
	 * @return array{Closure(string $ruleClass): void|null, Closure(): void|null}
	 */
	private function createRuleCallbacks(bool $debug, Output $stdOutput): array
	{
		if (!$debug) {
			return [
				null,
				null,
			];
		}

		$startTime = null;
		$preRuleCallback = static function (string $ruleClass) use ($stdOutput, &$startTime): void {
			$stdOutput->writeLineFormatted(sprintf('Running %s on the collected data', $ruleClass));
			$startTime = microtime(true);
		};
		if (!$stdOutput->isDebug()) {
			return [
				$preRuleCallback,
				null,
			];
		}

		$previousMemory = memory_get_peak_usage(true);
		$postRuleCallback = static function () use ($stdOutput, &$previousMemory, &$startTime): void {
			if ($startTime === null) {
				throw new ShouldNotHappenException();
			}
			$currentTotalMemory = memory_get_peak_usage(true);
			$stdOutput->writeLineFormatted(sprintf('--- consumed %s, total %s, took %.2f s', BytesHelper::bytes($currentTotalMemory - $previousMemory), BytesHelper::bytes($currentTotalMemory), microtime(true) - $startTime));
			$previousMemory = $currentTotalMemory;
		};

		return [
			$preRuleCallback,
			$postRuleCallback,
		];
	}

	private function switchTmpFileInAnalyserResult(
		AnalyserResult $analyserResult,
		?string $insteadOfFile,
		?string $tmpFile,
	): AnalyserResult
	{
		if ($insteadOfFile === null || $tmpFile === null) {
			return $analyserResult;
		}

		$dependencies = null;
		if ($analyserResult->getDependencies() !== null) {
			$dependencies = $this->switchTmpFileInDependencies($analyserResult->getDependencies(), $insteadOfFile, $tmpFile);
		}
		$usedTraitDependencies = null;
		if ($analyserResult->getUsedTraitDependencies() !== null) {
			$usedTraitDependencies = $this->switchTmpFileInDependencies($analyserResult->getUsedTraitDependencies(), $insteadOfFile, $tmpFile);
		}
		$valueDependencies = null;
		if ($analyserResult->getValueDependencies() !== null) {
			$valueDependencies = $this->switchTmpFileInValueDependencies($analyserResult->getValueDependencies(), $insteadOfFile, $tmpFile);
		}
		$packageDependencies = null;
		if ($analyserResult->getPackageDependencies() !== null) {
			$packageDependencies = $this->switchTmpFileInDependencies($analyserResult->getPackageDependencies(), $insteadOfFile, $tmpFile);
		}

		$exportedNodes = [];
		foreach ($analyserResult->getExportedNodes() as $file => $fileExportedNodes) {
			if ($file === $tmpFile) {
				$file = $insteadOfFile;
			}

			$exportedNodes[$file] = $fileExportedNodes;
		}

		return new AnalyserResult(
			unorderedErrors: $this->switchTmpFileInErrors($analyserResult->getUnorderedErrors(), $insteadOfFile, $tmpFile),
			filteredPhpErrors: $this->switchTmpFileInErrors($analyserResult->getFilteredPhpErrors(), $insteadOfFile, $tmpFile),
			allPhpErrors: $this->switchTmpFileInErrors($analyserResult->getAllPhpErrors(), $insteadOfFile, $tmpFile),
			locallyIgnoredErrors: $this->switchTmpFileInErrors($analyserResult->getLocallyIgnoredErrors(), $insteadOfFile, $tmpFile),
			linesToIgnore: $this->switchTmpFileInLinesToIgnore($analyserResult->getLinesToIgnore(), $insteadOfFile, $tmpFile),
			unmatchedLineIgnores: $this->switchTmpFileInLinesToIgnore($analyserResult->getUnmatchedLineIgnores(), $insteadOfFile, $tmpFile),
			internalErrors: $analyserResult->getInternalErrors(),
			collectedData: $analyserResult->getLazyCollectedData()->withRenamedFile($tmpFile, $insteadOfFile),
			dependencies: $dependencies,
			usedTraitDependencies: $usedTraitDependencies,
			valueDependencies: $valueDependencies,
			packageDependencies: $packageDependencies,
			exportedNodes: $exportedNodes,
			reachedInternalErrorsCountLimit: $analyserResult->hasReachedInternalErrorsCountLimit(),
			peakMemoryUsageBytes: $analyserResult->getPeakMemoryUsageBytes(),
			processedFiles: $analyserResult->getProcessedFiles(),
			workerCount: $analyserResult->getWorkerCount(),
		);
	}

	/**
	 * @param array<string, array<string>> $dependencies
	 * @return array<string, array<string>>
	 */
	private function switchTmpFileInDependencies(array $dependencies, string $insteadOfFile, string $tmpFile): array
	{
		$newDependencies = [];
		foreach ($dependencies as $dependencyFile => $dependentFiles) {
			$new = [];
			foreach ($dependentFiles as $file) {
				if ($file === $tmpFile) {
					$new[] = $insteadOfFile;
					continue;
				}

				$new[] = $file;
			}

			$key = $dependencyFile;
			if ($key === $tmpFile) {
				$key = $insteadOfFile;
			}

			$newDependencies[$key] = $new;
		}

		return $newDependencies;
	}

	/**
	 * @param ValueDependencies $dependencies
	 * @return ValueDependencies
	 */
	private function switchTmpFileInValueDependencies(array $dependencies, string $insteadOfFile, string $tmpFile): array
	{
		$dependents = [];
		foreach ($dependencies['dependents'] as $dependentFile => $ids) {
			$dependents[$dependentFile === $tmpFile ? $insteadOfFile : $dependentFile] = $ids;
		}

		return ['values' => $dependencies['values'], 'dependents' => $dependents];
	}

	/**
	 * @param list<Error> $errors
	 * @return list<Error>
	 */
	private function switchTmpFileInErrors(array $errors, string $insteadOfFile, string $tmpFile): array
	{
		$newErrors = [];
		foreach ($errors as $error) {
			if ($error->getFilePath() === $tmpFile) {
				$error = $error->changeFilePath($insteadOfFile);
			}
			if ($error->getTraitFilePath() === $tmpFile) {
				$error = $error->changeTraitFilePath($insteadOfFile);
			}

			$newErrors[] = $error;
		}

		return $newErrors;
	}

	/**
	 * @param array<string, LinesToIgnore> $linesToIgnore
	 * @return array<string, LinesToIgnore>
	 */
	private function switchTmpFileInLinesToIgnore(array $linesToIgnore, string $insteadOfFile, string $tmpFile): array
	{
		$newLinesToIgnore = [];
		foreach ($linesToIgnore as $file => $lines) {
			if ($file === $tmpFile) {
				$file = $insteadOfFile;
			}

			$newLines = [];
			foreach ($lines as $f => $line) {
				if ($f === $tmpFile) {
					$f = $insteadOfFile;
				}

				$newLines[$f] = $line;
			}

			$newLinesToIgnore[$file] = $newLines;
		}

		return $newLinesToIgnore;
	}

}
