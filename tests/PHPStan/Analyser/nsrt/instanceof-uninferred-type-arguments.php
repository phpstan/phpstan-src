<?php // lint >= 8.0

declare(strict_types = 1);

namespace InstanceofUninferredTypeArguments;

use function PHPStan\Testing\assertType;

/** @template T */
interface Box
{
}

/**
 * @template T
 * @template U
 * @extends Box<T>
 */
interface Pair extends Box
{
}

/** @template-covariant T */
interface ReadOnlyBox
{
}

/**
 * @template-covariant K
 * @template-covariant V
 * @extends \Iterator<K, V>
 */
interface Cursor extends \Iterator
{
}

/** @template T of object */
interface Meta
{
}

/** @param Box<int> $box */
function narrow(object $object, Box $box, mixed $mixed): void
{
	if ($object instanceof Box) {
		assertType('InstanceofUninferredTypeArguments\\Box', $object);
	}
	if ($box instanceof Pair) {
		assertType('InstanceofUninferredTypeArguments\\Pair<int, mixed>', $box);
	}
	assertType('InstanceofUninferredTypeArguments\\Box<int>', $box);
	if ($mixed instanceof ReadOnlyBox) {
		assertType('InstanceofUninferredTypeArguments\\ReadOnlyBox', $mixed);
	}
}

/**
 * @param Box<int> $box
 * @param Meta $meta
 * @param iterable<string> $iterable
 * @param Cursor<*, *> $cursor
 */
function narrowFurther(object $object, Box $box, Meta $meta, iterable $iterable, Cursor $cursor): void
{
	if (!($box instanceof Pair) === true) {
		assertType('InstanceofUninferredTypeArguments\\Box~InstanceofUninferredTypeArguments\\Pair<int>', $box);
	}
	if ($object instanceof \IteratorAggregate) {
		assertType('IteratorAggregate', $object);
	}
	if (method_exists($cursor, 'rewindTo')) {
		assertType('InstanceofUninferredTypeArguments\\Cursor<*, *>&hasMethod(rewindTo)', $cursor);
	}
	if ($iterable instanceof Cursor) {
		assertType('InstanceofUninferredTypeArguments\\Cursor<mixed, string>', $iterable);
	}
	if ($meta instanceof Meta) {
		assertType('InstanceofUninferredTypeArguments\\Meta', $meta);
	}
}

interface Test {}

/**
 * @param \Iterator<int, Test> $iterator
 * @return \FilterIterator<int, Test, \Iterator<int, Test>>
 */
function filtered(\Iterator $iterator): \FilterIterator
{
	assert($iterator instanceof \FilterIterator);
	assertType('FilterIterator', $iterator);

	return $iterator;
}
