<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Socket\TcpServer;
use Throwable;
use function escapeshellarg;
use function parse_url;
use function sprintf;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const PHP_URL_PORT;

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

	#[Group('exec')]
	public function testWorkerStopsWhenItsConnectionIsNeverAccepted(): void
	{
		if (DIRECTORY_SEPARATOR === '\\') {
			$this->markTestSkipped('React does not support process pipes on Windows.');
		}

		$loop = new StreamSelectLoop();
		$server = new TcpServer('127.0.0.1:0', $loop);
		$server->pause();

		$process = new SpawnedProcess(
			sprintf(
				'%s %s worker -l 0 --port %d --identifier worker -- %s',
				escapeshellarg(PHP_BINARY),
				escapeshellarg(__DIR__ . '/../../../bin/phpstan'),
				(int) parse_url((string) $server->getAddress(), PHP_URL_PORT),
				escapeshellarg(__DIR__ . '/data/traits.php'),
			),
			$loop,
			30.0,
		);

		$exitCode = null;
		$output = '';
		$process->start(
			static function (): void {
			},
			static function (Throwable $error): void {
				self::fail($error->getMessage());
			},
			static function (?int $code, string $workerOutput) use (&$exitCode, &$output, $loop): void {
				$exitCode = $code;
				$output = $workerOutput;
				$loop->stop();
			},
		);

		// closes the STDIN of the worker, as the end of the main process does
		$process->quit();

		$loop->addTimer(20.0, static function () use ($loop): void {
			$loop->stop();
		});
		$loop->run();
		$server->close();

		$this->assertSame(0, $exitCode, $output);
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
