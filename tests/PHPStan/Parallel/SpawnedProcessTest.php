<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use Throwable;
use function escapeshellarg;
use function sprintf;
use const PHP_BINARY;

class SpawnedProcessTest extends TestCase
{

	public function testQuitAllowsWorkerToExitNormally(): void
	{
		$loop = new StreamSelectLoop();
		$process = new SpawnedProcess(
			sprintf('%s -r %s', escapeshellarg(PHP_BINARY), escapeshellarg('usleep(100000);')),
			$loop,
			10.0,
		);

		$exitCode = null;
		$termSignal = null;
		$process->start(
			static function (): void {
			},
			static function (Throwable $error): void {
				self::fail($error->getMessage());
			},
			static function (?int $code, string $output, ?int $signal) use (&$exitCode, &$termSignal, $loop): void {
				$exitCode = $code;
				$termSignal = $signal;
				$loop->stop();
			},
		);
		$process->quit();

		$loop->addTimer(2.0, static function () use ($loop): void {
			$loop->stop();
		});
		$loop->run();

		$this->assertSame(0, $exitCode);
		$this->assertNull($termSignal);
	}

	public function testStartupTimeoutTerminatesWorker(): void
	{
		$loop = new StreamSelectLoop();
		$process = new SpawnedProcess(
			sprintf('%s -r %s', escapeshellarg(PHP_BINARY), escapeshellarg('sleep(10);')),
			$loop,
			0.05,
		);

		$timedOut = false;
		$exited = false;
		$process->start(
			static function (): void {
			},
			static function (Throwable $error) use (&$timedOut, $process): void {
				$timedOut = $error instanceof ProcessTimedOutException;
				$process->quit();
			},
			static function (?int $exitCode, string $output, ?int $termSignal) use (&$exited, $loop): void {
				$exited = true;
				$loop->stop();
			},
		);

		$loop->addTimer(2.0, static function () use ($loop): void {
			$loop->stop();
		});
		$loop->run();

		$this->assertTrue($timedOut);
		$this->assertTrue($exited);
	}

}
