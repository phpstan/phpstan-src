<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Closure;
use PHPStan\Analyser\ResultCache\LazyCollectedData;
use PHPStan\Collectors\CollectedData;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Rules\Registry as RuleRegistry;
use Throwable;
use function array_fill_keys;
use function array_merge;
use function count;

/**
 * @phpstan-import-type CollectorData from CollectedData
 */
#[AutowiredService]
final class Analyser
{

	public function __construct(
		private FileAnalyser $fileAnalyser,
		private RuleRegistry $ruleRegistry,
		private CollectorRegistry $collectorRegistry,
		#[AutowiredParameter(ref: '@' . NodeScopeResolver::class)]
		private NodeScopeResolver $nodeScopeResolver,
		#[AutowiredParameter]
		private int $internalErrorsCountLimit,
	)
	{
	}

	/**
	 * @param string[] $files
	 * @param Closure(string $file): void|null $preFileCallback
	 * @param Closure(int, list<string>=): void|null $postFileCallback
	 * @param string[]|null $allAnalysedFiles
	 */
	public function analyse(
		array $files,
		?Closure $preFileCallback = null,
		?Closure $postFileCallback = null,
		bool $debug = false,
		?array $allAnalysedFiles = null,
	): AnalyserResult
	{
		if ($allAnalysedFiles === null) {
			$allAnalysedFiles = $files;
		}

		$this->nodeScopeResolver->setAnalysedFiles($allAnalysedFiles);
		$allAnalysedFiles = array_fill_keys($allAnalysedFiles, true);

		/** @var list<Error> $errors */
		$errors = [];
		/** @var list<Error> $filteredPhpErrors */
		$filteredPhpErrors = [];
		/** @var list<Error> $allPhpErrors */
		$allPhpErrors = [];

		/** @var list<Error> $locallyIgnoredErrors */
		$locallyIgnoredErrors = [];

		$linesToIgnore = [];
		$unmatchedLineIgnores = [];

		/** @var CollectorData $collectedData */
		$collectedData = [];

		$internalErrorsCount = 0;
		$reachedInternalErrorsCountLimit = false;
		$dependencies = [];
		$usedTraitDependencies = [];
		$valueDependencies = ['values' => [], 'dependents' => []];
		$packageDependencies = [];
		$exportedNodes = [];
		$allProcessedFiles = [];
		foreach ($files as $file) {
			if ($preFileCallback !== null) {
				$preFileCallback($file);
			}

			try {
				$fileAnalyserResult = $this->fileAnalyser->analyseFile(
					$file,
					$allAnalysedFiles,
					$this->ruleRegistry,
					$this->collectorRegistry,
					null,
				);
				$errors = array_merge($errors, $fileAnalyserResult->getErrors());
				$filteredPhpErrors = array_merge($filteredPhpErrors, $fileAnalyserResult->getFilteredPhpErrors());
				$allPhpErrors = array_merge($allPhpErrors, $fileAnalyserResult->getAllPhpErrors());
				$processedFiles = $fileAnalyserResult->getProcessedFiles();
				$allProcessedFiles = array_merge($allProcessedFiles, $processedFiles);

				$locallyIgnoredErrors = array_merge($locallyIgnoredErrors, $fileAnalyserResult->getLocallyIgnoredErrors());
				$linesToIgnore[$file] = $fileAnalyserResult->getLinesToIgnore();
				$unmatchedLineIgnores[$file] = $fileAnalyserResult->getUnmatchedLineIgnores();
				$collectedData = array_merge($collectedData, $fileAnalyserResult->getCollectedData());
				$dependencies[$file] = $fileAnalyserResult->getDependencies();
				$usedTraitDependencies[$file] = $fileAnalyserResult->getUsedTraitDependencies();
				$valueDependencies = ValueDependencyCollector::merge($valueDependencies, $fileAnalyserResult->getValueDependencies());
				$packageDependencies[$file] = $fileAnalyserResult->getPackageDependencies();

				$fileExportedNodes = $fileAnalyserResult->getExportedNodes();
				if (count($fileExportedNodes) > 0) {
					$exportedNodes[$file] = $fileExportedNodes;
				}
			} catch (Throwable $t) {
				if ($debug) {
					throw $t;
				}
				$internalErrorsCount++;
				$recursion = InfiniteRecursionReport::fromThrowable($t);
				$errors[] = (new Error($recursion !== null ? $recursion->getMessage() : $t->getMessage(), $file, canBeIgnored: $t))
					->withIdentifier('phpstan.internal')
					->withMetadata([
						InternalError::STACK_TRACE_METADATA_KEY => $recursion !== null ? $recursion->getTrace() : InternalError::prepareTrace($t),
						InternalError::STACK_TRACE_AS_STRING_METADATA_KEY => $recursion !== null ? $recursion->getTraceAsString() : $t->getTraceAsString(),
						InternalError::SHOULD_REPORT_BUG_METADATA_KEY => $recursion === null || $recursion->shouldReportBug(),
					]);
				$processedFiles = [$file];
				if ($internalErrorsCount >= $this->internalErrorsCountLimit) {
					$reachedInternalErrorsCountLimit = true;
					break;
				}
			}

			if ($postFileCallback === null) {
				continue;
			}

			$postFileCallback(1, $processedFiles);
		}

		return new AnalyserResult(
			unorderedErrors: $errors,
			filteredPhpErrors: $filteredPhpErrors,
			allPhpErrors: $allPhpErrors,
			locallyIgnoredErrors: $locallyIgnoredErrors,
			linesToIgnore: $linesToIgnore,
			unmatchedLineIgnores: $unmatchedLineIgnores,
			internalErrors: [],
			collectedData: LazyCollectedData::fromArray($collectedData),
			dependencies: $internalErrorsCount === 0 ? $dependencies : null,
			usedTraitDependencies: $internalErrorsCount === 0 ? $usedTraitDependencies : null,
			valueDependencies: $internalErrorsCount === 0 ? $valueDependencies : null,
			packageDependencies: $internalErrorsCount === 0 ? $packageDependencies : null,
			exportedNodes: $exportedNodes,
			reachedInternalErrorsCountLimit: $reachedInternalErrorsCountLimit,
			// analysis ran in this process - its peak is read where the number is printed
			peakMemoryUsageBytes: 0,
			processedFiles: $allProcessedFiles,
		);
	}

}
