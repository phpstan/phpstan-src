<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPUnit\Framework\TestCase;

class RemainingTimeEstimatorTest extends TestCase
{

	public function testNoEstimateFromSizesUntilAMeasuredJobFinishes(): void
	{
		// costs are sizes: nothing says how long a unit of them takes
		$estimator = new RemainingTimeEstimator(new Schedule(2, [], [
			[300, 100],
			[200, 200],
		], ['a.php' => 100, 'b.php' => 200, 'c.php' => 100, 'd.php' => 200, 'e.php' => 200], false));
		$this->assertNull($estimator->getRemainingTime(0.0));

		$estimator->jobStarted('first', ['a.php', 'b.php'], 1.0);
		$estimator->jobStarted('second', ['d.php'], 1.0);
		$this->assertNull($estimator->getRemainingTime(5.0));

		// the only file of the job warmed the worker up, so it was not measured
		$estimator->jobFinished('second', [], 6.0);
		$this->assertNull($estimator->getRemainingTime(6.0));
		$estimator->jobStarted('second', ['e.php'], 6.0);

		// b.php took 4 seconds, so 50 cost takes a second. That leaves 2 seconds
		// of warming up in a.php and 1 second in d.php.
		$estimator->jobFinished('first', ['b.php' => [4_000_000, 0]], 9.0);

		// e.php has a second left, c.php takes two
		$this->assertEqualsWithDelta(1.5, $estimator->getRemainingTime(9.0), 0.001);
	}

	public function testRecordedTimesGiveAnEstimateBeforeTheFirstJob(): void
	{
		$estimator = new RemainingTimeEstimator(new Schedule(2, [], [
			[6_000_000],
			[2_000_000, 2_000_000],
		], ['a.php' => 6_000_000, 'b.php' => 2_000_000, 'c.php' => 2_000_000], true));

		$this->assertEqualsWithDelta(5.0, $estimator->getRemainingTime(0.0), 0.001);

		// b.php takes twice the recorded time, and so will the rest
		$estimator->jobStarted('first', ['a.php'], 0.0);
		$estimator->jobStarted('second', ['b.php'], 0.0);
		$estimator->jobFinished('second', ['b.php' => [4_000_000, 0]], 4.0);

		// a.php takes 12 seconds and nobody can help with it
		$this->assertEqualsWithDelta(8.0, $estimator->getRemainingTime(4.0), 0.001);

		$estimator->jobStarted('second', ['c.php'], 4.0);
		$estimator->jobFinished('second', ['c.php' => [4_000_000, 0]], 8.0);
		$estimator->jobFinished('first', ['a.php' => [12_000_000, 0]], 12.0);
		$this->assertSame(0.0, $estimator->getRemainingTime(12.0));
	}

	public function testWarmingUpIsExpectedFromWorkersThatHaveNotFinishedAJob(): void
	{
		$estimator = new RemainingTimeEstimator(new Schedule(2, [], [
			[1_000_000],
			[1_000_000],
		], ['a.php' => 1_000_000, 'b.php' => 1_000_000], true));

		$estimator->jobStarted('first', ['a.php'], 0.0);
		$estimator->jobFinished('first', [], 4.0);

		// 3 seconds to warm up and 1 for b.php, spread over two workers
		$this->assertEqualsWithDelta(2.0, $estimator->getRemainingTime(4.0), 0.001);

		// b.php cannot be spread any more
		$estimator->jobStarted('second', ['b.php'], 4.0);
		$this->assertEqualsWithDelta(4.0, $estimator->getRemainingTime(4.0), 0.001);
	}

}
