<?php declare(strict_types = 1);

namespace Bug11130;

use function PHPStan\Testing\assertType;

/** @template T */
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

$all = all([new \stdClass(), $payloadError]);
assertType('Bug11130\PromiseInterface<array<stdClass|string|null>>', $all);
