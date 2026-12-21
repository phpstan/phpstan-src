<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Analyser\ResultCache\LazyCollectedData;
use PHPStan\Dependency\RootExportedNode;
use function usort;

/**
 * @phpstan-import-type LinesToIgnore from FileAnalyserResult
 * @phpstan-import-type ValueDependencies from ValueDependencyCollector
 */
final class AnalyserResult
{

	/** @var list<Error>|null */
	private ?array $errors = null;

	/**
	 * @param list<Error> $unorderedErrors
	 * @param list<Error> $filteredPhpErrors
	 * @param list<Error> $allPhpErrors
	 * @param list<Error> $locallyIgnoredErrors
	 * @param array<string, LinesToIgnore> $linesToIgnore
	 * @param array<string, LinesToIgnore> $unmatchedLineIgnores
	 * @param list<InternalError> $internalErrors
	 * @param array<string, array<string>>|null $dependencies
	 * @param array<string, array<string>>|null $usedTraitDependencies
	 * @param ValueDependencies|null $valueDependencies see ValueDependencyCollector
	 * @param array<string, array<string>>|null $packageDependencies
	 * @param array<string, array<RootExportedNode>> $exportedNodes
	 * @param list<string> $processedFiles
	 * @param array<string, array{int, int}> $analysisTimes microseconds per file measured by parallel workers, and the bytes of the traits analysed with it
	 */
	public function __construct(
		private array $unorderedErrors,
		private array $filteredPhpErrors,
		private array $allPhpErrors,
		private array $locallyIgnoredErrors,
		private array $linesToIgnore,
		private array $unmatchedLineIgnores,
		private array $internalErrors,
		private LazyCollectedData $collectedData,
		private ?array $dependencies,
		private ?array $usedTraitDependencies,
		private ?array $valueDependencies,
		private ?array $packageDependencies,
		private array $exportedNodes,
		private bool $reachedInternalErrorsCountLimit,
		private int $peakMemoryUsageBytes,
		private array $processedFiles,
		private int $workerCount = 0,
		private array $analysisTimes = [],
	)
	{
	}

	/**
	 * @return array<string, array{int, int}>
	 */
	public function getAnalysisTimes(): array
	{
		return $this->analysisTimes;
	}

	/**
	 * How many parallel workers produced this result; 0 when the analysis ran in
	 * the main process.
	 */
	public function getWorkerCount(): int
	{
		return $this->workerCount;
	}

	/**
	 * @return list<Error>
	 */
	public function getUnorderedErrors(): array
	{
		return $this->unorderedErrors;
	}

	/**
	 * @return list<Error>
	 */
	public function getErrors(): array
	{
		if (!isset($this->errors)) {
			$this->errors = $this->unorderedErrors;
			usort(
				$this->errors,
				static fn (Error $a, Error $b): int => [
					$a->getFile(),
					$a->getLine(),
					$a->getMessage(),
				] <=> [
					$b->getFile(),
					$b->getLine(),
					$b->getMessage(),
				],
			);
		}

		return $this->errors;
	}

	/**
	 * @return list<Error>
	 */
	public function getFilteredPhpErrors(): array
	{
		return $this->filteredPhpErrors;
	}

	/**
	 * @return list<Error>
	 */
	public function getAllPhpErrors(): array
	{
		return $this->allPhpErrors;
	}

	/**
	 * @return list<Error>
	 */
	public function getLocallyIgnoredErrors(): array
	{
		return $this->locallyIgnoredErrors;
	}

	/**
	 * @return array<string, LinesToIgnore>
	 */
	public function getLinesToIgnore(): array
	{
		return $this->linesToIgnore;
	}

	/**
	 * @return array<string, LinesToIgnore>
	 */
	public function getUnmatchedLineIgnores(): array
	{
		return $this->unmatchedLineIgnores;
	}

	/**
	 * @return list<InternalError>
	 */
	public function getInternalErrors(): array
	{
		return $this->internalErrors;
	}

	public function getLazyCollectedData(): LazyCollectedData
	{
		return $this->collectedData;
	}

	/**
	 * @return array<string, array<string>>|null
	 */
	public function getDependencies(): ?array
	{
		return $this->dependencies;
	}

	/**
	 * @return array<string, array<string>>|null
	 */
	public function getUsedTraitDependencies(): ?array
	{
		return $this->usedTraitDependencies;
	}

	/**
	 * @return ValueDependencies|null
	 */
	public function getValueDependencies(): ?array
	{
		return $this->valueDependencies;
	}

	/**
	 * @return array<string, array<string>>|null
	 */
	public function getPackageDependencies(): ?array
	{
		return $this->packageDependencies;
	}

	/**
	 * @return array<string, array<RootExportedNode>>
	 */
	public function getExportedNodes(): array
	{
		return $this->exportedNodes;
	}

	public function hasReachedInternalErrorsCountLimit(): bool
	{
		return $this->reachedInternalErrorsCountLimit;
	}

	public function getPeakMemoryUsageBytes(): int
	{
		return $this->peakMemoryUsageBytes;
	}

	/**
	 * @return list<string>
	 */
	public function getProcessedFiles(): array
	{
		return $this->processedFiles;
	}

}
