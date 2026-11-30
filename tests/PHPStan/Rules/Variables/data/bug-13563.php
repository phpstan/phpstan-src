<?php // lint >= 7.4

declare(strict_types = 1);

namespace Bug13563Rule;

use Closure;
use DateTime;

class Invoker
{
	/**
	 * @var array<string, Closure>
	 */
    private array $callbacks = [];
	
	public function willReturnCallback(string $method, callable $callback): void
	{
		$this->callbacks[$method] = Closure::fromCallable($callback);
	}

	public function doSomethingToReadProperty(string $method): ?Closure
	{
		return $this->callbacks[$method] ?? null;
	}
}

class MyTest
{
	/**
	 * @var array<int, DateTime>
	 */
    private array $dates = [];
	
	/**
	 * @var array<int, DateTime>
	 */
    private array $propNotCleared = [];

	public function setUp(): void
	{
		$invoker = new Invoker();
		$this->dates = [];
		$invoker->willReturnCallback('get1', fn (int $id): ?DateTime => $this->dates[$id] ?? null);
		$invoker->willReturnCallback('get2', function (int $id): ?DateTime { 
			return $this->dates[$id] ?? null;
		});
		$invoker->willReturnCallback('get3', fn (int $id): ?DateTime => $this->propNotCleared[$id] ?? null);
		$invoker->willReturnCallback('get4', function (int $id): ?DateTime { 
			return $this->propNotCleared[$id] ?? null;
		});
		$invoker->willReturnCallback('update', function (int $id, DateTime $date) {
			$this->dates[$id] = $date;
		});
	}
}
