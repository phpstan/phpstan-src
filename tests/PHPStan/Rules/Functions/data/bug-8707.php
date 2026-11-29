<?php declare(strict_types = 1);

namespace Bug8707Rule;

/** @template-covariant T */
interface PromiseInterface {}

/**
 * @template T
 * @param array<PromiseInterface<T>|T> $promisesOrValues
 * @return PromiseInterface<array<T>>
 */
function all($promisesOrValues)
{
	throw new \Exception();
}

/**
 * @template T
 * @param T $param
 * @return PromiseInterface<T>
 */
function resolve($param)
{
	throw new \Exception();
}

all([resolve(true), hrtime()]);
