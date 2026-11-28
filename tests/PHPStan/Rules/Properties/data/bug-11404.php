<?php declare(strict_types = 1);

namespace Bug11404;

/**
 * @template TObj of object
 */
class Builder
{
	/**
	 * @var array<TObj>
	 */
	protected array $buildObjects = [];

	/**
	 * @template T of TObj
	 * @param class-string<T> $class
	 * @return T
	 */
	public function build($class): object
	{
		$obj = new $class();
		$this->buildObjects[] = $obj;
		return $obj;
	}
}
