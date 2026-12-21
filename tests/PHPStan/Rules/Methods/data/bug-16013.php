<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16013;

function viaMethod(mixed $other, int|string $key): bool
{
	if ($other instanceof \ArrayAccess) {
		return $other->offsetExists($key); // expects never, int|string given
	}
	return false;
}

function viaIsset(mixed $other, int|string $key): bool
{
	if ($other instanceof \ArrayAccess) {
		return isset($other[$key]); // no error
	}
	return false;
}

function splObjectStorage(mixed $other, object $o): bool
{
	if ($other instanceof \SplObjectStorage) {
		return $other->offsetExists($o) && $other->contains($o);
	}
	return false;
}

function offsetGet(mixed $other, int|string $key, object $o): void
{
	if ($other instanceof \ArrayAccess) {
		var_dump($other->offsetGet($key));
	}
	if ($other instanceof \SplObjectStorage) {
		var_dump($other->offsetGet($o));
	}
	if ($other instanceof \WeakMap) {
		var_dump($other->offsetGet($o));
	}
}

/**
 * @param \ArrayAccess<int, *> $intKeys
 */
function stillChecked(\ArrayAccess $intKeys, mixed $other, string $key): void
{
	var_dump($intKeys->offsetExists($key));
	var_dump($intKeys->offsetGet($key));
	if ($other instanceof \ArrayAccess) {
		$other->offsetSet($key, 1);
	}
}
