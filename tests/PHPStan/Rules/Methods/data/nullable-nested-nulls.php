<?php declare(strict_types = 1);

namespace NullableNestedNulls;

use Closure;

/** @template T */
class Box
{

}

class Foo
{

	/** @param (Closure(string|null): void)|null $closure */
	public function acceptNullableClosure(?Closure $closure): void
	{
	}

	/** @param Closure(string|null): void $closure */
	public function acceptClosure(Closure $closure): void
	{
	}

	/** @param Box<string|null>|null $box */
	public function acceptNullableBox(?Box $box): void
	{
	}

	/**
	 * @param (Closure(string|null): void)|null $closure
	 * @param (Closure(string): void)|null $narrowClosure
	 * @param Box<string|null>|null $box
	 */
	public function test(?Closure $closure, ?Closure $narrowClosure, ?Box $box): void
	{
		$this->acceptNullableClosure($closure);
		$this->acceptClosure($closure);
		$this->acceptNullableBox($box);
		$this->acceptNullableClosure($narrowClosure);
	}

}
