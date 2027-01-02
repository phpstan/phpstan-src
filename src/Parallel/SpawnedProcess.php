<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPStan\ShouldNotHappenException;
use React\ChildProcess\Process;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use Throwable;
use function defined;
use function fclose;
use function rewind;
use function stream_get_contents;
use function tmpfile;
use const DIRECTORY_SEPARATOR;
use const SIGKILL;

/**
 * Parallel worker backed by a freshly spawned PHP process (react/child-process).
 * The spawned worker re-boots the whole application via WorkerCommand.
 *
 * @see ForkedProcess for the pcntl_fork()-based alternative that skips the re-boot.
 */
final class SpawnedProcess extends ProcessBase
{

	private Process $process;

	private ?TimerInterface $terminateTimer = null;

	/** @var resource */
	private $stdOut;

	/** @var resource */
	private $stdErr;

	public function __construct(
		private string $command,
		LoopInterface $loop,
		float $timeoutSeconds,
	)
	{
		parent::__construct($loop, $timeoutSeconds);
	}

	/**
	 * @param callable(mixed[] $json) : void $onData
	 * @param callable(Throwable $exception): void $onError
	 * @param callable(?int $exitCode, string $output, ?int $termSignal) : void $onExit
	 */
	public function start(callable $onData, callable $onError, callable $onExit): void
	{
		$this->setCallbacks($onData, $onError);
		$tmpStdOut = tmpfile();
		if ($tmpStdOut === false) {
			throw new ShouldNotHappenException('Failed creating temp file for stdout.');
		}
		$tmpStdErr = tmpfile();
		if ($tmpStdErr === false) {
			throw new ShouldNotHappenException('Failed creating temp file for stderr.');
		}
		$this->stdOut = $tmpStdOut;
		$this->stdErr = $tmpStdErr;
		$fds = [
			1 => $this->stdOut,
			2 => $this->stdErr,
		];
		if (DIRECTORY_SEPARATOR !== '\\') {
			// Nothing is written to it. The system closes it when this process
			// ends in any way, and the worker stops then - see WorkerRunner.
			// React does not support process pipes on Windows.
			$fds[0] = ['pipe', 'r'];
		}
		$this->process = new Process($this->command, fds: $fds);
		$this->startTimeout();
		$this->process->start($this->loop);
		$this->process->on('exit', function ($exitCode, $termSignal) use ($onExit): void {
			$this->cancelTimer();
			$this->cancelShutdownTimers();

			$output = '';
			rewind($this->stdOut);
			$output .= stream_get_contents($this->stdOut);

			rewind($this->stdErr);
			$output .= stream_get_contents($this->stdErr);

			$onExit($exitCode, $output, $termSignal);
			fclose($this->stdOut);
			fclose($this->stdErr);
		});
	}

	public function quit(): void
	{
		$this->cancelTimer();
		if (!$this->process->isRunning()) {
			return;
		}

		foreach ($this->process->pipes as $pipe) {
			$pipe->close();
		}

		$this->endConnection();
	}

	protected function terminateProcess(): void
	{
		if (!$this->process->isRunning()) {
			return;
		}

		$this->process->terminate();
		$this->terminateTimer = $this->loop->addTimer(1.0, function (): void {
			if (!$this->process->isRunning() || !defined('SIGKILL')) {
				return;
			}

			$this->process->terminate(SIGKILL);
		});
	}

	private function cancelShutdownTimers(): void
	{
		if ($this->terminateTimer === null) {
			return;
		}

		$this->loop->cancelTimer($this->terminateTimer);
		$this->terminateTimer = null;
	}

}
