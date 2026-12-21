<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use function array_merge;

final class Schedule
{

	/**
	 * @param list<list<list<string>>> $queues one queue of jobs per worker (see JobQueue)
	 * @param list<list<int>> $jobCosts the estimated cost of every job, in the shape of $queues
	 */
	public function __construct(
		private int $numberOfProcesses,
		private array $queues,
		private array $jobCosts,
	)
	{
	}

	public function getNumberOfProcesses(): int
	{
		return $this->numberOfProcesses;
	}

	/**
	 * Every job, queue after queue.
	 *
	 * @return list<list<string>>
	 */
	public function getJobs(): array
	{
		return array_merge([], ...$this->queues);
	}

	/**
	 * @return list<list<list<string>>>
	 */
	public function getQueues(): array
	{
		return $this->queues;
	}

	/**
	 * @return list<list<int>>
	 */
	public function getJobCosts(): array
	{
		return $this->jobCosts;
	}

}
