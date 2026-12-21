<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_keys;
use function array_map;
use function array_merge;
use function array_sum;
use function count;
use function sort;
use function sprintf;

class SchedulerTest extends TestCase
{

	public static function dataSchedule(): array
	{
		$a = [4, 3, 3, 2, 2, 2, 2, 1];
		$b = [4, 3, 2, 2, 2, 2, 2, 1];

		return [
			[
				1,
				16,
				1,
				50,
				115,
				1,
				[[50, 50, 15]],
			],
			[
				16,
				16,
				1,
				30,
				124,
				5,
				[[6, 6, 6, 6, 1], [6, 6, 6, 6, 1], [6, 6, 6, 6], [6, 6, 6, 6, 1], [6, 6, 6, 6, 1]],
			],
			[
				16,
				3,
				1,
				30,
				124,
				3,
				[[10, 7, 6, 6, 6, 6], [10, 8, 6, 6, 6, 6], [10, 7, 6, 6, 6, 6]],
			],
			[
				16,
				16,
				1,
				10,
				298,
				16,
				[$a, $b, $a, $a, $b, $a, $b, $a, $a, $b, $a, $a, $b, $a, $b, $a],
			],
			[
				16,
				16,
				2,
				30,
				124,
				2,
				[[15, 11, 9, 6, 6, 6, 6, 3], [15, 11, 9, 6, 6, 6, 6, 3]],
			],
			[
				16,
				16,
				2,
				20,
				1,
				1,
				[[1]],
			],
		];
	}

	/**
	 * @param positive-int $jobSize
	 * @param positive-int $maximumNumberOfProcesses
	 * @param positive-int $minimumNumberOfJobsPerProcess
	 * @param 0|positive-int $numberOfFiles
	 * @param list<list<int>> $expectedJobSizes per queue
	 */
	#[DataProvider('dataSchedule')]
	public function testSchedule(
		int $cpuCores,
		int $maximumNumberOfProcesses,
		int $minimumNumberOfJobsPerProcess,
		int $jobSize,
		int $numberOfFiles,
		int $expectedNumberOfProcesses,
		array $expectedJobSizes,
	): void
	{
		$files = array_fill(0, $numberOfFiles, 'file.php');
		$scheduler = new Scheduler($jobSize, $maximumNumberOfProcesses, $minimumNumberOfJobsPerProcess);
		$schedule = $scheduler->scheduleWork($cpuCores, $files, static fn (string $file): int => 0);

		$this->assertSame($expectedNumberOfProcesses, $schedule->getNumberOfProcesses());
		$jobSizes = array_map(static fn (array $queue): array => array_map(static fn (array $job): int => count($job), $queue), $schedule->getQueues());
		$this->assertSame($expectedJobSizes, $jobSizes);
	}

	public function testTheHeaviestFilesAreDealtAndTheRestStaysWithItsNeighbours(): void
	{
		// b, c and d are neighbours and heavier than the rest: one run of
		// neighbouring files would give them all to one worker
		$fileSizes = ['a.php' => 100, 'b.php' => 200, 'c.php' => 200, 'd.php' => 200];
		foreach (['e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o'] as $name) {
			$fileSizes[$name . '.php'] = 100;
		}

		$scheduler = new Scheduler(1, 3, 1);
		$schedule = $scheduler->scheduleWork(16, array_keys($fileSizes), static fn (string $file): int => $fileSizes[$file] ?? 0);

		// the heaviest files, a quarter of the total, go one to each worker, and
		// the others top each worker up with a run of neighbouring files
		$this->assertSame(3, $schedule->getNumberOfProcesses());
		$this->assertSame([
			[['b.php'], ['a.php'], ['e.php'], ['f.php'], ['g.php']],
			[['c.php'], ['h.php'], ['i.php'], ['j.php'], ['k.php']],
			[['d.php'], ['l.php'], ['m.php'], ['n.php'], ['o.php']],
		], $schedule->getQueues());
	}

	public function testMeasuredTimesAreScaledAndSizesConvertedToTimes(): void
	{
		$fileSizes = [
			'known.php' => 100,
			'grown.php' => 300,
			'new.php' => 200,
		];
		$analysisTimes = [
			'known.php' => [5000, 100, 0],
			// was 50 bytes and used 50 bytes of traits, which its time includes
			'grown.php' => [1000, 50, 50],
			// not analysed any more - its time must not count
			'gone.php' => [1_000_000, 10, 0],
		];

		$scheduler = new Scheduler(1, 1, 1);
		$schedule = $scheduler->scheduleWork(16, array_keys($fileSizes), static fn (string $file): int => $fileSizes[$file] ?? 0, $analysisTimes);

		// grown.php is 350 bytes with its traits now, 3.5 times what it was; the
		// measured files took 6000 microseconds for 200 bytes with their traits, so
		// a byte of a new file is estimated at 30 microseconds
		$this->assertSame([[5000, 3500, 6000]], $schedule->getJobCosts());
	}

	public function testTheLastJobsAreTheCheapest(): void
	{
		// 200 files in input order, one of them far heavier than the rest:
		// equally sized jobs would leave its job for whichever worker comes last
		$files = [];
		$sizes = [];
		for ($i = 0; $i < 200; $i++) {
			$file = sprintf('file-%03d.php', $i);
			$files[] = $file;
			$sizes[$file] = 1000 + $i * 10;
		}
		$sizes['file-150.php'] = 100_000;

		$scheduler = new Scheduler(20, 4, 1);
		$schedule = $scheduler->scheduleWork(16, $files, static fn (string $file): int => $sizes[$file]);

		$this->assertSame(4, $schedule->getNumberOfProcesses());
		$queues = $schedule->getQueues();
		$this->assertSame(['file-150.php'], $queues[0][0]);

		$evenJobCost = array_sum($sizes) / 10;
		foreach ($queues as $queue) {
			$lastJob = $queue[count($queue) - 1];
			$this->assertLessThan($evenJobCost, array_sum(array_map(static fn (string $file): int => $sizes[$file], $lastJob)));
		}
	}

	public function testOneWorkerKeepsTheInputOrder(): void
	{
		$sizes = ['a.php' => 10, 'b.php' => 5000, 'c.php' => 20, 'd.php' => 3000, 'e.php' => 1];

		$scheduler = new Scheduler(2, 1, 1);
		$schedule = $scheduler->scheduleWork(16, array_keys($sizes), static fn (string $file): int => $sizes[$file] ?? 0);

		$this->assertSame(1, $schedule->getNumberOfProcesses());
		$this->assertSame([['a.php', 'b.php'], ['c.php', 'd.php'], ['e.php']], $schedule->getJobs());
	}

	public function testFilesWithinAJobKeepTheirInputOrder(): void
	{
		// a small file followed by a larger one - the size sort must only
		// influence which job a file lands in, never the analysis order
		// inside the job (analysis results can be sensitive to it)
		$fileSizes = [
			'bootstrap.php' => 327,
			'src/Middleware.php' => 560,
		];

		$scheduler = new Scheduler(20, 16, 1);
		$schedule = $scheduler->scheduleWork(16, array_keys($fileSizes), static fn (string $file): int => $fileSizes[$file] ?? 0);

		$this->assertSame([['bootstrap.php', 'src/Middleware.php']], $schedule->getJobs());
	}

	public function testFilesWithinAJobKeepTheirInputOrderWithSeveralWorkers(): void
	{
		// one heavy file, then every file larger than the one before it: the size
		// sort hands them out last to first, and each job has to put its files
		// back in input order
		$files = [];
		$sizes = [];
		for ($i = 0; $i < 40; $i++) {
			$file = sprintf('file-%02d.php', $i);
			$files[] = $file;
			$sizes[$file] = $i === 0 ? 10_000 : 100 + $i;
		}

		$scheduler = new Scheduler(2, 2, 1);
		$schedule = $scheduler->scheduleWork(16, $files, static fn (string $file): int => $sizes[$file]);
		$jobs = $schedule->getJobs();

		$this->assertSame(2, $schedule->getNumberOfProcesses());
		$this->assertSame(['file-00.php'], $jobs[0]);
		$this->assertSame(['file-38.php', 'file-39.php'], $jobs[1]);
		foreach ($jobs as $job) {
			$sortedJob = $job;
			sort($sortedJob);
			$this->assertSame($sortedJob, $job);
		}
	}

	public function testNoJobHasMoreFilesThanTheJobSize(): void
	{
		// one heavy file and 39 light ones: the cost left would let a job take
		// a dozen of the light files, the job size is two
		$files = [];
		$sizes = [];
		for ($i = 0; $i < 40; $i++) {
			$file = sprintf('file-%02d.php', $i);
			$files[] = $file;
			$sizes[$file] = $i === 0 ? 1000 : 1;
		}

		$scheduler = new Scheduler(2, 2, 1);
		$schedule = $scheduler->scheduleWork(16, $files, static fn (string $file): int => $sizes[$file]);

		$this->assertSame(2, $schedule->getNumberOfProcesses());
		$this->assertSame(
			array_merge([1], array_fill(0, 19, 2), [1]),
			array_map(static fn (array $job): int => count($job), $schedule->getJobs()),
		);
	}

	public function testEveryFileIsScheduledExactlyOnce(): void
	{
		$files = [];
		$sizes = [];
		for ($i = 0; $i < 47; $i++) {
			$file = sprintf('file-%d.php', $i);
			$files[] = $file;
			$sizes[$file] = ($i * 37) % 1000;
		}

		$scheduler = new Scheduler(10, 16, 1);
		$schedule = $scheduler->scheduleWork(16, $files, static fn (string $file): int => $sizes[$file]);

		$scheduled = array_merge(...$schedule->getJobs());
		sort($scheduled);
		sort($files);
		$this->assertSame($files, $scheduled);

		foreach ($schedule->getJobs() as $job) {
			$this->assertLessThanOrEqual(10, count($job));
		}
	}

	public function testAutoUsesAllUsableCores(): void
	{
		// 12 usable cores, plenty of jobs - auto follows the cores, not the old
		// fixed default of 8
		$scheduler = new Scheduler(1, Scheduler::AUTO, 1);
		$schedule = $scheduler->scheduleWork(12, array_fill(0, 200, 'file.php'), static fn (string $file): int => 0);

		$this->assertSame(12, $schedule->getNumberOfProcesses());
	}

	public function testAutoIsCappedAtTheProcessLimit(): void
	{
		// 64 usable cores and 5000 files worth of jobs - auto stops where the
		// returns diminish rather than spawning a worker per core
		$scheduler = new Scheduler(20, Scheduler::AUTO, 2);
		$schedule = $scheduler->scheduleWork(64, array_fill(0, 5000, 'file.php'), static fn (string $file): int => 0);

		$this->assertSame(28, $schedule->getNumberOfProcesses());
	}

	public function testAutoIsStillCappedByTheJobCount(): void
	{
		// 40 files -> 2 jobs at size 20, at least 2 jobs per process -> a single
		// worker no matter how many cores the machine has
		$scheduler = new Scheduler(20, Scheduler::AUTO, 2);
		$schedule = $scheduler->scheduleWork(32, array_fill(0, 40, 'file.php'), static fn (string $file): int => 0);

		$this->assertSame(1, $schedule->getNumberOfProcesses());
	}

	public function testAnExplicitLimitStillWins(): void
	{
		$scheduler = new Scheduler(1, 20, 1);
		$schedule = $scheduler->scheduleWork(32, array_fill(0, 200, 'file.php'), static fn (string $file): int => 0);

		$this->assertSame(20, $schedule->getNumberOfProcesses());
	}

}
