<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPUnit\Framework\TestCase;

class JobQueueTest extends TestCase
{

	public function testWorkersTakeOverFromTheQueueWithTheMostCostLeft(): void
	{
		$queue = new JobQueue(new Schedule(3, [
			[['a.php'], ['b.php']],
			[['c.php']],
			// more jobs, but less cost than the first queue
			[['d.php'], ['e.php'], ['f.php']],
		], [
			[10, 1],
			[5],
			[2, 2, 2],
		], [], false));

		$this->assertSame(['c.php'], $queue->take(1));
		$this->assertSame(['a.php'], $queue->take(1));
		$this->assertSame(['d.php'], $queue->take(1));
		$this->assertSame(['b.php'], $queue->take(0));
		$this->assertSame(['e.php'], $queue->take(0));
		$this->assertFalse($queue->isEmpty());
		$this->assertSame(['f.php'], $queue->take(-1));
		$this->assertTrue($queue->isEmpty());
		$this->assertNull($queue->take(2));
	}

}
