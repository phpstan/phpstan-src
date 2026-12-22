<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use function array_sum;
use function count;
use function max;

/**
 * Estimates how long a parallel run is going to take from now on.
 *
 * The share of finished files says little about it: the heaviest files are
 * analysed first, and what the workers are busy with counts only once a whole
 * job is finished. So this compares the time finished jobs took with their
 * estimated cost (see Scheduler), and applies that rate to the cost of the jobs
 * in the queue and to what is left of the running ones. Files that came from
 * the result cache are not in the schedule and do not affect it.
 *
 * All times are in seconds.
 */
final class RemainingTimeEstimator
{

	private const MICROSECONDS_IN_SECOND = 1_000_000;

	/** @var array<string, int> */
	private array $fileCosts;

	private int $queuedCost;

	/** @var array<string, array{float, list<string>, bool}> when the job started, its files, and whether it is the first job of the worker */
	private array $runningJobs = [];

	/** @var array<string, true> */
	private array $startedWorkers = [];

	private float $measuredTime = 0.0;

	private int $measuredCost = 0;

	/** @var list<array{float, int}> the time of a worker's first job without its measured files, and the cost of the files not measured */
	private array $warmUps = [];

	public function __construct(private Schedule $schedule)
	{
		$this->fileCosts = $schedule->getFileCosts();
		$this->queuedCost = 0;
		foreach ($schedule->getJobCosts() as $jobCosts) {
			$this->queuedCost += array_sum($jobCosts);
		}
	}

	/**
	 * @param list<string> $files
	 */
	public function jobStarted(string $worker, array $files, float $now): void
	{
		$this->runningJobs[$worker] = [$now, $files, !isset($this->startedWorkers[$worker])];
		$this->startedWorkers[$worker] = true;
		$this->queuedCost -= $this->getCost($files);
	}

	/**
	 * @param array<string, array{int, int}> $analysisTimes what the worker measured (see AnalyserResult::getAnalysisTimes())
	 */
	public function jobFinished(string $worker, array $analysisTimes, float $now): void
	{
		if (!isset($this->runningJobs[$worker])) {
			return;
		}

		[$startedAt, $files, $isFirst] = $this->runningJobs[$worker];
		unset($this->runningJobs[$worker]);
		$jobTime = $now - $startedAt;

		if (!$isFirst) {
			$this->measuredTime += $jobTime;
			$this->measuredCost += $this->getCost($files);
			return;
		}

		// the first job also warms the worker up, which happens in the file the
		// worker reports no time for
		$filesTime = 0;
		foreach ($analysisTimes as [$time]) {
			$filesTime += $time;
		}
		$filesTime /= self::MICROSECONDS_IN_SECOND;
		$jobCost = $this->getCost($files);
		$unmeasuredCost = 0;
		foreach ($files as $file) {
			if (isset($analysisTimes[$file])) {
				continue;
			}

			$unmeasuredCost += $this->fileCosts[$file] ?? 0;
		}

		$this->measuredTime += $filesTime;
		$this->measuredCost += $jobCost - $unmeasuredCost;
		$this->warmUps[] = [$jobTime - $filesTime, $unmeasuredCost];
	}

	/**
	 * @return float|null null until there is something to base the estimate on:
	 *                    times recorded on an earlier run, or a finished job
	 */
	public function getRemainingTime(float $now): ?float
	{
		if ($this->measuredCost > 0) {
			$timePerCost = $this->measuredTime / $this->measuredCost;
		} elseif ($this->schedule->areCostsMeasured()) {
			$timePerCost = 1 / self::MICROSECONDS_IN_SECOND;
		} else {
			return null;
		}

		$warmUpTime = 0.0;
		foreach ($this->warmUps as [$time, $cost]) {
			$warmUpTime += max(0.0, $time - $cost * $timePerCost) / count($this->warmUps);
		}

		$numberOfProcesses = max(1, $this->schedule->getNumberOfProcesses());
		$remainingTime = $this->queuedCost * $timePerCost
			+ max(0, $numberOfProcesses - count($this->startedWorkers)) * $warmUpTime;
		$longestJobTime = 0.0;
		foreach ($this->runningJobs as [$startedAt, $files, $isFirst]) {
			$jobTime = max(0.0, $this->getCost($files) * $timePerCost + ($isFirst ? $warmUpTime : 0.0) - ($now - $startedAt));
			$remainingTime += $jobTime;
			$longestJobTime = max($longestJobTime, $jobTime);
		}

		// other workers cannot take over a job that is already running
		return max($remainingTime / $numberOfProcesses, $longestJobTime);
	}

	/**
	 * @param list<string> $files
	 */
	private function getCost(array $files): int
	{
		$cost = 0;
		foreach ($files as $file) {
			$cost += $this->fileCosts[$file] ?? 0;
		}

		return $cost;
	}

}
