<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use function count;

/**
 * Hands out the jobs of a parallel run. Every worker has a queue of its own and
 * takes its jobs in order; once that is empty, it takes the next job of the
 * queue with the most estimated cost left, so no worker idles while another
 * still has a backlog.
 */
final class JobQueue
{

	/** @var list<list<list<string>>> */
	private array $queues;

	/** @var list<list<int>> */
	private array $jobCosts;

	/** @var array<int, int> the next job of each queue */
	private array $positions = [];

	/** @var array<int, int> */
	private array $remainingCosts = [];

	private int $count = 0;

	public function __construct(Schedule $schedule)
	{
		$this->queues = $schedule->getQueues();
		$this->jobCosts = $schedule->getJobCosts();
		foreach ($this->jobCosts as $queue => $costs) {
			$remainingCost = 0;
			foreach ($costs as $cost) {
				$remainingCost += $cost;
			}
			$this->positions[$queue] = 0;
			$this->remainingCosts[$queue] = $remainingCost;
			$this->count += count($costs);
		}
	}

	public function isEmpty(): bool
	{
		return $this->count === 0;
	}

	/**
	 * @return list<string>|null null when no job is left
	 */
	public function take(int $queue): ?array
	{
		if (!isset($this->queues[$queue]) || $this->positions[$queue] >= count($this->queues[$queue])) {
			$queue = null;
			foreach ($this->remainingCosts as $candidate => $remainingCost) {
				if ($this->positions[$candidate] >= count($this->queues[$candidate])) {
					continue;
				}
				if ($queue !== null && $remainingCost <= $this->remainingCosts[$queue]) {
					continue;
				}

				$queue = $candidate;
			}
			if ($queue === null) {
				return null;
			}
		}

		$position = $this->positions[$queue];
		$this->positions[$queue] = $position + 1;
		$this->remainingCosts[$queue] -= $this->jobCosts[$queue][$position];
		$this->count--;

		return $this->queues[$queue][$position];
	}

}
