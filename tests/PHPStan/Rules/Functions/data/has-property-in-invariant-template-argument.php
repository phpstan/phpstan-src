<?php declare(strict_types = 1);

namespace HasPropertyInInvariantTemplateArgument;

/** @template T of object */
final class Box
{

	/** @var T */
	public $value;

	/** @param T $value */
	public function __construct(object $value)
	{
		$this->value = $value;
	}

}

/**
 * @template T of object
 * @param T $o
 * @return Box<T>
 */
function withProperty(object $o): Box
{
	if (property_exists($o, 'foo')) {
		return new Box($o);
	}

	return new Box($o);
}

/**
 * @template T of object
 * @param T $o
 * @return Box<T>
 */
function withMethod(object $o): Box
{
	if (method_exists($o, 'foo')) {
		return new Box($o);
	}

	return new Box($o);
}

/**
 * @template T of object
 * @param T $o
 * @return Box<T&object{foo: mixed}>|null
 */
function withWrittenShape(object $o): ?Box
{
	if (property_exists($o, 'foo')) {
		return new Box($o);
	}

	return null;
}

/**
 * @template T of object
 * @param T $o
 * @return Box<T&object{foo: mixed}>
 */
function withoutProperty(object $o): Box
{
	return new Box($o);
}
