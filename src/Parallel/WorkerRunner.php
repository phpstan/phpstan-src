<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use Clue\React\NDJson\Decoder;
use Clue\React\NDJson\Encoder;
use Exception;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\InfiniteRecursionReport;
use PHPStan\Analyser\InternalError;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\Command\BootstrapFilesRunner;
use PHPStan\Command\ErrorsConsoleStyle;
use PHPStan\Command\InceptionNotSuccessfulException;
use PHPStan\Command\Symfony\SymfonyOutput;
use PHPStan\Command\Symfony\SymfonyStyle;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Rules\Registry as RuleRegistry;
use PHPStan\Turbo\TurboExtensionEnabler;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\TcpConnector;
use React\Stream\ReadableStreamInterface;
use React\Stream\WritableStreamInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use function array_fill_keys;
use function array_filter;
use function array_merge;
use function array_unshift;
use function array_values;
use function defined;
use function feof;
use function filesize;
use function fread;
use function function_exists;
use function hrtime;
use function intdiv;
use function memory_get_peak_usage;
use function opcache_get_status;
use function sprintf;
use const STDIN;

/**
 * The parallel worker logic that runs *after* the application boot.
 *
 * Extracted from WorkerCommand so it can be reused without re-booting: a
 * pcntl_fork()-ed child (see ForkedProcess) inherits the already-booted DI
 * container and calls run() directly, while WorkerCommand still calls it after
 * the expensive CommandHelper::begin() boot of a freshly spawned process.
 *
 * It connects back to ParallelAnalyser's TCP server, performs the NDJSON
 * handshake and analyses the files it is handed.
 */
#[AutowiredService]
final class WorkerRunner
{

	public function __construct(
		private BootstrapFilesRunner $bootstrapFilesRunner,
		private FileAnalyser $fileAnalyser,
		private RuleRegistry $ruleRegistry,
		private CollectorRegistry $collectorRegistry,
		private NodeScopeResolver $nodeScopeResolver,
		#[AutowiredParameter(ref: '%parallel.buffer%')]
		private int $decoderBufferSize,
	)
	{
	}

	/**
	 * Whether this process compiles into an opcode cache. Off in a forked
	 * worker by design (see ForkedProcess), which is why ParallelAnalyser
	 * reports spawned workers only.
	 */
	private function isOpcacheEnabled(): bool
	{
		if (!function_exists('opcache_get_status')) {
			return false;
		}

		$status = opcache_get_status(false);
		if ($status === false) {
			return false;
		}

		return ($status['opcache_enabled'] ?? false) === true;
	}

	/**
	 * @param string[] $analysedFiles the full analysed-files list (raw, before tmp-file substitution)
	 * @return int exit code (0 on success, 1 if a worker-communication error occurred)
	 * @throws InceptionNotSuccessfulException
	 */
	public function run(
		OutputInterface $output,
		array $analysedFiles,
		int $port,
		string $identifier,
		?string $tmpFile,
		?string $insteadOfFile,
		bool $stopOnStdInEnd = false,
	): int
	{
		// every worker - spawned or forked - runs the bootstrapFiles itself,
		// so resources they open (database connections!) are per-worker. The
		// one exception is a worker forked from a parent that already ran
		// them (the fixer flow runs them eagerly): it inherits that execution
		// and the once-per-process latch skips
		$this->bootstrapFilesRunner->run(
			new SymfonyOutput($output, new SymfonyStyle(new ErrorsConsoleStyle(new StringInput(''), $output))),
			false,
		);

		$analysedFiles = $this->switchTmpFile($analysedFiles, $insteadOfFile, $tmpFile);
		$this->nodeScopeResolver->setAnalysedFiles($analysedFiles);
		$analysedFiles = array_fill_keys($analysedFiles, true);

		// Always a fresh event loop: in a forked child the parent's inherited
		// loop must never be touched.
		$loop = new StreamSelectLoop();
		$errorCount = 0;

		$tcpConnector = new TcpConnector($loop);
		$tcpConnector->connect(sprintf('127.0.0.1:%d', $port))->then(function (ConnectionInterface $connection) use ($identifier, $output, $analysedFiles, $tmpFile, $insteadOfFile, $stopOnStdInEnd, $loop, &$errorCount): void {
			if ($stopOnStdInEnd) {
				$this->stopWithMainProcess($connection, $loop);
			}

			// phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly
			$jsonInvalidUtf8Ignore = defined('JSON_INVALID_UTF8_IGNORE') ? JSON_INVALID_UTF8_IGNORE : 0;
			// phpcs:enable
			$out = new Encoder($connection, $jsonInvalidUtf8Ignore);
			$in = new Decoder($connection, true, options: $jsonInvalidUtf8Ignore, maxlength: $this->decoderBufferSize);
			$out->write([
				'action' => 'hello',
				'identifier' => $identifier,
				// what this worker actually runs with, for the -vvv report of
				// a spawning ParallelAnalyser: its command line asks for these
				// (see ProcessHelper), this is whether they took effect
				'turbo' => TurboExtensionEnabler::isActive(),
				'opcache' => $this->isOpcacheEnabled(),
				'trustedTypes' => TurboExtensionEnabler::isTrustingOwnTypes(),
			]);
			$this->runWorker($out, $in, $output, $analysedFiles, $tmpFile, $insteadOfFile, $errorCount);
		});

		$loop->run();

		return $errorCount > 0 ? 1 : 0;
	}

	/**
	 * A spawned worker inherits the listening socket of the main process. When
	 * the main process is gone before it accepts the connection, the worker is
	 * connected to the socket it keeps open itself, and waits for a job that
	 * never comes. Only the end of its STDIN tells that nobody is there.
	 * Forked workers close the inherited socket (see ForkedProcess).
	 *
	 * @throws Exception
	 */
	private function stopWithMainProcess(ConnectionInterface $connection, LoopInterface $loop): void
	{
		$connection->on('close', static function () use ($loop): void {
			$loop->stop();
		});
		$loop->addReadStream(STDIN, static function ($stdIn) use ($loop): void {
			fread($stdIn, 1);
			if (!feof($stdIn)) {
				return;
			}

			$loop->stop();
		});
	}

	/**
	 * @param array<string, true> $analysedFiles
	 */
	private function runWorker(
		WritableStreamInterface $out,
		ReadableStreamInterface $in,
		OutputInterface $output,
		array $analysedFiles,
		?string $tmpFile,
		?string $insteadOfFile,
		int &$errorCount,
	): void
	{
		$handleError = static function (Throwable $error) use ($out, $output, &$errorCount): void {
			$errorCount++;
			$output->writeln(sprintf('Error: %s', $error->getMessage()));
			$out->write([
				'action' => 'result',
				'result' => [
					'errors' => [],
					'internalErrors' => [
						new InternalError(
							$error->getMessage(),
							'communicating with main process in parallel worker',
							InternalError::prepareTrace($error),
							$error->getTraceAsString(),
							shouldReportBug: true,
						),
					],
					'filteredPhpErrors' => [],
					'allPhpErrors' => [],
					'locallyIgnoredErrors' => [],
					'linesToIgnore' => [],
					'unmatchedLineIgnores' => [],
					'collectedData' => [],
					'memoryUsage' => memory_get_peak_usage(true),
					'dependencies' => [],
					'packageDependencies' => [],
					'exportedNodes' => [],
					'files' => [],
					'internalErrorsCount' => 1,
				],
			]);
			$out->end();
		};
		$out->on('error', $handleError);
		$fileAnalyser = $this->fileAnalyser;
		$ruleRegistry = $this->ruleRegistry;
		$collectorRegistry = $this->collectorRegistry;
		$warmedUp = false;
		$in->on('data', static function (array $json) use ($fileAnalyser, $ruleRegistry, $collectorRegistry, $out, $analysedFiles, $tmpFile, $insteadOfFile, &$warmedUp): void {
			$action = $json['action'];
			if ($action !== 'analyse') {
				return;
			}

			$internalErrorsCount = 0;
			$files = $json['files'];
			$errors = [];
			$internalErrors = [];
			$filteredPhpErrors = [];
			$allPhpErrors = [];
			$locallyIgnoredErrors = [];
			$linesToIgnore = [];
			$unmatchedLineIgnores = [];
			$collectedData = [];
			$dependencies = [];
			$usedTraitDependencies = [];
			$valueDependencies = ['values' => [], 'dependents' => []];
			$packageDependencies = [];
			$exportedNodes = [];
			$processedFiles = [];
			// microseconds, and the bytes of the traits analysed with the file - what
			// the Scheduler estimates the next run's jobs with
			$analysisTimes = [];
			foreach ($files as $file) {
				$analysedFile = $file;
				$fileProcessedFiles = [];
				$startTime = hrtime(true);
				try {
					// as switchTmpFile(): the file is replaced by the temporary one, or left out without one
					if ($insteadOfFile !== null && $file === $insteadOfFile) {
						if ($tmpFile === null) {
							continue;
						}
						$file = $tmpFile;
					}
					$fileAnalyserResult = $fileAnalyser->analyseFile($file, $analysedFiles, $ruleRegistry, $collectorRegistry, null);
					$fileErrors = $fileAnalyserResult->getErrors();
					$filteredPhpErrors = array_merge($filteredPhpErrors, $fileAnalyserResult->getFilteredPhpErrors());
					$allPhpErrors = array_merge($allPhpErrors, $fileAnalyserResult->getAllPhpErrors());
					$linesToIgnore[$file] = $fileAnalyserResult->getLinesToIgnore();
					$unmatchedLineIgnores[$file] = $fileAnalyserResult->getUnmatchedLineIgnores();
					$dependencies[$file] = $fileAnalyserResult->getDependencies();
					$usedTraitDependencies[$file] = $fileAnalyserResult->getUsedTraitDependencies();
					$valueDependencies = ValueDependencyCollector::merge($valueDependencies, $fileAnalyserResult->getValueDependencies());
					$packageDependencies[$file] = $fileAnalyserResult->getPackageDependencies();
					$exportedNodes[$file] = $fileAnalyserResult->getExportedNodes();
					$fileProcessedFiles = $fileAnalyserResult->getProcessedFiles();
					$processedFiles = array_merge($processedFiles, $fileProcessedFiles);
					foreach ($fileErrors as $fileError) {
						$errors[] = $fileError;
					}
					foreach ($fileAnalyserResult->getLocallyIgnoredErrors() as $locallyIgnoredError) {
						$locallyIgnoredErrors[] = $locallyIgnoredError;
					}
					foreach ($fileAnalyserResult->getCollectedData() as $collectedFile => $dataPerCollector) {
						foreach ($dataPerCollector as $collectorType => $collectorData) {
							foreach ($collectorData as $data) {
								$collectedData[$collectedFile][$collectorType][] = $data;
							}
						}
					}
				} catch (Throwable $t) {
					$internalErrorsCount++;
					$recursion = InfiniteRecursionReport::fromThrowable($t);
					$internalErrors[] = $recursion !== null
						? new InternalError(
							$recursion->getMessage(),
							sprintf('analysing file %s', $file),
							$recursion->getTrace(),
							$recursion->getTraceAsString(),
							shouldReportBug: $recursion->shouldReportBug(),
						)
						: new InternalError(
							$t->getMessage(),
							sprintf('analysing file %s', $file),
							InternalError::prepareTrace($t),
							$t->getTraceAsString(),
							shouldReportBug: true,
						);
				}
				$analysisTime = intdiv(hrtime(true) - $startTime, 1000);

				// the first file a worker analyses also pays for warming it up -
				// loading the container, reflecting the classes everything uses -
				// which takes seconds in a large project and is no cost of that
				// file, so its time is not recorded and it keeps an earlier one
				if (!$warmedUp) {
					$warmedUp = true;
					continue;
				}

				// every class using a trait analyses its body again, so a trait
				// counts once for each time it was processed
				$traitsSize = 0;
				foreach ($fileProcessedFiles as $processedFile) {
					if ($processedFile === $file) {
						continue;
					}

					$traitsSize += (int) @filesize($processedFile);
				}
				$analysisTimes[$analysedFile] = [$analysisTime, $traitsSize];
			}

			$out->write([
				'action' => 'result',
				'result' => [
					'errors' => $errors,
					'internalErrors' => $internalErrors,
					'filteredPhpErrors' => $filteredPhpErrors,
					'allPhpErrors' => $allPhpErrors,
					'locallyIgnoredErrors' => $locallyIgnoredErrors,
					'linesToIgnore' => $linesToIgnore,
					'unmatchedLineIgnores' => $unmatchedLineIgnores,
					'collectedData' => $collectedData,
					'memoryUsage' => memory_get_peak_usage(true),
					'dependencies' => $dependencies,
					'usedTraitDependencies' => $usedTraitDependencies,
					'valueDependencies' => $valueDependencies,
					'packageDependencies' => $packageDependencies,
					'exportedNodes' => $exportedNodes,
					'files' => $files,
					'processedFiles' => $processedFiles,
					'internalErrorsCount' => $internalErrorsCount,
					'analysisTimes' => $analysisTimes,
				]]);
		});
		$in->on('error', $handleError);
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
