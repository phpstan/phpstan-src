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

/** @template T of object */
interface Meta
{
}

/** @param Box<int> $box */
function narrow(object $object, Box $box, mixed $mixed): void
{
	if ($object instanceof Box) {
		assertType('InstanceofUninferredTypeArguments\\Box<*>', $object);
	}
	if ($box instanceof Pair) {
		assertType('InstanceofUninferredTypeArguments\\Pair<int, *>', $box);
	}
	if ($mixed instanceof ReadOnlyBox) {
		assertType('InstanceofUninferredTypeArguments\\ReadOnlyBox<*>', $mixed);
	}
}

/**
 * @param Box<int> $box
 * @param Meta $meta
 */
function narrowFurther(object $object, Box $box, Meta $meta): void
{
	if (!($box instanceof Pair) === true) {
		assertType('InstanceofUninferredTypeArguments\\Box~InstanceofUninferredTypeArguments\\Pair<int>', $box);
	}
	if ($object instanceof \IteratorAggregate) {
		assertType('IteratorAggregate<*, *>', $object);
	}
	if ($meta instanceof Meta) {
		assertType('InstanceofUninferredTypeArguments\\Meta<*>', $meta);
	}
}
