<?php declare(strict_types = 1);

namespace GenericStarProjectionArgument;

/** @template T */
interface Box
{
	/** @return T */
	public function get();

	/** @param T $value */
	public function set($value): void;
}

/** @template-covariant T */
interface Producer
{
	/** @return T */
	public function get();
}

/** @param Box<mixed> $box */
function takeBoxMixed(Box $box): void
{
}

/** @param Box<covariant mixed> $box */
function takeBoxOutMixed(Box $box): void
{
}

/** @param Box<int> $box */
function takeBoxInt(Box $box): void
{
}

/** @param Producer<mixed> $producer */
function takeProducerMixed(Producer $producer): void
{
}

/**
 * @param Box<int> $boxInt
 * @param Box<*> $box
 * @param Producer<*> $producer
 */
function test(Box $boxInt, Box $box, Producer $producer): void
{
	takeBoxMixed($boxInt);
	takeBoxMixed($box);
	takeBoxOutMixed($box);
	takeBoxInt($box);
	takeProducerMixed($producer);
}
