<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Closure;
use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\AnalyserResult;
use PHPStan\Analyser\ResultCache\LazyCollectedData;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Parallel\AnalysisTimesStorage;
use PHPStan\Parallel\ParallelAnalyser;
use PHPStan\Parallel\Scheduler;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\ShouldNotHappenException;
use React\EventLoop\StreamSelectLoop;
use Symfony\Component\Console\Input\InputInterface;
use function array_filter;
use function array_unshift;
use function array_values;
use function count;
use function filesize;
use function function_exists;
use function is_file;

#[AutowiredService]
final class AnalyserRunner
{

	public function __construct(
		private Scheduler $scheduler,
		private Analyser $analyser,
		private ParallelAnalyser $parallelAnalyser,
		private CpuCoreCounter $cpuCoreCounter,
		private BootstrapFilesRunner $bootstrapFilesRunner,
		private AnalysisTimesStorage $analysisTimesStorage,
	)
	{
	}

	/**
	 * @param string[] $files
	 * @param string[] $allAnalysedFiles
	 * @param Closure(string $file): void|null $preFileCallback
	 * @param Closure(int, list<string>=, float|null=): void|null $postFileCallback
	 * @throws InceptionNotSuccessfulException
	 */
	public function runAnalyser(
		array $files,
		array $allAnalysedFiles,
		?Closure $preFileCallback,
		?Closure $postFileCallback,
		bool $debug,
		bool $allowParallel,
		?string $projectConfigFile,
		?string $tmpFile,
		?string $insteadOfFile,
		InputInterface $input,
		Output $errorOutput,
	): AnalyserResult
	{
		$filesCount = count($files);
		if ($filesCount === 0) {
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

		if (!$debug && $allowParallel && function_exists('proc_open')) {
			$analysisTimes = $this->analysisTimesStorage->load();
			$schedule = $this->scheduler->scheduleWork($this->cpuCoreCounter->getNumberOfCpuCores(), $files, static fn (string $file): int => (int) @filesize($file), $analysisTimes);

			$mainScript = null;
			if (isset($_SERVER['argv'][0]) && is_file($_SERVER['argv'][0])) {
				$mainScript = $_SERVER['argv'][0];
			}

			if ($mainScript !== null && $schedule->getNumberOfProcesses() > 0) {
				$loop = new StreamSelectLoop();
				$result = null;
				$promise = $this->parallelAnalyser->analyse($loop, $schedule, $allAnalysedFiles, $mainScript, $postFileCallback, $projectConfigFile, $tmpFile, $insteadOfFile, $input, null, $errorOutput);
				$promise->then(static function (AnalyserResult $tmp) use (&$result): void {
					$result = $tmp;
				});
				$loop->run();
				if ($result === null) {
					throw new ShouldNotHappenException();
				}
				// editor mode analyses a temporary copy of a file, so what it
				// measured is not the time of the file itself
				if ($insteadOfFile === null) {
					$this->analysisTimesStorage->save($analysisTimes, $result->getAnalysisTimes(), $allAnalysedFiles);
				}
				// the parallel analysis is over and no more workers fork - the
				// main thread runs the deferred bootstrapFiles now, before the
				// phases that may reflect analysed code (stub validation,
				// collector rules)
				$this->bootstrapFilesRunner->run($errorOutput, $debug);

				return $result;
			}
		}

		// every path below analyses in-process - including the fall-throughs
		// from the parallel branch above (no main script, zero-process
		// schedule) - so the main thread runs the deferred bootstrapFiles
		// first
		$this->bootstrapFilesRunner->run($errorOutput, $debug);

		return $this->analyser->analyse(
			$this->switchTmpFile($files, $insteadOfFile, $tmpFile),
			$preFileCallback,
			$postFileCallback,
			$debug,
			$this->switchTmpFile($allAnalysedFiles, $insteadOfFile, $tmpFile),
		);
	}

	/**
	 * @param string[] $analysedFiles
	 * @return string[]
	 */
	private function switchTmpFile(
		array $analysedFiles,
		?string $insteadOfFile,
		?string $tmpFile,
	): array
	{
		if ($insteadOfFile === null) {
			return $analysedFiles;
		}
		$analysedFiles = array_values(array_filter($analysedFiles, static fn (string $file): bool => $file !== $insteadOfFile));

		if ($tmpFile !== null) {
			array_unshift($analysedFiles, $tmpFile);
		}

		return $analysedFiles;
	}

}
