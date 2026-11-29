<?php declare(strict_types = 1);

namespace Bug11130Rule;

/** @template-covariant T */
interface PromiseInterface
{

}

/**
 * Returns a promise that will resolve only once all the items in
 * `$promisesOrValues` have resolved. The resolution value of the returned promise
 * will be an array containing the resolution values of each of the items in
 * `$promisesOrValues`.
 *
 * @template T
 * @param iterable<PromiseInterface<T>|T> $promisesOrValues
 * @return PromiseInterface<array<T>>
 */
function all(iterable $promisesOrValues): PromiseInterface
{

}

/** @var PromiseInterface<string|null> */
$payloadError = null;

all([new \stdClass(), $payloadError]);
