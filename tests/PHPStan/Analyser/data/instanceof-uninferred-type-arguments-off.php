<?php // lint >= 8.0

declare(strict_types = 1);

namespace InstanceofUninferredTypeArgumentsOff;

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

/** @template T of object */
interface Meta
{
}

/** @param Box<int> $box */
function narrow(object $object, Box $box, mixed $mixed): void
{
	if ($object instanceof Box) {
		assertType('InstanceofUninferredTypeArgumentsOff\\Box', $object);
	}
	if ($box instanceof Pair) {
		assertType('InstanceofUninferredTypeArgumentsOff\\Pair<int, mixed>', $box);
	}
	assertType('InstanceofUninferredTypeArgumentsOff\\Box<int>', $box);
	if ($mixed instanceof ReadOnlyBox) {
		assertType('InstanceofUninferredTypeArgumentsOff\\ReadOnlyBox', $mixed);
	}
}

/**
 * @param Box<int> $box
 * @param Meta $meta
 */
function narrowFurther(object $object, Box $box, Meta $meta): void
{
	if (!($box instanceof Pair) === true) {
		assertType('InstanceofUninferredTypeArgumentsOff\\Box~InstanceofUninferredTypeArgumentsOff\\Pair<int>', $box);
	}
	if ($object instanceof \IteratorAggregate) {
		assertType('IteratorAggregate', $object);
	}
	if ($meta instanceof Meta) {
		assertType('InstanceofUninferredTypeArgumentsOff\\Meta', $meta);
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
