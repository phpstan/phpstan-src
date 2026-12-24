<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\DependencyInjection\Container;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;
use function getmypid;
use function mkdir;
use function sprintf;

final class ContainerFactoryBench
{

	private ?ScratchDirectory $emptyDirectory = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		// the process ID keeps the counted run from loading the container the native run compiled
		$directory = sprintf('%s/empty-%d', $this->scratch->path(), (int) getmypid());
		mkdir($directory);
		$this->emptyDirectory = new ScratchDirectory($directory);
	}

	/**
	 * The first run with a configuration compiles the container, with a hash of the declarations of
	 * all the classes it depends on. No container is compiled before it, because the use statements
	 * would be remembered from that.
	 */
	#[Expected(instructions: '3.679B', cycles: '4.388B', memory: '16.91MiB')]
	public function benchCompileContainer(): Container
	{
		if ($this->emptyDirectory === null) {
			throw new LogicException('boot() did not run.');
		}

		return BenchContainer::create($this->emptyDirectory);
	}

}
