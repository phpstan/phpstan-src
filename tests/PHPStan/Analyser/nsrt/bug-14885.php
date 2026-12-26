<?php declare(strict_types = 1);

namespace Bug14885;

use Closure;
use function PHPStan\Testing\assertType;

/**
 * @template Tv
 * @template T
 *
 * @param iterable<Tv> $iterable
 * @param (Closure(Tv): T) $function
 *
 * @return list<T>
 */
function map(iterable $iterable, Closure $function): array
{
    $result = [];
    foreach ($iterable as $value) {
        $result[] = $function($value);
    }

    return $result;
}

assertType(
    "list<array{'a'|'b'|'c', int<0, 255>}>",
    map(['a', 'b', 'c'], fn ($a) => [$a, ord($a)]),
);

assertType(
    "list<array{'a'|'c', 'b'|'d'}>",
    map([['a', 'b'], ['c', 'd']], fn ($x) => [$x[0], $x[1]]),
);
