<?php // lint >= 8.1

namespace Bug15961;

use Closure;
use stdClass;

final class LeaseCheck
{

	public readonly stdClass $connection;

	public function __construct(Closure $factory)
	{
		$this->connection = $factory(fn () => $this->current());
	}

	public function current(): ?stdClass
	{
		if (isset($this->connection)) {
			return $this->connection;
		}

		return null;
	}

}

final class UnguardedRead
{

	public readonly stdClass $connection;

	public function __construct(Closure $factory)
	{
		$this->connection = $factory(fn () => $this->current());
	}

	public function current(): stdClass
	{
		return $this->connection;
	}

}
