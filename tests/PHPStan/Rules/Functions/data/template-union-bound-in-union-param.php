<?php declare(strict_types = 1);

namespace TemplateUnionBoundInUnionParamReturn;

interface Foo {}
interface Bar {}

/**
 * @template T of Foo|Bar
 */
final class Box
{

	/** @var T|null */
	public $value;

	/**
	 * @param T|null $value
	 */
	public function __construct($value)
	{
		$this->value = $value;
	}

}

/**
 * @template TValue of Foo|Bar
 * @param TValue $value
 * @return Box<TValue>
 */
function wrap($value): Box
{
	return new Box($value);
}

/**
 * @template TValue of Foo|Bar
 * @param TValue|null $value
 * @return Box<TValue>
 */
function wrapNullable($value): Box
{
	return new Box($value);
}

/**
 * @template T of int|string
 * @param T|null $value
 * @return T
 */
function orThrow($value)
{
	if ($value === null) {
		throw new \Exception();
	}

	return $value;
}

/**
 * @template TKey of int|string
 * @param TKey $key
 * @return TKey
 */
function passThrough($key)
{
	return orThrow($key);
}
