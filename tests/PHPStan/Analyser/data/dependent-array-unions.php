<?php

namespace DependentArrayUnions;

use function PHPStan\Testing\assertType;

interface Foo {}
class Bar implements Foo {}

/**
 * @param class-string-map<T of Foo, T> $m
 * @param class-string-map<U of Foo, U> $renamed
 * @param class-string-map<T of Foo, list<T>> $lists
 */
function unionsKeepTheMap(bool $b, array $m, array $renamed, array $lists): void
{
	$orEmpty = $b ? $m : [];
	assertType('class-string-map<T of DependentArrayUnions\\Foo, T>', $orEmpty);
	assertType('DependentArrayUnions\\Bar', $orEmpty[Bar::class]);

	// the same map with its template named otherwise
	assertType('class-string-map<T of DependentArrayUnions\\Foo, T>', $b ? $m : $renamed);

	$withLists = $b ? $m : $lists;
	assertType('class-string-map<T of DependentArrayUnions\\Foo, list<T>|T>', $withLists);
	assertType('DependentArrayUnions\\Bar|list<DependentArrayUnions\\Bar>', $withLists[Bar::class]);
}
