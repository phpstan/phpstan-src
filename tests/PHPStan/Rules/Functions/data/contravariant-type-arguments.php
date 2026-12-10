<?php declare(strict_types = 1);

namespace ContravariantTypeArguments;


/** @template-contravariant T */
interface Sink
{

	/** @param T $value */
	public function put($value): void;

}

/** @param Sink<mixed> $sink */
function putAnything(Sink $sink): void
{
	$sink->put('a string');
}

/** @param Sink<int> $sink */
function putInt(Sink $sink): void
{
	$sink->put(1);
}

/** @param Sink<never> $sink */
function putNothing(Sink $sink): void
{
}

/**
 * @param Sink<int> $ints
 * @param Sink<mixed> $anything
 */
function pass(Sink $ints, Sink $anything): void
{
	putAnything($ints);
	putAnything($anything);
	putInt($anything);
	putNothing($ints);
}

/** @param Sink<*> $star */
function passStar(Sink $star): void
{
	putAnything($star);
	putInt($star);
	putNothing($star);
}

/** @param \Generator<int, string, never, mixed> $generator */
function iterate(\Generator $generator): void
{
	foreach ($generator as $value) {
		echo $value;
	}
}

/** @param iterable<int, string> $iterable */
function iterateGenerator(iterable $iterable): void
{
	if ($iterable instanceof \Generator) {
		iterate($iterable);
	}
}
