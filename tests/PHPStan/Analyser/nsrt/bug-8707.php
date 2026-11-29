<?php declare(strict_types = 1);

namespace Bug8707;

use function PHPStan\Testing\assertType;

/** @template T */
interface PromiseInterface {}

/**
 * @template T
 * @param array<PromiseInterface<T>|T> $promisesOrValues
 * @return PromiseInterface<array<T>>
 */
function all($promisesOrValues){} // @phpstan-ignore-line

/**
 * @template T
 * @param T $param
 * @return PromiseInterface<T>
 */
function resolve($param){} // @phpstan-ignore-line

assertType('Bug8707\PromiseInterface<array<array{int<1, max>, int<0, 999999999>}|bool>>', all([resolve(true), hrtime()]));
