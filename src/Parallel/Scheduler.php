<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPStan\Command\Output;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Diagnose\DiagnoseExtension;
use function array_chunk;
use function array_map;
use function array_values;
use function ceil;
use function count;
use function floor;
use function max;
use function min;
use function sprintf;
use function usort;

#[AutowiredService]
final class Scheduler implements DiagnoseExtension
{

	public const AUTO = 'auto';

	/**
	 * Where auto scaling stops, because the returns diminish: on a 16c/32t
	 * workstation going from 8 to 16 workers cut wall time by a third for 20 %
	 * more CPU time, 16 to 32 bought 6 % for 73 % more, and memory grows with
	 * every worker (https://github.com/phpstan/phpstan-src/pull/6256).
	 */
	private const AUTO_PROCESSES_LIMIT = 20;

	/**
	 * A job may take at most 1/(processes × this) of the estimated cost still left.
	 * Making jobs start large and shrink as the run nears its end.
	 */
	private const JOB_SHARES_PER_PROCESS_LIMIT = 4;

	/**
	 * The smallest job costs at least 1/this of an evenly sized job. To prevent a
	 * stream of tiny jobs that each pay a round trip.
	 */
	private const SMALLEST_JOB_SHARE_LIMIT = 4;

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
	 */
	public function scheduleWork(
		int $cpuCores,
		array $files,
		callable $fileSizeCallback,
	): Schedule
	{
		// the pool is sized by how many jobs of jobSize files the files make,
		// independently of how createJobs() then cuts them
		$evenJobsCount = (int) ceil(count($files) / $this->jobSize);
		$numberOfProcesses = min(
			max((int) floor($evenJobsCount / $this->minimumNumberOfJobsPerProcess), 1),
			$cpuCores,
		);

		[$maximumNumberOfProcesses, $decision] = $this->resolveMaximumNumberOfProcesses($cpuCores);
		$usedNumberOfProcesses = min($numberOfProcesses, $maximumNumberOfProcesses);

		$jobs = $this->createJobs($files, $fileSizeCallback, $usedNumberOfProcesses, $evenJobsCount);
		$this->storedData = [$cpuCores, count($files), count($jobs), $usedNumberOfProcesses, $decision];

		return new Schedule($usedNumberOfProcesses, $jobs);
	}

	/**
	 * Cuts the files into jobs in the order the workers take them: heaviest files
	 * first, each job capped by a share of the cost still left (guided
	 * self-scheduling). File size stands in for analysis cost. Equal-sized jobs
	 * would leave the run waiting on whichever worker took the last heavy one.
	 *
	 * @param array<string> $files
	 * @param callable(string): int $fileSizeCallback
	 * @return list<list<string>>
	 */
	private function createJobs(array $files, callable $fileSizeCallback, int $numberOfProcesses, int $evenJobsCount): array
	{
		if ($numberOfProcesses <= 1) {
			// a single worker takes every job anyway, so their order and cut
			// cannot shorten the run - keep the files in their input order
			return array_chunk(array_values($files), $this->jobSize);
		}

		$entries = [];
		$totalCost = 0;
		foreach (array_values($files) as $i => $file) {
			// an unreadable or empty file still costs a little, and with every cost
			// zero the jobs could not be told apart
			$cost = max(1, $fileSizeCallback($file));
			$entries[] = [$i, $file, $cost];
			$totalCost += $cost;
		}
		usort($entries, static fn (array $a, array $b): int => $b[2] <=> $a[2]);

		$smallestJobCost = $evenJobsCount > 0 ? $totalCost / $evenJobsCount / self::SMALLEST_JOB_SHARE_LIMIT : 0;
		$remainingCost = $totalCost;
		$count = count($entries);
		$jobs = [];
		$next = 0;
		while ($next < $count) {
			$targetCost = max($remainingCost / ($numberOfProcesses * self::JOB_SHARES_PER_PROCESS_LIMIT), $smallestJobCost);
			$job = [];
			$jobCost = 0;
			do {
				$job[] = $entries[$next];
				$jobCost += $entries[$next][2];
				$next++;
			} while (
				$next < $count
				&& count($job) < $this->jobSize
				&& $jobCost + $entries[$next][2] <= $targetCost
			);
			$remainingCost -= $jobCost;

			// only the job composition should change, not the order in which files
			// of a job get analysed - analysis results can be sensitive to it
			usort($job, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
			$jobs[] = array_map(static fn (array $entry): string => $entry[1], $job);
		}

		return $jobs;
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
