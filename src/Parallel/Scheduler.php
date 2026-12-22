<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPStan\Command\Output;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Diagnose\DiagnoseExtension;
use function array_chunk;
use function array_fill;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function ceil;
use function count;
use function floor;
use function max;
use function min;
use function round;
use function sort;
use function sprintf;
use function strcmp;
use function usort;

#[AutowiredService]
final class Scheduler implements DiagnoseExtension
{

	public const AUTO = 'auto';

	/**
	 * Where auto scaling stops, because more workers stop buying wall time: on
	 * PHPStan's self-analysis, a 16c/32t Ryzen and a 30c/60t Xeon were both
	 * fastest at 28 workers, and every worker beyond it only added CPU time and
	 * ~70 MB of memory.
	 */
	private const AUTO_PROCESSES_LIMIT = 28;

	/**
	 * A job may take at most 1/this of the estimated cost still left in its queue,
	 * so jobs start large and shrink as the run nears its end.
	 */
	private const JOB_SHARES_PER_QUEUE_LIMIT = 4;

	/**
	 * The smallest job costs at least 1/this of an evenly sized job. To prevent a
	 * stream of tiny jobs that each pay a round trip.
	 */
	private const SMALLEST_JOB_SHARE_LIMIT = 4;

	/**
	 * The heaviest files, up to this percentage of the total estimated cost, are
	 * dealt across the workers before the rest is cut into runs of neighbouring
	 * files. A run of the engine's heaviest files would otherwise give one
	 * worker most of the classes they use, and that worker the highest memory peak.
	 */
	private const DEALT_COST_PERCENT_LIMIT = 25;

	/** @var array{int, int, int, int, string}|null */
	private ?array $storedData = null;

	/**
	 * @param positive-int $jobSize
	 * @param positive-int|self::AUTO $maximumNumberOfProcesses
	 * @param positive-int $minimumNumberOfJobsPerProcess
	 */
	public function __construct(
		#[AutowiredParameter(ref: '%parallel.jobSize%')]
		private int $jobSize,
		#[AutowiredParameter(ref: '%parallel.maximumNumberOfProcesses%')]
		private int|string $maximumNumberOfProcesses,
		#[AutowiredParameter(ref: '%parallel.minimumNumberOfJobsPerProcess%')]
		private int $minimumNumberOfJobsPerProcess,
	)
	{
	}

	/**
	 * @param array<string> $files
	 * @param callable(string): int $fileSizeCallback
	 * @param array<string, array{int, int, int}> $analysisTimes how many microseconds each file took to analyse on an earlier run, its size in bytes back then, and the size of the traits analysed with it (see AnalysisTimesStorage)
	 */
	public function scheduleWork(
		int $cpuCores,
		array $files,
		callable $fileSizeCallback,
		array $analysisTimes = [],
	): Schedule
	{
		$files = array_values($files);

		// the pool is sized by how many jobs of jobSize files the files make,
		// independently of how createQueues() then cuts them
		$evenJobsCount = (int) ceil(count($files) / $this->jobSize);
		$numberOfProcesses = min(
			max((int) floor($evenJobsCount / $this->minimumNumberOfJobsPerProcess), 1),
			$cpuCores,
		);

		[$maximumNumberOfProcesses, $decision] = $this->resolveMaximumNumberOfProcesses($cpuCores);
		$usedNumberOfProcesses = min($numberOfProcesses, $maximumNumberOfProcesses);

		[$costs, $costsMeasured] = $this->estimateCosts($files, $fileSizeCallback, $analysisTimes);
		$fileCosts = [];
		foreach ($files as $i => $file) {
			$fileCosts[$file] = $costs[$i];
		}
		[$queues, $jobCosts] = $this->createQueues($files, $costs, $usedNumberOfProcesses, $evenJobsCount);
		$jobsCount = 0;
		foreach ($queues as $queue) {
			$jobsCount += count($queue);
		}
		$this->storedData = [$cpuCores, count($files), $jobsCount, $usedNumberOfProcesses, $decision];

		return new Schedule($usedNumberOfProcesses, $queues, $jobCosts, $fileCosts, $costsMeasured);
	}

	/**
	 * The estimated analysis time of every file, in microseconds. A file measured
	 * on an earlier run costs what it took then, scaled by how much it grew or
	 * shrank since. Any other file costs its size at the rate the measured files
	 * were analysed at: a size is not comparable to a time as it is. With nothing
	 * measured, every cost is just the size, which keeps them comparable among
	 * themselves.
	 *
	 * The bodies of the traits a class uses are analysed with the class, so its
	 * measured time includes them, and so do the sizes the rate and the scaling
	 * count. Only a file not measured yet is its own size alone, because which
	 * traits it uses is known once it is analysed.
	 *
	 * @param list<string> $files
	 * @param callable(string): int $fileSizeCallback
	 * @param array<string, array{int, int, int}> $analysisTimes
	 * @return array{list<int>, bool} the costs, and whether they are microseconds
	 */
	private function estimateCosts(array $files, callable $fileSizeCallback, array $analysisTimes): array
	{
		$sizes = [];
		$measuredTime = 0;
		$measuredSize = 0;
		foreach ($files as $i => $file) {
			// an unreadable or empty file still costs a little, and with every cost
			// zero the jobs could not be told apart
			$sizes[$i] = max(1, $fileSizeCallback($file));
			if (!isset($analysisTimes[$file])) {
				continue;
			}

			[$time, $size, $traitsSize] = $analysisTimes[$file];
			$measuredTime += $time;
			$measuredSize += $size + $traitsSize;
		}

		$costsMeasured = $measuredTime > 0 && $measuredSize > 0;
		$microsecondsPerByte = $costsMeasured ? $measuredTime / $measuredSize : 1;
		$costs = [];
		foreach ($files as $i => $file) {
			if (isset($analysisTimes[$file])) {
				[$time, $size, $traitsSize] = $analysisTimes[$file];
				$costs[] = max(1, (int) round($time * ($sizes[$i] + $traitsSize) / max(1, $size + $traitsSize)));
				continue;
			}

			$costs[] = max(1, (int) round($sizes[$i] * $microsecondsPerByte));
		}

		return [$costs, $costsMeasured];
	}

	/**
	 * One queue of jobs per worker (see JobQueue). The heaviest files are dealt
	 * first, each to the worker with the least cost so far. The other files, in
	 * path order, are cut into one contiguous run per worker that tops it up to
	 * an equal share of the total: files next to each other mostly use the same
	 * classes, so each worker reflects and caches fewer of them. Each queue is cut
	 * into jobs heaviest files first, every job
	 * capped by a share of the cost still left in its queue (guided
	 * self-scheduling), so a worker never waits on a heavy file it took last, and
	 * the jobs other workers take over from a busier queue at the end are small.
	 *
	 * @param list<string> $files
	 * @param list<int> $costs
	 * @return array{list<list<list<string>>>, list<list<int>>}
	 */
	private function createQueues(array $files, array $costs, int $numberOfProcesses, int $evenJobsCount): array
	{
		if ($numberOfProcesses <= 1) {
			// a single worker takes every job anyway, so their order and cut
			// cannot shorten the run - keep the files in their input order
			return [
				[array_chunk($files, $this->jobSize)],
				[array_map(static fn (array $chunk): int => array_sum($chunk), array_chunk($costs, $this->jobSize))],
			];
		}

		$order = array_keys($files);
		usort($order, static fn (int $a, int $b): int => strcmp($files[$a], $files[$b]) ?: $a <=> $b);

		$totalCost = array_sum($costs);
		$runs = array_fill(0, $numberOfProcesses, []);
		$runCosts = array_fill(0, $numberOfProcesses, 0);

		$byCost = $order;
		usort($byCost, static fn (int $a, int $b): int => $costs[$b] <=> $costs[$a] ?: $a <=> $b);
		$dealtCost = 0;
		$dealt = [];
		foreach ($byCost as $i) {
			if ($dealtCost * 100 >= $totalCost * self::DEALT_COST_PERCENT_LIMIT) {
				break;
			}

			$run = 0;
			foreach ($runCosts as $candidate => $runCost) {
				if ($runCost >= $runCosts[$run]) {
					continue;
				}

				$run = $candidate;
			}
			$runs[$run][] = $i;
			$runCosts[$run] += $costs[$i];
			$dealtCost += $costs[$i];
			$dealt[$i] = true;
		}

		// where each run of neighbouring files ends, so that every queue costs
		// about the same with the files dealt to it
		$runEnds = [];
		$end = 0;
		foreach ($runCosts as $run => $runCost) {
			$end += max(0, $totalCost / $numberOfProcesses - $runCost);
			$runEnds[$run] = $end;
		}

		$run = 0;
		$costBefore = 0;
		foreach ($order as $i) {
			if (isset($dealt[$i])) {
				continue;
			}

			// the run where the middle of the file falls
			while ($run < $numberOfProcesses - 1 && $costBefore + $costs[$i] / 2 > $runEnds[$run]) {
				$run++;
			}
			$runs[$run][] = $i;
			$costBefore += $costs[$i];
		}

		$smallestJobCost = $totalCost / $evenJobsCount / self::SMALLEST_JOB_SHARE_LIMIT;
		$queues = [];
		$jobCosts = [];
		foreach ($runs as $run) {
			usort($run, static fn (int $a, int $b): int => $costs[$b] <=> $costs[$a] ?: $a <=> $b);
			[$queues[], $jobCosts[]] = $this->cutJobs($files, $costs, $run, $smallestJobCost);
		}

		return [$queues, $jobCosts];
	}

	/**
	 * @param list<string> $files
	 * @param list<int> $costs
	 * @param list<int> $run indexes into $files, heaviest first
	 * @return array{list<list<string>>, list<int>}
	 */
	private function cutJobs(array $files, array $costs, array $run, float $smallestJobCost): array
	{
		$remainingCost = 0;
		foreach ($run as $i) {
			$remainingCost += $costs[$i];
		}

		$count = count($run);
		$jobs = [];
		$jobCosts = [];
		$next = 0;
		while ($next < $count) {
			$targetCost = max($remainingCost / self::JOB_SHARES_PER_QUEUE_LIMIT, $smallestJobCost);
			$job = [];
			$jobCost = 0;
			do {
				$job[] = $run[$next];
				$jobCost += $costs[$run[$next]];
				$next++;
			} while (
				$next < $count
				&& count($job) < $this->jobSize
				&& $jobCost + $costs[$run[$next]] <= $targetCost
			);
			$remainingCost -= $jobCost;

			// only the job composition should change, not the order in which files
			// of a job get analysed - analysis results can be sensitive to it
			sort($job);
			$jobs[] = array_map(static fn (int $i): string => $files[$i], $job);
			$jobCosts[] = $jobCost;
		}

		return [$jobs, $jobCosts];
	}

	/**
	 * How many workers may run at once, and a human-readable account of why - which
	 * `diagnose` prints, because a user who thinks the number is wrong needs to see
	 * which input produced it.
	 *
	 * @return array{positive-int, string}
	 */
	private function resolveMaximumNumberOfProcesses(int $cpuCores): array
	{
		if ($this->maximumNumberOfProcesses !== self::AUTO) {
			return [$this->maximumNumberOfProcesses, 'configured'];
		}

		if ($cpuCores > self::AUTO_PROCESSES_LIMIT) {
			return [
				self::AUTO_PROCESSES_LIMIT,
				sprintf('auto, capped at %d processes (%d usable CPU cores)', self::AUTO_PROCESSES_LIMIT, $cpuCores),
			];
		}

		return [
			max(1, $cpuCores),
			sprintf('auto, limited by %d usable CPU cores', $cpuCores),
		];
	}

	public function print(Output $output): void
	{
		if ($this->storedData === null) {
			return;
		}

		[$cpuCores, $filesCount, $jobsCount, $usedNumberOfProcesses, $decision] = $this->storedData;

		$output->writeLineFormatted('<info>Parallel processing scheduler:</info>');
		$output->writeLineFormatted(sprintf('# of usable CPU cores:     %d', $cpuCores));
		$output->writeLineFormatted(sprintf('# of analysed files:       %d', $filesCount));
		$output->writeLineFormatted(sprintf('# of jobs:                 %d', $jobsCount));
		$output->writeLineFormatted(sprintf('# of spawned processes:    %d', $usedNumberOfProcesses));
		$output->writeLineFormatted(sprintf('Process limit:             %s', $decision));
		$output->writeLineFormatted('');
	}

}
